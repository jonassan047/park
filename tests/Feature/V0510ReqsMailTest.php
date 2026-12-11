<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApplyAnswers;
use App\Services\CaseMail;
use App\Services\CaseSearch;
use App\Services\ReplyCheck;
use App\Support\CaseConfirm;
use App\Support\CaseReqs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.51.0（段階2）：案内メール・紹介の依頼・検索の条件・応募のフォームと答え・精査・応募内容で、①②③・尚可の区別を保つ
// （マッチングのルール M026。PLAN.md の T11〜T14）。名前・本文はすべて架空。メールは @park.example / @example.test
class V0510ReqsMailTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    // ①（登録に項目が無い）・②・③・③AI・尚可の文、を1つずつ
    private const CONFIRM = "［必須①］ZZ登録なしの技術\n［必須②］ZZ条件二\n［必須③］ZZ条件三\n［必須③AI］ZZ条件AI\n［尚可］ZZ尚可の文";

    protected function setUp(): void
    {
        parent::setUp();
        config(['park.case_ai_wip' => false]);
        $this->setUpWorld();
    }

    // 自社のエンジニアに案内を直接送る。[cid, eid, cm（行）, token]
    private function linked(array $items = [], array $caseOver = []): array
    {
        $cid = $this->mkCase($caseOver);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        CaseMail::send(User::find($this->user(self::SES1)->id), DB::table('cases')->find($cid),
            [$eid => ['subject' => '案内', 'body' => '架空の本文', 'price_text' => '60万円'] + $items], 'same');
        $cm = DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->first();
        $this->egLogin($eid, 'eg510'.$eid.'@example.test');
        return ['cid' => $cid, 'eid' => $eid, 'cm' => $cm, 'tok' => $cm->token];
    }

    private function fullItems(): array
    {
        return ['missing' => ['Spring Boot'], 'confirm' => explode("\n", self::CONFIRM), 'pref' => ['Docker']];
    }

    // T11：本人あての案内の本文。M019 の決まった文は①と尚可だけ。②③は小見出し。返事が必須の一文は1回。印の文字は出ない
    public function test_t11_mail_body_has_headings_and_mandatory_once(): void
    {
        $w = $this->world(['confirm_items' => self::CONFIRM]);
        $this->as(self::SES1)->post("/searches/{$w['sid']}/compose", ['pick' => [$w['a1']]])->assertRedirect();
        $body = $this->bodyOf(self::SES1, $w['sid']);
        $this->assertStringContainsString('ZZ登録なしの技術', $body);
        $this->assertStringContainsString(CaseReqs::MAIL_H2."\n・ZZ条件二", $body);
        $this->assertStringContainsString(CaseReqs::MAIL_H3."\n・ZZ条件三\n・ZZ条件AI", $body);
        $this->assertSame(1, substr_count($body, 'スキル登録項目に該当する項目が無かったため'), '決まった文は①だけ（尚可は任意のアピール。レビュー L2）');
        $this->assertStringContainsString('お持ちの場合はアピールしてください（任意）', $body);
        $this->assertSame(1, substr_count($body, '必ずお答えください'));
        $this->assertStringNotContainsString('［必須', $body);
        $this->assertStringNotContainsString('［尚可', $body);
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $body);
        // ②③は、決まった文（登録の話）の下に入らない
        $this->assertLessThan(mb_strpos($body, CaseReqs::MAIL_H2), mb_strpos($body, 'ZZ登録なしの技術'));
    }

    // 案件の画面から送る案内（CaseMail::render）と、配信の案内も、同じ小見出し
    public function test_t11_case_mail_render_uses_the_same_headings(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $c = DB::table('cases')->find($cid);
        $e = DB::table('engineers')->find($this->mkEng(self::SES1, '自社 太郎', 'A.A'));
        $text = CaseMail::render(CaseMail::defaultBody(), $c, $e, ['reasons' => [], 'missing' => []], true, '送り主');
        $this->assertStringContainsString(CaseReqs::MAIL_H2, $text);
        $this->assertStringContainsString('・ZZ条件二', $text);
        $this->assertStringContainsString(CaseReqs::MAIL_H3, $text);
        $this->assertStringContainsString('・ZZ条件三', $text);
        $this->assertStringNotContainsString('［必須', $text);
    }

    // 検索の条件の欄：①（登録なし）・②・③・尚可の小見出し。印の文字は出さない。〔AI〕は受注企業だけ（紹介の依頼を受けた企業には出さない）
    public function test_p3_conditions_are_split_and_ai_is_hidden_from_partner(): void
    {
        $w = $this->world(['confirm_items' => self::CONFIRM]);
        $h = $this->as(self::SES1)->get("/cases/{$w['cid']}")->assertOk()->getContent();
        foreach ([CaseReqs::COND_R1X, CaseReqs::H2, CaseReqs::H3, CaseReqs::COND_PREF] as $t) $this->assertStringContainsString($t, $h);
        $this->assertStringNotContainsString('［必須', $h);
        $this->assertStringNotContainsString('［尚可', $h);
        $this->assertStringContainsString(CaseReqs::AI_TAG, $h);
        $this->sendReferral($w);
        $hb = $this->as(self::BX)->get("/cases/{$w['cid']}")->assertOk()->getContent();
        $this->assertStringContainsString('ZZ条件三', $hb, '振られた企業にも条件は見える');
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $hb, '振られた企業には〔AI〕を出さない');
        $this->assertStringNotContainsString('［必須', $hb);
    }

    // 気づき18：印の文字が変わっても、「外す」の印が外れない（印を除いた文で覚える・比べる）
    public function test_off_mark_survives_a_change_of_the_mark(): void
    {
        $cid = $this->mkCase(['confirm_items' => "［必須③］ZZ条件三\nZZ印なしの文"]);
        $c = DB::table('cases')->find($cid);
        $cond = CaseSearch::conditions($c, null);
        foreach ($cond['confirm'] as &$it) if (CaseConfirm::plain($it['name']) === 'ZZ条件三') $it['on'] = false;
        unset($it);
        $s = (object) ['conditions' => json_encode($cond, JSON_UNESCAPED_UNICODE)];
        // ③ → ③AI → ②（人が移した）と印が変わっても、外したまま
        foreach (['［必須③AI］ZZ条件三', '［必須②］ZZ条件三'] as $line) {
            DB::table('cases')->where('id', $cid)->update(['confirm_items' => $line."\nZZ印なしの文"]);
            $now = CaseSearch::conditions(DB::table('cases')->find($cid), $s);
            $by = [];
            foreach ($now['confirm'] as $it) $by[CaseConfirm::plain($it['name'])] = $it['on'];
            $this->assertFalse($by['ZZ条件三'], $line);
            $this->assertTrue($by['ZZ印なしの文'], '外していない文はオンのまま');
        }
        $this->assertSame(CaseSearch::key(['kind' => 'text', 'name' => '［必須③］X']), CaseSearch::key(['kind' => 'text', 'name' => '［必須②］X']));
    }

    // T12：「応募したい」のフォーム。必須（①の登録なし・②・③）は回答必須で小見出しに分かれ、尚可は任意。印の文字と〔AI〕は出ない
    public function test_t12_apply_form_is_split_and_all_required(): void
    {
        $l = $this->linked($this->fullItems());
        $h = $this->get("/r/{$l['tok']}/interested")->assertOk()->getContent();
        foreach ([CaseReqs::H1, CaseReqs::H2, CaseReqs::H3] as $t) $this->assertStringContainsString($t, $h);
        $this->assertLessThan(mb_strpos($h, CaseReqs::H2), mb_strpos($h, CaseReqs::H1));
        $this->assertLessThan(mb_strpos($h, CaseReqs::H3), mb_strpos($h, CaseReqs::H2));
        foreach (['req_reason[0]', 'confirm_ans[0]', 'confirm_ans[1]', 'confirm_ans[2]', 'confirm_ans[3]'] as $n) $this->assertStringContainsString('name="'.$n.'"', $h, $n);
        $this->assertStringNotContainsString('name="confirm_ans[4]"', $h, '尚可は回答欄にしない');
        $this->assertStringContainsString('ZZ尚可の文', $h);
        $this->assertStringContainsString('ZZ条件AI', $h);
        $this->assertStringNotContainsString('［必須', $h);
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $h);
        // ②の欄が空なら、送れない
        $ok = ['answer' => 'interested', 'req_name' => ['Spring Boot'], 'req_reason' => ['理由'], 'confirm_ans' => ['答え1', '答え2', '答え3', '答え4'], 'appeal' => '架空のアピール', 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1];
        $bad = $ok;
        $bad['confirm_ans'][1] = '';
        $this->post("/r/{$l['tok']}", $bad)->assertSessionHasErrors('confirm_ans.1');
        $this->assertSame(0, DB::table('apply_answers')->count());
        $bad = $ok;
        $bad['confirm_ans'][2] = '';
        $this->post("/r/{$l['tok']}", $bad)->assertSessionHasErrors('confirm_ans.2');
        $this->assertSame(0, DB::table('apply_answers')->count());
    }

    // T12・T13：答えは印つきのまま残り、見出しは「必須①〜③」。応募内容・精査の材料も①②③に分かれる
    public function test_t12_t13_answers_keep_the_marks_and_screens_split_them(): void
    {
        $l = $this->linked($this->fullItems());
        $ok = ['answer' => 'interested', 'req_name' => ['Spring Boot'], 'req_reason' => ['理由S'], 'confirm_ans' => ['答えA', '答え二', '答え三', '答えAI'], 'appeal' => '架空のアピール', 'start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1];
        $this->post("/r/{$l['tok']}", $ok)->assertOk()->assertSee('ご返事を受け付けました');
        $a = json_decode(DB::table('apply_answers')->value('answers'), true);
        $this->assertSame(['［必須①］ZZ登録なしの技術', '［必須②］ZZ条件二', '［必須③］ZZ条件三', '［必須③AI］ZZ条件AI'], array_column($a['confirm'], 'item'));
        $note = (string) DB::table('case_mails')->find($l['cm']->id)->reply_note;
        $this->assertStringContainsString('必須① Spring Boot：理由S', $note);
        $this->assertStringContainsString('必須① ZZ登録なしの技術：答えA', $note);
        $this->assertStringContainsString('必須② ZZ条件二：答え二', $note);
        $this->assertStringContainsString('必須③ ZZ条件三：答え三', $note);
        $this->assertStringContainsString('必須③ ZZ条件AI：答えAI', $note);
        $this->assertStringNotContainsString('AI］', $note);
        // 並びは ① → ② → ③
        $this->assertLessThan(mb_strpos($note, '必須② ZZ条件二'), mb_strpos($note, '必須① ZZ登録なしの技術'));
        $this->assertLessThan(mb_strpos($note, '必須③ ZZ条件三'), mb_strpos($note, '必須② ZZ条件二'));
        // 応募内容（選考・応募の画面）。①②③の見出しで出る
        $h = $this->as(self::SES1)->get("/ses/applications/{$l['cid']}/{$l['eid']}")->assertOk()->getContent();
        $this->assertStringContainsString('必須② ZZ条件二：答え二', $h);
        $this->assertStringContainsString('必須③ ZZ条件三：答え三', $h);
        $this->assertStringNotContainsString('AI］', $h);
        // 精査の材料（1段目）：①の登録なし・②・③・尚可に分かれる
        $mat = ReplyCheck::material(User::find($this->user(self::SES1)->id), DB::table('case_mails')->find($l['cm']->id));
        $g = $mat['required']['groups'];
        $this->assertSame(['ZZ登録なしの技術'], $g['r1x']);
        $this->assertSame(['ZZ条件二'], $g['r2']);
        $this->assertSame(['ZZ条件三', 'ZZ条件AI'], $g['r3']);
        $this->assertSame(['ZZ尚可の文'], $g['prefText']);
    }

    // 印の無い古い答え（［必須］だけ）は①として読める。①②③の順に並べる
    public function test_old_answers_are_read_and_sorted(): void
    {
        $a = ['required' => [], 'confirm' => [['item' => '［必須③］C文', 'answer' => '三'], ['item' => '［必須］古いA', 'answer' => '一'], ['item' => '［必須②］B文', 'answer' => '二']], 'pref' => [], 'appeal' => ''];
        $parts = ApplyAnswers::parts($a);
        $this->assertSame(['必須① 古いA', '必須② B文', '必須③ C文'], array_column($parts, 'label'));
    }

    // 案内メールが無い（配信など）エンジニアの応募フォームにも、案件の②③が出る（取りこぼし防止）
    public function test_apply_form_without_mail_uses_the_case_lines(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM, 'raw_text' => null]); // 本文が無いので、読み直しの③は入らない
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $mat =ApplyAnswers::material(DB::table('cases')->find($cid), DB::table('engineers')->find($eid), null);
        $this->assertCount(4, $mat['confirm'], '①の登録なし・②・③・③AI');
        $this->assertContains('ZZ尚可の文', $mat['prefList']);
    }

    // T14：紹介の依頼のメール（A → B）にも小見出し。B のエンジニアの答えは、A の SES には出ない
    public function test_t14_referral_mail_and_other_company_answers(): void
    {
        $w = $this->world(['confirm_items' => self::CONFIRM]);
        $stid = $this->sendReferral($w);
        $body = (string) DB::table('case_search_staff')->where('id', $stid)->value('body');
        $this->assertStringContainsString(CaseReqs::MAIL_H2, $body);
        $this->assertStringContainsString('・ZZ条件二', $body);
        $this->assertStringContainsString(CaseReqs::MAIL_H3, $body);
        $this->assertStringContainsString('・ZZ条件三', $body);
        $this->assertStringNotContainsString('［必須', $body);
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $body);
        // B のエンジニアの答え：B の企業には読め、A の企業（振った側）には読めない
        $answers = ['required' => [], 'confirm' => [['item' => '［必須②］ZZ条件二', 'answer' => 'B社の答え']], 'pref' => [], 'appeal' => ''];
        DB::table('apply_answers')->insert(['case_id' => $w['cid'], 'engineer_id' => $w['b1'], 'ses_id' => $this->sesId(self::SES2), 'via' => 'link',
            'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE), 'created_at' => now_str(), 'updated_at' => now_str()]);
        $this->assertNotNull(ApplyAnswers::latest($w['cid'], $w['b1'], $this->sesId(self::SES2)));
        $this->assertNull(ApplyAnswers::latest($w['cid'], $w['b1'], $this->sesId(self::SES1)), '振った企業には、振られた企業のエンジニアの答えを見せない');
    }

    // P15：スキルシートの案件との対応の表に、②③の文が並ぶ（判定は付けない）
    public function test_p15_sheet_lists_text_conditions_without_judging(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $h = $this->as(self::SES1)->get("/engineers/$eid/sheet?case=$cid")->assertOk()->getContent();
        $this->assertStringContainsString('② ZZ条件二', $h);
        $this->assertStringContainsString('③ ZZ条件三', $h);
        $this->assertStringContainsString('判定なし', $h);
        $this->assertStringNotContainsString('［必須', $h);
    }
}
