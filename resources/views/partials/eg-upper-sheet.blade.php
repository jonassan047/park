{{-- エンジニアの「上位調整」の表（自分の応募だけ）。$list は UpperBoard::forEngineer の行。
     担当者向けのリンク（プロバイダーへの返信・受信メール・エンジニアの詳細）と金額は書かない --}}
<div class="tablewrap"><table class="case-board upper-board eg-upper">
<colgroup>@foreach([140, 100, 90, 440, 130, 100, 100] as $w)<col style="width:{{ round($w * 100 / 1100, 3) }}%">@endforeach</colgroup>
<thead><tr><th>応募 ID</th><th colspan="3">案件</th><th>状態</th><th>応募日</th><th>案件始動日</th></tr></thead>
<tbody>
@foreach($list as $a)
<tr class="upper-case" data-app="{{ $a->id }}">
<td><a class="apply-link" href="{{ url('/applications/'.$a->id) }}"><x-code :v="$a->code" /></a></td>
<td colspan="3"><a href="{{ url('/cases/'.$a->case_id) }}"><x-code :v="$a->case_code" />　{{ $a->title }}</a></td>
<td>{{ badge('appStatus', $a->status) }}@if($a->stage === 'pv_offered') <span class="badge warn">担当者が確認中</span>@elseif($a->stage) {{ badge('ivStage', $a->stage) }}@endif
@if($a->turn)<span class="upper-state">次の対応：{{ $a->turn }}</span>@endif
@if($a->answer_id)<br><a class="btn small {{ $a->stage === 'eg_asked' ? '' : 'ghost' }}" href="{{ url('/eg/interviews/'.$a->answer_id.'/answer') }}">{{ ['pv_offered' => '依頼の内容を見る', 'eg_asked' => '日程を回答する', 'eg_answered' => '回答を直す'][$a->stage] ?? '開く' }}</a>@endif</td>
<td class="date">{{ fmt_date($a->applied_at) }}</td>
<td class="date">{{ $a->start_date ? fmt_date($a->start_date) : 'ー' }}</td>
</tr>
@forelse($a->records as $rec)
@php $recUrl = url($rec['contract'] ? '/contracts/'.$rec['contract']->id : '/interviews/'.$rec['id']); @endphp
@foreach($rec['lines'] as $li => $line)
<tr class="upper-eg {{ $li > 0 ? 'rec-next' : '' }} {{ $li < count($rec['lines']) - 1 ? 'rec-first' : '' }}">
@if($li === 0)
<td rowspan="{{ count($rec['lines']) }}"><a class="apply-link" href="{{ $recUrl }}">{{ $rec['kind'] }}</a></td>
<td rowspan="{{ count($rec['lines']) }}" class="date">{{ $rec['date'] }}</td>
@endif
<td class="label">{{ $line[0] }}</td>
<td colspan="4" class="value">@if($rec['contract'])<a class="apply-link" href="{{ $recUrl }}"><x-code :v="$rec['contract']->code" /></a>　{{ fmt_date($rec['contract']->start_date) }}〜{{ fmt_date($rec['contract']->end_date) }}　{{ badge('contractStatus', $rec['contract']->status) }}@elseif($line[1] instanceof \Illuminate\Support\HtmlString){{ $line[1] }}@else{!! nl2br(e($line[1])) !!}@endif</td>
</tr>
@endforeach
@empty
<tr class="upper-eg"><td colspan="7" class="muted">まだ記録はありません。</td></tr>
@endforelse
@endforeach
</tbody></table></div>
