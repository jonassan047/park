<?php

namespace App\Http\Controllers;

use App\Services\CaseHandler;
use App\Services\CaseThread;
use App\Services\ContractFiles;
use App\Services\Inbound;
use App\Services\Notifier as N;
use App\Services\PvLinks;
use App\Services\UpperFlow;
use App\Services\Workflow as W;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// v0.44.0 上位調整の画面（応募1件）と、契約書の添付。
// 見る：管理者・担当企業（エンジニアの企業）の担当者（エンジニアは 403）。プロバイダーとのやり取りの操作は担当企業の担当者だけ（v0.45.1）。
class UpperFlowController extends Controller
{
    private function row(Request $r, int $id): array
    {
        $a = W::loadApp($id);
        abort_unless($a, 404);
        $case = DB::table('cases')->find($a->case_id);
        abort_unless($case && UpperFlow::canView($r->user(), $a, $case), 403);
        return [$a, $case];
    }

    // 担当企業の担当者だけの操作
    private function source(Request $r, int $id): object
    {
        [$a] = $this->row($r, $id);
        abort_unless(UpperFlow::isHandler($r->user(), $a), 403);
        return $a;
    }

    private function iv(Request $r, int $id): array
    {
        $iv = DB::table('interviews')->find($id);
        abort_unless($iv, 404);
        [$a, $case] = $this->row($r, (int) $iv->application_id);
        return [$iv, $a, $case];
    }

    private function back(int $appId, array $res)
    {
        $go = $this->go("/applications/{$appId}/upper", $res['msg'], $res['type']);
        return $res['type'] === 'bad' ? $go->withInput() : $go;
    }

    public function show(Request $r, int $id)
    {
        [$a, $case] = $this->row($r, $id);
        $u = $r->user();
        $source = UpperFlow::isHandler($u, $a); // プロバイダーとのやり取りを操作できる人（担当企業の担当者）
        $full = $source || $u->role === 'admin'; // プロバイダーの原文を見られる人
        $eg =DB::table('engineers')->find($a->engineer_id);
        $pending = UpperFlow::pendingRelay([$a->id])->get($a->id, collect());

        $ivs = DB::table('interviews')->where('application_id', $a->id)->orderBy('round')->get()->map(fn ($iv) => UpperFlow::viewInterview($u, $iv, $case, $pending));
        $cur = UpperFlow::currentInterview((int) $a->id);
        $iv = $cur ? $ivs->firstWhere('id', $cur->id) : null;
        $slots = $cur ? UpperFlow::slots((int) $cur->id) : collect();
        $egText = fn (?string $t) => !$full ? UpperFlow::scrubForHome($t, $case) : (string) $t;

        $replies = DB::table('pv_replies as p')->leftJoin('users as w', 'w.id', '=', 'p.recorded_by')->where('p.application_id', $a->id)->orderByDesc('p.id')
            ->get(['p.*', 'w.name as by_name', 'w.staff_code as by_code', 'w.admin_code as by_admin_code']);
        $question = $full ? UpperFlow::openQuestion($replies) : null;
        $noContract = $pending->contains(fn ($x) => $x->kind === 'result_decline' && !empty((json_decode((string) $x->data, true) ?: [])['no_contract']));
        $contract = DB::table('contracts')->where('application_id', $a->id)->first();
        $status = UpperFlow::statusFor($u, $a);
        // 段階の帯と「いまやること」。契約に至らなかったときの合格の連絡は、伝えるものに数えない
        $progress = UpperFlow::progress($a, $iv, $replies, $noContract ? $pending->where('kind', '!=', 'result_ok') : $pending, false);

        $threadUrl = null;
        if ($source && $eg && (CaseThread::threadsFor($u, (int) $case->id, $eg)->isNotEmpty() || CaseThread::canStart($u, $case, $eg))) {
            $threadUrl = url("/cases/{$case->id}/threads/{$eg->id}");
        }

        return view('upper.show', [
            'seesPv' => CaseHandler::canSeeMoney($u, $case), // プロバイダーの単価（面談の結果の単価）を見られるか。振られた企業は見られない
            'a' => $a, 'case' => $case, 'eg' => $eg, 'source' => $source, 'full' => $full,
            'progress' => $progress,
            'askedSlots' => $cur ? UpperFlow::askedSlots($cur) : collect(),
            'askedBy' => $cur && $cur->asked_by ? DB::table('users')->find($cur->asked_by) : null,
            // この応募（案件とエンジニアの組）の受信メール。見える範囲は Inbound::query が決める
            'mails' => Inbound::query($u)->where('i.case_id', $a->case_id)->where('i.engineer_id', $a->engineer_id)->orderByDesc('i.received_at')->orderByDesc('i.id')->get(),
            'proposalAt' => UpperFlow::proposal((int) $a->case_id, (int) $a->engineer_id)->sent_at ?? null,
            'sourceStaff' => UpperFlow::staffFor($case, (int) $a->engineer_id),
            'sourceSes' =>$case->source_ses_id ? DB::table('ses_companies')->find($case->source_ses_id) : null,
            'pv' => $full && $case->provider_id ? DB::table('providers')->find($case->provider_id) : null,
            'status' => $status, 'ivs' => $ivs, 'iv' => $iv, 'slots' => $slots, 'egText' => $egText,
            'replies' => $replies, 'pending' => $pending, 'noContract' => $noContract, 'question' => $question, 'threadUrl' => $threadUrl,
            'contract' => $contract,
            'links' => $full ? DB::table('pv_links')->where('case_id', $a->case_id)->where('engineer_id', $a->engineer_id)->orderByDesc('id')->limit(5)->get() : collect(),
            'linkKind' => $source ? UpperFlow::currentKind($a) : null,
            'kindLabels' => PvLinks::KIND_LABELS,
        ]);
    }

    public function answer(Request $r, int $id)
    {
        return $this->back($id, UpperFlow::answer($r->user(), $this->source($r, $id), $r->all()));
    }

    public function record(Request $r, int $id)
    {
        return $this->back($id, UpperFlow::staffRecord($r->user(), $this->source($r, $id), $r->all()));
    }

    public function relay(Request $r, int $id)
    {
        return $this->back($id, UpperFlow::relay($r->user(), $this->source($r, $id), (int) $r->input('reply_id'), $r->all()));
    }

    public function relink(Request $r, int $id)
    {
        return $this->back($id, UpperFlow::relink($r->user(), $this->source($r, $id)));
    }

    public function contract(Request $r, int $id)
    {
        $res = UpperFlow::contract($r->user(), $this->source($r, $id), $r->all(), array_values(array_filter((array) $r->file('files', []))));
        if (isset($res['id'])) return $this->go("/contracts/{$res['id']}", $res['msg']);
        return $this->back($id, $res);
    }

    public function noContract(Request $r, int $id)
    {
        return $this->back($id, UpperFlow::noContract($r->user(), $this->source($r, $id), $r->all()));
    }

    // v0.55.0 エンジニアに日程を聞き直す／（反映前の行は）はじめて聞く（担当企業の担当者だけ）
    public function ask(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        abort_unless(UpperFlow::isHandler($r->user(), $a), 403);
        return $this->back((int) $a->id, UpperFlow::ask($r->user(), $a, $iv, $r->all()));
    }

    // エンジニアの回答の代理（担当企業の担当者だけ）
    public function egAnswer(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        abort_unless(UpperFlow::isHandler($r->user(), $a), 403);
        return $this->back((int) $a->id, UpperFlow::egAnswer($r->user(), (int) $iv->id, $r->all(), true));
    }

    public function sendPv(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        abort_unless(UpperFlow::isHandler($r->user(), $a), 403);
        return $this->back((int) $a->id, UpperFlow::sendPv($r->user(), $a, $iv, $r->all()));
    }

    public function notify(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        abort_unless(UpperFlow::isHandler($r->user(), $a), 403);
        return $this->back((int) $a->id, UpperFlow::notifyEg($r->user(), $a, $iv, $r->all()));
    }

    // ---------- 契約書・契約内容 ----------

    // 担当企業（契約の企業）の担当者だけが足す・消す・直す。読むのは管理者と担当企業の担当者
    private function contractRow(Request $r, int $id, bool $write): object
    {
        $k = DB::table('contracts')->find($id);
        abort_unless($k, 404);
        $u = $r->user();
        abort_unless((($u->role ?? null) === 'ses' && !empty($u->ses_id) && (int) $k->ses_id === (int) $u->ses_id) || (!$write && $u->role === 'admin')
            || (!$write && ($u->role ?? null) === 'eg' && !empty($u->engineer_id) && (int) $k->engineer_id === (int) $u->engineer_id), 403);
        return $k;
    }

    public function addFiles(Request $r, int $id)
    {
        $this->contractRow($r, $id, true);
        $files = array_values(array_filter((array) $r->file('files', [])));
        $label = (string) $r->input('label');
        $why = $files ? ContractFiles::check($files, $label, $id) : '添付するファイルを選んでください。';
        if ($why) return $this->go("/contracts/{$id}", $why, 'bad')->withInput();
        $n = ContractFiles::add($id, $files, $label, $r->user());
        return $this->go("/contracts/{$id}", "契約書を {$n} 件添付しました。");
    }

    public function file(Request $r, int $id, int $fid)
    {
        $this->contractRow($r, $id, false);
        $row = ContractFiles::row($id, $fid);
        abort_unless($row && ContractFiles::canView($r->user(), $row), 404);
        return ContractFiles::download($row);
    }

    public function removeFile(Request $r, int $id, int $fid)
    {
        $this->contractRow($r, $id, true);
        $row = ContractFiles::row($id, $fid);
        abort_unless($row && ContractFiles::canView($r->user(), $row), 404);
        ContractFiles::remove($row, $r->user());
        return $this->go("/contracts/{$id}", '契約書を取り消しました。');
    }

    public function terms(Request $r, int $id)
    {
        $this->contractRow($r, $id, true);
        $errors = [];
        $k = DB::table('contracts')->find($id);
        $caseRow = (object) ['id' => $k->case_id, 'source_ses_id' => DB::table('cases')->where('id', $k->case_id)->value('source_ses_id')];
        $v = UpperFlow::termsInput($r->all(), $errors, CaseHandler::canSeeMoney($r->user(), $caseRow)); // 先方の単価は、見られる企業だけ
        if ($errors) return $this->go("/contracts/{$id}", implode(' ', $errors), 'bad')->withInput();
        DB::table('contracts')->where('id', $id)->update($v);
        N::audit($r->user()->id, 'contract-terms', "#{$id}");
        return $this->go("/contracts/{$id}", '契約内容を保存しました。');
    }
}
