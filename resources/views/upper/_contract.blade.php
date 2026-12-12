{{-- 契約の登録（合格して、契約がまだの応募）。$a・$okData・$seesPv --}}
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/contract') }}" enctype="multipart/form-data" class="narrow form-wide" onsubmit="return confirm('契約として記録し、エンジニアと企業に知らせます。よろしいですか？')">@csrf
<div class="grid3"><x-field label="契約の金額（万円／月）" name="price" type="number" step="0.1" :value="num_disp($a->proposed_price ?: ($seesPv ? ($okData['price'] ?? null) : null))" required />
<x-field label="開始日" name="start_date" type="date" :value="$okData['start_date'] ?? $a->case_start" required />
<x-field label="契約の終わり（空なら3か月）" name="end_date" type="date" :value="$okData['end_date'] ?? null" /></div>
<x-field label="契約内容（任意）" name="terms" type="textarea" rows="4" />
<div class="grid3"><x-field label="精算幅の下限（h）" name="settle_low" type="number" step="0.5" :value="$okData['settle_low'] ?? null" />
<x-field label="精算幅の上限（h）" name="settle_high" type="number" step="0.5" :value="$okData['settle_high'] ?? null" />
@if($seesPv)<x-field label="プロバイダーの単価（万円。案件を受けた企業と管理者だけが見ます）" name="pv_price" type="number" step="0.1" :value="$okData['price'] ?? null" />@endif</div>
<label class="field"><span>契約書（任意。{{ implode('・', \App\Services\ContractFiles::EXTS) }}、1つ 10MB まで）</span><input type="file" name="files[]" multiple></label>
<x-field label="契約書のラベル（ファイルを付けるときは必須。例：初回 2027-01〜2027-03）" name="label" maxlength="100" />
<button class="btn big">契約を登録する</button>
</form>
<details><summary>契約に至らなかった</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/no-contract') }}" class="narrow form-wide" onsubmit="return confirm('契約に至らなかったと記録します。よろしいですか？')">@csrf
<x-field label="メモ（任意）" name="memo" type="textarea" rows="2" />
<button class="btn ghost">契約に至らなかったと記録する</button>
</form>
</details>
