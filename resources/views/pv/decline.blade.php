@extends('layouts.pv')
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}" class="card">@csrf
    <h1>{{ $heading }}</h1>
    <label for="reason">理由（必須）</label>
    <select id="reason" name="reason" required>
        <option value="">選んでください</option>
        @foreach (PARK_LABELS['pvDeclineReason'] as $k => $t)<option value="{{ $k }}" @selected(old('reason') === $k)>{{ $t }}</option>@endforeach
    </select>
    <label for="detail">詳しく（任意）</label>
    <textarea id="detail" name="detail" rows="5" maxlength="1000">{{ old('detail') }}</textarea>
    <button>送信する</button>
    <p class="muted">ご回答は1回だけです。</p>
</form>
@endsection
