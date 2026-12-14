<?php

namespace App\Http\Controllers;

use App\Services\ContractFiles;
use App\Services\Notifier as N;
use App\Services\Qa;
use App\Services\UpperFlow;
use App\Services\Workflow as W;
use App\Support\Perms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 選考の流れ：応募 → 書類 → 面談（Q&A） → 成約（契約） → 延長・フォロー、と請求書
class PipelineController extends Controller
{
    const OPEN = ['applied', 'submitted', 'doc_passed', 'interview', 'interviewed'];

    private function app(Request $r, int $id)
    {
        $a = W::loadApp($id);
        abort_unless($a, 404);
        abort_unless(Perms::app($r->user(), $a), 403);
        return $a;
    }

    // v0.44.0 上位調整で動いている応募は、受注企業ではない担当者には操作させない
    const LOCKED = 'この応募は、担当企業の担当者が上位調整で進めます。';

    public function show(Request $r, int $id)
    {
        $a = $this->app($r, $id);
        // この応募のもとになった案内メール（あれば）。受注 SES の担当者には、そこからプロバイダーへの返信を作るボタンを出す
        $cm = DB::table('case_mails')->where('case_id', $a->case_id)->where('engineer_id', $a->engineer_id)->orderByDesc('id')->first();
        $case = $cm ? DB::table('cases')->find($a->case_id) : null;
        $canProvider = $cm && $case && \App\Services\UpperFlow::isHandler($r->user(), $a); // v0.45.1 プロバイダーへの返信を作れるのは担当企業の担当者
        // v0.44.0 エンジニアと、受注企業ではない担当者には、先方との内部の記録と、本人に伝える前の結果を出さない
        $u = $r->user();
        $uc = DB::table('cases')->find($a->case_id);
        $outsider = UpperFlow::isOutsider($u, $uc);
        $pending = UpperFlow::pendingRelay([$id])->get($id, collect());
        // 次の手順・取り下げの欄は、見えている状態で決める（欄が消えると、伝える前の合格に気づけてしまう。v0.44.0）
        $open = in_array(UpperFlow::statusFor($u, $a), self::OPEN);
        if ($outsider) $a->status = UpperFlow::statusFor($u, $a);
        $hidden = $outsider ? ['pv_question', 'pv_answer', 'pv_decline', 'pv_ok'] : [];
        if ($outsider && $pending->isNotEmpty()) $hidden[] = 'interviewed';
        return view('pipeline.application', [
            'cm' => $canProvider ? $cm : null,
            'pm' => $canProvider ? DB::table('provider_mails')->where('case_mail_id', $cm->id)->orderByDesc('id')->first() : null,
            'a' => $a, 'open' => $open, 'locked' => UpperFlow::lockedFor($u, $a),
            'upperLink' => $u->role !== 'eg' && UpperFlow::canView($u, $a, $uc),
            'events' => DB::table('application_events as ev')->leftJoin('users as u', 'u.id', '=', 'ev.user_id')->where('application_id', $id)
                ->when($u->role === 'eg', fn ($q) => $q->where('ev.status', '!=', 'note')) // 担当者のメモは本人に出さない
                ->whereNotIn('ev.status', $hidden)
                ->select('ev.*', 'u.name')->orderBy('ev.id')->get(),
            'ivs' => DB::table('interviews')->where('application_id', $id)->orderBy('round')->get()->map(fn ($iv) => UpperFlow::viewInterview($u, $iv, $uc, $pending)),
            'contract' => DB::table('contracts')->where('application_id', $id)->first(),
            'sheetUrl' => url("/engineers/{$a->engineer_id}/sheet?case={$a->case_id}&anon=1"),
        ]);
    }

    public function status(Request $r, int $id)
    {
        $a = $this->app($r, $id);
        $st = (string) $r->input('status');
        if (!in_array($st, ['submitted', 'doc_passed', 'rejected'])) return redirect("/applications/$id");
        if (UpperFlow::lockedFor($r->user(), $a)) return $this->go("/applications/$id", self::LOCKED, 'bad');
        W::setStatus($id, $st, $r->user(), (string) $r->input('reason'), (string) $r->input('note'));
        return $this->go("/applications/$id", '「'.lbl('appStatus', $st).'」にしました。');
    }

    public function withdraw(Request $r, int $id)
    {
        $a = $this->app($r, $id);
        if (UpperFlow::lockedFor($r->user(), $a)) return $this->go("/applications/$id", self::LOCKED, 'bad'); // エンジニア本人の取り下げは今までどおり
        // 本人に伝える前の合格は、本人には選考中。契約の登録が無ければ取り下げられ、未伝達の合格は伝えなくてよい扱いにする（v0.44.0）
        if (in_array(UpperFlow::statusFor($r->user(), $a), self::OPEN) && !DB::table('contracts')->where('application_id', $id)->exists()) {
            W::setStatus($id, 'withdrawn', $r->user(), '', (string) $r->input('note'));
            DB::table('pv_replies')->where('application_id', $id)->where('kind', 'result_ok')->whereNull('relayed_at')->update(['relay_needed' => 0]);
        }
        return $this->go("/applications/$id", '取り下げました。');
    }

    public function note(Request $r, int $id)
    {
        $this->app($r, $id);
        if (str_in($r->input('note'))) W::addEvent($id, 'note', str_in($r->input('note')), $r->user());
        return $this->go("/applications/$id", '残しました。');
    }

    public function interview(Request $r, int $id)
    {
        $a = $this->app($r, $id);
        if (!in_array($a->status, ['applied', 'submitted', 'doc_passed', 'interview', 'interviewed'])) return $this->go("/applications/$id", 'この応募は終わっています。', 'bad');
        if (UpperFlow::lockedFor($r->user(), $a)) return $this->go("/applications/$id", self::LOCKED, 'bad');
        try {
            $ivId = W::scheduleInterview($id, $r->all(), $r->user());
        } catch (\RuntimeException $e) {
            return $this->go("/applications/$id", $e->getMessage(), 'bad')->withInput();
        }
        return $this->go("/interviews/$ivId", '面談依頼を記録し、面談スクリプト（想定質問と答え方）を作りました。中身を確かめて、必要なら直してください。エンジニアにも知らせました。');
    }

    // 面談の日程・候補を直す（権限は iv() の Perms::app）
    public function schedule(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        if (!in_array($a->status, self::OPEN)) return $this->go("/interviews/$id", 'この応募は終わっています。', 'bad');
        if ($iv->result !== 'pending') return $this->go("/interviews/$id", '結果を記録した面談の日程は直せません。', 'bad');
        if (UpperFlow::lockedFor($r->user(), $a)) return $this->go("/interviews/$id", 'この面談の日程は、担当企業の担当者が上位調整で進めます。', 'bad');
        $res = W::updateInterview($id, $r->all(), $r->user());
        $back = $this->go("/interviews/$id", $res['msg'], $res['type']);
        return $res['type'] === 'bad' ? $back->withInput() : $back;
    }

    public function contract(Request $r, int $id)
    {
        $a = $this->app($r, $id);
        if (UpperFlow::lockedFor($r->user(), $a)) return $this->go("/applications/$id", self::LOCKED, 'bad');
        try {
            $kid = W::makeContract($id, $r->all(), $r->user());
            return $this->go("/contracts/$kid", '契約を記録しました。おめでとうございます。');
        } catch (\RuntimeException $e) {
            return $this->go("/applications/$id", $e->getMessage(), 'bad');
        }
    }

    // ---------- 面談（Q&A） ----------
    private function iv(Request $r, int $id)
    {
        $iv = DB::table('interviews')->find($id);
        abort_unless($iv, 404);
        return [$iv, $this->app($r, $iv->application_id)];
    }

    public function interviewShow(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        $qa = json_decode($iv->qa_json ?: '[]', true);
        $homeOnly = UpperFlow::lockedFor($r->user(), $a);
        $pending = UpperFlow::pendingRelay([$a->id])->get($a->id, collect());
        $iv = UpperFlow::viewInterview($r->user(), $iv, DB::table('cases')->find($a->case_id), $pending);
        $upperLink = $r->user()->role !== 'eg';
        return view('pipeline.interview', compact('iv', 'a', 'qa', 'homeOnly', 'upperLink'));
    }

    public function qa(Request $r, int $id)
    {
        [$iv] = $this->iv($r, $id);
        $cats = (array) $r->input('category', []); $qs = (array) $r->input('q', []); $hints = (array) $r->input('hint', []);
        $qa = [];
        foreach ($qs as $i => $q) if (trim((string) $q) !== '') $qa[] = ['category' => (string) ($cats[$i] ?? ''), 'q' => trim($q), 'hint' => trim((string) ($hints[$i] ?? ''))];
        DB::table('interviews')->where('id', $id)->update(['qa_json' => json_encode($qa, JSON_UNESCAPED_UNICODE)]);
        return $this->go("/interviews/$id", 'Q&A を保存しました。');
    }

    public function regen(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        // v0.44.0 想定質問は本人と所属企業も読むので、上位調整の面談は先方の名前を消した議題から作る
        $note = empty($iv->stage) ? $iv->request_note : UpperFlow::scrubForHome($iv->request_note, DB::table('cases')->find($a->case_id));
        DB::table('interviews')->where('id', $id)->update(['qa_json' => json_encode(Qa::generate($a->case_id, $a->engineer_id, $note), JSON_UNESCAPED_UNICODE)]);
        return $this->go("/interviews/$id", '作り直しました。');
    }

    public function memo(Request $r, int $id)
    {
        $this->iv($r, $id);
        DB::table('interviews')->where('id', $id)->update(['eg_memo' => str_in($r->input('eg_memo'))]);
        return $this->go("/interviews/$id", '保存しました。');
    }

    public function result(Request $r, int $id)
    {
        [$iv, $a] = $this->iv($r, $id);
        if (UpperFlow::lockedFor($r->user(), $a)) return $this->go("/interviews/$id", 'この面談の結果は、担当企業の担当者が上位調整で記録します。', 'bad');
        W::interviewResult($id, $r->input('result') === 'fail' ? 'fail' : 'pass', str_in($r->input('feedback')), $r->user());
        return $this->go("/applications/{$iv->application_id}", '結果を記録しました。');
    }

    // ---------- 契約（延長・終了・成約後のフォロー） ----------
    private function contractRow(Request $r, int $id)
    {
        $k = DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->join('engineers as e', 'e.id', '=', 'k.engineer_id')
            ->join('ses_companies as s', 's.id', '=', 'k.ses_id')->where('k.id', $id)->select('k.*', 'c.title', 'c.code as case_code', 'c.source_ses_id as case_source_ses_id', 'e.name as eg_name', 'e.code as eg_code', 'e.initials', 'e.ses_id as eg_ses_id', 's.name as ses_name', 's.code as ses_code')->first();
        abort_unless($k, 404);
        // v0.45.1 契約を見られるのは、契約の企業（担当企業）・管理者・本人だけ。案件を振った企業は見られない
        abort_unless(Perms::app($r->user(), $k), 403);
        return $k;
    }

    public function contractShow(Request $r, int $id)
    {
        $k = $this->contractRow($r, $id);
        $fus = DB::table('follow_ups as f')->leftJoin('users as u', 'u.id', '=', 'f.by_user')->where('contract_id', $id)->select('f.*', 'u.name')->orderByDesc('f.id')->get();
        $source = $r->user()->role === 'ses'; // 契約の企業の担当者（上で Perms::app を通っている）
        // v0.45.1 契約書は、添付した企業の担当者と管理者だけ
        $files = $r->user()->role === 'admin' ? ContractFiles::listFor($id) : ($source ? ContractFiles::listFor($id, (int) $r->user()->ses_id) : ($r->user()->role === 'eg' ? ContractFiles::listFor($id, (int) $k->ses_id) : collect()));
        return view('pipeline.contract', compact('k', 'fus', 'source', 'files'));
    }

    public function extend(Request $r, int $id)
    {
        $this->contractRow($r, $id);
        W::extendContract($id, (int) $r->input('months', 3), $r->user());
        return $this->go("/contracts/$id", '延長を記録しました。');
    }

    public function end(Request $r, int $id)
    {
        $this->contractRow($r, $id);
        W::endContract($id, $r->all(), $r->user());
        return $this->go("/contracts/$id", '終了にしました。');
    }

    // v0.61.0 契約満了の登録（プロバイダーから満了の通知が来たとき。契約の企業の担当者と管理者）
    public function expire(Request $r, int $id)
    {
        $k = $this->contractRow($r, $id);
        abort_unless($r->user()->role === 'admin' || $r->user()->role === 'ses', 403);
        if ($k->status !== 'active') return $this->go("/contracts/$id", 'この契約はすでに終了しています。', 'bad');
        $date = trim((string) $r->input('expire_date'));
        $okDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
        if (!$okDate) return $this->go("/contracts/$id", '満了日を入れてください。', 'bad')->withInput();
        if ($date < substr((string) $k->start_date, 0, 10)) return $this->go("/contracts/$id", '満了日が、業務開始日より前です。', 'bad')->withInput();
        $reason = str_in($r->input('expire_reason'));
        if ($reason !== null && mb_strlen($reason) > 500) return $this->go("/contracts/$id", '理由は 500 文字までです。', 'bad')->withInput();
        W::registerExpiry($id, $date, $reason, $r->user());
        return $this->go("/contracts/$id", $date <= today_str() ? '契約満了を登録し、契約を終了にしました。' : '契約満了を登録しました。満了日までは稼働中のまま、EG検索に提案できる人として出ます。');
    }

    public function expireCancel(Request $r, int $id)
    {
        $this->contractRow($r, $id);
        abort_unless($r->user()->role === 'admin' || $r->user()->role === 'ses', 403);
        W::cancelExpiry($id, $r->user());
        return $this->go("/contracts/$id", '契約満了の登録を取り消しました。');
    }

    public function followup(Request $r, int $id)
    {
        $k = $this->contractRow($r, $id);
        $mood = int_or_null($r->input('mood'));
        DB::table('follow_ups')->insert(['contract_id' => $id, 'at' => now_str(), 'mood' => $mood, 'troubles' => str_in($r->input('troubles')), 'note' => str_in($r->input('note')), 'by_user' => $r->user()->id]);
        if (($mood !== null && $mood <= 2) || str_in($r->input('troubles'))) {
            N::toAdmins('フォロー：困りごとがあります'.\App\Services\Ids::tag($k->code),"{$k->eg_name}（{$k->title}）：".(str_in($r->input('troubles')) ?? '調子が良くない'), "/contracts/$id", true, 'followup');
        }
        return $this->go("/contracts/$id", '記録しました。');
    }

    // ---------- 請求書（印刷用） ----------
    public function invoice(Request $r, int $id)
    {
        $inv = DB::table('invoices as i')->join('ses_companies as s', 's.id', '=', 'i.ses_id')->where('i.id', $id)->select('i.*', 's.name as ses_name')->first();
        abort_unless($inv, 404);
        if ($r->user()->role === 'ses') abort_unless((int) $inv->ses_id === (int) $r->user()->ses_id && $inv->status !== 'draft', 403);
        return view('pipeline.invoice', ['inv' => $inv, 'items' => json_decode($inv->items_json, true)]);
    }
}
