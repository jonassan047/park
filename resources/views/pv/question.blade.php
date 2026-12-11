@extends('layouts.pv', ['screen' => $heading])
@section('body')
<form method="post" action="{{ url('/p/'.$token.'/'.$action) }}">@csrf
    <section class="card">
        <header><h2>確認したいことをお書きください</h2></header>
        <div class="body">
            <label class="field"><span>確認したいこと<i>必須</i></span><textarea name="body" rows="8" maxlength="2000" required>{{ old('body') }}</textarea></label>
            <label class="field"><span>回答の希望日（任意）</span><input type="date" name="reply_by" value="{{ old('reply_by') }}"></label>
        </div>
    </section>
    <div class="pv-send">
        <button class="btn big">送信する</button>
        <p class="muted">担当者より、改めてご回答いたします。</p>
    </div>
</form>
@endsection
