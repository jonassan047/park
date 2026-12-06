{{-- エンジニアの見送りのフォーム（案件の画面と「案件」の見送の画面で共用）。$c は案件。$from は戻り先の印（無ければ付けない） --}}
@php $reasons = \App\Services\EgOffer::DECLINE_REASONS; @endphp
<form method="post" action="{{ url('/cases/'.$c->id.'/decline') }}">@csrf
@if(!empty($from))<input type="hidden" name="from" value="{{ $from }}">@endif
<x-field label="理由（今後の案件選びに使います）" name="reason" type="select" :options="array_combine($reasons, $reasons)" :required="true" blank="選んでください" />
<x-field label="ひとこと（任意。「その他」のときは必須）" name="note" type="textarea" rows="2" />
<button class="btn ghost">見送る</button></form>
