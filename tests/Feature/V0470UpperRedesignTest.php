<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseMail;
use App\Services\ProviderReply;
use App\Services\Todo;
use App\Services\UpperFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.47.0 プロバイダーの画面の見た目／上位調整の画面（PLAN-v0470.md）。v0.55.0 で手順を直した
// （同席は依頼のときにプロバイダーが選ぶ・エンジニアが先に回答・確定は自動で知らせる）。名前・アドレスはすべて架空
class V0470UpperRedesignTest extends TestCase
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

    // ログインしていない人（プロバイダー）になる
    private function pv(): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        return $this;
    }

    // 自社（SES1）のエンジニアの提案メールを送る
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
        return $eid;
    }

    private function eg(int $eid): string
    {
        return "login{$eid}@example.test";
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

    private function pvGet(string $token, string $action): string
    {
        return $this->pv()->get("/p/$token/$action")->assertOk()->getContent();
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

    // $attend：プロバイダーが選ぶ担当者の同席（must／no／either）
    private function request(string $attend = 'either'): array
    {
        return ['slots' => [['kind' => 'exact', 'date' => $this->day(5), 'from' => '10:00', 'to' => '11:00'],
            ['kind' => 'exact', 'date' => $this->day(6), 'from' => '14:00'],
            ['kind' => 'rough', 'date_r' => $this->day(7), 'part' => 'pm']],
            'style' => 'online', 'online_info' => 'https://meet.example.test/x', 'agenda' => 'V0470TOPIC', 'attend' => $attend];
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
        return DB::table('interview_slots')->where('interview_id', $this->iv()->id)->whereNull('superseded_at')->where('source', 'pv')->orderBy('seq')
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
    }

    // エンジニアに聞き直す（入力はひとことだけ）
    private function ask(array $data = [])
    {
        return $this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/ask', $data);
    }

    private function sendPv(array $data = [])
    {
        return $this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/send-pv', $data);
    }

    private function egAnswer(int $eid, array $data)
    {
        return $this->as($this->eg($eid))->post('/eg/interviews/'.$this->iv()->id.'/answer', $data);
    }

    private function page(string $who, string $url): string
    {
        return $this->as($who)->get($url)->assertOk()->getContent();
    }

    private function noteCount(string $email, string $like): int
    {
        return DB::table('app_notifications')->where('user_id', $this->user($email)->id)->where('title', 'like', "%$like%")->count();
    }

    private function lastNote(string $email, string $like): object
    {
        return DB::table('app_notifications')->where('user_id', $this->user($email)->id)->where('title', 'like', "%$like%")->orderByDesc('id')->first();
    }

    private function code(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('code');
    }

    // 担当者の画面：段階の帯・次の対応の札・「いまやること」がちょうど1つ
    private function assertNow(string $title, string $turn): string
    {
        $h = $this->page(self::SES1, '/applications/'.$this->app1()->id.'/upper');
        $this->assertStringContainsString('class="flow-steps upper-steps', $h);
        $this->assertSame(1, substr_count($h, 'aria-current="step"'), $title);
        $this->assertStringContainsString('次の対応：<b>'.$turn.'</b>', $h, $title);
        $this->assertSame(1, substr_count($h, 'class="card now-card'), $title);
        $this->assertMatchesRegularExpression('#class="card now-card[^"]*">\s*<header><h2>'.preg_quote($title, '#').'</h2>#u', $h);
        return $h;
    }

    // 「進行中の上位調整」の表（無ければ空）
    private function myTurn(string $who, string $url = '/ses/upper'): string
    {
        return preg_match('#<table class="my-turn">.*?</table>#s', $this->page($who, $url), $m) ? $m[0] : '';
    }

    // 表の行の数（見出しの行は数えない）
    private function rows(string $table): int
    {
        return preg_match('#<tbody>(.*?)</tbody>#s', $table, $m) ? substr_count($m[1], '<tr') : 0;
    }

    // 全員の画面が壊れずに開ける
    private function screens(int $eid): void
    {
        $app = $this->app1()->id;
        $pages = [
            self::SES1 => ["/applications/$app/upper", '/ses', '/ses/upper', '/ses/applications'],
            self::ADMIN => ["/applications/$app/upper", '/admin/upper', '/admin/cases'],
            $this->eg($eid) => ['/eg', '/eg/applications', "/applications/$app", '/eg/interviews/'.$this->iv()->id.'/answer'],
        ];
        foreach ($pages as $who => $urls) foreach ($urls as $url) $this->as($who)->get($url)->assertOk();
    }

    // ---------- プロバイダーの画面（AC01〜AC04） ----------

    private function assertPvFrame(string $h, bool $hasTitle = true): void
    {
        foreach (['css/park.css', 'class="logo"', 'class="ttl"', 'class="card', 'name="viewport"'] as $x) $this->assertStringContainsString($x, $h, $x);
        if ($hasTitle) $this->assertStringContainsString('role-hero', $h);
        foreach (['/ses', '/admin', '/manual', '/login', '/notifications', '/account', '/find'] as $path) $this->assertStringNotContainsString('href="'.url($path), $h, $path);
        $this->assertDoesNotMatchRegularExpression('#<a[^>]*class="logo"#', $h);
        $this->assertStringNotContainsString('class="tabs"', $h);
        $this->assertStringNotContainsString('class="bell', $h);
    }

    public function test_ac01_to_ac04_provider_screens(): void
    {
        $eid = $this->propose();
        $e = DB::table('engineers')->find($eid);
        $secrets = [$e->name, $e->code, $e->email, $this->code('cases', $this->w['cid']), self::PROV_NAME];
        $t = $this->token('interview');
        foreach (['interview', 'question', 'decline'] as $action) {
            $h = $this->pvGet($t, $action);
            $this->assertPvFrame($h);
            foreach ($secrets as $s) $this->assertStringNotContainsString($s, $h, "$action に $s");
            foreach (['十七テスト案件', 'A.A'] as $x) $this->assertStringContainsString($x, $h);
        }
        $h = $this->pvGet($t, 'interview');
        // v0.55.0 担当者の同席（必要・不要・どちらでも良い）を選ぶ。選ばないと送れない
        $this->assertStringContainsString('担当者の同席', $h);
        foreach (['must', 'no', 'either'] as $k) $this->assertStringContainsString('name="attend" value="'.$k.'"', $h);
        $noAttend = $this->request();
        unset($noAttend['attend']);
        $ivBefore = DB::table('interviews')->count();
        $this->pv()->post("/p/$t/interview", $noAttend)->assertRedirect()->assertSessionHasErrors();
        $this->assertSame($ivBefore, DB::table('interviews')->count());
        $this->assertSame(2, substr_count($h, 'name="slots[0][kind]"'));
        foreach (['class="slot-exact"', 'class="slot-rough"', 'name="slots[0][date_r]"', 'class="slot-more"'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertLessThan(strpos($h, 'name="slots[3][kind]"'), strpos($h, 'class="slot-more"'));
        $this->assertGreaterThan(strpos($h, 'name="slots[2][kind]"'), strpos($h, 'class="slot-more"'));

        $this->pv()->get('/p/'.str_repeat('0', 48).'/question')->assertNotFound();
        $this->assertPvFrame($this->pv()->get('/p/'.str_repeat('0', 48).'/question')->getContent(), false);

        // 隠れている日付の欄は使わない
        $data = $this->request();
        $data['slots'][0]['date_r'] = $this->day(20);
        $done = $this->pvPost($t, 'interview', $data);
        $this->assertPvFrame($done);
        $this->assertStringContainsString('承りました', $done);
        $this->assertStringContainsString('担当者の同席', $done);
        $slots = DB::table('interview_slots')->where('interview_id', $this->iv()->id)->orderBy('seq')->get();
        $this->assertSame($this->day(5), substr((string) $slots[0]->slot_date, 0, 10));
        $this->assertSame('rough', $slots[2]->kind);
        $this->assertSame($this->day(7), substr((string) $slots[2]->slot_date, 0, 10));
        $this->assertSame('pm', $slots[2]->part);
        $this->assertPvFrame($this->pvGet($t, 'interview')); // 使用済み

        $ids = $this->slotIds();
        $this->assertSame('eg_asked', $this->iv()->stage); // 依頼のあと、すぐエンジニアが回答できる
        $this->ok($this->egAnswer($eid, ['ok' => $ids]));
        $this->ok($this->sendPv(['attend' => '0']));
        $tc = $this->token('confirm');
        $c = $this->pvGet($tc, 'confirm');
        $this->assertPvFrame($c);
        $this->assertStringNotContainsString('当日は担当者も同席いたします。', $c);
        // 大まかな候補は、日付と開始が要る
        $this->pv()->post("/p/$tc/confirm", ['slot_id' => $ids[2], 'style' => 'online'])->assertRedirect()->assertSessionHasErrors();
        // 日時指定の候補は、選ぶだけで送れる
        $this->pvPost($tc, 'confirm', ['slot_id' => $ids[0], 'style' => 'online']);
        $this->assertSame($this->day(5).' 10:00', substr((string) $this->iv()->scheduled_at, 0, 16));
        $this->assertSame('notified', $this->iv()->stage); // 確定のあと、通達の手順を通らない

        $tr = $this->token('result');
        $this->assertPvFrame($this->pvGet($tr, 'result')); // 面談の日の前の案内
        $this->travelTo(now()->addDays(6));
        $r = $this->pvGet($tr, 'result');
        $this->assertPvFrame($r);
        $this->assertStringContainsString('class="body result-pick"', $r);

        $css = file_get_contents(public_path('css/park.css'));
        $this->assertMatchesRegularExpression('#@media \(max-width: 560px\) \{\s*\.pv #', $css);
    }

    // ---------- 流れ（v0.55.0：①依頼 → ②エンジニア → ③担当者 → ④確定 → ⑤自動で知らせる → ⑥結果） ----------

    public function test_flow_new_steps_either(): void
    {
        $eid = $this->propose();
        $eg = $this->eg($eid);
        $this->pvPost($this->token('interview'), 'interview', $this->request('either'));
        $app = $this->app1();
        $iv = $this->iv();
        $ids = $this->slotIds();
        $answerUrl = "/eg/interviews/{$iv->id}/answer";

        // ①② 依頼が来た時点：エンジニアにすぐ届き、担当者の一覧にも出る
        $this->assertSame('eg_asked', $iv->stage);
        $this->assertSame('either', $iv->attend_req);
        $this->assertNull($iv->staff_attend);
        $this->assertSame(1, $this->noteCount(self::SES1, '面談の依頼が来ました'));
        $this->assertSame(1, $this->noteCount($eg, '面談の依頼が来ました'));
        $note = $this->lastNote($eg, '面談の依頼が来ました');
        $this->assertStringContainsString('ご都合を回答してください', $note->body);
        $this->assertStringContainsString('担当者の同席は、担当者が決めます', $note->body);
        $this->assertStringNotContainsString('回答はまだ不要', $note->body);
        foreach (['meet.example.test', self::PROV_NAME] as $x) $this->assertStringNotContainsString($x, $note->body);
        $this->assertStringNotContainsString('本人', $note->body);
        $this->assertStringNotContainsString('先方', $note->body);
        $h = $this->page($eg, $answerUrl);
        foreach (['V0470TOPIC', 'flow-steps', '次の対応：<b>エンジニア</b>', 'name="ok[]"'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertStringNotContainsString('回答はまだ不要', $h);
        $this->assertStringContainsString('面談の日程の回答', collect(Todo::eg($eid))->pluck('text')->implode('|'));
        $this->assertNow('エンジニアの回答待ち', 'エンジニア');
        foreach ([self::SES1, self::AS2] as $who) {
            $list = $this->myTurn($who);
            $this->assertSame(1, $this->rows($list), $who);
            foreach ([$app->code, $this->code('engineers', $eid), $this->code('cases', $this->w['cid'])] as $c) $this->assertStringContainsString('<span class="code">'.$c.'</span>', $list);
            $this->assertStringContainsString('② 確認・日程調整（エンジニア）', $list);
            $this->assertStringContainsString('進行中の上位調整（1件）', $this->page($who, '/ses/upper'));
        }
        $this->assertSame('', $this->myTurn(self::SES2));
        $admin = $this->page(self::ADMIN, '/admin/upper');
        $this->assertStringContainsString('進行中の上位調整（全社・1件）', $admin);
        $this->assertStringContainsString('<span class="code">'.$this->code('ses_companies', $this->sesId(self::SES1)).'</span>', $this->myTurn(self::ADMIN, '/admin/upper'));
        $this->screens($eid);
        // エンジニアの確認（担当者が聞き直す）の前でも、エンジニアは回答できる。聞いていない候補は受け付けない
        $this->ok($this->egAnswer($eid, ['ok' => [$ids[0], $ids[1]], 'comment' => 'ありがとうございます']));
        $this->assertSame('eg_answered', $this->iv()->stage);
        $this->assertSame(1, $this->noteCount(self::SES1, 'エンジニアが面談の日程を回答しました'));

        // ③ 担当者：プロバイダーが「どちらでも良い」としたので、同席を自分で決める
        $h = $this->assertNow('プロバイダーへ日程を送る', '担当者');
        foreach (['name="attend" value="1"', 'name="staff_ok[]"', 'name="none_ok"'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertSame(1, $this->rows($this->myTurn(self::SES1)));
        $this->assertStringContainsString('class="act"', $this->myTurn(self::SES1));
        $this->bad($this->sendPv([]));                                  // 同席の選びが無い
        $this->bad($this->sendPv(['attend' => '1']));                   // 同席するのに、印も足した候補も「候補なし」の印も無い
        // 聞き直す（エンジニアにもう一度）
        $this->ok($this->ask(['note' => 'NOTE0470']));
        $this->assertSame('eg_asked', $this->iv()->stage);
        $this->assertSame(1, $this->noteCount($eg, '担当者から面談の日程の確認が届きました'));
        $this->assertSame(1, $this->noteCount(self::SES1, 'エンジニアに面談の日程を聞き直しました'));
        $this->assertSame(1, (int) DB::table('interview_slots')->where('id', $ids[0])->value('eg_ok')); // 前の回答は残る
        $this->assertStringContainsString('NOTE0470', $this->page($eg, $answerUrl));
        $this->ok($this->egAnswer($eid, ['ok' => [$ids[0], $ids[1]]]));
        // 同席する：出られる候補だけを送る
        $this->ok($this->sendPv(['attend' => '1', 'staff_ok' => [$ids[0]]]));
        $iv = $this->iv();
        $this->assertSame('sent_pv', $iv->stage);
        $this->assertSame(1, (int) $iv->staff_attend);
        $this->assertSame([1, null, null], DB::table('interview_slots')->where('interview_id', $iv->id)->orderBy('seq')->pluck('staff_ok')->map(fn ($v) => $v === null ? null : (int) $v)->all());
        $body = DB::table('mail_outbox')->where('kind', 'pv-schedule')->orderByDesc('id')->value('body');
        $this->assertStringContainsString('当日は担当者も同席いたします。', $body);
        $this->assertStringNotContainsString('ご要望のとおり', $body);
        $this->bad($this->sendPv(['attend' => '0']));                    // 二重押し
        $this->assertSame(1, DB::table('mail_outbox')->where('kind', 'pv-schedule')->count());
        $this->assertNow('プロバイダーの確定待ち', 'プロバイダー');
        $this->assertSame(1, $this->rows($this->myTurn(self::SES1)));
        $this->assertStringNotContainsString('class="act"', $this->myTurn(self::SES1));
        $tc = $this->token('confirm');
        $c = $this->pvGet($tc, 'confirm');
        $this->assertStringContainsString('当日は担当者も同席いたします。', $c);
        $this->assertStringContainsString('name="slot_id" value="'.$ids[0].'"', $c);
        $this->assertStringNotContainsString('name="slot_id" value="'.$ids[1].'"', $c);

        // ④⑤ 確定：すぐ「決定」になり、エンジニアと担当者に自動で届く
        $this->pvPost($tc, 'confirm', ['slot_id' => $ids[0], 'style' => 'online', 'online_info' => 'https://meet.example.test/x']);
        $iv = $this->iv();
        $this->assertSame('notified', $iv->stage);
        $this->assertNotNull($iv->notified_at);
        $n = $this->lastNote($eg, '面談が決まりました');
        foreach (['担当者も同席します', fmt_dt($iv->scheduled_at), 'meet.example.test'] as $x) $this->assertStringContainsString($x, $n->body);
        $this->assertStringNotContainsString(self::PROV_NAME, $n->body);
        $this->assertStringNotContainsString('先方', $n->body);
        $s = $this->lastNote(self::SES1, 'プロバイダーが面談の日時を確定しました');
        $this->assertStringContainsString('エンジニアにも知らせました', $s->body);
        $this->assertStringNotContainsString('通達', $s->body);
        $h = $this->page($eg, $answerUrl);
        $this->assertStringContainsString('meet.example.test', $h);
        $this->bad($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/notify", [])); // 通達のボタンは無い。押しても何も起きない

        // ⑦ 日程が決まっても、面談の日の前も後も、上の表から消えない
        $this->assertNow('面談の日を待っています', 'エンジニア・担当者');
        foreach ([self::SES1, self::AS2] as $who) $this->assertSame(1, $this->rows($this->myTurn($who)), $who);
        $this->assertSame(1, $this->rows($this->myTurn(self::ADMIN, '/admin/upper')));
        $this->assertStringContainsString('Q&amp;A を見る', $this->page($eg, '/eg/applications'));
        $this->screens($eid);
        $this->travelTo(now()->addDays(6));
        $this->assertNow('プロバイダーの結果待ち', 'プロバイダー');
        $this->assertSame(1, $this->rows($this->myTurn(self::SES1)));
        $this->screens($eid);

        // 応募の状態は面談の調整のまま（ダッシュボードの数え方は変えない）
        $this->assertSame('interview', $this->app1()->status);
    }

    public function test_attend_must_and_no_are_fixed_by_the_provider(): void
    {
        $eid = $this->propose();
        $eg = $this->eg($eid);
        $this->pvPost($this->token('interview'), 'interview', $this->request('must'));
        $ids = $this->slotIds();
        $iv = $this->iv();
        $this->assertSame('must', $iv->attend_req);
        $this->assertSame(1, (int) $iv->staff_attend);
        $this->assertStringContainsString('担当者も同席します（プロバイダーの希望）', $this->lastNote($eg, '面談の依頼が来ました')->body);
        $this->ok($this->egAnswer($eid, ['ok' => [$ids[0], $ids[1]]]));
        $h = $this->assertNow('プロバイダーへ日程を送る', '担当者');
        foreach (['name="attend" value="1"', 'name="attend" value="0"'] as $x) $this->assertStringNotContainsString($x, $h); // 必要＝変えられない（代理記録の must/no/either の欄は別）
        $this->assertStringContainsString('name="staff_ok[]"', $h);
        $this->bad($this->sendPv(['attend' => '1']));              // 印0件・足した候補0件・「候補なし」の印なし
        $this->ok($this->sendPv(['attend' => '0', 'staff_ok' => [$ids[1]]])); // attend が来ても、必要は同席のまま
        $this->assertSame(1, (int) $this->iv()->staff_attend);
        $body = DB::table('mail_outbox')->where('kind', 'pv-schedule')->orderByDesc('id')->value('body');
        $this->assertStringContainsString('ご要望のとおり、当日は担当者も同席いたします。', $body);
        $tc = $this->token('confirm');
        $c = $this->pvGet($tc, 'confirm');
        $this->assertStringContainsString('name="slot_id" value="'.$ids[1].'"', $c);
        $this->assertStringNotContainsString('name="slot_id" value="'.$ids[0].'"', $c);

        // 候補なしで送る（出し直しを頼む）
        $this->pvPost($tc, 'reoffer', $this->request('no'));
        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        $this->assertSame('no', $iv->attend_req);
        $this->assertSame(0, (int) $iv->staff_attend);
        $ids = $this->slotIds();
        $this->assertSame(0, DB::table('interview_slots')->whereIn('id', $ids)->where(fn ($q) => $q->whereNotNull('staff_ok')->orWhereNotNull('eg_ok'))->count());
        $this->assertStringContainsString('担当者は同席しません', $this->page($eg, "/eg/interviews/{$iv->id}/answer"));
        $this->ok($this->egAnswer($eid, ['ok' => [$ids[0], $ids[2]]]));
        $h = $this->assertNow('プロバイダーへ日程を送る', '担当者');
        $this->assertStringNotContainsString('name="staff_ok[]"', $h);   // 不要＝印の欄は出さない
        $this->ok($this->sendPv(['attend' => '1', 'staff_ok' => [$ids[1]]])); // 変えられない
        $this->assertSame(0, (int) $this->iv()->staff_attend);
        $this->assertSame(2, DB::table('interview_slots')->where('interview_id', $iv->id)->whereNull('superseded_at')->where('eg_ok', 1)->count());
        $body = DB::table('mail_outbox')->where('kind', 'pv-schedule')->orderByDesc('id')->value('body');
        $this->assertStringNotContainsString('当日は担当者も同席', $body);
        $this->assertStringNotContainsString('ご要望のとおり', $body);
    }

    public function test_phone_confirm_notifies_engineer_and_staff_without_notify_step(): void
    {
        $eid = $this->propose();
        $eg = $this->eg($eid);
        $this->pvPost($this->token('interview'), 'interview', $this->request('must'));
        $app = $this->app1();
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/record", ['kind' => 'confirm', 'counterpart' => '架空の相手',
            'date' => $this->day(5), 'from' => '15:00', 'style' => 'onsite', 'place' => '東ビル0470', 'send_mail' => 1]));
        $iv = $this->iv();
        $this->assertSame('notified', $iv->stage);
        $this->assertSame('phone', $iv->confirmed_via);
        $this->assertStringContainsString('ご要望のとおり、当日は担当者も同席いたします。', DB::table('mail_outbox')->where('kind', 'pv-confirmed')->orderByDesc('id')->value('body'));
        $n = $this->lastNote($eg, '面談が決まりました');
        $this->assertStringContainsString('東ビル0470', $n->body);
        $this->assertStringContainsString('担当者も同席します', $n->body);
        $this->assertStringContainsString('東ビル0470', $this->page($eg, "/eg/interviews/{$iv->id}/answer"));
        $this->assertSame(1, $this->noteCount(self::SES1, 'プロバイダーが面談の日時を確定しました')); // 自分あての控え
        $this->assertNow('面談の日を待っています', 'エンジニア・担当者');
        $this->assertSame(1, $this->rows($this->myTurn(self::SES1)));
        $this->screens($eid);
    }

    // ---------- 取りやめ・反映前の行 ----------

    public function test_ac05_decline_closes_asked_interview(): void
    {
        $this->propose();
        $this->assertSame('エンジニアの回答待ち', PARK_LABELS['ivStage']['eg_asked']);
        $this->assertSame('warn', PARK_TONE['eg_asked']);
        $this->assertContains('eg_asked', UpperFlow::OPEN_STAGES);
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $this->ok($this->as(self::SES1)->post('/applications/'.$this->app1()->id.'/upper/record', ['kind' => 'decline', 'reason' => array_key_first(PARK_LABELS['pvDeclineReason'])]));
        $this->assertSame('canceled', $this->iv()->stage);
        $this->assertNow('結果をエンジニアに伝える', '担当者');
        $this->assertSame(1, $this->rows($this->myTurn(self::SES1))); // 結果を伝えるまでは、表に残る
    }

    public function test_ac13_rows_made_before_this_version_can_go_on(): void
    {
        $eid = $this->propose();
        $eg = $this->eg($eid);
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        // 反映前の形：担当者の確認待ち（attend_req は空）
        DB::table('interviews')->where('id', $this->iv()->id)->update(['stage' => 'pv_offered', 'attend_req' => null, 'staff_attend' => null, 'asked_at' => null]);
        $this->assertNow('エンジニアに日程を聞く', '担当者');
        $this->bad($this->egAnswer($eid, ['ok' => [$this->slotIds()[0]]])); // 担当者が聞くまでは、エンジニアは回答できない
        $this->ok($this->ask(['note' => 'LEGACY']));
        $this->assertSame('eg_asked', $this->iv()->stage);
        $ids = $this->slotIds();
        $this->ok($this->egAnswer($eid, ['ok' => [$ids[0]]]));

        // 前の版でエンジニアが回答した形（新しい列は空。同席は担当者が選ぶ）
        $this->assertNow('プロバイダーへ日程を送る', '担当者');
        $this->bad($this->sendPv([]));
        $this->ok($this->sendPv(['attend' => '0']));
        $this->assertStringNotContainsString('当日は担当者も同席', DB::table('mail_outbox')->where('kind', 'pv-schedule')->value('body'));

        // 前の版で決まって、まだエンジニアに知らせていない形 → 担当者が知らせる
        DB::table('interviews')->where('id', $this->iv()->id)->update(['stage' => 'confirmed', 'scheduled_at' => $this->day(5).' 10:00:00', 'notified_at' => null]);
        $this->assertNow('エンジニアに日時を知らせる', '担当者');
        $this->ok($this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/notify', []));
        $this->assertSame('notified', $this->iv()->stage);
        $this->assertSame(1, $this->noteCount($eg, '面談が決まりました'));
        $this->screens($eid);
    }

    public function test_ac20_notice_words(): void
    {
        foreach (['担当者から面談の日程の確認が届きました', 'エンジニアに面談の日程を聞き直しました', 'エンジニアに面談の日程を聞きました', '面談の日程をプロバイダーへ送りました', 'プロバイダーが面談の日時を確定しました',
            '担当者から面談の日程の相談が届きました', '本人に面談の日程を相談しました', '面談の日程を先方へ送りました', '先方が面談の日時を確定しました'] as $head) {
            $this->assertSame('上位', notice_head("{$head}：架空の案件（1次）［CA-000001］")[1], $head);
        }
        foreach (['プロバイダーから合格の連絡がありました', '先方から合格の連絡がありました'] as $head) {
            $this->assertSame('受注', notice_head("{$head}：架空の案件［CA-000001］")[1], $head);
        }
    }

    // ---------- AC18・AC19 届いたメール ----------

    private function inbound(string $subject, ?int $eid): int
    {
        return (int) DB::table('inbound_mails')->insertGetId(['source' => 'file', 'raw_hash' => bin2hex(random_bytes(16)), 'fetched_at' => now_str(), 'received_at' => now_str(),
            'from_email' => $this->pvMail, 'from_name' => '架空', 'subject' => $subject, 'body_text' => '架空の返事です。', 'status' => 'linked',
            'case_id' => $this->w['cid'], 'ses_id' => $this->sesId(self::SES1), 'engineer_id' => $eid, 'sender_kind' => 'provider']);
    }

    public function test_ac18_ac19_mails_are_reachable_from_upper_screens(): void
    {
        $eid = $this->propose();
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $app = $this->app1()->id;
        $linked = $this->inbound('LINKED-0470', $eid);

        $this->assertStringContainsString('未読 0 件', $this->page(self::SES1, '/ses/upper'));
        $h = $this->page(self::SES1, "/applications/$app/upper");
        $this->assertStringContainsString('LINKED-0470', $h);
        $this->assertStringContainsString('href="'.url("/inbound/$linked").'"', $h);
        // AC19 上の帯から開くと、上位調整の画面へ行ける
        $home = $this->page(self::SES1, '/ses');
        $this->assertStringContainsString('プロバイダーからメールが届きました', $home);
        $this->assertStringContainsString('href="'.url("/inbound/$linked").'"', $home);

        $other = $this->inbound('OTHER-0470', null);
        $h = $this->page(self::SES1, '/ses/upper');
        $this->assertStringContainsString('未読 1 件', $h);
        $this->assertStringContainsString('href="'.url('/inbound').'"', $h);
        $list = $this->page(self::SES1, '/inbound');
        foreach (['LINKED-0470', 'OTHER-0470', 'href="'.url('/ses/upper').'" class="tab on"'] as $x) $this->assertStringContainsString($x, $list);

        $d = $this->page(self::SES1, "/inbound/$linked");
        $this->assertStringContainsString('href="'.url("/applications/$app/upper").'"', $d);
        $this->assertStringContainsString('この応募の上位調整を開く', $d);
        $this->page(self::SES1, "/inbound/$other");
        $this->assertStringContainsString('未読 0 件', $this->page(self::SES1, '/ses/upper'));
        $this->assertStringContainsString('href="'.url('/admin/upper').'" class="tab on"', $this->page(self::ADMIN, '/admin/inbound'));
    }

    public function test_empty_company_and_version_and_manuals(): void
    {
        $this->assertStringContainsString('進行中の上位調整はありません。', $this->page(self::SES3, '/ses/upper'));
        $this->assertSame('v0.55.0', config('park.version'));
        $this->pv()->get('/login')->assertOk()->assertSee('v0.55.0');
        foreach (['ses.md' => ['どちらでも良い', '進行中の上位調整'], 'engineer.md' => ['回答・確認が必要な面談', 'どちらでも良い'], 'admin.md' => ['どちらでも良い', '進行中の上位調整']] as $f => $words) {
            $text = file_get_contents(resource_path('manuals/'.$f));
            foreach ($words as $x) $this->assertStringContainsString($x, $text, "$f に「{$x}」が無い");
            foreach (['回答はまだ不要', '本人に相談する', 'あなたの番', '担当者の番'] as $x) $this->assertStringNotContainsString($x, $text, "$f に古い「{$x}」が残っている");
            $this->assertStringNotContainsString('「返信メール」タブ', $text, $f);
        }
    }
}
