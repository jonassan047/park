{{-- v0.47.0 上位調整（応募1件）。上から：段階の帯 → いまやること（1つだけ）→ たまに使う操作（折りたたみ）→ 面談の内容・やり取り・届いたメール・この応募。
     操作できるのは担当企業の担当者（$source）だけ。管理者は同じ見出しと内容を見るだけ --}}
@php
    use App\Services\UpperFlow;
    $u = auth()->user();
    $heading = id_title($a->code, id_title($a->case_code, $a->title));
    $kindName = ['interview' => '面談の依頼', 'reoffer' => '候補の出し直し', 'question' => '確認事項', 'decline' => '見合わせ', 'confirm' => '日時の確定', 'phone_confirm' => '電話で日時を確定',
        'result_ok' => '面談の結果：OK', 'result_next' => '面談の結果：次回の面談へ', 'result_hold' => '面談の結果：確認事項あり', 'result_decline' => '面談の結果：見送り',
        'staff_answer' => '先方へ回答', 'staff_to_pv' => '先方へ日程を送付'];
    $styles = PARK_LABELS['ivStyle'];
    $closed = in_array($a->status, ['rejected', 'withdrawn'], true);
    $okData = json_decode((string) ($replies->firstWhere('kind', 'result_ok')->data ?? ''), true) ?: [];
    $stage = $iv->stage ?? null;
    $now = $progress['now'];
    $canAct = $source && !$closed;
    $titles = ['question' => '先方の確認事項に答える', 'relay' => '結果を本人に伝える', 'ask' => '同席を決めて、本人に相談する', 'send' => '先方へ日程を送る',
        'notify' => '本人に通達する', 'contract' => '契約を登録する', 'relink' => '先方へリンクを送り直す', 'wait_eg' => '本人の回答待ち', 'wait_pv' => '先方の確定待ち',
        'wait_result' => '面談・先方の結果待ち', 'wait_reply' => '先方の返事待ち', 'closed' => 'この応募は終わっています'];
    $acting = in_array($now, ['question', 'relay', 'ask', 'send', 'notify', 'contract', 'relink'], true);
    $tone = $acting ? 'is-act' : ($now === 'closed' ? 'is-closed' : 'is-wait');
    $attendText = !$iv || $iv->staff_attend === null ? '未選択' : ((int) $iv->staff_attend === 1 ? '担当者も同席する' : '同席しない');
    $askedIds = $askedSlots->pluck('id')->map(fn ($v) => (int) $v)->all();
    $relayList = $pending->reject(fn ($p) => $noContract && $p->kind === 'result_ok')->values();
    $canContract = $canAct && !$contract && $status === 'won' && !$noContract;
    $relinkWarn = $iv && in_array($stage, ['pv_offered', 'eg_asked', 'eg_answered'], true) ? '先方が面談の候補を出し直すと、今の候補とエンジニアの回答は消えます。' : '';
    $relinkConfirm = '先方へ新しいリンクをメールで送ります。前のリンクは使えなくなります。'.$relinkWarn.'よろしいですか？';
    // 本人の回答（候補ごとの ○×・時刻の希望）と別案
    $answers = $slots->filter(fn ($s) => $s->source === 'eg' || ($s->source === 'pv' && in_array((int) $s->id, $askedIds, true)));
    $sendList = $slots->filter(fn ($s) => $s->source !== 'pv' || (int) $s->eg_ok === 1);
@endphp
@extends('layouts.app', ['title' => $heading, 'wide' => true, 'ttlBand' => '上位調整　'.$heading])
@section('content')

@include('partials.upper-steps', ['p' => $progress])
<p class="steps-who">
    <span>エンジニア　<x-code :v="$a->eg_code" />　<a href="{{ url('/engineers/'.$a->engineer_id) }}">{{ $a->eg_name }}</a></span>
    @if ($pv)<span>先方　<x-code :v="$pv->code" />　{{ $pv->name }}</span>@endif
</p>

{{-- ========== いまやること（1つだけ） ========== --}}
<x-card class="now-card {{ $tone }}" title="{{ $titles[$now] }}">
<x-slot:actions><span class="now-label">{{ $acting ? ($source ? 'いまやること' : '担当者の番です') : ($now === 'closed' ? '終了' : 'お待ちください') }}</span></x-slot:actions>

@if ($now === 'question' && $question)
    <p class="quote">{!! nl2br(e($question->body)) !!}</p>
    @if ($canAct)
    <form method="post" action="{{ url('/applications/'.$a->id.'/upper/answer') }}" class="narrow form-wide">@csrf
    <x-field label="先方への回答" name="body" type="textarea" rows="6" required />
    <x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
    <button class="btn big">先方へ回答を送る</button>
    @if ($threadUrl) <a class="btn ghost" href="{{ $threadUrl }}">エンジニアに確かめる</a>@endif
    </form>
    @endif

@elseif ($now === 'relay')
    @php $p = $relayList->first(); @endphp
    @if ($p)
        <p><b>{{ $kindName[$p->kind] ?? $p->kind }}</b> <small>{{ fmt_dt($p->created_at) }}</small>　先方の返事を、本人はまだ知りません。</p>
        @if ($source)
        <form method="post" action="{{ url('/applications/'.$a->id.'/upper/relay') }}" class="narrow form-wide" onsubmit="return confirm('本人に伝えます。よろしいですか？')">@csrf
        <input type="hidden" name="reply_id" value="{{ $p->id }}">
        <x-field label="本人に伝える文（先方の名前は出さないでください）" name="text" type="textarea" rows="4" :value="UpperFlow::relayDefault($p, $case)" required />
        <button class="btn big">本人に伝える</button>
        </form>
        @endif
        @if ($relayList->count() > 1)<p class="muted">ほかに {{ $relayList->count() - 1 }} 件あります（伝えると、次が出ます）。</p>@endif
    @endif

@elseif ($now === 'ask' && $iv)
    <p>先方から面談の依頼が来ています。まず<b>担当者が同席するか</b>を決めて、本人に都合を聞きます。本人には「担当者が確認しています」と知らせてあります。</p>
    <dl class="dl">
    <dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}@if ($iv->duration)　（{{ $iv->duration }}）@endif</dd>
    <dt>中心的な議題</dt><dd>{!! nl2br(e($iv->request_note)) ?: '—' !!}</dd>
    @if ($iv->pv_note)<dt>先方の連絡事項</dt><dd>{!! nl2br(e($iv->pv_note)) !!}</dd>@endif
    </dl>
    @if ($canAct)
        @include('upper._ask')
    @else
        <ul>@foreach ($slots->where('source', 'pv') as $s)<li>{{ UpperFlow::slotText($s) }}</li>@endforeach</ul>
    @endif

@elseif ($now === 'send' && $iv)
    <p>本人の回答が届きました。同席：<b>{{ $attendText }}</b></p>
    <ul class="answer-list">
    @foreach ($answers as $s)
        @php $good = $s->source === 'eg' || (int) $s->eg_ok === 1; @endphp
        <li class="{{ $good ? 'yes' : 'no' }}"><b>{{ $s->source === 'eg' ? '別案' : ($good ? '○' : '×') }}</b><span>{{ $egText(UpperFlow::slotText($s)) }}@if ($s->eg_note)（{{ $egText($s->eg_note) }}）@endif</span></li>
    @endforeach
    </ul>
    @if ($iv->eg_answer_note)<p class="quote">本人のひとこと：{!! nl2br(e($egText($iv->eg_answer_note))) !!}</p>@endif
    @if ($canAct)
    <p class="muted">本人が「参加できる」とした候補と別案を、先方へ送ります。@if ((int) $iv->staff_attend === 1)「{{ UpperFlow::ATTEND_LINE }}」の一文も入ります。@endif</p>
    <form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/send-pv') }}" class="narrow form-wide">@csrf
    <details><summary>担当者から候補を足す（{{ UpperFlow::MAX_EXTRA }}つまで）</summary>
    @include('partials.slot-rows', ['name' => 'extra', 'count' => UpperFlow::MAX_EXTRA, 'label' => '追加の候補'])
    </details>
    <x-field label="先方へのひとこと（任意）" name="comment" type="textarea" rows="3" />
    <x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
    <button class="btn big">先方へ日程を送る</button>
    </form>
    @endif

@elseif ($now === 'notify' && $iv)
    <p>面談の日時が決まりました。本人はまだ知りません。</p>
    <dl class="dl">
    <dt>日時</dt><dd><b>{{ fmt_dt($iv->scheduled_at) }}</b></dd>
    <dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}</dd>
    <dt>場所</dt><dd>{{ $iv->place ?: '—' }}</dd>
    <dt>オンラインの方法・URL</dt><dd>{{ $iv->online_info ?: '—' }}</dd>
    <dt>同席</dt><dd>{{ $attendText }}</dd>
    </dl>
    @if ($canAct)
    <form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/notify') }}" class="narrow form-wide">@csrf
    <x-field label="ひとこと（任意。日時・場所・URL は自動で入ります）" name="text" type="textarea" rows="3" />
    <button class="btn big">面談の日時を本人に知らせる</button>
    </form>
    @endif

@elseif ($now === 'contract')
    <p>先方から合格の連絡がありました。契約の内容を登録してください。</p>
    @if ($canContract)
        @include('upper._contract')
    @elseif ($noContract)
        <p class="muted">契約に至らなかったと記録されています。</p>
    @endif

@elseif ($now === 'relink')
    <p>先方に、いま使えるリンクがありません（期限切れ、またはまだ送っていません）。新しいリンクをメールで送ります。</p>
    @if ($canAct && $linkKind)
        <x-post :action="'/applications/'.$a->id.'/upper/relink'" label="リンクを送り直す" cls="big" :confirm="$relinkConfirm" />
    @endif

@elseif ($now === 'wait_eg' && $iv)
    <p>本人に相談しました。回答が届くと、お知らせします。</p>
    <dl class="dl">
    <dt>相談した日時</dt><dd>{{ fmt_dt($iv->asked_at) }}@if ($askedBy)　<x-code :v="$askedBy->staff_code ?: $askedBy->admin_code" />　{{ $askedBy->name }}@endif</dd>
    <dt>同席</dt><dd>{{ $attendText }}</dd>
    <dt>本人へのひとこと</dt><dd>{!! nl2br(e($iv->staff_note)) ?: '—' !!}</dd>
    <dt>聞いた候補</dt><dd>@foreach ($askedSlots as $s)<div>{{ UpperFlow::slotText($s) }}</div>@endforeach</dd>
    </dl>

@elseif ($now === 'wait_pv' && $iv)
    <p>先方が日時を確定するのを待っています。</p>
    <dl class="dl">
    <dt>送った日時</dt><dd>{{ fmt_dt($iv->sent_pv_at) }}</dd>
    <dt>送った候補</dt><dd>@forelse ($sendList as $s)<div>{{ $egText(UpperFlow::slotText($s)) }}</div>@empty<div>候補なし（都合が合わないと伝えました）</div>@endforelse</dd>
    </dl>

@elseif ($now === 'wait_result' && $iv)
    <dl class="dl">
    <dt>面談の日時</dt><dd><b>{{ fmt_dt($iv->scheduled_at) }}</b></dd>
    </dl>
    @if ($iv->scheduled_at && substr((string) $iv->scheduled_at, 0, 10) < now()->format('Y-m-d'))
        <p class="bad-text">先方の結果がまだです。電話で聞いたら、下の［先方の返事を代わりに記録する］から記録してください。</p>
    @else
        <p>面談のあと、先方が結果を入力します。電話で聞いたときは、下の［先方の返事を代わりに記録する］から記録できます。</p>
    @endif

@elseif ($now === 'wait_reply')
    <p>先方の返事を待っています。</p>
    @if ($proposalAt)<dl class="dl"><dt>提案を送った日</dt><dd>{{ fmt_dt($proposalAt) }}</dd></dl>@endif

@else
    <p>{{ badge('appStatus', $status) }}　{{ $progress['say'] }}</p>
    @if ($contract)<p><x-code :v="$contract->code" />　<a href="{{ url('/contracts/'.$contract->id) }}">{{ fmt_date($contract->start_date) }}〜{{ fmt_date($contract->end_date) }}（{{ man($contract->price) }}）</a></p>@endif
@endif
</x-card>

{{-- ========== たまに使う操作（その段階で使えるもの） ========== --}}
@if ($canAct)
<div class="sub-ops">
    {{-- 確認事項などが先に出ているときも、今の段階の操作はここから進められる --}}
    @if ($iv && $stage === 'pv_offered' && $now !== 'ask')
    <details class="fold"><summary>同席を決めて、本人に相談する</summary><div class="fold-body">@include('upper._ask')</div></details>
    @endif
    @if ($iv && $stage === 'eg_answered' && $now !== 'send')
    <details class="fold"><summary>先方へ日程を送る</summary><div class="fold-body">
    <form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/send-pv') }}" class="narrow form-wide">@csrf
    <x-field label="先方へのひとこと（任意）" name="comment" type="textarea" rows="3" />
    <x-field label="本文に氏名などが残っていても、このまま送る" name="force" type="checkbox" />
    <button class="btn">先方へ日程を送る</button>
    </form></div></details>
    @endif
    @if ($iv && $stage === 'confirmed' && $now !== 'notify')
    <details class="fold"><summary>面談の日時を本人に知らせる</summary><div class="fold-body">
    <form method="post" action="{{ url('/interviews/'.$iv->id.'/upper/notify') }}" class="narrow form-wide">@csrf
    <x-field label="ひとこと（任意。日時・場所・URL は自動で入ります）" name="text" type="textarea" rows="3" />
    <button class="btn">面談の日時を本人に知らせる</button>
    </form></div></details>
    @endif
    @if ($now !== 'relay' && $relayList->isNotEmpty())
    <details class="fold"><summary>先方の返事を本人に伝える（{{ $relayList->count() }} 件）</summary><div class="fold-body">
    @foreach ($relayList as $p)
    <form method="post" action="{{ url('/applications/'.$a->id.'/upper/relay') }}" class="narrow form-wide" onsubmit="return confirm('本人に伝えます。よろしいですか？')">@csrf
    <input type="hidden" name="reply_id" value="{{ $p->id }}">
    <p><b>{{ $kindName[$p->kind] ?? $p->kind }}</b> <small>{{ fmt_dt($p->created_at) }}</small></p>
    <x-field label="本人に伝える文（先方の名前は出さないでください）" name="text" type="textarea" rows="4" :value="UpperFlow::relayDefault($p, $case)" required />
    <button class="btn">本人に伝える</button>
    </form>
    @endforeach
    </div></details>
    @endif
    @if ($canContract && $now !== 'contract')
    <details class="fold"><summary>契約を登録する</summary><div class="fold-body">@include('upper._contract')</div></details>
    @endif

    @if ($iv && in_array($stage, ['eg_asked', 'eg_answered'], true))
    <details class="fold"><summary>同席を変えて本人に相談し直す</summary><div class="fold-body">@include('upper._ask', ['label' => 'この内容で相談し直す'])</div></details>
    <details class="fold"><summary>本人の回答を代わりに記録する（電話など）</summary><div class="fold-body">
    @include('partials.eg-answer-form', ['action' => '/interviews/'.$iv->id.'/upper/eg-answer', 'slots' => $askedSlots, 'textFn' => $egText, 'comment' => $iv->eg_answer_note])
    </div></details>
    @endif

    @if ($iv && in_array($stage, ['pv_offered', 'eg_asked', 'eg_answered', 'sent_pv'], true))
    <details class="fold"><summary>電話などで日時が決まった</summary><div class="fold-body">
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
    </div></details>
    @endif
</div>
@endif

{{-- ========== くわしい内容 ========== --}}
@if ($iv)
<x-card title="面談の内容（{{ $iv->round }}回目）">
<dl class="dl">
<dt>段階</dt><dd>@if ($iv->stage){{ badge('ivStage', $iv->stage) }}@else—@endif　{{ badge('ivResult', $iv->result) }}</dd>
<dt>日時</dt><dd>{{ fmt_dt($iv->scheduled_at) }}@if ($iv->duration)　（{{ $iv->duration }}）@endif</dd>
<dt>形式</dt><dd>{{ $iv->style ? lbl('ivStyle', $iv->style) : '未定' }}</dd>
<dt>場所</dt><dd>{{ $iv->place ?: '—' }}</dd>
<dt>オンラインの方法・URL</dt><dd>{{ $iv->online_info ?: '—' }}</dd>
<dt>中心的な議題</dt><dd>{!! nl2br(e($iv->request_note)) ?: '—' !!}</dd>
@if ($iv->pv_note)<dt>先方の連絡事項</dt><dd>{!! nl2br(e($iv->pv_note)) !!}</dd>@endif
<dt>担当者の同席</dt><dd>{{ $attendText }}</dd>
@if ($iv->asked_at)<dt>本人に相談</dt><dd>{{ fmt_dt($iv->asked_at) }}@if ($askedBy)　<x-code :v="$askedBy->staff_code ?: $askedBy->admin_code" />　{{ $askedBy->name }}@endif</dd>@endif
@if ($iv->staff_note)<dt>担当者のひとこと</dt><dd>{!! nl2br(e($iv->staff_note)) !!}</dd>@endif
@if ($iv->eg_answer_note)<dt>本人のひとこと</dt><dd>{!! nl2br(e($egText($iv->eg_answer_note))) !!}</dd>@endif
</dl>
@if ($slots->isNotEmpty())
<x-table :head="['候補', '出した人', '担当者の印', '本人の回答']" :count="$slots->count()" empty="候補はありません。">
@foreach ($slots as $s)
@php $notAsked = $s->source === 'pv' && (int) $iv->staff_attend === 1 && (int) $s->staff_ok !== 1; @endphp
<tr><td>{{ $egText(UpperFlow::slotText($s)) }}</td><td>{{ ['pv' => '先方', 'eg' => 'エンジニア（別案）', 'staff' => '担当者'][$s->source] ?? '' }}</td>
<td>{{ $s->source === 'pv' && (int) $s->staff_ok === 1 ? '出られる' : '—' }}</td>
<td>@if ($s->source !== 'pv')—@elseif ($s->eg_ok !== null){{ (int) $s->eg_ok === 1 ? '参加できる' : '不可' }}@if ($s->eg_note)（{{ $egText($s->eg_note) }}）@endif @else{{ $notAsked ? '聞いていません' : '未回答' }}@endif</td></tr>
@endforeach
</x-table>
@endif
<p><a href="{{ url('/interviews/'.$iv->id) }}">面談の画面（Q&A）</a></p>
</x-card>
@endif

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
        if (!empty($d['start_date'])) $lines[] = '開始：'.$d['start_date'].'　終了：'.($d['end_date'] ?? '—').($full && $seesPv && isset($d['price']) ? '　単価：'.man($d['price']) : '');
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

{{-- この応募（案件とエンジニアの組）の受信メール --}}
<x-card title="届いたメール">
<x-table :head="['受け取った日時', '差出人', '件名', '']" :count="$mails->count()" empty="まだありません。">
@foreach ($mails as $row)
@php $m = \App\Services\Inbound::masked($u, $row); $unread = !$row->ses_read_at && !$row->auto; @endphp
<tr><td>{{ fmt_dt($row->received_at) }}</td><td>{{ $m->sender }}</td>
<td>@if ($unread)<b>{{ $m->subject ?: '（件名なし）' }}</b> <span class="badge warn">未読</span>@else{{ $m->subject ?: '（件名なし）' }}@endif</td>
<td><a class="btn small" href="{{ url('/inbound/'.$row->id) }}">開く</a></td></tr>
@endforeach
</x-table>
</x-card>

@if ($canAct)
@include('upper._record')
@endif

{{-- 先方用のリンクの状態（URL は出さない） --}}
@if ($full && ($links->isNotEmpty() || $linkKind))
<details class="fold"><summary>先方用のリンク</summary><div class="fold-body">
<x-table :head="['種類', '送った日', '期限', '状態']" :count="$links->count()" empty="まだ送っていません。">
@foreach ($links as $l)
<tr><td>{{ $kindLabels[$l->kind] ?? $l->kind }}</td><td>{{ fmt_dt($l->created_at) }}</td><td>{{ fmt_date($l->expires_at) }}</td>
<td>{{ $l->used_at ? '回答済（'.fmt_dt($l->used_at).'）' : ($l->revoked_at ? '使えません（置き換え・終了）' : ((string) $l->expires_at < now()->format('Y-m-d H:i:s') ? '期限切れ' : '回答待ち')) }}</td></tr>
@endforeach
</x-table>
@if ($linkKind && $now !== 'relink')
<x-post :action="'/applications/'.$a->id.'/upper/relink'" label="リンクを送り直す" cls="ghost small" :confirm="$relinkConfirm" />
@endif
</div></details>
@endif

<x-card title="この応募"><dl class="dl">
<dt>応募 ID</dt><dd><x-code :v="$a->code" /> <a href="{{ url('/applications/'.$a->id) }}">選考の画面</a></dd>
<dt>案件</dt><dd><x-code :v="$a->case_code" />　<a href="{{ url('/cases/'.$a->case_id) }}">{{ $a->title }}</a></dd>
<dt>エンジニア</dt><dd><x-code :v="$a->eg_code" />　<a href="{{ url('/engineers/'.$a->engineer_id) }}">{{ $a->eg_name }}</a></dd>
<dt>受注企業</dt><dd>@if ($sourceSes)<x-code :v="$sourceSes->code" />　{{ $sourceSes->name }}@else—@endif</dd>
<dt>担当企業</dt><dd><x-code :v="$a->ses_code" />　{{ $a->ses_name }}</dd>
<dt>担当者</dt><dd>@forelse ($sourceStaff as $x)<div><x-code :v="$x->staff_code ?: $x->admin_code" />　{{ $x->name }}</div>@empty—@endforelse</dd>
@if ($pv)
<dt>プロバイダー</dt><dd><x-code :v="$pv->code" />　{{ $pv->name }}　{{ $pv->sei }} {{ $pv->mei }} 様</dd>
@endif
<dt>状態</dt><dd>{{ badge('appStatus', $status) }}@if ($iv && $iv->stage) {{ badge('ivStage', $iv->stage) }}@endif</dd>
</dl></x-card>

<p class="backrow"><a class="btn ghost" href="{{ url($u->role === 'admin' ? '/admin/upper' : '/ses/upper') }}">上位調整に戻る</a></p>
@endsection
