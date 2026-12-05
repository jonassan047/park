<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ids;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.36.0 エンジニアの画面（ホームの実績・「案件」の応募／問合／見送・「上位調整」）。名前・アドレスは架空
// A 社（受注 SES）と B 社。A のエンジニア E1・E2。E1 には案件 C1（募集中）・C2（募集終了）・C3（応募済み）・C4（見送り済み）の案内、C5 は E2 だけに案内
class V0360EgScreensTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    private const EG1 = 'v36e1@example.test';
    private const EG2 = 'v36e2@example.test';

    private array $w = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の案件・応募・契約は数えない
        foreach (['follow_ups', 'invoices', 'contracts', 'interviews', 'application_events', 'applications', 'case_mails', 'case_mail_replies', 'provider_mails', 'inbound_mails',
            'case_offers', 'case_search_members', 'case_search_staff', 'case_search_extras', 'case_searches', 'case_thread_posts', 'case_threads', 'ai_jobs', 'cases'] as $t) DB::table($t)->delete();

        $e1 = $this->mkEng(self::SES1, '架空 一郎', 'K.I');
        $e2 = $this->mkEng(self::SES1, '架空 二郎', 'K.J');
        $this->egLogin($e1, self::EG1);
        $this->egLogin($e2, self::EG2);

        $c = [];
        foreach ([1, 2, 3, 4, 5] as $n) $c[$n] = $this->mkCase(['title' => "架空案件V36-C{$n}"]);
        DB::table('cases')->where('id', $c[2])->update(['status' => 'closed']);
        foreach ([1, 2, 3, 4] as $n) $this->offer_($c[$n], $e1);
        $this->offer_($c[5], $e2);
        $this->app_($c[3], $e1, 'applied');
        DB::table('case_offers')->where('case_id', $c[3])->where('engineer_id', $e1)->update(['status' => 'applied']);
        DB::table('case_offers')->where('case_id', $c[4])->where('engineer_id', $e1)->update(['status' => 'declined', 'decline_reason' => 'その他']);
        $this->w = compact('e1', 'e2', 'c');
    }

    // ---------- 道具 ----------

    private function as(string $email): static
    {
        $this->flushSession();
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    private function offer_(int $case, int $eg): void
    {
        DB::table('case_offers')->insert(['case_id' => $case, 'engineer_id' => $eg, 'score' => 50, 'reasons' => '', 'missing' => '',
            'sent_by' => $this->user(self::SES1)->id, 'sent_at' => now_str()]);
    }

    private function app_(int $case, int $eg, string $status, ?int $ses = null): int
    {
        return (int) DB::table('applications')->insertGetId(['case_id' => $case, 'engineer_id' => $eg,
            'ses_id' => $ses ?? (int) DB::table('engineers')->where('id', $eg)->value('ses_id'), 'status' => $status, 'code' => Ids::next('AP'),
            'proposed_price' => 6222, 'applied_at' => now_str(), 'updated_at' => now_str()]);
    }

    private function contract_(int $app, string $status, string $start, int $price): int
    {
        $a = DB::table('applications')->find($app);
        return (int) DB::table('contracts')->insertGetId(['application_id' => $app, 'case_id' => $a->case_id, 'engineer_id' => $a->engineer_id, 'ses_id' => $a->ses_id,
            'code' => Ids::next('CT'), 'price' => $price, 'start_date' => $start, 'end_date' => '2027-03-31', 'status' => $status, 'created_at' => now_str()]);
    }

    private function code(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('code');
    }

    // 画面の本文（<main>）だけ。上のメニューや帯の外の文字は含めない
    private function main(string $url, string $as = self::EG1): string
    {
        $html = $this->as($as)->get($url)->assertOk()->getContent();
        preg_match('#<main[^>]*>.*</main>#s', $html, $m);
        return $m[0] ?? '';
    }

    private function offerStatus(int $case): string
    {
        return (string) DB::table('case_offers')->where('case_id', $case)->where('engineer_id', $this->w['e1'])->value('status');
    }

    private function appCount(int $case): int
    {
        return DB::table('applications')->where('case_id', $case)->where('engineer_id', $this->w['e1'])->count();
    }

    // ---------- ホームの実績 ----------

    public function test_t1_home_results_without_money(): void
    {
        $now = $this->app_($this->mkCase(['title' => '架空今の契約']), $this->w['e1'], 'won');
        $old = $this->app_($this->mkCase(['title' => '架空前の所属の契約'], self::SES2), $this->w['e1'], 'won', $this->sesId(self::SES2));
        $k1 = $this->contract_($now, 'active', '2027-01-04', 7333);
        $k2 = $this->contract_($old, 'ended', '2027-02-01', 8444);

        $main = $this->main('/eg');
        $this->assertSame(1, preg_match('#<h2>実績</h2>.*?</section>#s', $main, $m));
        $card = $m[0];
        foreach ([$k1, $k2] as $k) {
            $row = DB::table('contracts')->find($k);
            $this->assertStringContainsString($row->code, $card);
            $this->assertStringContainsString($this->code('cases', $row->case_id), $card);
        }
        $this->assertLessThan(strpos($card, $this->code('contracts', $k2)), strpos($card, $this->code('contracts', $k1))); // 契約中が先
        foreach (['7,333', '8,444', self::PROV_NAME, '架空 二郎'] as $x) $this->assertStringNotContainsString($x, $main);

        $this->assertSame(1, preg_match('#<h2>実績</h2>.*?</section>#s', $this->main('/eg', self::EG2), $m2));
        $this->assertStringContainsString('まだありません。', $m2[0]);
    }

    public function test_contract_page_hides_money_from_engineer_only(): void
    {
        $k = $this->contract_($this->app_($this->w['c'][1], $this->w['e1'], 'won'), 'active', '2027-01-04', 7333);

        $eg = $this->main("/contracts/$k");
        foreach (['<dt>金額</dt>', '7,333', '成功報酬（税別）'] as $x) $this->assertStringNotContainsString($x, $eg);
        foreach ([self::SES1, self::ADMIN] as $who) {
            $h = $this->main("/contracts/$k", $who);
            foreach (['<dt>金額</dt>', '7,333万円', '成功報酬（税別）'] as $x) $this->assertStringContainsString($x, $h);
        }
    }

    // ---------- メニュー・題・帯 ----------

    public function test_t2_names_of_menu_title_and_band(): void
    {
        foreach (['/eg/offers' => '案件', '/eg/applications' => '上位調整'] as $path => $name) {
            $h = $this->as(self::EG1)->get($path)->assertOk()->getContent();
            $this->assertStringContainsString('href="'.url($path).'" class="tab on">'.$name.'</a>', $h);
            $this->assertStringContainsString("<h1>{$name}</h1>", $h);
            $this->assertMatchesRegularExpression('#class="role-hero slim"[^>]*><p>'.$name.'</p>#', $h);
            foreach (['届いた案件', '応募・面談', '案件情報', '選考・応募情報'] as $x) $this->assertStringNotContainsString($x, $h);
        }
    }

    // ---------- 「案件」の一覧と 3 つの画面 ----------

    public function test_t3_buttons_on_each_row(): void
    {
        $main = $this->main('/eg/offers');
        $row = function (int $case) use ($main): string {
            $this->assertSame(1, preg_match('#<tr data-case="'.$case.'">.*?</tr>#s', $main, $m));
            return $m[0];
        };
        $link = fn (int $case, string $kind) => 'href="'.url("/eg/offers/$case/$kind").'"';
        $c = $this->w['c'];

        $r = $row($c[1]);
        $open = strpos($r, 'href="'.url('/cases/'.$c[1]).'">開く</a>');
        $this->assertNotFalse($open);
        foreach (['apply', 'question', 'decline'] as $kind) {
            $this->assertStringContainsString($link($c[1], $kind), $r);
            $this->assertLessThan($open, strpos($r, $link($c[1], $kind)));
        }
        $this->assertStringNotContainsString('is-off', $r);

        foreach ([2, 3, 4] as $n) {
            $r = $row($c[$n]);
            $this->assertStringNotContainsString($link($c[$n], 'apply'), $r);
            $this->assertStringNotContainsString($link($c[$n], 'decline'), $r);
            $this->assertSame(2, substr_count($r, 'btn small is-off'));
            $this->assertStringContainsString($link($c[$n], 'question'), $r);
        }
    }

    public function test_t4_apply_from_offers(): void
    {
        $c = $this->w['c'];
        $form = $this->main("/eg/offers/{$c[1]}/apply");
        $this->assertStringContainsString('name="from" value="offers"', $form);
        $this->assertStringContainsString('応募：'.$this->code('cases', $c[1]).'　架空案件V36-C1', $form);
        $this->assertSame('viewed', $this->offerStatus($c[1]));

        $this->as(self::EG1)->post("/cases/{$c[1]}/apply", ['from' => 'offers'])
            ->assertRedirect("/eg/offers/{$c[1]}/apply")->assertSessionHas('flash.type', 'bad');
        $this->assertSame(0, $this->appCount($c[1]));

        $res = $this->as(self::EG1)->post("/cases/{$c[1]}/apply", ['from' => 'offers', 'start_ok' => '1', 'price_ok' => '1', 'style_ok' => '1']);
        $app = DB::table('applications')->where('case_id', $c[1])->where('engineer_id', $this->w['e1'])->first();
        $res->assertRedirect("/applications/{$app->id}");
        $this->assertSame(1, $this->appCount($c[1]));
        $this->assertSame('applied', $this->offerStatus($c[1]));

        // 本人確認前は、理由が出てフォームが無い
        DB::table('engineers')->where('id', $this->w['e2'])->update(['self_confirmed_at' => null]);
        $h = $this->main("/eg/offers/{$c[5]}/apply", self::EG2);
        $this->assertStringContainsString('登録の内容の確認', $h);
        $this->assertStringNotContainsString('name="start_ok"', $h);
    }

    public function test_t5_question_keeps_history_and_reaches_staff(): void
    {
        $c = $this->w['c'];
        $url = "/cases/{$c[1]}/threads/{$this->w['e1']}";
        $staffNotices = fn () => DB::table('app_notifications as n')->join('users as u', 'u.id', '=', 'n.user_id')->where('u.ses_id', $this->sesId(self::SES1))->count();
        $before = $staffNotices();

        $this->as(self::EG1)->post($url, ['from' => 'offers', 'body' => '架空の質問V36'])->assertRedirect("/eg/offers/{$c[1]}/question");
        $this->assertSame(1, DB::table('case_thread_posts')->where('body', '架空の質問V36')->count());
        $this->assertGreaterThan($before, $staffNotices());
        $this->assertStringContainsString('架空の質問V36', $this->main("/eg/offers/{$c[1]}/question"));
        $this->as(self::SES1)->get('/threads')->assertOk()->assertSee('架空案件V36-C1');

        $this->as(self::SES1)->post($url, ['body' => '架空の返事V36'])->assertRedirect($url);
        $this->assertStringContainsString('問合（未読 1）', $this->main('/eg/offers'));
        $this->assertStringContainsString('架空の返事V36', $this->main("/eg/offers/{$c[1]}/question"));
        $this->assertSame(0, DB::table('case_thread_posts')->where('from_side', '!=', 'eg')->where('read_by_eg', false)->count());

        // 募集を終えたあとも履歴は読める。入力欄は出ない
        DB::table('cases')->where('id', $c[1])->update(['status' => 'closed']);
        $h = $this->main("/eg/offers/{$c[1]}/question");
        $this->assertStringContainsString('架空の質問V36', $h);
        $this->assertStringNotContainsString('name="body"', $h);
        $this->assertStringNotContainsString('name="body"', $this->main("/eg/offers/{$c[2]}/question"));
    }

    public function test_t6_decline_from_offers(): void
    {
        $c = $this->w['c'];
        $this->assertStringContainsString('name="reason"', $this->main("/eg/offers/{$c[1]}/decline"));
        $this->as(self::EG1)->post("/cases/{$c[1]}/decline", ['from' => 'offers', 'reason' => '時期が合わない'])
            ->assertRedirect('/eg/offers')->assertSessionHas('flash.msg', '見送りました。');
        $this->assertSame('declined', $this->offerStatus($c[1]));
        $this->assertSame('時期が合わない', DB::table('case_offers')->where('case_id', $c[1])->where('engineer_id', $this->w['e1'])->value('decline_reason'));
    }

    public function test_t7_not_allowed_states_are_refused(): void
    {
        $c = $this->w['c'];
        $replies = DB::table('case_mail_replies')->count();
        $notices = DB::table('app_notifications')->count();
        foreach ([2, 3, 4] as $n) {
            foreach (['apply' => 'name="start_ok"', 'decline' => 'name="reason"'] as $kind => $field) {
                $this->assertStringNotContainsString($field, $this->main("/eg/offers/{$c[$n]}/$kind"));
            }
            $before = $this->offerStatus($c[$n]);
            $this->as(self::EG1)->post("/cases/{$c[$n]}/decline", ['from' => 'offers', 'reason' => 'その他'])
                ->assertRedirect("/eg/offers/{$c[$n]}/decline")->assertSessionHas('flash.type', 'bad');
            $this->assertSame($before, $this->offerStatus($c[$n]));
        }
        $this->as(self::EG1)->post("/cases/{$c[1]}/decline", ['reason' => '架空の理由'])->assertRedirect("/cases/{$c[1]}")->assertSessionHas('flash.type', 'bad');
        $this->assertNotSame('declined', $this->offerStatus($c[1]));
        $this->assertSame($replies, DB::table('case_mail_replies')->count());
        $this->assertSame($notices, DB::table('app_notifications')->count());

        // 見送り済みの案件は、応募もサーバーで断る
        $this->as(self::EG1)->post("/cases/{$c[4]}/apply", ['start_ok' => '1', 'price_ok' => '1', 'style_ok' => '1'])->assertSessionHas('flash.msg', '見送り済みです。');
        $this->assertSame(0, $this->appCount($c[4]));
    }

    public function test_t8_no_offer_is_404_and_other_roles_403(): void
    {
        $c = $this->w['c'];
        foreach (['apply', 'question', 'decline'] as $kind) {
            $this->as(self::EG1)->get("/eg/offers/{$c[5]}/$kind")->assertNotFound();
            foreach ([self::SES1, self::ADMIN] as $who) $this->as($who)->get("/eg/offers/{$c[1]}/$kind")->assertForbidden();
        }
        $this->as(self::EG1)->post("/cases/{$c[5]}/decline", ['reason' => 'その他'])->assertNotFound();
    }

    public function test_t9_case_page_goes_back_as_before(): void
    {
        $c = $this->w['c'];
        $this->as(self::EG1)->post("/cases/{$c[1]}/apply", [])->assertRedirect("/cases/{$c[1]}");
        $this->as(self::EG1)->post("/cases/{$c[1]}/threads/{$this->w['e1']}", ['body' => '架空の質問'])->assertRedirect("/cases/{$c[1]}#thread");
        $h = $this->main("/cases/{$c[1]}");
        $this->assertStringContainsString('name="start_ok"', $h);
        $this->assertStringContainsString('name="reason"', $h);
        $this->assertStringNotContainsString('name="from"', $h);
    }

    // ---------- 上位調整 ----------

    public function test_t10_upper_follows_what_the_staff_records(): void
    {
        $e1 = $this->w['e1'];
        $p1 = $this->app_($this->mkCase(['title' => '架空の応募だけ']), $e1, 'applied');
        $ng = $this->app_($this->mkCase(['title' => '架空の見送り']), $e1, 'rejected');
        $p2 = $this->app_($this->mkCase(['title' => '架空の面談']), $e1, 'doc_passed');

        $this->as(self::SES1)->post("/applications/$p2/interview", ['title' => '架空の面談の題', 'cand1' => '12/03 14:00〜15:00', 'style' => 'online', 'request_note' => '架空の主旨'])->assertRedirect();
        $h = $this->main('/eg/applications');
        foreach ([$p1, $ng, $p2] as $a) $this->assertStringContainsString($this->code('applications', $a), $h);
        foreach (['一次面談依頼', '架空の面談の題', '第一候補：12/03 14:00〜15:00', '架空の主旨', 'まだ記録はありません。', '架空の見送り'] as $x) $this->assertStringContainsString($x, $h);

        $iv = (int) DB::table('interviews')->where('application_id', $p2)->value('id');
        $plan = ['title' => '架空の面談の題', 'cand1' => '12/03 14:00〜15:00', 'style' => 'online', 'request_note' => '架空の主旨', 'place' => '架空の会議室'];
        $this->as(self::SES1)->post("/interviews/$iv/schedule", $plan + ['scheduled_at' => '2027-12-03T14:00'])->assertRedirect();
        $this->assertStringContainsString('2027-12-03 14:00・架空の会議室', $this->main('/eg/applications'));
        $this->as(self::SES1)->post("/interviews/$iv/schedule", $plan + ['scheduled_at' => '2027-12-04T15:30'])->assertRedirect();
        $this->assertStringContainsString('2027-12-04 15:30・架空の会議室', $this->main('/eg/applications'));

        $this->as(self::SES1)->post("/interviews/$iv/result", ['result' => 'pass', 'feedback' => '架空の感想'])->assertRedirect();
        $this->assertStringContainsString('架空の感想', $this->main('/eg/applications'));

        $this->as(self::SES1)->post("/applications/$p2/contract", ['price' => 7333, 'start_date' => '2027-01-04'])->assertRedirect();
        $k = DB::table('contracts')->where('application_id', $p2)->first();
        $h = $this->main('/eg/applications');
        $this->assertStringContainsString($k->code, $h);
        $this->assertStringContainsString('href="'.url("/contracts/{$k->id}").'"', $h);
    }

    public function test_t11_t12_upper_has_no_provider_mail_or_money(): void
    {
        $e1 = $this->w['e1'];
        $case = $this->mkCase(['title' => '架空の確認中の案件']);
        $app = $this->app_($case, $e1, 'doc_passed');
        $pm = (int) DB::table('provider_mails')->insertGetId(['case_id' => $case, 'ses_id' => $this->sesId(self::SES1), 'engineer_id' => $e1,
            'reply' => 'question', 'subject' => '件名', 'body' => '本文', 'status' => 'sent', 'sent_at' => now_str(), 'created_at' => now_str(), 'updated_at' => now_str()]);
        DB::table('inbound_mails')->insert(['source' => 'file', 'raw_hash' => str_repeat('c', 64), 'fetched_at' => now_str(), 'received_at' => now_str(),
            'status' => 'linked', 'sender_kind' => 'provider', 'case_id' => $case, 'engineer_id' => $e1, 'ses_id' => $this->sesId(self::SES1)]);
        $this->contract_($app, 'active', '2027-01-04', 7333);

        $h = $this->main('/eg/applications');
        $this->assertStringContainsString($this->code('applications', $app), $h);
        foreach (['問合せ', '/provider-mails/', '/inbound/', '/engineers/', '7,333', '6,222', '架空 二郎', self::PROV_NAME] as $x) $this->assertStringNotContainsString($x, $h);

        // 担当者の上位調整一覧は、今までどおり問合せの行が出る
        $this->as(self::SES1)->get('/ses/upper')->assertOk()->assertSee('問合せ履歴')->assertSee(url("/provider-mails/$pm"), false);
    }

    public function test_t13_version_and_manuals(): void
    {
        $this->assertSame('v0.38.10', config('park.version'));
        foreach (['engineer.md', 'engineer-steps.md'] as $f) {
            $text = file_get_contents(resource_path('manuals/'.$f));
            foreach (['応募・面談', '「届いた案件」'] as $x) $this->assertStringNotContainsString($x, $text, $f);
            $this->assertStringContainsString('上位調整', $text, $f);
        }
    }

    // ---------- レビューの指摘 ----------

    public function test_review_apply_ignores_skip_confirm_and_price(): void
    {
        $c = $this->w['c'];
        $ok = ['start_ok' => '1', 'price_ok' => '1', 'style_ok' => '1'];
        DB::table('engineers')->where('id', $this->w['e1'])->update(['self_confirmed_at' => null]);
        $this->as(self::EG1)->post("/cases/{$c[1]}/apply", $ok + ['skip_confirm' => '1'])->assertSessionHas('flash.type', 'bad');
        $this->assertSame(0, $this->appCount($c[1]));

        DB::table('engineers')->where('id', $this->w['e1'])->update(['self_confirmed_at' => now_str()]);
        DB::table('cases')->where('id', $c[1])->update(['price' => 71]);
        $this->as(self::EG1)->post("/cases/{$c[1]}/apply", $ok + ['proposed_price' => '999'])->assertRedirect();
        $this->assertEquals(71, DB::table('applications')->where('case_id', $c[1])->where('engineer_id', $this->w['e1'])->value('proposed_price'));
    }

    public function test_review_application_page_hides_memo_and_money_from_engineer(): void
    {
        $app = $this->app_($this->w['c'][1], $this->w['e1'], 'won');
        $this->contract_($app, 'active', '2027-01-04', 7333);
        foreach (['note' => '架空の内部メモ', 'won' => '契約 2027-01-04〜2027-03-31／7,333万円'] as $status => $note) {
            DB::table('application_events')->insert(['application_id' => $app, 'status' => $status, 'note' => $note, 'user_id' => $this->user(self::SES1)->id, 'at' => now_str()]);
        }
        $eg = $this->main("/applications/$app");
        foreach (['架空の内部メモ', '7,333', '6,222'] as $x) $this->assertStringNotContainsString($x, $eg);
        $ses = $this->main("/applications/$app", self::SES1);
        foreach (['架空の内部メモ', '7,333'] as $x) $this->assertStringContainsString($x, $ses);
    }

    public function test_review_distribute_notice_has_no_case_price(): void
    {
        $case = $this->mkCase(['title' => '架空の配信案件']);
        DB::table('cases')->where('id', $case)->update(['price' => 7333]);
        \App\Services\Workflow::distribute($case, [$this->w['e1']], $this->user(self::SES1));
        $bodies = DB::table('app_notifications')->where('title', 'like', 'あなたに合う案件が届きました：架空の配信案件%')->pluck('body');
        $this->assertNotEmpty($bodies->all());
        foreach ($bodies as $b) $this->assertStringNotContainsString('7,333', $b);
    }
}
