<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ids;
use App\Services\Workflow;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// v0.31.0 SES・担当者の「エンジニア契約状況一覧」。名前・アドレスは架空
class V0310ContractListTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    private const URL = '/ses/contracts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        foreach (['follow_ups', 'contracts'] as $t) DB::table($t)->delete(); // 見本の契約は数えない
    }

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    private function contract(int $case, int $eg, array $over = []): int
    {
        return (int) DB::table('contracts')->insertGetId($over + [
            'case_id' => $case, 'engineer_id' => $eg, 'ses_id' => (int) DB::table('engineers')->where('id', $eg)->value('ses_id'), 'code' => Ids::next('CT'),
            'price' => 7333, 'start_date' => '2027-01-04', 'end_date' => '2027-03-31', 'status' => 'active', 'created_at' => '2026-12-15 10:00:00',
        ]);
    }

    private function table_(string $as = self::SES1, string $query = ''): string
    {
        $h = $this->as($as)->get(self::URL.$query)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<table class="apply-sheet contract-sheet">.*?<\/table>/s', $h, $m));
        return $m[0];
    }

    public function test_screen_columns_and_cells(): void
    {
        $c = $this->mkCase(['title' => '契約一覧の架空案件']);
        $e = $this->mkEng(self::SES1, '一覧 一郎', 'I.I');
        $k = $this->contract($c, $e);
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->as($who)->get(self::URL)->assertOk()->getContent();
            foreach (['<p>エンジニア契約状況一覧</p>', '契約期間中', '契約終了', 'v0.57.0'] as $x) $this->assertStringContainsString($x, $h);
        }
        $t = $this->table_();
        preg_match_all('/<th\b[^>]*>(.*?)<\/th>/s', $t, $m);
        $this->assertSame(['ID', '案件', '必須項目', 'EG-ID', '氏名', '契約締結日', '業務開始日', '今契約（始）', '今契約（至）', '契約条件', '契約満了日', '詳細', ''], $m[1]);
        foreach ([DB::table('cases')->where('id', $c)->value('code'), DB::table('engineers')->where('id', $e)->value('code'), '契約一覧の架空案件', 'Java、SQL', '一覧 一郎',
            url("/cases/$c"), url("/engineers/$e"), url("/contracts/$k"), '自動更新', '2026-12-15', '2027-01-04', '2027-01-01', '2027-03-31', '>ー<'] as $x) $this->assertStringContainsString($x, $t);
        foreach (['class="btn', 'class="badge', '7333', '7,333'] as $x) $this->assertStringNotContainsString($x, $t);
    }

    public function test_filter_end_date_and_other_company(): void
    {
        $c = $this->mkCase();
        $on = $this->mkEng(self::SES1, '期間 二郎', 'K.J');
        $off = $this->mkEng(self::SES1, '満了 三郎', 'M.S');
        $other = $this->mkEng(self::SES2, '他社 花子', 'T.H');
        $this->contract($c, $on);
        $this->contract($c, $off, ['status' => 'ended', 'end_date' => '2027-06-30']);
        $this->contract($c, $other);

        $t = $this->table_();
        foreach (['期間 二郎', '満了 三郎'] as $x) $this->assertStringContainsString($x, $t);
        $this->assertStringNotContainsString('他社 花子', $t);
        $this->assertSame(2, substr_count($t, '2027-06-30')); // 今契約（至）と契約満了日

        $t = $this->table_(self::SES1, '?f=1&state[]=active');
        $this->assertStringContainsString('期間 二郎', $t);
        $this->assertStringNotContainsString('満了 三郎', $t);
        $t = $this->table_(self::SES1, '?f=1&state[]=ended');
        $this->assertStringContainsString('満了 三郎', $t);
        $this->assertStringNotContainsString('期間 二郎', $t);
        $this->assertStringContainsString('当てはまる契約はありません。', $this->table_(self::SES1, '?f=1'));

        // 移った人は、名前の文字だけ
        DB::table('engineers')->where('id', $on)->update(['ses_id' => $this->sesId(self::SES2)]);
        $t = $this->table_();
        $this->assertStringContainsString('期間 二郎', $t);
        $this->assertStringNotContainsString(url("/engineers/$on").'"', $t);
    }

    public function test_term_start_four_cases(): void
    {
        $k = fn (array $over) => (object) ($over + ['term_start' => null, 'start_date' => '2027-01-04', 'end_date' => '2027-09-30', 'extensions' => 0]);
        $this->assertSame('2027-08-15', Workflow::termStart($k(['term_start' => '2027-08-15', 'extensions' => 2]))); // 記録あり
        $this->assertSame('2027-01-01', Workflow::termStart($k([]))); // 延長なし
        $this->assertSame('2027-07-01', Workflow::termStart($k(['extensions' => 2]))); // 延長あり
        $this->assertSame('2027-01-01', Workflow::termStart($k(['extensions' => 1, 'end_date' => '2027-01-31']))); // 開始の月より前にしない
        $this->assertSame('2027-01-01', Workflow::termStart($k(['extensions' => 1, 'end_date' => null])));
        $this->assertSame('2027-01-01', Workflow::termStart($k(['term_start' => '2027-04-01', 'extensions' => 1, 'end_date' => '2027-03-31']))); // 延長分の前に終えた
    }

    public function test_extend_records_term_start(): void
    {
        $id = $this->contract($this->mkCase(), $this->mkEng(self::SES1, '延長 四郎', 'E.S'));
        Workflow::extendContract($id, 3, $this->user(self::ADMIN));
        $k = DB::table('contracts')->find($id);
        $this->assertSame(['2027-04-01', '2027-06-30'], [substr($k->term_start, 0, 10), substr($k->end_date, 0, 10)]);
        $this->assertStringContainsString('2027-04-01', $this->table_());
    }
}
