@extends('layouts.app', ['title' => '見送：'.id_title($c->code, $c->title), 'ttlBand' => '見送　'.id_title($c->code, $c->title)])
@section('content')
@include('eg._offer-summary')
@if($why)
<x-card title="見送れません"><p>{{ $why }}</p><p><a class="btn ghost" href="{{ url('/cases/'.$c->id) }}">案件に戻る</a></p></x-card>
@else
<x-card title="見送る">@include('cases._eg_decline_form', ['from' => 'offers'])</x-card>
@endif
@endsection
