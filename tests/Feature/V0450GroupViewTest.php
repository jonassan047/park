<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseBoard;
use App\Services\CaseMail;
use App\Services\CaseSearch;
use App\Services\Inbound;
use App\Services\Workflow as W;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.45.0 グループの見え方の段階1（PLAN-v0450.md の AC01〜AC09・AC18）。名前・アドレスはすべて架空。
// A＝案件の受注企業（SES1 の会社）、B＝紹介の依頼を受けた企業（SES2 の会社）。b2 は B が案内するエンジニア
class V0450GroupViewTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    private int $cid;
    private int $a1;
    private int $b1;
    private int $b2;
    private int $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->cid = $this->mkCase();
        $this->a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->b1 = $this->mkEng(self::SES2, '他社 花子', 'R.K');
        $this->b2 = $this->mkEng(self::SES2, '他社 二郎', 'Q.Z');
        $this->sid = $this->search($this->cid);
    }

    // A が b1 を選んで紹介の依頼を送る
    private function referral(): int
    {
        return $this->sendReferral(['cid' => $this->cid, 'b1' => $this->b1, 'sid' => $this->sid]);
    }

    // 依頼を受けた B の担当者が、自社の b2 に案内を送る。案内メールの行を返す
    private function guideB2(int $stid): object
    {
        $this->as(self::BX)->post("/cases/{$this->cid}/referral/$stid/search")->assertRedirect();
        $sid = (int) DB::table('case_searches')->where('case_id', $this->cid)->where('created_by', $this->user(self::BX)->id)->value('id');
        $this->as(self::BX)->post("/searches/$sid/compose", ['pick' => [$this->b2]])->assertRedirect();
        $this->as(self::BX)->post("/searches/$sid/compose/proper", ['subject' => '件名', 'body' => $this->bodyOf(self::BX, $sid)])->assertRedirect();
        return DB::table('case_mails')->where('case_id', $this->cid)->where('engineer_id', $this->b2)->first();
    }

    private function applyFor(int $eid, string $as): int
    {
        return W::apply($this->cid, $eid, ['skip_confirm' => true], $this->user($as));
    }

    // その企業の担当者から見た、ダッシュボードの案件一覧の行
    private function row(string $as): object
    {
        return CaseBoard::page(User::where('email', $as)->first(), ['progress', 'ended'], ['own', 'group'], 1)['rows']->firstWhere('id', $this->cid);
    }

    // A の企業の担当者に届いた、お知らせとメールの数
    private function toA(): array
    {
        $users = DB::table('users')->where('ses_id', $this->sesId(self::SES1))->where('role', 'ses')->get(['id', 'email']);
        return [DB::table('app_notifications')->whereIn('user_id', $users->pluck('id'))->count(), DB::table('mail_outbox')->whereIn('to_email', $users->pluck('email'))->count()];
    }

    // AC01・AC02：A の案件一覧は B の動きで変わらない。契約を登録したときだけ G になる
    public function test_ac01_ac02_source_row_changes_only_by_contract(): void
    {
        $stid = $this->referral();
        $same = function () {
            $r = $this->row(self::SES1);
            $this->assertSame([1, 0, 0, 0, '', false], [$r->g, $r->skip, $r->proposed, $r->upper, $r->result, $r->ended]);
        };
        $same();
        $cm = $this->guideB2($stid);
        $same();
        $this->as(self::BX)->post("/case-mails/{$cm->id}/reply", ['reply' => 'interested'])->assertRedirect();
        $same();
        $app = $this->applyFor($this->b2, self::BX);
        $same();
        foreach (['submitted', 'doc_passed', 'interview', 'won'] as $status) {
            W::setStatus($app, $status, $this->user(self::BX));
            $same();
        }

        DB::table('contracts')->insert(['case_id' => $this->cid, 'engineer_id' => $this->b2, 'ses_id' => $this->sesId(self::SES2), 'price' => 60, 'start_date' => '2027-01-01', 'created_at' => now_str()]);
        $r = $this->row(self::SES1);
        $this->assertSame(['G', true], [$r->result, $r->ended]);
    }

    // AC03：B の案件一覧は B のエンジニアだけ。G提は空
    public function test_ac03_partner_row_counts_only_own_engineers(): void
    {
        $this->guideB2($this->referral());
        $this->applyFor($this->a1, self::SES1);
        $r = $this->row(self::BX);
        $this->assertSame([1, '', 0, 0], [$r->p, $r->g, $r->skip, $r->upper]);
        $this->assertSame(0, $r->proposed);
    }

    // AC04：A の案件の画面の「担当者への依頼」に、相手の企業の人数の列が無い
    public function test_ac04_source_case_page_has_no_partner_counts(): void
    {
        $this->guideB2($this->referral());
        $this->as(self::SES1)->get("/cases/{$this->cid}")->assertOk()->assertSee('担当者への依頼')->assertDontSee('案内した人数')->assertDontSee('他社 二郎')->assertDontSee('Q.Z');
    }

    // AC05：A の検索の他社の行は、B の案内・応募で変わらない
    public function test_ac05_source_search_does_not_change(): void
    {
        $stid = $this->referral();
        $snapshot = fn () => array_map(fn ($r) => [(int) $r['e']->id, $r['sent'], $r['score'], $r['pass'], $r['requested']],
            CaseSearch::rows(User::where('email', self::SES1)->first(), DB::table('case_searches')->find($this->sid))['partner']);
        $before = $snapshot();
        $this->assertContains($this->b2, array_column($before, 0));
        $this->guideB2($stid);
        $this->assertSame($before, $snapshot());
        $this->applyFor($this->b2, self::BX);
        $this->assertSame($before, $snapshot());
    }

    // AC06：B のエンジニアの見送り・辞退は、A に知らせない
    public function test_ac06_partner_skip_is_not_told_to_source(): void
    {
        $this->referral();
        $app1 = $this->applyFor($this->b1, self::BX);
        $app2 = $this->applyFor($this->b2, self::BX);
        $before = $this->toA();
        W::setStatus($app1, 'rejected', $this->user(self::BX), 'その他');
        W::setStatus($app2, 'withdrawn', $this->user(self::BX));
        $this->assertSame($before, $this->toA());
    }

    // AC07：B のエンジニアのやり取りの相手は B。今あるやり取りもマイグレーションで B に替える
    public function test_ac07_thread_partner_is_the_engineers_company(): void
    {
        $this->guideB2($this->referral());
        $eg = $this->egLogin($this->b2, 'v045b2@example.test');
        $before = $this->toA();
        $this->as($eg)->post("/cases/{$this->cid}/threads/{$this->b2}", ['body' => '架空の質問QMARK45'])->assertRedirect();
        $a = $this->sesId(self::SES1);
        $b = $this->sesId(self::SES2);
        $thread = fn () => DB::table('case_threads')->where('case_id', $this->cid)->where('engineer_id', $this->b2)->first();
        $this->assertSame($b, (int) $thread()->partner_ses_id);
        $this->assertSame($before, $this->toA());
        $this->as(self::SES1)->get("/cases/{$this->cid}/threads/{$this->b2}")->assertNotFound();
        $this->as(self::SES1)->get('/threads')->assertOk()->assertDontSee('QMARK45');
        $this->as(self::SES1)->get("/cases/{$this->cid}")->assertOk()->assertDontSee('QMARK45');
        $this->as(self::BX)->get("/cases/{$this->cid}/threads/{$this->b2}")->assertOk()->assertSee('QMARK45');

        DB::table('case_threads')->where('id', $thread()->id)->update(['partner_ses_id' => $a]);
        (include base_path('database/migrations/2026_12_09_000002_thread_partner_home.php'))->up();
        $this->assertSame([$b, $a], [(int) $thread()->partner_ses_id, (int) $thread()->partner_before]);
    }

    // AC08：推薦の知らせに、イニシャル・点数・合う点を入れない
    public function test_ac08_recommend_notice_has_only_company(): void
    {
        $this->as(self::BX)->post("/cases/{$this->cid}/recommend", ['engineer_id' => $this->b1])->assertRedirect();
        $bodies = DB::table('app_notifications')->where('title', 'like', 'エンジニアの推薦がありました%')
            ->whereIn('user_id', DB::table('users')->where('ses_id', $this->sesId(self::SES1))->where('role', 'ses')->select('id'))->pluck('body');
        $this->assertNotEmpty($bodies);
        $company = DB::table('ses_companies')->where('id', $this->sesId(self::SES2))->value('name');
        foreach ($bodies as $body) {
            $this->assertStringContainsString($company, $body);
            foreach (['R.K', '点', '合う点', '他社 花子'] as $ng) $this->assertStringNotContainsString($ng, $body);
        }
    }

    // AC09：A が直接送った古い案内への返信は、A に見えず、エンジニアの企業に届く
    public function test_ac09_reply_to_old_direct_mail_goes_to_engineers_company(): void
    {
        config(['park.inbound.host' => 'imap.example.test', 'park.inbound.user' => 'x', 'park.inbound.password' => 'secret-pass']);
        $this->assertSame(1, CaseMail::send(User::where('email', self::SES1)->first(), DB::table('cases')->find($this->cid), [$this->b2 => ['subject' => '案件のご案内', 'body' => '架空の本文']], 'same'));
        $cm = DB::table('case_mails')->where('case_id', $this->cid)->where('engineer_id', $this->b2)->first();
        $token = DB::table('reply_tokens')->where('case_mail_id', $cm->id)->value('token');
        $raw = implode("\r\n", ['From: '.Inbound::engineerEmails($this->b2)[0], "To: park+$token@example.test", 'Subject: Re: reply', 'Date: '.date('r'),
            'Message-ID: <v045-ac09@mail.example.test>', 'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'])."\r\n\r\n架空の返信です\r\n";
        $before = $this->toA();
        $id = Inbound::ingest($raw, 'file')['id'];
        $this->assertNotNull($id);
        $this->assertSame($before, $this->toA());
        $this->as(self::SES1)->get("/inbound/$id")->assertNotFound();
        $this->as(self::BX)->get("/inbound/$id")->assertOk();
    }

    // 古い直接案内の他社のエンジニアの行に、精査・応募・書類を出さない（レビュー M1）
    public function test_old_direct_mail_row_hides_actions_for_other_company(): void
    {
        $this->assertSame(1, CaseMail::send(User::where('email', self::SES1)->first(), DB::table('cases')->find($this->cid), [$this->b2 => ['subject' => '案件のご案内', 'body' => '架空の本文']], 'same'));
        $cm = DB::table('case_mails')->where('case_id', $this->cid)->where('engineer_id', $this->b2)->first();
        DB::table('case_mails')->where('id', $cm->id)->update(['reply' => 'interested']);
        $app = $this->applyFor($this->b2, self::BX);
        $this->as(self::SES1)->get("/cases/{$this->cid}")->assertOk()
            ->assertDontSee("/case-mails/{$cm->id}/doc/careersheet-anon")->assertDontSee("/applications/$app")->assertDontSee('応募する');
    }

    // B が案内しても、A の EG検索の列は変わらない（レビュー L4）。自社の人への案内は数える
    public function test_other_company_offer_does_not_change_source_search_column(): void
    {
        DB::table('case_searches')->where('case_id', $this->cid)->delete();
        $col = fn () => CaseBoard::page(User::where('email', self::SES1)->first(), ['progress', 'ended'], ['own', 'group'], 1)['rows']->firstWhere('id', $this->cid)->search;
        $before = $col();
        $this->assertNotSame('done', $before);
        $offer = fn (int $eid) => DB::table('case_offers')->insert(['case_id' => $this->cid, 'engineer_id' => $eid, 'score' => 50, 'sent_at' => now_str()]);
        $offer($this->b2);
        $this->assertSame($before, $col());
        $offer($this->a1);
        $this->assertSame('done', $col());
    }

    // AC18：管理者は今までどおり全部を数える・見る
    public function test_ac18_admin_still_sees_everything(): void
    {
        $this->guideB2($this->referral());
        $this->applyFor($this->b2, self::BX);
        $r = CaseBoard::adminPage(['progress', 'ended'], null, 1)['rows']->firstWhere('id', $this->cid);
        $this->assertSame(1, $r->apps);
        $this->as(self::ADMIN)->get("/cases/{$this->cid}")->assertOk()->assertSee('他社 二郎');
    }
}
