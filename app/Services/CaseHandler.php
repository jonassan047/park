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

    // 案件を振られた企業に、プロバイダーの金額と元のメールを見せるか（2026-12-09 TEZZO：見せない。config/park.php の既定は false）
    public static function seesMoney(): bool
    {
        return (bool) config('park.group_handler_sees_money', false);
    }

    // この企業（ses_id）が、その案件のプロバイダーの金額・元のメールを見られるか：受注企業、または（設定で許したときだけ）紹介の依頼を受けた企業
    public static function sesSeesMoney(?int $sesId, object $c): bool
    {
        if (!$sesId) return false;
        if ((int) ($c->source_ses_id ?? 0) === $sesId) return true;
        return self::seesMoney() && DB::table('case_search_staff')->where('case_id', $c->id)->where('partner_ses_id', $sesId)->whereNotNull('sent_at')->whereNull('declined_at')->exists();
    }

    // この人が、その案件のプロバイダーの金額・元のメールを見られるか：管理者と、上の企業の担当者
    public static function canSeeMoney($u, object $c): bool
    {
        if (!$u) return false;
        if ($u->role === 'admin') return true;
        if ($u->role !== 'ses' || empty($u->ses_id)) return false;
        return self::sesSeesMoney((int) $u->ses_id, $c);
    }

    // 応募の提示・契約の金額の初期値。受注企業のエンジニアは案件の金額。ほかの企業のエンジニアは、紹介の依頼（なければ案内メール）で伝えられた単価の文の数字
    public static function defaultPrice(object $case, object $e): ?float
    {
        $price = $case->price !== null ? (float) $case->price : null;
        if (self::seesMoney() || empty($case->source_ses_id) || (int) $case->source_ses_id === (int) $e->ses_id) return $price;
        $text = (string) DB::table('case_search_staff')->where('case_id', $case->id)->where('partner_ses_id', $e->ses_id)->whereNotNull('sent_at')->whereNull('declined_at')->orderByDesc('id')->value('price_text');
        if ($text === '') $text = (string) DB::table('case_mails')->where('case_id', $case->id)->where('engineer_id', $e->id)->orderByDesc('id')->value('price_text');
        return preg_match('/\d+(?:\.\d+)?/', $text, $m) ? (float) $m[0] : null;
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
        // v0.45.1 プロバイダーの返事も、エンジニアが分かれば担当企業へ（古い受注企業の案内への返事でも）
        if (!$m->engineer_id || ($m->sender_kind ?? 'eg') === 'extra') return $ses;
        if (($m->sender_kind ?? 'eg') === 'provider') return self::sesFor((int) $m->case_id, (int) $m->engineer_id) ?? $ses;
        $cm = $m->case_mail_id ? DB::table('case_mails')->find($m->case_mail_id) : null;
        if ($cm && $cm->route === 'own' && $cm->ses_id) return $ses;
        return self::sesFor((int) $m->case_id, (int) $m->engineer_id);
    }

    // 受信メール（エンジニアからの返信）の担当企業。SQL の式（inbound_mails as i・engineers as e・case_mails as cm を結んで使う）。
    // 自社から自社の人へ送った案内（route=own）の返信は、送った企業のまま（所属が変わっても、新しい企業に前の会社の返信を見せない）
    public static function inboundSql(): string
    {
        // v0.45.1 プロバイダーの返事（sender_kind=provider）は route を見ず、担当企業（なければ i.ses_id）。inboundSes と同じ
        $handler = "coalesce((select a.ses_id from applications a where a.case_id = i.case_id and a.engineer_id = i.engineer_id order by a.id desc limit 1), e.ses_id)";
        return "(case when i.sender_kind = 'provider' then coalesce($handler, i.ses_id)"
            ." when cm.route = 'own' and cm.ses_id is not null then i.ses_id else $handler end)";
    }
}
