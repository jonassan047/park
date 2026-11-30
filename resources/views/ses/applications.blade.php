@extends('layouts.app', ['title' => 'エンジニア応募状況一覧', 'wide' => true])
@section('content')
{{-- 見た目は TEZZO の 261130_EG選考.xlsx（シート「EG応募選定」）のとおり：案件の行の下に、自社のエンジニアの行を字下げで並べる。操作と中身は、状態の文字を押して開く詳細画面（ses.application） --}}
<form method="get" action="{{ url('/ses/applications') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['progress' => '進捗案件', 'ended' => '終了案件'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
<noscript><button class="btn small">表示</button></noscript>
</form>
<div class="tablewrap"><table class="apply-sheet">
<colgroup>@foreach([110, 120, 120, 120, 110, 330, 105, 105, 105, 46, 46, 46, 46] as $w)<col style="width:{{ round($w * 100 / 1409, 3) }}%">@endforeach</colgroup>
<thead><tr><th>ID</th><th colspan="4">案件</th><th>必須項目</th><th>案件受信日</th><th>返信期日</th><th>案件始動日</th><th>提案</th><th>検討</th><th>見送</th><th>応募</th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
@php $skills = implode('、', skill_items($c->required_skills)); @endphp
<tr class="apply-case" data-case="{{ $c->id }}"><td><x-code :v="$c->code" /></td>
<td colspan="4" title="{{ $c->title }}"><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td>
<td title="{{ $skills }}">{{ $skills }}</td>
<td class="date">{{ $c->created_at ? fmt_date($c->created_at) : '' }}</td>
<td class="date">{{ $c->deadline ? fmt_date($c->deadline) : '' }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
@foreach([$c->n_total, $c->n_review, $c->n_skip, $c->n_applied] as $n)<td class="num">{{ $n }}</td>@endforeach
</tr>
@foreach($c->egs as $g)
@php $detail = url(\App\Services\ApplyBoard::detailUrl((int) $c->id, $g->engineer_id, $q)); @endphp
<tr class="apply-eg" data-eg="{{ $g->engineer_id }}"><td class="blank"></td><td class="blank"></td>
<td><x-code :v="$g->eg_code" /></td>
<td title="{{ $g->eg_name }}">@if($g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif</td>
<td><a class="apply-link" href="{{ $detail }}">{{ \App\Services\ApplyBoard::LABELS[$g->state] }}</a></td>
<td>@if($g->show_history)<a class="apply-link" href="{{ $detail }}#history">問合せ履歴</a>@endif</td>
@for($i = 0; $i < 7; $i++)<td class="blank"></td>@endfor
</tr>
@endforeach
@empty
<tr><td colspan="13" class="muted">貴社のエンジニアの返事・応募がある案件は、まだありません。</td></tr>
@endforelse
</tbody></table></div>
@if($board['pages'] > 1)
@php $base = $filtered ? ['f' => 1, 'state' => $state] : []; $link = fn ($n) => url('/ses/applications').'?'.http_build_query($base + ['page' => $n]); @endphp
<nav class="pager">
@if($board['page'] > 1)<a href="{{ $link($board['page'] - 1) }}">← 前へ</a>@endif
@for($n = 1; $n <= $board['pages']; $n++)@if($n === $board['page'])<b>{{ $n }}</b>@else<a href="{{ $link($n) }}">{{ $n }}</a>@endif @endfor
@if($board['page'] < $board['pages'])<a href="{{ $link($board['page'] + 1) }}">次へ →</a>@endif
</nav>
@endif
<p class="apply-count">全{{ $board['total'] }}件（10件ずつ）</p>
@endsection
