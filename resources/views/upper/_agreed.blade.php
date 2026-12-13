{{-- v0.56.0 ③ プロバイダーと電話などで日時を合意したとき、④を省略して⑤（決定）へ進む。
     $a：応募／$iv：今の面談／$case：案件／$styles：形式の名前／$egText：文の出し方。送り先は「プロバイダーの返事の代理記録」の kind=confirm（UpperFlow::phoneConfirm） --}}
@php
    use App\Services\UpperFlow;
    $pick = UpperFlow::selectable((int) $iv->id);   // プロバイダーが確定で選べる候補（エンジニアが参加できる候補・別案・担当者の追加）
    $reqA = $iv->attend_req ?? null;
    $askAttend = $reqA === 'either' || $reqA === null || $reqA === '';   // 同席を担当者が決めるとき（必要・不要は決まった値）
    $attendA = old('attend', $iv->staff_attend === null ? null : (string) (int) $iv->staff_attend);
    $mailOn = old('kind') === 'confirm' ? !empty(old('send_mail')) : (bool) \App\Services\PvMail::provider($case);
@endphp
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide ask-form" onsubmit="return confirm('プロバイダーの確定（④）を待たずに、面談の日時を決定します。エンジニアと担当者に知らせます。よろしいですか？')">@csrf<input type="hidden" name="kind" value="confirm">
@if ($pick->isNotEmpty())
<fieldset class="attend-pick">
    <legend>候補から選ぶ（任意）</legend>
    <p class="muted">選ぶと、日付・開始が空のときは、その候補の日時を使います。候補にない日時のときは、下に入れてください。</p>
    @foreach ($pick as $s)
        <div><input type="radio" id="agreed-slot-{{ $s->id }}" name="slot_id" value="{{ $s->id }}" @checked((string) old('slot_id') === (string) $s->id)> <label for="agreed-slot-{{ $s->id }}">{{ $egText(UpperFlow::slotText($s)) }}@if ($s->source === 'eg')（別案）@elseif ($s->source === 'staff')（担当者が追加）@endif</label></div>
    @endforeach
</fieldset>
@endif
<div class="grid3"><x-field label="日付" name="date" type="date" /><x-field label="開始" name="from" type="time" /><x-field label="終了（任意）" name="to" type="time" /></div>
<x-field label="面談の形式" name="style" type="select" blank="選んでください" :options="['online' => $styles['online'], 'onsite' => $styles['onsite']]" :value="$iv->style" required />
<x-field label="場所（対面のときは必須）" name="place" :value="$iv->place" maxlength="255" />
<x-field label="オンラインの URL など" name="online_info" :value="$iv->online_info" maxlength="255" />
<x-field label="話した相手" name="counterpart" required maxlength="100" />
@if ($askAttend)
<fieldset class="attend-pick">
    <legend>面談に、担当者は同席しますか<i>必須</i></legend>
    <input type="radio" class="seg-in" id="agreed-attend-yes" name="attend" value="1" @checked($attendA === '1') required><label class="seg" for="agreed-attend-yes">同席する</label><input type="radio" class="seg-in" id="agreed-attend-no" name="attend" value="0" @checked($attendA === '0') required><label class="seg" for="agreed-attend-no">同席しない</label>
</fieldset>
@else
<p class="attend-say">{{ $reqA === 'must' ? '担当者は同席します（プロバイダーの希望です。変えられません）' : '担当者は同席しません（プロバイダーの希望です。変えられません）' }}</p>
@endif
<x-field label="メモ（任意）" name="memo" type="textarea" rows="2" />
{{-- はじめは印を入れる。入力の直しで戻ったときは、そのときの印のまま。プロバイダーのアドレスが無いときは入れない --}}
<x-field label="プロバイダーへ確認のメール（結果の入力のリンクつき）を送る" name="send_mail" type="checkbox" :value="$mailOn ? 1 : null" />
<x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
<button class="btn">このまま送る</button>
</form>
