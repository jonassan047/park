<?php

// 画面とロジックで使う小さな道具（表示用の言葉・金額・日付・スキル名の正規化）
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

const PARK_LABELS = [
    'role' => ['admin' => '管理者', 'ses' => '担当者', 'eg' => 'エンジニア'], // 担当者＝PARK窓口担当者と一般担当者
    'sesStatus' => ['pending' => '申込済み', 'provisional' => '仮登録中', 'active' => '参加中', 'suspended' => '停止中', 'left' => '退会済み'],
    'engStatus' => ['available' => '待機中', 'proposing' => '提案中', 'working' => '稼働中', 'unavailable' => '休止中', 'left' => '退会済み'],
    // 保存する値（cases.status）の名前。入力欄・管理者の絞り込みで使う。一覧・案件の画面の「状態」は case_badge()
    'caseStatus' => ['draft' => '下書き', 'open' => '進行中', 'filled' => '終了（受注）', 'closed' => '終了'],
    'offerStatus' => ['sent' => '配信済み', 'viewed' => '既読', 'declined' => '見送り', 'applied' => '応募'],
    'appStatus' => ['applied' => '応募', 'submitted' => '書類提出', 'doc_passed' => '書類通過', 'interview' => '面談調整', 'interviewed' => '面談済み', 'won' => '成約', 'rejected' => '見送り', 'withdrawn' => '辞退', 'note' => 'メモ',
        // v0.44.0 プロバイダーとのやり取りの出来事（状態ではなく、経過に残すだけ）
        'pv_question' => 'プロバイダーの問合せ', 'pv_answer' => 'プロバイダーへ回答', 'pv_decline' => 'プロバイダー見合わせ', 'pv_ok' => 'プロバイダー採用'],
    'workStyle' => ['any' => 'どちらでも', 'remote' => 'リモート', 'hybrid' => '一部リモート', 'onsite' => '出社（常駐）'],
    'ivResult' => ['pending' => '結果待ち', 'pass' => '通過', 'fail' => '見送り', 'hold' => '保留（問合せ）'],
    'ivStyle' => ['online' => 'オンライン', 'onsite' => '対面', 'either' => 'どちらでも'],
    // v0.44.0 面談の段階（interviews.stage）・候補の時間帯・プロバイダーの見送りの理由
    // v0.55.0 依頼のあと、すぐエンジニアに聞く（eg_asked）。pv_offered・confirmed は反映前の行だけ
    'ivStage' => ['pv_offered' => 'エンジニアへ未連絡', 'eg_asked' => 'エンジニアの回答待ち', 'eg_answered' => 'プロバイダーへ未送付', 'sent_pv' => 'プロバイダーの確定待ち', 'confirmed' => '決定（エンジニアへ未連絡）', 'notified' => '決定', 'done' => '結果', 'canceled' => '取りやめ'],
    'slotPart' => ['am' => '午前', 'pm' => '午後', 'evening' => '夕方以降', 'allday' => '終日'],
    'pvDeclineReason' => ['skill' => 'スキル・経験が合わない', 'price' => '単価が合わない', 'timing' => '時期が合わない', 'filled' => 'ほかの方で決まった', 'canceled' => '案件の中止・変更', 'other' => 'その他'],
    'contractStatus' => ['active' => '稼働中', 'ended' => '終了'],
    'invoiceStatus' => ['draft' => '下書き', 'issued' => '発行済み', 'paid' => '入金済み'],
    'mailStatus' => ['queued' => '送信待ち', 'sent' => '送信済み', 'failed' => '失敗', 'saved' => '保存のみ'],
    'skillCat' => ['lang' => '言語', 'fw' => 'フレームワーク', 'db' => 'DB', 'os' => 'OS', 'cloud' => 'クラウド', 'infra' => 'インフラ・ミドルウェア', 'tool' => 'ツール',
        'method' => '工程・開発手法', 'domain' => '業種・業務', 'role' => '役割', 'qual' => '資格', 'langs' => '語学・海外', 'other' => 'その他'],
];
const PARK_REJECT_REASONS = ['スキル・経験の不足', '経験年数', '単価が合わない', '開始日・稼働が合わない', '勤務地・働き方', '面談の受け答え', '他の候補者で決定', '案件の中止・延期', 'その他'];
const PARK_FUNNEL = ['applied', 'submitted', 'doc_passed', 'interview', 'interviewed', 'won'];
const PARK_PHASES = ['要件定義', '基本設計', '詳細設計', '実装', '単体テスト', '結合テスト', '総合テスト', '運用・保守', 'マネジメント'];
const PARK_TONE = [
    'pending' => 'warn', 'provisional' => 'warn', 'active' => 'ok', 'suspended' => 'mute', 'left' => 'mute', 'available' => 'ok', 'proposing' => 'info', 'working' => 'strong', 'unavailable' => 'mute',
    'draft' => 'mute', 'open' => 'ok', 'filled' => 'strong', 'closed' => 'mute', 'sent' => 'info', 'viewed' => 'info', 'declined' => 'mute',
    'applied' => 'info', 'submitted' => 'info', 'doc_passed' => 'ok', 'interview' => 'warn', 'interviewed' => 'warn', 'won' => 'strong', 'rejected' => 'mute', 'withdrawn' => 'mute',
    'pass' => 'ok', 'fail' => 'mute', 'ended' => 'mute', 'issued' => 'warn', 'paid' => 'ok', 'queued' => 'warn', 'failed' => 'bad', 'saved' => 'mute',
    'hold' => 'warn', 'pv_offered' => 'warn', 'eg_asked' => 'warn', 'eg_answered' => 'warn','sent_pv' => 'info', 'confirmed' => 'warn', 'notified' => 'ok', 'done' => 'strong', 'canceled' => 'mute',
];

// 設定（管理者の「設定」画面で変えられる。率は仮）
const PARK_DEFAULT_SETTINGS = [
    'app_name' => 'PARK',
    'fee_initial_rate' => '7',
    'fee_monthly_rate' => '3',
    'monthly_from' => '2',
    'tax_rate' => '10',
    'match_threshold' => '40',
    'operator_name' => 'PARK 管理者',
];

function lbl(string $map, ?string $key): string
{
    return PARK_LABELS[$map][$key] ?? (string) $key;
}

// 管理者の企業名（メールの差出人・署名に使う）。管理者でない・企業名が空なら null
function admin_sender(?object $u): ?string
{
    if (!$u || ($u->role ?? '') !== 'admin') return null;
    $c = trim((string) ($u->company_name ?? ''));
    return $c === '' ? null : $c;
}

// メールの宛名・差出人・画面の名前表示用：「SES名 氏名」（管理者は企業名 + 氏名。企業名がなければ運営の名前 + 氏名）
function user_label(?object $u): string
{
    if (!$u) return '';
    if ($u->role === 'admin') return trim((admin_sender($u) ?? setting('operator_name')).' '.$u->name);
    $s = DB::table('ses_companies')->where('id', $u->ses_id)->first(['name']);
    return trim(($s->name ?? '').' '.$u->name);
}

// 担当者としての表示「会社名 氏名」。担当者を兼ねている管理者（DB の role が admin で ses_id がある）は、管理者の企業名ではなく、兼ねた会社の名前で出す（K13）
function staff_label(?object $u): string
{
    if (!$u) return '';
    if ($u->role === 'admin' && empty($u->ses_id)) return user_label($u);
    $s = DB::table('ses_companies')->where('id', $u->ses_id)->first(['name']);
    return trim(($s->name ?? '').' '.$u->name);
}

// 一覧で「退会済みを表示する」を選んでいるか。?left=1 のときだけ（空・0・配列などは「表示しない」）
function show_left(): bool
{
    return request()->query('left') === '1';
}

// 退会済みの行か。$kind は ses（会社）・staff（担当者のアカウント）・eg（エンジニア）・person（人の一覧。会社が退会済みの人も退会済み。ses_status が要る）
function is_left_row(string $kind, object $row): bool
{
    return match ($kind) {
        'ses', 'eg' => ($row->status ?? '') === 'left',
        'staff' => !empty($row->left_at),
        'person' => !empty($row->left_at) || ($row->ses_status ?? '') === 'left',
    };
}

// 担当者の区分「PARK窓口担当者」「一般担当者」。窓口は企業の rep_user_id の人だけ（交代の途中の次の人は、まだ一般担当者）。
// $s は rep_user_id を持つ会社の行（無ければ、その人の ses_id で読む）
function staff_kind(object $u, ?object $s = null): string
{
    $s ??= DB::table('ses_companies')->where('id', $u->ses_id ?? 0)->first(['rep_user_id']);
    return \App\Support\Requirements::ROLE_NAMES[$s && (int) $s->rep_user_id === (int) $u->id ? 'rep' : 'staff'];
}

// 会社の中の担当者の並びの順位：0 PARK窓口担当者／1 次のPARK窓口担当者／2 一般担当者／3 兼任の管理者
function staff_rank(object $u, object $s): int
{
    if (($u->role ?? '') === 'admin') return 3;
    if ((int) $s->rep_user_id === (int) $u->id) return 0;
    return (int) $s->next_rep_user_id === (int) $u->id ? 1 : 2;
}

// 一覧の並びの選択（値 => 画面の言葉）
const PARK_ORDERS = ['reg' => '登録順', 'company' => 'SES企業ごと', 'kana' => '名前順'];

// ?order= の値。$allowed に無い値（空・配列なども）は $default
function list_order(array $allowed, string $default = 'reg'): string
{
    $v = request()->query('order');
    return is_string($v) && in_array($v, $allowed, true) ? $v : $default;
}

// 問い合わせの文字。文字でなければ（配列など）空
function query_str(string $key): string
{
    $v = request()->query($key);
    return is_string($v) ? trim($v) : '';
}

// 登録順：ID（$codeKey。CH-・EG-）の小さい順。ID が空の行は最後、同じなら id の順
function sort_reg(\Illuminate\Support\Collection $list, string $codeKey): \Illuminate\Support\Collection
{
    $key = fn ($r) => [($r->$codeKey ?? '') === '', (string) ($r->$codeKey ?? ''), (int) $r->id];
    return $list->sort(fn ($a, $b) => $key($a) <=> $key($b))->values();
}

// 企業ごと：会社の ID（ses_code）の小さい順 → $rank（会社の中の順位。無くてもよい） → ID（$codeKey）の順
function sort_by_company(\Illuminate\Support\Collection $list, string $codeKey, ?callable $rank = null): \Illuminate\Support\Collection
{
    $key = fn ($r) => [($r->ses_code ?? '') === '', (string) ($r->ses_code ?? ''), $rank ? $rank($r) : 0, ($r->$codeKey ?? '') === '', (string) ($r->$codeKey ?? ''), (int) $r->id];
    return $list->sort(fn ($a, $b) => $key($a) <=> $key($b))->values();
}

// 一覧の行から退会済みを除く（$show なら除かない）。[表に出す行, ['hidden' => 隠した件数, 'shown' => 出している退会済みの件数]] を返す
function filter_left(\Illuminate\Support\Collection $list, string $kind, ?bool $show = null): array
{
    $show ??= show_left();
    $rest = $list->reject(fn ($r) => is_left_row($kind, $r))->values();
    $n = $list->count() - $rest->count();
    return [$show ? $list : $rest, ['hidden' => $show ? 0 : $n, 'shown' => $show ? $n : 0]];
}

// 人のアカウントの状態（1か所で決める。上から順に判定）：退会済み・停止・仮登録（心当たりなし／期限切れ）・仮登録・参加中。
// 「期限切れ」は別の状態ではなく、仮登録の中の表示
const PARK_ST_PROVISIONAL = '仮登録中';
const PARK_ST_SUSPENDED = '停止中';
const PARK_ST_ACTIVE = '参加中';
const PARK_ST_LEFT = '退会済み';
const PARK_ST_EXPIRED = '仮登録中（期限切れ）';

function user_state(?object $u): string
{
    if (!$u) return 'なし';
    if (!empty($u->left_at)) return PARK_ST_LEFT;
    if (!$u->active) return PARK_ST_SUSPENDED;
    if (empty($u->registered_at)) {
        if (!empty($u->reg_declined_at)) return '仮登録中（心当たりなし）';
        if (empty($u->token) || empty($u->token_expires) || $u->token_expires <= now_str()) return PARK_ST_EXPIRED;
        return PARK_ST_PROVISIONAL;
    }
    return PARK_ST_ACTIVE;
}

// 仮登録の状態か（「仮登録」で始まる言葉）
function is_provisional_state(string $state): bool
{
    return str_starts_with($state, '仮登録');
}

// アカウントのメールアドレスと、仮登録の有効期限（2026-11-04 tezzo）。期限を足すのは、期限内の仮登録だけ。
// 期限切れ・心当たりなしは、隣の登録状況（user_state）で分かるので重ねて書かない（2026-11-29 TEZZO）
function account_mail(?object $u): string
{
    if (!$u) return '—';
    $mail = $u->email ?: '（メールアドレスなし）';
    if (user_state($u) !== PARK_ST_PROVISIONAL) return $mail;
    return $mail.'／有効期限：'.fmt_dt($u->token_expires).' まで';
}

// エンジニアの状態の言葉（一覧・詳細）。$u はそのエンジニアのアカウント（無ければ null）。
// 退会済みのエンジニアは、ログインが無くても「退会済み」。ほかはアカウントの状態が基本。ログインの無い仮登録のエンジニアは「仮登録（未送信）」、兼任の人でエンジニアの立場の登録がまだなら付け足す
function engineer_state(object $e, ?object $u): string
{
    if (($e->status ?? '') === 'left') return PARK_ST_LEFT;
    // 停止したエンジニアは、アカウントの有無にかかわらず「停止中」（稼働状況の欄には出さない）
    if (!empty($e->suspended_at)) return PARK_ST_SUSPENDED;
    if (!$u) return empty($e->registered_at) ? '仮登録中（未送信）' : 'なし';
    $s = user_state($u);
    if ($s === PARK_ST_ACTIVE && empty($e->registered_at)) return '参加中（エンジニアの項目が未入力）';
    return $s;
}

// エンジニアの稼働状況の札。退会済みは「—」（退会は登録状況で出す）
function work_badge(object $e)
{
    if (($e->status ?? '') === 'left') return new HtmlString('—');
    $b = badge('engStatus', $e->status ?? null);
    // v0.61.0 契約満了が登録された稼働中の人は、「満了予定」を添える（提案できる人として EG検索に出ている）
    if (($e->status ?? '') === 'working' && !empty($e->expire_date)) return new HtmlString($b.' <small>'.e(fmt_date($e->expire_date)).' 満了予定</small>');
    return $b;
}

// 状況の言葉の説明（欄外。resources/views/components/status-legend.blade.php が出す）。[見出し, [[値, 説明], …]]
const PARK_STATUS_LEGEND = [
    'ses' => ['参加状況', [
        ['申込済み', '参加のお申し込みを受け付け、管理者の確認を待っています。'],
        ['仮登録中', '管理者が確認し、PARK窓口担当者の本登録（ご案内から7日以内）を待っています。'],
        ['参加中', 'PARK を使える状態です。'],
        ['停止中', '管理者が一時的に止めています。この企業の担当者はログインできません（再開できます）。'],
        ['退会済み', 'PARK をやめた企業です。記録だけ残ります。'],
    ]],
    'account' => ['登録状況', [
        ['仮登録中', 'ご案内のメールを送り、エンジニアの本登録を待っています。期限が切れたもの・心当たりなしと返されたものは、後ろに（ ）で書きます。'],
        ['参加中', '本登録が済み、ログインできます。'],
        ['停止中', '一時的にログインできなくしています（再開できます）。'],
        ['退会済み', 'ログインできません。記録だけ残ります。'],
    ]],
    'account_eg' => ['登録状況', [
        ['未送信', 'ログインのご案内をまだ送っていないエンジニアです。'],
        ['エンジニアの項目が未入力', 'ログインはできますが、エンジニアとしての登録がまだです。'],
    ]],
    'work' => ['稼働状況', [
        ['待機中', '案件を探しています。案件のご案内の候補に出ます。'],
        ['提案中', '案件に応募して、選考が進んでいます（応募すると自動でこうなります）。'],
        ['稼働中', '契約した案件で働いています（契約を登録すると自動でこうなります）。'],
        ['休止中', '今は案件を受けません。ご案内の候補に出ません（エンジニアか担当者が選びます）。'],
    ]],
];

// エンジニアを停止するときの確認の文（エンジニアの詳細と SES の詳細で同じ文を使う）
function engineer_stop_confirm(bool $working, int $inSelection): string
{
    return 'このエンジニアを停止します。ログインできなくなり、案件の配信の候補に出なくなります（再開できます）。'
        .($working ? '稼働中の契約があります。契約・請求はそのまま続きます。' : '')
        .($inSelection ? "選考中の応募 {$inSelection} 件はそのまま残ります。" : '');
}

// 一覧へ戻る URL。$query は一覧で開いていたときの問い合わせの文字（フォームの hidden で送られる）。
// 決まった鍵（q・status・ses・page・left・view・order・kind）の短い文字だけを付け直す。パスは呼ぶ側が固定で渡す（送られた値から作らない）
function list_back(string $path, ?string $query): string
{
    parse_str((string) $query, $p);
    $keep = [];
    foreach (['q', 'status', 'ses', 'page', 'left', 'view', 'order', 'kind'] as $k) {
        if (isset($p[$k]) && is_string($p[$k]) && mb_strlen($p[$k]) <= 200) $keep[$k] = $p[$k];
    }
    $qs = http_build_query($keep);
    return $path.($qs !== '' ? '?'.$qs : '');
}

function badge(string $map, ?string $key): HtmlString
{
    return new HtmlString('<span class="badge '.(PARK_TONE[$key] ?? '').'">'.e(lbl($map, $key)).'</span>');
}

// 案件の状態（2026-12-11 TEZZO）：下書き／候補選択／上位調整／終了。保存する値は変えず、見る人ごとに出す。
// 上位調整は、プロバイダーから最初の面談の依頼が届いたあと。終了は、受注が決まったか、担当者が終了にしたとき。
// 面談・受注は見る人の分だけを見る（SES は自社、エンジニアは自分の分。01_Rules/グループの見え方.md）
const PARK_CASE_STAGES = ['draft' => ['下書き', 'mute'], 'select' => ['候補選択', 'ok'], 'upper' => ['上位調整', 'warn'], 'end' => ['終了', 'mute']];

function case_stage(object $c): string
{
    if ($c->status === 'draft') return 'draft';
    if ($c->status !== 'open') return 'end';
    $u = auth()->user();
    $apps = DB::table('applications')->where('case_id', $c->id);
    if (($u->role ?? '') === 'ses') {
        if (\App\Services\CaseBoard::wonFor((int) $u->ses_id)->has($c->id)) return 'end';
        $apps->where('ses_id', $u->ses_id);
    } elseif (($u->role ?? '') === 'eg') {
        $apps->where('engineer_id', $u->engineer_id);
    }
    if ((clone $apps)->where('status', 'won')->exists()) return 'end';
    return DB::table('interviews')->whereIn('application_id', $apps->select('id'))->exists() ? 'upper' : 'select';
}

function case_badge(object $c): HtmlString
{
    [$label, $tone] = PARK_CASE_STAGES[case_stage($c)];
    return new HtmlString('<span class="badge '.$tone.'">'.$label.'</span>');
}

// 困ったときの相談先
function contact_email(): string
{
    return 'park@jona.jp';
}

function setting(string $key): string
{
    static $cache = null;
    if ($cache === null || app()->runningUnitTests()) {
        $cache = DB::table('settings')->pluck('value', 'key')->all();
    }
    return (string) ($cache[$key] ?? PARK_DEFAULT_SETTINGS[$key] ?? '');
}

function set_setting(string $key, $value): void
{
    DB::table('settings')->updateOrInsert(['key' => $key], ['value' => (string) $value]);
}

function now_str(): string { return date('Y-m-d H:i:s'); }
function today_str(): string { return date('Y-m-d'); }
function this_month(): string { return date('Y-m'); }
function fmt_date($s): string { return $s ? substr((string) $s, 0, 10) : '—'; }
function fmt_dt($s): string { return $s ? substr((string) $s, 0, 16) : '—'; }
function add_months(string $date, int $n): string { return date('Y-m-d', strtotime(substr($date, 0, 10)." +$n months")); }
// その月から n か月後の月末（month_end('2026-11-15', 2) → '2027-01-31'）
function month_end(string $date, int $n = 0): string
{
    [$y, $m] = array_map('intval', explode('-', substr($date, 0, 7)));
    return date('Y-m-d', mktime(0, 0, 0, $m + $n + 1, 0, $y));
}
function month_diff(string $fromYm, string $toYm): int
{
    // 先頭7文字が「2019-04」の形でなければ 0 を返す（「2019/4」などで落ちないように）
    if (!ym_valid(substr($fromYm, 0, 7)) || !ym_valid(substr($toYm, 0, 7))) return 0;
    [$y1, $m1] = array_map('intval', explode('-', substr($fromYm, 0, 7)));
    [$y2, $m2] = array_map('intval', explode('-', substr($toYm, 0, 7)));
    return ($y2 - $y1) * 12 + ($m2 - $m1);
}
// 年月が「2019-04」の形か（月は 01〜12）
function ym_valid($s): bool
{
    return is_string($s) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $s) === 1;
}
// 年月の期間を、月の通し番号（年×12＋月−1）の並びにする。始まりや終わりの形が違う・期間が逆なら空。
// 終わりが空なら今月まで、今月より先なら今月で打ち切る
function ym_months(?string $from, ?string $to): array
{
    if (!ym_valid($from)) return [];
    $serial = fn (string $ym) => (int) substr($ym, 0, 4) * 12 + (int) substr($ym, 5, 2) - 1;
    $cur = $serial(now()->format('Y-m'));
    if ($to === null || $to === '') $end = $cur;
    elseif (ym_valid($to)) $end = min($serial($to), $cur);
    else return [];
    $start = $serial($from);
    return $end < $start ? [] : range($start, $end);
}
// 月数を「1年3か月」の言い方にする
function fmt_months(int $n): string
{
    if ($n < 12) return $n.'か月';
    return intdiv($n, 12).'年'.($n % 12 ? ($n % 12).'か月' : '');
}
function days_between(string $a, string $b): int { return (int) round((strtotime(substr($b, 0, 10)) - strtotime(substr($a, 0, 10))) / 86400); }

function yen($n): string { return '¥'.number_format(round((float) $n)); }
function man($n): string
{
    if ($n === null || $n === '') return '—';
    $v = (float) $n;
    return (floor($v) == $v ? number_format($v) : rtrim(rtrim(number_format($v, 1), '0'), '.')).'万円';
}
// 10.0 → 10、6.5 → 6.5（小数点がある数だけ、末尾の 0 を消す）
function num_disp($n): string
{
    if ($n === null || $n === '') return '';
    $s = (string) $n;
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}
function pct($a, $b): string { return $b ? (round($a / $b * 1000) / 10).'%' : '—'; }
function age_text($y): string { return $y ? (date('Y') - $y).'歳前後' : ''; }
// 画面の一覧・詳細で使う短い形（2026-11-28 TEZZO）。外に出すスキルシートは age_text のまま
function age_short($y): string { return $y ? (date('Y') - $y).'±' : '—'; }
// 一覧用の短い形：65万／即日・26/12/05／市区町村まで／スキルの（）書きを省く
function man_short($n): string { return preg_replace('/万円$/u', '万', man($n)); }
function date_short($d): string { if (!$d) return '—'; $d = substr((string) $d, 0, 10); return $d <= today_str() ? '即日' : date('y/m/d', strtotime($d)); }
function city_only($a): string { if (!$a) return '—'; return preg_match('/^((?:東京都|北海道|(?:京都|大阪)府|.{2,3}県)?(?:(?:四日市|廿日市|野々市|大和郡山|郡山|郡上|蒲郡|小郡|東村山|武蔵村山|十日町)市|[^市区郡]{1,6}郡.{1,6}?[町村]|.{1,6}?市.{1,4}?区|.{1,6}?[市区町村]))/u', trim((string) $a), $m) ? $m[1] : (string) $a; }
function skills_short($s): string { return preg_replace('/（[^（）]*）/u', '', (string) $s); }

// 「Java、Spring Boot / AWS」をリストにする
function parse_list($s): array
{
    return array_values(array_filter(array_map('trim', preg_split('/[,、，\/／\n・;；|]+/u', (string) $s)), fn ($x) => $x !== ''));
}

// 案件の必須・尚可を項目に分ける（「運用・保守」「CI/CD」のように、「・」「/」を含むマスタの名前は割らない）
if (!function_exists('skill_items')) {
    function skill_items($s): array
    {
        return \App\Support\CaseKeywords::items($s);
    }
}

const PARK_SKILL_ALIASES = [
    'js' => 'javascript', 'ecmascript' => 'javascript', 'ts' => 'typescript', 'postgres' => 'postgresql', 'psql' => 'postgresql',
    'golang' => 'go', 'k8s' => 'kubernetes', 'reactjs' => 'react', 'vuejs' => 'vue', 'vue3' => 'vue', 'node' => 'nodejs',
    'amazonwebservices' => 'aws', 'googlecloud' => 'gcp', 'googlecloudplatform' => 'gcp', 'microsoftazure' => 'azure',
    'csharp' => 'c#', 'cplusplus' => 'c++', 'springframework' => 'spring', 'mssql' => 'sqlserver', 'oracledb' => 'oracle', 'oracledatabase' => 'oracle',
    'nextjs' => 'next', 'nuxtjs' => 'nuxt', 'html5' => 'html', 'css3' => 'css', 'python3' => 'python', 'php8' => 'php', 'php7' => 'php',
    'java8' => 'java', 'java11' => 'java', 'java17' => 'java', 'mysql8' => 'mysql',
];
// 技術マスタにある言葉は、正式な名前にそろえてから比べる（Postgres と PostgreSQL を同じにする）
function norm_skill($s): string
{
    $t = \App\Support\SkillCatalog::find((string) $s);
    return $t ? norm_skill_raw($t[1]) : norm_skill_raw($s);
}

// 文字だけの正規化（小文字・全角→半角・空白や記号を外す）
function norm_skill_raw($s): string
{
    $k = mb_strtolower(mb_convert_kana((string) $s, 'as')); // 全角の英数字・空白を半角に
    $k = preg_replace('/[（(].*?[)）]/u', '', $k);
    $k = preg_replace('/[\s.\-_]/u', '', $k);
    return PARK_SKILL_ALIASES[$k] ?? $k;
}
// 業務経歴の1件で使った技術（技術・OS／ツール・言語・DB の欄をまとめ、「PHP(Laravel)」は PHP と Laravel に分ける）
function project_techs($p): array
{
    $all = [];
    foreach (['tech', 'os_tools', 'langs', 'dbs'] as $f) {
        foreach (parse_list($p->$f ?? '') as $w) {
            if (preg_match('/^(.+?)[（(](.+)[)）]$/u', $w, $m)) {
                $all[] = trim($m[1]);
                foreach (preg_split('/[,、他]+/u', $m[2]) as $x) if (trim($x) !== '') $all[] = trim($x);
            } else $all[] = $w;
        }
    }
    return array_values(array_unique($all));
}

// 短くて、ほかの名前の中に入りやすい名前（Word は WordPress に入る）。これらは、完全に同じときだけ一致にする（norm_skill_raw の形）
const PARK_EXACT_ONLY = ['word', 'erp', 'sso', 'dbt'];

// 名前が似ていても別の技術（Java と JavaScript など）は一致にしない
function loose_match(string $a, string $b): bool
{
    if (in_array($a, PARK_EXACT_ONLY, true) || in_array($b, PARK_EXACT_ONLY, true)) return $a === $b;
    if (!str_contains($a, $b) && !str_contains($b, $a)) return false;
    foreach ([['java', 'javascript']] as [$x, $y]) {
        if ((str_starts_with($a, $x) && str_starts_with($b, $y) && !str_starts_with($a, $y))
            || (str_starts_with($b, $x) && str_starts_with($a, $y) && !str_starts_with($b, $y))) return false;
    }
    return true;
}

// 企業名・SES名の整え：文字列でなければ空、改行などの制御文字を取り、前後の空白（全角も）を取る。空なら null
function clean_name($v): ?string
{
    if (!is_string($v)) return null;
    $v = preg_replace('/^[\s　]+|[\s　]+$/u', '', preg_replace('/\p{Cc}/u', '', $v) ?? '') ?? '';
    return $v === '' ? null : $v;
}

// 氏名を最初の空白（半角・全角。続く空白は1つ）で姓と名に分ける。空白が無ければ全体が姓。空なら [null, null]
function split_name(?string $full): array
{
    $s = clean_name($full);
    if ($s === null) return [null, null];
    $p = preg_split('/[\s　]+/u', $s, 2);
    return [$p[0], isset($p[1]) && $p[1] !== '' ? $p[1] : null];
}

// 姓と名を半角の空白でつなぐ。片方だけならそれ、両方なければ null
function join_name(?string $sei, ?string $mei): ?string
{
    $sei = clean_name($sei);
    $mei = clean_name($mei);
    if ($sei !== null && $mei !== null) return $sei.' '.$mei;
    return $sei ?? $mei;
}

// 氏名の入力から [氏名, 姓, 名] を返す。姓・名の2欄（{$base}_sei・{$base}_mei）のどちらかがあればそれを使い、
// 無ければ1欄 $full（古い呼び方）を最初の空白で分ける。文字数は切らない（呼ぶ側で調べる）。どちらも空なら [null, null, null]
function name_parts(array $in, string $base, string $full): array
{
    if (isset($in[$base.'_sei']) || isset($in[$base.'_mei'])) {
        [$sei, $mei] = [clean_name($in[$base.'_sei'] ?? null), clean_name($in[$base.'_mei'] ?? null)];
    } else {
        [$sei, $mei] = split_name(is_string($in[$full] ?? null) ? $in[$full] : null);
    }
    return [join_name($sei, $mei), $sei, $mei];
}

// 郵便番号をそろえる。空なら null、7桁の数字（ハイフン・〒・全角・空白は許す）なら「123-4567」、それ以外は false
function postal_norm($v)
{
    if ($v === null) return null;
    $s = mb_convert_kana((string) $v, 'n'); // 全角の数字を半角に
    $s = str_replace(['－', 'ー', '‐', '−', '―'], '-', $s);
    $s = preg_replace('/[\s　]+/u', '', $s) ?? '';
    $s = preg_replace('/^〒/u', '', $s) ?? '';
    if ($s === '') return null;
    if (preg_match('/^(\d{3})-?(\d{4})$/', $s, $m)) return $m[1].'-'.$m[2];
    return false;
}

// 郵便番号と住所を「〒123-4567 住所」の形で見せる。どちらも無ければ「—」。そろえられない古い郵便番号は入っているとおりに出す
function postal_address(?string $postal, ?string $address): string
{
    $p = trim((string) $postal);
    if ($p !== '') {
        $n = postal_norm($p);
        $p = '〒'.($n ? $n : $p);
    }
    $a = trim((string) $address);
    $out = trim($p.' '.$a);
    return $out === '' ? '—' : $out;
}

function int_or_null($v): ?int { return is_numeric($v) ? (int) $v : null; }
function num_or_null($v): ?float { return is_numeric($v) ? (float) $v : null; }
function str_in($v): ?string
{
    if (is_array($v)) $v = implode(',', $v);
    $v = trim((string) $v);
    return $v === '' ? null : $v;
}

// 兼任（エンジニアと、SES 担当者・管理者を兼ねる）の人か。ActingRole ミドルウェアが、この要求の間だけ覚えておく
function is_dual(): bool
{
    return (bool) request()->attributes->get('park_dual', false);
}

// 兼任の人の、DB の本来の役割（いまの立場ではなく users.role）。兼任でなければ null
function base_role(): ?string
{
    return is_dual() ? request()->attributes->get('park_base_role') : null;
}

// 詳細画面の「一覧に戻る」の行き先（役割ごと）
function list_url(string $kind): string
{
    $role = auth()->user()->role ?? 'admin';
    $map = [
        'engineers' => ['admin' => '/admin/engineers', 'ses' => '/ses/engineers', 'eg' => '/eg'],
        'cases' => ['admin' => '/admin/cases', 'ses' => '/ses/cases', 'eg' => '/eg/offers'],
        'applications' => ['admin' => '/admin/applications', 'ses' => '/ses/applications', 'eg' => '/eg/applications'],
        'contracts' => ['admin' => '/admin/contracts', 'ses' => '/ses/contracts', 'eg' => '/eg/contracts'],
    ];
    return url($map[$kind][$role] ?? '/');
}

// 企業代表者の表示。「窓口に同じ」なら、いまの PARK窓口担当者の氏名（窓口が替われば表示も替わる）に「（窓口に同じ）」を添える。
// 「記入」なら記入した氏名。CH- は、呼ぶ側が「窓口に同じ」のときだけ前に置く
function ceo_label(object $s): string
{
    if (!isset($s->ceo_same) || $s->ceo_same) return (\App\Services\Registration::repName($s)[0] ?: '—').'（窓口に同じ）';
    return trim((string) ($s->ceo_name ?? '')) !== '' ? (string) $s->ceo_name : '—';
}

// 題の右の［戻る］の戻り先。URL の文字（パスだけ）／null＝ひとつ前の画面（history）／false＝［戻る］を出さない（手続きの途中）
// 画面ごとの @extends に 'back' を渡せば、そちらを使う（layouts/app.blade.php）。渡さない画面は、ここで決める
function back_target(string $path)
{
    $role = auth()->user()->role ?? '';
    if (preg_match('#^/(welcome|register/complete|eg/consent|login/role|two-factor(/.*)?)$#', $path)) return false;
    // ログイン前の画面（ログイン中に開いても出さない）
    if (preg_match('#^/(r|apply|invite|reset|forgot|setup)(/|$)#', $path)) return false;
    // 仮登録の内容を直す画面：その人の親の画面へ
    if (preg_match('#^/people/(\d+)/edit$#', $path, $m)) {
        $t = DB::table('users')->where('id', $m[1])->first(['role', 'ses_id', 'engineer_id']);
        if (!$t) return null;
        if ($t->role === 'admin') return '/admin/admins/'.$m[1];
        if ($t->role === 'eg' && $t->engineer_id) return '/engineers/'.$t->engineer_id;
        if ($role === 'admin') return $t->ses_id ? '/admin/ses/'.$t->ses_id : '/admin/ses';
        return '/ses/company';
    }
    if (preg_match('#^/admin/(reports|ai|admins|settings|audit|ses|engineers|providers|cases|applications|upper|contracts|invoices|messages|mail|inbound)$#', $path)) return '/admin';
    if (preg_match('#^/admin/engineers/\d+/results$#', $path)) return list_url('engineers');
    if ($path === '/admin/skills') return '/admin/engineers';
    if ($path === '/admin/admins/new') return '/admin/admins';
    if (preg_match('#^/admin/admins/(\d+)$#', $path)) return '/admin/admins';
    if (preg_match('#^/admin/admins/(\d+)/edit$#', $path, $m)) return '/admin/admins/'.$m[1];
    if ($path === '/admin/ses/new') return '/admin/ses';
    if (preg_match('#^/admin/ses/(\d+)$#', $path)) return '/admin/ses?view=company';
    if (preg_match('#^/admin/ses/(\d+)/(edit|approve|users/new|users/\d+)$#', $path, $m)) return '/admin/ses/'.$m[1];
    if (preg_match('#^/admin/mail/\d+$#', $path)) return '/admin/mail';
    // プロバイダー（管理者・SES 共通）
    if (preg_match('#^/(admin|ses)/providers$#', $path, $m)) return '/'.$m[1];
    if (preg_match('#^/(admin|ses)/providers/(cases|new|\d+)$#', $path, $m)) return '/'.$m[1].'/providers';
    if (preg_match('#^/admin/providers/(\d+)/edit$#', $path, $m)) return '/admin/providers/'.$m[1];
    // SES
    if (preg_match('#^/ses/(engineers|cases|applications|upper|contracts|invoices|company)$#', $path)) return '/ses';
    if ($path === '/eg/contracts') return '/eg';
    if (preg_match('#^/ses/company/(edit|users/new)$#', $path)) return '/ses/company';
    if (preg_match('#^/ses/engineers/\d+/results$#', $path)) return list_url('engineers');
    // エンジニア
    if (preg_match('#^/eg/(offers|applications)$#', $path)) return '/eg';
    if (preg_match('#^/eg/offers/\d+/(apply|question|decline)$#', $path)) return '/eg/offers';
    // 案件
    if ($path === '/cases/new' || preg_match('#^/cases/\d+$#', $path)) return list_url('cases');
    if (preg_match('#^/cases/(\d+)/threads/\d+$#', $path, $m)) return $role === 'eg' ? '/cases/'.$m[1] : '/threads';
    if (preg_match('#^/cases/(\d+)/#', $path, $m)) return '/cases/'.$m[1];
    if (preg_match('#^/searches/(\d+)$#', $path, $m)) {
        $cid = DB::table('case_searches')->where('id', $m[1])->value('case_id');
        return $cid ? '/cases/'.$cid : null;
    }
    if (preg_match('#^/searches/(\d+)/#', $path, $m)) return '/searches/'.$m[1];
    // エンジニア
    if (preg_match('#^/engineers/\d+$#', $path)) return $role === 'eg' ? '/eg' : list_url('engineers');
    if (preg_match('#^/engineers/(\d+)/messages$#', $path, $m)) return $role === 'eg' ? '/eg' : '/engineers/'.$m[1];
    if (preg_match('#^/engineers/(\d+)/(edit|skills|projects/.+|profile|intro)$#', $path, $m)) return '/engineers/'.$m[1];
    // 選考・契約
    if (preg_match('#^/applications/\d+/upper$#', $path)) return $role === 'admin' ? '/admin/upper' : '/ses/upper';
    if (preg_match('#^/eg/interviews/\d+/answer$#', $path)) return '/eg/applications';
    if (preg_match('#^/applications/\d+$#', $path)) return list_url('applications');
    if (preg_match('#^/interviews/(\d+)$#', $path, $m)) {
        $aid = DB::table('interviews')->where('id', $m[1])->value('application_id');
        return $aid ? '/applications/'.$aid : null;
    }
    if (preg_match('#^/contracts/\d+$#', $path)) return list_url('contracts');
    if (preg_match('#^/contracts/\d+/reports$#', $path)) return list_url('contracts');
    if (preg_match('#^/contracts/(\d+)/reports/\d+$#', $path, $m)) return '/contracts/'.$m[1].'/reports';
    // 受信メール・連絡メール・プロバイダーへの返信・アカウント・使い方
    if (preg_match('#^/inbound/\d+$#', $path)) return $role === 'admin' ? '/admin/inbound' : '/inbound';
    if (preg_match('#^/mails/\d+$#', $path)) return '/mails';
    if (preg_match('#^/provider-mails/(\d+)$#', $path, $m)) {
        $cid = DB::table('provider_mails')->where('id', $m[1])->value('case_id');
        return $cid ? '/cases/'.$cid : null;
    }
    if ($path === '/account/profile') return '/account';
    if (preg_match('#^/manual/.+$#', $path)) return '/manual';
    return null;
}

// あいうえお順（ふりがな。無い人は名前）に並べる。カタカナはひらがなにそろえ、ふりがなも名前も無いものは最後
function sort_kana(\Illuminate\Support\Collection $list, string $kanaKey = 'kana', string $nameKey = 'name'): \Illuminate\Support\Collection
{
    $key = fn ($r) => mb_convert_kana(trim((string) (($r->$kanaKey ?? '') !== '' ? $r->$kanaKey : ($r->$nameKey ?? ''))), 'HVc');
    return $list->sort(function ($a, $b) use ($key) {
        [$x, $y] = [$key($a), $key($b)];
        if ($x === '' || $y === '') return ($x === '') <=> ($y === '');
        return strcmp($x, $y) ?: strcmp((string) ($a->name ?? ''), (string) ($b->name ?? ''));
    })->values();
}

// 一覧を1ページ 20 件に切る。[そのページの行, ページ送りの情報] を返す（ページ番号は ?page=）
function page_slice(\Illuminate\Support\Collection $list, int $per = 20): array
{
    $total = $list->count();
    $last = max(1, (int) ceil($total / $per));
    $page = min($last, max(1, (int) request()->query('page', 1)));
    return [$list->slice(($page - 1) * $per, $per)->values(), ['page' => $page, 'last' => $last, 'total' => $total, 'per' => $per]];
}

// 画面のタイトルなど、名前を出すところは必ず ID とセットにする（2026-11-25 TEZZO「SE-000011　AAA」の形）。ID が無ければ名前だけ。
// $left（退会済み）のときは、後ろに「　退会済み」を付ける
function id_person(?string $code, ?string $name, bool $left = false): string
{
    // 個人の画面の題は、名前に「様」を付ける（企業名は登録どおりなので id_title）
    return id_title($code, $name ? $name.' 様' : $name, $left);
}

function id_title(?string $code, ?string $name, bool $left = false): string
{
    return trim(($code ? $code.'　' : '').($name ?? '')).($left ? '　退会済み' : '');
}

// v0.38.6 お知らせ（ベル）の題を「案件 ID ＋ 段階」で始めて見せる（2026-12-05 TEZZO。正本は 41_Park-Project の 01_Rules/ダッシュボードの表示.md）。
// 保存してある題（メールの件名と同じ）は変えず、画面に出すときだけ並べ替える。戻り：[案件 ID か null, 段階の言葉か null, 残りの題]
// 案件の ID は、題の［CA-］から。無ければ［AP-］（応募）・［CT-］（契約）から案件を引く（応募・契約の ID は題に残す）
function notice_head(string $title): array
{
    static $memo = [];
    $code = null;
    if (preg_match('/［(CA-\d+)］/u', $title, $m)) {
        $code = $m[1];
        $title = trim(str_replace($m[0], '', $title));
    } elseif (preg_match('/［((AP|CT)-\d+)］/u', $title, $m)) {
        $t = $m[2] === 'AP' ? 'applications' : 'contracts';
        $code = $memo[$m[1]] ??= (string) \Illuminate\Support\Facades\DB::table($t)->where("$t.code", $m[1])
            ->join('cases', 'cases.id', '=', "$t.case_id")->value('cases.code');
        if ($code === '') $code = null;
    }
    if (!$code) return [null, null, $title];
    // 題の頭の言葉 → 段階（ダッシュボードの列にそろえる）。頭だけに当て、案件名の中の言葉では決めない。上から順に見る
    $who = '(?:.+? さん )?';
    $map = [
        '/^(SES から案件が登録されました|管理者が貴社の案件として登録しました|案件を登録しました)/u' => '追加',
        '/^(あなたに合う案件が届きました|案件のご案内が届きました|貴社のエンジニアに案件を配信しました|グループの案件が、貴社のエンジニアに届きました)：/u' => 'P提案',
        '/^エンジニアの紹介の依頼：/u' => 'G提案',
        '/^案件を送りました：/u' => 'P・G提案',
        '/^(紹介の依頼の辞退|見送りを受け付けました)：/u' => '見送',
        '/^.+? さんから返事：見送り/u' => '見送',
        '/^'.$who.'(見送り|辞退)：/u' => '見送',
        '/^(提案の依頼|応募を受け付けました|応募がありました|貴社のエンジニアが応募しました|案件に応募しました)：/u' => '応募依頼',
        '/^.+? さんから返事：応募したい/u' => '応募依頼',
        '/^'.$who.'書類提出：/u' => '提案',
        '/^(書類の直しのお願い(?:（\d+回目）)?|書類を直しました|書類をプロバイダーへ送りました|書類の直しのお願いを取り消しました)：/u' => '提案', // v0.60.0
        '/^'.$who.'書類通過：/u' => '上位',
        '/^(面談が決まりました|面談の依頼が来ました|面談を通過しました|面談通過)：/u' => '上位',
        '/^(エンジニアが面談の日程を回答しました|面談の日程を(?:先方|プロバイダー)へ送りました|(?:先方|プロバイダー)が面談の日時を確定しました|面談の候補が出し直されました)：/u' => '上位', // v0.44.0（古い題も残す）
        '/^(担当者から面談の日程の(?:相談|確認)が届きました|本人に面談の日程を相談しました|エンジニアに面談の日程を(?:聞き直しました|聞きました))：/u' => '上位', // v0.47.0・v0.55.0
        '/^(成約の報告|成約しました|成約おめでとうございます|(?:先方|プロバイダー)から合格の連絡がありました|グループの企業が案件を獲得しました)：/u' => '受注', // v0.45.1 獲得
        '/^(不成約の連絡|今回は見送りとなりました)：/u' => '失注',
    ];
    foreach ($map as $re => $w) if (preg_match($re, $title)) return [$code, $w, $title];
    return [$code, null, $title];
}

// ---------- メールのリンクの「宛先の立場」（v0.43.0） ----------
// メールに載せる画面のリンクには ?as=eg／ses／admin を付ける。違う立場で入っている人には開かせない（role ミドルウェアが確かめる）。
if (!function_exists('mail_url')) {
    function mail_url(string $path, ?string $role = null): string
    {
        if (!in_array($role, ['admin', 'ses', 'eg'], true)) return url($path);
        [$p, $frag] = array_pad(explode('#', $path, 2), 2, null);
        return url($p).(str_contains($p, '?') ? '&' : '?').'as='.$role.($frag !== null ? '#'.$frag : '');
    }
}

// リンクの宛先と違う人が開いた：中身は何も出さず、「宛先の人でログインし直してください」の画面（errors/403）にする
if (!function_exists('deny_link')) {
    function deny_link(string $who): never
    {
        request()->attributes->set('park_link_for', $who);
        abort(403, 'このリンクを開く権限がありません。');
    }
}
