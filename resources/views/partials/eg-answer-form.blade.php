{{-- v0.44.0 面談の日程の回答（エンジニアの画面と、担当者の代理で同じ入力）。$action：送り先／$slots：聞かれた候補（UpperFlow::askedSlots）／$textFn：文の出し方／$comment：前のひとこと --}}
<form method="post" action="{{ url($action) }}" class="narrow form-wide">@csrf
    @foreach ($slots as $s)
        <fieldset class="answer-slot">
            <legend>{{ $textFn(\App\Services\UpperFlow::slotText($s)) }}</legend>
            <label class="check"><input type="checkbox" name="ok[]" value="{{ $s->id }}" @checked(in_array((string) $s->id, array_map('strval', (array) old('ok', (int) $s->eg_ok === 1 ? [$s->id] : [])), true))> 参加できる</label>
            <label class="field"><span>時間の希望（任意）</span><input type="text" name="note[{{ $s->id }}]" maxlength="100" value="{{ old('note.'.$s->id, $s->eg_note) }}" placeholder="例：15時以降なら参加できます"></label>
        </fieldset>
    @endforeach
    <label class="check"><input type="checkbox" name="none" value="1" @checked(old('none'))> どれも都合が合わない（別案か、ひとことを入れてください）</label>
    <h3>別の候補（任意・{{ \App\Services\UpperFlow::MAX_EXTRA }}つまで）</h3>
    @include('partials.slot-rows', ['name' => 'alts', 'count' => \App\Services\UpperFlow::MAX_EXTRA, 'open' => 1, 'label' => '別案'])
    <x-field label="ひとこと（任意。担当者の同席についてのご意見もここに）" name="comment" type="textarea" rows="3" :value="$comment" />
    <button class="btn big">回答する</button>
</form>
