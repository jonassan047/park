@extends('layouts.app', ['title' => 'エンジニア応募状況一覧', 'wide' => true])
@section('content')
{{-- 構成は TEZZO の 261130_EG選考.xlsx（シート「EG応募選定」）：案件の行の下に、自社のエンジニアの行を字下げで並べる --}}
@php
    // 一覧からの操作のあと、同じチェックとページに戻すための値
    $keep = ['back' => 'apps', 'page' => $board['page']] + ($filtered ? ['f' => 1] : []);
@endphp
<form method="get" action="{{ url('/ses/applications') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['progress' => '進捗案件', 'ended' => '終了案件'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
<noscript><button class="btn small">表示</button></noscript>
</form>
<div class="tablewrap"><table class="case-board apply-board">
<thead><tr><th>ID</th><th colspan="4">案件</th><th>必須項目</th><th>案件受信日</th><th>返信期日</th><th>案件始動日</th><th>提案</th><th>検討</th><th>見送</th><th>応募</th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
@php $skills = implode('、', skill_items($c->required_skills)); @endphp
<tr class="apply-case" data-case="{{ $c->id }}"><td class="nw"><x-code :v="$c->code" /></td>
<td colspan="4"><a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></td>
<td class="cut skills" title="{{ $skills }}">{{ $skills }}</td>
<td class="date">{{ $c->created_at ? fmt_date($c->created_at) : '' }}</td>
<td class="date">{{ $c->deadline ? fmt_date($c->deadline) : '' }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
@foreach([$c->n_total, $c->n_review, $c->n_skip, $c->n_applied] as $n)<td class="num">{{ $n }}</td>@endforeach
</tr>
@foreach($c->egs as $g)
@php
    $threadUrl = url('/cases/'.$c->id.'/threads/'.$g->engineer_id);
    $caseUrl = url('/cases/'.$c->id).($g->can_act === 'partner' ? '#partner-mails' : '');
    $isSource = \App\Services\CaseMail::canSend(auth()->user(), $c); // プロバイダーへの返信を開けるのは、受注 SES だけ
@endphp
<tr class="apply-eg" data-eg="{{ $g->engineer_id }}"><td></td>
<td colspan="4" class="eg-cell"><x-code :v="$g->eg_code" />　@if($g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif
@if($g->eg_state)<small class="muted">{{ $g->eg_state }}</small>@endif
<span class="badge {{ \App\Services\ApplyBoard::TONES[$g->state] }}">{{ \App\Services\ApplyBoard::LABELS[$g->state] }}</span>
@if($g->state === 'applied')
<div class="apply-progress">
@if($g->app)<a href="{{ url('/applications/'.$g->app->id) }}"><x-code :v="$g->app->code" /></a> {{ badge('appStatus', $g->app->status) }}@endif
@if($g->result)<span>先方の結果：{{ \App\Services\CaseResult::RESULTS[$g->result] ?? $g->result }}</span>@endif
@if($g->outcome)<span>最後の結果：{{ \App\Services\PartnerTrack::OUTCOMES[$g->outcome] ?? $g->outcome }}</span>@endif
</div>
@endif
</td>
<td>
@if($g->show_history)
<details class="apply-history"><summary>問合せ履歴</summary>
<ul>
@foreach($g->history as $h)<li>{{ fmt_dt($h->created_at) }}　{{ \App\Services\ApplyBoard::REPLY_LABELS[$h->reply] ?? $h->reply }}　{{ $h->note }}（{{ $h->by }}）</li>@endforeach
@foreach($g->pm_questions as $p)<li>プロバイダーへの問い合わせ：{{ $p->status === 'sent' ? '送信済み '.fmt_date($p->sent_at) : '下書き '.fmt_date($p->created_at) }}@if($isSource)　<a href="{{ url('/provider-mails/'.$p->id) }}">開く</a>@endif</li>@endforeach
@if($g->has_thread)<li>やり取り：{{ $g->thread_n }}件　<a href="{{ $threadUrl }}">やり取り</a></li>@endif
</ul></details>
@endif
</td>
<td colspan="7" class="apply-ops">
@if($g->state === 'declined')
<span>理由：{{ $g->reason }}（{{ $g->by }}）</span>
@if($g->app)<a class="btn small" href="{{ url('/applications/'.$g->app->id) }}">応募を開く</a>@endif
@if($g->pm_draft && $isSource)<a class="btn small ghost" href="{{ url('/provider-mails/'.$g->pm_draft->id) }}">下書きを開く</a>@endif
@endif

@if($g->state === 'request')
@if($g->can_act === 'source')
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" class="inline">@csrf<button class="btn small">提案メールを作る</button></form>
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" class="inline">@csrf<input type="hidden" name="intent" value="question"><button class="btn small ghost">PVに問い合わせる</button></form>
@elseif($g->can_act === 'partner')
@if($c->status === 'open')
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/handoff') }}" class="inline">@csrf
@foreach($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
@if($filtered)@foreach($state as $v)<input type="hidden" name="state[]" value="{{ $v }}">@endforeach @endif
<input type="text" name="note" maxlength="{{ \App\Services\PartnerTrack::MAX_NOTE }}" placeholder="ひとこと（任意）" aria-label="受注 SES へのひとこと"><button class="btn small">受注 SES に提案を頼む</button></form>
@else
<span class="muted">募集を終えた案件では、提案を頼めません。</span>
@endif
@endif
@endif

@if($g->state === 'question' && $g->can_act === 'source')
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" class="inline">@csrf<input type="hidden" name="intent" value="question"><button class="btn small">PVに問い合わせる</button></form>
@endif

@if(in_array($g->state, ['request', 'question']) && $g->can_thread)<a class="btn small ghost" href="{{ $threadUrl }}">やり取り</a>@endif

{{-- 返事の選択（見送りは取り消して戻せる。応募の見送り・辞退は、返事では戻らないので出さない） --}}
@if($g->can_act && ($g->state === 'question' || ($g->state === 'declined' && !$g->app)))
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/reply') }}" class="inline">@csrf
@foreach($keep as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
@if($filtered)@foreach($state as $v)<input type="hidden" name="state[]" value="{{ $v }}">@endforeach @endif
<select name="reply" aria-label="返事">@foreach(['interested', 'question', 'declined'] as $v)<option value="{{ $v }}" @selected($g->cm->reply === $v)>{{ \App\Services\ApplyBoard::REPLY_LABELS[$v] }}</option>@endforeach</select>
<input type="text" name="note" value="{{ $g->cm->reply_note }}" placeholder="要点" aria-label="要点"><button class="btn small">記録</button></form>
@endif

@if(in_array($g->state, ['request', 'question']))
@if($g->can_act === 'partner')
<span class="muted">プロバイダーへの問い合わせは受注 SES が行います。［受注 SES に提案を頼む］のひとことに書けます。</span>
@elseif(!$g->can_act)
<span class="muted">返事は本人が PARK の画面で行います。</span>
<a class="btn small ghost" href="{{ $caseUrl }}">案件を開く</a>
@endif
@endif

@if($g->state === 'drafting')
@if($g->app)<a class="btn small" href="{{ url('/applications/'.$g->app->id) }}">応募を開く</a>@endif
@if($g->pm_draft && $isSource)<a class="btn small" href="{{ url('/provider-mails/'.$g->pm_draft->id) }}">下書きを開く</a>@endif
@if($g->can_act === 'partner' && $g->handoff_at)
<span>受注 SES に提案を頼みました（{{ fmt_date($g->handoff_at) }}）</span>
<a class="btn small ghost" href="{{ $caseUrl }}">案件を開く</a>
@elseif(!$g->app && !($g->pm_draft && $isSource))
<span class="muted">受注 SES が進めています。</span>
@endif
@endif

@if($g->state === 'applied')
@if($g->app)<a class="btn small" href="{{ url('/applications/'.$g->app->id) }}">応募を開く</a>
@elseif($g->can_act === 'source')
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/submitted') }}" class="inline">@csrf<button class="btn small">選考の記録を始める</button></form>
@endif
@if($g->pm_sent && $isSource)<a class="btn small ghost" href="{{ url('/provider-mails/'.$g->pm_sent->id) }}">送ったメール</a>@endif
@if($g->can_act === 'partner' && !$g->outcome)<a class="btn small ghost" href="{{ $caseUrl }}">案件を開く</a>
@elseif(!$g->app && !$g->can_act)<span class="muted">プロバイダーとのやり取りは受注 SES が行います。</span>
@endif
@endif
</td></tr>
@endforeach
@empty
<tr><td colspan="13" class="muted">貴社のエンジニアの返事・応募がある案件は、まだありません。</td></tr>
@endforelse
</tbody></table></div>
@if($board['pages'] > 1)
@php $q = $filtered ? ['f' => 1, 'state' => $state] : []; $link = fn ($n) => url('/ses/applications').'?'.http_build_query($q + ['page' => $n]); @endphp
<nav class="pager">
@if($board['page'] > 1)<a href="{{ $link($board['page'] - 1) }}">← 前へ</a>@endif
@for($n = 1; $n <= $board['pages']; $n++)@if($n === $board['page'])<b>{{ $n }}</b>@else<a href="{{ $link($n) }}">{{ $n }}</a>@endif @endfor
@if($board['page'] < $board['pages'])<a href="{{ $link($board['page'] + 1) }}">次へ →</a>@endif
</nav>
@endif
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>エンジニアからの返事は 3 種類です。</li>
<li>応募依頼：担当者がプロバイダーへの提出を検討します。疑問があればプロバイダー・エンジニアに問い合わせ、よければ［提案メールを作る］で提案のメールを作って送ります。</li>
<li>問合せ：担当者かプロバイダーへ問い合わせます。答えが出たら、応募依頼か見送りを選んで［記録］します。問い合わせの中身は「問合せ履歴」に残ります。</li>
<li>見送り：本人か担当者が見送りました。理由も出ます。</li>
<li>応募作成：応募（またはプロバイダーへの提案のメール）を作っていて、まだ送っていない人です。応募：プロバイダーへ出した人で、その後の進み具合も出ます。</li>
<li>提案：並んでいる貴社のエンジニアの数（検討＋見送＋応募）。検討：応募依頼・問合せ・応募作成の数。見送：見送りの数。応募：プロバイダーへ出した数。返事の無いエンジニアは数えません。</li>
<li>ほかの企業のエンジニアは出ません。</li>
</ul></details>
@endsection
