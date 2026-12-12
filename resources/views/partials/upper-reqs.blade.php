{{-- 上位調整：1人のエンジニアの、必須 ①②③ への対応と、尚可のアピール（v0.52.0。マッチングのルール M026）。
     $v＝CaseReqs::answerRows の戻り、$text＝同じ中身を、プロバイダーへの提案メールの下書きと同じ形にした要約（氏名・企業名は伏せてある）。〔AI〕の印・元の文は出さない --}}
@foreach([['r1', \App\Support\CaseReqs::H1], ['r2', \App\Support\CaseReqs::H2], ['r3', \App\Support\CaseReqs::H3]] as [$k, $head])
@if($v[$k])
<p><b>{{ $head }}</b></p>
<ul class="apply-answers">@foreach($v[$k] as [$name, $ans])<li>{{ $name }}：{{ $ans !== '' ? $ans : \App\Support\CaseReqs::NO_ANS }}</li>@endforeach</ul>
@endif
@endforeach
@if($v['pref'] || $v['appeal'] !== '')
<p><b>{{ \App\Support\CaseReqs::HPREF }}（アピール）</b></p>
<ul class="apply-answers">@foreach($v['pref'] as [$name, $ans])<li>{{ $name }}：{{ $ans }}</li>@endforeach
@if($v['appeal'] !== '')<li>{!! nl2br(e($v['appeal'])) !!}</li>@endif</ul>
@endif
@if($text !== '')
<p><b>この案件向けの要約</b>（プロバイダーへの提案メールの下書きと同じ中身です。氏名・企業名は伏せています）</p>
<textarea class="mono" rows="{{ min(14, substr_count($text, "\n") + 2) }}" readonly style="width:100%">{{ $text }}</textarea>
@endif
