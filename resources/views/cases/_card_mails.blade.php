@if($mails->count() || (isset($extras) && $extras->count()) || (isset($staffReq) && $staffReq->count()))
{{-- 案内メールの記録：自社のエンジニアを扱う担当者（受注 SES・案件を振られた企業。v0.45.1）は操作もできる。管理者は読むだけ（v0.11.0）。追加の宛先は v0.15.0 --}}
<x-card :title="$mailsTitle ?? '案内済メール'">
<div id="mails"></div>
<x-table :head="$canHandle ? ['エンジニア', '送った日', '返事', 'プロバイダーからの結果報告', '記録する', '案件をくれた先へ返す書類'] : ['エンジニア', '送った日', '返事', 'プロバイダーからの結果報告']" :count="$mails->count()" :empty="$canHandle ? 'まだ送っていません。右の「エンジニアを検索」から、候補を絞ってメールを送れます。' : 'まだ送っていません。案内は、受注 SES の担当者が行います。'">
@php $replyLabels = array_merge(\App\Services\CaseMail::REPLIES, ['interested' => '応募する']); @endphp
@foreach($mails as $m)@php $sent = isset($providerMails) && $providerMails->where('case_mail_id', $m->id)->where('status', 'sent')->count(); @endphp<tr>
<td>@if($m->route === 'own' || $u->role === 'admin'){{ $m->name }} <x-code :v="$m->eg_code" />@else{{ $m->initials ?: '—' }} <span class="muted">（{{ $m->ses_name }}・PARK から）</span>@endif<div class="muted">{{ $m->score }}点・{{ \App\Services\CaseMail::MODES[$m->mode] ?? '同じ内容' }}</div>
@if(!empty($inboundN[$m->engineer_id]))<div><a href="{{ url('/inbound?case='.$c->id.'&eg='.$m->engineer_id) }}">返信メール {{ $inboundN[$m->engineer_id] }} 件</a></div>@endif</td>
<td>{{ fmt_dt($m->sent_at) }}</td>
{{-- v0.45.0 ほかの企業のエンジニアの返事は、SES・担当者には出さない（管理者には出す） --}}<td>@if($u->role === 'ses' && (int) $m->eg_ses_id !== (int) $u->ses_id)<span class="muted">—</span>@else{{ $replyLabels[$m->reply] ?? $m->reply }}@if($m->reply_note)<div class="muted">{{ $m->reply_note }}</div>@endif @if($m->reply_via === 'app')<div class="muted">（本人が画面で）</div>@endif @endif
{{-- v0.45.1 前に［受注 SES に提案を頼む］を押した記録（過去の印。今は頼まず、自社で先方へ出す） --}}
@if($m->mode === \App\Services\CaseSearch::MODE_PARTNER && $m->handoff_at)<div class="muted">（{{ fmt_date($m->handoff_at) }} に受注企業へ提案を頼みました）</div>@endif</td>
<td>@if($sent)@include('cases._result', ['m' => $m, 'canEdit' => $canHandle, 'primary' => !in_array($m->result, ['passed', 'failed'], true)])@else<span class="muted">プロバイダーへの返信を送ると、登録できます。</span>@endif</td>
@if($canHandle)<td>@if($m->route === 'own')<form method="post" action="{{ url('/case-mails/'.$m->id.'/reply') }}" class="inline">@csrf
<select name="reply" autocomplete="off">@foreach($replyLabels as $k => $t)<option value="{{ $k }}" @selected($m->reply === $k)>{{ $t }}</option>@endforeach</select>
<input name="note" value="{{ $m->reply_note }}" placeholder="返信の要点"><button class="btn ghost small">記録</button></form>@else<span class="muted">本人が PARK の画面で返事します</span>@endif</td>
@php $foreign = $u->role === 'ses' && (int) $m->eg_ses_id !== (int) $u->ses_id; /* v0.45.0 ほかの企業のエンジニアの精査・応募・書類は、SES・担当者には出さない */ @endphp
<td>@if($foreign)<span class="muted">—</span>@elseif(!$sent && \App\Services\ReplyCheck::needed($m) && \App\Services\ReplyCheck::gate($m))<a class="btn small" href="{{ url(\App\Services\ApplyBoard::detailUrl($m->case_id, $m->engineer_id, []).'#reply-check') }}">返信を精査する</a><br>{{-- v0.39.0 精査が済むまで［応募する］は出さない --}}
@elseif(isset($mailApps[$m->engineer_id]))<a class="btn {{ $sent ? 'ghost ' : '' }}small" href="{{ url('/applications/'.$mailApps[$m->engineer_id]) }}">応募する</a><br>@elseif($m->route === 'own' && $m->reply === 'interested')<x-post :action="'/case-mails/'.$m->id.'/submitted'" label="応募する" cls="small" /><br>@endif
@if(!empty($m->canThread))<a class="btn ghost small" href="{{ url('/cases/'.$c->id.'/threads/'.$m->engineer_id) }}">やり取り</a><br>@endif
@if($foreign)<span class="muted">—</span>
@elseif($m->route === 'own')<a href="{{ url('/case-mails/'.$m->id.'/doc/resume') }}">履歴書</a>・<a href="{{ url('/case-mails/'.$m->id.'/doc/careersheet') }}">業務経歴書</a>・<a href="{{ url('/case-mails/'.$m->id.'/doc/careersheet-anon') }}">業務経歴書（名前を伏せる）</a>
@elseif($m->reply === 'interested')<a href="{{ url('/case-mails/'.$m->id.'/doc/careersheet-anon') }}">業務経歴書（名前を伏せる）</a>@else<span class="muted">応募したいと返事が来たら出せます</span>@endif</td>@endif
</tr>@endforeach
</x-table>
@if($canHandle)<p class="muted">書類は、押したときの最新の内容で Excel を作ってダウンロードします。メールに添付して、案件をくれた先へ返信してください。</p>@endif
{{-- 追加の宛先（PARK に登録していない人へ送ったもの）：受注 SES の担当者と管理者だけ。管理者は読むだけ --}}
@if(isset($extras) && $extras->count())
<h3 id="extras">追加の宛先</h3>
<x-table :head="['宛先', '送った日', '返信']" :count="$extras->count()">
@foreach($extras as $x)<tr>
<td>{{ $x->name ?: '—' }}<div class="muted">{{ $x->email }}</div></td>
<td>{{ fmt_dt($x->sent_at) }}</td>
<td>@if(!empty($extraN[$x->id]))@if($canMail)<a href="{{ url('/inbound?case='.$c->id.'&extra='.$x->id) }}">返信メール {{ $extraN[$x->id] }} 件</a>@else返信メール {{ $extraN[$x->id] }} 件@endif @else<span class="muted">まだありません</span>@endif</td>
</tr>@endforeach
</x-table>
@endif
{{-- 担当者への依頼（他社の担当者に紹介をお願いしたもの。v0.16.0）：受注 SES の担当者と管理者。管理者は読むだけ。v0.45.1 出すのは企業・担当者・送った日・状態だけ --}}
@if(isset($staffReq) && $staffReq->count())
<h3 id="staffreq">担当者への依頼</h3>
<x-table :head="['企業名［担当者名］', '送った日', '状態']" :count="$staffReq->count()">
@foreach($staffReq as $t)<tr>
<td><x-code :v="$t->partner_code" /> {{ $t->partner_name }}［<x-code :v="$t->staff_code" /> {{ $t->staff_name }}］</td>
<td>{{ fmt_dt($t->sent_at) }}</td>
<td>@if($t->declined_at)<span class="muted">辞退（{{ fmt_date($t->declined_at) }}）</span>@if($t->declined_note)<div class="muted">{{ $t->declined_note }}</div>@endif @else依頼中@endif</td>
</tr>@endforeach
</x-table>
<p class="muted">紹介をお願いした企業は、その企業の案件として進めます。結果は、その企業が獲得したときにお知らせします。</p>
@endif
</x-card>
@endif
