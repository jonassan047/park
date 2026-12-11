<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 必須を①②③に分ける（v0.50.0。マッチングのルール M026）：案件に列を足すだけ（データは消さない）。
// req3_dropped＝人が外した③の文（1行に1つ。読み直しで同じ文をまた足さないため）
// reqs_sorted_at＝M026 の分け方で読んだ（直した）日時。null は古い読み方のままの案件（park:case-reqs の対象を探すのに使う）
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cases', function (Blueprint $t) {
            $t->text('req3_dropped')->nullable();
            $t->dateTime('reqs_sorted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cases', fn (Blueprint $t) => $t->dropColumn(['req3_dropped', 'reqs_sorted_at']));
    }
};
