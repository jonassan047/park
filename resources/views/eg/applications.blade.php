@extends('layouts.app', ['title' => '上位調整', 'wide' => true])
@section('content')
@if($pager['total'])
{{-- v0.55.0 上に「回答・確認が必要な面談」、次に進んでいる面談の段階の帯、下にすべての応募 --}}
<x-card title="回答・確認が必要な面談（{{ $turns->count() }}件）" class="turn-card">
@if($turns->isEmpty())
<p class="muted">いま、回答・確認が必要な面談はありません。</p>
@else
<div class="tablewrap"><table class="my-turn">
<thead><tr><th>応募</th><th>案件</th><th>やること</th><th></th></tr></thead>
<tbody>
@foreach($turns as $a)
<tr><td><x-code :v="$a->code" /></td><td><x-code :v="$a->case_code" />　{{ $a->title }}</td><td class="do">{{ $a->my_turn['do'] }}</td>
<td class="go"><a class="btn" href="{{ url($a->my_turn['url']) }}">{{ $a->my_turn['btn'] }}</a></td></tr>
@endforeach
</tbody></table></div>
@endif
</x-card>

@if($running->count())
<h2 class="section-head">進んでいる面談</h2>
@foreach($running as $a)
<div class="running">
<p class="running-name"><x-code :v="$a->code" />　<x-code :v="$a->case_code" />　{{ $a->title }}</p>
@include('partials.upper-steps', ['p' => $a->progress, 'forEg' => true, 'compact' => true])
</div>
@endforeach
@endif

<h2 class="section-head">すべての応募</h2>
<p class="muted">担当者が記録した面談の予定・結果・契約が、ここに出ます。</p>
@include('partials.eg-upper-sheet')
@include('partials.pager', ['pager' => $pager])
@else
<p class="empty">まだ応募はありません。</p>
@endif
@endsection
