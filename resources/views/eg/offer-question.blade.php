@extends('layouts.app', ['title' => '問合：'.id_title($c->code, $c->title), 'ttlBand' => '問合　'.id_title($c->code, $c->title)])
@section('content')
@include('eg._offer-summary')
<x-card title="担当者とのやり取り" id="thread">
<p class="muted">書いたやり取りは、ここと案件の画面に残ります。</p>
@include('partials.case-thread', ['threads' => $threads, 'e' => $e, 'why' => $why, 'action' => '/cases/'.$c->id.'/threads/'.$e->id, 'from' => 'offers'])
</x-card>
@endsection
