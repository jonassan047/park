{{-- v0.55.0 ③ 担当者が、同席を決め（どちらでも良いのときだけ）、出られる候補に絞って、プロバイダーへ日程を送る。
     $iv：今の面談／$slots：今の候補／$egText：文の出し方／$big：大きいボタン
     印の列は、ラジオと同じ親の中に並べ、「同席しない」のときは CSS で薄くする（素の HTML） --}}
@php
    use App\Services\UpperFlow;
    $req = $iv->attend_req ?? null;
    $marking = !empty($req) && $req !== 'no';   // 出られる印を付けるのは、同席するとき（必要・どちらでも良い）
    $okSlots = $slots->filter(fn ($s) => $s->source === 'eg' || ($s->source === 'pv' && (int) $s->eg_ok === 1));
    $attendNow = old('attend', $iv->staff_attend === null ? null : (string) (int) $iv->staff_attend);
    $marked = old('staff_ok') !== null ? array_map('strval', (array) old('staff_ok')) : $okSlots->filter(fn ($s) => (int) $s->staff_ok === 1)->pluck('id')->map(fn ($v) => (string) $v)->all();
@endphp
<form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/send-pv') }}" class="narrow form-wide ask-form">@csrf
<fieldset class="attend-pick">
    <legend>面談に、担当者は同席しますか<i>必須</i></legend>
    @if ($req === 'must')
        <p class="attend-say">担当者は同席します（プロバイダーの希望です。変えられません）</p>
    @elseif ($req === 'no')
        <p class="attend-say">担当者は同席しません（プロバイダーの希望です。変えられません）</p>
    @else
        <input type="radio" class="seg-in" id="attend-yes{{ $big ?? false ? '' : '-sub' }}" name="attend" value="1" @checked($attendNow === '1') required><label class="seg" for="attend-yes{{ $big ?? false ? '' : '-sub' }}">同席する</label><input type="radio" class="seg-in" id="attend-no{{ $big ?? false ? '' : '-sub' }}" name="attend" value="0" @checked($attendNow === '0') required><label class="seg" for="attend-no{{ $big ?? false ? '' : '-sub' }}">同席しない</label>
        @if ($req === 'either')<p class="muted">プロバイダーは「どちらでも良い」としています。同席するかを、ご自分で決めてください。</p>@endif
    @endif
    @if ($marking && $okSlots->isNotEmpty())
        <p class="muted">エンジニアが「参加できる」とした候補（と別案）です。<b>同席するときは、ご自分が出られる候補に印</b>を付けてください。印の付いた候補だけを、プロバイダーへ送ります。</p>
        <ul class="cand-list">
            @foreach ($okSlots as $s)
                <li><label><span class="cand-text">{{ $egText(UpperFlow::slotText($s)) }}@if ($s->source === 'eg')（別案）@endif</span><span class="cand-mine"><input type="checkbox" name="staff_ok[]" value="{{ $s->id }}" @checked(in_array((string) $s->id, $marked, true))> 出られる</span></label></li>
            @endforeach
        </ul>
    @endif
</fieldset>
{{-- v0.56.0 候補の追加は、折りたたまず常に出す --}}
<h3>候補を追加する（{{ UpperFlow::MAX_EXTRA }}つまで）</h3>
<p class="muted">電話などでプロバイダー・エンジニアとまとめた日程を足せます。足した候補は、エンジニアにも確かめた前提で送ります。</p>
@include('partials.slot-rows', ['name' => 'extra', 'count' => UpperFlow::MAX_EXTRA, 'label' => '追加の候補'])
@if ($marking)
<x-field label="出られる候補が1つも無いので、候補なしで送る（プロバイダーに出し直しを頼みます）" name="none_ok" type="checkbox" />
@endif
<x-field label="プロバイダーへのひとこと（任意）" name="comment" type="textarea" rows="3" />
<x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
<button class="btn {{ ($big ?? false) ? 'big' : '' }}">プロバイダーへ日程を送る</button>
</form>
