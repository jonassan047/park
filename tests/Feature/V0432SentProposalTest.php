<?php

namespace Tests\Feature;

use App\Services\CaseBoard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.43.2 プロバイダーへ提案メールを送ったら、応募の記録が無くてもダッシュボードの「提案」に数える（2026-12-08 TEZZO）
class V0432SentProposalTest extends TestCase
{
    use RefreshDatabase;

    public function test_sent_provider_mail_counts_as_proposed_once(): void
    {
        $a = DB::table('ses_companies')->insertGetId(['name' => '自社', 'created_at' => now()]);
        $e = DB::table('engineers')->insertGetId(['name' => '技術者', 'ses_id' => $a, 'created_at' => now()]);
        $case = DB::table('cases')->insertGetId(['title' => '案件', 'source_ses_id' => $a, 'status' => 'open', 'created_at' => now()]);
        DB::table('case_mails')->insert(['case_id' => $case, 'engineer_id' => $e, 'ses_id' => $a, 'route' => 'own', 'mode' => 'search',
            'subject' => 's', 'body' => 'b', 'sent_at' => now(), 'reply' => 'interested']);
        $pm = DB::table('provider_mails')->insertGetId(['case_id' => $case, 'engineer_id' => $e, 'ses_id' => $a, 'reply' => 'interested',
            'subject' => 's', 'body' => 'b', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()]);

        $row = fn () => CaseBoard::page((object) ['id' => 1, 'role' => 'ses', 'ses_id' => $a], ['progress', 'ended'], ['own', 'group'], 1)['rows'][0];
        $admin = fn () => CaseBoard::adminPage(['progress', 'ended'], null, 1)['rows'][0];

        // 下書きの間は数えない
        $this->assertSame([0, 0], [$row()->proposed, $row()->skip]);
        $this->assertSame('', $admin()->proposed);

        DB::table('provider_mails')->where('id', $pm)->update(['status' => 'sent', 'sent_at' => now()]);
        $this->assertSame([1, 0], [$row()->proposed, $row()->skip]);
        $this->assertSame([1, 1], [$admin()->apps, $admin()->proposed]);

        // あとで応募の記録を始めても、重ねて数えない
        DB::table('applications')->insert(['case_id' => $case, 'engineer_id' => $e, 'ses_id' => $a, 'status' => 'submitted', 'applied_at' => now()]);
        $this->assertSame([1, 0], [$row()->proposed, $row()->skip]);
        $this->assertSame([1, 1], [$admin()->apps, $admin()->proposed]);
    }
}
