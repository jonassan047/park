<?php

namespace App\Http\Controllers;

use App\Services\CaseMail as CM;
use App\Services\EgOffer;
use App\Services\Notifier as N;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 案内メールの返事のリンク（ログインしなくてよい）。
// リンクを開いただけでは記録しない（メールソフトが先に開くことがあるため）。画面のボタンを押して記録する
class ReplyController extends Controller
{
    private function load(string $token)
    {
        $m = DB::table('case_mails as m')->join('cases as c', 'c.id', '=', 'm.case_id')->join('engineers as e', 'e.id', '=', 'm.engineer_id')
            ->where('m.token', $token)->select('m.*', 'c.title', 'c.code as case_code', 'c.status as case_status', 'e.name as eg_name', 'e.nickname', 'e.status as eg_status', 'e.suspended_at as eg_suspended_at')->first();
        abort_unless($m, 404);
        return $m;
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

    public function form(string $token, string $answer)
    {
        $m = $this->load($token);
        abort_unless(isset(CM::REPLIES[$answer]) && $answer !== 'none', 404);
        if ($v = $this->refused($m)) return $v;
        // v0.39.0 見送りは、応募済み・見送り済み・募集終了なら、理由を出してフォームを出さない
        if ($answer === 'declined' && ($v = $this->declineRefused($m))) return $v;
        return view('public.reply', ['m' => $m, 'answer' => $answer, 'token' => $token, 'confirm' => $this->confirmItems($m)]);
    }

    public function save(Request $r, string $token)
    {
        $m = $this->load($token);
        $answer = (string) $r->input('answer');
        abort_unless(isset(CM::REPLIES[$answer]) && $answer !== 'none', 404);
        if ($v = $this->refused($m)) return $v;
        $note = str_in($r->input('note'));
        // 「ご確認ください」の項目がある案内は、ひとことでのお答えが必須（返事の種類によらない）。空なら記録せず、画面に戻す
        if ($this->confirmItems($m) && $note === null) {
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
        $senderRole = $m->sent_by ? DB::table('users')->where('id', $m->sent_by)->value('role') : null;
        // パートナー経由（mode=partner）は、送った担当者が受注 SES ではなく「案内済メール」を見られない。見られる「紹介の依頼」の欄へ案内する
        $replyLink = $m->mode === \App\Services\CaseSearch::MODE_PARTNER ? "/cases/{$m->case_id}#referral" : "/cases/{$m->case_id}#mails";
        if ($m->sent_by) N::notify((int) $m->sent_by, "{$who} さんから返事：{$label}（{$m->title}）".\App\Services\Ids::tag(DB::table('cases')->where('id', $m->case_id)->value('code')),$note ?: '', $replyLink, true, 'reply', in_array($senderRole, ['admin', 'ses'], true) ? $senderRole : null);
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
