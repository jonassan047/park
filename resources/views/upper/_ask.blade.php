{{-- v0.55.0 担当者が、エンジニアに日程を聞き直す（反映前の行は、はじめて聞く）。ひとことだけ。$iv：今の面談／$label：ボタンの文 --}}
@php
    $note = old('note', $iv->staff_note);
    $note = is_string($note) ? $note : '';
@endphp
<form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/ask') }}" class="ask-form">@csrf
    <label class="field"><span>エンジニアへのひとこと（任意）</span><textarea name="note" rows="3" maxlength="1000" placeholder="例：技術の質問が中心になりそうです。ご都合をもう一度教えてください。">{{ $note }}</textarea></label>
    <button class="btn big">{{ $label ?? 'エンジニアに日程を聞く' }}</button>
</form>
