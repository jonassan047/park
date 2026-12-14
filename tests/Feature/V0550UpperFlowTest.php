<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseMail;
use App\Services\ProviderReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.55.0 上位調整の手順変更（PLAN.md の AC01〜AC16）。V0470UpperRedesignTest が拾わない条件を確かめる。名前・アドレスはすべて架空
class V0550UpperFlowTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    private array $w;
    private string $pvMail;
    private int $eid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    // ---------- 道具 ----------

    private function pv(): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        return $this;
    }

    private function propose(): int
    {
        $this->w = $this->world();
        $eid = $this->w['a1'];
        $this->egLogin($eid, "login{$eid}@example.test");
        $cid = $this->w['cid'];
        $this->pvMail = "p{$cid}@example.test";
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid), [$eid => ['subject' => '案件のご案内', 'body' => '架空の本文']], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first();
        $id = ProviderReply::draftFromCaseMail($cm->id, User::find($this->user(self::SES1)->id), 'interested');
        $this->passReplyCheck($cm->id);
        $this->ok($this->as(self::SES1)->post("/provider-mails/$id/send"));
        return $this->eid = $eid;
    }

    private function eg(): string
    {
        return "login{$this->eid}@example.test";
    }

    private function ok($res): void
    {
        $res->assertRedirect();
        $res->assertSessionHasNoErrors();
        $this->assertNotSame('bad', session('flash.type'), (string) session('flash.msg'));
    }

    private function bad($res): void
    {
        $res->assertRedirect();
        $this->assertSame('bad', session('flash.type'), (string) session('flash.msg'));
    }

    private function token(string $action): string
    {
        foreach (DB::table('mail_outbox')->where('to_email', $this->pvMail)->orderByDesc('id')->pluck('body') as $body) {
            if (preg_match('#/p/([0-9a-f]{48})/'.$action.'\b#', $body, $m)) return $m[1];
        }
        $this->fail("プロバイダーあてのメールに {$action} のリンクが無い");
    }

    private function pvPost(string $token, string $action, array $data): string
    {
        $res = $this->pv()->post("/p/$token/$action", $data);
        $res->assertSessionHasNoErrors();
        $res->assertOk();
        return $res->getContent();
    }

    private function day(int $n): string
    {
        return now()->addDays($n)->format('Y-m-d');
    }

    private function request(string $attend = 'either'): array
    {
        return ['slots' => [['kind' => 'exact', 'date' => $this->day(5), 'from' => '10:00', 'to' => '11:00'],
            ['kind' => 'exact', 'date' => $this->day(6), 'from' => '14:00'],
            ['kind' => 'rough', 'date_r' => $this->day(7), 'part' => 'pm']],
            'style' => 'online', 'online_info' => 'https://meet.example.test/x', 'agenda' => 'V0550TOPIC', 'attend' => $attend];
    }

    private function app1(): object
    {
        return DB::table('applications')->where('case_id', $this->w['cid'])->first();
    }

    private function iv(): object
    {
        return DB::table('interviews')->where('application_id', $this->app1()->id)->orderByDesc('round')->first();
    }

    private function slotIds(): array
    {
        return DB::table('interview_slots')->where('interview_id', $this->iv()->id)->whereNull('superseded_at')->where('source', 'pv')->orderBy('seq')->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    private function sendPv(array $data = [], string $as = self::SES1)
    {
        return $this->as($as)->post('/interviews/'.$this->iv()->id.'/upper/send-pv', $data);
    }

    private function egAnswer(array $data)
    {
        return $this->as($this->eg())->post('/eg/interviews/'.$this->iv()->id.'/answer', $data);
    }

    private function page(string $who, string $url): string
    {
        return $this->as($who)->get($url)->assertOk()->getContent();
    }

    private function myTurn(string $who, string $url = '/ses/upper'): string
    {
        return preg_match('#<table class="my-turn">.*?</table>#s', $this->page($who, $url), $m) ? $m[0] : '';
    }

    private function rows(string $table): int
    {
        return preg_match('#<tbody>(.*?)</tbody>#s', $table, $m) ? substr_count($m[1], '<tr') : 0;
    }

    // 担当者（A社の2人）と管理者の上の表に、その応募がちょうど1行
    private function assertOneRow(string $label): void
    {
        foreach ([self::SES1, self::AS2] as $who) $this->assertSame(1, $this->rows($this->myTurn($who)), "{$label}：$who");
        $this->assertSame(1, $this->rows($this->myTurn(self::ADMIN, '/admin/upper')), "{$label}：管理者");
    }

    private function assertNoRow(string $label): void
    {
        foreach ([self::SES1, self::AS2] as $who) $this->assertSame(0, $this->rows($this->myTurn($who)), "{$label}：$who");
        $this->assertSame(0, $this->rows($this->myTurn(self::ADMIN, '/admin/upper')), "{$label}：管理者");
    }

    // 帯：6つの段・今の段（0 始まり）。担当者・エンジニアの両方の画面
    private function assertSteps(int $at, string $label): void
    {
        $app = $this->app1()->id;
        foreach ([[self::SES1, "/applications/$app/upper"], [$this->eg(), '/eg/interviews/'.$this->iv()->id.'/answer']] as [$who, $url]) {
            $h = $this->page($who, $url);
            $this->assertSame(1, preg_match('#<ol aria-label="面談の進み具合">(.*?)</ol>#s', $h, $m), "$label $who");
            $this->assertSame(6, substr_count($m[1], '<li'), "$label $who 段の数");
            $names = ['面談依頼（プロバイダー）', '確認・日程調整（エンジニア）', '確認・日程調整（担当者）', '日程確定（プロバイダー）', '確認（エンジニア・担当者）', '結果通知（プロバイダー）'];
            foreach ($names as $i => $n) $this->assertStringContainsString("<i>".($i + 1)."</i><span>$n</span>", $m[1], "$label $who $n");
            $this->assertStringNotContainsString('担当者の確認（同席）', $h);
            $this->assertSame(1, substr_count($m[1], 'aria-current="step"'), "$label $who");
            $this->assertMatchesRegularExpression('#<li class="now" aria-current="step"><i>'.($at + 1).'</i>#', $m[1], "$label $who 今の段は ".($at + 1));
        }
    }

    // 古い言葉が画面に残っていない（AC01・AC02）
    private function assertWords(string $label): void
    {
        $app = $this->app1()->id;
        $pages = [[self::SES1, "/applications/$app/upper"], [self::SES1, '/ses/upper'], [self::ADMIN, '/admin/upper'], [self::ADMIN, "/applications/$app/upper"],
            [$this->eg(), '/eg/applications'], [$this->eg(), '/eg/interviews/'.$this->iv()->id.'/answer']];
        foreach ($pages as [$who, $url]) {
            $h = $this->page($who, $url);
            foreach (['あなたの番', '担当者の番', 'いまの番', '番です', '先方'] as $x) $this->assertStringNotContainsString($x, $h, "$label $who $url 「{$x}」");
            $this->assertStringNotContainsString('（本人）', $h, "$label $who $url");
            $this->assertStringNotContainsString('本人に', $h, "$label $who $url");
        }
        $this->assertStringContainsString('次の対応', $this->page(self::SES1, "/applications/$app/upper"));
    }

    private function noteTexts(): string
    {
        return DB::table('app_notifications')->where(fn ($q) => $q->where('title', 'like', '%面談%')->orWhere('title', 'like', '%日程%'))->get(['title', 'body'])->map(fn ($n) => $n->title.' '.$n->body)->implode("\n")."\n"
            .DB::table('mail_outbox')->where(fn ($q) => $q->where('subject', 'like', '%面談%')->orWhere('subject', 'like', '%日程%'))->get(['subject', 'body'])->map(fn ($n) => ($n->subject ?? '').' '.$n->body)->implode("\n");
    }

    private function code(string $table, int $id): string
    {
        return (string) DB::table($table)->where("id", $id)->value("code");
    }

    // 依頼 → EG 回答 → 担当者が送る → PV 確定、を進める
    private function toStage(string $stage, string $attend = 'either'): void
    {
        $this->propose();
        $this->pvPost($this->token('interview'), 'interview', $this->request($attend));
        if ($stage === 'eg_asked') return;
        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0], $ids[1]]]));
        if ($stage === 'eg_answered') return;
        $this->ok($this->sendPv($attend === 'either' ? ['attend' => '0'] : ($attend === 'must' ? ['staff_ok' => [$ids[0]]] : [])));
        if ($stage === 'sent_pv') return;
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
    }

    // ---------- AC03・AC01・AC02：帯と言葉 ----------

    public function test_ac03_ac01_ac02_six_steps_at_every_stage_and_no_old_words(): void
    {
        $this->toStage('eg_asked');
        $this->assertSteps(1, 'eg_asked');
        $this->assertWords('eg_asked');
        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0], $ids[1]]]));
        $this->assertSteps(2, 'eg_answered');
        $this->assertWords('eg_answered');
        $this->ok($this->sendPv(['attend' => '0']));
        $this->assertSteps(3, 'sent_pv');
        $this->assertWords('sent_pv');
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        $this->assertSame('notified', $this->iv()->stage);
        $this->assertSteps(4, 'notified 面談の日の前');
        $this->assertWords('notified 前');
        $this->travelTo(now()->addDays(6));
        $this->assertSteps(5, 'notified 面談の日のあと');
        $this->assertWords('notified 後');
        // お知らせ・メールの文にも古い言葉が無い
        $t = $this->noteTexts();
        foreach (['本人', '先方', 'あなたの番'] as $x) $this->assertStringNotContainsString($x, $t, "お知らせ・メールに「{$x}」");
    }

    public function test_manuals_have_no_old_words(): void
    {
        foreach (['ses', 'engineer', 'admin'] as $f) {
            $text = file_get_contents(resource_path("manuals/$f.md")).file_get_contents(resource_path("manuals/$f-steps.md"));
            foreach (['あなたの番', '担当者の番', 'いまの番', '先方'] as $x) $this->assertStringNotContainsString($x, $text, "$f に「{$x}」");
        }
    }

    // ---------- AC04：同席の3択 ----------

    public function test_ac04_attend_required_everywhere_and_reoffer_keeps_previous(): void
    {
        $this->toStage('sent_pv', 'must');
        $tc = $this->token('confirm');
        $h = $this->pv()->get("/p/$tc/reoffer")->assertOk()->getContent();
        foreach (['must', 'no', 'either'] as $k) $this->assertStringContainsString('name="attend" value="'.$k.'"', $h);
        $this->assertMatchesRegularExpression('#value="must"[^>]*checked#', $h); // 前の値
        $noAttend = $this->request();
        unset($noAttend['attend']);
        $n = DB::table('interviews')->count();
        $this->pv()->post("/p/$tc/reoffer", $noAttend)->assertRedirect()->assertSessionHasErrors();
        $this->pv()->post("/p/$tc/reoffer", ['attend' => 'maybe'] + $this->request())->assertRedirect()->assertSessionHasErrors();
        $this->assertSame($n, DB::table('interviews')->count());
        $this->assertSame('sent_pv', $this->iv()->stage);
        // 代理記録（担当者）も必須
        $rec = ['kind' => 'interview', 'counterpart' => '架空の相手', 'style' => 'online', 'agenda' => 'REC', 'slots' => $this->request()['slots']];
        $app = $this->app1()->id;
        $res = $this->as(self::SES1)->post("/applications/$app/upper/record", $rec);
        $res->assertRedirect();
        $this->assertTrue(session('flash.type') === 'bad' || session()->has('errors'), '代理記録で attend が無いのに通った');
        $this->assertSame('sent_pv', $this->iv()->stage);
        $this->ok($this->as(self::SES1)->post("/applications/$app/upper/record", $rec + ['attend' => 'no']));
        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        $this->assertSame('no', $iv->attend_req);
        $this->assertSame(0, (int) $iv->staff_attend);
    }

    // ---------- AC06・AC07：依頼の時点で ----------

    public function test_ac06_ac07_request_reaches_engineer_and_staff_at_once(): void
    {
        $this->toStage('eg_asked', 'no');
        $app = $this->app1();
        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        $egNotes = DB::table('app_notifications')->where('user_id', $this->user($this->eg())->id)->where('title', 'like', '%面談の依頼が来ました%')->get();
        $this->assertCount(1, $egNotes);
        $egMails = [$this->eg(), (string) DB::table('engineers')->where('id', $this->eid)->value('email')];
        $mails = DB::table('mail_outbox')->where('subject', 'like', '%面談の依頼が来ました%')->whereIn('to_email', $egMails)->get();
        $this->assertSame(0, DB::table('mail_outbox')->where('subject', 'like', '%面談の依頼が来ました%')->where('to_email', self::PROV_MAIL)->count());
        $this->assertGreaterThanOrEqual(1, $mails->count());
        foreach ([$egNotes[0]->body, ...$mails->pluck('body')->all()] as $b) {
            foreach ([self::PROV_NAME, self::PROV_MAIL, "p{$this->w['cid']}@example.test", 'meet.example.test', '回答はまだ不要', '本人', '先方'] as $x) $this->assertStringNotContainsString($x, $b, "EG あて本文に $x");
            $this->assertStringContainsString('V0550TOPIC', $b);
            $this->assertStringContainsString('担当者は同席しません', $b);
        }
        // 担当者の両方の一覧（上の表と「すべての応募」）・お知らせ
        foreach ([self::SES1, self::AS2] as $who) {
            $this->assertSame(1, $this->rows($this->myTurn($who)), $who);
            $h = $this->page($who, '/ses/upper');
            $all = substr($h, (int) strpos($h, "すべての応募"));
            foreach ([$this->code("engineers", $this->eid), $this->code("cases", $this->w["cid"])] as $c) $this->assertStringContainsString($c, $all, "{$who} すべての応募にも出る");
            $this->assertStringContainsString('次の対応：', $this->page($who, "/applications/{$app->id}/upper"));
            if ($who === self::SES1) $this->assertSame(1, DB::table('app_notifications')->where('user_id', $this->user($who)->id)->where('title', 'like', '%面談の依頼が来ました%')->count(), $who); // お知らせは担当の担当者へ
        }
        $this->assertSame(1, $this->rows($this->myTurn(self::ADMIN, '/admin/upper')));
        // 他社の担当者には出ない
        $this->assertSame(0, $this->rows($this->myTurn(self::SES2)));
        $this->assertSame(0, DB::table('app_notifications')->where('user_id', $this->user(self::SES2)->id)->where('title', 'like', '%面談の依頼が来ました%')->count());
        // プロバイダーの名前・連絡先は EG の画面に出ない
        $h = $this->page($this->eg(), '/eg/interviews/'.$iv->id.'/answer');
        foreach ([self::PROV_NAME, self::PROV_MAIL, 'meet.example.test'] as $x) $this->assertStringNotContainsString($x, $h);
        foreach (['/eg/applications', '/eg'] as $u) $this->assertStringNotContainsString(self::PROV_NAME, $this->page($this->eg(), $u));
    }

    // ---------- AC08：担当者が絞る・足す・止める ----------

    public function test_ac08_staff_narrowing_none_ok_and_leaks(): void
    {
        $this->toStage('eg_answered', 'must');
        $ids = $this->slotIds();
        $this->bad($this->sendPv([]));                                  // 印0件・足した候補0件・「候補なし」の印なし
        $this->bad($this->sendPv(['staff_ok' => [999999]]));            // 聞いていない候補は受けない
        $this->bad($this->sendPv(['staff_ok' => [$ids[2]]]));           // エンジニアが○にしていない候補
        $this->bad($this->sendPv(['staff_ok' => [$ids[0]], 'comment' => '自社 太郎さんの携帯は 090-1234-5678 です']));
        $this->assertSame('eg_answered', $this->iv()->stage);          // 止まった
        $this->ok($this->sendPv(['none_ok' => 1]));                     // 候補なしで送る
        $this->assertSame('sent_pv', $this->iv()->stage);
        $body = DB::table('mail_outbox')->where('kind', 'pv-schedule')->orderByDesc('id')->value('body');
        $this->assertStringContainsString('都合が合いませんでした', $body);
        $this->assertSame(0, DB::table('interview_slots')->whereIn('id', $ids)->where('staff_ok', 1)->count());
    }

    public function test_ac08_no_attend_sends_all_ok_slots_without_marks(): void
    {
        $this->toStage('eg_answered', 'no');
        $ids = $this->slotIds();
        $h = $this->page(self::SES1, '/applications/'.$this->app1()->id.'/upper');
        $this->assertStringNotContainsString('name="staff_ok[]"', $h);
        $this->ok($this->sendPv([]));
        $c = $this->pv()->get('/p/'.$this->token('confirm').'/confirm')->assertOk()->getContent();
        foreach ([$ids[0], $ids[1]] as $id) $this->assertStringContainsString('name="slot_id" value="'.$id.'"', $c);
        $this->assertStringNotContainsString('name="slot_id" value="'.$ids[2].'"', $c);
    }

    // ---------- AC09・AC10：確定で notified・通知 ----------

    public function test_ac09_ac10_confirm_goes_straight_to_notified_with_notices(): void
    {
        $this->toStage('sent_pv');
        $before = DB::table('app_notifications')->count();
        $ids = $this->slotIds();
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        $iv = $this->iv();
        $this->assertSame('notified', $iv->stage);
        $this->assertNotNull($iv->notified_at);
        $this->assertNotSame('confirmed', $iv->stage);
        $this->assertGreaterThan($before, DB::table('app_notifications')->count());
        $eg = DB::table('app_notifications')->where('user_id', $this->user($this->eg())->id)->where('title', 'like', '%面談が決まりました%')->first();
        $st = DB::table('app_notifications')->where('user_id', $this->user(self::SES1)->id)->where('title', 'like', '%プロバイダーが面談の日時を確定しました%')->first();
        $this->assertNotNull($eg);
        $this->assertNotNull($st);
        $this->assertStringNotContainsString('通達してください', $st->body);
        $this->assertStringNotContainsString(self::PROV_NAME, $eg->body);
        $this->assertStringContainsString('meet.example.test', $eg->body);
        $this->assertStringContainsString('担当者は同席しません', $eg->body); // どちらでも良い → 担当者が「同席しない」と決めた
    }

    // ---------- AC12：⑦ 一覧から消えない ----------

    public function test_ac12_row_stays_until_contract_or_rejected(): void
    {
        $this->toStage('eg_asked');
        $this->assertOneRow('eg_asked');
        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0], $ids[1]]]));
        $this->assertOneRow('eg_answered');
        $this->ok($this->sendPv(['attend' => '0']));
        $this->assertOneRow('sent_pv');
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online']);
        $this->assertOneRow('notified 前');
        $this->travelTo(now()->addDays(6));
        $this->assertOneRow('notified 後');
        $this->pvPost($this->token('result'), 'result', ['result' => 'ok', 'start_date' => $this->day(20), 'months' => 3, 'price' => 61, 'settle_low' => 140, 'settle_high' => 180]);
        $this->assertSame('won', $this->app1()->status);
        $this->assertSame('done', $this->iv()->stage);
        $this->assertOneRow('done・未伝達');
        $app = $this->app1();
        $reply = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_ok')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $reply->id, 'text' => '合格です']));
        $this->assertOneRow('won・契約前');
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/contract", ['price' => 60, 'start_date' => $this->day(15), 'end_date' => $this->day(105), 'terms' => '架空の契約内容', 'label' => '初回',
            'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]]));
        $this->assertNoRow('契約を登録したあと');
    }

    public function test_ac12_row_disappears_when_rejected_and_stays_for_done_next(): void
    {
        // 見送り：伝えるまでは行が残り、伝えて rejected になったら消える
        $this->toStage('sent_pv');
        $this->pvPost($this->token('confirm'), 'decline', ['reason' => array_key_first(PARK_LABELS['pvDeclineReason']), 'detail' => 'D']);
        $this->assertOneRow('見送り・伝える前');
        $app = $this->app1();
        $reply = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'decline')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $reply->id, 'text' => 'RELAY']));
        $this->assertSame('rejected', $this->app1()->status);
        $this->assertNoRow('見送りを伝えたあと');
    }

    public function test_ac12_done_next_round_row_stays(): void
    {
        $this->toStage('notified');
        $this->travelTo(now()->addDays(6));
        $this->pvPost($this->token('result'), 'result', ['result' => 'next', 'comment' => '次も']);
        $this->assertSame('done', $this->iv()->stage);
        $this->assertOneRow('done・次回（未伝達）');
        $app = $this->app1();
        $reply = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_next')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $reply->id, 'text' => '通過']));
        $this->assertOneRow('done・次回（伝えたあと）');
    }

    // ---------- H3：取りやめたあと、伝えるまでエンジニアの画面は変わらない ----------

    public function test_h3_decline_hidden_when_eg_asked(): void { $this->h3('eg_asked'); }
    public function test_h3_decline_hidden_when_eg_answered(): void { $this->h3('eg_answered'); }
    public function test_h3_decline_hidden_when_sent_pv(): void { $this->h3('sent_pv'); }

    private function h3(string $stage): void
    {
        $this->toStage($stage);
        $egPages = ['/eg/applications', '/applications/'.$this->app1()->id];
        $text = fn ($u) => preg_replace('/\s+/u', ' ', strip_tags(preg_replace('#<(script|style)\b.*?</\1>#s', '', $this->page($this->eg(), $u))));
        $before = array_map($text, $egPages);
        $this->ok($this->as(self::SES1)->post('/applications/'.$this->app1()->id.'/upper/record', ['kind' => 'decline', 'reason' => array_key_first(PARK_LABELS['pvDeclineReason'])])); // プロバイダーの電話での見合わせ（代理記録）
        $this->assertSame('canceled', $this->iv()->stage, $stage);
        $this->assertSame($before, array_map($text, $egPages), "{$stage}：伝える前にエンジニアの画面が変わった");
        $h = $this->page($this->eg(), '/eg/applications');
        $this->assertStringNotContainsString('担当者が確認しています', $h, $stage);
        $this->assertStringNotContainsString('エンジニアへ未連絡', $h, $stage);
    }

    // ---------- AC13：反映前の行 ----------

    public function test_ac13_old_eg_asked_row_uses_only_marked_slots_and_old_eg_answered_needs_attend(): void
    {
        $this->toStage('eg_asked');
        $ids = $this->slotIds();
        DB::table('interviews')->where('id', $this->iv()->id)->update(['attend_req' => null, 'staff_attend' => 1]);
        DB::table('interview_slots')->where('id', $ids[0])->update(['staff_ok' => 1]);
        $h = $this->page($this->eg(), '/eg/interviews/'.$this->iv()->id.'/answer');
        $this->assertSame(1, substr_count($h, 'name="ok[]"'), '印の候補だけ');
        $this->assertStringContainsString('name="ok[]" value="'.$ids[0].'"', $h);
        $this->ok($this->egAnswer(['ok' => [$ids[0]]]));
        // ③ attend_req 空・staff_attend 空 → send-pv に attend 必須
        DB::table('interviews')->where('id', $this->iv()->id)->update(['staff_attend' => null]);
        $this->bad($this->sendPv([]));
        $this->ok($this->sendPv(['attend' => '1', 'staff_ok' => [$ids[0]]]));
        $this->assertSame('sent_pv', $this->iv()->stage);
        // sent_pv（旧）：PV の確定で新しい流れ（notified）
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online']);
        $this->assertSame('notified', $this->iv()->stage);
        // 各画面 200
        foreach ([[self::SES1, '/applications/'.$this->app1()->id.'/upper'], [self::SES1, '/ses/upper'], [self::ADMIN, '/admin/upper'], [$this->eg(), '/eg/applications']] as [$w, $u]) $this->page($w, $u);
    }

    public function test_ac13_migration_down_drops_only_attend_req(): void
    {
        $this->assertTrue(\Schema::hasColumn('interviews', 'attend_req'));
        $m = require base_path('database/migrations/2026_12_12_000001_upper_attend_req.php');
        $m->down();
        $this->assertFalse(\Schema::hasColumn('interviews', 'attend_req'));
        foreach (['staff_attend', 'stage', 'asked_at'] as $c) $this->assertTrue(\Schema::hasColumn('interviews', $c), $c);
        $m->up();
        $this->assertTrue(\Schema::hasColumn('interviews', 'attend_req'));
    }

    // ---------- AC16：立場ごと ----------

    public function test_ac16_roles(): void
    {
        $this->toStage('eg_answered', 'either');
        $app = $this->app1()->id;
        $ivid = $this->iv()->id;
        $ids = $this->slotIds();
        // 管理者：ボタンが無く、POST は 403
        $h = $this->page(self::ADMIN, "/applications/$app/upper");
        $this->assertStringNotContainsString("/interviews/$ivid/upper/send-pv", $h);
        $this->assertStringNotContainsString("/interviews/$ivid/upper/ask", $h);
        $this->assertStringContainsString('担当者が対応します', $h);
        $this->as(self::ADMIN)->post("/interviews/$ivid/upper/ask", [])->assertForbidden();
        $this->as(self::ADMIN)->post("/interviews/$ivid/upper/send-pv", ['attend' => '0'])->assertForbidden();
        $this->assertStringContainsString('SE-', $this->myTurn(self::ADMIN, '/admin/upper'));
        $this->assertStringContainsString('開く', $this->myTurn(self::ADMIN, '/admin/upper'));
        // エンジニア・他社の担当者・他社の窓口：403
        foreach ([$this->eg(), self::SES2, self::SES3, self::BX] as $who) {
            $this->as($who)->post("/interviews/$ivid/upper/ask", [])->assertForbidden();
            $this->as($who)->post("/interviews/$ivid/upper/send-pv", ['attend' => '0'])->assertForbidden();
            $this->as($who)->get("/applications/$app/upper")->assertForbidden();
        }
        $this->assertSame('eg_answered', $this->iv()->stage);
        // 一般担当者（A社の別の担当者）は同じ操作ができる
        $this->ok($this->as(self::AS2)->post("/interviews/$ivid/upper/ask", ['note' => 'AS2']));
        $this->assertSame('eg_asked', $this->iv()->stage);
        $this->ok($this->egAnswer(['ok' => [$ids[0]]]));
        $this->ok($this->sendPv(['attend' => '0'], self::AS2));
        $this->assertSame('sent_pv', $this->iv()->stage);
        // エンジニアは担当者の操作画面を見ても、担当者のボタンが無い
        $this->assertStringNotContainsString("/upper/send-pv", $this->page($this->eg(), '/eg/interviews/'.$ivid.'/answer'));
        // 他のエンジニアは別のエンジニアの回答ができない
        $other = $this->w['b1'];
        $this->egLogin($other, "login{$other}@example.test");
        $this->as("login{$other}@example.test")->get('/eg/interviews/'.$ivid.'/answer')->assertForbidden();
    }

    // ---------- AC15：振った企業（A社）には何も増えない ----------

    public function test_ac15_source_company_gets_nothing_from_partner_flow(): void
    {
        $this->w = $this->world();
        $cid = $this->w['cid'];
        $stid = $this->sendReferral($this->w);
        $b1 = $this->w['b1'];
        $this->egLogin($b1, "login{$b1}@example.test");
        $this->as(self::BX)->post("/cases/$cid/referral/$stid/search")->assertRedirect();
        $sid = (int) DB::table('case_searches')->where('case_id', $cid)->where('created_by', $this->user(self::BX)->id)->value('id');
        $this->as(self::BX)->post("/searches/$sid/compose", ['pick' => [$b1]])->assertRedirect();
        $this->as(self::BX)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf(self::BX, $sid)])->assertRedirect();
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $b1)->first();
        $bx = User::find($this->user(self::BX)->id);
        $pid = ProviderReply::draftFromCaseMail($cm->id, $bx, 'interested');
        $this->passReplyCheck($cm->id);
        $this->ok($this->as(self::BX)->post("/provider-mails/$pid/send"));
        $this->pvMail = "p{$cid}@example.test";
        $this->eid = $b1;

        $aUsers = DB::table('users')->where('ses_id', $this->sesId(self::SES1))->pluck('id');
        $count = fn () => DB::table('app_notifications')->whereIn('user_id', $aUsers)->where(fn ($q) => $q->where('title', 'like', '%面談%')->orWhere('title', 'like', '%日程%')->orWhere('title', 'like', '%プロバイダー%'))->count();
        $aMail = fn () => DB::table('mail_outbox')->whereIn('to_email', DB::table('users')->whereIn('id', $aUsers)->pluck('email'))->count();
        $n0 = [$count(), $aMail()];

        $this->pvPost($this->token('interview'), 'interview', $this->request('must'));
        $app = $this->app1();
        $this->assertSame($this->sesId(self::SES2), (int) $app->ses_id, 'B 社の応募');
        $ids = $this->slotIds();
        $check = function (string $label) use ($app, $n0, $count, $aMail) {
            foreach ([self::SES1, self::AS2] as $a) {
                $this->assertSame(0, $this->rows($this->myTurn($a)), "$label $a 表");
                $this->assertStringNotContainsString($app->code, $this->page($a, '/ses/upper'), "$label $a すべての応募");
                $this->as($a)->get("/applications/{$app->id}/upper")->assertForbidden();
            }
            $this->assertSame($n0, [$count(), $aMail()], "$label A社のお知らせ・メール");
        };
        $check('依頼');
        $this->assertSame(1, $this->rows($this->myTurn(self::BX)), 'B 社には出る');
        $this->ok($this->egAnswer(['ok' => [$ids[0], $ids[1]]]));
        $check('EG 回答');
        $this->ok($this->sendPv(['staff_ok' => [$ids[0]]], self::BX));
        $check('PV へ送付');
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        $this->assertSame('notified', $this->iv()->stage);
        $check('確定');
        foreach ([self::SES1, self::AS2] as $a) {
            $this->as($a)->post('/interviews/'.$this->iv()->id.'/upper/send-pv', ['attend' => '0'])->assertForbidden();
            $this->as($a)->post('/interviews/'.$this->iv()->id.'/upper/ask', [])->assertForbidden();
        }
    }
}
