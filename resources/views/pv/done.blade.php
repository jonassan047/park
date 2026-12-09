@extends('layouts.pv')
@section('body')
<div class="card">
    <h1>承りました。</h1>
    <p>{{ $sesName }}の担当者から追ってご連絡いたします。</p>
    <p class="muted">{{ $heading }}</p>
    <dl>
        @foreach ($summary as [$label, $value])
            @if ((string) $value !== '')<dt>{{ $label }}</dt><dd>{{ $value }}</dd>@endif
        @endforeach
    </dl>
    @if ($next)
        <a class="button" href="{{ $next }}">続けて次の面談の候補をご入力ください</a>
    @endif
    <p class="muted">ありがとうございました。この画面は閉じてかまいません。</p>
</div>
@endsection
