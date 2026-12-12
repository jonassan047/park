{{-- v0.55.0 担当者の同席（必要・不要・どちらでも良い）。プロバイダーの画面と、担当者の代理記録で同じ入力。
     $attend：はじめの値／$who：企業名（プロバイダーの画面だけ）／$proxy：担当者が代わりに記録するとき --}}
@php
    $attend = old('attend', $attend ?? null);
    $proxy = $proxy ?? false;
    $names = \App\Services\UpperFlow::ATTEND;
    if (!$proxy) $names['either'] .= '（当社で判断します）';
@endphp
<fieldset class="attend-pick">
    <legend>{{ $proxy ? 'プロバイダーの希望（担当者の同席）' : '担当者の同席' }}<i>必須</i></legend>
    @if (!$proxy)<p class="muted">面談に、{{ $who ?? '' }}の担当者の同席は必要ですか。</p>@endif
    @foreach ($names as $k => $label)
        <input type="radio" class="seg-in" id="attend-req-{{ $k }}{{ $proxy ? '-p' : '' }}" name="attend" value="{{ $k }}" required @checked($attend === $k)><label class="seg" for="attend-req-{{ $k }}{{ $proxy ? '-p' : '' }}">{{ $label }}</label>
    @endforeach
</fieldset>
