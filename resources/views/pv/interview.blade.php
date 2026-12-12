@extends('layouts.pv', ['screen' => $heading])
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}">@csrf
    <section class="card">
        <header><h2>面談の候補</h2></header>
        <div class="body">
            <p class="muted">面談の候補を、1つ以上（{{ \App\Services\UpperFlow::MAX_SLOTS }}つまで）お入れください。</p>
            @include('partials.slot-rows', ['name' => 'slots', 'count' => \App\Services\UpperFlow::MAX_SLOTS, 'open' => \App\Services\UpperFlow::FIRST_ROWS])
        </div>
    </section>
    <section class="card">
        <header><h2>面談の形式</h2></header>
        <div class="body">
            <label class="field"><span>所要時間（任意）</span>
                <select name="duration">
                    <option value="">—</option>
                    @foreach (\App\Services\UpperFlow::DURATIONS as $t)<option value="{{ $t }}" @selected(old('duration', $iv->duration ?? null) === $t)>{{ $t }}</option>@endforeach
                </select>
            </label>
            @include('pv._style', ['choices' => array_keys(PARK_LABELS['ivStyle']), 'style' => $iv->style ?? null, 'place' => $iv->place ?? '', 'onlineInfo' => $iv->online_info ?? ''])
        </div>
    </section>
    <section class="card">
        <header><h2>担当者の同席</h2></header>
        <div class="body">
            @include('pv._attend', ['attend' => $iv->attend_req ?? null, 'who' => $sesName ?? ''])
        </div>
    </section>
    <section class="card">
        <header><h2>議題・連絡事項</h2></header>
        <div class="body">
            <label class="field"><span>面談の中心的な議題<i>必須</i></span><textarea name="agenda" rows="4" maxlength="1000" required>{{ old('agenda', $iv->request_note ?? '') }}</textarea></label>
            <label class="field"><span>連絡事項（任意）</span><textarea name="note" rows="3" maxlength="1000">{{ old('note') }}</textarea></label>
        </div>
    </section>
    <div class="pv-send">
        <button class="btn big">送信する</button>
        <p class="muted">ご回答は1回だけです。送信の前に内容をお確かめください。</p>
    </div>
</form>
@endsection
