{{-- v0.38.7 「403」の数字だけの画面を出さない（2026-12-05 TEZZO「403 はシステムとしてあり得ない」）。
     よくある原因：同じブラウザの別のタブで、ほかのアカウント・立場にログインし直したあと、前のタブで画面を開いた（ログインはブラウザで1つ）。
     いま誰で入っているかと、戻り方（自分のホーム・ログインし直す）を出す。状態コードは 403 のまま。 --}}
@php $u = auth()->user(); @endphp
@extends('layouts.app', ['title' => 'この画面は開けません'])
@section('content')
@if($u)
<div class="card">
  <p>この画面は、いまログインしている <b>{{ $u->name }}</b> さん（{{ lbl('role', $u->role) }}）では開けません。</p>
  <p class="muted">よくある理由：同じブラウザの別のタブで、ほかのアカウント（または別の立場）にログインし直した。ログインはブラウザで1つなので、前のタブの画面は、いまのアカウントで開こうとして開けなくなります。</p>
  <p>
    <a class="btn" href="{{ url($u->home()) }}">{{ $u->name }} さんのホームへ</a>
    <form method="post" action="{{ url('/logout') }}" class="inline">@csrf<button class="btn ghost">ログアウトして、ログインし直す</button></form>
  </p>
</div>
@else
<div class="card">
  <p>ログインが切れています。もう一度ログインしてください。</p>
  <p><a class="btn" href="{{ url('/login') }}">ログイン画面へ</a></p>
</div>
@endif
@endsection
