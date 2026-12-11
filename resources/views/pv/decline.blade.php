@extends('layouts.pv', ['screen' => $heading])
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}">@csrf
    <section class="card">
        <header><h2>理由をお聞かせください</h2></header>
        <div class="body">
            <label class="field"><span>理由<i>必須</i></span>
                <select name="reason" required>
                    <option value="">選んでください</option>
                    @foreach (PARK_LABELS['pvDeclineReason'] as $k => $t)<option value="{{ $k }}" @selected(old('reason') === $k)>{{ $t }}</option>@endforeach
                </select>
            </label>
            <label class="field"><span>詳しく（任意）</span><textarea name="detail" rows="5" maxlength="1000">{{ old('detail') }}</textarea></label>
        </div>
    </section>
    <div class="pv-send">
        <button class="btn big">送信する</button>
        <p class="muted">ご回答は1回だけです。</p>
    </div>
</form>
@endsection
