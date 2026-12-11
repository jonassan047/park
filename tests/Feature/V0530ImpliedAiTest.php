<?php

namespace Tests\Feature;

use App\Services\AiJobs;
use App\Services\CaseImplied;
use App\Services\Workflow as W;
use App\Support\SkillCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.53.0（段階4）：③の AI（case_implied）。本文に無い言い方を捨て、金額・社名の文を外し、外した③を戻さず、重ねず、足すだけ（PLAN.md の T17）。
// 本文・名前はすべて架空
class V0530ImpliedAiTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const EG1 = 'eg1@park.example';

    private const RAW = "【案件名】架空の案件\n自社サービスの保守を行います。\nZZ架空の技術に詳しい方を想定しています。\nZZ連携の知識があると安心です。\nZZ落とした条件を重視しています。\nZZ規則と同じ条件が必要です。\nZZ商事の担当なので、株式会社ZZ商事の経験者が前提です。\nZZ価格に強い方で、単価は80万円です。";

    protected function setUp(): void
    {
        parent::setUp();
        config(['park.case_ai_wip' => false, 'services.park_ai.token' => 'test-token']);
        SkillCatalog::sync();
        SkillCatalog::forget();
    }

    private function admin(): object
    {
        return DB::table('users')->where('email', self::ADMIN)->first();
    }

    private function mkCase(array $over = []): object
    {
        $sesId = (int) DB::table('users')->where('email', self::SES1)->value('ses_id');
        $id = W::saveCase($over + ['title' => 'M026 AI テスト案件', 'status' => 'open', 'price' => 60, 'source_ses_id' => $sesId, 'raw_text' => self::RAW], $this->admin());
        return DB::table('cases')->find($id);
    }

    // 手元の AI が答えた形の仕事を、作業中で入れて、結果を返す
    private function deliver(object $c, array $implied, ?string $hash = null, string $kind = 'case_implied'): int
    {
        $id = (int) DB::table('ai_jobs')->insertGetId(['kind' => $kind, 'ref_type' => 'case', 'ref_id' => $c->id, 'status' => 'running',
            'input' => json_encode(['text_hash' => $hash ?? sha1((string) $c->raw_text)], JSON_UNESCAPED_UNICODE),
            'created_by' => $this->admin()->id, 'created_at' => now_str(), 'picked_at' => now_str()]);
        AiJobs::finish($id, json_encode(['implied' => $implied], JSON_UNESCAPED_UNICODE), null, 'test');
        return $id;
    }

    private function confirm(int $cid): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) DB::table('cases')->where('id', $cid)->value('confirm_items'))), fn ($x) => $x !== ''));
    }

    // 仕事が入る（本文の文だけを渡す）。入れ直すと前の順番待ちは捨てる。AI がつながっていないときは入れない
    public function test_queue_sends_only_body_sentences_and_replaces(): void
    {
        $c = $this->mkCase();
        $first = CaseImplied::queue($c->id, $this->admin(), true);
        $this->assertNotNull($first);
        $job = DB::table('ai_jobs')->find($first);
        $in = json_decode($job->input, true);
        $this->assertSame('case_implied', $job->kind);
        $this->assertStringContainsString('ZZ架空の技術に詳しい方を想定しています', $in['user']);
        $this->assertSame(sha1((string) $c->raw_text), $in['text_hash']);
        $second = CaseImplied::queue($c->id, $this->admin(), true);
        $this->assertSame('dropped', DB::table('ai_jobs')->find($first)->status);
        $this->assertSame('queued', DB::table('ai_jobs')->find($second)->status);
        $this->assertNull(CaseImplied::queue($c->id, $this->admin())); // ボタン：順番待ちがあれば入れない

        config(['services.park_ai.token' => '']);
        $this->assertNull(CaseImplied::queue($c->id, $this->admin(), true));
    }

    // T17：本文にある文だけが［必須③AI］で足される。本文に無い言い方・社名の文・外した③は足されない。規則の③と同じ文は重ねない。前からある行は消えない
    public function test_t17_settle_adds_only_body_sentences(): void
    {
        $c = $this->mkCase();
        DB::table('cases')->where('id', $c->id)->update(['confirm_items' => "［必須③］ZZ規則と同じ条件が必要です\n［必須②］ZZ前からの条件", 'req3_dropped' => 'ZZ落とした条件を重視しています']);
        $c = DB::table('cases')->find($c->id);
        $jid = $this->deliver($c, ['ZZ架空の技術に詳しい方を想定しています', 'ZZ本文に無い作文の条件', '株式会社ZZ商事の経験者が前提です', 'ZZ連携の知識があると安心です',
            'ZZ落とした条件を重視しています', 'ZZ規則と同じ条件が必要です', 'ZZ価格に強い方で、単価は80万円です']);
        $all = implode("\n", $this->confirm($c->id));
        $this->assertContains('［必須③AI］ZZ架空の技術に詳しい方を想定しています', $this->confirm($c->id));
        $this->assertContains('［必須③AI］ZZ連携の知識があると安心です', $this->confirm($c->id));
        $this->assertStringNotContainsString('作文', $all);
        $this->assertStringNotContainsString('株式会社', $all);
        $this->assertStringNotContainsString('80万円', $all);
        $this->assertStringNotContainsString('ZZ落とした条件', $all);
        $this->assertSame(1, substr_count($all, 'ZZ規則と同じ条件が必要です'));
        $this->assertContains('［必須③］ZZ規則と同じ条件が必要です', $this->confirm($c->id));
        $this->assertContains('［必須②］ZZ前からの条件', $this->confirm($c->id));
        $this->assertSame('applied', DB::table('ai_jobs')->find($jid)->status);
        // 判定の列は変えない
        $this->assertSame($c->required_skills, DB::table('cases')->where('id', $c->id)->value('required_skills'));
    }

    // 同じ結果をもう一度入れても、重ならない（足すだけ）
    public function test_second_delivery_does_not_duplicate(): void
    {
        $c = $this->mkCase();
        $this->deliver($c, ['ZZ架空の技術に詳しい方を想定しています']);
        $c = DB::table('cases')->find($c->id);
        $this->deliver($c, ['ZZ架空の技術に詳しい方を想定しています', 'ZZ連携の知識があると安心です']);
        $all = implode("\n", $this->confirm($c->id));
        $this->assertSame(1, substr_count($all, 'ZZ架空の技術に詳しい方を想定しています'));
        $this->assertSame(1, substr_count($all, 'ZZ連携の知識があると安心です'));
    }

    // 本文が変わった・終えた案件には入れない
    public function test_stale_or_closed_case_is_not_touched(): void
    {
        $c = $this->mkCase();
        $before = $this->confirm($c->id);
        $j1 = $this->deliver($c, ['ZZ連携の知識があると安心です'], sha1('別の本文'));
        $this->assertSame('dropped', DB::table('ai_jobs')->find($j1)->status);
        DB::table('cases')->where('id', $c->id)->update(['status' => 'closed']);
        $j2 = $this->deliver(DB::table('cases')->find($c->id), ['ZZ連携の知識があると安心です']);
        $this->assertSame('dropped', DB::table('ai_jobs')->find($j2)->status);
        $this->assertSame($before, $this->confirm($c->id));
    }

    // つなぎ役が知らない（この版の知らない）種類・形の違う答えでも壊れない
    public function test_unknown_kind_and_bad_shape_do_not_break(): void
    {
        $c = $this->mkCase();
        $before = $this->confirm($c->id);
        $j = $this->deliver($c, [], null, 'future_kind');
        $this->assertSame('failed', DB::table('ai_jobs')->find($j)->status);
        $id = (int) DB::table('ai_jobs')->insertGetId(['kind' => 'case_implied', 'ref_type' => 'case', 'ref_id' => $c->id, 'status' => 'running', 'input' => '{}', 'created_at' => now_str(), 'picked_at' => now_str()]);
        AiJobs::finish($id, 'これは JSON ではありません', null, 'test');
        $this->assertSame('failed', DB::table('ai_jobs')->find($id)->status);
        $this->assertSame($before, $this->confirm($c->id));
    }

    // 〔AI〕の印：管理者と受注企業には出る。振られた企業・エンジニアには「必須③」としか出ない
    public function test_ai_tag_visible_only_to_admin_and_owner(): void
    {
        $c = $this->mkCase();
        $this->deliver($c, ['ZZ架空の技術に詳しい方を想定しています']);
        foreach ([self::ADMIN, self::SES1] as $email) {
            $this->as($email)->get("/cases/{$c->id}")->assertOk()->assertSee('ZZ架空の技術に詳しい方を想定しています')->assertSee('〔AI〕');
        }
        $eid = $this->engId(self::EG1);
        DB::table('case_offers')->insert(['case_id' => $c->id, 'engineer_id' => $eid, 'sent_at' => now(), 'status' => 'sent']);
        $this->as(self::EG1)->get("/cases/{$c->id}")->assertOk()->assertSee('ZZ架空の技術に詳しい方を想定しています')->assertSee('③ 本文から読み取った必須')->assertDontSee('〔AI〕');
    }
}
