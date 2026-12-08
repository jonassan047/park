@php $labels = \App\Services\CaseMail::REPLIES; @endphp
@extends('layouts.app', ['title' => ['interested' => '案件への応募', 'question' => '質問事項', 'declined' => '案件見送り'][$answer] ?? 'ご返事のお願い', 'ttlName' => !empty($e->code) ? id_person($e->code, $e->name) : null])
@section('content')
<x-card><form method="post" action="{{ url('/r/'.$token) }}" class="narrow form-wide">@csrf
@if($m->case_status !== 'open')<p class="note">この案件は、すでに募集を終えています。ご返事は担当者に届きます。</p>@endif
<p>案件：<b>{{ $m->case_code }} {{ $m->title }}</b></p>
@if($answer === 'question')<p class="note">PARK にログインすると、<a href="{{ url('/cases/'.$m->case_id) }}">案件の画面</a>から、担当者とやり取りできます（案件についての質問は、そちらが早く届きます）。</p>@endif
@php $showApply = old('answer', $answer) === 'interested'; @endphp
@if($confirm)
{{-- 検索から送った案内の「ご確認ください」：お答えが必須（「応募したい」は、下のフォームの確認事項の欄で答えるので、ここはしまう。出し入れは park.js） --}}
<div class="note" data-reply-confirm @if($showApply && !empty($mat)) hidden @endif><p><b>ご確認ください（お答えが必須です）</b></p>
@include('cases._confirm_list', ['lines' => $confirm, 'code' => $m->case_code])</div>
@endif
<x-field label="ご返事" name="answer" type="select" :options="array_diff_key($labels, ['none' => 1])" :value="$answer" />
{{-- v0.39.0 見送りの理由（返事が「見送り」のときだけ出す。出し入れは park.js。選ばないと記録しない） --}}
@php $reasons = \App\Services\EgOffer::DECLINE_REASONS; $showWhy = old('answer', $answer) === 'declined'; @endphp
<div data-reply-reason @unless($showWhy) hidden @endunless>
<x-field label="見送りの理由（今後の案件選びに使います）" name="reason" type="select" :options="array_combine($reasons, $reasons)" blank="選んでください" />
<p class="muted">「その他」を選んだときは、下のひとことの欄に理由を書いてください。</p>
</div>
{{-- v0.40.0 「応募したい」のときは、案件の要約・必須の確認・確認事項・尚可・その他のフォーム（出し入れは park.js。JS が無くてもサーバーで確かめる） --}}
@if(!empty($mat))
<div data-reply-apply @unless($showApply) hidden @endunless>@include('cases._apply_answers', ['c' => $c, 'e' => $e, 'mat' => $mat, 'askUrl' => url('/r/'.$token.'/question')])</div>
@endif
<div data-reply-note @if($showApply && !empty($mat)) hidden @endif>
@if($confirm)<x-field label="ひとこと（必須。上の項目へのお答えを書いてください）" name="note" type="textarea" rows="3" :required="false" />
@else<x-field label="ひとこと（任意。条件で気になること、質問、見送りの理由など）" name="note" type="textarea" rows="3" />@endif
</div>
<button class="btn">この内容で返事をする</button>
</form></x-card>
@endsection
