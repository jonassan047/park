@extends('layouts.pv', ['screen' => $heading])
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}">@csrf
    <section class="card">
        <header><h2>面談の結果をお選びください</h2></header>
        {{-- ラジオと4つの欄を同じ親の中に並べ、選んだ結果の欄だけを CSS で出す --}}
        <div class="body result-pick">
            @foreach (\App\Services\UpperFlow::RESULTS as $k => $t)
                <input type="radio" class="seg-in" id="result-{{ $k }}" name="result" value="{{ $k }}" required @checked(old('result') === $k)><label class="seg" for="result-{{ $k }}">{{ $t }}</label>
            @endforeach

            <fieldset class="r-ok">
                <legend>OK のとき</legend>
                <div class="grid2">
                    <label class="field"><span>開始日<i>必須</i></span><input type="date" name="start_date" value="{{ old('start_date') }}"></label>
                    <label class="field"><span>単価（万円・任意）</span><input type="number" name="price" step="0.1" min="0" value="{{ old('price') }}"></label>
                    <label class="field"><span>期間（月）</span>
                        <select name="months">@for ($m = 1; $m <= 6; $m++)<option value="{{ $m }}" @selected((int) old('months', 3) === $m)>{{ $m }}か月</option>@endfor</select>
                    </label>
                    <label class="field"><span>終了日（決まっていれば）</span><input type="date" name="end_date" value="{{ old('end_date') }}"></label>
                    <label class="field"><span>精算幅の下限（h）</span><input type="number" name="settle_low" step="0.5" min="0" value="{{ old('settle_low') }}"></label>
                    <label class="field"><span>精算幅の上限（h）</span><input type="number" name="settle_high" step="0.5" min="0" value="{{ old('settle_high') }}"></label>
                </div>
                <label class="field"><span>勤務形態・場所（任意）</span><input type="text" name="workplace" maxlength="255" value="{{ old('workplace') }}"></label>
                <label class="field"><span>備考（任意）</span><textarea name="remarks" rows="3" maxlength="2000">{{ old('remarks') }}</textarea></label>
            </fieldset>

            <fieldset class="r-next">
                <legend>次回の面談を調整したいとき</legend>
                <label class="field"><span>ひとこと（任意）</span><textarea name="comment" rows="3" maxlength="1000">{{ old('comment') }}</textarea></label>
                <p class="muted">送信のあと、次の面談の候補を入れる画面へ進めます。</p>
            </fieldset>

            <fieldset class="r-hold">
                <legend>確認したいことがあるとき</legend>
                <label class="field"><span>確認したいこと<i>必須</i></span><textarea name="body" rows="5" maxlength="2000">{{ old('body') }}</textarea></label>
            </fieldset>

            <fieldset class="r-decline">
                <legend>今回は見送るとき</legend>
                <label class="field"><span>理由<i>必須</i></span>
                    <select name="reason">
                        <option value="">選んでください</option>
                        @foreach (PARK_LABELS['pvDeclineReason'] as $k => $t)<option value="{{ $k }}" @selected(old('reason') === $k)>{{ $t }}</option>@endforeach
                    </select>
                </label>
                <label class="field"><span>詳しく（任意）</span><textarea name="detail" rows="3" maxlength="1000">{{ old('detail') }}</textarea></label>
            </fieldset>
        </div>
    </section>
    <div class="pv-send">
        <button class="btn big">送信する</button>
        <p class="muted">ご回答は1回だけです。</p>
    </div>
</form>
@endsection
