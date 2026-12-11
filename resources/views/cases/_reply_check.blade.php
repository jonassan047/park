{{-- v0.39.0 返信内容の精査：「応募したい」の返事を提案メールにする前に、担当者が3段で確かめる（必須 → 問合せ → その他条件）。
     使う画面：応募状況一覧の詳細・応募の画面。$cm は案内メール（check_* を持つ行）。$hidden は戻り先の hidden（HTML）。
     管理者は読むだけ（ボタンを出さない。メモも出さない） --}}
@php
    $RC = \App\Services\ReplyCheck::class; // 呼び名を短くするだけ
    $viewer = auth()->user();
    $asAdmin = $viewer->role === 'admin';
    $act = !$asAdmin && $RC::canCheck($viewer, $cm);
    $next = $RC::next($cm);
    $mat = $RC::applies($cm) ? $RC::material($viewer, $cm) : null; // 精査できる立場の無い行（route=group の古い行など）は、材料を出さない
    $hidden = $hidden ?? '';
    $yes = fn ($v) => $v ? '○' : '要確認';
@endphp
@if($mat)
<x-card title="返信内容の精査" id="reply-check">
<p class="muted">エンジニアが「応募したい」と返しました。プロバイダーへ出す前に、次の3つを順に確かめます。確かめたら［確かめた］を押します（自動では済みません）。</p>
@if($RC::done($cm))<p><span class="badge ok">{{ $RC::doneText($cm) }}</span></p>@endif
<ol class="reply-check">
@foreach($RC::STEPS as $step => $label)
@php $col = $RC::COLUMNS[$step]; $isDone = !empty($cm->$col); @endphp
<li class="{{ $isDone ? 'done' : '' }}"><b>{{ $loop->iteration }}. {{ $label }}</b>
@if($isDone)<span class="badge ok">済 {{ fmt_dt($cm->$col) }}</span>@else<span class="badge info">まだ</span>@endif
@if($step === 'required')
<div class="muted">本人の答えとスキル表で、必須を満たすことを確かめます。</div>
<ul>
@php $rg = $mat['required']['groups']; $RQ = \App\Support\CaseReqs::class; @endphp
<li>{{ $RQ::H1 }}：{{ $mat['required']['skills'] ? implode('、', $mat['required']['skills']) : '—' }}</li>
<li>マッチしなかった必須（①）：{{ $mat['required']['missing'] ? implode('、', $mat['required']['missing']) : 'なし' }}</li>
@if($rg['r1x'])<li>① のうち、スキル登録に項目が無いもの（本人に確認）：{{ implode(' ／ ', $rg['r1x']) }}</li>@endif
@if($rg['r2'])<li>{{ $RQ::H2 }}（本人の回答を確かめます）：{{ implode(' ／ ', $rg['r2']) }}</li>@endif
@if($rg['r3'])<li>{{ $RQ::H3 }}（本人の回答を確かめます）：{{ implode(' ／ ', $rg['r3']) }}</li>@endif
@if($mat['required']['pref'] || $rg['prefText'] || $rg['other'])<li>尚可（アピール。足切りには使いません）：{{ implode(' ／ ', array_merge($mat['required']['pref'], $rg['prefText'], array_diff($rg['other'], $rg['prefText']))) }}</li>@endif
@unless($mat['required']['answers'])<li>本人のひとこと：{{ $mat['required']['note'] ?: '—' }}</li>@endunless
</ul>
@if($mat['required']['answers'])@include('cases._apply_answers_view', ['a' => $mat['required']['answers'], 'part' => 'required'])@endif
@elseif($step === 'question')
<div class="muted">エンジニア・プロバイダーへの問い合わせが片付いた（無ければ無し）ことを確かめます。</div>
<ul>
@forelse($mat['question']['asks'] as $a)<li>本人からの質問（{{ fmt_dt($a->created_at) }}）：{{ $a->note ?: '—' }}</li>@empty<li>本人からの質問：なし</li>@endforelse
@foreach($mat['question']['pv'] as $p)<li>プロバイダーへの問い合わせ：{{ $p->status === 'sent' ? '送信済み '.fmt_date($p->sent_at) : '下書き '.fmt_date($p->created_at) }}</li>@endforeach
<li>やり取り：{{ $mat['question']['threadN'] }}件</li>
</ul>
@if($mat['question']['pvDraft'])<p class="note">プロバイダーへの問い合わせの下書きが残っています。送るか、取りやめてから確かめてください。</p>@endif
@else
<div class="muted">開始・金額・働き方などの条件が合うことを確かめます。</div>
<ul>
<li>開始：案件 {{ fmt_date($mat['other']['start']['case']) }}　／　本人が動ける日 {{ fmt_date($mat['other']['start']['eg']) }}</li>
<li>金額：{{ $mat['other']['price'] !== '' ? $mat['other']['price'] : '—' }}　／　本人の下限 {{ man($mat['other']['min_price']) }}</li>
<li>場所・働き方：案件 {{ $mat['other']['place'] ?: '—' }}（{{ $mat['other']['case_style'] }}）　／　本人の希望 {{ $mat['other']['eg_style'] }}</li>
@if($mat['other']['app'])
@if($mat['other']['app']['start_ok'] !== null)<li>応募の画面での答え：開始に間に合う {{ $yes($mat['other']['app']['start_ok']) }}　金額 {{ $yes($mat['other']['app']['price_ok']) }}　働き方・場所 {{ $yes($mat['other']['app']['style_ok']) }}</li>@endif
<li>気になること：{{ $mat['other']['app']['note'] ?: '—' }}</li>
@endif
</ul>
@if($mat['other']['answers'])@include('cases._apply_answers_view', ['a' => $mat['other']['answers'], 'part' => 'other'])@endif
@endif
@if($act && !$isDone && $next === $step)
<form method="post" action="{{ url('/case-mails/'.$cm->id.'/check') }}" class="inline">@csrf{!! $hidden !!}<input type="hidden" name="step" value="{{ $step }}">
<input type="text" name="note" maxlength="{{ $RC::MAX_NOTE }}" placeholder="メモ（任意。貴社の中だけで見られます）" aria-label="メモ"><button class="btn small">確かめた</button></form>
@endif
</li>
@endforeach
</ol>
@if(!$asAdmin && !empty($cm->check_note))<p>メモ：{{ $cm->check_note }}</p>@endif
@if($act && !$next)<p class="muted">3段とも済みました。次の操作に進めます。</p>@endif
@if($act && (!empty($cm->check_required_at)))
<form method="post" action="{{ url('/case-mails/'.$cm->id.'/check') }}" class="inline" onsubmit="return confirm('精査をやり直しますか？ 3段とメモが空に戻ります。')">@csrf{!! $hidden !!}<input type="hidden" name="step" value="reset"><button class="btn ghost small">精査をやり直す</button></form>
@endif
@if(!$act && !$asAdmin)<p class="muted">精査を押せるのは、このエンジニアを扱う企業の担当者です。</p>@endif
@if($asAdmin)<p class="muted">管理者は見るだけです。精査は、SES の担当者が行います。</p>@endif
</x-card>
@endif
