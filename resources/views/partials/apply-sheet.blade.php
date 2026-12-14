{{-- 「エンジニア応募状況一覧」の表（SES と管理者で共用）。$board・$q、$base は詳細画面の URL の頭。$asAdmin は管理者の表（エンジニアの行に SES企業を出す） --}}
<div class="tablewrap"><table class="apply-sheet">
{{-- v0.46.1 SES の画面は「提案」を P提・G提の2列に分ける（右の件数の列は5つ）。管理者は「提案」のまま4つ --}}
@php $nums = $asAdmin ? 4 : 5; @endphp
<colgroup>@foreach(array_merge($asAdmin ? [96, 108, 122, 198, 288, 100, 100, 100] : [96, 108, 112, 112, 112, 100, 146, 94, 94, 94], array_fill(0, $nums, 46)) as $w)<col style="width:{{ round($w * 100 / 1296, 3) }}%">@endforeach</colgroup>
<thead><tr><th>ID</th><th colspan="{{ $asAdmin ? 3 : 4 }}">案件</th><th @if(!$asAdmin) colspan="2" @endif>必須項目</th><th>案件受信日</th><th>返信期日</th><th>案件始動日</th>@if($asAdmin)<th>提案</th>@else<th>P提</th><th>G提</th>@endif<th>検討</th><th>見送</th><th>応募</th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
@php $skills = implode('、', skill_items($c->required_skills)); @endphp
<tr class="apply-case" data-case="{{ $c->id }}"><td><x-code :v="$c->code" /></td>
<td colspan="{{ $asAdmin ? 3 : 4 }}" title="{{ $c->title }}"><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td>
<td @if(!$asAdmin) colspan="2" @endif title="{{ $skills }}">{{ $skills }}</td>
<td class="date">{{ $c->created_at ? fmt_date($c->created_at) : 'ー' }}</td>
<td class="date">{{ $c->deadline ? fmt_date($c->deadline) : 'ー' }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : 'ー' }}</td>
@foreach(array_merge($asAdmin ? [$c->n_total] : [$c->n_p, $c->n_g], [$c->n_review, $c->n_skip, $c->n_applied]) as $n)<td class="num">{{ $n }}</td>@endforeach
</tr>
@php
// 左の空き列は、案件の下の行（エンジニア・担当者・追加のボタン）をまとめて1つ。担当者と追加の行は SES の画面だけ（v0.46.0）
$addRow = !$asAdmin && ($c->can_add_eg || $c->can_add_staff);
$span = $c->egs->count() + ($asAdmin ? 0 : $c->staff->count() + ($addRow ? 1 : 0));
@endphp
@foreach($c->egs as $g)
@php $detail = url(\App\Services\ApplyBoard::detailUrl((int) $c->id, $g->engineer_id, $q, $base)); @endphp
@php $todo = !$asAdmin && in_array($g->state, ['request', 'drafting'], true) && in_array($g->can_act, ['source', 'partner'], true); @endphp
{{-- 2026-12-12 TEZZO：グレー地の「応募」表示は止め、［応募書類作成］が出ている行をクリーム色にする --}}
<tr class="apply-eg" data-eg="{{ $g->engineer_id }}">@if($loop->first)<td class="blank" rowspan="{{ $span }}"></td>@endif
@if($asAdmin)
{{-- 管理者（2026-12-01 TEZZO）：案件の下に EG（ID・氏名）、必須項目の下に SES企業（ID・名前）、案件受信日から右に内容 --}}
<td colspan="3" title="{{ id_title($g->eg_code, $g->eg_name) }}"><x-code :v="$g->eg_code" />　<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a></td>
<td class="apply-ses" title="{{ id_title($g->ses_code, $g->ses_name) }}"><x-code :v="$g->ses_code" />　{{ $g->ses_name }}</td>
<td colspan="7"><a class="apply-link" href="{{ $detail }}">{{ \App\Services\ApplyBoard::LABELS[$g->state] }}</a>@if($g->show_history)　<a class="apply-link" href="{{ $detail }}#history">問合せ履歴</a>@endif
@if($g->upper_url)　<a class="apply-link" href="{{ url($g->upper_url) }}">上位調整</a>@endif @foreach($g->upper_marks as $mark) <span class="bad-text">{{ $mark }}</span>@endforeach</td>
@else
{{-- 2026-12-12 TEZZO（修正1の指示の図）：見出しの行は無し。ID／氏名／［エンジニア情報］／［応募内容］／［応募書類作成］か［応募済］。ボタンは氏名と同じ幅の列で中央。状態の文字・問合せ履歴・上位調整は、応募内容の画面から --}}
<td><x-code :v="$g->eg_code" /></td>
<td title="{{ $g->eg_name }}">{{ $g->eg_name }}</td>
<td class="mid">@if($g->own)<a class="btn small" href="{{ url('/engineers/'.$g->engineer_id) }}">エンジニア情報</a>@else<span class="muted">—</span>@endif</td>
{{-- 2026-12-14 TEZZO：［エンジニア情報］の右に［募集内容］（白地緑文字）。送った募集メールの中身を読む --}}
<td class="mid">@if($g->own && !empty($g->cm->id))<a class="btn ghost small" href="{{ url('/case-mails/'.$g->cm->id.'/sent') }}">募集内容</a>@else<span class="muted">—</span>@endif</td>
<td class="mid">@if($g->answers)<a class="btn small" href="{{ $detail }}#apply-answers">応募内容</a>@else<a class="{{ in_array($g->state, ['declined', 'waiting'], true) ? 'btn ghost small' : 'apply-link' }}" href="{{ $detail }}">{{ \App\Services\ApplyBoard::LABELS[$g->state] }}</a>@endif @if($g->show_history)<br><a class="apply-link" href="{{ $detail }}#history">問合せ履歴</a>@endif</td>
<td class="mid">@if($todo)<a class="btn reg small" href="{{ url(\App\Services\ApplyBoard::detailUrl((int) $c->id, $g->engineer_id, [], $base).'/check') }}">応募書類作成</a>@elseif($g->state === 'applied')<span class="apply-done">応募済</span>@endif
{{-- v0.60.0 書類の直しの状態（取り消した依頼は出さない） --}}
@if($g->doc_fix && $g->doc_fix->status !== 'cancelled')<br><small class="muted">書類：{{ \App\Services\DocFix::STATUSES[$g->doc_fix->status] }}</small>@endif</td>
<td colspan="{{ 3 + $nums }}"></td>
@endif
</tr>
@endforeach
@if(!$asAdmin)
{{-- 担当者の行：貴社が送った紹介の依頼は相手の企業・担当者・送った日だけ。届いた依頼は依頼元・届いた日と、貴社の辞退 --}}
@foreach($c->staff as $t)
{{-- 自社のエンジニアの行とグループ（他社の担当者）の行の境は二重線（apply-staff の最初の行の上） --}}
<tr class="apply-staff" data-staff="{{ $t->id }}">@if($c->egs->isEmpty() && $loop->first)<td class="blank" rowspan="{{ $span }}"></td>@endif
<td><x-code :v="$t->staff_code" /></td>
<td title="{{ $t->staff_name }}">{{ $t->staff_name }}</td>
<td colspan="2" class="apply-content">
@if($t->side === \App\Services\ApplyBoard::ASK_SENT)<x-code :v="$t->company_code" /> {{ $t->company_name }}
@else
紹介の依頼が届きました　依頼元<x-code :v="$t->company_code" /> {{ $t->company_name }}［<x-code :v="$t->sender_code" /> {{ $t->sender_name }}］　{{ fmt_date($t->sent_at) }}@if($t->declined)　<span class="badge mute">辞退</span>@endif
@endif
</td>
<td class="mid"><a class="btn ghost small" href="{{ url($t->url) }}">{{ $t->side === \App\Services\ApplyBoard::ASK_SENT ? '送信履歴' : '開く' }}</a></td>
<td colspan="{{ 4 + $nums }}"></td>
</tr>
@endforeach
@if($addRow)
<tr class="apply-add" data-add="{{ $c->id }}">@if($c->egs->isEmpty() && $c->staff->isEmpty())<td class="blank"></td>@endif
<td colspan="{{ 9 + $nums }}"><form method="post" action="{{ url('/ses/applications/'.$c->id.'/add') }}" class="inline">@csrf
@foreach($q as $k => $v)@foreach((array) $v as $x)<input type="hidden" name="{{ $k }}{{ is_array($v) ? '[]' : '' }}" value="{{ $x }}">@endforeach @endforeach
@if($c->can_add_eg)<button class="btn small" name="kind" value="eg">エンジニアを追加</button>@endif
@if($c->can_add_staff) <button class="btn small" name="kind" value="staff">担当者を追加</button>@endif
</form></td></tr>
@endif
@endif
@empty
<tr><td colspan="{{ ($asAdmin ? 8 : 10) + $nums }}" class="muted">{{ $asAdmin ? 'エンジニアの返事・応募がある案件は、まだありません。' : '貴社がエンジニア・担当者へ送った案件は、まだありません。' }}</td></tr>
@endforelse
</tbody></table></div>
