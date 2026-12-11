<?php

namespace Tests\Feature;

use App\Services\CaseParser;
use App\Services\Matcher;
use App\Services\Workflow as W;
use App\Support\CaseConfirm;
use App\Support\CaseReqs;
use App\Support\SkillCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.50.0（段階1）：必須を ① ② ③ に分けて取り込み、案件票に分けて出す（マッチングのルール M026。PLAN.md の T1〜T10）。
// 本文・名前はすべて架空。メールは @park.example
class V0500ReqsTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const EG1 = 'eg1@park.example';

    // 実例1（必須の見出しあり。②は言葉で拾えない文、③は本文の「できる方」と技術）
    private const RAW1 = "【案件名】Web サービスの機能追加\n【概要】自社 Web サービスの機能追加。AWS 上で動いています。顧客と直接やり取りできる方を希望します。\n【必須】\n・PHP での開発経験\n・ZZ架空の独自条件\n【尚可】\n・SQL\n・ZZ架空の尚可条件\n【単価】〜70万円";
    // 実例2（見出しの外の「必須」。「前提」の文は③）
    private const RAW2 = "■案件：基幹システムの PMO\n■内容：PMO として課題管理と会議の運営を担当。PowerPoint で資料を作れることが前提です。\n■スキル\n・ZZ架空の独自知識\n※ZZ架空の独自経験必須\n■場所：都内（一部リモート）";
    // 実例3（必須の見出しが無い）
    private const RAW3 = "【案件名】Java の保守\n【内容】Java と Spring Boot で作られた業務システムの保守。Oracle の SQL が書ける方。\n【期間】長期";

    protected function setUp(): void
    {
        parent::setUp();
        config(['park.case_ai_wip' => false]);
        SkillCatalog::sync();
        SkillCatalog::forget();
    }

    private function sesId(string $email): int
    {
        return (int) DB::table('users')->where('email', $email)->value('ses_id');
    }

    private function mkCase(array $over = []): object
    {
        $admin = DB::table('users')->where('email', self::ADMIN)->first();
        $id = W::saveCase($over + ['title' => 'M026 テスト案件', 'status' => 'open', 'price' => 60, 'source_ses_id' => $this->sesId(self::SES1)], $admin);
        return DB::table('cases')->find($id);
    }

    private function lines(?string $s): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $s)), fn ($x) => $x !== ''));
    }

    // T1・T4：必須が ①②③ に、尚可が別に入る。本文の技術（AWS）は尚可に足さない
    public function test_t1_import_sorts_required_into_three(): void
    {
        $p = CaseParser::parse(self::RAW1);
        $c = $this->lines($p['confirm_items']);
        $this->assertContains('［必須②］ZZ架空の独自条件', $c);
        $this->assertContains('［必須③］顧客と直接やり取りできる方を希望します', $c);
        $this->assertContains('［必須③］AWS 上で動いています', $c);
        $this->assertContains('［尚可］ZZ架空の尚可条件', $c);
        $this->assertStringContainsString('PHP', $p['required_skills']);
        $this->assertStringNotContainsString('AWS', $p['required_skills'].$p['preferred_skills'], '本文の技術は尚可に足さない');
        $this->assertStringContainsString('SQL', $p['preferred_skills']);
        $this->assertStringNotContainsString('70万円', $p['confirm_items'], '単価の行は③にしない');
    }

    // T2：見出しの外の「※…必須」は前の項目にくっつかず別の行（②）。「前提」の文は③
    public function test_t2_must_outside_and_premise(): void
    {
        $p = CaseParser::parse(self::RAW2);
        $c = $this->lines($p['confirm_items']);
        $this->assertContains('［必須②］ZZ架空の独自知識', $c);
        $this->assertContains('［必須②］ZZ架空の独自経験必須', $c);
        $this->assertContains('［必須③］PowerPoint で資料を作れることが前提です', $c);
        $this->assertStringNotContainsString('独自知識 ※', $p['required_lines'], '※の行は前の項目にくっつけない');
    }

    // T3：必須の見出しが無い案件は、③から拾える登録済みの技術で判定する（①が空）
    public function test_t3_without_required_uses_three_for_judging(): void
    {
        $p = CaseParser::parse(self::RAW3);
        $c = $this->lines($p['confirm_items']);
        $this->assertContains('［必須③］Oracle の SQL が書ける方', $c);
        $this->assertContains('［必須③］Java と Spring Boot で作られた業務システムの保守', $c);
        $this->assertStringContainsString('Java', $p['required_skills']);
        $this->assertSame('', $p['preferred_skills'], '本文の技術を尚可に足さない');
    }

    // 区分ごとの並びと、1行の件数の文
    public function test_groups_and_summary(): void
    {
        $c = (object) ['required_skills' => 'PHP', 'preferred_skills' => 'Docker', 'required_exp' => null, 'preferred_exp' => null,
            'confirm_items' => "［必須①］AIエンジニア\n［必須②］条件A\n［必須③］文B\n［必須③AI］文C\n［尚可］文D\n印なしE\n［必須］古い印F"];
        $g = CaseReqs::groups($c);
        $this->assertSame(['PHP'], $g['r1']);
        $this->assertSame(['AIエンジニア', '古い印F'], $g['r1x'], '古い［必須］は①として読む');
        $this->assertSame(['条件A'], $g['r2']);
        $this->assertSame(['文B', '文C'], $g['r3']);
        $this->assertSame(['文C'], $g['r3ai']);
        $this->assertSame(['Docker'], $g['pref']);
        $this->assertSame(['文D', '印なしE'], $g['prefText']);
        $this->assertSame('必須 ①3・②1・③2／尚可 3', CaseReqs::summary($g));
        $this->assertSame('req', CaseConfirm::side('［必須③AI］X'));
    }

    // T5：案件票（管理者・受注企業の SES）に ①②③ と尚可が小見出しで並ぶ。〔AI〕の印は直せる人だけ
    public function test_t5_card_shows_three_headings(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'preferred_skills' => 'Docker', 'raw_text' => null,
            'confirm_items' => "［必須②］ZZ架空の条件\n［必須③AI］ZZ架空の文"]);
        foreach ([self::ADMIN, self::SES1] as $email) {
            $this->as($email)->get("/cases/{$c->id}")->assertOk()
                ->assertSee('① 必須と書かれたスキル')->assertSee('② 必須と書かれた条件')->assertSee('③ 本文から読み取った必須')
                ->assertSee('ZZ架空の条件')->assertSee('ZZ架空の文')->assertSee('〔AI〕');
        }
        $blank = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null]);
        $this->as(self::ADMIN)->get("/cases/{$blank->id}")->assertOk()->assertSee('なし');
    }

    // T6：案件票の欄から保存。③の欄から消した文は②へ移せて、読み直しでも③に戻らない
    public function test_t6_form_moves_between_columns_and_keeps_dropped(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null]);
        $base = ['title' => $c->title, 'status' => 'open', '_reqs' => 1, 'required_skills' => 'PHP', 'preferred_skills' => "SQL\nZZ架空の尚可文", 'confirm_items' => 'その他の確認'];
        $s3 = '顧客と直接やり取りできる方を希望します';
        $this->as(self::SES1)->post("/cases/{$c->id}", $base + ['req2_items' => "ZZ架空の条件", 'req3_items' => $s3])->assertRedirect();
        $n = DB::table('cases')->find($c->id);
        $l = $this->lines($n->confirm_items);
        $this->assertContains('［必須②］ZZ架空の条件', $l);
        $this->assertContains('［必須③］'.$s3, $l);
        $this->assertContains('［尚可］ZZ架空の尚可文', $l);
        $this->assertContains('その他の確認', $l);
        $this->assertSame('SQL', $n->preferred_skills);
        $this->assertNull($n->reqs_sorted_at, '編集の保存では印を入れない（古い案件が park:case-reqs から漏れないように）');
        // ③の欄から消して、②の欄へ貼る
        $this->as(self::SES1)->post("/cases/{$c->id}", $base + ['req2_items' => "ZZ架空の条件\n".$s3, 'req3_items' => ''])->assertRedirect();
        $n = DB::table('cases')->find($c->id);
        $l = $this->lines($n->confirm_items);
        $this->assertContains('［必須②］'.$s3, $l);
        $this->assertNotContains('［必須③］'.$s3, $l);
        $this->assertContains($s3, $this->lines($n->req3_dropped));
        // 本文を変えて保存し直しても、外した文は③に戻らない
        $this->as(self::SES1)->post("/cases/{$c->id}", $base + ['raw_text' => "【必須】\n・PHP\n\n{$s3}。", 'req2_items' => "ZZ架空の条件\n".$s3, 'req3_items' => ''])->assertRedirect();
        $l = $this->lines(DB::table('cases')->find($c->id)->confirm_items);
        $this->assertNotContains('［必須③］'.$s3, $l);
    }

    // T7：振られた企業（受注企業ではない SES）は編集できない
    public function test_t7_other_company_cannot_edit(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null]);
        $other = DB::table('users')->where('role', 'ses')->where('ses_id', '!=', $this->sesId(self::SES1))->value('email');
        if (!$other) $this->markTestSkipped('別の企業の SES が無い');
        $this->as($other)->post("/cases/{$c->id}", ['title' => 'x', 'status' => 'open', '_reqs' => 1, 'required_skills' => 'Java'])->assertForbidden();
        $this->assertSame('PHP', DB::table('cases')->find($c->id)->required_skills);
    }

    // T9：park:case-reqs は、付けないと書き換えない。--apply で ①②③ に分け直し、人が書いた印なしの確認は残す
    public function test_t9_command_dry_run_then_apply(): void
    {
        $now = now_str();
        $id = (int) DB::table('cases')->insertGetId(['title' => '分け直し', 'status' => 'open', 'raw_text' => self::RAW1, 'required_skills' => 'PHP',
            'confirm_items' => '人が書いた確認', 'created_at' => $now, 'updated_at' => $now]);
        $before = DB::table('cases')->find($id);
        Artisan::call('park:case-reqs');
        $this->assertStringContainsString('分け直し', Artisan::output());
        $this->assertEquals($before, DB::table('cases')->find($id), '--apply が無いときは書き換えない');
        Artisan::call('park:case-reqs', ['--apply' => true]);
        $n = DB::table('cases')->find($id);
        $l = $this->lines($n->confirm_items);
        $this->assertContains('人が書いた確認', $l);
        $this->assertContains('［必須②］ZZ架空の独自条件', $l);
        $this->assertContains('［必須③］顧客と直接やり取りできる方を希望します', $l);
        $this->assertNotNull($n->reqs_sorted_at);
        $this->assertDatabaseHas('audit_log', ['action' => 'case-reqs']);
        // 分け直し済みの案件は、次からは対象にならない
        Artisan::call('park:case-reqs');
        $this->assertStringNotContainsString('分け直し', Artisan::output());
    }

    // T10：判定は①だけ。②③があっても点数は変わらない
    public function test_t10_two_and_three_do_not_change_score(): void
    {
        $a = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null, 'confirm_items' => "［必須②］ZZ架空の条件\n［必須③］ZZ架空の文"]);
        $b = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null]);
        $eid = $this->engId(self::EG1);
        $e = DB::table('engineers')->find($eid);
        $this->assertSame(Matcher::score($b, $e)['score'], Matcher::score($a, $e)['score']);
    }

    // 1：見出しの外の「必須」の文は、必須の行の言葉を含むだけでは捨てない
    public function test_review1_must_sentence_containing_required_word_is_kept(): void
    {
        $sec = CaseParser::ruleLines("【必須】\n・Java\n\nJava を使う案件で日本語ネイティブ必須です。");
        $this->assertContains('Java を使う案件で日本語ネイティブ必須です', $sec['required']);
    }

    // 2：「【案件概要】」「■募集背景：」の行を外さない。国籍などの文だけ、文の単位で外す
    public function test_review2_labels_match_exactly_and_contract_words_are_per_sentence(): void
    {
        $three = CaseParser::implied("【案件概要】顧客と直接やり取りできる方\n■募集背景：Java 経験者のみ\n日本国籍の方のみ。品質管理の進行ができる方");
        $this->assertContains('顧客と直接やり取りできる方', $three);
        $this->assertNotEmpty(array_filter($three, fn ($s) => str_contains($s, 'Java 経験者のみ')));
        $this->assertContains('品質管理の進行ができる方', $three,'同じ行の国籍の文だけ外し、ほかの文は残す');
        $this->assertEmpty(array_filter($three, fn ($s) => str_contains($s, '国籍')));
    }

    // 3：打ち消し・不問・前置きは必須にしない
    public function test_review3_negation_and_preface_are_not_required(): void
    {
        $p = CaseParser::parse("【概要】経験は必須ではありません。経験不問です。\n※必須項目は以下\n【単価】60万円");
        $this->assertStringNotContainsString('必須ではありません', (string) $p['confirm_items']);
        $this->assertStringNotContainsString('不問', (string) $p['confirm_items']);
        $this->assertStringNotContainsString('以下', (string) $p['confirm_items']);
        $this->assertSame([], CaseParser::mustOutside("【概要】経験は必須ではありません。\n※必須項目は以下"));
    }

    // 4：金額・社名などの文は②③に出さず、中の技術名だけを残す
    public function test_review4_sensitive_sentences_keep_only_tech_names(): void
    {
        $three = CaseParser::implied("【概要】単価は70万円で AWS の経験が必要です。\n【備考】株式会社テスト商事のシステムを Java で改修できる方");
        $this->assertContains('AWS', $three);
        $this->assertNotEmpty(array_filter($three, fn ($s) => str_contains($s, 'Java')));
        foreach ($three as $s) {
            $this->assertStringNotContainsString('万円', $s);
            $this->assertStringNotContainsString('株式会社', $s);
        }
        // 必須の見出しの下の、金額・社名の文は②に入れない
        $p = CaseParser::parse("【必須】\n・ZZ架空の独自条件（月額70万円）\n・ZZ架空の独自条件B");
        $this->assertStringNotContainsString('70万円', $p['confirm_items']);
        $this->assertStringContainsString('［必須②］ZZ架空の独自条件B', $p['confirm_items']);
        // 元請けの伏せ字は、案件を渡したときに外す
        $three = CaseParser::implied('【概要】ZZ商事のシステムで Java ができる方', [], [], [], (object) ['client_label' => 'ZZ商事']);
        $this->assertEmpty(array_filter($three, fn ($s) => str_contains($s, 'ZZ商事')));
    }

    // 5：メールの小見出し（②③）。M019 の決まった文は、登録に無い①と尚可だけ
    public function test_review7_text_lines_use_subheadings_for_two_and_three(): void
    {
        $rows = CaseConfirm::textLines(['［必須①］AIエンジニア', '［必須②］条件A', '［必須③］文B', '［尚可］Hotwire'], 'CA-000008');
        $text = implode("\n", $rows);
        $this->assertSame(1, substr_count($text, '必須項目として以下が設定されていますが'), '決まった文は①のぶんだけ');
        $this->assertStringContainsString(CaseReqs::MAIL_H2."\n・条件A", $text);
        $this->assertStringContainsString(CaseReqs::MAIL_H3."\n・文B", $text);
        $this->assertStringContainsString('尚可項目として以下が設定されていますが', $text);
        $this->assertSame(1, substr_count($text, CaseConfirm::NOTE));
    }

    // 8：取り込みの画面で消した③は、外した文として残る
    public function test_review8_import_removed_three_goes_to_dropped(): void
    {
        $raw = "【必須】\n・PHP\n\n顧客と直接やり取りできる方を希望します。";
        $this->as(self::SES1)->post('/cases', ['title' => '取り込みで消す', 'status' => 'open', 'raw_text' => $raw, '_reqs' => 1, 'required_skills' => 'PHP',
            'req2_items' => '', 'req3_items' => '', 'preferred_skills' => '', 'confirm_items' => '', 'source_ses_id' => $this->sesId(self::SES1)])->assertRedirect();
        $n = DB::table('cases')->orderByDesc('id')->first();
        $this->assertStringNotContainsString('［必須③］', (string) $n->confirm_items);
        $this->assertContains('顧客と直接やり取りできる方を希望します', $this->lines($n->req3_dropped));
        $this->assertNotNull($n->reqs_sorted_at, '新しい取り込みには印を入れる');
    }

    // 9：AI の結果を使うときも、人が直した②③・その他の確認は残る
    public function test_review9_ai_apply_keeps_two_three_and_other(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null, 'confirm_items' => "［必須②］ZZ架空の条件\n［必須③AI］ZZ架空の文\n人が足した確認"]);
        \App\Services\CaseAi::apply($c, ['req' => [['text' => 'PHP での開発経験', 'mark' => 'ok', 'from' => null]], 'pref' => []], true);
        $l = $this->lines(DB::table('cases')->find($c->id)->confirm_items);
        foreach (['［必須②］ZZ架空の条件', '［必須③AI］ZZ架空の文', '人が足した確認'] as $x) $this->assertContains($x, $l);
    }

    // 10：見出しと同じ行の「※…」・節の1行目の「※…」を捨てない
    public function test_review10_notes_are_not_lost(): void
    {
        $out = CaseParser::outsideLines("【必須】※Java 経験者のみ\n・PHP");
        $this->assertNotEmpty(array_filter($out, fn ($s) => str_contains($s, 'Java 経験者のみ')));
    }

    // 11：judgedBy3 は、②があっても・どちらか項目でも見分ける
    public function test_review11_judged_by_three(): void
    {
        $c = (object) ['required_skills' => 'Java または Python', 'required_exp' => null, 'required_lines' => 'ZZ架空の独自条件', 'confirm_items' => "［必須②］ZZ架空の独自条件\n［必須③］Python と SQL の経験が必要です"];
        $this->assertTrue(CaseReqs::judgedBy3($c, CaseReqs::groups($c)));
        $c->required_lines = "Java での開発経験";
        $this->assertFalse(CaseReqs::judgedBy3($c, CaseReqs::groups($c)));
    }

    // 14：エンジニアの案件の画面（T5）と〔AI〕・元の文が出ないこと（T8）、空の原文
    public function test_t8_engineer_sees_headings_but_not_ai_tag_or_original_lines(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null, 'confirm_items' => "［必須①］ZZ架空の技術\n［必須②］ZZ架空の条件\n［必須③AI］ZZ架空の文"]);
        DB::table('cases')->where('id', $c->id)->update(['required_lines' => 'ZZ元の文の行']);
        $eid = $this->engId(self::EG1);
        DB::table('case_offers')->insert(['case_id' => $c->id, 'engineer_id' => $eid, 'sent_at' => now(), 'status' => 'sent']);
        $this->as(self::EG1)->get("/cases/{$c->id}")->assertOk()
            ->assertSee('① 必須と書かれたスキル')->assertSee('② 必須と書かれた条件')->assertSee('③ 本文から読み取った必須')
            ->assertSee('ZZ架空の条件')->assertSee('ZZ架空の文')->assertSee('下の「ご確認ください」へ', false)
            ->assertDontSee('〔AI〕')->assertDontSee('ZZ元の文の行');
    }

    public function test_empty_raw_text_and_all_three_removed(): void
    {
        $p = CaseParser::parse('');
        $this->assertSame('', (string) $p['confirm_items']);
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null, 'confirm_items' => "［必須③］ZZ架空の文A\n［必須③］ZZ架空の文B"]);
        $this->as(self::SES1)->post("/cases/{$c->id}", ['title' => $c->title, 'status' => 'open', '_reqs' => 1, 'required_skills' => 'PHP', 'req2_items' => '', 'req3_items' => '', 'preferred_skills' => '', 'confirm_items' => ''])->assertRedirect();
        $n = DB::table('cases')->find($c->id);
        $this->assertNull($n->confirm_items);
        $this->assertSame(['ZZ架空の文A', 'ZZ架空の文B'], $this->lines($n->req3_dropped));
    }

    public function test_migration_adds_columns(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('cases', ['req3_dropped', 'reqs_sorted_at']));
    }
}
