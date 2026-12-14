@php $u = auth()->user(); @endphp
@extends('layouts.app', ['title' => '業務報告：'.id_title($k->code, id_title($k->case_code, $k->title)), 'wide' => true, 'ttlBand' => '業務報告　'.id_title($k->code, id_title($k->case_code, $k->title))])
@section('content')
{{-- 業務報告（2026-12-14 TEZZO）：エンジニアは入力、担当者・管理者は閲覧。入力欄は縦を取らないよう横に並べる --}}
@if($canWrite)
<x-card title="業務報告">
<form method="post" action="{{ url('/contracts/'.$k->id.'/reports') }}">@csrf
<div class="grid3"><x-field label="種類" name="kind" type="select" :options="$kinds" value="monthly" required /><x-field label="対象日（期間の開始）" name="period_from" type="date" :value="now()->toDateString()" required /><x-field label="期間の終わり（あれば）" name="period_to" type="date" /></div>
<div class="grid2 report-body"><x-field label="業務内容" name="content" type="textarea" rows="6" required /><div><x-field label="感想" name="impression" type="textarea" rows="2" /><x-field label="気付いたことなど" name="trouble" type="textarea" rows="2" /></div></div>
<button class="btn">送る</button></form>
</x-card>
@endif
<x-card title="業務履歴">
<x-table :head="['種類', '対象', '業務内容', '送った日時', '']" :count="$list->count()" empty="業務報告はまだありません。">
@foreach($list as $w)<tr><td>{{ $kinds[$w->kind] ?? $w->kind }}</td><td>{{ fmt_date($w->period_from) }}@if($w->period_to)〜{{ fmt_date($w->period_to) }}@endif</td>
<td>{{ \Illuminate\Support\Str::limit(str_replace(["\r", "\n"], ' ', $w->content), 60) }}</td><td>{{ fmt_dt($w->created_at) }}</td>
<td><a class="btn small" href="{{ url('/contracts/'.$k->id.'/reports/'.$w->id) }}">開く</a></td></tr>@endforeach
</x-table>
</x-card>
<p class="backrow"><a class="btn ghost" href="{{ list_url('contracts') }}">契約の一覧に戻る</a></p>
@endsection
