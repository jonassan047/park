<?php

namespace Tests\Feature;

use App\Services\CaseParser;
use App\Services\Matcher;
use App\Services\Workflow as W;
use App\Support\CaseKeywords;
use App\Support\SkillCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.38.2：どちらか項目の境界ケース（tester が V0382OrItemTest に足したもの。PLAN.md の D1〜D10・A1〜A13）。
// 名前・本文はすべて架空。新しく作る人のメールは @example.test
class V0382OrItemExtraTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const SES2 = 'ses2@park.example';
    private const OR_ITEM = 'MySQL または PostgreSQL';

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

    private function idx(array $rows): array
    {
        $out = [];
        foreach ($rows as [$name, $rank, $months]) $out[norm_skill($name)] = ['name' => $name, 'years' => $rank.'年', 'rank' => $rank, 'fromProject' => false, 'months' => $months];
        return $out;
    }

    // D1：区切りの種類（もしくは・あるいは・ないし・大文字の OR）は1項目。「、」「・」「及び」「と」は別々。
    // 「/」「／」は、その連なりの直後に手がかり（等・など・いずれか・どれか・どちらか・any）があるときだけ1項目（v0.38.2：/ は手がかりがあるときだけ）
    public function test_d1_separators(): void
    {
        foreach (['JavaもしくはPython', 'JavaあるいはPython', 'JavaないしPython', 'Java OR Python',
            'Java　／　Python等', 'Java / Pythonなど', 'Java / Pythonのいずれかの経験', 'Java / Pythonどれか', 'Java / Python any'] as $l) {
            $this->assertSame(['Java または Python'], CaseKeywords::line($l)['skills'], $l);
        }
        foreach (['Java・Python', 'Java及びPython', 'JavaとPython', 'Java、Python', 'Java　／　Python', 'Java / Python', 'Java／Python'] as $l) {
            $this->assertSame(['Java', 'Python'], CaseKeywords::line($l)['skills'], $l);
        }
        // 手がかりのある行は1項目、無い行は別々
        $this->assertSame(['MySQL または PostgreSQL'], CaseKeywords::line('MySQL / PostgreSQL等のDB経験')['skills']);
        $this->assertSame(['Java', 'Spring Boot'], CaseKeywords::line('Java/Spring Boot')['skills']);
        $this->assertSame(['React', 'TypeScript'], CaseKeywords::line('React/TypeScript')['skills']);
        // 明示の区切りと「/」が混ざっても、手がかりが無ければ「/」のところは別々
        $this->assertSame(['Java または Python', 'Go'], CaseKeywords::line('Java または Python / Go')['skills']);
    }

    // 手がかりは「/」の連なりの直後（次の「、」「（」などまで）だけで効く。別の連なりの後ろ・離れた所の手がかり、
    // 漢字の後の「等」（同等など）、「等級」は効かない（再レビュー high-1）
    public function test_d1_hint_only_right_after(): void
    {
        $this->assertSame(['Java', 'Spring Boot'], CaseKeywords::line('Java/Spring Boot経験（同等の経験可）')['skills']);
        $this->assertSame(['Java', 'Spring Boot', 'AWS または GCP'], CaseKeywords::line('Java/Spring Boot、AWS/GCP等')['skills']);
        $html = CaseKeywords::line('HTML/CSS、設計など上流工程')['skills'];
        $this->assertSame(['HTML', 'CSS'], array_slice($html, 0, 2));
        $this->assertNotContains('HTML または CSS', $html);
        $this->assertSame([self::OR_ITEM], CaseKeywords::line('MySQL / PostgreSQL等のDB経験')['skills']);
        $this->assertSame(['MySQL または PostgreSQL または Oracle'], CaseKeywords::line('MySQL / PostgreSQL / Oracle のいずれか')['skills']);
        $this->assertSame(['Java', 'Python'], CaseKeywords::line('Java/Python 等級不問')['skills']);
        // 検索画面の「追加」も同じ line() を通る
        $m = new \ReflectionMethod(\App\Services\CaseSearch::class, 'addedSkillNames');
        $m->setAccessible(true);
        $this->assertSame([self::OR_ITEM], $m->invoke(null, 'MySQL / PostgreSQL等'));
        $this->assertNotContains('Java または Spring Boot', $m->invoke(null, 'Java/Spring Boot（同等の経験可）'));
    }

    // 読み直し（--or）：単独でも書かれた名前は列に残す（再レビュー low-1）。順の違うどちらか項目はまとまり済み（low-3）
    public function test_command_or_keeps_single_and_any_order(): void
    {
        $id = W::saveCase(['title' => '架空 単独を残す', 'price' => 60, 'required_skills' => 'MySQL、PostgreSQL', 'preferred_skills' => '',
            'description' => '架空', 'status' => 'open'], $this->user(self::SES1));
        DB::table('cases')->where('id', $id)->update(['required_skills' => 'MySQL、PostgreSQL', 'required_lines' => "MySQL / PostgreSQL等\nMySQL", 'preferred_lines' => null]);
        Artisan::call('park:case-keywords', ['--or' => true, '--id' => $id, '--apply' => true]);
        $this->assertSame(self::OR_ITEM.'、MySQL', DB::table('cases')->find($id)->required_skills);
        // 新しい split と同じ
        $this->assertSame([self::OR_ITEM, 'MySQL'], CaseKeywords::split(['MySQL / PostgreSQL等', 'MySQL'], [])['required_skills']);

        $id2 = W::saveCase(['title' => '架空 順不同', 'price' => 60, 'required_skills' => 'PostgreSQL または MySQL、Java', 'preferred_skills' => '',
            'description' => '架空', 'status' => 'open'], $this->user(self::SES1));
        DB::table('cases')->where('id', $id2)->update(['required_skills' => 'PostgreSQL または MySQL、Java', 'required_lines' => "MySQL / PostgreSQL等\nJava", 'preferred_lines' => null]);
        Artisan::call('park:case-keywords', ['--or' => true, '--id' => $id2, '--apply' => true]);
        $this->assertSame('PostgreSQL または MySQL、Java', DB::table('cases')->find($id2)->required_skills);
    }

    // D2：正式な名前・書いた順・同じ名前は1つ（1つしか残らなければふつうの項目）
    public function test_d2_canonical_and_dedupe(): void
    {
        $this->assertSame(['PostgreSQL または MySQL'], CaseKeywords::line('postgresql / mysql など')['skills']);
        $this->assertSame(['MySQL'], CaseKeywords::line('MySQL / MySQL')['skills']);
    }

    // D3：経験が同じなら先に書いた方を返す
    public function test_d3_tie_first(): void
    {
        $idx = $this->idx([['MySQL', 2, 24], ['PostgreSQL', 2, 24]]);
        $this->assertSame('MySQL', Matcher::hasSkill($idx, 'MySQL または PostgreSQL')['name']);
        $this->assertSame('PostgreSQL', Matcher::hasSkill($idx, 'PostgreSQL または MySQL')['name']);
        // 0件：スキルが1つも無い人は×
        $this->assertNull(Matcher::hasSkill([], self::OR_ITEM));
    }

    // A5：3つのどちらか項目も items で割らない。alternatives は前後の空白を取る
    public function test_items_three(): void
    {
        $this->assertSame(['MySQL または PostgreSQL または Oracle', 'Java'], CaseKeywords::items('MySQL または PostgreSQL または Oracle、Java'));
        $this->assertSame(['MySQL', 'PostgreSQL', 'Oracle'], CaseKeywords::alternatives('MySQL または PostgreSQL または Oracle'));
    }

    // 尚可の側のどちらか項目：1項目になり、本文から見つかった MySQL・PostgreSQL を尚可に足さない（D8 の尚可側）
    public function test_preferred_side_or(): void
    {
        $r = CaseParser::finishSkills(['Java'], ['MySQL / PostgreSQL等のDB経験'], "Java\nMySQL / PostgreSQL等のDB経験");
        $pref = is_array($r['preferred_skills']) ? $r['preferred_skills'] : CaseKeywords::items($r['preferred_skills']);
        $this->assertContains(self::OR_ITEM, $pref);
        $this->assertNotContains('MySQL', $pref);
        $this->assertNotContains('PostgreSQL', $pref);
        // 必須にどちらか項目、尚可に中の名前がそのまま書かれていれば、尚可から外す（D8）
        $r = CaseParser::finishSkills(['MySQL / PostgreSQL等'], ['PostgreSQL', 'AWS'], "MySQL / PostgreSQL等\nPostgreSQL\nAWS");
        $pref = is_array($r['preferred_skills']) ? $r['preferred_skills'] : CaseKeywords::items($r['preferred_skills']);
        $this->assertNotContains('PostgreSQL', $pref);
        $this->assertContains('AWS', $pref);
    }

    // A11：尚可の側も読み直しでまとまる
    public function test_command_or_preferred(): void
    {
        $id = W::saveCase(['title' => '架空 尚可まとめ', 'price' => 60, 'required_skills' => 'Java', 'preferred_skills' => 'AWS、MySQL、PostgreSQL',
            'description' => '架空', 'status' => 'open'], $this->user(self::SES1));
        DB::table('cases')->where('id', $id)->update(['preferred_skills' => 'AWS、MySQL、PostgreSQL', 'required_lines' => 'Java', 'preferred_lines' => "AWS\nMySQL / PostgreSQL等"]);
        Artisan::call('park:case-keywords', ['--or' => true, '--id' => $id, '--apply' => true]);
        $c = DB::table('cases')->find($id);
        $this->assertSame('AWS、'.self::OR_ITEM, $c->preferred_skills);
        $this->assertSame('Java', $c->required_skills);
    }

    // Qa::projectsUsing：どちらか項目は、中のどれかに合う経歴
    public function test_qa_projects_using(): void
    {
        $p1 = (object) ['dbs' => 'PostgreSQL', 'tech' => '', 'os_tools' => '', 'langs' => ''];
        $p2 = (object) ['dbs' => 'Oracle', 'tech' => '', 'os_tools' => '', 'langs' => ''];
        $m = new \ReflectionMethod(\App\Services\Qa::class, 'projectsUsing');
        $m->setAccessible(true);
        $this->assertSame([$p1], $m->invoke(null, [$p1, $p2], self::OR_ITEM));
    }

    // EngineerController::sheet：案件を選んだスキルシートで、どちらか項目の中の技術に印（hit）
    public function test_sheet_hit(): void
    {
        $eid = (int) DB::table('engineers')->where('ses_id', $this->user(self::SES1)->ses_id)->value('id');
        DB::table('engineer_projects')->insert(['engineer_id' => $eid, 'title' => '架空の経歴', 'dbs' => 'PostgreSQL']);
        $cid = W::saveCase(['title' => '架空 シート', 'price' => 60, 'required_skills' => self::OR_ITEM, 'preferred_skills' => '',
            'description' => '架空', 'status' => 'open'], $this->user(self::SES1));
        $html = $this->as(self::SES1)->get("/engineers/$eid/sheet?case=$cid")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#class="chip hit">PostgreSQL<#', $html);
    }

    // 4つの立場：他社の一般担当者もその検索を開けない
    public function test_other_ses_staff_forbidden(): void
    {
        $cid = W::saveCase(['title' => '架空 立場', 'price' => 60, 'required_skills' => self::OR_ITEM, 'preferred_skills' => '',
            'description' => '架空', 'status' => 'open'], $this->user(self::SES1));
        $this->as(self::SES1)->post("/cases/$cid/search", [])->assertRedirect();
        $sid = (int) DB::table('case_searches')->where('case_id', $cid)->orderByDesc('id')->value('id');
        $staff = 'or-staff2@example.test';
        $this->completeProfile(W::createUser($staff, '架空 他社一般', 'ses', 'park1234', ['ses_id' => $this->user(self::SES2)->ses_id]));
        $this->as($staff)->get("/searches/$sid")->assertForbidden();
    }
}
