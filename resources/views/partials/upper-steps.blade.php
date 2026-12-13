{{-- v0.55.0 面談の段階の帯（担当者・エンジニア・管理者で共通）。$p：UpperFlow::progress の戻り／$forEg：エンジニアの画面／$compact：一覧の中の小さい形 --}}
@php
    $forEg = $forEg ?? false;
    $compact = $compact ?? false;
    $tone = ['担当者' => 'staff', 'エンジニア' => 'eg', 'プロバイダー' => 'pv'][$p['turn']] ?? 'none';
    $closed = $p['now'] === 'closed';
    $mine = $p['turn'] !== null && $p['turn'] === ($forEg ? 'エンジニア' : '担当者');
@endphp
<div class="flow-steps upper-steps{{ $compact ? ' compact' : '' }}">
    <div class="steps-head">
        @if ($forEg && $p['turn'] && str_contains($p['turn'], 'エンジニア'))
            {{-- v0.57.1 エンジニアの画面では、エンジニアに回ってきた番の「次の対応：…」は出さない（回ってきたのだから分かる。TEZZO） --}}
        @elseif ($p['turn'])
            <span class="turn turn-{{ $tone }}{{ $mine ? ' mine' : '' }}">次の対応：<b>{{ $p['turn'] }}</b></span>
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
