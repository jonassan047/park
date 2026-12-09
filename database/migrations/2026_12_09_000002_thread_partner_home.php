<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// v0.45.0 案件のやり取りの相手を、エンジニアの所属の会社にそろえる：受注 SES が相手だった1本は、所属の会社に付け替える。
// 元の相手は partner_before に残す（down で戻せる）。行・発言・未読は消さない。
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('case_threads', 'partner_before')) {
            Schema::table('case_threads', fn (Blueprint $t) => $t->unsignedBigInteger('partner_before')->nullable());
        }
        $rows = DB::table('case_threads as t')->join('cases as c', 'c.id', '=', 't.case_id')
            ->whereColumn('t.partner_ses_id', '!=', 't.ses_id') // 受注企業が後で変わった案件の行も付け替える
            ->get(['t.id', 't.partner_ses_id', 't.ses_id']);
        foreach ($rows as $r) {
            DB::table('case_threads')->where('id', $r->id)->update(['partner_before' => $r->partner_ses_id, 'partner_ses_id' => $r->ses_id]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('case_threads', 'partner_before')) {
            // 元の相手の企業が今は無いとき（外部キー違反になる行）は飛ばして戻す
            DB::table('case_threads')->whereNotNull('partner_before')->whereIn('partner_before', DB::table('ses_companies')->select('id'))
                ->update(['partner_ses_id' => DB::raw('partner_before')]);
            Schema::table('case_threads', fn (Blueprint $t) => $t->dropColumn('partner_before'));
        }
    }
};
