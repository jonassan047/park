{{-- 「応募したい」のフォームの中身（2026-12-08 TEZZO の見本「261208_案件への応募」。メールのリンクとエンジニアの画面で共用）。
     上から：案件の要約／登録で確認できなかったスキルおよび確認事項（右に1行の入力欄。すべて必須）／尚可の一覧とアピール（任意）／ご質問。
     $c＝案件、$e＝エンジニア、$mat＝ApplyAnswers::material、$askUrl＝「ご質問」の行き先 --}}
@php
$styleText = lbl('workStyle', $c->work_style).($c->location ? '／'.$c->location : '');
// 確かめる欄：マッチしなかった必須（req_reason）と、必須の確認事項（confirm_ans）を、①②③の小見出しで分ける（M026）。
// ①＝マッチしなかった必須と、スキル登録に項目が無い①。欄の名前（番号）は変えない。〔AI〕の印は出さない
$byPat = \App\Support\CaseReqs::askGroups($mat['confirm']);
$g1 = [];
foreach ($mat['missing'] as $i => $name) $g1[] = ['label' => $name, 'field' => 'req_reason', 'i' => $i, 'name' => $name];
foreach ($byPat['1'] as $i => $line) $g1[] = ['label' => \App\Support\CaseConfirm::plain($line), 'field' => 'confirm_ans', 'i' => $i, 'name' => null];
$askGroups = [[\App\Support\CaseReqs::H1, $g1]];
foreach ([['2', \App\Support\CaseReqs::H2], ['3', \App\Support\CaseReqs::H3]] as [$pat, $head]) {
    $rows = [];
    foreach ($byPat[$pat] as $i => $line) $rows[] = ['label' => \App\Support\CaseConfirm::plain($line), 'field' => 'confirm_ans', 'i' => $i, 'name' => null];
    $askGroups[] = [$head, $rows];
}
$askGroups = array_values(array_filter($askGroups, fn ($g) => $g[1]));
@endphp
<h3 class="sum-head">案件の要約</h3>
<p><b>単価：</b>{{ $mat['price'] }}<br>
<b>開始：</b>{{ $c->start_date ? fmt_date($c->start_date) : '相談' }}<br>
<b>場所・働き方：</b>{{ $styleText }}<br>
<b>必須：</b>{{ implode('、', $mat['req']) ?: '—' }}<br>
<b>あなたの登録とマッチしたスキル：</b>{{ implode('、', $mat['fit']) ?: '—' }}</p>

@if($askGroups)
<h3>登録で確認できなかったスキルおよび確認事項</h3>
@foreach($askGroups as [$askHead, $asks])
<h4 class="ask-sub">{{ $askHead }}</h4>
@foreach($asks as $a)
@php
$key = $a['field'].'.'.$a['i'];
$alt = \App\Support\CaseConfirm::altItem($a['label']); // 「どちらか」の添え書きは、次の行に出す
$main = $alt !== null ? \App\Support\CaseConfirm::baseName($a['label']) : $a['label'];
@endphp
<label class="ask-row"><span class="ask-name">・{{ $main }}<i>必須</i>@if($alt !== null)<small>（「{{ $alt }}」のうち、スキル登録に項目が無いもの）</small>@endif</span>
<span class="ask-input">@if($a['name'] !== null)<input type="hidden" name="req_name[{{ $a['i'] }}]" value="{{ $a['name'] }}">@endif
<input type="text" name="{{ $a['field'] }}[{{ $a['i'] }}]" value="{{ old($key) }}">
@if($errors->first($key))<small class="bad-text">{{ $errors->first($key) }}</small>@endif</span></label>
@endforeach
@endforeach
@endif

<h3>{{ $mat['prefList'] ? '以下は尚可項目です。自由にアピールしてください' : '自由にアピールしてください' }}</h3>
@if($mat['prefList'])
<ul class="pref-list">@foreach($mat['prefList'] as $n)<li>・{{ $n }}</li>@endforeach</ul>
@endif
<div class="field"><textarea name="appeal" rows="6" aria-label="アピールポイント（任意）">{{ old('appeal') }}</textarea>
@if($errors->first('appeal'))<small class="bad-text">{{ $errors->first('appeal') }}</small>@endif</div>

<p class="ask-more">※ご不明点はご担当者様へお問い合わせください。 <a class="btn ghost small" href="{{ $askUrl }}">ご質問</a></p>
