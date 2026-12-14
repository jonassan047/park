<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ids;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.61.0 契約満了の登録（契約の画面から、満了日・理由）。名前・アドレスは架空
class V0610ContractExpiryTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        foreach (['follow_ups', 'contracts'] as $t) DB::table($t)->delete();
    }

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    private function mk(string $ses = self::SES1): array
    {
        $c = $this->mkCase(['title' => '満了の架空案件']);
        $e = $this->mkEng($ses, '満了 太郎', 'M.T');
        $k = (int) DB::table('contracts')->insertGetId(['case_id' => $c, 'engineer_id' => $e, 'ses_id' => (int) DB::table('engineers')->where('id', $e)->value('ses_id'), 'code' => Ids::next('CT'),
            'price' => 70, 'start_date' => '2026-10-01', 'end_date' => '2027-03-31', 'status' => 'active', 'created_at' => '2026-10-01 10:00:00']);
        DB::table('engineers')->where('id', $e)->update(['status' => 'working']);
        return [$c, $e, $k];
    }

    public function test_future_expiry_keeps_working_and_shows_in_search(): void
    {
        [$c, $e, $k] = $this->mk();
        $d = date('Y-m-d', strtotime('+40 days'));
        $this->as(self::SES1)->get("/contracts/$k")->assertOk()->assertSee('契約満了を登録');
        $this->as(self::SES1)->post("/contracts/$k/expire", ['expire_date' => $d, 'expire_reason' => 'プロジェクト終了'])->assertRedirect();
        $row = DB::table('contracts')->find($k);
        $this->assertSame('active', $row->status);
        $this->assertSame($d, $row->expire_date);
        $this->assertSame('プロジェクト終了', $row->expire_reason);
        $this->assertSame('working', DB::table('engineers')->where('id', $e)->value('status')); // ダッシュボードでは稼働中のまま
        $m = collect(\App\Services\Matcher::forCase($c, true))->firstWhere(fn ($x) => $x['engineer']->id === $e); // EG検索に出る
        $this->assertNotNull($m);
        $this->assertSame($d, $m['engineer']->expire_date);
        $this->as(self::SES1)->get('/contracts/'.$k)->assertSee('満了予定');
        $this->as(self::SES1)->get('/ses/contracts')->assertOk()->assertSee('満了予定');
    }

    public function test_cancel_and_past_date_ends(): void
    {
        [$c, $e, $k] = $this->mk();
        $this->as(self::SES1)->post("/contracts/$k/expire", ['expire_date' => date('Y-m-d', strtotime('+10 days'))]);
        $this->as(self::SES1)->post("/contracts/$k/expire/cancel")->assertRedirect();
        $this->assertNull(DB::table('contracts')->find($k)->expire_date);
        $this->as(self::SES1)->post("/contracts/$k/expire", ['expire_date' => '2026-12-01', 'expire_reason' => '満了'])->assertRedirect();
        $row = DB::table('contracts')->find($k);
        $this->assertSame('ended', $row->status);
        $this->assertSame('2026-12-01', substr($row->end_date, 0, 10));
        $this->assertSame('available', DB::table('engineers')->where('id', $e)->value('status'));
    }

    public function test_due_contract_closes_lazily(): void
    {
        [$c, $e, $k] = $this->mk();
        DB::table('contracts')->where('id', $k)->update(['expire_date' => date('Y-m-d', strtotime('-1 day')), 'expire_reason' => '終了', 'expire_by' => 1]);
        $this->as(self::SES1)->get('/ses/contracts')->assertOk();
        $this->assertSame('ended', DB::table('contracts')->find($k)->status);
    }

    public function test_validation_and_permissions(): void
    {
        [$c, $e, $k] = $this->mk();
        $this->as(self::SES1)->post("/contracts/$k/expire", ['expire_date' => 'xx'])->assertRedirect();
        $this->assertNull(DB::table('contracts')->find($k)->expire_date);
        $this->as(self::SES2)->post("/contracts/$k/expire", ['expire_date' => '2027-01-31'])->assertStatus(403); // 他社
        $this->as(self::SES2)->get("/contracts/$k")->assertStatus(403);
        $eg = User::where('role', 'eg')->where('engineer_id', $e)->first();
        if ($eg) $this->actingAs($eg)->withSession([TwoFactor::SESSION_KEY => $eg->id])->post("/contracts/$k/expire", ['expire_date' => '2027-01-31'])->assertStatus(403);
        $this->as(self::ADMIN)->post("/contracts/$k/expire", ['expire_date' => date('Y-m-d', strtotime('+20 days'))])->assertRedirect(); // 管理者も登録できる
        $this->assertNotNull(DB::table('contracts')->find($k)->expire_date);
    }
}
