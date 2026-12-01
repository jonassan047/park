{{-- エンジニアの応募のフォーム（案件の画面と「案件」の応募の画面で共用）。$c は案件。$from は戻り先の印（無ければ付けない） --}}
<form method="post" action="{{ url('/cases/'.$c->id.'/apply') }}">@csrf
@if(!empty($from))<input type="hidden" name="from" value="{{ $from }}">@endif
<p class="muted">面談で条件が合わずに落ちるのを防ぐため、応募の前に確かめてください。</p>
<x-field :label="'開始（'.fmt_date($c->start_date).'）に間に合う'" name="start_ok" type="checkbox" />
<x-field :label="'金額（'.\App\Services\CaseMail::priceFor($c, (int) auth()->user()->engineer_id).'）で問題ない'" name="price_ok" type="checkbox" />
<x-field :label="'働き方・場所（'.lbl('workStyle', $c->work_style).($c->location ? '／'.$c->location : '').'）で問題ない'" name="style_ok" type="checkbox" />
<x-field label="気になること・伝えたいこと" name="condition_note" type="textarea" rows="2" />
<button class="btn">この案件に応募する</button></form>
