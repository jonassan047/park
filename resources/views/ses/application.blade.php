@extends('layouts.app', ['title' => id_title($c->code, $c->title), 'ttlBack' => $back, 'ttlBand' => '応募の内容　'.id_title($c->code, $c->title)])
@section('content')
{{-- 「エンジニア応募状況一覧」の状態の文字から開く、案件×エンジニアの詳細（v0.29.0）。進み具合・理由・次の操作・問合せ履歴はここに出す --}}
{{-- 管理者（$asAdmin）も同じ画面を見る。フォームは出さず、開ける画面へのリンクだけ（v0.35.0） --}}
@php
    $asAdmin = $asAdmin ?? false;
    $skills = implode('、', skill_items($c->required_skills));
    $threadUrl = url('/cases/'.$c->id.'/threads/'.$g->engineer_id);
    $caseUrl = url('/cases/'.$c->id).($g->can_act === 'partner' ? '#partner-mails' : '');
    // どのフォームにも入れる hidden（操作のあと、この画面に戻すための値）
    $hidden = '';
    foreach ($keep as $k => $v) foreach ((array) $v as $x) $hidden .= '<input type="hidden" name="'.e($k.(is_array($v) ? '[]' : '')).'" value="'.e($x).'">';
    // 状態ごとの短い案内（見本の下の注記から）
    $guides = [
        'request' => '担当者がプロバイダーへの提出を検討します。疑問があればプロバイダー・エンジニアに問い合わせ、よければ［提案メールを作る］で提案のメールを作って送ります。',
        'question' => '担当者かプロバイダーへ問い合わせます。答えが出たら、応募依頼か見送りを選んで［記録］します。問い合わせた中身は、下の問合せ履歴に残ります。',
        'declined' => '本人か担当者が見送りました。理由は下のとおりです。',
        'drafting' => '応募（またはプロバイダーへの提案のメール）を作っていて、まだ送っていません。',
        'applied' => 'プロバイダーへ出しました。その後の進み具合は下のとおりです。',
    ];
    // v0.39.0 返信内容の精査：「応募したい」の返事で、まだ出していない組（応募依頼・応募作成）に出す。受注 SES の人には、S社の分（パートナー経由）は出さない（精査済の印だけ案件の画面に出る）
    $RC = \App\Services\ReplyCheck::class;
    $showCheck = $g->cm && $RC::needed($g->cm) && $RC::applies($g->cm) && in_array($g->state, ['request', 'drafting'])
        && ($asAdmin || $g->can_act === 'partner' || ($g->can_act === 'source' && $g->cm->mode !== \App\Services\CaseSearch::MODE_PARTNER));
    $needCheckSource = $g->cm && $RC::gate($g->cm) !== null;   // 提案メールを作る前に精査が要る
    $needCheckPartner = $g->cm && $RC::gateHandoff($g->cm) !== null; // 受注 SES に頼む前に精査が要る
    // ボタンの無い立場には、ボタンの名前を出さない
    if ($g->can_act !== 'source') {
        $guides['request'] = $g->can_act === 'partner' ? '受注 SES に提案を頼むかどうかを検討します。' : '担当者がプロバイダーへの提出を検討します。';
        $guides['question'] = $g->can_act ? '問い合わせの答えが出たら、応募依頼か見送りを選んで［記録］します。問い合わせた中身は、下の問合せ履歴に残ります。' : '問い合わせの答えを待っています。問い合わせた中身は、下の問合せ履歴に残ります。';
    }
@endphp
<div class="apply-detail">
<x-card title="案件">
<p><x-code :v="$c->code" />　<a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a></p>
<p>必須項目：{{ $skills }}</p>
<p>案件受信日：{{ fmt_date($c->created_at) }}　返信期日：{{ fmt_date($c->deadline) }}　案件始動日：{{ fmt_date($c->start_date) }}</p>
</x-card>

<x-card title="エンジニア">
<p><x-code :v="$g->eg_code" />　@if($asAdmin || $g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif
@if($g->eg_state)<small class="muted">{{ $g->eg_state }}</small>@endif</p>
@if($asAdmin)<p>SES企業：<x-code :v="$g->ses_code" />　{{ $g->ses_name }}</p>@endif
</x-card>

{{-- v0.40.0 「応募したい」のフォームの答えの全文（同じ企業の中だけ。管理者は読むだけ） --}}
@if($g->answers)
<x-card title="応募内容">@include('cases._apply_answers_view', ['a' => $g->answers, 'part' => 'all'])</x-card>
@endif

<x-card title="状態">
<p><span class="badge {{ \App\Services\ApplyBoard::TONES[$g->state] }}">{{ \App\Services\ApplyBoard::LABELS[$g->state] }}</span></p>
<p>{{ $guides[$g->state] }}</p>
</x-card>

@if($showCheck)@include('cases._reply_check', ['cm' => $g->cm, 'hidden' => $hidden])@endif

@if($g->state === 'applied' && ($g->app || $g->result || $g->outcome))
<x-card title="進み具合">
<div class="apply-progress">
@if($g->app)<a href="{{ url('/applications/'.$g->app->id) }}"><x-code :v="$g->app->code" /></a> {{ badge('appStatus', \App\Services\UpperFlow::statusFor(auth()->user(), $g->app)) }} <a href="{{ url('/applications/'.$g->app->id.'/upper') }}">上位調整</a>@endif
@if($g->result)<span>先方の結果：{{ \App\Services\CaseResult::RESULTS[$g->result] ?? $g->result }}</span>@endif
@if($g->outcome)<span>最後の結果：{{ \App\Services\PartnerTrack::OUTCOMES[$g->outcome] ?? $g->outcome }}</span>@endif
</div>
</x-card>
@endif

@if($g->state === 'declined')
<x-card title="見送り理由">
<p>理由：{{ $g->reason }}（{{ $g->by }}）</p>
</x-card>
@endif

{{-- 見送りで、できる操作が何も無いときは、欄ごと出さない --}}
@if($asAdmin)
<x-card title="開ける画面">
<div class="ops">
@if($g->app)<a class="btn small" href="{{ url('/applications/'.$g->app->id) }}">応募を開く</a>@endif
@if($g->pm_draft)<a class="btn small ghost" href="{{ url('/provider-mails/'.$g->pm_draft->id) }}">下書きを開く</a>@endif
@if($g->pm_sent)<a class="btn small ghost" href="{{ url('/provider-mails/'.$g->pm_sent->id) }}">送ったメール</a>@endif
<a class="btn small ghost" href="{{ $caseUrl }}">案件を開く</a>
@if($g->has_thread)<a class="btn small ghost" href="{{ $threadUrl }}">やり取り</a>@endif
</div>
<p class="muted">管理者は見るだけです。返事の記録やプロバイダーへの連絡は、SES の担当者が行います。</p>
</x-card>
@elseif($g->state !== 'declined' || $g->can_act || $g->app || ($g->pm_draft && $isSource))
<x-card title="次の操作">
<div class="ops">
@if($g->state === 'declined')
@if($g->app)<a class="btn small" href="{{ url('/applications/'.$g->app->id) }}">応募を開く</a>@endif
@if($g->pm_draft && $isSource)<a class="btn small ghost" href="{{ url('/provider-mails/'.$g->pm_draft->id) }}">下書きを開く</a>@endif
@endif

@if($g->state === 'request')
@if($g->can_act === 'source')
@if($needCheckSource)<button class="btn small" disabled>提案メールを作る</button> <a href="#reply-check">先に返信内容の精査（必須・問合せ・その他条件）を済ませてください。</a>
@else<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" class="inline">@csrf{!! $hidden !!}<button class="btn small">提案メールを作る</button></form>@endif
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" class="inline">@csrf{!! $hidden !!}<input type="hidden" name="intent" value="question"><button class="btn small ghost">PVに問い合わせる</button></form>
@elseif($g->can_act === 'partner')
@if($c->status === 'open' && $needCheckPartner)
<button class="btn small" disabled>受注 SES に提案を頼む</button> <a href="#reply-check">先に返信内容の精査（必須・問合せ・その他条件）を済ませてください。</a>
@elseif($c->status === 'open')
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/handoff') }}" class="inline">@csrf{!! $hidden !!}
<input type="text" name="note" maxlength="{{ \App\Services\PartnerTrack::MAX_NOTE }}" placeholder="ひとこと（任意）" aria-label="受注 SES へのひとこと"><button class="btn small">受注 SES に提案を頼む</button></form>
@else
<span class="muted">募集を終えた案件では、提案を頼めません。</span>
@endif
@endif
@endif

@if($g->state === 'question' && $g->can_act === 'source')
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" class="inline">@csrf{!! $hidden !!}<input type="hidden" name="intent" value="question"><button class="btn small">PVに問い合わせる</button></form>
@endif

@if(in_array($g->state, ['request', 'question']) && $g->can_thread)<a class="btn small ghost" href="{{ $threadUrl }}">やり取り</a>@endif

{{-- 返事の選択（見送りは取り消して戻せる。応募の見送り・辞退は、返事では戻らないので出さない） --}}
@if($g->can_act && ($g->state === 'question' || ($g->state === 'declined' && !$g->app)))
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/reply') }}" class="inline">@csrf{!! $hidden !!}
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
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/submitted') }}" class="inline">@csrf{!! $hidden !!}<button class="btn small">選考の記録を始める</button></form>
@endif
@if($g->pm_sent && $isSource)<a class="btn small ghost" href="{{ url('/provider-mails/'.$g->pm_sent->id) }}">送ったメール</a>@endif
@if($g->can_act === 'partner' && !$g->outcome)<a class="btn small ghost" href="{{ $caseUrl }}">案件を開く</a>
@elseif(!$g->app && !$g->can_act)<span class="muted">プロバイダーとのやり取りは受注 SES が行います。</span>
@endif
@endif
</div>
</x-card>
@endif

<x-card title="問合せ履歴" id="history">
@if($g->show_history)
<ul>
@foreach($g->history as $h)<li>{{ fmt_dt($h->created_at) }}　{{ \App\Services\ApplyBoard::REPLY_LABELS[$h->reply] ?? $h->reply }}　{{ $h->note }}（{{ $h->by }}）</li>@endforeach
@foreach($g->pm_questions as $p)<li>プロバイダーへの問い合わせ：{{ $p->status === 'sent' ? '送信済み '.fmt_date($p->sent_at) : '下書き '.fmt_date($p->created_at) }}@if($isSource)　<a href="{{ url('/provider-mails/'.$p->id) }}">開く</a>@endif</li>@endforeach
@if($g->has_thread)<li>やり取り：{{ $g->thread_n }}件　<a href="{{ $threadUrl }}">やり取り</a></li>@endif
</ul>
@else
<p class="muted">問合せ履歴はありません。</p>
@endif
</x-card>
</div>
@endsection
