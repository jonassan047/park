{{-- v0.60.0 エンジニアの「書類の直しのお願い」。担当者が応募メールで「不備あり」にした書類を、本人が直して報告する。プロバイダーの名前は出さない --}}
@php $heading = id_title($c->code ?? null, $c->title ?? ''); @endphp
@extends('layouts.app', ['title' => '書類の直しのお願い：'.$heading, 'ttlBand' => '書類の直しのお願い　'.$heading])
@section('content')
<x-card class="narrow form-wide" title="お願いの内容">
<dl class="dl">
<dt>案件</dt><dd><x-code :v="$c->code ?? null" />　<a href="{{ url('/cases/'.$fix->case_id) }}">{{ $c->title ?? '' }}</a></dd>
<dt>直す書類</dt><dd>{{ $docs ?: '—' }}</dd>
<dt>不備の内容</dt><dd>@if($note !== ''){!! nl2br(e($note)) !!}@else<span class="muted">書かれていません。担当者にご確認ください。</span>@endif</dd>
<dt>頼んだ担当者</dt><dd>{{ $by ?: '—' }}</dd>
<dt>頼んだ日</dt><dd>{{ fmt_dt($fix->requested_at) }}@if($fix->times > 1)（{{ $fix->times }}回目）@endif</dd>
<dt>状態</dt><dd><span class="badge {{ $fix->status === 'requested' ? 'warn' : 'mute' }}">{{ \App\Services\DocFix::STATUSES[$fix->status] ?? $fix->status }}</span></dd>
</dl>
</x-card>

@if($fix->status === 'requested')
<x-card class="narrow form-wide now-card is-act" title="直す">
<p>書類は、PARK に登録した内容から作ります。元の内容を直してください。</p>
<div class="ops">
@if($fix->resume)<a class="btn small" href="{{ url('/engineers/'.$eid.'/profile') }}">詳しいプロフィールを直す</a> <span class="muted">（履歴書の元：学歴・職歴・資格・志望動機など）</span><br>@endif
@if($fix->careersheet)<a class="btn small" href="{{ url('/engineers/'.$eid) }}">経歴・スキルを直す</a> <span class="muted">（業務経歴書の元：職務概要・経験票・スキル）</span><br>@endif
@if($fix->resume)<x-post :action="'/engineers/'.$eid.'/docs/generate'" label="履歴書を書き出して確かめる" cls="ghost small" :fields="['kind' => 'resume']" />@endif
@if($fix->careersheet)<x-post :action="'/engineers/'.$eid.'/docs/generate'" label="業務経歴書を書き出して確かめる" cls="ghost small" :fields="['kind' => 'careersheet']" />@endif
</div>
</x-card>

<x-card class="narrow form-wide" title="直したら">
<form method="post" action="{{ url('/eg/doc-fixes/'.$fix->id.'/report') }}">@csrf
<x-field label="担当者へのひとこと（任意）" name="note" type="textarea" rows="3" maxlength="500" hint="500字までです。" />
<button class="btn" onclick="return confirm('担当者に、修正したことを知らせます。よろしいですか？')">修正しました（担当者に知らせる）</button>
</form>
</x-card>
@else
<x-card class="narrow form-wide" title="いまの状況">
@if($fix->status === 'reported')<p>修正を報告しました（{{ fmt_dt($fix->reported_at) }}）。担当者が確かめて、プロバイダーへ書類を送ります。もう一度のお願いがあれば、お知らせが届きます。</p>
@elseif($fix->status === 'sent')<p>修正した書類を、担当者がプロバイダーへ送りました（{{ fmt_dt($fix->sent_at) }}）。</p>
@else<p>このお願いは取り消されました。直さなくて大丈夫です。</p>@endif
@if($fix->eg_note)<p class="quote">あなたのひとこと：{!! nl2br(e($fix->eg_note)) !!}</p>@endif
</x-card>
@endif
<p class="backrow"><a class="btn ghost" href="{{ url('/eg') }}">ホームへ戻る</a></p>
@endsection
