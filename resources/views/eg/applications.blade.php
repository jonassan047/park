@extends('layouts.app', ['title' => '上位調整', 'wide' => true])
@section('content')
@if($pager['total'])
<p class="muted">担当者が記録した面談の予定・結果・契約が、ここに出ます。</p>
@include('partials.eg-upper-sheet')
@include('partials.pager', ['pager' => $pager])
@else
<p class="empty">まだ応募はありません。</p>
@endif
@endsection
