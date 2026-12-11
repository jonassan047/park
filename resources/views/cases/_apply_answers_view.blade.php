{{-- 「応募したい」のフォームの答えを読むだけで出す（v0.40.0）。$a＝ApplyAnswers::latest の戻り。
     $part＝all（全部）／required（必須の理由と確認事項の回答）／other（尚可・その他の条件とメッセージ）。同じ企業の中だけで使う --}}
@php $part = $part ?? 'all'; $yes = fn ($v) => $v ? '○' : '要確認'; @endphp
@if($a)
<ul class="apply-answers">
@if(in_array($part, ['all', 'required']))
{{-- ①②③・尚可の区別を残して並べる（M026。〔AI〕は出さない） --}}
@forelse($a['required'] ?? [] as $r)<li>{{ \App\Support\CaseReqs::ANS1 }} {{ $r['name'] }}：{{ $r['reason'] }}</li>@empty<li>必須の項目は、すべてマッチ</li>@endforelse
@foreach(\App\Support\CaseReqs::sortAnswers($a['confirm'] ?? []) as $r)<li>{{ \App\Support\CaseReqs::answerLabel((string) $r['item']) }} {{ \App\Support\CaseConfirm::plain((string) $r['item']) }}：{{ $r['answer'] }}</li>@endforeach
@endif
@if(in_array($part, ['all', 'other']))
@if(!empty($a['pref']))<li>尚可でマッチ：{{ implode('、', $a['pref']) }}</li>@endif
@if(trim((string) ($a['appeal'] ?? '')) !== '')<li>アピール：{{ $a['appeal'] }}</li>@endif
@if(isset($a['cond']))<li>条件：開始に間に合う {{ $yes($a['cond']['start_ok'] ?? false) }}　金額 {{ $yes($a['cond']['price_ok'] ?? false) }}　働き方・場所 {{ $yes($a['cond']['style_ok'] ?? false) }}</li>@endif
@if(trim((string) ($a['message'] ?? '')) !== '')<li>その他のメッセージ：{{ $a['message'] }}</li>@endif
@endif
</ul>
<p class="muted">答えた日時：{{ fmt_dt($a['at']) }}（{{ ($a['via'] ?? '') === 'app' ? '本人が画面で' : 'メールのリンクから' }}）</p>
@endif
