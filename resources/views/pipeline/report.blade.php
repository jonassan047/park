@extends('layouts.app', ['title' => '業務報告：'.id_title($k->code, id_title($k->case_code, $k->title)), 'wide' => true, 'ttlBand' => '業務報告　'.id_title($k->code, id_title($k->case_code, $k->title))])
@section('content')
<x-card title="業務報告"><dl class="dl">
<dt>種類</dt><dd>{{ $kinds[$w->kind] ?? $w->kind }}</dd>
<dt>対象</dt><dd>{{ fmt_date($w->period_from) }}@if($w->period_to)〜{{ fmt_date($w->period_to) }}@endif</dd>
<dt>業務内容</dt><dd>{!! nl2br(e($w->content)) !!}</dd>
<dt>感想</dt><dd>{!! nl2br(e($w->impression)) ?: '—' !!}</dd>
<dt>気付いたことなど</dt><dd>{!! nl2br(e($w->trouble)) ?: '—' !!}</dd>
<dt>送った日時</dt><dd>{{ fmt_dt($w->created_at) }}</dd>
</dl></x-card>
<p class="backrow"><a class="btn ghost" href="{{ url('/contracts/'.$k->id.'/reports') }}">業務報告に戻る</a></p>
@endsection
