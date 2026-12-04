{{-- 「エンジニアに確認」の中身（v0.38.3。M019）。メールと同じ文・並び（CaseConfirm::textLines）。
     「・」で始まる行は箇条書き、それ以外の行は文。$lines＝confirm_items の行（印つきを含む）、$code＝案件 ID --}}
@php
$rows = \App\Support\CaseConfirm::textLines($lines, $code ?? null);
$open = false;
@endphp
@foreach($rows as $row)
@if(str_starts_with($row, '・'))
@if(!$open)<ul>@php $open = true; @endphp @endif<li>{{ mb_substr($row, 1) }}</li>
@else
@if($open)</ul>@php $open = false; @endphp @endif<p>{{ $row }}</p>
@endif
@endforeach
@if($open)</ul>@endif
