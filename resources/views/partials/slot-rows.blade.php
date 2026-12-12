{{-- v0.47.0 面談の候補の入力行（プロバイダー・エンジニアの別案・担当者の追加・代理の記録で共用）。
     $name：欄の名前／$count：行の数／$open：初めから出す行の数（残りは「さらに足す」の中）／$label：行の呼び名
     指定の仕方のラジオと2つの欄は、同じ親の中に並べる（CSS だけで出し分ける。JavaScript は要らない） --}}
@php
    $label = $label ?? '候補';
    $open = min($open ?? $count, $count);
    // 入力の直しで戻ったとき、たたんだ中に入力があれば開いておく
    $filledMore = false;
    for ($i = $open; $i < $count; $i++) {
        foreach (['date', 'date_r', 'from', 'part', 'free'] as $k) if ((string) old("$name.$i.$k") !== '') $filledMore = true;
    }
@endphp
@for ($i = 0; $i < $count; $i++)
@if ($i === $open)
<details class="slot-more" @if ($filledMore) open @endif><summary>{{ $label }}をさらに足す（{{ $count }}つまで）</summary>
@endif
@php $rough = old("$name.$i.kind") === 'rough'; @endphp
<fieldset class="slot-row">
    <legend>{{ $label }}{{ $i + 1 }}</legend>
    <input type="radio" class="seg-in" id="slot-{{ $name }}-{{ $i }}-exact" name="{{ $name }}[{{ $i }}][kind]" value="exact" @checked(!$rough)><label class="seg" for="slot-{{ $name }}-{{ $i }}-exact">日時を指定</label><input type="radio" class="seg-in" id="slot-{{ $name }}-{{ $i }}-rough" name="{{ $name }}[{{ $i }}][kind]" value="rough" @checked($rough)><label class="seg" for="slot-{{ $name }}-{{ $i }}-rough">大まかに指定</label>
    <div class="slot-exact">
        <label class="field"><span>日付</span><input type="date" name="{{ $name }}[{{ $i }}][date]" value="{{ old("$name.$i.date") }}"></label>
        <label class="field"><span>開始</span><input type="time" name="{{ $name }}[{{ $i }}][from]" value="{{ old("$name.$i.from") }}"></label>
        <label class="field"><span>終了（任意）</span><input type="time" name="{{ $name }}[{{ $i }}][to]" value="{{ old("$name.$i.to") }}"></label>
    </div>
    <div class="slot-rough">
        <label class="field"><span>日付</span><input type="date" name="{{ $name }}[{{ $i }}][date_r]" value="{{ old("$name.$i.date_r") }}"></label>
        <label class="field"><span>時間帯</span>
            <select name="{{ $name }}[{{ $i }}][part]">
                <option value="">—</option>
                @foreach (PARK_LABELS['slotPart'] as $k => $t)<option value="{{ $k }}" @selected(old("$name.$i.part") === $k)>{{ $t }}</option>@endforeach
            </select>
        </label>
        <label class="field"><span>自由記述</span><input type="text" name="{{ $name }}[{{ $i }}][free]" maxlength="60" value="{{ old("$name.$i.free") }}" placeholder="例：来週の平日の午後"></label>
    </div>
</fieldset>
@endfor
@if ($count > $open)
</details>
@endif
