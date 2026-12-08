<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseMail;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.43.0 メールのリンクは、宛先の人・立場だけが開ける
class V0430LinkRoleTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;
    protected bool $autoReplyLogin = false;

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        $this->flushSession();
        return $this->actingAs($u)->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    private function sent(): array
    {
        $eid = (int) User::where('email', 'eg1@park.example')->value('engineer_id');
        $c = DB::table('cases')->where('status', 'open')->orderBy('id')->first();
        DB::table('case_mails')->where('case_id', $c->id)->where('engineer_id', $eid)->delete();
        CaseMail::send(User::where('email', 'ses1@park.example')->first(), $c, [$eid => ['subject' => '案内', 'body' => '架空の本文']], 'same');
        $m = DB::table('case_mails')->where('case_id', $c->id)->where('engineer_id', $eid)->first();
        return [$c, $m, DB::table('mail_outbox')->where('id', $m->outbox_id)->value('body')];
    }

    public function test_mail_links_carry_the_role(): void
    {
        [$c, $m, $body] = $this->sent();
        foreach (["/r/{$m->token}/interested?as=eg", "/r/{$m->token}/declined?as=eg", "/cases/{$c->id}?as=eg", '/eg/offers?as=eg'] as $x) $this->assertStringContainsString(url($x), $body);
        $this->assertStringNotContainsString('/r/', CaseMail::hideReplyLinks($body));
    }

    public function test_reply_link_is_only_for_the_engineer_who_received_it(): void
    {
        [$c, $m] = $this->sent();
        $url = "/r/{$m->token}/interested?as=eg";
        // ログインしていない：ログイン画面へ（中身は出ない）
        $this->get($url)->assertRedirect(url('/login'));
        $this->post("/r/{$m->token}", ['answer' => 'question', 'note' => 'x'])->assertRedirect(url('/login'));
        // SES・管理者・ほかのエンジニア：開けない・書けない（案件名も出ない）。as を消しても同じ
        foreach (['ses1@park.example', 'admin@park.example', 'eg2@park.example'] as $who) {
            foreach ([$url, "/r/{$m->token}/question"] as $u) $this->as($who)->get($u)->assertForbidden()->assertSee('だけが開けます')->assertDontSee($c->title);
            $this->as($who)->post("/r/{$m->token}", ['answer' => 'question', 'note' => 'x'])->assertForbidden();
        }
        $this->assertDatabaseHas('case_mails', ['id' => $m->id, 'reply' => 'none']);
        // 本人
        $this->as('eg1@park.example')->get($url)->assertOk()->assertSee($c->title);
    }

    public function test_screen_links_in_mail_refuse_the_other_role(): void
    {
        [$c] = $this->sent();
        $this->as('ses1@park.example')->get("/cases/{$c->id}?as=eg")->assertForbidden()->assertSee('だけが開けます')->assertSee('ログアウトして、このリンクを開き直す');
        $this->as('admin@park.example')->get('/eg/offers?as=eg')->assertForbidden();
        $this->as('eg1@park.example')->get("/cases/{$c->id}?as=eg")->assertOk();
        $this->as('eg1@park.example')->get("/cases/{$c->id}?as=ses")->assertForbidden();
        $this->as('ses1@park.example')->get("/cases/{$c->id}?as=ses")->assertOk();
    }

    public function test_logout_returns_only_to_park_links(): void
    {
        $this->as('ses1@park.example')->post('/logout', ['next' => url('/eg/offers?as=eg')])->assertRedirect(url('/eg/offers?as=eg'));
        $this->as('ses1@park.example')->post('/logout', ['next' => 'https://evil.example/'])->assertRedirect('/login');
        $this->as('ses1@park.example')->post('/logout', ['next' => url('/').'.evil.example/'])->assertRedirect('/login');
    }

    public function test_notice_mail_link_has_the_role(): void
    {
        $id = (int) User::where('email', 'ses1@park.example')->value('id');
        \App\Services\Notifier::notify($id, '件名', '本文', '/cases/1#mails', true, 'notice', 'ses');
        $this->assertStringContainsString(url('/cases/1').'?as=ses#mails', DB::table('mail_outbox')->orderByDesc('id')->value('body'));
        $this->assertSame('/cases/1#mails', DB::table('app_notifications')->orderByDesc('id')->value('link')); // 画面のお知らせの道は変えない
    }

    public function test_invite_and_reset_links_refuse_another_logged_in_person(): void
    {
        $eg = User::where('email', 'eg1@park.example')->first();
        foreach (['register' => '/invite/', 'reset' => '/reset/'] as $kind => $path) {
            $token = \App\Services\Workflow::issueToken($eg->id, 1, $kind);
            if ($kind === 'register') DB::table('users')->where('id', $eg->id)->update(['registered_at' => null]);
            else DB::table('users')->where('id', $eg->id)->update(['registered_at' => now_str()]);
            foreach (['admin@park.example', 'ses1@park.example'] as $who) {
                $this->as($who)->get($path.$token)->assertForbidden()->assertSee('だけが開けます')->assertDontSee($eg->email);
                $this->as($who)->post($path.$token, ['password' => 'password99', 'password_confirmation' => 'password99'])->assertForbidden();
            }
        }
    }

    public function test_admin_outbox_hides_personal_links_and_codes_when_mail_is_really_sent(): void
    {
        [, $m] = $this->sent();
        $code = \App\Services\Notifier::queueMail('eg1@park.example', 'x', '確認コード 123456', '123456 '.url('/invite/abcdef0123456789').' '.url('/reset/abcdef0123456789'), '2fa', null, null, false, false);
        config(['mail.default' => 'smtp']);
        $this->as('admin@park.example')->get("/admin/mail/{$m->outbox_id}")->assertOk()->assertDontSee($m->token)->assertSee('（返事のリンク）');
        $this->as('admin@park.example')->get("/admin/mail/$code")->assertOk()->assertDontSee('123456')->assertDontSee('abcdef0123456789');
        $this->as('admin@park.example')->get('/admin/mail')->assertOk()->assertDontSee('確認コード 123456');
    }
}
