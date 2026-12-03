<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// v0.38.0 担当者の ID の接頭辞を ST- から CH-（CHARGE）に変える（2026-12-03 TEZZO）。番号の部分は同じ。
// 付いている ST- の行だけを付け替える（CH- の行は触らない＝何度流しても同じ）。id_counters は触らない（kind は T のまま）。
// 送信済みのメール・お知らせ・記録の文に残る ST- は、そのまま（ID で探すときは ST- も受ける。Ids::OLD_PREFIX）。
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('ST', 'CH');
    }

    public function down(): void
    {
        $this->rename('CH', 'ST');
    }

    private function rename(string $from, string $to): void
    {
        $rows = DB::table('users')->where('staff_code', 'like', $from.'-%')->get(['id', 'staff_code']);
        foreach ($rows as $row) {
            DB::table('users')->where('id', $row->id)->update(['staff_code' => $to.'-'.substr((string) $row->staff_code, strlen($from) + 1)]);
        }
    }
};
