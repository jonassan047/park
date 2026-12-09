<?php

namespace App\Http\Controllers;

use App\Services\AiJobs;
use App\Services\ApplyAnswers;
use App\Services\ReplyCheck;
use App\Services\CaseMail as CM;
use App\Services\CaseAi;
use App\Services\CaseParser;
use App\Services\CaseSearch;
use App\Services\CaseThread;
use App\Services\EgOffer;
use App\Services\Ids;
use App\Services\Matcher;
use App\Services\Notifier as N;
use App\Services\CaseHandler;
use App\Services\Registration;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use App\Support\CaseConfirm;
use App\Support\CaseExp;
use App\Support\Perms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 案件：登録（メール本文の取り込み）・詳細・マッチングと配信・応募
class CaseController extends Controller
{
    // 管理者は案件を見るだけ（登録・取り込み・応募の代行はできない。v0.35.0）
    private function notForAdmin(Request $r): void
    {
        abort_if($r->user()->role === 'admin', 403);
    }

    // プロバイダーの選び肢（ID 企業名）。案件の登録・編集の先頭で必須
    private function providerList(): array
    {
        $o = [];
        foreach (DB::table('providers')->orderBy('name')->orderBy('id')->get(['id', 'code', 'name']) as $p) $o[$p->id] = trim(($p->code ? $p->code.' ' : '').$p->name);
        return $o;
    }

    // 選ばれたプロバイダーが実在するか。問題があれば文を返す
    private function providerError(Request $r): ?string
    {
        $pid = int_or_null($r->input('provider_id'));
        if (!$pid) return 'プロバイダーを選んでください。';
        return DB::table('providers')->where('id', $pid)->exists() ? null : '選んだプロバイダーが見つかりません。選び直してください。';
    }

    public function create(Request $r)
    {
        $this->notForAdmin($r);
        return view('cases.form', ['c' => (object) [], 'action' => '/cases', 'submit' => '登録する', 'providers' => $this->providerList(), 'import' => true]);
    }

    public function import(Request $r)
    {
        $this->notForAdmin($r);
        $c = (object) (CaseParser::parse($r->input('raw_text')) + ['raw_text' => $r->input('raw_text')]);
        $found = $c->detected ?? [];
        $confirmLines = array_filter(preg_split('/\R/u', (string) ($c->confirm_items ?? '')), fn ($x) => trim($x) !== '');
        $nMarked = count(array_filter($confirmLines, fn ($x) => CaseConfirm::side($x) !== null)); // スキル登録に該当する項目が無い必須・尚可（M019）
        $nConfirm = count($confirmLines) - $nMarked;
        $expText = [];
        if (!empty($c->required_exp)) $expText[] = implode('、', CaseExp::split($c->required_exp)).'（必須）';
        if (!empty($c->preferred_exp)) $expText[] = implode('、', CaseExp::split($c->preferred_exp)).'（尚可）';
        session()->now('flash', ['msg' => '取り込みました。内容を確かめて、足りないところを直してから登録してください。'.($found ? '本文から見つかった技術：'.implode('、', $found).'（必須に無いものは尚可に入れました）。' : '')
            .($expText ? '本文の必須・尚可から見つかった業務：'.implode('、', $expText).'。' : '')
            .($nConfirm ? "マスタに当たらない文 {$nConfirm} 件は「エンジニアに確認」に入れました。" : '')
            .($nMarked ? "スキル登録に該当する項目が無い必須・尚可 {$nMarked} 件も「エンジニアに確認」に入れました。" : '')
            .($nMarked && empty($c->required_skills) && empty($c->required_exp) ? '【注意】必須が0項目になりました。このままだと、エンジニア検索では対象の全員が合格になります。' : '')
            .(CaseAi::blocked((object) ['raw_text' => $r->input('raw_text')]) === null ? '登録すると、手元の AI が必須・尚可を読み直します（1件 1分ほど）。結果は案件の画面に出ます。' : ''), 'type' => 'ok']);
        return view('cases.form', ['c' => $c, 'action' => '/cases', 'submit' => '登録する', 'providers' => $this->providerList(), 'import' => false]);
    }

    public function store(Request $r)
    {
        $this->notForAdmin($r);
        if ($e = $this->providerError($r)) return back()->withInput()->with('flash', ['msg' => $e, 'type' => 'bad']);
        if (!str_in($r->input('title'))) return $this->go('/cases/new', '案件名を入れてください。', 'bad');
        $id = W::saveCase($r->all(), $r->user());
        $queued = CaseAi::queue($id, $r->user(), true); // 本文があれば、手元の AI に必須・尚可を読み直してもらう（入れられなくても登録は成功）
        return $this->go("/cases/$id", '登録しました。続けて「エンジニアに案内する」で、合うエンジニアにメールで案内できます。'
            .($queued ? ' 手元の AI が必須・尚可を読み直しています。' : '').$this->zeroNotice($id));
    }

    private function load(int $id) { $c = DB::table('cases')->find($id); abort_unless($c, 404); return $c; }

    // v0.40.0 提案メールを送った案件は、内容を直せない（募集の状態は［詳細］の画面で変えられる）。直せるなら null
    private function sentLock(Request $r, object $c)
    {
        if (CaseSearch::openPhase($r->user(), $c) !== 'sent') return null;
        return $this->go("/cases/{$c->id}/sheet", '提案メールを送った案件は、内容を直せません。募集の状態は［詳細］の画面で変えられます。', 'bad');
    }

    // 案件票の［詳細］（v0.40.0）：全項目を読むだけの画面。受注 SES の担当者には、元の案件メールと「募集の状態」の変更も出す
    public function sheet(Request $r, int $id)
    {
        $u = $r->user();
        $c = DB::table('cases as c')->leftJoin('ses_companies as s', 's.id', '=', 'c.source_ses_id')->leftJoin('users as ru', 'ru.id', '=', 'c.registered_by')->where('c.id', $id)
            ->select('c.*', 's.name as ses_name', 's.code as ses_code', 'ru.name as reg_name', 'ru.staff_code as reg_code')->first();
        abort_unless($c, 404);
        abort_unless(Perms::caseView($u, $c), 403);
        $canMail = CM::canSend($u, $c);
        // v0.45.1 先方（プロバイダー）の企業名・担当者：案件の画面と同じ条件で、紹介の依頼を受けた企業にも見せる（金額・元のメールは出さない）
        $referred = $u->role === 'ses' && !$canMail
            && DB::table('case_search_staff')->where('case_id', $id)->where('partner_ses_id', (int) $u->ses_id)->whereNotNull('sent_at')->exists();
        $providerInfo = $referred && $c->provider_id ? DB::table('providers')->find($c->provider_id) : null;
        return view('cases.sheet', ['c' => $c, 'canMail' => $canMail, 'canEdit' => Perms::caseEdit($u, $c), 'sent' => CaseSearch::openPhase($u, $c) === 'sent', 'providerInfo' => $providerInfo]);
    }

    public function edit(Request $r, int $id)
    {
        $c = $this->load($id);
        abort_unless(Perms::caseEdit($r->user(), $c), 403);
        if ($back = $this->sentLock($r, $c)) return $back;
        return view('cases.form', ['c' => $c, 'action' => "/cases/$id", 'submit' => '保存する', 'providers' => $this->providerList(), 'import' => false]);
    }

    public function update(Request $r, int $id)
    {
        $c = $this->load($id);
        abort_unless(Perms::caseEdit($r->user(), $c), 403);
        if ($back = $this->sentLock($r, $c)) return $back;
        if ($e = $this->providerError($r)) return back()->withInput()->with('flash', ['msg' => $e, 'type' => 'bad']);
        W::saveCase($r->all(), $r->user(), $id);
        $new = (string) DB::table('cases')->where('id', $id)->value('raw_text');
        if ($new !== (string) $c->raw_text) CaseAi::queue($id, $r->user(), true); // 本文を変えたときだけ、読み直しを入れ直す
        // 前は0項目でなかったのに、0項目になったときだけ知らせる
        $wasZero = !$c->required_skills && !CaseExp::split($c->required_exp ?? null);
        return $this->go("/cases/$id", '保存しました。'.(!$wasZero ? $this->zeroNotice($id) : ''));
    }

    // 必須が0項目になり、「エンジニアに確認」に印つきの行（M019）があるときの知らせ
    private function zeroNotice(int $id): string
    {
        $after = DB::table('cases')->find($id);
        $zero = !$after->required_skills && !CaseExp::split($after->required_exp ?? null)
            && array_filter(preg_split('/\R/u', (string) $after->confirm_items), fn ($x) => CaseConfirm::side($x) !== null);
        return $zero ? '【注意】必須が0項目になりました。このままだと、エンジニア検索では対象の全員が合格になります。' : '';
    }

    // 「AI に読み直してもらう」ボタン
    public function aiParse(Request $r, int $id)
    {
        $c = $this->load($id);
        abort_unless(Perms::caseEdit($r->user(), $c), 403);
        if ($back = $this->sentLock($r, $c)) return $back; // v0.40.0 送った案件は、AI の読み直しでも内容を変えない
        if ($why = CaseAi::blocked($c)) return $this->go("/cases/$id#ai", $why, 'bad');
        if (!CaseAi::queue($id, $r->user())) return $this->go("/cases/$id#ai", 'すでに AI が読み直しています。結果が出るまでお待ちください。', 'bad');
        return $this->go("/cases/$id#ai", 'AI に読み直しを頼みました。手元の PC の AI が順に作業し、終わると必須・尚可がそのまま入れ替わります（1件 1〜4分ほどかかります）。');
    }

    public function show(Request $r, int $id)
    {
        $u = $r->user();
        $c = DB::table('cases as c')->leftJoin('ses_companies as s', 's.id', '=', 'c.source_ses_id')->leftJoin('users as ru', 'ru.id', '=', 'c.registered_by')->where('c.id', $id)
            ->select('c.*', 's.name as ses_name', 's.code as ses_code', 'ru.name as reg_name', 'ru.staff_code as reg_code')->first();
        abort_unless($c, 404);
        abort_unless(Perms::caseView($u, $c), 403);

        $apps = DB::table('applications as a')->join('engineers as e', 'e.id', '=', 'a.engineer_id')->join('ses_companies as s', 's.id', '=', 'a.ses_id')
            ->where('a.case_id', $id)->select('a.*', 'e.name as eg_name', 'e.code as eg_code', 'e.ses_id as eg_ses_id', 's.name as ses_name')->orderBy('a.id');
        if ($u->role === 'ses') $apps->where('a.ses_id', $u->ses_id);
        if ($u->role === 'eg') $apps->where('a.engineer_id', $u->engineer_id);
        // 案内メールの記録：受注 SES の担当者は操作もでき、管理者は読むだけ（v0.11.0）
        $appRows = $apps->get();
        foreach ($appRows as $a) $a->status = \App\Services\UpperFlow::statusFor($u, $a); // 合格を伝える前は、所属企業には出さない（v0.44.0）
        $data = ['c' => $c, 'apps' => $appRows, 'canMail' => CM::canSend($u, $c)];
        // v0.45.1 紹介の依頼を受けた企業（受注企業ではない）：自社のエンジニアについて、先方への提案・上位調整・契約まで自社で進める（自社案件と同じ）
        $data['referred'] = $u->role === 'ses' && !$data['canMail']
            && DB::table('case_search_staff')->where('case_id', $id)->where('partner_ses_id', (int) $u->ses_id)->whereNotNull('sent_at')->exists();
        $data['canHandle'] = $data['canMail'] || $data['referred']; // 自社のエンジニアの案内・返事・先方への返信を扱える
        $data['seesMoney'] = CaseHandler::canSeeMoney($u, $c); // 金額・元のメール（K3 の仮置きは config の1か所）
        // 先方（プロバイダー）の企業名・担当者・メールアドレス：振られた企業にも見せる（TEZZO 2026-12-09）
        $data['providerInfo'] = $data['referred'] && $c->provider_id ? DB::table('providers')->find($c->provider_id) : null;
        $data['canSeeMails'] = $data['canHandle'] || $u->role === 'admin';
        $data['phase'] = \App\Services\CaseSearch::openPhase($u, $c); // v0.38.8 絞込み／送信済（01_Rules/ダッシュボードの表示.md の3章）
        if ($data['canSeeMails']) {
            // v0.45.1 SES・担当者に出すのは自社のエンジニアの分だけ（案件を振った先のエンジニアの案内・返事は、受注企業に出さない）。管理者は全部
            $q = DB::table('case_mails as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->join('ses_companies as s', 's.id', '=', 'e.ses_id')
                ->where('m.case_id', $id)->select('m.*', 'e.name', 'e.initials', 'e.code as eg_code', 's.name as ses_name')->orderByDesc('m.id');
            if ($u->role === 'ses') $q->where('e.ses_id', (int) $u->ses_id);
            $q->addSelect('e.ses_id as eg_ses_id', 'e.email as eg_email', 'e.status as eg_status', 'e.suspended_at as eg_suspended_at'); // v0.40.0 送信済の画面の「案件提案先」（プロパー）に出す
            $q->selectSub(DB::table('users as eu')->whereColumn('eu.engineer_id', 'e.id')->select('eu.email')->limit(1), 'eg_user_email');
            $data['mails'] = $q->get()->map(function ($m) use ($u, $c) {
                // 管理者が送った他社の人は、受注 SES には名前・書類を出さない（グループの人と同じ扱い）
                if ($u->role === 'ses' && (int) $m->eg_ses_id !== (int) $u->ses_id) {
                    $m->route = 'group';
                    // やり取りの相手は所属の会社なので、他社の行には出ない（v0.45.0。判定は CaseThread::canStart）
                    $m->canThread = CaseThread::canStart($u, $c, (object) ['id' => $m->engineer_id, 'ses_id' => $m->eg_ses_id], true); // 行がある＝案内メールの記録がある
                } elseif ($u->role === 'ses') {
                    // v0.45.1 自社のエンジニアの行は、案内を送った企業が違っても（route=group）自社案件と同じに扱う（返事の記録・応募・書類）。画面用で、保存はしない
                    $m->route = 'own';
                    // 自社の行も同じ判定（応募・やり取りの行き先が、ここだけになるため）
                    $m->canThread = CaseThread::canStart($u, $c, (object) ['id' => $m->engineer_id, 'ses_id' => $m->eg_ses_id], true);
                }
                return $m;
            });
            // 応募へのリンクは自社の応募だけ（v0.45.0。ほかの企業のエンジニアの応募は、受注 SES に出さない）
            $mailAppsQ = DB::table('applications')->where('case_id', $id);
            if ($u->role === 'ses') $mailAppsQ->where('ses_id', $u->ses_id);
            $data['mailApps'] = $mailAppsQ->pluck('id', 'engineer_id')->all();
            // プロバイダーへの返信（下書き・送ったもの。v0.13.0）。v0.45.1 SES・担当者は、自社のエンジニアの分だけ（エンジニアの無い行は自社が作ったもの）
            $pq = DB::table('provider_mails as p')->leftJoin('engineers as e', 'e.id', '=', 'p.engineer_id')->where('p.case_id', $id)
                ->select('p.*', 'e.name as eg_name', 'e.initials as eg_initials', 'e.ses_id as eg_ses_id')->orderByDesc('p.id');
            if ($u->role === 'ses') $pq->where(fn ($w) => $w->where('e.ses_id', (int) $u->ses_id)->orWhere(fn ($n) => $n->whereNull('p.engineer_id')->where('p.ses_id', (int) $u->ses_id)));
            $data['providerMails'] = $pq->get()
                ->map(function ($p) use ($u) {
                    $p->who = $p->eg_name === null ? 'エンジニア' : CaseThread::egName($u, (object) ['name' => $p->eg_name, 'initials' => $p->eg_initials, 'ses_id' => $p->eg_ses_id]);
                    return $p;
                });
            // 案内メールの行ごとの、いま開く下書き（なければ送ったもの）
            $data['pmByCm'] = $data['providerMails']->whereNotNull('case_mail_id')->where('status', '!=', 'discarded')->sortBy(fn ($p) => $p->status === 'draft' ? 0 : 1)->groupBy('case_mail_id')->map(fn ($g) => $g->first());
            // 案内メールへの返信メールの件数（自社のエンジニアを扱う担当者だけ。v0.12.0）。開いて見える分だけ数える（v0.45.0）
            if ($data['canHandle']) {
                $data['inboundN'] = \App\Services\Inbound::query($u)->where('i.case_id', $id)->get()->whereNotNull('engineer_id')->countBy('engineer_id')->all();
            }
            // 追加の宛先（PARK に登録していない人へ送ったもの。v0.15.0）：新しい順。返信の件数は紐付け済みだけ数える
            $data['extras'] = $u->role === 'ses' && !$data['canMail'] ? collect() : DB::table('case_search_extras')->where('case_id', $id)->whereNotNull('sent_at')->orderByDesc('sent_at')->orderByDesc('id')->get();
            $data['extraN'] = DB::table('inbound_mails')->where('case_id', $id)->where('status', 'linked')->whereNotNull('search_extra_id')
                ->selectRaw('search_extra_id, count(*) as n')->groupBy('search_extra_id')->pluck('n', 'search_extra_id')->all();
            // 担当者への依頼（他社の担当者に紹介をお願いしたもの。v0.16.0）：受注 SES の担当者は自社が送ったもの、管理者はすべて（読むだけ）。
            // v0.45.0 出すのは企業・担当者・送った日・状態だけ（相手の企業が進めた中身は数えない）
            $sq = DB::table('case_search_staff as t')->join('ses_companies as p', 'p.id', '=', 't.partner_ses_id')->join('users as su', 'su.id', '=', 't.staff_user_id')
                ->where('t.case_id', $id)->whereNotNull('t.sent_at')->select('t.*', 'p.name as partner_name', 'p.code as partner_code', 'su.name as staff_name', 'su.staff_code', 'su.email as staff_email')->orderByDesc('t.sent_at')->orderByDesc('t.id');
            if ($u->role === 'ses') $sq->where('t.ses_id', (int) $u->ses_id);
            $data['staffReq'] = $sq->get();
            // v0.45.1 「提案の依頼」の表は無くなった（振られた企業が先方へ直接出す）。過去に頼んだ印は、案内済メールの行に小さく出す
        }
        // 紹介の依頼を受けた会社の SES・担当者（受注 SES ではない）：会社の誰が開いても見える（依頼先が1人でも、休みなどで止まらないように）
        if ($u->role === 'ses' && !$data['canMail']) {
            $data['referrals'] = DB::table('case_search_staff as t')->join('ses_companies as o', 'o.id', '=', 't.ses_id')->join('users as ou', 'ou.id', '=', 't.sent_by')
                ->where('t.case_id', $id)->where('t.partner_ses_id', (int) $u->ses_id)->whereNotNull('t.sent_at')->orderByDesc('t.sent_at')->orderByDesc('t.id')
                ->select('t.*', 'o.name as from_company', 'ou.name as from_name')->get()->map(function ($t) use ($id, $u) {
                    $t->engineers = DB::table('engineers')->whereIn('id', array_map('intval', (array) json_decode((string) $t->engineer_ids, true)))->where('ses_id', (int) $u->ses_id)->orderBy('id')->get(['id', 'name', 'code']);
                    $t->guided = DB::table('case_mails')->where('case_id', $id)->whereIn('engineer_id', $t->engineers->pluck('id'))->pluck('engineer_id')->all();
                    return $t;
                });
        }
        // エンジニアを検索（案内できる人の右の列。募集中だけ）：自分の検索の条件（外した印・足した項目を引き継ぐ）
        if ($data['phase'] === 'search' && $c->status === 'open') { // 絞込みの画面のときだけ（送信済は検索の欄を出さない）
            $mySearch = DB::table('case_searches')->where('case_id', $id)->where('created_by', $u->id)->first();
            // パートナー側は、まだ自分の検索が無ければ依頼元の条件から始める（v0.38.8）
            $data['cond'] = CaseSearch::conditions($c, $mySearch ?? CaseSearch::partnerStart($u, $c));
            $data['messageAll'] = (string) ($mySearch->message_all ?? ''); // 全体メッセージ（v0.37.0）
        }

        if ($u->role === 'admin') {
            $data += [
                'offers' => DB::table('case_offers as o')->join('engineers as e', 'e.id', '=', 'o.engineer_id')->where('o.case_id', $id)->select('o.*', 'e.name', 'e.code as eg_code')->orderByDesc('o.score')->get(),
            ];
        } elseif ($u->role === 'ses') {
            $engs = Registration::usableEngineers(DB::table('engineers')->where('ses_id', $u->ses_id)->whereNotIn('status', ['unavailable', 'left']))->orderBy('name')->get();
            $idxs = Matcher::skillIndexMany($engs->pluck('id')->all()); // 人数によらず、まとめて読む
            $exps = SkillChecks::expMany($engs->pluck('id')->all());
            $rows = $engs->map(fn ($e) => ['e' => $e] + Matcher::score($c, $e, $idxs[$e->id] ?? [], $exps[$e->id] ?? []))->sortByDesc('score')->values()->all();
            $data += ['rows' => $rows, 'applied' => DB::table('applications')->where('case_id', $id)->pluck('engineer_id')->all(),
                'offered' => DB::table('case_offers')->where('case_id', $id)->pluck('status', 'engineer_id')->all()];
        } else {
            $offer = DB::table('case_offers')->where('case_id', $id)->where('engineer_id', $u->engineer_id)->first();
            if ($offer && $offer->status === 'sent') DB::table('case_offers')->where('id', $offer->id)->update(['status' => 'viewed', 'viewed_at' => now_str()]);
            $e = DB::table('engineers')->find($u->engineer_id);
            $data += ['offer' => $offer, 'myApp' => DB::table('applications')->where('case_id', $id)->where('engineer_id', $u->engineer_id)->first(), 'fit' => Matcher::score($c, $e)];
            // 担当者とのやり取り（開いたら、相手の発言を既読にする）
            $threads = CaseThread::withPosts(CaseThread::threadsFor($u, $id, $e), $e);
            foreach ($threads as $t) CaseThread::markRead($u, $t);
            $data += ['me' => $e, 'threads' => $threads, 'threadWhy' => CaseThread::canPost($u, $c, $e)];
        }
        if ($u->role !== 'eg') {
            // エンジニアとのやり取り（担当者は、自社のエンジニアの分。管理者はすべて）
            $tq = CaseThread::listQuery()->where('t.case_id', $id)->orderByDesc('t.last_post_at');
            if ($u->role === 'ses') $tq->where(fn ($w) => $w->where('t.ses_id', $u->ses_id)->orWhere('t.partner_ses_id', $u->ses_id));
            $data['caseThreads'] = $tq->get();
        }
        if (Perms::caseEdit($u, $c)) $data['ai'] = $this->aiView($c); // AI の読み直しの欄は、直せる人だけ
        return view('cases.show', $data);
    }

    // 案件の画面の「AI の読み直し」の欄に出すもの
    private function aiView(object $c): array
    {
        $job = AiJobs::latest('case', (int) $c->id, CaseAi::KIND);
        $v = ['job' => $job, 'block' => CaseAi::blocked($c), 'cmp' => null, 'auto' => false, 'fixed' => 0, 'same' => false, 'now' => null, 'diff' => null, 'exp' => null, 'confirm' => [], 'stale' => false, 'manual' => false, 'skip' => false];
        if (!$job) return $v;
        $audit = fn (string $action) => DB::table('audit_log')->where('action', $action)->where('detail', 'like', "#{$job->id} %")->exists();
        if ($job->status === 'applied') {
            $cmp = CaseAi::compare($job, $c);
            $v['auto'] = $audit('ai-case-auto');
            $v['manual'] = $audit('ai-case-manual');
            $v['fixed'] = count(array_filter([...$cmp['req'], ...$cmp['pref']], fn ($x) => $x['mark'] === 'fixed'));
        } elseif ($job->status === 'done') {
            $cmp = CaseAi::compare($job, $c);
            if ($cmp['stale']) { $v['stale'] = true; return $v; } // 本文が変わったあとの結果は、表も使うボタンも出さない
            // 「今」は、元の行があればその行どうしで比べる（無い古い案件は、必須・尚可の欄）
            $lines = fn (?string $s) => array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $s)), fn ($x) => $x !== ''));
            $hasLines = $c->required_lines !== null || $c->preferred_lines !== null;
            $now = $hasLines ? ['req' => $lines($c->required_lines), 'pref' => $lines($c->preferred_lines)]
                : ['req' => skill_items($c->required_skills), 'pref' => skill_items($c->preferred_skills)];
            $fin = CaseParser::finishSkills(array_column($cmp['req'], 'text'), array_column($cmp['pref'], 'text'), (string) $c->raw_text);
            $v['cmp'] = $cmp;
            $v['now'] = $now;
            $v['diff'] = ['req' => CaseAi::diff($now['req'], array_column($cmp['req'], 'text')), 'pref' => CaseAi::diff($now['pref'], array_column($cmp['pref'], 'text'))];
            $v['exp'] = ['req' => CaseExp::split($fin['required_exp'] ?? null), 'pref' => CaseExp::split($fin['preferred_exp'] ?? null)];
            $v['confirm'] = $lines($fin['confirm_items']); // AI の結果を使うと、「エンジニアに確認」もこの内容に置き換わる
        } elseif ($job->status === 'dropped') {
            $v['same'] = $audit('ai-case-same');
            $v['skip'] = $audit('ai-case-manual-skip');
        }
        return $v;
    }

    public function distribute(Request $r, int $id)
    {
        abort_if($r->user()->role === 'admin', 403); // 管理者は案件を発信できない（v0.11.0）
        $c = $this->load($id);
        if ($c->status !== 'open') return $this->go("/cases/$id", '募集中の案件だけ配信できます。', 'bad');
        $ids = array_map('intval', (array) $r->input('engineer_id', []));
        if ($r->user()->role === 'ses') $ids = DB::table('engineers')->whereIn('id', $ids)->where('ses_id', $r->user()->ses_id)->pluck('id')->all();
        if (!$ids) return $this->go("/cases/$id", '配信するエンジニアを選んでください。', 'bad');
        $n = W::distribute($id, $ids, $r->user(), (string) $r->input('message'));
        return $this->go("/cases/$id", "{$n}名に配信しました（メールと通知）。");
    }

    // 受注 SES ではない SES が、自社のエンジニアを推薦する（受注 SES には企業名だけ、管理者には名前を伏せて知らせる）
    public function recommend(Request $r, int $id)
    {
        $u = $r->user();
        $c = $this->load($id);
        abort_unless($u->role === 'ses' && Perms::caseView($u, $c) && !CM::canSend($u, $c), 403);
        $e = DB::table('engineers')->where('id', (int) $r->input('engineer_id'))->where('ses_id', $u->ses_id)->first();
        abort_unless($e, 403);
        if ($c->status !== 'open') return $this->go("/cases/$id", '募集を終えた案件です。', 'bad');
        if ($e->status === 'left' || $e->suspended_at || !$e->registered_at) return $this->go("/cases/$id", 'このエンジニアは仮登録・停止中・退会済みのため、推薦できません。', 'bad');
        $key = "case {$id} engineer {$e->id}";
        if (DB::table('audit_log')->where('action', 'recommend')->where('detail', $key)->exists()) return $this->go("/cases/$id", 'すでに推薦しています。');
        $ses = DB::table('ses_companies')->where('id', $u->ses_id)->value('name');
        $s = Matcher::score($c, $e);
        $text = "{$ses} から、案件「{$c->title}」にエンジニアの推薦がありました。\n".($e->initials ?: '—')."（{$s['score']}点）。合う点：".(implode('、', array_slice($s['reasons'], 0, 4)) ?: '—')
            ."\n案内するときは、案件の「エンジニアに案内する」の「グループのほかの人」から選んでください。";
        // v0.45.0 受注 SES には、エンジニアのイニシャル・点数・合う点を知らせない（紹介の依頼を受けた企業が直接進める）
        $who = id_title(DB::table('ses_companies')->where('id', $u->ses_id)->value('code'), $ses);
        $forSource = "{$who} が、この案件に自社のエンジニアを出したいとのことです。紹介の依頼を送ると、{$who} が直接進めます。";
        if ($c->source_ses_id) N::toSes($c->source_ses_id, "エンジニアの推薦がありました：{$c->title}".Ids::tag($c->code), $forSource, "/cases/$id", true, 'recommend');
        // 管理者は案内できないので、知らせは案件の画面へ（受注 SES が無い古い案件のときだけ、メールも送る）
        N::toAdmins("エンジニアの推薦がありました：{$c->title}".Ids::tag($c->code), $text, "/cases/$id", !$c->source_ses_id, 'recommend');
        N::audit($u->id, 'recommend', $key);
        return $this->go("/cases/$id", $c->source_ses_id ? '推薦しました。受注 SES に知らせました。' : '推薦しました。受注 SES が決まっていないので、管理者に知らせました。');
    }

    public function apply(Request $r, int $id)
    {
        $this->notForAdmin($r); // 管理者の代理応募はしない（v0.35.0）
        $u = $r->user();
        $c = $this->load($id);
        abort_unless(Perms::caseView($u, $c), 403);
        $eid = $u->role === 'eg' ? $u->engineer_id : (int) $r->input('engineer_id');
        if ($u->role === 'ses') abort_unless(DB::table('engineers')->where('id', $eid)->where('ses_id', $u->ses_id)->exists(), 403);
        // 失敗の戻り先：「案件」の応募の画面から送ったとき（from=offers）はその画面へ、ほかは案件の画面へ
        $back = $u->role === 'eg' && $r->input('from') === 'offers' ? "/eg/offers/$id/apply" : "/cases/$id";
        // エンジニア本人の応募は、画面と同じ判定でサーバーでも断る
        if ($u->role === 'eg' && ($why = EgOffer::applyWhy($c, DB::table('engineers')->find($eid), EgOffer::offer($id, (int) $eid), EgOffer::application($id, (int) $eid)))) {
            return $this->go($back, $why, 'bad');
        }
        // SES の代理応募も、応募済み・見送り済み・募集終了は断る
        if ($u->role !== 'eg' && ($why = EgOffer::reapplyWhy($c, (int) $eid, EgOffer::offer($id, (int) $eid), EgOffer::application($id, (int) $eid)))) {
            return $this->go($back, $why, 'bad');
        }
        // v0.40.0 エンジニア本人の応募は、メールのリンクと同じフォーム（必須の理由・確認事項の回答・尚可）の答えが要る
        $mat = $answers = null;
        if ($u->role === 'eg') {
            $e = DB::table('engineers')->find($eid);
            $mat = ApplyAnswers::material($c, $e);
            if ($err = ApplyAnswers::validate($r->all(), $mat)) return $this->go($back, '入力を確かめてください。', 'bad')->withInput()->withErrors($err);
            $answers = ApplyAnswers::build($r->all(), $mat);
        }
        try {
            // エンジニアからは確認の項目だけを受け取る（本人確認の省略 skip_confirm・提示の金額 proposed_price は指定させない）。条件の3つは聞いていないので null（2026-12-08）
            $appId = W::apply($id, $eid, $u->role === 'eg' ? ['start_ok' => null, 'price_ok' => null, 'style_ok' => null] : $r->all(), $u);
            $note = $answers ? ApplyAnswers::save($c, $e, $mat['cm'], $answers, 'app', $appId) : str_in($r->input('condition_note'));
            CM::reply($id, $eid, 'interested', $note, $u->role === 'eg' ? 'app' : 'ses', (int) $u->id);
            if ($answers) ReplyCheck::clearFor($id, (int) $eid); // 新しい答えで、精査をやり直す
            return $this->go("/applications/$appId", '応募しました。管理者がスキルシートを案件に合わせて整え、提出します。');
        } catch (\RuntimeException $e) {
            return $this->go($back, $e->getMessage(), 'bad')->withInput();
        }
    }

    // 見送り：自分に案内が届いていて、まだ応募も見送りもしていない募集中の案件だけ
    public function decline(Request $r, int $id)
    {
        $c = $this->load($id);
        $eid = (int) $r->user()->engineer_id;
        $offer = EgOffer::offer($id, $eid);
        abort_unless($offer, 404);
        $back = $r->input('from') === 'offers' ? "/eg/offers/$id/decline" : "/cases/$id";
        // v0.39.0 見送りの処理は EgOffer::decline（メールのリンクと同じ。理由・ひとこと・送った担当者へのお知らせ・履歴）
        $res = EgOffer::decline($id, $eid, is_string($r->input('reason')) ? $r->input('reason') : null,str_in($r->input('note')), 'app', (int) $r->user()->id);
        return $res['ok'] ? $this->go('/eg/offers', $res['msg']) : $this->go($back, $res['msg'], 'bad')->withInput($r->only('reason', 'note'));
    }

    public function status(Request $r, int $id)
    {
        $c = $this->load($id);
        abort_unless(Perms::caseEdit($r->user(), $c), 403);
        $st = (string) $r->input('status');
        if (!isset(PARK_LABELS['caseStatus'][$st])) return redirect("/cases/$id");
        DB::table('cases')->where('id', $id)->update(['status' => $st, 'updated_at' => now_str()]);
        N::audit($r->user()->id, 'case-status', "{$c->title} → ".lbl('caseStatus', $st));
        return $this->go("/cases/$id", '「'.lbl('caseStatus', $st).'」にしました。');
    }
}
