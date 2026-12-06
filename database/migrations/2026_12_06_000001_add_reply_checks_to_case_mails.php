<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 返信内容の精査（v0.39.0）：「応募したい」の返事を提案メールにする前の3段（必須・問合せ・その他条件）の記録を、案内メールの行に持つ。
// check_by は最後に確かめた人、check_note は担当者のメモ（その企業の中だけで見せる）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('case_mails', function (Blueprint $t) {
            $t->dateTime('check_required_at')->nullable();
            $t->dateTime('check_question_at')->nullable();
            $t->dateTime('check_other_at')->nullable();
            $t->unsignedBigInteger('check_by')->nullable();
            $t->text('check_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('case_mails', fn (Blueprint $t) => $t->dropColumn(['check_required_at', 'check_question_at', 'check_other_at', 'check_by', 'check_note']));
    }
};
