<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Ids;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.35.0 の受け入れ条件の残りと境界（V0350AdminLikeSesTest の続き）。名前・アドレスは架空
// A 社（ses1・AS2）と B 社（ses2・BX）。A が受注 SES の案件、B が受注 SES の案件、A のエンジニアの応募・面談・契約、B のエンジニアの案内の返事
class V0350AdminLikeSesMoreTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    private array $w = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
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

    private function as(string $email): static
    {
        $this->flushSession();
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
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

    private function rows(string $html): string
    {
        preg_match_all('#<tr[ >].*?</tr>#s', $html, $m);
        return implode("\n", $m[0]);
    }

    private function main_(string $html): string
    {
        preg_match('/<main.*<\/main>/s', $html, $m);
        return $m[0] ?? $html;
    }

    private function inOrder(string $html, array $needles): void
    {
        $pos = 0;
        foreach ($needles as $n) {
            $p = strpos($html, $n, $pos);
            $this->assertNotFalse($p, "順番どおりに出ない：{$n}");
            $pos = $p + strlen($n);
        }
    }

    public function test_dashboard_order_help_empty_and_winners(): void
    {
        extract($this->w);
        $h = $this->main_($this->page('/admin'));
        $this->inOrder($h, ['<p>稼働状況</p>', '<p>案件一覧</p>', '進捗案件', 'SES 企業', 'class="case-board"', '全3件（10件ずつ）', '<summary>表の見方</summary>', '受注SES：', '<p>管理の状況</p>',
            'いま管理者がやること', '登録の状況', '応募 → 成約', '面談の予定']);
        foreach (['募集中の案件', '案件を登録'] as $x) $this->assertStringNotContainsString($x, $h, $x);
        $this->assertStringContainsString('グループ内（全社）', $h);

        // 受注の列：成約した SES の ID。成約なしで終了は「失」
        DB::table('cases')->where('id', $b)->update(['status' => 'closed']);
        $h = $this->page('/admin');
        preg_match('#<tr data-case="'.$done.'">.*?</tr>#s', $h, $m);
        preg_match('#<td class="won[^"]*">.*?</td>#s', $m[0], $won); // v0.38.6 成約は赤地（res-p）
        $this->assertStringContainsString('res-p', $won[0]);
        $this->assertStringContainsString($this->code('ses_companies', $this->a()), $won[0]);
        preg_match('#<tr data-case="'.$b.'">.*?</tr>#s', $h, $m);
        $this->assertStringContainsString('失', $m[0]);
        $this->assertStringContainsString('won res-lost', $m[0]); // v0.38.6 失注はグレー地

        // チェックを全部外すと 0 件の文
        $h = $this->page('/admin?f=1');
        $this->assertStringContainsString('当てはまる案件はありません。', $h);
        $this->assertStringContainsString('全0件（10件ずつ）', $h);
        // 下書きも出る（U4）。受注 SES が無い案件は「未設定」
        DB::table('cases')->where('id', $a)->update(['status' => 'draft', 'source_ses_id' => null]);
        preg_match('#<tr data-case="'.$a.'">.*?</tr>#s', $this->page('/admin'), $m);
        $this->assertStringContainsString('未設定', $m[0]);
    }

    public function test_bad_query_values_are_ignored(): void
    {
        $bad = [];
        foreach (['/admin', '/admin/ses', '/admin/ses?view=company', '/admin/engineers', '/admin/cases', '/admin/applications', '/admin/upper', '/admin/contracts'] as $url) {
            $sep = str_contains($url, '?') ? '&' : '?';
            foreach (['ses=999999', 'ses=abc', 'ses[]=1', 'ses=-1', 'page=999', 'page=-3', 'f=1&state=x', 'order[]=x', 'q[]=x', 'status[]=x'] as $q) {
                $code = $this->as(self::ADMIN)->get($url.$sep.$q)->status();
                if ($code !== 200) $bad[$url.$sep.$q] = $code;
            }
        }
        $this->assertSame([], $bad);
    }

    // 「登録の状況」の名前と所属は ID とセット（H1）
    public function test_invite_rows_have_ids(): void
    {
        $this->assertSame(1, preg_match('#<h2[^>]*>登録の状況</h2>.*?</table>#s', $this->page('/admin'), $m));
        $card = $m[0];
        foreach ([$this->user(self::SES1)->staff_code, $this->user(self::ADMIN)->admin_code, $this->code('ses_companies', $this->a())] as $c) {
            $this->assertNotEmpty($c);
            $this->assertStringContainsString($c, $card);
        }
        preg_match_all('#<tr[ >].*?</tr>#s', $card, $rows);
        $checked = 0;
        foreach ($rows[0] as $row) {
            if (preg_match_all('#<td.*?</td>#s', $row, $td) < 6) continue;
            $name = trim(strip_tags($td[0][1]));
            $org = trim(strip_tags($td[0][2]));
            if ($name !== '—') $this->assertMatchesRegularExpression('/[A-Z]{2}-\d{6}/', $name, $row);
            if ($org !== '—' && !str_starts_with(trim(strip_tags($td[0][0])), '管理者')) $this->assertMatchesRegularExpression('/SE-\d{6}/', $org, $row);
            $checked++;
        }
        $this->assertGreaterThan(3, $checked);
    }

    // 案件の画面の「案内」の欄（D2）：受注 SES は ID とセット。未設定のときの文
    public function test_case_guide_card_text(): void
    {
        extract($this->w);
        $name = DB::table('ses_companies')->where('id', $this->a())->value('name');
        $h = $this->page("/cases/$a");
        $this->assertStringContainsString('案内は、受注 SES（'.e(id_title($this->code('ses_companies', $this->a()), $name)).'）の担当者が行います。', $h);
        DB::table('cases')->where('id', $a)->update(['source_ses_id' => null]);
        $h = $this->page("/cases/$a");
        $this->assertStringContainsString('受注 SES がまだ決まっていません。この案件は、SES の担当者が登録し直すまで案内できません。', $h);
        $this->assertStringNotContainsString('「編集」で選んでください', $h);
        // 受注 SES の無い案件は、SES も直せない（4 章の影響）
        $this->as(self::SES1)->get("/cases/$a/edit")->assertForbidden();
    }

    // D1「ほかの案件の道は今も 403」
    public function test_admin_other_case_routes_are_forbidden(): void
    {
        $w = $this->world();
        $m = $this->partnerMail($w);
        $stid = (int) DB::table('case_search_staff')->value('id');
        $pm = (int) DB::table('provider_mails')->insertGetId(['case_id' => $w['cid'], 'ses_id' => $this->a(), 'engineer_id' => $w['b1'], 'case_mail_id' => $m->id,
            'reply' => 'interested', 'subject' => '件名', 'body' => '本文', 'status' => 'draft', 'created_at' => now_str(), 'updated_at' => now_str()]);
        $snap = fn () => array_map(fn ($t) => md5(json_encode(DB::table($t)->orderBy('id')->get())), ['cases', 'case_mails', 'case_searches', 'case_search_staff', 'provider_mails', 'applications', 'mail_outbox']);
        $before = $snap();
        $this->as(self::ADMIN);
        $c = $w['cid'];
        $s = $w['sid'];
        $posts = ["/cases/$c/mail/preview", "/cases/$c/mail/send", "/cases/$c/keywords", "/cases/$c/referral/$stid/search", "/cases/$c/referral/$stid/decline",
            "/searches/$s", "/searches/$s/add", "/searches/$s/send", "/searches/$s/staff", "/searches/$s/compose", "/searches/$s/compose/proper", "/searches/$s/compose/draft",
            "/case-mails/{$m->id}/reply", "/case-mails/{$m->id}/result", "/case-mails/{$m->id}/submitted",
            "/case-mails/{$m->id}/provider-draft", "/provider-mails/$pm", "/provider-mails/$pm/send", "/provider-mails/$pm/redraft", "/provider-mails/$pm/discard"];
        $got = [];
        foreach ($posts as $url) {
            $code = $this->post($url, ['engineer_id' => $w['a1'], 'pick' => [$w['a1']], 'subject' => 'x', 'body' => 'y', 'reply' => 'declined', 'result' => 'passed'])->status();
            if ($code !== 403) $got[$url] = $code;
        }
        foreach (["/searches/$s", "/searches/$s/compose", "/case-mails/{$m->id}/doc/resume"] as $url) {
            $code = $this->get($url)->status();
            if ($code !== 403) $got['GET '.$url] = $code;
        }
        // v0.45.1 ［受注 SES に提案を頼む］（handoff）と成約の報告（outcome）のルートは無くなった（404）
        foreach (['handoff', 'outcome'] as $gone) $this->post("/case-mails/{$m->id}/$gone")->assertNotFound();
        $this->assertSame([], $got);
        $this->assertSame($before, $snap());
        // 読むだけの画面は開ける
        foreach (["/cases/$c", "/cases/$c/threads/{$w['a1']}", '/threads', '/admin/inbound', "/provider-mails/$pm", '/admin/providers/cases'] as $url) $this->get($url)->assertOk();
    }

    // D3：PARK窓口担当者の登録・取り込み・AI の読み直し。他社の SES・エンジニア・ログインなしは直せない
    public function test_case_changes_by_role(): void
    {
        extract($this->w);
        config(['services.park_ai.token' => 'test-token']);
        $pv = $this->mkProvider('架空プロバイダー350', 'p350@example.test');
        $this->as(self::SES1)->get('/cases/new')->assertOk();
        $this->post('/cases/import', ['raw_text' => self::RAW])->assertOk();
        $this->post('/cases', ['title' => '窓口が登録', 'price' => 60, 'status' => 'open', 'provider_id' => $pv, 'raw_text' => self::RAW])->assertRedirect();
        $this->assertSame($this->a(), (int) DB::table('cases')->where('title', '窓口が登録')->value('source_ses_id'));
        $this->as(self::AS2)->post("/cases/$a/ai-parse")->assertRedirect();

        $eg = $this->egLogin($egA, 'eg351@example.test');
        $before = DB::table('cases')->orderBy('id')->get()->toArray();
        foreach ([self::SES2, self::BX, $eg] as $who) {
            $this->as($who)->get("/cases/$a/edit")->assertForbidden();
            foreach (["/cases/$a", "/cases/$a/status", "/cases/$a/ai-parse"] as $url) $this->post($url, ['title' => 'よその直し', 'status' => 'closed'])->assertForbidden();
        }
        $this->as($eg)->get('/cases/new')->assertForbidden();
        $this->post('/cases', ['title' => 'EG の登録'])->assertForbidden();
        $this->assertEquals($before, DB::table('cases')->orderBy('id')->get()->toArray());

        $this->flushSession();
        auth()->logout();
        foreach (['/admin', '/admin/upper', '/admin/applications', "/admin/engineers/$egA/results", '/cases/new'] as $url) $this->get($url)->assertRedirect(url('/login'));
    }

    public function test_admin_case_list_columns_and_tabs_keep_ses(): void
    {
        extract($this->w);
        $h = $this->main_($this->page('/admin/cases?status=all&ses='.$this->a()));
        $this->inOrder($h, ['status=open&amp;ses='.$this->a(), '受注SES 未設定', '<table', '受注SES', '金額', '必須', '開始', '配信', '応募', '状態']);
        $this->assertStringContainsString('<a href="'.url("/cases/$a").'">架空A案件</a>', $h);
        $this->assertStringNotContainsString('架空B案件', $this->rows($h));
    }

    public function test_menu_names_and_bands(): void
    {
        // 下の段は、開いているタブの分だけ出る
        // v0.47.0 上位調整は1画面。下の段は無く、受信メールは画面の中のリンクから
        $upper = $this->page('/admin/upper');
        $this->assertStringNotContainsString('class="subtabs"', $upper);
        $this->inOrder($upper, ['進行中の上位調整', 'href="'.url('/admin/inbound').'"']);
        $this->assertStringNotContainsString('class="subtabs"', $this->page('/admin/contracts')); // 2026-12-14 契約・業務は1画面
        foreach (['/admin/applications' => 'エンジニア応募状況一覧', '/admin/upper' => '上位調整一覧', '/admin/contracts' => 'エンジニア契約状況一覧'] as $url => $t) {
            $h = $this->page($url);
            $this->assertStringContainsString('<p>'.$t.'</p>', $h, $url);
            $this->assertMatchesRegularExpression('#<title>[^<]*'.$t.'#u', $h, $url);
        }
    }

    public function test_ses_company_view_search_order_and_left(): void
    {
        $a = $this->code('ses_companies', $this->a());
        $b = $this->code('ses_companies', $this->b());
        DB::table('ses_companies')->where('id', $this->a())->update(['joined_at' => '2026-05-02 00:00:00']);
        DB::table('ses_companies')->where('id', $this->b())->update(['joined_at' => '2026-05-01 00:00:00']);
        $h = $this->rows($this->page('/admin/ses?view=company&order=joined'));
        $this->assertLessThan(strpos($h, $a), strpos($h, $b));
        $this->assertStringContainsString('SES企業ごと', $this->page('/admin/ses'));
        // 窓口担当者の氏名で探せる
        $rep = \App\Services\Registration::repName(DB::table('ses_companies')->find($this->b()))[0]; // 一覧に出ている氏名
        $h = $this->rows($this->page('/admin/ses?view=company&q='.urlencode($rep)));
        $this->assertStringContainsString($b, $h);
        $this->assertStringNotContainsString($a, $h);
        $this->assertStringNotContainsString($a, $this->rows($this->page('/admin/ses?view=company&q=zzzz-none')));
        // 退会済みの企業は選択肢に出ない
        DB::table('ses_companies')->where('id', $this->b())->update(['status' => 'left']);
        foreach (['/admin', '/admin/ses', '/admin/engineers', '/admin/contracts'] as $url) {
            $this->assertSame(1, preg_match('#<select name="ses".*?</select>#s', $this->page($url), $m), $url);
            $this->assertStringContainsString('<option value="'.$this->a().'"', $m[0], $url);
            $this->assertStringNotContainsString('<option value="'.$this->b().'"', $m[0], $url);
        }
    }

    public function test_engineer_results_left_row_empty_and_state(): void
    {
        extract($this->w);
        $h = $this->page("/admin/engineers/$egB/results");
        $this->assertStringContainsString('当てはまる契約はありません。', $h);
        $this->assertStringContainsString('全0件', $h);
        $this->assertStringNotContainsString('data-contract="'.$k.'"', $this->page("/admin/engineers/$egA/results?f=1&state[]=ended"));
        $this->assertStringContainsString('data-contract="'.$k.'"', $this->page("/admin/engineers/$egA/results?f=1&state[]=active"));
        $this->assertStringNotContainsString('data-contract="'.$k.'"', $this->page("/admin/engineers/$egA/results?ses=".$this->b()));
        // SES企業ごと：企業の ID の順
        $h = $this->rows($this->page('/admin/engineers?order=company&q='.urlencode('架空 ')));
        $this->assertLessThan(strpos($h, $this->code('engineers', $egB)), strpos($h, $this->code('engineers', $egA)));
        // 退会済みの行にも［実績］
        DB::table('engineers')->where('id', $egB)->update(['status' => 'left']);
        $this->assertStringContainsString('href="'.url("/admin/engineers/$egB/results").'">実績</a>', $this->page('/admin/engineers?left=1'));
        $this->page("/admin/engineers/$egB/results");
    }

    // E3・E4・E5：状態の文字と件数まで企業の画面と同じ。リンクと戻る先に選択を引き継ぐ。ほかの企業を選ぶと 404
    public function test_applications_states_links_and_back(): void
    {
        $this->partnerMail($this->world());
        // v0.46.0 返事待ちの行と担当者の行は SES の画面だけなので、返事が届き、依頼の行が無い形にして比べる
        DB::table('case_mails')->where('reply', 'none')->update(['reply' => 'interested', 'reply_via' => 'app']);
        DB::table('case_search_staff')->delete();
        extract($this->w);
        $states = function (string $h) {
            preg_match_all('/<tr class="apply-eg" data-eg="(\d+)">.*?<\/tr>/s', $h, $m, PREG_SET_ORDER);
            return array_map(function ($x) {
                preg_match('/<a class="apply-link" href="[^"]*">([^<]*)<\/a>/', $x[0], $s);
                return $x[1].':'.($s[1] ?? '');
            }, $m);
        };
        // v0.46.1 SES の画面は「提案」が P提・G提の2列。依頼の行が無いので、P提が管理者の「提案」と同じになる（G提の列は外して比べる）
        $counts = function (string $h, bool $ses = false) {
            preg_match_all('/<tr class="apply-case".*?<\/tr>/s', $h, $rows);
            return array_map(function ($r) use ($ses) {
                preg_match_all('/<td class="num">(\d*)<\/td>/', $r, $m);
                if ($ses) array_splice($m[1], 1, 1);
                return $m[1];
            }, $rows[0]);
        };
        foreach ([[self::SES1, $this->a()], [self::SES2, $this->b()]] as [$who, $sid]) {
            $mine = $this->page('/ses/applications', $who);
            $adm = $this->page('/admin/applications?ses='.$sid);
            $this->assertNotEmpty($states($mine));
            $this->assertSame($states($mine), $states($adm));
            $this->assertSame($counts($mine, true), $counts($adm));
        }
        $q = 'f=1&amp;state%5B0%5D=progress&amp;ses='.$this->a();
        $h = $this->page('/admin/applications?f=1&state[]=progress&ses='.$this->a());
        $this->assertStringContainsString('href="'.url("/admin/applications/$a/$egA").'?'.$q.'"', $h);
        $d = $this->page("/admin/applications/$a/$egA?f=1&state[]=progress&ses=".$this->a());
        $this->assertStringContainsString(url('/admin/applications').'?'.$q, $d);
        $this->as(self::ADMIN)->get("/admin/applications/$a/$egA?ses=".$this->b())->assertNotFound();
        $this->as(self::ADMIN)->get('/admin/applications/999999/999999')->assertNotFound();
        $this->as(self::ADMIN)->get('/ses/applications')->assertForbidden();
        $this->as(self::ADMIN)->get("/ses/applications/$a/$egA")->assertForbidden();
        $this->assertStringNotContainsString('data-case=', $this->page('/admin/applications?f=1'));
    }

    public function test_upper_same_as_ses_and_links_open(): void
    {
        $ids = function (string $h) {
            preg_match_all('/<tr class="upper-(case|eg)[^"]*" data-(?:case|eg)="(\d+)">/', $h, $m, PREG_SET_ORDER);
            return array_map(fn ($x) => $x[1].':'.$x[2], $m);
        };
        $mine = $this->page('/ses/upper', self::SES1);
        $adm = $this->page('/admin/upper?ses='.$this->a());
        $this->assertNotEmpty($ids($mine));
        $this->assertSame($ids($mine), $ids($adm));
        preg_match_all('#<a class="apply-link" href="([^"\#]+)#', $adm, $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $url) $this->as(self::ADMIN)->get(html_entity_decode($url))->assertOk();
        $this->assertStringContainsString('エンジニアの応募は、まだありません。', $this->page('/admin/upper?ses='.$this->b()));
    }

    // G：氏名はリンク。チェック。二重に終了しても 500 にならない
    public function test_contracts_links_filter_and_end_twice(): void
    {
        extract($this->w);
        $h = $this->page('/admin/contracts');
        $this->assertStringContainsString('href="'.url("/engineers/$egA").'"', $h);
        $this->page("/engineers/$egA");
        $this->page("/contracts/$k");
        $this->assertStringContainsString('当てはまる契約はありません。', $this->page('/admin/contracts?f=1'));
        $this->as(self::ADMIN)->post("/contracts/$k/end", ['reason' => '期間満了'])->assertStatus(302);
        $this->as(self::ADMIN)->post("/contracts/$k/end", ['reason' => '期間満了'])->assertStatus(302);
        $this->assertSame('ended', DB::table('contracts')->where('id', $k)->value('status'));
        $this->assertStringNotContainsString('data-contract="'.$k.'"', $this->page('/admin/contracts?f=1&state[]=active'));
        $this->assertStringContainsString('data-contract="'.$k.'"', $this->page('/admin/contracts?f=1&state[]=ended'));
    }
}
