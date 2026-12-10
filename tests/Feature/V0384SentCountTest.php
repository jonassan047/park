<?php

namespace Tests\Feature;

use App\Services\CaseBoard;
use App\Services\CaseSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.38.4 案内メール・配信・紹介のお願いを送った時点で、ダッシュボードの P提・G提に数える。送った人のベルにも残す（2026-12-05 TEZZO）
class V0384SentCountTest extends TestCase
{
    use RefreshDatabase;

    private function ses(string $name): int
    {
        return DB::table('ses_companies')->insertGetId(['name' => $name, 'created_at' => now()]);
    }

    private function eg(int $ses): int
    {
        return DB::table('engineers')->insertGetId(['name' => '技術者'.uniqid(), 'ses_id' => $ses, 'created_at' => now()]);
    }

    private function mail_(int $case, int $eg, int $ses, string $reply = 'none'): void
    {
        DB::table('case_mails')->insert(['case_id' => $case, 'engineer_id' => $eg, 'ses_id' => $ses, 'route' => 'own', 'mode' => 'search',
            'subject' => 's', 'body' => 'b', 'sent_at' => now(), 'reply' => $reply]);
    }

    private function ask(int $case, int $search, int $from, int $partner, int $staff, bool $declined = false): void
    {
        DB::table('case_search_staff')->insert(['search_id' => $search, 'case_id' => $case, 'ses_id' => $from, 'created_by' => 1, 'partner_ses_id' => $partner,
            'staff_user_id' => $staff, 'sent_at' => now(), 'declined_at' => $declined ? now() : null, 'created_at' => now()]);
    }

    private function row(int $ses, int $case): object
    {
        return CaseBoard::page((object) ['id' => 1, 'role' => 'ses', 'ses_id' => $ses], ['progress', 'ended'], ['own', 'group'], 1)['rows']->keyBy('id')[$case];
    }

    public function test_mails_and_requests_count_as_p_and_g(): void
    {
        $a = $this->ses('自社');
        $b = $this->ses('他社B');
        $x = $this->ses('他社X');
        $case = DB::table('cases')->insertGetId(['title' => '案件', 'source_ses_id' => $a, 'status' => 'open', 'created_at' => now()]);
        $search = DB::table('case_searches')->insertGetId(['case_id' => $case, 'created_by' => 1, 'ses_id' => $a, 'conditions' => '{}', 'created_at' => now()]);

        $e1 = $this->eg($a);
        $this->mail_($case, $e1, $a);                               // 自社のエンジニアに案内 → P
        $e2 = $this->eg($a);
        $this->mail_($case, $e2, $a, 'declined');                   // 見送った → P・見送
        $this->ask($case, $search, $a, $b, 901);                    // 他社 B の担当者に依頼 → G
        $this->ask($case, $search, $a, $x, 902, true);              // 他社 X は辞退 → G だけ（辞退は受注企業に出さない）

        $r = $this->row($a, $case);
        $this->assertTrue($r->counted);
        $this->assertSame([2, 2, 1, 0, 0], [$r->p, $r->g, $r->skip, $r->proposed, $r->upper]);

        // B のエンジニアが応募になっても、受注企業の数は変わらない（v0.45.0）。案内した自社の人の応募は重ねない
        $eb = $this->eg($b);
        DB::table('applications')->insert(['case_id' => $case, 'engineer_id' => $eb, 'ses_id' => $b, 'status' => 'applied', 'applied_at' => now()]);
        DB::table('applications')->insert(['case_id' => $case, 'engineer_id' => $e1, 'ses_id' => $a, 'status' => 'applied', 'applied_at' => now()]);
        $r = $this->row($a, $case);
        $this->assertSame([2, 2, 1, 1], [$r->p, $r->g, $r->skip, $r->proposed]);

        // 依頼を受けた B から見ると、数えるのは B のエンジニアだけ。G提は空
        $r = $this->row($b, $case);
        $this->assertSame([1, '', 0, 1], [$r->p, $r->g, $r->skip, $r->proposed]);
    }

    public function test_two_staff_of_same_company_count_once(): void
    {
        $a = $this->ses('自社');
        $b = $this->ses('他社B');
        $case = DB::table('cases')->insertGetId(['title' => '案件', 'source_ses_id' => $a, 'status' => 'closed', 'created_at' => now()]);
        $search = DB::table('case_searches')->insertGetId(['case_id' => $case, 'created_by' => 1, 'ses_id' => $a, 'conditions' => '{}', 'created_at' => now()]);
        $this->ask($case, $search, $a, $b, 901, true);   // 1人は辞退
        $this->ask($case, $search, $a, $b, 902);         // もう1人は返事待ち → 見送にしない
        $r = $this->row($a, $case);
        $this->assertSame(['ー', 1, 0, 0, 'ー'], [$r->p, $r->g, $r->skip, $r->proposed, $r->upper]);
    }

    public function test_distribute_offer_counts_and_declined_offer_is_skip(): void
    {
        $a = $this->ses('自社');
        $case = DB::table('cases')->insertGetId(['title' => '案件', 'source_ses_id' => $a, 'status' => 'open', 'created_at' => now()]);
        $e = $this->eg($a);
        DB::table('case_offers')->insert(['case_id' => $case, 'engineer_id' => $e, 'sent_at' => now(), 'status' => 'declined']);
        $r = $this->row($a, $case);
        $this->assertSame([1, 0, 1, 0], [$r->p, $r->g, $r->skip, $r->proposed]);
    }

    public function test_sender_gets_unread_notice_for_current_role(): void
    {
        $a = $this->ses('自社');
        $uid = DB::table('users')->insertGetId(['name' => '送る人', 'email' => 'sender@example.test', 'role' => 'ses', 'ses_id' => $a, 'active' => 1,
            'registered_at' => now(), 'mail_opt_in' => 1, 'created_at' => now()]);
        $case = DB::table('cases')->insertGetId(['title' => '案件', 'code' => 'CA-000099', 'source_ses_id' => $a, 'status' => 'open', 'created_at' => now()]);
        $before = DB::table('mail_outbox')->count();
        CaseSearch::notifySender(DB::table('users')->find($uid), DB::table('cases')->find($case), 'エンジニア 1名に、案内メールを送りました。');
        $n = DB::table('app_notifications')->where('user_id', $uid)->first();
        $this->assertNotNull($n);
        $this->assertNull($n->read_at);
        $this->assertSame('ses', $n->for_role);
        $this->assertSame("/cases/{$case}", $n->link);
        $this->assertStringContainsString('CA-000099', $n->title);
        $this->assertSame($before, DB::table('mail_outbox')->count()); // メールは出さない
    }
}
