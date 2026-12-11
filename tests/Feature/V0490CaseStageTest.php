<?php

namespace Tests\Feature;

use App\Services\Workflow as W;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.49.0 案件の状態：候補選択 → 上位調整（プロバイダーから最初の面談の依頼）→ 終了（受注・担当者の判断）。2026-12-11 TEZZO
class V0490CaseStageTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private function user(string $email): object
    {
        return DB::table('users')->where('email', $email)->first();
    }

    private function stage(string $as, int $cid): string
    {
        $this->actingAs(\App\Models\User::find($this->user($as)->id));
        return case_stage(DB::table('cases')->find($cid));
    }

    public function test_stage_follows_progress_and_hides_other_company(): void
    {
        $a = $this->user('ses1@park.example');
        $cid = W::saveCase(['title' => '四九〇テスト案件', 'required_skills' => 'Java', 'description' => '架空', 'status' => 'open'], $a);
        $eg = DB::table('engineers')->where('ses_id', $a->ses_id)->first();
        $this->assertSame('select', $this->stage('ses1@park.example', $cid));

        $app = (int) DB::table('applications')->insertGetId(['case_id' => $cid, 'engineer_id' => $eg->id, 'ses_id' => $a->ses_id, 'status' => 'submitted', 'applied_at' => now_str()]);
        $this->assertSame('select', $this->stage('ses1@park.example', $cid)); // 提案を出しただけでは変わらない

        DB::table('interviews')->insert(['application_id' => $app, 'round' => 1, 'created_at' => now_str()]);
        $this->assertSame('upper', $this->stage('ses1@park.example', $cid));
        $this->assertSame('select', $this->stage('ses2@park.example', $cid)); // 他社の面談は見えない

        DB::table('applications')->where('id', $app)->update(['status' => 'won']);
        $this->assertSame('end', $this->stage('ses1@park.example', $cid));
    }

    public function test_list_has_no_recruiting_words_and_hides_unreferred_cases(): void
    {
        $cid = W::saveCase(['title' => '四九〇他社に見えない案件', 'required_skills' => 'Java', 'description' => '架空', 'status' => 'open'], $this->user('ses1@park.example'));
        $this->as('ses1@park.example')->get('/ses/cases')->assertOk()->assertSee('四九〇他社に見えない案件')->assertSee('候補選択')->assertDontSee('募集中');
        $this->as('ses2@park.example')->get('/ses/cases')->assertOk()->assertDontSee('四九〇他社に見えない案件');

        $this->as('ses1@park.example')->post("/cases/$cid/status", ['status' => 'closed'])->assertSessionHas('flash.type', 'ok');
        $this->as('ses1@park.example')->get('/ses/cases')->assertDontSee('四九〇他社に見えない案件');
        $this->as('ses1@park.example')->get('/ses/cases?mine=1')->assertSee('四九〇他社に見えない案件')->assertSee('終了');
    }
}
