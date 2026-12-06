<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApplyBoard;
use App\Services\Ids;
use App\Support\TwoFactor;
use Illuminate\Support\Facades\DB;

// 「エンジニア応募状況一覧」とその詳細画面のテストで使う道具（V0270・V0290）。
// 使う側は V0170World を use して、定数 URL（/ses/applications）を持つ
trait V0270Tools
{
    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    // v0.39.0 返信内容の精査（3段）を済ませた状態にする（精査より先の流れを確かめるテスト用）
    private function passCheck(int $caseMailId): void
    {
        $now = now_str();
        DB::table('case_mails')->where('id', $caseMailId)->update(['check_required_at' => $now, 'check_question_at' => $now, 'check_other_at' => $now]);
    }

    private function a(): int { return $this->sesId(self::SES1); }
    private function b(): int { return $this->sesId(self::SES2); }

    private function mail(int $case, int $eg, string $reply = 'interested', array $over = []): int
    {
        $src = (int) DB::table('cases')->where('id', $case)->value('source_ses_id');
        $egSes = (int) DB::table('engineers')->where('id', $eg)->value('ses_id');
        return (int) DB::table('case_mails')->insertGetId($over + [
            'case_id' => $case, 'engineer_id' => $eg, 'ses_id' => $src, 'sent_by' => $this->user(self::SES1)->id, 'route' => $src === $egSes ? 'own' : 'group', 'mode' => 'same',
            'subject' => '件名', 'body' => '本文', 'sent_at' => '2026-11-01 10:00:00', 'reply' => $reply,
            'reply_via' => $reply === 'none' ? null : 'ses', 'replied_at' => $reply === 'none' ? null : '2026-11-02 10:00:00',
        ]);
    }

    private function app_(int $case, int $eg, string $status = 'applied', array $events = [], array $over = []): int
    {
        $id = (int) DB::table('applications')->insertGetId($over + [
            'case_id' => $case, 'engineer_id' => $eg, 'ses_id' => (int) DB::table('engineers')->where('id', $eg)->value('ses_id'),
            'status' => $status, 'code' => Ids::next('AP'), 'applied_at' => now_str(), 'updated_at' => now_str(),
        ]);
        foreach ($events ?: [$status] as $s) DB::table('application_events')->insert(['application_id' => $id, 'status' => $s, 'at' => now_str()]);
        return $id;
    }

    private function pm(int $case, int $eg, int $cm, string $reply = 'interested', string $status = 'sent'): int
    {
        return (int) DB::table('provider_mails')->insertGetId([
            'case_id' => $case, 'ses_id' => (int) DB::table('cases')->where('id', $case)->value('source_ses_id'), 'engineer_id' => $eg, 'case_mail_id' => $cm,
            'reply' => $reply, 'subject' => '件名', 'body' => '本文', 'status' => $status, 'sent_at' => $status === 'sent' ? '2026-11-03 10:00:00' : null,
            'created_at' => now_str(), 'updated_at' => now_str(),
        ]);
    }

    private function board(string $as = self::SES1, array $state = ['progress', 'ended'], int $page = 1): array
    {
        return ApplyBoard::page($this->user($as), $state, $page);
    }

    private function row(int $case, int $eg, string $as = self::SES1): ?object
    {
        $c = $this->board($as)['rows']->firstWhere('id', $case);
        return $c?->egs->firstWhere('engineer_id', $eg);
    }

    private function html(string $as = self::SES1, string $query = ''): string
    {
        return $this->as($as)->get(self::URL.$query)->assertOk()->getContent();
    }

    // 一覧の表だけ
    private function table_(string $html): string
    {
        $this->assertSame(1, preg_match('/<table class="apply-sheet">.*?<\/table>/s', $html, $m));
        return $m[0];
    }

    private function egRow(string $html, int $case, int $eg): string
    {
        $parts = preg_split('/(?=<tr class="apply-case")/', $this->table_($html));
        foreach ($parts as $p) {
            if (!str_contains($p, 'data-case="'.$case.'"')) continue;
            $this->assertSame(1, preg_match('/<tr class="apply-eg" data-eg="'.$eg.'">.*?<\/tr>/s', $p, $m), "案件 {$case} にエンジニア {$eg} の行がある");
            return $m[0];
        }
        $this->fail("案件 {$case} の行がない");
    }

    private function code(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('code');
    }

    // 詳細画面の全体
    private function detailPage(int $case, int $eg, string $as = self::SES1, string $query = ''): string
    {
        return $this->as($as)->get(self::URL."/$case/$eg".$query)->assertOk()->getContent();
    }

    // 詳細画面の本文（ヘッダーのログアウトのフォームなどは除く）
    private function detail(int $case, int $eg, string $as = self::SES1, string $query = ''): string
    {
        $this->assertSame(1, preg_match('/<div class="apply-detail">.*?<\/main>/s', $this->detailPage($case, $eg, $as, $query), $m));
        return $m[0];
    }

    // 詳細画面の「次の操作」の欄（欄が無ければ空）
    private function ops(int $case, int $eg, string $as = self::SES1): string
    {
        return preg_match('/<div class="ops">.*?<\/div>/s', $this->detail($case, $eg, $as), $m) ? $m[0] : '';
    }
}
