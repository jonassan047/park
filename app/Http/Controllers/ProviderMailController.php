<?php

namespace App\Http\Controllers;

use App\Services\ApplyAnswers;
use App\Services\ApplyBoard;
use App\Services\CaseMail as CM;
use App\Services\CaseThread;
use App\Services\DocFix;
use App\Services\EngineerDocs;
use App\Services\Inbound;
use App\Services\Notifier as N;
use App\Services\ProviderReply as PR;
use App\Services\ReplyCheck;
use App\Services\UpperFlow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// プロバイダーへの返信（v0.13.0）。
// 持ち込み元の SES・担当者：読む・直す・送る・取りやめる・作り直す。管理者：全社を読むだけ（操作は 403）。ほかの会社の SES・担当者は 404。エンジニアは入れない（ルートで 403）。
class ProviderMailController extends Controller
{
    const DOC_SHOW = 5; // 作成画面に出す正式な書類の数（書類ごと。新しい順）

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
        // v0.60.0 書類：応募・追加送付の下書きの「添付書類」の欄と、送ったあとの添付・書類の直しの欄
        $withDocs = $e && in_array($pm->reply, ['interested', PR::REPLY_DOCS], true);
        $docRows = [];
        $docUsers = collect();
        if ($withDocs && $pm->status === 'draft' && $canEdit) {
            // v0.60.1 書類ごとに、そのエンジニアの正式な書類（アップロードされたもの）を新しい順に出す
            $docFix = $pm->doc_fix_id ? DocFix::find((int) $pm->doc_fix_id) : null;
            foreach (PR::DOC_KINDS as $k) {
                $all = EngineerDocs::official((int) $e->id, $k);
                $checkedId = (int) $pm->{$k.'_file_id'};
                $pos = $all->search(fn ($f) => (int) $f->id === $checkedId); // 確認した版（正式な書類でなければ false＝確認していない扱い）
                $shown = $all->take(self::DOC_SHOW);
                if ($pos !== false && $pos >= self::DOC_SHOW) $shown->push($all[$pos]);
                $docRows[$k] = [
                    'label' => EngineerDocs::KINDS[$k], 'files' => $shown, 'more' => $all->count() - $shown->count(), 'has' => $all->isNotEmpty(),
                    'checked' => $pos !== false ? $checkedId : null,
                    'newer' => $pos !== false && $pos > 0, // 確認した版より新しい正式な書類がある
                    // 追加送付：依頼のあとに上がった最新の版
                    'afterId' => $docFix ? ($all->first(fn ($f) => (string) $f->created_at > (string) $docFix->requested_at)->id ?? null) : null,
                ];
                $docRows[$k]['uploaders'] = $all->pluck('uploaded_by')->filter()->unique()->values();
            }
            $docUsers = DB::table('users')->whereIn('id', collect($docRows)->pluck('uploaders')->flatten()->unique()->all())->get(['id', 'role', 'staff_code', 'name'])->keyBy('id');
        }
        $fix = $withDocs && $pm->status === 'sent' ? DocFix::forMail($pm) : null;
        return view('provider-mails.show', [
            'withDocs' => $withDocs, 'docRows' => $docRows, 'docUsers' => $docUsers, 'fix' => $fix,
            'fixCanEdit' => $fix && $canEdit && DocFix::canEdit($u, $fix),
            'fixEgStopped' => $fix && in_array($fix->status, DocFix::OPEN, true) && !N::egUsers((int) $fix->engineer_id)->count(),
            'attachments' => $pm->status === 'sent' && $pm->outbox_id ? DB::table('mail_attachments')->where('outbox_id', $pm->outbox_id)->orderBy('id')->get() : collect(),
            'fixUsers' => $fix ? DB::table('users')->whereIn('id', array_filter([$fix->requested_by]))->get(['id', 'staff_code', 'name'])->keyBy('id') : collect(),
            'parentPm' => $pm->parent_id ? DB::table('provider_mails')->find($pm->parent_id) : null,
            'followPm' => $fix && $fix->followup_mail_id ? DB::table('provider_mails')->find($fix->followup_mail_id) : null,
            'caseEnded' => $case && $case->status !== 'open',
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

    // v0.60.0 書類の選択（画面の docs_form があるときだけ読む。古い画面・古い下書きは書類の欄を触らない）
    private function docsInput(Request $r): ?array
    {
        if ((string) $r->input('docs_form') !== '1') return null;
        return ['resume_doc' => $r->input('resume_doc'), 'careersheet_doc' => $r->input('careersheet_doc'), 'fix_note' => $r->input('fix_note')];
    }

    public function save(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        $res = PR::save($r->user(), $pm->id, (string) $r->input('reply'), (string) $r->input('subject'), (string) $r->input('body'), $this->docsInput($r));
        return $this->go("/provider-mails/$id", $res['msg'], $res['type']);
    }

    public function send(Request $r, int $id)
    {
        $pm = $this->edit($r, $id);
        // 画面の内容を保存してから送る（保存し忘れても、見えている文が送られる）
        if ($r->has('subject')) {
            $s = PR::save($r->user(), $pm->id, (string) $r->input('reply', $pm->reply), (string) $r->input('subject'), (string) $r->input('body'), $this->docsInput($r));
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

    // v0.60.1 アップロードされた正式な書類をそのまま落とす。落とした版を、その下書きの「確認した版」にする（書き出しはしない）
    public function doc(Request $r, int $id, string $kind, int $fid)
    {
        $pm = $this->edit($r, $id);
        abort_unless($pm->status === 'draft' && $pm->engineer_id && in_array($pm->reply, ['interested', PR::REPLY_DOCS], true) && in_array($kind, PR::DOC_KINDS, true), 404);
        $e = DB::table('engineers')->find($pm->engineer_id);
        abort_unless($e, 404);
        $f = DB::table('engineer_files')->where('id', $fid)->where('engineer_id', $e->id)->where('kind', $kind)->first();
        abort_unless($f && EngineerDocs::isOfficial($f, $e) && Storage::disk(EngineerDocs::DISK)->exists($f->path), 404);
        DB::table('provider_mails')->where('id', $pm->id)->where('status', 'draft')->update([$kind.'_file_id' => $fid, 'updated_at' => now_str()]);
        N::audit($r->user()->id, 'provider-mail-doc', "#{$pm->id} ".EngineerDocs::KINDS[$kind]." file#{$fid}（{$f->filename}）");
        return Storage::disk(EngineerDocs::DISK)->download($f->path, $f->filename);
    }

    // 送った添付の写しを開く（見られる人だけ。管理者も読める）
    public function attachment(Request $r, int $id, int $aid)
    {
        $pm = $this->view($r, $id);
        $a = $pm->status === 'sent' && $pm->outbox_id ? DB::table('mail_attachments')->where('id', $aid)->where('outbox_id', $pm->outbox_id)->first() : null;
        abort_unless($a && Storage::disk(EngineerDocs::DISK)->exists($a->path), 404);
        return Storage::disk(EngineerDocs::DISK)->download($a->path, $a->filename);
    }

    // 書類の直しの依頼：担当企業の担当者だけ（管理者は 403。依頼の企業と今の担当企業が違えば 404）
    private function fixOf(Request $r, int $id): array
    {
        $pm = $this->edit($r, $id);
        $fix = DocFix::forMail($pm);
        abort_unless($fix && DocFix::canEdit($r->user(), $fix), 404);
        return [$pm, $fix];
    }

    // ［追加のメールを作る］
    public function followup(Request $r, int $id)
    {
        [, $fix] = $this->fixOf($r, $id);
        $res = DocFix::followup($r->user(), $fix);
        return $res['id'] ? $this->go('/provider-mails/'.$res['id'], $res['msg'], $res['type']) : $this->go("/provider-mails/$id#doc-fix", $res['msg'], $res['type']);
    }

    // ［もう一度直しを頼む］
    public function rerequest(Request $r, int $id)
    {
        [, $fix] = $this->fixOf($r, $id);
        $res = DocFix::rerequest($r->user(), $fix, str_in($r->input('note')));
        return $this->go("/provider-mails/$id#doc-fix", $res['msg'], $res['type']);
    }

    // ［取り消す］
    public function cancelFix(Request $r, int $id)
    {
        [, $fix] = $this->fixOf($r, $id);
        $res = DocFix::cancel($r->user(), $fix);
        return $this->go("/provider-mails/$id#doc-fix", $res['msg'], $res['type']);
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
