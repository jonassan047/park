<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseBoard;
use App\Services\CaseMail;
use App\Services\Ids;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.39.0 A 新規案件の表示・B 送ったあとの行き先・C 見送りの理由（PLAN.md）。
// 名前・本文・アドレスはすべて架空（@park.example / @example.test）。
// プレーヤー：管理者・SES（A 社＝受注 SES、B 社＝紹介の依頼を受けた他社）・一般担当者（同じ会社の別の人）・EG
class V0390FlowTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        DB::table('cases')->update(['status' => 'closed']); // 見本の案件を新規案件に数えない
    }

    // ダッシュボードのその案件の行（無ければ null）
    private function row(string $as, int $cid): ?string
    {
        $h = $this->as($as)->get('/ses')->assertOk()->getContent();
        return preg_match('#<tr data-case="'.$cid.'"[^>]*>.*?</tr>#s', $h, $m) ? $m[0] : null;
    }

    private function code(int $cid): string
    {
        return (string) DB::table('cases')->where('id', $cid)->value('code');
    }

    // $as の人が、自分の検索から、エンジニア $eids（自社）に案内を送る（担当者の束は作らない）
    private function sendProperTo(int $cid, array $eids, string $as = self::SES1)
    {
        $sid = $this->search($cid, $as);
        $this->as($as)->post("/searches/$sid/compose", ['pick' => $eids])->assertRedirect();
        return $this->as($as)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf($as, $sid)]);
    }

    // ---------- A 新規案件の表示 ----------

    public function test_a1_a2_own_case_is_new_until_the_company_sends(): void
    {
        $cid = $this->mkCase();
        $a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        foreach ([self::SES1, self::AS2] as $who) { // 窓口も一般担当者も同じ
            $r = $this->row($who, $cid);
            $this->assertNotNull($r);
            $this->assertStringContainsString('class="is-new"', $r);
            $this->assertStringContainsString('<span class="new-mark">新規案件</span>', $r);
            $this->assertStringContainsString($this->code($cid), $r); // A5 ID は消えない
            $this->assertStringContainsString('十七テスト案件', $r);
        }
        // 一般担当者が送ると、窓口の一覧でも印が消える（企業単位）
        $this->sendProperTo($cid, [$a1], self::AS2)->assertRedirect();
        foreach ([self::SES1, self::AS2] as $who) {
            $r = $this->row($who, $cid);
            $this->assertNotNull($r);
            $this->assertStringNotContainsString('is-new', $r);
            $this->assertStringNotContainsString('新規案件', $r);
            $this->assertStringContainsString($this->code($cid), $r);
        }
    }

    public function test_a4_closed_draft_and_admin_have_no_new_mark(): void
    {
        $cid = $this->mkCase();
        DB::table('cases')->where('id', $cid)->update(['status' => 'closed']);
        $this->assertStringNotContainsString('is-new', (string) $this->row(self::SES1, $cid));
        DB::table('cases')->where('id', $cid)->update(['status' => 'draft']);
        $r = $this->row(self::SES1, $cid);
        $this->assertNotNull($r, '下書きは自社だけに出る');
        $this->assertStringNotContainsString('is-new', $r);
        DB::table('cases')->where('id', $cid)->update(['status' => 'open']);
        $this->assertStringContainsString('is-new', (string) $this->row(self::SES1, $cid));
        $h = $this->as(self::ADMIN)->get('/admin')->assertOk()->getContent();
        $this->assertStringNotContainsString('new-mark', $h);
        $this->assertStringNotContainsString('class="is-new"', $h);
    }

    public function test_a3_group_case_is_new_after_the_request_until_the_partner_sends(): void
    {
        $w = $this->world();
        $this->assertNull($this->row(self::SES2, $w['cid']), '依頼が届く前は行ごと出ない');
        $stid = $this->sendReferral($w);
        $this->assertStringNotContainsString('is-new', (string) $this->row(self::SES1, $w['cid']), '送った会社には、新規案件ではない');
        foreach ([self::BX, self::BY] as $who) {
            $r = $this->row($who, $w['cid']);
            $this->assertNotNull($r);
            $this->assertStringContainsString('<span class="new-mark">新規案件</span>', $r);
            $this->assertStringContainsString($this->code($w['cid']), $r);
        }
        // B 社が自社のエンジニアへ送ると消える
        $this->as(self::BX)->post("/cases/{$w['cid']}/referral/$stid/search")->assertRedirect();
        $sid = (int) DB::table('case_searches')->where('case_id', $w['cid'])->where('created_by', $this->user(self::BX)->id)->value('id');
        $this->as(self::BX)->post("/searches/$sid/compose", ['pick' => [$w['b1']]])->assertRedirect();
        $this->as(self::BX)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf(self::BX, $sid)])->assertRedirect();
        foreach ([self::BX, self::BY] as $who) $this->assertStringNotContainsString('is-new', (string) $this->row($who, $w['cid']));
    }

    public function test_a3_declined_request_is_not_new(): void
    {
        $w = $this->world();
        $stid = $this->sendReferral($w);
        $this->as(self::BX)->post("/cases/{$w['cid']}/referral/$stid/decline", ['note' => '今回は難しいです'])->assertRedirect();
        $r = $this->row(self::BX, $w['cid']);
        $this->assertNotNull($r);
        $this->assertStringNotContainsString('is-new', $r);
    }

    public function test_a_new_case_check_is_a_function_of_the_row(): void
    {
        $this->assertTrue(CaseBoard::isNew((object) ['phase' => 'search', 'status' => 'open', 'ended' => false]));
        foreach ([['sent', 'open', false], ['declined', 'open', false], ['none', 'open', false], ['search', 'closed', false], ['search', 'draft', false], ['search', 'open', true]] as [$p, $s, $e]) {
            $this->assertFalse(CaseBoard::isNew((object) ['phase' => $p, 'status' => $s, 'ended' => $e]), "$p $s");
        }
    }

    // ---------- B 送ったあとの行き先 ----------

    public function test_b1_b2_b3_after_last_send_goes_to_the_next_new_case_then_the_list(): void
    {
        $w = $this->world();                       // X（古い案件）
        $y = $this->mkCase(['title' => '十七テスト案件Y']); // Y（新しい案件）
        $sid = $w['sid'];
        $this->as(self::SES1)->post("/searches/$sid/compose", ['pick' => [$w['a1'], $w['b1']]])->assertRedirect("/searches/$sid/compose");
        // B1：担当者の束が残っていれば、次の担当者の作成画面（今までどおり）
        $this->as(self::SES1)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf(self::SES1, $sid)])->assertRedirect("/searches/$sid/compose");
        $stid = (int) DB::table('case_search_staff')->where('search_id', $sid)->value('id');
        // B2：最後を送ると、次の新規案件（Y）の「エンジニア情報絞込み」へ。メッセージに Y の ID
        $this->as(self::SES1)->post("/searches/$sid/compose/staff/$stid", ['price_text' => '60万円', 'subject' => '【紹介のお願い】X', 'body' => $this->bodyOf(self::SES1, $sid)])
            ->assertRedirect("/cases/$y")
            ->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '次の新規案件') && str_contains($f['msg'], $this->code($y)));
        $this->as(self::SES1)->get("/cases/$y")->assertOk()->assertSee('エンジニア情報絞込み');
        // B3：新規案件が残っていなければ、案件一覧
        $this->sendProperTo($y, [$w['a1']])->assertRedirect('/ses#cases')
            ->assertSessionHas('flash', fn ($f) => str_contains($f['msg'], '新規案件は残っていません'));
    }

    public function test_b5_nothing_sent_stays_on_the_case_page(): void
    {
        $w = $this->world();
        $this->mkCase(['title' => '十七テスト案件Y']);
        $sid = $w['sid'];
        $this->as(self::SES1)->post("/searches/$sid/compose", ['pick' => [$w['b1']]])->assertRedirect("/searches/$sid/compose");
        $stid = (int) DB::table('case_search_staff')->where('search_id', $sid)->value('id');
        $this->as(self::SES1)->post("/searches/$sid/compose/staff/$stid/skip")->assertRedirect("/cases/{$w['cid']}#mails");
        $this->assertSame(0, DB::table('case_mails')->where('case_id', $w['cid'])->count());
    }

    public function test_b4_partner_side_goes_to_its_next_new_case_then_the_list(): void
    {
        $w1 = $this->world();
        $st1 = $this->sendReferral($w1);
        $c2 = $this->mkCase(['title' => '十七テスト案件2']);
        $w2 = ['cid' => $c2, 'sid' => $this->search($c2), 'b1' => $w1['b1']];
        $st2 = $this->sendReferral($w2);
        // B 社の担当者 X：古い案件で自社のエンジニアへ送る → 次の新規案件（2件目）
        $this->as(self::BX)->post("/cases/{$w1['cid']}/referral/$st1/search")->assertRedirect();
        $s1 = (int) DB::table('case_searches')->where('case_id', $w1['cid'])->where('created_by', $this->user(self::BX)->id)->value('id');
        $this->as(self::BX)->post("/searches/$s1/compose", ['pick' => [$w1['b1']]])->assertRedirect();
        $this->as(self::BX)->post("/searches/$s1/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf(self::BX, $s1)])->assertRedirect("/cases/$c2");
        // 2件目も送ると、案件一覧
        $this->as(self::BX)->post("/cases/$c2/referral/$st2/search")->assertRedirect();
        $s2 = (int) DB::table('case_searches')->where('case_id', $c2)->where('created_by', $this->user(self::BX)->id)->value('id');
        $this->as(self::BX)->post("/searches/$s2/compose", ['pick' => [$w1['b1']]])->assertRedirect();
        $this->as(self::BX)->post("/searches/$s2/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf(self::BX, $s2)])->assertRedirect('/ses#cases');
    }

    // ---------- C 見送りの理由 ----------

    // 自社のエンジニアに案内を送り、返事のリンクの印（token）と、エンジニアのログインを作る
    private function linked(string $title = '十七テスト案件'): array
    {
        $cid = $this->mkCase(['title' => $title]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid), [$eid => ['subject' => '案内', 'body' => '架空の本文']], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first();
        $eg = $this->egLogin($eid, 'eg390'.$eid.'@example.test');
        return ['cid' => $cid, 'eid' => $eid, 'cm' => $cm, 'tok' => $cm->token, 'eg' => $eg];
    }

    private function offer(array $l): object
    {
        return DB::table('case_offers')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->first();
    }

    public function test_c1_link_screen_asks_for_a_reason_and_refuses_without_one(): void
    {
        $l = $this->linked();
        $this->get("/r/{$l['tok']}/declined")->assertOk()->assertSee('name="reason"', false)->assertSee('見送りの理由');
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'note' => 'ひとこと'])->assertRedirect("/r/{$l['tok']}/declined")->assertSessionHasErrors('reason');
        $this->assertNotSame('declined', $this->offer($l)->status);
        $this->assertSame('none', DB::table('case_mails')->find($l['cm']->id)->reply);
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => '架空の理由'])->assertSessionHasErrors('reason');
        $this->assertNotSame('declined', $this->offer($l)->status);
    }

    public function test_c2_c6_link_records_reason_notifies_once_and_counts_once(): void
    {
        $l = $this->linked();
        $sender = (int) $this->user(self::SES1)->id;
        $egUser = (int) $this->user($l['eg'])->id;
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => '金額が合わない'])->assertOk()->assertSee('ご返事を受け付けました');
        $o = $this->offer($l);
        $this->assertSame(['declined', '金額が合わない'], [$o->status, $o->decline_reason]);
        $m = DB::table('case_mails')->find($l['cm']->id);
        $this->assertSame(['declined', '金額が合わない', 'link'], [$m->reply, $m->reply_note, $m->reply_via]);
        $this->assertSame(1, DB::table('case_mail_replies')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->count());
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $sender)->where('title', 'like', '%さんから返事：%')->count());
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $egUser)->where('title', 'like', '見送りを受け付けました：%')->count());
        // 二重に送っても増えない（リンクでも画面でも）
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => '金額が合わない'])->assertOk();
        $this->as($l['eg'])->post("/cases/{$l['cid']}/decline", ['reason' => '時期が合わない'])->assertSessionHas('flash.type', 'bad');
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $sender)->where('title', 'like', '%さんから返事：%')->count());
        $this->assertSame(1, DB::table('case_mail_replies')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->count());
        // C3：エンジニアの画面でも見送りになり、ダッシュボードの「見送」は1人1件のまま（C6）
        $this->as($l['eg'])->get('/eg/offers')->assertOk();
        $row = CaseBoard::page($this->user(self::SES1), ['progress', 'ended'], ['own', 'group'], 1)['rows']->firstWhere('id', $l['cid']);
        $this->assertSame(1, $row->skip);
    }

    public function test_c3_other_needs_a_note(): void
    {
        $l = $this->linked();
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => 'その他', 'note' => ''])->assertSessionHasErrors('reason');
        $this->assertNotSame('declined', $this->offer($l)->status);
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => 'その他', 'note' => '架空の事情'])->assertOk();
        $this->assertSame('その他：架空の事情', DB::table('case_mails')->find($l['cm']->id)->reply_note);
        $this->assertSame('その他', $this->offer($l)->decline_reason, '集計がそろうよう、選んだ言葉だけを残す');
    }

    public function test_c_reason_sent_as_an_array_is_refused_without_an_error(): void
    {
        $l = $this->linked();
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => ['金額が合わない']])->assertRedirect("/r/{$l['tok']}/declined")->assertSessionHasErrors('reason');
        $this->assertNotSame('declined', $this->offer($l)->status);
        $this->as($l['eg'])->post("/cases/{$l['cid']}/decline", ['reason' => ['時期が合わない']])->assertSessionHas('flash.type', 'bad');
        $this->assertNotSame('declined', $this->offer($l)->status);
    }

    public function test_c4_applied_or_closed_cases_cannot_be_declined_by_link(): void
    {
        $l = $this->linked();
        DB::table('applications')->insert(['case_id' => $l['cid'], 'engineer_id' => $l['eid'], 'ses_id' => $this->sesId(self::SES1), 'status' => 'applied', 'code' => Ids::next('AP'),
            'applied_at' => now_str(), 'updated_at' => now_str()]);
        $this->get("/r/{$l['tok']}/declined")->assertOk()->assertSee('応募済みです')->assertDontSee('name="reason"', false);
        $this->post("/r/{$l['tok']}", ['answer' => 'declined', 'reason' => '金額が合わない'])->assertOk();
        $this->assertNotSame('declined', $this->offer($l)->status);
        $this->assertSame(0, DB::table('case_mail_replies')->where('case_id', $l['cid'])->count());

        $l2 = $this->linked('十七テスト案件2');
        DB::table('cases')->where('id', $l2['cid'])->update(['status' => 'closed']);
        $this->get("/r/{$l2['tok']}/declined")->assertOk()->assertSee('この案件は終了しました。')->assertDontSee('name="reason"', false);
        $this->post("/r/{$l2['tok']}", ['answer' => 'declined', 'reason' => '金額が合わない'])->assertOk();
        $this->assertNotSame('declined', $this->offer($l2)->status);
    }

    public function test_c5_screen_decline_has_the_same_result(): void
    {
        $l = $this->linked();
        $sender = (int) $this->user(self::SES1)->id;
        $this->as($l['eg'])->post("/cases/{$l['cid']}/decline", ['reason' => ''])->assertSessionHas('flash.type', 'bad');
        $this->assertNotSame('declined', $this->offer($l)->status);
        $this->as($l['eg'])->post("/cases/{$l['cid']}/decline", ['reason' => '時期が合わない', 'note' => '架空の都合'])->assertRedirect('/eg/offers');
        $m = DB::table('case_mails')->find($l['cm']->id);
        $this->assertSame(['declined', '時期が合わない：架空の都合', 'app'], [$m->reply, $m->reply_note, $m->reply_via]);
        $this->assertSame('時期が合わない', $this->offer($l)->decline_reason);
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $sender)->where('title', 'like', '%さんから返事：%')->count(), '画面の見送りでも、送った担当者に知らせる');
        $this->assertSame(1, DB::table('case_mail_replies')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->count());
    }
}
