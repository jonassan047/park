@extends('layouts.pv')
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}" class="card">@csrf
    <h1>{{ $heading }}</h1>
    <label for="body">確認したいこと（必須）</label>
    <textarea id="body" name="body" rows="8" maxlength="2000" required>{{ old('body') }}</textarea>
    <label for="reply_by">回答の希望日（任意）</label>
    <input type="date" id="reply_by" name="reply_by" value="{{ old('reply_by') }}">
    <button>送信する</button>
    <p class="muted">担当者より、改めてご回答いたします。</p>
</form>
@endsection
