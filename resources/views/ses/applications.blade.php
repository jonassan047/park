@extends('layouts.app', ['title' => 'エンジニア応募状況一覧', 'wide' => true])
@section('content')
{{-- 見た目は TEZZO の 261201_EG選考.xlsx（シート「EG応募選定」）のとおり：案件の行の下に、ID の列を空けて、自社のエンジニアの ID・氏名・状態を「案件」の列の中に並べ、「必須項目」から右は問合せ履歴の欄。操作と中身は、状態の文字を押して開く詳細画面（ses.application） --}}
<form method="get" action="{{ url('/ses/applications') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['progress' => '進捗案件', 'ended' => '終了案件'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
<noscript><button class="btn small">表示</button></noscript>
</form>
@include('partials.apply-sheet', ['asAdmin' => false, 'base' => '/ses/applications'])
@php $base = $filtered ? ['f' => 1, 'state' => $state] : []; $link = fn ($n) => url('/ses/applications').'?'.http_build_query($base + ['page' => $n]); @endphp
@include('partials.board-pager', ['link' => $link])
<p class="apply-count">全{{ $board['total'] }}件（10件ずつ）</p>
@endsection
