<?php

namespace Tests\Feature;

use App\Services\CaseAi;
use App\Services\CaseMail;
use App\Services\CaseSearch as CS;
use App\Services\Matcher;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use App\Support\CaseConfirm;
use App\Support\CaseKeywords;
use App\Support\SkillCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.38.3：スキル登録に該当する項目が無い必須・尚可は、「エンジニアに確認」に入れる（マッチングのルール M019。PLAN.md の A1〜A14・T1〜T11）。
// 名前・メールはすべて架空（@park.example）
class V0383UnregisteredConfirmTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const EG1 = 'eg1@park.example';
    private const LINES = ['AI開発支援ツールの活用経験', '生成AIを活用した開発経験', '技術リーダー/案件推進経験', 'PHPでの開発経験'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['park.case_ai_wip' => false]);
        SkillCatalog::sync();
        SkillCatalog::forget();
        // 使えるエンジニア（EG1）を、検索の対象になりうる形にそろえる（本登録済み・停止なし・休止でない・参加中の SES）
        $eid = $this->engId(self::EG1);
        DB::table('engineers')->where('id', $eid)->update(['registered_at' => now_str(), 'suspended_at' => null, 'status' => 'available']);
        DB::table('ses_companies')->where('id', DB::table('engineers')->where('id', $eid)->value('ses_id'))->update(['status' => 'active']);
        $this->cleanEg($eid);
    }

    private function sesId(string $email): int
    {
        return (int) DB::table('users')->where('email', $email)->value('ses_id');
    }

    // EG1 が「その他」に名前を登録した形にする（$section は、マッチングに使う節か使わない節）
    private function registerOther(string $name, string $section = 'pm'): void
    {
        DB::table('engineer_skill_checks')->insert(['engineer_id' => $this->engId(self::EG1), 'section' => $section, 'parent' => '開発手法', 'item' => 'その他', 'other_text' => $name,
            'years_min' => null, 'source' => 'form', 'created_at' => now_str(), 'updated_at' => now_str()]);
    }

    // 案件を登録する（受注 SES の担当者）
    private function register(array $over = []): object
    {
        $form = $over + ['title' => 'M019 テスト案件', 'status' => 'open', 'source_ses_id' => $this->sesId(self::SES1), 'price' => 60];
        $this->as(self::SES1)->post('/cases', $form)->assertRedirect();
        return DB::table('cases')->orderByDesc('id')->first();
    }

    private function mkCase(array $over = []): object
    {
        $admin = DB::table('users')->where('email', self::ADMIN)->first();
        $id = W::saveCase($over + ['title' => 'M019 直接の案件', 'status' => 'open', 'price' => 60, 'source_ses_id' => $this->sesId(self::SES1)], $admin);
        return DB::table('cases')->find($id);
    }

    private function confirmLines(object $c): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $c->confirm_items))));
    }

    // T1（A1・A3）：スキル登録に該当する項目が有るか
    public function test_t1_registrable(): void
    {
        foreach (['AIエンジニア', '生成AI', 'テックリード', 'AI', 'Hotwire'] as $n) $this->assertFalse(SkillChecks::registrable($n), $n);
        foreach (['PHP', 'Postgres', 'PMO', 'PMO または マネジメント'] as $n) $this->assertTrue(SkillChecks::registrable($n), $n);
    }

    // T1b：「その他」の名前は、検索の対象になりうるエンジニアのものだけ数える。経歴だけでは数えない
    public function test_t1b_other_names_count_only_for_possible_targets(): void
    {
        $eid = $this->engId(self::EG1);
        $this->assertFalse(SkillChecks::registrable('Hotwire'));
        $this->registerOther('Hotwire');
        $this->assertTrue(SkillChecks::registrable('Hotwire'));
        // 対象にならない人の「その他」は数えない
        $ses = (int) DB::table('engineers')->where('id', $eid)->value('ses_id');
        foreach ([['registered_at', null], ['suspended_at', now_str()], ['status', 'left'], ['status', 'unavailable']] as [$col, $val]) {
            DB::table('engineers')->where('id', $eid)->update([$col => $val]);
            $this->assertFalse(SkillChecks::registrable('Hotwire'), "$col=".var_export($val, true));
            DB::table('engineers')->where('id', $eid)->update(['registered_at' => now_str(), 'suspended_at' => null, 'status' => 'available']);
        }
        DB::table('ses_companies')->where('id', $ses)->update(['status' => 'pending']);
        $this->assertFalse(SkillChecks::registrable('Hotwire'), '参加中でない SES');
        DB::table('ses_companies')->where('id', $ses)->update(['status' => 'active']);
        // マッチングに使わない節（業界）の行は数えない
        DB::table('engineer_skill_checks')->where('engineer_id', $eid)->delete();
        $this->registerOther('Hotwire', 'industry');
        $this->assertFalse(SkillChecks::registrable('Hotwire'));
        // 経歴だけにある技術は数えない
        DB::table('engineer_skill_checks')->where('engineer_id', $eid)->delete();
        $this->makeProject($eid, ['tech' => 'Hotwire']);
        $this->assertFalse(SkillChecks::registrable('Hotwire'));
    }

    // T2（A2）：CA-000008 と同じ行から、3つが「エンジニアに確認」（必須）に入る
    public function test_t2_split_moves_unregistered_to_confirm(): void
    {
        $k = CaseKeywords::split(self::LINES, ['Hotwire']);
        $this->assertSame(['PHP'], $k['required_skills']);
        $this->assertContains('AI 活用', $k['required_exp']);
        foreach (['AIエンジニア', '生成AI', 'テックリード'] as $n) $this->assertContains(CaseConfirm::mark('req', $n), $k['confirm'], $n);
        $this->assertContains(CaseConfirm::mark('pref', 'Hotwire'), $k['confirm']);
        $this->assertSame([], $k['preferred_skills']);
        // 使えるエンジニアが「その他」に登録していれば、残る
        $this->registerOther('Hotwire');
        $k = CaseKeywords::split(self::LINES, ['Hotwire']);
        $this->assertSame(['Hotwire'], $k['preferred_skills']);
        $this->assertNotContains(CaseConfirm::mark('pref', 'Hotwire'), $k['confirm']);
    }

    // T3（A9・A12・A13）：登録・編集。重ならない。あとで登録されても自動では戻らない
    public function test_t3_save_and_edit(): void
    {
        $c = $this->register(['required_skills' => 'PHP、AIエンジニア、生成AI', 'confirm_items' => '生成AI']);
        $this->assertSame('PHP', $c->required_skills);
        $this->assertSame(['［必須①］生成AI', '［必須①］AIエンジニア'], $this->confirmLines($c), '同じ名前の印なしの行は、印つきに置き換わる（L1）');
        $this->registerOther('AIエンジニア');
        $form = ['title' => $c->title, 'status' => 'open', 'required_skills' => $c->required_skills, 'confirm_items' => $c->confirm_items];
        $this->as(self::SES1)->post("/cases/{$c->id}", $form)->assertRedirect();
        $n = DB::table('cases')->find($c->id);
        $this->assertSame('PHP', $n->required_skills, '自動では戻らない');
        $this->assertContains('［必須①］AIエンジニア', $this->confirmLines($n));
        $this->as(self::SES1)->post("/cases/{$c->id}", ['required_skills' => 'PHP、AIエンジニア'] + $form)->assertRedirect();
        $n = DB::table('cases')->find($c->id);
        $this->assertContains('AIエンジニア', skill_items($n->required_skills), '欄に書き直すと、判定し直す');
        $this->assertNotContains('［必須①］AIエンジニア', $this->confirmLines($n), '必須に戻した名前は、印つきの行から外す');
    }

    // T4（A9）：取り込み
    public function test_t4_import(): void
    {
        $raw = "【案件名】取り込み\n【必須】\n・生成AIを活用した開発経験\n【概要】生成AI を使います";
        $html = $this->as(self::SES1)->post('/cases/import', ['raw_text' => $raw])->assertOk()->getContent();
        preg_match('#<textarea name="req2_items"[^>]*>(.*?)</textarea>#s', $html, $m1);
        preg_match('#<textarea name="required_skills"[^>]*>(.*?)</textarea>#s', $html, $m2);
        // v0.50.0：スキル登録に項目が無い①は、①の欄に並ぶ（保存すると［必須①］の印つきの行になる）。②の欄には入らない
        $this->assertStringContainsString('生成AI', $m2[1] ?? '');
        $this->assertStringNotContainsString('生成AI', $m1[1] ?? '');
    }

    // T5（A9）：AI の自動の差し替えは、今の「エンジニアに確認」を消さずに足す。人が押したときは置き換える
    public function test_t5_ai_apply(): void
    {
        $c = $this->register(['required_skills' => 'PHP', 'confirm_items' => '社員相当としての活躍']);
        $row = fn ($t) => ['text' => $t, 'mark' => 'ok', 'from' => null];
        $cmp = ['req' => [$row('AI開発支援ツールの活用経験')], 'pref' => []];
        CaseAi::apply($c, $cmp, false);
        $n = DB::table('cases')->find($c->id);
        $this->assertSame(['社員相当としての活躍', '［必須①］AIエンジニア'], $this->confirmLines($n));
        CaseAi::apply($n, $cmp, true);
        $this->assertSame(['社員相当としての活躍', '［必須①］AIエンジニア'], $this->confirmLines(DB::table('cases')->find($c->id)), '人が書いた印なしの確認は、AI の結果を使っても残る');
    }

    // T6（A4）：「エンジニアに確認」の印つきの行は、点数・合否に使わない
    public function test_t6_not_used_for_score(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'confirm_items' => '［必須］生成AI']);
        $eid = $this->engId(self::EG1);
        \App\Services\SkillChecks::saveFromNames($eid, [['PHP', 'lang', 12]], 'seed');
        $s = Matcher::score($c, DB::table('engineers')->find($eid));
        $this->assertSame([], array_filter($s['missing'], fn ($x) => str_starts_with($x, '必須')));
        $this->assertNotEmpty(array_filter($s['reasons'], fn ($x) => str_starts_with($x, '必須 PHP')));
        $j = CS::judge(CS::activeItems(CS::conditions($c, null)), \App\Services\Matcher::skillIndex($eid), []);
        $this->assertSame([1, 1], [$j['h'], $j['n']]);
        $this->assertTrue(CS::passes($j['h'], $j['n']));
    }

    // T7（A5・A8）：文の形
    public function test_t7_confirm_block_text(): void
    {
        $b = CS::confirmBlock(['［必須］AIエンジニア', '［必須］生成AI', '［必須］テックリード'], false, 'CA-000008');
        $five = "今回の案件CA-000008 では必須項目として以下が設定されていますが、スキル登録項目に該当する項目が無かったため、ご確認の上応募のご判断をお願いいたします。\n"
            ."・AIエンジニア\n・生成AI\n・テックリード\n※不明箇所に関してはSES・担当者へお問い合わせください。";
        $this->assertStringContainsString("■ご確認ください（必ずご返信ください）\n".$five, $b);
        $this->assertStringEndsWith('上の項目について、このメールへの返信で必ずお答えください（お答えがないと、ご提案を進められません）。', $b);
        $this->assertStringNotContainsString('［必須］', $b);
        // v0.42.2（M023）必須の節 → 任意の節（尚可 → ※ → M011）。※ は1回だけ
        $b = CS::confirmBlock(['技術的知見を有している人材', '［尚可］Hotwire', '［必須］生成AI'], false, 'CA-000008');
        $this->assertSame(1, substr_count($b, '※不明箇所'));
        $order = ['■ご確認ください（必ずご返信ください）', '必須項目として', '・生成AI', '必ずお答えください', '■あればアピールしてください（任意）', '尚可項目として', '・Hotwire', '※不明箇所', '次の点についても、ご確認ください。', '・技術的知見を有している人材'];
        $last = -1;
        foreach ($order as $part) {
            $pos = mb_strpos($b, $part);
            $this->assertNotFalse($pos, $part);
            $this->assertGreaterThan($last, $pos, $part);
            $last = $pos;
        }
        // M011 だけなら、任意の節だけ（返事が必須の一文は出ない）
        $b = CS::confirmBlock(['技術的知見を有している人材'], false, 'CA-000008');
        $this->assertSame("■あればアピールしてください（任意）
・技術的知見を有している人材", $b);
        // 案件 ID が空なら「今回の案件では」
        $this->assertStringContainsString('今回の案件では必須項目として', CS::confirmBlock(['［必須］生成AI'], false, null));
    }

    // T8（A5・A6・A7）：案内メールと画面（エンジニア・返事のリンク）
    public function test_t8_mail_and_screens(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP、AIエンジニア、生成AI', 'raw_text' => null]);
        $this->assertSame('PHP', $c->required_skills);
        $ses = DB::table('users')->where('email', self::SES1)->first();
        $eid = $this->engId(self::EG1);
        $names = $this->confirmLines($c);
        $block = CS::confirmBlock($names, false, $c->code);
        $label = $c->code ? "今回の案件{$c->code} では必須項目として" : '今回の案件では必須項目として';
        $this->assertStringContainsString($label, $block);
        CaseMail::send($ses, $c, [$eid => ['subject' => '【案件のご案内】テスト', 'body' => "{$block}\n", 'confirm' => $names]], CS::MODE);
        $m = DB::table('case_mails')->where('case_id', $c->id)->first();
        $this->assertSame(implode("\n", $names), $m->confirm_items);
        $this->assertStringContainsString($label, (string) DB::table('mail_outbox')->orderByDesc('id')->value('body'));
        // 返事のリンク：文が出て、ひとこと空では記録されない
        $this->get("/r/{$m->token}/interested")->assertOk()->assertSee($label)->assertSee('※不明箇所に関してはSES・担当者へお問い合わせください。');
        $this->post("/r/{$m->token}", ['answer' => 'interested', 'note' => ''])->assertSessionHasErrors('confirm_ans.0'); // v0.40.0 確認事項は、フォームの回答の欄で答える
        $this->assertSame('none', DB::table('case_mails')->where('id', $m->id)->value('reply'));
        // エンジニア・管理者の案件の画面
        $this->as(self::EG1)->get("/cases/{$c->id}")->assertOk()->assertSee($label)->assertSee('※不明箇所に関してはSES・担当者へお問い合わせください。')->assertDontSee('［必須］');
        $this->as(self::ADMIN)->get("/cases/{$c->id}")->assertOk()->assertDontSee($label)->assertSee('AIエンジニア')->assertSee('生成AI')->assertDontSee('［必須］'); // v0.43.2 必須の欄にまとめる
    }

    // T9（A10）：検索画面で足した、該当の無い技術は「エンジニアに確認」に入る。保存済みの検索も移る
    public function test_t9_search_conditions(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null]);
        $this->as(self::SES1)->post("/cases/{$c->id}/keywords", ['kw' => 1, 'add_req' => '生成AI'])->assertRedirect();
        $s = DB::table('case_searches')->where('case_id', $c->id)->first();
        $cond = json_decode($s->conditions, true);
        $this->assertSame([], array_values(array_filter($cond['req'], fn ($it) => $it['name'] === '生成AI')));
        $moved = array_values(array_filter($cond['confirm'], fn ($it) => $it['name'] === '［必須①］生成AI'));
        $this->assertCount(1, $moved);
        $this->assertSame(['added', true], [$moved[0]['src'], $moved[0]['on']]);
        // 保存済みの検索の、手で足した必須（該当の無いもの）
        $cond['req'][] = ['name' => 'テックリード', 'kind' => 'skill', 'src' => 'added', 'on' => true];
        DB::table('case_searches')->where('id', $s->id)->update(['conditions' => json_encode($cond, JSON_UNESCAPED_UNICODE)]);
        $s = DB::table('case_searches')->find($s->id);
        $new = CS::conditions($c, $s);
        $this->assertSame([], array_values(array_filter($new['req'], fn ($it) => $it['name'] === 'テックリード')));
        $this->assertContains('［必須①］テックリード', array_column($new['confirm'], 'name'));
        // 開いただけでは、一覧の並びは変わらない
        $before = DB::table('case_search_members')->where('search_id', $s->id)->orderBy('id')->get()->all();
        $this->as(self::SES1)->get("/cases/{$c->id}")->assertOk();
        $this->assertEquals($before, DB::table('case_search_members')->where('search_id', $s->id)->orderBy('id')->get()->all());
    }

    // T10（A11・A13）：既存の案件の読み直し
    public function test_t10_command(): void
    {
        $now = now_str();
        $mk = fn (string $title, string $status, ?string $req) => (int) DB::table('cases')->insertGetId(['title' => $title, 'status' => $status, 'required_skills' => $req,
            'created_at' => $now, 'updated_at' => $now]);
        $a = $mk('読み直し A', 'open', 'PHP、AIエンジニア');
        $b = $mk('読み直し B', 'open', 'AIエンジニア、生成AI');
        $closed = $mk('読み直し 終了', 'closed', '生成AI');
        $before = DB::table('cases')->orderBy('id')->get()->all();
        Artisan::call('park:case-keywords', ['--unregistered' => true]);
        $out = Artisan::output();
        $this->assertStringContainsString('対象 2 件', $out);
        $this->assertStringContainsString('必須が0項目', $out);
        $this->assertStringContainsString('読み直し A', $out);
        $this->assertStringNotContainsString('読み直し 終了', $out);
        $this->assertEquals($before, DB::table('cases')->orderBy('id')->get()->all(), '--apply が無いときは書き換えない');
        Artisan::call('park:case-keywords', ['--unregistered' => true, '--apply' => true]);
        $na = DB::table('cases')->find($a);
        $this->assertSame('PHP', $na->required_skills);
        $this->assertSame('［必須①］AIエンジニア', $na->confirm_items);
        $nb = DB::table('cases')->find($b);
        $this->assertNull($nb->required_skills);
        $this->assertSame("［必須①］AIエンジニア\n［必須①］生成AI", $nb->confirm_items);
        $this->assertSame('生成AI', DB::table('cases')->find($closed)->required_skills);
        $this->assertSame(2, DB::table('audit_log')->where('action', 'case-keywords-unregistered')->count());
        Artisan::call('park:case-keywords', ['--unregistered' => true]);
        $this->assertStringContainsString('対象 0 件', Artisan::output());
        Artisan::call('park:case-keywords', ['--unregistered' => true, '--id' => $closed]);
        $this->assertStringContainsString('対象 1 件', Artisan::output());
        // あとで「その他」に登録されたら、読み直しで必須に戻る
        $this->registerOther('生成AI');
        Artisan::call('park:case-keywords', ['--unregistered' => true, '--apply' => true]);
        $this->assertStringContainsString('必須・尚可に戻す：生成AI', Artisan::output());
        $nb = DB::table('cases')->find($b);
        $this->assertSame('生成AI', $nb->required_skills);
        $this->assertSame('［必須①］AIエンジニア', $nb->confirm_items);
    }

    // T11（A5）：案件の画面の案内（CaseMail::render）
    public function test_t11_case_mail_render(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP、生成AI', 'raw_text' => null]);
        $e = (object) ['nickname' => 'テスト', 'name' => 'テスト 太郎', 'initials' => 'T.T'];
        $body = CaseMail::render(CaseMail::defaultBody(), $c, $e, ['reasons' => []], true, '送り主');
        $this->assertStringContainsString('■ご確認ください：', $body);
        $this->assertStringContainsString('必須項目として以下が設定されていますが', $body);
        $this->assertStringContainsString('・生成AI', $body);
        $this->assertStringNotContainsString('［必須］', $body);
    }

    // ---------- M020：案内メールに、その人がマッチしなかった必須の項目を示す ----------

    private function judgeRow(array $reqNames, array $have, int $eid): array
    {
        $items = ['req' => array_map(fn ($n) => ['name' => $n, 'kind' => 'skill'], $reqNames), 'pref' => [], 'confirm' => []];
        $idx = [];
        foreach ($have as $h) $idx[norm_skill($h)] = ['name' => $h, 'years' => null, 'rank' => 1, 'fromProject' => false];
        return ['e' => (object) ['id' => $eid, 'nickname' => 'テスト', 'name' => 'テスト 太郎', 'initials' => 'T.T'], 'j' => CS::judge($items, $idx, []), 'member' => (object) ['message' => null]];
    }

    public function test_m020_required_check_text(): void
    {
        $this->assertSame('', CaseConfirm::requiredCheck([], 'http://x'));
        $t = CaseConfirm::requiredCheck(['Java', 'Java', '生成AI'], 'http://x/skills', ['［必須］生成AI']);
        $this->assertSame("以下の項目も必須になっています。\nご確認の上、項目にチェックが抜けていた場合は追加をお願いします。\n・Java\nスキル登録の画面：http://x/skills", $t);
    }

    public function test_m020_proper_mail_shows_only_missing_required(): void
    {
        $eid = $this->engId(self::EG1);
        $tpl = "{呼び名} さん\n\n■必須：x\n\n{必須の確認}\n\n■あなたに合う点：{合う点}\n\n{個別メッセージ}\n\nおわり";
        $out = CS::renderProper($tpl, $this->judgeRow(['PHP', 'Java'], ['PHP'], $eid));
        $this->assertStringContainsString("以下の項目も必須になっています。\nご確認の上、項目にチェックが抜けていた場合は追加をお願いします。\n・Java", $out);
        $this->assertStringNotContainsString('・PHP', $out);
        $this->assertStringContainsString(url("/engineers/{$eid}/skills"), $out);
        // 全部マッチした人には、節ごと出ない（空行も残らない）
        $all = CS::renderProper($tpl, $this->judgeRow(['PHP', 'Java'], ['PHP', 'Java'], $eid));
        $this->assertStringNotContainsString('以下の項目も必須', $all);
        $this->assertStringNotContainsString('{必須の確認}', $all);
        $this->assertStringNotContainsString("\n\n\n", $all);
        // 返事は必須にしない：「エンジニアに確認」の節（返事が必須）とは別の節
        $this->assertStringContainsString('{必須の確認}', CS::defaultBody());
        $this->assertStringNotContainsString('必ずお答えください', $out);
    }

    public function test_m020_case_page_mail(): void
    {
        // 案件の画面の案内（CaseMail::render）：score の missing の必須だけ。M019 の項目（印つき）は重ねない
        $c = $this->mkCase(['required_skills' => 'PHP、生成AI', 'raw_text' => null]);
        $e = (object) ['id' => $this->engId(self::EG1), 'nickname' => 'テスト', 'name' => 'テスト 太郎', 'initials' => 'T.T'];
        $body = CaseMail::render(CaseMail::defaultBody(), $c, $e, ['reasons' => [], 'missing' => ['必須 Java', '必須 生成AI']], true, '送り主');
        $this->assertStringContainsString('以下の項目も必須になっています。', $body);
        $this->assertStringContainsString('・Java', $body);
        $this->assertSame(1, substr_count($body, '・生成AI'), '生成AI は「エンジニアに確認」の1か所だけ');
        $none = CaseMail::render(CaseMail::defaultBody(), $c, $e, ['reasons' => [], 'missing' => []], true, '送り主');
        $this->assertStringNotContainsString('以下の項目も必須', $none);
        $this->assertStringNotContainsString('{必須の確認}', $none);
    }

    public function test_m020_staff_mail_is_split_by_engineer(): void
    {
        $a = $this->engId(self::EG1);
        $b = (int) DB::table('engineers')->where('id', '<>', $a)->value('id');
        DB::table('engineers')->where('id', $a)->update(['initials' => 'A.A']);
        DB::table('engineers')->where('id', $b)->update(['initials' => 'B.B']);
        $user = DB::table('users')->where('email', self::SES1)->first();
        $tpl = "{宛名} 様\n{依頼するエンジニア}\n\n{必須の確認}\n\nおわり";
        $out = CS::renderStaff($tpl, $user, [$a, $b], [$a => ['Java', '生成AI'], $b => []]);
        $this->assertStringContainsString("【A.A】\n以下の項目も必須になっています。", $out);
        $this->assertStringContainsString('・Java', $out);
        $this->assertStringNotContainsString('【B.B】', $out);
        $this->assertStringContainsString(url("/engineers/{$a}/skills"), $out);
        $this->assertStringNotContainsString('以下の項目も必須', CS::renderStaff($tpl, $user, [$a, $b], []));
    }

    // ---------- レビューの指摘（H1・H2a・H2b・H2c・M1・M2） ----------

    private function sesUser(): object
    {
        return DB::table('users')->where('email', self::SES1)->first();
    }

    // H1：必須の技術が全部「エンジニアに確認」へ移った案件で、本文の技術を必須にしない
    public function test_h1_detected_does_not_become_required_when_all_moved(): void
    {
        $r = \App\Services\CaseParser::finishSkills(['生成AIを活用した開発経験'], [], "生成AIを活用した開発経験\nPHP と Docker を使います");
        $this->assertSame('', $r['required_skills'], '本文の PHP・Docker を必須にしない');
        $this->assertStringContainsString('［必須①］生成AI', $r['confirm_items']);
        // 必須が元から空の案件は、今までどおり本文の技術を必須にする
        $r = \App\Services\CaseParser::finishSkills([], [], 'PHP を使います');
        $this->assertStringContainsString('PHP', $r['required_skills']);
    }

    // H2a：本文に {必須の確認} が無くても、節が空でなければ自動で足す（「■あなたに合う点」の前、無ければ末尾）。追加の宛先には出さない
    public function test_h2a_slot_is_added_automatically(): void
    {
        $eid = $this->engId(self::EG1);
        $row = $this->judgeRow(['PHP', 'Java'], ['PHP'], $eid);
        $out = CS::renderProper("{呼び名} さん\n\n■あなたに合う点：{合う点}\n\nおわり", $row);
        $this->assertLessThan(mb_strpos($out, '■あなたに合う点'), mb_strpos($out, '以下の項目も必須になっています。'));
        $out = CS::renderProper("{呼び名} さん\n\nおわり", $row);
        $this->assertGreaterThan(mb_strpos($out, 'おわり'), mb_strpos($out, '以下の項目も必須になっています。'));
        $this->assertStringContainsString('以下の項目も必須になっています。', CS::renderStaff("{宛名} 様\nおわり", $this->sesUser(), [$eid], [$eid => ['Java']]));
        $c = $this->mkCase(['required_skills' => 'PHP', 'raw_text' => null]);
        $e = (object) ['id' => $eid, 'nickname' => 'テスト', 'name' => 'テスト 太郎', 'initials' => 'T.T'];
        $m = CaseMail::render("{呼び名} さん\nおわり", $c, $e, ['reasons' => [], 'missing' => ['必須 Java']], true, '送り主');
        $this->assertStringContainsString('・Java', $m);
        $x = CS::extraBody($this->sesUser(), $c, (object) ['conditions' => '{}'], (object) ['name' => '宛先'], null, "{呼び名} さん\n{必須の確認}\nおわり");
        $this->assertStringNotContainsString('必須の確認', $x['body']);
        $this->assertStringNotContainsString('以下の項目も必須', $x['body']);
    }

    // H2b：配信（Workflow::distribute）の案内にも、エンジニアに確認（M019）と必須の確認（M020）の節を入れる
    public function test_h2b_distribute_notice_has_both_sections(): void
    {
        $eid = $this->engId(self::EG1);
        $c = $this->mkCase(['required_skills' => 'PHP、生成AI、Kubernetes', 'raw_text' => null]);
        $admin = DB::table('users')->where('email', self::ADMIN)->first();
        W::distribute($c->id, [$eid], $admin);
        $body = (string) DB::table('app_notifications')->where('title', 'like', 'あなたに合う案件が届きました%')->orderByDesc('id')->value('body');
        $this->assertStringContainsString('必須項目として以下が設定されていますが', $body);
        $this->assertStringContainsString('・生成AI', $body);
        $this->assertStringContainsString('以下の項目も必須になっています。', $body);
        $this->assertStringContainsString('・Kubernetes', $body);
    }

    // H2c：経歴だけでマッチした必須も M020 に出す（点数・合否は今のまま）
    public function test_h2c_project_only_match_is_listed(): void
    {
        $eid = $this->engId(self::EG1);
        $this->makeProject($eid, ['tech' => 'Kubernetes']);
        $c = $this->mkCase(['required_skills' => 'PHP、Kubernetes', 'raw_text' => null]);
        $s = Matcher::score($c, DB::table('engineers')->find($eid));
        $this->assertContains('Kubernetes', $s['noCheck']);
        $this->assertNotContains('必須 Kubernetes', $s['missing'], '経歴のマッチは、足りない点には数えない');
        $j = CS::judge(CS::activeItems(CS::conditions($c, null)), Matcher::skillIndex($eid), []);
        $this->assertContains('Kubernetes', CS::missingReq(['j' => $j]));
    }

    // M1：他社の担当者あての雛形にも、エンジニアに確認（M019）の節を入れる
    public function test_m1_staff_template_has_confirm_section(): void
    {
        $c = $this->mkCase(['required_skills' => 'PHP、生成AI', 'raw_text' => null]);
        $s = (object) ['conditions' => json_encode(CS::conditions($c, null), JSON_UNESCAPED_UNICODE), 'message_all' => null];
        $t = CS::staffTemplate($this->sesUser(), $c, $s);
        $this->assertStringContainsString('必須項目として以下が設定されていますが', $t);
        $this->assertStringContainsString('・生成AI', $t);
        $this->assertStringNotContainsString('必ずお答えください', $t);
    }

    // M2：どちらか項目の中に登録できない技術があれば、項目は残し、その技術を「エンジニアに確認」に添える
    public function test_m2_alternative_with_unregistered_member(): void
    {
        $k = CaseKeywords::sortOut(['PHP または AIエンジニア'], []);
        $this->assertSame(['PHP または AIエンジニア'], $k['req']);
        $this->assertSame(['［必須①］AIエンジニア（「PHP または AIエンジニア」のうち、スキル登録に項目が無いもの）'], $k['confirm']);
        $k = CaseKeywords::sortOut(['AIエンジニア または 生成AI'], []);
        $this->assertSame([], $k['req']);
        $this->assertSame(['［必須①］AIエンジニア または 生成AI'], $k['confirm']);
    }

    // 印の文字の扱い（CaseConfirm）
    public function test_case_confirm_helpers(): void
    {
        $this->assertSame('［必須①］X', CaseConfirm::mark('req', 'X')); // v0.50.0 ①②③の印。古い［必須］は①として読む
        $this->assertSame('［必須②］X', CaseConfirm::mark('req', 'X', '2'));
        $this->assertSame('［必須③AI］X', CaseConfirm::mark('req', 'X', '3ai'));
        $this->assertSame(['1', '1', '2', '3', '3', null, null], array_map([CaseConfirm::class, 'pattern'], ['［必須］X', '［必須①］X', '［必須②］X', '［必須③］X', '［必須③AI］X', '［尚可］X', 'X']));
        $this->assertTrue(CaseConfirm::isAi('［必須③AI］X'));
        $this->assertFalse(CaseConfirm::isAi('［必須③］X'));
        $this->assertSame('X', CaseConfirm::plain('［必須③AI］X'));
        $this->assertSame('X', CaseConfirm::plain('［尚可］X'));
        $this->assertSame('req', CaseConfirm::side('［必須］X'));
        $this->assertNull(CaseConfirm::side('X'));
        $p = CaseConfirm::parse("［必須］A\n［尚可］A\n［尚可］B\n文\n\n文");
        $this->assertSame(['req' => ['A'], 'pref' => ['B'], 'other' => ['文']], $p);
        $this->assertSame(['［尚可］x', '［必須］A'], CaseConfirm::mergeLines(['x'], ['［必須］A', 'A', '［尚可］x']));
        // L4：半角の印・前の空白にも寛容
        $this->assertSame('req', CaseConfirm::side('[必須]生成AI'));
        $this->assertSame('pref', CaseConfirm::side('  ［尚可］ Hotwire'));
        $this->assertSame('生成AI', CaseConfirm::plain(' [必須] 生成AI'));
    }
}
