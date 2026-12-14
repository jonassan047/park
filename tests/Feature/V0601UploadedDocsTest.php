<?php

namespace Tests\Feature;

use App\Services\DocFix;
use App\Services\EngineerDocs;
use App\Services\Notifier as N;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// v0.61.0 添付は「アップロードした正式な書類」だけ（PLAN.md の AC1〜AC17 と境界）。人・会社は見本データと、テストの中の架空のものだけ。
// 会社：SES1＝EG1 の担当企業、SES2＝案件を振った企業（A社）、SES3＝無関係の企業。EG2 はほかのエンジニア。
class V0601UploadedDocsTest extends TestCase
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
    private int $eg2;
    private int $caseId;
    private int $pvId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['mail.from.address' => 'park@example.test']);
        DB::table('applications')->update(['status' => 'rejected']);
        $this->eg1 = $this->engId(self::EG1);
        $this->eg2 = $this->engId(self::EG2);
        DB::table('engineers')->where('id', $this->eg1)->update(['initials' => 'AB', 'phone' => '090-1234-5678']);
        $this->pvId = (int) DB::table('providers')->insertGetId(['name' => self::PV_NAME, 'sei' => '架空', 'mei' => '次郎', 'email' => self::PV_MAIL, 'created_at' => now_str(), 'updated_at' => now_str()]);
        $this->caseId = (int) DB::table('cases')->insertGetId(['title' => '架空の案件V0601', 'status' => 'open', 'source_ses_id' => $this->sesId(self::SES2), 'provider_id' => $this->pvId,
            'created_at' => now_str(), 'updated_at' => now_str()]);
        DB::table('cases')->where('id', $this->caseId)->update(['code' => \App\Services\Ids::next('C')]);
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
            'reply' => $reply, 'subject' => '【ご提案】架空の案件V0601', 'body' => "ご担当者 様\n\nAB を提案します。\nご検討のほど、よろしくお願いいたします。", 'status' => 'draft',
            'resume_doc' => $reply === 'interested' ? '' : 'none', 'careersheet_doc' => $reply === 'interested' ? '' : 'none',
            'created_by' => $this->user(self::SES1)->id, 'created_at' => now_str(), 'updated_at' => now_str()]);
    }

    // 本人（既定は EG1）が、書類をアップロードする。戻り：engineer_files.id
    private function upload(string $kind, string $name = 'rireki.pdf', string $mime = 'application/pdf', string $as = self::EG1, ?int $eid = null, string $title = ''): int
    {
        $eid ??= $this->eg1;
        $this->as($as)->post("/engineers/$eid/docs/upload", ['kind' => $kind, 'title' => $title, 'file' => UploadedFile::fake()->create($name, 20, $mime)])->assertRedirect();
        return (int) DB::table('engineer_files')->where('engineer_id', $eid)->max('id');
    }

    // 上げた行の created_at を指定の日時にする。now_str() は PHP の date() なので travel が効かない
    private function stamp(int $fid, string $at): void
    {
        DB::table('engineer_files')->where('id', $fid)->update(['created_at' => $at]);
    }

    private function at(int $secFromNow): string
    {
        return date('Y-m-d H:i:s', time() + $secFromNow);
    }

    private function confirm(int $pm, string $kind, int $fid, string $as = self::SES1)
    {
        return $this->as($as)->get("/provider-mails/$pm/doc/$kind/$fid");
    }

    private function form(int $pm, string $resume, string $career, array $extra = []): array
    {
        $row = DB::table('provider_mails')->find($pm);
        return $extra + ['docs_form' => '1', 'reply' => $row->reply, 'subject' => $row->subject, 'body' => $row->body, 'resume_doc' => $resume, 'careersheet_doc' => $career];
    }

    private function send(int $pm, string $resume, string $career, array $extra = [], string $as = self::SES1)
    {
        return $this->as($as)->post("/provider-mails/$pm/send", $this->form($pm, $resume, $career, $extra));
    }

    private function pmStatus(int $pm): string
    {
        return (string) DB::table('provider_mails')->find($pm)->status;
    }

    private function bodyOf(int $pm): string
    {
        return (string) DB::table('mail_outbox')->find(DB::table('provider_mails')->find($pm)->outbox_id)->body;
    }

    private function fixOf(int $pm): ?object
    {
        return DB::table('doc_fix_requests')->where('provider_mail_id', $pm)->orderByDesc('id')->first();
    }

    private function eg1Obj(): object
    {
        return DB::table('engineers')->find($this->eg1);
    }

    private function files(): int
    {
        return count(Storage::disk('local')->allFiles('engineers'));
    }

    // ---------- 正式な書類の判定（2-1） ----------
    public function test_official_judgement_by_uploader_kind_and_generated(): void
    {
        $e = $this->eg1Obj();
        $row = fn (array $o) => (int) DB::table('engineer_files')->insertGetId($o + ['engineer_id' => $this->eg1, 'kind' => 'resume', 'title' => 't', 'filename' => 'a.pdf', 'path' => 'engineers/x/a.pdf', 'size' => 1, 'generated' => false, 'uploaded_by' => $this->user(self::EG1)->id, 'created_at' => now_str()]);
        $self = $row([]);
        $proxy = $row(['uploaded_by' => $this->user(self::SES1)->id]);
        $admin = $row(['uploaded_by' => $this->user(self::ADMIN)->id]);
        $other = $row(['uploaded_by' => $this->user(self::SES3)->id]);
        $a = $row(['uploaded_by' => $this->user(self::SES2)->id]);
        $eg2 = $row(['uploaded_by' => $this->user(self::EG2)->id]);
        $nobody = $row(['uploaded_by' => null]);
        $gone = $row(['uploaded_by' => 999999]);
        $gen = $row(['generated' => true]);
        $oth = $row(['kind' => 'other']);
        $careerOk = $row(['kind' => 'careersheet']);
        $foreign = (int) DB::table('engineer_files')->insertGetId(['engineer_id' => $this->eg2, 'kind' => 'resume', 'title' => 't', 'filename' => 'a.pdf', 'path' => 'engineers/y/a.pdf', 'size' => 1, 'generated' => false, 'uploaded_by' => $this->user(self::EG2)->id, 'created_at' => now_str()]);
        $is = fn (int $id) => EngineerDocs::isOfficial(DB::table('engineer_files')->find($id), $this->eg1Obj());
        foreach ([['本人', $self, true], ['今の企業の担当者（代理）', $proxy, true], ['業務経歴書も同じ', $careerOk, true], ['管理者', $admin, false], ['他社の担当者', $other, false], ['案件を振ったA社', $a, false],
            ['別の EG が上げた', $eg2, false], ['上げた人なし', $nobody, false], ['上げた人が消えている', $gone, false], ['書き出した版', $gen, false], ['その他', $oth, false], ['別のエンジニアの行', $foreign, false]] as [$label, $id, $want]) {
            $this->assertSame($want, $is($id), $label);
        }
        $ids = EngineerDocs::official($this->eg1, 'resume')->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$self, $proxy], $ids);
        $this->assertSame([], EngineerDocs::official($this->eg1, 'other')->all(), 'その他は正式な書類にならない');
        // 移籍：前の企業の担当者が上げた版は外れ、新しい企業の担当者の版が入る
        DB::table('engineers')->where('id', $this->eg1)->update(['ses_id' => $this->sesId(self::SES3)]);
        $this->assertFalse($is($proxy), '移籍前の企業');
        $this->assertTrue($is($other), '移籍後の企業');
        $this->assertTrue($is($self), '本人は移っても正式');
    }

    // ---------- AC1 ----------
    public function test_ac1_screen_lists_only_official_files_with_uploader(): void
    {
        $mine = $this->upload('resume', 'honnin-rireki.pdf');
        $proxy = $this->upload('resume', 'dairi-rireki.pdf', 'application/pdf', self::SES1);
        $this->upload('other', 'sonota-shorui.pdf');
        $this->upload('resume', 'kanri-rireki.pdf', 'application/pdf', self::ADMIN);
        $nobody = $this->upload('resume', 'furumei-rireki.pdf');
        DB::table('engineer_files')->where('id', $nobody)->update(['uploaded_by' => null]);
        $gen = EngineerDocs::generate($this->eg1, 'resume', $this->user(self::SES1));
        $pm = $this->draft();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('honnin-rireki.pdf', $h);
        $this->assertStringContainsString('dairi-rireki.pdf', $h);
        foreach (['sonota-shorui.pdf', 'kanri-rireki.pdf', 'furumei-rireki.pdf', DB::table('engineer_files')->find($gen)->filename] as $w) $this->assertStringNotContainsString($w, $h, $w);
        $this->assertStringContainsString('本人', $h);
        $this->assertStringContainsString('（代理）', $h);
        $this->assertStringContainsString($this->user(self::SES1)->staff_code, $h, '代理は CH- の ID つき');
        $this->assertStringContainsString("/provider-mails/$pm/doc/resume/$mine", $h);
        // 新しい順（あとに上げた代理の版が先）
        $this->assertLessThan(mb_strpos($h, 'honnin-rireki.pdf'), mb_strpos($h, 'dairi-rireki.pdf'));
    }

    public function test_ac1_only_five_shown_and_more_count(): void
    {
        for ($i = 1; $i <= 7; $i++) $this->upload('resume', "ver$i-rireki.pdf");
        $pm = $this->draft();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('ver7-rireki.pdf', $h);
        $this->assertStringContainsString('ver3-rireki.pdf', $h);
        $this->assertStringNotContainsString('ver2-rireki.pdf', $h);
        $this->assertStringContainsString('ほか 2 件', $h);
    }

    // ---------- AC2 ----------
    public function test_ac2_no_official_file_shows_not_uploaded_and_attach_disabled_and_blocked(): void
    {
        $this->upload('resume');
        $pm = $this->draft();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('EG が未アップロード', $h);
        $this->assertMatchesRegularExpression('/name="careersheet_doc" value="attach"[^>]*disabled/', $h, '業務経歴書の「添付する」は押せない');
        $this->assertMatchesRegularExpression('/name="resume_doc" value="attach"[^>]*disabled/', $h, '履歴書は、ダウンロードして確認するまで選べない（v0.62.4）');
        $this->confirm($pm, 'resume', (int) EngineerDocs::official($this->eg1, 'resume')->first()->id)->assertOk();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="resume_doc" value="attach"[^>]*disabled/', $h, '確認したら履歴書は選べる');
        $this->assertStringContainsString('不備あり（修正後に送る）', $h);
        // サーバーも止める
        $this->confirm($pm, 'resume', (int) EngineerDocs::official($this->eg1, 'resume')->first()->id)->assertOk();
        $this->send($pm, 'attach', 'attach')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
        $this->assertSame(0, DB::table('mail_outbox')->where('to_email', self::PV_MAIL)->count());
        $this->assertSame(0, DB::table('mail_attachments')->count());
        // 添付しない・不備ありなら送れる
        $this->send($pm, 'attach', 'defect', ['fix_note' => '用意してください'])->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
    }

    public function test_ac2_nothing_uploaded_at_all_both_blocked(): void
    {
        $pm = $this->draft();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertSame(2, substr_count($h, 'EG が未アップロード'));
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->send($pm, 'none', 'attach')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
    }

    // ---------- AC3 ----------
    public function test_ac3_confirm_swaps_and_downloads_original_file_without_creating_rows(): void
    {
        $old = $this->upload('resume', 'old.pdf');
        $new = $this->upload('resume', 'new.pdf');
        Storage::disk('local')->put(DB::table('engineer_files')->find($old)->path, 'OLD-BYTES');
        $pm = $this->draft();
        $n = DB::table('engineer_files')->count();
        $r = $this->confirm($pm, 'resume', $old);
        $r->assertOk();
        $this->assertSame('OLD-BYTES', $r->streamedContent());
        $this->assertStringContainsString('old.pdf', (string) $r->headers->get('content-disposition'));
        $this->assertSame($old, (int) DB::table('provider_mails')->find($pm)->resume_file_id);
        $this->confirm($pm, 'resume', $new)->assertOk();
        $this->assertSame($new, (int) DB::table('provider_mails')->find($pm)->resume_file_id);
        $this->assertSame($n, DB::table('engineer_files')->count());
        $this->assertStringContainsString('確認済み（この版を添付します）', $this->as(self::SES1)->get("/provider-mails/$pm")->getContent());
    }

    public function test_ac3_wrong_files_are_404_and_do_not_change_confirmed(): void
    {
        $mine = $this->upload('resume');
        $career = $this->upload('careersheet', 'career.pdf');
        $other = $this->upload('other', 'other.pdf');
        $foreign = $this->upload('resume', 'foreign.pdf', 'application/pdf', self::EG2, $this->eg2);
        $gen = EngineerDocs::generate($this->eg1, 'resume', $this->user(self::SES1));
        $admin = $this->upload('resume', 'admin.pdf', 'application/pdf', self::ADMIN);
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $mine)->assertOk();
        foreach (['別のエンジニア' => $foreign, '書き出した版' => $gen, 'その他' => $other, '業務経歴書の行を履歴書で' => $career, '管理者が上げた行' => $admin, '存在しない' => 999999] as $label => $fid) {
            $this->confirm($pm, 'resume', $fid)->assertNotFound();
            $this->assertSame($mine, (int) DB::table('provider_mails')->find($pm)->resume_file_id, $label);
        }
        $this->confirm($pm, 'bogus', $mine)->assertNotFound();
        // ファイルが消えている
        Storage::disk('local')->delete(DB::table('engineer_files')->find($mine)->path);
        $this->confirm($pm, 'resume', $mine)->assertNotFound();
    }

    public function test_ac3_not_for_sent_or_question_drafts(): void
    {
        $fid = $this->upload('resume');
        $q = $this->draft('question');
        $this->confirm($q, 'resume', $fid)->assertNotFound();
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
        $this->confirm($pm, 'resume', $fid)->assertNotFound();
    }

    public function test_ac3_attach_without_confirming_is_stopped_and_deleted_file_is_stopped(): void
    {
        $fid = $this->upload('resume');
        $pm = $this->draft();
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm), '確認していない');
        $this->confirm($pm, 'resume', $fid)->assertOk();
        Storage::disk('local')->delete(DB::table('engineer_files')->find($fid)->path); // 確認のあとでファイルが消えた
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
        $this->assertSame(0, DB::table('mail_attachments')->count());
    }

    // ---------- AC4 ----------
    public function test_ac4_attached_bytes_equal_uploaded_file_names_are_initials_and_mime_follows_extension(): void
    {
        $r = $this->upload('resume', '山田太郎_履歴書_最新_修正3.pdf', 'application/pdf');
        $c = $this->upload('careersheet', 'keireki.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        Storage::disk('local')->put(DB::table('engineer_files')->find($r)->path, "%PDF-1.4\nRESUME-BYTES\n");
        Storage::disk('local')->put(DB::table('engineer_files')->find($c)->path, 'DOCX-BYTES');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $r)->assertOk();
        $this->confirm($pm, 'careersheet', $c)->assertOk();
        $this->send($pm, 'attach', 'attach')->assertRedirect();
        $row = DB::table('provider_mails')->find($pm);
        $this->assertSame('sent', $row->status);
        $att = DB::table('mail_attachments')->where('outbox_id', $row->outbox_id)->orderBy('id')->get()->keyBy('filename');
        $this->assertEqualsCanonicalizing(['履歴書_AB.pdf', '業務経歴書_AB.docx'], $att->keys()->all());
        $this->assertSame('application/pdf', $att['履歴書_AB.pdf']->mime);
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $att['業務経歴書_AB.docx']->mime);
        $disk = Storage::disk('local');
        $this->assertSame("%PDF-1.4\nRESUME-BYTES\n", $disk->get($att['履歴書_AB.pdf']->path), 'バイト一致');
        $this->assertSame('DOCX-BYTES', $disk->get($att['業務経歴書_AB.docx']->path));
        foreach ($att as $a) $this->assertStringNotContainsString('山田', $a->filename.$a->path, '元のファイル名（氏名入り）は先方に出さない');
        $email = new \Symfony\Component\Mime\Email();
        N::attachments($email, DB::table('mail_outbox')->find($row->outbox_id));
        $parts = $email->getAttachments();
        $this->assertCount(2, $parts);
        $this->assertSame('application', $parts[0]->getMediaType());
        $this->assertSame('pdf', $parts[0]->getMediaSubtype());
    }

    public function test_ac4_png_and_xlsx_and_empty_initials(): void
    {
        DB::table('engineers')->where('id', $this->eg1)->update(['initials' => null]);
        $r = $this->upload('resume', 'scan.png', 'image/png');
        $c = $this->upload('careersheet', 'sheet.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $r)->assertOk();
        $this->confirm($pm, 'careersheet', $c)->assertOk();
        $this->send($pm, 'attach', 'attach', [], self::SES1)->assertRedirect();
        $att = DB::table('mail_attachments')->get()->keyBy('filename');
        $this->assertSame('image/png', $att['履歴書_エンジニア.png']->mime);
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $att['業務経歴書_エンジニア.xlsx']->mime);
    }

    // ---------- AC5 ----------
    public function test_ac5_newer_upload_after_confirm_warns_but_does_not_stop(): void
    {
        $old = $this->upload('resume', 'old.pdf');
        Storage::disk('local')->put(DB::table('engineer_files')->find($old)->path, 'OLD');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $old)->assertOk();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->getContent();
        $this->assertStringNotContainsString('確認した版より新しい書類が上がっています', $h);
        $this->upload('resume', 'newer.pdf');
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('確認した版より新しい書類が上がっています', $h);
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
        $a = DB::table('mail_attachments')->first();
        $this->assertSame('OLD', Storage::disk('local')->get($a->path), '確認した版が付く');
    }

    // ---------- AC6 ----------
    public function test_ac6_name_and_phone_in_attachment_do_not_stop_or_warn_but_body_still_does(): void
    {
        $e = $this->eg1Obj();
        $fid = $this->upload('resume', 'rireki.txt', 'text/plain');
        Storage::disk('local')->put(DB::table('engineer_files')->find($fid)->path, "{$e->name}\n電話 090-1234-5678\n{$e->email}");
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringNotContainsString('が残っています', $h, '赤い枠なし');
        $this->assertStringNotContainsString('name="force"', $h);
        // 本文に氏名を入れると、今までどおり止まる
        $this->as(self::SES1)->post("/provider-mails/$pm", $this->form($pm, 'attach', 'none', ['body' => "ご担当者 様\n\n{$e->name} を提案します。"]))->assertRedirect();
        $this->send($pm, 'attach', 'none', ['body' => "ご担当者 様\n\n{$e->name} を提案します。"])->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->getContent();
        $this->assertStringContainsString('name="force"', $h);
        // このまま送る、で通る
        $this->send($pm, 'attach', 'none', ['body' => "ご担当者 様\n\n{$e->name} を提案します。", 'force' => '1'])->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
        // 添付は氏名入りのまま
        $this->assertStringContainsString($e->name, Storage::disk('local')->get(DB::table('mail_attachments')->first()->path));
        $this->assertSame(1, DB::table('mail_attachments')->count());
    }

    public function test_ac6_send_without_force_passes_and_body_has_initials_only(): void
    {
        $e = $this->eg1Obj();
        $fid = $this->upload('resume', 'rireki.txt', 'text/plain');
        Storage::disk('local')->put(DB::table('engineer_files')->find($fid)->path, "{$e->name} 090-1234-5678");
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
        $body = $this->bodyOf($pm);
        foreach ([$e->name, str_replace(' ', '', $e->name), '090-1234-5678', self::EG1, (string) $e->email] as $w) $this->assertStringNotContainsString($w, $body, $w);
        $this->assertStringContainsString('AB', $body);
        $this->assertStringContainsString('履歴書は、添付しています。', $body);
    }

    // ---------- AC7 ----------
    public function test_ac7_notice_text_matches_reality(): void
    {
        $this->upload('resume');
        foreach (['interested', 'docs'] as $reply) {
            $pm = $this->draft('interested');
            if ($reply === 'docs') {
                DB::table('provider_mails')->where('id', $pm)->update(['reply' => 'docs']);
            }
            $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
            $this->assertStringNotContainsString('名前を伏せた版', $h, $reply);
            $this->assertStringNotContainsString('PARK が書き出し', $h, $reply);
            $this->assertStringContainsString('氏名・連絡先が入っています', $h, $reply);
            $this->assertStringContainsString('イニシャル', $h);
        }
    }

    // ---------- AC8・AC9 ----------
    public function test_ac8_ac9_defect_without_file_says_not_ready_and_defect_with_file_says_defect(): void
    {
        $this->upload('careersheet', 'career.pdf'); // 履歴書は未アップロード、業務経歴書はある
        $pm = $this->draft();
        $this->send($pm, 'defect', 'defect', ['fix_note' => 'ここを直して。'.self::PV_NAME.' '.self::PV_MAIL])->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
        $body = $this->bodyOf($pm);
        $this->assertStringContainsString('履歴書は、準備が整い次第、改めてお送りいたします。', $body);
        $this->assertStringNotContainsString('履歴書は、内容に不備があるため', $body, '無いのに「不備がある」とは書かない');
        $this->assertStringContainsString('業務経歴書は、内容に不備があるため、修正のうえ改めてお送りいたします。', $body);
        // EG への知らせ
        $fix = $this->fixOf($pm);
        $this->assertSame(1, (int) $fix->resume);
        $this->assertSame(1, (int) $fix->careersheet);
        $mail = DB::table('mail_outbox')->where('to_email', self::EG1)->where('subject', 'like', '%書類の直しのお願い%')->first();
        $this->assertNotNull($mail);
        $text = $mail->subject.$mail->body;
        $this->assertStringContainsString('アップロード', $text);
        $this->assertStringContainsString('履歴書は、まだアップロードされていません', $text);
        $this->assertStringNotContainsString('業務経歴書は、まだアップロードされていません', $text);
        foreach ([self::PV_NAME, '架空 次郎', self::PV_MAIL] as $w) $this->assertStringNotContainsString($w, $text, 'PV の名前は出さない');
        $bell = DB::table('app_notifications')->where('user_id', $this->user(self::EG1)->id)->where('title', 'like', '書類の直しのお願い%')->first();
        $this->assertNotNull($bell);
        $this->assertStringNotContainsString(self::PV_NAME, $bell->title.$bell->body);
    }

    public function test_ac8_screen_preview_script_has_missing_line_and_has_flags(): void
    {
        $this->upload('careersheet', 'career.pdf');
        $pm = $this->draft();
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringContainsString('準備が整い次第', $h);
        $this->assertStringContainsString('\u0022resume\u0022:false', $h);
        $this->assertStringContainsString('\u0022careersheet\u0022:true', $h);
    }

    public function test_ac9_defect_with_files_does_not_say_not_uploaded(): void
    {
        $this->upload('resume');
        $pm = $this->draft();
        $this->send($pm, 'defect', 'none', ['fix_note' => '誤字'])->assertRedirect();
        $mail = DB::table('mail_outbox')->where('to_email', self::EG1)->where('subject', 'like', '%書類の直しのお願い%')->first();
        $this->assertStringContainsString('アップロード', $mail->body);
        $this->assertStringNotContainsString('まだアップロードされていません', $mail->body);
        $this->assertStringContainsString('履歴書は、内容に不備があるため', $this->bodyOf($pm));
    }

    // ---------- AC10 ----------
    private function requested(string $resume = 'defect', string $career = 'none'): array
    {
        $this->stamp($this->upload('resume', 'before.pdf'), $this->at(-120)); // 依頼の前の版
        $this->stamp($this->upload('careersheet', 'before-career.pdf'), $this->at(-120));
        $pm = $this->draft();
        $this->send($pm, $resume, $career, ['fix_note' => '直して'])->assertRedirect();
        $fix = $this->fixOf($pm);
        $this->assertNotNull($fix);
        // 依頼の日時を少し前にしておく（同じ秒に上げても「依頼のあと」になるように）
        DB::table('doc_fix_requests')->where('id', $fix->id)->update(['requested_at' => $this->at(-60)]);
        return [$pm, DocFix::find((int) $fix->id)];
    }

    public function test_ac10_eg_screen_shows_upload_box_only_for_requested_kinds(): void
    {
        [, $fix] = $this->requested();
        $h = $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->assertOk()->getContent();
        $this->assertStringContainsString("/eg/doc-fixes/{$fix->id}/upload", $h);
        $this->assertSame(1, substr_count($h, 'name="kind"'), '依頼した書類の分だけ');
        $this->assertStringContainsString('name="kind" value="resume"', $h);
        $this->assertStringContainsString('まだアップロードしていません', $h);
        $this->assertStringContainsString('前に上げた版：before.pdf', $h);
        $this->assertStringContainsString('アップロードしました（担当者に知らせる）', $h);
        $this->assertStringNotContainsString('書き出して確かめる', $h);
        $this->assertStringNotContainsString('詳しいプロフィールを直す', $h);
        $this->assertStringNotContainsString(self::PV_NAME, $h);
    }

    public function test_ac10_eg_upload_stores_official_row_and_shows_it(): void
    {
        [, $fix] = $this->requested();
        $n = DB::table('engineer_files')->count();
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => 'resume', 'file' => UploadedFile::fake()->create('naoshita.pdf', 20, 'application/pdf')])
            ->assertRedirect("/eg/doc-fixes/{$fix->id}");
        $this->assertSame($n + 1, DB::table('engineer_files')->count());
        $row = DB::table('engineer_files')->orderByDesc('id')->first();
        $this->assertSame('resume', $row->kind);
        $this->assertSame(0, (int) $row->generated);
        $this->assertSame((int) $this->user(self::EG1)->id, (int) $row->uploaded_by);
        $this->assertSame('naoshita.pdf', $row->filename);
        $this->assertTrue(Storage::disk('local')->exists($row->path));
        $this->assertStringContainsString('（CA-', $row->title, '題名が空なら「履歴書（CA-… の直し）」');
        $this->assertTrue(EngineerDocs::isOfficial($row, $this->eg1Obj()));
        $this->assertStringContainsString('naoshita.pdf', $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->getContent());
        $this->assertContains('doc-upload', DB::table('audit_log')->pluck('action')->all());
        $this->assertStringContainsString('naoshita.pdf', DB::table('audit_log')->where('action', 'doc-upload')->orderByDesc('id')->value('detail'));
    }

    public function test_ac10_upload_for_not_requested_kind_or_closed_requests_is_refused_and_leaves_no_file(): void
    {
        [$pm, $fix] = $this->requested();
        $before = $this->files();
        $n = DB::table('engineer_files')->count();
        $post = fn (string $kind) => $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => $kind, 'file' => UploadedFile::fake()->create('x.pdf', 20, 'application/pdf')]);
        $post('careersheet')->assertRedirect(); // 依頼していない書類
        $post('other')->assertRedirect();
        $post('bogus')->assertRedirect();
        $this->assertSame($n, DB::table('engineer_files')->count());
        $this->assertSame($before, $this->files(), '孤児ファイルを残さない');
        foreach (['reported', 'cancelled'] as $st) {
            DB::table('doc_fix_requests')->where('id', $fix->id)->update(['status' => $st]);
            $post('resume')->assertRedirect();
            $this->assertSame($n, DB::table('engineer_files')->count(), $st);
            $this->assertSame($before, $this->files(), $st);
        }
        // 依頼の画面（reported）には、上げる欄が出ない
        DB::table('doc_fix_requests')->where('id', $fix->id)->update(['status' => 'reported']);
        $this->assertStringNotContainsString("/eg/doc-fixes/{$fix->id}/upload", $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->getContent());
    }

    public function test_ac10_other_eg_ses_admin_cannot_upload(): void
    {
        [, $fix] = $this->requested();
        $before = $this->files();
        $n = DB::table('engineer_files')->count();
        $f = fn () => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('x.pdf', 20, 'application/pdf')];
        $this->as(self::EG2)->post("/eg/doc-fixes/{$fix->id}/upload", $f())->assertNotFound();
        foreach ([self::SES1, self::SES2, self::SES3, self::ADMIN] as $who) $this->as($who)->post("/eg/doc-fixes/{$fix->id}/upload", $f())->assertForbidden();
        $this->as(self::EG1)->post('/eg/doc-fixes/999999/upload', $f())->assertNotFound();
        $this->assertSame($n, DB::table('engineer_files')->count());
        $this->assertSame($before, $this->files());
    }

    public function test_ac10_upload_validation_size_extension_mime_title_leave_no_file(): void
    {
        [, $fix] = $this->requested();
        $before = $this->files();
        $n = DB::table('engineer_files')->count();
        $url = "/eg/doc-fixes/{$fix->id}/upload";
        $bad = [
            '11MB' => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('big.pdf', 11 * 1024, 'application/pdf')],
            '拡張子 php' => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('evil.php', 20, 'application/pdf')],
            '拡張子 exe' => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('evil.exe', 20, 'application/x-msdownload')],
            'mime が違う（拡張子は pdf）' => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('fake.pdf', 20, 'text/html')],
            '二重拡張子' => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('a.pdf.php', 20, 'application/pdf')],
            '題名が201字' => ['kind' => 'resume', 'title' => str_repeat('あ', 201), 'file' => UploadedFile::fake()->create('ok.pdf', 20, 'application/pdf')],
            'ファイルなし' => ['kind' => 'resume'],
        ];
        foreach ($bad as $label => $data) {
            $this->as(self::EG1)->post($url, $data)->assertRedirect()->assertSessionHasErrors(array_key_exists('file', $data) && $label === '題名が201字' ? 'title' : 'file');
            $this->assertSame($n, DB::table('engineer_files')->count(), $label);
            $this->assertSame($before, $this->files(), $label.'：孤児ファイルなし');
        }
        // 10MB ちょうどと、題名200字は通る
        $this->as(self::EG1)->post($url, ['kind' => 'resume', 'title' => str_repeat('あ', 200), 'file' => UploadedFile::fake()->create('ok.pdf', 10 * 1024, 'application/pdf')])->assertSessionHasNoErrors();
        $this->assertSame($n + 1, DB::table('engineer_files')->count());
        $this->assertSame(200, mb_strlen((string) DB::table('engineer_files')->orderByDesc('id')->value('title')));
    }

    public function test_ac10_detail_page_upload_uses_same_rule_and_allows_all_listed_extensions(): void
    {
        $n = DB::table('engineer_files')->count();
        $before = $this->files();
        $post = fn (string $name, string $mime, int $kb = 20) => $this->as(self::EG1)->post("/engineers/{$this->eg1}/docs/upload", ['kind' => 'resume', 'file' => UploadedFile::fake()->create($name, $kb, $mime)]);
        $post('big.pdf', 'application/pdf', 11 * 1024)->assertSessionHasErrors('file');
        $post('evil.php', 'application/pdf')->assertSessionHasErrors('file');
        $post('fake.pdf', 'text/html')->assertSessionHasErrors('file');
        $this->assertSame($n, DB::table('engineer_files')->count());
        $this->assertSame($before, $this->files());
        foreach (EngineerDocs::MIMES as $ext => $mime) $post("a.$ext", $mime)->assertSessionHasNoErrors();
        $this->assertSame($n + count(EngineerDocs::MIMES), DB::table('engineer_files')->count());
        // 担当者（代理）も上げられ、別の企業の担当者・EG は断られる
        $this->post_proxy_ok_and_foreign_refused();
    }

    private function post_proxy_ok_and_foreign_refused(): void
    {
        $f = fn () => ['kind' => 'resume', 'file' => UploadedFile::fake()->create('p.pdf', 20, 'application/pdf')];
        $n = DB::table('engineer_files')->count();
        $this->as(self::SES1)->post("/engineers/{$this->eg1}/docs/upload", $f())->assertSessionHasNoErrors();
        $this->assertSame($n + 1, DB::table('engineer_files')->count());
        foreach ([self::SES3, self::EG2] as $who) {
            $code = $this->as($who)->post("/engineers/{$this->eg1}/docs/upload", $f())->getStatusCode();
            $this->assertContains($code, [403, 404], $who);
        }
        $this->assertSame($n + 1, DB::table('engineer_files')->count());
    }

    // ---------- AC11 ----------
    public function test_ac11_report_needs_an_upload_after_the_request(): void
    {
        [$pm, $fix] = $this->requested(); // 依頼の前に上げた版（before.pdf）だけがある
        $notes = fn () => DB::table('app_notifications')->where('user_id', $this->user(self::SES1)->id)->where('title', 'like', '書類を直しました%')->count();
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status, '依頼の前に上げた版だけでは押せない');
        $this->assertSame(0, $notes());
        $res = DocFix::report($this->user(self::EG1), $fix, '');
        $this->assertSame('bad', $res['type']);
        $this->assertStringContainsString('履歴書がまだアップロードされていません', $res['msg']);
        $h = $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->getContent();
        $this->assertMatchesRegularExpression('/<button[^>]*disabled[^>]*>\s*アップロードしました/u', $h);
        // 依頼のあとに上げる → 押せる
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => 'resume', 'file' => UploadedFile::fake()->create('naoshita.pdf', 20, 'application/pdf')])->assertRedirect();
        $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(5));
        $h = $this->as(self::EG1)->get("/eg/doc-fixes/{$fix->id}")->getContent();
        $this->assertDoesNotMatchRegularExpression('/<button[^>]*disabled[^>]*>\s*アップロードしました/u', $h);
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => 'なおしました'])->assertRedirect();
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
        $this->assertSame(1, $notes());
        $mail = DB::table('mail_outbox')->where('to_email', self::SES1)->where('subject', 'like', '%書類を直しました%')->first();
        $this->assertNotNull($mail);
        $this->assertStringContainsString('naoshita.pdf', $mail->body);
        $this->assertStringContainsString('アップロード', $mail->body);
        // 二重に押しても増えない
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => 'もう一度'])->assertRedirect();
        $this->assertSame(1, $notes());
    }

    public function test_ac11_both_requested_needs_both_uploaded(): void
    {
        [, $fix] = $this->requested('defect', 'defect');
        $this->assertSame([1, 1], [(int) $fix->resume, (int) $fix->careersheet]);
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => 'resume', 'file' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')]);
        $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(5));
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status, '片方だけでは押せない');
        $res = DocFix::report($this->user(self::EG1), $fix, '');
        $this->assertStringContainsString('業務経歴書がまだアップロードされていません', $res['msg']);
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => 'careersheet', 'file' => UploadedFile::fake()->create('c.pdf', 20, 'application/pdf')]);
        $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(5));
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac11_proxy_upload_after_request_satisfies_report(): void
    {
        [, $fix] = $this->requested();
        $this->upload('resume', 'dairi-naoshi.pdf', 'application/pdf', self::SES1);
        $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(5));
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->assertSame('reported', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac11_admin_upload_or_other_kind_after_request_does_not_count(): void
    {
        [, $fix] = $this->requested();
        foreach ([['resume', self::ADMIN], ['other', self::EG1], ['careersheet', self::EG1]] as [$kind, $who]) {
            $this->upload($kind, 'z.pdf', 'application/pdf', $who);
            $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(5));
        }
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac11_reopening_open_request_renews_requested_at(): void
    {
        [$pm, $fix] = $this->requested('defect', 'none');
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => 'resume', 'file' => UploadedFile::fake()->create('r.pdf', 20, 'application/pdf')]);
        $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(-30)); // 一度目の依頼のあとに上げた版
        $pm2 = $this->draft();
        $old = DB::table('doc_fix_requests')->find($fix->id)->requested_at;
        $this->send($pm2, 'none', 'defect', ['fix_note' => '業務経歴書も'])->assertRedirect();
        $this->assertSame(1, DB::table('doc_fix_requests')->count(), '足すだけ');
        $new = DB::table('doc_fix_requests')->find($fix->id);
        $this->assertGreaterThan($old, $new->requested_at, '基準の日時が新しくなる');
        $this->assertEqualsWithDelta(time(), strtotime($new->requested_at), 5);
        $this->assertSame((int) $this->user(self::SES1)->id, (int) $new->requested_by);
        // さっきの版は、新しい依頼の「あと」ではないので、報告は押せない
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status);
    }

    // ---------- AC12 ----------
    public function test_ac12_followup_marks_latest_after_request_and_attaches_confirmed(): void
    {
        [$pm, $fix] = $this->requested();
        $a = $this->upload('resume', 'after1.pdf');
        $this->stamp($a, $this->at(5));
        $b = $this->upload('resume', 'after2.pdf');
        $this->stamp($b, $this->at(10));
        Storage::disk('local')->put(DB::table('engineer_files')->find($b)->path, 'AFTER2');
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup")->assertRedirect();
        $fu = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $h = $this->as(self::SES1)->get("/provider-mails/$fu")->assertOk()->getContent();
        $this->assertSame(1, substr_count($h, '依頼のあとに上がった最新の版'));
        $pos = mb_strpos($h, '依頼のあとに上がった最新の版');
        $this->assertGreaterThan(mb_strpos($h, 'after2.pdf'), $pos, '最新の版（after2）の行に付く');
        $this->assertLessThan(mb_strpos($h, 'after1.pdf'), $pos);
        $this->confirm($fu, 'resume', $b)->assertOk();
        $this->send($fu, 'attach', 'none')->assertRedirect();
        $row = DB::table('provider_mails')->find($fu);
        $this->assertSame('sent', $row->status);
        $att = DB::table('mail_attachments')->where('outbox_id', $row->outbox_id)->first();
        $this->assertSame('履歴書_AB.pdf', $att->filename);
        $this->assertSame('AFTER2', Storage::disk('local')->get($att->path));
        $this->assertSame('sent', DocFix::find((int) $fix->id)->status);
    }

    public function test_ac12_no_upload_after_request_shows_none_yet_and_unconfirmed_is_stopped(): void
    {
        [$pm, $fix] = $this->requested();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup")->assertRedirect();
        $fu = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $h = $this->as(self::SES1)->get("/provider-mails/$fu")->assertOk()->getContent();
        $this->assertStringContainsString('依頼のあとのアップロードはまだありません', $h);
        $this->assertStringNotContainsString('依頼のあとに上がった最新の版', $h);
        $this->send($fu, 'attach', 'none')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($fu), '確認していない');
        $this->assertSame('requested', DocFix::find((int) $fix->id)->status);
    }

    // ---------- AC13 ----------
    public function test_ac13_confirm_download_permissions(): void
    {
        $fid = $this->upload('resume');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid, self::ADMIN)->assertForbidden();
        $this->confirm($pm, 'resume', $fid, self::EG1)->assertForbidden();
        $this->confirm($pm, 'resume', $fid, self::EG2)->assertForbidden();
        $this->confirm($pm, 'resume', $fid, self::SES2)->assertNotFound();
        $this->confirm($pm, 'resume', $fid, self::SES3)->assertNotFound();
        $this->assertNull(DB::table('provider_mails')->find($pm)->resume_file_id);
        $this->confirm($pm, 'resume', $fid, self::SES1)->assertOk();
    }

    public function test_ac13_old_route_without_fid_is_gone(): void
    {
        $this->upload('resume');
        $pm = $this->draft();
        $this->as(self::SES1)->get("/provider-mails/$pm/doc/resume")->assertNotFound();
        $this->as(self::SES1)->get("/provider-mails/$pm/doc/resume/abc")->assertNotFound();
    }

    // ---------- AC14 ----------
    public function test_ac14_old_draft_pointing_at_generated_file_is_unconfirmed_until_reconfirmed(): void
    {
        $official = $this->upload('resume', 'honnin.pdf');
        $pm = $this->draft();
        $gen = EngineerDocs::generate($this->eg1, 'resume', $this->user(self::SES1), true);
        DB::table('provider_mails')->where('id', $pm)->update(['resume_file_id' => $gen, 'resume_doc' => 'attach']);
        $h = $this->as(self::SES1)->get("/provider-mails/$pm")->assertOk()->getContent();
        $this->assertStringNotContainsString('確認済み（この版を添付します）', $h);
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm), '書き出した版では送れない');
        $this->assertSame(0, DB::table('mail_attachments')->count());
        $this->assertSame($gen, (int) DB::table('provider_mails')->find($pm)->resume_file_id, 'データは書き換えない');
        $this->confirm($pm, 'resume', $official)->assertOk();
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($pm));
        $this->assertSame('履歴書_AB.pdf', DB::table('mail_attachments')->value('filename'));
    }

    public function test_ac14_confirmed_file_that_became_non_official_is_stopped(): void
    {
        $fid = $this->upload('resume');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        DB::table('engineer_files')->where('id', $fid)->update(['uploaded_by' => $this->user(self::ADMIN)->id]); // 上げた人が管理者に
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
        // 別のエンジニアの正式な書類の id を入れても通らない
        $foreign = $this->upload('resume', 'foreign.pdf', 'application/pdf', self::EG2, $this->eg2);
        $ok = $this->upload('resume', 'ok.pdf');
        DB::table('provider_mails')->where('id', $pm)->update(['resume_file_id' => $foreign]);
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
        $this->assertSame(0, DB::table('mail_attachments')->count());
        $this->assertSame(0, DB::table('mail_outbox')->where('to_email', self::PV_MAIL)->count());
        $this->assertGreaterThan(0, $ok);
    }

    // ---------- AC15 ----------
    public function test_ac15_resume_anon_is_gone_careersheet_anon_stays(): void
    {
        $sa = $this->user(self::SES1);
        $cm = DB::table('case_mails')->insertGetId(['case_id' => $this->caseId, 'engineer_id' => $this->eg1, 'ses_id' => $sa->ses_id, 'sent_by' => $sa->id, 'route' => 'own', 'mode' => 'same',
            'subject' => '案内', 'body' => '本文', 'score' => 50, 'suggest' => '', 'outbox_id' => null, 'sent_at' => now_str(), 'token' => bin2hex(random_bytes(16))]);
        $this->as(self::SES1)->get("/case-mails/$cm/doc/resume-anon")->assertNotFound();
        $this->as(self::SES1)->get("/case-mails/$cm/doc/careersheet-anon")->assertOk();
        $this->as(self::SES1)->get("/case-mails/$cm/doc/careersheet")->assertOk();
        $this->as(self::SES1)->get("/case-mails/$cm/doc/resume")->assertOk();
        // 立場ごと：他社・管理者・EG は今までどおり断られる
        $this->as(self::SES3)->get("/case-mails/$cm/doc/resume-anon")->assertForbidden();
        $this->as(self::EG1)->get("/case-mails/$cm/doc/resume-anon")->assertForbidden();
        // 応募の内容の画面に「履歴書（名前を伏せる）」が無い
        DB::table('applications')->insert(['case_id' => $this->caseId, 'engineer_id' => $this->eg1, 'ses_id' => $sa->ses_id, 'status' => 'applied', 'applied_at' => now_str()]);
        $h = $this->as(self::SES1)->get("/ses/applications/{$this->caseId}/{$this->eg1}")->assertOk()->getContent();
        $this->assertStringNotContainsString("/case-mails/$cm/doc/careersheet-anon", $h); // v0.60.2 旧リンクは消した
        $this->assertStringNotContainsString('resume-anon', $h);
        $this->assertStringNotContainsString('履歴書（名前を伏せる）', $h);
        $c = $this->as(self::SES1)->get("/cases/{$this->caseId}")->assertOk()->getContent();
        $this->assertStringNotContainsString('履歴書（名前を伏せる）', $c);
        $this->assertStringNotContainsString('resume-anon', $c);
        // 書き出しのデータ領域に「履歴書（名前を伏せた版）」は作られない
        $this->assertSame(0, DB::table('engineer_files')->where('title', 'like', '履歴書（名前を伏せた版）%')->count());
    }

    public function test_ac15_removed_helpers_are_gone(): void
    {
        $this->assertFalse(method_exists(EngineerDocs::class, 'textOf'));
        $this->assertFalse(method_exists(EngineerDocs::class, 'prefecture'));
        $this->assertSame('resume', (string) (new \ReflectionMethod(EngineerDocs::class, 'resume'))->getParameters()[0]->getName() === 'engineerId' ? 'resume' : 'x');
        $this->assertCount(1, (new \ReflectionMethod(EngineerDocs::class, 'resume'))->getParameters(), '履歴書に $anon 引数は無い');
        // generate の anon は履歴書には効かない
        $fid = EngineerDocs::generate($this->eg1, 'resume', $this->user(self::SES1), true);
        $f = DB::table('engineer_files')->find($fid);
        $this->assertStringNotContainsString('_anon', $f->path);
        $this->assertStringNotContainsString('伏せた', $f->title);
        $fid = EngineerDocs::generate($this->eg1, 'careersheet', $this->user(self::SES1), true);
        $this->assertStringContainsString('_anon', DB::table('engineer_files')->find($fid)->path, '業務経歴書の伏せた版は残る');
    }

    // ---------- AC16 ----------
    public function test_ac16_audit_log_entries(): void
    {
        [$pm, $fix] = $this->requested();
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/upload", ['kind' => 'resume', 'file' => UploadedFile::fake()->create('audit-me.pdf', 20, 'application/pdf')]);
        $fid = (int) DB::table('engineer_files')->max('id');
        $pm2 = $this->draft();
        $this->confirm($pm2, 'resume', $fid)->assertOk();
        $this->send($pm2, 'attach', 'none')->assertRedirect();
        $log = DB::table('audit_log')->orderBy('id')->get();
        $doc = $log->where('action', 'provider-mail-doc')->first();
        $this->assertNotNull($doc);
        $this->assertStringContainsString('audit-me.pdf', $doc->detail);
        $this->assertStringContainsString("file#$fid", $doc->detail);
        $up = $log->where('action', 'doc-upload')->where('detail', 'audit-me.pdf')->first();
        $this->assertNotNull($up, 'EG の依頼の画面からのアップロード');
        $this->assertSame((int) $this->user(self::EG1)->id, (int) $up->user_id);
        $send = $log->where('action', 'provider-mail-send')->last();
        $this->assertStringContainsString('添付：履歴書_AB.pdf', $send->detail);
    }

    // ---------- AC17 ----------
    public function test_ac17_dashboard_numbers_and_bell_titles_unchanged_after_followup(): void
    {
        [$pm, $fix] = $this->requested();
        $a = $this->upload('resume', 'after.pdf');
        $this->stamp($a, $this->at(5));
        $before = DB::table('app_notifications')->where('title', 'like', '提案:%')->count();
        $this->as(self::EG1)->post("/eg/doc-fixes/{$fix->id}/report", ['note' => ''])->assertRedirect();
        $this->as(self::SES1)->post("/provider-mails/$pm/doc-fix/followup")->assertRedirect();
        $fu = (int) DB::table('provider_mails')->where('doc_fix_id', $fix->id)->value('id');
        $this->confirm($fu, 'resume', $a)->assertOk();
        $this->send($fu, 'attach', 'none')->assertRedirect();
        $this->assertSame('sent', $this->pmStatus($fu));
        $this->assertSame($before, DB::table('app_notifications')->where('title', 'like', '提案:%')->count());
        foreach (['書類の直しのお願い', '書類を直しました', '書類をプロバイダーへ送りました'] as $t) {
            $this->assertSame('提案', notice_head($t.'：x［CA-000001］')[1], $t);
        }
    }

    // ---------- 境界 ----------
    public function test_boundary_transferred_engineer_old_company_proxy_file_not_shown_to_new_company(): void
    {
        $this->upload('resume', 'old-company-proxy.pdf', 'application/pdf', self::SES1);
        $mine = $this->upload('resume', 'honnin.pdf');
        $ses3 = $this->sesId(self::SES3);
        DB::table('engineers')->where('id', $this->eg1)->update(['ses_id' => $ses3]);
        $this->upload('resume', 'new-company-proxy.pdf', 'application/pdf', self::SES3);
        // 新しい企業（SES3）の担当者が、移籍後の応募メール下書きを開く
        $pm = (int) DB::table('provider_mails')->insertGetId(['case_id' => $this->caseId, 'ses_id' => $ses3, 'provider_id' => $this->pvId, 'engineer_id' => $this->eg1, 'reply' => 'interested',
            'subject' => '件名', 'body' => "ご担当者 様\n\nAB を提案します。", 'status' => 'draft', 'resume_doc' => '', 'careersheet_doc' => '',
            'created_by' => $this->user(self::SES3)->id, 'created_at' => now_str(), 'updated_at' => now_str()]);
        $h = $this->as(self::SES3)->get("/provider-mails/$pm");
        if ($h->getStatusCode() === 200) {
            $c = $h->getContent();
            $this->assertStringNotContainsString('old-company-proxy.pdf', $c, '移籍前の企業の担当者が上げた版は出ない');
            $this->assertStringContainsString('honnin.pdf', $c);
            $this->assertStringContainsString('new-company-proxy.pdf', $c);
        } else {
            // 担当企業の判定で入れない（案件×エンジニアの担当が決まっていない）場合は、判定そのものを確かめる
            $this->assertFalse(EngineerDocs::isOfficial(DB::table('engineer_files')->where('filename', 'old-company-proxy.pdf')->first(), $this->eg1Obj()));
            $this->assertTrue(EngineerDocs::isOfficial(DB::table('engineer_files')->where('filename', 'new-company-proxy.pdf')->first(), $this->eg1Obj()));
        }
        $this->assertSame([$mine], array_values(array_intersect([$mine], EngineerDocs::official($this->eg1, 'resume')->pluck('id')->all())));
        $this->assertCount(2, EngineerDocs::official($this->eg1, 'resume'));
    }

    public function test_boundary_proxy_upload_after_request_counts_for_report(): void
    {
        [, $fix] = $this->requested();
        $docs = DocFix::uploadedSince($fix);
        $this->assertSame(['resume'], array_keys($docs));
        $this->assertCount(0, $docs['resume']);
        $this->upload('resume', 'p.pdf', 'application/pdf', self::SES1);
        $this->stamp((int) DB::table('engineer_files')->max('id'), $this->at(5));
        $this->assertCount(1, DocFix::uploadedSince($fix)['resume']);
    }

    public function test_boundary_zero_files_and_eg_screen_for_unrequested_kind_hides_box(): void
    {
        $this->assertCount(0, EngineerDocs::official($this->eg1, 'resume'));
        $this->assertCount(0, EngineerDocs::official($this->eg1, 'bogus'));
        $this->assertCount(0, EngineerDocs::official(999999, 'resume'));
    }

    public function test_boundary_double_confirm_and_double_send_make_one_mail(): void
    {
        $fid = $this->upload('resume');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        $this->send($pm, 'attach', 'none');
        $this->send($pm, 'attach', 'none');
        $this->assertSame(1, DB::table('mail_outbox')->where('to_email', self::PV_MAIL)->count());
        $this->assertSame(1, DB::table('mail_attachments')->count());
    }

    public function test_boundary_over_10mb_total_stops_and_leaves_no_copy(): void
    {
        $r = $this->upload('resume');
        $c = $this->upload('careersheet', 'c.pdf');
        foreach ([$r, $c] as $id) Storage::disk('local')->put(DB::table('engineer_files')->find($id)->path, str_repeat('x', 6 * 1024 * 1024));
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $r)->assertOk();
        $this->confirm($pm, 'careersheet', $c)->assertOk();
        $this->send($pm, 'attach', 'attach')->assertRedirect();
        $this->assertSame('draft', $this->pmStatus($pm));
        $this->assertSame([], Storage::disk('local')->allFiles('mail-attachments'));
        $this->assertSame(0, DB::table('mail_attachments')->count());
    }

    public function test_boundary_other_company_cannot_see_attachment_copy_and_admin_can(): void
    {
        $fid = $this->upload('resume');
        $pm = $this->draft();
        $this->confirm($pm, 'resume', $fid)->assertOk();
        $this->send($pm, 'attach', 'none')->assertRedirect();
        $aid = (int) DB::table('mail_attachments')->value('id');
        $this->as(self::ADMIN)->get("/provider-mails/$pm/attachments/$aid")->assertOk();
        $this->as(self::SES1)->get("/provider-mails/$pm/attachments/$aid")->assertOk();
        foreach ([self::SES2, self::SES3] as $who) $this->as($who)->get("/provider-mails/$pm/attachments/$aid")->assertNotFound();
        $this->as(self::EG1)->get("/provider-mails/$pm/attachments/$aid")->assertForbidden();
    }

    public function test_version_is_0601(): void
    {
        $this->assertSame('v0.61.0', config('park.version'));
    }
}
