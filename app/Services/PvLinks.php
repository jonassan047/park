<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// v0.44.0 プロバイダー（PV）用のリンク。ログインなしで開ける、長い乱数の1回だけのリンク。
// DB にはハッシュだけを置く（平文のトークンは、送るメールの中だけ）。日付の比べは now() を使う（テストで日付を動かせるように）
class PvLinks
{
    const DAYS = 30; // 期限（3択・日程確定は発行から、結果は確定した日から）

    // リンクの種類 => 開ける画面
    const ACTIONS = [
        'reply' => ['interview', 'question', 'decline'],
        'confirm' => ['confirm', 'reoffer', 'decline'],
        'result' => ['result'],
    ];

    const KIND_LABELS = ['reply' => 'ご返事（3択）', 'confirm' => '日程の確定', 'result' => '面談の結果'];

    private static function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    // 期限。$from（確定した日）があれば、その日と今日の遅いほうから数える（送り直したリンクが、すぐ切れないように）
    public static function expiry(?string $from = null): string
    {
        $base = now();
        if ($from) {
            $d = \Illuminate\Support\Carbon::parse(substr($from, 0, 10));
            if ($d->gt($base)) $base = $d;
        }
        return $base->copy()->addDays(self::DAYS)->format('Y-m-d').' 23:59:59';
    }

    // 発行する。同じ案件×エンジニアの、まだ使っていない前のリンクは使えなくする。戻り：[行の id, トークン, 期限]
    // $c：case_id・engineer_id・ses_id と、あれば application_id・interview_id・provider_mail_id・provider_id・issued_by
    public static function issue(string $kind, array $c, ?string $expires = null): array
    {
        self::revoke((int) $c['case_id'], (int) $c['engineer_id']);
        $token = bin2hex(random_bytes(24)); // 48 字
        $expires ??= self::expiry();
        $id = (int) DB::table('pv_links')->insertGetId([
            'token_hash' => hash('sha256', $token), 'kind' => $kind, 'case_id' => $c['case_id'], 'engineer_id' => $c['engineer_id'],
            'application_id' => $c['application_id'] ?? null, 'interview_id' => $c['interview_id'] ?? null, 'provider_mail_id' => $c['provider_mail_id'] ?? null,
            'provider_id' => $c['provider_id'] ?? null, 'ses_id' => $c['ses_id'], 'issued_by' => $c['issued_by'] ?? null,
            'expires_at' => $expires, 'created_at' => self::now(),
        ]);
        return [$id, $token, $expires];
    }

    public static function revoke(int $caseId, int $engineerId): void
    {
        DB::table('pv_links')->where('case_id', $caseId)->where('engineer_id', $engineerId)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => self::now()]);
    }

    public static function find(string $token): ?object
    {
        return DB::table('pv_links')->where('token_hash', hash('sha256', $token))->first();
    }

    // 使った印を付ける。もう使われていれば false
    public static function use(int $id, string $action): bool
    {
        return DB::table('pv_links')->where('id', $id)->whereNull('used_at')->update(['used_at' => self::now(), 'used_action' => $action]) === 1;
    }

    // このリンクで答えられないときの文（答えられるなら null）。呼ぶ側で、ログイン中・トークン・画面の組み合わせは先に確かめる
    public static function blocked(object $link): ?string
    {
        $ses = (string) DB::table('ses_companies')->where('id', $link->ses_id)->value('name');
        if ($link->revoked_at) return 'このリンクは新しいご案内に置き換わりました。最新のメールのリンクからお願いいたします。';
        if ((string) $link->expires_at < self::now()) return "リンクの期限が切れています。お手数ですが、{$ses}の担当者へご連絡ください。";
        if ($link->used_at) return fmt_dt($link->used_at).'にご回答をいただいています。変更があれば担当者へご連絡ください。';
        $closed = 'この件は手続きが終わっています。';
        $app = DB::table('applications')->where('case_id', $link->case_id)->where('engineer_id', $link->engineer_id)->first();
        $case = DB::table('cases')->find($link->case_id);
        if (!$case) return $closed;
        if ($app && in_array($app->status, ['rejected', 'withdrawn'], true)) return $closed;
        if ($link->kind !== 'result' && (($app && $app->status === 'won') || $case->status !== 'open')) return $closed;
        if ($link->kind !== 'reply') {
            $iv = $link->interview_id ? DB::table('interviews')->find($link->interview_id) : null;
            if (!$iv || $iv->stage === 'canceled') return $closed;
            if ($link->kind === 'confirm' && $iv->stage !== 'sent_pv') return $closed;
            if ($link->kind === 'result') {
                if (!in_array($iv->result, ['pending', 'hold'], true) || !$iv->scheduled_at) return $closed;
                $day = substr((string) $iv->scheduled_at, 0, 10);
                if ($day > now()->format('Y-m-d')) return "面談の日（{$day}）以降にご入力ください。";
            }
        }
        return null;
    }

    // 画面に出す文からは、プロバイダー用のリンクを伏せる（担当者や管理者が、プロバイダーの代わりに押せないように）
    public static function hide(string $text): string
    {
        return preg_replace('#https?://\S+/p/[0-9a-f]{48}/[a-z]+#', '（プロバイダー用のリンク）', $text) ?? $text;
    }

    public static function url(string $token, string $action): string
    {
        return url("/p/{$token}/{$action}");
    }

    // メールの本文に付ける文（「▼ご返事はこちらから」。ProviderReply が引用をここで切る）
    public static function block(string $kind, string $token, string $expires): string
    {
        $head = "▼ご返事はこちらから\n";
        $tail = "\n（リンクの期限：".substr($expires, 0, 10).' まで。ご回答は1回だけです）';
        $lines = match ($kind) {
            'reply' => '面談を予定したい：'.self::url($token, 'interview')."\n（候補日と、担当者の同席の要否をお選びいただきます）\n確認事項がある：".self::url($token, 'question')."\n今回は見合わせる：".self::url($token, 'decline'),
            'confirm' => '面談の日程を確定する：'.self::url($token, 'confirm'),
            'result' => '面談の結果を入力する（面談の日以降にお使いいただけます）：'.self::url($token, 'result'),
        };
        return $head.$lines.$tail;
    }
}
