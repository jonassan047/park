<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    // テストは見本データで動かす（各テストの $seed = true で入る）
    protected $seeder = \Database\Seeders\SampleSeeder::class;

    // 案件の登録・編集（POST /cases, /cases/{id}）は、プロバイダーの選択が必須（v0.11.0）。
    // 既存のテストは案件の中身を確かめるのが目的なので、指定が無ければ見本のプロバイダーを足して送る。必須の確かめは $autoProvider = false で行う
    protected bool $autoProvider = true;

    // 返事のリンク（/r/{token}）は、本人のエンジニアでログインしないと開けない（v0.43.0）。
    // 返事の中身を確かめるテストは、本人で入った形にして開く。権限そのものの確かめは $autoReplyLogin = false で行う
    protected bool $autoReplyLogin = true;

    public function get($uri, array $headers = [])
    {
        $this->loginForReplyLink($uri);
        return parent::get($uri, $headers);
    }

    private function loginForReplyLink($uri): void
    {
        if (!$this->autoReplyLogin || !is_string($uri) || !preg_match('#^/r/([0-9a-f]{32})#', $uri, $m)) return;
        $eid = DB::table('case_mails')->where('token', $m[1])->value('engineer_id');
        if (!$eid) return;
        $id = DB::table('users')->where('engineer_id', $eid)->value('id');
        if (!$id) {
            $id = DB::table('users')->insertGetId(['email' => "reply-eg{$eid}@example.test", 'name' => '返事 本人', 'role' => 'eg', 'engineer_id' => $eid, 'active' => 1, 'created_at' => now_str(), 'updated_at' => now_str()]);
        }
        $this->completeProfile((int) $id);
        $this->actingAs(\App\Models\User::find($id))->withSession([\App\Support\TwoFactor::SESSION_KEY => $id]);
    }

    public function post($uri, array $data = [], array $headers = [])
    {
        $this->loginForReplyLink($uri);
        if ($this->autoProvider && is_string($uri) && preg_match('#^/cases(/\d+)?$#', parse_url($uri, PHP_URL_PATH) ?? '') && !array_key_exists('provider_id', $data)) {
            $pid = DB::table('providers')->where('email', 'test-provider@example.test')->value('id')
                ?: DB::table('providers')->insertGetId(['name' => 'テスト提供元', 'sei' => 'テスト', 'email' => 'test-provider@example.test', 'created_at' => now_str(), 'updated_at' => now_str()]);
            $data['provider_id'] = $pid;
        }
        return parent::post($uri, $data, $headers);
    }

    // テストで作った人（W::createUser など）が、足りない項目の画面で止まらないよう、必須項目と同意を入れて本登録済みの形にする。
    // $userId は users の id。SES の人は担当者として入れる（会社の項目は触らない）
    protected function completeProfile(int $userId, array $extra = []): void
    {
        $u = DB::table('users')->find($userId);
        $upd = ['registered_at' => $u->registered_at ?: now_str(), 'profile_completed_at' => $u->profile_completed_at ?: now_str(), 'phone' => $u->phone ?: '03-0000-0009'];
        if ($u->role === 'admin' && !$u->company_name) $upd['company_name'] = 'テスト企業';
        if ($u->role === 'ses') $upd['secrecy_agreed_at'] = $u->secrecy_agreed_at ?: now_str();
        DB::table('users')->where('id', $userId)->update($extra + $upd);
        if ($u->role === 'eg' && $u->engineer_id) {
            $e = DB::table('engineers')->find($u->engineer_id);
            DB::table('engineers')->where('id', $e->id)->update([
                'phone' => $e->phone ?: '090-0000-0009', 'postal_code' => $e->postal_code ?: '100-0001', 'address' => $e->address ?: '東京都（テスト）',
                'kana_sei' => $e->kana_sei ?: 'てすと', 'kana_mei' => $e->kana_mei ?: 'たろう', 'name_sei' => $e->name_sei ?: 'テスト', 'name_mei' => $e->name_mei ?: '太郎',
                'consent_at' => $e->consent_at ?: now_str(), 'self_confirmed_at' => $e->self_confirmed_at ?: now_str(), 'registered_at' => $e->registered_at ?: now_str(),
            ]);
        }
    }

    // 確認コード（mail_outbox の最新の「確認コード 123456」の件名から読む）
    protected function lastTwoFactorCode(): string
    {
        $subject = (string) DB::table('mail_outbox')->where('subject', 'like', '%確認コード%')->orderByDesc('id')->value('subject');
        preg_match('/(\d{6})/', $subject, $m);
        return $m[1] ?? '';
    }

    // やること（Todo）の中身を1つの文にする。画面の上の箱は 2026-11-28 に外した
    protected function todoText(string $email): string
    {
        $u = \App\Models\User::where('email', $email)->firstOrFail();
        return implode("\n", array_map(fn ($t) => $t['text'].' '.$t['do'], \App\Services\Todo::for($u)));
    }
}
