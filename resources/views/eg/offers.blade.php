@extends('layouts.app', ['title' => '案件', 'wide' => true])
@section('content')
<x-table :head="['ID', '案件', '相性', '合う点', '金額', '開始', '状態', 'やり取り', '']" :count="$list->count()" empty="まだ届いていません。">
@foreach($list as $o)@php $w = $why[$o->case_id]; $base = '/eg/offers/'.$o->case_id; @endphp
<tr data-case="{{ $o->case_id }}"><td><x-code :v="$o->case_code" /></td><td>{{ $o->title }}</td><td><x-score :n="$o->score" /></td><td><small>{{ $o->reasons }}</small></td><td>{{ $o->price_text ?: \App\Services\CaseMail::NO_PRICE }}</td><td>{{ fmt_date($o->start_date) }}</td>
<td>@if($o->case_status !== 'open' && $o->status !== 'applied')<span class="muted">募集終了</span>@else{{ badge('offerStatus', $o->status) }}@endif</td>
<td>@if($o->thread_unread)<a href="{{ url($base.'/question') }}"><b class="bad-text">未読 {{ $o->thread_unread }}</b></a>@elseif($o->thread_posts)<a href="{{ url($base.'/question') }}">あり</a>@else<span class="muted">—</span>@endif</td>
<td>
{{-- できないボタンは、押せない見た目にして理由を title に出す --}}
@if($w['apply'])<span class="btn small is-off" aria-disabled="true" title="{{ $w['apply'] }}">応募</span>@else<a class="btn small" href="{{ url($base.'/apply') }}">応募</a>@endif
<a class="btn small" href="{{ url($base.'/question') }}">問合@if($o->thread_unread)（未読 {{ $o->thread_unread }}）@endif</a>
@if($w['decline'])<span class="btn small is-off" aria-disabled="true" title="{{ $w['decline'] }}">見送</span>@else<a class="btn small" href="{{ url($base.'/decline') }}">見送</a>@endif
<a class="btn ghost small" href="{{ url('/cases/'.$o->case_id) }}">開く</a></td></tr>@endforeach
</x-table>
@endsection
