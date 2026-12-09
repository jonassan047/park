<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.36.0 エンジニアの「案件」（届いた案内）で、応募・見送りができるかの判定。一覧・画面・送信で同じものを使う
class EgOffer
{
    const DECLINE_REASONS = ['スキルが合わない', '金額が合わない', '時期が合わない', '場所・働き方が合わない', '内容に興味がない', 'その他'];
    const OTHER = 'その他'; // この理由のときは、ひとことが必須
    const MAX_NOTE = 500;   // 見送りのひとこと（字）
    const CLOSED ='この案件は募集を終えました。';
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

    // 応募・応募の依頼を出せない理由（できるなら null）。メールのリンク・SES の代理応募で使う（応募済み・見送り済み・募集終了）
    public static function reapplyWhy(object $c, int $eid, ?object $offer, ?object $app): ?string
    {
        if ($app) return '応募済みです。上位調整で状況を見られます。';
        if ($offer && $offer->status === 'declined') return self::DECLINED;
        if ($c->status !== 'open') return self::CLOSED;
        return null;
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

    // v0.39.0 見送りの処理（メールのリンクも、画面の［見送］も、ここを通る）。戻り：['ok' => 記録できたか, 'msg' => 画面に出す文]
    // 理由は DECLINE_REASONS から選ぶ（必須）。「その他」のときはひとことが必須。ひとことは MAX_NOTE 字まで
    public static function decline(int $caseId, int $eid, ?string $reason, ?string $note, string $via, ?int $by): array
    {
        $c = DB::table('cases')->find($caseId);
        if (!$c) return ['ok' => false, 'msg' => 'この案件が見つかりません。'];
        $offer = self::offer($caseId, $eid);
        if ($why = self::declineWhy($c, $offer, self::application($caseId, $eid))) return ['ok' => false, 'msg' => $why];
        if (!in_array($reason, self::DECLINE_REASONS, true)) return ['ok' => false, 'msg' => '見送りの理由を選んでください。'];
        $note = trim((string) $note) === '' ? null : trim((string) $note);
        if ($reason === self::OTHER && $note === null) return ['ok' => false, 'msg' => '「その他」のときは、理由をひとことの欄に書いてください。'];
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE) return ['ok' => false, 'msg' => 'ひとことは '.self::MAX_NOTE.' 字までにしてください。'];

        $mail = DB::table('case_mails')->where('case_id', $caseId)->where('engineer_id', $eid)->orderByDesc('id')->first();
        if ($offer) {
            // 二重に送られても、記録・お知らせは1回だけ
            $done = DB::table('case_offers')->where('id', $offer->id)->where('status', '!=', 'declined')->update(['status' => 'declined', 'decline_reason' => $reason]);
            if (!$done) return ['ok' => false, 'msg' => self::DECLINED];
        } elseif (!$mail) {
            return ['ok' => false, 'msg' => 'この案件の案内が見つかりません。'];
        } elseif ($mail->reply === 'declined') {
            return ['ok' => false, 'msg' => self::DECLINED]; // 古いデータ（案内の記録が無い）の二重送信
        }

        CaseMail::reply($caseId, $eid, 'declined', $reason.($note !== null ? '：'.$note : ''), $via, $by);
        $code = $c->code;
        // 送った担当者にお知らせ（案内メールを送った人。兼任の人には、その立場あてにする）
        // v0.45.0 ほかの企業が前に直接送った案内への返事は、送った人ではなく、エンジニアの企業の担当者へ
        $told = $mail && CaseHandler::tellHome($mail, 'から返事：'.CaseMail::REPLIES['declined'], (string) $c->title, $reason.($note !== null ? "\n".$note : ''));
        if (!$told && $mail && $mail->sent_by) {
            $who = $mail->route === 'own' ? DB::table('engineers')->where('id', $eid)->value('name') : 'グループのエンジニア';
            $senderRole = $mail->ses_id ? 'ses' : DB::table('users')->where('id', $mail->sent_by)->value('role'); // 担当者の立場で送った案内は担当者あて
            // パートナー経由（mode=partner）は、送った担当者が「案内済メール」を見られない。見られる「紹介の依頼」の欄へ案内する
            $link = $mail->mode === CaseSearch::MODE_PARTNER ? "/cases/{$caseId}#referral" : "/cases/{$caseId}#mails";
            Notifier::notify((int) $mail->sent_by, "{$who} さんから返事：".CaseMail::REPLIES['declined']."（{$c->title}）".Ids::tag($code), $reason.($note !== null ? "\n".$note : ''), $link, true, 'reply',
                in_array($senderRole, ['admin', 'ses'], true) ? $senderRole : null);
        }
        if ($via === 'link') {
            foreach (Notifier::egUsers($eid) as $eu) {
                Notifier::notify((int) $eu->id, "見送りを受け付けました：{$c->title}".Ids::tag($code), "「{$c->title}」".Ids::tag($code)."について、「".CaseMail::REPLIES['declined']."」のご返事を受け付けました。担当者から追ってご連絡します。".($note !== null ? "\n\nお書きいただいたひとこと：\n{$note}" : ''), "/cases/{$caseId}", true, 'reply-ack', 'eg');
            }
            Notifier::audit(null, 'case-mail-reply', '#'.($mail->id ?? 0).' declined（リンク）');
        } else {
            Notifier::audit($by, 'offer-decline', "案件 {$caseId}：".$reason);
        }
        return ['ok' => true, 'msg' => '見送りました。'];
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
