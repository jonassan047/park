{{-- エンジニアの「面談の日程」。v0.55.0 面談の依頼が届いたら、すぐここで回答する（担当者の確認は待たない）。上に段階の帯 --}}
@php $heading = id_title($a->code, id_title($a->case_code, $a->title)); @endphp
@extends('layouts.app', ['title' => $heading, 'ttlBand' => '面談の日程　'.$heading])
@section('content')
@include('partials.upper-steps', ['p' => $progress, 'forEg' => true])

@if ($iv->stage === 'pv_offered')
<x-card class="narrow form-wide now-card is-wait" title="面談の依頼が来ました">
<p><b>担当者が確認しています。</b>確認が届いたら、ここで回答します。</p>
<h3>プロバイダーの候補</h3>
<ul>@foreach ($offered as $s)<li>{{ $textFn(\App\Services\UpperFlow::slotText($s)) }}</li>@endforeach</ul>
</x-card>
@elseif ($open)
@php $attendLine = \App\Services\UpperFlow::egAttendLine($iv->attend_req ?? null, ($iv->attend_req ?? null) === 'either' && in_array($iv->stage, ['eg_asked', 'eg_answered'], true) ? null : ($iv->staff_attend ?? null)); @endphp
<x-card class="narrow form-wide now-card is-act" title="面談の依頼が届きました">
@if ($attendLine !== '')<p class="attend-say">{{ rtrim($attendLine, '。') }}</p>@endif
@if (!empty($iv->staff_note))<p class="quote">担当者から：{!! nl2br(e($textFn($iv->staff_note))) !!}</p>@endif
@if (!empty($iv->asked_at))<p class="muted">依頼の日時：{{ fmt_dt($iv->asked_at) }}</p>@endif
</x-card>
@endif

<x-card class="narrow form-wide" title="面談（{{ $iv->round }}回目）"><dl class="dl">
<dt>案件</dt><dd><x-code :v="$a->case_code" />　<a href="{{ url('/cases/'.$a->case_id) }}">{{ $a->title }}</a></dd>
<dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}</dd>
@if ($iv->duration)<dt>所要時間</dt><dd>{{ $iv->duration }}</dd>@endif
<dt>中心的な議題</dt><dd>{!! nl2br(e($iv->request_note)) ?: '—' !!}</dd>
@if ($iv->scheduled_at)<dt>日時</dt><dd>{{ fmt_dt($iv->scheduled_at) }}</dd>@endif
@if ($iv->place)<dt>場所</dt><dd>{{ $iv->place }}</dd>@endif
@if ($iv->online_info)<dt>オンラインの方法・URL</dt><dd>{{ $iv->online_info }}</dd>@endif
@if (in_array($iv->stage, ['notified', 'done'], true) && \App\Services\UpperFlow::egAttendLine($iv->attend_req ?? null, $iv->staff_attend ?? null) !== '')<dt>担当者の同席</dt><dd>{{ rtrim(\App\Services\UpperFlow::egAttendLine($iv->attend_req ?? null, $iv->staff_attend ?? null), '。') }}</dd>@endif
</dl></x-card>

@if ($open)
<x-card class="narrow form-wide" title="ご都合の回答">
@if ($iv->stage === 'eg_answered')<p class="flash">回答を受け付けています。担当者がプロバイダーへ送るまでは、直して送り直せます。</p>@endif
@include('partials.eg-answer-form', ['action' => '/eg/interviews/'.$iv->id.'/answer', 'slots' => $asked, 'textFn' => $textFn, 'comment' => $iv->eg_answer_note])
</x-card>
@elseif ($iv->stage !== 'pv_offered')
<x-card class="narrow form-wide" title="いまの状況">
<p>日程の回答は締め切っています。日時が決まると、お知らせが届きます。</p>
<p><a class="btn small" href="{{ url('/interviews/'.$iv->id) }}">面談対策の Q&A を見る</a></p>
</x-card>
@endif
<p class="backrow"><a class="btn ghost" href="{{ url('/eg/applications') }}">上位調整に戻る</a></p>
@endsection
