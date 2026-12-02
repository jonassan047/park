{{-- プロバイダーのタブ：プロバイダー一覧／受注案件一覧。$on は 'list' か 'cases'（v0.17.0。v0.37.1 で順番と文言を変えた：2026-12-02 TEZZO） --}}
<p class="tabs"><a href="{{ url($base) }}" class="{{ $on === 'list' ? 'on' : '' }}">プロバイダー一覧</a><a href="{{ url($base.'/cases') }}" class="{{ $on === 'cases' ? 'on' : '' }}">受注案件一覧</a></p>
