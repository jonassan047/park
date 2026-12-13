<?php

use App\Services\Ids;
use App\Services\Notifier;
use App\Services\UpperFlow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// v0.56.0 「担当者がエンジニアに日程を聞く」段（pv_offered）を、エンジニアの回答待ち（eg_asked）にまとめる。
// プロバイダーが日程を送った時点で、担当者にもエンジニアにも同時に届いている（担当者が聞く操作は無い）。
//  ・見送り・取り下げ済みの応募の行は、開いたまま残さず canceled にする
//  ・それ以外は eg_asked に移し、エンジニアにお知らせ（ベルだけ。メールは送らない）で回答をお願いする
//  ・担当者には新しく何も送らない（依頼のときに届いている）。データは消さない
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('interviews')->where('stage', 'pv_offered')->get();
        foreach ($rows as $iv) {
            $app = DB::table('applications')->find($iv->application_id);
            if (!$app || in_array($app->status, ['rejected', 'withdrawn'], true)) {
                DB::table('interviews')->where('id', $iv->id)->update(['stage' => 'canceled']);
                continue;
            }
            $upd = [
                'stage' => 'eg_asked',
                'asked_at' => $iv->asked_at ?: ($iv->created_at ?: now()->format('Y-m-d H:i:s')),
                'asked_by' => null,
                'eg_answered_at' => null,
            ];
            // 同席の希望が空の行は、担当者が③で選ぶ。staff_attend が 1 のままだと、聞く候補が0件になりうるので空にする
            if (empty($iv->attend_req)) $upd['staff_attend'] = null;
            DB::table('interviews')->where('id', $iv->id)->update($upd);

            $case = DB::table('cases')->find($app->case_id);
            if (!$case) continue;
            // エンジニアには、プロバイダーの名前を消し、場所・URL は出さない（候補だけ）
            $fresh = DB::table('interviews')->find($iv->id);
            $list = UpperFlow::askedSlots($fresh)->map(fn ($s, $i) => ($i + 1).'. '.UpperFlow::slotText($s))->implode("\n");
            $body = UpperFlow::scrubForHome("■面談の候補：\n".$list, $case)."\n\nご都合を回答してください。";
            $title = '面談の依頼が来ました：'.$case->title.'（'.(int) $iv->round.'次）'.Ids::tag($app->code);
            Notifier::toEg((int) $app->engineer_id, $title, $body, "/eg/interviews/{$iv->id}/answer", false, 'upper-flow');
        }
    }

    // 戻さない（担当者が聞く段は、もう無い）
    public function down(): void
    {
    }
};
