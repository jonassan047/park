{{-- v0.47.0 プロバイダー（先方）の画面の枠。PARK 本体と同じ見た目（park.css）にする。
     ログインの無い人の画面なので、メニュー・ベル・PARK の中へのリンクは置かない（ロゴもリンクにしない）。出すのは企業名・担当者名・件名・番号・イニシャル・回数だけ。
     $screen：題の行に出す画面の名前 --}}
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ $sesName !== '' ? $sesName : 'ご返事' }} | PARK</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=M+PLUS+Rounded+1c:wght@400;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/park.css') }}?v={{ filemtime(public_path('css/park.css')) }}">
</head>
<body class="pv theme-guest">
<header class="top pv-head"><div class="wrap">
    <span class="logo"><span class="logodome"><img src="{{ asset('img/dome.png') }}" alt=""></span><span class="name">PARK<small>SES とエンジニアが集う庭</small></span></span>
    @if ($sesName !== '')
        <div class="pv-from"><b>{{ $sesName }}</b>@if ($staffName !== '' && $staffName !== $sesName)<small>担当：{{ $staffName }}</small>@endif</div>
    @endif
</div></header>
<main class="wrap">
    <div class="ttl"><img class="sprig" src="{{ asset('img/sprig.jpg') }}" alt=""><h1>{{ $screen }}</h1></div>
    @if ($caseTitle !== '')
        <div class="role-hero slim" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>{{ $caseTitle }}</p></div>
        <section class="card pv-info">
            <header><h2>ご案内の内容</h2></header>
            <div class="body">
                <dl class="dl">
                    <dt>件名</dt><dd>{{ $caseTitle }}</dd>
                    @if ($number !== '')<dt>お問い合わせ番号</dt><dd>No.{{ $number }}</dd>@endif
                    @if ($initials !== '')<dt>対象の方</dt><dd>{{ $initials }}</dd>@endif
                    @if ($round)<dt>面談</dt><dd>{{ $round }}回目</dd>@endif
                </dl>
            </div>
        </section>
    @endif
    @if ($errors->any())
        <div class="flash bad" role="alert">@foreach ($errors->all() as $msg)<div>{{ $msg }}</div>@endforeach</div>
    @endif
    @yield('body')
</main>
<footer class="foot"><p><span class="mark">P</span><b>PARK</b></p><p class="muted">{{ config('park.version') }}</p></footer>
<script src="{{ asset('js/pv.js') }}?v={{ filemtime(public_path('js/pv.js')) }}"></script>
</body>
</html>
