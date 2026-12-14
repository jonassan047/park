<?php

namespace Tests\Feature;

use App\Services\CaseSearch as CS;
use App\Services\Matcher;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use App\Support\SkillForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.7.0 エンジニア検索（PLAN.md 6章 T1〜T23）。メール本文・名前・会社は、テストの中で作る架空のものだけ
class V070SearchTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const SES2 = 'ses2@park.example';
    private const SES3 = 'ses3@park.example';

    protected function setUp(): void
    {
        parent::setUp();
        // 見本のエンジニアは、対象から外す（テストで作る人だけで確かめる）
        DB::table('engineers')->update(['status' => 'unavailable']);
    }

    private function user(string $email): object
    {
        return DB::table('users')->where('email', $email)->first();
    }

    private function sesId(string $email): int
    {
        return (int) $this->user($email)->ses_id;
    }

    // 案件（受注 SES の人のメールで登録）。既定は SES1 の案件で、必須 Java・SQL、尚可 AWS
    private function mkCase(string $email = self::SES1, array $over = []): int
    {
        return W::saveCase($over + ['title' => '検索テスト用の案件', 'price' => 60, 'required_skills' => 'Java、SQL', 'preferred_skills' => 'AWS',
            'description' => '架空の作業内容', 'status' => 'open', 'raw_text' => "架空のメール本文です\n■必須\n・Java\n・SQL"], $this->user($email));
    }

    // 本登録が済んだ形のエンジニア。$skills は [[名前, 分類, 年数]…]
    private function mkEng(string $sesEmail, string $name, string $initials, array $skills, array $over = []): int
    {
        $id = W::createEngineer($this->sesId($sesEmail), ['name' => $name, 'kana' => 'てすと たろう', 'phone' => '090-0000-0001', 'postal_code' => '100-0001', 'address' => '東京都（テスト）'], $this->user(self::ADMIN), false);
        // メールアドレスが無いと案内メールの行が作られないので、架空のものを入れる
        DB::table('engineers')->where('id', $id)->update($over + ['consent_at' => now_str(), 'self_confirmed_at' => now_str(), 'registered_at' => now_str(), 'initials' => $initials,
            'status' => 'available', 'email' => "eg{$id}@example.test"]);
        if ($skills) SkillChecks::saveFromNames($id, $skills, 'seed');
        return $id;
    }

    private function sk(string ...$names): array
    {
        return array_map(fn ($n) => [$n, $n === 'SQL' || $n === 'Oracle' ? 'db' : ($n === 'Docker' || $n === 'AWS' ? 'infra' : 'lang'), 12], $names);
    }

    private function search(string $as, int $cid, array $post = []): int
    {
        $this->as($as)->post("/cases/$cid/search", $post)->assertRedirect();
        return (int) DB::table('case_searches')->where('case_id', $cid)->orderByDesc('id')->value('id');
    }

    private function c(int $cid): object
    {
        return DB::table('cases')->find($cid);
    }

    // 新しいフォーム（kw=1＋on[…]）の入力：今の条件の鍵から、$except（['req' => [鍵…]]）を除いたものだけオン
    private function onExcept(int $cid, array $except = []): array
    {
        $cond = CS::conditions($this->c($cid), DB::table('case_searches')->where('case_id', $cid)->first());
        $on = [];
        foreach (['req', 'pref', 'confirm'] as $side) {
            $on[$side] = array_values(array_diff(array_map(fn ($it) => CS::key($it), $cond[$side]), $except[$side] ?? []));
        }
        return ['kw' => 1, 'on' => $on];
    }

    private function names(array $rows): array
    {
        return array_map(fn ($r) => $r['e']->id, $rows);
    }

    // v0.16.0：チェックして作成画面へ → 雛形のまま（または $body）プロパーに送る。送ったときの本文の元（雛形）を返す
    private function composeSend(string $as, int $sid, array $pick, ?string $body = null): string
    {
        $this->as($as)->post("/searches/$sid/compose", ['pick' => $pick])->assertRedirect(url("/searches/$sid/compose"));
        $s = DB::table('case_searches')->find($sid);
        $tpl = $body ?? CS::properTemplate($this->user($as), $this->c((int) $s->case_id), $s);
        $this->as($as)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '【案件のご案内】検索テスト', 'body' => $tpl])->assertRedirect();
        return $tpl;
    }

    private function setMessage(string $as, int $sid, int $eid, string $msg, bool $omit = false): void
    {
        $this->as($as)->post("/searches/$sid/members/$eid", ['message' => $msg] + ($omit ? ['omit_note' => 1] : []))->assertRedirect();
    }

    public function test_t1_pass_rule_boundaries(): void
    {
        // v0.38.1：必須に2つ以上（必須が1項目なら1つ）当たれば合格
        $this->assertSame(2, CS::MIN_REQ_HITS);
        foreach ([[0, 0, true], [1, 0, false], [1, 1, true], [2, 1, false], [2, 2, true], [3, 1, false], [3, 2, true], [4, 1, false], [4, 2, true],
            [8, 1, false], [8, 2, true], [8, 5, true]] as [$n, $h, $ok]) {
            $this->assertSame($ok, CS::passes($h, $n), "n=$n h=$h");
        }
    }

    public function test_t2_pool_and_own(): void
    {
        $cid = $this->mkCase();
        $own = $this->mkEng(self::SES1, '自社 一郎', 'J.I', $this->sk('Java'));
        $working = $this->mkEng(self::SES1, '稼働 二郎', 'K.J', $this->sk('Java'), ['status' => 'working']);
        $gone = $this->mkEng(self::SES1, '休止 三郎', 'K.S', $this->sk('Java'), ['status' => 'unavailable']);
        $other = $this->mkEng(self::SES2, '他社 四郎', 'T.S', $this->sk('Java'));
        $direct = $this->mkEng(self::SES3, '別会社 五郎', 'C.G', $this->sk('Java'));
        $pendingSes = DB::table('ses_companies')->where('status', 'pending')->value('id');
        $stopped = $this->mkEng(self::SES1, '停止 六郎', 'T.R', $this->sk('Java'));
        DB::table('engineers')->where('id', $stopped)->update(['ses_id' => $pendingSes]);

        $as = fn ($email) => collect(CS::pool($this->user($email), $this->c($cid)))->mapWithKeys(fn ($m) => [$m['engineer']->id => $m['own']])->all();
        $ses = $as(self::SES1);
        $this->assertSame([true, true, false, false], [$ses[$own], $ses[$working], $ses[$other], $ses[$direct]]);
        $this->assertArrayNotHasKey($gone, $ses);
        $this->assertArrayNotHasKey($stopped, $ses);
        // 管理者は、どの会社の人も「自社の人」ではない（直属は無くなった）
        $adm = $as(self::ADMIN);
        foreach ([$own, $other, $direct] as $e) $this->assertFalse($adm[$e]);
    }

    public function test_t3_order_and_months(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java', 'preferred_skills' => '']);
        $a1 = $this->mkEng(self::SES1, '一番 年数', 'I.N', [['Java', 'lang', 12]]);
        $a2 = $this->mkEng(self::SES1, '二番 年数', 'N.N', [['Java', 'lang', 4]]);
        $b1 = $this->mkEng(self::SES2, '他社 年数', 'T.N', [['Java', 'lang', 12]]);
        $c = $this->c($cid);
        $u = $this->user(self::SES1);
        $sid = CS::run($u, $c, CS::conditions($c, null));
        $rows = CS::rows($u, DB::table('case_searches')->find($sid))['rows'];
        $this->assertSame([$a1, $a2, $b1], $this->names($rows));
        $this->assertGreaterThan($rows[1]['j']['monthsSum'], $rows[0]['j']['monthsSum']);
        $this->assertGreaterThan(0, $rows[1]['j']['monthsSum']);
    }

    // v0.38.1：並びは当たった必須の数が先で、月数の合計はその次（A4）
    public function test_t3b_order_by_hits_first(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java、SQL、AWS', 'preferred_skills' => '']);
        $a = $this->mkEng(self::SES1, '三つ 短い', 'M.M', [['Java', 'lang', 1], ['SQL', 'db', 1], ['AWS', 'infra', 1]]);
        $b = $this->mkEng(self::SES1, '二つ 長い', 'F.N', [['Java', 'lang', 12], ['SQL', 'db', 12]]);
        $c1 = $this->mkEng(self::SES1, '一つ だけ', 'H.D', [['Java', 'lang', 12]]);
        $d = $this->mkEng(self::SES2, '他社 三つ', 'T.M', [['Java', 'lang', 1], ['SQL', 'db', 1], ['AWS', 'infra', 1]]);
        $c = $this->c($cid);
        $u = $this->user(self::SES1);
        $sid = CS::run($u, $c, CS::conditions($c, null));
        $rows = CS::rows($u, DB::table('case_searches')->find($sid))['rows'];
        $this->assertSame([$a, $b, $d], $this->names($rows)); // 一つ だけ（h=1）は並ばない
        $this->assertSame([3, 2], [$rows[0]['j']['h'], $rows[1]['j']['h']]);
        $this->assertGreaterThan($rows[0]['j']['monthsSum'], $rows[1]['j']['monthsSum']); // 月数は B が多いのに、A が上
        $this->assertNotContains($c1, $this->names($rows));
    }

    // v0.38.1：必須の多い案件（8項目）でも0件にならない（A3。CA-000008 の形）
    public function test_t3c_many_required_not_empty(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java、SQL、Oracle、Docker、AWS、PHP、Python、JavaScript', 'preferred_skills' => '']);
        $this->mkEng(self::SES1, '五つ 当たり', 'G.A', $this->sk('Java', 'SQL', 'Oracle', 'Docker', 'AWS'));
        $this->mkEng(self::SES1, '二つ 当たり', 'N.A', $this->sk('Java', 'SQL'));
        $this->mkEng(self::SES1, '一つ 当たり', 'I.A', $this->sk('Java'));
        $sid = $this->search(self::SES1, $cid);
        $html = $this->as(self::SES1)->get("/searches/$sid")->assertOk()
            ->assertSee('五つ 当たり')->assertSee('二つ 当たり')->assertDontSee('一つ 当たり')->assertSee('必須 5/8')->assertSee('必須 2/8')->assertSee('条件に届かなかった人：1名')->getContent();
        $this->assertLessThan(strpos($html, '二つ 当たり'), strpos($html, '五つ 当たり'));
    }

    public function test_t4_project_only_skill_and_exp_hit(): void
    {
        $e = $this->mkEng(self::SES1, '経歴 太郎', 'K.T', []);
        $this->makeProject($e, ['tech' => 'Rust']);
        $j = CS::judge(['req' => [['name' => 'Rust', 'kind' => 'skill']], 'pref' => []], Matcher::skillIndex($e), []);
        $this->assertTrue($j['req'][0]['hit']);
        $this->assertStringContainsString('業務経歴から', $j['req'][0]['label']); // v0.40.0 「経歴 N 年以上・業務経歴から」（年数が無ければ「業務経歴から」）
        $this->assertSame([1, 1], [$j['h'], $j['n']]);

        $name = array_key_first(SkillForm::caseItems());
        $sec = SkillForm::caseItems()[$name]['section'];
        DB::table('engineer_skill_checks')->insert(['engineer_id' => $e, 'section' => $sec, 'parent' => '', 'item' => $name, 'other_text' => '', 'years_min' => null,
            'source' => 'seed', 'created_at' => now_str(), 'updated_at' => now_str()]);
        $j = CS::judge(['req' => [['name' => $name, 'kind' => 'exp']], 'pref' => []], [], SkillChecks::expMany([$e])[$e]);
        $this->assertTrue($j['req'][0]['hit']);
    }

    public function test_t5_buttons_point_to_search_and_old_mail_remains(): void
    {
        $cid = $this->mkCase();
        $html = $this->as(self::SES1)->get("/cases/$cid")->assertOk()->getContent();
        $this->assertStringContainsString("/cases/$cid/search", $html);
        $this->assertStringNotContainsString("/cases/$cid/mail\"", $html);
        $this->as(self::SES1)->get("/cases/$cid/mail")->assertOk();
        // 管理者は案内できない（v0.11.0）。ボタンも出ず、入口は 403
        $html = $this->as(self::ADMIN)->get("/cases/$cid")->assertOk()->getContent();
        $this->assertStringNotContainsString("/cases/$cid/search", $html);
        $this->as(self::ADMIN)->get("/cases/$cid/mail")->assertForbidden();
        $this->as(self::ADMIN)->get("/cases/$cid/search")->assertForbidden();
    }

    // v0.15.0：検索画面は案件の画面の「メール本文」「エンジニアを検索」に移った。古い /search は案件の画面へ移す
    public function test_t6_search_screen_shows_mail_or_description(): void
    {
        $cid = $this->mkCase(self::SES1, ['raw_text' => "架空の全文その1\n架空の全文その2"]);
        $this->as(self::SES1)->get("/cases/$cid/search")->assertRedirect("/cases/$cid#keywords");
        $this->as(self::SES1)->get("/cases/$cid")->assertOk()->assertSee('架空の全文その1')->assertSee('架空の全文その2')
            ->assertSee('Java')->assertSee('AWS')->assertSee('エンジニアを検索');
        $cid2 = $this->mkCase(self::SES1, ['raw_text' => '']);
        $this->as(self::SES1)->get("/cases/$cid2")->assertOk()->assertSee('元のメールはありません')->assertSee('架空の作業内容');
    }

    public function test_t7_added_items_are_normalized_and_case_is_unchanged(): void
    {
        $cid = $this->mkCase();
        $before = (array) DB::table('cases')->where('id', $cid)->first(['required_skills', 'preferred_skills', 'required_exp', 'preferred_exp']);
        $terms = DB::table('skill_terms')->count();
        $exp = array_key_first(SkillForm::caseItems());
        $sid = $this->search(self::SES1, $cid, ['add_req' => "Ruby、Postgres\n$exp\nJava", 'add_pref' => 'Docker']);
        $cond = json_decode(DB::table('case_searches')->where('id', $sid)->value('conditions'), true);
        $byName = collect($cond['req'])->keyBy('name');
        $this->assertSame('skill', $byName['Ruby']['kind']);
        $this->assertSame('added', $byName['PostgreSQL']['src']);
        $this->assertSame('exp', $byName[$exp]['kind']);
        $this->assertSame(1, collect($cond['req'])->where('name', 'Java')->count()); // 重ねない
        $this->assertContains('Docker', array_column($cond['pref'], 'name'));
        $this->assertSame($before, (array) DB::table('cases')->where('id', $cid)->first(['required_skills', 'preferred_skills', 'required_exp', 'preferred_exp']));
        $this->assertSame($terms, DB::table('skill_terms')->count());
    }

    // v0.38.3（M019）：スキル登録に項目が無い架空の語は、必須に入らず「エンジニアに確認」（印つき）に入る
    public function test_t7b_unregistered_added_word_goes_to_confirm(): void
    {
        $cid = $this->mkCase();
        $sid = $this->search(self::SES1, $cid, ['add_req' => 'ZZ架空の技術']);
        $cond = json_decode(DB::table('case_searches')->where('id', $sid)->value('conditions'), true);
        $this->assertNotContains('ZZ架空の技術', array_column($cond['req'], 'name'));
        $this->assertContains('［必須①］ZZ架空の技術', array_column($cond['confirm'], 'name'));
    }

    public function test_t8_off_item_is_not_judged(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '一部 太郎', 'I.T', $this->sk('Java'));
        $sid = $this->search(self::SES1, $cid, $this->onExcept($cid, ['req' => [CS::key(['kind' => 'skill', 'name' => 'SQL'])]]));
        $rows = CS::rows($this->user(self::SES1), DB::table('case_searches')->find($sid))['rows'];
        $this->assertSame([1, 1], [$rows[0]['j']['h'], $rows[0]['j']['n']]);
        $this->assertSame($e, $rows[0]['e']->id);
    }

    public function test_t9_previous_conditions_come_back(): void
    {
        $cid = $this->mkCase();
        $off = ['pref' => [CS::key(['kind' => 'skill', 'name' => 'AWS'])]];
        $this->search(self::SES1, $cid, ['add_req' => 'Ruby'] + $this->onExcept($cid, $off));
        $this->search(self::SES1, $cid, ['add_req' => 'Ruby'] + $this->onExcept($cid, $off));
        $this->assertSame(1, DB::table('case_searches')->where('case_id', $cid)->count());
        $s = DB::table('case_searches')->where('case_id', $cid)->first();
        $cond = CS::conditions($this->c($cid), $s);
        $this->assertContains('Ruby', array_column($cond['req'], 'name'));
        $this->assertFalse($cond['pref'][0]['on']);
        $this->as(self::SES1)->get("/cases/$cid")->assertOk()->assertSee('Ruby');
    }

    public function test_t10_list_shows_passers_only_and_empty_message(): void
    {
        $cid = $this->mkCase();
        $p1 = $this->mkEng(self::SES1, '合格 一郎', 'G.I', $this->sk('Java', 'SQL'));
        $p2 = $this->mkEng(self::SES1, '合格 二郎', 'G.J', $this->sk('Java', 'SQL', 'AWS'));
        $f = $this->mkEng(self::SES1, '不合 三郎', 'F.S', $this->sk('Java'));
        $sid = $this->search(self::SES1, $cid);
        $r = $this->as(self::SES1)->get("/searches/$sid")->assertOk();
        $r->assertSee('合格 一郎')->assertSee('合格 二郎')->assertDontSee('不合 三郎')->assertSee('必須 2/2')->assertSee('尚可 1/1')
            ->assertDontSee('全員へのメッセージ')->assertSee('エンジニア・担当者へメールを作成')->assertSee('条件に届かなかった人：1名');
        $r->assertSee('name="pick[]" value="'.$p1.'" checked', false)->assertSee('name="pick[]" value="'.$p2.'" checked', false);
        $this->assertSame(2, DB::table('case_search_members')->where('search_id', $sid)->count());
        $this->assertNotNull($f);

        $cid2 = $this->mkCase(self::SES1, ['required_skills' => 'Kubernetes', 'preferred_skills' => '']); // スキル登録に項目が有って、誰も持っていない技術（項目が無い技術は v0.38.3 で「エンジニアに確認」に移る）
        $sid2 = $this->search(self::SES1, $cid2);
        $this->as(self::SES1)->get("/searches/$sid2")->assertOk()->assertSee('条件に合う自社のエンジニアがいません');
    }

    public function test_t11_other_company_is_initials_and_closed_case_goes_back(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java', 'preferred_skills' => '']);
        $this->mkEng(self::SES1, '自社 太郎', 'J.T', $this->sk('Java'));
        $this->mkEng(self::SES2, '他社 花子', 'X.Q', $this->sk('Java'));
        $sid = $this->search(self::SES1, $cid);
        $this->as(self::SES1)->get("/searches/$sid")->assertOk()->assertSee('自社 太郎')->assertSee('X.Q（あおぞらテック[', false)->assertDontSee('他社 花子')->assertSee('パートナー（他社のエンジニア）');
        $this->as(self::ADMIN)->get("/searches/$sid")->assertForbidden(); // 管理者は検索を開けない（v0.11.0）
        DB::table('cases')->where('id', $cid)->update(['status' => 'closed']);
        $this->as(self::SES1)->get("/searches/$sid")->assertRedirect(url("/cases/$cid"))->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '進行中の案件だけ'));
        $this->as(self::SES1)->get("/cases/$cid/search")->assertRedirect(url("/cases/$cid"));
    }

    public function test_t12_find_and_add_by_hand(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java', 'preferred_skills' => '']);
        $this->mkEng(self::SES1, '合格 太郎', 'G.T', $this->sk('Java'));
        $weak = $this->mkEng(self::SES1, 'ゼット 落選', 'Z.R', []);
        $this->mkEng(self::SES2, '他社 花子', 'X.Q', $this->sk('Java'));
        $sid = $this->search(self::SES1, $cid);
        $u = $this->user(self::SES1);
        // 他社のエンジニアは、名前でもイニシャルでも探せない（他社は担当者を探す。v0.16.0）
        $this->assertSame([], CS::findTargets($u, $this->c($cid), '他社 花子'));
        $this->assertSame([], CS::findTargets($u, $this->c($cid), 'X.Q'));
        $found = CS::findTargets($u, $this->c($cid), 'あおぞらテック');
        $this->assertSame(['staff'], array_values(array_unique(array_column($found, 'type'))));
        $this->as(self::SES1)->get("/searches/$sid?q=".urlencode('ゼット'))->assertOk()->assertSee('ゼット 落選（みどり情報システム）')->assertSee('一覧に足す');
        $this->as(self::SES1)->post("/searches/$sid/add", ['engineer_id' => $weak])->assertRedirect();
        $this->assertSame(1, (int) DB::table('case_search_members')->where('search_id', $sid)->where('engineer_id', $weak)->value('by_hand'));
        $this->as(self::SES1)->get("/searches/$sid")->assertOk()->assertSee('ゼット 落選')->assertSee('手で足した');
    }

    public function test_t13_sent_is_locked_and_checks_survive_detail_trip(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java', 'preferred_skills' => '']);
        $p1 = $this->mkEng(self::SES1, '一人 目', 'H.H', $this->sk('Java'));
        $p2 = $this->mkEng(self::SES1, '二人 目', 'F.F', $this->sk('Java'));
        $p3 = $this->mkEng(self::SES1, '三人 目', 'S.S', $this->sk('Java'));
        DB::table('case_mails')->insert(['case_id' => $cid, 'engineer_id' => $p3, 'route' => 'own', 'mode' => 'same', 'subject' => 'x', 'body' => 'x', 'sent_at' => now_str()]);
        $sid = $this->search(self::SES1, $cid);
        $r = $this->as(self::SES1)->get("/searches/$sid")->assertOk()->assertSee('送信済み');
        $r->assertDontSee('name="pick[]" value="'.$p3.'"', false);
        $this->assertSame(0, (int) DB::table('case_search_members')->where('search_id', $sid)->where('engineer_id', $p3)->value('checked'));

        $this->as(self::SES1)->post("/searches/$sid", ['pick' => [$p2], 'go' => $p1])
            ->assertRedirect(url("/searches/$sid/members/$p1"));
        $this->as(self::SES1)->get("/searches/$sid/members/$p1")->assertOk();
        $this->as(self::SES1)->get("/searches/$sid")->assertOk()
            ->assertSee('name="pick[]" value="'.$p2.'" checked', false)->assertDontSee('name="pick[]" value="'.$p1.'" checked', false);
    }

    // 必須 Java・SQL・Oracle・Docker（3つ当たれば合格）。own：自社、other：他社。一方は Docker が×
    private function worldForMail(): array
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java、SQL、Oracle、Docker', 'preferred_skills' => 'AWS']);
        $full = $this->mkEng(self::SES1, '満点 太郎', 'M.T', $this->sk('Java', 'SQL', 'Oracle', 'Docker'));
        $gap = $this->mkEng(self::SES1, '一部 次郎', 'I.J', $this->sk('Java', 'SQL', 'Oracle'));
        $other = $this->mkEng(self::SES2, '他社 三郎', 'T.S', $this->sk('Java', 'SQL', 'Oracle'), ['email' => 'other-eg@example.com']);
        $sid = $this->search(self::SES1, $cid);
        return [$cid, $sid, $full, $gap, $other];
    }

    public function test_t14_detail_shows_marks_and_consult_note(): void
    {
        [$cid, $sid, $full, $gap, $other] = $this->worldForMail();
        $me = $this->user(self::SES1)->name;
        $r = $this->as(self::SES1)->get("/searches/$sid/members/$gap")->assertOk();
        $r->assertSee('Docker')->assertSee('×', false)->assertSee('○', false)->assertSee('経歴 ')->assertSee('Dockerに関しては一部 次郎様とご検討ください');
        $this->as(self::SES1)->get("/searches/$sid/members/$other")->assertOk()->assertSee('Dockerに関してはT.S様とご検討ください');
        $this->as(self::SES1)->get("/searches/$sid/members/$full")->assertOk()->assertDontSee('確認のメモ');
    }

    public function test_t15_other_company_detail_hides_private_data(): void
    {
        [$cid, $sid, $full, $gap, $other] = $this->worldForMail();
        // 他社の人には直接メールを送らないので、メールの見本は出さず、担当者に依頼すると書く（v0.16.0）
        $this->as(self::SES1)->get("/searches/$sid/members/$other")->assertOk()->assertSee('この方には直接メールを送りません')->assertSee('T.S（あおぞらテック[', false)
            ->assertDontSee('【案件のご案内】')->assertDontSee('他社 三郎')->assertDontSee('other-eg@example.com');
        $this->as(self::SES1)->get("/searches/$sid/members/$gap")->assertOk()->assertSee("/engineers/$gap");
    }

    public function test_t16_t17_send_builds_body_from_messages(): void
    {
        [$cid, $sid, $full, $gap, $other] = $this->worldForMail();
        $this->setMessage(self::SES1, $sid, $gap, '一部さんだけへの架空の連絡');
        $this->composeSend(self::SES1, $sid, [$full, $gap]);
        $bodies = DB::table('case_mails')->where('case_id', $cid)->pluck('body', 'engineer_id')->all();
        $this->assertCount(2, $bodies);
        $this->assertSame(2, DB::table('mail_outbox')->where('kind', 'case-mail')->count());
        foreach ($bodies as $b) {
            $this->assertStringContainsString('■尚可：AWS', $b);
            $this->assertStringNotContainsString('{', $b);
            $this->assertDoesNotMatchRegularExpression("/\n{3,}/", $b);
        }
        $this->assertStringContainsString('一部さんだけへの架空の連絡', $bodies[$gap]);
        $this->assertStringNotContainsString('ご検討ください', $bodies[$gap]); // 確認の一文はメールに入れない
        $this->assertStringNotContainsString('一部さんだけへの架空の連絡', $bodies[$full]);
        $this->assertStringNotContainsString('ご検討ください', $bodies[$full]);
        // 送ったあとのお知らせは、同じ人のまま次の画面で見る（as() はセッションを捨てるので使わない）
        $this->get("/cases/$cid")->assertOk()->assertSee('2名のエンジニアに案内メールを送りました');
    }

    public function test_t16b_empty_messages_leave_no_blank_lines(): void
    {
        [$cid, $sid, $full] = $this->worldForMail();
        $this->composeSend(self::SES1, $sid, [$full]);
        $b = DB::table('case_mails')->where('engineer_id', $full)->value('body');
        $this->assertDoesNotMatchRegularExpression("/\n{3,}/", $b);
        $this->assertStringNotContainsString('{', $b);
        $this->assertStringContainsString('■あなたに合う点：', $b);
    }

    public function test_t18_records_offers_notices_and_audit(): void
    {
        [$cid, $sid, $full, $gap, $other] = $this->worldForMail();
        // 他社のエンジニア（$other）は、直接は送らない：担当者への依頼になる（v0.16.0）
        $this->composeSend(self::SES1, $sid, [$full, $other]);
        $rows = DB::table('case_mails')->where('case_id', $cid)->get()->keyBy('engineer_id');
        $this->assertSame(['search'], [$rows[$full]->mode]);
        $this->assertSame(['own'], [$rows[$full]->route]);
        $this->assertFalse(isset($rows[$other]));
        $this->assertNotEmpty($rows[$full]->token);
        $offers = DB::table('case_offers')->where('case_id', $cid)->get()->keyBy('engineer_id');
        $this->assertCount(1, $offers);
        $this->assertSame(Matcher::score($this->c($cid), DB::table('engineers')->find($full))['score'], (int) $offers[$full]->score);
        $this->assertFalse(DB::table('app_notifications')->where('title', 'like', 'グループの案件が%')->exists());
        $this->assertTrue(DB::table('audit_log')->where('action', 'case-search-send')->exists());
    }

    public function test_t19_no_double_send_even_from_a_colleague(): void
    {
        [$cid, $sid, $full, $gap] = $this->worldForMail();
        $tpl = $this->composeSend(self::SES1, $sid, [$full]);
        // 続けてもう一度送っても、同じ人に2通出ない
        $this->as(self::SES1)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $tpl])->assertRedirect()
            ->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '送る相手がいません'));
        $staffId = W::createUser('staff70@example.com', '担当 零郎', 'ses', 'park1234', ['ses_id' => $this->sesId(self::SES1)]);
        $this->completeProfile($staffId);
        $sid2 = $this->search('staff70@example.com', $cid);
        $this->assertNotSame($sid, $sid2);
        $this->as('staff70@example.com')->post("/searches/$sid2/compose", ['pick' => [$full]])->assertRedirect()
            ->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '送る相手を選んでください'));
        $this->as('staff70@example.com')->post("/searches/$sid2/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $tpl])->assertRedirect()
            ->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '送る相手がいません'));
        $this->as('staff70@example.com')->post("/searches/$sid2/send", [])->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '送る相手を選んでください'));
        $this->assertSame(1, DB::table('case_mails')->where('case_id', $cid)->count());
        // 同じ会社の担当者は、SES の作った検索も開ける
        $this->as('staff70@example.com')->get("/searches/$sid")->assertOk();
    }

    public function test_t20_save_only_notice(): void
    {
        [$cid, $sid] = $this->worldForMail();
        config(['mail.default' => 'log']);
        $this->as(self::SES1)->get("/searches/$sid")->assertOk()->assertSee('保存のみ');
        config(['mail.default' => 'smtp']);
        $this->as(self::SES1)->get("/searches/$sid")->assertOk()->assertDontSee('保存のみ');
    }

    public function test_t21_permissions(): void
    {
        [$cid, $sid, $full] = $this->worldForMail();
        $egEmail = 'eg1@park.example';
        $this->as($egEmail)->get("/cases/$cid/search")->assertForbidden();
        $this->as($egEmail)->get("/searches/$sid")->assertForbidden();
        $this->as(self::SES2)->get("/cases/$cid/search")->assertForbidden();
        $this->as(self::SES2)->get("/searches/$sid")->assertForbidden();
        $this->as(self::SES2)->post("/searches/$sid/send", ['pick' => [$full]])->assertForbidden();
        $this->as(self::ADMIN)->get("/searches/$sid")->assertForbidden(); // 管理者は案件を発信できない（v0.11.0）
        $this->as(self::ADMIN)->get("/cases/$cid/search")->assertForbidden();
        $this->assertSame(0, DB::table('case_mails')->count());
    }

    public function test_t22_other_search_members_and_out_of_range_ids(): void
    {
        $cidA = $this->mkCase(self::SES1, ['required_skills' => 'Java', 'preferred_skills' => '']);
        $cidB = $this->mkCase(self::SES1, ['required_skills' => 'Rust', 'preferred_skills' => '']);
        $this->mkEng(self::SES1, '甲 太郎', 'K.T', $this->sk('Java'));
        $rustOnly = $this->mkEng(self::SES1, '乙 次郎', 'O.J', []);
        $this->makeProject($rustOnly, ['tech' => 'Rust']);
        $gone = $this->mkEng(self::SES1, '丙 三郎', 'H.S', $this->sk('Java'), ['status' => 'unavailable']);
        $sa = $this->search(self::SES1, $cidA);
        $sb = $this->search(self::SES1, $cidB);
        $this->assertSame(1, DB::table('case_search_members')->where('search_id', $sb)->where('engineer_id', $rustOnly)->count());
        $this->as(self::SES1)->get("/searches/$sa/members/$rustOnly")->assertNotFound();
        $this->as(self::SES1)->post("/searches/$sa/members/$rustOnly", ['message' => 'x'])->assertNotFound();
        $before = DB::table('case_search_members')->count();
        $this->as(self::SES1)->post("/searches/$sa/add", ['engineer_id' => $gone])->assertRedirect();
        $this->as(self::SES1)->post("/searches/$sa/add", ['engineer_id' => 999999])->assertRedirect();
        $this->assertSame($before, DB::table('case_search_members')->count());
        // 検索の中にいない人の id を送っても、チェックは増えない
        $this->as(self::SES1)->post("/searches/$sa", ['pick' => [$rustOnly]])->assertRedirect();
        $this->assertSame(0, DB::table('case_search_members')->where('search_id', $sa)->where('engineer_id', $rustOnly)->count());
    }

    // v0.38.1（tester 追加）：必須0項目は全員、必須1項目は1つ当たれば合格・0なら不合格（A1・A2。画面まで通す）
    public function test_t3d_zero_and_one_required(): void
    {
        $none = $this->mkEng(self::SES1, '技術 なし', 'G.N', []);
        $java = $this->mkEng(self::SES1, '一つ ジャバ', 'H.J', $this->sk('Java'));
        $sql = $this->mkEng(self::SES1, '一つ エスキュー', 'H.S', $this->sk('SQL'));
        $u = $this->user(self::SES1);
        $c0 = $this->c($this->mkCase(self::SES1, ['required_skills' => '', 'preferred_skills' => '']));
        $rows = CS::rows($u, DB::table('case_searches')->find(CS::run($u, $c0, CS::conditions($c0, null))))['rows'];
        foreach ([$none, $java, $sql] as $e) $this->assertContains($e, $this->names($rows), '必須0項目は全員');
        $cid1 = $this->mkCase(self::SES1, ['required_skills' => 'Java', 'preferred_skills' => '']);
        $sid1 = $this->search(self::SES1, $cid1);
        $this->as(self::SES1)->get("/searches/$sid1")->assertOk()->assertSee('一つ ジャバ')->assertDontSee('一つ エスキュー')->assertDontSee('技術 なし')
            ->assertSee('条件に届かなかった人：2名');
    }

    // v0.38.1（tester 追加）：パートナーの表も h の多い順。同じ h なら月数の合計の多い順（A4）
    public function test_t3e_partner_order_and_same_hits_tiebreak(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java、SQL、AWS', 'preferred_skills' => '']);
        $ownShort = $this->mkEng(self::SES1, '自社 短い', 'J.M', [['Java', 'lang', 2], ['SQL', 'db', 2]]);
        $ownLong = $this->mkEng(self::SES1, '自社 長い', 'J.N', [['Java', 'lang', 24], ['SQL', 'db', 24]]);
        $pLong2 = $this->mkEng(self::SES2, '他社 二つ長', 'P.N', [['Java', 'lang', 60], ['SQL', 'db', 60]]);
        $pShort3 = $this->mkEng(self::SES2, '他社 三つ短', 'P.M', [['Java', 'lang', 1], ['SQL', 'db', 1], ['AWS', 'infra', 1]]);
        $c = $this->c($cid);
        $u = $this->user(self::SES1);
        $rows = CS::rows($u, DB::table('case_searches')->find(CS::run($u, $c, CS::conditions($c, null))))['rows'];
        $this->assertSame([$ownLong, $ownShort, $pShort3, $pLong2], $this->names($rows));
        $this->assertSame([2, 2, 3, 2], array_map(fn ($r) => $r['j']['h'], $rows));
        $this->assertGreaterThan($rows[2]['j']['monthsSum'], $rows[3]['j']['monthsSum']); // 他社は月数の多い人が下（h が先）
    }

    // v0.38.1（tester 追加）：必須に全部当たっても、希望単価が金額＋10万円以上なら並ばない（A5）。境目の1つ下は並ぶ
    public function test_t3f_price_over_is_excluded_even_with_all_hits(): void
    {
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java、SQL、AWS', 'preferred_skills' => '', 'price' => 60]);
        $over = $this->mkEng(self::SES1, '単価 超え', 'T.K', $this->sk('Java', 'SQL', 'AWS'), ['desired_price' => 70]);
        $under = $this->mkEng(self::SES1, '単価 内側', 'T.U', $this->sk('Java', 'SQL', 'AWS'), ['desired_price' => 69.5]);
        $c = $this->c($cid);
        $u = $this->user(self::SES1);
        $ev = collect(CS::evaluate($u, $c, CS::conditions($c, null)))->keyBy(fn ($r) => $r['e']->id);
        $this->assertSame([3, true, false], [$ev[$over]['j']['h'], $ev[$over]['over'], $ev[$over]['pass']]);
        $this->assertTrue($ev[$under]['pass']);
        $rows = CS::rows($u, DB::table('case_searches')->find(CS::run($u, $c, CS::conditions($c, null))))['rows'];
        $this->assertSame([$under], $this->names($rows));
    }

    // v0.38.1（tester 追加）：一般担当者も同じ線で並ぶ。他社の担当者・エンジニア・管理者は、その検索を開けない（4つの立場）
    public function test_t3g_general_staff_same_rule_and_others_refused(): void
    {
        $staff = 'ses1-staff@example.test';
        $this->completeProfile(W::createUser($staff, '緑川 架空', 'ses', 'park1234', ['ses_id' => $this->sesId(self::SES1)]));
        $cid = $this->mkCase(self::SES1, ['required_skills' => 'Java、SQL、Oracle、Docker', 'preferred_skills' => '']);
        $this->mkEng(self::SES1, '二つ 担当', 'N.T', $this->sk('Java', 'SQL'));
        $this->mkEng(self::SES1, '一つ 担当', 'I.T', $this->sk('Java'));
        $sid = $this->search($staff, $cid);
        $this->as($staff)->get("/searches/$sid")->assertOk()->assertSee('二つ 担当')->assertDontSee('一つ 担当')->assertSee('条件に届かなかった人：1名');
        $this->as(self::SES2)->get("/searches/$sid")->assertForbidden();
        $this->as('eg1@park.example')->get("/searches/$sid")->assertForbidden();
        $this->as(self::ADMIN)->get("/searches/$sid")->assertForbidden();
    }

    // v0.38.1（tester 追加）：マニュアル4つと README が新しい線・並びになっている（A7）
    public function test_t3h_manuals_and_readme_describe_new_rule(): void
    {
        foreach (['ses.md', 'ses-steps.md', 'admin.md', 'admin-steps.md'] as $m) {
            $t = file_get_contents(resource_path("manuals/$m"));
            $this->assertStringNotContainsString('4分の3', $t, $m);
            $this->assertStringContainsString('2つ以上', $t, $m);
        }
        foreach (['ses.md', 'admin.md'] as $m) $this->assertStringContainsString('必須に当たった数の多い人が上', file_get_contents(resource_path("manuals/$m")), $m);
        $this->assertStringContainsString('必須に当たった数の多い順', file_get_contents(resource_path('manuals/ses-steps.md')));
        $readme = file_get_contents(base_path('README.md'));
        $this->assertStringContainsString('h >= min(2, n)', $readme);
        $this->assertStringNotContainsString('h*4 >= n*3', $readme);
        $this->assertStringContainsString('それぞれ、h → 当たった必須の技術の経験月数', $readme);
        $this->assertStringContainsString('### エンジニアを検索の合格の線と並び（v0.38.1。2026-12-03）', $readme);
    }

    public function test_t23_version(): void
    {
        $this->assertSame('v0.60.1', config('park.version'));
        $this->get('/login')->assertOk()->assertSee('v0.60.1');
    }
}
