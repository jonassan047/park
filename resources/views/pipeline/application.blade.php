@php $u = auth()->user(); $yes = fn ($v) => $v ? '○' : new \Illuminate\Support\HtmlString('<span class="bad-text">要確認</span>'); @endphp
@extends('layouts.app', ['title' => '選考：'.id_title($a->code, id_title($a->case_code, $a->title)), 'wide' => true, 'ttlBand' => '選考　'.id_title($a->code, id_title($a->case_code, $a->title))])
@section('content')
@php $staff = in_array($u->role, ['admin', 'ses']); $confirmed = !$cm || ($pm && $pm->status === 'sent') || in_array($a->status, \App\Services\CaseBoard::UPPER); @endphp
<div class="cols"><div>
<x-card title="応募の内容"><dl class="dl">
<dt>ID</dt><dd><x-code :v="$a->code" /></dd>
<dt>案件</dt><dd><a href="{{ url('/cases/'.$a->case_id) }}">{{ $a->title }}</a> <x-code :v="$a->case_code" /></dd>
<dt>エンジニア</dt><dd><a href="{{ url('/engineers/'.$a->engineer_id) }}">{{ $a->eg_name }}</a> <x-code :v="($u->role !== 'ses' || (int) $a->eg_ses_id === (int) $u->ses_id) ? $a->eg_code : null" />@if($u->role === 'admin' && base_role() === 'admin' && (int) $u->engineer_id === (int) $a->engineer_id) <span class="badge warn">管理者ご本人の応募</span>@endif</dd>
<dt>SES</dt><dd><x-code :v="$a->ses_code ?? null" />　{{ $a->ses_name }}</dd><dt>状態</dt><dd>{{ badge('appStatus', $a->status) }}@if($upperLink)　<a href="{{ url('/applications/'.$a->id.'/upper') }}">上位調整を開く（プロバイダーの返事・日程調整）</a>@endif</dd>
@php $caseRow = (object) ['id' => $a->case_id, 'price' => $a->case_price, 'source_ses_id' => $a->case_source_ses_id]; $showPrice = \App\Services\CaseHandler::canSeeMoney($u, $caseRow); /* 案件の金額は、受注企業と管理者だけ（振られた企業には、伝えられた単価） */ @endphp
<dt>提示の金額</dt><dd>{{ $u->role === 'eg' ? \App\Services\CaseMail::priceFor($caseRow, (int) $a->engineer_id) : ($showPrice ? man($a->proposed_price) : \App\Services\CaseMail::priceForSes($u, $caseRow)) }}</dd><dt>応募日</dt><dd>{{ fmt_dt($a->applied_at) }}</dd>
@if($a->start_ok !== null)<dt>開始に間に合う</dt><dd>{{ $yes($a->start_ok) }}</dd><dt>金額</dt><dd>{{ $yes($a->price_ok) }}</dd><dt>働き方・場所</dt><dd>{{ $yes($a->style_ok) }}</dd>@endif
<dt>気になること</dt><dd>{!! nl2br(e($a->condition_note)) ?: '—' !!}</dd>
@if($a->status === 'rejected')<dt>見送りの理由</dt><dd>{{ $a->reject_reason }} {{ $a->reject_note }}</dd>@endif
<dt>スキルシート</dt><dd><a href="{{ $sheetUrl }}" target="_blank">この案件に合わせたスキルシート</a></dd>
@if($contract)<dt>契約</dt><dd><a href="{{ url('/contracts/'.$contract->id) }}">{{ fmt_date($contract->start_date) }}〜{{ fmt_date($contract->end_date) }}@if($u->role !== 'eg')（{{ man($contract->price) }}）@endif</a> <x-code :v="$contract->code" /></dd>@endif
</dl></x-card>

</div><div>
<x-card title="経過"><ol class="timeline">@foreach($events as $ev)<li><b>{{ lbl('appStatus', $ev->status) }}</b> <small>{{ fmt_dt($ev->at) }}・{{ $ev->name }}</small>@if($ev->note && !($u->role === 'eg' && $ev->status === 'won'))<div>{{ $ev->note }}</div>@endif</li>@endforeach</ol></x-card>
@if($staff)
<x-card title="メモ・フィードバックを残す"><form method="post" action="{{ url('/applications/'.$a->id.'/note') }}">@csrf
<x-field name="note" type="textarea" rows="2" placeholder="元請けからの印象、落ちた理由など（次の応募・面談に活かす）" /><button class="btn ghost small">残す</button></form></x-card>
@endif
</div></div>

@if($cm)
{{-- v0.39.0 応募を確定させる前に、返信内容の精査（必須・問合せ・その他条件）。受注 SES の担当者だけ（エンジニアには出さない）。済むまで下書きは作れない --}}
@php
    $why = \App\Services\ReplyCheck::gate($cm); $needCheck = $why !== null;
    $showCheck = \App\Services\ReplyCheck::needed($cm) && \App\Services\ReplyCheck::applies($cm) && $u->role === 'ses' && $cm->mode !== \App\Services\CaseSearch::MODE_PARTNER && !in_array($a->status, \App\Services\CaseBoard::UPPER);
@endphp
@if($showCheck)@include('cases._reply_check', ['cm' => $cm, 'hidden' => '<input type="hidden" name="back" value="app"><input type="hidden" name="app" value="'.$a->id.'">'])@endif
<x-card title="応募を確定させる">
<p class="muted">応募をプロバイダーにメールで伝えて、確定させます。下書きを確かめてから送ります。送るまでは、面談・次の手順は出ません。</p>
@if($pm)<a class="btn small" href="{{ url('/provider-mails/'.$pm->id) }}">{{ $pm->status === 'draft' ? '応募を確定させる' : 'プロバイダーへの返信を見る' }}</a>@elseif($needCheck && $showCheck)<p class="muted">先に、上の返信内容の精査（必須・問合せ・その他条件）を済ませてください。済むと［応募を確定させる］が押せます。</p>
@elseif($needCheck)<p class="muted">{{ $why }} <a href="{{ url('/cases/'.$a->case_id.'#mails') }}">案件の画面の「案件提案先」へ</a></p>@else<x-post :action="'/case-mails/'.$cm->id.'/provider-draft'" label="応募を確定させる" />@endif
</x-card>
@endif


@if($confirmed)
<x-card title="面談"><x-table :head="['回', '日時', '場所', '結果', '']" :count="$ivs->count()" empty="まだ面談はありません。">
@foreach($ivs as $iv)<tr><td>{{ $iv->round }}回目</td><td>{{ fmt_dt($iv->scheduled_at) }}</td><td>{{ $iv->place }}</td><td>{{ badge('ivResult', $iv->result) }}@if(!empty($iv->stage)) {{ badge('ivStage', $iv->stage) }}@endif</td><td>@if($u->role === 'eg' && ($iv->stage ?? null) === 'pv_offered')<a class="btn ghost small" href="{{ url('/eg/interviews/'.$iv->id.'/answer') }}">依頼の内容を見る</a> @elseif($u->role === 'eg' && ($iv->stage ?? null) === 'eg_asked')<a class="btn small" href="{{ url('/eg/interviews/'.$iv->id.'/answer') }}">日程を回答する</a> @elseif($u->role === 'eg' && ($iv->stage ?? null) === 'eg_answered')<a class="btn ghost small" href="{{ url('/eg/interviews/'.$iv->id.'/answer') }}">回答を直す</a> @endif<a href="{{ url('/interviews/'.$iv->id) }}">Q&A・結果</a></td></tr>@endforeach
</x-table></x-card>

@if($staff && $open && $locked)
<x-card title="次の手順"><p>この応募は、受注企業の担当者が上位調整で進めています。</p>
@if($upperLink)<a class="btn small" href="{{ url('/applications/'.$a->id.'/upper') }}">上位調整を開く</a>@endif</x-card>
@elseif($staff && $open)
<x-card title="次の手順">
@if($a->status === 'applied')
  <p>1. 案件に合わせたスキルシート（<a href="{{ $sheetUrl }}" target="_blank">名前を伏せた版</a>）を確かめて、元請けに提出します。</p>
  <x-post :action="'/applications/'.$a->id.'/status'" label="スキルシートを提出した" :fields="['status' => 'submitted']" />
@elseif($a->status === 'submitted')
  <p>書類の結果が出たら記録します。</p><p class="muted">プロバイダーが承認したら押します。上位調整一覧に出ます。</p><x-post :action="'/applications/'.$a->id.'/status'" label="書類が通過した" :fields="['status' => 'doc_passed']" />
@elseif($a->status === 'interview')
  <p>面談の結果は、面談の画面（Q&A・結果）で記録します。</p>
@elseif($a->status === 'interviewed')
  <p>面談を通過しました。次の面談を設定するか、契約を記録します。</p>
@endif
@if(in_array($a->status, ['applied', 'submitted', 'doc_passed', 'interview', 'interviewed']))
  <form id="interview" method="post" action="{{ url('/applications/'.$a->id.'/interview') }}">@csrf<h3>面談依頼が来た（{{ $ivs->count() + 1 }}回目）</h3>
  @include('partials.iv-fields')
  <div class="grid2"><x-field label="日時（決まっていなければ空）" name="scheduled_at" type="datetime-local" /><x-field label="場所・URL" name="place" placeholder="オンライン（URL は追って）" /></div>
  <x-field label="主旨（プロバイダーが確かめたいこと）" name="request_note" type="textarea" rows="3" :placeholder='"Spring Boot での設計の経験
リーダー経験の有無"' />
  <p class="muted">記録すると、案件とエンジニアのスキルを突き合わせて<b>面談スクリプト</b>（想定質問と答え方）を作り、エンジニア・SES・管理者に知らせます。</p><button class="btn">面談依頼を記録する</button></form>
@endif
@if(in_array($a->status, ['interview', 'interviewed']))
  <form id="contract" method="post" action="{{ url('/applications/'.$a->id.'/contract') }}" onsubmit="return confirm('契約として記録し、エンジニアと SES に知らせます。よろしいですか？')">@csrf<h3>契約する</h3>
  <div class="grid3"><x-field label="契約の金額（万円／月）" name="price" type="number" step="0.5" :value="num_disp($a->proposed_price ?: ($showPrice ? $a->case_price : null))" required />
  <x-field label="開始日" name="start_date" type="date" :value="$a->case_start ?: today_str()" required /><x-field label="契約の終わり（空なら3か月）" name="end_date" type="date" /></div>
  <button class="btn">契約する</button></form>
@endif
<hr>
<form method="post" action="{{ url('/applications/'.$a->id.'/status') }}">@csrf<input type="hidden" name="status" value="rejected">
<x-field label="見送りの理由" name="reason" type="select" :options="array_combine(PARK_REJECT_REASONS, PARK_REJECT_REASONS)" />
<x-field label="くわしく（次に活かすため1行で）" name="note" /><button class="btn ghost">見送りにする</button></form>
</x-card>
@elseif($u->role === 'eg' && $open)
<x-card title="応募の取り下げ"><form method="post" action="{{ url('/applications/'.$a->id.'/withdraw') }}" onsubmit="return confirm('応募を取り下げますか？')">@csrf
<x-field label="理由" name="note" required /><button class="btn ghost">取り下げる</button></form></x-card>
@endif
@endif
<p class="backrow"><a class="btn ghost" href="{{ list_url('applications') }}">{{ $u->role === 'eg' ? '上位調整に戻る' : '応募・選考の一覧に戻る' }}</a></p>
@endsection
