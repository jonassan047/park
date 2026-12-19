<?php

namespace Tests\Feature;

use App\Services\Inbound;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// 手元の PC から .eml を送り込む口（/inbound/push）。合言葉・重複・受信の使える判定
class V0620InboundPushTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = true;

    private const EML = "From: someone@example.test\r\nTo: park+abc@example.test\r\nSubject: Re: test\r\nMessage-ID: <push-1@example.test>\r\nDate: Sat, 19 Dec 2026 10:00:00 +0900\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nこんにちは\r\n";

    public function test_closed_without_token(): void
    {
        config(['park.inbound.push_token' => '']);
        $this->assertFalse(Inbound::enabled());
        $this->call('POST', '/inbound/push', [], [], [], ['HTTP_X_PARK_INBOUND_TOKEN' => ''], self::EML)->assertStatus(403);
    }

    public function test_wrong_token_is_403_and_right_token_saves_once(): void
    {
        Storage::fake('local');
        config(['park.inbound.push_token' => 'secret-token']);
        $this->assertTrue(Inbound::enabled());
        $this->assertFalse(Inbound::imapEnabled());
        $this->call('POST', '/inbound/push', [], [], [], ['HTTP_X_PARK_INBOUND_TOKEN' => 'wrong'], self::EML)->assertStatus(403);
        $this->assertSame(0, DB::table('inbound_mails')->count());

        $h = ['HTTP_X_PARK_INBOUND_TOKEN' => 'secret-token'];
        $this->call('POST', '/inbound/push', [], [], [], $h, self::EML)->assertOk()->assertJson(['status' => 'saved']);
        $this->assertSame('push', DB::table('inbound_mails')->value('source'));
        $this->call('POST', '/inbound/push', [], [], [], $h, self::EML)->assertOk()->assertJson(['status' => 'duplicate']);
        $this->assertSame(1, DB::table('inbound_mails')->count());
        $this->call('POST', '/inbound/push', [], [], [], $h, '')->assertStatus(422);
    }
}
