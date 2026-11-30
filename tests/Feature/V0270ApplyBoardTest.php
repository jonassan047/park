<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApplyBoard;
use App\Services\CaseMail;
use App\Services\Ids;
use App\Services\SamplePurge;
use App\Support\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// v0.27.0 SES・担当者の「エンジニア応募状況一覧」（PLAN 5 章の受け入れ条件と境界）。
// A 社（ses1＝PARK窓口担当者、AS2＝一般担当者。自社・受注 SES）・B 社（ses2）・C 社（ses3）。名前・アドレスは架空
class V0270ApplyBoardTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;

    protected $seed = true;

    private const URL = '/ses/applications';
    private const EMPTY_TEXT = '貴社のエンジニアの返事・応募がある案件は、まだありません。';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の返事・応募は数えない
        foreach (['follow_ups', 'contracts', 'interviews', 'application_events', 'applications', 'case_mails', 'case_mail_replies', 'provider_mails'] as $t) DB::table($t)->delete();
    }

    private function as(string $email): static
    {
        $u = User::where('email', $email)->firstOrFail();
        return $this->actingAs($u->fresh())->withSession([TwoFactor::SESSION_KEY => $u->id]);
    }

    // ---------- 道具 ----------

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

    // 画面の本文（<main> があればその中）だけ
    private function table_(string $html): string
    {
        $this->assertSame(1, preg_match('/<table class="case-board apply-board">.*?<\/table>/s', $html, $m));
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

    // ---------- A 画面の形 ----------

    public function test_a1_a3_a9_screen_shape_for_both_staff(): void
    {
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->html($who);
            $this->assertStringContainsString('エンジニア応募状況一覧', $h);
            foreach (['選考・応募情報', '貴社の応募', '応募・選考一覧'] as $x) $this->assertStringNotContainsString($x, $h);
            preg_match_all('/<th\b[^>]*>(.*?)<\/th>/s', $this->table_($h), $m);
            $this->assertSame(['ID', '案件', '必須項目', '案件受信日', '返信期日', '案件始動日', '提案', '検討', '見送', '応募'], $m[1]);
            $this->assertStringContainsString('<th colspan="4">案件</th>', $h);
            $this->assertStringContainsString('<summary>表の見方</summary>', $h);
            $this->assertStringContainsString('進捗案件', $h);
            $this->assertStringContainsString('終了案件', $h);
            $this->assertSame(2, preg_match_all('/name="state\[\]" value="(progress|ended)" +checked/', $h));
            $this->assertStringContainsString('v0.27.0', $h); // E1
        }
    }

    public function test_a1_b5_admin_unchanged_and_others_forbidden(): void
    {
        $h = $this->as(self::ADMIN)->get('/admin/applications')->assertOk()->getContent();
        $this->assertStringContainsString('選考・応募情報', $h);
        $this->assertStringNotContainsString('エンジニア応募状況一覧', $h);
        $this->as(self::ADMIN)->get(self::URL)->assertForbidden();
        $eg = $this->mkEng(self::SES1, '権限 確認', 'K.K');
        $this->as($this->egLogin($eg, 'eg270@example.test'))->get(self::URL)->assertForbidden();
        auth()->logout();
        $this->get(self::URL)->assertRedirect();
    }

    public function test_a4_a5_k3_counts_and_labels(): void
    {
        $x = $this->mkCase(['title' => '応募一覧X案件']);
        $y = $this->mkCase(['title' => '応募一覧Y案件']);
        DB::table('cases')->where('id', $x)->update(['deadline' => '2026-12-05', 'start_date' => '2027-01-06', 'created_at' => '2026-11-04 09:00:00']);
        [$e1, $e2, $e3, $e4] = [$this->mkEng(self::SES1, '一番 依頼', 'I.I'), $this->mkEng(self::SES1, '二番 問合', 'N.N'), $this->mkEng(self::SES1, '三番 作成', 'S.S'), $this->mkEng(self::SES1, '無言 四郎', 'M.M')];
        $this->mail($x, $e1, 'interested');
        $this->mail($x, $e2, 'question');
        $this->mail($x, $e3, 'interested');
        $this->app_($x, $e3);
        $this->mail($x, $e4, 'none');
        $this->mail($y, $e1, 'question');
        $this->mail($y, $e2, 'declined');

        $rows = $this->board()['rows'];
        $this->assertSame([$y, $x], $rows->pluck('id')->all()); // 新しい順
        $this->assertSame([3, 3, 0, 0], [$rows[1]->n_total, $rows[1]->n_review, $rows[1]->n_skip, $rows[1]->n_applied]);
        $this->assertSame([2, 1, 1, 0], [$rows[0]->n_total, $rows[0]->n_review, $rows[0]->n_skip, $rows[0]->n_applied]);

        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->html($who);
            foreach ([[$x, $e1, '応募依頼'], [$x, $e2, '問合せ'], [$x, $e3, '応募作成'], [$y, $e2, '見送り']] as [$c, $e, $label]) {
                $r = $this->egRow($h, $c, $e);
                $this->assertMatchesRegularExpression('/<span class="badge [a-z]*">'.$label.'<\/span>/', $r);
                $this->assertStringContainsString($this->code('engineers', $e), $r);
                $this->assertStringContainsString('href="'.url('/engineers/'.$e).'"', $r);
            }
            $this->assertStringNotContainsString('無言 四郎', $h);
            foreach (['応募一覧X案件', 'Java、SQL', '2026-11-04', '2026-12-05', '2027-01-06', $this->code('cases', $x), 'href="'.url('/cases/'.$x).'"'] as $s) $this->assertStringContainsString($s, $h);
        }
    }

    public function test_b1_only_replies_or_applications_and_draft_cases(): void
    {
        $silent = $this->mkCase(['title' => '返事なしだけ案件']);
        $eg = $this->mkEng(self::SES1, '無言 五郎', 'M.G');
        $this->mail($silent, $eg, 'none');
        $otherDraft = $this->mkCase(['title' => '他社下書き案件'], self::SES2);
        $this->mail($otherDraft, $eg, 'interested');
        DB::table('cases')->where('id', $otherDraft)->update(['status' => 'draft']);
        $this->assertSame(0, $this->board()['total']);
        $this->assertStringContainsString(self::EMPTY_TEXT, $this->html()); // A8

        // 返事なしでも AP があれば出る
        $apOnly = $this->mkCase(['title' => '応募だけ案件']);
        $this->app_($apOnly, $eg);
        $this->assertSame([$apOnly], $this->board()['rows']->pluck('id')->all());
        // 返事も応募も無い企業は 0 件
        $this->assertStringContainsString(self::EMPTY_TEXT, $this->html(self::SES3));
    }

    // ---------- K2 状態の順 ----------

    public function test_k2_state_order(): void
    {
        $cid = $this->mkCase();
        $n = 0;
        $make = function (string $reply) use ($cid, &$n) {
            $e = $this->mkEng(self::SES1, '順番 '.(++$n), 'J.'.$n);
            return [$e, $this->mail($cid, $e, $reply)];
        };
        $expect = [];

        [$e] = $make('interested'); $expect['返事だけ'] = [$e, 'request'];
        [$e, $m] = $make('interested'); $this->pm($cid, $e, $m, 'interested', 'draft'); $expect['下書き'] = [$e, 'drafting'];
        [$e, $m] = $make('declined'); $this->pm($cid, $e, $m, 'interested', 'draft'); $expect['下書きの後の見送り'] = [$e, 'declined'];
        [$e, $m] = $make('declined'); DB::table('case_mails')->where('id', $m)->update(['handoff_at' => now_str(), 'mode' => 'partner']); $expect['提案依頼の後の見送り'] = [$e, 'declined'];
        [$e] = $make('declined'); $this->app_($cid, $e, 'applied'); $expect['AP(応募)の後の見送り返事'] = [$e, 'drafting'];
        [$e] = $make('interested'); $this->app_($cid, $e, 'rejected'); $expect['出す前の不採用'] = [$e, 'declined'];
        [$e] = $make('interested'); $this->app_($cid, $e, 'withdrawn'); $expect['出す前の辞退'] = [$e, 'declined'];
        [$e, $m] = $make('interested'); $this->pm($cid, $e, $m); $this->app_($cid, $e, 'rejected'); $expect['送信の後の見送り'] = [$e, 'applied'];
        [$e, $m] = $make('declined'); $this->pm($cid, $e, $m); $expect['送信の後の見送り返事'] = [$e, 'applied'];
        [$e, $m] = $make('interested'); $this->pm($cid, $e, $m, 'question'); $expect['問い合わせの送信だけ'] = [$e, 'request'];
        [$e, $m] = $make('interested'); $this->pm($cid, $e, $m, 'interested', 'discarded'); $expect['取りやめた下書き'] = [$e, 'request'];
        [$e] = $make('interested'); $this->app_($cid, $e, 'submitted'); $expect['書類提出だけ・案内あり'] = [$e, 'drafting'];
        [$e] = $make('interested'); $this->app_($cid, $e, 'doc_passed'); $expect['書類通過'] = [$e, 'applied'];
        [$e] = $make('declined'); $this->app_($cid, $e, 'interview'); $expect['面談調整・返事は見送り'] = [$e, 'applied'];
        [$e] = $make('interested'); $this->app_($cid, $e, 'rejected', ['submitted', 'doc_passed', 'rejected']); $expect['書類通過の後の不採用'] = [$e, 'applied'];
        [$e, $m] = $make('interested'); DB::table('case_mails')->where('id', $m)->update(['result' => 'pending']); $expect['先方の結果あり'] = [$e, 'applied'];
        $e = $this->mkEng(self::SES1, '古い データ', 'F.D'); $this->app_($cid, $e, 'submitted'); $expect['案内なし・書類提出'] = [$e, 'applied'];
        $e = $this->mkEng(self::SES1, '案内 なし', 'A.N'); $this->app_($cid, $e, 'applied'); $expect['案内なし・応募'] = [$e, 'drafting'];

        $egs = $this->board()['rows']->firstWhere('id', $cid)->egs->keyBy('engineer_id');
        $got = $want = [];
        foreach ($expect as $name => [$e, $state]) {
            $want[$name] = $state;
            $got[$name] = $egs[$e]->state ?? null;
        }
        $this->assertSame($want, $got);
        $this->html();
    }

    public function test_a6_applied_shows_ap_progress_and_result(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '通過 太郎', 'T.T');
        $m = $this->mail($cid, $e);
        $pm = $this->pm($cid, $e, $m);
        $app = $this->app_($cid, $e, 'doc_passed');
        DB::table('case_mails')->where('id', $m)->update(['result' => 'pending']);
        $r = $this->egRow($this->html(), $cid, $e);
        foreach (['>応募</span>', $this->code('applications', $app), 'href="'.url('/applications/'.$app).'"', '書類通過', '先方の結果：結果待ち', '応募を開く', 'href="'.url('/provider-mails/'.$pm).'"', '送ったメール'] as $s) {
            $this->assertStringContainsString($s, $r);
        }
        $this->assertSame(1, $this->board()['rows'][0]->n_applied);
        // 送信の後の見送り：応募のまま、進み具合に「見送り」
        DB::table('applications')->where('id', $app)->update(['status' => 'rejected']);
        $r = $this->egRow($this->html(), $cid, $e);
        $this->assertStringContainsString('>応募</span>', $r);
        $this->assertMatchesRegularExpression('/<span class="badge [a-z]*">見送り<\/span>/', $r);
    }

    public function test_k9_sent_without_ap_starts_selection_record_once(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '記録 開始', 'K.S');
        $m = $this->mail($cid, $e);
        $this->pm($cid, $e, $m);
        $this->assertStringContainsString('/case-mails/'.$m.'/submitted', $this->egRow($this->html(), $cid, $e));
        $this->as(self::SES1)->post("/case-mails/$m/submitted")->assertRedirect();
        $this->as(self::SES1)->post("/case-mails/$m/submitted")->assertRedirect(); // 二重に押す
        $this->assertSame(1, DB::table('applications')->where('case_id', $cid)->count());
        $r = $this->egRow($this->html(), $cid, $e);
        $this->assertStringNotContainsString('/submitted', $r);
        $this->assertStringContainsString('応募を開く', $r);
    }

    // ---------- A2・A7・K5 絞り込みとページ ----------

    public function test_a2_progress_and_ended_filter(): void
    {
        $e = $this->mkEng(self::SES1, '絞り 込み', 'S.K');
        $open = $this->mkCase(['title' => '絞込募集中']);
        $won = $this->mkCase(['title' => '絞込他社受注']);
        $closed = $this->mkCase(['title' => '絞込終了']);
        foreach ([$open, $won, $closed] as $c) $this->mail($c, $e);
        $this->app_($won, $this->mkEng(self::SES2, '受注 他社', 'J.T'), 'won');
        DB::table('cases')->where('id', $closed)->update(['status' => 'closed']);

        $ids = fn (array $st) => $this->board(state: $st)['rows']->pluck('id')->all();
        $this->assertSame([$open], $ids(['progress']));
        $this->assertSame([$closed, $won], $ids(['ended']));
        $this->assertSame([], $ids([]));

        $h = $this->html(query: '?f=1&state[]=ended');
        $this->assertStringContainsString('絞込終了', $h);
        $this->assertStringNotContainsString('絞込募集中', $h);
        $h = $this->html(query: '?f=1&state[]=progress');
        $this->assertStringContainsString('絞込募集中', $h);
        $this->assertStringNotContainsString('絞込他社受注', $h);
        $this->assertStringContainsString(self::EMPTY_TEXT, $this->html(query: '?f=1'));
        // おかしな値でも落ちない
        $this->html(query: '?f=1&state=zzz&page=-5');
        $this->html(query: '?page[]=1&f[]=1');
    }

    public function test_a7_ten_per_page(): void
    {
        $e = $this->mkEng(self::SES1, '頁 送り', 'P.O');
        $ids = [];
        for ($i = 1; $i <= 11; $i++) {
            $ids[] = $c = $this->mkCase(['title' => "頁案件{$i}番"]);
            $this->mail($c, $e);
            if ($i === 10) {
                $h = $this->html();
                $this->assertStringContainsString('全10件', $h);
                $this->assertStringNotContainsString('class="pager"', $h);
            }
        }
        $h = $this->html(query: '?f=1&state[]=progress');
        $this->assertSame(10, substr_count($h, 'class="apply-case"'));
        $this->assertStringContainsString('全11件（10件ずつ）', $h);
        $this->assertStringContainsString(e(url(self::URL).'?'.http_build_query(['f' => 1, 'state' => ['progress'], 'page' => 2])), $h);
        $h2 = $this->html(query: '?page=2');
        $this->assertSame(1, substr_count($h2, 'class="apply-case"'));
        $this->assertStringContainsString('data-case="'.$ids[0].'"', $h2);
        $this->assertSame(2, $this->board(page: 99)['page']);
    }

    // ---------- B 出さないもの ----------

    public function test_b2_b3_no_other_company_and_no_money(): void
    {
        DB::table('ses_companies')->where('id', $this->b())->update(['name' => 'ホカシャ秘匿企業']);
        $cid = $this->mkCase(['title' => '秘匿確認案件', 'price' => 987654]);
        $mine = $this->mkEng(self::SES1, '自社 だけ', 'J.D');
        $other = $this->mkEng(self::SES2, '秘匿 花子', 'QX.ZW');
        $other2 = $this->mkEng(self::SES2, '秘匿 次郎', 'QY.ZV');
        $this->mail($cid, $mine, 'interested', ['price_text' => '876543円']);
        $om = $this->mail($cid, $other, 'question', ['price_text' => '765432円', 'reply_note' => '他社の要点ヒミツ']);
        $this->app_($cid, $other, 'won', [], ['proposed_price' => 654321]);
        $this->app_($cid, $other2, 'applied');
        $this->app_($cid, $mine, 'doc_passed', [], ['proposed_price' => 543210]);
        $this->pm($cid, $other, $om);

        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->html($who, '?f=1&state[]=ended');
            $this->assertStringContainsString('自社 だけ', $h);
            foreach (['秘匿 花子', '秘匿 次郎', 'QX.ZW', 'QY.ZV', 'ホカシャ秘匿企業', '他社の要点ヒミツ', $this->code('engineers', $other), $this->code('engineers', $other2),
                '987654', '987,654', '876543', '765432', '654321', '543210', '543,210', self::PROV_NAME, '@example.test', '架空 提供', self::PROV_TEL] as $s) {
                $this->assertStringNotContainsString($s, $this->table_($h), $s);
            }
            foreach (['秘匿 花子', 'QX.ZW', 'ホカシャ秘匿企業', '987654', self::PROV_NAME] as $s) $this->assertStringNotContainsString($s, $h, $s);
        }
        $c = $this->board()['rows'][0];
        $this->assertSame([1, 0, 0, 1], [$c->n_total, $c->n_review, $c->n_skip, $c->n_applied]);
    }

    public function test_b4_moved_engineer(): void
    {
        $mailOnly = $this->mkCase(['title' => '移動案内だけ案件']);
        $withAp = $this->mkCase(['title' => '移動応募あり案件']);
        $after = $this->mkCase(['title' => '移動後の案内案件'], self::SES2);
        $e = $this->mkEng(self::SES1, '移動 三郎', 'I.S');
        $this->mail($mailOnly, $e);
        $this->mail($withAp, $e);
        $app = $this->app_($withAp, $e, 'rejected');
        DB::table('engineers')->where('id', $e)->update(['ses_id' => $this->b()]);

        $this->assertSame([$withAp], $this->board()['rows']->pluck('id')->all());
        $r = $this->egRow($this->html(), $withAp, $e);
        $this->assertStringContainsString('href="'.url('/applications/'.$app).'"', $r);
        $this->assertStringNotContainsString('href="'.url('/engineers/'.$e).'"', $r);
        $this->assertStringNotContainsString('<form', $r);
        $this->assertSame([], $this->board(self::SES2)['rows']->pluck('id')->all());

        $this->mail($after, $e);
        $this->assertSame([$after], $this->board(self::SES2)['rows']->pluck('id')->all());
        $this->assertSame([$withAp], $this->board()['rows']->pluck('id')->all());
    }

    // 移ったあとの会社で書いた返事の要点は、前の会社の画面（残っている応募の行の「問合せ履歴」）に出ない
    public function test_b4_history_after_move_is_not_shown_to_old_company(): void
    {
        $case = $this->mkCase(['title' => '履歴移動案件'], self::SES3);
        $e = $this->mkEng(self::SES1, '履歴 移動', 'R.I');
        $this->mail($case, $e);
        CaseMail::reply($case, $e, 'question', '移動前の要点', 'app');
        $this->app_($case, $e, 'rejected');
        DB::table('engineers')->where('id', $e)->update(['ses_id' => $this->b()]);
        $this->mail($case, $e, 'none', ['ses_id' => $this->b(), 'route' => 'own']);
        CaseMail::reply($case, $e, 'question', '移動後にB社で書いた要点', 'ses', (int) $this->user(self::SES2)->id);

        $this->assertStringNotContainsString('移動後にB社で書いた要点', $this->html());
    }

    // 前の会社で書いた返事の要点は、移った先の会社の画面に出ない
    public function test_b4_history_before_move_is_not_shown_to_new_company(): void
    {
        $case = $this->mkCase(['title' => '履歴引継案件'], self::SES3);
        $e = $this->mkEng(self::SES1, '履歴 引継', 'R.H');
        $this->mail($case, $e, 'none', ['ses_id' => $this->a(), 'route' => 'own']);
        CaseMail::reply($case, $e, 'question', '前の会社の内輪の要点', 'ses', (int) $this->user(self::SES1)->id);
        DB::table('engineers')->where('id', $e)->update(['ses_id' => $this->b()]);
        $this->mail($case, $e, 'none', ['ses_id' => $this->b(), 'route' => 'own']);
        CaseMail::reply($case, $e, 'question', '今の会社の要点', 'ses', (int) $this->user(self::SES2)->id);

        $h = $this->html(self::SES2);
        $this->assertStringContainsString('今の会社の要点', $h);
        $this->assertStringNotContainsString('前の会社の内輪の要点', $h);
    }

    // ---------- C 次の操作 ----------

    public function test_c2_source_buttons(): void
    {
        $cid = $this->mkCase();
        [$r, $q, $d] = [$this->mkEng(self::SES1, '操作 依頼', 'S.I'), $this->mkEng(self::SES1, '操作 問合', 'S.T'), $this->mkEng(self::SES1, '操作 見送', 'S.M')];
        $mr = $this->mail($cid, $r);
        $mq = $this->mail($cid, $q, 'question');
        $md = $this->mail($cid, $d, 'declined');
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->html($who);
            $row = $this->egRow($h, $cid, $r);
            $this->assertSame(2, substr_count($row, 'action="'.url("/case-mails/$mr/provider-draft").'"'));
            $this->assertStringContainsString('name="intent" value="question"', $row);
            foreach (['提案メールを作る', 'PVに問い合わせる', '>やり取り</a>'] as $s) $this->assertStringContainsString($s, $row);
            $this->assertStringNotContainsString("/case-mails/$mr/reply", $row);
            $this->assertStringNotContainsString('handoff', $row);

            $row = $this->egRow($h, $cid, $q);
            foreach (["/case-mails/$mq/provider-draft", "/case-mails/$mq/reply", 'name="back" value="apps"', 'value="interested"', 'value="declined"', 'value="question"', '>記録</button>', '>やり取り</a>'] as $s) $this->assertStringContainsString($s, $row);
            $this->assertStringNotContainsString('提案メールを作る', $row);

            $row = $this->egRow($h, $cid, $d);
            foreach (['理由：理由の記録なし（担当者）', "/case-mails/$md/reply"] as $s) $this->assertStringContainsString($s, $row);
            $this->assertStringNotContainsString('provider-draft', $row);
        }
    }

    public function test_c2_partner_row_handoff_and_k10(): void
    {
        $cid = $this->mkCase(['title' => 'パートナー案件']);
        $e = $this->mkEng(self::SES2, '協力 六郎', 'K.R');
        $m = $this->mail($cid, $e, 'interested', ['ses_id' => $this->b(), 'route' => 'own', 'mode' => 'partner']);
        $h = $this->html(self::SES2);
        $row = $this->egRow($h, $cid, $e);
        foreach (["/case-mails/$m/handoff", '受注 SES に提案を頼む', 'プロバイダーへの問い合わせは受注 SES が行います。', 'name="back" value="apps"'] as $s) $this->assertStringContainsString($s, $row);
        foreach (['provider-draft', 'PVに問い合わせる</button>', '提案メールを作る'] as $s) $this->assertStringNotContainsString($s, $row);
        // 受注 SES（A 社）の画面には出ない
        $this->assertStringNotContainsString('協力 六郎', $this->html());
        // handoff なしの partner 行は、PV の下書きを作れない
        $this->as(self::SES1)->post("/case-mails/$m/provider-draft", ['intent' => 'question'])->assertForbidden();
        // 他社・受注 SES・管理者は頼めない
        foreach ([self::SES1, self::SES3, self::ADMIN] as $who) $this->as($who)->post("/case-mails/$m/handoff", ['back' => 'apps'])->assertForbidden();

        // 募集を終えた案件は、頼むボタンを出さない
        DB::table('cases')->where('id', $cid)->update(['status' => 'closed']);
        $row = $this->egRow($this->html(self::SES2), $cid, $e);
        $this->assertStringNotContainsString('/handoff', $row);
        $this->assertStringContainsString('募集を終えた案件では、提案を頼めません。', $row);
        DB::table('cases')->where('id', $cid)->update(['status' => 'open']);

        // 一覧から頼むと一覧へ戻り、状態は応募作成。二度押しても1回
        $this->as(self::SES2)->post("/case-mails/$m/handoff", ['back' => 'apps', 'f' => '1', 'state' => ['progress']])
            ->assertRedirect(self::URL.'?'.http_build_query(['f' => 1, 'state' => ['progress']]));
        $first = DB::table('case_mails')->where('id', $m)->value('handoff_at');
        $this->assertNotNull($first);
        $this->as(self::SES2)->post("/case-mails/$m/handoff", ['back' => 'apps'])->assertRedirect(self::URL);
        $this->assertSame(1, DB::table('audit_log')->where('action', 'partner-handoff')->count());
        $row = $this->egRow($this->html(self::SES2), $cid, $e);
        $this->assertStringContainsString('>応募作成</span>', $row);
        $this->assertStringContainsString('受注 SES に提案を頼みました（', $row);
        $this->assertStringContainsString('/cases/'.$cid.'#partner-mails', $row);

        // 受注 SES が PV へ送った印が付くと「応募」。最後の結果は未記録なら案件を開く
        DB::table('case_mails')->where('id', $m)->update(['result' => 'passed', 'outcome' => null]);
        $row = $this->egRow($this->html(self::SES2), $cid, $e);
        foreach (['>応募</span>', '先方の結果：合格', '案件を開く'] as $s) $this->assertStringContainsString($s, $row);
        $this->assertStringNotContainsString('/submitted', $row);
        DB::table('case_mails')->where('id', $m)->update(['outcome' => 'won']);
        $this->assertStringContainsString('最後の結果：成約', $this->egRow($this->html(self::SES2), $cid, $e));
    }

    public function test_c2_neither_side_has_no_operation(): void
    {
        $cid = $this->mkCase(); // 受注は A 社
        $r = $this->mkEng(self::SES2, '本人 返事', 'H.H');
        $q = $this->mkEng(self::SES2, '本人 質問', 'H.Q');
        $mr = $this->mail($cid, $r, 'interested', ['reply_via' => 'app']);
        $this->mail($cid, $q, 'question', ['reply_via' => 'link']);
        $h = $this->html(self::SES2);
        foreach ([$r, $q] as $e) {
            $row = $this->egRow($h, $cid, $e);
            $this->assertStringContainsString('返事は本人が PARK の画面で行います。', $row);
            $this->assertStringContainsString('案件を開く', $row);
            $this->assertStringNotContainsString('<form', $row);
        }
        // 画面で隠すだけでなく、サーバーも断る
        $this->as(self::SES2)->post("/case-mails/$mr/reply", ['reply' => 'declined', 'back' => 'apps'])->assertForbidden();
        $this->as(self::SES2)->post("/case-mails/$mr/provider-draft", ['intent' => 'question'])->assertForbidden();
        $this->as(self::SES2)->post("/case-mails/$mr/handoff")->assertForbidden();
        $this->as(self::SES2)->post("/case-mails/$mr/submitted")->assertForbidden();
        $this->assertSame('interested', DB::table('case_mails')->where('id', $mr)->value('reply'));
    }

    public function test_c3_back_apps(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '戻り 先', 'M.S');
        $m = $this->mail($cid, $e, 'question');
        $back = self::URL.'?f=1&state%5B0%5D=progress';
        foreach ([self::SES1, self::AS2] as $who) {
            $this->as($who)->post("/case-mails/$m/reply", ['reply' => 'interested', 'back' => 'apps', 'f' => '1', 'state' => ['progress'], 'page' => '1'])
                ->assertRedirect($back)->assertSessionHas('flash.msg', '返事を記録しました。');
        }
        $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => 'question', 'back' => 'apps', 'page' => '3'])->assertRedirect(self::URL.'?page=3');
        $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => 'question', 'back' => 'apps'])->assertRedirect(self::URL);
        // 許した値だけで組み直す
        $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => 'question', 'back' => 'apps', 'f' => '1', 'state' => ['ended', 'https://evil.example', 'x'], 'page' => '-2'])
            ->assertRedirect(self::URL.'?f=1&state%5B0%5D=ended');
        $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => 'question'])->assertRedirect("/cases/$cid#mails");
        $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => 'question', 'back' => 'https://evil.example'])->assertRedirect("/cases/$cid#mails");
        // 他社・管理者・エンジニアは記録できない
        $eg = $this->egLogin($e, 'eg271@example.test');
        foreach ([self::SES2, self::SES3, self::ADMIN, $eg] as $who) $this->as($who)->post("/case-mails/$m/reply", ['reply' => 'declined', 'back' => 'apps'])->assertForbidden();
        $this->assertSame('question', DB::table('case_mails')->where('id', $m)->value('reply'));
    }

    public function test_33_pv_question_draft(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '問合 入口', 'T.I');
        $m = $this->mail($cid, $e);
        $res = $this->as(self::AS2)->post("/case-mails/$m/provider-draft", ['intent' => 'question']);
        $pm = DB::table('provider_mails')->where('case_mail_id', $m)->first();
        $this->assertSame(['question', 'draft'], [$pm->reply, $pm->status]);
        $res->assertRedirect("/provider-mails/{$pm->id}");
        // 二重に押しても、意向を変えて押しても、新しく作らない
        $this->as(self::SES1)->post("/case-mails/$m/provider-draft", ['intent' => 'question'])->assertRedirect("/provider-mails/{$pm->id}");
        $this->as(self::SES1)->post("/case-mails/$m/provider-draft")->assertRedirect("/provider-mails/{$pm->id}");
        $this->assertSame(1, DB::table('provider_mails')->count());
        // 問合せの下書きがあるだけでは、状態は応募依頼のまま。履歴に下書きが出る
        $row = $this->egRow($this->html(), $cid, $e);
        $this->assertStringContainsString('>応募依頼</span>', $row);
        $this->assertStringContainsString('プロバイダーへの問い合わせ：下書き', $row);
        $this->assertStringContainsString('href="'.url('/provider-mails/'.$pm->id).'"', $row);
        // 他社・管理者は 403
        foreach ([self::SES2, self::SES3, self::ADMIN] as $who) $this->as($who)->post("/case-mails/$m/provider-draft", ['intent' => 'question'])->assertForbidden();
        // question 以外の intent は無視（返事から決める）
        $e2 = $this->mkEng(self::SES1, '無視 意向', 'M.I');
        $m2 = $this->mail($cid, $e2);
        $this->as(self::SES1)->post("/case-mails/$m2/provider-draft", ['intent' => 'declined'])->assertRedirect();
        $this->assertSame('interested', DB::table('provider_mails')->where('case_mail_id', $m2)->value('reply'));
    }

    public function test_c4_thread_link_and_d3_thread_count_without_body(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '会話 七郎', 'K.N');
        $this->mail($cid, $e);
        $tid = DB::table('case_threads')->insertGetId(['case_id' => $cid, 'engineer_id' => $e, 'ses_id' => $this->a(), 'partner_ses_id' => $this->a(), 'created_at' => now_str(), 'last_post_at' => now_str()]);
        DB::table('case_thread_posts')->insert(['thread_id' => $tid, 'from_side' => 'eg', 'from_label' => '本人', 'body' => 'やり取り本文ヒミツ', 'created_at' => now_str()]);
        $h = $this->html();
        $row = $this->egRow($h, $cid, $e);
        $this->assertStringContainsString('<details class="apply-history">', $row);
        $this->assertStringContainsString('やり取り：1件', $row);
        $this->assertStringContainsString('href="'.url("/cases/$cid/threads/$e").'"', $row);
        $this->assertStringNotContainsString('やり取り本文ヒミツ', $h);
    }

    public function test_c5_reason_and_who(): void
    {
        $cid = $this->mkCase();
        $n = 0;
        $make = function () use (&$n) { return $this->mkEng(self::SES1, '理由 '.(++$n), 'R.'.$n); };
        $link = $make(); $this->mail($cid, $link, 'declined', ['reply_via' => 'link', 'reply_note' => '勤務地が遠い']);
        $app = $make(); $this->mail($cid, $app, 'declined', ['reply_via' => 'app']);
        $ses = $make(); $this->mail($cid, $ses, 'declined', ['reply_via' => 'ses', 'reply_note' => '単価が合わない']);
        $rej = $make(); $this->mail($cid, $rej); $this->app_($cid, $rej, 'rejected', [], ['reject_reason' => 'スキル不足', 'reject_note' => '経験が浅い']);
        $self = $make(); $this->mail($cid, $self); $sid = $this->app_($cid, $self, 'withdrawn');
        $egMail = $this->egLogin($self, 'eg272@example.test');
        DB::table('application_events')->where('application_id', $sid)->update(['user_id' => $this->user($egMail)->id, 'note' => '別の仕事が決まった']);
        $staff = $make(); $this->mail($cid, $staff); $tid = $this->app_($cid, $staff, 'withdrawn');
        DB::table('application_events')->where('application_id', $tid)->update(['user_id' => $this->user(self::SES1)->id, 'note' => '都合により取り下げ']);

        $h = $this->html();
        foreach ([[$link, '勤務地が遠い（本人）'], [$app, '理由の記録なし（本人）'], [$ses, '単価が合わない（担当者）'], [$rej, 'スキル不足：経験が浅い（担当者）'],
            [$self, '別の仕事が決まった（本人）'], [$staff, '都合により取り下げ（担当者）']] as [$e, $text]) {
            $row = $this->egRow($h, $cid, $e);
            $this->assertStringContainsString('理由：'.$text, $row);
        }
        // 応募の見送り・辞退は、返事では戻さない
        foreach ([$rej, $self, $staff] as $e) $this->assertStringNotContainsString('/reply"', $this->egRow($h, $cid, $e));
    }

    // ---------- D 履歴 ----------

    public function test_d1_history_grows_without_duplicates(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '履歴 八郎', 'R.Y');
        $m = $this->mail($cid, $e, 'none');
        foreach ([['question', '勤務時間を確認'], ['question', '勤務時間を確認'], ['interested', '勤務時間を確認']] as [$reply, $note]) {
            $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => $reply, 'note' => $note])->assertRedirect();
        }
        $rows = DB::table('case_mail_replies')->orderBy('id')->get();
        $this->assertSame(['question', 'interested'], $rows->pluck('reply')->all());
        $this->assertSame([(int) $this->user(self::SES1)->id, $m, 'ses'], [(int) $rows[0]->user_id, (int) $rows[0]->case_mail_id, $rows[0]->via]);
        $this->as(self::SES1)->post("/case-mails/$m/submitted")->assertRedirect();
        $this->assertSame(2, DB::table('case_mail_replies')->count());
        // 不正な返事は足さない。案内の無い人にも足さない
        CaseMail::reply($cid, $e, 'bogus', 'x', 'ses');
        CaseMail::reply($cid, $this->mkEng(self::SES1, '案内 無し', 'A.M'), 'interested', null, 'app');
        $this->assertSame(2, DB::table('case_mail_replies')->count());
        // 前と同じ値に戻るのは、別の1行
        CaseMail::reply($cid, $e, 'question', '勤務時間を確認', 'ses');
        $this->assertSame(3, DB::table('case_mail_replies')->count());

        // D3：新しい順に、日時・返事・要点・誰
        $row = $this->egRow($this->html(), $cid, $e);
        $this->assertStringContainsString('<summary>問合せ履歴</summary>', $row);
        preg_match_all('/<li>(.*?)<\/li>/s', $row, $li);
        $this->assertCount(3, $li[1]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}　問合せ　勤務時間を確認（担当者）/u', $li[1][0]);
        $this->assertStringContainsString('応募依頼', $li[1][1]);
    }

    public function test_d3_no_history_block_without_question(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '質問 無し', 'S.N');
        $this->mail($cid, $e, 'none');
        CaseMail::reply($cid, $e, 'interested', null, 'link');
        $this->assertStringNotContainsString('apply-history', $this->egRow($this->html(), $cid, $e));
    }

    public function test_d2_migration_copies_current_replies(): void
    {
        $cid = $this->mkCase();
        $e1 = $this->mkEng(self::SES1, '写し 一', 'U.I');
        $e2 = $this->mkEng(self::SES1, '写し 二', 'U.N');
        $e3 = $this->mkEng(self::SES1, '写し 三', 'U.S');
        $this->mail($cid, $e1, 'interested');
        $new = $this->mail($cid, $e1, 'question', ['reply_note' => '新しい方', 'replied_at' => '2026-11-05 08:00:00']);
        $this->mail($cid, $e2, 'declined', ['replied_at' => null, 'sent_at' => '2026-10-20 09:00:00']);
        $this->mail($cid, $e3, 'none');
        $before = DB::table('case_mails')->orderBy('id')->get()->toJson();

        $migration = require database_path('migrations/2026_11_30_000001_case_mail_replies.php');
        foreach ([1, 2] as $_) { // 流し直しても同じ
            $migration->up();
            $rows = DB::table('case_mail_replies')->orderBy('engineer_id')->get();
            $this->assertSame([[$e1, 'question', '2026-11-05 08:00:00'], [$e2, 'declined', '2026-10-20 09:00:00']],
                $rows->map(fn ($r) => [(int) $r->engineer_id, $r->reply, $r->created_at])->all());
            $this->assertSame([$new, '新しい方', null], [(int) $rows[0]->case_mail_id, $rows[0]->note, $rows[0]->user_id]);
        }
        $this->assertSame($before, DB::table('case_mails')->orderBy('id')->get()->toJson());

        DB::table('case_mail_replies')->delete();
        $this->assertSame(2, CaseMail::copyReplies());
    }

    public function test_d4_demo_reset(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, 'やり 直し', 'Y.N');
        $keep = $this->mkEng(self::SES1, '残る 人', 'N.H');
        foreach ([$e, $keep] as $x) {
            $this->mail($cid, $x, 'none');
            CaseMail::reply($cid, $x, 'question', 'デモ要点', 'ses');
        }
        $args = ['case' => $this->code('cases', $cid), 'engineer' => $this->code('engineers', $e)];

        $this->artisan('park:demo-reset', $args)->expectsOutputToContain('case_mail_replies')->assertExitCode(0);
        $this->assertSame(2, DB::table('case_mail_replies')->count()); // 見るだけでは消えない

        $this->artisan('park:demo-reset', $args + ['--yes' => true])->assertExitCode(0);
        $this->assertSame([$keep], DB::table('case_mail_replies')->pluck('engineer_id')->map(fn ($v) => (int) $v)->all());
        $files = Storage::disk('local')->files('backups');
        $this->assertCount(1, $files);
        $json = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertCount(1, $json['case_mail_replies']);
        $this->assertSame('デモ要点', $json['case_mail_replies'][0]['note']);
        // 2回目（0件）でも落ちない
        $this->artisan('park:demo-reset', $args + ['--yes' => true])->assertExitCode(0);
    }

    public function test_sample_purge_includes_history(): void
    {
        $this->assertArrayHasKey('case_mail_replies', SamplePurge::ORDER);
        $sample = DB::table('engineers')->where('email', 'like', '%@park.example')->value('id');
        $this->assertNotNull($sample);
        $cid = (int) DB::table('cases')->value('id');
        $real = (int) DB::table('engineers')->insertGetId(['name' => '実在 九郎', 'email' => 'real270@example.com', 'ses_id' => $this->a(), 'created_at' => now_str()]);
        $realCase = (int) DB::table('cases')->insertGetId(['title' => '実在の案件', 'status' => 'open', 'created_at' => now_str()]);
        $ins = fn (int $c, int $e) => (int) DB::table('case_mail_replies')->insertGetId(['case_id' => $c, 'engineer_id' => $e, 'reply' => 'question', 'created_at' => now_str()]);
        $bySample = $ins($realCase, (int) $sample);
        $kept = $ins($realCase, $real);

        $plan = SamplePurge::plan();
        $flat = json_encode($plan);
        $this->assertStringContainsString('case_mail_replies', $flat);
        $del = $plan['del'] ?? $plan['ids'] ?? null;
        $this->assertNotNull($del, '消す一覧のキー：'.implode(',', array_keys($plan)));
        $ids = array_map('intval', $del['case_mail_replies']);
        $this->assertContains($bySample, $ids);
        $this->assertNotContains($kept, $ids);
        $this->assertLessThan(array_search('case_mails', array_keys(SamplePurge::ORDER)), array_search('case_mail_replies', array_keys(SamplePurge::ORDER)));
    }
}
