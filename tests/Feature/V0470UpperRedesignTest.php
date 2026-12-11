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

// v0.47.0 先方の画面の見た目／担当者の同席 → 本人に相談／上位調整の画面（PLAN-v0470.md）。名前・アドレスはすべて架空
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

    // ログインしていない人（先方）になる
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
        $this->fail("先方あてのメールに {$action} のリンクが無い");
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

    private function request(): array
    {
        return ['slots' => [['kind' => 'exact', 'date' => $this->day(5), 'from' => '10:00', 'to' => '11:00'],
            ['kind' => 'exact', 'date' => $this->day(6), 'from' => '14:00'],
            ['kind' => 'rough', 'date_r' => $this->day(7), 'part' => 'pm']],
            'style' => 'online', 'online_info' => 'https://meet.example.test/x', 'agenda' => 'V0470TOPIC'];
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

    private function ask(array $data)
    {
        return $this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/ask', $data);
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

    // 担当者の画面：段階の帯・番の札・「いまやること」がちょうど1つ
    private function assertNow(string $title, string $turn): string
    {
        $h = $this->page(self::SES1, '/applications/'.$this->app1()->id.'/upper');
        $this->assertStringContainsString('class="flow-steps upper-steps', $h);
        $this->assertSame(1, substr_count($h, 'aria-current="step"'), $title);
        $this->assertStringContainsString('いまの番：<b>'.$turn.'</b>', $h, $title);
        $this->assertSame(1, substr_count($h, 'class="card now-card'), $title);
        $this->assertMatchesRegularExpression('#class="card now-card[^"]*">\s*<header><h2>'.preg_quote($title, '#').'</h2>#u', $h);
        return $h;
    }

    // 「あなたの番」の表（無ければ空）
    private function myTurn(string $who, string $url = '/ses/upper'): string
    {
        return preg_match('#<table class="my-turn">.*?</table>#s', $this->page($who, $url), $m) ? $m[0] : '';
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

    // ---------- 先方の画面（AC01〜AC04） ----------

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
        $slots = DB::table('interview_slots')->where('interview_id', $this->iv()->id)->orderBy('seq')->get();
        $this->assertSame($this->day(5), substr((string) $slots[0]->slot_date, 0, 10));
        $this->assertSame('rough', $slots[2]->kind);
        $this->assertSame($this->day(7), substr((string) $slots[2]->slot_date, 0, 10));
        $this->assertSame('pm', $slots[2]->part);
        $this->assertPvFrame($this->pvGet($t, 'interview')); // 使用済み

        $ids = $this->slotIds();
        $this->ok($this->ask(['attend' => '0']));
        $this->ok($this->as($this->eg($eid))->post('/eg/interviews/'.$this->iv()->id.'/answer', ['ok' => $ids]));
        $this->ok($this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/send-pv', []));
        $tc = $this->token('confirm');
        $c = $this->pvGet($tc, 'confirm');
        $this->assertPvFrame($c);
        $this->assertStringNotContainsString(UpperFlow::ATTEND_LINE, $c);
        // 大まかな候補は、日付と開始が要る
        $this->pv()->post("/p/$tc/confirm", ['slot_id' => $ids[2], 'style' => 'online'])->assertRedirect()->assertSessionHasErrors();
        // 日時指定の候補は、選ぶだけで送れる
        $this->pvPost($tc, 'confirm', ['slot_id' => $ids[0], 'style' => 'online']);
        $this->assertSame($this->day(5).' 10:00', substr((string) $this->iv()->scheduled_at, 0, 16));

        $tr = $this->token('result');
        $this->assertPvFrame($this->pvGet($tr, 'result')); // 面談の日の前の案内
        $this->travelTo(now()->addDays(6));
        $r = $this->pvGet($tr, 'result');
        $this->assertPvFrame($r);
        $this->assertStringContainsString('class="body result-pick"', $r);

        $css = file_get_contents(public_path('css/park.css'));
        $this->assertMatchesRegularExpression('#@media \(max-width: 560px\) \{\s*\.pv #', $css);
    }

    // ---------- 流れ（AC05〜AC12・AC14〜AC17・AC22） ----------

    public function test_flow_staff_decides_attendance_then_asks_engineer(): void
    {
        $eid = $this->propose();
        $eg = $this->eg($eid);
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $app = $this->app1();
        $iv = $this->iv();
        $ids = $this->slotIds();
        $answerUrl = "/eg/interviews/{$iv->id}/answer";

        // AC06 依頼が来た時点
        $this->assertSame('pv_offered', $iv->stage);
        $this->assertSame(1, $this->noteCount(self::SES1, '面談の依頼が来ました'));
        $this->assertContains(UpperFlow::FLAG_ASK, UpperFlow::flags([(int) $app->id])[(int) $app->id]);
        $this->assertStringContainsString(UpperFlow::FLAG_ASK, collect(Todo::ses($this->sesId(self::SES1)))->pluck('text')->implode('|'));
        $note = $this->lastNote($eg, '面談の依頼が来ました');
        $this->assertStringContainsString('回答はまだ不要', $note->body);
        foreach (['meet.example.test', self::PROV_NAME] as $x) $this->assertStringNotContainsString($x, $note->body);
        $h = $this->page($eg, $answerUrl);
        foreach (['V0470TOPIC', '回答はまだ不要です', 'flow-steps', 'いまの番：<b>担当者</b>'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertStringNotContainsString('name="ok[]"', $h);
        $this->bad($this->as($eg)->post($answerUrl, ['ok' => [$ids[0]]]));
        $this->assertSame('pv_offered', $this->iv()->stage);
        $this->assertStringNotContainsString('面談の日程の回答', collect(Todo::eg($eid))->pluck('text')->implode('|'));
        // AC12 相談の前は、代理の記録はできない
        $this->bad($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/eg-answer", ['ok' => [$ids[0]]]));

        // AC14・AC17・AC22
        $this->assertNow('同席を決めて、本人に相談する', '担当者');
        foreach ([self::SES1, self::AS2] as $who) {
            $list = $this->myTurn($who);
            $this->assertSame(1, substr_count($list, '<tr><td>'), $who);
            foreach ([$app->code, $this->code('engineers', $eid), $this->code('cases', $this->w['cid'])] as $c) $this->assertStringContainsString('<span class="code">'.$c.'</span>', $list);
            $all = $this->page($who, '/ses/upper');
            $this->assertStringNotContainsString('class="subtabs"', $all);
            $this->assertStringContainsString('href="'.url('/ses/upper').'" class="tab on"', $all);
        }
        $this->assertStringNotContainsString($app->code, $this->myTurn(self::SES2));
        $admin = $this->page(self::ADMIN, '/admin/upper');
        $this->assertStringNotContainsString('class="subtabs"', $admin);
        $this->assertStringContainsString('担当者の番（1件）', $admin);
        $this->assertStringContainsString('<span class="code">'.$this->code('ses_companies', $this->sesId(self::SES1)).'</span>', $this->myTurn(self::ADMIN, '/admin/upper'));
        $this->screens($eid);

        // AC07 相談する
        $this->bad($this->ask([]));
        $this->bad($this->ask(['attend' => '1']));
        foreach ([self::SES2, self::SES3, $eg, self::ADMIN] as $who) {
            $this->as($who)->post("/interviews/{$iv->id}/upper/ask", ['attend' => '0'])->assertForbidden();
        }
        $this->ok($this->ask(['attend' => '1', 'staff_ok' => [$ids[0], $ids[2]], 'note' => 'NOTE0470']));
        $iv = $this->iv();
        $this->assertSame('eg_asked', $iv->stage);
        $this->assertSame(1, (int) $iv->staff_attend);
        $this->assertSame((int) $this->user(self::SES1)->id, (int) $iv->asked_by);
        $mine = DB::table('interview_slots')->where('interview_id', $iv->id)->orderBy('seq')->pluck('staff_ok')->map(fn ($v) => $v === null ? null : (int) $v)->all();
        $this->assertSame([1, null, 1], $mine);
        $this->assertSame(1, $this->noteCount($eg, '担当者から面談の日程の相談が届きました'));
        $this->assertSame(1, $this->noteCount(self::SES1, '本人に面談の日程を相談しました'));
        $h = $this->page($eg, $answerUrl);
        foreach (['担当者も同席します', 'NOTE0470', 'name="ok[]" value="'.$ids[0].'"', 'name="ok[]" value="'.$ids[2].'"', 'いまの番：<b>本人</b>'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertStringNotContainsString('name="ok[]" value="'.$ids[1].'"', $h);
        $list = $this->page($eg, '/eg/applications');
        foreach (['あなたの番（1件）', '日程を回答する', 'flow-steps'] as $x) $this->assertStringContainsString($x, $list);
        $this->assertStringContainsString('面談の日程の回答', collect(Todo::eg($eid))->pluck('text')->implode('|'));
        $this->assertSame('', $this->myTurn(self::SES1));

        // AC15 まとめと折りたたみ
        $h = $this->assertNow('本人の回答待ち', '本人');
        $this->as(self::SES1)->get("/applications/{$app->id}/upper")->assertSeeInOrder(['class="card now-card', '<h2>面談の内容（1回目）</h2>',
            '<h2>先方とのやり取り</h2>', '<h2>届いたメール</h2>', '<h2>この応募</h2>'], false);
        foreach (['先方の返事を代わりに記録する（電話など）', '先方用のリンク', '電話などで日時が決まった', '同席を変えて本人に相談し直す'] as $x) {
            $this->assertStringContainsString('<summary>'.$x.'</summary>', $h);
        }

        // AC08 回答（聞いていない候補は受け付けない）。直せる
        $this->ok($this->as($eg)->post($answerUrl, ['ok' => [$ids[0], $ids[1]], 'comment' => '同席ありがとうございます']));
        $this->assertSame('eg_answered', $this->iv()->stage);
        $this->assertNull(DB::table('interview_slots')->where('id', $ids[1])->value('eg_ok'));
        $this->assertSame(1, $this->noteCount(self::SES1, 'エンジニアが面談の日程を回答しました'));
        $this->ok($this->as($eg)->post($answerUrl, ['ok' => [$ids[2]]]));
        $this->assertNow('先方へ日程を送る', '担当者');
        $this->assertSame(1, substr_count($this->myTurn(self::SES1), '<tr><td>'));

        // AC09 同席を変えて相談し直す
        $this->ok($this->ask(['attend' => '0']));
        $this->assertSame('eg_asked', $this->iv()->stage);
        $this->assertSame(0, DB::table('interview_slots')->where('interview_id', $iv->id)->whereNotNull('staff_ok')->count());
        $this->assertSame(2, $this->noteCount($eg, '担当者から面談の日程の相談が届きました'));
        $this->assertStringContainsString('相談し直しです', $this->lastNote($eg, '担当者から面談の日程の相談が届きました')->body);
        $h = $this->page($eg, $answerUrl);
        foreach ($ids as $id) $this->assertStringContainsString('name="ok[]" value="'.$id.'"', $h);

        // AC12 代理の記録 → もう一度同席ありで相談 → 回答
        $this->ok($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/eg-answer", ['ok' => [$ids[0]]]));
        $this->assertSame('eg_answered', $this->iv()->stage);
        $this->ok($this->ask(['attend' => '1', 'staff_ok' => [$ids[0]]]));
        $this->ok($this->as($eg)->post($answerUrl, ['ok' => [$ids[0]]]));

        // AC10 先方へ送る
        $this->ok($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/send-pv", []));
        $this->assertStringContainsString(UpperFlow::ATTEND_LINE, DB::table('mail_outbox')->where('kind', 'pv-schedule')->orderByDesc('id')->value('body'));
        $this->bad($this->ask(['attend' => '0']));
        $this->assertNow('先方の確定待ち', '先方');
        $this->assertSame('', $this->myTurn(self::SES1));
        $tc = $this->token('confirm');
        $this->assertStringContainsString(UpperFlow::ATTEND_LINE, $this->pvGet($tc, 'confirm'));

        // AC11 先方が出し直す
        $this->pvPost($tc, 'reoffer', $this->request());
        $iv = $this->iv();
        $this->assertSame('pv_offered', $iv->stage);
        $this->assertSame(1, (int) $iv->staff_attend);
        $this->assertNull($iv->asked_at);
        $new = $this->slotIds();
        $this->assertSame(0, DB::table('interview_slots')->whereIn('id', $new)->where(fn ($q) => $q->whereNotNull('staff_ok')->orWhereNotNull('eg_ok'))->count());
        $h = $this->assertNow('同席を決めて、本人に相談する', '担当者');
        $this->assertMatchesRegularExpression('#name="attend" value="1"\s+checked#', $h);

        // 相談 → 電話で確定（AC12）→ 通達の前は、本人に出ない（AC16）
        $this->ok($this->ask(['attend' => '1', 'staff_ok' => [$new[0]]]));
        $this->ok($this->as(self::SES1)->post("/applications/{$app->id}/upper/record", ['kind' => 'confirm', 'counterpart' => '架空の相手',
            'date' => $this->day(5), 'from' => '15:00', 'style' => 'onsite', 'place' => '架空ビル0470', 'send_mail' => 1]));
        $this->assertSame('confirmed', $this->iv()->stage);
        $this->assertSame('phone', $this->iv()->confirmed_via);
        $this->assertStringContainsString(UpperFlow::ATTEND_LINE, DB::table('mail_outbox')->where('kind', 'pv-confirmed')->orderByDesc('id')->value('body'));
        $this->assertNow('本人に通達する', '担当者');
        $h = $this->page($eg, $answerUrl);
        $this->assertStringContainsString('いまの番：<b>先方</b>', $h);
        $this->assertStringNotContainsString('架空ビル0470', $h);
        $this->screens($eid);

        // 通達
        $this->ok($this->as(self::SES1)->post("/interviews/{$iv->id}/upper/notify", []));
        $this->assertStringContainsString('担当者も同席します', $this->lastNote($eg, '面談が決まりました')->body);
        $this->assertNow('面談・先方の結果待ち', '先方');
        $this->assertStringContainsString('Q&amp;A を見る', $this->page($eg, '/eg/applications'));
        $this->screens($eid);

        // AC20 相談を挟んでも、応募の状態は面談の調整のまま（ダッシュボードの数え方は変えない）
        $this->assertSame('interview', $this->app1()->status);
    }

    // ---------- AC05・AC13・AC20・AC21 ----------

    public function test_ac05_decline_closes_asked_interview(): void
    {
        $this->propose();
        $this->assertSame('本人の回答待ち', PARK_LABELS['ivStage']['eg_asked']);
        $this->assertSame('warn', PARK_TONE['eg_asked']);
        $this->assertContains('eg_asked', UpperFlow::OPEN_STAGES);
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $this->ok($this->ask(['attend' => '0']));
        $this->ok($this->as(self::SES1)->post('/applications/'.$this->app1()->id.'/upper/record', ['kind' => 'decline', 'reason' => array_key_first(PARK_LABELS['pvDeclineReason'])]));
        $this->assertSame('canceled', $this->iv()->stage);
        $this->assertNow('結果を本人に伝える', '担当者');
    }

    public function test_ac13_rows_made_before_this_version_can_go_on(): void
    {
        $this->propose();
        $this->pvPost($this->token('interview'), 'interview', $this->request());
        $this->assertNull($this->iv()->staff_attend);
        $this->assertNow('同席を決めて、本人に相談する', '担当者');

        // 前の版で本人が回答した形（新しい列は空）
        $ids = $this->slotIds();
        DB::table('interview_slots')->where('id', $ids[0])->update(['eg_ok' => 1]);
        DB::table('interviews')->where('id', $this->iv()->id)->update(['stage' => 'eg_answered', 'eg_answered_at' => now_str()]);
        $this->assertNow('先方へ日程を送る', '担当者');
        $this->ok($this->as(self::SES1)->post('/interviews/'.$this->iv()->id.'/upper/send-pv', []));
        $this->assertStringNotContainsString(UpperFlow::ATTEND_LINE, DB::table('mail_outbox')->where('kind', 'pv-schedule')->value('body'));
    }

    public function test_ac20_notice_words(): void
    {
        foreach (['担当者から面談の日程の相談が届きました', '本人に面談の日程を相談しました'] as $head) {
            $this->assertSame('上位', notice_head("{$head}：架空の案件（1次）［CA-000001］")[1], $head);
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
        $this->assertStringContainsString('いま、あなたの番の応募はありません。', $this->page(self::SES3, '/ses/upper'));
        $this->assertSame('v0.52.0', config('park.version'));
        $this->pv()->get('/login')->assertOk()->assertSee('v0.52.0');
        foreach (['ses.md', 'engineer.md', 'admin.md'] as $f) {
            $text = file_get_contents(resource_path('manuals/'.$f));
            foreach (['本人に相談する', '回答はまだ不要'] as $x) $this->assertStringContainsString($x, $text, "$f に「{$x}」が無い");
            $this->assertStringNotContainsString('「返信メール」タブ', $text, $f);
        }
    }
}
