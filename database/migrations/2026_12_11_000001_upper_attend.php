<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// v0.47.0 面談の担当者の同席と、本人への相談。足すだけ（今ある行は書き換えない。空は「同席しない」と同じに扱う）
// 面談の段階（interviews.stage は string(12)）に eg_asked が増えるが、型は変えない
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interviews', function (Blueprint $t) {
            $t->unsignedTinyInteger('staff_attend')->nullable(); // 1 同席する／0 同席しない／空 未選択
            $t->text('staff_note')->nullable();                  // 担当者から本人へのひとこと
            $t->dateTime('asked_at')->nullable();                // 本人に相談した日時
            $t->unsignedBigInteger('asked_by')->nullable();
        });
        Schema::table('interview_slots', function (Blueprint $t) {
            $t->unsignedTinyInteger('staff_ok')->nullable();     // 1 担当者が出られる（同席しないときは空）
        });
    }

    public function down(): void
    {
        Schema::table('interview_slots', fn (Blueprint $t) => $t->dropColumn('staff_ok'));
        Schema::table('interviews', fn (Blueprint $t) => $t->dropColumn(['staff_attend', 'staff_note', 'asked_at', 'asked_by']));
    }
};
