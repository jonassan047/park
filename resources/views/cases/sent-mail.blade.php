@extends('layouts.app', ['title' => '送ったメール：'.id_title($c->code, $c->title), 'wide' => true, 'ttlBand' => '送ったメール　'.id_title($c->code, $c->title)])
@section('content')
{{-- 送ったメールの本文を読む画面（v0.40.0。読むだけ）。本人の返事のリンクは「（返事のリンク）」に置き換えてある --}}
<x-card title="送ったメール">
<dl class="dl">
@foreach($to as $row)
<dt>{{ $row['label'] }}</dt><dd>@if($row['code'])<x-code :v="$row['code']" /> @endif{{ $row['text'] }}</dd>
@endforeach
<dt>送信日</dt><dd>{{ fmt_dt($sentAt) }}</dd>
<dt>件名</dt><dd>{{ $subject }}</dd>
</dl>
<pre class="mailbody">{{ $body }}</pre>
<p class="muted">読むだけの画面です。メールの中の返事のリンクは、ここでは出していません。</p>
</x-card>
<p class="backrow"><a class="btn ghost" href="{{ url('/cases/'.$c->id) }}">案件の画面へ戻る</a></p>
@endsection
