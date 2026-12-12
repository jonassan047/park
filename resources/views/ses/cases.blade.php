@extends('layouts.app', ['title' => '案件', 'wide' => true])
@section('content')
<p class="tabs"><a href="?" class="{{ $mine ? '' : 'on' }}">進行中</a><a href="?mine=1" class="{{ $mine ? 'on' : '' }}">自社登録案件</a>
<a class="btn reg" href="{{ url('/cases/new') }}">案件を登録</a></p>
<p class="muted">プロバイダーから受けた案件を登録すると、合うエンジニアを選べます。「進行中」には、自社の案件と、他社から紹介の依頼が届いた案件が出ます。</p>
<x-table :head="['ID', '案件', '担当者', 'プロバイダー', '必須', '案件受信日', '返信期日', '案件始動日', '状態', '']" :count="$list->count()">
@foreach($list as $c)<tr><td><x-code :v="$c->code" /></td><td>{{ $c->title }}</td><td class="nw">{{ $c->staff_name }}</td><td class="nw">{{ $c->provider_name }}</td><td>{{ implode('、', skill_items($c->required_skills)) }}</td><td class="nw">{{ $c->created_at ? fmt_date($c->created_at) : '' }}</td><td class="nw">{{ $c->deadline ? fmt_date($c->deadline) : '' }}</td><td class="nw">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
<td>{{ case_badge($c) }}</td><td><a class="btn small" href="{{ url('/cases/'.$c->id) }}">開く</a></td></tr>@endforeach
</x-table>
@endsection
