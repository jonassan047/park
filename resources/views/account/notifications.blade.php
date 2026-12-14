@extends('layouts.app', ['title' => '通知'])
@section('content')
{{-- 既読にしたお知らせは消える（2026-12-14 TEZZO）。1件ずつ（チェック）も、まとめても既読にできる --}}
@if($list->count())
<form method="post" action="{{ url('/notifications/read') }}" class="notice-form">@csrf
<p class="toolbar"><button class="btn small" onclick="return confirm('チェックしたお知らせを既読にします。既読にしたお知らせは消えます。よろしいですか？')">チェックしたものを既読にする</button>
<button class="btn ghost small" formaction="{{ url('/notifications/read-all') }}" onclick="return confirm('すべてのお知らせ（{{ $list->count() }} 件）を既読にします。既読にしたお知らせは消えて、元に戻せません。よろしいですか？')">すべてを既読にする</button></p>
<x-table :head="['既読', '日時', '内容']" :count="$list->count()" empty="通知はありません。">
@foreach($list as $n)<tr><td><input type="checkbox" name="ids[]" value="{{ $n->id }}" aria-label="既読にする"></td><td>{{ fmt_dt($n->created_at) }}</td>
@php [$nCode, $nKw, $nRest] = notice_head((string) $n->title); @endphp<td><a href="{{ url('/notifications/'.$n->id) }}"><b>@if($nCode)<x-code :v="$nCode" />　@endif @if($nKw)<span class="notice-kw">{{ $nKw }}</span>@endif{{ $nRest }}</b></a><div class="muted clamp">{{ $n->body }}</div></td></tr>@endforeach
</x-table>
</form>
@else
<p class="empty">通知はありません。</p>
@endif
@endsection
