<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// v0.44.0 プロバイダーの返事 → 面談調整 → 面談結果 → 契約。足すだけ（外部キーは付けない。provider_mails と同じ考え）
return new class extends Migration
{
    public function up(): void
    {
        // プロバイダー用のリンク。トークンは平文で置かず、ハッシュだけ置く
        Schema::create('pv_links', function (Blueprint $t) {
            $t->id();
            $t->char('token_hash', 64)->unique();
            $t->string('kind', 10);                       // reply 3択／confirm 日程確定／result 結果
            $t->unsignedBigInteger('case_id');
            $t->unsignedBigInteger('engineer_id');
            $t->unsignedBigInteger('application_id')->nullable()->index();
            $t->unsignedBigInteger('interview_id')->nullable();
            $t->unsignedBigInteger('provider_mail_id')->nullable();
            $t->unsignedBigInteger('provider_id')->nullable();
            $t->unsignedBigInteger('ses_id');             // 受注 SES
            $t->unsignedBigInteger('issued_by')->nullable();
            $t->dateTime('expires_at');
            $t->dateTime('used_at')->nullable();
            $t->string('used_action', 12)->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->unsignedBigInteger('outbox_id')->nullable();
            $t->dateTime('created_at');
            $t->index(['case_id', 'engineer_id']);
        });

        // 先方の返事と、担当者の代理記録・回答・伝達の記録
        Schema::create('pv_replies', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('case_id')->index();
            $t->unsignedBigInteger('engineer_id');
            $t->unsignedBigInteger('application_id')->nullable()->index();
            $t->unsignedBigInteger('interview_id')->nullable();
            $t->unsignedBigInteger('pv_link_id')->nullable();
            $t->string('kind', 20);
            $t->text('body')->nullable();
            $t->longText('data')->nullable();             // JSON
            $t->string('via', 8);                         // link 先方本人／staff 担当者の代理
            $t->unsignedBigInteger('recorded_by')->nullable();
            $t->string('counterpart', 100)->nullable();   // 電話の相手
            $t->boolean('relay_needed')->default(false);
            $t->dateTime('relayed_at')->nullable();
            $t->unsignedBigInteger('relayed_by')->nullable();
            $t->text('relay_text')->nullable();
            $t->unsignedBigInteger('outbox_id')->nullable();
            $t->dateTime('created_at');
        });

        // 面談の候補
        Schema::create('interview_slots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('interview_id')->index();
            $t->unsignedTinyInteger('seq');
            $t->string('source', 6);                      // pv／eg（別案）／staff
            $t->string('kind', 6);                        // exact 日時指定／rough 大まか
            $t->date('slot_date')->nullable();
            $t->string('time_from', 5)->nullable();
            $t->string('time_to', 5)->nullable();
            $t->string('part', 8)->nullable();            // am／pm／evening／allday
            $t->string('free_text', 60)->nullable();
            $t->unsignedTinyInteger('eg_ok')->nullable(); // 1 参加できる／0 不可／空 未回答
            $t->string('eg_note', 100)->nullable();
            $t->dateTime('superseded_at')->nullable();
            $t->dateTime('created_at');
        });

        // 契約書（取り消しは印だけ。ファイルは消さない）
        Schema::create('contract_files', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('contract_id')->index();
            $t->string('label', 100);
            $t->string('filename', 255);
            $t->string('path', 255);
            $t->unsignedInteger('size');
            $t->unsignedBigInteger('uploaded_by');
            $t->dateTime('created_at');
            $t->dateTime('removed_at')->nullable();
            $t->unsignedBigInteger('removed_by')->nullable();
        });

        Schema::table('interviews', function (Blueprint $t) {
            $t->string('stage', 12)->nullable();          // 手で作った面談は空のまま
            $t->string('online_info', 255)->nullable();
            $t->string('duration', 20)->nullable();
            $t->text('pv_note')->nullable();
            $t->text('eg_answer_note')->nullable();
            $t->dateTime('eg_answered_at')->nullable();
            $t->dateTime('sent_pv_at')->nullable();
            $t->dateTime('confirmed_at')->nullable();
            $t->string('confirmed_via', 8)->nullable();   // link／phone／manual
            $t->unsignedBigInteger('confirmed_by')->nullable();
            $t->dateTime('notified_at')->nullable();
            $t->unsignedBigInteger('notified_by')->nullable();
            $t->dateTime('result_at')->nullable();
            $t->string('result_via', 8)->nullable();
            $t->unsignedBigInteger('result_by')->nullable();
        });

        Schema::table('contracts', function (Blueprint $t) {
            $t->text('terms')->nullable();
            $t->decimal('settle_low', 5, 1)->nullable();
            $t->decimal('settle_high', 5, 1)->nullable();
            $t->decimal('pv_price', 6, 1)->nullable();    // 先方の単価（受注 SES と管理者だけが見る）
            $t->unsignedBigInteger('created_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', fn (Blueprint $t) => $t->dropColumn(['terms', 'settle_low', 'settle_high', 'pv_price', 'created_by']));
        Schema::table('interviews', fn (Blueprint $t) => $t->dropColumn(['stage', 'online_info', 'duration', 'pv_note', 'eg_answer_note', 'eg_answered_at', 'sent_pv_at',
            'confirmed_at', 'confirmed_via', 'confirmed_by', 'notified_at', 'notified_by', 'result_at', 'result_via', 'result_by']));
        Schema::dropIfExists('contract_files');
        Schema::dropIfExists('interview_slots');
        Schema::dropIfExists('pv_replies');
        Schema::dropIfExists('pv_links');
    }
};
