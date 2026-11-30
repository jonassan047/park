@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])
@section('content')
{{-- 構成は TEZZO の 261130_上位調整.xlsx：案件の行の下に、自社のエンジニアの行を字下げで並べ、右に記録を新しい順に積む --}}
<div class="tablewrap"><table class="case-board upper-board">
<thead><tr><th>ID</th><th colspan="4">案件</th><th colspan="2">必須項目</th><th>案件始動日</th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
<tr class="upper-case" data-case="{{ $c->id }}"><td class="nw"><x-code :v="$c->code" /></td>
<td colspan="4"><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td>
<td colspan="2">{{ $c->skills }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
</tr>
@foreach($c->egs as $g)
@php
    // 記録の行の数だけ、エンジニアの欄を縦に結合する（記録が無い人は 1 行）
    $span = max(1, array_sum(array_map(fn ($r) => count($r['lines']), $g->records)));
    $records = $g->records ?: [null];
@endphp
@foreach($records as $ri => $rec)
@foreach($rec ? $rec['lines'] : [null] as $li => $line)
<tr class="upper-eg" data-eg="{{ $g->engineer_id }}">
@if($ri === 0 && $li === 0)
<td rowspan="{{ $span }}"></td>
<td colspan="2" rowspan="{{ $span }}" class="eg-cell"><x-code :v="$g->eg_code" />　@if($g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif
<div class="upper-app"><a href="{{ url('/applications/'.$g->app->id) }}"><x-code :v="$g->app->code" /></a> {{ badge('appStatus', $g->app->status) }}</div>
<div class="upper-ops">
<a class="btn small ghost" href="{{ url('/applications/'.$g->app->id) }}">応募を開く</a>
@if(in_array($g->app->status, \App\Http\Controllers\PipelineController::OPEN))<a class="btn small" href="{{ url('/applications/'.$g->app->id.'#interview') }}">面談依頼を記録</a>@endif
@if(in_array($g->app->status, ['interview', 'interviewed']) && !$g->contract)<a class="btn small" href="{{ url('/applications/'.$g->app->id.'#contract') }}">契約する</a>@endif
@foreach($g->ivs as $iv)<a class="btn small ghost" href="{{ url('/interviews/'.$iv->id) }}">開く（{{ \App\Services\UpperBoard::ivKind($iv) }}）</a>@endforeach
</div>
</td>
@endif
@if(!$rec)
<td colspan="5" class="muted">まだ記録はありません。</td>
@else
@if($li === 0)<td rowspan="{{ count($rec['lines']) }}" class="mid nw">{{ $rec['kind'] }}<br>{{ $rec['date'] }}</td>@endif
<td colspan="4">
@if($rec['link'])
{{ $line[0] }}　<a class="btn small" href="{{ url($rec['link']) }}">問合せ履歴</a>
@elseif($rec['contract'])
{{ $line[0] }}：<a href="{{ url('/contracts/'.$rec['contract']->id) }}"><x-code :v="$rec['contract']->code" /></a>　{{ fmt_date($rec['contract']->start_date) }}〜{{ fmt_date($rec['contract']->end_date) }}　{{ badge('contractStatus', $rec['contract']->status) }}
@else
@if($line[0] !== ''){{ $line[0] }}：@endif @if($line[1] instanceof \Illuminate\Support\HtmlString){{ $line[1] }}@else{!! nl2br(e($line[1])) !!}@endif
@endif
</td>
@endif
</tr>
@endforeach
@endforeach
@endforeach
@empty
<tr><td colspan="8" class="muted">プロバイダーが承認した（書類通過の）貴社のエンジニアの応募は、まだありません。</td></tr>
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
<li>面談の依頼が来たら［面談依頼を記録］で、タイトル・候補・主旨を残します。日程が決まったら、面談の［開く］で日時を入れます。</li>
<li>［契約する］で契約を記録すると、契約の一覧にも出ます。終わった契約も、ここと契約の一覧に残ります。</li>
<li>ほかの企業のエンジニアは出ません。</li>
</ul></details>
@endsection
