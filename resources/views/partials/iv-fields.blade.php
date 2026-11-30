{{-- 面談の依頼の欄（タイトル・候補・形式）。応募の画面の記録と、面談の画面の直しで使う。$iv は直すときだけ --}}
@php $iv ??= null; $style = old('style', $iv->style ?? ''); @endphp
<x-field label="タイトル" name="title" :value="$iv->title ?? null" :maxlength="\App\Services\Workflow::IV_TITLE_MAX" placeholder="お客様担当PMとの面談 など（個人名は書かない）" />
<div class="grid3">
@foreach(['cand1' => '第一候補', 'cand2' => '第二候補', 'cand3' => '第三候補'] as $col => $label)
<x-field :label="$label" :name="$col" :value="$iv->$col ?? null" :maxlength="\App\Services\Workflow::IV_CAND_MAX" placeholder="12/03 14:00〜15:00" />
@endforeach
</div>
<p>形式：
@foreach(PARK_LABELS['ivStyle'] + ['' => '未定'] as $v => $label)
<label class="check"><input type="radio" name="style" value="{{ $v }}" @checked((string) $style === (string) $v)> {{ $label }}</label>
@endforeach
</p>
