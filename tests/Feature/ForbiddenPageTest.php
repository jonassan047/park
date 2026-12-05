<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// v0.38.7 開けない画面で「403」の数字だけを出さない（2026-12-05 TEZZO）。
// 別のタブでエンジニアにログインし直したあと、前の SES のタブでダッシュボードを押した、の再現。
class ForbiddenPageTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    public function test_other_role_page_explains_who_is_logged_in(): void
    {
        $u = User::where('role', 'eg')->whereNotNull('registered_at')->where('active', 1)->firstOrFail();
        $res = $this->actingAs($u)->withSession([TwoFactor::SESSION_KEY => $u->id])->get('/ses');
        $res->assertStatus(403);
        $res->assertSee('この画面は開けません');
        $res->assertSee($u->name);
        $res->assertSee('エンジニア');
        $res->assertSee('さんのホームへ');
        $res->assertSee('ログアウトして、ログインし直す');
        $res->assertDontSee('このページを見る権限がありません');
    }
}
