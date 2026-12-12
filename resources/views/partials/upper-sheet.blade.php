{{-- 「上位調整一覧」の表（SES と管理者で共用）。$board。$asAdmin は管理者の表（氏名の下に SES企業を出す） --}}
<div class="tablewrap"><table class="case-board upper-board">
<colgroup>@foreach([96, 108, 112, 118, 100, 84, 380, 100, 190] as $w)<col style="width:{{ round($w * 100 / 1288, 3) }}%">@endforeach</colgroup>
<thead><tr><th>ID</th><th colspan="4">案件</th><th colspan="2">必須項目</th><th>案件始動日</th><th class="blank"></th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
<tr class="upper-case" data-case="{{ $c->id }}"><td><x-code :v="$c->code" /></td>
<td colspan="4" class="cut" title="{{ $c->title }}"><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td>
{{-- v0.52.0 必須を ①②③・尚可に分けた件数。くわしくは案件票（エンジニアの行の「必須への対応」に、その人の分） --}}
<td colspan="2" class="cut" title="{{ $c->skills }}">{{ $c->req_summary }}　<a href="{{ url('/cases/'.$c->id) }}">案件票</a></td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : 'ー' }}</td><td class="blank"></td>
</tr>
{{-- 左の空き（ID の列）は、その案件のエンジニアの行ぜんぶを縦に結合する --}}
{{-- 「必須への対応」の行がある人は、その分の1行も数える --}}
@php $caseSpan = $c->egs->sum(fn ($g) => max(1, array_sum(array_map(fn ($r) => count($r['lines']), $g->records))) + ($g->req_view ? 1 : 0)); @endphp
@foreach($c->egs as $g)
@php
    // 記録の行の数だけ、エンジニアの欄を縦に結合する（記録が無い人は 1 行）
    $span = max(1, array_sum(array_map(fn ($r) => count($r['lines']), $g->records)));
    $records = $g->records ?: [null];
    $firstEg = $loop->first;
    $closed = in_array($g->app->status, ['rejected', 'withdrawn']);
    // EG-ID の行き先：応募の画面の、いま記録する欄（契約する／面談依頼）
    $canContract = in_array($g->app->status, ['interview', 'interviewed']) && !$g->contract;
    $open = in_array($g->app->status, \App\Http\Controllers\PipelineController::OPEN);
    $egLink = url('/applications/'.$g->app->id.($canContract ? '#contract' : ($open ? '#interview' : '')));
    // v0.44.0 グループのエンジニア（他社）は、応募・面談の画面を開けないので、上位調整の画面へ
    $upperUrl = url('/applications/'.$g->app->id.'/upper');
    if ($g->partner) $egLink = $upperUrl;
@endphp
@foreach($records as $ri => $rec)
@foreach($rec ? $rec['lines'] : [null] as $li => $line)
<tr class="upper-eg {{ $li > 0 ? 'rec-next' : '' }} {{ $rec && $li < count($rec['lines']) - 1 ? 'rec-first' : '' }}" data-eg="{{ $g->engineer_id }}">
@if($firstEg && $ri === 0 && $li === 0)<td class="blank" rowspan="{{ $caseSpan }}"></td>@endif
@if($ri === 0 && $li === 0)
<td rowspan="{{ $span }}"><a class="apply-link" href="{{ $egLink }}" title="応募の画面（面談依頼の記録・契約）"><x-code :v="$g->partner ? $g->app->code : $g->eg_code" /></a></td>
<td rowspan="{{ $span }}">@if($asAdmin || $g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif
@if($closed)<span class="upper-state">{{ lbl('appStatus', $g->app->status) }}</span>@endif
@if($asAdmin)<span class="upper-state"><x-code :v="$g->ses_code" />　{{ $g->ses_name }}</span>@endif
@if($g->stage)<span class="upper-state">{{ badge('ivStage', $g->stage) }}</span>@endif
{{-- 段階の札「決定（エンジニアへ未連絡）」と同じ文は、重ねて出さない --}}
@foreach($g->flags as $flag)@continue($g->stage === 'confirmed' && $flag === \App\Services\UpperFlow::FLAG_NOTIFY)<span class="upper-state bad-text">{{ $flag }}</span>@endforeach
<span class="upper-state"><a class="apply-link" href="{{ $upperUrl }}">上位調整を開く</a></span></td>
@endif
@if(!$rec)
<td><a class="apply-link" href="{{ $egLink }}">{{ lbl('appStatus', $g->app->status) }}</a></td><td class="none">ー</td><td class="none">ー</td><td colspan="3" class="muted">まだ記録はありません。</td>
@else
@php
    // 状態の文字の行き先：面談はその面談、問合せはそのメール、契約はその契約
    $recUrl = $rec['link'] ? url($rec['link']) : ($rec['contract'] ? url('/contracts/'.$rec['contract']->id) : ($g->partner ? $upperUrl : url('/interviews/'.$rec['id'])));
@endphp
@if($li === 0)
<td rowspan="{{ count($rec['lines']) }}"><a class="apply-link" href="{{ $recUrl }}">{{ $rec['kind'] }}</a></td>
<td rowspan="{{ count($rec['lines']) }}" class="date">{{ $rec['date'] }}</td>
@endif
@if($rec['link'])
<td class="none">ー</td><td colspan="3" class="value"><a class="apply-link" href="{{ $recUrl }}">問合せ履歴</a></td>
@elseif($rec['contract'])
<td class="label">{{ $line[0] }}</td><td colspan="3" class="value"><a class="apply-link" href="{{ $recUrl }}"><x-code :v="$rec['contract']->code" /></a>　{{ fmt_date($rec['contract']->start_date) }}〜{{ fmt_date($rec['contract']->end_date) }}　{{ badge('contractStatus', $rec['contract']->status) }}</td>
@else
<td class="label">{{ $line[0] }}</td><td colspan="3" class="value">@if($line[1] instanceof \Illuminate\Support\HtmlString){{ $line[1] }}@else{!! nl2br(e($line[1])) !!}@endif</td>
@endif
@endif
</tr>
@endforeach
@endforeach
@if($g->req_view)
<tr class="upper-reqs" data-eg="{{ $g->engineer_id }}"><td colspan="8">
<details><summary>必須への対応（{{ $g->answered ? '応募の答えから' : 'まだ応募の答えはありません' }}）</summary>
@include('partials.upper-reqs', ['v' => $g->req_view, 'text' => $g->req_text])
</details></td></tr>
@endif
@endforeach
@empty
<tr><td colspan="9" class="muted">プロバイダーが承認した（書類通過の）{{ $asAdmin ? '' : '貴社の' }}エンジニアの応募は、まだありません。</td></tr>
@endforelse
</tbody></table></div>
