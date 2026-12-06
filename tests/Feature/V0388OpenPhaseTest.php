<?php

namespace Tests\Feature;

use App\Services\CaseSearch as CS;
use App\Services\SkillChecks;
use App\Services\Workflow as W;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// v0.38.8 ダッシュボードの「開く」の画面の5パターン（01_Rules/ダッシュボードの表示.md の3章、2026-12-05 TEZZO）。
// 名前・本文・アドレスはすべて架空（@park.example / @example.test）。
// プレーヤー：管理者・SES（A 社＝受注 SES、B 社＝紹介の依頼を受けた他社、C 社＝関係のない会社）・担当者（B 社の別の人）・EG
class V0388OpenPhaseTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';   // A 社（受注 SES）
    private const SES2 = 'ses2@park.example';   // B 社（他社）
    private const SES3 = 'ses3@park.example';   // C 社（関係なし）
    private const BY = 'by388@example.test';    // B 社の一般担当者
    private const RAW = "架空のメール本文ZZZ\n■必須\n・Java\n・SQL\n単価 99万円 架空プロバイダー";

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['mail.from.address' => 'park@example.test']);
        DB::table('engineers')->update(['status' => 'unavailable']);
        $this->completeProfile(W::createUser(self::BY, '架空 担当Y', 'ses', 'park1234', ['ses_id' => $this->sesId(self::SES2)]));
    }

    private function user(string $email): object
    {
        return DB::table('users')->where('email', $email)->first();
    }

    private function sesId(string $email): int
    {
        return (int) $this->user($email)->ses_id;
    }

    private function mkEng(string $sesEmail, string $name, string $initials): int
    {
        $id = W::createEngineer($this->sesId($sesEmail), ['name' => $name, 'kana' => 'てすと たろう', 'phone' => '090-0000-0001', 'postal_code' => '100-0001', 'address' => '東京都（テスト）'], $this->user(self::ADMIN), false);
        DB::table('engineers')->where('id', $id)->update(['consent_at' => now_str(), 'self_confirmed_at' => now_str(), 'registered_at' => now_str(), 'initials' => $initials,
            'status' => 'available', 'email' => "eg{$id}@example.test"]);
        SkillChecks::saveFromNames($id, [['Java', 'lang', 12], ['SQL', 'db', 12]], 'seed');
        return $id;
    }

    private function mkCase(): int
    {
        return W::saveCase(['title' => '三八八テスト案件', 'price' => 99, 'required_skills' => 'Java、SQL', 'description' => '架空の作業内容', 'status' => 'open', 'raw_text' => self::RAW], $this->user(self::SES1));
    }

    // A 社が B 社の担当者（SES2）に紹介の依頼を送る（G提案）。名前の挙がった B 社のエンジニアは $b1
    private function referral(int $cid, int $b1, ?string $declined = null): int
    {
        $a = $this->user(self::SES1);
        $sid = CS::run($a, DB::table('cases')->find($cid), CS::conditions(DB::table('cases')->find($cid), null));
        return (int) DB::table('case_search_staff')->insertGetId(['search_id' => $sid, 'case_id' => $cid, 'ses_id' => $a->ses_id, 'created_by' => $a->id,
            'partner_ses_id' => $this->sesId(self::SES2), 'staff_user_id' => $this->user(self::SES2)->id, 'engineer_ids' => json_encode([$b1]),
            'subject' => '【紹介のお願い】', 'body' => '架空の依頼本文', 'price_text' => '55万円', 'sent_at' => now_str(), 'sent_by' => $a->id, 'declined_at' => $declined]);
    }

    // $from の会社から $eid へ案内メールを送った記録
    private function mailed(int $cid, int $eid, string $from): void
    {
        $u = $this->user($from);
        DB::table('case_mails')->insert(['case_id' => $cid, 'engineer_id' => $eid, 'ses_id' => $u->ses_id, 'sent_by' => $u->id, 'route' => 'own', 'mode' => 'search',
            'subject' => '架空', 'body' => '架空', 'sent_at' => now_str()]);
    }

    private function phase(string $as, int $cid): ?string
    {
        return CS::openPhase($this->user($as), DB::table('cases')->find($cid));
    }

    // ダッシュボードのその案件の行の「開く」の有無
    private function hasOpen(string $as, int $cid): bool
    {
        $html = $this->as($as)->get('/ses')->assertOk()->getContent();
        preg_match('/<tr data-case="'.$cid.'"[^>]*>.*?<\/tr>/s', $html, $m); // v0.39.0 新規案件の行には class が付く
        $this->assertNotEmpty($m, 'ダッシュボードに案件の行がある');
        return str_contains($m[0], '>開く</a>');
    }

    // 1：自社案件・送る前 → 絞込み
    public function test_1_own_case_before_send_shows_search(): void
    {
        $cid = $this->mkCase();
        $this->assertSame('search', $this->phase(self::SES1, $cid));
        $this->assertTrue($this->hasOpen(self::SES1, $cid));
        $this->as(self::SES1)->get("/cases/$cid")->assertOk()->assertSee('エンジニア情報絞込み')->assertSee('必須項目決定')->assertDontSee('この案件の提案メールは送信済です');
    }

    // 2：自社案件・送った後（自社のエンジニアへ／他社の担当者へ のどちらでも）→ 送信済
    public function test_2_own_case_after_send_shows_sent(): void
    {
        $cid = $this->mkCase();
        $a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->mailed($cid, $a1, self::SES1);
        $this->assertSame('sent', $this->phase(self::SES1, $cid));
        $r = $this->as(self::SES1)->get("/cases/$cid")->assertOk()->assertSee('この案件の提案メールは送信済です')->assertDontSee('エンジニア情報絞込み')->assertDontSee('必須項目決定');
        $r->assertSee('案内済みメール')->assertSee('返事・結果の記録'); // そのあとの仕事は続けられる（v0.40.0 宛先の表と、返事・結果の記録）

        $cid2 = $this->mkCase();
        $this->referral($cid2, $this->mkEng(self::SES2, '他社 花子', 'B.B'));
        $this->assertSame('sent', $this->phase(self::SES1, $cid2), '他社の担当者へ送っただけでも送信済');

        $cid3 = $this->mkCase();
        $a = $this->user(self::SES1);
        DB::table('case_search_extras')->insert(['search_id' => 0, 'case_id' => $cid3, 'ses_id' => $a->ses_id, 'created_by' => $a->id, 'email' => 'x388@example.test', 'sent_at' => now_str(), 'sent_by' => $a->id]);
        $this->assertSame('sent', $this->phase(self::SES1, $cid3), '追加の宛先だけに送っても送信済');
    }

    // 3：他社の案件・依頼が届く前 → 行ごと出さない（v0.38.10。前は「開く」だけを出さなかった）
    public function test_3_group_case_before_referral_has_no_row(): void
    {
        $cid = $this->mkCase();
        $this->assertSame('none', $this->phase(self::SES2, $cid));
        foreach ([self::SES2, self::BY] as $who) { // 同じ企業の一般担当者も同じ
            $html = $this->as($who)->get('/ses')->assertOk()->getContent();
            $this->assertStringNotContainsString('<tr data-case="'.$cid.'"', $html);
        }
        $this->assertTrue($this->hasOpen(self::SES1, $cid), '受注 SES には出る');
        // 依頼が届いたら行が出る（4）
        $this->referral($cid, $this->mkEng(self::SES2, '他社 次郎', 'J.J'));
        $this->assertTrue($this->hasOpen(self::SES2, $cid));
    }

    // 4：他社の案件・依頼が届き、送る前 → 絞込み。送れるのは自社のエンジニアだけ。元のメール（プロバイダーの金額）は出さない
    public function test_4_group_case_after_referral_shows_search_own_only(): void
    {
        $cid = $this->mkCase();
        $a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $b1 = $this->mkEng(self::SES2, '他社 花子', 'B.B');
        $stid = $this->referral($cid, $b1);
        foreach ([self::SES2, self::BY] as $who) {
            $this->assertSame('search', $this->phase($who, $cid));
            $this->assertTrue($this->hasOpen($who, $cid));
            $this->as($who)->get("/cases/$cid")->assertOk()->assertSee('エンジニア情報絞込み')->assertSee('必須項目決定')->assertSee('提案メールを送れるのは、貴社のエンジニアだけです')
                ->assertDontSee('架空のメール本文ZZZ')->assertDontSee('99万円');
        }
        // 検索すると、依頼につながり（伝えられた単価）、自社のエンジニアだけが並ぶ
        $this->as(self::BY)->post("/cases/$cid/search", [])->assertRedirect();
        $s = DB::table('case_searches')->where('case_id', $cid)->where('created_by', $this->user(self::BY)->id)->first();
        $this->assertSame($stid, (int) $s->request_id);
        $members = DB::table('case_search_members')->where('search_id', $s->id)->pluck('engineer_id')->map(fn ($v) => (int) $v)->all();
        $this->assertContains($b1, $members);
        $this->assertNotContains($a1, $members, '他社（受注 SES）のエンジニアは入らない');
        $this->assertSame('55万円', CS::properPrice($this->user(self::BY), DB::table('cases')->find($cid), $s));
    }

    // 5：他社の案件・自社が送った後 → 送信済（同じ企業のほかの担当者も）
    public function test_5_group_case_after_send_shows_sent(): void
    {
        $cid = $this->mkCase();
        $b1 = $this->mkEng(self::SES2, '他社 花子', 'B.B');
        $this->referral($cid, $b1);
        $this->mailed($cid, $b1, self::BY);
        foreach ([self::SES2, self::BY] as $who) {
            $this->assertSame('sent', $this->phase($who, $cid));
            $this->as($who)->get("/cases/$cid")->assertOk()->assertSee('この案件の提案メールは送信済です')->assertDontSee('必須項目決定')->assertDontSee('架空のメール本文ZZZ')->assertDontSee('99万円');
        }
        $this->assertSame('sent', $this->phase(self::SES1, $cid), '受注 SES も G へ送っているので送信済');
    }

    // パターンの外：依頼を辞退した他社・関係のない会社・管理者
    public function test_others(): void
    {
        $cid = $this->mkCase();
        $this->referral($cid, $this->mkEng(self::SES2, '他社 花子', 'B.B'), now_str());
        $this->assertSame('declined', $this->phase(self::SES2, $cid));
        $this->as(self::SES2)->get("/cases/$cid")->assertOk()->assertSee('案件票')->assertSee('辞退しました')->assertDontSee('必須項目決定');
        $this->assertSame('none', $this->phase(self::SES3, $cid));
        $this->assertNull($this->phase(self::ADMIN, $cid));
        $this->as(self::ADMIN)->get("/cases/$cid")->assertOk()->assertDontSee('この案件の提案メールは送信済です');
    }
}
