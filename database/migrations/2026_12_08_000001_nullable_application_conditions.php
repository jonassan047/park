<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 応募の条件の3つ（開始・金額・働き方）は、エンジニアに聞かないことがあるので null を許す（2026-12-08）。今のデータは変えない
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $t) {
            foreach (['start_ok', 'price_ok', 'style_ok'] as $c) $t->boolean($c)->nullable()->default(false)->change();
        });
    }

    public function down(): void
    {
        foreach (['start_ok', 'price_ok', 'style_ok'] as $c) DB::table('applications')->whereNull($c)->update([$c => false]);
        Schema::table('applications', function (Blueprint $t) {
            foreach (['start_ok', 'price_ok', 'style_ok'] as $c) $t->boolean($c)->default(false)->change();
        });
    }
};
