{{-- エンジニア情報絞込み（受注 SES の担当者だけ。v0.37.0 で 261202_エンジニア絞込み_EG選考.xlsx の形に）
     右の列：上＝必須項目決定（検索の条件）、下＝尚可・エンジニア確認項目（検索には使わず、メールで応募する人に確かめる）。
     左の列の「全体メッセージ」は form="kwForm" でこのフォームに入る。案件の必須・尚可は変わらない --}}
@if($c->status !== 'open')
<x-card title="必須項目決定" id="keywords"><p class="muted">終了した案件です。</p></x-card>
@else
<form method="post" action="{{ url('/cases/'.$c->id.'/search') }}" id="kwForm">@csrf
<input type="hidden" name="kw" value="1">
@php
$kwBlocks = [
    ['必須項目決定', 'keywords', [
        'req' => ['必須', '「、」や改行で区切ると、いくつでも足せます。'],
    ]],
    ['尚可・エンジニア確認項目', 'kwpref', [
        'pref' => ['尚可', '「、」や改行で区切ると、いくつでも足せます。'],
        'confirm' => ['エンジニアに確認', '1行に1つ。チェックした項目はメールに入ります。①・②・③の項目は返事が必須、尚可とその他は任意（アピール）です。点数・合否には使いません。①（スキル登録に項目が無いもの）と尚可は、スキル登録に該当する項目が無い条件です。②・③は文のままの条件です。足した文は「その他」に入ります。'],
    ]],
];
@endphp
@foreach($kwBlocks as [$cardTitle, $cardId, $sections])
<x-card :title="$cardTitle" :id="$cardId">
@if($cardId === 'kwpref')<p class="muted">ここは検索の条件には使いません。チェックした項目は、メールに載せて応募する人に確かめます。</p>@endif
@foreach($sections as $side => [$label, $hint])
<h3>{{ $label }}</h3>
@if($side === 'confirm')
{{-- v0.51.0 ①（登録なし）・②・③・尚可・その他の小見出しで分ける。印の文字（［必須②］など）は出さない。〔AI〕は、紹介の依頼を受けた企業には出さない --}}
@php $showAi = !\App\Services\CaseSearch::isPartnerSide($u, $c); @endphp
@forelse(\App\Support\CaseReqs::condSections($cond['confirm']) as $sec)
<h4 class="ask-sub">{{ $sec['head'] }}</h4>
@foreach($sec['items'] as $it)
<div><label class="check"><input type="checkbox" name="on[{{ $side }}][]" value="{{ \App\Services\CaseSearch::key($it) }}" @checked(!empty($it['on']))> {{ \App\Support\CaseConfirm::plain((string) $it['name']) }}</label>@if($showAi && \App\Support\CaseConfirm::isAi((string) $it['name'])) <span class="muted">{{ \App\Support\CaseReqs::AI_TAG }}</span>@endif @if($it['src'] === 'added')<small class="muted">足した</small>@endif</div>
@endforeach
@empty
<p class="muted">項目はありません。</p>
@endforelse
@else
@forelse($cond[$side] as $it)
<div><label class="check"><input type="checkbox" name="on[{{ $side }}][]" value="{{ \App\Services\CaseSearch::key($it) }}" @checked(!empty($it['on']))> {{ $it['name'] }}</label>@if($it['kind'] === 'exp') <span class="muted">（業務）</span>@endif @if($it['src'] === 'added')<small class="muted">足した</small>@endif</div>
@empty
<p class="muted">項目はありません。</p>
@endforelse
@endif
<x-field :label="$label.'に足す'" :name="'add_'.$side" type="textarea" rows="2" :hint="$hint" />
<p><button class="btn ghost small" formaction="{{ url('/cases/'.$c->id.'/keywords') }}">追加</button></p>
@endforeach
@if($cardId === 'kwpref')
<p><button class="btn">エンジニアを検索</button></p>
<p class="muted">この検索にだけ使います。案件の必須・尚可は変わりません。チェックを外した必須は、検索に使いません。</p>
@if(\App\Services\CaseSearch::isPartnerSide($u, $c))<p class="muted">紹介の依頼を受けた案件です。提案メールを送れるのは、貴社のエンジニアだけです。</p>@endif
@endif
</x-card>
@endforeach
</form>
@endif
