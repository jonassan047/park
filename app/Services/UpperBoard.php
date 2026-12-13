<?php

namespace App\Services;

use App\Support\CaseReqs;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.28.0 SES・担当者の「上位調整一覧」（2026-11-30 TEZZO の 261130_上位調整.xlsx）。
// プロバイダーが承認した（書類通過より先に進んだ）自社の応募を、案件ごとに並べる。他社の応募は SQL の条件で読まない。金額・プロバイダーの名前の列は読まない
// v0.35.0 管理者も同じ表を見る。$sid は見る範囲：省略（ApplyBoard::OWN）は見ている人の企業、null は全社（管理者だけ）、数字はその企業
class UpperBoard
{
    const PER_PAGE = 10;
    const NO_DATE = 'ー';
    const IV_COLUMNS = ['id', 'application_id', 'round', 'title', 'cand1', 'cand2', 'cand3', 'style', 'request_note', 'scheduled_at', 'place', 'result', 'feedback', 'created_at',
        'stage', 'notified_at', 'online_info', 'pv_note', 'asked_at', 'eg_answered_at', 'sent_pv_at', 'attend_req', 'staff_attend'];

    public static function page($u, int $page, ?int $sid = ApplyBoard::OWN): array
    {
        if ($u->role !== 'admin' || $sid === ApplyBoard::OWN) $sid = (int) $u->ses_id;
        // 今の状態か、これまでの出来事のどれかが書類通過より先の、自社の応募
        // v0.45.1 自社の応募だけ（案件を振った先の応募は、受注企業に出さない。振られた企業は自社案件と同じに出る）。プロバイダーの返事がある応募も出す
        $apps = DB::table('applications')->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))
            ->where(fn ($w) => $w->whereIn('status', CaseBoard::UPPER)
                ->orWhereExists(fn ($q) => $q->select(DB::raw(1))->from('application_events as ev')
                    ->whereColumn('ev.application_id', 'applications.id')->whereIn('ev.status', CaseBoard::UPPER))
                ->orWhereExists(fn ($q) => $q->select(DB::raw(1))->from('pv_replies as pr')->whereColumn('pr.application_id', 'applications.id')))
            ->get(['id', 'code', 'case_id', 'engineer_id', 'ses_id', 'status']);
        $cases = DB::table('cases')->whereIn('id', $apps->pluck('case_id')->unique()->values()->all())
            ->orderByDesc('id')->get(['id', 'code', 'title', 'required_skills', 'required_exp', 'preferred_skills', 'preferred_exp', 'confirm_items', 'start_date', 'source_ses_id', 'provider_id']);
        $total = $cases->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = $cases->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();
        self::fill($u, $sid, $rows, $apps->whereIn('case_id', $rows->pluck('id')->all()));
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    // v0.36.0 エンジニアの「上位調整」：本人の応募を全部（状態を問わない。前の所属の分も）と、その面談・契約の記録。
    // 金額の列は読まない。プロバイダーへの問合せと受信メールは読まない（records に空を渡す）
    public static function forEngineer(int $eid): Collection
    {
        $apps = DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->where('a.engineer_id', $eid)
            ->orderByDesc('a.updated_at')->orderByDesc('a.id')
            ->get(['a.id', 'a.code', 'a.status', 'a.applied_at', 'a.updated_at', 'c.id as case_id', 'c.code as case_code', 'c.title', 'c.start_date']);
        $ids = $apps->pluck('id')->all();
        $ivs = DB::table('interviews')->whereIn('application_id', $ids)->get(self::IV_COLUMNS)->groupBy('application_id');
        $contracts = DB::table('contracts')->whereIn('application_id', $ids)
            ->get(['id', 'code', 'application_id', 'start_date', 'end_date', 'status', 'created_at'])->keyBy('application_id');
        // v0.44.0プロバイダーの名前は消し、担当者がエンジニアに伝える前の結果は出さない
        $pending = UpperFlow::pendingRelay($ids);
        $cases = DB::table('cases')->whereIn('id', $apps->pluck('case_id')->unique()->values()->all())->get(['id', 'provider_id'])->keyBy('id');
        foreach ($apps as $a) {
            $wait = $pending->get($a->id, collect());
            if ($a->status === 'won' && $wait->contains('kind', 'result_ok')) $a->status = 'interviewed';
            $mine = $ivs->get($a->id, collect())->map(fn ($iv) => UpperFlow::hideUnrelayed(UpperFlow::maskInterview($iv, $cases->get($a->case_id)), $wait));
            $a->records = self::records($mine, collect(), collect(), $contracts->get($a->id));
            $latest = $mine->sortByDesc('round')->first();
            $a->stage = $latest->stage ?? null;
            // 回答する（依頼が届いた。v0.56.0 反映前の pv_offered も同じ）・回答を直す
            $a->answer_id = $latest && in_array($latest->stage, ['pv_offered', 'eg_asked', 'eg_answered'], true) ? (int) $latest->id : null;
            // 進んでいる面談だけ、段階の帯と「次の対応」を出す（伝える前のことは、上で隠した行から決める）
            $running = $latest && in_array($latest->stage, UpperFlow::OPEN_STAGES, true) && !in_array($a->status, ['rejected', 'withdrawn'], true) && !$contracts->has($a->id);
            $a->progress = $running ? UpperFlow::progress($a, $latest, collect(), collect(), true) : null;
            $a->turn = $a->progress['turn'] ?? null;
            // v0.57.0 「進んでいる面談」の案件ごとのボタン（担当者の一覧と同じ作り）。エンジニアの番の②だけ赤紫地・白文字（reg）、あとは白地・緑文字（ghost）。
            // 行き先がある段だけ出す：②日程を回答する／③回答を見直す（担当者が送るまで）／⑤Q&Aを見る
            $a->run_btn = null;
            if ($running && in_array($latest->stage, ['pv_offered', 'eg_asked'], true)) {
                $a->run_btn = ['btn' => '日程を回答する', 'cls' => 'reg', 'url' => '/eg/interviews/'.$latest->id.'/answer'];
            } elseif ($running && $latest->stage === 'eg_answered') {
                $a->run_btn = ['btn' => '回答を見直す', 'cls' => 'ghost', 'url' => '/eg/interviews/'.$latest->id.'/answer'];
            } elseif ($running && $latest->stage === 'notified' && $latest->result === 'pending') {
                $a->run_btn = ['btn' => 'Q&A を見る', 'cls' => 'ghost', 'url' => '/interviews/'.$latest->id];
            }
        }
        return $apps;
    }

    // 「二次面談依頼」（日時が決まっていない）・「一次面談」など
    public static function ivKind(object $iv): string
    {
        $n = [1 => '一次', 2 => '二次', 3 => '三次'][(int) $iv->round] ?? $iv->round.' 次';
        if (($iv->stage ?? null) === 'canceled') return $n.'面談（取りやめ）';
        return $n.'面談'.(!$iv->scheduled_at && $iv->result === 'pending' ? '依頼' : '');
    }

    // 「第一候補：…　第二候補：…　第三候補：…　オンライン」。空の候補は「未定」、形式が空なら出さない
    public static function candText(object $iv): string
    {
        $parts = [];
        foreach (['cand1' => '第一候補', 'cand2' => '第二候補', 'cand3' => '第三候補'] as $col => $label) $parts[] = $label.'：'.($iv->$col ?: '未定');
        if ($iv->style) $parts[] = lbl('ivStyle', $iv->style);
        return implode('　', $parts);
    }

    // そのページの案件に、エンジニアの行と記録を付ける
    private static function fill($u, ?int $sid, Collection $rows, Collection $apps): void
    {
        $admin = $u->role === 'admin';
        // 管理者の表の「SES企業」（応募の企業）。SES の画面では読まない
        $companies = $admin ? DB::table('ses_companies')->whereIn('id', $apps->pluck('ses_id')->unique()->values()->all())->get(['id', 'code', 'name'])->keyBy('id') : collect();
        $caseIds = $rows->pluck('id')->all();
        $egIds = $apps->pluck('engineer_id')->unique()->values()->all();
        $appIds = $apps->pluck('id')->all();
        $key = fn ($r) => $r->case_id.'-'.$r->engineer_id;

        $engs = DB::table('engineers')->whereIn('id', $egIds)->get()->keyBy('id');
        $ivs = DB::table('interviews')->whereIn('application_id', $appIds)->get(self::IV_COLUMNS)->groupBy('application_id');
        $pending = UpperFlow::pendingRelay($appIds);
        $flags = UpperFlow::flags($appIds);
        $pvRows = DB::table('pv_replies')->whereIn('application_id', $appIds)->whereIn('kind', ['question', 'result_hold', 'staff_answer'])
            ->get(['id', 'application_id', 'created_at'])->groupBy('application_id');
        $contracts = DB::table('contracts')->whereIn('application_id', $appIds)
            ->get(['id', 'code', 'application_id', 'start_date', 'end_date', 'status', 'created_at'])->keyBy('application_id');
        // 問合せ：自社が送ったプロバイダーへの問い合わせと、自社に見えるプロバイダーからの受信メール
        $sent = DB::table('provider_mails')->whereIn('case_id', $caseIds)->whereIn('engineer_id', $egIds)
            ->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))->where('reply', 'question')->where('status', 'sent')
            ->get(['id', 'case_id', 'engineer_id', 'sent_at'])->groupBy($key);
        // 管理者が企業を選んだときは、その企業の SES として読む。全社のときは、SES と同じく紐付け済みだけ
        $viewer = $admin && $sid !== null ? (object) ['role' => 'ses', 'ses_id' => $sid] : $u;
        $received = Inbound::query($viewer)->where('i.sender_kind', 'provider')->whereIn('i.case_id', $caseIds)->whereIn('i.engineer_id', $egIds)
            ->when($admin && $sid === null, fn ($q) => $q->where('i.status', 'linked'))
            ->select('i.id', 'i.case_id', 'i.engineer_id', 'i.received_at')->get()->groupBy($key);

        // v0.52.0 応募の答え（応募した企業の分だけ読む）と、エンジニアのスキル（必須①の照合用）
        $answers = ApplyAnswers::latestByCompany($caseIds, $egIds, $apps->pluck('ses_id')->unique()->all());
        $idxs = Matcher::skillIndexMany($egIds);
        $exps = $egIds ? SkillChecks::expMany($egIds) : [];

        foreach ($rows as $c) {
            $c->skills = implode('、', skill_items($c->required_skills));
            // 必須 ①②③・尚可に分けて数える（案件票へのリンクの横に出す）。〔AI〕の印・元の文は、ここには出さない
            $c->reqs = CaseReqs::groups($c);
            $c->req_summary = CaseReqs::summary($c->reqs);
            $egs = collect();
            foreach ($apps->where('case_id', $c->id) as $app) {
                $e = $engs->get($app->engineer_id);
                if (!$e) continue;
                $k = $c->id.'-'.$app->engineer_id;
                $contract = $contracts->get($app->id);
                // v0.45.1 見られるのは自社の応募だけ（担当企業）なので、プロバイダーの原文も、氏名も、いつも見える（partner・full の区別は無くなった）
                $partner = false;
                $full = true;
                $mine = $ivs->get($app->id, collect());
                $records = self::records($mine, $sent->get($k, collect()), $received->get($k, collect()), $contract);
                if ($full) {
                    foreach ($pvRows->get($app->id, collect()) as $q) {
                        $records[] = ['kind' => '問合せ', 'date' => fmt_date($q->created_at), 'lines' => [[self::NO_DATE, '']], 'at' => (string) $q->created_at, 'rank' => 0,
                            'id' => (int) $q->id, 'link' => '/applications/'.$app->id.'/upper', 'contract' => null];
                    }
                    usort($records, fn ($a, $b) => [$b['at'], $b['rank'], $b['id']] <=> [$a['at'], $a['rank'], $a['id']]);
                }
                $latest = $mine->sortByDesc('round')->first();
                // v0.52.0 この人の、①②③への対応と尚可のアピール。プロバイダーへの提案メールの下書きと同じ中身の要約（氏名・会社名は伏せる）
                $reqView = CaseReqs::answerRows($c, CaseReqs::fit($c, $idxs[(int) $e->id] ?? [], $exps[(int) $e->id] ?? []), $answers[$c->id.'-'.$app->engineer_id.'-'.$app->ses_id] ?? null);
                $hasReq = CaseReqs::hasRows($reqView);
                $egs->push((object) [
                    'req_view' => $hasReq ? $reqView : null,
                    'req_text' => $hasReq ? ProviderReply::reqBlock($c, $e, null, $reqView) : '',
                    'answered' => isset($answers[$c->id.'-'.$app->engineer_id.'-'.$app->ses_id]),
                    'id' => (int) $e->id, 'engineer_id' => (int) $e->id, 'eg_code' => $partner ? null : $e->code, 'eg_name' => $partner ? ($e->initials ?: '—') : $e->name,
                    'own' => !$partner && ($sid === null || (int) $e->ses_id === $sid), // ほかの企業へ移った人は、詳細へのリンクを出さない
                    'partner' => $partner,
                    'ses_code' => $companies->get($app->ses_id)?->code, 'ses_name' => $companies->get($app->ses_id)?->name,
                    'app' => $app, 'contract' => $contract,
                    'stage' => $latest->stage ?? null,
                    'flags' => $full ? ($flags[(int) $app->id] ?? []) : [],
                    'ivs' => $mine->sortByDesc('round')->values(),
                    'records' => $records,
                ]);
            }
            $c->egs = sort_reg($egs, 'eg_code');
        }
    }

    // 1人分の記録。記録した時刻の新しい順
    private static function records(Collection $ivs, Collection $sent, Collection $received, ?object $contract): array
    {
        $out = [];
        foreach ($ivs as $iv) {
            $lines = [['タイトル', $iv->title ?: '—']];
            if (!$iv->scheduled_at && $iv->result === 'pending') {
                $lines[] = ['候補', self::candText($iv)];
                $lines[] = ['主旨', $iv->request_note ?: '—'];
            } else {
                // 結果が出た面談は、見本のとおり「タイトル・主旨・結果」（日付は左の列にある）
                if ($iv->result === 'pending') $lines[] = ['日時', fmt_dt($iv->scheduled_at).($iv->place ? '・'.$iv->place : '')];
                $lines[] = ['主旨', $iv->request_note ?: '—'];
                if ($iv->result !== 'pending') $lines[] = ['結果', new \Illuminate\Support\HtmlString(badge('ivResult', $iv->result).' '.nl2br(e($iv->feedback)))];
            }
            $out[] = ['kind' => self::ivKind($iv), 'date' => $iv->scheduled_at ? fmt_date($iv->scheduled_at) : self::NO_DATE,
                'lines' => $lines, 'at' => (string) $iv->created_at, 'rank' => 1, 'id' => (int) $iv->id, 'link' => null, 'contract' => null];
        }
        foreach ([['/provider-mails/', $sent, 'sent_at'], ['/inbound/', $received, 'received_at']] as [$path, $mails, $col]) {
            foreach ($mails as $m) {
                $out[] = ['kind' => '問合せ', 'date' => $m->$col ? fmt_date($m->$col) : self::NO_DATE,
                    'lines' => [[self::NO_DATE, '']], 'at' => (string) $m->$col, 'rank' => 0, 'id' => (int) $m->id, 'link' => $path.$m->id, 'contract' => null];
            }
        }
        if ($contract) {
            $out[] = ['kind' => '契約', 'date' => fmt_date($contract->start_date),
                'lines' => [['契約', '']], 'at' => (string) $contract->created_at, 'rank' => 2, 'id' => (int) $contract->id, 'link' => null, 'contract' => $contract];
        }
        // 同じ時刻のときは、契約 → 面談 → 問合せの順
        usort($out, fn ($a, $b) => [$b['at'], $b['rank'], $b['id']] <=> [$a['at'], $a['rank'], $a['id']]);
        return $out;
    }
}
