<?php

namespace App\Http\Controllers;

use App\Services\ApplyAnswers;
use App\Services\CaseMail as CM;
use App\Services\ReplyCheck;
use App\Services\EgOffer;
use App\Services\Notifier as N;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 案内メールの返事のリンク。v0.43.0：案内を受け取ったエンジニア本人が、エンジニアの立場でログインしたときだけ開ける（routes の role と ownerOnly）。
// リンクを開いただけでは記録しない（メールソフトが先に開くことがあるため）。画面のボタンを押して記録する
class ReplyController extends Controller
{
    private function load(string $token)
    {
        $m = DB::table('case_mails as m')->join('cases as c', 'c.id', '=', 'm.case_id')->join('engineers as e', 'e.id', '=', 'm.engineer_id')
            ->where('m.token', $token)->select('m.*', 'c.title', 'c.code as case_code', 'c.status as case_status', 'e.name as eg_name', 'e.nickname', 'e.status as eg_status', 'e.suspended_at as eg_suspended_at')->first();
        abort_unless($m, 404);
        $this->ownerOnly($m);
        return $m;
    }

    // SES・管理者・ほかのエンジニアには、案件名も氏名も出さない（担当者が本人の代わりに返事をしてしまわないように）
    private function ownerOnly(object $m): void
    {
        $u = auth()->user();
        if (!$u || $u->role !== 'eg' || (int) $u->engineer_id !== (int) $m->engineer_id) deny_link('案内を受け取ったエンジニア本人');
    }

    // 停止中・退会済のエンジニアの返事は受け付けない（やさしい文面の画面を返す）
    private function refused(object $m)
    {
        if ($m->eg_status !== 'left' && !$m->eg_suspended_at) return null;
        return view('public.message', ['title' => 'ご返事を受け付けられません', 'text' => 'このご案内への返事は、いま受け付けていません。お手数ですが、案内を送った担当者に直接ご連絡ください。']);
    }

    // 送ったときの「ご確認ください」の項目（検索から送った案内だけ。無ければ空）
    private function confirmItems(object $m): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($m->confirm_items ?? ''))), fn ($x) => $x !== ''));
    }

    // v0.39.0 見送れない案件（応募済み・見送り済み・募集終了）：その理由の画面（見送れるなら null）
    private function declineRefused(object $m)
    {
        $c = DB::table('cases')->find($m->case_id);
        $why = EgOffer::declineWhy($c, EgOffer::offer($m->case_id, $m->engineer_id), EgOffer::application($m->case_id, $m->engineer_id));
        return $why ? view('public.message', ['title' => 'この案件は見送れません', 'text' => $why.'　お手数ですが、案内を送った担当者に直接ご連絡ください。']) : null;
    }

    // v0.40.1 使用済みのリンク。返事は問合せで上書きされることがあるので、返事の履歴で見る
    // ・このリンクで「応募希望」か「見送り」を答え済みなら、どの答えも受け付けない（問合せだけの間は、何度でも答えられる）
    // ・SES が手入力で「応募希望」「見送り」を記録済みのときは、リンクからの「応募希望」「見送り」だけ受け付けない（質問は通す）
    private function usedMessage(object $m, string $answer)
    {
        $hist = fn () => DB::table('case_mail_replies')->where('case_id', $m->case_id)->where('engineer_id', $m->engineer_id)->whereIn('reply', ['interested', 'declined']);
        $byLink = $hist()->where('via', 'link')->orderByDesc('id')->value('reply') ?: ($m->reply_via === 'link' && in_array($m->reply, ['interested', 'declined'], true) ? $m->reply : null);
        $any = $byLink ?: ($hist()->orderByDesc('id')->value('reply') ?: (in_array($m->reply, ['interested', 'declined'], true) ? $m->reply : null));
        if (!$byLink && !($any && in_array($answer, ['interested', 'declined'], true))) return null;
        $what = $any === 'interested' ? '「応募希望」' : '「見送り」';
        $next = $any === 'interested' ? '担当者が応募メールの送信など、手続きを進めます。' : 'この案件はここで終わりです。';
        return view('public.message', ['title' => 'このリンクは使用済みです', 'text' => '「'.$m->title.'」には、すでに'.$what.'をお受けしています。'.$next.'このリンクからは、もう答えられません。ご不明な点は、案内を送った担当者に直接ご連絡ください。']);
    }

    public function form(string $token, string $answer)
    {
        $m = $this->load($token);
        abort_unless(isset(CM::REPLIES[$answer]) && $answer !== 'none', 404);
        if ($v = $this->refused($m)) return $v;
        if ($v = $this->usedMessage($m, $answer)) return $v;
        // v0.39.0 見送りは、応募済み・見送り済み・募集終了なら、理由を出してフォームを出さない
        if ($answer === 'declined' && ($v = $this->declineRefused($m))) return $v;
        // v0.40.0 「応募したい」は、応募済みなら文だけ。それ以外は、フォーム（案件の要約・必須の確認・確認事項・尚可・その他）の材料を渡す
        if ($answer === 'interested' && ($v = $this->appliedMessage($m))) return $v;
        $c = DB::table('cases')->find($m->case_id);
        $e = DB::table('engineers')->find($m->engineer_id);
        $mat = ApplyAnswers::material($c, $e, $m);
        return view('public.reply', ['m' => $m, 'answer' => $answer, 'token' => $token, 'confirm' => $this->confirmItems($m), 'c' => $c, 'e' => $e, 'mat' => $mat]);
    }

    // v0.40.0 応募済み（applications あり）のとき、「応募したい」のフォームを出さない
    private function appliedMessage(object $m)
    {
        $c = DB::table('cases')->find($m->case_id);
        $why = EgOffer::reapplyWhy($c, (int) $m->engineer_id, EgOffer::offer($m->case_id, $m->engineer_id), EgOffer::application($m->case_id, $m->engineer_id));
        if (!$why) return null;
        return view('public.message', ['title' => 'この案件には応募できません', 'text' => '「'.$m->title.'」：'.$why.'　選考の状況は、PARK にログインしてご確認ください。']);
    }

    public function save(Request $r, string $token)
    {
        $m = $this->load($token);
        $answer = (string) $r->input('answer');
        abort_unless(isset(CM::REPLIES[$answer]) && $answer !== 'none', 404);
        if ($v = $this->refused($m)) return $v;
        if ($v = $this->usedMessage($m, $answer)) return $v;
        $note = str_in($r->input('note'));
        // v0.40.0 「応募したい」は、フォームの答え（理由・回答・条件）を確かめて記録する。まとめが reply_note になる
        if ($answer === 'interested') {
            if ($v = $this->appliedMessage($m)) return $v;
            $c = DB::table('cases')->find($m->case_id);
            $e = DB::table('engineers')->find($m->engineer_id);
            $mat = ApplyAnswers::material($c, $e, $m);
            $err = ApplyAnswers::validate($r->all(), $mat);
            if ($err) return redirect("/r/{$token}/interested")->withInput()->withErrors($err);
            $answers = ApplyAnswers::build($r->all(), $mat);
            $note = ApplyAnswers::save($c, $e, $m, $answers, 'link');
            ReplyCheck::clearFor((int) $m->case_id, (int) $m->engineer_id); // 新しい答えで、精査をやり直す
        }
        // 「ご確認ください」の項目がある案内は、ひとことでのお答えが必須（返事の種類によらない。「応募したい」はフォームの回答欄で答える）
        elseif ($this->confirmItems($m) && $note === null) {
            return redirect("/r/{$token}/{$answer}")->withInput()->withErrors(['note' => '上の項目へのお答えを、ひとことの欄に書いてください。']);
        }
        // v0.39.0 見送りは、理由の選択（必須）つきで EgOffer::decline が記録する。記録できなければ、画面に戻してエラーを出す
        if ($answer === 'declined') {
            if ($v = $this->declineRefused($m)) return $v;
            $res = EgOffer::decline($m->case_id, $m->engineer_id, is_string($r->input('reason')) ? $r->input('reason') : null, $note, 'link', null);
            if (!$res['ok']) return redirect("/r/{$token}/declined")->withInput()->withErrors(['reason' => $res['msg']]);
            return view('public.message', ['title' => 'ご返事を受け付けました', 'text' => "「{$m->title}」に「".CM::REPLIES['declined']."」とお伝えしました。担当者から追ってご連絡します。"]);
        }
        CM::reply($m->case_id, $m->engineer_id, $answer, $note, 'link');
        $label = CM::REPLIES[$answer];
        $who = $m->route === 'own' ? $m->eg_name : 'グループのエンジニア';
        // 案内メールは SES 担当者か管理者の立場で送るもの。兼任の人には、その立場あてのお知らせにする
        // 兼任の管理者が担当者の立場で送った案内（ses_id あり）は、担当者あて（v0.43.0。管理者あてにすると、メールのリンクが開けない）
        $senderRole = $m->ses_id ? 'ses' : ($m->sent_by ? DB::table('users')->where('id', $m->sent_by)->value('role') : null);
        // パートナー経由（mode=partner）は、送った担当者が受注 SES ではなく「案内済メール」を見られない。見られる「紹介の依頼」の欄へ案内する
        $replyLink = $m->mode === \App\Services\CaseSearch::MODE_PARTNER ? "/cases/{$m->case_id}#referral" : "/cases/{$m->case_id}#mails";
        // v0.45.0 ほかの企業が前に直接送った案内への返事は、送った人ではなく、エンジニアの企業の担当者へ
        $told = \App\Services\CaseHandler::tellHome($m, "から返事：{$label}", (string) $m->title, $note ?: '');
        if (!$told && $m->sent_by) N::notify((int) $m->sent_by,"{$who} さんから返事：{$label}（{$m->title}）".\App\Services\Ids::tag(DB::table('cases')->where('id', $m->case_id)->value('code')),$note ?: '', $replyLink, true, 'reply', in_array($senderRole, ['admin', 'ses'], true) ? $senderRole : null);
        // 返事をした本人（エンジニア）にも、受け付けた旨を知らせる
        $code = DB::table('cases')->where('id', $m->case_id)->value('code');
        $accepted = ['interested' => '応募を受け付けました', 'question' => '質問を受け付けました'][$answer];
        foreach (N::egUsers($m->engineer_id) as $eu) {
            N::notify((int) $eu->id, "{$accepted}：{$m->title}".\App\Services\Ids::tag($code), "「{$m->title}」".\App\Services\Ids::tag($code)."について、「{$label}」のご返事を受け付けました。担当者から追ってご連絡します。".($note ? "\n\nお書きいただいたひとこと：\n{$note}" : ''), "/cases/{$m->case_id}", true, 'reply-ack', 'eg');
        }
        N::audit(null, 'case-mail-reply', "#{$m->id} {$answer}（リンク）");
        return view('public.message', ['title' => 'ご返事を受け付けました', 'text' => "「{$m->title}」に「{$label}」とお伝えしました。担当者から追ってご連絡します。"]);
    }
}
