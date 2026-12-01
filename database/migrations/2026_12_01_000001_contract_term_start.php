<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 契約に「今の契約期間の始め」を足す（v0.31.0 エンジニア契約状況一覧）。空の契約は、画面で計算して出す
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $t) {
            $t->date('term_start')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contracts', fn (Blueprint $t) => $t->dropColumn('term_start'));
    }
};
