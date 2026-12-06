{{-- 案件票の中身（読み取った項目・作業内容・その他の条件）。「案件票」のカードと、「メール本文」の下の折りたたみの両方で使う --}}
<dl class="dl">
<dt>ID</dt><dd><x-code :v="$c->code" /></dd>
<dt>状態</dt><dd>{{ badge('caseStatus', $c->status) }}</dd>
{{-- 受注 SES ではない SES・担当者：プロバイダーからの金額・金額のメモ・元請けは出さない（v0.17.0） --}}
@php $hideSource = $u->role === 'ses' && !\App\Services\CaseMail::canSend($u, $c); @endphp
<dt>金額</dt><dd>@if($u->role === 'eg'){{-- エンジニアには、届いた案内メールの単価の文だけ（プロバイダーからの金額は出さない。v0.16.0） --}}{{ \App\Services\CaseMail::priceFor($c, (int) $u->engineer_id) }}@elseif($hideSource){{ \App\Services\CaseMail::priceForSes($u, $c) }}@else{{ man($c->price) }} <span class="muted">{{ $c->price_note }}</span>@endif</dd>
{{-- v0.40.0 $summary：送信済の画面の案件票は、要約だけ（ID・状態・金額・開始・場所／働き方・必須・尚可）。全項目は［確認］の画面 --}}
@php $summary = $summary ?? false; @endphp
@if(!$summary)
@if($u->role !== 'eg')@unless($hideSource)<dt>元請け</dt><dd>{{ $c->client_label ?: '—' }}</dd>@endunless<dt>受注 SES</dt><dd>@if($c->ses_name)<x-code :v="$c->ses_code ?? null" /> {{ $c->ses_name }}@else—@endif</dd>@endif
{{-- 受注担当者（案件を登録した受注 SES の担当者）：管理者だけ（2026-12-05 TEZZO） --}}
@if($u->role === 'admin')<dt>受注担当者</dt><dd>@if($c->reg_name ?? null)<x-code :v="$c->reg_code ?? null" /> {{ $c->reg_name }}@else—@endif</dd>@endif
@endif
<dt>必須</dt><dd><x-chips :list="skill_items($c->required_skills)" /></dd>
<dt>尚可</dt><dd><x-chips :list="skill_items($c->preferred_skills)" /></dd>
@php $expReq = \App\Support\CaseExp::split($c->required_exp ?? null); $expPref = \App\Support\CaseExp::split($c->preferred_exp ?? null); @endphp
@if($expReq)<dt>必須の業務</dt><dd><x-chips :list="$expReq" /></dd>@endif
@if($expPref)<dt>尚可の業務</dt><dd><x-chips :list="$expPref" /></dd>@endif
@if($summary)
<dt>開始</dt><dd>{{ fmt_date($c->start_date) }}</dd>
<dt>場所／働き方</dt><dd>{{ $c->location ?: '—' }}／{{ lbl('workStyle', $c->work_style) }}</dd>
</dl>
@else
{{-- エンジニアに確認：マスタに無い条件。点数には使わない。全員に出す（元の必須・尚可の文は、直せる人だけ） --}}
@php $confirmItems = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) ($c->confirm_items ?? ''))))); @endphp
@if($confirmItems)<dt>{{ $u->role === 'eg' ? 'ご確認ください' : 'エンジニアに確認' }}</dt><dd>@include('cases._confirm_list', ['lines' => $confirmItems, 'code' => $c->code ?? null])</dd>@endif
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
