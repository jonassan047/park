@php $heading = id_title($a->code, id_title($a->case_code, $a->title)); @endphp
@extends('layouts.app', ['title' => $heading, 'ttlBand' => '面談の日程　'.$heading])
@section('content')
<x-card class="narrow form-wide" title="面談（{{ $iv->round }}回目）"><dl class="dl">
<dt>案件</dt><dd><x-code :v="$a->case_code" />　<a href="{{ url('/cases/'.$a->case_id) }}">{{ $a->title }}</a></dd>
<dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}</dd>
@if ($iv->duration)<dt>所要時間</dt><dd>{{ $iv->duration }}</dd>@endif
<dt>中心的な議題</dt><dd>{!! nl2br(e($iv->request_note)) ?: '—' !!}</dd>
@if ($iv->scheduled_at)<dt>日時</dt><dd>{{ fmt_dt($iv->scheduled_at) }}</dd>@endif
@if ($iv->place)<dt>場所</dt><dd>{{ $iv->place }}</dd>@endif
@if ($iv->online_info)<dt>オンラインの方法・URL</dt><dd>{{ $iv->online_info }}</dd>@endif
</dl></x-card>

@if ($open)
<x-card class="narrow form-wide" title="ご都合の回答">
@if ($iv->stage === 'eg_answered')<p class="muted">回答を受け付けています。担当者が先方へ送るまでは、直して送り直せます。</p>@endif
@include('partials.eg-answer-form', ['action' => '/eg/interviews/'.$iv->id.'/answer', 'slots' => $slots, 'textFn' => $textFn, 'comment' => $iv->eg_answer_note])
</x-card>
@else
<x-card class="narrow form-wide" title="いまの状況">
<p>日程の回答は締め切っています。決まった日時は、担当者からお知らせします。</p>
<p><a class="btn small" href="{{ url('/interviews/'.$iv->id) }}">面談対策の Q&A を見る</a></p>
</x-card>
@endif
<p class="backrow"><a class="btn ghost" href="{{ url('/eg/applications') }}">上位調整に戻る</a></p>
@endsection
