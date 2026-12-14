@extends('layouts.app', ['title' => id_title($c->code, $c->title), 'ttlBack' => $back, 'ttlBand' => id_title($c->code, $c->title)])
@section('content')
{{-- v0.54.1 EG応募確認（2026-12-12 TEZZO の 261212_PARK_修正2.xlsx）。一覧の［応募書類作成］の行き先。
     必須と尚可などの2つに印を付けるまで［提案メールを作る］は押せない。印を付けて押すと、3段の精査（問合せは自動）が済んで提案メールの下書きに進む --}}
@php
    $RQ = \App\Support\CaseReqs::class;
    $yes = fn ($v) => $v ? '○' : '要確認';
    $on = ''; // v0.62.2 以前は確認済みなら最初から印が付いていた。毎回外した状態で開く（2026-12-15 TEZZO）
@endphp
<div class="apply-detail apply-check">
<p><b>エンジニア</b>　<x-code :v="$g->eg_code" />　@if($g->own)<a href="{{ url('/engineers/'.$g->engineer_id) }}">{{ $g->eg_name }}</a>@else{{ $g->eg_name }}@endif</p>

@if(!$mat)
<p class="muted">この組は、確認の材料を出せません。</p>
@else
<form method="post" action="{{ url('/case-mails/'.$g->cm->id.'/provider-draft') }}" id="egcheck">@csrf
<input type="hidden" name="precheck" value="1">
<section class="card check-sec">
<header><h2><label><input type="checkbox" name="check_required" value="1" {{ $on }} @disabled(!$canMake) data-egcheck> 必須チェック</label></h2></header>
<div class="body">
<div class="muted">本人の答えとスキル表で、必須を満たすことを確かめます。</div>
<ul>
@php $rg = $mat['required']['groups']; @endphp
<li>{{ $RQ::H1 }}：{{ $mat['required']['skills'] ? implode('、', $mat['required']['skills']) : '—' }}</li>
<li>マッチしなかった必須（①）：{{ $mat['required']['missing'] ? implode('、', $mat['required']['missing']) : 'なし' }}</li>
@if($rg['r1x'])<li>① のうち、スキル登録に項目が無いもの（本人に確認）：{{ implode(' ／ ', $rg['r1x']) }}</li>@endif
@if($rg['r2'])<li>{{ $RQ::H2 }}（本人の回答を確かめます）：{{ implode(' ／ ', $rg['r2']) }}</li>@endif
@if($rg['r3'])<li>{{ $RQ::H3 }}（本人の回答を確かめます）：{{ implode(' ／ ', $rg['r3']) }}</li>@endif
@unless($mat['required']['answers'])<li>本人のひとこと：{{ $mat['required']['note'] ?: '—' }}</li>@endunless
</ul>
@if($mat['required']['answers'])@include('cases._apply_answers_view', ['a' => $mat['required']['answers'], 'part' => 'required'])@endif
</div></section>

<section class="card check-sec">
<header><h2><label><input type="checkbox" name="check_other" value="1" {{ $on }} @disabled(!$canMake) data-egcheck> 尚可など</label></h2></header>
<div class="body">
<div class="muted">開始・金額・働き方などの条件が合うことを確かめます。</div>
<ul>
<li>開始：案件 {{ fmt_date($mat['other']['start']['case']) }}　／　本人が動ける日 {{ fmt_date($mat['other']['start']['eg']) }}</li>
<li>金額：{{ $mat['other']['price'] !== '' ? $mat['other']['price'] : '—' }}　／　本人の下限 {{ man($mat['other']['min_price']) }}</li>
<li>場所・働き方：案件 {{ $mat['other']['place'] ?: '—' }}（{{ $mat['other']['case_style'] }}）　／　本人の希望 {{ $mat['other']['eg_style'] }}</li>
@if($mat['other']['app'])
@if($mat['other']['app']['start_ok'] !== null)<li>応募の画面での答え：開始に間に合う {{ $yes($mat['other']['app']['start_ok']) }}　金額 {{ $yes($mat['other']['app']['price_ok']) }}　働き方・場所 {{ $yes($mat['other']['app']['style_ok']) }}</li>@endif
<li>気になること：{{ $mat['other']['app']['note'] ?: '—' }}</li>
@endif
@if($rg['prefText'] || $mat['required']['pref'] || $rg['other'])<li>尚可（アピール。足切りには使いません）：{{ implode(' ／ ', array_merge($mat['required']['pref'], $rg['prefText'], array_diff($rg['other'], $rg['prefText']))) }}</li>@endif
</ul>
@if($mat['other']['answers'])@include('cases._apply_answers_view', ['a' => $mat['other']['answers'], 'part' => 'other'])@endif
</div></section>

@if($canMake)
<p><button class="btn reg big" id="egcheck-go" disabled>提案メールを作る</button> <span class="muted">必須と尚可などの両方に印を付けると押せます。</span></p>
@else
<p class="muted">印を付けて提案メールを作れるのは、このエンジニアを扱う企業の担当者です。</p>
@endif
</form>
<script>
(function () {
  var boxes = document.querySelectorAll('[data-egcheck]'), go = document.getElementById('egcheck-go');
  if (!go) return;
  function sync() { go.disabled = !Array.prototype.every.call(boxes, function (b) { return b.checked; }); }
  boxes.forEach(function (b) { b.addEventListener('change', sync); });
  sync();
})();
</script>
@endif
</div>
@endsection
