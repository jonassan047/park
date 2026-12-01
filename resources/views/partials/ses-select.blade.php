{{-- 管理者の一覧の上の「SES 企業」の選択（選ぶとすぐ絞る）。$sesOptions は [id => 'SE-…　企業名']、$ses は選んでいる id --}}
<label>SES 企業 <select name="ses" onchange="this.form.submit()"><option value="">すべての SES 企業</option>@foreach($sesOptions as $id => $t)<option value="{{ $id }}" @selected((string) $ses === (string) $id)>{{ $t }}</option>@endforeach</select></label>
