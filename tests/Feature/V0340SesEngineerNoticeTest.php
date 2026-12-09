<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.34.0 ダッシュボードの P提・G提の大きさと、「本人未確認」「経験票未提出」をエンジニア情報へ移す。名前は架空
class V0340SesEngineerNoticeTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の A 社のエンジニアは退会済みにして、テストで作る人だけで確かめる
        DB::table('engineers')->where('ses_id', $this->sesId(self::SES1))->update(['status' => 'left']);
    }

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    private function page(string $as, string $url): string
    {
        return $this->as($as)->get($url)->assertOk()->getContent();
    }

    private function sheet(int $eg): void
    {
        DB::table('engineer_projects')->insert(['engineer_id' => $eg, 'title' => '架空の過去の案件']);
    }

    // 見出し $title の枠の中身。無ければ null
    private function box(string $html, string $title): ?string
    {
        return preg_match('#<h2>'.$title.'</h2>.*?</section>#s', $html, $m) ? $m[0] : null;
    }

    private function line(int $eg): string
    {
        $e = DB::table('engineers')->find($eg);
        return '<span class="code">'.$e->code.'</span>　<a href="'.url('/engineers/'.$eg).'">'.$e->name.'</a>';
    }

    public function test_count_cells_share_one_class(): void
    {
        $cid = $this->mkCase();
        foreach ([[self::SES1, '架空 自社応募', 'J.O'], [self::SES2, '架空 他社応募', 'T.O']] as [$ses, $name, $ini]) {
            DB::table('applications')->insert(['case_id' => $cid, 'engineer_id' => $this->mkEng($ses, $name, $ini), 'ses_id' => $this->sesId($ses), 'status' => 'applied', 'applied_at' => now_str()]);
        }

        $this->ask($cid);
        $h = $this->page(self::SES1, '/ses');
        $this->assertSame(1, preg_match('#<tr data-case="'.$cid.'"[^>]*>.*?</tr>#s', $h, $m));
        preg_match_all('#<td class="(num[^"]*)">([^<]*)</td>#', $m[0], $c);
        // v0.38.6：P提1・G提1・提案1 だけ数字と緑。見送・上位はまだなので空欄（2026-12-05 TEZZO）。v0.45.0 提案は自社の分だけ
        $this->assertSame(['num on', 'num on', 'num', 'num on', 'num'], $c[1]);
        $this->assertSame(['1', '1', '', '1', ''], $c[2]);
    }

    // SES2 の担当者への紹介の依頼（G提は、依頼を送った企業の数。v0.45.0）
    private function ask(int $cid): void
    {
        DB::table('case_search_staff')->insert(['search_id' => 0, 'case_id' => $cid, 'ses_id' => $this->sesId(self::SES1), 'created_by' => 1,
            'partner_ses_id' => $this->sesId(self::SES2), 'staff_user_id' => User::where('email', self::SES2)->value('id'), 'sent_at' => now_str(), 'created_at' => now_str()]);
    }

    // v0.38.6 案内を送っただけの案件（CA-000008 と同じ形）：P提・G提だけ。見送・提案・上位は空欄で緑なし
    public function test_only_sent_shows_p_and_g(): void
    {
        $cid = $this->mkCase();
        foreach ([[self::SES1, '架空 自社案内', 'J.A'], [self::SES2, '架空 他社案内', 'T.A']] as [$ses, $name, $ini]) {
            DB::table('case_mails')->insert(['case_id' => $cid, 'engineer_id' => $this->mkEng($ses, $name, $ini), 'ses_id' => $this->sesId(self::SES1), 'route' => 'own', 'mode' => 'search',
                'subject' => 's', 'body' => 'b', 'sent_at' => now_str()]);
        }
        $this->ask($cid);
        $h = $this->page(self::SES1, '/ses');
        $this->assertSame(1, preg_match('#<tr data-case="'.$cid.'"[^>]*>.*?</tr>#s', $h, $m));
        preg_match_all('#<td class="(num[^"]*)">([^<]*)</td>#', $m[0], $c);
        $this->assertSame(['num on', 'num on', 'num', 'num', 'num'], $c[1]);
        $this->assertSame(['1', '1', '', '', ''], $c[2]);
    }

    public function test_dashboard_has_no_notice_boxes(): void
    {
        $this->mkEng(self::SES1, '架空 未確認一郎', 'M.I', ['self_confirmed_at' => null]);
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->page($who, '/ses');
            foreach (['ご本人の確認がまだのエンジニア', '経験票がまだのエンジニア', '本人未確認', '経験票未提出'] as $x) $this->assertStringNotContainsString($x, $h);
        }
    }

    public function test_boxes_list_own_engineers_regardless_of_paging(): void
    {
        $unconf = $this->mkEng(self::SES1, '架空 未確認一郎', 'M.I', ['self_confirmed_at' => null]);
        $this->sheet($unconf);
        $noSheet = $this->mkEng(self::SES1, '架空 票無二郎', 'H.N');
        $both = $this->mkEng(self::SES1, '架空 両方三郎', 'R.S', ['self_confirmed_at' => null]);
        $ok = $this->mkEng(self::SES1, '架空 完了四郎', 'K.S');
        $this->sheet($ok);
        $left = $this->mkEng(self::SES1, '架空 退会五郎', 'T.G', ['self_confirmed_at' => null, 'status' => 'left']);
        $other = $this->mkEng(self::SES2, '架空 他社六郎', 'T.R', ['self_confirmed_at' => null]);
        foreach (range(1, 20) as $i) $this->sheet($this->mkEng(self::SES1, "架空 多数社員$i", 'T.S'));

        foreach ([self::SES1, self::AS2] as $who) {
            foreach (['/ses/engineers', '/ses/engineers?page=2', '/ses/engineers?order=kana', '/ses/engineers?left=1'] as $url) {
                $h = $this->page($who, $url);
                foreach (['本人未確認' => [$unconf, $both], '経験票未提出' => [$noSheet, $both]] as $title => $in) {
                    $box = $this->box($h, $title);
                    $this->assertNotNull($box, "$url $title");
                    preg_match_all('#<li>(.*?)</li>#s', $box, $m);
                    $this->assertSame(array_map(fn ($id) => $this->line($id), $in), $m[1], "$url $title"); // EG 番号順で、該当する人だけ
                    foreach ([$ok, $left, $other] as $id) $this->assertStringNotContainsString(url('/engineers/'.$id).'"', $box);
                }
                $this->assertStringContainsString('ご本人がホームで「確認しました」を押すまで、案件に応募できません。', $this->box($h, '本人未確認'));
                $this->assertStringContainsString('経験票がないと、合う案件が届きません。ご本人に声をかけてください。', $this->box($h, '経験票未提出'));
            }
        }
    }

    public function test_empty_boxes_and_no_engineers(): void
    {
        // 退会済みを除いて 0 人なら、枠は出さない
        $h = $this->page(self::SES1, '/ses/engineers');
        $this->assertNull($this->box($h, '本人未確認'));
        $this->assertNull($this->box($h, '経験票未提出'));

        // 全員そろっていれば、2 枠とも「ありません。」
        $this->sheet($this->mkEng(self::SES1, '架空 完了四郎', 'K.S'));
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->page($who, '/ses/engineers');
            foreach (['本人未確認', '経験票未提出'] as $title) {
                $box = $this->box($h, $title);
                $this->assertNotNull($box, $title);
                $this->assertStringContainsString('<p>ありません。</p>', $box);
            }
        }
    }

    // AC3：連絡メールの部品より後の一番下に、.grid2 の中で左「本人未確認」・右「経験票未提出」
    public function test_boxes_are_side_by_side_at_bottom(): void
    {
        $this->mkEng(self::SES1, '架空 未確認一郎', 'M.I', ['self_confirmed_at' => null]);
        $h = $this->page(self::SES1, '/ses/engineers');
        $this->assertSame(1, preg_match('#<div class="grid2">.*?<h2>本人未確認</h2>.*?</section>\s*<section[^>]*>\s*<header><h2>経験票未提出</h2>.*?</section>\s*</div>#s', $h, $m, PREG_OFFSET_CAPTURE));
        $this->assertGreaterThan(strrpos($h, '</table>'), $m[0][1]);
        $pick = strpos($h, "getElementById('dmall')");
        if ($pick !== false) $this->assertGreaterThan($pick, $m[0][1]);
    }
}
