@php
$u = auth()->user();
$mailState = ['saved' => '保存のみ（送信の設定が無い）', 'queued' => '送信待ち', 'sent' => '送信済み', 'failed' => '失敗（管理者の「メール」画面で再送できます）'];
$PR = \App\Services\ProviderReply::class;
$isDocs = $pm->reply === $PR::REPLY_DOCS; // v0.60.0 書類の追加送付
$head = $isDocs ? '書類の追加送付' : ($pm->reply === 'interested' ? '応募' : 'プロバイダーへの返信'); // v0.62.2 応募の下書きの帯は「応募」（TEZZO 2026-12-14）
$fixTone = ['requested' => 'warn', 'reported' => 'warn', 'sent' => 'ok', 'cancelled' => 'mute'];
@endphp
@extends('layouts.app', ['title' => $head.($c ? '：'.id_title($c->code, $c->title) : ''), 'wide' => true, 'ttlBand' => $head.($c ? '　'.id_title($c->code, $c->title) : '')])
@section('content')
{{-- v0.54.1 2026-12-12 TEZZO（修正2）：中項目は付けず、帯（大項目）のまま。元の返信の行・（参考）・作り直す・取りやめるは無し --}}
<x-card>
<dl class="dl">
<dt>状態</dt><dd>{{ \App\Services\ProviderReply::STATUSES[$pm->status] ?? $pm->status }}</dd>
<dt>案件</dt><dd>@if($c)<x-code :v="$c->code" />　<a href="{{ url('/cases/'.$c->id) }}">{{ $c->title }}</a>@if($caseEnded) <span class="muted">（この案件は終了しています）</span>@endif @else案件の記録はありません。@endif</dd>
<dt>宛先</dt><dd>@if($pm->status === 'sent'){{ $pm->to_name }}（{{ $pm->to_email }}）
  @elseif($pv){{ $pv->name }} {{ $pv->sei }}{{ $pv->mei }} 様（{{ $pv->email }}）
  @else<span class="bad-text">案件にプロバイダーが付いていません。案件の編集でプロバイダーを選んでから送ってください。</span>@endif</dd>
<dt>エンジニア</dt><dd>@if($e && $ownEg)<x-code :v="$e->code" />　@endif{{ $egLabel }}</dd>
@if($isDocs && $parentPm)<dt>元の応募メール</dt><dd><a href="{{ url('/provider-mails/'.$parentPm->id) }}">{{ fmt_dt($parentPm->sent_at) }} に送ったメール</a></dd>@endif
@if($pm->status === 'sent')
<dt>送った日時</dt><dd>{{ fmt_dt($pm->sent_at) }}（{{ $sentBy ?: '—' }}）</dd>
<dt>メールの状態</dt><dd>{{ $outbox ? ($mailState[$outbox->status] ?? $outbox->status) : '—' }}</dd>
<dt>プロバイダーからの返信</dt><dd>@if($inboundN)<a href="{{ url(($isAdmin ? '/admin/inbound?tab=all&pm=' : '/inbound?pm=').$pm->id) }}">{{ $inboundN }} 件</a>@else<span class="muted">まだありません</span>@endif</dd>
@endif
@if($pm->status === 'discarded' && $pm->note)<dt>取りやめた理由</dt><dd>{{ $pm->note }}</dd>@endif
</dl>
<p class="muted">プロバイダーには、エンジニアはイニシャル「{{ $initials }}」で伝わります。企業名・氏名・連絡先は伝わりません。@if($withDocs)添付する履歴書・業務経歴書は、本人（または担当者）がアップロードしたファイルそのままで、氏名・連絡先が入っています。@endif</p>
</x-card>

@if($pm->status === 'draft' && $canEdit && $answers)
<x-card title="エンジニアの応募内容">
<p class="muted">本文には自動で入れていません。必要なところだけ、イニシャルで書き写してください（氏名・連絡先は書かない）。</p>
@include('cases._apply_answers_view', ['a' => $answers, 'part' => 'all'])
</x-card>
@endif

@if($pm->status === 'draft' && $canEdit)
<form method="post" id="pm-form" action="{{ url('/provider-mails/'.$pm->id) }}">@csrf
<x-card :title="$pm->reply === 'interested' ? '応募メールの本文' : 'プロバイダーへの送信本文'">
@if($u->role === 'ses' && $pm->ses_id && (int) $pm->ses_id !== (int) $u->ses_id)<div class="flash warn"><p>受注企業が作った下書きです。［作り直す］で自社の名乗りにしてください。（このまま送ると、冒頭の名乗りは自動で自社にそろえます。）</p></div>@endif
@if($caseEnded)<div class="flash warn"><p>この案件は終了しています。送るかどうかは、担当者が判断してください。</p></div>@endif
@if($leaks)<div class="flash bad"><p>本文に、エンジニアの{{ implode('・', $leaks) }}が残っています。直すか、「このまま送る」に印を付けてください。</p></div>@endif
@if($isDocs)<input type="hidden" name="reply" value="{{ $PR::REPLY_DOCS }}">
@else<x-field label="本人の意向" name="reply" type="select" :options="$intents" :value="$pm->reply" hint="意向を変えても、本文は変わりません。" />@endif
<x-field label="件名" name="subject" :value="$pm->subject" required />
<x-field label="本文" name="body" type="textarea" rows="18" :value="$pm->body" required />
@unless($withDocs)@include('provider-mails._send_foot')@endunless
</x-card>

@if($withDocs)
<x-card title="添付書類" id="docs-pick">
{{-- v0.60.1 添付書類：本人（または担当者）がアップロードした正式な書類を、［ダウンロードして確認］で確かめ、書類ごとに「添付する／不備あり／添付しない」を選ぶ --}}
<input type="hidden" name="docs_form" value="1">
@php $choices = $isDocs ? array_diff_key($PR::DOC_CHOICES, ['defect' => 1]) : $PR::DOC_CHOICES; @endphp
<div class="docs-pick">
<p class="muted">{{ $isDocs ? '本人がアップロードし直した書類を、［ダウンロードして確認］で確かめてから、添付するものを選んでください。' : '履歴書・業務経歴書を、［ダウンロードして確認］で確かめてから、書類ごとに扱いを選んでください。落ちるのは、アップロードされたファイルそのものです。不備があれば、本人にアップロードをお願いして、あとで追加のメールで送れます。' }}</p>
<div class="tablewrap"><table>
<thead><tr><th>書類</th><th>アップロードされた書類</th><th>内容（必須）</th></tr></thead>
<tbody>
@foreach($docRows as $k => $row)
@php $cur = (string) $pm->{$k.'_doc'}; @endphp
<tr>
<td><b>{{ $row['label'] }}</b></td>
<td>
@forelse($row['files'] as $f)
@php $up = $docUsers->get($f->uploaded_by); @endphp
<div>
<b>{{ $f->title }}</b>　<small class="muted">@if($f->filename !== $f->title){{ $f->filename }}　@endif（{{ max(1, round($f->size / 1024)) }}KB）　{{ fmt_dt($f->created_at) }}　上げた人：@if($up && $up->role === 'eg')本人@elseif($up)<x-code :v="$up->staff_code" /> {{ $up->name }}（代理）@endif</small>
@if($isDocs && (int) $row['afterId'] === (int) $f->id) <span class="badge ok">依頼のあとに上がった最新の版</span>@endif
<br><a class="btn small dl-must" data-k="{{ $k }}" href="{{ url('/provider-mails/'.$pm->id.'/doc/'.$k.'/'.$f->id) }}">ダウンロードして確認</a><i class="req">必須</i>
@if((int) $row['checked'] === (int) $f->id) <span class="badge ok">確認済み（この版を添付します）</span>@endif
</div>
@empty
<b class="bad-text">EG が未アップロード</b>
@endforelse
@if($row['more'] > 0)<small class="muted">ほか {{ $row['more'] }} 件は、エンジニアの詳細の「データ領域」にあります。@if($ownEg && $e)<a href="{{ url('/engineers/'.$e->id.'#docs') }}">開く</a>@endif</small><br>@endif
@if($isDocs && $row['has'] && !$row['afterId'])<small class="muted">依頼のあとのアップロードはまだありません</small><br>@endif
@if($row['newer'])<small class="bad-text">確認した版より新しい書類が上がっています。</small>@endif
</td>
@php $locked = $row['has'] && !(int) $row['checked']; @endphp<td class="doc-choice" data-k="{{ $k }}">@if($locked)<small class="muted doc-lock">先に［ダウンロードして確認］を押してください。</small>@endif<div class="doc-radios" @if($locked) hidden @endif>@foreach($choices as $v => $t)@php $off = $v === 'attach' && !$row['has']; @endphp<label class="check"><input type="radio" name="{{ $k }}_doc" value="{{ $v }}" @checked($cur === $v && !$off) @disabled($off || $locked) required> {{ $t }}</label><br>@endforeach</div>
@if(!$row['has'] && !$isDocs)<small class="muted">不備あり（修正後に送る）を選ぶと、本人にアップロードをお願いします。</small>@endif</td>
</tr>
@endforeach
</tbody></table></div>
@if(!$isDocs)
<div id="fix-note-box" @if(!in_array('defect', [$pm->resume_doc, $pm->careersheet_doc], true)) hidden @endif>
<x-field label="本人への直しのお願い（不備の内容）" name="fix_note" type="textarea" rows="3" maxlength="1000" :value="$pm->fix_note" hint="任意・1000字まで。本人に届きます。プロバイダーの名前は書かないでください。" />
</div>
@endif
</div>
@include('provider-mails._send_foot')
</x-card>
@endif
</form>
@if($withDocs)
<script>
/* 添付書類の段の見本（送るときに足す段と同じ文。ProviderReply::docsBlock）と、不備の内容の欄の出し入れ */
var PARK_DOC_LINES = @js($PR::DOC_LINES), PARK_DOC_NAMES = {resume: '履歴書', careersheet: '業務経歴書'};
/* 書類ごとの「正式な書類が有るか」。不備ありで無いときは「準備が整い次第」の文にする */
var PARK_DOC_HAS = @js(collect($docRows)->map(fn ($row) => (bool) $row['has'])->all());
function parkDocsText() {
  var f = document.getElementById('pm-form');
  if (!f) return '';
  var rs = f.elements['reply'];
  if (rs && rs.value !== 'interested' && rs.value !== 'docs') return '';
  var onlyAttach = rs && rs.value === 'docs', out = [];
  ['resume', 'careersheet'].forEach(function (k) {
    var el = f.querySelector('input[name=' + k + '_doc]:checked'), v = el ? el.value : 'none';
    if (onlyAttach && v !== 'attach') return;
    if (v === 'defect' && PARK_DOC_HAS[k] === false) v = 'missing';
    out.push(PARK_DOC_LINES[v].replace('%s', PARK_DOC_NAMES[k]));
  });
  return out.length ? '■添付書類\n' + out.join('\n') : '';
}
function parkDocsConfirm() { var t = parkDocsText(); return t ? '\n\n' + t : ''; }
function parkDocsRefresh() {
  var f = document.getElementById('pm-form'), t = parkDocsText(), box = document.getElementById('docs-preview-box'), note = document.getElementById('fix-note-box');
  document.getElementById('docs-preview').textContent = t;
  box.hidden = t === '';
  if (note) note.hidden = !f.querySelector('input[value=defect]:checked');
}
/* ［ダウンロードして確認］を押したら、その書類の「内容」の選択を出す（落とした版は、サーバーが「確認した版」にする） */
document.querySelectorAll('a.dl-must').forEach(function (a) {
  a.addEventListener('click', function () {
    var td = document.querySelector('td.doc-choice[data-k=' + a.dataset.k + ']');
    if (!td) return;
    td.querySelectorAll('input[type=radio]').forEach(function (r) { r.disabled = false; });
    var box = td.querySelector('.doc-radios'); if (box) box.hidden = false;
    var lock = td.querySelector('.doc-lock'); if (lock) lock.hidden = true;
  });
});
document.getElementById('pm-form').addEventListener('change', parkDocsRefresh);
parkDocsRefresh();
</script>
@else
<script>function parkDocsConfirm() { return ''; } /* 問い合わせ・見送りの下書きには、添付書類の欄は出ない */</script>
@endif
@else
<x-card :title="$pm->status === 'sent' ? '送信内容' : '内容'">
<p><b>{{ $pm->subject }}</b></p>
<p>{!! nl2br(e($pm->body)) !!}</p>
@if($pm->status === 'discarded' && $canEdit && !$isDocs)<x-post :action="'/provider-mails/'.$pm->id.'/redraft'" label="作り直す（下書きに戻す）" cls="ghost small" />@endif
@if($pm->status === 'sent')<p class="muted">送ったあとは直せません。プロバイダーの返事は、本文の下のリンクから PARK に届きます。</p>@endif
@if($isAdmin)<p class="muted">管理者は読むだけです。</p>@endif
</x-card>
@endif

{{-- v0.60.0 送った添付（送った時点の写し。元の書類を消しても残る） --}}
@if($pm->status === 'sent' && $attachments->count())
<x-card title="添付した書類" id="attachments">
<ul>@foreach($attachments as $a)<li>{{ $a->filename }}（{{ number_format($a->size / 1024) }} KB）　<a href="{{ url('/provider-mails/'.$pm->id.'/attachments/'.$a->id) }}">開く</a></li>@endforeach</ul>
</x-card>
@endif

{{-- v0.60.0 書類の直し（不備ありで送ったときの依頼）。担当企業の担当者は操作でき、管理者は読むだけ --}}
@if($fix)
@php $fixOpen = in_array($fix->status, \App\Services\DocFix::OPEN, true); $ru = $fixUsers->get($fix->requested_by); @endphp
<x-card title="書類の直し" id="doc-fix">
<dl class="dl">
<dt>状態</dt><dd><span class="badge {{ $fixTone[$fix->status] ?? 'mute' }}">{{ \App\Services\DocFix::STATUSES[$fix->status] ?? $fix->status }}</span>@if($fix->times > 1)（{{ $fix->times }}回目）@endif</dd>
<dt>不備の書類</dt><dd>{{ \App\Services\DocFix::docsText($fix) ?: '—' }}</dd>
<dt>不備の内容</dt><dd>@if($fix->note){!! nl2br(e($fix->note)) !!}@else<span class="muted">書いていません</span>@endif</dd>
<dt>頼んだ日・人</dt><dd>{{ fmt_dt($fix->requested_at) }}@if($ru)（<x-code :v="$ru->staff_code" /> {{ $ru->name }}）@endif</dd>
@if($fix->reported_at)<dt>本人の報告</dt><dd>{{ fmt_dt($fix->reported_at) }}@if($fix->eg_note)　{{ $fix->eg_note }}@endif</dd>@endif
@if($followPm)<dt>追加のメール</dt><dd>{{ $followPm->status === 'sent' ? fmt_dt($followPm->sent_at).' に送信' : '下書き' }}　<a href="{{ url('/provider-mails/'.$followPm->id) }}">開く</a></dd>@endif
</dl>
@if($fixEgStopped)<p class="muted">本人は停止中のため、お知らせは届きません。</p>@endif
@if($fixCanEdit && $fixOpen)
<div class="ops">
<x-post :action="'/provider-mails/'.$pm->id.'/doc-fix/followup'" label="追加のメールを作る" cls="small" :confirm="$fix->status === 'requested' ? '本人の直した報告はまだです。作りますか？' : null" />
<x-post :action="'/provider-mails/'.$pm->id.'/doc-fix/cancel'" label="取り消す" cls="ghost small" confirm="この直しの依頼を取り消します（本人にお知らせします）。よろしいですか？" />
</div>
@if($fix->status === 'reported')
<form method="post" action="{{ url('/provider-mails/'.$pm->id.'/doc-fix/rerequest') }}">@csrf
<x-field label="もう一度頼むときの不備の内容（任意）" name="note" type="textarea" rows="2" maxlength="1000" />
<button class="btn ghost small">もう一度直しを頼む</button>
</form>
@endif
<p class="muted">本人の報告を待たずに、確かめたうえで追加のメールを送ることもできます。</p>
@elseif($isAdmin)<p class="muted">管理者は読むだけです。</p>@endif
</x-card>
@endif

@if($canEdit && $pm->status === 'sent' && $pm->reply === 'interested' && $pm->engineer_id)
<x-card title="プロバイダーの返事・面談の調整">
<p class="muted">面談の日程調整は「上位調整」の画面で進めます。プロバイダーから電話で返事が来たときの記録と、返事のリンク（3択）の送り直しも、そこでできます。</p>
<x-post :action="'/provider-mails/'.$pm->id.'/upper'" label="上位調整を開く" cls="small" />
</x-card>
@endif
@if($cm && $pm->status === 'sent')
<x-card title="プロバイダーからの結果報告" id="result">
@include('cases._result', ['m' => $cm, 'canEdit' => $canEdit, 'back' => 'pm', 'backId' => $pm->id])
</x-card>
@endif
<p class="backrow">@if($c)<a class="btn ghost" href="{{ url('/cases/'.$c->id.'#provider-mails') }}">案件の画面へ</a>@endif</p>
@endsection
