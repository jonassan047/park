<?php

namespace Tests\Feature;

use App\Services\ApplyAnswers;
use App\Services\CaseMail;
use App\Services\Ids;
use App\Services\ProviderReply;
use App\Services\UpperBoard;
use App\Support\CaseReqs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// v0.52.0（段階3）：上位調整・先方への提案メールの下書きで、①②③・尚可の区別と本人の対応を保つ
// （マッチングのルール M026。PLAN.md の T15・T16）と、グループの見え方（振った企業は、振られた企業の答えを読まない）。名前・本文はすべて架空
class V0520UpperReqsTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;
    use V0170World;

    protected $seed = true;

    private const CONFIRM = "［必須①］ZZ登録なしの技術\n［必須②］ZZ条件二\n［必須③］ZZ条件三\n［必須③AI］ZZ条件AI\n［尚可］ZZ尚可の文";

    protected function setUp(): void
    {
        parent::setUp();
        config(['park.case_ai_wip' => false]);
        $this->setUpWorld();
        // 見本の応募・やり取りは数えない
        foreach (['follow_ups', 'contracts', 'interviews', 'application_events', 'applications', 'case_mails', 'case_mail_replies', 'provider_mails', 'inbound_mails', 'apply_answers'] as $t) DB::table($t)->delete();
    }

    private function app_(int $case, int $eg): int
    {
        $id = (int) DB::table('applications')->insertGetId(['case_id' => $case, 'engineer_id' => $eg, 'ses_id' => (int) DB::table('engineers')->where('id', $eg)->value('ses_id'),
            'status' => 'doc_passed', 'code' => Ids::next('AP'), 'applied_at' => now_str(), 'updated_at' => now_str()]);
        DB::table('application_events')->insert(['application_id' => $id, 'status' => 'doc_passed', 'at' => now_str()]);
        return $id;
    }

    // 応募の答えを1件入れる（見ている企業の ses_id つき）
    private function answer(int $case, int $eg, string $sesEmail, string $suffix = '', string $appeal = '架空のアピール'): void
    {
        $a = ['required' => [], 'confirm' => [
            ['item' => '［必須①］ZZ登録なしの技術', 'answer' => '答えA'.$suffix],
            ['item' => '［必須②］ZZ条件二', 'answer' => '答え二'.$suffix],
            ['item' => '［必須③］ZZ条件三', 'answer' => '答え三'.$suffix],
            ['item' => '［必須③AI］ZZ条件AI', 'answer' => '答えAI'.$suffix],
            ['item' => '［尚可］ZZ尚可の文', 'answer' => '尚可の答え'.$suffix],
        ], 'pref' => [], 'appeal' => $appeal];
        DB::table('apply_answers')->insert(['case_id' => $case, 'engineer_id' => $eg, 'ses_id' => $this->sesId($sesEmail), 'via' => 'link',
            'answers' => json_encode($a, JSON_UNESCAPED_UNICODE), 'created_at' => now_str(), 'updated_at' => now_str()]);
    }

    // T15：上位調整の画面。案件の行に件数、エンジニアの行に①②③の対応と尚可のアピール。〔AI〕・印の文字は出ない
    public function test_t15_upper_board_shows_each_pattern_and_answers(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->app_($cid, $eid);
        $this->answer($cid, $eid, self::SES1);

        $c = UpperBoard::page($this->user(self::SES1), 1)['rows']->firstWhere('id', $cid);
        $this->assertSame(CaseReqs::summary(CaseReqs::groups(DB::table('cases')->find($cid))), $c->req_summary);
        $v = $c->egs->first()->req_view;
        $this->assertSame([['ZZ条件二', '答え二']], $v['r2']);
        $this->assertSame([['ZZ条件三', '答え三'], ['ZZ条件AI', '答えAI']], $v['r3']);
        $this->assertContains(['ZZ登録なしの技術', '答えA'], $v['r1']);
        $this->assertContains(['ZZ尚可の文', '尚可の答え'], $v['pref']);
        $this->assertSame('架空のアピール', $v['appeal']);

        $h = $this->as(self::SES1)->get('/ses/upper')->assertOk()->getContent();
        foreach (['必須への対応', CaseReqs::H1, CaseReqs::H2, CaseReqs::H3, 'ZZ条件二：答え二', 'ZZ条件三：答え三', 'ZZ条件AI：答えAI', 'ZZ尚可の文：尚可の答え', '架空のアピール',
            'スキル登録あり', 'この案件向けの要約', CaseReqs::PROP_HEAD, CaseReqs::PROP_PREF, '案件票'] as $t) $this->assertStringContainsString($t, $h, $t);
        $this->assertStringContainsString($c->req_summary, $h);
        $this->assertStringNotContainsString('［必須', $h);
        $this->assertStringNotContainsString('［尚可', $h);
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $h);
    }

    // 答えがまだ無いときも、②③は「回答はまだありません」で残る（取りこぼさない）
    public function test_without_answers_text_conditions_are_still_listed(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->app_($cid, $eid);
        $h = $this->as(self::SES1)->get('/ses/upper')->assertOk()->getContent();
        $this->assertStringContainsString('ZZ条件二：'.CaseReqs::NO_ANS, $h);
        $this->assertStringContainsString('ZZ条件三：'.CaseReqs::NO_ANS, $h);
        $this->assertStringContainsString('まだ応募の答えはありません', $h);
    }

    // T16：提案メールの下書きに「必須条件への対応」と「アピール（尚可）」。氏名・〔AI〕・印は入らない。「応募したい」以外には入れない
    public function test_t16_proposal_draft_has_reqs_and_hides_names(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->answer($cid, $eid, self::SES1, '', '自社 太郎の強みはテストです');
        $case = DB::table('cases')->find($cid);
        $e = DB::table('engineers')->find($eid);
        $ans = ApplyAnswers::latest($cid, $eid, $this->sesId(self::SES1));

        $t = ProviderReply::compose($case, null, '架空企業', $e, 'interested', '', $ans);
        $b = $t['body'];
        foreach ([CaseReqs::PROP_HEAD, CaseReqs::PROP_H1, CaseReqs::PROP_H2, CaseReqs::PROP_H3, '・ZZ条件二：答え二', '・ZZ条件三：答え三', '・ZZ条件AI：答えAI', CaseReqs::PROP_PREF, '・ZZ尚可の文：尚可の答え', 'の強みはテストです'] as $x) {
            $this->assertStringContainsString($x, $b, $x);
        }
        $this->assertStringNotContainsString('自社 太郎', $b);
        $this->assertStringNotContainsString('［', $b);
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $b);
        // 区分の並び：① → ② → ③ → アピール
        $this->assertLessThan(mb_strpos($b, CaseReqs::PROP_H2), mb_strpos($b, CaseReqs::PROP_H1));
        $this->assertLessThan(mb_strpos($b, CaseReqs::PROP_H3), mb_strpos($b, CaseReqs::PROP_H2));
        $this->assertLessThan(mb_strpos($b, CaseReqs::PROP_PREF), mb_strpos($b, CaseReqs::PROP_H3));
        // 送る前の確かめ（氏名・企業名の残り）に、引っかからない
        $this->assertSame([], ProviderReply::leaks($e, $t['subject']."\n".$b));
        // 質問・見送りの下書きには入れない
        foreach (['question', 'declined'] as $reply) {
            $this->assertStringNotContainsString(CaseReqs::PROP_HEAD, ProviderReply::compose($case, null, '架空企業', $e, $reply, '', $ans)['body']);
        }
        // 答えが無いときも、②③は「回答はまだありません」で残る
        $none = ProviderReply::compose($case, null, '架空企業', $e, 'interested', '', null)['body'];
        $this->assertStringContainsString('・ZZ条件二：'.CaseReqs::NO_ANS, $none);
    }

    // 下書きを自動で作るときも、見ている企業の答えを読む（案内メールの行から作る）
    public function test_draft_from_case_mail_reads_the_answer_of_the_handling_company(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $this->answer($cid, $eid, self::SES1);
        $u = \App\Models\User::find($this->user(self::SES1)->id);
        CaseMail::send($u, DB::table('cases')->find($cid), [$eid => ['subject' => '案内', 'body' => '架空の本文', 'price_text' => '60万円']], 'same');
        $cmId = (int) DB::table('case_mails')->where('case_id', $cid)->where('engineer_id', $eid)->value('id');
        $id = ProviderReply::draftFromCaseMail($cmId, $u, 'interested');
        $this->assertStringContainsString('・ZZ条件二：答え二', (string) DB::table('provider_mails')->find($id)->body);
    }

    // 想定質問：スキル登録に無い①・②・③の文にも質問ができる（取りこぼさない）。印・〔AI〕は付かない
    public function test_qa_has_questions_for_each_pattern(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $qa = \App\Services\Qa::generate($cid, $eid);
        $cats = array_column($qa, 'category');
        foreach (['必須①：ZZ登録なしの技術', '必須②：ZZ条件二', '必須③：ZZ条件三', '必須③：ZZ条件AI'] as $x) $this->assertContains($x, $cats, $x);
        $this->assertStringNotContainsString('［', json_encode($qa, JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, json_encode($qa, JSON_UNESCAPED_UNICODE));
    }

    // 所属の会社名と同じ言葉が案件の文にあっても、項目名は削らない。伏せるのは本人の答えだけ
    public function test_scrub_only_the_answers_not_the_item_names(): void
    {
        DB::table('ses_companies')->where('id', $this->sesId(self::SES1))->update(['name' => '株式会社AI']);
        $cid = $this->mkCase(['confirm_items' => "［必須②］AIエンジニアの経験"]);
        $eid = $this->mkEng(self::SES1, '自社 太郎', 'A.A');
        $a = ['required' => [], 'confirm' => [['item' => '［必須②］AIエンジニアの経験', 'answer' => '株式会社AIで3年']], 'pref' => [], 'appeal' => ''];
        $b = ProviderReply::compose(DB::table('cases')->find($cid), null, '架空企業', DB::table('engineers')->find($eid), 'interested', '', $a)['body'];
        $this->assertStringContainsString('・AIエンジニアの経験：', $b);
        $this->assertStringNotContainsString('株式会社AI', $b, '本人の答えの会社名は伏せる');
        $this->assertStringContainsString('で3年', $b);
    }

    // 案件の文を直した・区分が変わったあとでも、答えを消さない。マッチしなかった①に理由が無いときは別の文
    public function test_answers_that_no_longer_match_are_kept_and_missing_reason_text(): void
    {
        $cid = $this->mkCase(['confirm_items' => "［必須③］ZZ条件二\n［必須②］新しい文"]);
        $c = DB::table('cases')->find($cid);
        $a = ['required' => [['name' => 'Spring Boot', 'reason' => '独学中']], 'confirm' => [
            ['item' => '［必須②］ZZ条件二', 'answer' => '区分が変わった答え'],
            ['item' => '［必須②］古い文', 'answer' => 'むかしの答え'],
            ['item' => '［尚可］古い尚可', 'answer' => '尚可の答え'],
        ], 'pref' => [], 'appeal' => ''];
        $fit = ['req' => [['name' => 'Kubernetes', 'kind' => 'skill', 'hit' => false, 'label' => '']], 'pref' => []];
        $rows = CaseReqs::answerRows($c, $fit, $a);
        $this->assertContains(['ZZ条件二', '区分が変わった答え'], $rows['r3'], '今の区分（③）の下に答えが付く');
        $this->assertContains(['新しい文', ''], $rows['r2']);
        $this->assertContains(['古い文', 'むかしの答え'], $rows['r2'], '今の行に無い答えも、答えの印の区分の下に残る');
        $this->assertContains(['Spring Boot', '独学中'], $rows['r1']);
        $this->assertContains(['古い尚可', '尚可の答え'], $rows['pref']);
        $this->assertContains(['Kubernetes', CaseReqs::NO_REG_REASON], $rows['r1']);
        $text = CaseReqs::proposalText($rows);
        $this->assertStringContainsString('・Kubernetes：'.CaseReqs::NO_REG_REASON, $text);
        $this->assertStringContainsString('・古い文：むかしの答え', $text);
    }

    // redraft の経路：A の担当者が作り直しても、B のエンジニアの答えは読まない。B の担当者なら読める
    public function test_redraft_reads_only_the_handling_companys_answer(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $b1 = $this->mkEng(self::SES2, '他社 花子', 'B.B');
        $this->answer($cid, $b1, self::SES2, 'ZB');
        $mk = fn (string $sesEmail) => (int) DB::table('provider_mails')->insertGetId(['case_id' => $cid, 'ses_id' => $this->sesId($sesEmail), 'engineer_id' => $b1, 'reply' => 'interested',
            'subject' => '件名', 'body' => '本文', 'status' => 'draft', 'created_at' => now_str(), 'updated_at' => now_str()]);
        $idA = $mk(self::SES1);
        $this->assertSame('ok', ProviderReply::redraft(\App\Models\User::find($this->user(self::SES1)->id), $idA)['type']);
        $this->assertStringNotContainsString('答え二ZB', (string) DB::table('provider_mails')->find($idA)->body);
        $idB = $mk(self::SES2);
        $this->assertSame('ok', ProviderReply::redraft(\App\Models\User::find($this->user(self::BX)->id), $idB)['type']);
        $this->assertStringContainsString('答え二ZB', (string) DB::table('provider_mails')->find($idB)->body);
    }

    // グループの見え方：振った企業（A）は、振られた企業（B）のエンジニアの答え・推薦を見ない。B は自社の分を見られる
    public function test_group_a_cannot_see_b_answers_on_the_upper_board(): void
    {
        $cid = $this->mkCase(['confirm_items' => self::CONFIRM]);
        $b1 = $this->mkEng(self::SES2, '他社 花子', 'B.B');
        $this->app_($cid, $b1);
        $this->answer($cid, $b1, self::SES2, 'ZB');

        // 読み出しは ses_id で絞る
        $this->assertSame([], ApplyAnswers::latestByCompany([$cid], [$b1], [$this->sesId(self::SES1)]));
        $this->assertCount(1, ApplyAnswers::latestByCompany([$cid], [$b1], [$this->sesId(self::SES2)]));

        $hA = $this->as(self::SES1)->get('/ses/upper')->assertOk()->getContent();
        $this->assertStringNotContainsString('答え二ZB', $hA);
        $this->assertStringNotContainsString('ZZ条件二', $hA, '振った企業には、振られた企業のエンジニアの行も、その必須への対応も出ない');
        $this->assertStringNotContainsString('他社 花子', $hA);

        $hB = $this->as(self::BX)->get('/ses/upper')->assertOk()->getContent();
        $this->assertStringContainsString('ZZ条件二：答え二ZB', $hB);
        $this->assertStringNotContainsString(CaseReqs::AI_TAG, $hB);
        $this->assertStringNotContainsString('元請け架空ZZ', $hB);
        $this->assertStringNotContainsString('PROVRAW-MARKER-17', $hB, '元の文は出さない');
    }
}
