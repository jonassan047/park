<?php

namespace App\Http\Controllers;

use App\Services\CaseMail;
use App\Services\CaseThread;
use App\Services\ContractBoard;
use App\Services\DocFix;
use App\Services\EgOffer;
use App\Services\EngineerDocs;
use App\Services\Matcher;
use App\Services\Notifier as N;
use App\Services\Qa;
use App\Services\UpperBoard;
use App\Services\UpperFlow;
use App\Services\Workflow as W;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// エンジニアの画面：ホーム・案件・上位調整。プロフィール・経験票・スキルシート・やり取りは共通の画面へ
class EgController extends Controller
{
    // 届いた案内メールの単価の文（プロバイダーからの金額は、エンジニアの画面に出さない。v0.16.0）。o は case_offers の別名
    private function priceTextQuery()
    {
        return DB::table('case_mails as m')->whereColumn('m.case_id', 'o.case_id')->whereColumn('m.engineer_id', 'o.engineer_id')->orderByDesc('m.id')->limit(1)->select('m.price_text');
    }

    public function home(Request $r)
    {
        $eid = $r->user()->engineer_id;
        $contract = DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->where('k.engineer_id', $eid)->where('k.status', 'active')->select('k.*', 'c.title')->first();
        // 実績：本人の契約を全社分。契約中を先に、そのあと業務開始日の新しい順（金額の列は画面で使わない）
        $results = ContractBoard::rows(null, ['active', 'ended'], (int) $eid)
            ->sort(fn ($a, $b) => [$a->status !== 'active', $b->start_date, $b->id] <=> [$b->status !== 'active', $a->start_date, $a->id])->values();
        $apps = DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->where('a.engineer_id', $eid)->whereNotIn('a.status', ['rejected', 'withdrawn'])
            ->select('a.*', 'c.title', 'c.code as case_code')->orderByDesc('a.updated_at')->get();
        // v0.44.0 担当者が本人に伝える前の結果は出さない。取りやめた面談は予定に出さない
        $pending = UpperFlow::pendingRelay($apps->pluck('id')->all());
        foreach ($apps as $a) $a->status = UpperFlow::statusFor($r->user(), $a);
        $waiting = $pending->flatten(1)->pluck('interview_id')->filter()->all();
        $ivs = DB::table('interviews as iv')->join('applications as a', 'a.id', '=', 'iv.application_id')->join('cases as c', 'c.id', '=', 'a.case_id')
            ->where('a.engineer_id', $eid)->whereNotIn('a.status', ['rejected', 'withdrawn'])
            ->where(fn ($q) => $q->where('iv.result', 'pending')->orWhereIn('iv.id', $waiting))
            ->where(fn ($q) => $q->whereNull('iv.stage')->orWhere('iv.stage', '!=', 'canceled'))
            ->select('iv.*', 'c.title', 'c.code as case_code', 'a.case_id')->orderBy('iv.scheduled_at')->get()
            ->map(fn ($iv) => UpperFlow::viewInterview($r->user(), $iv, DB::table('cases')->find($iv->case_id), $pending->get($iv->application_id, collect())));
        return view('eg.home', [
            'results' => $results,
            'e' => DB::table('engineers')->find($eid), 'check' => Qa::sheetCheck($eid), 'contract' => $contract,
            'offers' => DB::table('case_offers as o')->join('cases as c', 'c.id', '=', 'o.case_id')->where('o.engineer_id', $eid)->whereIn('o.status', ['sent', 'viewed'])
                ->where('c.status', 'open')->select('o.*', 'c.title', 'c.start_date', 'c.code as case_code')->selectSub($this->priceTextQuery(), 'price_text')->orderByDesc('o.sent_at')->get(),
            'apps' => $apps,
            'ivs' => $ivs,
            'needFollow' => $contract && !DB::table('follow_ups')->where('contract_id', $contract->id)->exists(),
            'historyTodo' => W::historyTodo($eid),
            'docNotes' => \App\Services\EngineerDocs::refreshNotes((int) $eid), // v0.62.6
            'projectCount' => DB::table('engineer_projects')->where('engineer_id', $eid)->count(),
            'unread' => DB::table('messages')->where('engineer_id', $eid)->where('read_by_eg', false)->count(),
        ]);
    }

    // 古い入口：同意は「足りない項目の画面」で取る（個人情報の取り扱いへの同意と、登録の内容の確認を兼ねる）
    public function consentForm(Request $r)
    {
        return redirect('/register/complete');
    }

    public function consent(Request $r)
    {
        return redirect('/register/complete');
    }

    public function offers(Request $r)
    {
        $eid = $r->user()->engineer_id;
        // 案件のやり取り：発言の数と、未読（相手側の発言で、まだ読んでいないもの）の数
        $posts = fn () => DB::table('case_thread_posts as p')->join('case_threads as t', 't.id', '=', 'p.thread_id')->whereColumn('t.case_id', 'o.case_id')->where('t.engineer_id', $eid);
        $list = DB::table('case_offers as o')->join('cases as c', 'c.id', '=', 'o.case_id')->where('o.engineer_id', $eid)
            ->select('o.*', 'c.title', 'c.start_date', 'c.status as case_status', 'c.code as case_code')
            ->selectSub($this->priceTextQuery(), 'price_text')
            ->selectSub($posts()->selectRaw('count(*)'), 'thread_posts')
            ->selectSub($posts()->where('p.from_side', '!=', 'eg')->where('p.read_by_eg', false)->selectRaw('count(*)'), 'thread_unread')
            ->orderByDesc('o.sent_at')->get();
        $why = EgOffer::forList((int) $eid, $list);
        return view('eg.offers', compact('list', 'why'));
    }

    // 「案件」の 3 つの画面で共通：自分に案内が無い案件は 404。開いたら案内を既読にする（案件の画面と同じ）
    private function offerTarget(Request $r, int $caseId): array
    {
        $eid = (int) $r->user()->engineer_id;
        $c = DB::table('cases')->find($caseId);
        $offer = $c ? EgOffer::offer($caseId, $eid) : null;
        abort_unless($offer, 404);
        if ($offer->status === 'sent') {
            DB::table('case_offers')->where('id', $offer->id)->update(['status' => 'viewed', 'viewed_at' => now_str()]);
            $offer->status = 'viewed';
        }
        $e = DB::table('engineers')->find($eid);
        return ['c' => $c, 'e' => $e, 'offer' => $offer, 'app' => EgOffer::application($caseId, $eid),
            'fit' => Matcher::score($c, $e), 'price' => CaseMail::priceFor($c, $eid)];
    }

    public function applyForm(Request $r, int $case)
    {
        $d = $this->offerTarget($r, $case);
        return view('eg.offer-apply', $d + ['why' => EgOffer::applyWhy($d['c'], $d['e'], $d['offer'], $d['app'])]);
    }

    public function declineForm(Request $r, int $case)
    {
        $d = $this->offerTarget($r, $case);
        return view('eg.offer-decline', $d + ['why' => EgOffer::declineWhy($d['c'], $d['offer'], $d['app'])]);
    }

    // 問合：今の「担当者とのやり取り」（case_threads）をそのまま使う。書けないときも履歴は読める
    public function questionForm(Request $r, int $case)
    {
        $d = $this->offerTarget($r, $case);
        $u = $r->user();
        $threads = CaseThread::withPosts(CaseThread::threadsFor($u, $case, $d['e']), $d['e']);
        foreach ($threads as $t) CaseThread::markRead($u, $t);
        return view('eg.offer-question', $d + ['threads' => $threads, 'why' => CaseThread::canPost($u, $d['c'], $d['e'])]);
    }

    public function applications(Request $r)
    {
        $all = UpperBoard::forEngineer((int) $r->user()->engineer_id);
        [$list, $pager] = page_slice($all);
        // v0.57.0 進んでいる面談（段階の帯とボタン）は、ページに関係なく全部から。「回答・確認が必要な面談」の表はやめた
        $running = $all->filter(fn ($a) => $a->progress !== null);
        return view('eg.applications', compact('list', 'pager', 'running'));
    }

    // 自分の契約の一覧（2026-12-14 TEZZO）。金額は出さない。詳細（契約書）へのリンクつき
    public function contracts(Request $r)
    {
        $list = DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->where('k.engineer_id', $r->user()->engineer_id)
            ->select('k.*', 'c.code as case_code', 'c.title')->orderBy('k.status')->orderByDesc('k.id')->get();
        return view('eg.contracts', compact('list'));
    }

    // ---------- 面談の日程の回答（v0.44.0） ----------

    // 自分の面談だけ
    private function interviewTarget(Request $r, int $id): array
    {
        $iv = DB::table('interviews')->find($id);
        abort_unless($iv, 404);
        $a = W::loadApp((int) $iv->application_id);
        abort_unless($a && (int) $a->engineer_id === (int) $r->user()->engineer_id, 403);
        return [$iv, $a];
    }

    public function answerForm(Request $r, int $id)
    {
        [$iv, $a] = $this->interviewTarget($r, $id);
        $case = DB::table('cases')->find($a->case_id);
        $pending = UpperFlow::pendingRelay([$a->id])->get($a->id, collect());
        $view = UpperFlow::viewInterview($r->user(), $iv, $case, $pending); // エンジニアに見せる行（伝える前のことは出さない）
        $mine = clone $a;
        $mine->status = UpperFlow::statusFor($r->user(), $a);
        return view('eg.interview-answer', [
            'a' => $a, 'iv' => $view,
            // 段階の帯と、エンジニアに聞いた候補
            'progress' => UpperFlow::progress($mine, $view, collect(), collect(), true),
            'asked' => UpperFlow::askedSlots($iv),
            'textFn' => fn (?string $t) => UpperFlow::scrubForHome($t, $case),
            // v0.56.0 反映前の pv_offered も、すぐ回答できる
            'open' => in_array($view->stage, ['pv_offered', 'eg_asked', 'eg_answered'], true) && !in_array($a->status, ['rejected', 'withdrawn'], true),
        ]);
    }

    // ---------- 書類の修正のお願い（v0.60.0） ----------

    // 自分の依頼だけ。ほかの人の依頼は 404（あることも教えない）
    private function fixOfMine(Request $r, int $id): object
    {
        $fix = DocFix::find($id);
        abort_unless($fix && (int) $fix->engineer_id === (int) $r->user()->engineer_id, 404);
        return $fix;
    }

    public function docFix(Request $r, int $id)
    {
        $fix = $this->fixOfMine($r, $id);
        $case = DB::table('cases')->find($fix->case_id);
        $by = $fix->requested_by ? DB::table('users')->find($fix->requested_by) : null;
        return view('eg.doc-fix', [
            'fix' => $fix, 'c' => $case, 'eid' => (int) $fix->engineer_id, 'docs' => DocFix::docsText($fix),
            // プロバイダーの企業名・担当者・メールは、本人の画面に出さない
            'note' => UpperFlow::scrubForHome((string) $fix->note, $case),
            'by' => $by ? staff_label($by) : '',
            // v0.60.1 依頼のあとにアップロードしたファイル（種類ごと）と、前に上げた最新の版（参考）
            'uploaded' => $uploaded = DocFix::uploadedSince($fix),
            'older' => collect($uploaded)->map(fn ($rows, $k) => EngineerDocs::official((int) $fix->engineer_id, $k)->first(fn ($f) => (string) $f->created_at <= (string) $fix->requested_at))->all(),
        ]);
    }

    // v0.60.1 依頼の画面から、直したファイルをアップロードする（依頼中の、本人の依頼だけ）
    public function docFixUpload(Request $r, int $id)
    {
        $fix = $this->fixOfMine($r, $id);
        $r->validate(['file' => EngineerDocs::UPLOAD_RULE, 'title' => EngineerDocs::UPLOAD_TITLE_RULE], [], ['file' => 'ファイル', 'title' => '題名']);
        $res = DocFix::upload($r->user(), $fix, $r->file('file'), (string) $r->input('kind'), (string) str_in($r->input('title')));
        return $this->go("/eg/doc-fixes/{$id}", $res['msg'], $res['type']);
    }

    public function docFixReport(Request $r, int $id)
    {
        $fix = $this->fixOfMine($r, $id);
        $res = DocFix::report($r->user(), $fix, str_in($r->input('note')));
        return $this->go("/eg/doc-fixes/{$id}", $res['msg'], $res['type']);
    }

    public function answer(Request $r, int $id)
    {
        [$iv, $a] = $this->interviewTarget($r, $id);
        if (in_array($a->status, ['rejected', 'withdrawn'], true)) return $this->go("/eg/interviews/{$id}/answer", 'この応募は終わっています。', 'bad');
        $res = UpperFlow::egAnswer($r->user(), (int) $iv->id, $r->all(), false);
        $go = $this->go("/eg/interviews/{$id}/answer", $res['msg'], $res['type']);
        return $res['type'] === 'bad' ? $go->withInput() : $go;
    }
}
