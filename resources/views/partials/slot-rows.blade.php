{{-- v0.44.0 面談の候補の入力行。$name：欄の名前／$count：行の数／$grid：並べる枠の class／$label：行の呼び名 --}}
@php $grid = $grid ?? 'grid3'; $label = $label ?? '候補'; @endphp
@for ($i = 0; $i < $count; $i++)
<fieldset data-slot-row>
    <legend>{{ $label }}{{ $i + 1 }}</legend>
    <div class="{{ $grid }}">
        <label class="field"><span>指定の仕方</span>
            <select name="{{ $name }}[{{ $i }}][kind]">
                <option value="exact" @selected(old("$name.$i.kind") !== 'rough')>日時を指定</option>
                <option value="rough" @selected(old("$name.$i.kind") === 'rough')>大まかに指定</option>
            </select>
        </label>
        <label class="field"><span>日付</span><input type="date" name="{{ $name }}[{{ $i }}][date]" value="{{ old("$name.$i.date") }}"></label>
        <label class="field"><span>開始（日時指定）</span><input type="time" name="{{ $name }}[{{ $i }}][from]" value="{{ old("$name.$i.from") }}"></label>
        <label class="field"><span>終了（日時指定・任意）</span><input type="time" name="{{ $name }}[{{ $i }}][to]" value="{{ old("$name.$i.to") }}"></label>
        <label class="field"><span>時間帯（大まか）</span>
            <select name="{{ $name }}[{{ $i }}][part]">
                <option value="">—</option>
                @foreach (PARK_LABELS['slotPart'] as $k => $t)<option value="{{ $k }}" @selected(old("$name.$i.part") === $k)>{{ $t }}</option>@endforeach
            </select>
        </label>
        <label class="field"><span>自由記述（大まか）</span><input type="text" name="{{ $name }}[{{ $i }}][free]" maxlength="60" value="{{ old("$name.$i.free") }}" placeholder="例：来週の平日の午後"></label>
    </div>
</fieldset>
@endfor
