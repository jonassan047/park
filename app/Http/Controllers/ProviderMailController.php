<?php

namespace App\Http\Controllers;

use App\Services\ApplyAnswers;
use App\Services\ApplyBoard;
use App\Services\CaseMail as CM;
use App\Services\CaseThread;
use App\Services\Inbound;
use App\Services\ProviderReply as PR;
use App\Services\ReplyCheck;
use App\Services\UpperFlow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// プロバイダーへの返信（v0.13.0）。
// 持ち込み元の SES・担当者：読む・直す・送る・取りやめる・作り直す。管理者：全社を読むだけ（操作は 403）。ほかの会社の SES・担当者は 404。エンジニアは入れない（ルートで 403）。
class ProviderMailController extends Controller
{
    private function load(int $id): object
    {
        $pm = DB::table('provider_mails')->find($id);
        abort_unless($pm, 404);
        return $pm;
    }

    // 案内の返事から決まる下書きの意向（ProviderReply::intentOf と同じ）
    private function intentOf(object $cm): string
    {
        return isset(PR::INTENTS[$cm->reply]) ? $cm->reply : 'interested';
    }

    // 精査で止めたときの戻り先：返事が「応募したい」なら精査の欄、それ以外（返事なし）は案内済メール
    private function checkUrl(object $cm): string
    {
        return $cm->reply === 'interested' ? ApplyBoard::detailUrl($cm->case_id, $cm->engineer_id, []).'#reply-check' : "/cases/{$cm->case_id}#mails";
    }

    // 下書き・受信メールに結び付く案内メール。case_mail_id が空でも、案件×エンジニアが分かれば、その新しい1通（精査を飛ばせないように）
    private function mailOf(?int $mailId, ?int $caseId, ?int $engineerId): ?object
    {
        if ($mailId) return DB::table('case_mails')->find($mailId);
        if (!$caseId || !$engineerId) return null;
        return DB::table('case_mails')->where('case_id', $caseId)->where('engineer_id', $engineerId)->orderByDesc('id')->first();
    }

    // 見られない人には 404（あることも教えない）
    private function view(Request $r, int $id): object
    {
        $pm = $this->load($id);
        abort_unless(PR::canView($r->user(), $pm), 404);
        return $pm;
    }

    // 直せる人だけ。管理者は 403
    private function edit(Request $r, int $id): object
    {
        $pm = $this->view($r, $id);
        abort_unless(PR::canEdit($r->user(), $pm), 403);
        return $pm;
    }

    public function show(Request $r, int $id)
    {
        $u = $r->user();
        $pm = $this->view($r, $id);
        $case = DB::table('cases')->find($pm->case_id);
        $e = $pm->engineer_id ? DB::table('engineers')->find($pm->engineer_id) : null;
        $pv = $case && $case->provider_id ? DB::table('providers')->find($case->provider_id) : null;
        $canEdit = PR::canEdit($u, $pm);
        $cm = $pm->case_mail_id ? DB::table('case_mails')->find($pm->case_mail_id) : null;
        $outbox = $pm->outbox_id ? DB::table('mail_outbox')->find($pm->outbox_id) : null;
        $inboundN = DB::table('inbound_mails')->where('provider_mail_id', $pm->id)->where('status', 'linked')->count();
        return view('provider-mails.show', [
            'pm' => $pm, 'c' => $case, 'pv' => $pv, 'e' => $e, 'cm' => $cm, 'canEdit' => $canEdit, 'isAdmin' => $u->role === 'admin',
            // 画面に出す エンジニアの名前：自社は氏名、他社の SES・担当者は「イニシャル（会社名）」、管理者は氏名
            'egLabel' => $e ? CaseThread::egName($u, $e) : 'エンジニア', 'initials' => ($e->initials ?? null) ?: 'エンジニア',
            'ownEg' => $e && ($u->role !== 'ses' || (int) $e->ses_id === (int) $u->ses_id),
            'leaks' => $canEdit && $pm->status === 'draft' && $e ? PR::leaks($e, $pm->subject."\n".$pm->body) : [],
            'inboundLink' => $pm->inbound_mail_id && DB::table('inbound_mails')->where('id', $pm->inbound_mail_id)->where('status', 'linked')->exists(),
            'sentBy' => $pm->sent_by ? DB::table('users')->where('id', $pm->sent_by)->value('name') : null,
            // v0.40.0 エンジニアの応募内容（参考。下書きには自動で入れない）。受注 SES の担当者に、自社のエンジニアの分だけ
            'answers' => $e && $u->role === 'ses' && (int) $e->ses_id === (int) $u->ses_id ? ApplyAnswers::latest((int) $pm->case_id, (int) $e->id, (int) $u->ses_id) : null,
            'outbox' => $outbox, 'inboundN' => $inboundN, 'intents' => collect(CM::REPLIES)->only(array_keys(PR::INTENTS))->all(),
        ]);
    }

    public function save(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        $res = PR::save($r->user(), $pm->id, (string) $r->input('reply'), (string) $r->input('subject'), (string) $r->input('body'));
        return $this->go("/provider-mails/$id", $res['msg'], $res['type']);
    }

    public function send(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        // 画面の内容を保存してから送る（保存し忘れても、見えている文が送られる）
        if ($r->has('subject')) {
            $s = PR::save($r->user(), $pm->id, (string) $r->input('reply', $pm->reply), (string) $r->input('subject'), (string) $r->input('body'));
            if ($s['type'] !== 'ok') return $this->go("/provider-mails/$id", $s['msg'], $s['type']);
        }
        // v0.39.0 「応募したい」の返信は、返信内容の精査が済むまで送れない（受信メールから作った下書きも。意向は保存し直した行で見る）。問い合わせ・見送りの下書きは止めない
        $pm = $this->load($id);
        $cm = $this->mailOf($pm->case_mail_id, $pm->case_id, $pm->engineer_id);
        if ($why = ReplyCheck::gate($cm, (string) $pm->reply)) return $this->go($this->checkUrl($cm), $why, 'bad');
        $res = PR::send($r->user(), $pm->id, (bool) $r->input('force'));
        // v0.54.1 送れたら、「選考・応募」の一覧へ戻る（送った内容は、送る前の確認で見せている）
        if ($res['type'] === 'ok' && $r->user()->role === 'ses') return $this->go('/ses/applications', $res['msg'], $res['type']);
        return $this->go("/provider-mails/$id", $res['msg'], $res['type']);
    }

    // v0.44.0 送った提案メールから上位調整を始める（応募の記録が無ければ作る）。先方の返事が電話で来たとき・リンクの無い前のメールのとき
    public function upper(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        abort_unless($pm->status === 'sent' && $pm->reply === 'interested' && $pm->engineer_id, 404);
        $case = DB::table('cases')->find($pm->case_id);
        $e = DB::table('engineers')->find($pm->engineer_id);
        abort_unless($case && $e, 404);
        $app = UpperFlow::run(fn () => UpperFlow::ensureApplication($case, $e, (int) $r->user()->id));
        return $this->go("/applications/{$app->id}/upper");
    }

    public function redraft(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        $res = PR::redraft($r->user(), $pm->id);
        return $this->go("/provider-mails/$id", $res['msg'], $res['type']);
    }

    public function discard(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        $res = PR::discard($r->user(), $pm->id, str_in(mb_substr((string) $r->input('note'), 0, 500)));
        return $this->go("/provider-mails/$id", $res['msg'], $res['type']);
    }

    // 受信メール（エンジニアの返信）から下書きを作る。見える人（持ち込み元の担当者）だけ。すでにあれば、それを開く
    public function fromInbound(Request $r, int $id)
    {
        $u = $r->user();
        $row = Inbound::visible($u, $id);
        abort_unless($row, 404);
        abort_unless($u->role === 'ses', 403);
        $existing = DB::table('provider_mails')->where('inbound_mail_id', $id)->value('id');
        if (!$existing) {
            if (($row->sender_kind ?? 'eg') !== 'eg' || $row->status !== 'linked') return $this->go("/inbound/$id", 'エンジニアの返信だけ、下書きを作れます。', 'bad');
            // v0.39.0 提案メール（応募したいの意向）の下書きも、精査が済んでから（案内の返事が none でも）
            $icm = $this->mailOf($row->case_mail_id ?? null, $row->case_id ?? null, $row->engineer_id ?? null);
            if ($icm && ($why = ReplyCheck::gate($icm, $this->intentOf($icm)))) return $this->go($this->checkUrl($icm), $why, 'bad');
            $existing = PR::draftFromInbound($id);
        }
        if (!$existing) return $this->go("/inbound/$id", '下書きを作れませんでした（担当者からの返信・自動返信・登録と違うアドレスからの返信などは作りません）。', 'bad');
        return $this->go("/provider-mails/$existing");
    }

    // 案内メールの行から下書きを作る（受信メールが無いとき）
    public function fromCaseMail(Request $r, int $id)
    {
        $m = DB::table('case_mails')->find($id);
        abort_unless($m, 404);
        $c = DB::table('cases')->find($m->case_id);
        // v0.45.1 プロバイダーへ返せるのは、そのエンジニアの担当企業の担当者（案件を振られた企業も、自社案件と同じ）
        abort_unless($c && \App\Services\CaseHandler::isHandler($r->user(), (int) $m->case_id, (int) $m->engineer_id), 403);
        // v0.39.0 提案メール（question 以外）は、返信内容の精査が済んでから。［PVに問い合わせる］は止めない
        // 作る下書きの意向が interested のとき（案内の返事が none でも）。すでに下書きがあるときは、それを開くだけ
        $intent = $r->input('intent') === 'question' ? 'question' : $this->intentOf($m);
        // v0.54.1 「EG応募確認」の画面：必須・尚可などの2つの印が付いたら、3段（問合せは自動）をまとめて済ませる
        if ((string) $r->input('precheck') === '1' && $intent === 'interested' && ReplyCheck::needed($m) && ReplyCheck::applies($m) && ReplyCheck::canCheck($r->user(), $m)) {
            if ((string) $r->input('check_required') !== '1' || (string) $r->input('check_other') !== '1') return $this->go(ApplyBoard::detailUrl($m->case_id, $m->engineer_id, []).'/check', '必須と尚可などの両方に印を付けてください。', 'bad');
            foreach (array_keys(ReplyCheck::COLUMNS) as $step) ReplyCheck::record($r->user(), $id, $step, null);
            $m = DB::table('case_mails')->find($id);
        }
        if (!DB::table('provider_mails')->where('case_mail_id', $id)->where('status', 'draft')->exists() && ($why = ReplyCheck::gate($m, $intent))) return $this->go($this->checkUrl($m), $why, 'bad');
        // intent は「PV に問い合わせる」の question だけを受け付ける（ほかの値は無視）
        $pid = PR::draftFromCaseMail($id, $r->user(), $r->input('intent') === 'question' ? 'question' : null);
        return $this->go("/provider-mails/$pid");
    }
}
