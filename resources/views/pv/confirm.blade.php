@extends('layouts.pv', ['screen' => $heading])
@section('body')
@if ($slots->isEmpty())
    <section class="card">
        <header><h2>候補の出し直しのお願い</h2></header>
        <div class="body">
            <p>いただいた候補では、都合が合いませんでした。お手数ですが、候補の出し直しをお願いいたします。</p>
            <p class="pv-send"><a class="btn big" href="{{ url('/p/'.$token.'/reoffer') }}">候補を出し直す</a></p>
        </div>
    </section>
@else
    <form method="post" action="{{ url('/p/'.$token.'/'.$action) }}">@csrf
        <section class="card">
            <header><h2>候補を1つ選んでください</h2></header>
            <div class="body">
                @if (\App\Services\UpperFlow::attendLine($iv) !== '')<p class="note">{{ \App\Services\UpperFlow::attendLine($iv) }}</p>@endif
                @foreach ($slots as $s)
                    <label class="slot-choice">
                        <input type="radio" name="slot_id" value="{{ $s->id }}" required data-slot-pick data-date="{{ substr((string) $s->slot_date, 0, 10) }}" data-from="{{ $s->time_from }}" data-to="{{ $s->time_to }}" @checked((string) old('slot_id') === (string) $s->id)>
                        <span><b>{{ \App\Services\UpperFlow::slotText($s) }}</b>@if ($s->eg_note)<small>（{{ $s->eg_note }}）</small>@endif @if ($s->source !== 'pv')<small class="muted">［こちらからの候補］</small>@endif</span>
                    </label>
                @endforeach
            </div>
        </section>
        <section class="card">
            <header><h2>日時と形式</h2></header>
            <div class="body">
                <p class="muted">選んだ候補が日時指定なら、下の日付・時刻は<b>空のままで構いません</b>。大まかな候補を選んだときは、日付と開始の時刻をお入れください。</p>
                <div class="grid3">
                    <label class="field"><span>日付</span><input type="date" name="date" value="{{ old('date') }}"></label>
                    <label class="field"><span>開始</span><input type="time" name="from" value="{{ old('from') }}"></label>
                    <label class="field"><span>終了（任意）</span><input type="time" name="to" value="{{ old('to') }}"></label>
                </div>
                @include('pv._style', ['choices' => ['online', 'onsite'], 'style' => $iv->style, 'place' => $iv->place, 'onlineInfo' => $iv->online_info])
                <label class="field"><span>ひとこと（任意）</span><textarea name="note" rows="3" maxlength="1000">{{ old('note') }}</textarea></label>
            </div>
        </section>
        <div class="pv-send"><button class="btn big">この日時で確定する</button></div>
    </form>
@endif
<p class="pv-others">
    <a class="btn ghost small" href="{{ url('/p/'.$token.'/reoffer') }}">候補を出し直す</a>
    <a class="btn ghost small" href="{{ url('/p/'.$token.'/decline') }}">今回は見合わせる</a>
</p>
@endsection
