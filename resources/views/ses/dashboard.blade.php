@extends('layouts.app', ['title' => id_title($s->code, $s->name), 'wide' => true, 'ttlBand' => false])
@section('content')
{{-- 構成は TEZZO の 261130_ダッシュボード.xlsx（2026-11-30）：たためる「稼働状況」→「案件一覧」（表示の選択・案件を登録・10件ずつ） --}}
@if(!$engs->count())<x-card title="エンジニアを登録しましょう"><p>貴社のエンジニアを登録すると、合う案件が届くようになります。</p><a class="btn small reg" href="{{ url('/engineers/new') }}">エンジニアを登録する</a></x-card>@endif
<details class="dash-work" data-remember="ses-work" open>
<summary><div class="role-hero slim" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>稼働状況</p></div></summary>
<x-card><x-table :head="['', '所属エンジニア', '稼働中', '提案可', '選考中', '今期（4月から）']">
@foreach($rows as $label => $n)<tr><th>{{ $label }}</th>@foreach($n as $i => $v)@continue($i === 4)<td>{{ $v }}{{ $i < 3 ? '名' : '件' }}</td>@endforeach</tr>@endforeach
</x-table><p class="muted">グループ内は、PARK に参加している SES 企業全体の合計です。今期は、4月からの成約の件数です。稼働中・提案可（待機中と提案中）は、エンジニアの稼働状況で数えます。</p></x-card>
</details>

<div class="role-hero slim" id="cases" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>案件一覧</p></div>
<div class="board-bar">
<form method="get" action="{{ url('/ses') }}" class="board-filter"><input type="hidden" name="f" value="1">
@foreach(['progress' => '進捗案件', 'ended' => '終了案件'] as $k => $t)<label><input type="checkbox" name="state[]" value="{{ $k }}" @checked(in_array($k, $state)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
@foreach(['own' => '自社案件', 'group' => 'グループ案件'] as $k => $t)<label><input type="checkbox" name="owner[]" value="{{ $k }}" @checked(in_array($k, $owner)) onchange="this.form.submit()"> {{ $t }}</label>@endforeach
<noscript><button class="btn small">表示</button></noscript>
</form>
<a class="btn reg" href="{{ url('/cases/new') }}">案件を登録</a>
</div>
<div class="tablewrap"><table class="case-board">
<thead><tr><th>ID</th><th>案件</th><th>担当者／プロバイダー</th><th>必須項目</th><th>案件受信日</th><th>返信期日</th><th>案件始動日</th><th>EG検索</th><th>P提</th><th>G提</th><th>見送</th><th>提案</th><th>上位</th><th>受注</th><th></th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
@php $skills = implode('、', skill_items($c->required_skills)); @endphp
<tr data-case="{{ $c->id }}"@if($c->is_new) class="is-new"@endif><td class="nw"><x-code :v="$c->code" /></td>
<td class="cut title" title="{{ $c->title }}">@if($c->is_new)<span class="new-mark">新規案件</span> @endif{{ $c->title }}</td>
<td class="cut who" title="{{ $c->staff_name }}／{{ $c->provider_name }}">{{ $c->staff_name }}@if($c->staff_name && $c->provider_name)<br>@endif<span class="muted">{{ $c->provider_name }}</span></td>
<td class="cut skills" title="{{ $skills }}">{{ $skills }}</td>
<td class="date">{{ $c->created_at ? fmt_date($c->created_at) : '' }}</td>
<td class="date">{{ $c->deadline ? fmt_date($c->deadline) : '' }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
<td class="mid nw">@if($c->search === 'todo' && $c->phase === 'sent')<span class="search-done" aria-disabled="true">検索済</span>{{-- 検索を通さずに送った案件（v0.38.8） --}}@elseif($c->search === 'todo')<a class="search-todo" href="{{ url('/cases/'.$c->id) }}#keywords">検索可</a>@elseif($c->search === 'done')<span class="search-done" aria-disabled="true">検索済</span>@else<span>ー</span>@endif</td>
{{-- v0.38.5 その段階をした（1件以上）ときだけ数字と緑。していない（0）は空欄。「ー」は出すが緑にしない（2026-12-05 TEZZO） --}}@foreach([$c->p, $c->g, $c->skip, $c->proposed, $c->upper] as $v)@php $done = is_int($v) && $v > 0; @endphp<td class="num{{ $done ? ' on' : '' }}">{{ $done || $v === 'ー' ? $v : '' }}</td>@endforeach
<td class="res {{ ['P' => 'res-p', 'G' => 'res-g', '失' => 'res-lost'][$c->result] ?? '' }}">{{ $c->result }}</td>
{{-- 他社の案件で紹介の依頼がまだ届いていないものは、v0.38.10 から行ごと出さない（CaseBoard::page）。下の 'none' は念のため --}}
<td>@if($c->phase !== 'none')<a class="btn small" href="{{ url('/cases/'.$c->id) }}">開く</a>@endif</td></tr>
@empty
<tr><td colspan="15" class="muted">当てはまる案件はありません。</td></tr>
@endforelse
</tbody></table></div>
@if($board['pages'] > 1)
@php $q = $filtered ? ['f' => 1, 'state' => $state, 'owner' => $owner] : []; $link = fn ($n) => url('/ses').'?'.http_build_query($q + ['page' => $n]).'#cases'; @endphp
<nav class="pager">
@if($board['page'] > 1)<a href="{{ $link($board['page'] - 1) }}">← 前へ</a>@endif
@for($n = 1; $n <= $board['pages']; $n++)@if($n === $board['page'])<b>{{ $n }}</b>@else<a href="{{ $link($n) }}">{{ $n }}</a>@endif @endfor
@if($board['page'] < $board['pages'])<a href="{{ $link($board['page'] + 1) }}">次へ →</a>@endif
</nav>
@endif
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>新規案件（赤紫）：取り込んだあと、まだ貴社から提案メール（エンジニアへの案内・紹介のお願い）を送っていない案件。送ると消えます。ほかの企業の案件は、紹介の依頼が届いて貴社がまだ送っていないとき。</li>
<li>EG検索：「検索可」はまだ検索していない案件（押すと検索の欄へ）。「検索済」は案内を送った案件（押せません）。「ー」は貴社が検索しない案件。</li>
<li>P提：貴社のエンジニアへの提案の数（案内メール・配信を送った時点で数えます。同じエンジニアは応募になっても1件のまま）。G提：貴社の案件で、紹介をお願いしたほかの企業の数（1社1件）。ほかの企業の案件では空欄です。</li>
<li>見送：プロバイダーへ出す前に見送り・辞退になった貴社のエンジニアの数（案内を見送った も含む）と、紹介を辞退した企業の数。提案：貴社のエンジニアで、プロバイダーへ出す応募の数（見送り・辞退を除く）。上位：書類通過より先に進んだ数。</li>
<li>数字と色は、その段階まで進んだ（1件以上の）ときだけ出ます。まだの段階は空欄です。</li>
<li>受注：P（赤）＝貴社が受注、G（オレンジ）＝貴社の案件をほかの企業が獲得（契約を登録）、失（グレー）＝受注なしで終了。</li>
</ul></details>
@endsection
