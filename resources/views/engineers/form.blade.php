@php
    $isEg = auth()->user()->role === 'eg';
    // 姓・名の列がまだ空の人は、つないだ name・kana から分けて出す
    [$nameSei, $nameMei] = (($e->name_sei ?? null) || ($e->name_mei ?? null)) ? [$e->name_sei ?? null, $e->name_mei ?? null] : split_name($e->name ?? null);
    [$kanaSei, $kanaMei] = (($e->kana_sei ?? null) || ($e->kana_mei ?? null)) ? [$e->kana_sei ?? null, $e->kana_mei ?? null] : split_name($e->kana ?? null);
@endphp
@extends('layouts.app', ['title' => 'プロフィールの編集'.(isset($e->id) ? '：'.id_person($e->code ?? null, $e->name ?? null) : ''), 'ttlName' => isset($e->id) ? id_person($e->code ?? null, $e->name ?? null) : null, 'ttlBand' => 'プロフィールの編集'])
@section('content')
@if(!($isNew ?? false) && isset($sesName))
<x-card title="所属">
@if($isEg)
  <p>所属：{{ $sesName }}</p>
  <p class="muted">所属は、ご自身では変えられません。変えるときは、所属の企業か管理者にご相談ください。</p>
@else
  <p>今の所属：{{ $sesName }}</p>
  @if($affBlocker)
    <p class="muted">{{ $affBlocker }}</p>
  @elseif(!$affTargets)
    <p class="muted">移せる参加中の SES がありません。</p>
  @else
    {{-- 確認の文は、選んだ企業の名前を入れるため、ここで作る（JavaScript が無いときは確認なしで送られる。送る側の守りは Affiliation にある） --}}
    <form method="post" action="{{ url('/engineers/'.$e->id.'/affiliation') }}"
      onsubmit="var s = this.elements['ses_id']; if (!s.value) { alert('変更先を選んでください。'); return false; } return confirm('所属を「' + @js($sesName) + '」から「' + s.options[s.selectedIndex].text + '」に変えます。' + @js($sesName) + ' の担当者からは、この方（スキル・経歴・書類を含む）が見えなくなります。よろしいですか？')">@csrf
      <div class="field"><label>変更先</label>
        <select name="ses_id">
          <option value="">変更先を選んでください</option>
          @foreach($affTargets as $sid => $sname)<option value="{{ $sid }}">{{ $sname }}</option>@endforeach
        </select></div>
      <button class="btn">所属を変える</button>
    </form>
    <p class="muted">変えると、今の企業の担当者からは見えなくなります。過去の応募・契約・請求の記録は、今の企業のまま残ります。</p>
    @if(auth()->user()->role === 'ses')<p class="muted">移す先の企業にも、あらかじめお伝えください。</p>@endif
  @endif
@endif
</x-card>
@if(!$isEg && $e->status !== 'left')
<x-card title="担当者を付け替える" id="staff">
  <p>今の担当者：@if($staffNow)<x-code :v="$staffNow->staff_code" /> {{ $staffNow->name }}@else — @endif</p>
  <p class="muted">同じ企業の担当者の中で付け替えられます。</p>
  <form method="post" action="{{ url('/engineers/'.$e->id.'/staff') }}" onsubmit="return confirm('担当者を付け替えます。新しい担当者と、前の担当者・ご本人にお知らせが届きます。')">@csrf
    <div class="field"><label>担当者</label>
      <select name="staff_user_id">
        @foreach($staffCandidates as $c)<option value="{{ $c->id }}" @selected($staffNow && (int) $staffNow->id === (int) $c->id)>{{ id_title($c->staff_code, $c->name) }}</option>@endforeach
      </select></div>
    <button class="btn">付け替える</button>
  </form>
  <h3>付け替えの記録</h3>
  @php
    $logUsers = DB::table('users')->whereIn('id', $staffLogs->flatMap(fn ($l) => [$l->from_user_id, $l->to_user_id, $l->changed_by])->filter()->unique()->all())->get(['id', 'name', 'ses_id', 'staff_code', 'admin_code'])->keyBy('id');
    // 記録の人の ID。管理者が見るときは CH-（担当者でない管理者は AD-）。自社の担当者には、今の企業の人の CH- だけ（前の企業の人の ID と AD- は出さない）
    $codeOf = fn ($x) => auth()->user()->role === 'admin' ? ($x->staff_code ?: $x->admin_code) : ((int) $x->ses_id === (int) $e->ses_id ? $x->staff_code : null);
  @endphp
  <x-table :head="['日時', '前', '後', 'した人', '理由']" :count="$staffLogs->count()">
  @foreach($staffLogs as $l)
    <tr><td>{{ fmt_dt($l->created_at) }}</td>@foreach([$l->from_user_id, $l->to_user_id, $l->changed_by] as $uid)@php $x = $uid ? ($logUsers[$uid] ?? null) : null; @endphp<td>@if($x)@if($codeOf($x))<x-code :v="$codeOf($x)" /> @endif{{ $x->name }}@else — @endif</td>@endforeach<td>{{ \App\Services\EgStaff::REASONS[$l->reason] ?? $l->reason }}</td></tr>
  @endforeach
  </x-table>
</x-card>
@endif
@endif
<x-card><form method="post" action="{{ url($action) }}">@csrf<div class="grid2">
<div class="pair">
<x-field label="氏名（姓）" name="name_sei" :value="$nameSei" required />
<x-field label="氏名（名）" name="name_mei" :value="$nameMei" required />
</div>
<div class="pair">
<x-field label="ふりがな（姓）" name="kana_sei" :value="$kanaSei" placeholder="やまだ" required />
<x-field label="ふりがな（名）" name="kana_mei" :value="$kanaMei" placeholder="たろう" required hint="スキルシートのイニシャル（T.Y）に使います" />
</div>
<x-field label="メールで呼ぶ名前（愛称など）" name="nickname" :value="$e->nickname ?? null" placeholder="たろうさん" hint="案件の案内メールの宛名に使います。空なら氏名" />
@unless($isEg)<x-field label="メールアドレス" name="email" type="email" :value="$e->email ?? null" />@endunless
<x-field label="生まれた年" name="birth_year" type="number" :value="$e->birth_year ?? null" placeholder="1985" />
<x-field label="最寄り駅" name="nearest_station" :value="$e->nearest_station ?? null" />
<x-field label="IT の経験年数" name="years_exp" type="number" step="0.5" :value="num_disp($e->years_exp ?? null)" />
<x-field label="希望単価（万円／月）" name="desired_price" type="number" step="0.5" :value="num_disp($e->desired_price ?? null)" />
<x-field label="下限の単価（万円／月）" name="min_price" type="number" step="0.5" :value="num_disp($e->min_price ?? null)" hint="マッチングにだけ使い、外には出しません" />
<x-field label="稼働できる日" name="available_from" type="date" :value="$e->available_from ?? null" />
<x-field label="希望の働き方" name="work_style" type="select" :options="PARK_LABELS['workStyle']" :value="$e->work_style ?? 'any'" />
<x-field label="週の稼働日数" name="days_per_week" type="number" min="1" :value="$e->days_per_week ?? 5" />
@if($isEg)
  @php $st = $e->status ?? 'available'; $opts = ['available' => '案件を探している', 'unavailable' => '今は休止'] + (in_array($st, ['working', 'proposing']) ? [$st => lbl('engStatus', $st)] : []); @endphp
  <x-field label="稼働状況" name="status" type="select" :options="$opts" :value="$st" />
@elseif(($e->status ?? '') === 'left')
  <div class="field"><label>登録状況</label><p>退会済み（退会は、詳細の画面の「退会」で行います。ここからは変えられません）</p></div>
@else
  <x-field label="稼働状況" name="status" type="select" :options="array_diff_key(PARK_LABELS['engStatus'], ['left' => 1])" :value="$e->status ?? 'available'" />
@endif
</div>
<x-status-legend kind="work" />
<x-field label="強み（ひとこと）" name="strengths" :value="$e->strengths ?? null" placeholder="例：業務系 Java の設計〜テストを1人で回せる" />
<x-field label="自己PR" name="summary" type="textarea" rows="5" :value="$e->summary ?? null" hint="得意分野と、どんな現場で力を出せるか。事実だけを書きます。" />
<a class="btn ghost" href="{{ url('/engineers/'.$e->id) }}">戻る</a> <button class="btn">保存する</button></form></x-card>
@endsection
