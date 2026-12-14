{{-- v0.60.0 エンジニアの「書類の直しのお願い」。担当者が応募メールで「不備あり」にした書類を、本人が直して報告する。プロバイダーの名前は出さない --}}
{{-- v0.60.1 本人は、直したファイルをアップロードして報告する（PARK の登録を直す形はやめた） --}}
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
<p>書類は、あなたがアップロードしたファイルをそのまま担当者がプロバイダーへ送ります。直したファイル（PDF・Excel・Word など、10MB まで）をアップロードしてください。</p>
@foreach($uploaded as $k => $rows)
<div class="upload-box">
<h3>{{ \App\Services\EngineerDocs::KINDS[$k] }}</h3>
@if($rows->count())
<ul>@foreach($rows as $f)<li>{{ $f->filename }}（{{ fmt_dt($f->created_at) }}）　<a href="{{ url('/engineers/'.$eid.'/docs/'.$f->id) }}">開く</a></li>@endforeach</ul>
@else
<p class="muted">まだアップロードしていません。</p>
@endif
@if(!empty($older[$k]))<p class="muted">前に上げた版：{{ $older[$k]->filename }}（{{ fmt_dt($older[$k]->created_at) }}）</p>@endif
<form method="post" action="{{ url('/eg/doc-fixes/'.$fix->id.'/upload') }}" enctype="multipart/form-data" class="upload">@csrf
<input type="hidden" name="kind" value="{{ $k }}">
<x-field :label="\App\Services\EngineerDocs::KINDS[$k].'をアップロード（10MB まで）'" name="file" type="file" required />
@php $mine = old('kind') === $k; @endphp
@if($mine && $errors->any())<p class="err">@foreach($errors->all() as $err){{ $err }}<br>@endforeach</p>@endif
{{-- 題名のやり直し表示は、エラーになった書類のフォームだけ（x-field は全部のフォームに old を出してしまうため） --}}
<label class="field"><span>題名（任意）</span><input type="text" name="title" maxlength="200" value="{{ $mine ? old('title') : '' }}"></label>
<button class="btn small">アップロード</button>
</form>
</div>
@endforeach
</x-card>

@php $notYetNames = collect($uploaded)->filter(fn ($rows) => $rows->isEmpty())->keys()->map(fn ($k) => \App\Services\EngineerDocs::KINDS[$k])->implode('・'); $notYet = $notYetNames !== ''; @endphp
<x-card class="narrow form-wide" title="直したら">
<form method="post" action="{{ url('/eg/doc-fixes/'.$fix->id.'/report') }}">@csrf
<x-field label="担当者へのひとこと（任意）" name="note" type="textarea" rows="3" maxlength="500" hint="500字までです。" />
@if($notYet)<p class="muted">{{ $notYetNames }}をアップロードしてから押してください。</p>@endif
<button class="btn" @disabled($notYet) onclick="return confirm('担当者に、直したファイルをアップロードしたことを知らせます。よろしいですか？')">アップロードしました（担当者に知らせる）</button>
</form>
</x-card>
@else
<x-card class="narrow form-wide" title="いまの状況">
@if($fix->status === 'reported')<p>直したファイルのアップロードを報告しました（{{ fmt_dt($fix->reported_at) }}）。担当者が確かめて、プロバイダーへ書類を送ります。もう一度のお願いがあれば、お知らせが届きます。</p>
@elseif($fix->status === 'sent')<p>修正した書類を、担当者がプロバイダーへ送りました（{{ fmt_dt($fix->sent_at) }}）。</p>
@else<p>このお願いは取り消されました。直さなくて大丈夫です。</p>@endif
@if($fix->eg_note)<p class="quote">あなたのひとこと：{!! nl2br(e($fix->eg_note)) !!}</p>@endif
</x-card>
@endif
<p class="backrow"><a class="btn ghost" href="{{ url('/eg') }}">ホームへ戻る</a></p>
@endsection
