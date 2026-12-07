@extends('layouts.app', ['title' => id_title($s->code, $s->name, $s->status === 'left'), 'wide' => true, 'ttlName' => id_title($s->code, $s->name, $s->status === 'left'), 'ttlBand' => '企業情報'])
@section('content')
<div class="cols"><div>
<x-card title="企業情報"><x-slot:actions>@if($s->status === 'active')<x-post :action="'/admin/ses/'.$s->id.'/suspend'" label="停止" cls="ghost small" confirm="停止すると、この SES の担当者はログインできなくなります。" />@endif
@if($s->status === 'suspended')<x-post :action="'/admin/ses/'.$s->id.'/resume'" label="再開" cls="small" confirm="この SES を再開します。担当者がログインできるようになります。" />@endif
@if($s->status !== 'left')<x-post :action="'/admin/ses/'.$s->id.'/delete'" label="退会" cls="danger small" confirm="この SES と所属エンジニアを退会済みにします。全員ログインできなくなります（記録は残ります）。よろしいですか？" />@endif
@if($s->status === 'pending')<a class="btn ghost small" href="{{ url('/admin/ses/'.$s->id.'/approve') }}">承認する（内容を確かめて仮登録）</a>@endif
@if($s->status === 'provisional' && $s->rep_user_id)<x-post :action="'/people/'.$s->rep_user_id.'/resend'" label="送り直し" cls="ghost small" confirm="PARK窓口担当者に、仮登録のご案内を送り直します。前のリンクは使えなくなります。" />
<x-post :action="'/people/'.$s->rep_user_id.'/cancel'" label="取り消し" cls="danger small" confirm="この仮登録を取り消します。仮登録の行が消え、元に戻せません。よろしいですか？" />@endif
<a class="btn small" href="{{ url('/admin/ses/'.$s->id.'/edit') }}">{{ $s->status === 'provisional' ? '仮登録の内容を直す' : '編集' }}</a>
</x-slot:actions><dl class="dl">
<dt>ID</dt><dd><x-code :v="$s->code" /></dd>
<dt>参加状況</dt><dd>{{ badge('sesStatus', $s->status) }}</dd><dt>PARK窓口担当者</dt><dd><x-code :v="$repCode" /> {{ $repName ?: '—' }}</dd>
<dt>企業代表者</dt><dd>@if(!empty($s->ceo_same) && $repCode)<x-code :v="$repCode" /> @endif{{ ceo_label($s) }}</dd>
<dt>メール</dt><dd>{{ $s->email ?: '—' }}</dd><dt>電話</dt><dd>{{ $s->phone ?: '—' }}</dd><dt>所在地</dt><dd>{{ postal_address($s->postal_code, $s->address) }}</dd>
<dt>人数</dt><dd>{{ $s->employees ?? '—' }}</dd><dt>得意な分野</dt><dd>{{ $s->strengths ?: '—' }}</dd><dt>ひとこと</dt><dd>{!! nl2br(e($s->message)) ?: '—' !!}</dd>
<dt>守秘義務への同意</dt><dd>{{ fmt_dt($s->agreed_at) }}</dd><dt>参加日</dt><dd>{{ fmt_date($s->joined_at) }}</dd><dt>メモ</dt><dd>{!! nl2br(e($s->notes)) ?: '—' !!}</dd>
</dl>
<x-status-legend kind="ses" />
<p><a class="btn ghost" href="{{ url('/admin/ses?view=company') }}">SES・担当者一覧に戻る</a></p>
</x-card>
</div><div>
@include('partials.left-toggle')
<x-card title="担当者"><x-slot:actions>@if($s->status === 'active')<a class="btn small reg" href="{{ url('/admin/ses/'.$s->id.'/users/new') }}">一般担当者を登録</a>@endif</x-slot:actions>
@if($noUsable === 'stopped')<p class="bad-text">使える担当者がいません。止めている担当者を再開するか、一般担当者を登録してください。</p>@endif
@if($noUsable === 'left')<p class="bad-text">使える担当者がいません。一般担当者を登録してください。</p>@endif
@if($usersShown->count() + $dualAdminsShown->count() || !$staffLeft['hidden'])
<x-table :head="['ID', '名前', 'メール', '登録状況', '最終ログイン', '']" :count="$usersShown->count() + $dualAdminsShown->count()">
@foreach($usersShown as $u)@php
$state = user_state($u);
$base = '/admin/ses/'.$s->id.'/users/'.$u->id;
$isRepRow = (int) $u->id === (int) $s->rep_user_id || (int) $u->id === (int) $s->next_rep_user_id; // PARK窓口担当者（次の人も）は、交代のあとでなければ止められない
@endphp<tr @class(['is-left' => is_left_row('staff', $u)])><td><x-code :v="$u->staff_code" /></td><td>{{ $u->name }}@if((int) $u->id === (int) $s->rep_user_id) <span class="badge info">PARK窓口担当者</span>@elseif((int) $u->id === (int) $s->next_rep_user_id) <span class="badge info">次のPARK窓口担当者</span>@endif
@if($u->engineer_id) <a class="badge info" href="{{ url('/engineers/'.$u->engineer_id) }}">エンジニア兼任</a>@endif</td><td>{{ account_mail($u) }}</td><td>{{ $state }}</td>
<td>{{ fmt_dt($u->last_login) }}</td><td>@if(is_provisional_state($state))<x-post :action="'/people/'.$u->id.'/resend'" label="送り直し" cls="ghost small" />
<a class="btn ghost small" href="{{ url('/people/'.$u->id.'/edit') }}">仮登録の内容を直す</a>
@if((int) $s->rep_user_id !== (int) $u->id)<x-post :action="'/people/'.$u->id.'/cancel'" label="取り消し" cls="danger small" confirm="この仮登録を取り消します。元に戻せません。よろしいですか？" />@endif @endif
@if(!$isRepRow && $state === PARK_ST_SUSPENDED)<x-post :action="$base.'/resume'" label="再開" cls="small" :confirm="$u->name.' さんを再開します。'" />
@elseif(!$isRepRow && empty($u->left_at))<x-post :action="$base.'/suspend'" label="停止" cls="ghost small" :confirm="$u->name.' さんを停止します。ログインできなくなります（再開できます）。'" />@endif
@if(!$isRepRow && empty($u->left_at))<x-post :action="$base.'/delete'" label="退会" cls="danger small" :confirm="$u->name.' さんを退会済みにします。ログインできなくなり、元に戻せません（記録は残ります）。よろしいですか？'" />@endif
<a class="btn small" href="{{ url($base) }}">詳細</a></td></tr>@endforeach
{{-- 担当者を兼ねている管理者。企業からは止められない（やめるのは本人だけ）ので、止めるボタンは出さない --}}
@foreach($dualAdminsShown as $a)<tr @class(['is-left' => is_left_row('staff', $a)])><td><x-code :v="$a->staff_code" /></td><td>{{ $a->name }} <span class="badge warn">管理者（兼任）</span></td><td>{{ account_mail($a) }}</td><td>{{ user_state($a) }}</td>
<td>{{ fmt_dt($a->last_login) }}</td><td><a class="btn small" href="{{ url('/admin/admins/'.$a->id) }}">詳細</a></td></tr>@endforeach
</x-table>
@endif
<x-status-legend kind="account" />
@include('partials.left-note', $staffLeft)
{{-- 自分がこの企業の担当者を兼ねる・やめる（自分のことだけ。K5） --}}
@if((int) $me->ses_id === (int) $s->id)
<p class="muted">あなたは、この企業の担当者を兼ねています。ログインのとき「一般担当者（{{ $s->name }}）」を選ぶと、この企業の担当者として案件の案内などができます。</p>
<x-post :action="'/admin/ses/'.$s->id.'/staff-dual/stop'" label="兼任をやめる" cls="ghost small" confirm="この企業の担当者を兼ねるのをやめます。この企業の担当者にお知らせが届きます。よろしいですか？" />
@elseif($s->status === 'active')
<x-post :action="'/admin/ses/'.$s->id.'/staff-dual'" label="この企業の担当者を兼ねる" cls="small" confirm="あなたが、この企業の担当者を兼ねます。この企業の担当者に、お知らせとメールが届きます。兼ねられるのは1社だけです。よろしいですか？" />
@endif
</x-card>
@if($s->status === 'active')
<x-card title="PARK窓口担当者の交代">
@if(!$s->rep_user_id)<p class="bad-text">この企業には PARK窓口担当者がいません。本登録が済んだ一般担当者から選んで、PARK窓口担当者にしてください。</p>@endif
@if($repCandidates->count())
<form method="post" action="{{ url('/admin/ses/'.$s->id.'/rep') }}" class="filters">@csrf
<x-field label="新しいPARK窓口担当者（本登録が済んだ一般担当者から選びます）" name="user_id" type="select" :options="$repCandidates->mapWithKeys(fn ($x) => [$x->id => id_title($x->staff_code, $x->name)])->all()" blank="選んでください" required />
<button class="btn small" onclick="return confirm('PARK窓口担当者を交代します。前のPARK窓口担当者は一般担当者になります。よろしいですか？')">PARK窓口担当者にする</button></form>
@else
<p class="muted">本登録が済んだ一般担当者がいません。次のPARK窓口担当者を仮登録すると、その方の本登録が済んだときに PARK窓口担当者が入れ替わります（それまでは今のPARK窓口担当者のままです）。</p>
@if($s->next_rep_user_id && $users->firstWhere('id', $s->next_rep_user_id))<p>次のPARK窓口担当者：<x-code :v="$users->firstWhere('id', $s->next_rep_user_id)->staff_code" /> {{ $users->firstWhere('id', $s->next_rep_user_id)->name }}（上の担当者の表から、送り直し・直し・取り消しができます）</p>
@else
<form method="post" action="{{ url('/admin/ses/'.$s->id.'/rep') }}">@csrf
<div class="pair"><x-field label="氏名（姓）" name="name_sei" required /><x-field label="氏名（名）" name="name_mei" required /></div>
<x-field label="メールアドレス" name="email" type="email" required />
<button class="btn small">次のPARK窓口担当者を仮登録する</button></form>
@endif
@endif
</x-card>
@endif
<x-card title="エンジニア">@if($s->status === 'active')<x-slot:actions><a class="btn small reg" href="{{ url('/engineers/new?ses='.$s->id) }}">エンジニアを登録</a></x-slot:actions> @endif
@if($engsShown->count() || !$egLeft['hidden'])
<x-table :head="['ID', '名前', '稼働状況', '登録状況', '希望', '']" :count="$engsShown->count()">
@foreach($engsShown as $e)@php $egBase = '/engineers/'.$e->id; $back = ['back' => 'ses']; @endphp<tr @class(['is-left' => is_left_row('eg', $e)])><td><x-code :v="$e->code" /></td><td>{{ $e->name }}</td><td>{{ work_badge($e) }}</td><td>{{ $e->account }}<br><small class="muted">{{ $e->mail }}</small></td><td>{{ man($e->desired_price) }}</td>
<td>@if(is_provisional_state($e->account) && $e->status !== 'left')<x-post :action="$egBase.'/invite'" label="送り直し" cls="ghost small" />
@if($e->login_id)<a class="btn ghost small" href="{{ url('/people/'.$e->login_id.'/edit') }}">仮登録の内容を直す</a>
<x-post :action="'/people/'.$e->login_id.'/cancel'" label="取り消し" cls="danger small" confirm="この仮登録を取り消します。エンジニアの行も消え、元に戻せません。よろしいですか？" />@endif @endif
@if($e->status !== 'left')@if($e->suspended_at)<x-post :action="$egBase.'/resume'" label="再開" cls="small" :fields="$back" confirm="このエンジニアを再開します。ログインでき、案件の配信の候補にも出るようになります。" />
@else<x-post :action="$egBase.'/suspend'" label="停止" cls="ghost small" :fields="$back" :confirm="engineer_stop_confirm(isset($working[$e->id]), (int) ($inSel[$e->id] ?? 0))" />@endif
<x-post :action="$egBase.'/delete'" label="退会" cls="danger small" :fields="$back" confirm="このエンジニアを退会済みにします。ログインできなくなり、元に戻せません（記録は残ります）。よろしいですか？" />@endif
<a class="btn small" href="{{ url($egBase) }}">詳細</a></td></tr>@endforeach
</x-table>
@endif
<x-status-legend kind="work" /><x-status-legend kind="account" :eg="true" />
@include('partials.left-note', $egLeft)
</x-card>
<x-card title="請求"><x-table :head="['請求書番号', '月', '合計', '状態', '']" :count="$invs->count()">
@foreach($invs as $i)<tr><td><x-code :v="$i->code" /></td><td>{{ $i->period }}</td><td>{{ yen($i->total) }}</td><td>{{ badge('invoiceStatus', $i->status) }}</td><td><a class="btn small" href="{{ url('/invoices/'.$i->id) }}">詳細</a></td></tr>@endforeach
</x-table></x-card>
</div></div>
@endsection
