<?php

namespace Tests\Feature;

use App\Services\CaseBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.26.0 SES のダッシュボードの案件一覧：数え方・絞り込み・10件ずつ・他社の名前を出さない
class V0260CaseBoardTest extends TestCase
{
    use RefreshDatabase;

    private function ses(string $name): int
    {
        return DB::table('ses_companies')->insertGetId(['name' => $name, 'created_at' => now()]);
    }

    private function case_(int $ses, string $title, string $status = 'open'): int
    {
        return DB::table('cases')->insertGetId(['title' => $title, 'source_ses_id' => $ses, 'status' => $status, 'created_at' => now()]);
    }

    private function app_(int $case, int $ses, string $status, array $events = []): void
    {
        $eg = DB::table('engineers')->insertGetId(['name' => "技術者{$case}-{$ses}-".uniqid(), 'ses_id' => $ses, 'created_at' => now()]);
        $id = DB::table('applications')->insertGetId(['case_id' => $case, 'engineer_id' => $eg, 'ses_id' => $ses, 'status' => $status, 'applied_at' => now()]);
        foreach ($events as $e) DB::table('application_events')->insert(['application_id' => $id, 'status' => $e, 'at' => now()]);
    }

    // 紹介の依頼（$case の受注 SES から $partner へ）。他社の案件は、依頼が届いた会社にだけ出る（v0.38.10）
    private function ask_(int $case, int $partner): void
    {
        $from = (int) DB::table('cases')->where('id', $case)->value('source_ses_id');
        DB::table('case_search_staff')->insert(['search_id' => 0, 'case_id' => $case, 'ses_id' => $from, 'created_by' => 1, 'partner_ses_id' => $partner,
            'staff_user_id' => 1, 'sent_at' => now()]);
    }

    private function board(int $ses, array $state = ['progress', 'ended'], array $owner = ['own', 'group'], int $page = 1): array
    {
        return CaseBoard::page((object) ['id' => 1, 'role' => 'ses', 'ses_id' => $ses], $state, $owner, $page);
    }

    public function test_counts_and_results(): void
    {
        $a = $this->ses('自社');
        $b = $this->ses('他社');
        $none = $this->case_($a, '提案前');
        $won = $this->case_($a, '他社が受注');
        $this->app_($won, $a, 'rejected');                       // 出す前の見送り
        $this->app_($won, $b, 'won', ['submitted', 'doc_passed']);
        $lost = $this->case_($a, '出せずに終了', 'closed');
        $this->app_($lost, $a, 'withdrawn');
        $draft = $this->case_($b, '他社の下書き', 'draft');
        $this->assertFalse($this->board($b)['rows']->keyBy('id')->has($won), '依頼が届く前の他社の案件は、行ごと出さない（v0.38.10）');
        $this->ask_($won, $b);

        $rows = $this->board($a)['rows']->keyBy('id');
        $this->assertFalse($rows->has($draft));
        $this->assertSame(['', '', 'todo'], [$rows[$none]->p, $rows[$none]->result, $rows[$none]->search]);
        // v0.45.0 他社の応募が成約でも、契約を登録するまでは G にならず、数にも入らない
        $r = $rows[$won];
        $this->assertSame([1, 1, 1, 0, 0, ''], [$r->p, $r->g, $r->skip, $r->proposed, $r->upper, $r->result]);
        $r = $rows[$lost];
        $this->assertSame([1, 0, 1, 0, 'ー', '失'], [$r->p, $r->g, $r->skip, $r->proposed, $r->upper, $r->result]);
        $this->assertSame('P', $this->board($b)['rows']->keyBy('id')[$won]->result);

        $eb = (int) DB::table('applications')->where('case_id', $won)->where('ses_id', $b)->value('engineer_id');
        DB::table('contracts')->insert(['case_id' => $won, 'engineer_id' => $eb, 'ses_id' => $b, 'price' => 60, 'start_date' => '2027-01-01', 'created_at' => now()]);
        $r = $this->board($a)['rows']->keyBy('id')[$won];
        $this->assertSame(['ー', 'G', true], [$r->upper, $r->result, $r->ended]);
    }

    public function test_filter_and_pages(): void
    {
        DB::table('cases')->update(['status' => 'draft', 'source_ses_id' => null]); // 見本の案件は数えない
        $a = $this->ses('自社');
        $b = $this->ses('他社');
        for ($i = 0; $i < 11; $i++) $this->case_($a, "自社{$i}");
        $bc = $this->case_($b, '他社の終了', 'filled');
        $this->case_($b, '依頼が届いていない他社の案件'); // 自社には出ない（v0.38.10）
        $this->ask_($bc, $a);
        $this->case_($a, '受注なしで募集終了', 'closed'); // 失注が確定しているので終了

        $this->assertSame(13, $this->board($a)['total']);
        $this->assertCount(3, $this->board($a, page: 2)['rows']);
        $this->assertSame(11, $this->board($a, ['progress'])['total']);
        $this->assertSame(1, $this->board($a, owner: ['group'])['total']);
        $this->assertSame(0, $this->board($a, [])['total']);
        $this->assertSame(2, $this->board($a, page: 99)['page']);
    }
}
