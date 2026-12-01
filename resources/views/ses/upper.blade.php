@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])
@section('content')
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
<li>面談の依頼が来たら、EG-ID を押して応募の画面を開き、タイトル・候補・主旨を残します。日程が決まったら、状態の文字（「一次面談依頼」など）を押して日時を入れます。</li>
<li>面談が済んだら、EG-ID を押して応募の画面で［契約する］を記録します。契約の一覧にも出ます。終わった契約も、ここと契約の一覧に残ります。</li>
<li>ほかの企業のエンジニアは出ません。</li>
</ul></details>
@endsection
