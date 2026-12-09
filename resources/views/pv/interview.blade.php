@extends('layouts.pv')
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}" class="card">@csrf
    <h1>{{ $heading }}</h1>
    <p class="muted">面談の候補を、1つ以上（{{ \App\Services\UpperFlow::MAX_SLOTS }}つまで）お入れください。</p>
    @include('partials.slot-rows', ['name' => 'slots', 'count' => \App\Services\UpperFlow::MAX_SLOTS, 'grid' => 'grid'])
    <button type="button" class="sub" data-slot-add hidden>候補を足す</button>

    <label for="duration">所要時間（任意）</label>
    <select id="duration" name="duration">
        <option value="">—</option>
        @foreach (\App\Services\UpperFlow::DURATIONS as $t)<option value="{{ $t }}" @selected(old('duration', $iv->duration ?? null) === $t)>{{ $t }}</option>@endforeach
    </select>

    <label>面談の形式（必須）</label>
    @foreach (PARK_LABELS['ivStyle'] as $k => $t)
        <label class="pick"><input type="radio" name="style" value="{{ $k }}" required @checked(old('style', $iv->style ?? null) === $k)> {{ $t }}</label>
    @endforeach

    <label for="place">場所（対面のときは必須）</label>
    <input type="text" id="place" name="place" maxlength="255" value="{{ old('place', $iv->place ?? '') }}">
    <label for="online_info">オンラインの方法・URL（任意）</label>
    <input type="text" id="online_info" name="online_info" maxlength="255" value="{{ old('online_info', $iv->online_info ?? '') }}">
    <label for="agenda">面談の中心的な議題（必須）</label>
    <textarea id="agenda" name="agenda" rows="4" maxlength="1000" required>{{ old('agenda', $iv->request_note ?? '') }}</textarea>
    <label for="note">連絡事項（任意）</label>
    <textarea id="note" name="note" rows="3" maxlength="1000">{{ old('note') }}</textarea>
    <button>送信する</button>
    <p class="muted">ご回答は1回だけです。送信の前に内容をお確かめください。</p>
</form>
@endsection
