<?php

namespace App\Http\Controllers;

use App\Services\Affiliation;
use App\Services\EgStaff;
use App\Services\EngineerDocs;
use App\Services\EngineerIntro;
use App\Services\Matcher;
use App\Services\Notifier as N;
use App\Services\ProjectSkills;
use App\Services\Qa;
use App\Services\SkillChecks;
use App\Services\Registration;
use App\Services\Workflow as W;
use App\Support\Perms;
use App\Support\Requirements;
use App\Support\SkillForm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// エンジニア：登録・プロフィール・スキル・経験票・スキルシート・管理者とのやり取り
class EngineerController extends Controller
{
    private function load(Request $r, int $id)
    {
        $e = DB::table('engineers as e')->join('ses_companies as s', 's.id', '=', 'e.ses_id')->where('e.id', $id)->select('e.*', 's.name as ses_name', 's.code as ses_code')->first();
        abort_unless($e, 404);
        abort_unless(Perms::engineer($r->user(), $e), 403);
        return $e;
    }

    // 仮登録の入力画面（姓・名・メールの3つだけ）。管理者は、参加中の SES を選ぶ（SES の画面から来たときは、その SES に決まる）。
    // SES の人は自社に固定
    public function create(Request $r)
    {
        $sesFixed = null;
        $sesOptions = null;
        if ($r->user()->role === 'admin') {
            $active = DB::table('ses_companies')->where('kind', 'ses')->where('status', 'active')->orderBy('name')->pluck('name', 'id')->all();
            $ses = (string) $r->query('ses');
            if ($ses !== '') {
                if (!ctype_digit($ses) || !isset($active[(int) $ses])) {
                    return redirect('/admin/ses?view=company')->with('flash', ['msg' => 'エンジニアは、SES の画面で SES を選んでから登録します。', 'type' => 'warn']);
                }
                $sesFixed = ['id' => (string) (int) $ses, 'name' => $active[(int) $ses]];
            } elseif (!$active) {
                return redirect('/admin/ses?view=company')->with('flash', ['msg' => 'エンジニアを登録できる、参加中の SES がありません。', 'type' => 'warn']);
            } else {
                $sesOptions = $active;
            }
        }
        return view('engineers.new', ['sesFixed' => $sesFixed, 'sesOptions' => $sesOptions]);
    }

    // 仮登録中のエンジニアは、上位が技術・住所などを入れられない（本人が本登録のあとに入れる。K18）。仮登録の直しの画面へ案内する。
    // 「仮登録中」＝本登録が済んでいないアカウント（role='eg'）がある。ログインの無い古い行は対象にしない
    private function guardProvisional(object $e): void
    {
        $u = DB::table('users')->where('engineer_id', $e->id)->where('role', 'eg')->whereNull('registered_at')->first();
        if (!$u) return;
        throw new \Illuminate\Http\Exceptions\HttpResponseException(
            $this->go("/people/{$u->id}/edit", '仮登録中のため、技術・住所などはまだ入れられません。本登録が済むと、ご本人が入れられます。氏名・メールだけ、ここで直せます。', 'warn'));
    }

    // 上位が使う編集の入口の入り口（load に、仮登録の守りを足したもの）
    private function loadForEdit(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        if ($r->user()->role !== 'eg') $this->guardProvisional($e);
        return $e;
    }

    // 氏名・ふりがなの姓・名を整える（前後の空白は全角も取る）。姓・名の欄が無く name だけ来たら、空白で分ける。
    // 戻り値は [整えた入力, 姓・名の欄で送られたか, 長さのエラー（なければ null）]
    private function cleanNames(array $body): array
    {
        $split = !array_key_exists('name_sei', $body) && !array_key_exists('name_mei', $body);
        foreach (['name' => 'name', 'kana' => 'kana'] as $full => $base) {
            if (!array_key_exists($base.'_sei', $body) && !array_key_exists($base.'_mei', $body)) {
                if (!array_key_exists($full, $body)) continue;
                [$body[$base.'_sei'], $body[$base.'_mei']] = split_name(is_string($body[$full]) ? $body[$full] : null);
            }
            $body[$base.'_sei'] = clean_name($body[$base.'_sei'] ?? null);
            $body[$base.'_mei'] = clean_name($body[$base.'_mei'] ?? null);
            $body[$full] = join_name($body[$base.'_sei'], $body[$base.'_mei']);
        }
        $label = ['name_sei' => '氏名（姓）', 'name_mei' => '氏名（名）', 'kana_sei' => 'ふりがな（姓）', 'kana_mei' => 'ふりがな（名）'];
        $err = null;
        foreach ($label as $k => $t) if (mb_strlen((string) ($body[$k] ?? '')) > 50) { $err = "{$t}は50文字までにしてください。"; break; }
        return [$body, !$split, $err];
    }

    public function store(Request $r)
    {
        // 入れるのは 姓・名・メール の3つだけ（住所・電話などは、ご本人が本登録で入れる。送られても無視する）
        [$body, , $lenErr] = $this->cleanNames($r->only('name', 'name_sei', 'name_mei'));
        $hasName = ($body['name_sei'] ?? null) && ($body['name_mei'] ?? null);
        if ($r->user()->role === 'ses') $sesId = $r->user()->ses_id;
        else {
            // 管理者が選べるのは、参加中の SES だけ（'direct' など数字でない値は 0 になり、はじかれる）
            $sesId = (int) $r->input('ses_id');
            if (!DB::table('ses_companies')->where('id', $sesId)->where('kind', 'ses')->where('status', 'active')->exists()) $sesId = 0;
        }
        if (!$sesId || !$hasName) return back()->withInput()->with('flash', ['msg' => '所属と氏名を入れてください。', 'type' => 'bad']);
        if ($lenErr) return back()->withInput()->with('flash', ['msg' => $lenErr, 'type' => 'bad']);
        // 推薦文（任意。SES・担当者だけ。管理者が送ってきても無視する）。誤りがあれば、仮登録もしないで戻す
        $intro = null;
        $introIn = $r->user()->role === 'ses' ? $r->input('intro') : null;
        if (is_string($introIn) && trim($introIn) !== '') {
            [$intro, $introErr] = EngineerIntro::check($introIn);
            if ($introErr) return back()->withInput()->with('flash', ['msg' => $introErr, 'type' => 'bad']);
        }
        $res = Registration::provisionalPerson('eg', (int) $sesId, ['sei' => $body['name_sei'], 'mei' => $body['name_mei'], 'email' => $r->input('email')], $r->user());
        if (isset($res['bad'])) return back()->withInput()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        $id = (int) $res['engineer_id'];
        $self = $res['linked'] && (int) $res['linked']->id === (int) $r->user()->id;
        // 推薦文を保存して、スキルを抜き出す（自分自身を足したときは保存しない）
        $introMsg = '';
        if ($intro !== null) {
            if ($self) $introMsg = 'ご自身の推薦文は登録できません。';
            else {
                $saved = EngineerIntro::save($r->user(), DB::table('engineers')->find($id), $intro);
                $introMsg = isset($saved['ok']) ? '推薦文を保存し、スキルを'.count($saved['added']).'件登録しました。' : ($saved['bad'] ?? '推薦文は保存できませんでした。');
            }
        }
        // 推薦文を入れずに登録した SES・担当者には、詳細の画面で「続けて推薦文を登録しますか？」と1回だけ聞く（管理者・推薦文を入れた・自分自身のときは聞かない）
        $prompt = $r->user()->role === 'ses' && $intro === null && !$self ? ($res['linked'] ? 'linked' : 'sent') : null;
        if ($res['linked']) {
            $go = $this->go("/engineers/$id", ($self
                ? 'ご自身をエンジニアとして登録しました。エンジニアの画面は、ログアウトして入り直し、「エンジニア」を選ぶと開けます。'
                : '登録しました。このメールアドレスの方のアカウントに、エンジニアの役割を足しました（仮登録のご案内は送っていません）。').$introMsg);
        } else {
            $go = $this->go("/engineers/$id", '仮登録し、ご本人に仮登録のご案内を送りました。'.$introMsg);
        }
        return $prompt ? $go->with('intro_prompt', $prompt) : $go;
    }

    // ---------- 推薦文（v0.19.0。判定は EngineerIntro。見られない人は 403） ----------

    // 推薦文の画面：管理者は全社の分を読むだけ。SES・担当者は自社の分を読んで、貼り付けて保存する
    public function intro(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $u = $r->user();
        abort_unless(EngineerIntro::canView($u, $e), 403);
        $rows = $u->role === 'admin' ? EngineerIntro::rowsForAdmin($e) : collect([EngineerIntro::rowFor($u, $e)])->filter()->values();
        return view('engineers.intro', ['e' => $e, 'rows' => $rows, 'canEdit' => EngineerIntro::canEdit($u, $e), 'result' => session('intro_result')]);
    }

    public function saveIntro(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $res = EngineerIntro::save($r->user(), $e, is_string($r->input('body')) ? $r->input('body') : '');
        abort_if(isset($res['forbidden']), 403);
        // 失敗のときは、本文（個人情報）をセッションに残さない
        if (isset($res['bad'])) return back()->withInput($r->except('body', '_token'))->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        return $this->go("/engineers/$id/intro", '推薦文を保存し、スキルを抜き出しました。')->with('intro_result', $res);
    }

    public function deleteIntro(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $res = EngineerIntro::delete($r->user(), $e);
        abort_if(isset($res['forbidden']), 403);
        if (isset($res['bad'])) return back()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        return $this->go("/engineers/$id", '推薦文を消しました。');
    }

    public function show(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        // 推薦文のカード（管理者と自社の SES・担当者だけ。本人・兼任の人の自分自身の分は出さない）
        $introView = EngineerIntro::canView($r->user(), $e);
        return view('engineers.show', [
            'introView' => $introView,
            'introCanEdit' => $introView && EngineerIntro::canEdit($r->user(), $e),
            'introRows' => !$introView ? collect() : ($r->user()->role === 'admin' ? EngineerIntro::rowsForAdmin($e) : collect([EngineerIntro::rowFor($r->user(), $e)])->filter()->values()),
            'e' => $e,
            'skills' => SkillChecks::lines($id),
            'projects' => DB::table('engineer_projects')->where('engineer_id', $id)->orderByDesc('period_from')->get(),
            'check' => Qa::sheetCheck($id),
            'apps' => DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->where('a.engineer_id', $id)->select('a.*', 'c.title', 'c.code as case_code')->orderByDesc('a.id')->get(),
            // ログインの欄：兼任の人も engineer_id で探す（role は問わない）。本人の行（role=eg）があればそれを優先
            'eu' => DB::table('users')->where('engineer_id', $id)->orderByRaw("case when role = 'eg' then 0 else 1 end")->first(),
            // 停止の確認の文の材料：稼働中の契約の有無と、選考中の応募の数
            'working' => DB::table('contracts')->where('engineer_id', $id)->where('status', 'active')->exists(),
            'inSelection' => DB::table('applications')->where('engineer_id', $id)->whereIn('status', Affiliation::IN_SELECTION)->count(),
            'hist' => DB::table('engineer_histories')->where('engineer_id', $id)->orderBy('sort')->get(),
            'certs' => DB::table('engineer_certs')->where('engineer_id', $id)->orderBy('sort')->get(),
            'files' => DB::table('engineer_files')->where('engineer_id', $id)->orderByDesc('id')->get(),
            // 連絡メールを送れる人か（管理者と、その人の会社の SES・担当者。本人には出さない）
            'staffNow' => EgStaff::of($e), // 担当者（入っている人が使えなければ、代わりの SES）
            'canMail' => $r->user()->role !== 'eg' && isset(\App\Services\DirectMail::engineerTargets($r->user(), [$id])['ok'][$id]),
        ]);
    }

    public function edit(Request $r, int $id)
    {
        $e = $this->loadForEdit($r, $id);
        $u = $r->user();
        // 「所属」のカード：管理者・SES・担当者には変更先と、変えられない理由。本人には今の会社の名前だけ
        return view('engineers.form', ['e' => $e, 'action' => "/engineers/$id", 'isNew' => false, 'sesFixed' => null,
            'sesName' => $e->ses_name,
            'affBlocker' => $u->role === 'eg' ? null : Affiliation::blocker($u, $e),
            'affTargets' => $u->role === 'eg' ? [] : Affiliation::targets($u, $e),
            // 「担当者を付け替える」のカード（本人・退会済には出さない）
            'staffCandidates' => $u->role === 'eg' || $e->status === 'left' ? collect() : EgStaff::candidates((int) $e->ses_id),
            'staffNow' => EgStaff::of($e),
            'staffLogs' => $u->role === 'eg' || $e->status === 'left' ? collect() : EgStaff::logs((int) $id)]);
    }

    // 所属の SES を変える（管理者と、自社のエンジニアを移す SES・担当者。本人は role ミドルウェアで入れない）。判定は Affiliation に集めている
    public function affiliation(Request $r, int $id)
    {
        $this->load($r, $id);
        $res = Affiliation::move($r->user(), $id, $r->input('ses_id'));
        abort_if(isset($res['forbidden']), 403);
        if (isset($res['bad'])) return back()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        return $this->go($res['to'], $res['ok']);
    }

    // 担当者を付け替える（管理者と、その EG の会社の SES・担当者。本人・他社の人は 403）。選べるのは、その会社の使える担当者だけ
    public function staff(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        abort_if($r->user()->role === 'eg', 403);
        if ($e->status === 'left') return $this->go("/engineers/$id", '退会済みのエンジニアは、担当者を付け替えられません。', 'bad');
        $to = $r->input('staff_user_id');
        $ok = is_scalar($to) && ctype_digit((string) $to) && EgStaff::candidates((int) $e->ses_id)->contains(fn ($x) => (int) $x->id === (int) $to);
        if (!$ok) return back()->with('flash', ['msg' => '選べない担当者です。', 'type' => 'bad']);
        $x = DB::table('users')->find((int) $to);
        if ((int) $e->staff_user_id === (int) $to) return $this->go("/engineers/$id/edit#staff", '担当者は、すでに '.id_title($x->staff_code, $x->name).' さんです。');
        EgStaff::assign($e, (int) $to, $r->user(), 'manual');
        return $this->go("/engineers/$id/edit#staff", '担当者を '.id_title($x->staff_code, $x->name).' さんにしました。');
    }

    public function update(Request $r, int $id)
    {
        $e = $this->loadForEdit($r, $id);
        $in = $r->except('_token', 'ses_id');
        // 姓・名の片方だけ送られたときは、もう片方は今の値のまま
        foreach (['name', 'kana'] as $base) {
            foreach (['sei' => 'mei', 'mei' => 'sei'] as $a => $b) {
                if (array_key_exists("{$base}_$a", $in) && !array_key_exists("{$base}_$b", $in)) $in["{$base}_$b"] = $e->{"{$base}_$b"};
            }
        }
        [$body, , $lenErr] = $this->cleanNames($in);
        // 必須の欄（姓・名・ふりがな・電話・郵便番号・住所）は、本人も上位も空にできない（K20。名の空は認めない）
        if ($bad = Requirements::checkNotEmpty('eg', false, $body)) return back()->withInput()->with('flash', ['msg' => $bad, 'type' => 'bad']);
        if ($lenErr) return back()->withInput()->with('flash', ['msg' => $lenErr, 'type' => 'bad']);
        if ($r->user()->role === 'eg') {
            unset($body['email']);
            if (!in_array($body['status'] ?? '', ['available', 'unavailable'])) unset($body['status']);
        } else {
            // 退会は詳細の「退会」でだけ行う。退会済の人の状態は、ここでは変えられない
            if ($e->status === 'left') unset($body['status']);
            elseif (($body['status'] ?? '') === 'left') return back()->withInput()->with('flash', ['msg' => '状態を「退会済み」にはできません。退会は、詳細の「退会」を使ってください。', 'type' => 'bad']);
            $email = strtolower((string) str_in($body['email'] ?? ''));
            // すでに使われているアドレスでも、同じ SES の担当者（管理者なら管理者）のアカウントで、このエンジニアにまだログインが無ければ通す（兼任。ここでは紐づけない）
            // 通すのは SES 担当者のアドレスだけ（管理者のアドレスは、実行者が誰でも、ここでは紐づけない）
            $share = W::egShareTarget($email, (int) $e->ses_id, $r->user());
            if ($email && $email !== ($e->email ?? '') && DB::table('users')->where('email', $email)->exists()
                && !($share && $share->role === 'ses' && !DB::table('users')->where('engineer_id', $id)->exists())) {
                return back()->with('flash', ['msg' => 'このメールアドレスはすでに使われています。', 'type' => 'bad']);
            }
        }
        // 郵便番号・住所は、この画面からは送られないが、手で送られても検査してそろえる
        $ad = W::addressCols($body, '現住所');
        if (isset($ad['bad'])) return back()->withInput()->with('flash', ['msg' => $ad['bad'], 'type' => 'bad']);
        W::updateEngineer($id, $ad['ok'] + $body, $r->user());
        return $this->go("/engineers/$id", '保存しました。');
    }

    // 本人が、登録の内容（管理者・SES が入れたものも含む）を確かめ、責任を持つ
    public function confirm(Request $r, int $id)
    {
        abort_unless($r->user()->role === 'eg' && (int) $r->user()->engineer_id === $id, 403);
        W::confirmEngineer($id, $r->user());
        return $this->go('/eg', '登録の内容を確認しました。内容が変わったら、ご自身で直してください。');
    }

    public function invite(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        // 送り直しの権限は1か所（管理者は全部、SES・担当者は自社のエンジニア）。ログインの無いエンジニアは、ここでアカウントを作る
        abort_unless(Registration::canManage($r->user(), (object) ['role' => 'eg', 'ses_id' => $e->ses_id, 'id' => 0]), 403);
        $res = Registration::resendEngineer($e, $r->user());
        return $this->go("/engineers/$id", $res['msg'], $res['type']);
    }

    // エンジニアを退会済にする（記録は残す）。ログインできなくなる。稼働中の契約があるときはできない
    public function destroy(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $back = $this->backTo($r, $e);
        if ($e->status === 'left') return $this->go($back, 'すでに退会済みです。');
        if (DB::table('contracts')->where('engineer_id', $id)->where('status', 'active')->exists()) return $this->go($back, '退会にできません。稼働中の契約があります。先に契約を終了してください。', 'bad');
        DB::table('engineers')->where('id', $id)->update(['status' => 'left']);
        DB::table('users')->where('engineer_id', $id)->where('role', 'eg')->update(['active' => 0, 'left_at' => now_str()]);
        // 兼任の人は、エンジニアの紐づけだけ外す（SES 担当者・管理者としては引き続き入れる）
        $mark = W::selfMark($r->user(), $id); // 外す前に決める（外すと自分のエンジニアではなくなるため）
        $dualIds = DB::table('users')->where('engineer_id', $id)->whereIn('role', ['ses', 'admin'])->pluck('id');
        if ($dualIds->isNotEmpty()) {
            DB::table('users')->whereIn('id', $dualIds)->update(['engineer_id' => null, 'updated_at' => now_str()]);
            foreach ($dualIds as $uid) N::audit($r->user()->id, 'dual-unlink', "#user {$uid} ← エンジニア #{$id}");
        }
        N::audit($r->user()->id, 'engineer-leave', $mark.$e->name);
        return $this->go($back, 'エンジニア「'.id_title($e->code, $e->name).'」を退会済みにしました。');
    }

    // エンジニアの停止・再開（管理者と所属の SES。権限は load() で確かめる。本人は role ミドルウェアで入れない）
    public function suspend(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $res = W::suspendEngineer($id, $r->user());
        return $this->go($this->backTo($r, $e), $res['msg'], $res['type']);
    }

    public function resume(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $res = W::resumeEngineer($id, $r->user());
        return $this->go($this->backTo($r, $e), $res['msg'], $res['type']);
    }

    // 操作のあとの戻り先。管理者が SES の詳細の表から押したときだけ SES の詳細へ。行き先は DB のエンジニアから作る
    private function backTo(Request $r, object $e): string
    {
        // 一覧から押したときは、その一覧へ（絞り込みを保つ）。行き先は役割から決め、送られた値から作らない
        if ($r->input('back') === 'list') {
            $query = $r->input('back_query');
            return list_back($r->user()->role === 'admin' ? '/admin/engineers' : '/ses/engineers', is_string($query) ? $query : null);
        }
        if ($r->user()->role === 'admin' && $r->input('back') === 'ses' && DB::table('ses_companies')->where('id', $e->ses_id)->where('kind', 'ses')->exists()) {
            return "/admin/ses/{$e->ses_id}";
        }
        return "/engineers/{$e->id}";
    }

    public function skills(Request $r, int $id)
    {
        $e = $this->loadForEdit($r, $id);
        // 案件に合わせてチェックする欄は、エンジニア 本人だけ。選べるのは、案内が届いた案件・応募した案件（下書きを除く）
        $pickable = $pick = null;
        if ($r->user()->role === 'eg') {
            $pickable = $this->pickableCases($id);
            $want = $r->query('case');
            if (is_string($want) && ctype_digit($want)) $pick = $pickable->firstWhere('id', (int) $want);
        }
        // 状態（チェック・年数・その他）は、入力の誤りで戻ったときは送った値、そうでなければ保存済みのもの
        $failed = old('_sf') !== null;
        $state = $failed
            ? SkillChecks::stateFromInput(['chk' => old('chk'), 'yr' => old('yr'), 'oth' => old('oth'), 'othyr' => old('othyr'), 'one' => old('one')])
            : SkillChecks::state($id);
        $gone = SkillChecks::gone($id);
        $keep = $failed ? array_map('intval', array_filter((array) old('keep'), 'is_scalar')) : array_map(fn ($g) => $g->id, $gone);
        return view('engineers.skills', ['e' => $e, 'form' => SkillForm::tree(), 'state' => $state, 'failed' => $failed, 'gone' => $gone, 'keep' => $keep, 'introNoYears' => SkillChecks::introNoYears($id),
            'pickable' => $pickable, 'pick' => $pick, 'caseInfo' => $pick ? SkillChecks::caseMarks($state, $pick) : null]);
    }

    // このエンジニアに案内が届いた案件・応募した案件（下書きを除く）。取る列は画面に使うものだけ
    private function pickableCases(int $eid)
    {
        $ids = DB::table('case_offers')->where('engineer_id', $eid)->pluck('case_id')
            ->merge(DB::table('applications')->where('engineer_id', $eid)->pluck('case_id'))->unique()->all();
        return DB::table('cases')->whereIn('id', $ids)->where('status', '<>', 'draft')
            ->orderByRaw("case when status = 'open' then 0 else 1 end")->orderByDesc('id')
            ->get(['id', 'title', 'status', 'required_skills', 'preferred_skills', 'required_exp', 'preferred_exp']);
    }

    public function saveSkills(Request $r, int $id)
    {
        $this->loadForEdit($r, $id);
        // 画面の入力が多すぎて PHP の max_input_vars で後ろが切れると、最後の隠し欄が届かない。切れた入力で保存しない
        if ($r->has('_sf') && !$r->has('_sf_end')) {
            return back()->withInput()->with('flash', ['msg' => '入力が多すぎて送れませんでした。「その他」を減らして、もう一度保存してください。', 'type' => 'bad']);
        }
        $res = W::saveSkills($id, $r->all());
        if (isset($res['bad'])) return back()->withInput()->with('flash', ['msg' => $res['bad'], 'type' => 'bad']);
        W::editedBy($id, $r->user());
        // 記録にはチェックした項目の数と、先頭の名前だけを書く
        $actor = $r->user();
        N::audit($actor->id, 'skill-save', W::selfMark($actor, $id).'エンジニア #'.$id.'：チェック '.$res['count'].' 件（'.implode('、', array_slice($res['names'], 0, 20)).($res['count'] > 20 ? '…' : '').'）');
        return $this->go("/engineers/$id", 'スキルを保存しました。'.($res['skipped'] ? '名前が空のその他は保存しませんでした。' : ''));
    }

    public function projectForm(Request $r, int $id, ?int $pid = null)
    {
        $e = $this->loadForEdit($r, $id);
        $p = $pid ? DB::table('engineer_projects')->where('id', $pid)->where('engineer_id', $id)->first() : (object) [];
        abort_unless($p, 404);
        // ホームの「経歴の更新」から：成約した案件の名前と期間を入れておく
        $k = $this->contractOf($r, $id);
        if ($k && !$pid) $p = (object) ['title' => $k->title, 'period_from' => substr($k->start_date, 0, 7), 'period_to' => $k->status === 'ended' && $k->end_date ? substr($k->end_date, 0, 7) : null];
        // 技術の欄の候補：確かめ済みの、技術の分類の言葉だけ
        $techTerms = DB::table('skill_terms')->where('reviewed', true)->whereIn('category', ProjectSkills::TECH_CATS)->orderBy('name')->pluck('name')->all();
        return view('engineers.project', ['e' => $e, 'p' => $p, 'contract' => $k, 'techTerms' => $techTerms, 'action' => $pid ? "/engineers/$id/projects/$pid" : "/engineers/$id/projects"]);
    }

    private function contractOf(Request $r, int $id)
    {
        $kid = int_or_null($r->input('contract'));
        return $kid ? DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->where('k.id', $kid)->where('k.engineer_id', $id)->select('k.*', 'c.title')->first() : null;
    }

    public function saveProject(Request $r, int $id, ?int $pid = null)
    {
        $this->loadForEdit($r, $id);
        if (!str_in($r->input('title'))) return back()->withInput()->with('flash', ['msg' => '案件名を入れてください。', 'type' => 'bad']);
        // 期間は 2019-04 の形だけ（空は通す。空の始まりは月数に数えないだけ）
        foreach (['period_from', 'period_to'] as $f) {
            $ym = str_in($r->input($f));
            if ($ym !== null && !ym_valid($ym)) return back()->withInput()->with('flash', ['msg' => '期間は 2019-04 の形で入れてください。', 'type' => 'bad']);
        }
        W::saveProject($id, $r->all(), $pid);
        W::editedBy($id, $r->user());
        // 本人が成約した案件を書いたら、経歴の更新は済み
        if (($k = $this->contractOf($r, $id)) && $r->user()->role === 'eg') DB::table('contracts')->where('id', $k->id)->update(['history_updated_at' => now_str()]);
        return $this->go("/engineers/$id", $pid ? '保存しました。' : '経験票に追加しました。');
    }

    public function deleteProject(Request $r, int $id, int $pid)
    {
        $this->loadForEdit($r, $id);
        // 経歴を消す前に、その経歴の技術の索引を消す（外部キーの連鎖に頼らない）
        if (DB::table('engineer_projects')->where('id', $pid)->where('engineer_id', $id)->exists()) {
            DB::transaction(function () use ($pid, $id) {
                DB::table('engineer_project_skills')->where('project_id', $pid)->delete();
                DB::table('engineer_projects')->where('id', $pid)->where('engineer_id', $id)->delete();
            });
        }
        W::editedBy($id, $r->user());
        return $this->go("/engineers/$id", '削除しました。');
    }

    // スキルシート（印刷・PDF 用。?case= で案件に合わせて並べ替え、?anon=1 で名前を伏せる）
    public function sheet(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $c = $r->query('case') ? DB::table('cases')->find((int) $r->query('case')) : null;
        // 見る権限の無い案件は、選ばなかったものとして扱う（404 にはしない）
        if ($c && !Perms::caseView($r->user(), $c)) $c = null;
        $display = SkillChecks::forDisplay($id); // 詳細・Excel と同じ表から、節ごとに出す
        $projects = DB::table('engineer_projects')->where('engineer_id', $id)->orderByDesc('period_from')->get()->all();
        // どちらか項目（「MySQL または PostgreSQL」）は、中の名前に開く（v0.38.2）
        $want = $c ? array_map('norm_skill', array_merge([], ...array_map([\App\Support\CaseKeywords::class, 'alternatives'], array_merge(skill_items($c->required_skills), skill_items($c->preferred_skills))))) : [];
        $isHit = function ($t) use ($want) {
            $n = norm_skill($t);
            foreach ($want as $w) if ($w === $n || (mb_strlen($w) >= 3 && mb_strlen($n) >= 3 && loose_match($n, $w))) return true;
            return false;
        };
        if ($c) {
            // 案件に関係する技術を多く使った案件を上に（同じなら新しい順）
            usort($projects, function ($a, $b) use ($isHit) {
                $ha = count(array_filter(project_techs($a), $isHit)); $hb = count(array_filter(project_techs($b), $isHit));
                return $hb <=> $ha ?: strcmp((string) $b->period_from, (string) $a->period_from);
            });
        }
        $idx = Matcher::skillIndex($id);
        $reqRows = $c ? array_map(fn ($r) => [$r, ($s = Matcher::hasSkill($idx, $r)) ? '○ '.($s['years'] ?: '経験あり') : '—'], skill_items($c->required_skills)) : [];
        // 必須の業務（業務経験・業務領域）：本人がチェックしていれば ○
        if ($c) {
            $mine = SkillChecks::expMany([$id])[$id] ?? [];
            foreach (\App\Support\CaseExp::split($c->required_exp ?? null) as $name) $reqRows[] = [$name, isset($mine[$name]) ? '○ 経験あり' : '—'];
            // v0.51.0 ①の表の下に、②③（文の条件）を並べる。言葉では確かめられないので、判定は付けない（M026）
            $g = \App\Support\CaseReqs::groups($c);
            foreach ($g['r1x'] as $t) $reqRows[] = ['① '.$t, '判定なし（応募の答えで確認）']; // スキル登録に項目が無い①（v0.51.0 レビュー L3）
            foreach ($g['r2'] as $t) $reqRows[] = ['② '.$t, '判定なし（応募の答えで確認）'];
            foreach ($g['r3'] as $t) $reqRows[] = ['③ '.$t, '判定なし（応募の答えで確認）'];
        }
        // 節ごとの行（左に短い名前、右に「PHP（5年以上）：Laravel」の形の文）。当たる名前の印は、項目の言葉で決める
        $sections = array_values(array_filter($display['sections'], fn ($s) => $s['entries']));
        return view('engineers.sheet', ['e' => $e, 'c' => $c, 'anon' => $r->query('anon') === '1', 'sections' => $sections,
            'projects' => $projects, 'isHit' => $isHit, 'reqRows' => $reqRows]);
    }

    public function messages(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $msgs = DB::table('messages as m')->leftJoin('users as u', 'u.id', '=', 'm.from_user')->where('m.engineer_id', $id)->select('m.*', 'u.name', 'u.role')->orderBy('m.id')->get();
        DB::table('messages')->where('engineer_id', $id)->update([$r->user()->role === 'eg' ? 'read_by_eg' : 'read_by_admin' => true]);
        return view('engineers.messages', compact('e', 'msgs'));
    }

    public function postMessage(Request $r, int $id)
    {
        $e = $this->load($r, $id);
        $body = ($r->boolean('review') ? "【スキルシートのレビュー依頼】\n" : '').trim((string) $r->input('body'));
        if (trim($body) === '') return redirect("/engineers/$id/messages");
        $isEg = $r->user()->role === 'eg';
        DB::table('messages')->insert(['engineer_id' => $id, 'from_user' => $r->user()->id, 'body' => $body, 'created_at' => now_str(), 'read_by_eg' => $isEg, 'read_by_admin' => !$isEg]);
        if ($isEg) N::toAdmins("{$e->name} さんからメッセージ", mb_substr($body, 0, 200), "/engineers/$id/messages", true, 'message');
        else N::toEg($id, '管理者からメッセージが届きました', mb_substr($body, 0, 400), "/engineers/$id/messages", true, 'message');
        return redirect("/engineers/$id/messages");
    }

    // ---------- 詳しいプロフィール（履歴書・業務経歴書の項目、学歴・職歴、資格） ----------
    public function profileForm(Request $r, int $id)
    {
        $e = $this->loadForEdit($r, $id);
        return view('engineers.profile',['e' => $e,
            'hist' => DB::table('engineer_histories')->where('engineer_id', $id)->orderBy('sort')->get(),
            'certs' => DB::table('engineer_certs')->where('engineer_id', $id)->orderBy('sort')->get()]);
    }

    public function saveProfile(Request $r, int $id)
    {
        $this->loadForEdit($r, $id);
        $in = $r->only(W::ENG_PROFILE_FIELDS);
        // 必須の欄（電話・郵便番号・住所）は、空にできない（K20）
        if ($bad = Requirements::checkNotEmpty('eg', false, $in)) return back()->withInput()->with('flash', ['msg' => $bad, 'type' => 'bad']);
        // 郵便番号・住所は検査してそろえる（だめなら何も保存しない）
        $ad = W::addressCols($in, '現住所');
        if (isset($ad['bad'])) return back()->withInput()->with('flash', ['msg' => $ad['bad'], 'type' => 'bad']);
        W::updateEngineer($id, $ad['ok'] + $in, $r->user());
        W::saveHistories($id, $r->all());
        W::editedBy($id, $r->user());
        return $this->go("/engineers/$id", '詳しいプロフィールを保存しました。');
    }

    // ---------- データ領域（書類） ----------
    public function generateDoc(Request $r, int $id)
    {
        $this->loadForEdit($r, $id);
        $kind = $r->input('kind') === 'resume' ? 'resume' : 'careersheet';
        $fid = EngineerDocs::generate($id, $kind, $r->user(), $kind === 'careersheet' && $r->boolean('anon'));
        return $this->go("/engineers/$id#docs", EngineerDocs::KINDS[$kind].'を書き出して保存しました。下の一覧からダウンロードできます。');
    }

    public function uploadDoc(Request $r, int $id)
    {
        $this->loadForEdit($r, $id);
        $r->validate(['file' => EngineerDocs::UPLOAD_RULE, 'title' => EngineerDocs::UPLOAD_TITLE_RULE], [], ['file' => 'ファイル', 'title' => '題名']);
        EngineerDocs::store($id, $r->file('file'), (string) $r->input('kind'), (string) str_in($r->input('title')), $r->user());
        return $this->go("/engineers/$id#docs", 'アップロードしました。');
    }

    private function doc(Request $r, int $id, int $fid)
    {
        $this->load($r, $id);
        $f = DB::table('engineer_files')->where('id', $fid)->where('engineer_id', $id)->first();
        abort_unless($f, 404);
        return $f;
    }

    public function downloadDoc(Request $r, int $id, int $fid)
    {
        $f = $this->doc($r, $id, $fid);
        abort_unless(Storage::disk(EngineerDocs::DISK)->exists($f->path), 404);
        N::audit($r->user()->id, 'doc-download', $f->filename);
        return Storage::disk(EngineerDocs::DISK)->download($f->path, $f->filename);
    }

    public function deleteDoc(Request $r, int $id, int $fid)
    {
        $f = $this->doc($r, $id, $fid);
        Storage::disk(EngineerDocs::DISK)->delete($f->path);
        DB::table('engineer_files')->where('id', $fid)->delete();
        N::audit($r->user()->id, 'doc-delete', $f->filename);
        return $this->go("/engineers/$id#docs", '削除しました。');
    }
}
