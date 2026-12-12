{{-- プロバイダーの返事の代理記録（電話など）。たまに使う操作なので、まとめて折りたたむ。$a・$iv・$status・$seesPv --}}
@php
    use App\Services\UpperFlow;
    $styles = PARK_LABELS['ivStyle'];
    $reasons = PARK_LABELS['pvDeclineReason'];
    // エンジニアの回答の欄（note[]）の直しで戻ったときに、同じ名前の欄に配列が入らないようにする
    $oldNote = is_string(old('note')) ? old('note') : '';
@endphp
<details class="fold"><summary>プロバイダーの返事を代わりに記録する（電話など）</summary>
<div class="fold-body">
@if ($status !== 'won')
<details><summary>面談を予定したい</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="interview">
@include('partials.slot-rows', ['name' => 'slots', 'count' => UpperFlow::MAX_SLOTS, 'open' => UpperFlow::FIRST_ROWS])
@include('pv._attend', ['attend' => $iv->attend_req ?? null, 'proxy' => true])
<x-field label="所要時間（任意）" name="duration" type="select" blank="—" :options="array_combine(UpperFlow::DURATIONS, UpperFlow::DURATIONS)" />
<x-field label="面談の形式" name="style" type="select" :options="$styles" />
<x-field label="場所（対面のときは必須）" name="place" maxlength="255" />
<x-field label="オンラインの方法・URL（任意）" name="online_info" maxlength="255" />
<x-field label="面談の中心的な議題" name="agenda" type="textarea" rows="3" required />
<label class="field"><span>連絡事項（任意）</span><textarea name="note" rows="2">{{ $oldNote }}</textarea></label>
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<button class="btn">面談の依頼を記録する</button>
</form>
</details>
<details><summary>今回は見合わせる</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="decline">
<x-field label="理由" name="reason" type="select" :options="$reasons" />
<x-field label="詳しく（任意）" name="detail" type="textarea" rows="3" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<button class="btn ghost">見合わせを記録する</button>
</form>
</details>
@endif
<details><summary>確認事項がある</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="question">
<x-field label="確認したいこと" name="body" type="textarea" rows="4" required />
<x-field label="回答の希望日（任意）" name="reply_by" type="date" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<button class="btn">確認事項を記録する</button>
</form>
</details>
@if ($iv && in_array($iv->result, ['pending', 'hold'], true))
<details><summary>面談の結果</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="result">
<x-field label="結果" name="result" type="select" blank="選んでください" :options="UpperFlow::RESULTS" required />
<p class="muted">OK のとき</p>
<div class="grid3">@if($seesPv)<x-field label="単価（万円）" name="price" type="number" step="0.1" />@endif<x-field label="開始日（OK のとき必須）" name="start_date" type="date" /><x-field label="終了日（空なら3か月）" name="end_date" type="date" /></div>
<div class="grid2"><x-field label="精算幅の下限（h）" name="settle_low" type="number" step="0.5" /><x-field label="精算幅の上限（h）" name="settle_high" type="number" step="0.5" /></div>
<x-field label="勤務形態・場所" name="workplace" maxlength="255" />
<x-field label="備考" name="remarks" type="textarea" rows="2" />
<p class="muted">次回の面談へ・確認事項あり・見送りのとき</p>
<x-field label="ひとこと（次回の面談へ）" name="comment" type="textarea" rows="2" />
<x-field label="確認したいこと（確認事項ありのとき必須）" name="body" type="textarea" rows="3" />
<x-field label="見送りの理由" name="reason" type="select" blank="—" :options="$reasons" />
<x-field label="見送りの詳しい内容" name="detail" type="textarea" rows="2" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<x-field label="面談の前ですが記録します" name="early" type="checkbox" />
<button class="btn">面談の結果を記録する</button>
</form>
</details>
@endif
</div>
</details>
