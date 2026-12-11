{{-- v0.47.0 面談の段階の帯（担当者・本人・管理者で共通）。$p：UpperFlow::progress の戻り／$forEg：本人の画面／$compact：一覧の中の小さい形 --}}
@php
    $forEg = $forEg ?? false;
    $compact = $compact ?? false;
    $tone = ['担当者' => 'staff', '本人' => 'eg', '先方' => 'pv'][$p['turn']] ?? 'none';
    $closed = $p['now'] === 'closed';
    $mine = $p['turn'] !== null && $p['turn'] === ($forEg ? '本人' : '担当者');
@endphp
<div class="flow-steps upper-steps{{ $compact ? ' compact' : '' }}">
    <div class="steps-head">
        @if ($p['turn'])
            <span class="turn turn-{{ $tone }}{{ $mine ? ' mine' : '' }}">いまの番：<b>{{ $p['turn'] }}</b>@if ($forEg && $mine)（あなた）@endif</span>
        @else
            <span class="turn turn-none">終わりました</span>
        @endif
        <span class="steps-say">{{ $p['say'] }}</span>
    </div>
    <ol aria-label="面談の進み具合">
        @foreach ($p['steps'] as $i => $name)
            <li class="{{ $closed || $i < $p['at'] ? 'done' : ($i === $p['at'] ? 'now' : 'todo') }}"@if ($i === $p['at']) aria-current="step"@endif><i>{{ $i + 1 }}</i><span>{{ $name }}</span></li>
        @endforeach
    </ol>
</div>
