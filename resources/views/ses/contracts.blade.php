@extends('layouts.app', ['title' => $eg ? id_title($eg->code, $eg->name, $eg->status === 'left') : 'エンジニア契約状況一覧', 'wide' => true])
@section('content')
{{-- 見た目は TEZZO の Excel（シート「契約」）のとおり：1契約が1行。ボタンは置かず、契約の詳細へは「自動更新」の文字で行く --}}
{{-- エンジニア1人の「実績一覧」（$eg があるとき）も、同じ表 --}}
@if($eg)<div class="role-hero slim" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>実績一覧</p></div>@endif
<form method="get" action="{{ url($eg ? '/ses/engineers/'.$eg->id.'/results' : '/ses/contracts') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['active' => '契約期間中', 'ended' => '契約終了'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
<noscript><button class="btn small">表示</button></noscript>
</form>
<div class="tablewrap"><table class="apply-sheet contract-sheet">
<colgroup>@foreach([96, 250, 170, 96, 100, 96, 96, 96, 96, 80, 96, 24] as $w)<col style="width:{{ round($w * 100 / 1296, 3) }}%">@endforeach</colgroup>
<thead><tr>@foreach(['ID', '案件', '必須項目', 'EG-ID', '氏名', '契約締結日', '業務開始日', '今契約（始）', '今契約（至）', '契約条件', '契約満了日', ''] as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
<tbody>
@forelse($list as $k)
@php $skills = implode('、', skill_items($k->required_skills)); @endphp
<tr data-contract="{{ $k->id }}"><td><x-code :v="$k->case_code" /></td>
<td title="{{ $k->title }}"><a href="{{ url('/cases/'.$k->case_id) }}">{{ $k->title }}</a></td>
<td title="{{ $skills }}">{{ $skills }}</td>
<td><x-code :v="$k->eg_code" /></td>
<td title="{{ $k->eg_name }}">@if((int) $k->eg_ses_id === (int) auth()->user()->ses_id)<a href="{{ url('/engineers/'.$k->engineer_id) }}">{{ $k->eg_name }}</a>@else{{ $k->eg_name }}@endif</td>
<td class="date">{{ fmt_date($k->created_at) }}</td>
<td class="date">{{ fmt_date($k->start_date) }}</td>
<td class="date">{{ \App\Services\Workflow::termStart($k) }}</td>
<td class="date">{{ $k->end_date ? fmt_date($k->end_date) : 'ー' }}</td>
<td class="date"><a class="apply-link" href="{{ url('/contracts/'.$k->id) }}">自動更新</a></td>
<td class="date">{{ $k->status === 'ended' && $k->end_date ? fmt_date($k->end_date) : 'ー' }}</td>
<td></td></tr>
@empty
<tr><td colspan="12" class="muted">当てはまる契約はありません。</td></tr>
@endforelse
</tbody></table></div>
<p class="apply-count">全{{ $list->count() }}件</p>
@endsection
