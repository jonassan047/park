@extends('layouts.app', ['title' => $eg ? id_title($eg->code, $eg->name, $eg->status === 'left') : 'エンジニア契約状況一覧', 'wide' => true, 'ttlName' => $eg ? id_title($eg->code, $eg->name, $eg->status === 'left') : null, 'ttlBand' => $eg ? '実績一覧' : 'エンジニア契約状況一覧'])
@section('content')
{{-- SES の「エンジニア契約状況一覧」と同じ表を全社分で出す。右端は SES企業。エンジニア1人の「実績一覧」（$eg があるとき）も同じ表 --}}
<form method="get" action="{{ url($eg ? '/admin/engineers/'.$eg->id.'/results' : '/admin/contracts') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['active' => '契約期間中', 'ended' => '契約終了'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
@include('partials.ses-select')
<noscript><button class="btn small">表示</button></noscript>
</form>
@include('partials.contract-sheet', ['asAdmin' => true])
<p class="apply-count">全{{ $list->count() }}件</p>
@endsection
