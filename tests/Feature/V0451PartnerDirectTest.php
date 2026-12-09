<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseHandler;
use App\Services\ContractFiles;
use App\Services\Inbound;
use App\Services\UpperFlow;
use App\Services\Workflow as W;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.45.1 グループの見え方の段階2（PLAN-v0450.md 9章 AC10〜AC18）。名前・アドレスはすべて架空。
// A＝案件の受注企業（SES1 の会社）、B＝紹介の依頼を受けた企業（SES2 の会社）。b2 は B のエンジニア
class V0451PartnerDirectTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    private int $cid;
    private int $b2;
    private int $sid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        $this->cid = $this->mkCase();
        $this->b2 = $this->mkEng(self::SES2, '他社 二郎', 'Q.Z');
        $b1 = $this->mkEng(self::SES2, '他社 花子', 'R.K');
        $this->sid = $this->search($this->cid);
        $this->sendReferral(['cid' => $this->cid, 'b1' => $b1, 'sid' => $this->sid]);
    }

    private function appB(): int
    {
        return W::apply($this->cid, $this->b2, ['skip_confirm' => true], $this->user(self::BX));
    }

    // AC10：担当企業は、エンジニアの企業（応募があれば応募の企業）。B が扱う側になる
    public function test_ac10_handler_is_engineers_company(): void
    {
        $app = $this->appB();
        $this->assertSame($this->sesId(self::BX), CaseHandler::sesFor($this->cid, $this->b2));
        $b = $this->user(self::BX);
        $a = $this->user(self::SES1);
        $row = W::loadApp($app);
        $this->assertTrue(UpperFlow::isHandler($b, $row));
        $this->assertFalse(UpperFlow::isHandler($a, $row));
        $this->assertTrue(UpperFlow::canView($b, $row, null));
        $this->assertFalse(UpperFlow::canView($a, $row, null));
    }

    // AC11：B の応募の上位調整・契約を、A は開けない（B は開ける）
    public function test_ac11_source_cannot_open_partner_application_pages(): void
    {
        $app = $this->appB();
        $this->as(self::BX)->get("/applications/$app/upper")->assertOk();
        $this->as(self::SES1)->get("/applications/$app/upper")->assertStatus(403);
        $k = W::makeContract($app, ['price' => 60, 'start_date' => date('Y-m-01')], $this->user(self::BX));
        $this->as(self::BX)->get("/contracts/$k")->assertOk();
        $this->as(self::SES1)->get("/contracts/$k")->assertStatus(403);
    }

    // AC15：B が契約を登録すると、A に「獲得した」ことだけ届く（エンジニア・契約・金額は無い）
    public function test_ac15_source_gets_only_won_notice(): void
    {
        $app = $this->appB();
        $uids = DB::table('users')->where('ses_id', $this->sesId(self::SES1))->where('role', 'ses')->pluck('id');
        W::makeContract($app, ['price' => 61, 'start_date' => date('Y-m-01')], $this->user(self::BX));
        $n = DB::table('app_notifications')->whereIn('user_id', $uids)->where('title', 'like', 'グループの企業が案件を獲得しました%')->get();
        $this->assertGreaterThan(0, $n->count());
        foreach ($n as $x) {
            $text = $x->title.$x->body;
            foreach (['Q.Z', '他社 二郎', 'CT-', 'AP-', '61'] as $secret) $this->assertStringNotContainsString($secret, $text);
        }
    }

    // AC16：自社の契約では、この知らせは出ない
    public function test_ac16_no_notice_for_own_contract(): void
    {
        $a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $app = W::apply($this->cid, $a1, ['skip_confirm' => true], $this->user(self::SES1));
        W::makeContract($app, ['price' => 60, 'start_date' => date('Y-m-01')], $this->user(self::SES1));
        $this->assertSame(0, DB::table('app_notifications')->where('title', 'like', 'グループの企業が案件を獲得しました%')->count());
    }

    // AC17：既定では B にプロバイダーの金額は出ない（A と管理者には出る）。設定で許したときだけ B にも出る
    public function test_ac17_money_switch(): void
    {
        $case = DB::table('cases')->find($this->cid);
        $b = User::where('email', self::BX)->first();
        $a = User::where('email', self::SES1)->first();
        $admin = User::where('email', self::ADMIN)->first();
        $this->assertFalse(config('park.group_handler_sees_money')); // 既定は false（2026-12-09 TEZZO）
        $this->assertFalse(CaseHandler::canSeeMoney($b, $case));
        $this->assertTrue(CaseHandler::canSeeMoney($a, $case));
        $this->assertTrue(CaseHandler::canSeeMoney($admin, $case));
        config(['park.group_handler_sees_money' => true]);
        $this->assertTrue(CaseHandler::canSeeMoney($b, $case));
    }

    // 金額：B の画面に、PV の金額・案件のメモ・元のメールは出ない。初期値は A が伝えた単価（50万円。案件の金額は60万円）
    public function test_money_hidden_from_partner(): void
    {
        $app = $this->appB();
        $row = W::loadApp($app);
        $this->assertEquals(50, $row->proposed_price);
        $case = DB::table('cases')->find($this->cid);
        $this->assertEquals(50, CaseHandler::defaultPrice($case, DB::table('engineers')->find($this->b2)));

        // 先方が面談の結果で入れた単価（77.7）を、直接入れておく
        DB::table('applications')->where('id', $app)->update(['status' => 'won']);
        DB::table('pv_replies')->insert(['case_id' => $this->cid, 'engineer_id' => $this->b2, 'application_id' => $app, 'kind' => 'result_ok', 'via' => 'link',
            'data' => json_encode(['price' => 77.7, 'start_date' => date('Y-m-01')]), 'relay_needed' => 0, 'created_at' => now_str()]);

        foreach (["/applications/$app/upper", "/cases/{$this->cid}", "/applications/$app"] as $url) {
            $html = $this->as(self::BX)->get($url)->assertOk()->getContent();
            foreach (['77.7', 'PROVRAW-MARKER-17', '精算幅あり架空', 'name="pv_price"', man(60)] as $secret) $this->assertStringNotContainsString($secret, $html, "$url に $secret が出ています");
        }
        // 金額を入れずに契約を作っても、案件の金額（60）ではなく、伝えられた単価（50）
        $k = W::makeContract($app, ['start_date' => date('Y-m-01')], $this->user(self::BX));
        $this->assertEquals(50, DB::table('contracts')->where('id', $k)->value('price'));
        DB::table('contracts')->where('id', $k)->update(['pv_price' => 77.7]);
        $html = $this->as(self::BX)->get("/contracts/$k")->assertOk()->getContent();
        $this->assertStringNotContainsString('77.7', $html);
        $this->assertStringNotContainsString('name="pv_price"', $html);
        // 管理者には先方の単価が見える
        $this->assertStringContainsString('77.7', $this->as(self::ADMIN)->get("/contracts/$k")->getContent());
    }

    // AC18：プロバイダーの返事は、B のエンジニアなら B に届く（A の記録にはならない）
    public function test_ac18_provider_reply_goes_to_handler(): void
    {
        $this->appB();
        $m = (object) ['ses_id' => $this->sesId(self::SES1), 'engineer_id' => $this->b2, 'sender_kind' => 'provider', 'case_id' => $this->cid, 'case_mail_id' => null];
        $this->assertSame($this->sesId(self::BX), CaseHandler::inboundSes($m));
    }

    private function inboundRow(array $over = []): int
    {
        return (int) DB::table('inbound_mails')->insertGetId($over + ['source' => 'file', 'raw_hash' => bin2hex(random_bytes(16)), 'fetched_at' => now_str(), 'received_at' => now_str(),
            'from_email' => 'prov17@example.test', 'from_name' => '架空', 'subject' => 'Re: 架空', 'body_text' => '架空の返事です。', 'status' => 'linked',
            'case_id' => $this->cid, 'ses_id' => $this->sesId(self::SES1), 'engineer_id' => $this->b2, 'sender_kind' => 'provider']);
    }

    // H1：A が先に送った B のエンジニアへの先方の返事（ses_id は A のまま）は、B にだけ出る
    public function test_h1_provider_reply_visible_only_to_handler(): void
    {
        $this->appB();
        $id = $this->inboundRow();
        $b = $this->user(self::BX);
        $a = $this->user(self::SES1);
        $this->assertSame(1, Inbound::query($b)->where('i.id', $id)->count());
        $this->assertSame(0, Inbound::query($a)->where('i.id', $id)->count());
        $this->assertSame($this->sesId(self::BX), CaseHandler::inboundSes(DB::table('inbound_mails')->find($id)));
        // エンジニアが分からない先方の返事は、受注企業
        $id2 = $this->inboundRow(['engineer_id' => null]);
        $this->assertSame(1, Inbound::query($a)->where('i.id', $id2)->count());
        $this->assertSame(0, Inbound::query($b)->where('i.id', $id2)->count());
    }

    // M4：結果の登録・下書きは担当企業（B）に出て、A には出ない
    public function test_m4_handler_gets_draft_button_for_engineer_reply(): void
    {
        $this->appB();
        $id = $this->inboundRow(['sender_kind' => 'eg', 'ses_id' => $this->sesId(self::BX), 'from_email' => 'eg-b2@example.test']);
        $this->as(self::BX)->get("/inbound/$id")->assertOk()->assertSee('下書きを作る');
        $this->as(self::SES1)->get("/inbound/$id")->assertStatus(404);
    }

    // M2：契約書は、添付した企業と管理者だけ。A が前に添付したものを B は見られない
    public function test_m2_contract_files_only_for_uploader_company(): void
    {
        $app = $this->appB();
        $k = W::makeContract($app, ['start_date' => date('Y-m-01')], $this->user(self::BX));
        $a = $this->user(self::SES1);
        $b = $this->user(self::BX);
        $mk = fn ($u, string $label) => (int) DB::table('contract_files')->insertGetId(['contract_id' => $k, 'label' => $label, 'filename' => "$label.pdf", 'path' => "contracts/$k/$label.pdf", 'size' => 1,
            'uploaded_by' => $u->id, 'created_at' => now_str()]);
        $fa = $mk($a, 'Aの契約書');
        $fb = $mk($b, 'Bの契約書');
        $this->assertSame([$fb], ContractFiles::listFor($k, (int) $b->ses_id)->pluck('id')->map(fn ($x) => (int) $x)->all());
        $this->assertCount(2, ContractFiles::listFor($k));
        $this->assertFalse(ContractFiles::canView($b, ContractFiles::row($k, $fa)));
        $this->assertTrue(ContractFiles::canView($b, ContractFiles::row($k, $fb)));
        $this->assertTrue(ContractFiles::canView($this->user(self::ADMIN), ContractFiles::row($k, $fa)));
        $this->as(self::BX)->get("/contracts/$k/files/$fa")->assertStatus(404);
        $html = $this->as(self::BX)->get("/contracts/$k")->assertOk()->getContent();
        $this->assertStringNotContainsString('Aの契約書', $html);
        $this->assertStringContainsString('Bの契約書', $html);
    }

    // M3：A が作った下書きを B が送るとき、名乗りは B。最初の1通だけ「引き継ぎました」の一文が付く
    public function test_m3_handover_note_on_first_mail(): void
    {
        $this->appB();
        $aName = DB::table('ses_companies')->where('id', $this->sesId(self::SES1))->value('name');
        $bName = DB::table('ses_companies')->where('id', $this->sesId(self::BX))->value('name');
        $mk = fn () => (int) DB::table('provider_mails')->insertGetId(['case_id' => $this->cid, 'ses_id' => $this->sesId(self::SES1), 'provider_id' => DB::table('cases')->where('id', $this->cid)->value('provider_id'),
            'engineer_id' => $this->b2, 'reply' => 'question', 'subject' => '架空の件名', 'body' => "いつもお世話になっております。{$aName}です。\n\n架空の本文です。", 'status' => 'draft',
            'created_at' => now_str(), 'updated_at' => now_str()]);
        $id = $mk();
        $res = \App\Services\ProviderReply::send($this->user(self::BX), $id, true);
        $this->assertSame('ok', $res['type']);
        $body = (string) DB::table('mail_outbox')->orderByDesc('id')->value('body');
        $this->assertStringContainsString('引き継ぎました', $body);
        $this->assertStringContainsString("いつもお世話になっております。{$bName}です。", $body);
        $this->assertStringNotContainsString("いつもお世話になっております。{$aName}です。", $body);
        // 2通目には付けない
        $this->assertSame('ok', \App\Services\ProviderReply::send($this->user(self::BX), $mk(), true)['type']);
        $this->assertStringNotContainsString('引き継ぎました', (string) DB::table('mail_outbox')->orderByDesc('id')->value('body'));
        // 下書きの画面に注意書き
        $id3 = $mk();
        $this->as(self::BX)->get("/provider-mails/$id3")->assertOk()->assertSee('受注企業が作った下書きです');
    }

    // L5：案件票の［詳細］にも、B には先方の企業名が出る（元のメールは出ない）
    public function test_l5_sheet_shows_provider_to_partner(): void
    {
        $html = $this->as(self::BX)->get("/cases/{$this->cid}/sheet")->assertOk()->getContent();
        $this->assertStringContainsString(self::PROV_NAME, $html);
        $this->assertStringNotContainsString('PROVRAW-MARKER-17', $html);
    }
}
