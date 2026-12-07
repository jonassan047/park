@extends('layouts.app', ['title' => $eg ? id_title($eg->code, $eg->name, $eg->status === 'left') : 'エンジニア契約状況一覧', 'wide' => true, 'ttlName' => $eg ? id_title($eg->code, $eg->name, $eg->status === 'left') : null, 'ttlBand' => $eg ? '実績一覧' : 'エンジニア契約状況一覧'])
@section('content')
{{-- 見た目は TEZZO の Excel（シート「契約」）のとおり：1契約が1行。ボタンは置かず、契約の詳細へは「自動更新」の文字で行く --}}
{{-- エンジニア1人の「実績一覧」（$eg があるとき）も、同じ表 --}}
<form method="get" action="{{ url($eg ? '/ses/engineers/'.$eg->id.'/results' : '/ses/contracts') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['active' => '契約期間中', 'ended' => '契約終了'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
<noscript><button class="btn small">表示</button></noscript>
</form>
@include('partials.contract-sheet', ['asAdmin' => false])
<p class="apply-count">全{{ $list->count() }}件</p>
@endsection
