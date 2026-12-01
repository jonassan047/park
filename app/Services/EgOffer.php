<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.36.0 エンジニアの「案件」（届いた案内）で、応募・見送りができるかの判定。一覧・画面・送信で同じものを使う
class EgOffer
{
    const DECLINE_REASONS = ['スキルが合わない', '金額が合わない', '時期が合わない', '場所・働き方が合わない', '内容に興味がない', 'その他'];
    const CLOSED = 'この案件は募集を終えました。';
    const DECLINED = '見送り済みです。';

    // 自分に届いた案内（無ければ null）
    public static function offer(int $caseId, int $eid): ?object
    {
        return DB::table('case_offers')->where('case_id', $caseId)->where('engineer_id', $eid)->first();
    }

    // 自分の応募（無ければ null）
    public static function application(int $caseId, int $eid): ?object
    {
        return DB::table('applications')->where('case_id', $caseId)->where('engineer_id', $eid)->first();
    }

    // 応募できない理由（できるなら null）。本人の状態の文は Workflow::apply と同じ
    public static function applyWhy(object $c, object $e, ?object $offer, ?object $app): ?string
    {
        if ($app) return '応募済みです。上位調整で状況を見られます。';
        if ($offer && $offer->status === 'declined') return self::DECLINED;
        if ($c->status !== 'open') return self::CLOSED;
        if ($e->status === 'left') return 'このエンジニアは退会済みのため、応募できません。';
        if ($e->suspended_at) return 'このエンジニアは停止中のため、応募できません。';
        if (!$e->registered_at) return 'このエンジニアは、本登録がまだ済んでいないため、応募できません。';
        if (!$e->self_confirmed_at) return 'ホームの『登録の内容の確認』を済ませてから応募してください。';
        return null;
    }

    // 見送れない理由（できるなら null）
    public static function declineWhy(object $c, ?object $offer, ?object $app): ?string
    {
        if ($app) return '応募済みです。やめるときは応募の画面の『取り下げ』から。';
        if ($offer && $offer->status === 'declined') return self::DECLINED;
        if ($c->status !== 'open') return self::CLOSED;
        return null;
    }

    // 一覧の行ごとの理由。$offers の各行は case_id・status（案内の状態）・case_status を持つ。[案件 id => ['apply' => 理由, 'decline' => 理由]]
    public static function forList(int $eid, Collection $offers): array
    {
        $e = DB::table('engineers')->find($eid);
        $apps = DB::table('applications')->where('engineer_id', $eid)->whereIn('case_id', $offers->pluck('case_id')->all())->get(['id', 'case_id'])->keyBy('case_id');
        $out = [];
        foreach ($offers as $o) {
            $c = (object) ['status' => $o->case_status];
            $app = $apps->get($o->case_id);
            $out[$o->case_id] = ['apply' => self::applyWhy($c, $e, $o, $app), 'decline' => self::declineWhy($c, $o, $app)];
        }
        return $out;
    }
}
