{{-- 「エンジニア契約状況一覧」「実績一覧」の表（SES と管理者で共用）。$list。$asAdmin は管理者の表（右端が SES企業、氏名は全員リンク） --}}
{{-- 管理者は右端の「SES企業」の幅を、案件と必須項目の欄から取る（ID と日付の欄は縮めない） --}}
@php $widths = $asAdmin ? [96, 170, 100, 96, 100, 96, 96, 96, 96, 80, 96, 64, 64, 174] : [96, 250, 170, 96, 100, 96, 96, 96, 96, 80, 96, 64, 64, 24]; @endphp
<div class="tablewrap"><table class="apply-sheet contract-sheet">
<colgroup>@foreach($widths as $w)<col style="width:{{ round($w * 100 / array_sum($widths), 3) }}%">@endforeach</colgroup>
<thead><tr>@foreach(['ID', '案件', '必須項目', 'EG-ID', '氏名', '契約締結日', '業務開始日', '今契約（始）', '今契約（至）', '契約条件', '契約満了日', '契約内容', '業務報告', $asAdmin ? 'SES企業' : ''] as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
<tbody>
@forelse($list as $k)
@php $skills = implode('、', skill_items($k->required_skills)); @endphp
<tr data-contract="{{ $k->id }}"><td><x-code :v="$k->case_code" /></td>
<td title="{{ $k->title }}"><a href="{{ url('/cases/'.$k->case_id) }}">{{ $k->title }}</a></td>
<td title="{{ $skills }}">{{ $skills }}</td>
<td><x-code :v="$k->eg_code" /></td>
<td title="{{ $k->eg_name }}">@if($asAdmin || (int) $k->eg_ses_id === (int) auth()->user()->ses_id)<a href="{{ url('/engineers/'.$k->engineer_id) }}">{{ $k->eg_name }}</a>@else{{ $k->eg_name }}@endif</td>
<td class="date">{{ fmt_date($k->created_at) }}</td>
<td class="date">{{ fmt_date($k->start_date) }}</td>
<td class="date">{{ \App\Services\Workflow::termStart($k) }}</td>
<td class="date">{{ $k->end_date ? fmt_date($k->end_date) : 'ー' }}</td>
<td class="date">自動更新</td>
<td class="date">@if($k->status === 'ended' && $k->end_date){{ fmt_date($k->end_date) }}@elseif($k->expire_date){{ fmt_date($k->expire_date) }}<br><small>満了予定</small>@else{!! 'ー' !!}@endif</td>
<td class="date"><a class="btn small" href="{{ url('/contracts/'.$k->id) }}">開く</a></td>
<td class="date"><a class="btn small" href="{{ url('/contracts/'.$k->id.'/reports') }}">開く</a></td>
@if($asAdmin)<td title="{{ id_title($k->ses_code, $k->ses_name) }}"><x-code :v="$k->ses_code" />　{{ $k->ses_name }}</td></tr>@else<td></td></tr>@endif
@empty
<tr><td colspan="14" class="muted">当てはまる契約はありません。</td></tr>
@endforelse
</tbody></table></div>
