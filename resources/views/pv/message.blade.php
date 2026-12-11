@extends('layouts.pv', ['screen' => 'ご案内'])
@section('body')
<section class="card pv-message">
    <div class="body">
        <p>{{ $message }}</p>
        @isset($logoutNext)
            <form method="post" action="{{ url('/logout') }}">@csrf
                <input type="hidden" name="next" value="{{ $logoutNext }}">
                <button class="btn ghost">ログアウト</button>
            </form>
        @endisset
    </div>
</section>
@endsection
