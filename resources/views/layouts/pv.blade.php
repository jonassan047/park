{{-- v0.44.0 プロバイダー（先方）の画面の枠。PARK の名前と受注企業の名前を出す。PARK の画面の部品は使わない（v0.44.1） --}}
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="no-referrer">
<title>{{ $sesName !== '' ? $sesName : 'ご返事' }} | PARK</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; background: #f2f6fb; color: #1d2b3a; font-family: -apple-system, "Segoe UI", "Hiragino Sans", "Yu Gothic UI", Meiryo, sans-serif; line-height: 1.7; }
.box { max-width: 640px; margin: 0 auto; padding: 16px; }
.head { text-align: center; margin: 8px 0 16px; }
.head b { font-size: 1.1rem; }
.card { background: #fff; border: 1px solid #d5e0ec; border-radius: 10px; padding: 16px; margin-bottom: 14px; }
h1 { font-size: 1.25rem; margin: 0 0 12px; text-align: center; }
label { display: block; margin: 12px 0 4px; font-weight: 600; }
label.pick { display: flex; gap: 8px; align-items: flex-start; font-weight: 400; margin: 6px 0; }
input[type=text], input[type=date], input[type=time], input[type=number], select, textarea { width: 100%; padding: 8px; border: 1px solid #b9c8d8; border-radius: 6px; font: inherit; background: #fff; }
input[type=checkbox], input[type=radio] { margin-top: 6px; }
fieldset { border: 1px solid #d5e0ec; border-radius: 8px; margin: 10px 0; padding: 8px 12px; }
legend { font-weight: 600; padding: 0 4px; }
.grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 8px; }
.grid label { margin: 4px 0 0; font-weight: 400; font-size: .9rem; }
@media (max-width: 520px) { .grid { grid-template-columns: 1fr; } }
button, .button { display: block; width: 100%; padding: 12px; margin-top: 16px; border: 0; border-radius: 8px; background: #2f6db5; color: #fff; font: inherit; font-weight: 700; text-align: center; text-decoration: none; cursor: pointer; }
button.sub { background: #e6eef8; color: #1d4a7e; }
.error { background: #fdecec; border: 1px solid #eab0b0; color: #8f1f1f; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; }
.muted { color: #5d6f82; font-size: .9rem; }
dl { margin: 0; } dt { font-weight: 600; margin-top: 8px; } dd { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.links { text-align: center; }
.links a { margin: 0 8px; }
</style>
</head>
<body>
<div class="box">
    <div class="head muted">PARK</div>
    @if ($sesName !== '')
        <div class="head"><b>{{ $sesName }}</b>@if ($staffName !== '' && $staffName !== $sesName)<div class="muted">担当：{{ $staffName }}</div>@endif</div>
    @endif
    @if ($caseTitle !== '')
        <div class="card">
            <dl>
                <dt>件名</dt><dd>{{ $caseTitle }}</dd>
                @if ($number !== '')<dt>お問い合わせ番号</dt><dd>No.{{ $number }}</dd>@endif
                @if ($initials !== '')<dt>対象の方</dt><dd>{{ $initials }}</dd>@endif
                @if ($round)<dt>面談</dt><dd>{{ $round }}回目</dd>@endif
            </dl>
        </div>
    @endif
    @if ($errors->any())
        <div class="error">@foreach ($errors->all() as $msg)<div>{{ $msg }}</div>@endforeach</div>
    @endif
    @yield('body')
</div>
<script src="{{ asset('js/pv.js') }}"></script>
</body>
</html>
