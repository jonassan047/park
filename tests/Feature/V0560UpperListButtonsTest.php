<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseMail;
use App\Services\ProviderReply;
use App\Services\UpperFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.56.0 上位調整一覧のボタンは段階ごと／担当者が「エンジニアに日程を聞く」段を無くす（pv_offered を eg_asked に統合）／
// ③日程調整で候補の追加と「④を省略して⑤へ」（PLAN.md の AC1〜AC13）。名前・アドレスはすべて架空
class V0560UpperListButtonsTest extends TestCase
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

    // ---------- 道具（V0470UpperRedesignTest と同じ） ----------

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
            'style' => 'online', 'online_info' => 'https://meet.example.test/x', 'agenda' => 'V0560TOPIC', 'attend' => $attend];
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

    private function sendPv(array $data = [])
    {
        return $this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/send-pv', $data);
    }

    private function egAnswer(array $data)
    {
        return $this->as($this->eg())->post('/eg/interviews/'.$this->iv()->id.'/answer', $data);
    }

    private function record(array $data)
    {
        return $this->as(self::SES1)->post('/applications/'.$this->app1()->id.'/upper/record', $data);
    }

    private function page(string $who, string $url): string
    {
        return $this->as($who)->get($url)->assertOk()->getContent();
    }

    private function upperPage(): string
    {
        return $this->page(self::SES1, '/applications/'.$this->app1()->id.'/upper');
    }

    private function myTurn(string $who, string $url = '/ses/upper'): string
    {
        return preg_match('#<table class="my-turn">.*?</table>#s', $this->page($who, $url), $m) ? $m[0] : '';
    }

    // 「いまやること」のカード（1つだけ）
    private function nowCard(string $h): string
    {
        $this->assertSame(1, preg_match('#<section class="card now-card.*?</section>#s', $h, $m));
        return $m[0];
    }

    private function noteCount(string $email, string $like): int
    {
        return DB::table('app_notifications')->where('user_id', $this->user($email)->id)->where('title', 'like', "%$like%")->count();
    }

    // 依頼 → ここまで進める（eg_asked／eg_answered／sent_pv／notified）
    private function toStage(string $stage): array
    {
        $this->propose();
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $ids = $this->slotIds();
        if ($stage === 'eg_asked') return $ids;
        $this->ok($this->egAnswer(['ok' => [$ids[0], $ids[1]]]));
        if ($stage === 'eg_answered') return $ids;
        $this->ok($this->sendPv(['attend' => '0']));
        if ($stage === 'sent_pv') return $ids;
        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        return $ids;
    }

    // ---------- AC1・AC2・AC3 一覧のボタンと行の色 ----------

    public function test_ac1_ac2_button_per_step_and_row_color(): void
    {
        $this->propose();
        // 依頼の前（提案メールだけ）：行があれば［開く］
        $list = $this->myTurn(self::SES1);
        if ($list !== '') $this->assertStringContainsString('>開く<', $list);

        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>候補日確認<', $list);
        $this->assertStringContainsString('class="btn ghost"', $list);
        $this->assertStringNotContainsString('adjust', $list);

        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0], $ids[1]]]));
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>日程調整<', $list);
        $this->assertStringContainsString('class="btn reg"', $list);
        $this->assertStringContainsString('class="act adjust"', $list); // ③の行は太字＋クリーム色

        $this->ok($this->sendPv(['attend' => '0']));
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>提案日確認<', $list);
        $this->assertStringContainsString('class="btn ghost"', $list);
        $this->assertStringNotContainsString('adjust', $list);

        $this->pvPost($this->token('confirm'), 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>面談日確認<', $list);
        $this->assertStringContainsString('class="btn ghost"', $list);

        $this->travelTo(now()->addDays(6));
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>結果確認<', $list);
        $this->assertStringNotContainsString('class="btn ghost"', $list);
        $this->assertStringNotContainsString('class="btn reg"', $list);

        // 色の決まり（CSS）
        $css = file_get_contents(public_path('css/park.css'));
        foreach (['table.my-turn tr.adjust td { background: #fff6d8; }', 'table.my-turn a.btn.ghost'] as $x) $this->assertStringContainsString($x, $css);
    }

    public function test_ac3_question_and_relink_use_action_buttons(): void
    {
        $this->propose();
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $this->ok($this->record(['kind' => 'question', 'body' => 'V0560確認事項', 'counterpart' => '架空の相手']));
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>答える<', $list);
        $this->assertStringContainsString('class="act"', $list);
        $this->assertStringNotContainsString('>候補日確認<', $list);
        $this->assertMatchesRegularExpression('#<tbody>\s*<tr class="act">#', $list); // 一番上
    }

    // ---------- AC4・AC5 ② 担当者とエンジニアに同時に届く／閲覧だけ ----------

    public function test_ac4_ac5_request_reaches_both_and_step2_is_read_only(): void
    {
        $this->toStage('eg_asked');
        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        foreach ([self::SES1, $this->eg()] as $who) $this->assertSame(1, $this->noteCount($who, '面談の依頼が来ました'), $who);
        $this->assertSame(0, $this->noteCount(self::AS2, '面談の依頼が来ました')); // お知らせは担当の担当者だけ（V0550 と同じ）
        $body = DB::table('app_notifications')->where('user_id', $this->user(self::SES1)->id)->where('title', 'like', '%面談の依頼が来ました%')->value('body');
        $this->assertStringContainsString('エンジニアにも届いています', $body);
        $this->assertStringNotContainsString('エンジニアに日程を聞いています', $body);

        $h = $this->upperPage();
        $card = $this->nowCard($h);
        $this->assertStringContainsString('<h2>候補日確認</h2>', $card);
        $this->assertStringContainsString('V0560TOPIC', $card);
        foreach (UpperFlow::askedSlots($iv) as $s) $this->assertStringContainsString(UpperFlow::slotText($s), $card);
        $this->assertStringContainsString('担当者の同席', $card);
        $this->assertStringNotContainsString('<form', $card);
        $this->assertStringNotContainsString('/upper/send-pv', $h);
        foreach ([$h, $this->page(self::SES1, '/ses/upper'), $this->page(self::SES1, '/ses')] as $x) {
            $this->assertStringNotContainsString('エンジニアに日程を聞く', $x);
            $this->assertStringNotContainsString('エンジニアへ未連絡', $x);
        }

        // エンジニアがすぐ回答でき、回答が担当者に届いて③になる
        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0]]]));
        $this->assertSame(1, $this->noteCount(self::SES1, 'エンジニアが面談の日程を回答しました'));
        $this->assertStringContainsString('<h2>日程調整</h2>', $this->nowCard($this->upperPage()));
    }

    // ---------- AC6 pv_offered の統合 ----------

    private function migration(): object
    {
        return require database_path('migrations/2026_12_13_000000_upper_merge_pv_offered.php');
    }

    public function test_ac6_pv_offered_rows_are_merged_into_eg_asked(): void
    {
        $this->toStage('eg_asked');
        DB::table('interviews')->where('id', $this->iv()->id)->update(['stage' => 'pv_offered', 'asked_at' => null, 'attend_req' => null, 'staff_attend' => null]);
        $egNotes = $this->noteCount($this->eg(), '面談の依頼が来ました');
        $sesNotes = $this->noteCount(self::SES1, '面談の依頼が来ました');
        $mails = DB::table('mail_outbox')->count();

        $this->migration()->up();

        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        $this->assertNotNull($iv->asked_at);
        $this->assertNull($iv->asked_by);
        $this->assertSame($egNotes + 1, $this->noteCount($this->eg(), '面談の依頼が来ました'));
        $this->assertSame($sesNotes, $this->noteCount(self::SES1, '面談の依頼が来ました'));
        $this->assertSame($mails, DB::table('mail_outbox')->count());
        $this->assertStringContainsString('<h2>候補日確認</h2>', $this->nowCard($this->upperPage()));
        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0]]]));
        $this->assertSame('eg_answered', $this->iv()->stage);
    }

    // 同席の希望が空で staff_attend=1 の行は、移すときに staff_attend を空にする（聞く候補が0件にならない）
    public function test_ac6_pv_offered_with_empty_attend_req_clears_staff_attend(): void
    {
        $this->toStage('eg_asked');
        DB::table('interviews')->where('id', $this->iv()->id)->update(['stage' => 'pv_offered', 'asked_at' => null, 'attend_req' => null, 'staff_attend' => 1]);
        $this->migration()->up();
        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        $this->assertNull($iv->staff_attend);
        $this->assertCount(3, UpperFlow::askedSlots($iv));
    }

    public function test_ac6_pv_offered_of_finished_application_becomes_canceled(): void
    {
        $this->toStage('eg_asked');
        DB::table('interviews')->where('id', $this->iv()->id)->update(['stage' => 'pv_offered']);
        DB::table('applications')->where('id', $this->app1()->id)->update(['status' => 'withdrawn']);
        $egNotes = $this->noteCount($this->eg(), '面談の依頼が来ました');
        $this->migration()->up();
        $this->assertSame('canceled', $this->iv()->stage);
        $this->assertSame($egNotes, $this->noteCount($this->eg(), '面談の依頼が来ました'));
    }

    // ---------- AC7・AC9 ③ 候補の追加／④ に送った候補 ----------

    public function test_ac7_ac9_extra_candidates_are_open_and_shown_in_step4(): void
    {
        $this->toStage('eg_answered');
        $h = $this->upperPage();
        $this->assertStringContainsString('<h3>候補を追加する（3つまで）</h3>', $h);
        $from = strpos($h, '<h3>候補を追加する');
        $field = strpos($h, 'name="extra[0][date]"', $from);
        $this->assertNotFalse($field);
        $this->assertStringNotContainsString('<details', substr($h, $from, $field - $from)); // 折りたたまない

        $this->ok($this->sendPv(['attend' => '0', 'extra' => [['kind' => 'exact', 'date' => $this->day(8), 'from' => '09:00']]]));
        $this->assertSame(1, DB::table('interview_slots')->where('interview_id', $this->iv()->id)->where('source', 'staff')->count());
        $staff = DB::table('interview_slots')->where('interview_id', $this->iv()->id)->where('source', 'staff')->first();
        $mail = DB::table('mail_outbox')->where('kind', 'pv-schedule')->orderByDesc('id')->value('body');
        $this->assertStringContainsString(UpperFlow::slotText($staff), $mail);

        $card = $this->nowCard($this->upperPage());
        $this->assertStringContainsString('<h2>提案日確認</h2>', $card);
        $this->assertStringContainsString('（担当者が追加）', $card);
        $this->assertStringContainsString(UpperFlow::slotText($staff), $card);
        $first = DB::table('interview_slots')->where('id', $this->slotIds()[0])->first();
        $this->assertStringContainsString(UpperFlow::slotText($first), $card);
    }

    // ---------- AC8・AC10 ③ から④を省略して⑤へ ----------

    private function agreed(array $more = []): array
    {
        return ['kind' => 'confirm', 'counterpart' => '架空の相手', 'style' => 'online', 'online_info' => 'https://meet.example.test/y', 'attend' => '1'] + $more;
    }

    public function test_ac8_ac10_agreed_in_step3_skips_step4(): void
    {
        $ids = $this->toStage('eg_answered');
        $h = $this->upperPage();
        $this->assertStringContainsString('④を省略して⑤へ', $h);
        $this->assertStringContainsString('name="slot_id" value="'.$ids[0].'"', $this->nowCard($h));
        $mails = DB::table('mail_outbox')->where('kind', 'pv-confirmed')->count();

        // 候補も日付も無い → 受け付けない
        $this->bad($this->record($this->agreed(['send_mail' => 1])));
        $this->assertSame('eg_answered', $this->iv()->stage);

        $this->ok($this->record($this->agreed(['slot_id' => $ids[0], 'send_mail' => 1])));
        $iv = $this->iv();
        $this->assertSame('notified', $iv->stage);
        $this->assertSame('phone', $iv->confirmed_via);
        $this->assertSame($this->day(5).' 10:00', substr((string) $iv->scheduled_at, 0, 16));
        $this->assertSame(1, (int) $iv->staff_attend);
        $this->assertNull($iv->sent_pv_at);
        $this->assertSame(1, $this->noteCount($this->eg(), '面談が決まりました'));
        $this->assertSame($mails + 1, DB::table('mail_outbox')->where('kind', 'pv-confirmed')->count());
        $this->assertStringContainsString('④を省略', $this->nowCard($this->upperPage()));
        $this->assertStringContainsString('<h2>面談日確認</h2>', $this->nowCard($this->upperPage()));

        $this->bad($this->record($this->agreed(['slot_id' => $ids[0]]))); // 二重
        $this->assertSame($mails + 1, DB::table('mail_outbox')->where('kind', 'pv-confirmed')->count());
    }

    public function test_ac8_agreed_without_mail_sends_no_confirmation_to_provider(): void
    {
        $ids = $this->toStage('eg_answered');
        $mails = DB::table('mail_outbox')->where('kind', 'pv-confirmed')->count();
        $this->ok($this->record($this->agreed(['slot_id' => $ids[1]])));
        $this->assertSame('notified', $this->iv()->stage);
        $this->assertSame($mails, DB::table('mail_outbox')->where('kind', 'pv-confirmed')->count());
        $this->assertSame(1, $this->noteCount($this->eg(), '面談が決まりました'));
    }

    public function test_ac10_link_confirmation_is_shown_in_step5(): void
    {
        $this->toStage('notified');
        $this->assertStringContainsString('プロバイダーがリンクから確定', $this->nowCard($this->upperPage()));
    }

    // ---------- AC11 ⑥ 結果と次の回 ----------

    public function test_ac11_result_and_next_round(): void
    {
        $this->toStage('notified');
        $this->travelTo(now()->addDays(6));
        $card = $this->nowCard($this->upperPage());
        $this->assertStringContainsString('<h2>結果確認</h2>', $card);
        $this->assertStringContainsString('結果はまだ届いていません', $card);

        $this->pvPost($this->token('result'), 'result', ['result' => 'next']);
        $card = $this->nowCard($this->upperPage());
        $this->assertStringContainsString('面談の結果', $card);
        $this->assertStringContainsString('次回の面談', $card);
        $replyId = DB::table('pv_replies')->where('application_id', $this->app1()->id)->where('kind', 'result_next')->value('id');
        $this->ok($this->as(self::SES1)->post('/applications/'.$this->app1()->id.'/upper/relay', ['reply_id' => $replyId, 'text' => '架空のお知らせ']));

        $card = $this->nowCard($this->upperPage());
        $this->assertStringContainsString('<h2>結果確認</h2>', $card);
        $this->assertStringContainsString('次の面談', $card);
        $list = $this->myTurn(self::SES1);
        $this->assertStringContainsString('>結果確認<', $list);
        $this->assertStringContainsString('次の面談の依頼待ち', $list);

        // プロバイダーの次の依頼で、新しい回が②から始まる
        $this->ok($this->record($this->request('either') + ['kind' => 'interview', 'counterpart' => '架空の相手']));
        $this->assertSame(2, (int) $this->iv()->round);
        $this->assertSame('eg_asked', $this->iv()->stage);
        $this->assertStringContainsString('>候補日確認<', $this->myTurn(self::SES1));
    }

    // ---------- AC12 4つの立場 ----------

    public function test_ac12_roles(): void
    {
        $this->toStage('eg_answered');
        $app = $this->app1()->id;
        $admin = $this->myTurn(self::ADMIN, '/admin/upper');
        $this->assertStringContainsString('>開く<', $admin);
        $this->assertStringContainsString('class="btn ghost small"', $admin);
        foreach (['adjust', '>日程調整<', '>候補日確認<'] as $x) $this->assertStringNotContainsString($x, $admin);

        // 管理者は見るだけ（合意済みのフォームは出ない）。担当企業でない担当者・エンジニアは操作できない
        $h = $this->page(self::ADMIN, "/applications/$app/upper");
        $this->assertStringNotContainsString('name="slot_id"', $h);
        foreach ([self::ADMIN, self::SES2, $this->eg()] as $who) {
            $this->as($who)->post("/applications/$app/upper/record", $this->agreed(['date' => $this->day(5), 'from' => '10:00']))->assertForbidden();
        }
        $this->assertSame('eg_answered', $this->iv()->stage);

        // エンジニアの画面にボタンの文は出ない
        foreach (['/eg/applications', '/eg/interviews/'.$this->iv()->id.'/answer'] as $url) {
            $e = $this->page($this->eg(), $url);
            foreach (['候補日確認', '提案日確認', '面談日確認', '結果確認'] as $x) $this->assertStringNotContainsString($x, $e, $url);
        }
        // 受注でない企業の担当者の表には、何も増えない
        $this->assertSame('', $this->myTurn(self::SES2));
    }

    // ---------- v0.57.0 エンジニアの「進んでいる面談」に案件ごとのボタン ----------

    public function test_v057_eg_running_buttons(): void
    {
        $this->toStage('eg_asked');
        $h = $this->page($this->eg(), '/eg/applications');
        $this->assertStringNotContainsString('回答・確認が必要な面談', $h);
        $this->assertStringContainsString('class="running running-eg adjust"', $h); // ②（エンジニアの番）はクリーム色
        $this->assertStringContainsString('class="btn reg"', $h);
        $this->assertStringContainsString('>日程を回答する<', $h);
        $this->assertStringContainsString('/eg/interviews/'.$this->iv()->id.'/answer', $h);

        $ids = $this->slotIds();
        $this->ok($this->egAnswer(['ok' => [$ids[0]]]));
        $h = $this->page($this->eg(), '/eg/applications');
        $this->assertStringContainsString('>回答を見直す<', $h);
        $this->assertStringContainsString('class="btn ghost"', $h);
        $this->assertStringNotContainsString('running-eg adjust', $h);
    }

    // ---------- AC13 名前は ID とセット ----------

    public function test_ac13_rows_show_ids(): void
    {
        $this->toStage('eg_asked');
        $list = $this->myTurn(self::SES1);
        foreach ([$this->app1()->code, DB::table('engineers')->where('id', $this->eid)->value('code'), DB::table('cases')->where('id', $this->w['cid'])->value('code')] as $c) {
            $this->assertStringContainsString('<span class="code">'.$c.'</span>', $list);
        }
    }

    public function test_version_and_flag_removed(): void
    {
        $this->assertSame('v0.60.0', config('park.version'));
        $this->assertFalse(defined(UpperFlow::class.'::FLAG_ASK'));
    }
}
