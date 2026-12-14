<?php

namespace App\Http\Controllers;

use App\Services\ApplyBoard;
use App\Services\Billing;
use App\Services\CaseBoard;
use App\Services\ContractBoard;
use App\Services\Ids;
use App\Services\UpperBoard;
use App\Services\Notifier as N;
use App\Services\Registration;
use App\Services\Workflow as W;
use App\Support\Requirements;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// 管理者の画面：ダッシュボード・SES・エンジニア・案件・選考・契約・請求・やり取り・メール・分析・設定・記録
class AdminController extends Controller
{
    // 担当者の一覧の状態の絞り込み
    const PERSON_STATUSES = ['active' => PARK_ST_ACTIVE, 'suspended' => PARK_ST_SUSPENDED, 'provisional' => PARK_ST_PROVISIONAL, 'left' => PARK_ST_LEFT];

    // 応募のファネル（応募 → 成約）。見送り・辞退の応募も、どの段階まで進んだかで数える
    public static function funnel(?int $sesId = null): array
    {
        $q = DB::table('applications');
        if ($sesId) $q->where('ses_id', $sesId);
        $apps = $q->get(['id', 'status']);
        $reach = [];
        foreach ($apps as $a) {
            $i = array_search($a->status, PARK_FUNNEL, true);
            if ($i === false) {
                $i = -1;
                foreach (DB::table('application_events')->where('application_id', $a->id)->pluck('status') as $st) {
                    $j = array_search($st, PARK_FUNNEL, true);
                    if ($j !== false) $i = max($i, $j);
                }
            }
            $reach[] = $i;
        }
        $out = [];
        foreach (PARK_FUNNEL as $i => $st) {
            $n = count(array_filter($reach, fn ($x) => $x >= $i));
            $out[] = [lbl('appStatus', $st), $n, $i ? pct($n, $out[$i - 1][1]) : ''];
        }
        return $out;
    }

    // 「登録の状況」の行：管理者と SES の担当者、担当者がまだいない SES
    private function inviteRows(): array
    {
        $rows = [];
        $sesNames = DB::table('ses_companies')->where('kind', 'ses')->pluck('name', 'id');
        $sesRows = DB::table('ses_companies')->get(['id', 'code', 'rep_user_id'])->keyBy('id');
        foreach (DB::table('users')->whereIn('role', ['admin', 'ses'])->orderBy('role')->orderBy('id')->get() as $u) {
            if ($u->left_at) continue; // 退会済の人は出さない
            $state = user_state($u);
            $isAdmin = $u->role === 'admin';
            $rows[] = ['role' => ($u->role === 'ses' ? staff_kind($u, $sesRows[$u->ses_id] ?? null) : lbl('role', $u->role)).($u->engineer_id && W::isDual($u) ? '（エンジニア兼任）' : '').($u->role === 'admin' && $u->ses_id ? '（担当者兼任）' : ''),'code' => $isAdmin ? $u->admin_code : $u->staff_code, 'org_code' => $isAdmin ? null : ($sesRows[$u->ses_id]->code ?? null), 'name' => $u->name, 'org' => $isAdmin ? $u->company_name : ($sesNames[$u->ses_id] ?? null),
                'state' => $state, 'mail' => account_mail($u), 'last_login' => $u->last_login,
                'resend' => is_provisional_state($state) ? $u->id : null, 'open' => $isAdmin ? null : $u->ses_id];
        }
        $noUser = DB::table('ses_companies as s')->where('s.kind', 'ses')->whereIn('s.status', ['active', 'pending'])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('users')->whereColumn('users.ses_id', 's.id')->where('users.role', 'ses')->whereNull('users.left_at'))->orderBy('s.id')->get(['s.id', 's.code', 's.name']);
        foreach ($noUser as $s) {
            $rows[] = ['role' => Requirements::ROLE_NAMES['rep'], 'code' => null, 'org_code' => $s->code, 'name' => '—', 'org' => $s->name, 'state' => '担当者が未登録', 'last_login' => null, 'resend' => null, 'open' => $s->id];
        }
        return $rows;
    }

    // 「SES 企業」の選択肢（退会済みを除く。ID の順）：[id => 'SE-000011　企業名']
    private function sesOptions(): array
    {
        return DB::table('ses_companies')->where('kind', 'ses')->where('status', '!=', 'left')->orderBy('code')->orderBy('id')->get(['id', 'code', 'name'])
            ->mapWithKeys(fn ($s) => [(int) $s->id => id_title($s->code, $s->name)])->all();
    }

    // ?ses= で選ばれた企業の id。選択肢に無い値（文字・配列なども）は null（すべて）
    private function sesFilter(): ?int
    {
        $v = query_str('ses');
        return ctype_digit($v) && isset($this->sesOptions()[(int) $v]) ? (int) $v : null;
    }

    // ダッシュボードの「稼働状況」：参加中の SES 企業ごとと、最後に全社の合計。数え方は SES のダッシュボードと同じ
    private function workRows(): array
    {
        $rows = DB::table('ses_companies')->where('kind', 'ses')->where('status', 'active')->orderBy('code')->orderBy('id')->get(['id', 'code', 'name'])
            ->map(fn ($s) => ['code' => $s->code, 'name' => $s->name, 'n' => SesController::workCounts((int) $s->id)])->all();
        $rows[] = ['code' => null, 'name' => 'グループ内（全社）', 'n' => SesController::workCounts(null)];
        return $rows;
    }

    public function dashboard(Request $r)
    {
        \App\Services\Workflow::closeDueContracts();
        // 「案件一覧」のチェック（はじめは両方入り）と、受注 SES の絞り込み
        $filtered = $r->query('f') === '1';
        $state = $filtered ? ApplyBoard::query($r->query())['state'] : ['progress', 'ended'];
        $sesId = $this->sesFilter();
        $limit = date('Y-m-d', strtotime('+31 days'));
        $ses = fn () => DB::table('ses_companies')->where('kind', 'ses');
        $sesCount = $ses()->whereIn('status', ['active', 'pending', 'provisional'])->count();
        $engCount = DB::table('engineers')->count();
        $caseCount = DB::table('cases')->count();
        $adminCount = DB::table('users')->where('role', 'admin')->count();
        $invites = $this->inviteRows();
        return view('admin.dashboard', [
            'rows' => $this->workRows(),
            'filtered' => $filtered, 'state' => $state, 'ses' => $sesId, 'sesOptions' => $this->sesOptions(),
            'board' => CaseBoard::adminPage($state, $sesId, (int) $r->query('page', 1)),
            'start' => $sesCount === 0 && $engCount === 0 && $caseCount === 0 ? [
                ['ほかの管理者を登録する（任意）', '/admin/admins/new', $adminCount >= 2, '管理者を登録する'],
                ['SES を仮登録して、PARK窓口担当者にご案内を送る', '/admin/ses/new', $sesCount >= 1, 'SES を仮登録する'],
                ['エンジニアを登録する（SES を選んでから）', '/admin/ses?view=company', $engCount >= 1, 'SES を選ぶ'],
            ] : null,
            'invites' => $invites,
            'onlyMe' => count($invites) <= 1,
            'pendingSes' => DB::table('ses_companies')->where('kind', 'ses')->where('status', 'pending')->orderBy('id')->get(),
            'counts' => [
                'ses' => $ses()->where('status', 'active')->count(),
                'sesPending' => $ses()->where('status', 'pending')->count(),
                'sesInvited' => DB::table('users')->where('role', 'ses')->where('active', 1)->whereNull('left_at')->whereNull('registered_at')->count(),
                'eng' => $engCount, 'engAvail' => Registration::usableEngineers(DB::table('engineers')->where('status', 'available'))->count(),
                'cases' => DB::table('cases')->where('status', 'open')->count(), 'casesAll' => $caseCount,
                'invUnpaid' => DB::table('invoices')->where('status', 'issued')->count(),
                'invited' => DB::table('users')->whereIn('role', ['admin', 'ses', 'eg'])->where('active', 1)->whereNull('left_at')->whereNull('registered_at')->count(),
                'apps' => DB::table('applications')->whereIn('status', ['applied', 'submitted', 'doc_passed', 'interview', 'interviewed'])->count(),
                'contracts' => DB::table('contracts')->where('status', 'active')->count(),
            ],
            'revenue' => Billing::monthTotal(this_month()),
            'todo' => DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->join('engineers as e', 'e.id', '=', 'a.engineer_id')
                ->whereIn('a.status', ['applied', 'doc_passed', 'interviewed'])->select('a.*', 'c.title', 'c.code as case_code', 'e.name as eg_name', 'e.code as eg_code')->orderBy('a.updated_at')->get(),
            'upcoming' => DB::table('interviews as iv')->join('applications as a', 'a.id', '=', 'iv.application_id')->join('cases as c', 'c.id', '=', 'a.case_id')
                ->join('engineers as e', 'e.id', '=', 'a.engineer_id')->where('iv.result', 'pending')->select('iv.*', 'c.title', 'c.code as case_code', 'e.name as eg_name', 'e.code as eg_code')->orderBy('iv.scheduled_at')->limit(10)->get(),
            'ending' => DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->join('engineers as e', 'e.id', '=', 'k.engineer_id')
                ->where('k.status', 'active')->where('k.end_date', '<=', $limit)->select('k.*', 'c.title', 'c.code as case_code', 'e.name as eg_name', 'e.code as eg_code')->orderBy('k.end_date')->get(),
            'unread' => DB::table('messages as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->where('read_by_admin', false)
                ->groupBy('m.engineer_id', 'e.name', 'e.code')->select('m.engineer_id', 'e.name', 'e.code', DB::raw('count(*) as n'))->get(),
            'funnel' => self::funnel(),
            'unreviewedSkills' => DB::table('skill_terms')->where('reviewed', false)->count(),
        ]);
    }

    // ---------- SES ----------
    // 「SES・担当者一覧」。初めは担当者（人）の表示、?view=company で会社の表示
    public function sesIndex()
    {
        return request()->query('view') === 'company' ? $this->sesCompanies() : $this->sesPeople();
    }

    // 担当者（人）の表示：1行＝1人。会社の担当者（role=ses）と、担当者を兼ねる管理者
    private function sesPeople()
    {
        $q = query_str('q');
        $kind = in_array(query_str('kind'), ['rep', 'general'], true) ? query_str('kind') : '';
        $status = in_array(query_str('status'), array_keys(self::PERSON_STATUSES), true) ? query_str('status') : '';
        $order = list_order(array_keys(PARK_ORDERS));
        $ses = $this->sesFilter();
        $list = DB::table('users as u')->join('ses_companies as s', 's.id', '=', 'u.ses_id')->where('s.kind', 'ses')->whereIn('u.role', ['ses', 'admin'])
            ->when($ses !== null, fn ($w) => $w->where('u.ses_id', $ses))
            ->select('u.*', 's.code as ses_code', 's.name as ses_name', 's.status as ses_status', 's.rep_user_id', 's.next_rep_user_id')->get();
        foreach ($list as $u) {
            $u->kind = (int) $u->rep_user_id === (int) $u->id ? 'rep' : 'general';
            $u->kind_name = staff_kind($u, $u);
            $u->state = user_state($u);
        }
        if ($q !== '') $list = $list->filter(fn ($u) => str_contains(mb_strtolower(implode(' ', [$u->name, $u->kana, $u->staff_code, $u->email, $u->ses_name, $u->ses_code])), mb_strtolower($q)));
        if ($kind !== '') $list = $list->where('kind', $kind);
        if ($status !== '') $list = $list->filter(fn ($u) => match ($status) {
            'active' => $u->state === PARK_ST_ACTIVE,
            'suspended' => $u->state === PARK_ST_SUSPENDED,
            'provisional' => is_provisional_state($u->state),
            'left' => is_left_row('person', $u),
        });
        [$list, $left] = filter_left($list->values(), 'person', $status === 'left' || show_left()); // 状態で「退会済み」を選んだときは、その条件を優先して出す
        $list = match ($order) {
            'company' => sort_by_company($list, 'staff_code', fn ($u) => staff_rank($u, $u)),
            'kana' => sort_kana($list),
            default => sort_reg($list, 'staff_code'),
        };
        [$list, $pager] = page_slice($list);
        // 担当者がまだいない会社の数（名前は出さない）。退会済みの会社は、切り替えに合わせて数える
        $noStaff = DB::table('ses_companies as s')->where('s.kind', 'ses')
            ->whereNotExists(fn ($w) => $w->select(DB::raw(1))->from('users')->whereColumn('users.ses_id', 's.id')->whereIn('users.role', ['ses', 'admin']));
        if (!show_left()) $noStaff->where('s.status', '!=', 'left');
        if ($ses !== null) $noStaff->where('s.id', $ses);
        $statuses = self::PERSON_STATUSES;
        $noStaff = $noStaff->count();
        $sesOptions = $this->sesOptions();
        return view('admin.ses-people', compact('list', 'pager', 'left', 'q', 'kind', 'status', 'order', 'statuses', 'noStaff', 'ses', 'sesOptions'));
    }

    // 会社の表示の並び
    const COMPANY_ORDERS = ['name' => '企業名順', 'reg' => '企業ID順', 'joined' => '参加日順'];

    // 会社の表示
    private function sesCompanies()
    {
        $q = query_str('q');
        $order = list_order(array_keys(self::COMPANY_ORDERS), 'name');
        $ses = $this->sesFilter();
        $list = DB::table('ses_companies as s')->where('s.kind', 'ses')->select('s.*')
            ->selectSub(DB::table('engineers')->whereColumn('ses_id', 's.id')->selectRaw('count(*)'), 'engs')
            ->selectSub(DB::table('contracts')->whereColumn('ses_id', 's.id')->where('status', 'active')->selectRaw('count(*)'), 'working')
            ->when($ses !== null, fn ($w) => $w->where('s.id', $ses))
            ->orderBy('name')->get();
        // 検索：企業名・企業 ID・PARK窓口担当者の氏名
        if ($q !== '') $list = $list->filter(fn ($s) => str_contains(mb_strtolower(implode(' ', [$s->name, $s->code, Registration::repName($s)[0]])), mb_strtolower($q)))->values();
        [$list, $left] = filter_left($list, 'ses'); // 退会済みは、選んだときだけ出す
        $list = match ($order) {
            'reg' => sort_reg($list, 'code'),
            'joined' => $list->sort(fn ($a, $b) => [!$a->joined_at, (string) $a->joined_at, (string) $a->code] <=> [!$b->joined_at, (string) $b->joined_at, (string) $b->code])->values(),
            default => $list,
        };
        [$list, $pager] = page_slice($list); // 1ページ 20 件
        // SES の人（状態を出すため）
        $reps = DB::table('users')->whereIn('id', $list->pluck('rep_user_id')->filter()->all())->get()->keyBy('id');
        $orders = self::COMPANY_ORDERS;
        $sesOptions = $this->sesOptions();
        return view('admin.ses-index', compact('list', 'reps', 'pager', 'left', 'q', 'order', 'orders', 'ses', 'sesOptions'));
    }

    public function sesNew() { return view('admin.ses-new', ['approve' => null, 'v' => (object) []]); }

    public function adminNew() { return view('admin.admin-new'); }

    // 管理者が SES を仮登録する：企業正式名称・PARK窓口担当者の姓・名・メール・企業代表者。登録すると PARK窓口担当者に仮登録のご案内が届く
    public function sesStore(Request $r)
    {
        $res = Registration::provisionalSes(['name' => $r->input('name'), 'sei' => $r->input('rep_sei'), 'mei' => $r->input('rep_mei'), 'email' => $r->input('email'),
            'ceo_same' => $r->input('ceo_same', '1'), 'ceo_name' => $r->input('ceo_name')], $r->user());
        if (isset($res['bad'])) return back()->withInput()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        return $this->go("/admin/ses/{$res['ses_id']}", '仮登録し、PARK窓口担当者に仮登録のご案内を送りました。');
    }

    // SES の画面で扱ってよい会社（kind が ses で、参加中などの会社）だけ返す。それ以外の行は 404
    private function sesOrFail(int $id): object
    {
        $s = DB::table('ses_companies')->where('kind', 'ses')->where('id', $id)->first();
        abort_unless($s, 404);
        return $s;
    }

    public function sesShow(int $id)
    {
        $s = $this->sesOrFail($id);
        // 担当者の数え・SES の交代の候補は、role=ses の人だけ（担当者を兼ねる管理者は混ぜない。K8）
        $users = DB::table('users')->where('ses_id', $id)->where('role', 'ses')->get();
        // この会社の担当者を兼ねている管理者（表に「管理者（兼任）」で出す。止めるボタンは出さない）
        $dualAdmins = DB::table('users')->where('ses_id', $id)->where('role', 'admin')->orderBy('id')->get();
        // 会社が参加中なのに、使える担当者がいないとき注意を出す。止めている人がいれば「再開」、いなければ「登録」を勧める
        $usable = $users->where('active', 1)->count();
        $noUsable = $s->status === 'active' && $usable === 0 && $users->count() > 0 ? ($users->whereNull('left_at')->count() > 0 ? 'stopped' : 'left') : null;
        $engs = sort_reg(DB::table('engineers')->where('ses_id', $id)->get(), 'code'); // EG- の順
        $egIds = $engs->pluck('id');
        // エンジニアの状態（ログインの人の状態。兼任の人はエンジニアの行 role='eg' を優先）
        $egUsers = DB::table('users')->whereIn('engineer_id', $egIds)->orderByRaw("case when role = 'eg' then 1 else 0 end")->get()->keyBy('engineer_id');
        foreach ($engs as $e) { $e->account = engineer_state($e, $egUsers[$e->id] ?? null); $e->mail = account_mail($egUsers[$e->id] ?? null); $e->login_id = SesController::provisionalLoginId($egUsers[$e->id] ?? null); }
        // SES の交代で選べる人：この会社の、本登録が済んだ担当者（今の SES を除く）
        $repCandidates = $users->filter(fn ($x) => $x->active && !$x->left_at && $x->registered_at && (int) $x->id !== (int) $s->rep_user_id)->values();
        // 表に出す行だけ、退会済みを除く（上の数え・交代の候補・「次のSES代表担当者」は全件のまま）
        // 並びは 代表 → 次の代表 → 一般（CH- の順）。兼任の管理者はそのあと
        [$usersShown, $usersLeft] = filter_left(sort_reg($users, 'staff_code')->sortBy(fn ($x) => staff_rank($x, $s))->values(), 'staff');
        $dualAdmins = sort_reg($dualAdmins, 'staff_code');
        [$dualAdminsShown, $dualLeft] = filter_left($dualAdmins, 'staff');
        [$engsShown, $egLeft] = filter_left($engs, 'eg');
        $staffLeft = ['hidden' => $usersLeft['hidden'] + $dualLeft['hidden'], 'shown' => $usersLeft['shown'] + $dualLeft['shown']];
        return view('admin.ses-show', [
            's' => $s, 'repName' => Registration::repName($s)[0], 'repCode' => $s->rep_user_id ? DB::table('users')->where('id', $s->rep_user_id)->value('staff_code') : null,
            'engsShown' => $engsShown, 'repCandidates' => $repCandidates,
            'users' => $users, 'noUsable' => $noUsable,
            'usersShown' => $usersShown, 'dualAdminsShown' => $dualAdminsShown, 'staffLeft' => $staffLeft, 'egLeft' => $egLeft,
            'me' => DB::table('users')->find(auth()->id()),
            // 停止の確認の文に添える、稼働中の契約と選考中の応募（エンジニアごとに問い合わせず、まとめて取る）
            'working' => DB::table('contracts')->whereIn('engineer_id', $egIds)->where('status', 'active')->pluck('engineer_id')->flip(),
            'inSel' => DB::table('applications')->whereIn('engineer_id', $egIds)->whereIn('status', PipelineController::OPEN)->get(['engineer_id'])->groupBy('engineer_id')->map->count(),
            'invs' => DB::table('invoices')->where('ses_id', $id)->orderByDesc('period')->get(),
        ]);
    }

    public function sesEdit(int $id)
    {
        $s = $this->sesOrFail($id);
        [, $sei, $mei] = Registration::repName($s);
        return view('admin.ses-edit', ['s' => $s, 'rep' => ['sei' => $sei, 'mei' => $mei]]);
    }

    public function sesUserNew(int $id)
    {
        $s = $this->sesOrFail($id);
        if ($s->status !== 'active') return $this->go("/admin/ses/$id", '一般担当者を登録できるのは、参加中の SES だけです。', 'bad');
        return view('admin.ses-user-new', ['s' => $s]);
    }

    // SES を退会済にする（記録は残す）。所属エンジニアも退会済にし、ログインできなくする。稼働中の契約があるときはできない
    public function sesDelete(Request $r, int $id)
    {
        $s = $this->sesOrFail($id);
        $back = $this->sesBack($r, $id);
        if ($s->status === 'left') return $this->go($back, 'すでに退会済みです。');
        if (DB::table('contracts')->where('ses_id', $id)->where('status', 'active')->exists()) return $this->go($back, '退会にできません。稼働中の契約があります。先に契約を終了してください。', 'bad');
        DB::transaction(function () use ($id, $r) {
            $egIds = DB::table('engineers')->where('ses_id', $id)->pluck('id');
            // 管理者を兼ねる人は、エンジニアの紐づけだけ外す（管理者としては引き続き入れる）
            foreach (DB::table('users')->where('role', 'admin')->whereIn('engineer_id', $egIds)->get(['id', 'engineer_id']) as $a) {
                DB::table('users')->where('id', $a->id)->update(['engineer_id' => null, 'updated_at' => now_str()]);
                N::audit($r->user()->id, 'dual-unlink', "#user {$a->id} ← エンジニア #{$a->engineer_id}");
            }
            DB::table('engineers')->where('ses_id', $id)->update(['status' => 'left']);
            DB::table('users')->where(fn ($q) => $q->where('ses_id', $id)->orWhereIn('engineer_id', $egIds))->whereIn('role', ['ses', 'eg'])->update(['active' => 0, 'left_at' => DB::raw("coalesce(left_at, '".now_str()."')")]);
            DB::table('ses_companies')->where('id', $id)->update(['status' => 'left']);
        });
        N::audit($r->user()->id, 'ses-leave', $s->name);
        return $this->go($back, 'SES「'.$s->name.'」と所属エンジニアを退会済みにしました。');
    }

    public function sesUpdate(Request $r, int $id)
    {
        $s = $this->sesOrFail($id);
        // 仮登録の間は、企業正式名称・SES の姓・名・メールの4つだけ直せる（電話・住所などは送られても入れない）
        if ($s->status === 'provisional') {
            $res = Registration::editProvisionalSes($s, ['name' => $r->input('name'), 'sei' => $r->input('rep_sei'), 'mei' => $r->input('rep_mei'), 'email' => $r->input('email'),
                'ceo_same' => $r->input('ceo_same', '1'), 'ceo_name' => $r->input('ceo_name')], $r->user());
            if (isset($res['bad'])) return back()->withInput()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
            return $this->go("/admin/ses/$id", $res['ok']);
        }
        // 本登録のあと：担当者の欄とメールは出さない。必須の欄は空にできない
        if ($s->status !== 'pending') return $this->updateRegisteredSes($r, $s);
        $ad = W::addressCols($r->all() + ['postal_code' => null, 'address' => null], '所在地'); // 送られなかった欄は空として扱う（この画面は全欄を送る）
        if (isset($ad['bad'])) return back()->withInput()->with('flash', ['msg' => $ad['bad'], 'type' => 'bad']);
        $ceo = Registration::ceoInput($r->all());
        if (is_string($ceo)) return back()->withInput()->with('flash', ['msg' => $ceo, 'type' => 'bad']);
        if ((int) $s->ceo_same !== $ceo['ceo_same'] || ($s->ceo_name ?? null) !== $ceo['ceo_name']) N::audit($r->user()->id, 'ses-ceo', "ses #{$id} 企業代表者を変更"); // 氏名は書かない
        DB::table('ses_companies')->where('id', $id)->update($ceo + [
            'name' => str_in($r->input('name')), ...W::sesPeopleCols($r->all()),
            'email' => strtolower((string) str_in($r->input('email'))) ?: null, 'phone' => str_in($r->input('phone')), ...$ad['ok'],
            'employees' => int_or_null($r->input('employees')), 'strengths' => str_in($r->input('strengths')), 'notes' => str_in($r->input('notes')), 'updated_at' => now_str(),
        ]);
        return $this->go("/admin/ses/$id", '保存しました。');
    }

    // 本登録が済んだ会社の編集（管理者）。企業名・SES の姓名・電話・住所などを直す。必須の欄は空にできない
    private function updateRegisteredSes(Request $r, object $s)
    {
        $in = Registration::companyInput($r->all());
        if ($bad = Requirements::checkNotEmpty('ses', true, $in) ?? Registration::checkCompanyInput($in)) return back()->withInput()->with('flash', ['msg' => $bad, 'type' => 'bad']);
        $ad = W::addressCols($r->all(), '所在地');
        if (isset($ad['bad'])) return back()->withInput()->with('flash', ['msg' => $ad['bad'], 'type' => 'bad']);
        $warn = null;
        $ceoNow = Registration::ceoColumns($in);
        if ((int) $s->ceo_same !== $ceoNow['ceo_same'] || ($s->ceo_name ?? null) !== $ceoNow['ceo_name']) N::audit($r->user()->id, 'ses-ceo', "ses #{$s->id} 企業代表者を変更"); // 氏名は書かない
        DB::transaction(function () use ($r, $s, $in, $ad, &$warn) {
            $warn = W::renameSes((int) $s->id, (string) $in['ses_name'], $r->user());
            DB::table('ses_companies')->where('id', $s->id)->update(Registration::ceoColumns($in) + ['phone' => $in['phone'], ...$ad['ok'],
                'employees' => int_or_null($r->input('employees')), 'strengths' => str_in($r->input('strengths')), 'notes' => str_in($r->input('notes')), 'updated_at' => now_str()]);
            Registration::syncRepName((int) $s->id, $in['name_sei'], $in['name_mei']);
        });
        return $warn ? $this->go("/admin/ses/{$s->id}", '保存しました。'.$warn, 'warn') : $this->go("/admin/ses/{$s->id}", '保存しました。');
    }

    // 申込中の SES を承認する入力画面：申し込みの内容を入れて出す（申し込みの画面は触らない）
    public function sesApproveForm(int $id)
    {
        $s = $this->sesOrFail($id);
        if ($s->status !== 'pending') return $this->go("/admin/ses/$id", '申込済みの SES だけ、承認できます。', 'bad');
        [$sei, $mei] = ($s->rep_sei || $s->rep_mei) ? [$s->rep_sei, $s->rep_mei] : (($s->contact_sei || $s->contact_mei) ? [$s->contact_sei, $s->contact_mei] : split_name($s->contact_name ?: $s->rep_name));
        return view('admin.ses-new', ['approve' => $s, 'v' => (object) ['name' => $s->name, 'rep_sei' => $sei, 'rep_mei' => $mei, 'email' => $s->email, 'ceo_same' => $s->ceo_same, 'ceo_name' => $s->ceo_name]]);
    }

    // 承認：同じ入力（企業正式名称・SES の姓名・メール）で仮登録に進める。申し込んだアドレスにも承認を知らせる
    public function sesApprove(Request $r, int $id)
    {
        $s = $this->sesOrFail($id);
        if ($s->status !== 'pending') return $this->go("/admin/ses/$id", '申込済みの SES だけ、承認できます。', 'bad');
        $res = Registration::provisionalSes(['name' => $r->input('name'), 'sei' => $r->input('rep_sei'), 'mei' => $r->input('rep_mei'), 'email' => $r->input('email'),
            'ceo_same' => $r->input('ceo_same', '1'), 'ceo_name' => $r->input('ceo_name')], $r->user(), $s);
        if (isset($res['bad'])) return back()->withInput()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        return $this->go("/admin/ses/$id", '承認し、PARK窓口担当者に仮登録のご案内を送りました。');
    }

    // SES の停止・再開・退会のあとの戻り先。一覧から押したら一覧へ（絞り込みを保つ）、それ以外は SES の詳細
    private function sesBack(Request $r, int $id): string
    {
        $query = $r->input('back_query');
        return $r->input('back') === 'list' ? list_back('/admin/ses', is_string($query) ? $query : null) : "/admin/ses/$id";
    }

    public function sesSuspend(Request $r, int $id)
    {
        $s = $this->sesOrFail($id);
        $back = $this->sesBack($r, $id);
        if ($s->status === 'left') return $this->go($back, '退会済みの SES は操作できません。', 'bad');
        if ($s->status === 'suspended') return $this->go($back, 'すでに停止中です。');
        if ($s->status === 'pending') return $this->go($back, '申込済みの SES は停止できません。承認するか、退会にしてください。', 'bad');
        if ($s->status === 'provisional') return $this->go($back, '仮登録の SES は停止できません。仮登録を取り消すか、退会にしてください。', 'bad');
        DB::table('ses_companies')->where('id', $id)->update(['status' => 'suspended']);
        N::audit($r->user()->id, 'ses-suspend', (string) $id);
        return $this->go($back, '停止しました。');
    }

    // 停止中の SES を参加中に戻す（招待メールは送らない）
    public function sesResume(Request $r, int $id)
    {
        $s = $this->sesOrFail($id);
        $back = $this->sesBack($r, $id);
        if ($s->status !== 'suspended') return $this->go($back, '停止していません。');
        DB::table('ses_companies')->where('id', $id)->update(['status' => 'active', 'updated_at' => now_str()]);
        N::audit($r->user()->id, 'ses-resume', (string) $id);
        return $this->go($back, '再開しました。');
    }

    public function sesUsers(Request $r, int $id)
    {
        $s = $this->sesOrFail($id);
        if ($s->status !== 'active') return $this->go("/admin/ses/$id", '一般担当者を登録できるのは、参加中の SES だけです。', 'bad');
        // 姓・名・メールの3つだけを受け取る（ふりがななどは、ご本人が本登録で入れる）。手続きは Registration
        [, $sei, $mei] = name_parts($r->all(), 'name', 'name');
        $res = Registration::provisionalPerson('ses', $id, ['sei' => $sei, 'mei' => $mei, 'email' => $r->input('email')], $r->user());
        if (isset($res['bad'])) return $this->go("/admin/ses/$id", $res['bad'], 'bad');
        if ($res['linked']) return $this->go("/admin/ses/$id", 'このメールアドレスのエンジニアのアカウントに、一般担当者の役割を足しました（仮登録のご案内は送っていません）。');
        return $this->go("/admin/ses/$id", '一般担当者を仮登録し、仮登録のご案内を送りました。');
    }

    // 管理者が、この会社の担当者を兼ねる・やめる。できるのは自分のことだけ（送られた別の id は使わない）
    public function staffDual(Request $r, int $id)
    {
        $res = W::startStaffDual($id, $r->user());
        abort_unless($res, 404);
        return $this->go("/admin/ses/$id", $res['msg'], $res['type']);
    }

    public function staffDualStop(Request $r, int $id)
    {
        $res = W::stopStaffDual($id, $r->user());
        abort_unless($res, 404);
        return $this->go("/admin/ses/$id", $res['msg'], $res['type']);
    }

    // SES の交代：本登録済みの担当者を選ぶ（user_id）。担当者がいない会社は、次の SES を仮登録する（sei・mei・email）
    public function changeRep(Request $r, int $id)
    {
        $this->sesOrFail($id);
        if ($r->filled('user_id')) {
            $raw = $r->input('user_id');
            $uid = (is_int($raw) || (is_string($raw) && ctype_digit($raw))) ? (int) $raw : 0;
            $res = Registration::changeRep($id, $uid, $r->user());
        } else {
            [, $sei, $mei] = name_parts($r->all(), 'name', 'name');
            $res = Registration::provisionalNextRep($id, ['sei' => $sei, 'mei' => $mei, 'email' => $r->input('email')], $r->user());
        }
        return $this->go("/admin/ses/$id", $res['msg'], $res['type']);
    }

    // 担当者の停止・再開・退会（手続きは Workflow）。管理者はどの会社でも、SES は自社の担当者だけ（ご自身は不可）。
    // 担当者の登録・停止・退会は SES と管理者だけ（担当者は 403。K13）。SES は交代のあとでなければ止められない（Workflow の repGuard）。
    // 戻り先は、管理者なら SES の詳細、SES なら会社情報
    private function sesUserDo(Request $r, int $id, int $uid, string $method)
    {
        $u = $r->user();
        $isSes = $u->role === 'ses';
        abort_unless($u->role === 'admin' || $isSes, 403);
        abort_if($isSes && (int) $u->ses_id !== $id, 404); // 他社の会社は見つからない扱い
        abort_if($isSes && !Requirements::isRep($u), 403);
        $this->sesOrFail($id);
        $back = $isSes ? '/ses/company' : "/admin/ses/$id";
        $toDetail = !$isSes && $r->input('back') === 'detail'; // 担当者の詳細の画面から押したとき
        if ($isSes && $uid === (int) $u->id && DB::table('users')->where('id', $uid)->where('ses_id', $id)->where('role', 'ses')->exists()) {
            return $this->go($back, 'ご自身は、停止・再開・退会にできません。別の担当者か管理者にお願いしてください。', 'bad');
        }
        $res = W::$method($id, $uid, $u);
        abort_unless($res, 404);
        // 詳細の画面から押したときは詳細に戻る。ただし兼任の人の退会で担当者でなくなったときは SES の詳細へ
        if ($toDetail && DB::table('users')->where('id', $uid)->where('role', 'ses')->where('ses_id', $id)->exists()) $back = "/admin/ses/$id/users/$uid";
        return $this->go($back, $res['msg'], $res['type']);
    }

    // 担当者の詳細（管理者だけ。その会社の SES 担当者でなければ 404）
    public function sesUserShow(int $id, int $uid)
    {
        $s = $this->sesOrFail($id);
        $u = DB::table('users')->where('id', $uid)->where('role', 'ses')->where('ses_id', $id)->first();
        abort_unless($u, 404);
        return view('admin.ses-user-show', ['s' => $s, 'u' => $u]);
    }

    public function sesUserSuspend(Request $r, int $id, int $uid) { return $this->sesUserDo($r, $id, $uid, 'suspendSesUser'); }
    public function sesUserResume(Request $r, int $id, int $uid) { return $this->sesUserDo($r, $id, $uid, 'resumeSesUser'); }
    public function sesUserDelete(Request $r, int $id, int $uid) { return $this->sesUserDo($r, $id, $uid, 'leaveSesUser'); }

    // ---------- エンジニア ----------
    public function engineers(Request $r)
    {
        $q = query_str('q'); $st = isset(PARK_LABELS['engStatus'][query_str('status')]) ? query_str('status') : '';
        $order = list_order(array_keys(PARK_ORDERS));
        $ses = $this->sesFilter();
        $list = DB::table('engineers as e')->join('ses_companies as s', 's.id', '=', 'e.ses_id')->select('e.*', 's.name as ses_name', 's.code as ses_code')
            ->when($ses !== null, fn ($w) => $w->where('e.ses_id', $ses))
            ->selectSub(DB::table('engineer_projects')->whereColumn('engineer_id', 'e.id')->selectRaw('count(*)'), 'projs')->orderByDesc('e.updated_at')->get();
        $skills = \App\Services\SkillChecks::summaryMany($list->pluck('id')->all()); // 同じ技術は1回だけ
        $egUsers = DB::table('users')->whereIn('engineer_id', $list->pluck('id'))->orderByRaw("case when role = 'eg' then 1 else 0 end")->get()->keyBy('engineer_id');
        foreach ($list as $e) { $e->skills = $skills[$e->id] ?? ''; $e->account = engineer_state($e, $egUsers[$e->id] ?? null); $e->mail = account_mail($egUsers[$e->id] ?? null); $e->login_id = SesController::provisionalLoginId($egUsers[$e->id] ?? null); }
        if ($st) $list = $list->where('status', $st);
        if ($q !== '') $list = $list->filter(fn ($e) => str_contains(mb_strtolower(implode(' ', [$e->name, $e->kana, $e->skills, $e->ses_name, $e->strengths, $e->code, $e->ses_code])), mb_strtolower($q)));
        [$list, $left] = filter_left($list, 'eg', $st === 'left' || show_left()); // 状態で「退会済み」を選んだときは、その条件を優先して出す
        $list = match ($order) {
            'company' => sort_by_company($list, 'code'),
            'kana' => sort_kana($list),
            default => sort_reg($list, 'code'),
        };
        [$list, $pager] = page_slice($list); // 1ページ 20 件
        $egIds = $list->pluck('id');
        $staff = \App\Services\EgStaff::ofMany($list); // 担当者（まとめて読む）
        foreach ($list as $e) { $x = $staff[(int) $e->id] ?? null; $e->staff_name = $x?->name; $e->staff_code = $x?->staff_code; }
        return view('admin.engineers', [
            'list' => $list, 'pager' => $pager, 'q' => $q, 'st' => $st, 'left' => $left, 'order' => $order,
            'ses' => $ses, 'sesOptions' => $this->sesOptions(),
            // 連絡メールを送れる人（行にチェックを出す）。判定は DirectMail の1か所
            'mailable' => \App\Services\DirectMail::engineerTargets($r->user(), $egIds->all())['ok'],
            // 停止の確認の文に添える、稼働中の契約と選考中の応募（エンジニアごとに問い合わせず、まとめて取る）
            'working' => DB::table('contracts')->whereIn('engineer_id', $egIds)->where('status', 'active')->pluck('engineer_id')->flip(),
            'inSel' => DB::table('applications')->whereIn('engineer_id', $egIds)->whereIn('status', PipelineController::OPEN)->get(['engineer_id'])->groupBy('engineer_id')->map->count(),
        ]);
    }

    public function operator(Request $r)
    {
        $e = DB::table('engineers')->find((int) $r->input('engineer_id'));
        if ($e) {
            DB::table('engineers')->where('id', $e->id)->update(['is_operator' => !$e->is_operator]);
            N::audit($r->user()->id, 'operator-flag', $e->name);
        }
        return $this->go('/admin/engineers', '切り替えました。');
    }

    // ---------- 案件・選考・契約（管理者は、案件は見るだけ。選考・上位調整・契約は SES と同じ表を全社分で見る。v0.35.0） ----------
    public function cases(Request $r)
    {
        $st = query_str('status') ?: 'open';
        // 受注SES：選んだ企業、'none' は受注SES が未設定の案件、ほかは全部
        $ses = query_str('ses') === 'none' ? 'none' : $this->sesFilter();
        // 受注担当者：案件を登録した受注 SES の担当者（cases.registered_by。2026-12-05 TEZZO）
        $q = DB::table('cases as c')->leftJoin('ses_companies as s', 's.id', '=', 'c.source_ses_id')->leftJoin('users as ru', 'ru.id', '=', 'c.registered_by')
            ->select('c.*', 's.name as ses_name', 's.code as ses_code', 'ru.name as reg_name', 'ru.staff_code as reg_code')
            ->selectSub(DB::table('case_offers')->whereColumn('case_id', 'c.id')->selectRaw('count(*)'), 'offers')
            ->selectSub(DB::table('applications')->whereColumn('case_id', 'c.id')->selectRaw('count(*)'), 'apps')->orderByDesc('c.id');
        if ($st !== 'all') $q->where('c.status', $st);
        if ($ses === 'none') $q->whereNull('c.source_ses_id');
        elseif ($ses !== null) $q->where('c.source_ses_id', $ses);
        return view('admin.cases', ['list' => $q->get(), 'st' => $st, 'ses' => $ses, 'sesOptions' => $this->sesOptions()]);
    }

    // 一覧のチェック・SES 企業・ページ（許した値だけ）
    private function applyQuery(Request $r): array
    {
        $q = ApplyBoard::query($r->query(), true);
        unset($q['ses']);
        $ses = $this->sesFilter();
        return $ses === null ? $q : $q + ['ses' => $ses];
    }

    public function applications(Request $r)
    {
        $filtered = $r->query('f') === '1';
        $q = $this->applyQuery($r);
        $state = $filtered ? $q['state'] : ['progress', 'ended'];
        $ses = $this->sesFilter();
        return view('admin.applications', [
            'board' => ApplyBoard::page($r->user(), $state, (int) $r->query('page', 1), $ses),
            'state' => $state, 'filtered' => $filtered, 'q' => $q, 'ses' => $ses, 'sesOptions' => $this->sesOptions(),
        ]);
    }

    // 案件×エンジニアの詳細（SES の詳細と同じ部品。見るだけ）。一覧に出ない組は 404
    public function application(Request $r, int $case, int $eg)
    {
        $pair = ApplyBoard::pair($r->user(), $case, $eg, $this->sesFilter());
        abort_unless($pair, 404);
        $q = $this->applyQuery($r);
        return view('ses.application', [
            'c' => $pair['case'], 'g' => $pair['eg'], 'q' => $q, 'asAdmin' => true,
            'isSource' => true, // プロバイダーへのメールは、管理者も開ける
            'back' => ApplyBoard::listUrl($q, '/admin/applications'),
            'keep' => [],
        ]);
    }

    public function upper(Request $r)
    {
        $ses = $this->sesFilter();
        return view('admin.upper', ['board' => UpperBoard::page($r->user(), (int) $r->query('page', 1), $ses), 'ses' => $ses, 'sesOptions' => $this->sesOptions(),
            // v0.55.0 進行中の上位調整（見るだけ）と、結び付いていない受信メールの数
            'active' => \App\Services\UpperFlow::active($ses), 'unlinked' => \App\Services\Inbound::unlinkedCount()]);
    }

    public function contracts(Request $r)
    {
        return $this->contractList($r);
    }

    // エンジニア1人の「実績一覧」：そのエンジニアの全社の契約（前の所属の契約も）
    public function engineerResults(Request $r, int $id)
    {
        $eg = DB::table('engineers')->where('id', $id)->first(['id', 'code', 'name', 'status']);
        abort_unless($eg, 404);
        return $this->contractList($r, $eg);
    }

    private function contractList(Request $r, ?object $eg = null)
    {
        $state = ContractBoard::state($r);
        $ses = $this->sesFilter();
        return view('admin.contracts', ['list' => ContractBoard::rows($ses, $state, $eg ? (int) $eg->id : null),
            'state' => $state, 'eg' => $eg, 'ses' => $ses, 'sesOptions' => $this->sesOptions()]);
    }

    // ---------- 請求 ----------
    public function invoices(Request $r)
    {
        $list = DB::table('invoices as i')->join('ses_companies as s', 's.id', '=', 'i.ses_id')->select('i.*', 's.name as ses_name')->orderByDesc('i.period')->orderBy('s.name')->get();
        return view('admin.invoices', ['list' => $list, 'period' => $r->query('period') ?: this_month()]);
    }

    public function buildInvoices(Request $r)
    {
        $period = (string) $r->input('period');
        if (!preg_match('/^\d{4}-\d{2}$/', $period)) return $this->go('/admin/invoices', '対象の月を選んでください。', 'bad');
        $n = 0;
        foreach (DB::table('ses_companies')->where('kind', 'ses')->whereNotIn('status', ['pending', 'provisional'])->pluck('id') as $id) if (Billing::build($id, $period)) $n++;
        N::audit($r->user()->id, 'invoice-build', $period);
        return $this->go("/admin/invoices?period=$period", $n ? "{$period} の請求書を {$n} 件作りました（下書き）。" : "{$period} に請求するものはありません。");
    }

    public function issueInvoice(Request $r, int $id)
    {
        $inv = DB::table('invoices')->find($id);
        abort_unless($inv, 404);
        // 下書きだけを1回だけ発行にする（2回押しても、番号もお知らせも1回分）
        // 発行と番号付けは1つのトランザクション（途中で止まっても、番号の無い発行済みができない）
        $code = DB::transaction(function () use ($id) {
            $issued = DB::table('invoices')->where('id', $id)->where('status', 'draft')->update(['status' => 'issued', 'issued_at' => now_str()]);
            return $issued ? Ids::assign('IV', $id) : false; // 請求書の番号は、発行のときに付ける
        });
        if ($code === false) return $this->go("/invoices/$id", 'すでに発行済みです。');
        N::toSes($inv->ses_id, "{$inv->period} 分のご請求書".Ids::tag($code), "{$inv->period} 分の成功報酬のご請求書を発行しました。\nご請求金額：".yen($inv->total).'（税込）', "/invoices/$id", true, 'invoice');
        N::audit($r->user()->id, 'invoice-issue', "{$inv->period} SES {$inv->ses_id}");
        return $this->go("/invoices/$id", '発行し、SES に知らせました。');
    }

    public function paidInvoice(Request $r, int $id)
    {
        // 発行済みのものだけ入金にできる（下書きを入金にしない・2回押しても1回分）
        $n = DB::table('invoices')->where('id', $id)->where('status', 'issued')->update(['status' => 'paid', 'paid_at' => now_str()]);
        if (!$n) return $this->go("/invoices/$id", '発行済みの請求書だけ、入金を記録できます。', 'bad');
        N::audit($r->user()->id, 'invoice-paid', (string) $id);
        return $this->go("/invoices/$id", '入金を記録しました。');
    }

    // ---------- やり取り・メール ----------
    public function messages()
    {
        $list = DB::table('messages as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->groupBy('e.id', 'e.name', 'e.code')
            ->select('e.id', 'e.name', 'e.code', DB::raw('max(m.created_at) as last'), DB::raw('count(*) as n'), DB::raw('sum(case when m.read_by_admin = 0 then 1 else 0 end) as unread'))
            ->orderByDesc('last')->get();
        return view('admin.messages', compact('list'));
    }

    public function mail()
    {
        return view('admin.mail', ['list' => DB::table('mail_outbox')->orderByDesc('id')->limit(300)->get(), 'canSend' => N::canSend()]);
    }

    public function mailShow(int $id)
    {
        $m = DB::table('mail_outbox')->find($id);
        abort_unless($m, 404);
        // v0.60.0 添付の名前とサイズだけ（中身のダウンロードは出さない。中身は応募メールの画面から）
        return view('admin.mail-show', ['m' => $m, 'canSend' => N::canSend(), 'attachments' => DB::table('mail_attachments')->where('outbox_id', $id)->orderBy('id')->get(['filename', 'size'])]);
    }

    public function resend(int $id)
    {
        $ok = N::deliver($id);
        return $this->go("/admin/mail/$id", $ok ? '送りました。' : '送れませんでした。', $ok ? 'ok' : 'bad');
    }

    public function flush() { N::flush(); return $this->go('/admin/mail', '送信待ちを送りました。'); }

    public function broadcast(Request $r)
    {
        $t = (string) $r->input('target');
        $subject = (string) str_in($r->input('subject')); $body = (string) str_in($r->input('body'));
        if (!$subject || !$body) return $this->go('/admin/mail', '件名と本文を入れてください。', 'bad');
        $q = DB::table('users')->where('active', 1);
        // エンジニアあては、エンジニアを兼ねている人（role を問わない）も含む。使えるエンジニア＝停止中でも退会済でもない
        // 仮登録のエンジニア・仮登録の人には送らない（条件は Registration::usableEngineers）
        $q->whereNotNull('registered_at');
        $usableEg = Registration::usableEngineers(DB::table('engineers'))->select('id');
        // 会社が参加中でない SES 担当者には送らない。エンジニアあては会社で絞らない（兼任の人はエンジニアとして届く）
        $sesOk = fn ($w) => $w->where('role', 'ses')->whereIn('ses_id', DB::table('ses_companies')->where('status', 'active')->select('id'));
        match ($t) {
            'ses' => $q->where($sesOk),
            'eg' => $q->whereIn('engineer_id', $usableEg),
            'eg_available' => $q->whereIn('engineer_id', Registration::usableEngineers(DB::table('engineers')->where('status', 'available'))->select('id')),
            default => $q->where(fn ($w) => $w->where($sesOk)->orWhereIn('engineer_id', $usableEg)),
        };
        $users = $q->get();
        foreach ($users as $u) N::queueMail($u->email, $u->name, $subject, user_label($u)." 様\n\n$body", 'broadcast', fromName: admin_sender($r->user()));
        N::audit($r->user()->id, 'broadcast', "{$t}：{$subject}（".count($users).'通）');
        return $this->go('/admin/mail', count($users).'通を配信しました。');
    }

    // ---------- 分析 ----------
    public function reports()
    {
        $funnel = self::funnel();
        $sesRows = DB::table('ses_companies')->where('kind', 'ses')->where('status', 'active')->orderBy('name')->get()->map(function ($s) {
            $f = self::funnel($s->id);
            return [$s->name, $f[0][1], $f[1][1], $f[3][1], $f[5][1], pct($f[5][1], $f[0][1])];
        });
        $won = DB::table('contracts as k')->join('applications as a', 'a.id', '=', 'k.application_id')->get(['a.applied_at', 'k.created_at']);
        $avgDays = $won->count() ? round($won->avg(fn ($w) => days_between($w->applied_at, $w->created_at))) : null;
        $offers = DB::table('case_offers')->count(); $offersApplied = DB::table('case_offers')->where('status', 'applied')->count();
        $contracts = DB::table('contracts')->count(); $extended = DB::table('contracts')->where('extensions', '>', 0)->count();
        $months = DB::table('contracts')->pluck('start_date')->map(fn ($d) => substr($d, 0, 7))->unique()->sortDesc()->take(12);
        return view('admin.reports', [
            'funnel' => $funnel, 'sesRows' => $sesRows, 'avgDays' => $avgDays,
            'offerRate' => [pct($offersApplied, $offers), "$offersApplied / $offers"], 'extRate' => [pct($extended, $contracts), "$extended / $contracts"],
            'reasons' => DB::table('applications')->where('status', 'rejected')->groupBy('reject_reason')->select('reject_reason as r', DB::raw('count(*) as n'))->orderByDesc('n')->get(),
            'declines' => DB::table('case_offers')->where('status', 'declined')->groupBy('decline_reason')->select('decline_reason as r', DB::raw('count(*) as n'))->orderByDesc('n')->get(),
            'revenue' => $months->map(fn ($m) => [$m, Billing::monthTotal($m)])->values(),
        ]);
    }

    // ---------- 設定・記録 ----------
    public function settings()
    {
        return view('admin.settings', ['canSend' => N::canSend()]);
    }

    // 管理者の一覧と登録
    public function adminsIndex()
    {
        return view('admin.admins', ['admins' => DB::table('users')->where('role', 'admin')->orderBy('id')->get()]);
    }

    public function saveSettings(Request $r)
    {
        foreach (array_keys(PARK_DEFAULT_SETTINGS) as $k) if ($r->has($k)) set_setting($k, trim((string) $r->input($k)));
        N::audit($r->user()->id, 'settings', mb_substr(json_encode($r->except('_token'), JSON_UNESCAPED_UNICODE), 0, 300));
        return $this->go('/admin/settings', '保存しました。');
    }

    public function testMail(Request $r)
    {
        $id = N::queueMail((string) $r->input('to'), $r->user()->name, 'テストメール', 'PARK からのテストメールです。届いていれば、メールの設定は正しく動いています。', 'test', fromName: admin_sender($r->user()));
        if (!N::canSend()) return $this->go('/admin/mail', 'メールの送信が設定されていないため、保存だけしました。', 'warn');
        $ok = DB::table('mail_outbox')->where('id', $id)->value('status') === 'sent';
        return $this->go('/admin/settings', $ok ? '送りました。届いたか確認してください。' : '送れませんでした。メールの画面でエラーを確認してください。', $ok ? 'ok' : 'bad');
    }

    // 管理者が管理者を仮登録する：企業名・姓・名・メールの4つだけ（電話などは、ご本人が本登録で入れる）。手続きは Registration
    public function admins(Request $r)
    {
        [, $sei, $mei] = name_parts($r->all(), 'name', 'name');
        $res = Registration::provisionalAdmin(['company' => $r->input('company_name'), 'sei' => $sei, 'mei' => $mei, 'email' => $r->input('email')], $r->user());
        if (isset($res['bad'])) return back()->withInput()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        if ($res['linked']) return $this->go('/admin/admins', 'このメールアドレスのエンジニアのアカウントに、管理者の役割を足しました（仮登録のご案内は送っていません）。');
        return $this->go('/admin/admins', '仮登録し、仮登録のご案内を送りました。');
    }

    // 管理者の詳細（管理者だけ。住所などの個人情報が出る）
    public function adminShow(int $id)
    {
        $u = DB::table('users')->where('id', $id)->where('role', 'admin')->first();
        abort_unless($u, 404);
        return view('admin.admin-show', ['u' => $u, 'self' => $u->id === auth()->id()]);
    }

    // 管理者の編集画面
    public function adminEdit(int $id)
    {
        $u = DB::table('users')->where('id', $id)->where('role', 'admin')->first();
        abort_unless($u, 404);
        if ($u->left_at) return $this->go("/admin/admins/$id", '退会済みの人は直せません。', 'bad');
        return view('admin.admin-edit', ['u' => $u, 'self' => $u->id === auth()->id()]);
    }

    public function adminUpdate(Request $r, int $id)
    {
        $target = DB::table('users')->where('id', $id)->where('role', 'admin')->first();
        abort_unless($target, 404);
        if ($target->left_at) return $this->go("/admin/admins/$id", '退会済みの人は直せません。', 'bad');
        $res = W::updateAdmin($id, $r->only(['name_sei', 'name_mei', 'kana_sei', 'kana_mei', 'company_name', 'email', 'position', 'phone', 'postal_code', 'address']), $r->user());
        if ($res['type'] === 'bad') return back()->withInput()->with('flash', ['msg' => $res['msg'], 'type' => 'bad']);
        return $this->go("/admin/admins/$id", $res['msg'], $res['type']);
    }

    // 管理者の停止・再開・退会（手続きは Workflow）。一覧から押したら一覧へ、それ以外は管理者の詳細へ。
    // 兼任の人の退会で管理者でなくなったときは、詳細が開けないので一覧へ
    private function adminDo(Request $r, int $id, string $method)
    {
        $res = W::$method($id, $r->user());
        abort_unless($res, 404);
        $query = $r->input('back_query');
        $back = $r->input('back') === 'list' ? list_back('/admin/admins', is_string($query) ? $query : null) : "/admin/admins/$id";
        if (!DB::table('users')->where('id', $id)->where('role', 'admin')->exists()) $back = '/admin/admins';
        return $this->go($back, $res['msg'], $res['type']);
    }

    public function adminSuspend(Request $r, int $id) { return $this->adminDo($r, $id, 'suspendAdmin'); }
    public function adminResume(Request $r, int $id) { return $this->adminDo($r, $id, 'resumeAdmin'); }
    public function adminDelete(Request $r, int $id) { return $this->adminDo($r, $id, 'leaveAdmin'); }

    public function audit()
    {
        $list = DB::table('audit_log as l')->leftJoin('users as u', 'u.id', '=', 'l.user_id')->select('l.*', 'u.name')->orderByDesc('l.id')->limit(500)->get();
        return view('admin.audit', compact('list'));
    }

    // ---------- 技術マスタ（案件メールとエンジニアのスキルを突き合わせる辞書） ----------
    public function skills(Request $r)
    {
        $q = trim((string) $r->query('q')); $cat = (string) $r->query('cat');
        $query = DB::table('skill_terms as t')->select('t.*')->orderBy('reviewed')->orderBy('category')->orderBy('name');
        if ($cat) $query->where('category', $cat);
        if ($q !== '') $query->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('aliases', 'like', "%$q%"));
        // 使っている人は、スキル表と経歴の両方から数える（同じ人は1回）
        return view('admin.skills', ['list' => $query->get(), 'used' => \App\Services\SkillTable::usedCounts(), 'q' => $q, 'cat' => $cat,
            'unreviewed' => DB::table('skill_terms')->where('reviewed', false)->count(), 'all' => DB::table('skill_terms')->orderBy('name')->pluck('name', 'id')->all(),
            'catCounts' => DB::table('skill_terms')->selectRaw('category, count(*) as n')->groupBy('category')->pluck('n', 'category')->all()]);
    }

    public function addSkill(Request $r)
    {
        $name = trim((string) $r->input('name'));
        if ($name === '' || \App\Support\SkillCatalog::find($name)) return $this->go('/admin/skills', 'その言葉は空か、すでにマスタにあります（別名を含む）。', 'bad');
        DB::table('skill_terms')->insert(['name' => $name, 'category' => (string) $r->input('category', 'other'), 'aliases' => str_in($r->input('aliases')),
            'source' => 'user', 'reviewed' => true, 'created_at' => now(), 'updated_at' => now()]);
        \App\Support\SkillCatalog::forget();
        \App\Services\ProjectSkills::rebuildAll(); // 足した言葉を、経歴の索引に反映する
        N::audit($r->user()->id, 'skill-add', $name);
        return $this->go('/admin/skills', "「{$name}」を追加しました。");
    }

    public function updateSkill(Request $r, int $id)
    {
        $t = DB::table('skill_terms')->find($id);
        abort_unless($t, 404);
        $name = trim((string) $r->input('name')) ?: $t->name;
        if ($name !== $t->name && DB::table('skill_terms')->where('name', $name)->exists()) return $this->go('/admin/skills', '同じ名前がすでにあります。統合を使ってください。', 'bad');
        DB::table('skill_terms')->where('id', $id)->update(['name' => $name, 'category' => (string) $r->input('category', $t->category),
            'aliases' => str_in($r->input('aliases')), 'reviewed' => true, 'updated_at' => now()]);
        DB::table('engineer_skills')->where('term_id', $id)->update(['name' => $name, 'category' => (string) $r->input('category', $t->category)]);
        \App\Support\SkillCatalog::forget();
        \App\Services\ProjectSkills::rebuildAll(); // 分類・別名の変更や確認済みを、経歴の索引に反映する
        N::audit($r->user()->id, 'skill-update', $name);
        return back()->with('flash', ['msg' => "「{$name}」を確認済みにしました。", 'type' => 'ok']);
    }

    // 同じ技術の言い換え（例：自動で足した「Postgre」）を、正式な技術の別名にまとめる
    public function mergeSkill(Request $r, int $id)
    {
        $t = DB::table('skill_terms')->find($id);
        $to = DB::table('skill_terms')->find((int) $r->input('to'));
        abort_unless($t && $to && $t->id !== $to->id, 404);
        // 別名の追加・スキル表と経歴の付け替え・マスタの削除は、全部で1つの transaction（途中で失敗したら全部戻る）
        \App\Services\SkillTable::mergeTerms($t->id, $to->id);
        \App\Services\ProjectSkills::rebuildAll(); // 統合先が技術ではない分類のとき、経歴の索引に入らないようにする
        N::audit($r->user()->id, 'skill-merge', "{$t->name} → {$to->name}");
        return $this->go('/admin/skills', "「{$t->name}」を「{$to->name}」の別名にまとめました。");
    }
}
