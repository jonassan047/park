<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.27.0 SES・担当者の「エンジニア応募状況一覧」（2026-11-30 TEZZO の 261130_EG選考.xlsx）。
// 案件ごとに、自社のエンジニアの返事と応募を並べる。他社のエンジニアは、読む段階（SQL の条件）で外す。金額の列は読まない
// v0.35.0 管理者も同じ表を見る。$sid は見る範囲：省略（OWN）は見ている人の企業、null は全社（管理者だけ）、数字はその企業
// v0.46.0 SES の画面は、エンジニア・担当者へ送った時点で出す（2026-12-11 TEZZO）。返事待ちの行と、担当者への紹介の依頼の行。管理者の表は変えない。
// 紹介の依頼を送った側には、相手の返事・辞退・エンジニアを読まない（01_Rules/グループの見え方.md）
class ApplyBoard
{
    const PER_PAGE = 10;
    const OWN = -1; // $sid を省略したとき（見ている人の企業）
    // この画面だけの呼び名（ほかの画面の CaseMail::REPLIES は変えない）
    const LABELS = ['waiting' => '返事待ち', 'request' => '応募依頼', 'question' => '問合せ', 'drafting' => '応募作成', 'applied' => '応募', 'declined' => '見送り'];
    const TONES = ['waiting' => 'mute', 'request' => 'info', 'question' => 'info', 'drafting' => 'info', 'applied' => 'ok', 'declined' => 'mute'];
    // 担当者の行の向き：貴社が送った紹介の依頼／貴社に届いた紹介の依頼
    const ASK_SENT = 'sent';
    const ASK_RECEIVED = 'received';
    const REPLY_LABELS = ['interested' => '応募依頼', 'question' => '問合せ', 'declined' => '見送り', 'none' => '返事なし'];
    const NO_REASON = '理由の記録なし';

    // $state：'progress'（進捗）・'ended'（終了）の配列
    public static function page($u, array $state, int $page, ?int $sid = self::OWN): array
    {
        $sid = self::scope($u, $sid);
        $ids = self::caseIds($sid, $u->role === 'ses');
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
        if (!in_array($caseId, array_map('intval', self::caseIds($sid, $u->role === 'ses')), true)) return null;
        $c = self::cases($sid, [$caseId])->first();
        if (!$c) return null;
        $c->ended = CaseBoard::ended($c, self::wonCases($u, $sid, [$caseId]));
        self::fill($u, collect([$c]), $sid);
        $g = $c->egs->firstWhere('engineer_id', $egId);
        return $g ? ['case' => $c, 'eg' => $g] : null;
    }

    // 受注のある案件（案件の id がキー）。企業の画面は、ダッシュボードと同じ数え方（自社の成約と、振った先の契約だけ。v0.45.1）。
    // ほかの企業の成約では、受注企業の案件を終了にしない。全社を見る管理者は、成約のある案件すべて
    private static function wonCases($u, ?int $sid, array $caseIds): Collection
    {
        if ($sid === null) return DB::table('applications')->where('status', 'won')->whereIn('case_id', $caseIds)->pluck('case_id')->flip();
        return CaseBoard::wonFor($sid);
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

    // 自社のエンジニアの返事がある案内と、自社の応募がある案件。
    // $sent（SES の画面。v0.46.0）：返事の無い案内・配信と、紹介の依頼（送った分・届いた分）がある案件も
    private static function caseIds(?int $sid, bool $sent = false): array
    {
        $ids = self::mails($sid, $sent)->pluck('m.case_id')
            ->merge(DB::table('applications')->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))->pluck('case_id'));
        if ($sent) {
            $ids = $ids->merge(self::offers($sid)->pluck('o.case_id'))
                ->merge(self::asksSent($sid)->pluck('case_id'))
                ->merge(self::asksReceived($sid)->pluck('case_id'));
        }
        return $ids->unique()->values()->all();
    }

    // その中で読める案件（下書きは自社のものだけ。CaseBoard と同じ。全社を見る管理者は全部）
    private static function cases(?int $sid, array $ids): Collection
    {
        return DB::table('cases')->whereIn('id', $ids)
            ->when($sid !== null, fn ($q) => $q->where(fn ($w) => $w->where('status', '!=', 'draft')->orWhere('source_ses_id', $sid)))
            ->orderByDesc('id')->get(['id', 'code', 'title', 'required_skills', 'created_at', 'deadline', 'start_date', 'status', 'source_ses_id']);
    }

    // 自社のエンジニアの、返事がある案内メール。今の所属が自社で、自社が送ったもの・送り主が空のもの・グループの案内だけ
    // （前の所属の企業が送った自社ルートの案内は出さない）。全社のときは、返事がある案内の全部。
    // $waiting：返事の無い案内も入れる（SES の画面。v0.46.0）
    private static function mails(?int $sid, bool $waiting = false)
    {
        $q = DB::table('case_mails as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->when(!$waiting, fn ($q) => $q->where('m.reply', '!=', 'none'));
        if ($sid === null) return $q;
        return $q->where('e.ses_id', $sid)->where(fn ($w) => $w->where('m.ses_id', $sid)->orWhereNull('m.ses_id')->orWhere('m.route', 'group'));
    }

    // 案件の画面からの配信だけの組（案内メールが無いもの）。自社の今のエンジニアの分で、前の所属の企業の人が配信したものは出さない
    private static function offers(int $sid)
    {
        return DB::table('case_offers as o')->join('engineers as e', 'e.id', '=', 'o.engineer_id')->leftJoin('users as us', 'us.id', '=', 'o.sent_by')
            ->where('e.ses_id', $sid)
            ->where(fn ($w) => $w->whereNull('us.ses_id')->orWhere('us.ses_id', $sid)->orWhere('us.role', 'admin'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('case_mails as cm')->whereColumn('cm.case_id', 'o.case_id')->whereColumn('cm.engineer_id', 'o.engineer_id'));
    }

    // 自社が他社の担当者へ送った紹介の依頼。読む列は呼ぶ側で絞る（相手の辞退・エンジニアの列は読まない）
    private static function asksSent(int $sid)
    {
        return DB::table('case_search_staff')->where('ses_id', $sid)->where('partner_ses_id', '!=', $sid)->whereNotNull('sent_at');
    }

    // 自社の担当者に届いた紹介の依頼（辞退したものも含む）
    private static function asksReceived(int $sid)
    {
        return DB::table('case_search_staff')->where('partner_ses_id', $sid)->whereNotNull('sent_at');
    }

    // この案件に、一覧から追加できるか。eg：エンジニア（受注企業と、紹介の依頼を受けて辞退していない企業）。staff：他社の担当者（受注企業だけ）。
    // 一覧のボタンと、押したときの確かめの両方で使う。$won は CaseBoard::wonFor() の結果（まとめて読んであるとき）
    public static function canAdd($u, object $c, ?Collection $won = null): array
    {
        $ok = $u->role === 'ses' && $c->status === 'open'
            && !CaseBoard::ended($c, $won ?? CaseBoard::wonFor((int) $u->ses_id))
            && CaseSearch::canUse($u, $c);
        return ['eg' => $ok, 'staff' => $ok && CaseMail::canSend($u, $c)];
    }

    // そのページの案件に、エンジニアの行と件数を付ける
    private static function fill($u, Collection $rows, ?int $sid): void
    {
        $ids = $rows->pluck('id')->all();
        $key = fn ($r) => $r->case_id.'-'.$r->engineer_id;

        $sent = $u->role === 'ses'; // v0.46.0 送った時点で出すのは SES の画面だけ

        // 案件×エンジニアごとの代表の案内：返事のあるもの → 自社が送った新しい1通 → 新しい1通
        $mails = self::mails($sid, $sent)->whereIn('m.case_id', $ids)
            ->get(['m.id', 'm.case_id', 'm.engineer_id', 'm.ses_id', 'm.mode', 'm.reply', 'm.reply_note', 'm.reply_via', 'm.handoff_at',
                'm.confirm_items', 'm.price_text', 'm.check_required_at', 'm.check_question_at', 'm.check_other_at', 'm.check_by', 'm.check_note']) // v0.39.0 精査の欄が使う列
            ->sortBy(fn ($m) => [$m->reply === 'none' ? 1 : 0, $sid === null || (int) $m->ses_id === $sid ? 0 : 1, -$m->id])->groupBy($key)->map->first();
        $apps = DB::table('applications')->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))->whereIn('case_id', $ids)
            ->get(['id', 'code', 'case_id', 'engineer_id', 'ses_id', 'status', 'reject_reason', 'reject_note'])->keyBy($key);

        $offers = $sent ? self::offers($sid)->whereIn('o.case_id', $ids)->get(['o.case_id', 'o.engineer_id', 'o.status', 'o.decline_reason'])->keyBy($key) : collect();

        $egIds = $mails->pluck('engineer_id')->merge($apps->pluck('engineer_id'))->merge($offers->pluck('engineer_id'))->unique()->values()->all();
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
        // v0.60.0 書類の修正の依頼：見ている企業の分だけ（管理者の全社は全部）。新しい順
        $fixes = DB::table('doc_fix_requests')->whereIn('case_id', $ids)->whereIn('engineer_id', $egIds)->when($sid !== null, fn ($q) => $q->where('ses_id', $sid))
            ->orderByDesc('id')->get(['id', 'case_id', 'engineer_id', 'ses_id', 'status', 'provider_mail_id'])->groupBy($key);

        // 管理者の表の「SES企業」の列の企業（応募があれば応募の企業、無ければエンジニアの今の所属）。SES の画面では読まない
        $companies = $u->role === 'admin'
            ? DB::table('ses_companies')->whereIn('id', $apps->pluck('ses_id')->merge($engs->pluck('ses_id'))->filter()->unique()->values()->all())->get(['id', 'code', 'name'])->keyBy('id')
            : collect();

        $asks = $sent ? self::staffAsks($sid, $ids) : collect();
        $won = $sent ? CaseBoard::wonFor($sid) : null;

        foreach ($rows as $c) {
            $pairs = $mails->where('case_id', $c->id)->pluck('engineer_id')->merge($apps->where('case_id', $c->id)->pluck('engineer_id'))
                ->merge($offers->where('case_id', $c->id)->pluck('engineer_id'))->unique();
            $egs = collect();
            foreach ($pairs as $eid) {
                $e = $engs->get($eid);
                if (!$e) continue;
                $k = $c->id.'-'.$eid;
                $app = $apps->get($k);
                $row = self::row($u, $sid, $c, $e, $mails->get($k), $offers->get($k), $app, $allMails->get($k, collect()), $pms->get($k, collect()), $events, $history->get($k, collect()));
                $row->answers = ($row->cm->reply ?? null) === 'interested' ? ($answers[$k] ?? null) : null; // 今の返事が「応募したい」のときだけ。それ以外は返事と要点に戻す
                // 書類の状態：開いている依頼があればそれ、無ければ最後の依頼
                $fs = $fixes->get($k, collect());
                $row->doc_fix = $fs->first(fn ($f) => in_array($f->status, DocFix::OPEN, true)) ?? $fs->first();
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
            $c->staff = $asks->get($c->id, collect());
            // 提案＝送った相手の数：エンジニアの行の全部（返事待ちも）と、貴社が送った担当者の行。届いた依頼の行は数えない
            $c->n_total = $c->egs->count() + $c->staff->where('side', self::ASK_SENT)->count();
            // v0.46.1 SES の画面は、ダッシュボードと同じ P提／G提 に分けて出す（2026-12-11 TEZZO）。
            // P提＝自社のエンジニアの行の数。G提＝紹介の依頼を送った企業の数（1社1件）。ほかの企業の案件は空欄
            $c->n_p = $c->egs->count();
            $c->n_g = $sent && (int) $c->source_ses_id === $sid ? $c->staff->where('side', self::ASK_SENT)->unique('company_id')->count() : '';
            $can = $sent ? self::canAdd($u, $c, $won) : ['eg' => false, 'staff' => false];
            $c->can_add_eg = $can['eg'];
            $c->can_add_staff = $can['staff'];
        }
    }

    // 担当者の行（案件の id => 行の一覧。送った日の順）。
    // 送った側に出すのは、相手の企業・担当者・送った日だけ（辞退・エンジニアの列は SELECT に入れない）。
    // 受けた側に出すのは、受けた自社の担当者・依頼元の企業と送った人・届いた日・自社の辞退（金額と本文は読まない）
    private static function staffAsks(int $sid, array $caseIds): Collection
    {
        $out = self::asksSent($sid)->whereIn('case_id', $caseIds)->get(['id', 'case_id', 'partner_ses_id', 'staff_user_id', 'sent_at'])
            ->each(function ($t) {
                $t->side = self::ASK_SENT;
                $t->company_id = $t->partner_ses_id;
                $t->sender_id = null;
                $t->declined = false;
                $t->url = "/case-referrals/{$t->id}/sent";
            });
        $in = self::asksReceived($sid)->whereIn('case_id', $caseIds)->get(['id', 'case_id', 'ses_id', 'staff_user_id', 'sent_by', 'sent_at', 'declined_at'])
            ->each(function ($t) {
                $t->side = self::ASK_RECEIVED;
                $t->company_id = $t->ses_id;
                $t->sender_id = $t->sent_by;
                $t->declined = $t->declined_at !== null;
                $t->url = "/cases/{$t->case_id}#referral";
            });
        $all = $out->concat($in);
        if ($all->isEmpty()) return collect();
        $companies = DB::table('ses_companies')->whereIn('id', $all->pluck('company_id')->filter()->unique()->values()->all())->get(['id', 'code', 'name'])->keyBy('id');
        $users = DB::table('users')->whereIn('id', $all->pluck('staff_user_id')->merge($all->pluck('sender_id'))->filter()->unique()->values()->all())->get(['id', 'staff_code', 'name'])->keyBy('id');
        foreach ($all as $t) {
            $t->company_code = $companies->get($t->company_id)?->code;
            $t->company_name = $companies->get($t->company_id)?->name;
            $t->staff_code = $users->get($t->staff_user_id)?->staff_code;
            $t->staff_name = $users->get($t->staff_user_id)?->name;
            $t->sender_code = $users->get($t->sender_id)?->staff_code;
            $t->sender_name = $users->get($t->sender_id)?->name;
        }
        return $all->sortBy(fn ($t) => [$t->sent_at, $t->id])->values()->groupBy('case_id');
    }

    // 1人分の行。$offer は、案内メールが無く配信だけの組の配信（SES の画面だけ）
    private static function row($u, ?int $sid, object $c, object $e, ?object $cm, ?object $offer, ?object $app, Collection $all, Collection $pms, Collection $events, Collection $history): object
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
        $handoff = null; // v0.45.1 「提案の依頼」は無くなった（過去の印は、別の画面に履歴として出す）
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
        elseif (!$cm && $offer) $state = $offer->status === 'declined' ? 'declined' : 'waiting'; // 配信だけの組
        elseif (($cm->reply ?? null) === 'none') $state = 'waiting'; // 案内を送って、返事がまだ
        else $state = ($cm->reply ?? null) === 'question' ? 'question' : 'request';

        if ($state !== 'declined') [$reason, $by] = [null, null];
        elseif (!$cm && !$dropped && $offer) [$reason, $by] = [$offer->decline_reason ?: self::NO_REASON, 'エンジニア']; // 配信の見送りはエンジニア
        else [$reason, $by] = self::declineReason($e, $cm, $dropped ? $app : null, $appEvents);

        // 操作できる立場：担当企業（自社の今のエンジニア。案件を振られた企業も同じ。v0.45.1）／それ以外（管理者は見るだけなので、いつも無し）
        $act = null;
        if ($cm && $own && $u->role === 'ses') $act = 'source';

        // やり取りは、管理者が企業を選んだときは、その企業の SES に見えるものと同じにする
        $viewer = $u->role === 'admin' && $sid !== null ? (object) ['role' => 'ses', 'ses_id' => $sid] : $u;
        $threads = CaseThread::threadsFor($viewer, (int) $c->id, $e);
        $threadN = $threads->isEmpty() ? 0 : DB::table('case_thread_posts')->whereIn('thread_id', $threads->pluck('id'))->count();
        $questions = $pms->where('reply', 'question')->values();
        $egState = engineer_state($e, null);

        // v0.44.0 上位調整の画面への入口（応募があるとき）と、担当企業・管理者の「伝え忘れ」の印
        $marks44 = [];
        if ($app && ($u->role === 'admin' || $own)) {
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
        return [($ev->note ?? '') ?: self::NO_REASON, $self ? 'エンジニア' : '担当者'];
    }

    // 返事の記録の仕方から「本人／担当者」
    public static function byVia(?string $via): string
    {
        return in_array($via, ['app', 'link'], true) ? 'エンジニア' : '担当者';
    }
}
