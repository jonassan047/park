@extends('layouts.app', ['title' => '応募：'.id_title($c->code, $c->title), 'ttlBand' => '応募　'.id_title($c->code, $c->title)])
@section('content')
@include('eg._offer-summary')
@if($why)
<x-card title="応募できません"><p>{{ $why }}</p><p><a class="btn ghost" href="{{ url('/cases/'.$c->id) }}">案件に戻る</a></p></x-card>
@else
<x-card title="応募する">@include('cases._eg_apply_form', ['from' => 'offers'])</x-card>
@endif
@endsection
