@extends('layouts.app', ['title' => '案件', 'wide' => true])
@section('content')
{{-- 管理者は案件を見るだけ（登録・編集は SES の担当者） --}}
<p class="tabs">@foreach(PARK_LABELS['caseStatus'] + ['all' => 'すべて'] as $k => $v)<a href="?{{ http_build_query(['status' => $k] + ($ses !== null ? ['ses' => $ses] : [])) }}" class="{{ $k === $st ? 'on' : '' }}">{{ $v }}</a>@endforeach</p>
<form method="get" action="{{ url('/admin/cases') }}" class="board-filter apply-filter"><input type="hidden" name="status" value="{{ $st }}">
<label>受注SES <select name="ses" onchange="this.form.submit()"><option value="">すべて</option>@foreach($sesOptions as $id => $t)<option value="{{ $id }}" @selected((string) $ses === (string) $id)>{{ $t }}</option>@endforeach<option value="none" @selected($ses === 'none')>受注SES 未設定</option></select></label>
<noscript><button class="btn small">表示</button></noscript>
</form>
<x-table :head="['ID', '案件', '受注SES', '受注担当者', '金額', '必須', '開始', '配信', '応募', '状態', '']" :count="$list->count()">
@foreach($list as $c)<tr><td><x-code :v="$c->code" /></td><td><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td><td>@if($c->source_ses_id)<x-code :v="$c->ses_code" />　{{ $c->ses_name }}@else<span class="muted">未設定</span>@endif</td><td>@if($c->reg_name)<x-code :v="$c->reg_code" />　{{ $c->reg_name }}@else<span class="muted">—</span>@endif</td><td>{{ man($c->price) }}</td><td><small>{{ implode('、', skill_items($c->required_skills)) }}</small></td>
<td>{{ fmt_date($c->start_date) }}</td><td>{{ $c->offers }}</td><td>{{ $c->apps }}</td><td>{{ badge('caseStatus', $c->status) }}</td><td><a class="btn small" href="{{ url('/cases/'.$c->id) }}">開く</a></td></tr>@endforeach
</x-table>
@endsection
