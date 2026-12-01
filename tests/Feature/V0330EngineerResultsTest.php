<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ids;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.33.0 エンジニア一覧の「実績」ボタンと、1人分の実績一覧。名前は架空
class V0330EngineerResultsTest extends TestCase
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

    private function contract(int $eg): void
    {
        DB::table('contracts')->insert([
            'case_id' => $this->mkCase(), 'engineer_id' => $eg, 'ses_id' => (int) DB::table('engineers')->where('id', $eg)->value('ses_id'), 'code' => Ids::next('CT'),
            'price' => 7333, 'start_date' => '2027-01-04', 'end_date' => '2027-03-31', 'status' => 'active', 'created_at' => '2026-12-15 10:00:00',
        ]);
    }

    public function test_button_and_one_engineer_only(): void
    {
        $a = $this->mkEng(self::SES1, '実績 一郎', 'J.I');
        $b = $this->mkEng(self::SES1, '別人 二郎', 'B.J');
        $this->contract($a);
        $this->contract($b);

        $h = $this->as(self::SES1)->get('/ses/engineers')->assertOk()->getContent();
        $this->assertStringContainsString(url("/ses/engineers/$a/results").'">実績</a>', $h);

        $h = $this->as(self::SES1)->get("/ses/engineers/$a/results")->assertOk()->assertSee('実績一覧')->getContent();
        $this->assertSame(1, preg_match('/<table class="apply-sheet contract-sheet">.*?<\/table>/s', $h, $m));
        $this->assertStringContainsString('実績 一郎', $m[0]);
        $this->assertStringNotContainsString('別人 二郎', $m[0]);

        $this->as(self::SES1)->get("/ses/engineers/$a/results?f=1&state[]=ended")->assertOk()->assertSee('当てはまる契約はありません。');
    }

    public function test_other_company_is_404(): void
    {
        $other = $this->mkEng(self::SES2, '他社 花子', 'T.H');
        $this->contract($other);
        $this->as(self::SES1)->get("/ses/engineers/$other/results")->assertNotFound();
    }
}
