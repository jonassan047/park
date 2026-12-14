@extends('layouts.app', ['title' => '契約・業務', 'wide' => true])
@section('content')
{{-- 自分の契約の一覧（2026-12-14 TEZZO）。金額は出さない --}}
@if($list->count())
<x-table :head="['案件ID', '案件', '状態', '契約期間', '契約内容', '業務報告']" :count="$list->count()">
@foreach($list as $k)
@php $n = \App\Services\ContractFiles::listFor($k->id, (int) $k->ses_id)->count(); @endphp
<tr><td><x-code :v="$k->case_code" /></td><td>{{ $k->title }}</td><td>{{ badge('contractStatus', $k->status) }}</td>
<td>{{ fmt_date($k->start_date) }}〜{{ fmt_date($k->end_date) }}</td>
<td><a class="btn small" href="{{ url('/contracts/'.$k->id) }}">開く</a>@if($n) <small class="muted">契約書 {{ $n }} 件</small>@endif</td>
<td><a class="btn small" href="{{ url('/contracts/'.$k->id.'/reports') }}">開く</a></td></tr>
@endforeach
</x-table>
@else
<p class="empty">まだ契約はありません。</p>
@endif
@endsection
