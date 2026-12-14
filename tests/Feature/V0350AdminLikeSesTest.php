<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CaseAi;
use App\Services\Ids;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.35.0 管理者の画面を SES の画面に合わせる。案件は見るだけ。名前・アドレスは架空
// A 社（ses1・AS2）と B 社（ses2・BX）。A が受注 SES の案件、B が受注 SES の案件、A のエンジニアの応募・面談・契約、B のエンジニアの案内の返事
class V0350AdminLikeSesTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    private array $w = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の案件・応募・契約は数えない
        foreach (['follow_ups', 'invoices', 'contracts', 'interviews', 'application_events', 'applications', 'case_mails', 'case_mail_replies', 'provider_mails', 'inbound_mails',
            'case_offers', 'case_search_members', 'case_search_staff', 'case_search_extras', 'case_searches', 'case_thread_posts', 'case_threads', 'ai_jobs', 'cases'] as $t) DB::table($t)->delete();

        $a = $this->mkCase(['title' => '架空A案件'], self::SES1);
        $b = $this->mkCase(['title' => '架空B案件'], self::SES2);
        $done = $this->mkCase(['title' => '架空受注案件'], self::SES1);
        $egA = $this->mkEng(self::SES1, '架空 甲野', 'K.A');
        $egB = $this->mkEng(self::SES2, '架空 乙山', 'O.B');
        $appA = $this->app_($a, $egA, 'doc_passed');
        DB::table('interviews')->insert(['application_id' => $appA, 'round' => 1, 'result' => 'pending', 'qa_json' => '[]', 'created_at' => now_str()]);
        $appWon = $this->app_($done, $egA, 'won');
        $k = (int) DB::table('contracts')->insertGetId(['application_id' => $appWon, 'case_id' => $done, 'engineer_id' => $egA, 'ses_id' => $this->a(), 'code' => Ids::next('CT'),
            'price' => 7333, 'start_date' => '2027-01-04', 'end_date' => '2027-03-31', 'status' => 'active', 'created_at' => now_str()]);
        DB::table('case_mails')->insert(['case_id' => $b, 'engineer_id' => $egB, 'ses_id' => $this->b(), 'sent_by' => $this->user(self::SES2)->id, 'route' => 'own', 'mode' => 'same',
            'subject' => '件名', 'body' => '本文', 'sent_at' => now_str(), 'reply' => 'interested', 'reply_via' => 'ses', 'replied_at' => now_str()]);
        $this->w = compact('a', 'b', 'done', 'egA', 'egB', 'appA', 'k');
    }

    private function as(string $email, ?string $acting = null): static
    {
        $this->flushSession();
        $u = User::where('email', $email)->firstOrFail();
        $s = [TwoFactor::SESSION_KEY => $u->id];
        if ($acting) $s['acting_role'] = $acting;
        return $this->actingAs($u->fresh())->withSession($s);
    }

    private function a(): int { return $this->sesId(self::SES1); }
    private function b(): int { return $this->sesId(self::SES2); }

    private function app_(int $case, int $eg, string $status): int
    {
        $id = (int) DB::table('applications')->insertGetId(['case_id' => $case, 'engineer_id' => $eg, 'ses_id' => (int) DB::table('engineers')->where('id', $eg)->value('ses_id'),
            'status' => $status, 'code' => Ids::next('AP'), 'applied_at' => now_str(), 'updated_at' => now_str()]);
        DB::table('application_events')->insert(['application_id' => $id, 'status' => $status, 'at' => now_str()]);
        return $id;
    }

    private function code(string $table, int $id): string
    {
        return (string) DB::table($table)->where('id', $id)->value('code');
    }

    private function page(string $url, string $as = self::ADMIN): string
    {
        return $this->as($as)->get($url)->assertOk()->getContent();
    }

    // 表の行（<tr>〜</tr>）の中身だけをつなぐ（上の選択肢は含めない）
    private function rows(string $html): string
    {
        preg_match_all('#<tr[ >].*?</tr>#s', $html, $m);
        return implode("\n", $m[0]);
    }

    private function sheetOrder(string $html): array
    {
        preg_match_all('/<tr class="apply-(case|eg)" data-(?:case|eg)="(\d+)">/', $html, $m, PREG_SET_ORDER);
        return array_map(fn ($x) => $x[1].':'.$x[2], $m);
    }

    // ---------- A ダッシュボード ----------

    public function test_dashboard_shape_and_counts(): void
    {
        $h = $this->page('/admin');
        $this->assertStringNotContainsString('/cases/new', $h);
        foreach (['稼働状況', '案件一覧', '管理の状況', 'いま管理者がやること', '登録の状況', '受注SES', '表の見方'] as $x) $this->assertStringContainsString($x, $h, $x);

        $admin = collect($this->as(self::ADMIN)->get('/admin')->viewData('rows'))->firstWhere('code', $this->code('ses_companies', $this->a()));
        $ses = $this->as(self::SES1)->get('/ses')->viewData('rows')['自社'];
        $this->assertSame($ses, $admin['n']);
    }

    public function test_dashboard_filters_and_pages(): void
    {
        extract($this->w);
        $h = $this->page('/admin?f=1&state[]=ended');
        $this->assertStringContainsString('data-case="'.$done.'"', $h);
        $this->assertStringNotContainsString('data-case="'.$a.'"', $h);
        $this->assertSame(1, preg_match('#<tr data-case="'.$done.'">.*?</tr>#s', $h, $m));
        $this->assertStringContainsString($this->code('ses_companies', $this->a()), $m[0]);

        $h = $this->page('/admin?ses='.$this->a());
        $this->assertStringContainsString('data-case="'.$a.'"', $h);
        $this->assertStringNotContainsString('data-case="'.$b.'"', $h);

        foreach (range(1, 10) as $i) $this->mkCase(['title' => "架空追加{$i}"], self::SES2);
        $h = $this->page('/admin?ses='.$this->b());
        $this->assertStringContainsString('全11件（10件ずつ）', $h);
        $this->assertStringContainsString('page=2#cases', $h);
        $this->assertSame(1, preg_match_all('/<tr data-case=/', $this->page('/admin?ses='.$this->b().'&page=2')));
    }

    // ---------- B・C SES・担当者とエンジニア ----------

    public function test_ses_list_button_and_company_filter(): void
    {
        $codeA = $this->code('ses_companies', $this->a());
        $codeB = $this->code('ses_companies', $this->b());
        foreach (['/admin/ses', '/admin/ses?view=company'] as $url) {
            $h = $this->page($url);
            $this->assertStringContainsString('<a class="btn reg big" href="'.url('/admin/ses/new').'">SES を仮登録</a>', $h);
            $f = $this->page($url.(str_contains($url, '?') ? '&' : '?').'ses='.$this->a());
            $this->assertStringContainsString($codeA, $this->rows($f));
            $this->assertStringNotContainsString($codeB, $this->rows($f));
            $this->assertStringContainsString('ses='.$this->a(), $f); // 表示の切り替えに引き継ぐ
        }
        $h = $this->rows($this->page('/admin/ses?view=company&q='.$codeB));
        $this->assertStringContainsString($codeB, $h);
        $this->assertStringNotContainsString($codeA, $h);
        $h = $this->rows($this->page('/admin/ses?view=company&order=reg'));
        $this->assertLessThan(strpos($h, $codeB), strpos($h, $codeA));
    }

    public function test_engineer_results_and_filter(): void
    {
        extract($this->w);
        $h = $this->page('/admin/engineers');
        $this->assertStringContainsString('href="'.url("/admin/engineers/$egA/results").'">実績</a>', $h);

        // 前の所属の契約も出る
        DB::table('engineers')->where('id', $egA)->update(['ses_id' => $this->b()]);
        $h = $this->page("/admin/engineers/$egA/results");
        $this->assertStringContainsString('<h1>'.id_title($this->code('engineers', $egA), '架空 甲野').'</h1>', $h);
        $this->assertStringContainsString('<p>実績一覧</p>', $h);
        $this->assertStringContainsString('data-contract="'.$k.'"', $h);
        $this->assertStringContainsString($this->code('ses_companies', $this->a()), $this->rows($h));
        $this->as(self::ADMIN)->get('/admin/engineers/999999/results')->assertNotFound();
        $this->as(self::SES1)->get("/admin/engineers/$egA/results")->assertForbidden();

        $h = $this->rows($this->page('/admin/engineers?ses='.$this->a()));
        $this->assertStringNotContainsString($this->code('engineers', $egB), $h);
    }

    // ---------- D 案件は見るだけ ----------

    public function test_admin_cannot_change_cases(): void
    {
        extract($this->w);
        config(['services.park_ai.token' => 'test-token']);
        $job = CaseAi::queue($a, $this->user(self::SES1), true);
        $this->assertNotNull($job);
        $before = DB::table('cases')->orderBy('id')->get()->toArray();

        $this->as(self::ADMIN);
        foreach (['/cases/new', "/cases/$a/edit", "/cases/$a/mail", "/cases/$a/search"] as $url) $this->get($url)->assertForbidden();
        foreach (['/cases/import', '/cases', "/cases/$a", "/cases/$a/status", "/cases/$a/ai-parse", "/ai-jobs/$job/apply-case", "/ai-jobs/$job/drop",
            "/cases/$a/apply", "/cases/$a/distribute", "/cases/$a/search"] as $url) {
            $this->post($url, ['title' => '管理者の直し', 'status' => 'closed', 'engineer_id' => $egA, 'raw_text' => '本文'])->assertForbidden();
        }
        $this->assertEquals($before, DB::table('cases')->orderBy('id')->get()->toArray());
        $this->assertSame('queued', DB::table('ai_jobs')->where('id', $job)->value('status'));

        $h = $this->page("/cases/$a");
        foreach (['編集</a>', '状態の変更', 'AI に読み直してもらう', '元の必須・尚可の文'] as $x) $this->assertStringNotContainsString($x, $h, $x);
    }

    public function test_ses_staff_and_dual_admin_can_still_edit(): void
    {
        extract($this->w);
        $this->as(self::AS2)->get("/cases/$a/edit")->assertOk();
        $this->post("/cases/$a", ['title' => '架空A案件（直し）', 'status' => 'open'])->assertSessionHas('flash.type', 'ok');
        $this->post("/cases/$a/status", ['status' => 'closed'])->assertRedirect();
        $this->assertSame('closed', DB::table('cases')->where('id', $a)->value('status'));

        DB::table('users')->where('email', self::ADMIN)->whereNull('phone')->update(['phone' => '03-0000-0009']);
        DB::table('users')->where('email', self::ADMIN)->update(['secrecy_agreed_at' => now_str()]);
        $this->as(self::ADMIN, 'admin')->post('/admin/ses/'.$this->a().'/staff-dual')->assertSessionHas('flash.type', 'ok');
        $this->as(self::ADMIN, 'ses')->get("/cases/$a/edit")->assertOk();
        $this->post("/cases/$a/status", ['status' => 'open'])->assertRedirect();
        $this->assertSame('open', DB::table('cases')->where('id', $a)->value('status'));
        $this->as(self::ADMIN, 'admin')->get("/cases/$a/edit")->assertForbidden();
    }

    public function test_admin_case_list(): void
    {
        extract($this->w);
        $h = $this->page('/admin/cases?status=all');
        $this->assertStringNotContainsString('/cases/new', $h);
        $this->assertStringContainsString($this->code('ses_companies', $this->a()), $this->rows($h));

        DB::table('cases')->where('id', $b)->update(['source_ses_id' => null]);
        $h = $this->rows($this->page('/admin/cases?status=all&ses=none'));
        $this->assertStringContainsString('架空B案件', $h);
        $this->assertStringContainsString('未設定', $h);
        $this->assertStringNotContainsString('架空A案件', $h);
    }

    // ---------- E 選考・応募 ----------

    public function test_applications_all_and_by_company(): void
    {
        extract($this->w);
        $h = $this->page('/admin/applications');
        foreach ([$egA, $egB] as $e) $this->assertStringContainsString('data-eg="'.$e.'"', $h);
        foreach ([$this->a(), $this->b()] as $s) $this->assertStringContainsString($this->code('ses_companies', $s), $this->rows($h));

        foreach ([[self::SES1, $this->a()], [self::SES2, $this->b()]] as [$who, $sid]) {
            $mine = $this->page('/ses/applications', $who);
            $adm = $this->page('/admin/applications?ses='.$sid);
            $this->assertSame($this->sheetOrder($mine), $this->sheetOrder($adm));
            preg_match('/全\d+件/u', $mine, $m);
            $this->assertStringContainsString($m[0], $adm);
        }
    }

    public function test_application_detail_is_read_only(): void
    {
        extract($this->w);
        $h = $this->page('/admin/applications');
        $this->assertStringContainsString('href="'.url("/admin/applications/$a/$egA").'"', $h);
        $d = $this->page("/admin/applications/$a/$egA");
        $this->assertSame(1, preg_match('/<div class="apply-detail">.*?<\/main>/s', $d, $m));
        $this->assertStringNotContainsString('<form', $m[0]);
        foreach (['開ける画面', '応募を開く', 'href="'.url('/applications/'.$appA).'"', '管理者は見るだけです。', $this->code('ses_companies', $this->a())] as $x) $this->assertStringContainsString($x, $m[0], $x);
        $this->as(self::ADMIN)->get("/admin/applications/$b/$egA")->assertNotFound();
    }

    // ---------- F・G 上位調整と契約 ----------

    public function test_upper_board(): void
    {
        extract($this->w);
        $h = $this->page('/admin/upper');
        // v0.47.0 下の段は無い。タブ「上位調整」が選択中で、受信メールは画面の中のリンクから
        $this->assertStringContainsString('href="'.url('/admin/upper').'" class="tab on"', $h);
        $this->assertStringContainsString('href="'.url('/admin/inbound').'"', $h);
        $this->assertStringContainsString('data-eg="'.$egA.'"', $h);
        $this->assertStringContainsString($this->code('ses_companies', $this->a()), $this->rows($h));
        $this->assertStringNotContainsString('data-eg="'.$egA.'"', $this->page('/admin/upper?ses='.$this->b()));
    }

    public function test_contracts_and_extend(): void
    {
        extract($this->w);
        $h = $this->page('/admin/contracts');
        $this->assertStringContainsString('<th>SES企業</th>', $h);
        $this->assertStringContainsString($this->code('ses_companies', $this->a()), $this->rows($h));
        $this->assertStringContainsString('href="'.url("/contracts/$k").'">開く</a>', $h); // 2026-12-14 「自動更新」はリンクにしない。契約内容・業務報告は「開く」ボタン
        $this->assertStringContainsString('href="'.url("/contracts/$k/reports").'">開く</a>', $h);
        $this->assertStringNotContainsString('data-contract="'.$k.'"', $this->page('/admin/contracts?ses='.$this->b()));
        $this->as(self::ADMIN)->post("/contracts/$k/extend", ['months' => 3])->assertRedirect();
        $this->assertSame(1, (int) DB::table('contracts')->where('id', $k)->value('extensions'));
    }

    // ---------- SES の画面は変わらない・4者 ----------

    public function test_ses_screens_do_not_show_admin_columns(): void
    {
        extract($this->w);
        foreach (['/ses/applications', '/ses/upper', '/ses/contracts', "/ses/engineers/$egA/results"] as $url) {
            $rows = $this->rows($this->page($url, self::SES1));
            $this->assertStringNotContainsString('SES企業', $rows, $url);
            $this->assertStringNotContainsString($this->code('ses_companies', $this->a()), $rows, $url);
        }
    }

    public function test_other_roles_are_forbidden(): void
    {
        extract($this->w);
        $eg = $this->egLogin($egA, 'eg350@example.test');
        foreach ([$eg, self::SES1, self::AS2] as $who) {
            foreach (['/admin', '/admin/applications', "/admin/applications/$a/$egA", '/admin/upper', '/admin/contracts', "/admin/engineers/$egA/results"] as $url) {
                $this->as($who)->get($url)->assertForbidden();
            }
        }
    }
}
