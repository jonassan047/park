@php
    $u = auth()->user();
    // 上のタブ（2026-11-27 TEZZO の見本：4つずつ2段のボタン。使い方はログアウトの近く）
    // [タブの名前, [[href, 画面の名前], …], 追加の class]。タブを押すと最初の画面を開く。画面が複数あるタブは、選んだときに下の段に並べる
    $nav = [
        'admin' => [
            ['ダッシュボード', [['/admin', 'ダッシュボード'], ['/admin/reports', '分析'], ['/admin/ai', 'AI'], ['/admin/admins', '管理者一覧'], ['/admin/settings', '設定']]],
            ['SES・担当者', [['/admin/ses', 'SES・担当者一覧']]],
            ['エンジニア', [['/admin/engineers', 'エンジニア一覧']]],
            ['プロバイダー', [['/admin/providers', 'プロバイダー一覧']]],
            ['案件', [['/admin/cases', '案件一覧']]],
            ['選考・応募', [['/admin/applications', 'エンジニア応募状況一覧']]],
            ['上位調整', [['/admin/upper', '上位調整']]], // v0.47.0 下の段をやめた。受信メールは上位調整の画面から
            ['契約・業務', [['/admin/contracts', 'エンジニア契約状況一覧']]],
            ['連絡・問合せ', [['/threads', '案件のやり取り'], ['/admin/messages', 'エンジニアとのやり取り'], ['/mails', '連絡メール'], ['/admin/mail', 'メール']], 'contact'],
        ],
        'ses' => [
            ['ダッシュボード', [['/ses', 'ダッシュボード']]],
            ['SES・担当者', [['/ses/company', 'SES']]],
            ['エンジニア', [['/ses/engineers', 'エンジニア一覧']]],
            ['プロバイダー', [['/ses/providers', 'プロバイダー一覧']]],
            ['案件', [['/ses/cases', '案件一覧']]],
            ['選考・応募', [['/ses/applications', 'エンジニア応募状況一覧']]],
            ['上位調整', [['/ses/upper', '上位調整']]], // v0.47.0 下の段をやめた。届いたメールは上位調整の画面から
            ['契約・業務', [['/ses/contracts', 'エンジニア契約状況一覧']]],
            ['連絡・問合せ', [['/threads', '案件のやり取り'], ['/mails', '連絡メール']], 'contact'],
        ],
        'eg' => [
            ['ダッシュボード', [['/eg', 'ダッシュボード']]],
            ['プロフィール', [['/eg/profile', 'プロフィール']]],
            ['スキルシート', [['/eg/sheet', 'スキルシート']]],
            ['案件', [['/eg/offers', '案件']]],
            ['上位調整', [['/eg/applications', '上位調整']]],
            ['契約・業務', [['/eg/contracts', '契約・業務']]],
            ['連絡・問合せ', [['/eg/messages', '管理者とのやり取り'], ['/mails', '連絡メール']], 'contact'],
        ],
    ][$u->role ?? ''] ?? [];
    // 2要素認証が済むまでは、メニューを出さない
    $passed = $u && (int) session(\App\Support\TwoFactor::SESSION_KEY) === (int) $u->id;
    // 兼任の人は、立場を選ぶまでもメニューを出さない
    $dual = $u && is_dual();
    $acting = $dual ? session('acting_role') : null;
    // 「兼任」の文は、2つの立場がどちらも使えるときだけ出す（片方が止まっていれば、その立場だけの人と同じ見え方）
    $usableNow = $dual ? \App\Services\Workflow::usableRoles(DB::table('users')->find($u->id)) : [];
    $dualBoth = $dual && count($usableNow) >= 2;
    if ($dual && !$acting) $passed = false;
    if ($u && !$passed) $nav = [];
    $path = '/'.trim(request()->path(), '/');
    // ダッシュボード（/admin・/ses・/eg）は、配下の画面を開いても「選択中」にしない（そのページ自身のときだけ）
    $homes = ['/admin', '/ses', '/eg'];
    // 共通の詳細画面（/cases/1 など）は、その種類のメニューを「選択中」にする
    $alias = [
        'admin' => ['/cases' => '/admin/cases', '/engineers' => '/admin/engineers', '/applications' => '/admin/applications', '/interviews' => '/admin/applications', '/contracts' => '/admin/contracts', '/invoices' => '/admin/invoices'],
        'ses' => ['/cases' => '/ses/cases', '/engineers' => '/ses/engineers', '/applications' => '/ses/applications', '/interviews' => '/ses/applications', '/contracts' => '/ses/contracts', '/invoices' => '/ses/invoices'],
        'eg' => ['/cases' => '/eg/offers', '/applications' => '/eg/applications', '/interviews' => '/eg/applications', '/contracts' => '/eg/contracts'],
    ][$u->role ?? ''] ?? [];
    $current = $path;
    foreach ($alias as $from => $to) if (str_starts_with($path, $from.'/')) { $current = $to; break; }
    // 案件のやり取りの画面は、「案件のやり取り」のメニューを選択中にする
    if (in_array($u->role ?? '', ['admin', 'ses'], true) && preg_match('#^/cases/\d+/threads/#', $path)) $current = '/threads';
    // 届いたメール・受信メール・プロバイダーへの返信の画面は、「上位調整」を選択中にする（v0.47.0）
    $upperHome = ($u->role ?? '') === 'admin' ? '/admin/upper' : '/ses/upper';
    if (str_starts_with($path, '/inbound') || str_starts_with($path, '/admin/inbound') || str_starts_with($path, '/provider-mails')) $current = $upperHome;
    // v0.54.1 プロバイダーへの返信（提案メール）の画面は、「選考・応募」から来るので、そのタブを選択中にする（TEZZO 2026-12-12）
    if (str_starts_with($path, '/provider-mails')) $current = ($u->role ?? '') === 'admin' ? '/admin/applications' : '/ses/applications';
    if (($u->role ?? '') === 'eg' && str_starts_with($path, '/engineers/')) $current = str_ends_with($path, '/sheet') ? '/eg/sheet' : (str_ends_with($path, '/messages') ? '/eg/messages' : '/eg/profile');
    if (str_starts_with($path, '/ses/')) $current = $path;
    // v0.44.0 応募ごとの上位調整と、エンジニアの日程の回答は「上位調整」を選択中にする
    if (preg_match('#^/applications/\d+/upper$#', $path)) $current = $upperHome;
    if (str_starts_with($path, '/eg/interviews/')) $current = '/eg/applications';
    // 選択中の画面と、それを含むタブ
    // 請求の画面は、タブが無くなったので「契約・業務」を選択中にする
    if (in_array($u->role ?? '', ['admin', 'ses'], true) && (str_starts_with($path, '/admin/invoices') || str_starts_with($path, '/ses/invoices') || str_starts_with($path, '/invoices/'))) $current = ($u->role === 'admin' ? '/admin' : '/ses').'/contracts';
    $isOn = fn ($href) => $current === $href || (!in_array($href, $homes, true) && str_starts_with($current, $href.'/'));
    $activeTab = null;
    foreach ($nav as $i => $tab) foreach ($tab[1] as [$href]) if ($isOn($href)) { $activeTab = $i; break 2; }
    // ベルの数：兼任の人は、いまの立場の分だけ。もう一方の立場あての未読は、帯に出す
    $unreadQ = $u ? DB::table('app_notifications')->where('user_id', $u->id)->whereNull('read_at') : null;
    $unread = $u ? ($dual ? (clone $unreadQ)->where(fn ($w) => $w->whereNull('for_role')->orWhere('for_role', $u->role))->count() : $unreadQ->count()) : 0;
    $otherUnread = ($dual && $acting) ? (clone $unreadQ)->whereNotNull('for_role')->where('for_role', '!=', $u->role)->count() : 0;
    $otherName = ['admin' => '管理者', 'ses' => '担当者', 'eg' => 'エンジニア'];
    // 担当者の立場のとき：プロバイダーからの未読の返事（自動のものは除く）。件数・最小の id・案件名を 1 回の問い合わせで取る
    $provMail = null;
    if ($u && $passed && $u->role === 'ses') {
        $provMail = \App\Services\Inbound::query($u)->where('i.sender_kind', 'provider')->whereNull('i.ses_read_at')->whereNull('i.auto')
            ->select(DB::raw('count(*) as n, min(i.id) as first_id, min(c.title) as first_title'))->first();
        if (!$provMail || !(int) $provMail->n) $provMail = null;
    }
    $flash = session('flash');
    $print = $print ?? false;
    // 区切りのページは、名前・ID・企業名などを出さない（メニューとログアウトだけ残す）
    $noPersonal = $noPersonal ?? false;
@endphp
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{ $title }} | {{ setting('app_name') }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=M+PLUS+Rounded+1c:wght@400;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/park.css') }}?v={{ filemtime(public_path('css/park.css')) }}">
</head>
<body class="{{ $print ? 'print' : '' }} role-{{ $u->role ?? 'guest' }} theme-{{ $u->role ?? 'guest' }}">
@unless($print || ($noHeader ?? false))
<header class="top {{ $u ? 'member' : '' }}"><div class="wrap">
  @if($u)
    {{-- 2026-11-30 TEZZO のデザインテンプレート：左にロゴ（ドーム）と PARK、ベル、企業名・氏名・権限、8つのタブ、右に連絡・問合せと使い方・ログアウト --}}
    <a class="logo" href="{{ url('/') }}"><span class="logodome"><img src="{{ asset('img/dome.png') }}" alt=""></span><span class="name">{{ setting('app_name') }}<small>SES とエンジニアが集う庭</small></span></a>
    <div class="me who-box">
      @unless($noPersonal)
      <a href="{{ url('/notifications') }}" class="bell {{ $unread ? '' : 'none' }}" title="通知">🔔@if($unread)<b>{{ $unread }}</b>@endif</a>
      <a href="{{ url('/account') }}"><span class="who">{{ user_label($u) }}</span><small><span class="rolepill">{{ $u->role === 'ses' ? staff_kind($u) : lbl('role', $u->role) }}</span>のアカウント</small></a>
      @endunless
    </div>
    <nav class="tabs">@foreach($nav as $i => $tab)@if(($tab[2] ?? '') !== 'contact')<a href="{{ url($tab[1][0][0]) }}" class="{{ $activeTab === $i ? 'tab on' : 'tab' }}">{{ $tab[0] }}</a>@endif @endforeach</nav>
    <div class="side">
      @foreach($nav as $i => $tab)@if(($tab[2] ?? '') === 'contact')<a href="{{ url($tab[1][0][0]) }}" class="{{ $activeTab === $i ? 'contact-link on' : 'contact-link' }}">{{ $tab[0] }}</a>@endif @endforeach
      <div class="me">
        @if($passed)<a href="{{ url('/manual') }}" class="howto {{ $isOn('/manual') ? 'on' : '' }}">使い方</a>@endif
        <form method="post" action="{{ url('/logout') }}" class="inline">@csrf<button class="link">ログアウト</button></form>
      </div>
    </div>
  @else
    <a class="logo" href="{{ url('/') }}"><img class="mark sprig" src="{{ asset('img/sprig.jpg') }}" alt=""><span class="name">{{ setting('app_name') }}<small>SES とエンジニアが集う庭</small></span></a>
    <nav></nav><div class="me"><a href="{{ url('/manual') }}">使い方</a><a href="{{ url('/apply') }}">参加のお申し込み</a><a class="btn small" href="{{ url('/login') }}">ログイン</a></div>
  @endif
</div>
</header>
@endunless
@unless($print)
{{-- ログイン中の立場（2要素認証が済んだ人だけ） --}}
@if($passed && !$noPersonal)
<div class="loginbar"><div class="wrap">
  <span class="sr-only">
  @if($u->role === 'admin')管理者{{ $u->company_name ? '（'.$u->company_name.'）' : '' }}としてログインしています：{{ $u->name }}
  @elseif($u->role === 'ses'){{ staff_kind($u) }}（{{ DB::table('ses_companies')->where('id', $u->ses_id)->value('name') }}）としてログインしています
  @else エンジニアとしてログインしています
  @endif
  </span>
  <form method="get" action="{{ url('/find') }}" class="findbar"><input type="text" name="code" placeholder="ID で探す（例：CA-12）" aria-label="ID で探す" maxlength="30"><button type="submit">探す</button></form>
  @if($dual)
    @php $otherNames = collect($usableNow)->reject(fn ($r) => $r === $u->role)->map(fn ($r) => $otherName[$r])->implode('・'); @endphp
    @if($dualBoth)<span class="muted">（{{ $otherNames }}も兼任。立場を変えるときは、ログアウトして入り直してください）</span>@endif
    @if($otherUnread)<a href="{{ url('/notifications') }}">{{ $otherNames }}あてのお知らせが {{ $otherUnread }} 件あります</a>@endif
  @endif
</div></div>
@endif
@endunless
@unless($print || ($noHeader ?? false))
@if($u && $activeTab !== null && count($nav[$activeTab][1]) > 1)
  {{-- 選んだタブに画面が複数あるときの、下の段 --}}
  <div class="subtabs"><div class="wrap">@foreach($nav[$activeTab][1] as [$href, $label])<a href="{{ url($href) }}" class="{{ $isOn($href) ? 'on' : '' }}">{{ $label }}</a>@endforeach</div></div>
@endif
@endunless
{{-- ログイン中の画面は、どれも同じ幅にそろえる（2026-12-01 画面の決まり） --}}
<main class="wrap {{ (($wide ?? false) || ($u && !$print)) ? 'wide' : '' }}">
@if($provMail && !$print && !$noPersonal)
  {{-- プロバイダーから返事が届いていて、まだ開いていないとき（開くと消える） --}}
  <div class="flash warn provmail">プロバイダーからメールが届きました。確認してください（{{ $provMail->n }} 件{{ (int) $provMail->n === 1 && $provMail->first_title ? '：'.$provMail->first_title : '' }}）
    <a class="btn small" href="{{ url((int) $provMail->n === 1 ? '/inbound/'.$provMail->first_id : '/inbound') }}">確認する</a></div>
@endif
@if($flash)<div class="flash toast {{ $flash['type'] }}" role="status">{{ $flash['msg'] }}</div>@endif
@if($errors->any())<div class="flash toast bad" role="alert">@foreach($errors->all() as $err){{ $err }}<br>@endforeach</div>@endif
@php
    // 題の右端の［戻る］（$ttlBack：文字列＝戻り先の URL／false＝出さない／渡さない＝ひとつ前の画面）。ダッシュボードと、手続きの途中の画面には出さない
    $homeUrl = ['admin' => '/admin', 'ses' => '/ses', 'eg' => '/eg'][$u->role ?? ''] ?? '/';
    // 子の画面が $back という名前で別の値（フォームに渡す配列など）を持っていることがあるので、題の［戻る］の指定は $ttlBack
    $backTo = $ttlBack ?? null;
    if ($u && $passed && $backTo === null) $backTo = back_target($path);
    $showBack = $u && $passed && !$print && !($noTitle ?? false) && !$noPersonal && $backTo !== false && !in_array($path, $homes, true);
    $backIsHistory = !is_string($backTo);
    $backHref = $backIsHistory ? $homeUrl : $backTo;
@endphp
@php
    // 画面の先頭は、どの画面も同じ2段（2026-12-07 TEZZO）。
    // ① 題の行（h1）＝企業・エンジニアなどの「ID　名前」。その画面が扱う相手があれば $ttlName、無ければログインしている側（企業・エンジニア・管理者）。ログイン前は PARK
    // ② 帯＝大項目の名前。$ttlBand、無ければ下の表、無ければ画面名。帯を自分で並べるダッシュボードは false を渡す
    // ブラウザのタブの名前は、画面名（$title）のまま
    $heading = $ttlName ?? null;
    if ($heading === null && $u && $passed && !$noPersonal) {
        if ($u->role === 'ses') {
            $me = DB::table('ses_companies')->where('id', $u->ses_id)->first(['code', 'name']);
            if ($me) $heading = id_title($me->code, $me->name);
        } elseif ($u->role === 'eg') {
            $me = DB::table('engineers')->where('id', $u->engineer_id)->first(['code', 'name']);
            if ($me) $heading = id_person($me->code, $me->name);
        } elseif ($u->role === 'admin') {
            $heading = id_person($u->admin_code, $u->name);
        }
    }
    $heading ??= setting('app_name');
@endphp
@unless($noTitle ?? false)<div class="ttl">@unless($print)<img class="sprig" src="{{ asset('img/sprig.jpg') }}" alt="">@endunless<h1>{{ $heading }}</h1>@if($showBack)<a class="btn ttl-back noprint" href="{{ url($backHref) }}"@if($backIsHistory) data-back="history" data-base="{{ rtrim((string) parse_url(url('/'), PHP_URL_PATH), '/') }}/"@endif>← 戻る</a>@endif</div>@endunless
@php
    $bands = ['/admin/ses' => 'SES・担当者情報', '/admin/engineers' => 'エンジニア情報', '/admin/providers' => 'プロバイダー情報', '/ses/providers' => 'プロバイダー情報',
        '/admin/cases' => '案件情報', '/ses/cases' => '案件情報', '/admin/inbound' => '上位調整情報', '/inbound' => '上位調整情報', '/ses/invoices' => '請求情報'];
    $band = ($print || ($noTitle ?? false)) ? false : ($ttlBand ?? $bands[$path] ?? $title);
@endphp
@if($band)<div class="role-hero slim{{ !empty($bandClass) ? ' '.$bandClass : '' }}" style="background-image:url('{{ asset('img/hero.jpg') }}')"><p>{{ $band }}</p></div>@endif
@yield('content')
</main>
@unless($print)<footer class="foot"><p><span class="mark">P</span><b>{{ setting('app_name') }}</b></p><p>SES 企業のみなさまと、エンジニアが同じ木の下で。成約したときだけ、成功報酬をいただく仕組みです。</p><p>困ったときの相談先：<a href="mailto:{{ contact_email() }}">{{ contact_email() }}</a></p><p class="muted">{{ config('park.version') }}</p></footer>@endunless
<script src="{{ asset('js/park.js') }}?v={{ filemtime(public_path('js/park.js')) }}"></script>
</body>
</html>
