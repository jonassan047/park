{{-- 送信済みの案件の「募集の状態」（v0.48.0）。選ぶ欄をやめて、今の状態と、できる操作のボタンだけを出す。
     受け付けるかどうかは「募集中」かで決まる（返事・応募・追加の案内・先方のリンク。判定は各処理の status === 'open'）。募集人数の契約がそろうと、自動で「充足」になる --}}
<x-card title="募集の状態" id="case-status">
<p>{{ badge('caseStatus', $c->status) }}</p>
@if($c->status === 'open')
<p class="muted">提案メールは送信済みで、返事と応募を受け付けています。追加で送るときは、<a href="{{ url('/ses/applications') }}">エンジニア応募状況一覧</a>の［EG を追加］［担当者を追加］から。募集人数の契約がそろうと、自動で「充足」になります。</p>
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline" onsubmit="return confirm('募集を締め切ります。本人の返事・応募、追加の案内、先方の面談調整を受け付けなくなります。よろしいですか？')">@csrf
<button class="btn ghost small" name="status" value="filled">充足にする（人が決まった）</button>
<button class="btn ghost small" name="status" value="closed">募集を終了する</button></form>
@else
<p class="muted">募集を締め切っています。本人の返事・応募、追加の案内、先方の面談調整は受け付けません。追加で募集するときは、募集中に戻してください。</p>
<form method="post" action="{{ url('/cases/'.$c->id.'/status') }}" class="inline">@csrf
<button class="btn small" name="status" value="open">追加募集する（募集中に戻す）</button></form>
@endif
</x-card>
