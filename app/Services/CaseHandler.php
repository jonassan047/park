<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.45.0 担当企業：案件×エンジニアを扱う企業（41_Park-Project の 01_Rules/グループの見え方.md）。
// 担当企業はエンジニアの企業。応募があれば applications.ses_id、無ければ engineers.ses_id
class CaseHandler
{
    public static function sesFor(int $caseId, int $engineerId): ?int
    {
        $sid = DB::table('applications')->where('case_id', $caseId)->where('engineer_id', $engineerId)->orderByDesc('id')->value('ses_id')
            ?? DB::table('engineers')->where('id', $engineerId)->value('ses_id');
        return $sid ? (int) $sid : null;
    }

    public static function isHandler($u, int $caseId, int $engineerId): bool
    {
        return $u && $u->role === 'ses' && !empty($u->ses_id) && self::sesFor($caseId, $engineerId) === (int) $u->ses_id;
    }

    // 担当企業の中で知らせる人：提案メールを送った人 → エンジニアの担当者 → 企業の担当者の全員
    public static function staff(int $caseId, int $engineerId): Collection
    {
        $sid = self::sesFor($caseId, $engineerId);
        if (!$sid) return collect();
        $ids = [
            DB::table('provider_mails')->where('case_id', $caseId)->where('engineer_id', $engineerId)->where('status', 'sent')->orderByDesc('id')->value('sent_by'),
            DB::table('engineers')->where('id', $engineerId)->value('staff_user_id'),
        ];
        foreach ($ids as $id) {
            if ($id && EgStaff::usable($x = DB::table('users')->find($id), $sid)) return collect([$x]);
        }
        return EgStaff::candidates($sid);
    }

    // 案内を送った企業とエンジニアの企業が違う（前に直接送った案内）ときは、返事を送った人ではなくエンジニアの担当者に知らせる。
    // 知らせたら true。同じ企業・管理者が送ったものなら、何もせず false
    public static function tellHome(object $mail, string $head, string $title, string $body): bool
    {
        $from = $mail->ses_id;
        if (!$from && $mail->sent_by) $from = DB::table('users')->where('id', $mail->sent_by)->where('role', 'ses')->value('ses_id');
        $e = DB::table('engineers')->find($mail->engineer_id);
        if (!$from || !$e || (int) $from === (int) $e->ses_id) return false;
        $subject = "{$e->name} さん{$head}（{$title}）".Ids::tag(DB::table('cases')->where('id', $mail->case_id)->value('code'));
        $link = ApplyBoard::detailUrl((int) $mail->case_id, (int) $e->id, []);
        if ($staff = EgStaff::of($e)) Notifier::notify((int) $staff->id, $subject, $body, $link, true, 'reply', 'ses');
        else Notifier::toSes((int) $e->ses_id, $subject, $body, $link, true, 'reply');
        return true;
    }

    // 受信メール1件を見る・知らせる企業。エンジニアからの返信は担当企業（下の inboundSql と同じ決め方）。
    // プロバイダー・追加の宛先からの返信は、今までどおり inbound_mails.ses_id
    public static function inboundSes(object $m): ?int
    {
        $ses = $m->ses_id ? (int) $m->ses_id : null;
        if (!$m->engineer_id || in_array($m->sender_kind ?? 'eg', ['provider', 'extra'], true)) return $ses;
        $cm = $m->case_mail_id ? DB::table('case_mails')->find($m->case_mail_id) : null;
        if ($cm && $cm->route === 'own' && $cm->ses_id) return $ses;
        return self::sesFor((int) $m->case_id, (int) $m->engineer_id);
    }

    // 受信メール（エンジニアからの返信）の担当企業。SQL の式（inbound_mails as i・engineers as e・case_mails as cm を結んで使う）。
    // 自社から自社の人へ送った案内（route=own）の返信は、送った企業のまま（所属が変わっても、新しい企業に前の会社の返信を見せない）
    public static function inboundSql(): string
    {
        return "(case when cm.route = 'own' and cm.ses_id is not null then i.ses_id else coalesce("
            ."(select a.ses_id from applications a where a.case_id = i.case_id and a.engineer_id = i.engineer_id order by a.id desc limit 1), e.ses_id) end)";
    }
}
