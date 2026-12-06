{{-- 「応募したい」のフォームの中身（v0.40.0。メールのリンクとエンジニアの画面で共用）。募集メールと同じ組み立て：
     0 案件の要約／1 必須項目の確認（理由が必須）／2 エンジニアへの確認事項（回答が必須）／3 尚可（アピールは任意）／4 その他（条件の3つのチェックとメッセージ）。
     $c＝案件、$e＝エンジニア、$mat＝ApplyAnswers::material、$code＝案件 ID（確認事項の文に使う） --}}
@php
$err = fn ($k) => $errors->first($k);
$styleText = lbl('workStyle', $c->work_style).($c->location ? '／'.$c->location : '');
@endphp
<h3>案件の要約</h3>
<p><b>{{ id_title($c->code, $c->title) }}</b></p>
<p><b>単価：</b>{{ $mat['price'] }}<br>
<b>開始：</b>{{ $c->start_date ? fmt_date($c->start_date) : '相談' }}<br>
<b>場所・働き方：</b>{{ $styleText }}<br>
<b>必須：</b>{{ implode('、', $mat['req']) ?: '—' }}<br>
<b>あなたに合う点：</b>{{ implode('、', $mat['fit']) ?: '—' }}</p>

<h3>1. 必須項目の確認</h3>
@if($mat['missing'])
<p class="muted">次の項目は必須ですが、スキル登録にチェックが無いようです。経験の有無と、その理由を書いてください（例：経験はあるがスキル表のチェック漏れ（追加しました）／経験が浅い（半年ほど））。</p>
@foreach($mat['missing'] as $i => $name)
<label class="field"><span>{{ $name }}の理由<i>必須</i></span>
<input type="hidden" name="req_name[{{ $i }}]" value="{{ $name }}">
<textarea name="req_reason[{{ $i }}]" rows="2">{{ old("req_reason.$i") }}</textarea>
@if($err("req_reason.$i"))<small class="bad-text">{{ $err("req_reason.$i") }}</small>@endif</label>
@endforeach
@else
<p class="muted">必須の項目は、すべてマッチしています。</p>
@endif

@if($mat['confirm'])
<h3>2. エンジニアへの確認事項</h3>
<div class="note"><p><b>ご確認ください（お答えが必須です）</b></p>@include('cases._confirm_list', ['lines' => $mat['confirm'], 'code' => $c->code])</div>
@foreach($mat['confirm'] as $i => $line)
<label class="field"><span>{{ \App\Support\CaseConfirm::plain($line) }}への回答<i>必須</i></span>
<textarea name="confirm_ans[{{ $i }}]" rows="2">{{ old("confirm_ans.$i") }}</textarea>
@if($err("confirm_ans.$i"))<small class="bad-text">{{ $err("confirm_ans.$i") }}</small>@endif</label>
@endforeach
@endif

<h3>3. 尚可項目</h3>
@if($mat['pref'])
<ul>@foreach($mat['pref'] as $n)<li>{{ $n }}@if(in_array($n, $mat['prefHit'], true)) <span class="badge ok">マッチ</span>@endif</li>@endforeach</ul>
@endif
<label class="field"><span>アピールポイント（任意）</span>
<textarea name="appeal" rows="3">{{ old('appeal') }}</textarea>
@if($err('appeal'))<small class="bad-text">{{ $err('appeal') }}</small>@endif</label>

<h3>4. その他</h3>
<p class="muted">面談で条件が合わずに落ちるのを防ぐため、応募の前に確かめてください。</p>
<label class="check"><input type="checkbox" name="start_ok" value="1" @checked(old('start_ok'))> 開始（{{ $c->start_date ? fmt_date($c->start_date) : '相談' }}）に間に合う</label>
<label class="check"><input type="checkbox" name="price_ok" value="1" @checked(old('price_ok'))> 金額（{{ $mat['price'] }}）で問題ない</label>
<label class="check"><input type="checkbox" name="style_ok" value="1" @checked(old('style_ok'))> 働き方・場所（{{ $styleText }}）で問題ない</label>
<label class="field"><span>プロバイダーへのメッセージなど（任意。チェックが外れているときは必須）</span>
<textarea name="message" rows="3">{{ old('message') }}</textarea>
@if($err('message'))<small class="bad-text">{{ $err('message') }}</small>@endif</label>
