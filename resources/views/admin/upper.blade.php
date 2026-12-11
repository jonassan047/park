@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])
@section('content')
{{-- SES の「上位調整一覧」と同じ表を、全社分で見る（見るだけ） --}}
<form method="get" action="{{ url('/admin/upper') }}" class="board-filter apply-filter">
@include('partials.ses-select')
<noscript><button class="btn small">表示</button></noscript>
</form>

<x-card title="担当者の番（{{ count($turns) }}件）" class="turn-card">
@if(!$turns)
<p class="muted">いま、担当者の番の応募はありません。</p>
@else
<div class="tablewrap"><table class="my-turn">
<thead><tr><th>応募</th><th>企業</th><th>エンジニア</th><th>案件</th><th>やること</th><th></th></tr></thead>
<tbody>
@foreach($turns as $t)
<tr><td><x-code :v="$t['app']" /></td><td><x-code :v="$t['ses_code']" />　{{ $t['ses_name'] }}</td><td><x-code :v="$t['eg_code']" />　{{ $t['eg_name'] }}</td><td><x-code :v="$t['case_code']" />　{{ $t['title'] }}</td>
<td class="do">{{ $t['do'] }}</td><td class="go"><a class="btn ghost small" href="{{ url($t['url']) }}">開く</a></td></tr>
@endforeach
</tbody></table></div>
@endif
</x-card>

<div class="mailbox-line">
<p><b>受信メール</b>　どの案内メールへの返信か分からない受信メール（{{ $unlinked }}件）@if($unlinked) <span class="badge warn">未紐付け</span>@endif</p>
<a class="btn ghost small" href="{{ url('/admin/inbound') }}">受信メールを見る</a>
</div>

<h2 class="section-head">すべての応募</h2>
@include('partials.upper-sheet', ['asAdmin' => true])
@php $link = fn ($n) => url('/admin/upper').'?'.http_build_query(($ses !== null ? ['ses' => $ses] : []) + ['page' => $n]); @endphp
@include('partials.board-pager', ['link' => $link])
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>プロバイダーが承認した応募を、全社分出します。面談の記録・契約は EG-ID から開く応募の画面で行います。</li>
<li>上の「担当者の番」は、担当者の操作を待っている応募です。管理者は開いて見るだけです。</li>
<li>右の記録は新しい順です。日付が「ー」のものは、日程がまだ決まっていない依頼です。</li>
<li>「SES 企業」を選ぶと、その企業の SES が見ている表と同じ中身になります。</li>
</ul></details>
@endsection
