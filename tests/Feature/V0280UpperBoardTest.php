<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ids;
use App\Services\UpperBoard;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// v0.28.0 SES・担当者の「上位調整一覧」と、面談の依頼・日程、契約する（PLAN 5 章）。
// A 社（ses1＝PARK窓口担当者、AS2＝一般担当者）・B 社（ses2・BX）・C 社（ses3）。名前・アドレスは架空
class V0280UpperBoardTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    private const URL = '/ses/upper';
    private const EMPTY_TEXT = 'プロバイダーが承認した（書類通過の）貴社のエンジニアの応募は、まだありません。';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の応募・やり取りは数えない
        foreach (['follow_ups', 'contracts', 'interviews', 'application_events', 'applications', 'case_mails', 'case_mail_replies', 'provider_mails', 'inbound_mails'] as $t) DB::table($t)->delete();
    }

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    // ---------- 道具 ----------

    private function app_(int $case, int $eg, string $status = 'doc_passed', array $events = [], array $over = []): int
    {
        $id = (int) DB::table('applications')->insertGetId($over + [
            'case_id' => $case, 'engineer_id' => $eg, 'ses_id' => (int) DB::table('engineers')->where('id', $eg)->value('ses_id'),
            'status' => $status, 'code' => Ids::next('AP'), 'applied_at' => now_str(), 'updated_at' => now_str(),
        ]);
        foreach ($events ?: [$status] as $s) DB::table('application_events')->insert(['application_id' => $id, 'status' => $s, 'at' => now_str()]);
        return $id;
    }

    private function iv(int $app, int $round, array $over = []): int
    {
        return (int) DB::table('interviews')->insertGetId($over + ['application_id' => $app, 'round' => $round, 'result' => 'pending', 'qa_json' => '[]', 'created_at' => now_str()]);
    }

    private function question(int $case, int $eg, string $sentAt = '2026-11-22 10:00:00'): int
    {
        return (int) DB::table('provider_mails')->insertGetId([
            'case_id' => $case, 'ses_id' => (int) DB::table('cases')->where('id', $case)->value('source_ses_id'), 'engineer_id' => $eg,
            'reply' => 'question', 'subject' => '件名', 'body' => '本文', 'status' => 'sent', 'sent_at' => $sentAt, 'created_at' => $sentAt, 'updated_at' => $sentAt,
        ]);
    }

    private function html(string $as = self::SES1, string $query = ''): string
    {
        return $this->as($as)->get(self::URL.$query)->assertOk()->getContent();
    }

    private function table_(string $html): string
    {
        $this->assertSame(1, preg_match('/<table class="case-board upper-board">.*?<\/table>/s', $html, $m));
        return $m[0];
    }

    private function code(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('code');
    }

    private function eventCount(int $app): int
    {
        return DB::table('application_events')->where('application_id', $app)->count();
    }

    private function noticeCount(string $like): int
    {
        return DB::table('app_notifications')->where('title', 'like', $like.'%')->count();
    }

    // ---------- A 画面の形 ----------

    public function test_a1_a2_a8_a9_screen_for_both_staff(): void
    {
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->html($who);
            $this->assertStringContainsString('<p>上位調整一覧</p>', $h);
            preg_match_all('/<th\b[^>]*>(.*?)<\/th>/s', $this->table_($h), $m);
            $this->assertSame(['ID', '案件', '必須項目', '案件始動日', ''], $m[1]);
            $this->assertStringContainsString(self::EMPTY_TEXT, $h);
            $this->assertStringContainsString('<summary>表の見方</summary>', $h);
            $this->assertStringContainsString('href="'.url(self::URL).'" class="tab on"', $h);
            $this->assertStringNotContainsString('届いたメールを見る', $h); // v0.56.1 行をやめた
            $this->assertStringContainsString('v0.57.0', $h); // E1
        }
        $this->as(self::SES1)->get('/inbound')->assertOk()->assertSee('href="'.url(self::URL).'"', false);
    }

    public function test_b5_only_staff_can_open(): void
    {
        $this->as(self::ADMIN)->get(self::URL)->assertForbidden();
        $h = $this->as(self::ADMIN)->get('/admin/inbound')->assertOk()->getContent();
        $this->assertStringContainsString('受信メール', $h);
        // 管理者の下の段は、管理者の上位調整一覧（v0.35.0）。SES の画面へのリンクは出ない
        $this->assertStringContainsString('href="'.url('/admin/upper').'"', $h);
        $this->assertStringNotContainsString('href="'.url(self::URL).'"', $h);
        $eg = $this->mkEng(self::SES1, '権限 確認', 'K.K');
        $this->as($this->egLogin($eg, 'eg280@park.example'))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect();
    }

    // ---------- B 誰が出るか ----------

    public function test_b1_only_applications_that_reached_doc_passed(): void
    {
        $c = $this->mkCase();
        $e = [];
        foreach (['一番 提出', '二番 通過', '三番 面談', '四番 後落', '五番 先落'] as $i => $n) $e[] = $this->mkEng(self::SES1, $n, 'X.'.$i);
        $this->app_($c, $e[0], 'submitted');
        $this->app_($c, $e[1], 'doc_passed');
        $this->app_($c, $e[2], 'interview');
        $this->app_($c, $e[3], 'rejected', ['applied', 'doc_passed', 'rejected']);
        $this->app_($c, $e[4], 'rejected', ['applied', 'submitted', 'rejected']);
        $got = UpperBoard::page($this->user(self::SES1), 1)['rows']->firstWhere('id', $c)->egs->pluck('engineer_id')->all();
        $this->assertSame([$e[1], $e[2], $e[3]], $got);
    }

    public function test_a3_a4_rows(): void
    {
        $c = $this->mkCase(['title' => '上位調整の架空案件']);
        DB::table('cases')->where('id', $c)->update(['start_date' => '2027-01-06']);
        $e = $this->mkEng(self::SES1, '表示 一郎', 'H.I');
        $app = $this->app_($c, $e);
        $t = $this->table_($this->html());
        foreach ([$this->code('cases', $c), '上位調整の架空案件', 'Java、SQL', '2027-01-06', $this->code('engineers', $e), '表示 一郎', '書類通過',
            'まだ記録はありません。', url("/applications/$app#interview"), url("/engineers/$e")] as $x) $this->assertStringContainsString($x, $t);
        $this->assertStringNotContainsString('class="btn', $t); // 261201 の見本：一覧にボタンは置かない
        $this->assertStringNotContainsString("#contract", $t);
    }

    public function test_a5_records_are_newest_first(): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '記録 二郎', 'K.J');
        $app = $this->app_($c, $e, 'interview');
        $iv1 = $this->iv($app, 1, ['title' => '一回目の相手', 'scheduled_at' => '2026-11-18 15:00:00', 'result' => 'pass', 'feedback' => '調整可能', 'created_at' => '2026-11-10 10:00:00']);
        $q = $this->question($c, $e, '2026-11-22 10:00:00');
        $in = (int) DB::table('inbound_mails')->insertGetId(['source' => 'file', 'raw_hash' => str_repeat('a', 64), 'fetched_at' => '2026-11-23 10:00:00', 'received_at' => '2026-11-23 10:00:00',
            'status' => 'linked', 'sender_kind' => 'provider', 'case_id' => $c, 'engineer_id' => $e, 'ses_id' => $this->sesId(self::SES1)]);
        $this->iv($app, 2, ['title' => '二回目の相手', 'cand1' => '12/03 14:00〜15:00', 'style' => 'online', 'request_note' => '設計の経験', 'created_at' => '2026-11-25 10:00:00']);

        $records = UpperBoard::page($this->user(self::SES1), 1)['rows']->first()->egs->first()->records;
        $this->assertSame(['二次面談依頼', '問合せ', '問合せ', '一次面談'], array_column($records, 'kind'));
        $this->assertSame(['ー', '2026-11-23', '2026-11-22', '2026-11-18'], array_column($records, 'date'));

        $t = $this->table_($this->html());
        $this->assertStringContainsString('第一候補：12/03 14:00〜15:00　第二候補：未定　第三候補：未定　オンライン', $t);
        $this->assertSame(1, substr_count($t, '第一候補：'));
        foreach (['調整可能', '設計の経験', '問合せ履歴', url("/provider-mails/$q"), url("/inbound/$in"), url("/interviews/$iv1"), url("/applications/$app#contract")] as $x) $this->assertStringContainsString($x, $t);
    }

    public function test_b2_b3_other_company_money_and_provider_are_hidden(): void
    {
        $c = $this->mkCase();
        DB::table('cases')->where('id', $c)->update(['price' => 7331]);
        $mine = $this->mkEng(self::SES1, '自社 三郎', 'J.S');
        $other = $this->mkEng(self::SES2, '他社 花子', 'T.H');
        $app = $this->app_($c, $mine, 'won', [], ['proposed_price' => 7332]);
        $this->app_($c, $other);
        DB::table('contracts')->insert(['application_id' => $app, 'case_id' => $c, 'engineer_id' => $mine, 'ses_id' => $this->sesId(self::SES1), 'code' => Ids::next('CT'),
            'price' => 7333, 'start_date' => '2026-12-01', 'end_date' => '2027-02-28', 'status' => 'active', 'created_at' => now_str()]);
        $h = $this->html();
        $this->assertStringContainsString('自社 三郎', $h);
        $b = DB::table('ses_companies')->where('id', $this->sesId(self::SES2))->value('name');
        foreach (['他社 花子', $this->code('engineers', $other), $b, '7331', '7,331', '7332', '7,332', '7333', '7,333', self::PROV_NAME] as $x) $this->assertStringNotContainsString($x, $this->table_($h));
    }

    public function test_b4_other_source_companys_questions_are_hidden(): void
    {
        $c = $this->mkCase([], self::SES2);
        $e = $this->mkEng(self::SES1, '参加 四郎', 'S.S');
        $this->app_($c, $e);
        $q = $this->question($c, $e);
        $in = (int) DB::table('inbound_mails')->insertGetId(['source' => 'file', 'raw_hash' => str_repeat('b', 64), 'fetched_at' => now_str(), 'received_at' => now_str(),
            'status' => 'linked', 'sender_kind' => 'provider', 'case_id' => $c, 'engineer_id' => $e, 'ses_id' => $this->sesId(self::SES2)]);
        // v0.45.1 先方の返事は、そのエンジニアの担当企業（A）に届く（案件を受けた B のものではない）。A の企業の名前で出した提案メールだけが A の記録
        $t = $this->table_($this->html());
        $this->assertStringContainsString('参加 四郎', $t);
        $this->assertStringContainsString(url("/inbound/$in"), $t);
        $this->assertStringNotContainsString("/provider-mails/$q", $t); // B が出した古い提案メール（A の記録ではない）
    }

    public function test_a7_ten_per_page(): void
    {
        $e = $this->mkEng(self::SES1, '頁送 五郎', 'P.G');
        for ($i = 0; $i < 11; $i++) $this->app_($this->mkCase(), $e);
        $this->assertSame(10, substr_count($this->html(), 'class="upper-case"'));
        $h = $this->html(self::SES1, '?page=2');
        $this->assertSame(1, substr_count($h, 'class="upper-case"'));
        $this->assertStringContainsString('全11件', $h);
    }

    // ---------- C 面談の依頼・日程 ----------

    public function test_c1_c4_request_then_schedule(): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '面談 六郎', 'M.R');
        $login = $this->egLogin($e, 'eg281@park.example');
        $app = $this->app_($c, $e);

        $this->as(self::AS2)->post("/applications/$app/interview", ['title' => 'お客様担当PMとの面談', 'cand1' => '12/03 14:00〜15:00', 'cand2' => '12/04 午後',
            'cand3' => '12/05 午前', 'style' => 'online', 'scheduled_at' => '', 'request_note' => '設計の経験'])->assertRedirect();
        $iv = DB::table('interviews')->where('application_id', $app)->first();
        $this->assertSame(['お客様担当PMとの面談', '12/03 14:00〜15:00', '12/04 午後', '12/05 午前', 'online', null],
            [$iv->title, $iv->cand1, $iv->cand2, $iv->cand3, $iv->style, $iv->scheduled_at]);
        $n = DB::table('app_notifications')->where('user_id', $this->user($login)->id)->orderByDesc('id')->first();
        $this->assertStringStartsWith('面談の依頼が来ました', $n->title);
        $this->assertStringContainsString('第二候補：12/04 午後', $n->body);

        // 本人は見るだけ
        $h = $this->as($login)->get("/interviews/{$iv->id}")->assertOk()->getContent();
        foreach (['お客様担当PMとの面談', '12/03 14:00〜15:00', '設計の経験'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertStringNotContainsString("/interviews/{$iv->id}/schedule", $h);
        $this->post("/interviews/{$iv->id}/schedule", [])->assertForbidden();
        $this->as(self::SES2)->post("/interviews/{$iv->id}/schedule", [])->assertForbidden();

        $input = ['title' => $iv->title, 'cand1' => $iv->cand1, 'cand2' => $iv->cand2, 'cand3' => $iv->cand3, 'style' => 'online', 'request_note' => '設計の経験',
            'scheduled_at' => '2026-12-03T14:00', 'place' => 'オンライン'];
        $events = $this->eventCount($app);
        $this->as(self::SES1)->get("/interviews/{$iv->id}")->assertOk()->assertSee("/interviews/{$iv->id}/schedule", false);
        $this->post("/interviews/{$iv->id}/schedule", $input)->assertSessionHas('flash.type', 'ok');
        $this->assertSame($events + 1, $this->eventCount($app));
        $notices = $this->noticeCount('面談の日時が決まりました');
        $this->assertGreaterThan(0, $notices);

        $this->post("/interviews/{$iv->id}/schedule", $input)->assertSessionHas('flash.msg', '変わっていません。');
        $this->assertSame($events + 1, $this->eventCount($app));
        $this->assertSame($notices, $this->noticeCount('面談の日時が決まりました'));

        // 長すぎる入力・形の違う日時は断る
        $this->post("/interviews/{$iv->id}/schedule", ['title' => str_repeat('あ', 101)] + $input)->assertSessionHas('flash.type', 'bad');
        $this->post("/interviews/{$iv->id}/schedule", ['scheduled_at' => 'あした'] + $input)->assertSessionHas('flash.type', 'bad');

        // 終わった応募は直せない
        DB::table('applications')->where('id', $app)->update(['status' => 'rejected']);
        $this->post("/interviews/{$iv->id}/schedule", ['title' => '直し'] + $input)->assertSessionHas('flash.msg', 'この応募は終わっています。');
        $this->assertSame('お客様担当PMとの面談', DB::table('interviews')->where('id', $iv->id)->value('title'));
    }

    // ---------- D 契約 ----------

    public function test_d1_d3_contract_from_upper_list(): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '契約 七郎', 'K.N');
        $app = $this->app_($c, $e, 'interview');
        $this->assertStringContainsString(url("/applications/$app#contract"), $this->html());
        $this->as(self::SES1)->get("/applications/$app")->assertOk()->assertSee('id="contract"', false)->assertSee('契約する')->assertDontSee('成約にする');

        $input = ['price' => 60, 'start_date' => '2026-12-01'];
        $this->post("/applications/$app/contract", $input)->assertRedirect();
        $this->post("/applications/$app/contract", $input)->assertSessionHas('flash.msg', 'この応募はすでに契約になっています');
        $this->assertSame(1, DB::table('contracts')->where('application_id', $app)->count());
        $k = DB::table('contracts')->where('application_id', $app)->first();
        // 契約の一覧は CT- を出さず、「自動更新」の文字が契約の詳細へのリンク（v0.31.0）
        $this->get('/ses/contracts')->assertOk()->assertSee(url("/contracts/{$k->id}"), false);
        $t = $this->table_($this->html());
        $this->assertStringContainsString($k->code, $t);
        $this->assertStringContainsString('稼働中', $t);
        $this->assertStringNotContainsString('#contract', $t);

        $this->as(self::ADMIN)->post("/contracts/{$k->id}/end")->assertRedirect();
        $this->as(self::SES1)->get('/ses/contracts')->assertOk()->assertSee(url("/contracts/{$k->id}"), false);
        $t = $this->table_($this->html());
        $this->assertStringContainsString($k->code, $t);
        $this->assertStringContainsString('>終了</span>', $t);
    }

    // ---------- レビュー後の直し ----------

    private function caseMail(int $case, int $eg): int
    {
        return (int) DB::table('case_mails')->insertGetId(['case_id' => $case, 'engineer_id' => $eg, 'ses_id' => $this->sesId(self::SES1), 'sent_by' => $this->user(self::SES1)->id,
            'route' => 'own', 'mode' => 'same', 'subject' => '件名', 'body' => '本文', 'sent_at' => now_str(), 'token' => bin2hex(random_bytes(10)), 'reply' => 'interested']);
    }

    public static function unsentProviderReply(): array
    {
        return ['返信なし・書類通過' => [false, 'doc_passed'], '返信なし・面談調整' => [false, 'interview'], '下書き・書類通過' => [true, 'doc_passed'], '下書き・面談調整' => [true, 'interview']];
    }

    // (1) 上位調整一覧の［面談依頼を記録］［契約する］の行き先が、応募の画面にある
    #[\PHPUnit\Framework\Attributes\DataProvider('unsentProviderReply')]
    public function test_review1_forms_exist_while_provider_reply_is_unsent(bool $draft, string $status): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '直し 八郎', 'N.H');
        $app = $this->app_($c, $e, $status);
        $cm = $this->caseMail($c, $e);
        if ($draft) DB::table('provider_mails')->insert(['case_id' => $c, 'ses_id' => $this->sesId(self::SES1), 'engineer_id' => $e, 'case_mail_id' => $cm,
            'reply' => 'interested', 'subject' => '件名', 'body' => '本文', 'status' => 'draft', 'created_at' => now_str(), 'updated_at' => now_str()]);
        // EG-ID の行き先は、面談調整なら「契約する」の欄、ほかは「面談依頼」の欄（どちらも同じ応募の画面）
        $this->assertStringContainsString(url("/applications/$app".($status === 'interview' ? '#contract' : '#interview')), $this->html());
        $h = $this->as(self::SES1)->get("/applications/$app")->assertOk()->getContent();
        $this->assertStringContainsString('id="interview"', $h);
        if ($status === 'interview') $this->assertStringContainsString('id="contract"', $h);
        else $this->assertStringNotContainsString('id="contract"', $h);
    }

    public static function scheduleCardStates(): array
    {
        return ['結果待ち・進行中' => ['pending', 'interview', true], '通過ずみ' => ['pass', 'interviewed', false], '見送り' => ['fail', 'rejected', false],
            '結果待ち・辞退' => ['pending', 'withdrawn', false], '結果待ち・見送り' => ['pending', 'rejected', false], '結果待ち・成約' => ['pending', 'won', false]];
    }

    // (2) 「日程・候補」は、結果が pending で応募が終わっていないときだけ
    #[\PHPUnit\Framework\Attributes\DataProvider('scheduleCardStates')]
    public function test_review2_schedule_card_only_while_pending_and_open(string $result, string $status, bool $shown): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '表示 九郎', 'H.K');
        $app = $this->app_($c, $e, $status);
        $iv = $this->iv($app, 1, ['result' => $result]);
        foreach ([self::SES1, self::AS2, self::ADMIN] as $who) {
            $h = $this->as($who)->get("/interviews/$iv")->assertOk()->getContent();
            $this->assertSame($shown, str_contains($h, "/interviews/$iv/schedule"), "$who $result $status");
        }
    }

    // ---------- 境界 ----------

    public function test_c4_other_players_and_closed_applications(): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '権限 十郎', 'K.R');
        $app = $this->app_($c, $e, 'interview');
        $iv = $this->iv($app, 1);
        foreach ([self::SES2, self::BX, self::SES3] as $who) {
            $this->as($who)->post("/interviews/$iv/schedule", ['title' => '横から'])->assertForbidden();
            $this->as($who)->post("/applications/$app/interview", ['title' => '横から'])->assertForbidden();
            $this->as($who)->post("/applications/$app/contract", ['price' => 60, 'start_date' => '2026-12-01'])->assertForbidden();
        }
        $this->assertNull(DB::table('interviews')->where('id', $iv)->value('title'));
        $this->assertSame(1, DB::table('interviews')->where('application_id', $app)->count());
        $this->assertSame(0, DB::table('contracts')->where('application_id', $app)->count());
        foreach ([self::ADMIN, self::AS2] as $who) {
            $this->as($who)->post("/interviews/$iv/schedule", ['title' => $who])->assertSessionHas('flash.type', 'ok');
            $this->assertSame($who, DB::table('interviews')->where('id', $iv)->value('title'));
        }
        foreach (['withdrawn', 'rejected', 'won'] as $st) {
            DB::table('applications')->where('id', $app)->update(['status' => $st]);
            $this->as(self::SES1)->post("/interviews/$iv/schedule", ['title' => '直し'])->assertSessionHas('flash.msg', 'この応募は終わっています。');
        }
    }

    public function test_c1_c2_limits_and_notices(): void
    {
        $c = $this->mkCase();
        DB::table('cases')->where('id', $c)->update(['price' => 7331]);
        $e = $this->mkEng(self::SES1, '上限 十一', 'J.J');
        $this->egLogin($e, 'eg282@park.example');
        $app = $this->app_($c, $e, 'doc_passed', [], ['proposed_price' => 7332]);
        $this->as(self::SES1);
        foreach ([['title' => str_repeat('あ', 101)], ['cand1' => str_repeat('あ', 61)], ['cand3' => str_repeat('あ', 61)], ['scheduled_at' => 'あした']] as $bad) {
            $this->post("/applications/$app/interview", $bad)->assertSessionHas('flash.type', 'bad');
        }
        $this->assertSame(0, DB::table('interviews')->where('application_id', $app)->count());
        $this->assertSame('doc_passed', DB::table('applications')->where('id', $app)->value('status'));

        $this->post("/applications/$app/interview", ['title' => str_repeat('あ', 100), 'cand1' => str_repeat('い', 60), 'style' => 'other'])->assertRedirect();
        $this->assertNull(DB::table('interviews')->where('application_id', $app)->value('style'));
        $notices = DB::table('app_notifications')->where('title', 'like', '面談の依頼が来ました%')->get();
        $this->assertGreaterThan(0, $notices->count());
        foreach ($notices as $n) {
            foreach (['7331', '7332', self::PROV_NAME] as $x) $this->assertStringNotContainsString($x, $n->title.$n->body);
        }
        // 日時があれば「面談が決まりました」
        $this->post("/applications/$app/interview", ['scheduled_at' => '2026-12-10T10:00'])->assertRedirect();
        $this->assertGreaterThan(0, $this->noticeCount('面談が決まりました'));
    }

    public function test_a6_b1_b4_closed_application_and_draft_question(): void
    {
        $c = $this->mkCase();
        $e = $this->mkEng(self::SES1, '終了 十二', 'S.J');
        $app = $this->app_($c, $e, 'withdrawn', ['applied', 'doc_passed', 'withdrawn']);
        $q = $this->question($c, $e);
        DB::table('provider_mails')->where('id', $q)->update(['status' => 'draft', 'sent_at' => null]);
        $t = $this->table_($this->html(self::AS2, '?page=999'));
        $this->assertStringContainsString('終了 十二', $t);
        $this->assertStringContainsString('まだ記録はありません。', $t);
        foreach (['#interview', '#contract', '問合せ履歴'] as $x) $this->assertStringNotContainsString($x, $t);
        // B 社の担当者には出ない
        $this->assertStringNotContainsString('終了 十二', $this->html(self::BX));
    }
}
