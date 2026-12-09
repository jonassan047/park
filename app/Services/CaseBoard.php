<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// v0.26.0 SES のダッシュボードの「案件一覧」（2026-11-30 TEZZO の 261130_ダッシュボード.xlsx）。
// 案件ごとの進み具合を数える。他社の分は件数と「G」だけで、企業名・人の名前は出さない
class CaseBoard
{
    const PER_PAGE = 10;
    // プロバイダーへ出した（提出済み以上）・上位に通った（書類通過以上）の状態
    const SENT = ['submitted', 'doc_passed', 'interview', 'interviewed', 'won'];
    const UPPER = ['doc_passed', 'interview', 'interviewed', 'won'];

    // 終了は、結果が確定した案件（受注か失注）。取り込んだ案件は、確定するまで進捗（2026-11-30 TEZZO）。$won は、受注のある案件の id がキー
    public static function ended(object $c, $won): bool
    {
        return isset($won[$c->id]) || in_array($c->status, ['filled', 'closed']);
    }

    // v0.39.0 新規案件：募集中で終了しておらず、貴社がまだ提案メールを送っていない案件（phase が search）。
    // 自社の案件と、紹介の依頼が届いて自社がまだ送っていない他社の案件。$c->phase と $c->ended を先に入れておく
    public static function isNew(object $c): bool
    {
        return ($c->phase ?? null) === 'search' && $c->status === 'open' && empty($c->ended);
    }

    // 受注のある応募（案件の id ごと）。受注企業ではない案件は、担当者が合格を伝える前の分を数えない（v0.44.0）
    private static function wonFor(int $sid): \Illuminate\Support\Collection
    {
        return DB::table('applications')->where('status', 'won')->whereNotIn('id', UpperFlow::hiddenWonIds($sid))->get(['case_id', 'ses_id'])->groupBy('case_id');
    }

    // v0.39.0 提案メールを送ったあとの行き先：ダッシュボードの案件一覧と同じ範囲・同じ並びで、最初の新規案件（$exceptId は除く）
    public static function nextNew($u, int $exceptId): ?object
    {
        $sid = (int) $u->ses_id;
        $cases = DB::table('cases')->where('id', '!=', $exceptId)->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhere('source_ses_id', $sid))
            ->where('status', 'open')->orderByDesc('id')->get(['id', 'code', 'title', 'status', 'source_ses_id']);
        $won = self::wonFor($sid);
        $asked = DB::table('case_search_staff')->where('partner_ses_id', $sid)->whereNotNull('sent_at')->pluck('case_id')->flip();
        foreach ($cases as $c) {
            if ((int) $c->source_ses_id !== $sid && !isset($asked[$c->id])) continue;
            $c->ended = self::ended($c, $won);
            if ($c->ended) continue;
            $c->phase = CaseSearch::openPhase($u, $c);
            if (self::isNew($c)) return $c;
        }
        return null;
    }

    // $state：'progress'（進捗）・'ended'（終了）の配列。$owner：'own'（自社が登録）・'group'（それ以外）の配列
    public static function page($u, array $state, array $owner, int $page): array
    {
        $sid = (int) $u->ses_id;
        // 下書きは自社のものだけ（Perms::caseView と同じ）
        $cases = DB::table('cases')->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhere('source_ses_id', $sid))
            ->orderByDesc('id')->get(['id', 'code', 'title', 'required_skills', 'created_at', 'deadline', 'start_date', 'status', 'source_ses_id']);
        $won = self::wonFor($sid);
        // v0.38.10 他社の案件は、自社に紹介の依頼が届いたものだけ出す。届く前は行ごと出さない（01_Rules/ダッシュボードの表示.md の3章 No.3、2026-12-05 TEZZO）
        $asked = DB::table('case_search_staff')->where('partner_ses_id', $sid)->whereNotNull('sent_at')->pluck('case_id')->flip();
        $list = $cases->filter(function ($c) use ($sid, $won, $state, $owner, $asked) {
            $c->ended = self::ended($c, $won);
            $own = (int) $c->source_ses_id === $sid;
            if (!$own && !isset($asked[$c->id])) return false;
            return in_array($c->ended ? 'ended' : 'progress', $state) && in_array($own ? 'own' : 'group', $owner);
        })->values();
        $total = $list->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = $list->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();
        self::fill($u, $rows, $won);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    // v0.35.0 管理者のダッシュボードの「案件一覧」。全社の分を数える（下書きも出す）。
    // $ses：受注 SES で絞る企業の id（null は全部）
    public static function adminPage(array $state, ?int $ses, int $page): array
    {
        $cases = DB::table('cases')->when($ses !== null, fn ($q) => $q->where('source_ses_id', $ses))
            ->orderByDesc('id')->get(['id', 'code', 'title', 'required_skills', 'created_at', 'deadline', 'start_date', 'status', 'source_ses_id']);
        $won = DB::table('applications')->where('status', 'won')->get(['case_id', 'ses_id'])->groupBy('case_id');
        $list = $cases->filter(function ($c) use ($won, $state) {
            $c->ended = self::ended($c, $won);
            return in_array($c->ended ? 'ended' : 'progress', $state);
        })->values();
        $total = $list->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = $list->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();
        self::adminFill($rows, $won);
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    // プロバイダーへ「応募したい」の提案メールを送ったエンジニア（案件の id => エンジニアの id の一覧）。
    // 提案メールを送っただけでは応募の記録（applications）はできないので、ここからも数える（v0.43.2）
    private static function sentProposals(array $caseIds): \Illuminate\Support\Collection
    {
        return DB::table('provider_mails')->whereIn('case_id', $caseIds)->where('status', 'sent')->where('reply', 'interested')
            ->whereNotNull('engineer_id')->get(['case_id', 'engineer_id'])->groupBy('case_id')
            ->map(fn ($rows) => $rows->pluck('engineer_id')->unique()->values());
    }

    private static function adminFill($rows, $won): void
    {
        $apps = DB::table('applications')->whereIn('case_id', $rows->pluck('id')->all())->get(['id', 'case_id', 'engineer_id', 'status']);
        $events = DB::table('application_events')->whereIn('application_id', $apps->pluck('id'))->get(['application_id', 'status'])->groupBy('application_id');
        $reached = fn ($a, array $st) => in_array($a->status, $st) || ($events->get($a->id)?->pluck('status')->intersect($st)->isNotEmpty() ?? false);
        $sent = self::sentProposals($rows->pluck('id')->all());
        // 受注SES の列と、成約した SES の列に出す企業
        $sesIds = $rows->pluck('source_ses_id')->merge($rows->flatMap(fn ($c) => $won->get($c->id)?->pluck('ses_id') ?? []))->filter()->unique()->values()->all();
        $names = DB::table('ses_companies')->whereIn('id', $sesIds)->get(['id', 'code', 'name'])->keyBy('id');

        foreach ($rows as $c) {
            $c->source = $c->source_ses_id ? $names->get($c->source_ses_id) : null;
            $w = $won->get($c->id);
            // 受注：成約した SES（複数なら並べる）。成約なしで終了は「失」
            $c->winners = $w ? $w->pluck('ses_id')->unique()->map(fn ($id) => $names->get($id))->filter()->values() : collect();
            $c->lost = !$w && $c->ended;

            $mine = $apps->where('case_id', $c->id);
            // プロバイダーへ提案メールを送っただけで、応募の記録がまだ無い人も、応募・提案に数える
            $sentEg = $sent->get($c->id, collect());
            $mailOnly = $sentEg->diff($mine->pluck('engineer_id'))->count();
            $n = $mine->count() + $mailOnly;
            $c->counted = $n > 0;
            if (!$n) {
                $c->apps = $c->skip = $c->proposed = $c->upper = '';
                continue;
            }
            $c->apps = $n;
            $c->skip = $mine->filter(fn ($a) => in_array($a->status, ['rejected', 'withdrawn']) && !$reached($a, self::SENT) && !$sentEg->contains($a->engineer_id))->count();
            $c->proposed = $n - $c->skip;
            $upper = $mine->filter(fn ($a) => $reached($a, self::UPPER))->count();
            $c->upper = ($c->ended && $sentEg->isEmpty() && !$mine->contains(fn ($a) => $reached($a, self::SENT))) ? 'ー' : $upper;
        }
    }

    private static function fill($u, $rows, $won): void
    {
        $sid = (int) $u->ses_id;
        $ids = $rows->pluck('id')->all();
        $apps = DB::table('applications')->whereIn('case_id', $ids)->get(['id', 'case_id', 'engineer_id', 'ses_id', 'status']);
        // 応募ごとの、これまでに通った状態（見送り・辞退になった後も、どこまで進んだかを数える）
        $events = DB::table('application_events')->whereIn('application_id', $apps->pluck('id'))->get(['application_id', 'status'])->groupBy('application_id');
        $reached = fn ($a, array $st) => in_array($a->status, $st) || ($events->get($a->id)?->pluck('status')->intersect($st)->isNotEmpty() ?? false);
        // 自社が「エンジニアを検索」した案件。自社の案件は、案内を配信していれば検索済とする
        $searched = DB::table('case_searches as s')->join('case_search_members as m', 'm.search_id', '=', 's.id')
            ->whereIn('s.case_id', $ids)->where('s.ses_id', $sid)->pluck('s.case_id')->flip();
        $offered = DB::table('case_offers')->whereIn('case_id', $ids)->pluck('case_id')->flip();
        // v0.38.4 案内メール（エンジニアごと）と紹介の依頼（他社の担当者ごと）も P提・G提に数える（2026-12-05 TEZZO「案内メールで増やす」）。
        // 宛先のエンジニアの所属で P（自社）か G（他社）かを分ける。名前は持たず、数だけ
        $mails = DB::table('case_mails as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->whereIn('m.case_id', $ids)
            ->orderByDesc('m.id')->get(['m.case_id', 'm.engineer_id', 'm.reply', 'e.ses_id'])->groupBy('case_id'); // 同じ人に2通あれば、新しい1通の返事を使う
        // 案件の画面からの配信（メールでなくお知らせで届く）も、届いた案件（case_offers）で数える
        $offers = DB::table('case_offers as o')->join('engineers as e', 'e.id', '=', 'o.engineer_id')->whereIn('o.case_id', $ids)
            ->get(['o.case_id', 'o.engineer_id', 'o.status', 'e.ses_id'])->groupBy('case_id');
        $asks = DB::table('case_search_staff')->whereIn('case_id', $ids)->whereNotNull('sent_at')
            ->get(['case_id', 'partner_ses_id', 'declined_at'])->groupBy('case_id');
        $sent = self::sentProposals($ids);

        foreach ($rows as $c) {
            $mine = $apps->where('case_id', $c->id);
            $c->phase = CaseSearch::openPhase($u, $c); // v0.38.8「開く」の画面（'none' は開くを出さない）
            $c->is_new = self::isNew($c); // v0.39.0 新規案件の印
            $done = isset($searched[$c->id]) || ((int) $c->source_ses_id === $sid && isset($offered[$c->id]));
            $c->search = $done ? 'done' : (!$c->ended && $c->status === 'open' && CaseSearch::canUse($u, $c) ? 'todo' : 'none');

            $w = $won->get($c->id);
            // 受注：自社の成約があれば P、他社だけなら G、成約なしで募集を終えていれば 失
            $c->result = $w ? ($w->contains(fn ($x) => (int) $x->ses_id === $sid) ? 'P' : 'G') : ($c->ended ? '失' : '');

            // 提案の相手を1人（1社）1件で数える。応募 → 案内メール → 紹介の依頼の順に見て、先に数えた相手は重ねない。
            // ses：その相手の企業。own：自社か。skip：見送（プロバイダーへ出す前に見送り・辞退。案内をエンジニアが見送った・依頼を担当者が辞退した も含む）
            $who = [];
            foreach ($mine as $a) {
                $who[$a->engineer_id ? 'e'.$a->engineer_id : 'a'.$a->id] = ['ses' => (int) $a->ses_id,
                    'skip' => in_array($a->status, ['rejected', 'withdrawn']) && !$reached($a, self::SENT)];
            }
            foreach ($mails->get($c->id, collect()) as $m) {
                $who['e'.$m->engineer_id] ??= ['ses' => (int) $m->ses_id, 'skip' => $m->reply === 'declined'];
            }
            foreach ($offers->get($c->id, collect()) as $o) {
                $k = 'e'.$o->engineer_id;
                if (!isset($who[$k])) $who[$k] = ['ses' => (int) $o->ses_id, 'skip' => $o->status === 'declined'];
                // 応募になっていない相手で、画面から見送った人も見送に入れる
                elseif ($o->status === 'declined' && !$mine->contains('engineer_id', $o->engineer_id)) $who[$k]['skip'] = true;
            }
            // 紹介の依頼は、その企業のエンジニアがまだ数に入っていないときだけ（紹介されて応募になったら、そちらで数える）
            // 同じ企業の担当者2人に頼んでも1社1件。見送は、その企業への依頼が全部辞退のときだけ
            $sesIn = array_flip(array_column($who, 'ses'));
            foreach ($asks->get($c->id, collect())->groupBy('partner_ses_id') as $pid => $sts) {
                if (isset($sesIn[(int) $pid])) continue;
                $who['s'.$pid] = ['ses' => (int) $pid, 'skip' => $sts->every(fn ($st) => $st->declined_at !== null)];
            }

            // プロバイダーへ提案メールを送った人は、見送ではない
            $sentEg = $sent->get($c->id, collect());
            foreach ($sentEg as $eid) {
                if (isset($who['e'.$eid])) $who['e'.$eid]['skip'] = false;
            }

            $n = count($who);
            $c->counted = $n > 0;
            if (!$n) {
                $c->p = $c->g = $c->skip = $c->proposed = $c->upper = '';
                continue;
            }
            $p = count(array_filter($who, fn ($x) => $x['ses'] === $sid));
            $skip = count(array_filter($who, fn ($x) => $x['skip']));
            $upper = $mine->filter(fn ($a) => $reached($a, self::UPPER))->count();
            $c->p = ($p === 0 && $c->search === 'none') ? 'ー' : $p;
            $c->g = $n - $p;
            $c->skip = $skip;
            // 提案：プロバイダーへ提案メールを送った人と、プロバイダーへ出す応募の数（見送り・辞退を除く）。同じ人は1件。案内・依頼だけの相手は数えない
            $live = $mine->reject(fn ($a) => in_array($a->status, ['rejected', 'withdrawn']) && !$reached($a, self::SENT) && !$sentEg->contains($a->engineer_id));
            $c->proposed = $live->count() + $sentEg->diff($mine->pluck('engineer_id'))->count();
            // 一度もプロバイダーへ出せずに、結果が出た案件は「ー」
            $c->upper = ($c->ended && $sentEg->isEmpty() && !$mine->contains(fn ($a) => $reached($a, self::SENT))) ? 'ー' : $upper;
        }
    }
}
