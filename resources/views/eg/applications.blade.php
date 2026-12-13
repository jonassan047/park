@extends('layouts.app', ['title' => '上位調整', 'wide' => true])
@section('content')
@if($pager['total'])
{{-- v0.57.0 上に進んでいる面談（案件ごとに段階の帯とボタン。エンジニアの番の②は赤紫のボタン＋クリーム色）、下にすべての応募 --}}
@if($running->count())
<h2 class="section-head">進んでいる面談</h2>
@foreach($running as $a)
@php $reg = ($a->run_btn['cls'] ?? '') === 'reg'; @endphp
<div @class(['running', 'running-eg', 'adjust' => $reg])>
<div class="running-head">
<p class="running-name"><x-code :v="$a->code" />　<x-code :v="$a->case_code" />　{{ $a->title }}</p>
@if($a->run_btn)<a class="btn {{ $a->run_btn['cls'] }}" href="{{ url($a->run_btn['url']) }}">{{ $a->run_btn['btn'] }}</a>@endif
</div>
@include('partials.upper-steps', ['p' => $a->progress, 'forEg' => true, 'compact' => true])
</div>
@endforeach
@else
<p class="muted">いま、進んでいる面談はありません。</p>
@endif

<h2 class="section-head">すべての応募</h2>
<p class="muted">担当者が記録した面談の予定・結果・契約が、ここに出ます。</p>
@include('partials.eg-upper-sheet')
@include('partials.pager', ['pager' => $pager])
@else
<p class="empty">まだ応募はありません。</p>
@endif
@endsection
