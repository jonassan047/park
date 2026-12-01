@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])
@section('content')
{{-- SES の「上位調整一覧」と同じ表を、全社分で見る（見るだけ） --}}
<form method="get" action="{{ url('/admin/upper') }}" class="board-filter apply-filter">
@include('partials.ses-select')
<noscript><button class="btn small">表示</button></noscript>
</form>
@include('partials.upper-sheet', ['asAdmin' => true])
@php $link = fn ($n) => url('/admin/upper').'?'.http_build_query(($ses !== null ? ['ses' => $ses] : []) + ['page' => $n]); @endphp
@include('partials.board-pager', ['link' => $link])
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>プロバイダーが承認した応募を、全社分出します。面談の記録・契約は EG-ID から開く応募の画面で行います。</li>
<li>右の記録は新しい順です。日付が「ー」のものは、日程がまだ決まっていない依頼です。</li>
<li>「SES 企業」を選ぶと、その企業の SES が見ている表と同じ中身になります。</li>
</ul></details>
@endsection
