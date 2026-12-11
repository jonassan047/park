{{-- 案件票の中身（読み取った項目・作業内容・その他の条件）。「案件票」のカードと、「メール本文」の下の折りたたみの両方で使う --}}
<dl class="dl">
<dt>ID</dt><dd><x-code :v="$c->code" /></dd>
<dt>状態</dt><dd>{{ case_badge($c) }}</dd>
{{-- 受注 SES ではない SES・担当者：プロバイダーからの金額・金額のメモ・元請けは出さない（v0.17.0）。
     v0.45.1 仮置き K3：紹介の依頼を受けた企業には、案件の金額・元請けも見せる（config の group_handler_sees_money で止められる） --}}
@php $hideSource = $u->role === 'ses' && !\App\Services\CaseHandler::canSeeMoney($u, $c); @endphp
<dt>金額</dt><dd>@if($u->role === 'eg'){{-- エンジニアには、届いた案内メールの単価の文だけ（プロバイダーからの金額は出さない。v0.16.0） --}}{{ \App\Services\CaseMail::priceFor($c, (int) $u->engineer_id) }}@elseif($hideSource){{ \App\Services\CaseMail::priceForSes($u, $c) }}@else{{ man($c->price) }} <span class="muted">{{ $c->price_note }}</span>@endif</dd>
@if($u->role !== 'eg')@unless($hideSource)<dt>元請け</dt><dd>{{ $c->client_label ?: '—' }}</dd>@endunless<dt>受注 SES</dt><dd>@if($c->ses_name)<x-code :v="$c->ses_code ?? null" /> {{ $c->ses_name }}@else—@endif</dd>@endif
{{-- v0.45.1 先方（プロバイダー）：紹介の依頼を受けた企業にも、企業名・担当者・メールアドレスを出す（TEZZO 2026-12-09） --}}
@if(!empty($providerInfo))<dt>先方（プロバイダー）</dt><dd><x-code :v="$providerInfo->code" />　{{ $providerInfo->name }}　{{ trim($providerInfo->sei.' '.($providerInfo->mei ?? '')) }} 様　{{ $providerInfo->email }}</dd>@endif
{{-- 受注担当者（案件を登録した受注 SES の担当者）：管理者だけ（2026-12-05 TEZZO） --}}
@if($u->role === 'admin')<dt>受注担当者</dt><dd>@if($c->reg_name ?? null)<x-code :v="$c->reg_code ?? null" /> {{ $c->reg_name }}@else—@endif</dd>@endif
{{-- v0.50.0（M026）：必須は ① 必須と書かれたスキル・② 必須と書かれた条件・③ 本文から読み取った必須 に分け、その下に尚可を並べる（管理者・SES・担当者・エンジニアとも同じ分け方）。
     区分の材料は CaseReqs::groups（印の定義は CaseConfirm）。〔AI〕の印は、直せる人（管理者・受注企業）だけに出す。
     エンジニアには、スキル登録に項目が無い①と尚可の文を、今までの決まった文「ご確認ください」で出す（②③は小見出しの下） --}}
@php
$isEg = $u->role === 'eg';
$g = \App\Support\CaseReqs::groups($c);
$canEdit = \App\Support\Perms::caseEdit($u, $c);
$showAi = $u->role === 'admin' || $canEdit; // 〔AI〕の印は、管理者と受注企業だけ（振られた企業・エンジニアには出さない）
$by3 = \App\Support\CaseReqs::judgedBy3($c, $g);
@endphp
<dt>必須</dt><dd>
<div><strong>{{ \App\Support\CaseReqs::H1 }}</strong>@if($by3)　<span class="muted">（{{ \App\Support\CaseReqs::BY3 }}）</span>@endif
@if($g['r1'] || (!$isEg && $g['r1x']))
<br><x-chips :list="$g['r1']" />
@if(!$isEg && $g['r1x'])<br><span class="muted">スキル登録に項目が無いもの（エンジニアに確認）：</span><x-chips :list="$g['r1x']" />@endif
@else <span class="muted">{{ \App\Support\CaseReqs::NONE }}</span>@endif
{{-- エンジニアの画面：登録に項目が無い①は、下の「ご確認ください」に出るので、ここで案内する --}}
@if($isEg && $g['r1x'])<br><span class="muted">{{ \App\Support\CaseReqs::NO_REG }}</span>@endif
</div>
<div><strong>{{ \App\Support\CaseReqs::H2 }}</strong>
@if($g['r2'])<ul>@foreach($g['r2'] as $t)<li>{{ $t }}</li>@endforeach</ul>@else <span class="muted">{{ \App\Support\CaseReqs::NONE }}</span>@endif
</div>
<div><strong>{{ \App\Support\CaseReqs::H3 }}</strong>
@if($g['r3'])<ul>@foreach($g['r3'] as $t)<li>{{ $t }}@if($showAi && in_array($t, $g['r3ai'], true)) <span class="muted">{{ \App\Support\CaseReqs::AI_TAG }}</span>@endif</li>@endforeach</ul>@else <span class="muted">{{ \App\Support\CaseReqs::NONE }}</span>@endif
</div>
</dd>
<dt>尚可</dt><dd>
@if($g['pref'])<x-chips :list="$g['pref']" />@endif
@if(!$isEg && $g['prefText'])<ul>@foreach($g['prefText'] as $t)<li>{{ $t }}</li>@endforeach</ul>@endif
@if(!$g['pref'] && ($isEg || !$g['prefText']))<span class="muted">{{ \App\Support\CaseReqs::NONE }}</span>@endif
</dd>
{{-- ご確認ください：エンジニアの画面だけ。スキル登録に項目が無い①と、尚可の文・印の無い確認を、決まった文で出す（管理者・SES は上の必須・尚可にまとめる）。元の必須・尚可の文は、直せる人だけ --}}
@php
$confirmItems = $isEg ? array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($c->confirm_items ?? ''))), fn ($l) => $l !== '' && !in_array(\App\Support\CaseConfirm::pattern($l), [\App\Support\CaseConfirm::P2, \App\Support\CaseConfirm::P3], true))) : [];
@endphp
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
