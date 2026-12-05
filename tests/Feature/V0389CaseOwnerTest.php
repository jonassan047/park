<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.38.9 管理者の案件一覧・案件の詳細に「受注担当者」（案件を登録した受注 SES の担当者）を出す（2026-12-05 TEZZO）
class V0389CaseOwnerTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    private function caseWithOwner(): array
    {
        $owner = DB::table('users')->where('email', 'ses1@park.example')->first();
        $id = DB::table('cases')->insertGetId(['title' => '受注担当者の見本案件', 'source_ses_id' => $owner->ses_id, 'registered_by' => $owner->id,
            'status' => 'open', 'code' => 'CA-999001', 'created_at' => now(), 'updated_at' => now()]);
        return [$id, $owner];
    }

    public function test_admin_list_and_detail_show_owner(): void
    {
        [$id, $owner] = $this->caseWithOwner();
        $list = $this->as('admin@park.example')->get('/admin/cases')->assertOk();
        $list->assertSee('受注担当者');
        $list->assertSee($owner->name);
        if ($owner->staff_code) $list->assertSee($owner->staff_code);

        $show = $this->as('admin@park.example')->get("/cases/$id")->assertOk();
        $show->assertSee('受注担当者');
        $show->assertSee($owner->name);
    }

    public function test_case_without_owner_shows_dash(): void
    {
        $sesId = DB::table('users')->where('email', 'ses1@park.example')->value('ses_id');
        $id = DB::table('cases')->insertGetId(['title' => '担当者なし案件', 'source_ses_id' => $sesId, 'registered_by' => null,
            'status' => 'open', 'code' => 'CA-999002', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('admin@park.example')->get('/admin/cases')->assertOk()->assertSee('担当者なし案件');
        $this->as('admin@park.example')->get("/cases/$id")->assertOk()->assertSee('受注担当者');
    }

    public function test_ses_detail_does_not_show_owner_row(): void
    {
        [$id] = $this->caseWithOwner();
        $this->as('ses1@park.example')->get("/cases/$id")->assertOk()->assertDontSee('<dt>受注担当者</dt>', false);
    }
}
