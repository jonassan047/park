{{-- 送信済みの案件の「返事の受付」（v0.48.0。v0.48.1 で「募集中」の言葉をやめた。保存する値は caseStatus のまま）。選ぶ欄をやめて、今の状態と、できる操作のボタンだけを出す。
     受け付けるかどうかは「募集中」かで決まる（返事・応募・追加の案内・先方のリンク。判定は各処理の status === 'open'）。募集人数の契約がそろうと、自動で「充足」になる --}}
<x-card title="返事の受付" id="case-status">
<p>@if($c->status === 'open')<span class="badge ok">返事の受付中</span>@else<span class="badge mute">締め切り（{{ lbl('caseStatus', $c->status) }}）</span>@endif</p>
@if($c->status === 'open')
<p class="muted">提案メールは送信済みです。エンジニア・担当者からの返事と応募を、いまも受け付けています。追加で送るときは、<a href="{{ url('/ses/applications') }}">エンジニア応募状況一覧</a>の［EG を追加］［担当者を追加］から。募集人数の契約がそろうと、自動で「充足」になります。</p>
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline" onsubmit="return confirm('受付を締め切ります。本人の返事・応募、追加の案内、先方の面談調整を受け付けなくなります。よろしいですか？')">@csrf
<button class="btn ghost small" name="status" value="filled">充足にする（人が決まった）</button>
<button class="btn ghost small" name="status" value="closed">受付を締め切る</button></form>
@else
<p class="muted">受付を締め切っています。本人の返事・応募、追加の案内、先方の面談調整は受け付けません。追加で募集するときは、受付を再開してください。</p>
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline">@csrf
<button class="btn small" name="status" value="open">追加募集する（受付を再開）</button></form>
@endif
</x-card>
