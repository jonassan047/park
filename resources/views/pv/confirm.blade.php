@extends('layouts.pv')
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}" class="card">@csrf
    <h1>{{ $heading }}</h1>
    @if ($slots->isEmpty())
        <p>いただいた候補では、都合が合いませんでした。お手数ですが、候補の出し直しをお願いいたします。</p>
        <a class="button" href="{{ url('/p/'.$token.'/reoffer') }}">候補を出し直す</a>
    @else
        <label>候補を1つ選んでください（必須）</label>
        @foreach ($slots as $s)
            <label class="pick">
                <input type="radio" name="slot_id" value="{{ $s->id }}" required data-slot-pick data-date="{{ substr((string) $s->slot_date, 0, 10) }}" data-from="{{ $s->time_from }}" data-to="{{ $s->time_to }}" @checked((string) old('slot_id') === (string) $s->id)>
                <span>{{ \App\Services\UpperFlow::slotText($s) }}@if ($s->eg_note)（{{ $s->eg_note }}）@endif @if ($s->source !== 'pv')<span class="muted">［こちらからの候補］</span>@endif</span>
            </label>
        @endforeach
        <div class="grid">
            <label>日付（必須）<input type="date" name="date" required value="{{ old('date') }}"></label>
            <label>開始（必須）<input type="time" name="from" required value="{{ old('from') }}"></label>
            <label>終了（任意）<input type="time" name="to" value="{{ old('to') }}"></label>
        </div>
        <label>面談の形式（必須）</label>
        @foreach (['online', 'onsite'] as $k)
            <label class="pick"><input type="radio" name="style" value="{{ $k }}" required @checked(old('style', $iv->style) === $k)> {{ lbl('ivStyle', $k) }}</label>
        @endforeach
        <label for="place">場所（対面のときは必須）</label>
        <input type="text" id="place" name="place" maxlength="255" value="{{ old('place', $iv->place) }}">
        <label for="online_info">オンラインの URL など（任意）</label>
        <input type="text" id="online_info" name="online_info" maxlength="255" value="{{ old('online_info', $iv->online_info) }}">
        <label for="note">ひとこと（任意）</label>
        <textarea id="note" name="note" rows="3" maxlength="1000">{{ old('note') }}</textarea>
        <button>この日時で確定する</button>
    @endif
</form>
<p class="links muted">
    <a href="{{ url('/p/'.$token.'/reoffer') }}">候補を出し直す</a>
    <a href="{{ url('/p/'.$token.'/decline') }}">今回は見合わせる</a>
</p>
@endsection
