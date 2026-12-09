{{-- 案件票の中身（読み取った項目・作業内容・その他の条件）。「案件票」のカードと、「メール本文」の下の折りたたみの両方で使う --}}
<dl class="dl">
<dt>ID</dt><dd><x-code :v="$c->code" /></dd>
<dt>状態</dt><dd>{{ badge('caseStatus', $c->status) }}</dd>
{{-- 受注 SES ではない SES・担当者：プロバイダーからの金額・金額のメモ・元請けは出さない（v0.17.0）。
     v0.45.1 仮置き K3：紹介の依頼を受けた企業には、案件の金額・元請けも見せる（config の group_handler_sees_money で止められる） --}}
@php $hideSource = $u->role === 'ses' && !\App\Services\CaseHandler::canSeeMoney($u, $c); @endphp
<dt>金額</dt><dd>@if($u->role === 'eg'){{-- エンジニアには、届いた案内メールの単価の文だけ（プロバイダーからの金額は出さない。v0.16.0） --}}{{ \App\Services\CaseMail::priceFor($c, (int) $u->engineer_id) }}@elseif($hideSource){{ \App\Services\CaseMail::priceForSes($u, $c) }}@else{{ man($c->price) }} <span class="muted">{{ $c->price_note }}</span>@endif</dd>
{{-- v0.40.0 $summary：送信済の画面の案件票は、要約だけ（ID・状態・金額・開始・場所／働き方・必須・尚可）。全項目は［詳細］の画面 --}}
@php $summary = $summary ?? false; @endphp
@if(!$summary)
@if($u->role !== 'eg')@unless($hideSource)<dt>元請け</dt><dd>{{ $c->client_label ?: '—' }}</dd>@endunless<dt>受注 SES</dt><dd>@if($c->ses_name)<x-code :v="$c->ses_code ?? null" /> {{ $c->ses_name }}@else—@endif</dd>@endif
{{-- v0.45.1 先方（プロバイダー）：紹介の依頼を受けた企業にも、企業名・担当者・メールアドレスを出す（TEZZO 2026-12-09） --}}
@if(!empty($providerInfo))<dt>先方（プロバイダー）</dt><dd><x-code :v="$providerInfo->code" />　{{ $providerInfo->name }}　{{ trim($providerInfo->sei.' '.($providerInfo->mei ?? '')) }} 様　{{ $providerInfo->email }}</dd>@endif
{{-- 受注担当者（案件を登録した受注 SES の担当者）：管理者だけ（2026-12-05 TEZZO） --}}
@if($u->role === 'admin')<dt>受注担当者</dt><dd>@if($c->reg_name ?? null)<x-code :v="$c->reg_code ?? null" /> {{ $c->reg_name }}@else—@endif</dd>@endif
@endif
{{-- v0.43.1（261208_案件.xlsx）：管理者・SES・担当者の案件票は、必須は必須で、尚可は尚可でまとめる（技術 → 業務 → 「エンジニアに確認」）。
     「エンジニアに確認」の［必須］は必須へ、［尚可］と印の無い行は尚可へ（M022・M023 と同じ分け方。M024）。エンジニアの画面は今までどおり --}}
@php
$isEg = $u->role === 'eg';
$expReq = \App\Support\CaseExp::split($c->required_exp ?? null); $expPref = \App\Support\CaseExp::split($c->preferred_exp ?? null);
$reqList = skill_items($c->required_skills); $prefList = skill_items($c->preferred_skills);
if (!$isEg) {
    $cf = \App\Support\CaseConfirm::parse($c->confirm_items ?? '');
    $reqList = array_values(array_unique(array_merge($reqList, $expReq, $cf['req'])));
    $prefList = array_values(array_diff(array_unique(array_merge($prefList, $expPref, $cf['pref'], $cf['other'])), $reqList));
}
@endphp
<dt>必須</dt><dd><x-chips :list="$reqList" /></dd>
<dt>尚可</dt><dd><x-chips :list="$prefList" /></dd>
@if($isEg && $expReq)<dt>必須の業務</dt><dd><x-chips :list="$expReq" /></dd>@endif
@if($isEg && $expPref)<dt>尚可の業務</dt><dd><x-chips :list="$expPref" /></dd>@endif
@if($summary)
<dt>開始</dt><dd>{{ fmt_date($c->start_date) }}</dd>
<dt>場所／働き方</dt><dd>{{ $c->location ?: '—' }}／{{ lbl('workStyle', $c->work_style) }}</dd>
</dl>
@else
{{-- ご確認ください：エンジニアの画面だけ。マスタに無い条件を、決まった文で出す（管理者・SES は上の必須・尚可にまとめる）。元の必須・尚可の文は、直せる人だけ --}}
@php $confirmItems = $isEg ? array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($c->confirm_items ?? ''))))) : []; @endphp
@if($confirmItems)<dt>ご確認ください</dt><dd>@include('cases._confirm_list', ['lines' => $confirmItems, 'code' => $c->code ?? null])</dd>@endif
@if(\App\Support\Perms::caseEdit($u, $c) && ($c->required_lines || $c->preferred_lines))<dt>元の文</dt><dd><details><summary>元の必須・尚可の文</summary>
@if($c->required_lines)<p><strong>必須</strong><br>{!! nl2br(e($c->required_lines)) !!}</p>@endif
@if($c->preferred_lines)<p><strong>尚可</strong><br>{!! nl2br(e($c->preferred_lines)) !!}</p>@endif
</details></dd>@endif
<dt>経験年数</dt><dd>{{ $c->min_years ? num_disp($c->min_years).'年以上' : '—' }}</dd>
<dt>働き方</dt><dd>{{ lbl('workStyle', $c->work_style) }}</dd><dt>場所</dt><dd>{{ $c->location ?: '—' }}</dd>
<dt>開始</dt><dd>{{ fmt_date($c->start_date) }}</dd><dt>期間</dt><dd>{{ $c->period ?: '—' }}</dd>
<dt>稼働</dt><dd>週{{ $c->days_per_week ?: 5 }}日</dd><dt>面談</dt><dd>{{ $c->interviews_count ?? 1 }}回</dd>
<dt>募集人数</dt><dd>{{ $c->headcount ?: 1 }}名</dd><dt>締め切り</dt><dd>{{ fmt_date($c->deadline) }}</dd>
</dl>
<h3>作業内容</h3><p>{!! nl2br(e($c->description)) !!}</p>
@if($c->conditions)<h3>その他の条件</h3><p>{!! nl2br(e($c->conditions)) !!}</p>@endif
@endif
