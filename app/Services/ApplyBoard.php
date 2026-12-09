<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.27.0 SES・担当者の「エンジニア応募状況一覧」（2026-11-30 TEZZO の 261130_EG選考.xlsx）。
// 案件ごとに、自社のエンジニアの返事と応募を並べる。他社のエンジニアは、読む段階（SQL の条件）で外す。金額の列は読まない
// v0.35.0 管理者も同じ表を見る。$sid は見る範囲：省略（OWN）は見ている人の企業、null は全社（管理者だけ）、数字はその企業
class ApplyBoard
{
    const PER_PAGE = 10;
    const OWN = -1; // $sid を省略したとき（見ている人の企業）
    // この画面だけの呼び名（ほかの画面の CaseMail::REPLIES は変えない）
    const LABELS = ['request' => '応募依頼', 'question' => '問合せ', 'drafting' => '応募作成', 'applied' => '応募', 'declined' => '見送り'];
    const TONES = ['request' => 'info', 'question' => 'info', 'drafting' => 'info', 'applied' => 'ok', 'declined' => 'mute'];
    const REPLY_LABELS = ['interested' => '応募依頼', 'question' => '問合せ', 'declined' => '見送り', 'none' => '返事なし'];
    const NO_REASON = '理由の記録なし';

    // $state：'progress'（進捗）・'ended'（終了）の配列
    public static function page($u, array $state, int $page, ?int $sid = self::OWN): array
    {
        $sid = self::scope($u, $sid);
        $ids = self::caseIds($sid);
        $cases = self::cases($sid, $ids);
        $won = self::wonCases($u, $sid, $ids);
        $list = $cases->filter(function ($c) use ($won, $state) {
            $c->ended = CaseBoard::ended($c, $won);
            return in_array($c->ended ? 'ended' : 'progress', $state);
        })->values();
        $total = $list->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = $list->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();
        self::fill($u, $rows, $sid);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    // 詳細画面の1組（案件×エンジニア）。一覧に出る組だけを返す（チェック・ページは関係なし）。出ない組は null
    public static function pair($u, int $caseId, int $egId, ?int $sid = self::OWN): ?array
    {
        $sid = self::scope($u, $sid);
        if (!in_array($caseId, array_map('intval', self::caseIds($sid)), true)) return null;
        $c = self::cases($sid, [$caseId])->first();
        if (!$c) return null;
        $c->ended = CaseBoard::ended($c, self::wonCases($u, $sid, [$caseId]));
        self::fill($u, collect([$c]), $sid);
        $g = $c->egs->firstWhere('engineer_id', $egId);
        return $g ? ['case' => $c, 'eg' => $g] : null;
    }

    // 受注のある案件（案件の id がキー）。受注企業ではない担当者には、合格を伝える前の分を数えない（v0.44.0）
    private static function wonCases($u, ?int $sid, array $caseIds): Collection
    {
        return DB::table('applications')->where('status', 'won')->whereIn('case_id', $caseIds)
            ->when($u->role !== 'admin', fn ($q) => $q->whereNotIn('id', UpperFlow::hiddenWonIds((int) $sid)))
            ->pluck('case_id')->flip();
    }

    // 見る範囲を決める。全社（null）や、ほかの企業を指定できるのは管理者だけ
    private static function scope($u, ?int $sid): ?int
    {
        return $u->role !== 'admin' || $sid === self::OWN ? (int) $u->ses_id : $sid;
    }

    // 一覧のチェックとページを、許した値だけで読み直す。はじめの状態（チェック全部入り・1 ページ目）は空になる。
    // $withSes：管理者の一覧の「SES 企業」の選択も引き継ぐ
    public static function query(array $in, bool $withSes = false): array
    {
        $q = [];
        if (($in['f'] ?? null) === '1') {
            $q['f'] = 1;
            $q['state'] = array_values(array_intersect(['progress', 'ended'], array_filter((array) ($in['state'] ?? []), 'is_string')));
        }
        $ses = $in['ses'] ?? null;
        if ($withSes && is_scalar($ses) && ctype_digit((string) $ses)) $q['ses'] = (int) $ses;
        $page = $in['page'] ?? null;
        if (is_scalar($page) && ctype_digit((string) $page) && (int) $page > 1) $q['page'] = (int) $page;
        return $q;
    }

    // 一覧の URL（$q は query() の形）
    public static function listUrl(array $q, string $base = '/ses/applications'): string
    {
        return $base.($q ? '?'.http_build_query($q) : '');
    }

    // 詳細画面の URL（$q は query() の形）
    public static function detailUrl(int $case, int $eg, array $q, string $base = '/ses/applications'): string
    {
        return "{$base}/{$case}/{$eg}".($q ? '?'.http_build_query($q) : '');
    }

    // 自社のエンジニアの返事がある案内と、自社の応募がある案件
    private static function caseIds(?int $sid): array
    {
        return self::mails($sid)->pluck('m.case_id')
            ->merge(DB::table('applications')->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))->pluck('case_id'))->unique()->values()->all();
    }

    // その中で読める案件（下書きは自社のものだけ。CaseBoard と同じ。全社を見る管理者は全部）
    private static function cases(?int $sid, array $ids): Collection
    {
        return DB::table('cases')->whereIn('id', $ids)
            ->when($sid !== null, fn ($q) => $q->where(fn ($w) => $w->where('status', '!=', 'draft')->orWhere('source_ses_id', $sid)))
            ->orderByDesc('id')->get(['id', 'code', 'title', 'required_skills', 'created_at', 'deadline', 'start_date', 'status', 'source_ses_id']);
    }

    // 自社のエンジニアの、返事がある案内メール。今の所属が自社で、自社が送ったもの・送り主が空のもの・グループの案内だけ
    // （前の所属の企業が送った自社ルートの案内は出さない）。全社のときは、返事がある案内の全部
    private static function mails(?int $sid)
    {
        $q = DB::table('case_mails as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->where('m.reply', '!=', 'none');
        if ($sid === null) return $q;
        return $q->where('e.ses_id', $sid)->where(fn ($w) => $w->where('m.ses_id', $sid)->orWhereNull('m.ses_id')->orWhere('m.route', 'group'));
    }

    // そのページの案件に、エンジニアの行と件数を付ける
    private static function fill($u, Collection $rows, ?int $sid): void
    {
        $ids = $rows->pluck('id')->all();
        $key = fn ($r) => $r->case_id.'-'.$r->engineer_id;

        // 案件×エンジニアごとの代表の案内：自社が送った新しい1通を先に、無ければ新しい1通
        $mails = self::mails($sid)->whereIn('m.case_id', $ids)
            ->get(['m.id', 'm.case_id', 'm.engineer_id', 'm.ses_id', 'm.mode', 'm.reply', 'm.reply_note', 'm.reply_via', 'm.handoff_at',
                'm.confirm_items', 'm.price_text', 'm.check_required_at', 'm.check_question_at', 'm.check_other_at', 'm.check_by', 'm.check_note']) // v0.39.0 精査の欄が使う列
            ->sortBy(fn ($m) => [$sid === null || (int) $m->ses_id === $sid ? 0 : 1, -$m->id])->groupBy($key)->map->first();
        $apps = DB::table('applications')->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))->whereIn('case_id', $ids)
            ->get(['id', 'code', 'case_id', 'engineer_id', 'ses_id', 'status', 'reject_reason', 'reject_note'])->keyBy($key);

        $egIds = $mails->pluck('engineer_id')->merge($apps->pluck('engineer_id'))->unique()->values()->all();
        $engs = DB::table('engineers')->whereIn('id', $egIds)->get(['id', 'code', 'name', 'ses_id', 'status', 'suspended_at', 'registered_at'])->keyBy('id');
        // 提案の印（先方の結果・最後の結果・提案の依頼）を見る案内。自社の今のエンジニアの分か、自社が送った分だけ中身を使う
        $allMails = DB::table('case_mails')->whereIn('case_id', $ids)->whereIn('engineer_id', $egIds)->orderByDesc('id')
            ->get(['id', 'case_id', 'engineer_id', 'ses_id', 'route', 'mode', 'result', 'outcome', 'handoff_at'])->groupBy($key);
        $pms = DB::table('provider_mails')->whereIn('case_id', $ids)->whereIn('engineer_id', $egIds)->where('status', '!=', 'discarded')->orderByDesc('id')
            ->get(['id', 'case_id', 'engineer_id', 'ses_id', 'case_mail_id', 'reply', 'status', 'sent_at', 'created_at'])->groupBy($key);
        $events = DB::table('application_events')->whereIn('application_id', $apps->pluck('id'))->orderBy('id')
            ->get(['application_id', 'status', 'note', 'user_id'])->groupBy('application_id');
        // 履歴は、自社のやり取りの分だけ（移ったあと・前の企業の要点は読まない）
        $history = DB::table('case_mail_replies')->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))->whereIn('case_id', $ids)->whereIn('engineer_id', $egIds)->orderByDesc('id')->get();
        if ($sid !== null) {
            // 履歴のある案件×エンジニア（要点を自社に出してよいかの確かめに使う。中身は読まない）
            $recorded = DB::table('case_mail_replies')->whereIn('case_id', $ids)->whereIn('engineer_id', $egIds)->get(['case_id', 'engineer_id'])->keyBy($key);
            // 案内の返事の要点は、企業をまたいで全部の行が上書きされる。履歴があるのに自社の分に同じ要点が無ければ、他社の企業のやり取りなので出さない
            foreach ($mails as $k => $m) {
                if ($m->reply_note !== null && $recorded->has($k) && !$history->contains(fn ($h) => $key($h) === $k && $h->note === $m->reply_note)) $m->reply_note = null;
            }
        }
        // 履歴の「本人／担当者／受注 SES」。記録した人は、所属の企業の id だけを読む（名前は読まない）
        $recorders = DB::table('users')->whereIn('id', $history->pluck('user_id')->filter()->unique()->values()->all())->pluck('ses_id', 'id');
        foreach ($history as $h) {
            $from = (int) ($recorders[$h->user_id ?? 0] ?? 0);
            $h->by = self::byVia($h->via);
            if ($sid !== null && $h->by === '担当者' && $from && $from !== $sid) $h->by = '受注 SES';
        }
        $history = $history->groupBy($key);
        // v0.40.0 「応募したい」のフォームの答え：見ている企業の行だけ（管理者の全社は全部）。移った人の前の企業での答え・他社のエンジニアの答えは出さない
        $answers = ApplyAnswers::latestMany($ids, $egIds, $sid);

        // 管理者の表の「SES企業」の列の企業（応募があれば応募の企業、無ければエンジニアの今の所属）。SES の画面では読まない
        $companies = $u->role === 'admin'
            ? DB::table('ses_companies')->whereIn('id', $apps->pluck('ses_id')->merge($engs->pluck('ses_id'))->filter()->unique()->values()->all())->get(['id', 'code', 'name'])->keyBy('id')
            : collect();

        foreach ($rows as $c) {
            $pairs = $mails->where('case_id', $c->id)->pluck('engineer_id')->merge($apps->where('case_id', $c->id)->pluck('engineer_id'))->unique();
            $egs = collect();
            foreach ($pairs as $eid) {
                $e = $engs->get($eid);
                if (!$e) continue;
                $k = $c->id.'-'.$eid;
                $app = $apps->get($k);
                $row = self::row($u, $sid, $c, $e, $mails->get($k), $app, $allMails->get($k, collect()), $pms->get($k, collect()), $events, $history->get($k, collect()));
                $row->answers = ($row->cm->reply ?? null) === 'interested' ? ($answers[$k] ?? null) : null; // 今の返事が「応募したい」のときだけ。それ以外は返事と要点に戻す
                $row->ses_id = (int) ($app->ses_id ?? $e->ses_id);
                $row->ses_code = $companies->get($row->ses_id)?->code;
                $row->ses_name = $companies->get($row->ses_id)?->name;
                $egs->push($row);
            }
            $c->egs = sort_reg($egs, 'eg_code');
            $count = $c->egs->countBy('state');
            $c->n_review = ($count['request'] ?? 0) + ($count['question'] ?? 0) + ($count['drafting'] ?? 0);
            $c->n_skip = $count['declined'] ?? 0;
            $c->n_applied = $count['applied'] ?? 0;
            $c->n_total = $c->n_review + $c->n_skip + $c->n_applied;
        }
    }

    // 1人分の行
    private static function row($u, ?int $sid, object $c, object $e, ?object $cm, ?object $app, Collection $all, Collection $pms, Collection $events, Collection $history): object
    {
        $own = $sid === null || (int) $e->ses_id === $sid; // 今も自社の所属か（移った人は、自社のときの応募だけが残る）
        $marks = $sid === null ? $all : $all->filter(fn ($m) => (int) $m->ses_id === $sid || ($own && ($m->ses_id === null || $m->route === 'group')));
        // プロバイダーへのメールは、自社が作ったものと、上の「自社が見る案内」から作ったものだけ（他社の分の状態・日付は出さない）
        if ($sid !== null) {
            $markIds = $marks->pluck('id')->all();
            $pms = $pms->filter(fn ($p) => (int) $p->ses_id === $sid || in_array($p->case_mail_id, $markIds));
        }
        $interested = $pms->where('reply', 'interested');
        $pmDraft = $interested->firstWhere('status', 'draft');
        $pmSent = $interested->firstWhere('status', 'sent');
        $result = $marks->first(fn ($m) => $m->result !== null)?->result;
        $outcome = $marks->first(fn ($m) => $m->outcome !== null)?->outcome;
        $handoff = $marks->first(fn ($m) => $m->mode === CaseSearch::MODE_PARTNER && $m->handoff_at)?->handoff_at;
        $appEvents = $app ? $events->get($app->id, collect()) : collect();
        // 応募の進み具合で「出した」と見る：書類通過より先なら、案内メールの有無にかかわらず。
        // 書類提出だけは、自社が見る案内メールが無いとき（古いデータ）に限る
        $passed = fn (array $st) => $app && (in_array($app->status, $st) || $appEvents->pluck('status')->intersect($st)->isNotEmpty());
        $reached = $passed(CaseBoard::UPPER) || ($marks->isEmpty() && $passed(CaseBoard::SENT));
        $dropped = $app && in_array($app->status, ['rejected', 'withdrawn']);
        $active = $app && !$dropped;

        // 状態は、この順で最初に当たったもの
        if ($pmSent || $result !== null || $outcome !== null || $reached) $state = 'applied';
        elseif ($dropped) $state = 'declined';
        elseif (!$active && ($cm->reply ?? null) === 'declined') $state = 'declined'; // PV へ出す前に、見送りの返事になった
        elseif ($app || $pmDraft || $handoff) $state = 'drafting';
        else $state = ($cm->reply ?? null) === 'question' ? 'question' : 'request';

        [$reason, $by] = $state === 'declined' ? self::declineReason($e, $cm, $dropped ? $app : null, $appEvents) : [null, null];

        // 操作できる立場：受注 SES（自社の今のエンジニア）／パートナー（自社から案内した人）／どちらでもない（管理者は見るだけなので、いつも無し）
        $act = null;
        if ($cm) {
            if ($own && CaseMail::canSend($u, $c) && !($cm->mode === CaseSearch::MODE_PARTNER && !$cm->handoff_at)) $act = 'source';
            elseif (PartnerTrack::canTrack($u, $cm)) $act = 'partner';
        }

        // やり取りは、管理者が企業を選んだときは、その企業の SES に見えるものと同じにする
        $viewer = $u->role === 'admin' && $sid !== null ? (object) ['role' => 'ses', 'ses_id' => $sid] : $u;
        $threads = CaseThread::threadsFor($viewer, (int) $c->id, $e);
        $threadN = $threads->isEmpty() ? 0 : DB::table('case_thread_posts')->whereIn('thread_id', $threads->pluck('id'))->count();
        $questions = $pms->where('reply', 'question')->values();
        $egState = engineer_state($e, null);

        // v0.44.0 上位調整の画面への入口（応募があるとき）と、受注企業・管理者の「伝え忘れ」の印
        $marks44 = [];
        if ($app && ($u->role === 'admin' || (int) ($c->source_ses_id ?? 0) === (int) $sid)) {
            $marks44 = array_values(array_intersect(UpperFlow::flags([(int) $app->id])[(int) $app->id] ?? [], [UpperFlow::FLAG_NOTIFY, UpperFlow::FLAG_RELAY]));
        }

        return (object) [
            'upper_url' => $app ? "/applications/{$app->id}/upper" : null, 'upper_marks' => $marks44,
            'id' => (int) $e->id, 'engineer_id' => (int) $e->id, 'eg_code' => $e->code, 'eg_name' => $e->name, 'own' => $own,
            'eg_state' => $own && in_array($egState, [PARK_ST_LEFT, PARK_ST_SUSPENDED]) ? $egState : null,
            'state' => $state, 'cm' => $cm, 'app' => $app, 'pm_draft' => $pmDraft, 'pm_sent' => $pmSent, 'pm_questions' => $questions,
            'result' => $result, 'outcome' => $outcome, 'handoff_at' => $handoff,
            'reason' => $reason, 'by' => $by, 'history' => $history, 'thread_n' => $threadN,
            'show_history' => $history->contains('reply', 'question') || $questions->isNotEmpty() || $threads->isNotEmpty(),
            'has_thread' => $threads->isNotEmpty(),
            'can_thread' => $threads->isNotEmpty() || CaseThread::canStart($u, $c, $e),
            'can_act' => $act,
        ];
    }

    // 見送りの理由と「本人／担当者」。$app は、見送り・辞退になった応募（無ければ、案内メールの返事から）
    private static function declineReason(object $e, ?object $cm, ?object $app, Collection $events): array
    {
        if (!$app) return [($cm->reply_note ?? '') ?: self::NO_REASON, self::byVia($cm->reply_via ?? null)];
        if ($app->status === 'rejected') {
            return [implode('：', array_filter([$app->reject_reason, $app->reject_note])) ?: self::NO_REASON, '担当者'];
        }
        $ev = $events->where('status', 'withdrawn')->last();
        $who = $ev && $ev->user_id ? DB::table('users')->where('id', $ev->user_id)->first(['role', 'engineer_id']) : null;
        $self = $who && ($who->role === 'eg' || (int) $who->engineer_id === (int) $e->id);
        return [($ev->note ?? '') ?: self::NO_REASON, $self ? '本人' : '担当者'];
    }

    // 返事の記録の仕方から「本人／担当者」
    public static function byVia(?string $via): string
    {
        return in_array($via, ['app', 'link'], true) ? '本人' : '担当者';
    }
}
