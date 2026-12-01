@extends('layouts.app', ['title' => id_title($s->code, $s->name), 'wide' => true])
@section('content')
{{-- 構成は TEZZO の 261130_ダッシュボード.xlsx（2026-11-30）：たためる「稼働状況」→「案件一覧」（表示の選択・案件を登録・10件ずつ） --}}
@if(!$engs->count())<x-card title="エンジニアを登録しましょう"><p>貴社のエンジニアを登録すると、合う案件が届くようになります。</p><a class="btn small reg" href="{{ url('/engineers/new') }}">エンジニアを登録する</a></x-card>@endif
<details class="dash-work" data-remember="ses-work" open>
<summary><div class="role-hero slim" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>稼働状況</p></div></summary>
<x-card><x-table :head="['', '所属エンジニア', '稼働中', '提案可', '選考中', '直近実績（今月）', '年度累計（4月から）']">
@foreach($rows as $label => $n)<tr><th>{{ $label }}</th>@foreach($n as $i => $v)<td>{{ $v }}{{ $i < 3 ? '名' : '件' }}</td>@endforeach</tr>@endforeach
</x-table><p class="muted">グループ内は、PARK に参加している SES 企業全体の合計です。実績は成約した件数です。稼働中・提案可（待機中と提案中）は、エンジニアの稼働状況で数えます。</p></x-card>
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
<thead><tr><th>ID</th><th>案件</th><th>必須項目</th><th>案件受信日</th><th>返信期日</th><th>案件始動日</th><th>EG検索</th><th>P堤</th><th>G堤</th><th>見送</th><th>提案</th><th>上位</th><th>受注</th><th></th></tr></thead>
<tbody>
@forelse($board['rows'] as $c)
@php $skills = implode('、', skill_items($c->required_skills)); @endphp
<tr data-case="{{ $c->id }}"><td class="nw"><x-code :v="$c->code" /></td>
<td class="cut title" title="{{ $c->title }}">{{ $c->title }}</td>
<td class="cut skills" title="{{ $skills }}">{{ $skills }}</td>
<td class="date">{{ $c->created_at ? fmt_date($c->created_at) : '' }}</td>
<td class="date">{{ $c->deadline ? fmt_date($c->deadline) : '' }}</td>
<td class="date">{{ $c->start_date ? fmt_date($c->start_date) : '' }}</td>
<td class="mid nw">@if($c->search === 'todo')<a class="btn small search-todo" href="{{ url('/cases/'.$c->id) }}#keywords">検索</a>@elseif($c->search === 'done')<span class="search-done">検索済</span>@else<span>ー</span>@endif</td>
@foreach([$c->p, $c->g, $c->skip, $c->proposed, $c->upper] as $v)<td class="num{{ $c->counted ? ' on' : '' }}">{{ $v }}</td>@endforeach
<td class="res {{ ['P' => 'res-p', 'G' => 'res-g', '失' => 'res-lost'][$c->result] ?? '' }}">{{ $c->result }}</td>
<td><a class="btn small" href="{{ url('/cases/'.$c->id) }}">開く</a></td></tr>
@empty
<tr><td colspan="14" class="muted">当てはまる案件はありません。</td></tr>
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
<li>EG検索：「検索」はまだ検索していない案件（押すと検索の欄へ）。「検索済」は検索した案件。「ー」は貴社が検索しない案件。</li>
<li>P堤：貴社のエンジニアの提案の数。G堤：グループのほかの企業の提案の数。</li>
<li>見送：プロバイダーへ出す前に見送り・辞退になった数。提案：P堤＋G堤から見送を引いた数。上位：書類通過より先に進んだ数。</li>
<li>受注：P＝貴社が受注、G＝グループの企業が受注、失＝受注なしで終了。</li>
</ul></details>
@php $unconf = $engs->whereNull('self_confirmed_at'); @endphp
@if($unconf->count())<x-card title="ご本人の確認がまだのエンジニア"><p>登録の内容は、エンジニアご本人が責任を持つものです。ご本人がホームで「確認しました」を押すまで、案件に応募できません。御社で書き換えたときも、もう一度確認が必要になります。</p>
<p>@foreach($unconf as $x)<x-code :v="$x->code" />　<a href="{{ url('/engineers/'.$x->id) }}">{{ $x->name }}</a>@if(!$loop->last)、@endif @endforeach</p></x-card>@endif
@if($noSheet->count())
<x-card title="経験票がまだのエンジニア"><p class="muted">経験票が入っていないと、合う案件が届きません。ご本人に声をかけてください。</p>
<ul>@foreach($noSheet as $e)<li><x-code :v="$e->code" />　<a href="{{ url('/engineers/'.$e->id) }}">{{ $e->name }}</a></li>@endforeach</ul></x-card>
@endif
@endsection
