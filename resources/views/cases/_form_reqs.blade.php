{{-- 案件票の編集の欄：必須を①②③に、尚可とその他の確認を別の欄に分ける（v0.50.0。マッチングのルール M026）。どの欄も1行に1項目 --}}
@php
    $fv = \App\Support\CaseReqs::formValues($c);
    $fvText = fn (string $k) => implode("\n", $fv[$k]) ?: null;
@endphp
<input type="hidden" name="_reqs" value="1">
<x-field label="必須①：必須と書かれたスキル（1行に1つ）" name="required_skills" type="textarea" rows="3" :value="$fvText('r1')" placeholder="Java、Spring Boot、SQL" hint="「必須」と書かれていて、言葉で拾えるものです。技術マスタの名前が入ります。文を書いて保存すると、マスタの語を拾い、拾えない文は②に移します。スキル登録に該当する項目が無い技術も、この欄に残り、「エンジニアに確認」の扱いになります。合否・点数には、①だけを使います。" />
<x-field label="必須②：必須と書かれた条件（1行に1つ）" name="req2_items" type="textarea" rows="3" :value="$fvText('r2')" hint="「必須」と書かれているが、言葉では拾えない文です。合否・点数には使わず、エンジニアには必ず返事をお願いします。ほかの欄から移すときは、切り取ってここに貼ってください。" />
@if($fv['r3ai'])<p class="muted span2">③のうち、手元の AI が拾った行：{{ implode('、', $fv['r3ai']) }}（直すときは、下の③の欄で行ごと直せます）</p>@endif
<x-field label="必須③：本文から読み取った必須（1行に1つ）" name="req3_items" type="textarea" rows="3" :value="$fvText('r3')" hint="「必須」とは書かれていないが、本文から必須と読める文です。誤りがあれば消してください（消した文は、読み直しでも戻りません）。合否・点数には使わず、エンジニアには必ず返事をお願いします。" />
<x-field label="尚可（スキルと文。1行に1つ）" name="preferred_skills" type="textarea" rows="3" :value="$fvText('pref')" placeholder="AWS、Docker" hint="あればよいものです。言葉で拾えるものは技術マスタの名前に、拾えない文はそのまま尚可に入ります。合否には使わず、点数だけに使います。" />
<x-field label="その他の確認（1行に1つ）" name="confirm_items" type="textarea" rows="3" :value="$fvText('other')" cls="span2" hint="必須とも尚可とも決めない確認です。点数には使いません。エンジニアの案件の画面と案内メールに、この文のまま出ます。企業名などは消してください。" />
