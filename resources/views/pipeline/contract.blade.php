@php
    $u = auth()->user(); $base = $k->price * 10000;
    // v0.45.1 契約の企業の担当者（$source）。ほかの企業の契約は開けない（$sourceOnly は常に偽）
    $sourceOnly = false;
    $full = $source || $u->role === 'admin';
    // プロバイダーの単価は、案件を振られた企業には見せない（2026-12-09 TEZZO）
    $seesPv = \App\Services\CaseHandler::canSeeMoney($u, (object) ['id' => $k->case_id, 'source_ses_id' => $k->case_source_ses_id]);
@endphp
@extends('layouts.app', ['title' => '契約：'.id_title($k->code, id_title($k->case_code, $k->title)), 'wide' => true, 'ttlBand' => '契約　'.id_title($k->code, id_title($k->case_code, $k->title))])
@section('content')
<div class="cols"><div>
<x-card title="契約"><dl class="dl">
<dt>ID</dt><dd><x-code :v="$k->code" /></dd>
<dt>案件</dt><dd><x-code :v="$k->case_code" />　<a href="{{ url('/cases/'.$k->case_id) }}">{{ $k->title }}</a></dd>
<dt>エンジニア</dt><dd>@if($sourceOnly){{ $k->initials ?: '—' }}@else<a href="{{ url('/engineers/'.$k->engineer_id) }}">{{ $k->eg_name }}</a> <x-code :v="($u->role !== 'ses' || (int) $k->eg_ses_id === (int) $u->ses_id) ? $k->eg_code : null" />@if($u->role === 'admin' && base_role() === 'admin' && (int) $u->engineer_id === (int) $k->engineer_id) <span class="badge warn">管理者ご本人の応募</span>@endif @endif</dd><dt>SES</dt><dd><x-code :v="$k->ses_code" />　{{ $k->ses_name }}</dd>
<dt>状態</dt><dd>{{ badge('contractStatus', $k->status) }}</dd>{{-- プロバイダーからの金額は、エンジニアの画面に出さない（v0.16.0） --}}@if($u->role !== 'eg')<dt>金額</dt><dd>{{ man($k->price) }}</dd>@endif
<dt>期間</dt><dd>{{ fmt_date($k->start_date) }}〜{{ fmt_date($k->end_date) }}</dd><dt>延長</dt><dd>{{ $k->extensions }}回</dd>
@if($k->end_reason)<dt>終了の理由</dt><dd>{{ $k->end_reason }}</dd>@endif
@if($k->status === 'active' && $k->expire_date)<dt>契約満了</dt><dd><span class="badge warn">満了予定</span> {{ fmt_date($k->expire_date) }}@if($k->expire_reason)（{{ $k->expire_reason }}）@endif<br><small>登録：{{ fmt_dt($k->expire_noted_at) }}　満了日まで稼働中のまま、EG検索には提案できる人として出ます</small></dd>@endif
@if($u->role !== 'eg' && !$sourceOnly)<dt>成功報酬（税別）</dt><dd>初期費用 {{ yen($base * (float) setting('fee_initial_rate') / 100) }}／月額 {{ yen($base * (float) setting('fee_monthly_rate') / 100) }}<br><small>計算：契約金額 {{ man($k->price) }} × 初期費用 {{ setting('fee_initial_rate') }}%・月額 {{ setting('fee_monthly_rate') }}%（設定の率）</small></dd>@endif
</dl>@unless($sourceOnly)<p><a class="btn small" href="{{ url('/contracts/'.$k->id.'/reports') }}">業務報告を開く</a></p>@endunless</x-card>
</div><div>
@if($full || $u->role === 'eg')
<x-card :title="$full ? '契約内容・契約書' : '契約書'">
@if($full)<dl class="dl">
<dt>契約内容</dt><dd>{!! nl2br(e($k->terms)) ?: '—' !!}</dd>
<dt>精算幅</dt><dd>{{ $k->settle_low !== null || $k->settle_high !== null ? num_disp($k->settle_low).'〜'.num_disp($k->settle_high).' h' : '—' }}</dd>
@if($seesPv)<dt>プロバイダーの単価</dt><dd>{{ man($k->pv_price) }}</dd>@endif
</dl>@endif
<x-table :head="['ラベル', 'ファイル', '添付した人', '']" :count="$files->count()" empty="契約書はまだ添付されていません。">
@foreach($files as $f)<tr><td>{{ $f->label }}</td><td><a href="{{ url('/contracts/'.$k->id.'/files/'.$f->id) }}">{{ $f->filename }}</a></td><td><x-code :v="$f->by_code ?: $f->by_admin_code" />　{{ $f->by_name }}<br><small>{{ fmt_dt($f->created_at) }}</small></td>
<td>@if($source)<x-post :action="'/contracts/'.$k->id.'/files/'.$f->id.'/remove'" label="取り消す" cls="ghost small" confirm="この契約書を一覧から取り消します。よろしいですか？" />@endif</td></tr>@endforeach
</x-table>
@if($source)
<details><summary>契約書を添付する</summary>
<form method="post" action="{{ url('/contracts/'.$k->id.'/files') }}" enctype="multipart/form-data" class="narrow">@csrf
<label class="field"><span>ファイル（{{ implode('・', \App\Services\ContractFiles::EXTS) }}、1つ 10MB まで）</span><input type="file" name="files[]" multiple required></label>
<x-field label="ラベル（例：初回 2027-01〜2027-03）" name="label" maxlength="100" required />
<button class="btn">添付する</button></form>
</details>
<details><summary>契約内容を直す</summary>
<form method="post" action="{{ url('/contracts/'.$k->id.'/terms') }}" class="narrow">@csrf
<x-field label="契約内容" name="terms" type="textarea" rows="4" :value="$k->terms" />
<div class="grid2"><x-field label="精算幅の下限（h）" name="settle_low" type="number" step="0.5" :value="num_disp($k->settle_low)" /><x-field label="精算幅の上限（h）" name="settle_high" type="number" step="0.5" :value="num_disp($k->settle_high)" /></div>
@if($seesPv)<x-field label="プロバイダーの単価（万円）" name="pv_price" type="number" step="0.1" :value="num_disp($k->pv_price)" />@endif
<button class="btn">保存</button></form>
</details>
@endif
</x-card>
@endif
</div></div>
@if(($u->role === 'admin' || $source) && $k->status === 'active')
<x-card title="契約満了">
<p class="muted">プロバイダーから契約満了の通知が来たら、ここに登録します。満了日までは稼働中のままで、同時に EG検索にも提案できるエンジニアとして出ます。満了日が来ると、契約は自動で終了になります。</p>
<form method="post" action="{{ url('/contracts/'.$k->id.'/expire') }}" onsubmit="return confirm('契約満了を登録しますか？')">@csrf
<div class="grid2"><x-field label="満了日" name="expire_date" type="date" :value="$k->expire_date" required /><x-field label="理由（通知の内容など）" name="expire_reason" type="textarea" rows="2" maxlength="500" :value="$k->expire_reason" placeholder="プロジェクト終了、予算の都合 など" /></div>
<button class="btn">{{ $k->expire_date ? '満了の登録を直す' : '契約満了を登録' }}</button></form>
@if($k->expire_date)<x-post :action="'/contracts/'.$k->id.'/expire/cancel'" label="満了の登録を取り消す" cls="ghost small" confirm="満了の登録を取り消します。よろしいですか？" />@endif
</x-card>
@endif
@if($u->role === 'admin' && $k->status === 'active')
<x-card title="延長・終了">
<form method="post" action="{{ url('/contracts/'.$k->id.'/extend') }}">@csrf<div class="grid2"><x-field label="延長する月数" name="months" type="number" min="1" value="3" /><div><button class="btn">延長を記録</button></div></div></form>
<hr><form method="post" action="{{ url('/contracts/'.$k->id.'/end') }}" onsubmit="return confirm('契約を終了にしますか？')">@csrf
<div class="grid2"><x-field label="終了日" name="end_date" type="date" :value="$k->end_date" /><x-field label="理由" name="end_reason" placeholder="満了、元請けの都合、相性 など" /></div><button class="btn ghost">終了にする</button></form>
</x-card>
@endif
@if($sourceOnly)
<p class="backrow"><a class="btn ghost" href="{{ url('/applications/'.$k->application_id.'/upper') }}">上位調整の画面に戻る</a></p>
@else
<p class="backrow"><a class="btn ghost" href="{{ list_url('contracts') }}">契約の一覧に戻る</a></p>
@endif
@endsection
