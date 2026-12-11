@php
$u = auth()->user();
// 新しい配置（v0.15.0）：受注 SES の担当者だけ。ほかの人（管理者・ほかの SES・エンジニア）は今までの配置
// v0.38.8（01_Rules/ダッシュボードの表示.md の3章）：提案メールを送る前は「エンジニア情報絞込み」（紹介の依頼を受けた他社の SES・担当者も。送れるのは自社のエンジニアだけ）。
// 自社が送った後は「この案件の提案メールは送信済です」（検索の欄を出さず、そのあとの仕事の記録だけ）
$phase = $phase ?? null;
$sentView = $phase === 'sent';
$newLayout = !$sentView && ($canMail || $phase === 'search');
$partnerSearch = $newLayout && !$canMail;
@endphp
@extends('layouts.app', ['title' => id_title($c->code, $c->title), 'wide' => true, 'ttlBand' => ($newLayout ? 'エンジニア情報絞込み' : ($sentView ? 'この案件の提案メールは送信済です' : '案件情報')).'　'.id_title($c->code, $c->title)])
@section('content')
@if($newLayout)
{{-- エンジニア情報絞込み（v0.37.0、261202_エンジニア絞込み_EG選考.xlsx）：
     左＝全体メッセージ → 案件内容（右上に AI読み直し）→ エンジニアとのやり取り、右＝必須項目決定 → 尚可・エンジニア確認項目。
     その下に、左右にまたがって 案内済メール → プロバイダーへの返信 → この案件への応募（記録ができてから出る） --}}
<div class="cols"><div>
@if($c->status === 'open')
<x-card title="全体メッセージ" id="message">
<label class="field"><textarea name="message_all" form="kwForm" rows="5" maxlength="4000">{{ old('message_all', $messageAll ?? '') }}</textarea>
<small>プロバイダーの意向など、応募する人に伝えたいことを書きます。エンジニア・担当者へのメールの本文の頭に入ります。「追加」か「エンジニアを検索」を押すと保存します。</small></label>
</x-card>
@endif
@php $aiBtn = isset($ai) && !config('park.case_ai_wip') && !$ai['block'] && !($ai['job'] && in_array($ai['job']->status, ['queued', 'running'])) && in_array($c->status, ['open', 'draft']); @endphp
@if($partnerSearch && !$seesMoney)
{{-- 他社の案件：元のメール（プロバイダーの金額・名前）は出さない。案件票だけ（v0.45.1 仮置き K3 を止めたとき） --}}
<x-card title="案件内容" id="ai">@include('cases._card_case')</x-card>
@else
<x-card title="案件内容" id="ai">
<x-slot:actions>
@if($aiBtn)<x-post :action="'/cases/'.$c->id.'/ai-parse'" label="AI読み直し" cls="small" confirm="AI に必須・尚可を読み直してもらいます。終わると（1〜4分ほど）、今の必須・尚可・エンジニアに確認が AI の結果にそのまま入れ替わります。よろしいですか？" />@endif
@if(\App\Support\Perms::caseEdit($u, $c))<a class="btn ghost small" href="{{ url('/cases/'.$c->id.'/edit') }}">編集</a>@endif
</x-slot:actions>
<p class="muted">状態{{ badge('caseStatus', $c->status) }}・{{ man($c->price) }}@if(isset($ai) && $ai['block'] && !config('park.case_ai_wip'))　<small>{{ $ai['block'] }}</small>@endif</p>
@include('cases._ai_line')
@if(trim((string) $c->raw_text) !== '')<pre class="mailbody">{{ $c->raw_text }}</pre>
@else<p class="muted">元のメールはありません。</p>
<h3>作業内容</h3><p>{!! nl2br(e($c->description)) !!}</p>@endif
<details><summary>案件票（読み取った項目）</summary>
@include('cases._card_case')
</details>
</x-card>
@endif
@include('cases._card_threads')
</div><div>
@include('cases._card_keywords')
</div></div>
@if($partnerSearch)
@if(isset($referrals) && $referrals->count())@include('cases._card_referral', ['noSearchBtn' => true])@endif
@if($canSeeMails)
@include('cases._card_mails')
@include('cases._card_provider')
@endif
@else
@include('cases._card_mails')
@include('cases._card_provider')
@endif
@include('cases._card_apps')
@elseif($sentView)
{{-- この案件の提案メールは送信済です（v0.38.8）：自社の誰かが送った後。検索の欄は出さず、案件の内容とそのあとの仕事の記録 --}}
{{-- 1段目：左＝案件票（全項目。v0.47.1 で［詳細］の画面をやめて、中身をここに出した）、右＝案件提案先（プロパー・グループ）。その下に、そのあとの仕事の記録。
     受注 SES の担当者には、元の案件メールと「募集の状態」の変更も出す。送った案件は内容を直せないので、［編集］は出さない --}}
<div class="cols"><div>
<x-card title="案件票">
@include('cases._card_case')
</x-card>
@if($canMail && trim((string) $c->raw_text) !== '')
<x-card title="元の案件メール"><pre class="mailbody">{{ $c->raw_text }}</pre></x-card>
@endif
@if(\App\Support\Perms::caseEdit($u, $c))
<x-card title="募集の状態">
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline">@csrf
<x-field label="募集の状態" name="status" type="select" :options="PARK_LABELS['caseStatus']" :value="$c->status" />
<button class="btn small">変える</button></form>
<p class="muted">提案メールを送った案件は、内容は直せません。募集の状態だけ変えられます。</p>
</x-card>
@endif
</div><div>
@include('cases._card_sent_mails')
</div></div>
@if(!$canMail && isset($referrals) && $referrals->count())@include('cases._card_referral')@endif
@if($canHandle)
@include('cases._card_mails', ['mailsTitle' => '返事・結果の記録'])
@include('cases._card_provider')
@endif
@include('cases._card_threads')
@include('cases._card_apps')
@else
<div class="cols"><div>
<x-card title="案件票">
<x-slot:actions>
@if(\App\Support\Perms::caseEdit($u, $c))<a class="btn small" href="{{ url('/cases/'.$c->id.'/edit') }}">編集</a>@endif
</x-slot:actions>
@include('cases._card_case')
</x-card>
@include('cases._card_ai')
@if($u->role !== 'eg')
@include('cases._card_threads')
@endif
</div><div>

@if($u->role === 'admin')
  {{-- 管理者は案件を発信できない。案内は、受注 SES の担当者が行う（v0.11.0） --}}
  <x-card title="案内">
  @if($c->ses_name)<p class="muted">案内は、受注 SES（{{ id_title($c->ses_code, $c->ses_name) }}）の担当者が行います。</p>
  @else<p class="muted">受注 SES がまだ決まっていません。この案件は、SES の担当者が登録し直すまで案内できません。</p>@endif
  </x-card>
  <x-card title="配信済み"><x-table :head="['エンジニア', '点数', '状態', '配信日', '']" :count="$offers->count()">
  @foreach($offers as $o)<tr><td>{{ $o->name }} <x-code :v="$o->eg_code" /></td><td>{{ $o->score }}</td><td>{{ badge('offerStatus', $o->status) }}@if($o->decline_reason)<div class="muted">{{ $o->decline_reason }}</div>@endif</td><td>{{ fmt_dt($o->sent_at) }}</td>
  <td><a class="btn ghost small" href="{{ url('/cases/'.$c->id.'/threads/'.$o->engineer_id) }}">やり取り</a></td></tr>@endforeach
  </x-table></x-card>

@elseif($u->role === 'ses')
  {{-- 受注 SES ではない会社の SES・担当者：紹介の依頼（来ていれば一番上）、自社の人との相性（受注 SES の担当者は、新しい配置の「エンジニアを検索」から提案する） --}}
  @if(isset($referrals) && $referrals->count())@include('cases._card_referral')@endif
  <x-card title="エンジニアとの相性">
  @if($c->status !== 'open')<p class="muted">募集を終えた案件です。</p>
  @else
  <x-table :head="['エンジニア', '点数', 'マッチした点', '']" :count="count($rows)" empty="登録しているエンジニアがいません。">
  @foreach($rows as $row)<tr><td><a href="{{ url('/engineers/'.$row['e']->id) }}">{{ $row['e']->name }}</a> <x-code :v="$row['e']->code" /><div class="muted">稼働状況：{{ work_badge($row['e']) }}</div></td>
    <td><x-score :n="$row['score']" /></td><td><small>@php $rs = $row['reasons'] ?? []; $rq = []; $pf = []; $ot = [];
      foreach ($rs as $r) { if (str_starts_with($r, '必須 ')) $rq[] = substr($r, strlen('必須 ')); elseif (str_starts_with($r, '尚可 ')) $pf[] = substr($r, strlen('尚可 ')); else $ot[] = $r; } @endphp
    @if($rq)<b>必須</b> {{ implode(' ', $rq) }}<br>@endif
    @if($pf)<b>尚可</b> {{ implode('、', $pf) }}<br>@endif
    @foreach($ot as $o){{ $o }}<br>@endforeach
    @if(!$rs)—@endif</small></td>
    <td>@if(in_array($row['e']->id, $applied))<span class="muted">応募済み</span>@elseif(isset($offered[$row['e']->id]))<span class="muted">案内済み</span>
    @endif
    @if(in_array($row['e']->id, $applied) || isset($offered[$row['e']->id]))<a class="btn ghost small" href="{{ url('/cases/'.$c->id.'/threads/'.$row['e']->id) }}">やり取り</a>@endif</td></tr>@endforeach
  </x-table>
  @endif
  </x-card>

@else
  <x-card title="あなたとの相性"><x-score :n="$fit['score']" /><p><b>合う点：</b>{{ implode('、', $fit['reasons']) ?: '—' }}</p>
  @if($fit['missing'])<p class="bad-text"><b>足りない点：</b>{{ implode('、', $fit['missing']) }}</p>@endif</x-card>
  @if($myApp)
    <x-card title="応募済み"><p>{{ badge('appStatus', \App\Services\UpperFlow::statusFor(auth()->user(), $myApp)) }}</p><p><a class="btn" href="{{ url('/applications/'.$myApp->id) }}">選考の状況を見る</a></p></x-card>
  @elseif($c->status !== 'open')
    <x-card><p class="muted">この案件は募集を終えました。</p></x-card>
  @elseif($offer && $offer->status === 'declined')
    <x-card title="見送りました"><p class="muted">{{ $offer->decline_reason }}</p></x-card>
  @else
    <x-card title="応募する">@include('cases._eg_apply_form')</x-card>
    <x-card title="見送る">@include('cases._eg_decline_form')</x-card>
  @endif
  {{-- 応募の前でも後でも、同じ1本が続く。どの状態でも出す（書けないときは理由を出す） --}}
  <x-card title="担当者とのやり取り" id="thread">
  <p class="muted">応募の前に、案件の内容で確かめたいことを担当者に聞けます。</p>
  @include('partials.case-thread', ['threads' => $threads, 'e' => $me, 'why' => $threadWhy, 'action' => '/cases/'.$c->id.'/threads/'.$u->engineer_id])
  </x-card>
@endif
</div></div>
@if($canSeeMails)
@include('cases._card_mails')
@include('cases._card_provider')
@endif
@if($u->role !== 'eg')
@include('cases._card_apps')
@endif
@endif
<p class="backrow"><a class="btn ghost" href="{{ list_url('cases') }}">案件の一覧に戻る</a></p>
@endsection
