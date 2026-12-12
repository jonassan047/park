@php $u = auth()->user(); $staff = in_array($u->role, ['admin', 'ses']); @endphp
@extends('layouts.app', ['title' => '面談 '.$iv->round.'回目：'.id_title($a->code, id_title($a->case_code, $a->title)), 'wide' => true, 'ttlBand' => '面談 '.$iv->round.'回目　'.id_title($a->code, id_title($a->case_code, $a->title))])
@section('content')
<div class="cols"><div>
<x-card title="面談"><dl class="dl">
<dt>応募 ID</dt><dd><x-code :v="$a->code" /></dd><dt>案件</dt><dd><a href="{{ url('/cases/'.$a->case_id) }}">{{ $a->title }}</a> <x-code :v="$a->case_code" /></dd><dt>エンジニア</dt><dd>{{ $a->eg_name }} <x-code :v="($u->role !== 'ses' || (int) $a->eg_ses_id === (int) $u->ses_id) ? $a->eg_code : null" /></dd>
<dt>タイトル</dt><dd>{{ $iv->title ?: '—' }}</dd>
<dt>候補</dt><dd>{{ $iv->cand1 || $iv->cand2 || $iv->cand3 || $iv->style ? \App\Services\UpperBoard::candText($iv) : '—' }}</dd>
<dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}</dd>
<dt>主旨</dt><dd>{!! nl2br(e($iv->request_note)) ?: '—' !!}</dd>
<dt>日時</dt><dd>{{ fmt_dt($iv->scheduled_at) }}</dd><dt>場所</dt><dd>{{ $iv->place ?: '—' }}</dd>
@if(!empty($iv->stage))<dt>段階</dt><dd>{{ badge('ivStage', $iv->stage) }}@if($upperLink)　<a href="{{ url('/applications/'.$a->id.'/upper') }}">上位調整を開く</a>@endif</dd>
@if($iv->online_info)<dt>オンラインの方法・URL</dt><dd>{{ $iv->online_info }}</dd>@endif
@if($iv->notified_at)<dt>エンジニアに知らせた日時</dt><dd>{{ fmt_dt($iv->notified_at) }}</dd>@endif
@if($u->role === 'eg')
@php $attendLine = in_array($iv->stage, ['notified', 'done'], true) && ($iv->staff_attend ?? null) !== null ?\App\Services\UpperFlow::egAttendLine($iv->attend_req ?? null, $iv->staff_attend ?? null) : ''; @endphp
@if($attendLine !== '')<dt>担当者の同席</dt><dd>{{ rtrim($attendLine, '。') }}</dd>@endif
@else
@php [$reqT, $finT] = \App\Services\UpperFlow::attendTexts($iv); @endphp
<dt>担当者の同席</dt><dd>プロバイダーの希望：{{ $reqT }}　／　最終：{{ $finT }}</dd>
@endif @endif
<dt>結果</dt><dd>{{ badge('ivResult', $iv->result) }}</dd><dt>感想・フィードバック</dt><dd>{!! nl2br(e($iv->feedback)) ?: '—' !!}</dd>
</dl></x-card>
@if($staff && !$homeOnly && $iv->result === 'pending' && ($iv->stage ?? null) !== 'canceled' && in_array($a->status, \App\Http\Controllers\PipelineController::OPEN))
<x-card title="日程・候補"><form method="post" action="{{ url('/interviews/'.$iv->id.'/schedule') }}">@csrf
@include('partials.iv-fields', ['iv' => $iv])
<x-field label="主旨（プロバイダーが確かめたいこと）" name="request_note" type="textarea" rows="3" :value="$iv->request_note" />
<div class="grid2"><x-field label="日時" name="scheduled_at" type="datetime-local" :value="$iv->scheduled_at ? str_replace(' ', 'T', substr($iv->scheduled_at, 0, 16)) : null" /><x-field label="場所・URL" name="place" :value="$iv->place" /></div>
<p class="muted">日時を初めて入れて保存すると、エンジニアと SES に知らせます。</p>
<button class="btn">日程・候補を保存</button></form></x-card>
@endif
<x-card title="面談スクリプト（想定質問と答え方）">
<x-slot:actions>
@if($staff)
<x-post :action="'/interviews/'.$iv->id.'/regen'" label="作り直す" cls="ghost small" confirm="今の Q&A を消して作り直します。よろしいですか？" />
@endif
</x-slot:actions>
<p class="muted">想定質問と答え方のヒントです。丸暗記ではなく、自分の言葉で、事実だけを答えられるようにしておきましょう。</p>
<ol class="qa">@foreach($qa as $x)<li><span class="badge info">{{ $x['category'] }}</span><p class="q">Q. {{ $x['q'] }}</p><p class="hint">答え方のヒント：{{ $x['hint'] }}</p></li>@endforeach</ol>
</x-card>
@if($staff)
@php $ai = \App\Services\AiJobs::latest('interview', $iv->id, 'script'); $aiQa = $ai && $ai->status === 'done' ? \App\Services\AiJobs::items($ai) : null; @endphp
<x-card title="AI に言い回しを整えてもらう">
@if($ai && in_array($ai->status, ['queued', 'running']))<p>{{ \App\Services\AiJobs::STATUS[$ai->status] }}です（{{ fmt_dt($ai->created_at) }} に頼みました）。手元の PC の AI が動いていると、数分でできます。</p>
@elseif($aiQa)
<p>AI の下書きです（{{ $ai->engine }}）。事実が足されていないか確かめてから、採用してください。</p>
<ol class="qa">@foreach($aiQa as $x)<li><span class="badge info">{{ $x['category'] ?? '' }}</span><p class="q">Q. {{ $x['q'] ?? '' }}</p><p class="hint">{{ $x['hint'] ?? '' }}</p></li>@endforeach</ol>
<x-post :action="'/ai-jobs/'.$ai->id.'/apply'" label="この下書きを採用する" cls="small" confirm="今のスクリプトを、AI の下書きに置き換えます。よろしいですか？" />
<x-post :action="'/ai-jobs/'.$ai->id.'/drop'" label="捨てる" cls="ghost small" />
@else
@if($ai && $ai->status === 'failed')<p class="bad-text">前回は失敗しました：{{ $ai->error }}</p>@endif
<p class="muted">今のスクリプトを、手元の PC の AI が読みやすい言い回しに整えます（事実は足しません）。できた下書きを見て、採用するか決めます。</p>
<x-post :action="'/interviews/'.$iv->id.'/ai'" label="AI に頼む" cls="ghost small" />
@endif
</x-card>
<x-card title="スクリプトを直す"><form method="post" action="{{ url('/interviews/'.$iv->id.'/qa') }}">@csrf
@foreach($qa as $x)<div class="qaedit"><input name="category[]" value="{{ $x['category'] }}"><input name="q[]" value="{{ $x['q'] }}"><textarea name="hint[]" rows="2">{{ $x['hint'] }}</textarea></div>@endforeach
<div class="qaedit"><input name="category[]" placeholder="分類（追加）"><input name="q[]" placeholder="質問（追加）"><textarea name="hint[]" rows="2" placeholder="答え方のヒント"></textarea></div>
<button class="btn">Q&A を保存</button></form></x-card>
@endif
</div><div>
@if($u->role === 'eg')
<x-card title="自分用のメモ（答えの練習）"><form method="post" action="{{ url('/interviews/'.$iv->id.'/memo') }}">@csrf<x-field name="eg_memo" type="textarea" rows="10" :value="$iv->eg_memo" /><button class="btn">保存</button></form></x-card>
@elseif($u->role === 'admin' && $iv->eg_memo)
<x-card title="エンジニアのメモ"><p>{!! nl2br(e($iv->eg_memo)) !!}</p></x-card>
@endif
@if($staff && !$homeOnly && $iv->result === 'pending' && ($iv->stage ?? null) !== 'canceled')
<x-card title="結果を記録"><form method="post" action="{{ url('/interviews/'.$iv->id.'/result') }}">@csrf
<x-field label="結果" name="result" type="select" :options="['pass' => '通過', 'fail' => '見送り']" value="pass" />
<x-field label="結果（例：調整可能）・プロバイダーの印象" name="feedback" type="textarea" rows="3" /><button class="btn">記録する</button></form></x-card>
@endif
<p><a class="btn ghost" href="{{ url('/applications/'.$a->id) }}">選考の画面に戻る</a></p>
</div></div>
@endsection
