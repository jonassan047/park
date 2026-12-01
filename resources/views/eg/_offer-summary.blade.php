{{-- 「案件」の応募・問合・見送の画面の上に出す、案件の要約。金額は本人に届いた案内メールの単価の文（$price） --}}
<x-card :title="id_title($c->code, $c->title)"><dl class="dl">
<dt>金額</dt><dd>{{ $price }}</dd><dt>開始</dt><dd>{{ fmt_date($c->start_date) }}</dd>
<dt>働き方・場所</dt><dd>{{ lbl('workStyle', $c->work_style) }}{{ $c->location ? '／'.$c->location : '' }}</dd>
<dt>相性</dt><dd><x-score :n="$fit['score']" /></dd>
</dl>
<p><a class="btn ghost small" href="{{ url('/cases/'.$c->id) }}">案件の詳細を開く</a></p>
</x-card>
