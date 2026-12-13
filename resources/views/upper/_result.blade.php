{{-- v0.56.0 ⑥ 面談の結果（いちばん新しい結果の返事）。$replies：この応募のプロバイダーの返事（新しい順）／$kindName：種類の名前／$seesPv：単価を見られるか／$full：原文を見られるか。
     単価は、プロバイダーの単価を見られる人（受注企業・管理者）だけに出す --}}
@php
    $resultRow = $replies->first(fn ($p) => in_array($p->kind, ['result_ok', 'result_next', 'result_decline', 'decline'], true));
    $rd = $resultRow ? (json_decode((string) $resultRow->data, true) ?: []) : [];
@endphp
@if ($resultRow)
<dl class="dl">
<dt>{{ $resultRow->kind === 'decline' ? 'プロバイダーの返事' : '面談の結果' }}</dt><dd><b>{{ $kindName[$resultRow->kind] ?? $resultRow->kind }}</b> <small>{{ fmt_dt($resultRow->created_at) }}</small></dd>
@if (!empty($rd['start_date']))<dt>開始日</dt><dd>{{ $rd['start_date'] }}　終了：{{ $rd['end_date'] ?? '—' }}</dd>@endif
@if ($seesPv && isset($rd['price']))<dt>単価</dt><dd>{{ man($rd['price']) }}</dd>@endif
@if (!empty($rd['workplace']))<dt>勤務形態・場所</dt><dd>{{ $rd['workplace'] }}</dd>@endif
@if (!empty($rd['reason']))<dt>理由</dt><dd>{{ lbl('pvDeclineReason', $rd['reason']) }}</dd>@endif
@if (!empty($rd['no_contract']))<dt>契約</dt><dd>契約に至りませんでした。</dd>@endif
@if ($resultRow->body)<dt>ひとこと</dt><dd>{!! nl2br(e($resultRow->body)) !!}</dd>@endif
</dl>
@endif
