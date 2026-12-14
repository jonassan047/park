<?php

namespace Tests\Feature;

use App\Services\DocFix;
use App\Services\EngineerDocs;
use App\Services\Notifier as N;
use Illuminate\Http\UploadedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// v0.60.0 応募メールへの書類の添付と、不備のときの修正の依頼（PLAN.md の AC1〜AC17 と境界）。v0.60.1 で「アップロードした書類だけ添付」に追従。人・会社は見本データと、テストの中の架空のものだけ。
// 会社：SES1＝EG1 の担当企業、SES2＝案件を振った企業（A社）、SES3＝無関係の企業。EG2 はほかのエンジニア。
class V0600DocFixTest extends TestCase
{
    use RefreshDatabase;
    use V030Helpers;

    protected $seed = true;

    private const ADMIN = 'admin@park.example';
    private const SES1 = 'ses1@park.example';
    private const SES2 = 'ses2@park.example';
    private const SES3 = 'ses3@park.example';
    private const EG1 = 'eg1@park.example';
    private const EG2 = 'eg2@park.example';
    private const PV_MAIL = 'provider-x@park.example';
    private const PV_NAME = '架空のプロバイダー株式会社';

    private int $eg1;
    private int $caseId;
    private int $pvId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['mail.from.address' => 'park@example.test']);
        DB::table('applications')->update(['status' => 'rejected']);
        $this->eg1 = $this->engId(self::EG1);
        DB::table('engineers')->where('id', $this->eg1)->update(['initials' => 'AB', 'phone' => '090-1234-5678']);
        $this->pvId = (int) DB::table('providers')->insertGetId(['name' => self::PV_NAME, 'sei' => '架空', 'mei' => '次郎', 'email' => self::PV_MAIL, 'created_at' => now_str(), 'updated_at' => now_str()]);
        $this->caseId = (int) DB::table('cases')->insertGetId(['title' => '架空の案件V0600', 'status' => 'open', 'source_ses_id' => $this->sesId(self::SES2), 'provider_id' => $this->pvId,
            'created_at' => now_str(), 'updated_at' => now_str()]);
        DB::table('cases')->where('id', $this->caseId)->update(['code' => \App\Services\Ids::next('C')]);
        DB::table('engineer_histories')->insert(['engineer_id' => $this->eg1, 'kind' => 'work', 'ym' => '2020-04', 'text' => '架空の会社で開発', 'sort' => 1]);
    }

    // ---------- 道具 ----------
    private function user(string $email): object
    {
        return DB::table('users')->where('email', $email)->first();
    }

    private function sesId(string $email): int
    {
        return (int) $this->user($email)->ses_id;
    }

    private function draft(string $reply = 'interested'): int
    {
        return (int) DB::table('provider_mails')->insertGetId(['case_id' => $this->caseId, 'ses_id' => $this->sesId(self::SES1), 'provider_id' => $this->pvId, 'engineer_id' => $this->eg1,
            'reply' => $reply, 'subject' => '【ご提案】架空の案件V0600', 'body' => "ご担当者 様\n\nAB を提案します。\nご検討のほど、よろしくお願いいたします。", 'status' => 'draft',
            'resume_doc' => $reply === 'interested' ? '' : 'none', 'careersheet_doc' => $reply === 'interested' ? '' : 'none',
            'created_by' => $this->user(self::SES1)->id, 'created_at' => now_str(), 'updated_at' => now_str()]);
    }

    // 本人（EG1）が、正式な書類（履歴書・業務経歴書）をアップロードする。戻り：engineer_files.id
    private function upload(string $kind, string $name = 'rireki.pdf', string $mime = 'application/pdf'): int
    {
        $this->as(self::EG1)->post("/engineers/{$this->eg1}/docs/upload", ['kind' => $kind, 'file' => UploadedFile::fake()->create($name, 20, $mime)])->assertRedirect();
        return (int) DB::table('engineer_files')->where('engineer_id', $this->eg1)->max('id');
    }

    // 正式な書類が無ければ上げる（履歴書・業務経歴書の両方）
    private function ensureDocs(): void
    {
        foreach (['resume', 'careersheet'] as $k) if (EngineerDocs::official($this->eg1, $k)->isEmpty()) $this->upload($k, $k.'.pdf');
    }

    // 正式な書類の最新の版を［ダウンロードして確認］する（無ければ先に本人が上げる）
    private function dl(int $pm, string $kind, string $as = self::SES1)
    {
        $this->ensureDocs();
        $fid = (int) EngineerDocs::official($this->eg1, $kind)->first()->id;
        return $this->as($as)->get("/provider-mails/$pm/doc/$kind/$fid");
    }

    // 依頼のあとに上がった形にする。now_str() は PHP の date() なので travel が効かない。上げた行の created_at を、頼んだ日時の5秒後にする
    private function uploadAfter(object $fix, string $kind, string $name = 'new.pdf', string $mime = 'application/pdf'): int
    {
        $fid = $this->upload($kind, $name, $mime);
        DB::table('engineer_files')->where('id', $fid)->update(['created_at' => date('Y-m-d H:i:s', strtotime($fix->requested_at) + 5)]);
        return $fid;
    }

    // 依頼のあと（時刻をずらして）に、依頼した書類を本人が上げ、報告を押す
    private function reportFix(object $fix, string $note = ''): void
    {
        foreach (DocFix::kindsOf($fix) as $k) {
            $this->uploadAfter($fix, $k, $k.'-new.pdf');
        }
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => $note])->assertRedirect();
    }

    private function form(int $pm, string $resume, string $career, array $extra = []): array
    {
        $pmRow = DB::table('provider_mails')->find($pm);
        return $extra + ['docs_form' => '1', 'reply' => $pmRow->reply, 'subject' => $pmRow->subject, 'body' => $pmRow->body, 'resume_doc' => $resume, 'careersheet_doc' => $career];
    }

    private function sendForm(int $pm, array $f, string $as = self::SES1)
    {
        return $this->as($as)->post("/provider-mails/$pm/send", $f);
    }

    // 応募メールを作って、書類をダウンロードし、送る。戻り：応募メールの id
    private function sendApply(string $resume, string $career, string $note = '', array $extra = []): int
    {
        $this->ensureDocs();
        $pm = $this->draft();
        foreach (['resume' => $resume, 'careersheet' => $career] as $k => $mode) if ($mode === 'attach') $this->dl($pm, $k)->assertOk();
        $this->sendForm($pm, $this->form($pm, $resume, $career, ['fix_note' => $note] + $extra));
        return $pm;
    }

    private function fixOf(int $pm): ?object
    {
        return DB::table('doc_fix_requests')->where('provider_mail_id', $pm)->orderByDesc('id')->first();
    }

    private function egNotes(string $like = '%'): int
    {
        return DB::table('app_notifications')->where('user_id', $this->user(self::EG1)->id)->where('title', 'like', $like)->count();
    }

    private function sesNotes(string $email, string $like = '%'): int
    {
        return DB::table('app_notifications')->where('user_id', $this->user($email)->id)->where('title', 'like', $like)->count();
    }

    // 不備ありで送り、本人が報告した状態まで進める。戻り：[元の応募メール, 依頼]
    private function reported(): array
    {
        $pm = $this->sendApply('defect', 'attach', 'ここを直して');
        $fix = $this->fixOf($pm);
        $this->reportFix($fix, '直しました');
        return [$pm, DocFix::find((int) $fix->id)];
    }

    // ---------- AC1・2 ----------
    public function test_ac1_draft_shows_attach_section_and_download_gives_uploaded_file(): void
    {
        $fid = $this->upload('resume');
        $pm = $this->draft();
        $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->assertSee('添付書類')->assertSee('ダウンロードして確認')->assertSee('rireki.pdf');
        $files = DB::table('engineer_files')->count();
        $r = $this->as(self::SES1)->get("/provider-mails/$pm/doc/resume/$fid");
        $r->assertOk();
        $this->assertStringContainsString('attachment', (string) $r->headers->get('content-disposition'));
        $this->assertSame($fid, (int) DB::table('provider_mails')->find($pm)->resume_file_id);
        $this->assertSame($files, DB::table('engineer_files')->count(), '書き出さない');
        $this->assertStringContainsString('provider-mail-doc', DB::table('audit_log')->pluck('action')->implode(','));
    }

    public function test_ac1_no_attach_section_for_question_and_decline_drafts(): void
    {
        foreach (['question', 'decline'] as $reply) {
            $pm = $this->draft($reply);
            $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
            $this->assertStringNotContainsString('ダウンロードして確認', $h, $reply);
            $this->dl($pm, 'resume')->assertNotFound();
        }
    }

    public function test_ac2_attach_without_download_is_stopped(): void
    {
        $pm = $this->draft();
        $this->sendForm($pm, $this->form($pm, 'attach', 'none'))->assertRedirect();
        $this->assertSame('draft', DB::table('provider_mails')->find($pm)->status);
        $this->assertSame(0, DB::table('mail_attachments')->count());
        $this->assertSame(0, DB::table('mail_outbox')->where('to_email', self::PV_MAIL)->count());
    }

    public function test_ac2_choice_missing_or_invalid_is_stopped_on_save(): void
    {
        $pm = $this->draft();
        $this->as(self::SES1)->post("/provider-mails/$pm", $this->form($pm, '', 'none'))->assertRedirect();
        $this->assertSame('', (string) DB::table('provider_mails')->find($pm)->resume_doc);
        $this->as(self::SES1)->post("/provider-mails/$pm", $this->form($pm, 'bogus', 'none'))->assertRedirect();
        $this->assertSame('', (string) DB::table('provider_mails')->find($pm)->resume_doc);
        $this->as(self::SES1)->post("/provider-mails/$pm", $this->form($pm, 'defect', 'none', ['fix_note' => '直して']))->assertRedirect();
        $this->assertSame('defect', DB::table('provider_mails')->find($pm)->resume_doc);
    }

    public function test_ac2_fix_note_over_1000_chars_rejected(): void
    {
        $pm = $this->draft();
        $this->as(self::SES1)->post("/provider-mails/$pm", $this->form($pm, 'defect', 'none', ['fix_note' => str_repeat('あ', 1001)]))->assertRedirect();
        $this->assertNull(DB::table('provider_mails')->find($pm)->fix_note);
        $this->assertNotSame('defect', DB::table('provider_mails')->find($pm)->resume_doc);
    }

    // ---------- AC3 ----------
    public function test_ac3_both_attached_same_bytes_and_names(): void
    {
        $pm = $this->draft();
        $this->dl($pm, 'resume')->assertOk();
        $this->dl($pm, 'careersheet')->assertOk();
        $this->sendForm($pm, $this->form($pm, 'attach', 'attach'))->assertRedirect();
        $row = DB::table('provider_mails')->find($pm);
        $this->assertSame('sent', $row->status);
        $att = DB::table('mail_attachments')->where('outbox_id', $row->outbox_id)->orderBy('id')->get();
        $this->assertCount(2, $att);
        $this->assertEqualsCanonicalizing(['履歴書_AB.pdf', '業務経歴書_AB.pdf'], $att->pluck('filename')->all());
        $disk = Storage::disk('local');
        foreach ($att as $a) {
            $this->assertStringStartsWith("mail-attachments/{$row->outbox_id}/", $a->path);
            $this->assertTrue($disk->exists($a->path));
            $src = DB::table('engineer_files')->find($a->filename === '履歴書_AB.pdf' ? $row->resume_file_id : $row->careersheet_file_id);
            $this->assertSame($disk->get($src->path), $disk->get($a->path));
        }
        $email = new \Symfony\Component\Mime\Email();
        N::attachments($email, DB::table('mail_outbox')->find($row->outbox_id));
        $this->assertCount(2, $email->getAttachments());
    }

    public function test_ac3_empty_initials_uses_default_filename(): void
    {
        DB::table('engineers')->where('id', $this->eg1)->update(['initials' => null]);
        $this->assertSame('履歴書_エンジニア.pdf', EngineerDocs::pvFilename(DB::table('engineers')->find($this->eg1), 'resume', 'pdf'));
    }

    // ---------- AC4 ----------
    public function test_ac4_body_gets_attachment_section(): void
    {
        $pm = $this->sendApply('defect', 'attach', '誤字');
        $body = DB::table('mail_outbox')->find(DB::table('provider_mails')->find($pm)->outbox_id)->body;
        $this->assertStringContainsString('■添付書類', $body);
        $this->assertStringContainsString('履歴書は、内容に不備があるため、修正のうえ改めてお送りいたします。', $body);
        $this->assertStringNotContainsString('別途お送りいたします', $body);
        // 署名の前に入る
        $this->assertLessThan(mb_strpos($body, 'お問い合わせ番号'), mb_strpos($body, '■添付書類'));
    }

    public function test_ac4_none_says_separately_and_old_closing_removed(): void
    {
        $pm = $this->draft();
        DB::table('provider_mails')->where('id', $pm)->update(['body' => "ご担当者 様\n\nAB を提案します。\nスキルシート（業務経歴書）は、別途お送りいたします。"]);
        $this->sendForm($pm, $this->form($pm, 'none', 'none', ['body' => DB::table('provider_mails')->find($pm)->body]))->assertRedirect();
        $body = DB::table('mail_outbox')->find(DB::table('provider_mails')->find($pm)->outbox_id)->body;
        $this->assertStringContainsString('履歴書は、別途お送りいたします。', $body);
        $this->assertSame(0, DB::table('doc_fix_requests')->count());
        $this->assertSame(0, DB::table('mail_attachments')->count());
        $this->assertStringNotContainsString('スキルシート（業務経歴書）は、別途', $body);
    }

    // ---------- AC5・6 ----------
    public function test_ac5_6_defect_creates_request_and_tells_eg(): void
    {
        $pm = $this->sendApply('defect', 'attach', 'ここを直して。架空のプロバイダー株式会社 架空 次郎 provider-x@park.example');
        $fix = $this->fixOf($pm);
        $this->assertNotNull($fix);
        $this->assertSame(1, (int) $fix->resume);
        $this->assertSame(0, (int) $fix->careersheet);
        $this->assertSame('requested', $fix->status);
        $this->assertSame(1, (int) $fix->times);
        $this->assertSame($this->sesId(self::SES1), (int) $fix->ses_id);
        $this->assertSame(1, $this->egNotes('書類の直しのお願い：%'));
        $mail = DB::table('mail_outbox')->where('to_email', self::EG1)->where('subject', 'like', '%書類の直しのお願い%')->first();
        $this->assertNotNull($mail, 'EG あてのメール');
        foreach ([self::PV_NAME, '架空 次郎', self::PV_MAIL] as $w) {
            $this->assertStringNotContainsString($w, $mail->body.$mail->subject);
        }
        $todo = collect(\App\Services\Todo::eg($this->eg1));
        $row = $todo->first(fn ($t) => str_contains($t['text'], '書類の直しのお願い'));
        $this->assertNotNull($row, 'EG の ToDo');
        $this->assertSame("/eg/doc-fixes/{$fix->id}", $row['url']);
    }

    public function test_ac5_none_attach_only_creates_no_request(): void
    {
        $this->sendApply('attach', 'attach');
        $this->assertSame(0, DB::table('doc_fix_requests')->count());
        $this->assertSame(0, $this->egNotes('書類の直しのお願い%'));
    }

    public function test_second_defect_send_adds_to_open_request_not_new(): void
    {
        $pm1 = $this->sendApply('defect', 'attach', '一つ目');
        $pm2 = $this->sendApply('attach', 'defect', '二つ目');
        $this->assertSame(1, DB::table('doc_fix_requests')->count());
        $fix = DB::table('doc_fix_requests')->first();
        $this->assertSame(1, (int) $fix->resume);
        $this->assertSame(1, (int) $fix->careersheet);
        $this->assertStringContainsString('一つ目', $fix->note);
        $this->assertStringContainsString('二つ目', $fix->note);
        $this->assertSame('requested', $fix->status);
        $this->assertNotSame($pm1, $pm2);
    }

    // ---------- AC7 ----------
    public function test_ac7_eg_sees_scrubbed_note_and_reports_once(): void
    {
        $pm = $this->sendApply('defect', 'attach', '直して。'.self::PV_NAME.' '.self::PV_MAIL);
        $fix = $this->fixOf($pm);
        $h = $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->assertOk()->assertSee('書類の直しのお願い')->assertSee('CA-', false)->getContent();
        $this->assertStringNotContainsString(self::PV_NAME, $h);
        $this->assertStringNotContainsString(self::PV_MAIL, $h);
        $this->assertStringContainsString('架空の案件V0600', $h);
        $before = $this->sesNotes(self::SES1, '書類を直しました%');
        $this->reportFix($fix, '直しました');
        $fx = DocFix::find((int) $fix->id);
        $this->assertSame('reported', $fx->status);
        $this->assertSame('直しました', $fx->eg_note);
        $this->assertSame($before + 1, $this->sesNotes(self::SES1, '書類を直しました%'));
        $this->assertNotNull(DB::table('mail_outbox')->where('to_email', self::SES1)->where('subject', 'like', '%書類を直しました%')->first());
        // 二重に押す
        $n = DB::table('app_notifications')->count();
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => 'もう一度'])->assertRedirect();
        $this->assertSame($n, DB::table('app_notifications')->count());
        $this->assertSame('直しました', DocFix::find((int) $fix->id)->eg_note);
    }

    public function test_ac7_eg_note_over_500_rejected(): void
    {
        $fix = $this->fixOf($this->sendApply('defect', 'none'));
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => str_repeat('あ', 501)])->assertRedirect();
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status);
    }

    // ---------- AC8 ----------
    public function test_ac8_ses_sees_reported_state_everywhere(): void
    {
        [$pm, $fix] = $this->reported();
        $this->assertGreaterThanOrEqual(1, $this->sesNotes(self::SES1, '書類を直しました%'));
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('id="doc-fix"', $h);
        $this->assertStringContainsString('修正報告済', $h);
        $this->assertStringContainsString('追加のメールを作る', $h);
        $row = collect(\App\Services\Todo::ses($this->sesId(self::SES1)))->first(fn ($t) => str_contains($t['text'], '書類の直しの報告が届きました'));
        $this->assertNotNull($row, 'SES の ToDo');
        $this->assertSame("/provider-mails/$pm#doc-fix", $row['url']);
        // 応募の記録があれば、応募の内容の画面と一覧に状態が出る
        DB::table('applications')->insert(['case_id' => $this->caseId, 'engineer_id' => $this->eg1, 'ses_id' => $this->sesId(self::SES1), 'status' => 'applied', 'applied_at' => now_str()]);
        $this->assertStringContainsString('書類：修正報告済', $this->as(self::SES1)->get("/ses/applications/{$this->caseId}/{$this->eg1}")->assertOk()->getContent());
        $this->assertStringContainsString('書類：修正報告済', $this->as(self::SES1)->get('/ses/applications')->assertOk()->getContent());
    }

    // ---------- AC9・10 ----------
    private function followupSend(int $pm, object $fix, string $career = 'attach'): int
    {
        $res = $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup");
        $res->assertRedirect();
        $new = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->orderByDesc('id')->value('id');
        $this->dl($new, 'resume')->assertOk();
        $this->sendForm($new, $this->form($new, 'attach', 'none'))->assertRedirect();
        return $new;
    }

    public function test_ac9_followup_draft_is_unique_and_not_linked_to_case_mail(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup")->assertRedirect();
        $d = DB::table('provider_mails')->where('doc_fix_id', $fix->id)->first();
        $this->assertSame('docs', $d->reply);
        $this->assertSame($pm, (int) $d->parent_id);
        $this->assertNull($d->case_mail_id);
        $this->assertSame('draft', $d->status);
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup")->assertRedirect("/provider-mails/{$d->id}");
        $this->assertSame(1, DB::table('provider_mails')->where('doc_fix_id', $fix->id)->count());
        $this->as(self::SES1)->get("/provider-mails/{$d->id}")->assertOk()->assertSee('書類の追加送付');
    }

    public function test_ac9_followup_send_threads_and_updates_state(): void
    {
        [$pm, $fix] = $this->reported();
        $links = DB::table('pv_links')->count();
        $notesBefore = $this->egNotes('書類をプロバイダーへ送りました%');
        $orig = DB::table('provider_mails')->find($pm);
        $new = $this->followupSend($pm, $fix);
        $row = DB::table('provider_mails')->find($new);
        $this->assertSame('sent', $row->status);
        $this->assertSame($orig->reply_token_id, $row->reply_token_id);
        $ob = DB::table('mail_outbox')->find($row->outbox_id);
        $origOb = DB::table('mail_outbox')->find($orig->outbox_id);
        $this->assertSame($origOb->message_id, $ob->in_reply_to);
        $tag = \App\Services\ReplyTokens::providerMark(DB::table('reply_tokens')->find($orig->reply_token_id)->token);
        $this->assertStringContainsString($tag, $ob->subject);
        $this->assertSame($links, DB::table('pv_links')->count(), '返事のリンクは付けない');
        $fx = DocFix::find((int) $fix->id);
        $this->assertSame('sent', $fx->status);
        $this->assertSame($new, (int) $fx->followup_mail_id);
        $this->assertSame($notesBefore + 1, $this->egNotes('書類をプロバイダーへ送りました%'));
        $this->assertNull(DB::table('mail_outbox')->where('to_email', self::EG1)->where('subject', 'like', '%書類をプロバイダーへ送りました%')->first(), 'メールなし');
        $this->assertSame(1, DB::table('mail_attachments')->where('outbox_id', $row->outbox_id)->count());
        $this->assertStringContainsString('■添付書類', $ob->body);
        $this->assertStringNotContainsString('業務経歴書は、別途', $ob->body, '追加送付は添付する書類だけ書く');
    }

    public function test_ac9_followup_requires_at_least_one_attach_and_forbids_defect(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup");
        $new = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $this->sendForm($new, $this->form($new, 'none', 'none'))->assertRedirect();
        $this->assertSame('draft', DB::table('provider_mails')->find($new)->status);
        $this->as(self::SES1)->post("/provider-mails/$new", $this->form($new, 'defect', 'none'))->assertRedirect();
        $this->assertNotSame('defect', DB::table('provider_mails')->find($new)->resume_doc);
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac9_followup_does_not_touch_case_mail_result(): void
    {
        [$pm, $fix] = $this->reported();
        $cm = DB::table('provider_mails')->find($pm)->case_mail_id;
        $this->followupSend($pm, $fix);
        $this->assertSame(1, DB::table('provider_mails')->where('reply', 'interested')->where('case_id', $this->caseId)->count());
        $this->assertNull($cm);
    }

    public function test_ac10_followup_possible_while_still_requested(): void
    {
        $pm = $this->sendApply('defect', 'attach', '直して');
        $fix = $this->fixOf($pm);
        $this->assertSame('requested', $fix->status);
        $new = $this->followupSend($pm, $fix);
        $this->assertSame('sent', DB::table('provider_mails')->find($new)->status);
        $this->assertSame('sent', DocFix::find((int) $fix->id)->status);
    }

    // ---------- AC11 ----------
    public function test_ac11_rerequest_after_report(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/rerequest", ['note' => 'まだ足りない'])->assertRedirect();
        $fx = DocFix::find((int) $fix->id);
        $this->assertSame('requested', $fx->status);
        $this->assertSame(2, (int) $fx->times);
        $this->assertSame('まだ足りない', $fx->note);
        $this->assertSame(1, $this->egNotes('書類の直しのお願い（2回目）%'));
        $this->assertNotNull(DB::table('mail_outbox')->where('to_email', self::EG1)->where('subject', 'like', '%2回目%')->first());
        // もう一度（requested のとき）は何もしない
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/rerequest", ['note' => 'x'])->assertRedirect();
        $this->assertSame(2, (int) DocFix::find((int) $fix->id)->times);
    }

    public function test_ac11_rerequest_rejected_while_requested(): void
    {
        $pm = $this->sendApply('defect', 'none');
        $fix = $this->fixOf($pm);
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/rerequest", ['note' => 'x'])->assertRedirect();
        $this->assertSame(1, (int) DocFix::find((int) $fix->id)->times);
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac11_cancel_from_requested_and_reported_then_followup_stops(): void
    {
        foreach (['requested', 'reported'] as $state) {
            DB::table('doc_fix_requests')->delete();
            DB::table('provider_mails')->delete();
            $pm = $this->sendApply('defect', 'attach', 'x');
            $fix = $this->fixOf($pm);
            if ($state === 'reported') $this->reportFix($fix);
            $mails = DB::table('mail_outbox')->where('to_email', self::EG1)->count();
            $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/cancel")->assertRedirect();
            $this->assertSame('cancelled', DocFix::find((int) $fix->id)->status, $state);
            $this->assertSame(1, $this->egNotes('書類の直しのお願いを取り消しました%'), $state);
            $this->assertSame($mails, DB::table('mail_outbox')->where('to_email', self::EG1)->count(), 'ベルだけ');
            // 取り消し済みに followup / 報告 / 二重取り消し
            $n = DB::table('provider_mails')->count();
            $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup")->assertRedirect();
            $this->assertSame($n, DB::table('provider_mails')->count());
            $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
            $this->assertSame('cancelled', DocFix::find((int) $fix->id)->status);
            DB::table('app_notifications')->delete();
        }
    }

    public function test_cancel_discards_open_followup_draft_and_it_cannot_be_sent(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup");
        $new = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $this->dl($new, 'resume')->assertOk();
        $base = DB::table('mail_attachments')->count();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/cancel")->assertRedirect();
        $this->assertSame('discarded', DB::table('provider_mails')->find($new)->status);
        $this->sendForm($new, $this->form($new, 'attach', 'none'))->assertRedirect();
        $this->assertSame('discarded', DB::table('provider_mails')->find($new)->status);
        $this->assertSame($base, DB::table('mail_attachments')->count());
    }

    public function test_followup_draft_sent_after_cancel_race_is_blocked(): void
    {
        // 下書きを開いたまま、別の人が依頼を取り消した（下書きは破棄されない状態を直接作る）
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup");
        $new = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $this->dl($new, 'resume')->assertOk();
        $base = DB::table('mail_attachments')->count();
        $outs = DB::table('mail_outbox')->count();
        DB::table('doc_fix_requests')->where('id', $fix->id)->update(['status' => 'cancelled']);
        $this->sendForm($new, $this->form($new, 'attach', 'none'))->assertRedirect();
        $this->assertSame('draft', DB::table('provider_mails')->find($new)->status);
        $this->assertSame($base, DB::table('mail_attachments')->count());
        $this->assertSame($outs, DB::table('mail_outbox')->count());
    }

    // ---------- AC12 ----------
    public function test_ac12_admin_reads_only(): void
    {
        [$pm, $fix] = $this->reported();
        $h = $this->as(self::ADMIN)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringNotContainsString('追加のメールを作る', $h);
        $this->assertStringNotContainsString('もう一度直しを頼む', $h);
        foreach (['followup', 'rerequest', 'cancel'] as $a) $this->as(self::ADMIN)->post("/provider-mails/$pm/doc-fix/$a")->assertForbidden();
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
        $d = $this->draft();
        $fid = $this->upload('resume');
        $this->as(self::ADMIN)->get("/provider-mails/$d/doc/resume/$fid")->assertForbidden();
        $this->as(self::ADMIN)->post("/provider-mails/$d/send", $this->form($d, 'none', 'none'))->assertForbidden();
        // 添付の写しは読める
        $pm2 = $this->sendApply('attach', 'attach');
        $o = DB::table('provider_mails')->find($pm2)->outbox_id;
        $aid = DB::table('mail_attachments')->where('outbox_id', $o)->value('id');
        $this->as(self::ADMIN)->get("/provider-mails/$pm2/attachments/$aid")->assertOk();
        // 管理者にお知らせは出ない
        $this->assertSame(0, DB::table('app_notifications')->where('user_id', $this->user(self::ADMIN)->id)->where('title', 'like', '書類%')->count());
    }

    public function test_ac12_source_company_and_other_company_get_404_and_no_notice(): void
    {
        [$pm, $fix] = $this->reported();
        $d = $this->draft();
        $fid = (int) EngineerDocs::official($this->eg1, 'resume')->first()->id;
        foreach ([self::SES2, self::SES3] as $other) {
            $this->as($other)->get("/provider-mails/$pm")->assertNotFound();
            foreach (['followup', 'rerequest', 'cancel'] as $a) $this->as($other)->post("/provider-mails/$pm/doc-fix/$a")->assertNotFound();
            $this->as($other)->get("/provider-mails/$d/doc/resume/$fid")->assertNotFound();
            $o = DB::table('provider_mails')->find($pm)->outbox_id;
            $this->as($other)->get("/provider-mails/$pm/attachments/".(int) DB::table('mail_attachments')->where('outbox_id', $o)->value('id'))->assertNotFound();
            $this->assertSame(0, DB::table('app_notifications')->where('user_id', $this->user($other)->id)->where('title', 'like', '書類%')->count(), $other);
        }
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac12_eg_only_own_request(): void
    {
        $fix = $this->fixOf($this->sendApply('defect', 'none'));
        $this->as(self::EG2)->get("/eg/doc-fixes/{$fix->id}")->assertNotFound();
        $this->as(self::EG2)->post("/eg/doc-fixes/{$fix->id}/report", [])->assertNotFound();
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status);
        $this->as(self::SES1)->get("/eg/doc-fixes/{$fix->id}")->assertForbidden();
        $this->as(self::ADMIN)->get("/eg/doc-fixes/{$fix->id}")->assertForbidden();
        $this->as(self::EG1)->get('/eg/doc-fixes/999999')->assertNotFound();
        // EG は応募メール・添付の画面に入れない
        $pm = (int) $fix->provider_mail_id;
        $this->as(self::EG1)->get("/provider-mails/$pm")->assertForbidden();
        $this->as(self::EG1)->get("/provider-mails/$pm/doc/resume/".(int) EngineerDocs::official($this->eg1, 'resume')->first()->id)->assertForbidden();
        $this->as(self::EG1)->post("/provider-mails/$pm/doc-fix/cancel")->assertForbidden();
        // EG2 にお知らせは出ない
        $this->assertSame(0, DB::table('app_notifications')->where('user_id', $this->user(self::EG2)->id)->where('title', 'like', '書類%')->count());
    }

    public function test_ac12_other_ses_cannot_send_my_draft(): void
    {
        $d = $this->draft();
        $this->as(self::SES3)->post("/provider-mails/$d/send", $this->form($d, 'none', 'none'))->assertNotFound();
        $this->as(self::SES2)->post("/provider-mails/$d/send", $this->form($d, 'none', 'none'))->assertNotFound();
        $this->assertSame('draft', DB::table('provider_mails')->find($d)->status);
    }

    public function test_p8_engineer_moved_to_other_company_old_request_is_frozen(): void
    {
        [$pm, $fix] = $this->reported();
        $ses3 = $this->sesId(self::SES3);
        DB::table('engineers')->where('id', $this->eg1)->update(['ses_id' => $ses3]);
        DB::table('applications')->where('engineer_id', $this->eg1)->update(['ses_id' => $ses3]);
        // 移籍前の企業は担当ではなくなる（404）、移った先の企業も依頼の ses_id と違うので動かせない（404）
        foreach ([self::SES1, self::SES3] as $who) {
            foreach (['followup', 'rerequest', 'cancel'] as $a) $this->as($who)->post("/provider-mails/$pm/doc-fix/$a")->assertNotFound();
        }
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
        $this->assertFalse(DocFix::canEdit((object) ['role' => 'ses', 'ses_id' => $ses3], $fix));
        $this->assertFalse(DocFix::canEdit((object) ['role' => 'ses', 'ses_id' => $this->sesId(self::SES1)], $fix));
    }

    // ---------- AC13 ----------
    public function test_ac13_copy_survives_deleting_original_and_resend_attaches(): void
    {
        $pm = $this->sendApply('attach', 'attach');
        $o = DB::table('provider_mails')->find($pm)->outbox_id;
        foreach (DB::table('engineer_files')->where('engineer_id', $this->eg1)->get() as $f) Storage::disk('local')->delete($f->path);
        DB::table('engineer_files')->where('engineer_id', $this->eg1)->delete();
        $email = new \Symfony\Component\Mime\Email();
        N::attachments($email, DB::table('mail_outbox')->find($o));
        $this->assertCount(2, $email->getAttachments());
        // 管理者の再送（deliver）でも添付が付く
        config(['mail.default' => 'smtp']);
        $fake = new class {
            public array $attached = [];
            public function raw($body, $cb)
            {
                $msg = new class {
                    public array $att = [];
                    public function to(...$a) { return $this; }
                    public function subject(...$a) { return $this; }
                    public function replyTo(...$a) { return $this; }
                    public function from(...$a) { return $this; }
                    public function attach($path, $opt = []) { $this->att[] = [$path, $opt]; return $this; }
                };
                $cb($msg);
                $this->attached = $msg->att;
            }
        };
        \Illuminate\Support\Facades\Mail::swap($fake);
        $this->assertTrue(N::deliver((int) $o));
        $this->assertCount(2, $fake->attached);
        $this->assertSame('sent', DB::table('mail_outbox')->find($o)->status);
        // 写しが消えたら失敗として残る
        DB::table('mail_outbox')->where('id', $o)->update(['status' => 'queued']);
        foreach (DB::table('mail_attachments')->where('outbox_id', $o)->get() as $a) Storage::disk('local')->delete($a->path);
        $this->assertFalse(N::deliver((int) $o));
        $this->assertSame('failed', DB::table('mail_outbox')->find($o)->status);
    }

    public function test_ac13_over_10mb_is_stopped_and_leaves_nothing(): void
    {
        $pm = $this->draft();
        $this->dl($pm, 'resume')->assertOk();
        $this->dl($pm, 'careersheet')->assertOk();
        $row = DB::table('provider_mails')->find($pm);
        foreach (['resume_file_id', 'careersheet_file_id'] as $c) {
            $f = DB::table('engineer_files')->find($row->$c);
            Storage::disk('local')->put($f->path, str_repeat('x', 6 * 1024 * 1024)); // 合計 12MB
        }
        $before = DB::table('mail_outbox')->count();
        // 中身の確かめは読めないので、force で通して大きさだけを見る
        $this->sendForm($pm, $this->form($pm, 'attach', 'attach', ['force' => '1']))->assertRedirect();
        $this->assertSame('draft', DB::table('provider_mails')->find($pm)->status);
        $this->assertSame(0, DB::table('mail_attachments')->count());
        $this->assertSame($before, DB::table('mail_outbox')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('mail-attachments'));
        $this->assertSame(0, DB::table('doc_fix_requests')->count());
    }

    public function test_ac13_just_under_limit_via_attach_helper_and_over_via_helper(): void
    {
        $disk = Storage::disk('local');
        $disk->put('t/a.xlsx', str_repeat('x', 5 * 1024 * 1024));
        $disk->put('t/b.xlsx', str_repeat('x', 5 * 1024 * 1024));
        $id = N::queueMail('x@park.example', 'x', 's', 'b', 'test', null, null, true, false);
        N::attach($id, [['t/a.xlsx', 'a.xlsx'], ['t/b.xlsx', 'b.xlsx']]); // ちょうど 10MB は通る
        $this->assertSame(2, DB::table('mail_attachments')->where('outbox_id', $id)->count());
        $id2 = N::queueMail('x@park.example', 'x', 's', 'b', 'test', null, null, true, false);
        $disk->put('t/c.xlsx', str_repeat('x', 5 * 1024 * 1024 + 1));
        try {
            N::attach($id2, [['t/a.xlsx', 'a.xlsx'], ['t/c.xlsx', 'c.xlsx']]);
            $this->fail('10MB を超えたのに通った');
        } catch (\DomainException $e) {
            // 作りかけの写しのファイルは消える（行は、送るトランザクションごと戻る）
            $this->assertSame([], $disk->allFiles("mail-attachments/$id2"));
        }
        // 元のファイルが無い
        try {
            N::attach($id2, [['t/none.xlsx', 'n.xlsx']]);
            $this->fail('無いファイルが通った');
        } catch (\DomainException $e) {
            $this->assertTrue(true);
        }
    }

    // ---------- AC14（v0.60.1：添付の中身は確かめない） ----------
    public function test_ac14_phone_left_in_attachment_is_not_stopped(): void
    {
        $fid = $this->upload('resume', 'rireki.txt', 'text/plain');
        $pm = $this->draft();
        $path = DB::table('engineer_files')->find($fid)->path;
        Storage::disk('local')->put($path, 'エンジニア 連絡は 090-1234-5678 まで');
        $this->as(self::SES1)->get("/provider-mails/$pm/doc/resume/$fid")->assertOk();
        $this->sendForm($pm, $this->form($pm, 'attach', 'none'))->assertRedirect();
        $this->assertSame('sent', DB::table('provider_mails')->find($pm)->status);
        $this->assertSame(1, DB::table('mail_attachments')->count());
    }

    // ---------- AC15 ----------
    public function test_ac15_audit_log(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/rerequest", ['note' => 'もう一度']);
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/cancel");
        $acts = DB::table('audit_log')->pluck('action')->all();
        foreach (['provider-mail-doc', 'doc-fix-request', 'doc-fix-report', 'doc-fix-rerequest', 'doc-fix-cancel', 'provider-mail-send'] as $a) $this->assertContains($a, $acts, $a);
        $send = DB::table('audit_log')->where('action', 'provider-mail-send')->first();
        $this->assertStringContainsString('添付：業務経歴書_AB.pdf', $send->detail);
        $this->assertStringContainsString('不備：履歴書', $send->detail);
    }

    // ---------- AC16 ----------
    public function test_ac16_ids_and_initials_only(): void
    {
        $pm = $this->sendApply('attach', 'attach');
        $body = DB::table('mail_outbox')->find(DB::table('provider_mails')->find($pm)->outbox_id)->body;
        $e = DB::table('engineers')->find($this->eg1);
        foreach ([$e->name, str_replace(' ', '', $e->name), '090-1234-5678', self::EG1] as $w) $this->assertStringNotContainsString($w, $body, $w);
        $this->assertStringContainsString('AB', $body);
        // SES の ToDo に EG-ID と氏名
        $pm2 = $this->sendApply('defect', 'none', 'x');
        $this->reportFix($this->fixOf($pm2));
        $h = collect(\App\Services\Todo::ses($this->sesId(self::SES1)))->pluck('text')->implode('|');
        $this->assertStringContainsString($e->code.'　'.$e->name, $h);
        $this->assertStringContainsString('書類の直しの報告が届きました', $h);
    }

    public function test_ac16_eg_todo_and_screen_show_case_id(): void
    {
        $fix = $this->fixOf($this->sendApply('defect', 'none', 'x'));
        $case = DB::table('cases')->find($this->caseId);
        $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->assertOk()->assertSee($case->code, false)->assertSee('架空の案件V0600');
        $this->assertTrue(collect(\App\Services\Todo::eg($this->eg1))->contains(fn ($t) => str_contains($t['text'], '書類の直しのお願い')));
    }

    // ---------- AC17 ----------
    public function test_ac17_dashboard_counts_unchanged_by_followup(): void
    {
        [$pm, $fix] = $this->reported();
        $pmCount = DB::table('provider_mails')->where('reply', 'interested')->where('status', 'sent')->count();
        $cnt = fn () => preg_replace('/\s+/', '', strip_tags((string) $this->as(self::SES1)->get('/ses/applications')->getContent()));
        $app = $cnt();
        $this->followupSend($pm, $fix);
        $this->assertSame($pmCount, DB::table('provider_mails')->where('reply', 'interested')->where('status', 'sent')->count());
        $this->assertSame(substr_count($app, '応募済'), substr_count($cnt(), '応募済'));
        $this->assertSame(0, DB::table('app_notifications')->where('title', 'like', '提案:%')->count());
    }

    // ---------- 境界 ----------
    public function test_notice_head_for_new_titles(): void
    {
        foreach (['書類の直しのお願い', '書類を直しました', '書類をプロバイダーへ送りました', '書類の直しのお願いを取り消しました'] as $t) {
            $h = notice_head($t.'：x［CA-000001］');
            $this->assertSame('CA-000001', $h[0], $t);
            $this->assertSame('提案', $h[1], $t);
        }
    }

    public function test_legacy_send_without_docs_form_still_works(): void
    {
        $pm = $this->draft();
        $this->as(self::SES1)->post("/provider-mails/$pm/send", ['reply' => 'interested', 'subject' => '【ご提案】x', 'body' => "ご担当者 様\n\nAB を提案します。"])->assertRedirect();
        $this->assertSame('sent', DB::table('provider_mails')->find($pm)->status);
        $this->assertSame(0, DB::table('mail_attachments')->count());
        $this->assertSame(0, DB::table('doc_fix_requests')->count());
    }

    public function test_no_provider_blocks_followup_too(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup");
        $new = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $this->dl($new, 'resume')->assertOk();
        DB::table('cases')->where('id', $this->caseId)->update(['provider_id' => null]);
        $this->sendForm($new, $this->form($new, 'attach', 'none'))->assertRedirect();
        $this->assertSame('draft', DB::table('provider_mails')->find($new)->status);
    }

    public function test_stopped_eg_gets_no_notice_but_ses_can_still_followup(): void
    {
        $this->ensureDocs();
        DB::table('users')->where('email', self::EG1)->update(['active' => 0]);
        $pm = $this->sendApply('defect', 'attach', 'x');
        $fix = $this->fixOf($pm);
        $this->assertNotNull($fix);
        $this->assertSame(0, $this->egNotes('書類の直しのお願い%'));
        $new = $this->followupSend($pm, $fix);
        $this->assertSame('sent', DB::table('provider_mails')->find($new)->status);
    }

    public function test_followup_on_finished_case_still_sends(): void
    {
        $pm = $this->sendApply('defect', 'attach', 'x');
        DB::table('cases')->where('id', $this->caseId)->update(['status' => 'closed']);
        $fix = $this->fixOf($pm);
        $new = $this->followupSend($pm, $fix);
        $this->assertSame('sent', DB::table('provider_mails')->find($new)->status);
    }

    public function test_double_send_creates_one_mail_only(): void
    {
        $pm = $this->draft();
        $this->dl($pm, 'resume')->assertOk();
        $this->sendForm($pm, $this->form($pm, 'attach', 'none'));
        $this->sendForm($pm, $this->form($pm, 'attach', 'none'));
        $this->assertSame(1, DB::table('mail_outbox')->where('to_email', self::PV_MAIL)->count());
        $this->assertSame(1, DB::table('mail_attachments')->count());
    }

    public function test_sent_screen_shows_attachment_names_and_fix_box(): void
    {
        $pm = $this->sendApply('defect', 'attach', '直して');
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('業務経歴書_AB.pdf', $h);
        $this->assertStringContainsString('id="doc-fix"', $h);
        $this->assertStringContainsString('修正依頼中', $h);
        $this->assertStringContainsString('直して', $h);
    }

    public function test_followup_draft_cannot_use_upper_route(): void
    {
        [$pm, $fix] = $this->reported();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup");
        $new = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $this->as(self::SES1)->post("/provider-mails/$new/upper")->assertNotFound();
    }

    public function test_version_is_0601(): void
    {
        $this->assertSame('v0.60.1', config('park.version'));
    }
}
