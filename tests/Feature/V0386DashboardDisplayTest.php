<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// v0.38.6 ダッシュボードの表示（2026-12-05 TEZZO。正本は 41_Park-Project の 01_Rules/ダッシュボードの表示.md）
class V0386DashboardDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_notice_head_puts_case_id_and_stage_first(): void
    {
        $cases = [
            ['SES から案件が登録されました［CA-000008］', 'CA-000008', '追加'],
            ['案件のご案内が届きました：架空の案件［CA-000008］', 'CA-000008', 'P提案'],
            ['エンジニアの紹介の依頼：架空の案件［CA-000008］', 'CA-000008', 'G提案'],
            ['紹介の依頼の辞退：架空の案件［CA-000008］', 'CA-000008', '見送'],
            ['イシ さんから返事：見送り（架空の案件）［CA-000008］', 'CA-000008', '見送'],
            ['提案の依頼：架空の案件［CA-000008］', 'CA-000008', '応募依頼'],
            ['面談の依頼が来ました：架空の案件（1 次）［CA-000008］', 'CA-000008', '上位'],
            ['案件を送りました：架空の案件［CA-000008］', 'CA-000008', 'P・G提案'],
            ['今回は見送りとなりました：架空の案件［CA-000008］', 'CA-000008', '失注'],
            ['先方から合格の連絡がありました：架空の案件［CA-000008］', 'CA-000008', '受注'],
            // 案件名の中の言葉では決めない（頭だけ）
            ['担当者から案件の返事が届きました：見送り面談が決まりました提出しました［CA-000008］', 'CA-000008', null],
            ['プロバイダーから返信：見送りの件［CA-000008］（イシ）', 'CA-000008', null],
            ['成約の報告：架空の案件［CA-000008］', 'CA-000008', '受注'],
            ['不成約の連絡：架空の案件［CA-000008］', 'CA-000008', '失注'],
        ];
        foreach ($cases as [$title, $code, $kw]) {
            [$c, $k, $rest] = notice_head($title);
            $this->assertSame($code, $c, $title);
            $this->assertSame($kw, $k, $title);
            $this->assertStringNotContainsString('［CA-', $rest, $title);
        }
    }

    // 応募（AP-）・契約（CT-）の ID しか無い題も、案件を引いて ID と段階を出す（面談・書類・成約の本物の題）
    public function test_notice_head_finds_case_from_application_and_contract(): void
    {
        $this->seed();
        $a = \Illuminate\Support\Facades\DB::table('applications')->whereNotNull('code')->first();
        if (!$a) $this->markTestSkipped('見本の応募がありません');
        $case = \Illuminate\Support\Facades\DB::table('cases')->where('id', $a->case_id)->value('code');
        foreach (['面談が決まりました：架空' => '上位', '書類提出：架空' => '提案', 'イシ さん 書類通過：架空' => '上位', 'イシ さん 見送り：架空' => '見送'] as $t => $kw) {
            [$c, $k, $rest] = notice_head($t.'［'.$a->code.'］');
            $this->assertSame($case, $c, $t);
            $this->assertSame($kw, $k, $t);
            $this->assertStringContainsString($a->code, $rest);
        }
    }

    public function test_notice_head_leaves_titles_without_case_id(): void
    {
        $this->assertSame([null, null, 'エンジニアが登録されました'], notice_head('エンジニアが登録されました'));
        // 応募の ID（AP-）は残す。段階の言葉は、案件の ID があるときだけ
        [$c, $k, $rest] = notice_head('2026-04 分のご請求書［IV-000001］');
        $this->assertNull($c);
        $this->assertNull($k);
        $this->assertSame('2026-04 分のご請求書［IV-000001］', $rest);
    }

    public function test_result_colors_are_not_primary(): void
    {
        $css = file_get_contents(public_path('css/park.css'));
        $this->assertStringNotContainsString('#e60000', $css);
        $this->assertStringNotContainsString('#ffc000', $css);
        $this->assertStringContainsString('.case-board td.res-lost { background: #dcdedd', $css);
    }

    public function test_dashboard_labels(): void
    {
        $v = file_get_contents(resource_path('views/ses/dashboard.blade.php'));
        $this->assertStringContainsString('>検索可</a>', $v);
        $this->assertStringContainsString('<span class="search-done" aria-disabled="true">検索済</span>', $v);
    }
}
