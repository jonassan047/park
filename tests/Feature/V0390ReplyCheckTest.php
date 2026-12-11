<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseMail;
use App\Services\ProviderReply;
use App\Services\ReplyCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.39.0 D 返信内容の精査（応募したい → 提案メールの前に3段：必須・問合せ・その他条件）。PLAN.md の D1〜D9。
// 名前・本文・アドレスはすべて架空（@park.example / @example.test）。
// プレーヤー：管理者（読むだけ）・SES（A 社＝受注 SES、B 社＝パートナー）・一般担当者（同じ会社の別の人）・EG（精査の欄は出ない）
class V0390ReplyCheckTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    // 受注 SES の自社エンジニアに案内を送り、返事を「応募したい」にした組。[案件 id, エンジニア id, 案内メールの行]
    private function interested(): array
    {
        $cid = $this->mkCase();
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid), [$eid => ['subject' => '案内', 'body' => '架空の本文']], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first();
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/reply", ['reply' => 'interested', 'note' => '架空のひとこと'])->assertRedirect();
        return [$cid, $eid, DB::table('case_mails')->find($cm->id)];
    }

    private function check(int $mid, string $step, string $as = self::SES1, array $extra = [])
    {
        return $this->as($as)->post("/case-mails/$mid/check", ['step' => $step] + $extra);
    }

    private function passAll(int $mid, string $as = self::SES1): void
    {
        foreach (['required', 'question', 'other'] as $s) $this->check($mid, $s, $as)->assertRedirect();
    }

    private function cols(int $mid): array
    {
        $m = DB::table('case_mails')->find($mid);
        return [$m->check_required_at, $m->check_question_at, $m->check_other_at];
    }

    public function test_d1_d2_three_steps_in_order_then_the_proposal_mail_can_be_made(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        $url = "/ses/applications/$cid/$eid";
        $h = $this->as(self::SES1)->get($url)->assertOk()->assertSee('返信内容の精査')->assertSee('必須チェック')->assertSee('問合せチェック')->assertSee('その他条件チェック')->getContent();
        $this->assertStringContainsString('name="step" value="required"', $h);
        $this->assertStringNotContainsString('name="step" value="question"', $h, '押せるのは1段目だけ');
        $this->assertStringNotContainsString('name="step" value="other"', $h);
        $this->assertStringContainsString('disabled>提案メールを作る', $h, '精査前は［提案メールを作る］を押せない');
        // D2：精査前は下書きが作れない（サーバーでも止める）
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertRedirect("$url#reply-check")
            ->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', ReplyCheck::BLOCK);
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // 順番：2段目から押すとエラー
        $this->check($cm->id, 'question')->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', ReplyCheck::ORDER);
        $this->assertSame([null, null, null], $this->cols($cm->id));
        // 順に押す
        $this->check($cm->id, 'required', self::SES1, ['note' => '架空のメモ'])->assertRedirect("$url#reply-check");
        $first = $this->cols($cm->id)[0];
        $this->assertNotNull($first);
        $this->check($cm->id, 'required')->assertSessionHas('flash.type', 'warn'); // 済の段をもう一度：何もしない
        $this->assertSame($first, $this->cols($cm->id)[0]);
        $this->check($cm->id, 'question')->assertRedirect();
        $this->check($cm->id, 'other')->assertRedirect();
        [$a, $b, $c] = $this->cols($cm->id);
        $this->assertTrue($a && $b && $c);
        $this->assertSame((int) $this->user(self::SES1)->id, (int) DB::table('case_mails')->find($cm->id)->check_by);
        $this->as(self::SES1)->get($url)->assertOk()->assertSee('精査済（')->assertSee('架空のメモ');
        // D9：自動では進まない（下書き・応募は、押すまで作られない）
        $this->assertSame(0, DB::table('provider_mails')->where('case_id', $cid)->count() + DB::table('applications')->where('case_id', $cid)->count());
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertRedirect();
        $this->assertSame(1, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // 同じ企業の一般担当者も同じ
        $this->as(self::AS2)->get($url)->assertOk()->assertSee('精査済（');
    }

    public function test_d3_application_page_shows_the_steps_and_blocks_the_draft(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        $eg = $this->egLogin($eid, 'eg390c@example.test');
        $this->as($eg)->post("/cases/$cid/apply", ['start_ok' => '1', 'price_ok' => '1', 'style_ok' => '1'])->assertRedirect();
        $app = (int) DB::table('applications')->where('case_id', $cid)->where('engineer_id', $eid)->value('id');
        $this->assertGreaterThan(0, $app);
        $h = $this->as(self::SES1)->get("/applications/$app")->assertOk()->assertSee('返信内容の精査')->getContent();
        $this->assertStringNotContainsString('action="'.url("/case-mails/{$cm->id}/provider-draft").'"', $h);
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertSessionHas('flash.type', 'bad');
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // 応募の画面から押すと、応募の画面に戻る
        $this->check($cm->id, 'required', self::SES1, ['back' => 'app', 'app' => $app])->assertRedirect("/applications/$app#reply-check");
        $this->check($cm->id, 'question');
        $this->check($cm->id, 'other');
        $h = $this->as(self::SES1)->get("/applications/$app")->assertOk()->getContent();
        $this->assertStringContainsString('action="'.url("/case-mails/{$cm->id}/provider-draft").'"', $h);
        // エンジニアの画面には、精査の欄が出ない
        $this->as($eg)->get("/applications/$app")->assertOk()->assertDontSee('返信内容の精査');
    }

    public function test_d4_apply_record_on_the_case_page_waits_for_the_check(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        $r = $this->as(self::SES1)->get("/ses/applications/$cid/$eid")->assertOk()->assertSee('先に返信内容の精査')->getContent(); // v0.48.1 精査は、応募の内容の画面で
        $this->assertStringNotContainsString("/case-mails/{$cm->id}/submitted", $r);
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/submitted")->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', ReplyCheck::BLOCK);
        $this->assertSame(0, DB::table('applications')->where('case_id', $cid)->count());
        $this->passAll($cm->id);
        $this->as(self::SES1)->get("/ses/applications/$cid/$eid")->assertOk()->assertDontSee('先に返信内容の精査')->assertSee("/case-mails/{$cm->id}/provider-draft", false);
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/submitted")->assertRedirect();
        $this->assertSame(1, DB::table('applications')->where('case_id', $cid)->count());
    }

    public function test_d5_interested_reply_to_the_provider_cannot_be_sent_before_the_check(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        $id = ProviderReply::draftFromCaseMail($cm->id, User::find($this->user(self::SES1)->id)); // 受信メールから作った下書きと同じ抜け道
        $this->as(self::SES1)->post("/provider-mails/$id/send")->assertSessionHas('flash.msg', ReplyCheck::BLOCK);
        $this->assertSame('draft', DB::table('provider_mails')->find($id)->status);
        DB::table('provider_mails')->where('id', $id)->update(['status' => 'discarded']); // 下書きが残っていると、それが返る仕様
        // 問い合わせ（question）の下書きは、精査なしで作れて、送るのも止めない
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft", ['intent' => 'question'])->assertRedirect();
        $q = DB::table('provider_mails')->where('case_mail_id', $cm->id)->where('reply', 'question')->first();
        $this->assertNotNull($q, '問い合わせの下書きは作れる');
        $this->as(self::SES1)->post("/provider-mails/{$q->id}/send");
        $this->assertNotSame(ReplyCheck::BLOCK, session('flash.msg'));
        // 精査が済むと、止めない
        $this->passAll($cm->id);
        $this->as(self::SES1)->post("/provider-mails/$id/send");
        $this->assertNotSame(ReplyCheck::BLOCK, session('flash.msg'));
    }

    public function test_d6_partner_checks_before_asking_the_source_ses(): void
    {
        $w = $this->world();
        $cm = $this->partnerMail($w);
        $this->as(self::BX)->post("/case-mails/{$cm->id}/reply", ['reply' => 'interested', 'note' => '架空の要点'])->assertRedirect();
        $detail = "/ses/applications/{$w['cid']}/{$w['b1']}";
        $this->as(self::BX)->get($detail)->assertOk()->assertSee('返信内容の精査')->assertDontSee('name="note" maxlength="500" placeholder="ひとこと（任意）"', false);
        // v0.45.1 頼む流れは無い。精査の前は、B 自身も先方への返信を作れない
        $this->as(self::BX)->post("/case-mails/{$cm->id}/provider-draft")->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', ReplyCheck::BLOCK);
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // 受注 SES は、B のエンジニアの行の精査を押せない
        $this->check($cm->id, 'required', self::SES1)->assertForbidden();
        // 同じ会社の一般担当者が押してもよい
        $this->check($cm->id, 'required', self::BY, ['note' => '架空のメモXYZ'])->assertRedirect();
        $this->check($cm->id, 'question', self::BX)->assertRedirect();
        $this->check($cm->id, 'other', self::BX)->assertRedirect();
        // 受注 SES の案件の画面に、B の精査は出ない。返信を作るのも B だけ
        $this->as(self::SES1)->get("/cases/{$w['cid']}")->assertOk()->assertDontSee('精査済（S社）')->assertDontSee('架空のメモXYZ');
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertForbidden();
        $this->as(self::BX)->post("/case-mails/{$cm->id}/provider-draft")->assertRedirect();
        $this->assertSame(1, DB::table('provider_mails')->where('case_mail_id', $cm->id)->where('ses_id', $this->sesId(self::SES2))->count());
    }

    public function test_d7_reply_change_resets_the_check(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        $this->passAll($cm->id);
        $this->check($cm->id, 'reset')->assertSessionHas('flash.type', 'ok');
        $this->assertSame([null, null, null], $this->cols($cm->id));
        $this->passAll($cm->id);
        CaseMail::reply($cid, $eid, 'question', '質問です', 'link');
        $this->assertSame([null, null, null], $this->cols($cm->id));
        $this->assertNull(DB::table('case_mails')->find($cm->id)->check_note);
        // 応募したいでない組は、精査できない
        $this->check($cm->id, 'required')->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', ReplyCheck::NOT_INTERESTED);
        CaseMail::reply($cid, $eid, 'declined', '見送り', 'link');
        $this->assertSame([null, null, null], $this->cols($cm->id));
    }

    public function test_d8_permissions(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        // 管理者：読むだけ（見られるが、押せない。POST は 403）
        $this->check($cm->id, 'required', self::ADMIN)->assertForbidden();
        $h = $this->as(self::ADMIN)->get("/admin/applications/$cid/$eid")->assertOk()->assertSee('返信内容の精査')->getContent();
        $this->assertStringNotContainsString('name="step"', $h);
        // ほかの企業の担当者：403
        $this->check($cm->id, 'required', self::SES2)->assertForbidden();
        $this->check($cm->id, 'required', self::SES3)->assertForbidden();
        // エンジニア：入れない
        $eg = $this->egLogin($eid, 'eg390d@example.test');
        $this->check($cm->id, 'required', $eg)->assertForbidden();
        $this->assertSame([null, null, null], $this->cols($cm->id));
    }

    // 返事なしの案内を送る（自社のエンジニア）
    private function noReply(string $name = '自社 次郎', string $ini = 'A.B'): array
    {
        $cid = $this->mkCase();
        $eid = $this->mkEng(self::SES1, $name, $ini);
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid), [$eid => ['subject' => '案内', 'body' => '架空の本文']], 'same');
        return [$cid, $eid, DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first()];
    }

    public function test_h2_interested_draft_from_a_case_mail_without_reply_needs_the_check(): void
    {
        // 案内の返事が none でも、「応募したい」の下書きは、返事の記録と精査が先
        [$cid, $eid, $cm] = $this->noReply();
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertRedirect("/cases/$cid#mails")
            ->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', ReplyCheck::NEED_REPLY);
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // 問い合わせの下書きは作れる
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft", ['intent' => 'question'])->assertRedirect();
        $this->assertSame(1, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
    }

    public function test_h2_send_of_an_interested_draft_made_from_a_none_reply_is_stopped(): void
    {
        [, , $cm] = $this->noReply();
        $id = ProviderReply::draftFromCaseMail($cm->id, User::find($this->user(self::SES1)->id)); // 受信メールから作った下書きと同じ（意向 interested）
        $this->assertSame('interested', DB::table('provider_mails')->find($id)->reply);
        $this->as(self::SES1)->post("/provider-mails/$id/send")->assertSessionHas('flash.msg', ReplyCheck::NEED_REPLY);
        $this->assertSame('draft', DB::table('provider_mails')->find($id)->status);
    }

    public function test_h1_changing_the_intent_in_the_send_form_cannot_skip_the_check(): void
    {
        [$cid, $eid, $cm] = $this->interested();
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft", ['intent' => 'question'])->assertRedirect();
        $q = DB::table('provider_mails')->where('case_mail_id', $cm->id)->first();
        $this->assertSame('question', $q->reply);
        // 送るときに意向を interested に変えて保存しても、保存し直した行で見て止める
        $this->as(self::SES1)->post("/provider-mails/{$q->id}/send", ['reply' => 'interested', 'subject' => '【ご返事】x', 'body' => '架空の本文'])
            ->assertSessionHas('flash.msg', ReplyCheck::BLOCK);
        $row = DB::table('provider_mails')->find($q->id);
        $this->assertSame(['interested', 'draft'], [$row->reply, $row->status]);
    }

    public function test_m1_old_group_route_rows_are_not_blocked_and_show_no_material(): void
    {
        // v0.45.1 案件の受注 SES が前に直接送った他社のエンジニアの行（route=group）は、そのエンジニアの企業（B）が扱う。精査も B の担当者が行い、受注 SES には何も出ない
        $cid = $this->mkCase();
        $x = $this->mkEng(self::SES2, '他社 花子', 'B.B');
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid), [$x => ['subject' => '案内', 'body' => '架空の本文']], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $x)->first();
        $this->assertSame('group', $cm->route);
        CaseMail::reply($cid, $x, 'interested', '架空', 'ses');
        $cm = DB::table('case_mails')->find($cm->id);
        $this->assertTrue(ReplyCheck::applies($cm));
        $this->assertSame(ReplyCheck::BLOCK, ReplyCheck::gate($cm));
        $this->check($cm->id, 'required', self::SES1)->assertForbidden();
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertForbidden();
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        $this->as(self::SES1)->get("/cases/$cid")->assertOk()->assertDontSee('返信を精査する')->assertDontSee('他社 花子');
    }

    public function test_m3_source_ses_waits_for_the_partner_check_on_partner_rows(): void
    {
        $this->markTestSkipped('v0.45.1 受注企業は他社の分を扱わない（頼む流れが無くなった）。担当企業の精査は他のテストで見る');
        $w = $this->world();
        $cm = $this->partnerMail($w);
        $this->as(self::BX)->post("/case-mails/{$cm->id}/reply", ['reply' => 'interested'])->assertRedirect();
        // 古いデータ（精査の前に頼んだ）の形：頼んだ印はあるが、S社の精査が無い
        DB::table('case_mails')->where('id', $cm->id)->update(['handoff_at' => now_str(), 'handoff_by' => $this->user(self::BX)->id]);
        $this->as(self::SES1)->get("/cases/{$w['cid']}")->assertOk()->assertSee('パートナーの返信内容の精査が済むと')->assertDontSee('精査済（S社）');
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertRedirect("/cases/{$w['cid']}#handoffs")->assertSessionHas('flash.msg', ReplyCheck::PARTNER_BLOCK);
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // S社が精査を済ませると、作れる。送るのも同じ条件
        $this->passAll($cm->id, self::BX);
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft")->assertRedirect();
        $pm = DB::table('provider_mails')->where('case_mail_id', $cm->id)->first();
        $this->assertNotNull($pm);
        DB::table('case_mails')->where('id', $cm->id)->update(['check_other_at' => null]);
        $this->as(self::SES1)->post("/provider-mails/{$pm->id}/send")->assertRedirect("/cases/{$w['cid']}#handoffs")->assertSessionHas('flash.msg', ReplyCheck::PARTNER_BLOCK);
        $this->assertSame('draft', DB::table('provider_mails')->find($pm->id)->status);
    }

    public function test_d_question_and_declined_intents_are_not_blocked(): void
    {
        // 問い合わせ・見送りの意向は、精査なしで作れる（返事なしの案内でも）
        [$cid, $eid, $cm] = $this->noReply('自社 三郎', 'A.C');
        $this->assertNull(ReplyCheck::gate($cm, 'question'));
        $this->assertNull(ReplyCheck::gate($cm, 'declined'));
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft", ['intent' => 'question'])->assertRedirect();
        $this->assertSame(1, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
    }
}
