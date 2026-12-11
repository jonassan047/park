{{-- v0.47.0 担当者が同席を決めて、本人に相談する（相談し直しも同じ入力）。$iv：今の面談／$slots：今の候補／$label：ボタンの文
     同席のラジオと候補の一覧は同じ親の中に並べる（「同席しない」のときは、印の列を CSS で薄くする） --}}
@php
    $attend = old('attend', $iv->staff_attend === null ? null : (string) (int) $iv->staff_attend);
    $pvSlots = $slots->where('source', 'pv');
    $marked = old('staff_ok') !== null ? array_map('strval', (array) old('staff_ok')) : $pvSlots->filter(fn ($s) => (int) $s->staff_ok === 1)->pluck('id')->map(fn ($v) => (string) $v)->all();
    $note = old('note', $iv->staff_note);
    $note = is_string($note) ? $note : '';
@endphp
<form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/ask') }}" class="ask-form">@csrf
    <fieldset class="attend-pick">
        <legend>面談に、担当者は同席しますか<i>必須</i></legend>
        <input type="radio" class="seg-in" id="attend-yes" name="attend" value="1" @checked($attend === '1') required><label class="seg" for="attend-yes">同席する</label><input type="radio" class="seg-in" id="attend-no" name="attend" value="0" @checked($attend === '0') required><label class="seg" for="attend-no">同席しない</label>
        <p class="muted">先方の候補です。<b>同席するときは、ご自分が出られる候補に印</b>を付けてください。印の付いた候補だけを本人に聞きます。同席しないときは、全部の候補を聞きます。</p>
        <ul class="cand-list">
            @foreach ($pvSlots as $s)
                <li><label><span class="cand-text">{{ \App\Services\UpperFlow::slotText($s) }}</span><span class="cand-mine"><input type="checkbox" name="staff_ok[]" value="{{ $s->id }}" @checked(in_array((string) $s->id, $marked, true))> 出られる</span></label></li>
            @endforeach
        </ul>
    </fieldset>
    <label class="field"><span>本人へのひとこと（任意）</span><textarea name="note" rows="3" maxlength="1000" placeholder="例：技術の質問が中心になりそうです。ご都合を教えてください。">{{ $note }}</textarea></label>
    <button class="btn big">{{ $label ?? '本人に相談する' }}</button>
</form>
