@php
    use App\Services\UpperFlow;
    $u = auth()->user();
    $heading = id_title($a->code, id_title($a->case_code, $a->title));
    $kindName = ['interview' => '面談の依頼', 'reoffer' => '候補の出し直し', 'question' => '確認事項', 'decline' => '見合わせ', 'confirm' => '日時の確定', 'phone_confirm' => '電話で日時を確定',
        'result_ok' => '面談の結果：OK', 'result_next' => '面談の結果：次回の面談へ', 'result_hold' => '面談の結果：確認事項あり', 'result_decline' => '面談の結果：見送り',
        'staff_answer' => '先方へ回答', 'staff_to_pv' => '先方へ日程を送付'];
    $styles = PARK_LABELS['ivStyle'];
    $reasons = PARK_LABELS['pvDeclineReason'];
    $closed = in_array($a->status, ['rejected', 'withdrawn'], true);
    $okData = json_decode((string) ($replies->firstWhere('kind', 'result_ok')->data ?? ''), true) ?: [];
@endphp
@extends('layouts.app', ['title' => $heading, 'wide' => true, 'ttlBand' => '上位調整　'.$heading])
@section('content')

@if ($flags)
<div class="flash bad"><b>やること</b>：{{ implode(' ／ ', $flags) }}</div>
@endif

<x-card title="この応募"><dl class="dl">
<dt>応募 ID</dt><dd><x-code :v="$a->code" /> <a href="{{ url('/applications/'.$a->id) }}" @if ($u->role === 'ses' && !$home) hidden @endif>選考の画面</a></dd>
<dt>案件</dt><dd><x-code :v="$a->case_code" />　<a href="{{ url('/cases/'.$a->case_id) }}">{{ $a->title }}</a></dd>
<dt>エンジニア</dt><dd>@if ($showName)<x-code :v="$a->eg_code" />　<a href="{{ url('/engineers/'.$a->engineer_id) }}">{{ $a->eg_name }}</a>@else{{ $eg->initials ?: '—' }}@endif</dd>
<dt>受注企業</dt><dd>@if ($sourceSes)<x-code :v="$sourceSes->code" />　{{ $sourceSes->name }}@else—@endif</dd>
<dt>受注担当者</dt><dd>@forelse ($sourceStaff as $x)<div><x-code :v="$x->staff_code ?: $x->admin_code" />　{{ $x->name }}</div>@empty—@endforelse</dd>
@if ($partner)
<dt>所属企業</dt><dd><x-code :v="$a->ses_code" />　{{ $a->ses_name }}</dd>
<dt>所属担当者</dt><dd>@forelse ($homeStaff as $x)<div><x-code :v="$x->staff_code ?: $x->admin_code" />　{{ $x->name }}</div>@empty—@endforelse</dd>
@endif
@if ($pv)
<dt>プロバイダー</dt><dd><x-code :v="$pv->code" />　{{ $pv->name }}　{{ $pv->sei }} {{ $pv->mei }} 様</dd>
@endif
<dt>状態</dt><dd>{{ badge('appStatus', $status) }}@if ($iv && $iv->stage) {{ badge('ivStage', $iv->stage) }}@endif</dd>
</dl></x-card>

{{-- 先方の確認事項への回答 --}}
@if ($question)
<x-card title="先方の確認事項">
<p>{!! nl2br(e($question->body)) !!}</p>
@if ($source && !$closed)
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/answer') }}" class="narrow form-wide">@csrf
<x-field label="先方への回答" name="body" type="textarea" rows="6" required />
<x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
<button class="btn">先方へ回答を送る</button>
@if ($threadUrl) <a class="btn ghost" href="{{ $threadUrl }}">エンジニアに確かめる</a>@endif
</form>
@endif
</x-card>
@endif

{{-- 今の面談 --}}
@if ($iv)
<x-card title="面談（{{ $iv->round }}回目）">
<dl class="dl">
<dt>段階</dt><dd>@if ($iv->stage){{ badge('ivStage', $iv->stage) }}@else—@endif　{{ badge('ivResult', $iv->result) }}</dd>
<dt>日時</dt><dd>{{ fmt_dt($iv->scheduled_at) }}@if ($iv->duration)　（{{ $iv->duration }}）@endif</dd>
<dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}</dd>
<dt>場所</dt><dd>{{ $iv->place ?: '—' }}</dd>
<dt>オンラインの方法・URL</dt><dd>{{ $iv->online_info ?: '—' }}</dd>
<dt>中心的な議題</dt><dd>{!! nl2br(e($iv->request_note)) ?: '—' !!}</dd>
@if ($iv->pv_note)<dt>先方の連絡事項</dt><dd>{!! nl2br(e($iv->pv_note)) !!}</dd>@endif
@if ($iv->eg_answer_note)<dt>エンジニアのひとこと</dt><dd>{!! nl2br(e($egText($iv->eg_answer_note))) !!}</dd>@endif
</dl>
@if ($slots->isNotEmpty())
<x-table :head="['候補', '出した人', 'エンジニアの回答']" :count="$slots->count()" empty="候補はありません。">
@foreach ($slots as $s)
<tr><td>{{ $egText(UpperFlow::slotText($s)) }}</td><td>{{ ['pv' => '先方', 'eg' => 'エンジニア（別案）', 'staff' => '担当者'][$s->source] ?? '' }}</td>
<td>@if ($s->source === 'pv'){{ $s->eg_ok === null ? '未回答' : ((int) $s->eg_ok === 1 ? '参加できる' : '不可') }}@if ($s->eg_note)（{{ $egText($s->eg_note) }}）@endif @else — @endif</td></tr>
@endforeach
</x-table>
@endif

@if (!$closed && $home && in_array($iv->stage, ['pv_offered', 'eg_answered'], true))
<details><summary>エンジニアの回答を、代わりに記録する</summary>
@include('partials.eg-answer-form', ['action' => '/interviews/'.$iv->id.'/upper/eg-answer', 'slots' => $slots, 'textFn' => $egText, 'comment' => $iv->eg_answer_note])
</details>
@endif

@if (!$closed && $source && $iv->stage === 'eg_answered')
<h3>先方へ日程を返す</h3>
<p class="muted">エンジニアが「参加できる」とした候補と別案を送ります。</p>
<form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/send-pv') }}" class="narrow form-wide">@csrf
<details><summary>担当者から候補を足す（{{ UpperFlow::MAX_EXTRA }}つまで）</summary>
@include('partials.slot-rows', ['name' => 'extra', 'count' => UpperFlow::MAX_EXTRA, 'label' => '追加の候補'])
</details>
<x-field label="先方へのひとこと（任意）" name="comment" type="textarea" rows="3" />
<x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
<button class="btn">先方へ日程を送る</button>
</form>
@endif

@if (!$closed && $source && $iv->stage === 'confirmed')
<h3>本人に通達する</h3>
<form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/notify') }}" class="narrow form-wide">@csrf
<x-field label="ひとこと（任意。日時・場所・URL は自動で入ります）" name="text" type="textarea" rows="3" />
<button class="btn">面談の日時を本人に知らせる</button>
</form>
@endif

@if (!$closed && $source && in_array($iv->stage, ['pv_offered', 'eg_answered', 'sent_pv'], true))
<details><summary>電話などで日時が決まった</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="confirm">
<div class="grid3"><x-field label="日付" name="date" type="date" required /><x-field label="開始" name="from" type="time" required /><x-field label="終了（任意）" name="to" type="time" /></div>
<x-field label="面談の形式" name="style" type="select" blank="選んでください" :options="['online' => $styles['online'], 'onsite' => $styles['onsite']]" :value="$iv->style" required />
<x-field label="場所（対面のときは必須）" name="place" :value="$iv->place" maxlength="255" />
<x-field label="オンラインの URL など" name="online_info" :value="$iv->online_info" maxlength="255" />
<x-field label="話した相手" name="counterpart" required maxlength="100" />
<x-field label="メモ（任意）" name="memo" type="textarea" rows="2" />
{{-- はじめは印を入れる。入力の直しで戻ったときは、そのときの印のまま。先方のアドレスが無いときは入れない --}}
<x-field label="先方へ確認のメール（結果の入力のリンクつき）を送る" name="send_mail" type="checkbox" :value="old('kind') === 'confirm' || !\App\Services\PvMail::provider($case) ? null : 1" />
<x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
<button class="btn">日時を記録する</button>
</form>
</details>
@endif

@if ($iv)<p><a href="{{ url('/interviews/'.$iv->id) }}" @if ($u->role === 'ses' && !$home) hidden @endif>面談の画面（Q&A）</a></p>@endif
</x-card>
@endif

{{-- 結果・見合わせを本人に伝える --}}
@if ($source && $pending->isNotEmpty())
<x-card title="本人に伝える">
@foreach ($pending as $p)
@continue($noContract && $p->kind === 'result_ok')
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/relay') }}" class="narrow form-wide" onsubmit="return confirm('本人に伝えます。よろしいですか？')">@csrf
<input type="hidden" name="reply_id" value="{{ $p->id }}">
<p><b>{{ $kindName[$p->kind] ?? $p->kind }}</b> <small>{{ fmt_dt($p->created_at) }}</small></p>
<x-field label="本人に伝える文（先方の名前は出さないでください）" name="text" type="textarea" rows="4" :value="UpperFlow::relayDefault($p, $case)" required />
<button class="btn">本人に伝える</button>
</form>
@endforeach
</x-card>
@endif

{{-- 契約 --}}
@if ($contract)
<x-card title="契約">
<p><x-code :v="$contract->code" />　<a href="{{ url('/contracts/'.$contract->id) }}">{{ fmt_date($contract->start_date) }}〜{{ fmt_date($contract->end_date) }}（{{ man($contract->price) }}）</a></p>
</x-card>
@elseif ($status === 'won' && $source && !$noContract)
<x-card title="契約を登録">
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/contract') }}" enctype="multipart/form-data" class="narrow form-wide" onsubmit="return confirm('契約として記録し、本人と企業に知らせます。よろしいですか？')">@csrf
<div class="grid3"><x-field label="契約の金額（万円／月）" name="price" type="number" step="0.1" :value="num_disp($a->proposed_price ?: ($okData['price'] ?? null))" required />
<x-field label="開始日" name="start_date" type="date" :value="$okData['start_date'] ?? $a->case_start" required />
<x-field label="契約の終わり（空なら3か月）" name="end_date" type="date" :value="$okData['end_date'] ?? null" /></div>
<x-field label="契約内容（任意）" name="terms" type="textarea" rows="4" />
<div class="grid3"><x-field label="精算幅の下限（h）" name="settle_low" type="number" step="0.5" :value="$okData['settle_low'] ?? null" />
<x-field label="精算幅の上限（h）" name="settle_high" type="number" step="0.5" :value="$okData['settle_high'] ?? null" />
<x-field label="先方の単価（万円。受注企業と管理者だけが見ます）" name="pv_price" type="number" step="0.1" :value="$okData['price'] ?? null" /></div>
<label class="field"><span>契約書（任意。{{ implode('・', \App\Services\ContractFiles::EXTS) }}、1つ 10MB まで）</span><input type="file" name="files[]" multiple></label>
<x-field label="契約書のラベル（ファイルを付けるときは必須。例：初回 2027-01〜2027-03）" name="label" maxlength="100" />
<button class="btn">契約を登録する</button>
</form>
<details><summary>契約に至らなかった</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/no-contract') }}" class="narrow form-wide" onsubmit="return confirm('契約に至らなかったと記録します。よろしいですか？')">@csrf
<x-field label="メモ（任意）" name="memo" type="textarea" rows="2" />
<button class="btn ghost">契約に至らなかったと記録する</button>
</form>
</details>
</x-card>
@endif

{{-- 先方の返事の代理記録 --}}
@if ($source && !$closed)
<x-card title="先方の返事を、代わりに記録する（電話など）">
@if ($status !== 'won')
<details><summary>面談を予定したい</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="interview">
@include('partials.slot-rows', ['name' => 'slots', 'count' => UpperFlow::MAX_SLOTS])
<x-field label="所要時間（任意）" name="duration" type="select" blank="—" :options="array_combine(UpperFlow::DURATIONS, UpperFlow::DURATIONS)" />
<x-field label="面談の形式" name="style" type="select" :options="$styles" />
<x-field label="場所（対面のときは必須）" name="place" maxlength="255" />
<x-field label="オンラインの方法・URL（任意）" name="online_info" maxlength="255" />
<x-field label="面談の中心的な議題" name="agenda" type="textarea" rows="3" required />
<x-field label="連絡事項（任意）" name="note" type="textarea" rows="2" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<button class="btn">面談の依頼を記録する</button>
</form>
</details>
<details><summary>今回は見合わせる</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="decline">
<x-field label="理由" name="reason" type="select" :options="$reasons" />
<x-field label="詳しく（任意）" name="detail" type="textarea" rows="3" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<button class="btn ghost">見合わせを記録する</button>
</form>
</details>
@endif
<details><summary>確認事項がある</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="question">
<x-field label="確認したいこと" name="body" type="textarea" rows="4" required />
<x-field label="回答の希望日（任意）" name="reply_by" type="date" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<button class="btn">確認事項を記録する</button>
</form>
</details>
@if ($iv && in_array($iv->result, ['pending', 'hold'], true))
<details><summary>面談の結果</summary>
<form method="post" action="{{ url('/applications/'.$a->id.'/upper/record') }}" class="narrow form-wide">@csrf<input type="hidden" name="kind" value="result">
<x-field label="結果" name="result" type="select" blank="選んでください" :options="UpperFlow::RESULTS" required />
<p class="muted">OK のとき</p>
<div class="grid3"><x-field label="単価（万円）" name="price" type="number" step="0.1" /><x-field label="開始日（OK のとき必須）" name="start_date" type="date" /><x-field label="終了日（空なら3か月）" name="end_date" type="date" /></div>
<div class="grid2"><x-field label="精算幅の下限（h）" name="settle_low" type="number" step="0.5" /><x-field label="精算幅の上限（h）" name="settle_high" type="number" step="0.5" /></div>
<x-field label="勤務形態・場所" name="workplace" maxlength="255" />
<x-field label="備考" name="remarks" type="textarea" rows="2" />
<p class="muted">次回の面談へ・確認事項あり・見送りのとき</p>
<x-field label="ひとこと（次回の面談へ）" name="comment" type="textarea" rows="2" />
<x-field label="確認したいこと（確認事項ありのとき必須）" name="body" type="textarea" rows="3" />
<x-field label="見送りの理由" name="reason" type="select" blank="—" :options="$reasons" />
<x-field label="見送りの詳しい内容" name="detail" type="textarea" rows="2" />
<x-field label="話した相手（任意）" name="counterpart" maxlength="100" />
<x-field label="面談の前ですが記録します" name="early" type="checkbox" />
<button class="btn">面談の結果を記録する</button>
</form>
</details>
@endif
</x-card>
@endif

{{-- これまでの経過（新しい順） --}}
<x-card title="先方とのやり取り">
@php $list = $full ? $replies : $replies->filter(fn ($p) => in_array($p->kind, ['interview', 'reoffer'], true) || $p->relayed_at); @endphp
@if ($list->isEmpty())<p class="muted">まだありません。</p>@endif
<ol class="timeline">
@foreach ($list as $p)
@php
    $d = json_decode((string) $p->data, true) ?: [];
    $shown = $full || in_array($p->kind, ['interview', 'reoffer'], true);
    $lines = [];
    if ($shown) {
        if (!empty($d['slots']) && is_array($d['slots'])) $lines[] = '候補：'.implode(' ／ ', array_map(fn ($s) => UpperFlow::slotText($s), $d['slots']));
        elseif (!empty($d['slots'])) $lines[] = $egText((string) $d['slots']); // 先方へ送った候補（エンジニアの時刻の希望を含む）
        if (!empty($d['agenda'])) $lines[] = '議題：'.$d['agenda'];
        if (!empty($d['style'])) $lines[] = '形式：'.lbl('ivStyle', $d['style']);
        if (!empty($d['date'])) $lines[] = '日時：'.trim($d['date'].' '.($d['from'] ?? '').(!empty($d['to']) ? '〜'.$d['to'] : ''));
        if (!empty($d['reason'])) $lines[] = '理由：'.lbl('pvDeclineReason', $d['reason']);
        if (!empty($d['start_date'])) $lines[] = '開始：'.$d['start_date'].'　終了：'.($d['end_date'] ?? '—').($full && isset($d['price']) ? '　単価：'.man($d['price']) : '');
        if (!empty($d['workplace'])) $lines[] = '勤務形態・場所：'.$d['workplace'];
        if (!empty($d['no_contract'])) $lines[] = '契約に至りませんでした。';
        if ($p->body) $lines[] = $p->body;
        if ($full && !empty($d['place'])) $lines[] = '場所：'.$d['place'];
    }
    if (!$full) $lines = array_map(fn ($t) => UpperFlow::scrubForHome($t, $case), $lines);
@endphp
<li><b>{{ $kindName[$p->kind] ?? $p->kind }}</b> <small>{{ fmt_dt($p->created_at) }}@if ($full)・@if ($p->via === 'link')先方がリンクから回答@else @if (in_array($p->kind, ['staff_answer', 'staff_to_pv'], true))担当者が操作@else担当者が電話で記録@endif（<x-code :v="$p->by_code ?: $p->by_admin_code" />　{{ $p->by_name }}）@endif @if ($p->counterpart)・相手：{{ $p->counterpart }}@endif @endif</small>
@foreach ($lines as $line)<div>{!! nl2br(e($line)) !!}</div>@endforeach
@if ($p->relayed_at)<div class="muted">本人に伝えた内容（{{ fmt_dt($p->relayed_at) }}）：{!! nl2br(e($p->relay_text)) !!}</div>@endif
</li>
@endforeach
</ol>
</x-card>

{{-- 先方用のリンクの状態（URL は出さない） --}}
@if ($full && ($links->isNotEmpty() || $linkKind))
<x-card title="先方用のリンク">
<x-table :head="['種類', '送った日', '期限', '状態']" :count="$links->count()" empty="まだ送っていません。">
@foreach ($links as $l)
<tr><td>{{ $kindLabels[$l->kind] ?? $l->kind }}</td><td>{{ fmt_dt($l->created_at) }}</td><td>{{ fmt_date($l->expires_at) }}</td>
<td>{{ $l->used_at ? '回答済（'.fmt_dt($l->used_at).'）' : ($l->revoked_at ? '使えません（置き換え・終了）' : ((string) $l->expires_at < now()->format('Y-m-d H:i:s') ? '期限切れ' : '回答待ち')) }}</td></tr>
@endforeach
</x-table>
@if ($linkKind)
@php
    $relinkWarn = $iv && in_array($iv->stage, ['pv_offered', 'eg_answered'], true) ? '先方が面談の候補を出し直すと、今の候補とエンジニアの回答は消えます。' : '';
@endphp
<x-post :action="'/applications/'.$a->id.'/upper/relink'" label="リンクを送り直す" cls="ghost small" :confirm="'先方へ新しいリンクをメールで送ります。前のリンクは使えなくなります。'.$relinkWarn.'よろしいですか？'" />
@endif
</x-card>
@endif

<p class="backrow"><a class="btn ghost" href="{{ url($u->role === 'admin' ? '/admin/upper' : '/ses/upper') }}">上位調整一覧に戻る</a></p>
@endsection
