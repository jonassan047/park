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

    // $state：'progress'（進捗）・'ended'（終了）の配列。$owner：'own'（自社が登録）・'group'（それ以外）の配列
    public static function page($u, array $state, array $owner, int $page): array
    {
        $sid = (int) $u->ses_id;
        // 下書きは自社のものだけ（Perms::caseView と同じ）
        $cases = DB::table('cases')->where(fn ($q) => $q->where('status', '!=', 'draft')->orWhere('source_ses_id', $sid))
            ->orderByDesc('id')->get(['id', 'code', 'title', 'required_skills', 'created_at', 'deadline', 'start_date', 'status', 'source_ses_id']);
        $won = DB::table('applications')->where('status', 'won')->get(['case_id', 'ses_id'])->groupBy('case_id');
        $list = $cases->filter(function ($c) use ($sid, $won, $state, $owner) {
            $c->ended = self::ended($c, $won);
            return in_array($c->ended ? 'ended' : 'progress', $state) && in_array((int) $c->source_ses_id === $sid ? 'own' : 'group', $owner);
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

    private static function adminFill($rows, $won): void
    {
        $apps = DB::table('applications')->whereIn('case_id', $rows->pluck('id')->all())->get(['id', 'case_id', 'status']);
        $events = DB::table('application_events')->whereIn('application_id', $apps->pluck('id'))->get(['application_id', 'status'])->groupBy('application_id');
        $reached = fn ($a, array $st) => in_array($a->status, $st) || ($events->get($a->id)?->pluck('status')->intersect($st)->isNotEmpty() ?? false);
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
            $n = $mine->count();
            $c->counted = $n > 0;
            if (!$n) {
                $c->apps = $c->skip = $c->proposed = $c->upper = '';
                continue;
            }
            $c->apps = $n;
            $c->skip = $mine->filter(fn ($a) => in_array($a->status, ['rejected', 'withdrawn']) && !$reached($a, self::SENT))->count();
            $c->proposed = $n - $c->skip;
            $upper = $mine->filter(fn ($a) => $reached($a, self::UPPER))->count();
            $c->upper = ($c->ended && !$mine->contains(fn ($a) => $reached($a, self::SENT))) ? 'ー' : $upper;
        }
    }

    private static function fill($u, $rows, $won): void
    {
        $sid = (int) $u->ses_id;
        $ids = $rows->pluck('id')->all();
        $apps = DB::table('applications')->whereIn('case_id', $ids)->get(['id', 'case_id', 'ses_id', 'status']);
        // 応募ごとの、これまでに通った状態（見送り・辞退になった後も、どこまで進んだかを数える）
        $events = DB::table('application_events')->whereIn('application_id', $apps->pluck('id'))->get(['application_id', 'status'])->groupBy('application_id');
        $reached = fn ($a, array $st) => in_array($a->status, $st) || ($events->get($a->id)?->pluck('status')->intersect($st)->isNotEmpty() ?? false);
        // 自社が「エンジニアを検索」した案件。自社の案件は、案内を配信していれば検索済とする
        $searched = DB::table('case_searches as s')->join('case_search_members as m', 'm.search_id', '=', 's.id')
            ->whereIn('s.case_id', $ids)->where('s.ses_id', $sid)->pluck('s.case_id')->flip();
        $offered = DB::table('case_offers')->whereIn('case_id', $ids)->pluck('case_id')->flip();

        foreach ($rows as $c) {
            $mine = $apps->where('case_id', $c->id);
            $done = isset($searched[$c->id]) || ((int) $c->source_ses_id === $sid && isset($offered[$c->id]));
            $c->search = $done ? 'done' : (!$c->ended && $c->status === 'open' && CaseSearch::canUse($u, $c) ? 'todo' : 'none');

            $w = $won->get($c->id);
            // 受注：自社の成約があれば P、他社だけなら G、成約なしで募集を終えていれば 失
            $c->result = $w ? ($w->contains(fn ($x) => (int) $x->ses_id === $sid) ? 'P' : 'G') : ($c->ended ? '失' : '');

            $n = $mine->count();
            $c->counted = $n > 0;
            if (!$n) {
                $c->p = $c->g = $c->skip = $c->proposed = $c->upper = '';
                continue;
            }
            $p = $mine->filter(fn ($a) => (int) $a->ses_id === $sid)->count();
            // 見送：プロバイダーへ出す前に、見送り・辞退になったもの
            $skip = $mine->filter(fn ($a) => in_array($a->status, ['rejected', 'withdrawn']) && !$reached($a, self::SENT))->count();
            $upper = $mine->filter(fn ($a) => $reached($a, self::UPPER))->count();
            $c->p = ($p === 0 && $c->search === 'none') ? 'ー' : $p;
            $c->g = $n - $p;
            $c->skip = $skip;
            $c->proposed = $n - $skip;
            // 一度もプロバイダーへ出せずに、結果が出た案件は「ー」
            $c->upper = ($c->ended && !$mine->contains(fn ($a) => $reached($a, self::SENT))) ? 'ー' : $upper;
        }
    }
}
