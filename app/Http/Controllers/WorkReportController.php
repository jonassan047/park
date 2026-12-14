<?php

namespace App\Http\Controllers;

use App\Services\Ids;
use App\Services\Notifier as N;
use App\Support\Perms;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// v0.58.0 業務報告（契約ごと）。エンジニアが書き、契約の企業の担当者・管理者が読む。見える範囲は契約と同じ（Perms::app）
class WorkReportController extends Controller
{
    const KINDS = ['monthly' => '月次', 'weekly' => '週次', 'daily' => '日次', 'adhoc' => '不定期'];

    private function contract(Request $r, int $id): object
    {
        $k = DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->join('engineers as e', 'e.id', '=', 'k.engineer_id')
            ->join('ses_companies as s', 's.id', '=', 'k.ses_id')->where('k.id', $id)
            ->select('k.*', 'c.title', 'c.code as case_code', 'e.name as eg_name', 'e.code as eg_code', 's.name as ses_name', 's.code as ses_code')->first();
        abort_unless($k, 404);
        abort_unless(Perms::app($r->user(), $k), 403);
        return $k;
    }

    public function index(Request $r, int $id)
    {
        $k = $this->contract($r, $id);
        $list = DB::table('work_reports')->where('contract_id', $id)->orderByDesc('period_from')->orderByDesc('id')->get();
        return view('pipeline.reports', ['k' => $k, 'list' => $list, 'kinds' => self::KINDS, 'canWrite' => $r->user()->role === 'eg']);
    }

    public function show(Request $r, int $id, int $rid)
    {
        $k = $this->contract($r, $id);
        $w = DB::table('work_reports')->where('contract_id', $id)->where('id', $rid)->first();
        abort_unless($w, 404);
        return view('pipeline.report', ['k' => $k, 'w' => $w, 'kinds' => self::KINDS]);
    }

    public function store(Request $r, int $id)
    {
        $k = $this->contract($r, $id);
        abort_unless($r->user()->role === 'eg', 403);
        $v = $r->validate([
            'kind' => 'required|in:'.implode(',', array_keys(self::KINDS)),
            'period_from' => 'required|date',
            'period_to' => 'nullable|date|after_or_equal:period_from',
            'content' => 'required|string|max:5000',
            'impression' => 'nullable|string|max:3000',
            'trouble' => 'nullable|string|max:3000',
        ], [], ['kind' => '種類', 'period_from' => '対象日（期間の開始）', 'period_to' => '期間の終わり', 'content' => '業務内容', 'impression' => '感想', 'trouble' => '気付いたことなど']);
        DB::table('work_reports')->insert([
            'contract_id' => $id, 'engineer_id' => $k->engineer_id, 'kind' => $v['kind'], 'period_from' => $v['period_from'], 'period_to' => $v['period_to'] ?? null,
            'content' => trim($v['content']), 'impression' => str_in($v['impression'] ?? null), 'trouble' => str_in($v['trouble'] ?? null), 'created_at' => now_str(),
        ]);
        // 契約の企業の担当者のベルに知らせる（気付いたことが書かれていれば管理者にも）
        $title = '業務報告が届きました'.Ids::tag($k->code);
        $body = "{$k->eg_name} さん（{$k->title}）の".self::KINDS[$v['kind']].'の業務報告です。';
        N::toSes($k->ses_id, $title, $body, "/contracts/$id/reports", true);
        if (str_in($v['trouble'] ?? null)) N::toAdmins('業務報告：気付いたことが書かれています'.Ids::tag($k->code), $body, "/contracts/$id/reports", true, 'followup', null);
        N::audit($r->user()->id, 'work-report', "#{$id}");
        return $this->go("/contracts/$id/reports", '業務報告を送りました。');
    }
}
