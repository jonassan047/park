@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])
@section('content')
{{-- 構成は TEZZO の 261201_上位調整.xlsx：案件の行（右端は空き）の下に、ID の列を空けて、エンジニアの ID・氏名を縦に結合し、右へ 状態｜日付｜見出し｜中身 を新しい順に積む。
     一覧にボタンは置かない。状態の文字＝その記録（面談・問合せ・契約）、EG-ID＝応募の画面（面談依頼の記録と、契約する） --}}
<div class="tablewrap"><table class="case-board upper-board">
<colgroup>@foreach([96, 108, 112, 118, 100, 84, 380, 100, 190] as $w)<col style="width:{{ round($w * 100 / 1288, 3) }}%">@endforeach</colgroup>
<thead><tr><th>ID</th><th colspan="4">案件</th><th colspan="2">必須項目</th><th>案件始動日</th><th class="blank"></th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
<tr class="upper-case" data-case="{{ $c->id }}"><td><x-code :v="$c->code" /></td>
<td colspan="4" class="cut" title="{{ $c->title }}"><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td>
<td colspan="2" class="cut" title="{{ $c->skills }}">{{ $c->skills }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : 'ー' }}</td><td class="blank"></td>
</tr>
{{-- 左の空き（ID の列）は、その案件のエンジニアの行ぜんぶを縦に結合する --}}
@php $caseSpan = $c->egs->sum(fn ($g) => max(1, array_sum(array_map(fn ($r) => count($r['lines']), $g->records)))); @endphp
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
@endphp
@foreach($records as $ri => $rec)
@foreach($rec ? $rec['lines'] : [null] as $li => $line)
<tr class="upper-eg {{ $li > 0 ? 'rec-next' : '' }} {{ $rec && $li < count($rec['lines']) - 1 ? 'rec-first' : '' }}" data-eg="{{ $g->engineer_id }}">
@if($firstEg && $ri === 0 && $li === 0)<td class="blank" rowspan="{{ $caseSpan }}"></td>@endif
@if($ri === 0 && $li === 0)
<td rowspan="{{ $span }}"><a class="apply-link" href="{{ $egLink }}" title="応募の画面（面談依頼の記録・契約）"><x-code :v="$g->eg_code" /></a></td>
<td rowspan="{{ $span }}">@if($g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif
@if($closed)<span class="upper-state">{{ lbl('appStatus', $g->app->status) }}</span>@endif</td>
@endif
@if(!$rec)
<td><a class="apply-link" href="{{ $egLink }}">{{ lbl('appStatus', $g->app->status) }}</a></td><td class="none">ー</td><td class="none">ー</td><td colspan="3" class="muted">まだ記録はありません。</td>
@else
@php
    // 状態の文字の行き先：面談はその面談、問合せはそのメール、契約はその契約
    $recUrl = $rec['link'] ? url($rec['link']) : ($rec['contract'] ? url('/contracts/'.$rec['contract']->id) : url('/interviews/'.$rec['id']));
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
@endforeach
@empty
<tr><td colspan="9" class="muted">プロバイダーが承認した（書類通過の）貴社のエンジニアの応募は、まだありません。</td></tr>
@endforelse
</tbody></table></div>
@if($board['pages'] > 1)
@php $link = fn ($n) => url('/ses/upper').'?page='.$n; @endphp
<nav class="pager">
@if($board['page'] > 1)<a href="{{ $link($board['page'] - 1) }}">← 前へ</a>@endif
@for($n = 1; $n <= $board['pages']; $n++)@if($n === $board['page'])<b>{{ $n }}</b>@else<a href="{{ $link($n) }}">{{ $n }}</a>@endif @endfor
@if($board['page'] < $board['pages'])<a href="{{ $link($board['page'] + 1) }}">次へ →</a>@endif
</nav>
@endif
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>プロバイダーが承認した（書類通過の）貴社のエンジニアの応募が出ます。面談の調整と、その履歴を残す画面です。</li>
<li>右の記録は新しい順です。日付が「ー」のものは、日程がまだ決まっていない依頼です。</li>
<li>面談の依頼が来たら、EG-ID を押して応募の画面を開き、タイトル・候補・主旨を残します。日程が決まったら、状態の文字（「一次面談依頼」など）を押して日時を入れます。</li>
<li>面談が済んだら、EG-ID を押して応募の画面で［契約する］を記録します。契約の一覧にも出ます。終わった契約も、ここと契約の一覧に残ります。</li>
<li>ほかの企業のエンジニアは出ません。</li>
</ul></details>
@endsection
