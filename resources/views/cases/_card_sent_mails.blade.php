{{-- 送信済の画面（v0.40.0）の「案件提案先」：どのエンジニア・どの担当者に送ったかを、プロパーとグループの2つに分けて出す。
     プロパー＝自社のエンジニアへの案内（ID・氏名・メールアドレス・送信日）、グループ＝他社の担当者への紹介のお願い（SE-・企業名［CH-・担当者名］・メールアドレス・送信日）。
     自社のエンジニアを扱う企業（受注 SES・案件を振られた企業）は $mails、受注 SES はさらに $staffReq・$extras を使う。［開く］は送ったメールの本文（読むだけ） --}}
@php
$sesId = (int) $u->ses_id;
$proper = $canHandle ? $mails : collect(); // v0.45.1 案件を振られた企業も、自社のエンジニアへの案内を同じ表に出す
$state = fn ($m) => $m->eg_status === 'left' ? '（退会）' : ($m->eg_suspended_at ? '（停止中）' : '');
@endphp
<x-card title="案件提案先" id="sent-mails">
<div id="mails"></div>{{-- お知らせ・やることのリンク（#mails）の行き先 --}}
<h3>プロパー</h3>
<x-table :head="['ID', '氏名', 'メールアドレス', '送信日', '']" :count="$proper->count()" empty="まだ送っていません。">
@foreach($proper as $m)@php $mine = (int) $m->eg_ses_id === $sesId; @endphp<tr>
@if($mine)
<td><x-code :v="$m->eg_code" /></td><td>{{ $m->name }}{{ $state($m) }}</td><td>{{ $m->eg_email ?: ($m->eg_user_email ?: '—') }}</td>
@else
{{-- 自社でないエンジニア（古い行）：イニシャルだけ。ID・メールアドレスは出さない --}}
<td>—</td><td>{{ $m->initials ?: '—' }}@if(!empty($m->ses_name)) <span class="muted">（{{ $m->ses_name }}）</span>@endif</td><td>—</td>
@endif
<td>{{ fmt_dt($m->sent_at) }}</td>
<td>@if($mine)<a class="btn ghost small" href="{{ url('/case-mails/'.$m->id.'/sent') }}">開く</a> <a class="btn ghost small" href="{{ url(\App\Services\ApplyBoard::detailUrl($m->case_id, $m->engineer_id, [])) }}">状況</a>@else<span class="muted">—</span>@endif</td>
</tr>@endforeach
</x-table>
@if($canMail && isset($extras) && $extras->count())
<h4>追加の宛先</h4>
<x-table :head="['名前', 'メールアドレス', '送信日', '返信']" :count="$extras->count()">
@foreach($extras as $x)<tr><td>{{ $x->name ?: '—' }}</td><td>{{ $x->email }}</td><td>{{ fmt_dt($x->sent_at) }}</td><td>@if(!empty($extraN[$x->id]))<a href="{{ url('/inbound?case='.$c->id.'&extra='.$x->id) }}">返信メール {{ $extraN[$x->id] }} 件</a>@else<span class="muted">—</span>@endif</td></tr>@endforeach
</x-table>
@endif

<h3>グループ</h3>
@if($canMail)
<x-table :head="['ID', '企業名［担当者名］', 'メールアドレス', '送信日', '']" :count="$staffReq->count()" empty="まだ送っていません。">
@foreach($staffReq as $t)<tr>
<td><x-code :v="$t->partner_code" /></td>
<td>{{ $t->partner_name }}［<x-code :v="$t->staff_code" /> {{ $t->staff_name }}］</td>
<td>{{ $t->staff_email ?: '—' }}</td>
<td>{{ fmt_dt($t->sent_at) }}</td>
<td><a class="btn ghost small" href="{{ url('/case-referrals/'.$t->id.'/sent') }}">開く</a></td>
</tr>@endforeach
</x-table>
@else
<p class="muted">グループへのメールはありません。</p>
@endif
</x-card>
