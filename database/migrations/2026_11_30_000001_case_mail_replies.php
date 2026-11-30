<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 案内メールの返事の履歴（2026-11-30 v0.27.0）。今ある返事を1件ずつ写す（案内メールは消さない・書き換えない）。
// 外部キーは付けない（provider_mails と同じく、記録を残すため）。
// 途中で止まって流し直しても同じ結果になるように、表があれば作らず、写す前に表を空にする
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('case_mail_replies')) {
            Schema::create('case_mail_replies', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('case_id')->index();
                $t->unsignedBigInteger('engineer_id')->index();
                $t->unsignedBigInteger('ses_id')->nullable()->index(); // どの企業のやり取りか（分からないものは空）
                $t->unsignedBigInteger('case_mail_id')->nullable();
                $t->string('reply', 12);                 // interested／question／declined／none
                $t->text('note')->nullable();
                $t->string('via', 10)->nullable();       // ses 担当者が記録／app・link 本人
                $t->unsignedBigInteger('user_id')->nullable();
                $t->dateTime('created_at');
            });
        }
        DB::table('case_mail_replies')->delete();
        // 案件×エンジニアごとに、返事のある新しい1通を写す（あとでアプリのコードが変わっても同じに流れるように、ここに直接書く）
        $ids = DB::table('case_mails')->where('reply', '!=', 'none')->groupBy('case_id', 'engineer_id')->selectRaw('max(id) as id')->pluck('id');
        foreach ($ids->chunk(200) as $chunk) {
            foreach (DB::table('case_mails')->whereIn('id', $chunk->all())->orderBy('id')->get() as $m) {
                $at = $m->replied_at ?: $m->sent_at;
                // どの企業のやり取りか：自社で送った案内は送った企業。ほかは今の所属（返事のあとに所属が変わった記録があれば、分からないので空＝どの画面にも出さない）
                if ($m->route === 'own' && $m->ses_id) $sesId = $m->ses_id;
                else $sesId = DB::table('audit_log')->where('action', 'engineer-move')->where('detail', 'like', '%エンジニア #'.$m->engineer_id.'：%')->where('at', '>=', $at)->exists()
                    ? null : DB::table('engineers')->where('id', $m->engineer_id)->value('ses_id');
                DB::table('case_mail_replies')->insert(['case_id' => $m->case_id, 'engineer_id' => $m->engineer_id, 'ses_id' => $sesId, 'case_mail_id' => $m->id,
                    'reply' => $m->reply, 'note' => $m->reply_note, 'via' => $m->reply_via, 'user_id' => null, 'created_at' => $at]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('case_mail_replies');
    }
};
