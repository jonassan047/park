@extends('layouts.pv')
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}" class="card">@csrf
    <h1>{{ $heading }}</h1>
    <label>結果（必須）</label>
    @foreach (\App\Services\UpperFlow::RESULTS as $k => $t)
        <label class="pick"><input type="radio" name="result" value="{{ $k }}" required @checked(old('result') === $k)> {{ $t }}</label>
    @endforeach

    <fieldset data-result="ok">
        <legend>OK のとき</legend>
        <label>単価（万円・任意）<input type="number" name="price" step="0.1" min="0" value="{{ old('price') }}"></label>
        <label>開始日（OK のとき必須）<input type="date" name="start_date" value="{{ old('start_date') }}"></label>
        <label>期間（月）
            <select name="months">@for ($m = 1; $m <= 6; $m++)<option value="{{ $m }}" @selected((int) old('months', 3) === $m)>{{ $m }}か月</option>@endfor</select>
        </label>
        <label>終了日（決まっていれば）<input type="date" name="end_date" value="{{ old('end_date') }}"></label>
        <div class="grid">
            <label>精算幅の下限（h）<input type="number" name="settle_low" step="0.5" min="0" value="{{ old('settle_low') }}"></label>
            <label>精算幅の上限（h）<input type="number" name="settle_high" step="0.5" min="0" value="{{ old('settle_high') }}"></label>
        </div>
        <label>勤務形態・場所（任意）<input type="text" name="workplace" maxlength="255" value="{{ old('workplace') }}"></label>
        <label>備考（任意）<textarea name="remarks" rows="3" maxlength="2000">{{ old('remarks') }}</textarea></label>
    </fieldset>

    <fieldset data-result="next">
        <legend>次回の面談を調整したいとき</legend>
        <label>ひとこと（任意）<textarea name="comment" rows="3" maxlength="1000">{{ old('comment') }}</textarea></label>
        <p class="muted">送信のあと、次の面談の候補を入れる画面へ進めます。</p>
    </fieldset>

    <fieldset data-result="hold">
        <legend>確認したいことがあるとき</legend>
        <label>確認したいこと（必須）<textarea name="body" rows="5" maxlength="2000">{{ old('body') }}</textarea></label>
    </fieldset>

    <fieldset data-result="decline">
        <legend>今回は見送るとき</legend>
        <label>理由（必須）
            <select name="reason">
                <option value="">選んでください</option>
                @foreach (PARK_LABELS['pvDeclineReason'] as $k => $t)<option value="{{ $k }}" @selected(old('reason') === $k)>{{ $t }}</option>@endforeach
            </select>
        </label>
        <label>詳しく（任意）<textarea name="detail" rows="3" maxlength="1000">{{ old('detail') }}</textarea></label>
    </fieldset>

    <button>送信する</button>
    <p class="muted">ご回答は1回だけです。</p>
</form>
@endsection
