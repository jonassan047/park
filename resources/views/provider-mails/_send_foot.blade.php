{{-- v0.62.2 送信前の注意と保存・送信ボタン（本文の枠、または添付書類の枠の最後に出す） --}}
<p class="muted">送るときに、本文の最後へ{{ $withDocs ? '「■添付書類」の段・' : '' }}企業名・あなたの氏名・お問い合わせ番号を、件名の最後へ番号を、自動で足します。</p>
@if($withDocs)<div id="docs-preview-box" hidden><p class="muted">本文の最後（署名の前）に、次の段を足します。</p><pre class="mailbody" id="docs-preview"></pre></div>@endif
@if($leaks)<x-field label="残っていることを分かったうえで、このまま送る" name="force" type="checkbox" />@endif
<button class="btn">保存</button>
<button class="btn" formaction="{{ url('/provider-mails/'.$pm->id.'/send') }}" onclick="return confirm(@js(($pv ? $pv->name.' '.$pv->sei.' 様（'.$pv->email.'）' : 'プロバイダー').'へ次の内容を送ります。よろしいですか？')+'

'+this.form.subject.value+'

'+this.form.body.value+parkDocsConfirm())">送信</button>
