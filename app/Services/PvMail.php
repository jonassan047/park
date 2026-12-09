<?php

namespace App\Services;

use App\Services\Notifier as N;
use Illuminate\Support\Facades\DB;

// v0.44.0 プロバイダーあてのメール（PARK の名前を出さない）。差出人の名前・返信先・お問い合わせ番号は、提案メールと同じ決め方
class PvMail
{
    const NO_PROVIDER = '案件にプロバイダーが付いていないか、メールアドレスが正しくありません。案件の編集でプロバイダーを選んでから送ってください。';

    // 送れる相手（案件のプロバイダー）。アドレスが正しくなければ null
    public static function provider(object $case): ?object
    {
        $pv = !empty($case->provider_id) ? DB::table('providers')->find($case->provider_id) : null;
        return $pv && filter_var((string) $pv->email, FILTER_VALIDATE_EMAIL) ? $pv : null;
    }

    // 行を作るだけ（送るのは commit のあとの deliver）。送れない相手なら null
    // $staff：差出人にする受注 SES の担当者
    public static function queue(object $case, int $engineerId, int $sesId, ?object $staff, string $kind, string $subject, string $main): ?int
    {
        $pv = self::provider($case);
        if (!$pv) return null;
        $sesName = (string) DB::table('ses_companies')->where('id', $sesId)->value('name');

        // 提案メールと同じ番号を使う。無ければ新しく作る
        $pm = DB::table('provider_mails')->where('case_id', $case->id)->where('engineer_id', $engineerId)->where('status', 'sent')->whereNotNull('reply_token_id')->orderByDesc('id')->first();
        $token = $pm ? (string) DB::table('reply_tokens')->where('id', $pm->reply_token_id)->value('token') : '';
        if ($token === '') [, $token] = ReplyTokens::issue(ReplyTokens::KIND_PROVIDER, (int) $case->id, $sesId, $engineerId, Inbound::enabled());

        $email = (string) ($staff->email ?? '');
        $replyTo = Inbound::enabled() ? implode(', ', array_filter([Inbound::replyAddress($token), $email])) : ($email ?: null);
        $to = trim($pv->sei.($pv->mei ?? ''));
        $body = $pv->name."\n".$to." 様\n\nいつもお世話になっております。{$sesName}です。\n\n".rtrim($main)
            ."\n\n{$sesName}".($staff ? "\n{$staff->name}" : '')
            ."\n\n――――――――――\nお問い合わせ番号：No.".ReplyTokens::tagOf($token)."\n（ご返信の際は、件名の番号を消さないでください）";
        return N::queueMail($pv->email, $to, $subject.' '.ReplyTokens::providerMark($token), $body, $kind, $replyTo, $staff ? staff_label($staff) : $sesName, true, false);
    }

    public static function deliver(?int $outbox): void
    {
        if ($outbox && N::canSend()) N::deliver($outbox);
    }
}
