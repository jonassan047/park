@extends('layouts.app', ['title' => '設定', 'wide' => true])
@section('content')
<div class="cols"><div>
<x-card title="基本と報酬の率（仮）"><form method="post" action="{{ url('/admin/settings') }}">@csrf<div class="grid2">
<x-field label="サービス名" name="app_name" :value="setting('app_name')" /><x-field label="運営の名前（企業名が無いとき・自動のメールの署名）" name="operator_name" :value="setting('operator_name')" />
<x-field label="配信候補に出す最低点" name="match_threshold" type="number" min="0" :value="setting('match_threshold')" /></div>
<button class="btn">保存する</button></form></x-card>
<x-card title="メールの送信"><p>{{ $canSend ? '設定済み：'.config('mail.default').'（'.config('mail.mailers.smtp.host').'）' : '未設定（メールは保存だけ）' }}</p>
<p class="muted">パスワードを画面や Git に残さないため、メールの送信の設定は <code>.env</code> の MAIL_ の欄に書きます（Git には上げません）。書き方は README にあります。</p>
<form method="post" action="{{ url('/admin/settings/testmail') }}">@csrf<x-field label="テストメールの宛先" name="to" type="email" :value="auth()->user()->email" /><button class="btn ghost small">テストメールを送る</button></form></x-card>
</div><div>
<x-card title="技術マスタ"><p>案件メールとエンジニアのスキルを突き合わせる辞書（分類・別名）。</p><a class="btn ghost small" href="{{ url('/admin/skills') }}">技術マスタを開く</a></x-card>
<x-card title="操作の記録"><p>配信・選考などの操作は、すべて記録しています（公平性のため）。</p><a class="btn ghost small" href="{{ url('/admin/audit') }}">記録を見る</a></x-card>
</div></div>
@endsection
