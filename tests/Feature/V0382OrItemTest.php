<?php

namespace Tests\Feature;

use App\Services\CaseAi;
use App\Services\CaseSearch as CS;
use App\Services\Matcher;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use App\Support\CaseKeywords;
use App\Support\SkillCatalog;
use App\Support\SkillForm;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.38.2：「MySQL / PostgreSQL」のような“どちらか”の書き方を、必須・尚可の1項目（「MySQL または PostgreSQL」）にまとめる（PLAN.md の A1〜A15）。
// 名前・会社・本文はすべて架空。新しく作る人のメールは @example.test
class V0382OrItemTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const SES2 = 'ses2@park.example';
    private const EG1 = 'eg1@park.example';

    private const OR_ITEM = 'MySQL または PostgreSQL';
    private const RAW = "【案件名】どちらかテスト\n【必須】\n・MySQL / PostgreSQL等のDB経験\n・Java\n【尚可】\n・AWS";

    protected function setUp(): void
    {
        parent::setUp();
        config(['park.case_ai_wip' => false]);
        SkillCatalog::sync();
        SkillCatalog::forget();
        CaseKeywords::forget();
    }

    private function user(string $email): object
    {
        return DB::table('users')->where('email', $email)->first();
    }

    private function sesId(string $email): int
    {
        return (int) $this->user($email)->ses_id;
    }

    // 案件（SES1 が受注 SES）。画面を通らない保存
    private function mkCase(array $over = []): int
    {
        return W::saveCase($over + ['title' => 'どちらか 検索用の案件', 'price' => 60, 'required_skills' => self::OR_ITEM, 'preferred_skills' => '',
            'description' => '架空の作業内容', 'status' => 'open'], $this->user(self::SES1));
    }

    // 本登録が済んだ形のエンジニア。$skills は [[名前, 分類, 年数]…]
    private function mkEng(string $sesEmail, string $name, string $initials, array $skills): int
    {
        $id = W::createEngineer($this->sesId($sesEmail), ['name' => $name, 'kana' => 'てすと たろう', 'phone' => '090-0000-0001', 'postal_code' => '100-0001', 'address' => '東京都（テスト）'], $this->user(self::ADMIN), false);
        DB::table('engineers')->where('id', $id)->update(['consent_at' => now_str(), 'self_confirmed_at' => now_str(), 'registered_at' => now_str(), 'initials' => $initials,
            'status' => 'available', 'email' => "eg{$id}@example.test"]);
        if ($skills) SkillChecks::saveFromNames($id, $skills, 'seed');
        return $id;
    }

    private function idx(array $rows): array
    {
        $out = [];
        foreach ($rows as [$name, $rank, $months]) $out[norm_skill($name)] = ['name' => $name, 'years' => $rank.'年', 'rank' => $rank, 'fromProject' => false, 'months' => $months];
        return $out;
    }

    // ---------- 拾い出し（A1〜A4） ----------
    public function test_line_or_groups(): void
    {
        $cases = [
            'MySQL / PostgreSQL等のDB経験' => [self::OR_ITEM],
            'Java or Python' => ['Java または Python'],
            'JavaまたはPython' => ['Java または Python'],
            'JavaかPython' => ['Java または Python'],
            'MySQL / PostgreSQL / Oracle のいずれか' => ['MySQL または PostgreSQL または Oracle'],
            'Java／Pythonのどちらか' => ['Java または Python'],
            // 「/」「／」だけで手がかりが無ければ、今までどおり別々（求人票では「両方」の意味が多い）
            'Java／Python' => ['Java', 'Python'],
            'Java/Spring Boot' => ['Java', 'Spring Boot'],
            'PHP/Laravel' => ['PHP', 'Laravel'],
            'HTML/CSS' => ['HTML', 'CSS'],
            'C/C++の開発経験' => ['C++'],
            'CI/CD' => ['CI/CD'],
            'PHP、Java' => ['PHP', 'Java'],
        ];
        foreach ($cases as $line => $want) {
            $r = CaseKeywords::line($line);
            $this->assertSame($want, $r['skills'], $line);
            $this->assertNull($r['new'], $line);
        }
        // 「・PHP」「・Java」の2行は2項目
        $k = CaseKeywords::split(['・PHP', '・Java'], []);
        $this->assertSame(['PHP', 'Java'], $k['required_skills']);
        // 必須のどちらか項目の中の技術は、尚可のふつうの項目・同じ中身のどちらか項目に重ねない（D8）
        $k = CaseKeywords::split(['MySQL / PostgreSQL等'], ['MySQL', 'PostgreSQL または MySQL', 'AWS']);
        $this->assertSame([self::OR_ITEM], $k['required_skills']);
        $this->assertSame(['AWS'], $k['preferred_skills']);
    }

    public function test_items_keeps_or_item(): void // A5
    {
        $this->assertSame([self::OR_ITEM, 'Java'], CaseKeywords::items('MySQL または PostgreSQL、Java'));
        $this->assertSame(['MySQL', 'PostgreSQL'], CaseKeywords::alternatives(self::OR_ITEM));
        $this->assertSame(['Java'], CaseKeywords::alternatives('Java'));
    }

    // ---------- 取り込み・保存（A1・A10） ----------
    public function test_import_one_item(): void
    {
        $terms = DB::table('skill_terms')->count();
        $html = $this->as(self::SES1)->post('/cases/import', ['raw_text' => self::RAW])->assertOk()->getContent();
        preg_match('#<textarea name="required_skills"[^>]*>(.*?)</textarea>#s', $html, $m);
        $req = html_entity_decode(trim($m[1] ?? ''));
        $this->assertSame(self::OR_ITEM."\nJava", str_replace("\r", '', $req)); // v0.50.0 欄は1行に1項目（改行区切り）
        preg_match('#<textarea name="preferred_skills"[^>]*>(.*?)</textarea>#s', $html, $m);
        $pref = html_entity_decode($m[1] ?? '');
        $this->assertStringNotContainsString('MySQL', $pref, '尚可に MySQL を足さない');
        $this->assertStringNotContainsString('PostgreSQL', $pref, '尚可に PostgreSQL を足さない');
        $this->assertSame($terms, DB::table('skill_terms')->count());

        // 登録 → 保存し直しても同じ形
        $form = ['title' => 'どちらか 取り込み', 'status' => 'open', 'raw_text' => self::RAW, 'source_ses_id' => $this->sesId(self::SES1), 'price' => 60,
            'required_skills' => $req, 'preferred_skills' => $pref, 'confirm_items' => ''];
        $this->as(self::SES1)->post('/cases', $form)->assertRedirect();
        $c = DB::table('cases')->orderByDesc('id')->first();
        $this->assertSame(self::OR_ITEM.'、Java', $c->required_skills);
        $this->as(self::SES1)->post("/cases/{$c->id}", ['required_skills' => $c->required_skills, 'preferred_skills' => $c->preferred_skills] + $form)->assertRedirect();
        $this->assertSame(self::OR_ITEM.'、Java', DB::table('cases')->where('id', $c->id)->value('required_skills'));
        $this->assertSame(0, DB::table('skill_terms')->where('name', 'like', '%または%')->count(), '技術マスタに足さない');
    }

    // ---------- 判定（A6・A7） ----------
    public function test_judge_either(): void
    {
        $mysql = $this->idx([['MySQL', 2, 24]]);
        $pg = $this->idx([['PostgreSQL', 3, 36]]);
        $both = $this->idx([['MySQL', 2, 24], ['PostgreSQL', 5, 60]]);
        $this->assertSame('MySQL', Matcher::hasSkill($mysql, self::OR_ITEM)['name']);
        $this->assertSame('PostgreSQL', Matcher::hasSkill($pg, self::OR_ITEM)['name']);
        $this->assertSame('PostgreSQL', Matcher::hasSkill($both, self::OR_ITEM)['name'], '両方ある人は長い方');
        $this->assertNull(Matcher::hasSkill($this->idx([['Java', 3, 36]]), self::OR_ITEM));

        // 点数でも1項目。合う点に「必須 MySQL または PostgreSQL（…）」
        $c = DB::table('cases')->find($this->mkCase(['required_skills' => self::OR_ITEM.'、Java']));
        $e = DB::table('engineers')->find($this->engId(self::EG1));
        $s = Matcher::score($c, $e, $mysql, []);
        $this->assertNotEmpty(array_filter($s['reasons'], fn ($r) => str_starts_with($r, '必須 '.self::OR_ITEM)));
        $this->assertContains('必須 Java', $s['missing']);
        $this->assertNotContains('必須 '.self::OR_ITEM, $s['missing']);

        // 検索：MySQL だけ・PostgreSQL だけの人は○、どちらも無い人は×
        DB::table('engineers')->update(['status' => 'unavailable']);
        $onlyMy = $this->mkEng(self::SES1, '架空 まいえす', 'M.Y', [['MySQL', 'db', 2]]);
        $onlyPg = $this->mkEng(self::SES1, '架空 ぽすぐれ', 'P.G', [['PostgreSQL', 'db', 3]]);
        $none = $this->mkEng(self::SES1, '架空 なし', 'N.N', [['Java', 'lang', 3]]);
        $c1 = DB::table('cases')->find($this->mkCase());
        $ev = collect(CS::evaluate($this->user(self::SES1), $c1, CS::conditions($c1, null)))->keyBy(fn ($r) => $r['e']->id);
        $this->assertTrue($ev[$onlyMy]['pass']);
        $this->assertTrue($ev[$onlyPg]['pass']);
        $this->assertFalse($ev[$none]['pass']);
    }

    // ---------- 検索の条件（A8・A12） ----------
    public function test_search_add_and_key(): void
    {
        $c = DB::table('cases')->find($this->mkCase(['required_skills' => self::OR_ITEM.'、Java']));
        $cond = CS::conditions($c, null);
        $this->assertSame([self::OR_ITEM, 'Java'], array_column($cond['req'], 'name'));
        $key = CS::key($cond['req'][0]);
        $this->assertSame($key, CS::key(['name' => 'PostgreSQL または MySQL', 'kind' => 'skill']), '書いた順が違っても同じ鍵');
        // 同じ項目を「追加」しても増えない（「MySQL / PostgreSQLのどちらか」でも同じ）
        foreach (['MySQL または PostgreSQL', 'MySQL / PostgreSQLのどちらか'] as $w) {
            $this->assertCount(2, CS::addItems($cond, 'req', $w)['req'], $w);
        }
        // 必須に無い案件では、「MySQL または PostgreSQL」を1項目で足す
        $c2 = DB::table('cases')->find($this->mkCase(['required_skills' => 'Java']));
        $added = CS::addItems(CS::conditions($c2, null), 'req', 'MySQL または PostgreSQL')['req'];
        $this->assertSame(['Java', self::OR_ITEM], array_column($added, 'name'));
        // 手がかりの無い「MySQL/PostgreSQL」は、別々の2項目（v0.38.2：/ は手がかりがあるときだけ）
        $added = CS::addItems(CS::conditions($c2, null), 'req', 'MySQL/PostgreSQL')['req'];
        $this->assertSame(['Java', 'MySQL', 'PostgreSQL'], array_column($added, 'name'));

        // 前の検索で MySQL・PostgreSQL を両方外していれば、外したまま。片方だけならオン。手で足した項目は残る
        $prev = fn (array $off) => (object) ['conditions' => json_encode(['req' => array_merge(
            array_map(fn ($n) => ['name' => $n, 'kind' => 'skill', 'src' => 'case', 'on' => false], $off),
            [['name' => 'Go', 'kind' => 'skill', 'src' => 'added', 'on' => true]]
        )], JSON_UNESCAPED_UNICODE)];
        $both = CS::conditions($c, $prev(['MySQL', 'PostgreSQL']));
        $this->assertFalse($both['req'][0]['on']);
        $this->assertContains('Go', array_column($both['req'], 'name'));
        $one = CS::conditions($c, $prev(['MySQL']));
        $this->assertTrue($one['req'][0]['on']);
    }

    // ---------- 案件の編集（A8） ----------
    public function test_case_edit_manual(): void
    {
        $form = ['title' => 'どちらか 手入力', 'status' => 'open', 'raw_text' => null, 'source_ses_id' => $this->sesId(self::SES1), 'price' => 60,
            'required_skills' => 'Java', 'confirm_items' => ''];
        $this->as(self::SES1)->post('/cases', $form)->assertRedirect();
        $c = DB::table('cases')->orderByDesc('id')->first();
        $this->as(self::SES1)->post("/cases/{$c->id}", ['required_skills' => self::OR_ITEM.'、Java'] + $form)->assertRedirect();
        $this->assertSame(self::OR_ITEM.'、Java', DB::table('cases')->where('id', $c->id)->value('required_skills'));
        $this->assertSame(0, DB::table('skill_terms')->where('name', 'like', '%または%')->count());
    }

    // ---------- AI（A9・A10） ----------
    public function test_ai_apply(): void
    {
        $c = DB::table('cases')->find($this->mkCase(['required_skills' => 'Java', 'raw_text' => self::RAW]));
        $row = fn ($t) => ['text' => $t, 'mark' => 'ok', 'from' => null];
        CaseAi::apply($c, ['req' => [$row('MySQL / PostgreSQL等のDB経験'), $row('Java')], 'pref' => [$row('AWS')]], true);
        $n = DB::table('cases')->find($c->id);
        $this->assertSame(self::OR_ITEM.'、Java', $n->required_skills);
        $this->assertStringNotContainsString('MySQL', (string) $n->preferred_skills);
        $this->assertSame(0, DB::table('skill_terms')->where('name', 'like', '%または%')->count());
    }

    // ---------- 読み直しのコマンド（A11） ----------
    public function test_command_or(): void
    {
        $id = $this->mkCase(['title' => '架空 コマンド対象', 'required_skills' => 'MySQL、PostgreSQL、Java']);
        DB::table('cases')->where('id', $id)->update(['required_skills' => 'MySQL、PostgreSQL、Java', 'required_lines' => "MySQL / PostgreSQL等のDB経験\nJava"]);
        $hand = $this->mkCase(['title' => '架空 手で直した', 'required_skills' => 'MySQL、Java']);
        DB::table('cases')->where('id', $hand)->update(['required_skills' => 'MySQL、Java', 'required_lines' => "MySQL / PostgreSQL等のDB経験\nJava"]);
        $noLines = $this->mkCase(['title' => '架空 行なし', 'required_skills' => 'Java']);
        DB::table('cases')->where('id', $noLines)->update(['required_lines' => null, 'preferred_lines' => null]);
        $before = (array) DB::table('cases')->find($id);
        $code = (string) DB::table('cases')->where('id', $id)->value('code');

        Artisan::call('park:case-keywords', ['--or' => true]);
        $out = Artisan::output();
        $this->assertSame($before, (array) DB::table('cases')->find($id), '--apply が無いときは書き換えない');
        $this->assertStringContainsString("（#{$id}）", $out);
        $this->assertStringContainsString('MySQL、PostgreSQL、Java → '.self::OR_ITEM.'、Java', $out);
        $this->assertStringContainsString('手で直されているので飛ばしました', $out);
        $this->assertStringContainsString('元の行が無いので対象外', $out);
        $this->assertStringContainsString($code, $out);
        $this->assertStringNotContainsString('架空 コマンド対象', $out, '案件名は出さない');

        Artisan::call('park:case-keywords', ['--or' => true, '--apply' => true]);
        $this->assertSame(self::OR_ITEM.'、Java', DB::table('cases')->where('id', $id)->value('required_skills'));
        $this->assertSame('MySQL、Java', DB::table('cases')->where('id', $hand)->value('required_skills'), '手で直した案件は変えない');
        $this->assertDatabaseHas('audit_log', ['action' => 'case-keywords-or']);
        $this->assertSame(0, DB::table('skill_terms')->where('name', 'like', '%または%')->count());
        // もう一度流しても、まとまった案件は対象にならない
        Artisan::call('park:case-keywords', ['--or' => true, '--id' => $id]);
        $this->assertStringContainsString('対象 0 件', Artisan::output());
    }

    // 読み直し：必須・尚可を側ごとに見る。尚可では必須の列にある名前は欠けていてよい。同じ側で名前を共有する2項目もまとめる
    public function test_command_or_sides(): void
    {
        $upd = fn (int $id, array $v) => DB::table('cases')->where('id', $id)->update($v);
        // 前の split で、尚可の PostgreSQL が（必須にあるので）外れていた案件。両側とも書き換わる
        $a = $this->mkCase(['title' => '架空 両側']);
        $upd($a, ['required_skills' => 'MySQL、PostgreSQL、Java', 'preferred_skills' => 'Oracle', 'confirm_items' => '架空の確認',
            'required_lines' => "MySQL / PostgreSQL等のDB経験\nJava", 'preferred_lines' => 'PostgreSQL / Oracle等']);
        // 同じ側の2つのどちらか項目が MySQL を共有する
        $b = $this->mkCase(['title' => '架空 共有']);
        $upd($b, ['required_skills' => 'MySQL、PostgreSQL、Oracle', 'preferred_skills' => '', 'required_lines' => "MySQL / PostgreSQL等\nMySQL / Oracle等", 'preferred_lines' => '']);
        // 必須は手で直され（PostgreSQL を消した）、尚可はまとめられる
        $h = $this->mkCase(['title' => '架空 片側']);
        $upd($h, ['required_skills' => 'MySQL、Java', 'preferred_skills' => 'Python、Ruby', 'required_lines' => "MySQL / PostgreSQL等\nJava", 'preferred_lines' => 'Python / Ruby等']);
        $before = fn (int $id) => (array) DB::table('cases')->where('id', $id)->first(['confirm_items', 'required_lines', 'preferred_lines']);
        $keep = [$a => $before($a), $b => $before($b), $h => $before($h)];

        Artisan::call('park:case-keywords', ['--or' => true]);
        $out = Artisan::output();
        $this->assertStringContainsString('（#'.$h.'）　手で直されているので飛ばしました（必須）', $out);
        $this->assertStringNotContainsString('（#'.$a.'）　手で直されているので飛ばしました', $out);
        $this->assertStringNotContainsString('（#'.$b.'）　手で直されているので飛ばしました', $out);

        Artisan::call('park:case-keywords', ['--or' => true, '--apply' => true]);
        $ca = DB::table('cases')->find($a);
        $this->assertSame(self::OR_ITEM.'、Java', $ca->required_skills);
        $this->assertSame('PostgreSQL または Oracle', $ca->preferred_skills);
        $this->assertSame(self::OR_ITEM.'、MySQL または Oracle', DB::table('cases')->where('id', $b)->value('required_skills'));
        $ch = DB::table('cases')->find($h);
        $this->assertSame('MySQL、Java', $ch->required_skills, '手で直した側は変えない');
        $this->assertSame('Python または Ruby', $ch->preferred_skills, 'もう片側は書き換える');
        // 列以外（エンジニアに確認・元の行）は変えない
        foreach ($keep as $id => $v) $this->assertSame($v, $before($id), "#$id");
        // もう一度流しても対象にならない
        foreach ([$a, $b] as $id) {
            Artisan::call('park:case-keywords', ['--or' => true, '--id' => $id]);
            $this->assertStringContainsString('対象 0 件', Artisan::output());
        }
    }

    // ---------- エンジニアの「合わせる」（A13） ----------
    public function test_eg_marks(): void
    {
        $find = function (string $name) {
            foreach (SkillForm::nodes() as $n) {
                if ($n['checkable'] && !$n['other'] && in_array(norm_skill($name), array_map('norm_skill', $n['words']), true)) return $n['id'];
            }
            return null;
        };
        $my = $find('MySQL');
        $pg = $find('PostgreSQL');
        $this->assertNotNull($my);
        $this->assertNotNull($pg);
        $c = DB::table('cases')->find($this->mkCase(['required_skills' => self::OR_ITEM]));
        $r = SkillChecks::caseMarks(['chk' => [$my => 1]], $c);
        $this->assertSame('required', $r['marks'][$my]);
        $this->assertSame('required', $r['marks'][$pg]);
        $this->assertNotContains(self::OR_ITEM, $r['missing'], 'どちらかにチェックがあれば足りない必須に出ない');
        $this->assertContains(self::OR_ITEM, SkillChecks::caseMarks([], $c)['missing']);
    }

    // ---------- 4つの立場 ----------
    public function test_players(): void
    {
        DB::table('engineers')->update(['status' => 'unavailable']);
        $staff = 'or-staff@example.test';
        $this->completeProfile(W::createUser($staff, '架空 一般担当', 'ses', 'park1234', ['ses_id' => $this->sesId(self::SES1)]));
        $this->mkEng(self::SES1, '架空 まいえす', 'M.Y', [['MySQL', 'db', 2]]);
        $this->mkEng(self::SES1, '架空 じゃば', 'J.V', [['Java', 'lang', 2]]);
        $cid = $this->mkCase();
        $this->as($staff)->post("/cases/$cid/search", [])->assertRedirect();
        $sid = (int) DB::table('case_searches')->where('case_id', $cid)->orderByDesc('id')->value('id');
        $this->as($staff)->get("/searches/$sid")->assertOk()->assertSee('架空 まいえす')->assertDontSee('架空 じゃば');
        $this->as(self::SES2)->get("/searches/$sid")->assertForbidden();
        $this->as(self::EG1)->get("/searches/$sid")->assertForbidden();
        $this->as(self::ADMIN)->get("/searches/$sid")->assertForbidden();
    }

    // ---------- マニュアル・README・版（A14・A15） ----------
    public function test_manuals_and_version(): void
    {
        foreach (['ses', 'ses-steps', 'admin', 'admin-steps', 'engineer'] as $m) {
            $this->assertStringContainsString(self::OR_ITEM, file_get_contents(resource_path("manuals/$m.md")), $m);
        }
        $readme = file_get_contents(base_path('README.md'));
        $this->assertStringContainsString('### 必須・尚可の“どちらか”の項目（v0.38.2。2026-12-03）', $readme);
        $this->assertStringContainsString('CaseKeywords::OR_SEP', $readme);
        $this->assertStringContainsString('park:case-keywords --or', $readme);
        $this->assertSame('v0.52.0', config('park.version'));
        $this->get('/login')->assertOk()->assertSee('v0.52.0');
    }
}
