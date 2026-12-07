@php $u = auth()->user(); @endphp
@extends('layouts.app', ['title' => id_title($c->code, $c->title), 'wide' => true, 'ttlBand' => '案件票　'.id_title($c->code, $c->title)])
@section('content')
{{-- 案件票の［確認］（v0.40.0）：全項目を読むだけの画面。提案メールを送った案件は内容を直せないので、直す［編集］は出さない。
     受注 SES の担当者だけ、元の案件メールと「募集の状態」の変更が使える --}}
<x-card title="案件票">
@include('cases._card_case')
</x-card>
@if($canMail && trim((string) $c->raw_text) !== '')
<x-card title="元の案件メール"><pre class="mailbody">{{ $c->raw_text }}</pre></x-card>
@endif
@if($canEdit)
<x-card title="募集の状態">
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline">@csrf
<x-field label="募集の状態" name="status" type="select" :options="PARK_LABELS['caseStatus']" :value="$c->status" />
<button class="btn small">変える</button></form>
@if($sent)<p class="muted">提案メールを送った案件は、内容は直せません。募集の状態だけ変えられます。</p>@endif
</x-card>
@endif
<p class="backrow"><a class="btn ghost" href="{{ url('/cases/'.$c->id) }}">案件の画面へ戻る</a></p>
@endsection
