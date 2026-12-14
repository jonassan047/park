<?php

namespace Tests\Feature;

use App\Services\ApplyBoard;
use App\Services\CaseMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.29.0 「エンジニア応募状況一覧」の作り直し（4 マスの行）と、案件×エンジニアの詳細画面（PLAN 5 章）。名前・アドレスは架空
class V0290ApplyDetailTest extends TestCase
{
    use RefreshDatabase;
    use V0170World;
    use V0270Tools;

    protected $seed = true;

    private const URL = '/ses/applications';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        // 見本の返事・応募・配信は数えない
        foreach (['follow_ups', 'contracts', 'interviews', 'application_events', 'applications', 'case_offers', 'case_mails', 'case_mail_replies', 'provider_mails'] as $t) DB::table($t)->delete();
    }

    // ---------- A 一覧 ----------

    public function test_a2_a4_a5_engineer_row_has_only_four_cells(): void
    {
        $cid = $this->mkCase(['title' => '四マス案件']);
        $req = $this->mkEng(self::SES1, '四枡 依頼', 'Y.I');
        $this->mail($cid, $req);
        $dec = $this->mkEng(self::SES1, '四枡 見送', 'Y.M');
        $this->mail($cid, $dec, 'declined', ['reply_note' => '理由の中身']);
        $ask = $this->mkEng(self::SES1, '四枡 問合', 'Y.T');
        $this->mail($cid, $ask, 'none');
        CaseMail::reply($cid, $ask, 'question', '勤務時間を確認', 'ses');
        $app = $this->mkEng(self::SES1, '四枡 応募', 'Y.O');
        $this->mail($cid, $app);
        $this->app_($cid, $app, 'doc_passed');
        $partner = $this->mkCase(['title' => 'パートナー四マス案件'], self::SES2);
        $pe = $this->mkEng(self::SES1, '四枡 協力', 'Y.K');
        $this->mail($partner, $pe, 'interested', ['ses_id' => $this->a(), 'route' => 'own', 'mode' => 'partner']);
        $moved = $this->mkEng(self::SES1, '四枡 移動', 'Y.D');
        $this->mail($cid, $moved);
        $this->app_($cid, $moved, 'rejected');
        DB::table('engineers')->where('id', $moved)->update(['ses_id' => $this->b()]);

        $h = $this->html();
        $this->assertStringContainsString('<table class="apply-sheet">', $h);
        foreach ([[$cid, $req, false], [$cid, $dec, false], [$cid, $ask, true], [$cid, $app, false], [$partner, $pe, false], [$cid, $moved, false]] as [$c, $e, $history]) {
            $row = $this->egRow($h, $c, $e);
            // 261201 の見本：ID の列の空き（案件の1人目の行にだけ縦に結合）＋ ID・氏名・状態 ＋「必須項目」から右の 1 欄
            $cells = preg_replace('/<td class="blank" rowspan="\d+">.*?<\/td>/s', '', $row);
            // v0.40.0：ID・氏名・応募内容（状態と要点）・［開く］・［応募書類作成］の 5 マス（旧：ID・氏名・状態・右の 1 欄の 4 マス）
            $this->assertSame(7, substr_count($cells, '<td'), $row); // 2026-12-14：ID・氏名・［エンジニア情報］・［募集内容］・［応募内容］・［応募書類作成］・右の空き
            // 赤紫の［応募書類作成］は、応募依頼・応募作成の行だけ（問合せ・見送り・応募・提案を頼まれる側のパートナー行には出ない）
            $this->assertSame(preg_match('#apply-link"[^>]*>(応募依頼|応募作成)<#u', $row) ? 1 : 0, substr_count($row, 'class="btn reg small"'), $row);
            foreach (['badge', '<form', '<input', '<select', '<button', '<details', 'apply-progress', '理由：', 'AP-', '先方の結果', '最後の結果'] as $x) {
                $this->assertStringNotContainsString($x, $row, $x);
            }
            $detail = url(self::URL."/$c/$e");
            if ($history) $this->assertStringContainsString('<a class="apply-link" href="'.$detail.'#history">問合せ履歴</a>', $row);
            else $this->assertStringNotContainsString('問合せ履歴', $row);
            $this->assertStringContainsString('href="'.$detail.'"', $row);
        }
    }

    public function test_a4_a7_links_keep_filter_and_page(): void
    {
        $e = $this->mkEng(self::SES1, '頁 保持', 'P.H');
        $ids = [];
        for ($i = 1; $i <= 11; $i++) {
            $ids[] = $c = $this->mkCase(['title' => "保持案件{$i}番"]);
            $this->mail($c, $e);
        }
        $h = $this->html();
        $this->assertStringContainsString('href="'.url(self::URL."/{$ids[10]}/$e").'"', $h);
        $this->assertStringNotContainsString('board-help', $h);
        $this->assertStringContainsString('<p class="apply-count">全11件（10件ずつ）</p>', $h);

        $q = ['f' => 1, 'state' => ['progress'], 'page' => 2];
        $h = $this->html(query: '?f=1&state[]=progress&page=2');
        $this->assertStringContainsString('href="'.e(url(self::URL."/{$ids[0]}/$e").'?'.http_build_query($q)).'"', $h);
    }

    // ---------- B 詳細画面 ----------

    public function test_b1_who_can_open(): void
    {
        $cid = $this->mkCase();
        $mine = $this->mkEng(self::SES1, '開ける 人', 'H.R');
        $this->mail($cid, $mine);
        $other = $this->mkEng(self::SES2, '他社 人物', 'T.J');
        $this->mail($cid, $other);
        $silent = $this->mkEng(self::SES1, '無言 六郎', 'M.R');
        $this->mail($cid, $silent, 'none');
        $draft = $this->mkCase(['title' => '他社下書き'], self::SES2);
        $this->mail($draft, $mine);
        DB::table('cases')->where('id', $draft)->update(['status' => 'draft']);

        $this->detailPage($cid, $mine);
        $this->detailPage($cid, $mine, self::AS2);
        $this->detailPage($cid, $silent); // v0.46.0 返事待ちの組も開ける
        foreach (["$cid/$other", "$draft/$mine", "999999/$mine", "$cid/999999", "$cid/0", "abc/$mine"] as $path) {
            $this->as(self::SES1)->get(self::URL.'/'.$path)->assertNotFound();
        }
        $this->as(self::SES2)->get(self::URL."/$cid/$mine")->assertNotFound();
        $this->as(self::ADMIN)->get(self::URL."/$cid/$mine")->assertForbidden();
        $this->as($this->egLogin($mine, 'eg290@example.test'))->get(self::URL."/$cid/$mine")->assertForbidden();
        auth()->logout();
        $this->get(self::URL."/$cid/$mine")->assertRedirect();
    }

    public function test_b2_b3_title_back_and_ids(): void
    {
        $cid = $this->mkCase(['title' => '題の案件']);
        $e = $this->mkEng(self::SES1, '題名 太郎', 'D.T');
        $this->mail($cid, $e);
        $h = $this->detailPage($cid, $e, self::SES1, '?f=1&state[]=progress&page=2');
        $this->assertStringContainsString('<p>応募の内容　'.$this->code('cases', $cid).'　題の案件</p>', $h);
        $this->assertStringContainsString('href="'.e(url(self::URL.'?'.http_build_query(['f' => 1, 'state' => ['progress'], 'page' => 2]))).'"', $h);
        foreach ([$this->code('engineers', $e), '題名 太郎', 'href="'.url('/cases/'.$cid).'"', 'href="'.url('/engineers/'.$e).'"', 'Java、SQL', '案件受信日：', '返信期日：', '案件始動日：'] as $x) {
            $this->assertStringContainsString($x, $h);
        }
        foreach (['name="page" value="2"', 'name="f" value="1"', 'name="state[]" value="progress"'] as $x) $this->assertStringContainsString($x, $h);
        $this->assertMatchesRegularExpression('/class="tab on">選考・応募</', $h);
    }

    public function test_b5_guide_for_each_state(): void
    {
        $cid = $this->mkCase();
        $make = function (string $name, string $reply) use ($cid) {
            $e = $this->mkEng(self::SES1, $name, 'A.G');
            return [$e, $this->mail($cid, $e, $reply)];
        };
        [$req] = $make('案内 依頼', 'interested');
        [$ask] = $make('案内 問合', 'question');
        [$dec] = $make('案内 見送', 'declined');
        [$drafting, $m] = $make('案内 作成', 'interested');
        $this->pm($cid, $drafting, $m, 'interested', 'draft');
        [$applied, $m2] = $make('案内 応募', 'interested');
        $this->pm($cid, $applied, $m2);

        foreach ([[$req, '担当者がプロバイダーへの提出を検討します。'], [$ask, '担当者かプロバイダーへ問い合わせます。'], [$dec, '本人か担当者が見送りました。理由は下のとおりです。'],
            [$drafting, '応募（またはプロバイダーへの提案のメール）を作っていて、まだ送っていません。'], [$applied, 'プロバイダーへ出しました。その後の進み具合は下のとおりです。']] as [$e, $text]) {
            $this->assertStringContainsString($text, $this->detail($cid, $e));
        }
    }

    public function test_b10_no_other_company_and_no_money(): void
    {
        DB::table('ses_companies')->where('id', $this->b())->update(['name' => 'ホカシャ秘匿企業']);
        $cid = $this->mkCase(['title' => '詳細秘匿案件', 'price' => 987654]);
        $mine = $this->mkEng(self::SES1, '自社 だけ', 'J.D');
        $other = $this->mkEng(self::SES2, '秘匿 花子', 'QX.ZW');
        $this->mail($cid, $mine, 'interested', ['price_text' => '876543円']);
        $om = $this->mail($cid, $other, 'question', ['price_text' => '765432円', 'reply_note' => '他社の要点ヒミツ']);
        $this->app_($cid, $other, 'won', [], ['proposed_price' => 654321]);
        $this->app_($cid, $mine, 'doc_passed', [], ['proposed_price' => 543210]);
        $this->pm($cid, $other, $om);

        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->detail($cid, $mine, $who);
            foreach (['秘匿 花子', 'QX.ZW', 'ホカシャ秘匿企業', '他社の要点ヒミツ', $this->code('engineers', $other),
                '987654', '987,654', '876543', '765432', '654321', '543210', '543,210', self::PROV_NAME, '架空 提供', self::PROV_TEL] as $x) {
                $this->assertStringNotContainsString($x, $h, $x);
            }
        }
    }

    // ---------- C 戻り先 ----------

    public function test_c1_back_to_detail(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '戻る 詳細', 'M.D');
        $m = $this->mail($cid, $e, 'question');
        $keep = ['back' => 'apply', 'case' => (string) $cid, 'eg' => (string) $e, 'f' => '1', 'state' => ['progress'], 'page' => '2'];
        $to = self::URL."/$cid/$e?f=1&state%5B0%5D=progress&page=2";
        foreach ([self::SES1, self::AS2] as $who) {
            $this->as($who)->post("/case-mails/$m/reply", ['reply' => 'interested'] + $keep)->assertRedirect($to)->assertSessionHas('flash.msg', '返事を記録しました。');
        }
        // 選考の記録を始める：詳細へ戻る。二重に押しても応募は1件
        $this->pm($cid, $e, $m);
        $this->as(self::SES1)->post("/case-mails/$m/submitted", $keep)->assertRedirect($to)
            ->assertSessionHas('flash.msg', '応募したことを記録しました。面談依頼が来たら、［応募を開く］の「面談依頼が来た」に入れてください。');
        $this->as(self::SES1)->post("/case-mails/$m/submitted", $keep)->assertRedirect($to);
        $this->assertSame(1, DB::table('applications')->where('case_id', $cid)->count());
    }

    public function test_c1_handoff_back_to_detail(): void
    {
        $this->markTestSkipped('v0.45.1 ［受注 SES に提案を頼む］（handoff）は無くなった。振られた企業が自社案件と同じに先方へ提案する（PLAN-v0450.md 4-1）');
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES2, '協力 七郎', 'K.N');
        $m = $this->mail($cid, $e, 'interested', ['ses_id' => $this->b(), 'route' => 'own', 'mode' => 'partner']);
        $this->passCheck($m); // v0.39.0 頼む前に精査が要る
        $this->as(self::SES2)->post("/case-mails/$m/handoff", ['back' => 'apply', 'case' => $cid, 'eg' => $e])->assertRedirect(self::URL."/$cid/$e");
        $this->assertNotNull(DB::table('case_mails')->where('id', $m)->value('handoff_at'));
    }

    public function test_c2_back_is_rebuilt_from_allowed_values(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '戻り 検査', 'M.K');
        $m = $this->mail($cid, $e, 'question');
        $post = fn (array $in) => $this->as(self::SES1)->post("/case-mails/$m/reply", ['reply' => 'question'] + $in);
        $other = "/cases/$cid#mails";
        $post(['back' => 'apply', 'case' => 'abc', 'eg' => $e])->assertRedirect($other);
        $post(['back' => 'apply', 'case' => $cid, 'eg' => '0'])->assertRedirect($other);
        $post(['back' => 'https://evil.example', 'case' => $cid, 'eg' => $e])->assertRedirect($other);
        $post(['back' => 'apply', 'case' => $cid, 'eg' => $e, 'page' => '-1', 'f' => '1', 'state' => ['https://evil.example', ['x']]])
            ->assertRedirect(self::URL."/$cid/$e?f=1");
        foreach ([self::SES2, self::ADMIN, $this->egLogin($e, 'eg291@example.test')] as $who) {
            $this->as($who)->post("/case-mails/$m/reply", ['reply' => 'declined', 'back' => 'apply', 'case' => $cid, 'eg' => $e])->assertForbidden();
        }
        $this->assertSame('question', DB::table('case_mails')->where('id', $m)->value('reply'));
    }

    public function test_query_helper(): void
    {
        $this->assertSame([], ApplyBoard::query([]));
        $this->assertSame([], ApplyBoard::query(['page' => '1', 'f' => ['1'], 'state' => 'progress']));
        $this->assertSame(['f' => 1, 'state' => [], 'page' => 3], ApplyBoard::query(['f' => '1', 'page' => '3']));
    }

    // ---------- 受け入れ条件の抜けの補い ----------

    public function test_a3_case_row_title_attrs_and_empty_dates(): void
    {
        $cid = $this->mkCase(['title' => '長い題の案件']);
        DB::table('cases')->where('id', $cid)->update(['deadline' => null, 'start_date' => null]);
        $this->mail($cid, $this->mkEng(self::SES1, '空欄 確認', 'K.K'));
        $this->assertSame(1, preg_match('/<tr class="apply-case" data-case="'.$cid.'">.*?<\/tr>/s', $this->html(), $m));
        foreach (['title="長い題の案件"', 'title="Java、SQL"', '<td colspan="4"'] as $x) $this->assertStringContainsString($x, $m[0]);
        $this->assertSame(2, substr_count($m[0], '<td class="date">ー</td>'), $m[0]);
    }

    public function test_b1_filter_does_not_matter_and_moved_pair_is_404(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '終了 確認', 'S.R');
        $this->mail($cid, $e);
        DB::table('cases')->where('id', $cid)->update(['status' => 'closed']);
        $this->detailPage($cid, $e, self::SES1, '?f=1&state[]=progress&page=99');
        $this->detailPage($cid, $e, self::SES1, '?f=1');
        // 移った人の「返事だけ」の組は、前の企業では開けない
        DB::table('engineers')->where('id', $e)->update(['ses_id' => $this->b()]);
        $this->as(self::SES1)->get(self::URL."/$cid/$e")->assertNotFound();
    }

    public function test_a5_b4_suspended_note_only_on_detail(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '休止 中人', 'K.C');
        $this->mail($cid, $e);
        DB::table('engineers')->where('id', $e)->update(['suspended_at' => now_str()]);
        $this->assertStringNotContainsString('<small', $this->egRow($this->html(), $cid, $e));
        $this->assertStringContainsString('<small class="muted">'.PARK_ST_SUSPENDED.'</small>', $this->detail($cid, $e));
    }

    public function test_b8_drafting_and_applied_messages(): void
    {
        $cid = $this->mkCase();
        $d = $this->mkEng(self::SES1, '下書 有人', 'S.A');
        $m = $this->mail($cid, $d);
        $pm = $this->pm($cid, $d, $m, 'interested', 'draft');
        $ops = $this->ops($cid, $d);
        $this->assertStringContainsString('href="'.url('/provider-mails/'.$pm).'">下書きを開く', $ops);
        $this->assertStringNotContainsString('受注 SES が進めています。', $ops);

        // v0.45.1 案件を振られた企業（B）のエンジニアは、B が自社の案件と同じに扱う：応募作成・応募
        $x = $this->mkEng(self::SES2, '他方 作成', 'T.S');
        $xm = $this->mail($cid, $x, 'interested', ['reply_via' => 'app']);
        $xpm = $this->pm($cid, $x, $xm, 'interested', 'draft'); // 前に受注 SES が作った下書き（B が続きから開く）
        $ops = $this->ops($cid, $x, self::SES2);
        $this->assertStringContainsString('/provider-mails/'.$xpm, $ops);
        $this->assertStringNotContainsString('受注 SES が進めています。', $ops);

        $y = $this->mkEng(self::SES2, '他方 応募', 'T.O');
        $ym = $this->mail($cid, $y, 'interested', ['reply_via' => 'app', 'result' => 'pending']);
        $ops = $this->ops($cid, $y, self::SES2);
        $this->assertStringContainsString("/case-mails/$ym/submitted", $ops); // B が選考の記録を始められる
        $this->assertStringNotContainsString('受注 SES が行います。', $ops);
    }

    public function test_c1_u6_submitted_failure_and_without_back(): void
    {
        $cid = $this->mkCase();
        $e = $this->mkEng(self::SES1, '失敗 確認', 'S.P');
        $m = $this->mail($cid, $e);
        $this->pm($cid, $e, $m);
        DB::table('cases')->where('id', $cid)->update(['status' => 'closed']);
        $this->as(self::SES1)->post("/case-mails/$m/submitted", ['back' => 'apply', 'case' => $cid, 'eg' => $e])
            ->assertRedirect(self::URL."/$cid/$e")->assertSessionHas('flash.type', 'bad')->assertSessionHas('flash.msg', 'この案件は終了しています');
        $this->as(self::SES1)->post("/case-mails/$m/submitted")->assertRedirect("/cases/$cid#mails");
        $this->assertSame(0, DB::table('applications')->where('case_id', $cid)->count());

        DB::table('cases')->where('id', $cid)->update(['status' => 'open']);
        foreach ([self::SES2, self::ADMIN] as $who) {
            $this->as($who)->post("/case-mails/$m/submitted", ['back' => 'apply', 'case' => $cid, 'eg' => $e])->assertForbidden();
            $this->as($who)->post("/case-mails/$m/handoff", ['back' => 'apply', 'case' => $cid, 'eg' => $e])->assertNotFound(); // v0.45.1 頼むルートは無い
        }
        $res = $this->as(self::SES1)->post("/case-mails/$m/submitted");
        $res->assertRedirect('/applications/'.DB::table('applications')->where('case_id', $cid)->value('id'));
    }
}
