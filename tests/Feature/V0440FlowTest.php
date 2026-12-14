<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseMail;
use App\Services\ProviderReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.44.0 先方の返事 → 面談調整 → 面談の結果 → 契約（PLAN-v0440.md）
class V0440FlowTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    private array $w;
    private string $pvMail;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
    }

    // ---------- 道具 ----------

    // ログインしていない人（先方）になる
    private function pv(): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        return $this;
    }

    // $eng（'a1'＝自社、'b1'＝他社）の提案メールを、受注担当者（SES1）が送る
    private function propose(string $eng): int
    {
        $this->w = $this->world();
        $eid = $this->w[$eng];
        $this->egLogin($eid, "login{$eid}@example.test");
        $cid = $this->w['cid'];
        $this->pvMail = "p{$cid}@example.test";
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid), [$eid => ['subject' => '案件のご案内', 'body' => '架空の本文']], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first();
        $id = ProviderReply::draftFromCaseMail($cm->id, User::find($this->user(self::SES1)->id), 'interested');
        $this->passReplyCheck($cm->id);
        $this->ok($this->as(self::SES1)->post("/provider-mails/$id/send"));
        $this->assertSame('sent', DB::table('provider_mails')->find($id)->status);
        return $eid;
    }

    private function eg(int $eid): string
    {
        return "login{$eid}@example.test";
    }

    private function bad($res): void
    {
        $res->assertRedirect();
        $this->assertSame('bad', session('flash.type'), (string) session('flash.msg'));
    }

    private function ok($res): void
    {
        $res->assertRedirect();
        $res->assertSessionHasNoErrors();
        $this->assertNotSame('bad', session('flash.type'), (string) session('flash.msg'));
    }

    // 先方あての最新のメール（$action のリンクがあるもの）からトークンを取り出す
    private function token(string $action): string
    {
        foreach (DB::table('mail_outbox')->where('to_email', $this->pvMail)->orderByDesc('id')->pluck('body') as $body) {
            if (preg_match('#/p/([0-9a-f]{48})/'.$action.'\b#', $body, $m)) return $m[1];
        }
        $this->fail("先方あてのメールに {$action} のリンクが無い");
    }

    private function pvPost(string $token, string $action, array $data): string
    {
        $this->pv()->get("/p/$token/$action")->assertOk()->assertSee('name="_token"', false);
        $res = $this->pv()->post("/p/$token/$action", $data);
        $res->assertSessionHasNoErrors();
        $res->assertOk();
        return $res->getContent();
    }

    private function day(int $n): string
    {
        return now()->addDays($n)->format('Y-m-d');
    }

    private function request(array $over = []): array
    {
        return $over + ['slots' => [['kind' => 'exact', 'date' => $this->day(5), 'from' => '10:00', 'to' => '11:00'],
            ['kind' => 'exact', 'date' => $this->day(6), 'from' => '14:00'], ['kind' => 'rough', 'date' => $this->day(7), 'part' => 'pm']],
            'style' => 'online', 'online_info' => 'https://meet.example.test/x', 'agenda' => 'V0440TOPIC', 'attend' => 'either'];
    }

    private function noteCount(string $email, string $like): int
    {
        return DB::table('app_notifications')->where('user_id', $this->user($email)->id)->where('title', 'like', "%$like%")->count();
    }

    private function mailCount(string $kind): int
    {
        return DB::table('mail_outbox')->where('to_email', $this->pvMail)->where('kind', $kind)->count();
    }

    private function app1(): object
    {
        return DB::table('applications')->where('case_id', $this->w['cid'])->first();
    }

    private function ivOf(int $round): object
    {
        return DB::table('interviews')->where('application_id', $this->app1()->id)->where('round', $round)->first();
    }

    // 全員の画面が壊れずに開ける
    private function screens(int $eid, string $stage): void
    {
        $app = $this->app1();
        $pages = [
            self::SES1 => ["/applications/{$app->id}/upper", '/ses', '/ses/cases', '/ses/upper', '/ses/applications'],
            $this->eg($eid) => ['/eg/applications', "/applications/{$app->id}"],
            self::ADMIN => ['/admin/cases', '/admin/upper', '/admin/applications', "/applications/{$app->id}/upper"],
        ];
        foreach (DB::table('interviews')->where('application_id', $app->id)->pluck('id') as $iv) $pages[$this->eg($eid)][] = "/interviews/$iv";
        foreach ($pages as $who => $urls) {
            foreach ($urls as $url) {
                $status = $this->as($who)->get($url)->getStatusCode();
                $this->assertSame(200, $status, "{$stage}：{$who} {$url} が {$status}");
            }
        }
    }

    // ---------- 1. 通し ----------

    public function test_whole_flow_from_proposal_to_contract(): void
    {
        $eid = $this->propose('a1');
        $this->assertSame(0, DB::table('applications')->where('case_id', $this->w['cid'])->count());
        $t = $this->token('interview');
        $this->assertSame($t, $this->token('question'));
        $this->assertSame($t, $this->token('decline'));
        $this->assertStringNotContainsString('/p/', DB::table('provider_mails')->where('case_id', $this->w['cid'])->value('body'));

        // PV：面談の候補
        $this->pvPost($t, 'interview', $this->request());
        $app = $this->app1();
        $this->assertSame('interview', $app->status);
        $iv = $this->ivOf(1);
        $this->assertSame('eg_asked', $iv->stage); // v0.55.0 依頼のあと、すぐエンジニアに聞く
        $this->assertSame(3, DB::table('interview_slots')->where('interview_id', $iv->id)->count());
        $this->assertSame(1, $this->mailCount('pv-ack'));
        $this->assertSame(1, $this->noteCount(self::SES1, '面談の依頼が来ました'));
        $this->assertSame(1, $this->noteCount($this->eg($eid), '面談の依頼が来ました'));
        $this->screens($eid, '候補');

        // EG の回答（担当者の確認は待たない）
        $slots = DB::table('interview_slots')->where('interview_id', $iv->id)->orderBy('seq')->pluck('id')->all();
        $this->as($this->eg($eid))->get("/eg/interviews/{$iv->id}/answer")->assertOk()->assertSee('V0440TOPIC');
        $this->ok($this->as($this->eg($eid))->post("/eg/interviews/{$iv->id}/answer", ['ok' => [$slots[0], $slots[2]], 'note' => [$slots[2] => '14時以降']]));
        $this->assertSame('eg_answered', $this->ivOf(1)->stage);
        $this->assertSame(1, $this->noteCount(self::SES1, 'エンジニアが面談の日程を回答しました'));
        $this->screens($eid, 'EG回答');

        // 担当者がプロバイダーへ返す（どちらでも良いなので、同席を自分で決める）
        $this->bad($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/send-pv", ['comment' => 'よろしくお願いします']));
        $this->ok($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/send-pv", ['comment' => 'よろしくお願いします', 'attend' => '0']));
        $this->assertSame('sent_pv', $this->ivOf(1)->stage);
        $this->assertSame(1, $this->mailCount('pv-schedule'));
        $this->screens($eid, 'プロバイダーへ返す');

        // PV が確定：すぐ決定になり、エンジニアと担当者に自動で知らせる（通達の手順は無い）
        $tc = $this->token('confirm');
        $this->pvPost($tc, 'confirm', ['slot_id' => $slots[0], 'date' => $this->day(5), 'from' => '10:00', 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        $this->assertSame('notified', $this->ivOf(1)->stage);
        $this->assertSame(1, $this->mailCount('pv-confirmed'));
        $this->assertSame(1, $this->noteCount(self::SES1, 'プロバイダーが面談の日時を確定しました'));
        $this->assertSame(1, $this->noteCount($this->eg($eid), '面談が決まりました'));
        $this->screens($eid, '確定');
        $this->as(self::SES1)->post("/interviews/{$iv->id}/upper/notify", ['text' => '通達の文']);
        $this->assertSame('bad', session('flash.type'));
        $this->assertSame(1, $this->noteCount($this->eg($eid), '面談が決まりました'));

        // 面談の日の前は結果を入れられない → 日付を進めて「次回」
        $tr = $this->token('result');
        $this->pv()->get("/p/$tr/result")->assertOk()->assertSee('以降にご入力ください');
        $this->pv()->post("/p/$tr/result", ['result' => 'next']);
        $this->assertSame('pending', $this->ivOf(1)->result);
        $this->travelTo(now()->addDays(5)->setTime(18, 0));
        $done = $this->pvPost($tr, 'result', ['result' => 'next', 'comment' => '次もお願いします']);
        $this->assertSame('interviewed', $this->app1()->status);
        $this->assertSame('done', $this->ivOf(1)->stage);
        $this->assertSame('pass', $this->ivOf(1)->result);
        $this->assertSame(2, $this->mailCount('pv-ack') );
        $this->assertSame(1, $this->noteCount(self::SES1, '面談通過'));
        $this->assertSame(0, $this->noteCount($this->eg($eid), '面談を通過しました'));
        $this->assertMatchesRegularExpression('#/p/[0-9a-f]{48}/interview#', $done, '受付の画面に次の候補のボタンが無い');
        preg_match('#/p/([0-9a-f]{48})/interview#', $done, $m);
        $this->screens($eid, '結果 次回');
        $reply = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_next')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $reply->id, 'text' => '通過です']));
        $this->assertSame(1, $this->noteCount($this->eg($eid), '面談を通過しました'));

        // 2回目の依頼（受付の画面のボタンから）
        $this->pvPost($m[1], 'interview', $this->request(['agenda' => '二回目の議題']));
        $iv2 = $this->ivOf(2);
        $this->assertNotNull($iv2);
        $this->assertSame('eg_asked', $iv2->stage);
        $this->assertSame(2, $this->noteCount($this->eg($eid), '面談の依頼が来ました'));
        $this->screens($eid, '2回目の依頼');

        // 電話で確定
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/record", ['kind' => 'confirm', 'counterpart' => '先方の佐藤様', 'memo' => '電話メモ',
            'date' => $this->day(5), 'from' => '15:00', 'style' => 'onsite', 'place' => '架空ビル3階', 'send_mail' => 1]));
        $this->assertSame('notified', $this->ivOf(2)->stage);
        $this->assertSame('phone', $this->ivOf(2)->confirmed_via);
        $this->assertSame(2, $this->mailCount('pv-confirmed'));
        $this->as(self::SES1)->get("/applications/{$app->id}/upper")->assertOk()->assertSee('先方の佐藤様');
        $this->assertSame(2, $this->noteCount($this->eg($eid), '面談が決まりました'));
        $this->screens($eid, '電話で確定');

        // 結果 OK
        $this->travelTo(now()->addDays(5)->setTime(18, 0));
        $tr2 = $this->token('result');
        $this->pvPost($tr2, 'result', ['result' => 'ok', 'start_date' => $this->day(20), 'months' => 3, 'price' => 61, 'settle_low' => 140, 'settle_high' => 180]);
        $this->assertSame('won', $this->app1()->status);
        $this->assertSame(1, $this->noteCount(self::SES1, 'プロバイダーから合格の連絡がありました'));
        $this->assertSame(1, $this->noteCount(self::ADMIN, 'プロバイダーから合格の連絡がありました'));
        $this->assertSame(0, $this->noteCount($this->eg($eid), 'プロバイダーから合格の連絡がありました'));
        $this->screens($eid, '結果 OK');
        $ok = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_ok')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $ok->id, 'text' => '合格です']));
        $this->assertSame(1, $this->noteCount($this->eg($eid), 'プロバイダーから合格の連絡がありました'));

        // 契約＋契約書2つ（二重に押しても1件）
        $data = fn () => ['price' => 60, 'start_date' => $this->day(15), 'end_date' => $this->day(105), 'terms' => '架空の契約内容', 'label' => '初回',
            'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'), UploadedFile::fake()->create('b.pdf', 10, 'application/pdf')]];
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/contract", $data()));
        $this->as(self::SES1)->post("/applications/{$app->id}/upper/contract", $data());
        $this->assertSame('bad', session('flash.type'));
        $this->assertSame(1, DB::table('contracts')->where('application_id', $app->id)->count());
        $k = DB::table('contracts')->where('application_id', $app->id)->first();
        $this->assertSame(2, DB::table('contract_files')->where('contract_id', $k->id)->count());
        $this->assertSame(1, $this->noteCount(self::ADMIN, '成約しました'));
        $this->assertSame(1, $this->noteCount($this->eg($eid), '成約'));
        $this->screens($eid, '契約');
        foreach ([self::SES1, self::ADMIN, $this->eg($eid)] as $who) $this->as($who)->get("/contracts/{$k->id}")->assertOk();
        $fid = DB::table('contract_files')->where('contract_id', $k->id)->value('id');
        $this->as(self::SES1)->get("/contracts/{$k->id}/files/$fid")->assertOk();
        $this->as(self::ADMIN)->get("/contracts/{$k->id}/files/$fid")->assertOk();
        // 2026-12-14 契約ご本人のエンジニアには、契約書が見える（一覧のタブ「契約」と詳細）
        $this->as($this->eg($eid))->get("/contracts/{$k->id}/files/$fid")->assertOk();
        $this->as($this->eg($eid))->get('/eg/contracts')->assertOk()->assertSee("/contracts/{$k->id}");
        $this->as($this->eg($eid))->get("/contracts/{$k->id}")->assertOk()->assertSee('a.pdf');
        $this->as(self::SES1)->get('/ses/contracts')->assertOk()->assertSee("/contracts/{$k->id}");
        // 2026-12-14 業務報告：エンジニアが書き、契約の企業の担当者が読む（ベルに届く）。他社は読めない
        $this->ok($this->as($this->eg($eid))->post("/contracts/{$k->id}/reports", ['kind' => 'weekly', 'period_from' => $this->day(20), 'content' => '設計書の作成', 'impression' => 'やりがいがあります']));
        $this->assertSame(1, DB::table('work_reports')->where('contract_id', $k->id)->count());
        $this->as(self::SES1)->get("/contracts/{$k->id}/reports")->assertOk()->assertSee('設計書の作成')->assertSee('週次');
        $this->as($this->eg($eid))->get("/contracts/{$k->id}/reports")->assertOk()->assertSee('業務履歴');
        $rid = DB::table('work_reports')->where('contract_id', $k->id)->value('id');
        $this->as(self::SES1)->get("/contracts/{$k->id}/reports/$rid")->assertOk()->assertSee('やりがいがあります');
        $this->as(self::SES2)->get("/contracts/{$k->id}/reports/$rid")->assertForbidden();
        $this->as(self::SES1)->post("/contracts/{$k->id}/reports", ['kind' => 'weekly', 'period_from' => $this->day(20), 'content' => 'x'])->assertForbidden();
        $this->as(self::SES2)->get("/contracts/{$k->id}/reports")->assertForbidden();
        $this->as($this->eg($eid))->post("/contracts/{$k->id}/reports", ['kind' => 'weekly', 'period_from' => $this->day(20)])->assertSessionHasErrors('content');
        // ベル：チェックしたものだけ既読（＝消える）
        $uid = $this->user(self::SES1)->id;
        $nid = DB::table('app_notifications')->where('user_id', $uid)->where('title', 'like', '業務報告が届きました%')->value('id');
        $this->assertNotNull($nid);
        $this->as(self::SES1)->post('/notifications/read', ['ids' => [$nid]]);
        $this->assertNull(DB::table('app_notifications')->find($nid));
        $this->as(self::SES2)->get("/contracts/{$k->id}/files/$fid")->assertForbidden();
    }

    public function test_old_sent_proposal_can_start_upper_flow(): void
    {
        $this->propose('a1');
        $pm = DB::table('provider_mails')->where('case_id', $this->w['cid'])->first();
        DB::table('pv_links')->delete(); // before v0.44.0: no link in the mail
        $this->as(self::SES1)->get("/provider-mails/{$pm->id}")->assertOk()->assertSee("/provider-mails/{$pm->id}/upper");
        $res = $this->as(self::SES1)->post("/provider-mails/{$pm->id}/upper");
        $app = $this->app1();
        $res->assertRedirect("/applications/{$app->id}/upper");
        $this->assertSame('submitted', $app->status);
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relink"));
        $this->pv()->get('/p/'.$this->token('interview').'/interview')->assertOk()->assertSee('name="agenda"', false);
    }

    // ---------- 2. 確認事項・見合わせ ----------

    private array $ng = [];

    private function report(): void
    {
        if ($this->ng) $this->fail(implode("\n", $this->ng));
        $this->assertSame([], $this->ng);
    }

    private function check(bool $ok, string $label): void
    {
        if (!$ok) $this->ng[] = 'NG: '.$label;
    }

    // 画面の文字だけ
    private function text(string $who, string $url): string
    {
        $res = $this->as($who)->get($url);
        $html = preg_replace('#<(script|style)\b.*?</\1>#s', '', $res->getContent());
        return $res->getStatusCode().' '.trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
    }

    private function snapshot(array $pages): array
    {
        $out = [];
        foreach ($pages as [$who, $url]) $out["$who $url"] = $this->text($who, $url);
        return $out;
    }

    // 伝える前は、画面が何も変わらない
    private function unchanged(array $before, array $after, string $label): void
    {
        foreach ($before as $k => $v) {
            $a = explode(' ', $after[$k]);
            $b = explode(' ', $v);
            if ($v !== $after[$k]) {
                $this->ng[] = "NG: {$label}：{$k} が変わった。増えた=[".mb_substr(implode(' ', array_diff($a, $b)), 0, 150).'] 減った=['.mb_substr(implode(' ', array_diff($b, $a)), 0, 150).']';
            }
        }
    }

    private function egPages(int $eid): array
    {
        $app = $this->app1();
        $pages = [[$this->eg($eid), '/eg/applications'], [$this->eg($eid), "/applications/{$app->id}"], [$this->eg($eid), '/eg/offers']];
        foreach (DB::table('interviews')->where('application_id', $app->id)->pluck('id') as $iv) {
            $pages[] = [$this->eg($eid), "/interviews/$iv"];
            $pages[] = [$this->eg($eid), "/eg/interviews/$iv/answer"];
        }
        return $pages;
    }

    private function egNotes(int $eid): int
    {
        return DB::table('app_notifications')->where('user_id', $this->user($this->eg($eid))->id)->count();
    }

    public function test_question_answer_decline_and_double_submit_and_logged_in(): void
    {
        $eid = $this->propose('a1');
        $t = $this->token('question');

        // ログイン中は、どの立場でも答えられない
        foreach ([self::ADMIN, self::SES1, self::AS2, self::SES3, $this->eg($eid)] as $who) {
            foreach (['interview' => $this->request(), 'question' => ['body' => 'x'], 'decline' => ['reason' => array_key_first(PARK_LABELS['pvDeclineReason'])]] as $action => $data) {
                $this->as($who)->get("/p/$t/$action")->assertOk()->assertSee('ログインしているため')->assertDontSee('name="agenda"', false)->assertDontSee('name="reason"', false);
                $this->as($who)->post("/p/$t/$action", $data)->assertOk()->assertSee('ログインしているため');
            }
        }
        $this->assertSame(0, DB::table('pv_replies')->count());
        $this->assertSame(0, DB::table('applications')->where('case_id', $this->w['cid'])->count());
        $this->assertSame(0, DB::table('pv_links')->whereNotNull('used_at')->count());

        // 形の違うトークン・合わない操作は 404。GET は何も記録しない
        $this->pv()->get('/p/'.str_repeat('0', 48).'/question')->assertNotFound();
        $this->pv()->post('/p/'.str_repeat('0', 48).'/question', ['body' => 'x'])->assertNotFound();
        $this->pv()->get("/p/$t/result")->assertNotFound();
        $this->pv()->get("/p/$t/question")->assertOk();
        $this->assertSame(0, DB::table('pv_links')->whereNotNull('used_at')->count());

        // 問合せ（2回送っても1回）
        $egBefore = $this->egNotes($eid);
        $this->pvPost($t, 'question', ['body' => 'QUESTIONTEXT']);
        $this->pv()->post("/p/$t/question", ['body' => 'QUESTIONTEXT'])->assertOk()->assertSee('ご回答をいただいています');
        $this->pv()->post("/p/$t/decline", ['reason' => array_key_first(PARK_LABELS['pvDeclineReason'])])->assertOk()->assertSee('ご回答をいただいています');
        $this->assertSame(1, DB::table('pv_replies')->count());
        $this->assertSame(1, $this->mailCount('pv-ack'));
        $this->assertSame(1, $this->noteCount(self::SES1, 'プロバイダーから確認事項が届きました'));
        $this->assertSame($egBefore, $this->egNotes($eid), '確認事項は EG に知らせない');
        $app = $this->app1();
        $this->screens($eid, '問合せ');
        $this->as(self::SES1)->get("/applications/{$app->id}/upper")->assertSee('QUESTIONTEXT');

        // 担当者の回答（2回押しても1回）。メールに3択
        $this->as(self::SES1)->post("/applications/{$app->id}/upper/answer", ['body' => ''])->assertRedirect();
        $this->assertSame('bad', session('flash.type'));
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/answer", ['body' => 'ANSWERTEXT']));
        $this->as(self::SES1)->post("/applications/{$app->id}/upper/answer", ['body' => 'ANSWERTEXT']);
        $this->assertSame('bad', session('flash.type'));
        $this->assertSame(1, $this->mailCount('pv-answer'));
        $body = DB::table('mail_outbox')->where('kind', 'pv-answer')->value('body');
        foreach (['ANSWERTEXT', '/interview', '/question', '/decline'] as $s) $this->assertStringContainsString($s, $body);
        $t2 = $this->token('decline');
        $this->assertNotSame($t, $t2);
        $this->screens($eid, '回答');

        // 期限切れ
        $this->travelTo(now()->addDays(31));
        $this->pv()->get("/p/$t2/decline")->assertOk()->assertSee('期限');
        $this->pv()->post("/p/$t2/decline", ['reason' => array_key_first(PARK_LABELS['pvDeclineReason'])])->assertSee('期限');
        $this->assertSame(0, DB::table('pv_replies')->where('kind', 'decline')->count());
        $this->travelBack();

        // 見合わせ → 伝えるまで EG に出ない
        $pages = $this->egPages($eid);
        $before = $this->snapshot($pages);
        $this->pvPost($t2, 'decline', ['reason' => array_key_first(PARK_LABELS['pvDeclineReason']), 'detail' => 'DECLINEDETAIL']);
        $this->pv()->post("/p/$t2/decline", ['reason' => array_key_first(PARK_LABELS['pvDeclineReason'])])->assertSee('ご回答をいただいています');
        $this->assertSame(1, DB::table('pv_replies')->where('kind', 'decline')->count());
        $this->assertSame(1, $this->noteCount(self::SES1, '今回は見送りとなりました'));
        $this->assertSame($egBefore, $this->egNotes($eid));
        $this->assertNotSame('rejected', $this->app1()->status);
        $this->unchanged($before, $this->snapshot($pages), '見合わせの後・伝える前');
        $this->screens($eid, '見合わせ');

        $reply = DB::table('pv_replies')->where('kind', 'decline')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $reply->id, 'text' => 'RELAYTEXT']));
        $this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $reply->id, 'text' => 'RELAYTEXT']);
        $this->assertSame('bad', session('flash.type'));
        $this->assertSame('rejected', $this->app1()->status);
        $this->assertSame(1, $this->noteCount($this->eg($eid), '今回は見送りとなりました'));
        $this->screens($eid, '伝達');
        $this->report();
    }

    // 日程の調整中に見合わせになっても、伝えるまでエンジニアの画面は変わらない
    public function test_decline_during_scheduling_is_hidden_until_relayed(): void
    {
        $eid = $this->propose('a1');
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $iv = $this->ivOf(1);
        $slot = DB::table('interview_slots')->where('interview_id', $iv->id)->value('id');
        // EG の回答：何も選ばない → エラー
        $this->as($this->eg($eid))->post("/eg/interviews/{$iv->id}/answer", [])->assertRedirect();
        $this->assertSame('bad', session('flash.type'));
        $this->ok($this->as($this->eg($eid))->post("/eg/interviews/{$iv->id}/answer", ['ok' => [$slot]]));
        $this->ok($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/send-pv", ['attend' => '0']));
        $this->as(self::SES1)->post("/interviews/{$iv->id}/upper/send-pv", ['attend' => '0']);
        $this->assertSame('bad', session('flash.type'));
        $this->assertSame(1, $this->mailCount('pv-schedule'));

        $tc = $this->token('confirm');
        $pages = $this->egPages($eid);
        $before = $this->snapshot($pages);
        $notes = $this->egNotes($eid);
        $this->pvPost($tc, 'decline', ['reason' => array_key_first(PARK_LABELS['pvDeclineReason']), 'detail' => 'DECLINEDETAIL']);
        $this->assertSame('canceled', $this->ivOf(1)->stage);
        $this->assertSame($notes, $this->egNotes($eid));
        $this->unchanged($before, $this->snapshot($pages), '調整中の見合わせ・伝える前');
        $this->screens($eid, '調整中の見合わせ');
        $this->report();
    }

    // ---------- 3. 他社（グループ）のエンジニア ----------

    public function test_partner_engineer_masking_hidden_result_and_old_operations(): void
    {
        $this->markTestSkipped('v0.45.1 前提の流れが無くなった：受注企業（A）が他社（B）のエンジニアの提案メールを送り、B にプロバイダーの名前を伏せる形。新しい決まりでは B が自社のエンジニアについて先方へ直接出し（B にはプロバイダーの名前・担当者が見える）、A に B のエンジニアは見えない（PLAN-v0450.md 1・4章。新しい形は V0451 のテストで確かめる）');
        $this->w = $this->world();
        $eid = $this->w['b1'];
        $cid = $this->w['cid'];
        $this->pvMail = "p{$cid}@example.test";
        $pvId = DB::table('cases')->where('id', $cid)->value('provider_id');
        DB::table('providers')->where('id', $pvId)->update(['name' => 'ZZPVCORP株式会社', 'sei' => '鬼瓦', 'mei' => '権三']);
        DB::table('engineers')->where('id', $eid)->update(['staff_user_id' => $this->user(self::BX)->id]);
        $this->egLogin($eid, "login{$eid}@example.test");
        $cm = $this->partnerMail($this->w);
        $id = ProviderReply::draftFromCaseMail($cm->id, User::find($this->user(self::SES1)->id), 'interested');
        $this->passReplyCheck($cm->id);
        $this->ok($this->as(self::SES1)->post("/provider-mails/$id/send"));
        $e = DB::table('engineers')->find($eid);
        $eg = $this->eg($eid);

        // 他社の担当者に見せない言葉と、受注担当者に見せない言葉
        $pvWords = ['ZZPVCORP', '鬼瓦', '権三', $this->pvMail, 'PHONECOUNTERPART', 'PHONEMEMO', '88.8'];
        $egWords = array_filter([$e->name, '他社花子', $e->code, $e->email, $e->phone, "login{$eid}@"]);
        $leak = function (string $stage) use ($eid, $cid, $pvWords, $egWords, $eg) {
            $app = $this->app1();
            $ivs = DB::table('interviews')->where('application_id', $app->id)->pluck('id');
            $kid = DB::table('contracts')->where('application_id', $app->id)->value('id');
            $src = [self::SES1 => ["/applications/{$app->id}/upper", '/ses', '/ses/cases', '/ses/upper', '/ses/applications', "/cases/$cid"]];
            $home = [self::BX => ["/applications/{$app->id}/upper", "/applications/{$app->id}", '/ses', '/ses/cases', '/ses/upper', '/ses/applications', "/cases/$cid"],
                $eg => ['/eg/applications', "/applications/{$app->id}", '/eg/offers']];
            foreach ($ivs as $iv) {
                $home[self::BX][] = "/interviews/$iv";
                $home[$eg][] = "/interviews/$iv";
                $home[$eg][] = "/eg/interviews/$iv/answer";
            }
            if ($kid) {
                $src[self::SES1][] = "/contracts/$kid";
                $home[self::BX][] = "/contracts/$kid";
                $home[$eg][] = "/contracts/$kid";
            }
            foreach ([[$src, $egWords], [$home, $pvWords]] as [$set, $words]) {
                foreach ($set as $who => $urls) {
                    foreach ($urls as $url) {
                        $t = $this->text($who, $url);
                        $this->check(str_starts_with($t, '200'), "{$stage}：{$who} {$url} が ".substr($t, 0, 3));
                        foreach ($words as $w) {
                            $p = mb_strpos($t, $w);
                            $this->check($p === false, "{$stage}：{$who} {$url} に「{$w}」…".($p === false ? '' : mb_substr($t, max(0, $p - 40), 90)));
                        }
                    }
                    foreach (DB::table('app_notifications')->where('user_id', $this->user($who)->id)->get() as $n) {
                        foreach ($words as $w) $this->check(!str_contains($n->title.$n->body, $w), "{$stage}：{$who} のお知らせ「{$n->title}」に「{$w}」");
                    }
                    foreach (DB::table('mail_outbox')->where('to_email', $who)->get() as $m) {
                        foreach ($words as $w) $this->check($w === $this->pvMail ? true : !str_contains($m->subject.$m->body, $w), "{$stage}：{$who} へのメール「{$m->subject}」に「{$w}」");
                    }
                }
            }
        };

        $this->pvPost($this->token('interview'), 'interview', $this->request(['agenda' => 'ZZPVCORPの鬼瓦権三が TOPICX を確認', 'note' => '鬼瓦様まで']));
        $app = $this->app1();
        $iv = $this->ivOf(1);
        $this->check($this->noteCount(self::BX, '面談の依頼が来ました') === 1, '所属担当者に面談の依頼が届かない');
        $this->check($this->noteCount($eg, '面談の依頼が来ました') === 1, 'EG に面談の依頼が届かない');
        $leak('候補');

        // 所属担当者・EG は、先方との操作ができない
        foreach ([self::BX, $eg] as $who) {
            foreach (["/interviews/{$iv->id}/upper/send-pv", "/interviews/{$iv->id}/upper/notify", "/applications/{$app->id}/upper/answer", "/applications/{$app->id}/upper/record",
                "/applications/{$app->id}/upper/relay", "/applications/{$app->id}/upper/relink", "/applications/{$app->id}/upper/contract", "/applications/{$app->id}/upper/no-contract"] as $url) {
                $s = $this->as($who)->post($url, ['body' => 'x'])->getStatusCode();
                $this->check($s === 403, "{$who} POST {$url} が {$s}（403 のはず）");
            }
        }
        foreach ([self::SES3] as $who) {
            $s = $this->as($who)->get("/applications/{$app->id}/upper")->getStatusCode();
            $this->check($s === 403, "関係ない企業が上位調整を開ける {$s}");
        }
        $s = $this->as(self::SES1)->post("/interviews/{$iv->id}/upper/eg-answer", ['none' => 1, 'comment' => 'x'])->getStatusCode();
        $this->check($s === 403, "受注担当者が他社の EG の回答を代理できる {$s}");

        // 古い操作で素通りできない
        $snap = fn () => [DB::table('applications')->where('id', $app->id)->value('status'), DB::table('interviews')->where('application_id', $app->id)->get(['id', 'stage', 'result', 'scheduled_at'])->toJson(),
            DB::table('contracts')->where('application_id', $app->id)->count()];
        $old = function (string $stage) use ($app, $iv, $snap) {
            foreach ([["/applications/{$app->id}/status", ['status' => 'rejected']], ["/applications/{$app->id}/status", ['status' => 'doc_passed']],
                ["/applications/{$app->id}/interview", ['scheduled_at' => $this->day(3).' 10:00', 'style' => 'online', 'title' => 'x']],
                ["/applications/{$app->id}/contract", ['price' => 50, 'start_date' => $this->day(30), 'end_date' => $this->day(120)]],
                ["/interviews/{$iv->id}/schedule", ['scheduled_at' => $this->day(3).' 10:00', 'style' => 'online']], ["/interviews/{$iv->id}/result", ['result' => 'pass']],
                ["/applications/{$app->id}/withdraw", []]] as [$url, $data]) {
                $b = $snap();
                $this->as(self::BX)->post($url, $data);
                $this->check($b === $snap(), "{$stage}：所属担当者の古い操作 {$url} ".json_encode($data).' で変わった '.json_encode($snap()));
            }
        };
        $old('候補');

        // Q&A の作り直しで、先方の名前が出ない
        $this->as(self::BX)->post("/interviews/{$iv->id}/regen");
        $leak('Q&A の作り直しの後');
        DB::table('interviews')->where('id', $iv->id)->update(['qa_json' => '[]']);

        // EG の回答（本人の名前を書いても、受注担当者には伏せる）→ 先方へ → 電話で確定 → 通達
        $slot = DB::table('interview_slots')->where('interview_id', $iv->id)->value('id');
        $this->ok($this->as($eg)->post("/eg/interviews/{$iv->id}/answer", ['ok' => [$slot], 'note' => [$slot => "{$e->name} 電話は {$e->phone}"], 'comment' => "{$e->name} です"]));
        $leak('EG回答');
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/record", ['kind' => 'confirm', 'counterpart' => 'PHONECOUNTERPART', 'memo' => 'PHONEMEMO',
            'date' => $this->day(5), 'from' => '10:00', 'style' => 'online']));
        $leak('確定・通達前');
        $this->check($this->noteCount(self::BX, '面談が決まりました') === 1, '所属担当者に面談の決定が届かない');
        $leak('通達');
        $old('通達');

        // 結果 OK。伝える前は、所属担当者と EG の画面は変わらない
        $this->travelTo(now()->addDays(5)->setTime(18, 0));
        $pages = array_merge($this->egPages($eid), array_map(fn ($u) => [self::BX, $u], ['/ses', '/ses/cases', '/ses/upper', '/ses/applications', "/applications/{$app->id}",
            "/applications/{$app->id}/upper", "/interviews/{$iv->id}", "/cases/$cid", '/engineers/'.$eid]));
        $tr = null;
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relink", []));
        $tr = $this->token('result');
        $before = $this->snapshot($pages);
        $this->pvPost($tr, 'result', ['result' => 'ok', 'start_date' => $this->day(20), 'months' => 3, 'price' => 88.8, 'remarks' => '鬼瓦より']);
        $this->check($this->app1()->status === 'won', 'OK で won にならない');
        // 合格を伝える前は「面談済み」に見せる作り（UpperFlow::statusFor）なので、その言い換えだけは差にしない
        $mask = fn (array $s) => str_replace('面談調整', '面談済み', $s);
        $this->unchanged($mask($before), $mask($this->snapshot($pages)), '合格・伝える前');
        $leak('合格・伝える前');
        $old('合格・伝える前');

        // 伝える前に契約を登録した場合も含め、伝達 → 契約
        $ok = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_ok')->first();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/relay", ['reply_id' => $ok->id, 'text' => '合格です']));
        $this->check($this->noteCount(self::BX, 'プロバイダーから合格の連絡がありました') === 1, '伝達が所属担当者に届かない');
        $leak('伝達');
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/contract", ['price' => 50, 'start_date' => $this->day(15), 'end_date' => $this->day(105),
            'terms' => 'ZZPVCORPとの条件', 'pv_price' => 88.8, 'label' => '初回', 'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]]));
        $leak('契約');
        $k = DB::table('contracts')->where('application_id', $app->id)->first();
        $fid = DB::table('contract_files')->where('contract_id', $k->id)->value('id');
        foreach ([self::BX, self::SES3] as $who) {
            $s = $this->as($who)->get("/contracts/{$k->id}/files/$fid")->getStatusCode();
            $this->check($s === 403, "{$who} が契約書を取れる {$s}");
        }
        $this->report();
    }
}
