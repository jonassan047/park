@extends('layouts.app', ['title' => 'ダッシュボード', 'wide' => true, 'ttlBand' => false])
@section('content')
{{-- SES のダッシュボードと同じ組み立て：たためる「稼働状況」→「案件一覧」（見るだけ・10件ずつ）→ 管理者だけの欄は、下のたためる「管理の状況」（v0.35.0） --}}
@if($start)
<x-card title="PARK をはじめましょう"><p class="muted">次の順に進めると、実際のデータで PARK が動きはじめます。</p>
<table><tbody>
@foreach($start as $i => [$text, $href, $done, $btn])
<tr><td>{{ $i + 1 }}. {{ $text }}@if($done) <span class="badge ok">済み</span>@endif</td><td><a class="btn small {{ $done ? 'ghost' : '' }}" href="{{ url($href) }}">{{ $btn }}</a></td></tr>
@endforeach
</tbody></table></x-card>
@endif
<details class="dash-work" data-remember="admin-work" open>
<summary><div class="role-hero slim" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>稼働状況</p></div></summary>
<x-card><x-table :head="['', '所属エンジニア', '稼働中', '提案可', '選考中', '直近実績（今月）', '年度累計（4月から）']">
@foreach($rows as $row)<tr class="work-row"><th>@if($row['code'])<x-code :v="$row['code']" />　@endif{{ $row['name'] }}</th>@foreach($row['n'] as $i => $v)<td>{{ $v }}{{ $i < 3 ? '名' : '件' }}</td>@endforeach</tr>@endforeach
</x-table><p class="muted">参加中の SES 企業ごとの数と、全社の合計です。実績は成約した件数です。稼働中・提案可（待機中と提案中）は、エンジニアの稼働状況で数えます。</p></x-card>
</details>

<div class="role-hero slim" id="cases" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>案件一覧</p></div>
<div class="board-bar">
<form method="get" action="{{ url('/admin') }}" class="board-filter"><input type="hidden" name="f" value="1">
@foreach(['progress' => '進捗案件', 'ended' => '終了案件'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
@include('partials.ses-select')
<noscript><button class="btn small">表示</button></noscript>
</form>
</div>
<div class="tablewrap"><table class="case-board">
<thead><tr><th>ID</th><th>案件</th><th>必須項目</th><th>案件受信日</th><th>返信期日</th><th>案件始動日</th><th>受注SES</th><th>応募</th><th>見送</th><th>提案</th><th>上位</th><th>受注</th><th></th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
@php $skills = implode('、', skill_items($c->required_skills)); @endphp
<tr data-case="{{ $c->id }}"><td class="nw"><x-code :v="$c->code" /></td>
<td class="cut title" title="{{ $c->title }}">{{ $c->title }}</td>
<td class="cut skills" title="{{ $skills }}">{{ $skills }}</td>
<td class="date">{{ $c->created_at ? fmt_date($c->created_at) : '' }}</td>
<td class="date">{{ $c->deadline ? fmt_date($c->deadline) : '' }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
<td class="cut source" title="{{ $c->source ? id_title($c->source->code, $c->source->name) : '' }}">@if($c->source)<x-code :v="$c->source->code" />　{{ $c->source->name }}@else<span class="muted">未設定</span>@endif</td>
{{-- v0.38.5 その段階をした（1件以上）ときだけ数字と緑。していない（0）は空欄。「ー」は出すが緑にしない（2026-12-05 TEZZO） --}}@foreach([$c->apps, $c->skip, $c->proposed, $c->upper] as $v)@php $done = is_int($v) && $v > 0; @endphp<td class="num{{ $done ? ' on' : '' }}">{{ $done || $v === 'ー' ? $v : '' }}</td>@endforeach
<td class="won{{ $c->winners->count() ? ' res-p' : ($c->lost ? ' res-lost' : '') }}">@foreach($c->winners as $s)<div title="{{ id_title($s->code, $s->name) }}"><x-code :v="$s->code" /></div>@endforeach @if($c->lost)失@endif</td>
<td><a class="btn small" href="{{ url('/cases/'.$c->id) }}">開く</a></td></tr>
@empty
<tr><td colspan="13" class="muted">当てはまる案件はありません。</td></tr>
@endforelse
</tbody></table></div>
@php $q = ($filtered ? ['f' => 1, 'state' => $state] : []) + ($ses !== null ? ['ses' => $ses] : []); $link = fn ($n) => url('/admin').'?'.http_build_query($q + ['page' => $n]).'#cases'; @endphp
@include('partials.board-pager', ['link' => $link])
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>受注SES：案件をプロバイダーから受けた SES 企業（案内は、その企業の担当者が行います）。「未設定」は、受注 SES が決まっていない古い案件。</li>
<li>応募：全社の応募の数。見送：プロバイダーへ出す前に見送り・辞退になった数。提案：応募から見送を引いた数。上位：書類通過より先に進んだ数。</li>
<li>受注：成約した SES 企業の ID。「失」は受注なしで終了。</li>
<li>管理者は案件を見るだけです。登録と案内は、SES の担当者が行います。</li>
</ul></details>

<details class="dash-work" data-remember="admin-more" open>
<summary><div class="role-hero slim" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>管理の状況</p></div></summary>
@php $next = ['applied' => 'スキルシートを提出', 'doc_passed' => '面談を設定', 'interviewed' => '成約 or 次の面談']; @endphp
<x-stats :items="[['SES（参加中）', $counts['ses'], '申込 '.$counts['sesPending'].'・仮登録 '.$counts['sesInvited'], '/admin/ses?view=company'], ['エンジニア', $counts['eng'], '待機 '.$counts['engAvail'], '/admin/engineers'],
    ['案件（進行中）', $counts['cases'], '全体 '.$counts['casesAll']], ['選考中', $counts['apps']], ['稼働中の契約', $counts['contracts']], ['今月の成功報酬（税別）', yen($revenue), this_month()],
    ['請求（未入金）', $counts['invUnpaid'].'件', '発行済み・入金待ち'], ['仮登録中', $counts['invited'].'人', '管理者・担当者・エンジニア']]" />
@if($unreviewedSkills)<div class="flash warn">案件などから自動で追加された、確認待ちの技術が {{ $unreviewedSkills }} 件あります。<a href="{{ url('/admin/skills') }}">技術マスタで分類を確かめる</a></div>@endif
<div class="cols"><div>
@if($pendingSes->count())
<x-card title="参加の申し込み（承認待ち）"><x-table :head="['企業', '担当', '申込日', '']">
@foreach($pendingSes as $s)<tr><td><x-code :v="$s->code" />　{{ $s->name }}</td><td>{{ $s->contact_name }}</td><td>{{ fmt_date($s->created_at) }}</td><td><a href="{{ url('/admin/ses/'.$s->id) }}">確認する</a></td></tr>@endforeach
</x-table></x-card>
@endif
<x-card title="いま管理者がやること"><x-table :head="['案件', 'エンジニア', '状態', '次の手順', '']" :count="$todo->count()" empty="ありません。">
@foreach($todo as $a)<tr><td><x-code :v="$a->case_code" />　{{ $a->title }}</td><td><x-code :v="$a->eg_code" />　{{ $a->eg_name }}</td><td>{{ badge('appStatus', $a->status) }}</td><td>{{ $next[$a->status] }}</td><td><a class="btn small" href="{{ url('/applications/'.$a->id) }}">開く</a></td></tr>@endforeach
</x-table></x-card>
</div><div>
<x-card title="登録の状況">
@if($onlyMe)<p class="muted">まだ誰も登録していません。上の手順から始めます。</p>@endif
<x-table :head="['立場', '名前', '所属', '登録状況', '最後のログイン', '']" :count="count($invites)">
@foreach($invites as $v)<tr><td>{{ $v['role'] }}</td><td>@if($v['code'])<x-code :v="$v['code']" />　@endif{{ $v['name'] }}@if(!empty($v['mail']))<br><small class="muted">{{ $v['mail'] }}</small>@endif</td><td>@if($v['org_code'])<x-code :v="$v['org_code']" />　@endif{{ $v['org'] ?: '—' }}</td>
<td>{{ $v['state'] }}</td><td>{{ fmt_dt($v['last_login']) }}</td>
<td>@if($v['resend'])<x-post :action="'/people/'.$v['resend'].'/resend'" label="送り直し" cls="ghost small" />@endif
@if($v['open'])<a class="btn small" href="{{ url('/admin/ses/'.$v['open']) }}">開く</a>@endif</td></tr>@endforeach
</x-table><x-status-legend kind="account" /></x-card>
<x-card title="応募 → 成約（全体）">@if(($funnel[0][1] ?? 0) === 0)<p class="empty">まだ応募はありません。</p>@else<x-funnel :rows="$funnel" />@endif</x-card>
<x-card title="面談の予定"><x-table :head="['日時', '案件', 'エンジニア', '']" :count="$upcoming->count()" empty="ありません。">
@foreach($upcoming as $iv)<tr><td>{{ fmt_dt($iv->scheduled_at) }}</td><td><x-code :v="$iv->case_code" />　{{ $iv->title }}</td><td><x-code :v="$iv->eg_code" />　{{ $iv->eg_name }}</td><td><a href="{{ url('/interviews/'.$iv->id) }}">Q&A</a></td></tr>@endforeach
</x-table></x-card>
@if($ending->count())
<x-card title="1か月以内に終わる契約（延長の確認）"><x-table :head="['終わり', '案件', 'エンジニア', '']">
@foreach($ending as $k)<tr><td>{{ fmt_date($k->end_date) }}</td><td><x-code :v="$k->case_code" />　{{ $k->title }}</td><td><x-code :v="$k->eg_code" />　{{ $k->eg_name }}</td><td><a class="btn small" href="{{ url('/contracts/'.$k->id) }}">開く</a></td></tr>@endforeach
</x-table></x-card>
@endif
@if($unread->count())
<x-card title="未読のメッセージ"><x-table :head="['エンジニア', '件数', '']">
@foreach($unread as $m)<tr><td><x-code :v="$m->code" />　{{ $m->name }}</td><td>{{ $m->n }}</td><td><a class="btn small" href="{{ url('/engineers/'.$m->engineer_id.'/messages') }}">開く</a></td></tr>@endforeach
</x-table></x-card>
@endif
</div></div>
</details>
@endsection
