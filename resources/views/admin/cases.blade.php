@extends('layouts.app', ['title' => '案件', 'wide' => true])
@section('content')
<p class="tabs">@foreach(PARK_LABELS['caseStatus'] + ['all' => 'すべて'] as $k => $v)<a href="?status={{ $k }}" class="{{ $k === $st ? 'on' : '' }}">{{ $v }}</a>@endforeach
<a class="btn small reg" href="{{ url('/cases/new') }}">案件を登録</a></p>
<x-table :head="['ID', '案件', '受注 SES', '金額', '必須', '開始', '配信', '応募', '状態', '']" :count="$list->count()">
@foreach($list as $c)<tr><td><x-code :v="$c->code" /></td><td>{{ $c->title }}</td><td>{{ $c->ses_name ?: '管理者' }}</td><td>{{ man($c->price) }}</td><td><small>{{ implode('、', skill_items($c->required_skills)) }}</small></td>
<td>{{ fmt_date($c->start_date) }}</td><td>{{ $c->offers }}</td><td>{{ $c->apps }}</td><td>{{ badge('caseStatus', $c->status) }}</td><td><a class="btn small" href="{{ url('/cases/'.$c->id) }}">開く</a></td></tr>@endforeach
</x-table>
@endsection
