<?php

namespace App\Http\Controllers;

use App\Services\Billing;
use App\Services\ContractBoard;
use App\Services\Matcher;
use App\Services\Notifier as N;
use App\Services\Registration;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use App\Support\Requirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// SES の画面：ダッシュボード・自社のエンジニア・案件・応募状況・契約・請求・会社情報
class SesController extends Controller
{
    // 仮登録中のエンジニアのアカウント（role='eg' で本登録が済んでいないもの）の id。「直す」「取り消し」の対象
    public static function provisionalLoginId(?object $u): ?int
    {
        return $u && $u->role === 'eg' && !$u->registered_at ? (int) $u->id : null;
    }

    // 「稼働状況」の6つの数（SES と管理者のダッシュボードで同じ数え方）。$ses が null なら PARK 全体
    // 所属エンジニア・稼働中・提案可・選考中・直近実績（今月）・年度累計（年度は4月から）
    // $viewer＝見ている企業（v0.45.1 から、数え方は変わらない。振られた企業の合格も、自社案件と同じに数える）
    public static function workCounts(?int $ses, ?int $viewer = null): array
    {
        $fy = (int) date('n') >= 4 ? date('Y').'-04-01' : (date('Y') - 1).'-04-01';
        $e = fn () => DB::table('engineers')->where('status', '!=', 'left')->when($ses, fn ($q) => $q->where('ses_id', $ses));
        $c = fn () => DB::table('contracts')->when($ses, fn ($q) => $q->where('ses_id', $ses));
        return [
            $e()->count(), $e()->where('status', 'working')->count(), $e()->whereIn('status', ['available', 'proposing'])->count(),
            DB::table('applications')->whereIn('status', PipelineController::OPEN)->when($ses, fn ($q) => $q->where('ses_id', $ses))->count(),
            $c()->where('created_at', '>=', date('Y-m-01'))->count(), $c()->where('created_at', '>=', $fy)->count(),
        ];
    }

    public function dashboard(Request $r)
    {
        $sid = (int) $r->user()->ses_id;
        $engs = DB::table('engineers')->where('ses_id', $sid)->get();
        // 上の表（2026-11-27 TEZZO の SESダッシュボード.xlsx）：企業内（自社）とグループ内（PARK 全体）の数。グループ内は合計の数だけで、他社の名前は出さない
        // 下の「案件一覧」（2026-11-30 TEZZO の 261130_ダッシュボード.xlsx）。チェックは、はじめは全部入り
        $filtered = $r->query('f') === '1';
        $q = \App\Services\ApplyBoard::query($r->query());
        $state = $filtered ? $q['state'] : ['progress', 'ended'];
        $owner = $filtered ? array_values(array_intersect(['own', 'group'], (array) $r->query('owner', []))) : ['own', 'group'];
        return view('ses.dashboard', [
            's' => DB::table('ses_companies')->find($sid), 'engs' => $engs,
            'rows' => ['企業内' => self::workCounts($sid, $sid), 'グループ内' => self::workCounts(null, $sid)],
            'state' => $state, 'owner' => $owner, 'filtered' => $filtered,
            'board' => \App\Services\CaseBoard::page($r->user(), $state, $owner, (int) $r->query('page', 1)),
        ]);
    }

    public function engineers(Request $r)
    {
        $list = DB::table('engineers as e')->where('e.ses_id', $r->user()->ses_id)->select('e.*')
            ->selectSub(DB::table('engineer_projects')->whereColumn('engineer_id', 'e.id')->selectRaw('count(*)'), 'projs')
            ->selectSub(DB::table('contracts')->whereColumn('engineer_id', 'e.id')->selectRaw('count(*)'), 'wins') // 実績＝成約の件数
            ->selectSub(DB::table('applications')->whereColumn('engineer_id', 'e.id')->selectRaw('count(*)'), 'apps')->get(); // 応募の件数
        [$list, $left] = filter_left($list, 'eg'); // 自社の行の中から、退会済みは選んだときだけ出す
        $order = list_order(['reg', 'kana']); // 自社だけなので「企業ごと」は無い
        [$list, $pager] = page_slice($order === 'kana' ? sort_kana($list) : sort_reg($list, 'code')); // 1ページ 20 件
        $skills = SkillChecks::summaryMany($list->pluck('id')->all());
        // ログインの状態：兼任の人も engineer_id で探す（管理者との兼任かどうかは、ここには出さない）
        $users = DB::table('users')->whereIn('engineer_id', $list->pluck('id'))->orderByRaw("case when role = 'eg' then 1 else 0 end")->get()->keyBy('engineer_id');
        $staff = \App\Services\EgStaff::ofMany($list); // 担当者（まとめて読む）
        foreach ($list as $e) {
            $x = $staff[(int) $e->id] ?? null;
            $e->staff_name = $x?->name; // 担当者の氏名と ID
            $e->staff_code = $x?->staff_code;
            $e->skills = $skills[$e->id] ?? ''; // 同じ技術は1回だけ
            $e->account = engineer_state($e, $users[$e->id] ?? null);
            $e->mail = self::mailForSes($users[$e->id] ?? null);
            $e->login_id = self::provisionalLoginId($users[$e->id] ?? null);
        }
        $egIds = $list->pluck('id');
        // 一覧の下の「本人未確認」「経験票未提出」：ページ送り・並びに関係なく、退会済みを除く自社の全員
        $mine = DB::table('engineers')->where('ses_id', $r->user()->ses_id)->where('status', '!=', 'left')->orderBy('code')->get(['id', 'code', 'name', 'self_confirmed_at']);
        $hasSheet = DB::table('engineer_projects')->whereIn('engineer_id', $mine->pluck('id'))->distinct()->pluck('engineer_id')->flip();
        return view('ses.engineers', [
            's' => DB::table('ses_companies')->find($r->user()->ses_id),
            'unconf' => $mine->whereNull('self_confirmed_at')->values(),
            'noSheet' => $mine->reject(fn ($e) => isset($hasSheet[$e->id]))->values(),
            'hasEngs' => $mine->isNotEmpty(),
            'list' => $list, 'pager' => $pager, 'left' => $left,
            // 連絡メールを送れる人（行にチェックを出す）。判定は DirectMail の1か所
            'mailable' => \App\Services\DirectMail::engineerTargets($r->user(), $egIds->all())['ok'],
            // 停止の確認の文に添える、稼働中の契約と選考中の応募（エンジニアごとに問い合わせず、まとめて取る）
            'working' => DB::table('contracts')->whereIn('engineer_id', $egIds)->where('status', 'active')->pluck('engineer_id')->flip(),
            'inSel' => DB::table('applications')->whereIn('engineer_id', $egIds)->whereIn('status', PipelineController::OPEN)->get(['engineer_id'])->groupBy('engineer_id')->map->count(),
        ]);
    }

    public function cases(Request $r)
    {
        $mine = $r->query('mine') === '1';
        $q = DB::table('cases')->orderByDesc('id');
        // v0.49.0 他社の案件は、紹介の依頼が届いたものだけ（グループ全体に募集する画面ではない。2026-12-11 TEZZO）
        $sid = (int) $r->user()->ses_id;
        $mine ? $q->where('source_ses_id', $sid) : $q->where('status', 'open')->where(fn ($w) => $w->where('source_ses_id', $sid)
            ->orWhereIn('id', DB::table('case_search_staff')->where('partner_ses_id', $sid)->whereNotNull('sent_at')->select('case_id')));
        $engs = Registration::usableEngineers(DB::table('engineers')->where('ses_id', $r->user()->ses_id)->whereIn('status', ['available', 'proposing']))->get();
        $idxs = Matcher::skillIndexMany($engs->pluck('id')->all()); // 案件の数によらず、1回だけまとめて読む
        $exps = SkillChecks::expMany($engs->pluck('id')->all());
        $cases = $q->get();
        if (!$mine) $cases = $cases->reject(fn ($c) => case_stage($c) === 'end')->values();
        $texts = \App\Services\CaseMail::priceTextsForSes((int) $r->user()->ses_id, $cases->pluck('id')->map(fn ($x) => (int) $x)->all()); // 案件ごとに問い合わせず、まとめて読む
        $list = $cases->map(function ($c) use ($engs, $idxs, $exps, $r, $texts) {
            $best = $engs->map(fn ($e) => ['e' => $e, 's' => Matcher::score($c, $e, $idxs[$e->id] ?? [], $exps[$e->id] ?? [])['score']])->sortByDesc('s')->first();
            $c->best = $best ? "{$best['e']->name}（{$best['s']}点）" : '—';
            $c->price_disp = self::priceDisp($r->user(), $c, $texts); // 自社が受注 SES の案件だけ、プロバイダーからの金額
            return $c;
        });
        return view('ses.cases', compact('list', 'mine'));
    }

    // 一覧の金額の列（v0.17.0）：自社が受注 SES の案件はプロバイダーからの金額。ほかは、自社あての紹介の依頼で伝えられた単価の文、無ければ「—」
    public static function priceDisp($u, object $c, array $texts): string
    {
        return \App\Services\CaseHandler::canSeeMoney($u, $c) ? man($c->price) : ($texts[(int) $c->id] ?? '—'); // v0.45.1 仮置き K3：紹介の依頼を受けた企業も案件の金額
    }

    public function applications(Request $r)
    {
        // 「エンジニア応募状況一覧」（2026-11-30 TEZZO の 261130_EG選考.xlsx）。チェックは、はじめは全部入り
        $filtered = $r->query('f') === '1';
        $q = \App\Services\ApplyBoard::query($r->query()); // 許した値だけ（入れ子の配列などは捨てる）
        $state = $filtered ? $q['state'] : ['progress', 'ended'];
        return view('ses.applications', [
            'board' => \App\Services\ApplyBoard::page($r->user(), $state, (int) $r->query('page', 1)),
            'state' => $state, 'filtered' => $filtered, 'q' => $q,
        ]);
    }

    // 案件×エンジニアの詳細（v0.29.0）。一覧に出ない組は 404
    public function application(Request $r, int $case, int $eg)
    {
        $pair = \App\Services\ApplyBoard::pair($r->user(), $case, $eg);
        abort_unless($pair, 404);
        $q = \App\Services\ApplyBoard::query($r->query());
        return view('ses.application', [
            'c' => $pair['case'], 'g' => $pair['eg'], 'q' => $q,
            'isSource' => $r->user()->role === 'ses' && $pair['eg']->own, // プロバイダーへの返信を開けるのは、そのエンジニアの担当企業（自社のエンジニア。v0.45.1）
            'back' => \App\Services\ApplyBoard::listUrl($q),
            'keep' => ['back' => 'apply', 'case' => $case, 'eg' => $eg] + $q, // 操作のあと、この画面に戻すための値
        ]);
    }

    // v0.54.1 EG応募確認：一覧の［応募書類作成］の行き先。必須と尚可などの2つに印を付けると［提案メールを作る］が押せる
    public function applicationCheck(Request $r, int $case, int $eg)
    {
        $pair = \App\Services\ApplyBoard::pair($r->user(), $case, $eg);
        abort_unless($pair && $pair['eg']->cm, 404);
        $g = $pair['eg'];
        $RC = \App\Services\ReplyCheck::class;
        $mat = $RC::applies($g->cm) ? $RC::material($r->user(), $g->cm) : null;
        return view('ses.apply-check', [
            'c' => $pair['case'], 'g' => $g, 'mat' => $mat, 'back' => \App\Services\ApplyBoard::listUrl(\App\Services\ApplyBoard::query($r->query())),
            'canMake' => $r->user()->role === 'ses' && $g->can_act === 'source' && $RC::needed($g->cm) && $RC::canCheck($r->user(), $g->cm) && in_array($g->state, ['request', 'drafting'], true),
            'done' => $RC::done($g->cm),
        ]);
    }

    // v0.46.0 一覧の案件の行の下の［EG を追加］［担当者を追加］：既存の「エンジニアを選択」の追加の欄を開く。送り終えたら一覧へ戻る
    public function applicationAdd(Request $r, int $case)
    {
        $kind = $r->input('kind');
        abort_unless(in_array($kind, ['eg', 'staff'], true), 404);
        $c = DB::table('cases')->find($case);
        abort_unless($c, 404);
        $u = $r->user();
        $q = \App\Services\ApplyBoard::query($r->all()); // 戻り先は、許した値だけで組み直す
        $sid = \App\Services\ApplyBoard::canAdd($u, $c)[$kind] ? \App\Services\CaseSearch::startFromBoard($u, $c) : null;
        if (!$sid) return $this->go(\App\Services\ApplyBoard::listUrl($q), 'この案件には、いま追加できません。', 'bad');
        session()->put("apply_back.{$sid}", $q);
        return $this->go("/searches/{$sid}#add", $kind === 'eg'
            ? '追加するエンジニアを、一覧のチェックか下の欄で選んでください。'
            : '紹介をお願いする他社の担当者を、下の欄で企業名か氏名で探して足してください。');
    }

    public function upper(Request $r)
    {
        // 「上位調整一覧」（2026-11-30 TEZZO の 261130_上位調整.xlsx）。v0.47.0 上に「あなたの番」と、応募に結び付かない届いたメール
        $u = $r->user();
        return view('ses.upper', ['board' => \App\Services\UpperBoard::page($u, (int) $r->query('page', 1)),
            'turns' => \App\Services\UpperFlow::turns((int) $u->ses_id), 'otherMails' => \App\Services\Inbound::unreadWithoutApp($u)]);
    }

    public function contracts(Request $r)
    {
        // 「エンジニア契約状況一覧」（2026-12-01 TEZZO の Excel「契約」シート）。チェックは、はじめは両方入り
        return $this->contractList($r);
    }

    // エンジニア1人の「実績一覧」（2026-12-01 TEZZO）：契約状況一覧と同じ表を、その人だけにする。自社のエンジニアでなければ 404
    public function results(Request $r, int $id)
    {
        $eg = DB::table('engineers')->where('id', $id)->where('ses_id', $r->user()->ses_id)->first(['id', 'code', 'name', 'status']);
        abort_unless($eg, 404);
        return $this->contractList($r, $eg);
    }

    // 出すのは、どちらも自社の契約だけ
    private function contractList(Request $r, ?object $eg = null)
    {
        $state = ContractBoard::state($r);
        $list = ContractBoard::rows((int) $r->user()->ses_id, $state, $eg ? (int) $eg->id : null);
        return view('ses.contracts', compact('list', 'state', 'eg'));
    }

    public function invoices(Request $r)
    {
        return view('ses.invoices', [
            'list' => DB::table('invoices')->where('ses_id', $r->user()->ses_id)->where('status', '!=', 'draft')->orderByDesc('period')->get(),
            'est' => Billing::items($r->user()->ses_id, this_month()),
        ]);
    }

    // SES・担当者の画面に出すメールアドレス。管理者を兼ねる人（DB の role が admin）のアドレスは出さない
    public static function mailForSes(?object $u): string
    {
        return $u && $u->role === 'admin' ? '—' : account_mail($u);
    }

    public function company(Request $r)
    {
        $id = $r->user()->ses_id;
        $engs = sort_reg(DB::table('engineers')->where('ses_id', $id)->get(), 'code'); // EG- の順
        $egIds = $engs->pluck('id');
        $s = DB::table('ses_companies')->find($id);
        $egUsers = DB::table('users')->whereIn('engineer_id', $egIds)->orderByRaw("case when role = 'eg' then 1 else 0 end")->get()->keyBy('engineer_id');
        foreach ($engs as $e) { $e->account = engineer_state($e, $egUsers[$e->id] ?? null); $e->mail = self::mailForSes($egUsers[$e->id] ?? null); $e->login_id = self::provisionalLoginId($egUsers[$e->id] ?? null); }
        // 並びは 代表 → 次の代表 → 一般（CH- の順）→ 担当者を兼ねる管理者（CH- の順）
        $users = sort_reg(DB::table('users')->where('ses_id', $id)->whereIn('role', ['ses', 'admin'])->get(), 'staff_code')->sortBy(fn ($x) => staff_rank($x, $s))->values();
        // 表に出す行だけ、退会済みを除く（下の契約・応募の数えは全件のまま）
        [$users, $staffLeft] = filter_left($users, 'staff');
        [$engsShown, $egLeft] = filter_left($engs, 'eg');
        return view('ses.company', [
            's' => $s, 'repName' => Registration::repName($s)[0], 'repCode' => $s->rep_user_id ? DB::table('users')->where('id', $s->rep_user_id)->value('staff_code') : null, 'isRep' => Requirements::isRep($r->user()), 'repId' => $s->rep_user_id,
            'users' => $users, 'staffLeft' => $staffLeft, 'egLeft' => $egLeft,
            'engs' => $engsShown,
            'working' => DB::table('contracts')->whereIn('engineer_id', $egIds)->where('status', 'active')->pluck('engineer_id')->flip(),
            'inSel' => DB::table('applications')->whereIn('engineer_id', $egIds)->whereIn('status', PipelineController::OPEN)->get(['engineer_id'])->groupBy('engineer_id')->map->count(),
            'invs' => DB::table('invoices')->where('ses_id', $id)->where('status', '!=', 'draft')->orderByDesc('period')->get(),
        ]);
    }

    // 一般担当者の仮登録は PARK窓口担当者だけ（一般担当者は 403。K13）。入れるのは 姓・名・メール の3つだけ
    public function userNew(Request $r)
    {
        abort_unless(Requirements::isRep($r->user()), 403);
        $s = DB::table('ses_companies')->find($r->user()->ses_id);
        return view('ses.user-new', ['s' => $s]);
    }

    public function userStore(Request $r)
    {
        abort_unless(Requirements::isRep($r->user()), 403);
        [, $sei, $mei] = name_parts($r->all(), 'name', 'name');
        // 所属は自社に固定（ses_id が混ぜられても使わない）
        $res = Registration::provisionalPerson('ses', (int) $r->user()->ses_id, ['sei' => $sei, 'mei' => $mei, 'email' => $r->input('email')], $r->user());
        if (isset($res['bad'])) return $this->go('/ses/company', $res['bad'], 'bad');
        if ($res['linked']) return $this->go('/ses/company', 'このメールアドレスのエンジニアのアカウントに、一般担当者の役割を足しました（仮登録のご案内は送っていません）。');
        return $this->go('/ses/company', '一般担当者を仮登録し、仮登録のご案内を送りました。');
    }

    // 企業情報の編集は PARK窓口担当者だけ（一般担当者は見るだけ。K34）
    public function companyEdit(Request $r)
    {
        abort_unless(Requirements::isRep($r->user()), 403);
        $s = DB::table('ses_companies')->find($r->user()->ses_id);
        [, $sei, $mei] = Registration::repName($s);
        return view('ses.company-edit', ['s' => $s, 'rep' => ['sei' => $sei, 'mei' => $mei]]);
    }

    public function saveCompany(Request $r)
    {
        abort_unless(Requirements::isRep($r->user()), 403);
        $in = Registration::companyInput($r->all());
        // 必須の欄（企業名・SES の姓名・電話・郵便番号・住所）は、空にできない。長さ・形も確かめる
        if ($bad = Requirements::checkNotEmpty('ses', true, $in) ?? Registration::checkCompanyInput($in)) return back()->withInput()->with('flash', ['msg' => $bad, 'type' => 'bad']);
        $ad = W::addressCols($r->all(), '所在地');
        if (isset($ad['bad'])) return back()->withInput()->with('flash', ['msg' => $ad['bad'], 'type' => 'bad']);
        $sesId = (int) $r->user()->ses_id;
        $warn = null;
        $now = DB::table('ses_companies')->find($sesId);
        $ceoNow = Registration::ceoColumns($in);
        if ((int) $now->ceo_same !== $ceoNow['ceo_same'] || ($now->ceo_name ?? null) !== $ceoNow['ceo_name']) \App\Services\Notifier::audit($r->user()->id, 'ses-ceo', "ses #{$sesId} 企業代表者を変更"); // 氏名は書かない
        DB::transaction(function () use ($r, $in, $ad, $sesId, &$warn) {
            // 名前の変更は、アカウント・管理者の画面と同じ動きにするため Workflow に任せる
            $warn = W::renameSes($sesId, (string) $in['ses_name'], $r->user());
            DB::table('ses_companies')->where('id', $sesId)->update(Registration::ceoColumns($in) + [
                'phone' => $in['phone'], ...$ad['ok'], 'employees' => int_or_null($r->input('employees')), 'strengths' => str_in($r->input('strengths')), 'updated_at' => now_str(),
            ]);
            Registration::syncRepName($sesId, $in['name_sei'], $in['name_mei']); // SES の姓名は、会社の欄と本人の氏名の両方に
        });
        return $warn ? $this->go('/ses/company', '保存しました。'.$warn, 'warn') : $this->go('/ses/company', '保存しました。');
    }

}
