<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApplyAnswers;
use App\Services\CaseAi;
use App\Services\AiJobs;
use App\Services\CaseMail;
use App\Services\CaseSearch;
use App\Services\ReplyCheck;
use App\Services\SkillChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.40.0 A 送信済の画面・B 募集メールの並び・C「応募したい」のフォーム・D 選考の行（PLAN.md）と、レビューで直した点。
// 名前・本文・アドレスはすべて架空（@park.example / @example.test）。
// プレーヤー：管理者・SES（A 社＝受注 SES の窓口・一般担当者、B 社＝パートナー、C 社＝関係ない会社）・EG
class V0400Test extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWorld();
        DB::table('cases')->update(['status' => 'closed']); // 見本の案件を数えない
        DB::table('case_offers')->delete(); // 見本の配信は、応募状況一覧に「返事待ち」で出るので消す（v0.46.0）
    }

    private function code(int $cid): string
    {
        return (string) DB::table('cases')->where('id', $cid)->value('code');
    }

    private function egCode(int $eid): string
    {
        return (string) DB::table('engineers')->where('id', $eid)->value('code');
    }

    // $as の人が、自分の検索から、エンジニア $eids（自社）に案内を送る
    private function sendProperTo(int $cid, array $eids, string $as = self::SES1)
    {
        $sid = $this->search($cid, $as);
        $this->as($as)->post("/searches/$sid/compose", ['pick' => $eids])->assertRedirect();
        return $this->as($as)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $this->bodyOf($as, $sid)]);
    }

    // 自社のエンジニアに案内を直接送る（項目つき）。[cid, eid, cm（行）, token, eg（ログインのメール）]
    private function linked(array $items = [], array $caseOver = [], ?int $eid = null): array
    {
        $cid = $this->mkCase($caseOver);
        $eid ??= $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid),
            [$eid => ['subject' => '案内', 'body' => '架空の本文', 'price_text' => '60万円'] + $items], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first();
        $eg = $this->egLogin($eid, 'eg400'.$eid.'@example.test');
        return ['cid' => $cid, 'eid' => $eid, 'cm' => $cm, 'tok' => $cm->token, 'eg' => $eg];
    }

    // 「応募したい」のフォームの項目つきの案内
    private function linkedFull(): array
    {
        return $this->linked(['missing' => ['Spring Boot'], 'confirm' => ['［必須］AIエンジニア'], 'pref' => ['Docker']]);
    }

    private function okForm(array $over = []): array
    {
        return $over + ['answer' => 'interested', 'req_name' => ['Spring Boot'], 'req_reason' => ['経験はあるがチェック漏れ（追加しました）'],
            'confirm_ans' => ['AIの開発経験があります'], 'appeal' => '架空のアピール', 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1, 'message' => ''];
    }

    private function pos(string $h, string $needle): int
    {
        $p = mb_strpos($h, $needle);
        $this->assertNotFalse($p, "「{$needle}」が出ていない");
        return $p;
    }

    // ================= A 送信済の画面 =================

    // 受注 SES が、自社のエンジニア（a1）と他社の担当者（BX）へ送った状態
    private function sentWorld(): array
    {
        $w = $this->world();
        $stid = $this->sendReferral($w);
        $this->sendProperTo($w['cid'], [$w['a1']])->assertRedirect();
        $w['stid'] = $stid;
        $w['cm'] = DB::table('case_mails')->where('case_id', $w['cid'])->where('engineer_id', $w['a1'])->first();
        return $w;
    }

    public function test_a1_a4_sent_screen_has_case_sheet_and_sent_mails_for_both_staff(): void
    {
        $w = $this->sentWorld();
        foreach ([self::SES1, self::AS2] as $who) { // 窓口も一般担当者も同じ
            $h = $this->as($who)->get("/cases/{$w['cid']}")->assertOk()->getContent();
            $this->assertStringContainsString('（送信済み）', $h);
            $a = $this->pos($h, '案件票');
            $b = $this->pos($h, '案件提案先');
            $this->assertLessThan($b, $a);
            $this->assertStringContainsString('プロパー', $h);
            $this->assertStringContainsString('グループ', $h);
            // A3 プロパー：ID・氏名・メールアドレス・送信日・開く
            $this->assertStringContainsString($this->egCode($w['a1']), $h, $who);
            $this->assertStringContainsString('自社 太郎', $h);
            $this->assertStringContainsString("eg{$w['a1']}@example.test", $h);
            $this->assertStringContainsString("/case-mails/{$w['cm']->id}/sent", $h);
            // A4 グループ：SE- の ID・企業名［CH- の ID と担当者名］・メールアドレス・送信日・開く
            $b1Ses = DB::table('ses_companies')->where('id', $this->sesId(self::SES2))->first();
            $this->assertStringContainsString((string) $b1Ses->code, $h);
            $this->assertStringContainsString((string) $b1Ses->name, $h);
            $this->assertStringContainsString((string) $this->user(self::BX)->staff_code, $h);
            $this->assertStringContainsString('架空 担当X', $h);
            $this->assertStringContainsString(self::BX, $h);
            $this->assertStringContainsString("/case-referrals/{$w['stid']}/sent", $h);
            // A2 案件票は全項目をその場に出す（［詳細］の画面は無い。v0.48.1）。［編集］は出ない
            $this->assertStringNotContainsString("/cases/{$w['cid']}/sheet", $h);
            $this->assertStringContainsString('<dt>募集人数</dt>', $h);
            $this->assertStringNotContainsString("/cases/{$w['cid']}/edit", $h);
            // A7 返事・結果の記録は出さない。行の［状況］から開く（v0.48.1）
            $this->assertStringNotContainsString('返事・結果の記録', $h);
            $this->assertStringContainsString("/ses/applications/{$w['cid']}/{$w['a1']}", $h);
        }
    }

    public function test_a2_sent_case_cannot_be_edited_but_status_can_change(): void
    {
        $w = $this->sentWorld();
        $title = DB::table('cases')->where('id', $w['cid'])->value('title');
        $this->as(self::SES1)->get("/cases/{$w['cid']}/edit")->assertRedirect("/cases/{$w['cid']}");
        $this->as(self::AS2)->get("/cases/{$w['cid']}/edit")->assertRedirect("/cases/{$w['cid']}");
        $this->as(self::SES1)->post("/cases/{$w['cid']}", ['title' => '書き換え', 'status' => 'open', 'required_skills' => 'Java'])->assertRedirect("/cases/{$w['cid']}");
        $this->assertSame($title, DB::table('cases')->where('id', $w['cid'])->value('title'));
        // 案件の画面で読める（全項目・元の案件メール）。前の［詳細］の URL は案件の画面へ
        $this->as(self::SES1)->get("/cases/{$w['cid']}/sheet")->assertRedirect("/cases/{$w['cid']}");
        $h = $this->as(self::SES1)->get("/cases/{$w['cid']}")->assertOk()->getContent();
        $this->assertStringContainsString($this->code($w['cid']), $h);
        $this->assertStringContainsString('PROVRAW-MARKER-17', $h);
        // 募集の状態は変えられる
        $this->as(self::SES1)->post("/cases/{$w['cid']}/status", ['status' => 'closed'])->assertRedirect();
        $this->assertSame('closed', DB::table('cases')->where('id', $w['cid'])->value('status'));
        // 送る前の案件は、今までどおり編集できる
        $c2 = $this->mkCase(['title' => '十七テスト案件2']);
        $this->as(self::SES1)->get("/cases/$c2/edit")->assertOk();
    }

    public function test_a5_open_sent_mail_hides_reply_links_and_is_closed_to_others(): void
    {
        $w = $this->sentWorld();
        $m = $w['cm'];
        $this->assertStringContainsString($m->token, (string) $m->body, '送ったメールの本文には返事のリンクがある');
        foreach ([self::SES1, self::AS2, self::ADMIN] as $who) {
            $h = $this->as($who)->get("/case-mails/{$m->id}/sent")->assertOk()->getContent();
            $this->assertStringContainsString('自社 太郎', $h, $who);
            $this->assertStringNotContainsString($m->token, $h, $who);
            $this->assertStringNotContainsString('/r/', $h, $who);
        }
        foreach ([self::SES3, self::BX, self::BY] as $who) $this->as($who)->get("/case-mails/{$m->id}/sent")->assertNotFound();
        // グループ側
        $h = $this->as(self::SES1)->get("/case-referrals/{$w['stid']}/sent")->assertOk()->getContent();
        $this->assertStringContainsString(self::BX, $h);
        $this->as(self::AS2)->get("/case-referrals/{$w['stid']}/sent")->assertOk();
        $this->as(self::ADMIN)->get("/case-referrals/{$w['stid']}/sent")->assertOk();
        foreach ([self::SES3, self::BX] as $who) $this->as($who)->get("/case-referrals/{$w['stid']}/sent")->assertNotFound();
        $this->as(self::SES1)->get('/case-mails/999999/sent')->assertNotFound();
        $this->as(self::SES1)->get('/case-referrals/999999/sent')->assertNotFound();
    }

    public function test_a3_other_company_engineer_row_shows_initials_without_open_and_sentview_is_404(): void
    {
        $w = $this->sentWorld();
        // 管理者が送った他社の人の古い行（route=group）。氏名・ID・アドレスは出さず、［開く］なし
        $row = (array) $w['cm'];
        unset($row['id']);
        $row['engineer_id'] = $w['b1'];
        $row['route'] = 'group';
        $row['token'] = bin2hex(random_bytes(16));
        $row['sent_at'] = now_str();
        $oid = DB::table('case_mails')->insertGetId($row);
        $h = $this->as(self::SES1)->get("/cases/{$w['cid']}")->assertOk()->getContent();
        // v0.45.1 受注 SES には、他社（B）のエンジニアは、イニシャルも出ない（B が自社案件と同じに扱う）
        $this->assertStringNotContainsString('B.B', $h);
        $this->assertStringNotContainsString('他社 花子', $h);
        $this->assertStringNotContainsString($this->egCode($w['b1']), $h);
        $this->assertStringNotContainsString("eg{$w['b1']}@example.test", $h);
        $this->assertStringNotContainsString("/case-mails/$oid/sent", $h);
        // 直接 URL を開いても、受注 SES には 404（氏名・アドレスを出さない）。管理者は読める
        $this->as(self::SES1)->get("/case-mails/$oid/sent")->assertNotFound();
        $this->as(self::AS2)->get("/case-mails/$oid/sent")->assertNotFound();
        $this->as(self::ADMIN)->get("/case-mails/$oid/sent")->assertOk();
    }

    public function test_a_sent_with_only_extra_destination_shows_empty_proper_table(): void
    {
        $cid = $this->mkCase();
        $sid = $this->search($cid);
        $this->as(self::SES1)->post("/searches/$sid/extras", ['names' => '架空 宛先', 'emails' => 'extra400@example.test'])->assertRedirect(); // 形が違えば追加されず、この条件は空振りになる
        $h = $this->as(self::SES1)->get("/cases/$cid")->assertOk()->getContent();
        $this->assertStringNotContainsString('（送信済み）', $h, '何も送っていなければ送信済の画面にならない');
    }

    public function test_a6_partner_side_sent_screen_and_moved_engineer_does_not_500(): void
    {
        $w = $this->world();
        $m = $this->partnerMail($w);
        $this->assertNotNull($m);
        foreach ([self::BX, self::BY] as $who) {
            $h = $this->as($who)->get("/cases/{$w['cid']}")->assertOk()->getContent();
            $this->assertStringContainsString('（送信済み）', $h, $who);
            $this->assertStringContainsString('プロパー', $h);
            $this->assertStringContainsString('他社 花子', $h);
            $this->assertStringContainsString("/case-mails/{$m->id}/sent", $h);
            $this->assertStringContainsString('グループへのメールはありません。', $h);
            $this->assertStringContainsString("eg{$w['b1']}@example.test", $h);
        }
        $this->as(self::BX)->get("/case-mails/{$m->id}/sent")->assertOk()->assertDontSee($m->token, false);
        $this->as(self::ADMIN)->get("/case-mails/{$m->id}/sent")->assertOk();
        $this->as(self::SES1)->get("/case-mails/{$m->id}/sent")->assertNotFound(); // 受注 SES は、パートナーが自社の人へ送った案内を開けない
        $this->as(self::SES3)->get("/case-mails/{$m->id}/sent")->assertNotFound();
        // 追っ掛け：エンジニアが C 社へ移った（B 社から見て他社になった）。画面は 500 にならず、氏名・アドレスは出ず、［開く］も出ない
        DB::table('engineers')->where('id', $w['b1'])->update(['ses_id' => $this->sesId(self::SES3)]);
        $h = $this->as(self::BX)->get("/cases/{$w['cid']}")->assertOk()->getContent();
        $this->assertStringNotContainsString('他社 花子', $h);
        $this->assertStringNotContainsString("eg{$w['b1']}@example.test", $h);
        $this->assertStringNotContainsString("/case-mails/{$m->id}/sent", $h);
        $this->as(self::BX)->get("/case-mails/{$m->id}/sent")->assertNotFound();
    }

    public function test_a_ai_reading_and_apply_stop_on_a_sent_case(): void
    {
        config(['services.park_ai.token' => 'test-token']);
        $cid = $this->mkCase();
        $actor = $this->user(self::SES1);
        $jobId = CaseAi::queue($cid, $actor);
        $this->assertNotNull($jobId, '送る前は AI の読み直しを頼める');
        $raw = (string) DB::table('cases')->where('id', $cid)->value('raw_text');
        DB::table('ai_jobs')->where('id', $jobId)->update(['status' => 'running']);
        // 案内を送る（＝送信済になる）
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->sendProperTo($cid, [$eid])->assertRedirect();
        $this->assertSame('sent', CaseSearch::openPhase(User::find($actor->id), DB::table('cases')->find($cid)));
        $cols = fn () => (array) DB::table('cases')->where('id', $cid)->first(['required_skills', 'preferred_skills', 'confirm_items', 'required_exp', 'preferred_exp']);
        $before = $cols();
        // settle：結果が届いても、送った案件は入れ替えない
        AiJobs::finish($jobId, json_encode(['required' => ['Java'], 'preferred' => ['Docker']], JSON_UNESCAPED_UNICODE), null, 'test');
        $this->assertSame('dropped', DB::table('ai_jobs')->where('id', $jobId)->value('status'));
        $this->assertSame($before, $cols());
        // aiParse：新しい読み直しの仕事を作らない
        $n = DB::table('ai_jobs')->count();
        $this->as(self::SES1)->post("/cases/$cid/ai-parse")->assertRedirect("/cases/$cid");
        $this->assertSame($n, DB::table('ai_jobs')->count());
        // applyCase：done の仕事があっても使えない
        $id2 = DB::table('ai_jobs')->insertGetId(['kind' => 'case_skills', 'ref_type' => 'case', 'ref_id' => $cid, 'status' => 'done',
            'input' => json_encode(['text_hash' => sha1($raw)]), 'output' => json_encode(['required' => ['Java'], 'preferred' => ['Docker']]),
            'created_by' => $actor->id, 'created_at' => now_str()]);
        $this->as(self::SES1)->post("/ai-jobs/$id2/apply-case")->assertRedirect("/cases/$cid");
        $this->assertSame('done', DB::table('ai_jobs')->where('id', $id2)->value('status'));
        $this->assertSame($before, $cols());
    }

    // ================= B 募集メールの並び =================

    private function lineOrder(string $text, array $heads): void
    {
        $last = -1;
        foreach ($heads as $h) {
            $p = mb_strpos($text, $h);
            $this->assertNotFalse($p, "「{$h}」が無い");
            $this->assertGreaterThan($last, $p, "「{$h}」の位置が前後している");
            $last = $p;
        }
    }

    // 必須 Java・SQL、尚可 AWS、エンジニアに確認1つの案件。a1 は Java だけ（5年以上）で、SQL が無い
    private function bCase(): array
    {
        $cid = $this->mkCase(['required_skills' => 'Java、SQL、Spring Boot', 'confirm_items' => '［必須］AIエンジニア']);
        $a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->cleanEg($a1);
        SkillChecks::saveFromNames($a1, [['Java', 'lang', 60], ['SQL', 'db', 12]], 'seed'); // 必須3つのうち2つマッチ（合格）、Spring Boot が無い
        return [$cid, $a1];
    }

    public function test_b1_b2_b3_b6_template_order_and_sent_mail(): void
    {
        [$cid, $a1] = $this->bCase();
        $sid = $this->search($cid);
        $this->as(self::SES1)->post("/searches/$sid/compose", ['pick' => [$a1]])->assertRedirect();
        $tpl = $this->bodyOf(self::SES1, $sid);
        $this->lineOrder($tpl, ['■必須', '{必須の確認}', '■ご確認ください', '■尚可', '※今後のために', '■あなたに合う点']); // B1
        $this->as(self::SES1)->post("/searches/$sid/compose/proper", ['price_text' => '60万円', 'subject' => '件名', 'body' => $tpl])->assertRedirect();
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $a1)->first();
        $this->lineOrder((string) $cm->body, ['■必須', '以下の項目も必須', '■ご確認ください', '■尚可', '※今後のために', '■あなたに合う点']); // B2
        $this->assertStringContainsString('Java（経歴 5 年以上）', (string) $cm->body); // B3
        $this->assertStringNotContainsString('約 ', (string) $cm->body);
        $this->assertStringContainsString("・Spring Boot", (string) $cm->body);
        $this->assertSame('Spring Boot', $cm->missing_items); // B6
        $this->assertSame('AWS', $cm->pref_items);
    }

    public function test_b4_all_matched_no_confirm_no_preferred_have_no_extra_sections(): void
    {
        $cid = $this->mkCase(['preferred_skills' => '', 'confirm_items' => '']);
        $a1 = $this->mkEng(self::SES1, '自社 太郎', 'A.A'); // Java・SQL どちらも持つ
        $this->sendProperTo($cid, [$a1])->assertRedirect();
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $a1)->first();
        $b = (string) $cm->body;
        $this->assertStringNotContainsString('以下の項目も必須', $b);
        $this->assertStringNotContainsString('■ご確認ください', $b);
        $this->assertStringNotContainsString('■尚可', $b);
        $this->assertStringNotContainsString('※今後のために', $b);
        $this->assertDoesNotMatchRegularExpression("/\n\n\n\n/", $b, '空行が3行以上続かない');
        $this->assertSame('', (string) $cm->missing_items);
        $this->assertNotNull($cm->missing_items, '送ったときの記録は、空でも null にしない');
    }

    public function test_b5_extra_destination_body_has_no_fit_confirm_or_note_lines(): void
    {
        [$cid, $a1] = $this->bCase();
        $sid = $this->search($cid);
        $u = User::find($this->user(self::SES1)->id);
        $c = DB::table('cases')->find($cid);
        $s = DB::table('case_searches')->find($sid);
        $r = CaseSearch::extraBody($u, $c, $s, (object) ['name' => '架空 宛先', 'email' => 'x@example.test']);
        $this->assertStringNotContainsString('{合う点}', $r['body']);
        $this->assertStringNotContainsString('あなたに合う点', str_replace('■あなたに合う点：{合う点}', '', $r['body']));
        $this->assertStringNotContainsString('{必須の確認}', $r['body']);
        $this->assertStringNotContainsString('{個別メッセージ}', $r['body']);
        $this->assertStringNotContainsString('※今後のために', $r['body']);
        $this->assertStringContainsString('■尚可', $r['body']);
    }

    public function test_b7_saved_draft_shows_guide_and_reset_returns_the_new_template(): void
    {
        [$cid, $a1] = $this->bCase();
        $sid = $this->search($cid);
        $this->as(self::SES1)->post("/searches/$sid/compose", ['pick' => [$a1]])->assertRedirect();
        $this->assertStringNotContainsString('雛形に戻す', $this->as(self::SES1)->get("/searches/$sid/compose")->getContent(), '下書きが無ければ出ない');
        $old = "{呼び名} さん\n\n■必須：Java\n■尚可：AWS\n\n■ご確認ください\n・AIエンジニア\n\n{必須の確認}\n\n■あなたに合う点：{合う点}\n{個別メッセージ}";
        $this->as(self::SES1)->post("/searches/$sid/compose/draft", ['kind' => 'proper', 'subject' => '下書き件名', 'body' => $old])->assertRedirect();
        $this->assertSame($old, DB::table('case_searches')->where('id', $sid)->value('proper_body'));
        $this->as(self::SES1)->get("/searches/$sid/compose")->assertOk()->assertSee('雛形に戻す')->assertSee('前の並びのままです');
        $this->as(self::SES1)->post("/searches/$sid/compose/draft", ['kind' => 'proper', 'reset' => 1])->assertRedirect();
        $this->assertNull(DB::table('case_searches')->where('id', $sid)->value('proper_body'));
        $this->assertNull(DB::table('case_searches')->where('id', $sid)->value('proper_subject'));
        $this->lineOrder($this->bodyOf(self::SES1, $sid), ['■必須', '{必須の確認}', '■ご確認ください', '■尚可', '■あなたに合う点']);
        // 他社の人は戻せない
        $this->as(self::SES3)->post("/searches/$sid/compose/draft", ['kind' => 'proper', 'reset' => 1])->assertForbidden();
    }

    // ================= C 「応募したい」のフォーム =================

    public function test_c1_link_form_has_the_sections_in_order_with_fields(): void
    {
        $l = $this->linkedFull();
        $h = $this->get("/r/{$l['tok']}/interested")->assertOk()->getContent();
        $this->lineOrder($h, ['案件の要約', 'あなたの登録とマッチしたスキル', '登録で確認できなかったスキルおよび確認事項', '以下は尚可項目です', 'ご不明点はご担当者様へ']);
        $this->assertStringContainsString('案件への応募', $h);
        $this->assertStringContainsString('href="'.url("/r/{$l['tok']}/question").'">ご質問</a>', $h);
        $this->assertStringContainsString('name="req_reason[0]"', $h);
        $this->assertStringContainsString('Spring Boot', $h);
        $this->assertStringContainsString('name="confirm_ans[0]"', $h);
        $this->assertStringContainsString('AIエンジニア', $h);
        $this->assertStringContainsString('Docker', $h);
        $this->assertStringContainsString('name="appeal"', $h);
        foreach (['start_ok', 'price_ok', 'style_ok', 'message'] as $n) $this->assertStringNotContainsString('name="'.$n.'"', $h);
        $this->assertStringContainsString('60万円', $h);
    }

    public function test_c2_missing_any_answer_is_refused_and_input_is_kept(): void
    {
        $l = $this->linkedFull();
        $tok = $l['tok'];
        $cases = [
            'req_reason.0' => $this->okForm(['req_reason' => ['']]),
            'confirm_ans.0' => $this->okForm(['confirm_ans' => ['']]),
            'req_reason.0 長すぎ' => $this->okForm(['req_reason' => [str_repeat('あ', 301)]]),
        ];
        foreach ($cases as $key => $in) {
            $this->post("/r/$tok", $in + ['appeal' => '消えないアピール文'])->assertRedirect("/r/$tok/interested");
            $this->assertSame(0, DB::table('apply_answers')->count(), $key);
            $this->assertSame('none', DB::table('case_mails')->find($l['cm']->id)->reply, $key);
        }
        $this->post("/r/$tok", $this->okForm(['req_reason' => [''], 'appeal' => '消えないアピール文']))->assertSessionHasErrors('req_reason.0');
        $this->get("/r/$tok/interested")->assertOk()->assertSee('消えないアピール文');
        // 配列などの変な値で 500 にならない
        $this->post("/r/$tok", ['answer' => 'interested', 'req_reason' => 'x', 'confirm_ans' => ['a' => ['b']], 'appeal' => ['x'], 'message' => ['y']])->assertRedirect("/r/$tok/interested");
        $this->assertSame(0, DB::table('apply_answers')->count());
    }

    public function test_c3_full_answer_is_recorded_notifies_both_and_counts_once(): void
    {
        $l = $this->linkedFull();
        $sender = (int) $this->user(self::SES1)->id;
        $egUser = (int) $this->user($l['eg'])->id;
        $this->post("/r/{$l['tok']}", $this->okForm())->assertOk()->assertSee('ご返事を受け付けました');
        $this->assertSame(1, DB::table('apply_answers')->count());
        $row = DB::table('apply_answers')->first();
        $this->assertSame(['link', $l['cid'], $l['eid'], $l['cm']->id, $this->sesId(self::SES1)], [$row->via, (int) $row->case_id, (int) $row->engineer_id, (int) $row->case_mail_id, (int) $row->ses_id]);
        $a = json_decode($row->answers, true);
        $this->assertSame([['name' => 'Spring Boot', 'reason' => '経験はあるがチェック漏れ（追加しました）']], $a['required']);
        $this->assertSame('AIの開発経験があります', $a['confirm'][0]['answer']);
        $this->assertSame('架空のアピール', $a['appeal']);
        $this->assertArrayNotHasKey('cond', $a);
        $m = DB::table('case_mails')->find($l['cm']->id);
        $this->assertSame(['interested', 'link'], [$m->reply, $m->reply_via]);
        $this->assertStringContainsString('必須① Spring Boot：経験はあるがチェック漏れ', (string) $m->reply_note);
        $this->assertStringContainsString('必須① AIエンジニア：AIの開発経験があります', (string) $m->reply_note); // v0.51.0 ［必須］は①として読む
        $this->assertStringContainsString('アピール：架空のアピール', (string) $m->reply_note);
        $this->assertSame(1, DB::table('case_mail_replies')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->count());
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $sender)->where('title', 'like', '%さんから返事：%')->count());
        $this->assertSame(1, DB::table('app_notifications')->where('user_id', $egUser)->where('title', 'like', '応募を受け付けました：%')->count());
        // v0.40.1 使用済みのリンク：二度目は受け付けない（答えの行も、返事の履歴も増えない）
        $this->post("/r/{$l['tok']}", $this->okForm())->assertOk()->assertSee('このリンクは使用済みです');
        $this->assertSame(1, DB::table('apply_answers')->count());
        $this->get("/r/{$l['tok']}/interested")->assertOk()->assertSee('このリンクは使用済みです');
        // 問合せで返事を上書きしても、応募希望は一度出しているので、もう一度は出せない
        $this->post("/r/{$l['tok']}", ['answer' => 'question', 'note' => '質問です'])->assertOk()->assertSee('このリンクは使用済みです');
        $this->assertSame(1, DB::table('case_mail_replies')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->count());
    }

    public function test_c2_reason_is_matched_by_item_name_not_position(): void
    {
        $l = $this->linked(['missing' => ['Spring Boot', 'Kubernetes']]);
        // 欄の順番が入れ替わって届いても、名前で合わせる
        $this->post("/r/{$l['tok']}", ['answer' => 'interested', 'req_name' => ['Kubernetes', 'Spring Boot'], 'req_reason' => ['理由K', '理由S'], 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1])->assertOk();
        $a = json_decode(DB::table('apply_answers')->value('answers'), true);
        $this->assertSame([['name' => 'Spring Boot', 'reason' => '理由S'], ['name' => 'Kubernetes', 'reason' => '理由K']], $a['required']);
        // 項目名が今の項目と違う（案件の項目が変わった）ときは、ずれた欄に入れず、足りない分としてエラー
        $l2 = $this->linked(['missing' => ['Spring Boot']]);
        $this->post("/r/{$l2['tok']}", ['answer' => 'interested', 'req_name' => ['別の項目'], 'req_reason' => ['理由X'], 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1])
            ->assertSessionHasErrors('req_reason.0');
        $this->assertSame(1, DB::table('apply_answers')->count());
    }

    public function test_c5_nothing_to_ask_shows_no_fields_and_posts_with_appeal_only(): void
    {
        $l = $this->linked(['missing' => [], 'pref' => []], ['preferred_skills' => '', 'confirm_items' => '']);
        $h = $this->get("/r/{$l['tok']}/interested")->assertOk()->getContent();
        $this->assertStringNotContainsString('登録で確認できなかったスキル', $h);
        $this->assertStringNotContainsString('name="req_reason', $h);
        $this->assertStringNotContainsString('name="confirm_ans', $h);
        $this->assertStringContainsString('name="appeal"', $h);
        $this->post("/r/{$l['tok']}", ['answer' => 'interested', 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1])->assertOk()->assertSee('ご返事を受け付けました');
        $this->assertSame(1, DB::table('apply_answers')->count());
        $this->assertSame('interested', DB::table('case_mails')->find($l['cm']->id)->reply);
    }

    public function test_c6_old_mail_without_saved_items_computes_them_from_the_skills(): void
    {
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->cleanEg($eid);
        SkillChecks::saveFromNames($eid, [['Java', 'lang', 12]], 'seed'); // SQL が無い
        $l = $this->linked([], [], $eid); // missing・pref を渡さない＝null（前の版で送った案内）
        $this->assertNull($l['cm']->missing_items);
        $h = $this->get("/r/{$l['tok']}/interested")->assertOk()->getContent();
        $this->assertStringContainsString('name="req_reason[0]"', $h);
        $this->assertStringContainsString('SQL', $h);
        $this->assertStringContainsString('AWS', $h); // 尚可
        $this->post("/r/{$l['tok']}", ['answer' => 'interested', 'req_name' => ['SQL'], 'req_reason' => ['経験が浅い（半年）'], 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1])->assertOk();
        $this->assertSame(1, DB::table('apply_answers')->count());
    }

    public function test_c7_question_and_declined_work_as_before(): void
    {
        $l = $this->linkedFull();
        $this->post("/r/{$l['tok']}", ['answer' => 'question', 'note' => '勤務地について教えてください'])->assertOk()->assertSee('ご返事を受け付けました');
        $m = DB::table('case_mails')->find($l['cm']->id);
        $this->assertSame('question', $m->reply);
        $this->assertStringContainsString('勤務地', (string) $m->reply_note); // 確認項目があるので、ひとことが要る（今までどおり）
        $this->assertSame(0, DB::table('apply_answers')->count());
        $this->get("/r/{$l['tok']}/question")->assertOk(); // フォームは同じ画面にあり、返事の選択で出し入れ（park.js）
        $l2 = $this->linkedFull();
        $this->post("/r/{$l2['tok']}", ['answer' => 'declined', 'reason' => '金額が合わない', 'note' => 'ひとこと'])->assertOk();
        $this->assertSame('declined', DB::table('case_mails')->find($l2['cm']->id)->reply);
        $this->assertSame(0, DB::table('apply_answers')->count());
    }

    public function test_c_applied_pair_gets_a_sentence_instead_of_the_form_and_suspended_is_refused(): void
    {
        $l = $this->linkedFull();
        DB::table('applications')->insert(['case_id' => $l['cid'], 'engineer_id' => $l['eid'], 'ses_id' => $this->sesId(self::SES1), 'status' => 'applied', 'code' => \App\Services\Ids::next('AP'),
            'applied_at' => now_str(), 'updated_at' => now_str()]);
        $this->get("/r/{$l['tok']}/interested")->assertOk()->assertSee('応募済みです')->assertDontSee('name="req_reason', false);
        $this->post("/r/{$l['tok']}", $this->okForm())->assertOk()->assertSee('応募済みです');
        $this->assertSame(0, DB::table('apply_answers')->count());
        $l2 = $this->linkedFull();
        DB::table('engineers')->where('id', $l2['eid'])->update(['suspended_at' => now_str()]);
        $this->get("/r/{$l2['tok']}/interested")->assertOk()->assertSee('ご返事を受け付けられません');
        $this->post("/r/{$l2['tok']}", $this->okForm())->assertOk()->assertSee('ご返事を受け付けられません');
        $this->assertSame(0, DB::table('apply_answers')->count());
        $this->get('/r/' . str_repeat('0', 32) . '/interested')->assertNotFound();
    }

    public function test_c_second_answer_by_the_same_link_is_refused(): void
    {
        $l = $this->linkedFull();
        $this->post("/r/{$l['tok']}", $this->okForm())->assertOk();
        DB::table('case_mails')->where('id', $l['cm']->id)->update(['check_required_at' => now_str()]);
        // v0.40.1 答えの出し直しはできない（使用済みのリンク）。精査は進んだまま
        $this->post("/r/{$l['tok']}", $this->okForm(['appeal' => '新しいアピール']))->assertOk()->assertSee('このリンクは使用済みです');
        $this->assertNotNull(DB::table('case_mails')->find($l['cm']->id)->check_required_at);
        $this->assertSame(1, DB::table('apply_answers')->count());
        $this->assertStringNotContainsString('新しいアピール', (string) DB::table('case_mails')->find($l['cm']->id)->reply_note);
    }

    public function test_c4_screen_apply_uses_the_same_form_and_saves_application_id(): void
    {
        $l = $this->linkedFull();
        $h = $this->as($l['eg'])->get("/cases/{$l['cid']}")->assertOk()->getContent();
        $this->assertStringContainsString('name="req_reason[0]"', $h);
        $this->assertStringContainsString('name="confirm_ans[0]"', $h);
        // 理由が空：応募されない
        $this->as($l['eg'])->post("/cases/{$l['cid']}/apply", $this->okForm(['req_reason' => ['']]))->assertSessionHasErrors('req_reason.0');
        $this->assertSame(0, DB::table('applications')->where('case_id', $l['cid'])->count());
        $this->assertSame(0, DB::table('apply_answers')->count());
        // 全部入れる
        $this->as($l['eg'])->post("/cases/{$l['cid']}/apply", $this->okForm());
        $app = DB::table('applications')->where('case_id', $l['cid'])->where('engineer_id', $l['eid'])->first();
        $this->assertNotNull($app);
        $row = DB::table('apply_answers')->first();
        $this->assertSame([(int) $app->id, 'app'], [(int) $row->application_id, $row->via]);
        $this->assertSame('interested', DB::table('case_mails')->find($l['cm']->id)->reply);
    }

    // ================= D 選考・応募の画面 =================

    // 自社の3人：a1＝応募したい（答えあり）、a2＝質問、a3＝見送り。案内は1つの案件
    private function dWorld(): array
    {
        $cid = $this->mkCase();
        $ids = [];
        foreach ([['自社 一郎', 'A.A'], ['自社 二郎', 'B.B'], ['自社 三郎', 'C.C']] as [$n, $i]) $ids[] = $this->mkEng(self::SES1, $n, $i);
        [$e1, $e2, $e3] = $ids;
        $u = User::find($this->user(self::SES1)->id);
        $c = DB::table('cases')->find($cid);
        CaseMail::send($u, $c, [$e1 => ['subject' => '案内', 'body' => '本文', 'price_text' => '60万円', 'missing' => ['SQL'], 'pref' => ['AWS']],
            $e2 => ['subject' => '案内', 'body' => '本文', 'price_text' => '60万円'], $e3 => ['subject' => '案内', 'body' => '本文', 'price_text' => '60万円']], 'same');
        $long = str_repeat('長い答え', 40);
        $answers = ['required' => [['name' => 'SQL', 'reason' => '経験が浅い（半年ほど）']], 'confirm' => [], 'pref' => [], 'appeal' => $long, 'message' => '', 'cond' => ['start_ok' => true, 'price_ok' => true, 'style_ok' => true]];
        $cm1 = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $e1)->first();
        $note = ApplyAnswers::save($c, DB::table('engineers')->find($e1), $cm1, $answers, 'link');
        CaseMail::reply($cid, $e1, 'interested', $note, 'link');
        CaseMail::reply($cid, $e2, 'question', '架空の質問ポイント', 'link');
        CaseMail::reply($cid, $e3, 'declined', '架空の見送り理由', 'link');
        return compact('cid', 'e1', 'e2', 'e3', 'long');
    }

    private function appHtml(string $as): string
    {
        return $this->as($as)->get('/ses/applications')->assertOk()->getContent();
    }

    public function test_d1_d4_rows_have_content_open_and_only_the_interested_row_has_the_reg_button(): void
    {
        $w = $this->dWorld();
        foreach ([self::SES1, self::AS2] as $who) {
            $h = $this->appHtml($who);
            $this->assertStringContainsString($w['cid'] ? $this->code($w['cid']) : '', $h);
            foreach (['e1', 'e2', 'e3'] as $k) {
                $this->assertStringContainsString('/engineers/'.$w[$k], $h, "$who $k [開く]"); // D3
                $this->assertStringContainsString($this->egCode($w[$k]), $h);
            }
            // v0.54.0 答えの本文は一覧に出さず、［応募内容］のボタンで応募の画面（詳細）へ
            $this->assertStringContainsString('#apply-answers"', $h, 'D2 応募内容のボタン');
            $this->assertStringNotContainsString('必須① SQL：経験が浅い（半年ほど）', $h);
            // D4 ［応募書類作成］は応募依頼の行だけ（赤紫 btn reg）
            $this->assertSame(1, substr_count($h, '>応募書類作成</a>'), $who);
            $this->assertMatchesRegularExpression('#class="btn reg small"[^>]*>応募書類作成#', $h); // 属性の順は href が後
        }
        $h = $this->appHtml(self::SES1);
        $this->assertMatchesRegularExpression('#href="[^"]*/ses/applications/'.$w['cid'].'/'.$w['e1'].'/check"#', $h); // v0.54.1 EG応募確認の画面へ
        $this->assertStringNotContainsString('btn reg', preg_replace('#<a class="btn reg small"[^>]*>応募書類作成</a>#', '', $h), '赤紫のボタンは1種類だけ');
        // 答えの全文は詳細
        $this->assertStringNotContainsString($w['long'], preg_replace('#title="[^"]*"#', '', $h));
        $d = $this->as(self::SES1)->get("/ses/applications/{$w['cid']}/{$w['e1']}")->assertOk()->getContent();
        $this->assertStringContainsString('応募内容', $d);
        $this->assertStringContainsString($w['long'], $d);
        $this->assertStringContainsString('経験が浅い（半年ほど）', $d);
    }

    public function test_v0541_eg_check_page_needs_both_checks_before_the_proposal_mail(): void
    {
        $w = $this->dWorld();
        $url = "/ses/applications/{$w['cid']}/{$w['e1']}/check";
        $h = $this->as(self::SES1)->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('必須チェック', $h);
        $this->assertStringContainsString('尚可など', $h);
        $this->assertStringContainsString('提案メールを作る', $h);
        $this->assertStringNotContainsString('問合せチェック', $h);
        $cm = DB::table('case_mails')->where('case_id', $w['cid'])->where('engineer_id', $w['e1'])->first();
        // 片方だけでは作れない
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft", ['precheck' => 1, 'check_required' => 1])->assertRedirect();
        $this->assertSame(0, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        // 両方に印が付けば、3段が済んで下書きができる
        $this->as(self::SES1)->post("/case-mails/{$cm->id}/provider-draft", ['precheck' => 1, 'check_required' => 1, 'check_other' => 1])->assertRedirect();
        $this->assertSame(1, DB::table('provider_mails')->where('case_mail_id', $cm->id)->count());
        $cm = DB::table('case_mails')->find($cm->id);
        $this->assertNotNull($cm->check_required_at);
        $this->assertNotNull($cm->check_question_at);
        $this->assertNotNull($cm->check_other_at);
    }

    public function test_d_answers_only_when_the_current_reply_is_interested(): void
    {
        $w = $this->dWorld();
        $det = "/ses/applications/{$w['cid']}/{$w['e1']}";
        $this->assertStringContainsString('経験が浅い（半年ほど）', $this->as(self::SES1)->get($det)->getContent());
        // 答えたあとに「質問あり」に変えた：応募内容は出さない
        CaseMail::reply($w['cid'], $w['e1'], 'question', '架空の追加質問', 'link');
        $h = $this->appHtml(self::SES1);
        $this->assertStringNotContainsString($det.'#apply-answers', $h);
        $this->assertStringNotContainsString('>応募書類作成</a>', $h);
    }

    public function test_d_answers_of_another_company_are_not_shown_and_moved_engineer_has_no_open(): void
    {
        $w = $this->dWorld();
        // 答えの中身を、返事の要点（reply_note）とは別の言葉にして、答えの行だけが出るかを見る
        $a = json_decode(DB::table('apply_answers')->value('answers'), true);
        $a['required'][0]['reason'] = 'UNIQUE別の理由';
        DB::table('apply_answers')->update(['answers' => json_encode($a, JSON_UNESCAPED_UNICODE), 'ses_id' => $this->sesId(self::SES3)]); // ほかの企業での答え
        $this->assertStringNotContainsString('UNIQUE別の理由', $this->appHtml(self::SES1));
        $this->as(self::SES1)->get("/ses/applications/{$w['cid']}/{$w['e1']}")->assertOk()->assertDontSee('UNIQUE別の理由');
        DB::table('apply_answers')->update(['ses_id' => $this->sesId(self::SES1)]);
        $this->as(self::SES1)->get("/ses/applications/{$w['cid']}/{$w['e1']}")->assertOk()->assertSee('UNIQUE別の理由');
        // e1 が B 社へ移った：一覧は 500 にならず、［開く］（プロフィールのリンク）が出ない
        DB::table('engineers')->where('id', $w['e1'])->update(['ses_id' => $this->sesId(self::SES2)]);
        $h = $this->appHtml(self::SES1);
        $this->assertStringNotContainsString('/engineers/'.$w['e1'].'"', $h);
        $this->assertStringContainsString('/engineers/'.$w['e2'], $h);
        $this->appHtml(self::SES2); // 移った先も 500 にならない
    }

    public function test_d6_admin_list_is_unchanged_and_admin_detail_reads_the_answers(): void
    {
        $w = $this->dWorld();
        $h = $this->as(self::ADMIN)->get('/admin/applications')->assertOk()->getContent();
        $this->assertStringNotContainsString('応募書類作成', $h);
        $d = $this->as(self::ADMIN)->get("/admin/applications/{$w['cid']}/{$w['e1']}")->assertOk()->getContent();
        $this->assertStringContainsString('応募内容', $d);
        $this->assertStringContainsString('経験が浅い（半年ほど）', $d);
        $this->assertStringNotContainsString('応募書類作成', $d);
    }

    public function test_d_zero_rows_and_other_company_cannot_open_detail(): void
    {
        $this->assertStringContainsString('まだありません', $this->appHtml(self::BY)); // 返事も応募も無い企業
        $w = $this->dWorld();
        $this->as(self::SES3)->get("/ses/applications/{$w['cid']}/{$w['e1']}")->assertStatus(404);
    }
}
