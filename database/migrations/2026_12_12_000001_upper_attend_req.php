<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// v0.55.0 プロバイダーが選ぶ、担当者の同席（must 必要／no 不要／either どちらでも良い）。足すだけ。
// 空は「反映前の行」（今までの流れのまま扱う）。今ある行は書き換えない
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interviews', function (Blueprint $t) {
            $t->string('attend_req', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('interviews', fn (Blueprint $t) => $t->dropColumn('attend_req'));
    }
};
