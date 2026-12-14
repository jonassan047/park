<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApplyBoard;
use App\Services\CaseSearch;
use App\Services\EgOffer;
use App\Services\Workflow as W;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.46.0 エンジニア応募状況一覧：送った時点で出す・一覧から EG／担当者を追加（PLAN-v0460.md）。
// A 社（SES1＝PARK窓口担当者、AS2＝一般担当者。受注企業）・B 社（SES2・BX。紹介の依頼を受ける）・C 社（SES3。関係ない）。名前・アドレスは架空
class V0460ApplyBoardSentTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;
    use V0270Tools;

    protected $seed = true;

    private const URL = '/ses/applications';
    private const NG = 'この案件には、いま追加できません。';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の返事・応募・配信は数えない
        foreach (['follow_ups', 'contracts', 'interviews', 'application_events', 'applications', 'case_offers', 'case_mails', 'case_mail_replies', 'provider_mails', 'case_search_staff'] as $t) DB::table($t)->delete();
    }

    // 作成画面から、チェックした自社のエンジニアに案内を送る
    private function sendEg(int $sid, int $eg, string $as = self::SES1)
    {
        $this->as($as)->post("/searches/$sid/compose", ['pick' => [$eg]])->assertRedirect("/searches/$sid/compose");
        return $this->as($as)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf($as, $sid)])->assertRedirect();
    }

    // B 社の担当者が、紹介の依頼から検索を作る。検索の id
    private function partnerSearch(int $cid, int $stid, string $as = self::BX): int
    {
        $this->as($as)->post("/cases/$cid/referral/$stid/search")->assertRedirect();
        return (int) DB::table('case_searches')->where('case_id', $cid)->where('created_by', $this->user($as)->id)->value('id');
    }

    private function counts(int $cid, string $as = self::SES1): array
    {
        $c = $this->board($as)['rows']->firstWhere('id', $cid);
        return [$c->n_total, $c->n_review, $c->n_skip, $c->n_applied];
    }

    private function add(int $cid, string $kind, string $as = self::SES1, array $q = [])
    {
        return $this->as($as)->post(self::URL."/$cid/add", ['kind' => $kind] + $q);
    }

    private function searchOf(int $cid, string $as): int
    {
        return (int) DB::table('case_searches')->where('case_id', $cid)->where('created_by', $this->user($as)->id)->value('id');
    }

    private function company(string $email): object
    {
        return DB::table('ses_companies')->find($this->sesId($email));
    }

    // v0.59.0 ［エンジニア情報］の右に、白地緑文字の［募集内容］（送った募集メールを読む）
    public function test_v059_recruit_content_button(): void
    {
        $w = $this->world();
        $this->sendEg($w['sid'], $w['a1']);
        $mid = (int) DB::table('case_mails')->where('engineer_id', $w['a1'])->value('id');
        $row = $this->egRow($this->html(self::SES1), $w['cid'], $w['a1']);
        $this->assertMatchesRegularExpression('#エンジニア情報</a></td>\s*<td class="mid"><a class="btn ghost small" href="[^"]*/case-mails/'.$mid.'/sent">募集内容</a></td>#u', $row);
        $this->as(self::SES1)->get("/case-mails/$mid/sent")->assertOk();
    }

    public function test_u1_u3_sent_mail_shows_waiting_row_and_reply_can_be_recorded(): void
    {
        $w = $this->world();
        $this->sendEg($w['sid'], $w['a1']);
        $mail = DB::table('case_mails')->where('engineer_id', $w['a1'])->first();
        $this->assertSame('none', $mail->reply);

        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->html($who);
            $this->assertStringContainsString($this->code('cases', $w['cid']), $h);
            $row = $this->egRow($h, $w['cid'], $w['a1']);
            foreach ([$this->code('engineers', $w['a1']), '自社 太郎', '返事待ち'] as $x) $this->assertStringContainsString($x, $row);
            $this->assertStringNotContainsString('応募書類作成', $row);
            $this->assertSame([1, 0, 0, 0], $this->counts($w['cid'], $who));

            $d = $this->detail($w['cid'], $w['a1'], $who);
            $this->assertStringContainsString('本人の返事を待っています。', $d);
            $this->assertStringContainsString('/case-mails/'.$mail->id.'/reply', $d);
            $this->assertStringNotContainsString('提案メールを作る', $d);
        }

        $this->as(self::AS2)->post("/case-mails/{$mail->id}/reply", ['reply' => 'interested', 'back' => 'apply', 'case' => $w['cid'], 'eg' => $w['a1']])
            ->assertRedirect(self::URL."/{$w['cid']}/{$w['a1']}");
        $this->assertStringContainsString('>応募依頼</span>', $this->detail($w['cid'], $w['a1']));
    }

    public function test_u2_distributed_only_is_waiting_then_declined(): void
    {
        $cid = $this->mkCase();
        $eg = $this->mkEng(self::SES1, '配信 二郎', 'H.N');
        W::distribute($cid, [$eg], User::find($this->user(self::SES1)->id));
        $this->assertSame(0, DB::table('case_mails')->where('case_id', $cid)->count());

        $this->assertStringContainsString('返事待ち', $this->egRow($this->html(), $cid, $eg));
        $d = $this->detail($cid, $eg);
        $this->assertStringContainsString('返事は本人が PARK の画面で行います。', $d);
        $this->assertStringNotContainsString('/reply"', $d);

        $this->assertTrue(EgOffer::decline($cid, $eg, EgOffer::DECLINE_REASONS[0], null, 'app', null)['ok']);
        $this->assertStringContainsString('見送り', $this->egRow($this->html(), $cid, $eg));
        $this->assertStringContainsString('理由：'.EgOffer::DECLINE_REASONS[0].'（エンジニア）', $this->detail($cid, $eg));
        $this->assertSame([1, 0, 1, 0], $this->counts($cid));
    }

    public function test_u4_sender_sees_only_company_staff_and_date(): void
    {
        $w = $this->world();
        $stid = $this->sendReferral($w);
        $st = DB::table('case_search_staff')->find($stid);
        $staff = DB::table('users')->find($st->staff_user_id);
        $b = $this->company(self::SES2);
        $hidden = ['辞退', '他社 花子', 'B.B', $this->code('engineers', $w['b1']), 'data-eg="'.$w['b1'].'"'];
        $check = function () use ($w, $stid, $st, $staff, $b, $hidden) {
            foreach ([self::SES1, self::AS2] as $who) {
                $t = $this->table_($this->html($who));
                foreach ([$this->code('cases', $w['cid']), $b->code, $b->name, url("/case-referrals/$stid/sent")] as $x) {
                    $this->assertStringContainsString($x, $t, $x);
                }
                foreach ($hidden as $x) $this->assertStringNotContainsString($x, $t, $x);
                $this->assertSame([1, 0, 0, 0], $this->counts($w['cid'], $who));
            }
        };
        $check();
        // B が自社のエンジニアに送る → 応募 → 辞退。どのあとも A の表は同じ
        $sid = $this->partnerSearch($w['cid'], $stid);
        $this->sendEg($sid, $w['b1'], self::BX);
        $check();
        $this->app_($w['cid'], $w['b1']);
        $check();
        $this->assertTrue(CaseSearch::decline($this->user(self::BX), DB::table('cases')->find($w['cid']), DB::table('case_search_staff')->find($stid), 'ひとこと'));
        $check();
    }

    public function test_u5_receiver_sees_the_request(): void
    {
        $w = $this->world();
        $stid = $this->sendReferral($w);
        $st = DB::table('case_search_staff')->find($stid);
        $a = $this->company(self::SES1);
        $sender = $this->user(self::SES1);
        foreach ([self::SES2, self::BX] as $who) {
            $t = $this->table_($this->html($who));
            foreach ([$this->code('cases', $w['cid']), '紹介の依頼が届きました', $a->code, $a->name, $sender->staff_code, $sender->name, fmt_date($st->sent_at), url("/cases/{$w['cid']}#referral")] as $x) {
                $this->assertStringContainsString($x, $t, $x);
            }
            foreach (['辞退', '60万円', '50万円', 'PROVRAW-MARKER-17', self::PROV_NAME, '精算幅あり架空'] as $x) $this->assertStringNotContainsString($x, $t, $x);
            $this->assertSame([0, 0, 0, 0], $this->counts($w['cid'], $who)); // 届いた依頼は数えない
        }
        $sid = $this->partnerSearch($w['cid'], $stid);
        $this->sendEg($sid, $w['b1'], self::BX);
        $this->assertStringContainsString('返事待ち', $this->egRow($this->html(self::BX), $w['cid'], $w['b1']));
        $this->assertSame([1, 0, 0, 0], $this->counts($w['cid'], self::BX));

        CaseSearch::decline($this->user(self::BX), DB::table('cases')->find($w['cid']), DB::table('case_search_staff')->find($stid), null);
        $this->assertStringContainsString('辞退', $this->table_($this->html(self::BX)));
    }

    public function test_u6_counts(): void
    {
        $cid = $this->mkCase();
        [$e1, $e2, $e3, $e4] = [$this->mkEng(self::SES1, '数え 一', 'K.I'), $this->mkEng(self::SES1, '数え 二', 'K.N'), $this->mkEng(self::SES1, '数え 三', 'K.S'), $this->mkEng(self::SES1, '数え 四', 'K.Y')];
        $this->mail($cid, $e1, 'none');
        $this->mail($cid, $e2, 'interested');
        $this->mail($cid, $e3, 'declined');
        $this->mail($cid, $e4, 'interested');
        $this->app_($cid, $e4, 'doc_passed');
        $sid = $this->search($cid);
        DB::table('case_search_staff')->insert(['search_id' => $sid, 'case_id' => $cid, 'ses_id' => $this->a(), 'created_by' => $this->user(self::SES1)->id, 'partner_ses_id' => $this->b(),
            'staff_user_id' => $this->user(self::BX)->id, 'by_hand' => true, 'checked' => false, 'sent_at' => now_str(), 'sent_by' => $this->user(self::SES1)->id, 'created_at' => now_str(), 'updated_at' => now_str()]);
        $this->assertSame([5, 1, 1, 1], $this->counts($cid));
        $this->assertSame([0, 0, 0, 0], $this->counts($cid, self::BX));
    }

    public function test_u7_add_buttons_open_the_search(): void
    {
        $cid = $this->mkCase();
        $eg = $this->mkEng(self::SES1, '追加 太郎', 'T.T');
        $this->mail($cid, $eg, 'none');
        foreach ([self::SES1, self::AS2] as $who) {
            $t = $this->table_($this->html($who));
            foreach (['エンジニアを追加', '担当者を追加', url(self::URL."/$cid/add")] as $x) $this->assertStringContainsString($x, $t);

            $this->assertSame(0, $this->searchOf($cid, $who));
            $res = $this->add($cid, 'eg', $who);
            $sid = $this->searchOf($cid, $who);
            $this->assertGreaterThan(0, $sid);
            $res->assertRedirect("/searches/$sid#add")->assertSessionHas('flash.msg', '追加するエンジニアを、一覧のチェックか下の欄で選んでください。');
            $this->add($cid, 'staff', $who)->assertRedirect("/searches/$sid#add")
                ->assertSessionHas('flash.msg', '紹介をお願いする他社の担当者を、下の欄で企業名か氏名で探して足してください。');
            $this->assertSame(1, DB::table('case_searches')->where('case_id', $cid)->where('created_by', $this->user($who)->id)->count());
            $page = $this->as($who)->get("/searches/$sid")->assertOk()->getContent();
            $this->assertStringContainsString('id="add"', $page);
            $this->assertStringContainsString('応募状況一覧に戻る', $page);
        }
        $this->add($cid, 'zzz')->assertNotFound();
    }

    public function test_u8_who_can_add(): void
    {
        $w = $this->world();
        $stid = $this->sendReferral($w);
        $t = $this->table_($this->html(self::BX));
        $this->assertStringContainsString('エンジニアを追加', $t);
        $this->assertStringNotContainsString('担当者を追加', $t);
        $this->add($w['cid'], 'staff', self::BX)->assertRedirect(self::URL)->assertSessionHas('flash.msg', self::NG);
        $res = $this->add($w['cid'], 'eg', self::BX);
        $res->assertRedirect('/searches/'.$this->searchOf($w['cid'], self::BX).'#add');

        $this->add($w['cid'], 'eg', self::SES3)->assertRedirect(self::URL)->assertSessionHas('flash.msg', self::NG);
        $this->add($w['cid'], 'eg', $this->egLogin($w['a1'], 'eg460@example.test'))->assertForbidden();

        // 依頼を辞退した B
        CaseSearch::decline($this->user(self::BX), DB::table('cases')->find($w['cid']), DB::table('case_search_staff')->find($stid), null);
        $this->assertStringNotContainsString('エンジニアを追加', $this->table_($this->html(self::BX)));
        $this->add($w['cid'], 'eg', self::BX)->assertRedirect(self::URL)->assertSessionHas('flash.msg', self::NG);

        // 募集中でない案件
        foreach (['closed', 'filled'] as $status) {
            DB::table('cases')->where('id', $w['cid'])->update(['status' => $status]);
            $t = $this->table_($this->html());
            $this->assertStringNotContainsString('エンジニアを追加', $t);
            $this->assertStringNotContainsString('担当者を追加', $t);
            foreach (['eg', 'staff'] as $kind) $this->add($w['cid'], $kind)->assertRedirect(self::URL)->assertSessionHas('flash.msg', self::NG);
        }
    }

    public function test_u9_no_double_send(): void
    {
        $w = $this->world();
        $this->sendEg($w['sid'], $w['a1']);
        $this->assertStringContainsString('送信済み', $this->as(self::SES1)->get("/searches/{$w['sid']}")->assertOk()->getContent());
        $u = User::find($this->user(self::SES1)->id);
        $c = DB::table('cases')->find($w['cid']);
        $this->assertSame([], CaseSearch::findTargets($u, $c, '自社 太郎'));

        $stid = $this->sendReferral($w);
        $before = DB::table('mail_outbox')->count();
        $res = CaseSearch::sendStaff($u, $c, DB::table('case_searches')->find($w['sid']), [$stid], '件名', '本文');
        $this->assertSame(0, $res['sent']);
        $this->assertSame($before, DB::table('mail_outbox')->count());
    }

    public function test_u10_back_to_the_list_after_sending(): void
    {
        $cid = $this->mkCase();
        $eg = $this->mkEng(self::SES1, '戻り 太郎', 'M.T');
        $q = ['f' => '1', 'state' => ['progress'], 'page' => '2'];
        $this->add($cid, 'eg', self::SES1, $q)->assertRedirect();
        $sid = $this->searchOf($cid, self::SES1);
        $this->sendEg($sid, $eg)->assertRedirect(ApplyBoard::listUrl(['f' => 1, 'state' => ['progress'], 'page' => 2]));
        $this->assertNull(session("apply_back.$sid"));

        // 許した値だけで組み直す
        $this->add($cid, 'eg', self::SES1, ['f' => '1', 'state' => [['x'], 'progress'], 'page' => 'abc'])->assertRedirect("/searches/$sid#add");
        $this->assertSame(['f' => 1, 'state' => ['progress']], session("apply_back.$sid"));

        // 案件の画面から検索し直したら、戻り先は忘れる
        $this->as(self::SES1)->post("/cases/$cid/search", [])->assertRedirect("/searches/$sid");
        $this->assertNull(session("apply_back.$sid"));
    }

    public function test_u12_admin_table_is_unchanged(): void
    {
        $cid = $this->mkCase();
        $replied = $this->mkEng(self::SES1, '返事 有', 'H.A');
        $waiting = $this->mkEng(self::SES1, '返事 無', 'H.N');
        $offered = $this->mkEng(self::SES1, '配信 有', 'H.I');
        $this->mail($cid, $replied, 'interested');
        $this->mail($cid, $waiting, 'none');
        W::distribute($cid, [$offered], User::find($this->user(self::SES1)->id));
        $referralOnly = $this->world();
        $this->sendReferral($referralOnly);

        $h = $this->as(self::ADMIN)->get('/admin/applications')->assertOk()->getContent();
        foreach (['apply-staff', 'apply-add', '返事待ち', 'エンジニアを追加', '担当者を追加', 'data-eg="'.$waiting.'"', 'data-eg="'.$offered.'"', 'data-case="'.$referralOnly['cid'].'"'] as $x) {
            $this->assertStringNotContainsString($x, $h, $x);
        }
        $rows = ApplyBoard::page($this->user(self::ADMIN), ['progress', 'ended'], 1, null)['rows'];
        $this->assertSame([$cid], $rows->pluck('id')->all());
        $this->assertSame([1, 1, 0, 0], [$rows[0]->n_total, $rows[0]->n_review, $rows[0]->n_skip, $rows[0]->n_applied]);
        foreach ([$waiting, $offered] as $e) $this->as(self::ADMIN)->get("/admin/applications/$cid/$e")->assertNotFound();
    }

    // 受注企業 A は、振った先 B のエンジニアの詳細を直に開けない。B が何をしても A の表（表示と件数）は変わらない
    public function test_b_actions_never_reach_the_sender(): void
    {
        $w = $this->world();
        $this->sendEg($w['sid'], $w['a1']); // A の表に自社の行もある状態
        $stid = $this->sendReferral($w);
        $snap = fn (string $who) => [preg_replace('/name="_token" value="[^"]*"/', '', $this->table_($this->html($who))), $this->counts($w['cid'], $who)];
        $before = [self::SES1 => $snap(self::SES1), self::AS2 => $snap(self::AS2)];
        $this->assertSame([2, 0, 0, 0], $before[self::SES1][1]);
        $same = function (string $step) use ($w, $snap, $before) {
            foreach ($before as $who => $v) {
                $this->assertSame($v, $snap($who), "$step: $who の表と件数");
                $this->as($who)->get(self::URL."/{$w['cid']}/{$w['b1']}")->assertNotFound();
            }
        };
        $same('依頼を送った直後');

        $sid = $this->partnerSearch($w['cid'], $stid);
        $this->sendEg($sid, $w['b1'], self::BX);
        $same('B が自社のエンジニアに案内');
        $this->detail($w['cid'], $w['b1'], self::BX); // B 自身は開ける

        $mail = DB::table('case_mails')->where('engineer_id', $w['b1'])->value('id');
        $this->as(self::BX)->post("/case-mails/$mail/reply", ['reply' => 'interested'])->assertRedirect();
        $same('B のエンジニアが応募依頼');
        $this->as(self::BX)->post("/case-mails/$mail/reply", ['reply' => 'declined'])->assertRedirect();
        $same('B のエンジニアが見送り');
        $this->app_($w['cid'], $w['b1']);
        $same('B が応募');
        $this->assertTrue(CaseSearch::decline($this->user(self::BX), DB::table('cases')->find($w['cid']), DB::table('case_search_staff')->find($stid), 'ひとこと'));
        $same('B が辞退');
    }

    public function test_waiting_reply_select_starts_empty(): void
    {
        $w = $this->world();
        $this->sendEg($w['sid'], $w['a1']);
        $mail = DB::table('case_mails')->where('engineer_id', $w['a1'])->first();
        foreach ([self::SES1, self::AS2] as $who) {
            $this->assertSame(1, preg_match('/<select name="reply"[^>]*>(.*?)<\/select>/s', $this->detail($w['cid'], $w['a1'], $who), $m));
            $this->assertStringContainsString(' required', $m[0]);
            preg_match_all('/<option value="([^"]*)"([^>]*)>([^<]*)<\/option>/', $m[1], $o);
            $this->assertSame(['', 'interested', 'question', 'declined'], $o[1]);
            $this->assertSame('返事を選んでください', $o[3][0]);
            foreach ($o[2] as $attr) $this->assertStringNotContainsString('selected', $attr);
        }
        // 空のまま送っても、返事は記録されない
        $this->as(self::SES1)->post("/case-mails/{$mail->id}/reply", ['reply' => '']);
        $this->assertSame('none', DB::table('case_mails')->where('id', $mail->id)->value('reply'));
        // 返事のあと（問合せ）は、空の選択肢を出さず、今の返事が選ばれる
        $this->as(self::SES1)->post("/case-mails/{$mail->id}/reply", ['reply' => 'question'])->assertRedirect();
        $d = $this->detail($w['cid'], $w['a1']);
        $this->assertStringNotContainsString('返事を選んでください', $d);
        $this->assertMatchesRegularExpression('/<option value="question"\s+selected/', $d);
    }

    // v0.46.1 SES の画面の「提案」は P提・G提に分ける。ほかの企業の案件の G提は空欄。管理者は「提案」のまま
    public function test_v0461_p_and_g_columns(): void
    {
        $w = $this->world();
        $this->sendEg($w['sid'], $w['a1']);
        $this->sendReferral($w);
        $pg = function (string $who) use ($w) {
            $c = $this->board($who)['rows']->firstWhere('id', $w['cid']);
            return [$c->n_p, $c->n_g];
        };
        $this->assertSame([1, 1], $pg(self::SES1));
        $this->assertSame([0, ''], $pg(self::BX));

        $h = $this->html(self::SES1);
        $this->assertStringContainsString('<th>P提</th><th>G提</th><th>検討</th>', $h);
        $this->assertStringNotContainsString('<th>提案</th>', $h);
        $a = $this->as(self::ADMIN)->get('/admin/applications')->assertOk()->getContent();
        $this->assertStringContainsString('<th>提案</th><th>検討</th>', $a);
        $this->assertStringNotContainsString('<th>P提</th>', $a);
    }
}
