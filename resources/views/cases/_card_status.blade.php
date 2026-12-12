{{-- 送信済みの案件の「状態」（v0.49.0。候補選択・上位調整・終了。2026-12-11 TEZZO）。選ぶ欄は出さず、今の状態と、できる操作のボタンだけを出す。
     返事・応募・追加の案内・先方のリンクを受け付けるのは、終了していない間（判定は各処理の status === 'open'）。募集人数の契約がそろうと、自動で終了になる --}}
<x-card title="状態" id="case-status">
<p>{{ case_badge($c) }}</p>
@if($c->status === 'open')
<p class="muted">プロバイダーから最初の面談の依頼が届くと「上位調整」になります。受注が決まると、自動で「終了」になります。ほかで決まったなど、この案件を追わないときは［終了にする］を押してください。追加で送るときは、<a href="{{ url('/ses/applications') }}">エンジニア応募状況一覧</a>の［エンジニアを追加］［担当者を追加］から。</p>
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline" onsubmit="return confirm('この案件を終了にします。本人の返事・応募、追加の案内、プロバイダーの面談調整を受け付けなくなります。よろしいですか？')">@csrf
<button class="btn ghost small" name="status" value="closed">終了にする</button></form>
@else
<p class="muted">この案件は終了しています。本人の返事・応募、追加の案内、プロバイダーの面談調整は受け付けません。</p>
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline">@csrf
<button class="btn small" name="status" value="open">再開する</button></form>
@endif
</x-card>
