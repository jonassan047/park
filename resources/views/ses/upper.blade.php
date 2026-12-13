@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])
@section('content')
{{-- v0.55.0 1画面にまとめた：①進行中の上位調整（結果が出て終わるか、契約を登録するまで出し続ける）→ ②応募に結び付かない届いたメール → ③すべての応募 --}}
<x-card title="進行中の上位調整（{{ count($active) }}件）" class="turn-card">
@if(!$active)
<p class="muted">進行中の上位調整はありません。</p>
@else
<div class="tablewrap"><table class="my-turn">
<thead><tr><th>応募</th><th>エンジニア</th><th>案件</th><th>段階</th><th>次の対応</th><th></th></tr></thead>
<tbody>
@foreach($active as $t)
<tr @class(['act' => $t['act'], 'adjust' => $t['row_cls'] === 'adjust'])><td><x-code :v="$t['app']" /></td><td><x-code :v="$t['eg_code']" />　{{ $t['eg_name'] }}</td><td><x-code :v="$t['case_code']" />　{{ $t['title'] }}</td>
<td>{{ ['①', '②', '③', '④', '⑤', '⑥'][$t['step'] - 1] }} {{ $t['step_name'] }}</td>
<td class="do">{{ $t['who'] }}：{{ $t['do'] }}</td><td class="go"><a class="btn {{ $t['btn_cls'] }}" href="{{ url($t['url']) }}">{{ $t['btn'] }}</a></td></tr>
@endforeach
</tbody></table></div>
@endif
</x-card>

<div class="mailbox-line">
<p><b>届いたメール</b>　応募に結び付かない届いたメール（未読 {{ $otherMails }} 件）@if($otherMails) <span class="badge warn">未読</span>@endif</p>
<a class="btn ghost small" href="{{ url('/inbound') }}">届いたメールを見る</a>
</div>

<h2 class="section-head">すべての応募</h2>
{{-- 構成は TEZZO の 261201_上位調整.xlsx：案件の行（右端は空き）の下に、ID の列を空けて、エンジニアの ID・氏名を縦に結合し、右へ 状態｜日付｜見出し｜中身 を新しい順に積む。
     一覧にボタンは置かない。状態の文字＝その記録（面談・問合せ・契約）、EG-ID＝応募の画面（面談依頼の記録と、契約する） --}}
@include('partials.upper-sheet', ['asAdmin' => false])
@php $link = fn ($n) => url('/ses/upper').'?page='.$n; @endphp
@include('partials.board-pager', ['link' => $link])
<p class="muted">全{{ $board['total'] }}件（10件ずつ）</p>
<details class="board-help"><summary>表の見方</summary>
<ul>
<li>プロバイダーが承認した（書類通過の）貴社のエンジニアの応募が出ます。面談の調整と、その履歴を残す画面です。</li>
<li>右の記録は新しい順です。日付が「ー」のものは、日程がまだ決まっていない依頼です。</li>
<li>上の「進行中の上位調整」は、結果が出て終わるか、契約を登録するまで出し続けます。太字の行は、貴社の担当者に操作がある応募です。ボタンは段階ごとに決まっています（①開く・②候補日確認・③日程調整・④提案日確認・⑤面談日確認・⑥結果確認）。③の行はクリーム色で、貴社の担当者がプロバイダーへ日程を送る段階です。プロバイダーの確認事項に答える・リンクを送り直すときだけ、その操作の名前のボタンになります。</li>
<li>プロバイダーが日程を送ると、その日程は貴社の担当者とエンジニアの両方に同時に届きます。先に回答するのはエンジニアです（②は担当者の操作はありません）。エンジニアの回答が届いたら、担当者が同席を決めて（プロバイダーが「どちらでも良い」としたときだけ）、プロバイダーへ日程を送ります。日時が決まると、エンジニアと担当者に自動でお知らせが届きます。</li>
<li>エンジニアの下の「上位調整を開く」から、プロバイダーの返事・面談の日程調整・結果・契約の登録を進めます。赤い字は、次にやることです。</li>
<li>貴社のエンジニアの応募だけが出ます（ほかの企業に振った案件の応募は出ません）。</li>
</ul></details>
@endsection
