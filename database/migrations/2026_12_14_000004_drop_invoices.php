<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// v0.62.1 請求書の機能を削除したので、invoices 表を消す（2026-12-14 TEZZO）。成功報酬の率の設定も消す
return new class extends Migration {
    public function up(): void
    {
        Schema::dropIfExists('invoices');
        DB::table('id_counters')->where('kind', 'IV')->delete();
        DB::table('settings')->whereIn('key', ['fee_initial_rate', 'fee_monthly_rate', 'monthly_from', 'tax_rate'])->delete();
    }

    public function down(): void
    {
    }
};
