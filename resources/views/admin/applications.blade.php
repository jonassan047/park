@extends('layouts.app', ['title' => 'エンジニア応募状況一覧', 'wide' => true])
@section('content')
{{-- SES の「エンジニア応募状況一覧」と同じ表を、全社分で見る（見るだけ）。「SES 企業」を選ぶと、その企業の SES が見ている表と同じ中身 --}}
<form method="get" action="{{ url('/admin/applications') }}" class="board-filter apply-filter"><input type="hidden" name="f" value="1">
@foreach(['progress' => '進捗案件', 'ended' => '終了案件'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
@include('partials.ses-select')
<noscript><button class="btn small">表示</button></noscript>
</form>
@include('partials.apply-sheet', ['asAdmin' => true, 'base' => '/admin/applications'])
@php $keep = ($filtered ? ['f' => 1, 'state' => $state] : []) + ($ses !== null ? ['ses' => $ses] : []); $link = fn ($n) => url('/admin/applications').'?'.http_build_query($keep + ['page' => $n]); @endphp
@include('partials.board-pager', ['link' => $link])
<p class="apply-count">全{{ $board['total'] }}件（10件ずつ）</p>
@endsection
