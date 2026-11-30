<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 面談の依頼に、タイトル・第一〜第三候補・形式（オンライン／実地）を足す（v0.28.0 上位調整一覧）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interviews', function (Blueprint $t) {
            $t->string('title', 100)->nullable();
            $t->string('cand1', 60)->nullable();
            $t->string('cand2', 60)->nullable();
            $t->string('cand3', 60)->nullable();
            $t->string('style', 10)->nullable(); // online／onsite／空
        });
    }

    public function down(): void
    {
        Schema::table('interviews', fn (Blueprint $t) => $t->dropColumn(['title', 'cand1', 'cand2', 'cand3', 'style']));
    }
};
