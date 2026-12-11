@extends('layouts.pv', ['screen' => '承りました'])
@section('body')
<section class="card pv-done">
    <header><h2>{{ $heading }}</h2></header>
    <div class="body">
        <p class="pv-thanks"><b>承りました。</b>{{ $sesName }}の担当者から追ってご連絡いたします。</p>
        <dl class="dl">
            @foreach ($summary as [$label, $value])
                @if ((string) $value !== '')<dt>{{ $label }}</dt><dd class="pre">{{ $value }}</dd>@endif
            @endforeach
        </dl>
        @if ($next)
            <p class="pv-send"><a class="btn big" href="{{ $next }}">続けて次の面談の候補をご入力ください</a></p>
        @endif
        <p class="muted">ありがとうございました。この画面は閉じてかまいません。</p>
    </div>
</section>
@endsection
