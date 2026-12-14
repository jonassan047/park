<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// v0.60.0 応募メールに履歴書・業務経歴書を添付する／不備は本人に修正を頼み、直したら追加で送る。
// 足すだけ。外部キーは付けない（provider_mails と同じく、記録を残すため）。
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_mails', function (Blueprint $t) {
            $t->unsignedBigInteger('parent_id')->nullable()->index();   // 追加送付のとき、元の応募メール
            $t->unsignedBigInteger('doc_fix_id')->nullable();           // 追加送付のとき、どの依頼の分か
            $t->string('resume_doc', 8)->default('none');               // attach／defect／none（空は、まだ選んでいない）
            $t->string('careersheet_doc', 8)->default('none');
            $t->unsignedBigInteger('resume_file_id')->nullable();       // 「ダウンロードして確認」で作った engineer_files.id
            $t->unsignedBigInteger('careersheet_file_id')->nullable();
            $t->text('fix_note')->nullable();                           // 不備の内容（本人へのお願い）
        });

        Schema::create('doc_fix_requests', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('case_id');
            $t->unsignedBigInteger('engineer_id');
            $t->unsignedBigInteger('ses_id');                           // 担当企業（頼んだときの）
            $t->unsignedBigInteger('provider_mail_id')->nullable();     // 不備ありで送った応募メール
            $t->boolean('resume')->default(false);                      // 不備の書類
            $t->boolean('careersheet')->default(false);
            $t->text('note')->nullable();                               // 担当者が書いた不備の内容
            $t->string('status', 10)->default('requested')->index();    // requested／reported／sent／cancelled
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->dateTime('requested_at')->nullable();
            $t->text('eg_note')->nullable();                            // 本人のひとこと
            $t->unsignedBigInteger('reported_by')->nullable();
            $t->dateTime('reported_at')->nullable();
            $t->unsignedBigInteger('followup_mail_id')->nullable();
            $t->dateTime('sent_at')->nullable();
            $t->unsignedBigInteger('closed_by')->nullable();
            $t->dateTime('closed_at')->nullable();
            $t->unsignedSmallInteger('times')->default(1);              // 頼んだ回数
            $t->timestamps();
            $t->index(['case_id', 'engineer_id']);
        });

        Schema::create('mail_attachments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('outbox_id')->index();
            $t->string('path');                                         // mail-attachments/{outbox_id}/…（送った時点の写し）
            $t->string('filename');                                     // 先方に見える名前
            $t->string('mime', 100);
            $t->unsignedInteger('size')->default(0);
            $t->dateTime('created_at');
        });

        Schema::table('mail_outbox', fn (Blueprint $t) => $t->string('in_reply_to', 255)->nullable()); // 追加送付を元のメールへの返信にする
    }

    public function down(): void
    {
        Schema::table('mail_outbox', fn (Blueprint $t) => $t->dropColumn('in_reply_to'));
        Schema::dropIfExists('mail_attachments');
        Schema::dropIfExists('doc_fix_requests');
        Schema::table('provider_mails', function (Blueprint $t) {
            $t->dropIndex(['parent_id']);
            $t->dropColumn(['parent_id', 'doc_fix_id', 'resume_doc', 'careersheet_doc', 'resume_file_id', 'careersheet_file_id', 'fix_note']);
        });
    }
};
