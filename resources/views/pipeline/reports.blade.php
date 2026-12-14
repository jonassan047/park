@php $u = auth()->user(); @endphp
@extends('layouts.app', ['title' => '業務報告：'.id_title($k->code, id_title($k->case_code, $k->title)), 'wide' => true, 'ttlBand' => '業務報告　'.id_title($k->code, id_title($k->case_code, $k->title))])
@section('content')
{{-- 業務報告（2026-12-14 TEZZO）：エンジニアは入力、担当者・管理者は閲覧。月次・週次・日次・不定期 --}}
<div class="cols"><div>
<x-card title="契約"><dl class="dl">
<dt>ID</dt><dd><x-code :v="$k->code" /></dd>
<dt>案件</dt><dd><x-code :v="$k->case_code" />　{{ $k->title }}</dd>
<dt>エンジニア</dt><dd><x-code :v="$k->eg_code" />　{{ $k->eg_name }}</dd>
<dt>期間</dt><dd>{{ fmt_date($k->start_date) }}〜{{ fmt_date($k->end_date) }}</dd>
</dl><p><a class="btn small" href="{{ url('/contracts/'.$k->id) }}">契約内容を開く</a></p></x-card>
</div><div>
@if($canWrite)
<x-card title="業務報告を書く">
<form method="post" action="{{ url('/contracts/'.$k->id.'/reports') }}" class="narrow">@csrf
<x-field label="種類" name="kind" type="select" :options="$kinds" value="monthly" required />
<div class="grid2"><x-field label="対象日（期間の開始）" name="period_from" type="date" :value="now()->toDateString()" required /><x-field label="期間の終わり（あれば）" name="period_to" type="date" /></div>
<x-field label="業務内容" name="content" type="textarea" rows="5" required />
<x-field label="感想" name="impression" type="textarea" rows="3" />
<x-field label="困りごと（あれば）" name="trouble" type="textarea" rows="3" hint="困りごとを書くと、管理者にも知らせます。" />
<button class="btn">送る</button></form>
</x-card>
@else
<x-card title="業務報告"><p class="muted">エンジニアが書いた業務報告が、新しい順に並びます。届いたときは、ベルでお知らせします。</p></x-card>
@endif
</div></div>
<x-card title="これまでの業務報告">
<x-table :head="['種類', '対象', '業務内容', '感想', '困りごと', '送った日時']" :count="$list->count()" empty="業務報告はまだありません。">
@foreach($list as $w)<tr><td>{{ $kinds[$w->kind] ?? $w->kind }}</td><td>{{ fmt_date($w->period_from) }}@if($w->period_to)〜{{ fmt_date($w->period_to) }}@endif</td>
<td>{!! nl2br(e($w->content)) !!}</td><td>{!! nl2br(e($w->impression)) ?: '—' !!}</td><td>{!! nl2br(e($w->trouble)) ?: '—' !!}</td><td>{{ fmt_dt($w->created_at) }}</td></tr>@endforeach
</x-table>
</x-card>
<p class="backrow"><a class="btn ghost" href="{{ list_url('contracts') }}">契約の一覧に戻る</a></p>
@endsection
