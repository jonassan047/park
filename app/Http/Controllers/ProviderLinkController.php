<?php

namespace App\Http\Controllers;

use App\Services\PvLinks;
use App\Services\UpperFlow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// v0.44.0 プロバイダーがログインなしで開くリンク。GET は表示だけ、記録するのは POST だけ。
// プロバイダーの画面には、このシステムの名前を出さない（ログイン中の人に出す案内だけは別）。案件・エンジニアの ID も出さず、件名・番号・イニシャルだけ。
class ProviderLinkController extends Controller
{
    const TITLES = ['interview' => '面談を予定したい', 'reoffer' => '面談の候補を出し直す', 'question' => '確認事項がある', 'decline' => '今回は見合わせる',
        'confirm' => '面談の日程の確定', 'result' => '面談の結果'];

    public function form(Request $r, string $token, string $action)
    {
        if (auth()->check()) return $this->loggedIn($token, $action);
        $link = $this->link($token, $action);
        if (!$link) return $this->notFound();
        if ($why = PvLinks::blocked($link)) return $this->page('pv.message', $this->head($link) + ['message' => $why]);

        $iv = $link->interview_id ? DB::table('interviews')->find($link->interview_id) : null;
        $view = $action === 'reoffer' ? 'interview' : $action;
        return $this->page("pv.{$view}", $this->head($link) + [
            'token' => $token, 'action' => $action, 'heading' => self::TITLES[$action], 'iv' => $iv,
            'slots' => $action === 'confirm' ? UpperFlow::selectable((int) $link->interview_id) : collect(),
        ]);
    }

    public function save(Request $r, string $token, string $action)
    {
        if (auth()->check()) return $this->loggedIn($token, $action);
        $link = $this->link($token, $action);
        if (!$link) return $this->notFound();
        if ($why = PvLinks::blocked($link)) return $this->page('pv.message', $this->head($link) + ['message' => $why]);

        [$d, $errors] = UpperFlow::validate($action, $r->all(), $link->interview_id ? (int) $link->interview_id : null);
        // 戻り先はアドレスを指定する（リンク元を送らない設定なので、back() は使えない）
        if ($errors) return redirect()->to(url("/p/{$token}/{$action}"))->withErrors($errors)->withInput();

        $head = $this->head($link);
        $res = UpperFlow::run(function (array &$after) use ($link, $action, $d) {
            // 同時に2回送られても、記録は1回だけ
            $row = DB::table('pv_links')->where('id', $link->id)->lockForUpdate()->first();
            if (!$row) return ['why' => 'このリンクは使えません。'];
            if ($why = PvLinks::blocked($row)) return ['why' => $why];
            if (!PvLinks::use((int) $row->id, $action)) return ['why' => 'ご回答をいただいています。'];
            $case = DB::table('cases')->find($row->case_id);
            $eg = DB::table('engineers')->find($row->engineer_id);
            if (!$case || !$eg) return ['why' => 'この件は手続きが終わっています。'];
            $iv = $row->interview_id ? DB::table('interviews')->find($row->interview_id) : null;
            return UpperFlow::record($action, UpperFlow::context($case, $eg, $row), $d, $after, $iv);
        });
        if (isset($res['why'])) return $this->page('pv.message', $head + ['message' => $res['why']]);
        return $this->page('pv.done', $head + ['heading' => self::TITLES[$action], 'summary' => $res['summary'], 'next' => $res['next']]);
    }

    private function link(string $token, string $action): ?object
    {
        $link = PvLinks::find($token);
        return $link && in_array($action, PvLinks::ACTIONS[$link->kind] ?? [], true) ? $link : null;
    }

    // 画面の上に出す内容
    private function head(object $link): array
    {
        $case = DB::table('cases')->find($link->case_id);
        $eg = DB::table('engineers')->find($link->engineer_id);
        $staff = $link->issued_by ? DB::table('users')->find($link->issued_by) : null;
        // v0.45.1 見せるのは担当企業（受注企業が前に出したリンクでも、エンジニアの企業と担当者）
        $sid = \App\Services\CaseHandler::sesFor((int) $link->case_id, (int) $link->engineer_id) ?: (int) $link->ses_id;
        if ($staff && (int) $staff->ses_id !== $sid) $staff = \App\Services\CaseHandler::staff((int) $link->case_id, (int) $link->engineer_id)->first();
        $ses = (string) DB::table('ses_companies')->where('id', $sid)->value('name');
        $tag = (string) DB::table('provider_mails as p')->join('reply_tokens as t', 't.id', '=', 'p.reply_token_id')
            ->where('p.case_id', $link->case_id)->where('p.engineer_id', $link->engineer_id)->where('p.status', 'sent')->orderByDesc('p.id')->value('t.token');
        $iv = $link->interview_id ? DB::table('interviews')->find($link->interview_id) : null;
        return [
            'sesName' => $ses, 'staffName' => $staff ? (string) $staff->name : $ses, 'caseTitle' => (string) ($case->title ?? ''),
            'number' => $tag !== '' ? \App\Services\ReplyTokens::tagOf($tag) : '', 'initials' => (string) ($eg->initials ?? ''), 'round' => $iv->round ?? null,
        ];
    }

    private function page(string $view, array $data, int $status = 200)
    {
        return response()->view($view, $data, $status)->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store, private');
    }

    private function notFound()
    {
        return $this->page('pv.message', ['sesName' => '', 'staffName' => '', 'caseTitle' => '', 'number' => '', 'initials' => '', 'round' => null,
            'message' => 'このリンクは使えません。お手数ですが、担当者へご連絡ください。'], 404);
    }

    // このシステムにログインしている人（担当者が確かめに開いたときなど）は、答えられない
    private function loggedIn(string $token, string $action)
    {
        return $this->page('pv.message', ['sesName' => '', 'staffName' => '', 'caseTitle' => '', 'number' => '', 'initials' => '', 'round' => null,
            'message' => 'PARK にログインしているため、プロバイダー用のリンクからは回答できません。プロバイダーの返事を代わりに記録するときは、上位調整の画面を使ってください。',
            'logoutNext' => url("/p/{$token}/{$action}")]);
    }
}
