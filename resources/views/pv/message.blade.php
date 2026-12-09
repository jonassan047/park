@extends('layouts.pv')
@section('body')
<div class="card">
    <p>{{ $message }}</p>
    @isset($logoutNext)
        <form method="post" action="{{ url('/logout') }}">@csrf
            <input type="hidden" name="next" value="{{ $logoutNext }}">
            <button class="sub">ログアウト</button>
        </form>
    @endisset
</div>
@endsection
