<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.35.0 契約の一覧（SES の「エンジニア契約状況一覧」「実績一覧」と、管理者の同じ表）の読み方。金額の列は画面に出さない
class ContractBoard
{
    // チェック（契約期間中・契約終了）。はじめは両方入り
    public static function state(Request $r): array
    {
        $state = ['active', 'ended'];
        if ($r->query('f') === '1') $state = array_values(array_intersect($state, array_filter((array) $r->query('state', []), 'is_string')));
        return $state;
    }

    // $sesId：その企業の契約だけ（null は全社）。$engineerId：その人の契約だけ（null は全員）
    public static function rows(?int $sesId, array $state, ?int $engineerId): Collection
    {
        Workflow::closeDueContracts();
        return DB::table('contracts as k')->join('cases as c', 'c.id', '=', 'k.case_id')->join('engineers as e', 'e.id', '=', 'k.engineer_id')
            ->leftJoin('ses_companies as s', 's.id', '=', 'k.ses_id')
            ->when($sesId !== null, fn ($q) => $q->where('k.ses_id', $sesId))
            ->when($engineerId !== null, fn ($q) => $q->where('k.engineer_id', $engineerId))
            ->whereIn('k.status', $state)
            ->select('k.*', 'c.code as case_code', 'c.title', 'c.required_skills', 'e.code as eg_code', 'e.name as eg_name', 'e.ses_id as eg_ses_id', 's.code as ses_code', 's.name as ses_name')
            ->orderBy('k.status')->orderBy('c.code')->orderBy('e.code')->get();
    }
}
