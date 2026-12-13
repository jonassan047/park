<?php

namespace App\Services;

use App\Services\Notifier as N;
use App\Services\Workflow as W;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// v0.44.0 上位調整：プロバイダーの返事 → 面談の日程調整 → 面談の結果 → 契約。
// v0.45.1 プロバイダーとのやり取りを扱うのは担当企業（エンジニアの企業）の担当者だけ。案件を振った企業（受注企業）は、振った先の応募に触れない。
// v0.55.0 手順を変えた：プロバイダーが依頼のときに担当者の同席（必要／不要／どちらでも良い）を選び、エンジニアがすぐ回答する。
//         確定したら、エンジニアと担当者に自動で知らせる（担当者の［通達する］は旧い行だけ）。
// お知らせとメールは、記録が確定（commit）したあとで送る（run() に積んだ順）。
class UpperFlow
{
    const KIND = 'upper-flow';
    // v0.55.0 面談の段階：エンジニアの回答待ち（eg_asked）→ プロバイダーへ未送付（eg_answered）→ プロバイダーの確定待ち（sent_pv）→ 決定（notified）→ 結果（done）
    // confirmed は、反映前の行だけに残る（担当者の［エンジニアに日時を知らせる］）。pv_offered は v0.56.0 で eg_asked にまとめた（残りは古い行を読むためだけ）
    const OPEN_STAGES = ['pv_offered', 'eg_asked', 'eg_answered', 'sent_pv', 'confirmed', 'notified'];
    const ATTEND = ['must' => '必要', 'no' => '不要', 'either' => 'どちらでも良い'];   // プロバイダーが選ぶ、担当者の同席（interviews.attend_req）
    const FLOW_STEPS = ['面談依頼（プロバイダー）', '確認・日程調整（エンジニア）', '確認・日程調整（担当者）', '日程確定（プロバイダー）', '確認（エンジニア・担当者）', '結果通知（プロバイダー）'];
    const STAGE_STEP = ['pv_offered' => 1, 'eg_asked' => 1, 'eg_answered' => 2, 'sent_pv' => 3, 'confirmed' => 4, 'notified' => 4, 'done' => 5];
    const LAST_STEP = 5;      // 帯の最後（結果通知）の位置（0 始まり）
    const MAX_SLOTS = 7;      // プロバイダーの候補
    const MAX_EXTRA = 3;      // エンジニアの別案・担当者が足す候補
    const FIRST_ROWS = 3;     // 画面に初めから出す行
    const DURATIONS = ['30分', '45分', '60分', '90分', 'その他'];
    const RESULTS = ['ok' => 'OK（採用）', 'next' => '次回の面談を調整したい', 'hold' => '確認したいことがある', 'decline' => '今回は見送る'];

    // 担当者の「やること」
    const FLAG_QUESTION = 'プロバイダーの確認事項に未回答';
    const FLAG_SEND = 'エンジニアの回答あり・プロバイダーへ未送付';
    const FLAG_NOTIFY = 'エンジニアへ未連絡（日時）';
    const FLAG_RELAY = '結果をエンジニアへ未伝達';
    const FLAG_CONTRACT = '合格・契約の登録待ち';
    const FLAG_EXPIRED = 'プロバイダー用のリンクの期限切れ';
    const FLAG_NOLINK = 'プロバイダー用のリンク未送付';

    // ====================================================================
    // 権限・人
    // ====================================================================

    // v0.45.1 担当企業の担当者（プロバイダーとのやり取りを操作できるのは、この人たちだけ。管理者は見るだけ）。
    // 担当企業＝応募のエンジニアの企業。案件を振られた企業も、自社案件と同じ（受注企業は、振った先の応募に触れない）
    public static function isHandler($u, object $app): bool
    {
        return $u && $u->role === 'ses' && !empty($u->ses_id) && (int) $app->ses_id === (int) $u->ses_id;
    }

    public static function canView($u, object $app, ?object $case = null): bool
    {
        return $u && ($u->role === 'admin' || self::isHandler($u, $app));
    }

    // プロバイダーの原文を見せない相手（エンジニア）。担当企業の担当者にはプロバイダーの原文を見せる
    public static function isOutsider($u, ?object $case = null): bool
    {
        return !$u || $u->role === 'eg';
    }

    // 上位調整で動いている応募か（段階のある面談・プロバイダーの返事・プロバイダー用のリンクのどれかがある）
    public static function inFlow(object $app): bool
    {
        return DB::table('interviews')->where('application_id', $app->id)->whereNotNull('stage')->exists()
            || DB::table('pv_replies')->where('application_id', $app->id)->exists()
            || DB::table('pv_links')->where('case_id', $app->case_id)->where('engineer_id', $app->engineer_id)->exists();
    }

    // 上位調整で動いている応募は、担当企業ではない担当者には操作させない（管理者とエンジニアは今までどおり）
    public static function lockedFor($u, object $app): bool
    {
        return $u && $u->role === 'ses' && self::inFlow($app) && !self::isHandler($u, $app);
    }

    // プロバイダーへ送った提案メール（新しい1通）
    public static function proposal(int $caseId, int $engineerId): ?object
    {
        return DB::table('provider_mails')->where('case_id', $caseId)->where('engineer_id', $engineerId)->where('status', 'sent')->where('reply', 'interested')->orderByDesc('id')->first();
    }

    // 担当企業の担当者：提案メールを送った人 → エンジニアの担当者 → 企業の担当者の全員（CaseHandler::staff）
    public static function staffFor(object $case, int $engineerId): Collection
    {
        return CaseHandler::staff((int) $case->id, $engineerId);
    }

    // ====================================================================
    // 伏せ方
    // ====================================================================

    // プロバイダーが書いた文から、プロバイダーの企業名・担当者の姓名・メールを消す（所属担当者・エンジニアに出すとき）
    public static function scrubForHome(?string $text, object $case): string
    {
        $text = (string) $text;
        $pv = !empty($case->provider_id) ? DB::table('providers')->find($case->provider_id) : null;
        if (!$pv || $text === '') return $text;
        $name = trim((string) $pv->name);
        $sei = trim((string) $pv->sei);
        $mei = trim((string) ($pv->mei ?? ''));
        $words = [$name, trim(preg_replace('/(株式会社|有限会社|合同会社|\(株\)|（株）|㈱)/u', '', $name)), $sei.$mei, $sei.' '.$mei, $sei.'　'.$mei, (string) $pv->email];
        foreach (['様', 'さん', '氏'] as $h) $words[] = $sei.$h; // 1字の姓は、敬称つきのときだけ消す
        if (mb_strlen($sei) >= 2) $words[] = $sei;
        if (mb_strlen($mei) >= 2) $words[] = $mei;
        $words = array_unique(array_filter(array_map('trim', $words), fn ($w) => mb_strlen($w) >= 2));
        usort($words, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($words as $w) $text = str_ireplace($w, '（プロバイダー）', $text);
        return $text;
    }

    // 所属担当者・エンジニアに見せる面談の行（日時・場所・URL は、確定してエンジニアに知らせたあと）
    public static function maskInterview(object $iv, object $case): object
    {
        if (empty($iv->stage)) return $iv;
        $o = clone $iv;
        foreach (['request_note', 'pv_note', 'cand1', 'cand2', 'cand3', 'title'] as $k) if (!empty($o->$k)) $o->$k = self::scrubForHome($o->$k, $case);
        if (!in_array($o->stage, ['notified', 'done'], true) && empty($o->notified_at)) {
            $o->place = null;
            $o->online_info = null;
            $o->scheduled_at = null;
            if ($o->stage === 'confirmed') $o->stage = 'sent_pv'; // 反映前の行：知らせる前は「決まった」ことも出さない
        }
        return $o;
    }

    // 担当者がまだエンジニアに伝えていない返事（応募 id ごと）
    public static function pendingRelay(array $appIds): Collection
    {
        return DB::table('pv_replies')->whereIn('application_id', $appIds)->where('relay_needed', 1)->whereNull('relayed_at')->orderBy('id')->get()->groupBy('application_id');
    }

    // 伝える前の結果と、保留（プロバイダーの面談後の問合せ）は、所属担当者・エンジニアに出さない
    public static function hideUnrelayed(object $iv, Collection $pending): object
    {
        if ($iv->result !== 'hold' && !$pending->contains(fn ($r) => (int) $r->interview_id === (int) $iv->id)) return $iv;
        $o = clone $iv;
        $o->result = 'pending';
        $o->feedback = null;
        // 取りやめになる前に見えていた段階のまま見せる（v0.55.0 依頼のあと、すぐ eg_asked になる）
        $o->stage = !empty($o->notified_at) ? 'notified' : (!empty($o->sent_pv_at) ? 'sent_pv' : (!empty($o->eg_answered_at) ? 'eg_answered' : (!empty($o->asked_at) ? 'eg_asked' : 'pv_offered')));
        return $o;
    }

    // その人に見せる面談の行
    public static function viewInterview($u, object $iv, object $case, Collection $pending): object
    {
        return self::isOutsider($u, $case) ? self::hideUnrelayed(self::maskInterview($iv, $case), $pending) : $iv;
    }

    // その人に見せる応募の状態（合格を伝える前は、面談済みのまま）
    public static function statusFor($u, object $app): string
    {
        if ($app->status !== 'won' || !$u || $u->role === 'admin') return $app->status;
        $caseId = $app->case_id ?? DB::table('applications')->where('id', $app->id)->value('case_id');
        $case = DB::table('cases')->find($caseId);
        if ($case && !self::isOutsider($u, $case)) return $app->status;
        $waiting = DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_ok')->where('relay_needed', 1)->whereNull('relayed_at')->exists();
        return $waiting ? 'interviewed' : $app->status;
    }

    // ====================================================================
    // 記録の道具
    // ====================================================================

    // 記録（トランザクション）→ 確定のあとで、お知らせ・メール
    public static function run(\Closure $work)
    {
        $after = [];
        $res = DB::transaction(function () use ($work, &$after) {
            return $work($after);
        });
        foreach ($after as $f) $f();
        return $res;
    }

    private static function tell(array &$after, iterable $users, string $title, string $body, string $link, bool $mail = true, ?int $except = null): void
    {
        foreach ($users as $x) {
            if ((int) $x->id === (int) $except) continue;
            $uid = (int) $x->id;
            $after[] = fn () => N::notify($uid, $title, $body, $link, $mail, self::KIND, 'ses');
        }
    }

    // 自分がした操作の控え（ベルだけ）
    private static function memo(array &$after, $actor, string $title, string $body, string $link): void
    {
        if (!$actor) return;
        $uid = (int) $actor->id;
        $after[] = fn () => N::notify($uid, $title, $body, $link, false, self::KIND, 'ses');
    }

    private static function tellEg(array &$after, int $engineerId, string $title, string $body, string $link, bool $mail = true): void
    {
        $after[] = fn () => N::toEg($engineerId, $title, $body, $link, $mail, self::KIND);
    }

    private static function tellAdmins(array &$after, string $title, string $body, string $link, ?int $except = null): void
    {
        $after[] = fn () => N::toAdmins($title, $body, $link, false, self::KIND, $except);
    }

    // お知らせの題：「何があったか：案件名（N次）［AP-］」
    private static function title(string $head, object $case, object $app, ?int $round = null): string
    {
        return "{$head}：{$case->title}".($round ? "（{$round}次）" : '').Ids::tag($app->code);
    }

    private static function upperUrl(object $app): string
    {
        return "/applications/{$app->id}/upper";
    }

    private static function lines(array $pairs): string
    {
        $out = [];
        foreach ($pairs as [$label, $value]) if ((string) $value !== '') $out[] = "■{$label}：".(str_contains((string) $value, "\n") ? "\n{$value}" : $value);
        return implode("\n", $out);
    }

    // 記録の前提（案件・エンジニア・誰が記録するか）。$link はプロバイダーがリンクから送ったとき
    public static function context(object $case, object $eg, ?object $link, $actor = null, ?string $counterpart = null): object
    {
        // v0.45.1 名乗り・差出人は担当企業（リンクを出した企業が違っても、担当企業にする）
        $sesId = (int) CaseHandler::sesFor((int) $case->id, (int) $eg->id);
        $issuer = $link && $link->issued_by ? DB::table('users')->find($link->issued_by) : null;
        $staff = $actor ?: ($issuer && EgStaff::usable($issuer, $sesId) ? $issuer : null);
        $staff = $staff ?: self::staffFor($case, (int) $eg->id)->first();
        return (object) ['case' => $case, 'eg' => $eg, 'link' => $link, 'via' => $link ? 'link' : 'staff', 'actor' => $actor, 'counterpart' => $counterpart,
            'staff' => $staff, 'sesId' => $sesId];
    }

    private static function replyRow(object $x, string $kind, object $app, ?int $ivId, ?string $body, array $data = [], bool $relay = false, ?int $outbox = null): int
    {
        return (int) DB::table('pv_replies')->insertGetId([
            'case_id' => $x->case->id, 'engineer_id' => $x->eg->id, 'application_id' => $app->id, 'interview_id' => $ivId, 'pv_link_id' => $x->link->id ?? null,
            'kind' => $kind, 'body' => $body, 'data' => $data ? json_encode($data, JSON_UNESCAPED_UNICODE) : null, 'via' => $x->via,
            'recorded_by' => $x->actor->id ?? null, 'counterpart' => $x->counterpart, 'relay_needed' => $relay, 'outbox_id' => $outbox, 'created_at' => now_str(),
        ]);
    }

    // プロバイダーへの控え（プロバイダー自身がリンクから送ったときだけ）
    private static function ack(object $x, array &$after, string $kind, string $subject, string $main): ?int
    {
        if ($x->via !== 'link') return null;
        return self::mail($x, $after, $kind, $subject, $main);
    }

    private static function mail(object $x, array &$after, string $kind, string $subject, string $main): ?int
    {
        $id = PvMail::queue($x->case, (int) $x->eg->id, $x->sesId, $x->staff, $kind, $subject, $main);
        if ($id) {
            $after[] = fn () => PvMail::deliver($id);
        }
        return $id;
    }

    private static function linkData(object $x, object $app, ?int $ivId): array
    {
        $pm = self::proposal((int) $x->case->id, (int) $x->eg->id);
        return ['case_id' => $x->case->id, 'engineer_id' => $x->eg->id, 'application_id' => $app->id, 'interview_id' => $ivId,
            'provider_mail_id' => $pm->id ?? null, 'provider_id' => $x->case->provider_id ?? null, 'ses_id' => $x->sesId, 'issued_by' => $x->staff->id ?? null];
    }

    // 応募の記録が無ければ作る（エンジニアの確認・停止中の検査で、プロバイダーの返事を落とさないため、直接作る）。少なくとも「書類提出」にする
    public static function ensureApplication(object $case, object $e, ?int $by): object
    {
        $a = DB::table('applications')->where('case_id', $case->id)->where('engineer_id', $e->id)->first();
        if (!$a) {
            // 提示の金額の決め方は Workflow::apply と同じ
            $price = CaseHandler::defaultPrice($case, $e);
            $id = DB::table('applications')->insertGetId([
                'case_id' => $case->id, 'engineer_id' => $e->id, 'ses_id' => $e->ses_id, 'status' => 'applied', 'code' => Ids::next('AP'), 'proposed_price' => $price,
                'start_ok' => null, 'price_ok' => null, 'style_ok' => null, 'applied_by' => $by, 'applied_at' => now_str(), 'updated_at' => now_str(),
            ]);
            W::addEvent($id, 'applied', '', $by ? (object) ['id' => $by] : null);
            DB::table('case_offers')->where('case_id', $case->id)->where('engineer_id', $e->id)->update(['status' => 'applied']);
            $a = DB::table('applications')->find($id);
        }
        if (!DB::table('application_events')->where('application_id', $a->id)->where('status', 'submitted')->exists()) {
            W::addEvent($a->id, 'submitted', '', $by ? (object) ['id' => $by] : null);
        }
        if ($a->status === 'applied') DB::table('applications')->where('id', $a->id)->update(['status' => 'submitted', 'updated_at' => now_str()]);
        W::refreshEngineerStatus((int) $e->id);
        return DB::table('applications')->find($a->id);
    }

    private static function setApp(object $app, string $status): void
    {
        DB::table('applications')->where('id', $app->id)->update(['status' => $status, 'updated_at' => now_str()]);
    }

    // 進み具合を閉じる（見送り・取り下げ）：開いている面談は取りやめ、プロバイダーのリンクは使えなくする
    public static function closeFlow(int $appId, int $caseId, int $engineerId): void
    {
        DB::table('interviews')->where('application_id', $appId)->whereIn('stage', self::OPEN_STAGES)->update(['stage' => 'canceled']);
        PvLinks::revoke($caseId, $engineerId);
        self::clearRelay($appId);
    }

    // ほかの操作でエンジニアに知らせたので、「未伝達」を消す
    public static function clearRelay(int $appId): void
    {
        DB::table('pv_replies')->where('application_id', $appId)->where('relay_needed', 1)->whereNull('relayed_at')->update(['relay_needed' => 0]);
    }

    // 次の面談の依頼が来たら、前の回の「通過」の未伝達は、解消した扱いにする（依頼の知らせで伝わるため）
    public static function clearNextRelay(int $appId): void
    {
        DB::table('pv_replies')->where('application_id', $appId)->where('kind', 'result_next')->where('relay_needed', 1)->whereNull('relayed_at')->update(['relay_needed' => 0]);
    }

    // 今の面談（取りやめでない、いちばん新しい回）
    public static function currentInterview(int $appId): ?object
    {
        return DB::table('interviews')->where('application_id', $appId)->where(fn ($q) => $q->whereNull('stage')->orWhere('stage', '!=', 'canceled'))
            ->orderByDesc('round')->orderByDesc('id')->first();
    }

    // 今の段階で、プロバイダーに渡すリンクの種類（渡すものが無ければ null）
    public static function currentKind(object $app): ?string
    {
        if (in_array($app->status, ['rejected', 'withdrawn', 'won'], true)) return null;
        // プロバイダーが見送りと返事したあと（エンジニアへ伝える前）は、渡すリンクが無い
        $last = DB::table('pv_replies')->where('application_id', $app->id)->whereIn('kind', ['decline', 'result_decline', 'interview', 'reoffer'])
            ->orderByDesc('id')->first(['kind', 'relay_needed', 'relayed_at']);
        if ($last && in_array($last->kind, ['decline', 'result_decline'], true) && $last->relay_needed && !$last->relayed_at) return null;

        $iv = self::currentInterview((int) $app->id);
        $kind = match (true) {
            !$iv => 'reply',
            $iv->result === 'hold' => 'result',
            $iv->result !== 'pending' => 'reply',
            $iv->stage === 'sent_pv' => 'confirm',
            in_array($iv->stage, ['confirmed', 'notified'], true) || (!$iv->stage && $iv->scheduled_at) => 'result',
            default => 'reply',
        };
        // 開いても使えないリンクは渡さない（PvLinks::blocked と同じ条件）
        if ($kind === 'result') return $iv->scheduled_at ? $kind : null;
        return DB::table('cases')->where('id', $app->case_id)->value('status') === 'open' ? $kind : null;
    }

    // ====================================================================
    // 候補・入力の検査
    // ====================================================================

    private static function isDate(string $d): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function isTime(string $t): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1;
    }

    private static function text(array $in, string $k, string $label, int $max, array &$errors, bool $required = false): ?string
    {
        $v = $in[$k] ?? '';
        $v = is_string($v) ? trim(str_replace("\r\n", "\n", $v)) : '';
        if ($v === '') {
            if ($required) $errors[] = "{$label}を入れてください。";
            return null;
        }
        if (mb_strlen($v) > $max) $errors[] = "{$label}は {$max} 字までにしてください。";
        return mb_substr($v, 0, $max);
    }

    private static function number(array $in, string $k, string $label, float $max, array &$errors): ?float
    {
        $v = $in[$k] ?? '';
        $v = is_scalar($v) ? trim(mb_convert_kana((string) $v, 'n')) : '';
        if ($v === '') return null;
        if (!is_numeric($v) || (float) $v < 0 || (float) $v > $max) {
            $errors[] = "{$label}は 0〜{$max} の数字で入れてください。";
            return null;
        }
        return (float) $v;
    }

    private static function date(array $in, string $k, string $label, array &$errors, bool $required = false, bool $fromToday = false): ?string
    {
        $v = $in[$k] ?? '';
        $v = is_string($v) ? trim($v) : '';
        if ($v === '') {
            if ($required) $errors[] = "{$label}を入れてください。";
            return null;
        }
        if (!self::isDate($v)) {
            $errors[] = "{$label}の形が正しくありません。";
            return null;
        }
        if ($fromToday && $v < now()->format('Y-m-d')) $errors[] = "{$label}は今日以降にしてください。";
        return $v;
    }

    // 候補の行（slots[i][kind|date|date_r|from|to|part|free]）。空の行は飛ばす。
    // 日付の欄は、日時指定（date）と大まか（date_r）の2つ。選んだほうを使い、空なら残りを使う（v0.47.0。画面に出ていない欄の値で上書きしない）
    public static function parseSlots($rows, array &$errors, string $label = '候補'): array
    {
        $out = [];
        $today = now()->format('Y-m-d');
        foreach (is_array($rows) ? $rows : [] as $r) {
            if (!is_array($r)) continue;
            $s = fn (string $k) => trim(is_string($r[$k] ?? null) ? $r[$k] : '');
            [$from, $to, $part, $free] = [$s('from'), $s('to'), $s('part'), $s('free')];
            $kind = $s('kind') === 'rough' ? 'rough' : 'exact';
            $date = $kind === 'rough' ? ($s('date_r') ?: $s('date')) : ($s('date') ?: $s('date_r'));
            if ($date.$from.$to.$part.$free === '') continue;
            $no = $label.(count($out) + 1).'：';
            if ($date !== '' && !self::isDate($date)) $errors[] = $no.'日付の形が正しくありません。';
            elseif ($date !== '' && $date < $today) $errors[] = $no.'日付は今日以降にしてください。';
            if ($kind === 'exact') {
                if ($date === '') $errors[] = $no.'日付を入れてください。';
                if (!self::isTime($from)) $errors[] = $no.'開始の時刻を入れてください。';
                if ($to !== '' && (!self::isTime($to) || $to <= $from)) $errors[] = $no.'終了の時刻は、開始より後にしてください。';
                $part = $free = '';
            } else {
                $from = $to = '';
                if (!isset(PARK_LABELS['slotPart'][$part])) $part = '';
                if ($free === '' && ($part === '' || $date === '')) $errors[] = $no.'大まかな候補は、日付と時間帯を選ぶか、自由記述を入れてください。';
                if (mb_strlen($free) > 60) $errors[] = $no.'自由記述は 60 字までにしてください。';
            }
            $out[] = ['kind' => $kind, 'slot_date' => self::isDate($date) ? $date : null, 'time_from' => $from ?: null, 'time_to' => $to ?: null,
                'part' => $part ?: null, 'free_text' => $free === '' ? null : mb_substr($free, 0, 60)];
        }
        return $out;
    }

    // 候補1つの文
    public static function slotText(object|array $s): string
    {
        $s = (object) $s;
        $date = $s->slot_date ? substr((string) $s->slot_date, 0, 10) : '';
        if ($s->kind === 'exact') return trim($date.' '.$s->time_from.'〜'.($s->time_to ?? ''));
        return trim($date.' '.($s->part ? lbl('slotPart', $s->part) : '').' '.($s->free_text ?? ''));
    }

    public static function slots(int $ivId): Collection
    {
        return DB::table('interview_slots')->where('interview_id', $ivId)->whereNull('superseded_at')->orderBy('seq')->orderBy('id')->get();
    }

    // エンジニアに聞く候補：プロバイダーの候補。
    // v0.55.0 反映後の行（attend_req あり）は全部。反映前の行は、担当者が同席するとき、担当者が出られる印の付いたものだけ
    public static function askedSlots(object $iv): Collection
    {
        $slots = self::slots((int) $iv->id)->where('source', 'pv');
        if (empty($iv->attend_req) && (int) ($iv->staff_attend ?? 0) === 1) $slots = $slots->filter(fn ($s) => (int) ($s->staff_ok ?? 0) === 1);
        return $slots->values();
    }

    // プロバイダーが確定で選べる候補：エンジニアが参加できる候補と、別案、担当者が足した候補。
    // v0.55.0 反映後の行で担当者が同席するときは、さらに担当者が出られる印の付いたものだけ（足した候補は、そのまま）
    public static function selectable(int $ivId): Collection
    {
        $iv = DB::table('interviews')->find($ivId);
        $attend = $iv && !empty($iv->attend_req) && (int) ($iv->staff_attend ?? 0) === 1;
        return self::slots($ivId)->filter(function ($s) use ($attend) {
            if ($s->source === 'staff') return true;
            if ($s->source === 'pv' && (int) $s->eg_ok !== 1) return false;
            return !$attend || (int) ($s->staff_ok ?? 0) === 1;
        })->values();
    }

    // プロバイダーに出す、担当者の同席の一文（決まった文）
    public static function attendLine(object $iv): string
    {
        if ((int) ($iv->staff_attend ?? 0) !== 1) return '';
        return ($iv->attend_req ?? null) === 'must' ? 'ご要望のとおり、当日は担当者も同席いたします。' : '当日は担当者も同席いたします。';
    }

    // エンジニアに出す、担当者の同席の文。$request：依頼のときの文（必要の「プロバイダーの希望」を添える）
    public static function egAttendLine(?string $req, $final, bool $request = false): string
    {
        if ($req === 'either' && $final === null) return '担当者の同席は、担当者が決めます。';
        if ($final === null) return '';
        if ((int) $final === 1) return '担当者も同席します'.($request && $req === 'must' ? '（プロバイダーの希望）' : '').'。';
        return '担当者は同席しません。';
    }

    // 担当者の同席の見え方：[プロバイダーの希望, 最終]（画面の文）
    public static function attendTexts(?object $iv): array
    {
        if (!$iv) return ['—', '未定'];
        $req = $iv->attend_req ? self::ATTEND[$iv->attend_req] : '—';
        // どちらでも良い：担当者が決める（プロバイダーへ日程を送るとき）までは、前の回の値が残っていても「未定」
        $undecided = $iv->staff_attend === null || ($iv->attend_req === 'either' && in_array($iv->stage, ['eg_asked', 'eg_answered'], true));
        $final = $undecided ? '未定' : ((int) $iv->staff_attend === 1 ? '同席する' : '同席しない');
        return [$req, $final];
    }

    private static function addSlots(int $ivId, array $slots, string $source): void
    {
        $seq = (int) DB::table('interview_slots')->where('interview_id', $ivId)->whereNull('superseded_at')->max('seq');
        foreach ($slots as $s) DB::table('interview_slots')->insert($s + ['interview_id' => $ivId, 'seq' => ++$seq, 'source' => $source, 'created_at' => now_str()]);
    }

    // 形式・場所・URL。$decided：日時を確定するとき（「どちらでも」のままにはできない）
    private static function styleInput(array $in, array &$errors, bool $decided = false): array
    {
        $style = is_string($in['style'] ?? null) ? $in['style'] : '';
        if (!isset(PARK_LABELS['ivStyle'][$style])) {
            $errors[] = '面談の形式を選んでください。';
            $style = null;
        } elseif ($decided && $style === 'either') {
            $errors[] = '面談の形式は、オンラインか対面のどちらかを選んでください。';
        }
        $place = self::text($in, 'place', '場所', 255, $errors);
        if ($style === 'onsite' && $place === null) $errors[] = '対面のときは、場所を入れてください。';
        return ['style' => $style, 'place' => $place, 'online_info' => self::text($in, 'online_info', 'オンラインの方法・URL', 255, $errors)];
    }

    // プロバイダーの返事の入力。戻り：[値, 問題の文の一覧]
    public static function validate(string $action, array $in, ?int $ivId = null): array
    {
        $errors = [];
        $d = [];
        if ($action === 'interview' || $action === 'reoffer') {
            $slots = self::parseSlots($in['slots'] ?? [], $errors);
            if (!$slots) $errors[] = '面談の候補を1つ以上入れてください。';
            if (count($slots) > self::MAX_SLOTS) $errors[] = '候補は '.self::MAX_SLOTS.' つまでです。';
            $duration = is_string($in['duration'] ?? null) && in_array($in['duration'], self::DURATIONS, true) ? $in['duration'] : null;
            $attend = is_string($in['attend'] ?? null) && isset(self::ATTEND[$in['attend']]) ? $in['attend'] : null;
            if ($attend === null) $errors[] = '担当者の同席を選んでください。';
            $d = ['slots' => $slots, 'duration' => $duration, 'attend' => $attend] + self::styleInput($in, $errors) + [
                'agenda' => self::text($in, 'agenda', '面談の中心的な議題', 1000, $errors, true), 'note' => self::text($in, 'note', '連絡事項', 1000, $errors)];
        } elseif ($action === 'question') {
            $d = ['body' => self::text($in, 'body', '確認したいこと', 2000, $errors, true), 'reply_by' => self::date($in, 'reply_by', '回答の希望日', $errors, false, true)];
        } elseif ($action === 'decline') {
            $d = self::declineInput($in, $errors);
        } elseif ($action === 'confirm') {
            $slot = $ivId ? self::selectable($ivId)->firstWhere('id', (int) (is_scalar($in['slot_id'] ?? null) ? $in['slot_id'] : 0)) : null;
            if (!$slot) $errors[] = '候補を1つ選んでください。';
            // v0.47.0 日時指定の候補を選んで、日付・開始が空なら、候補の日時を使う（JavaScript が無くても、選ぶだけで送れる）
            if ($slot && $slot->kind === 'exact' && empty($in['date']) && empty($in['from'])) {
                $in['date'] = substr((string) $slot->slot_date, 0, 10);
                $in['from'] = (string) $slot->time_from;
                if (empty($in['to'])) $in['to'] = (string) $slot->time_to;
            }
            $d = ['slot' => $slot ? self::slotText($slot) : null] + self::timeInput($in, $errors, true) + self::styleInput($in, $errors, true)
                + ['note' => self::text($in, 'note', 'ひとこと', 1000, $errors)];
        } elseif ($action === 'result') {
            $r = is_string($in['result'] ?? null) ? $in['result'] : '';
            if (!isset(self::RESULTS[$r])) $errors[] = '面談の結果を選んでください。';
            $d = ['result' => $r];
            if ($r === 'ok') {
                $start = self::date($in, 'start_date', '開始日', $errors, true);
                $end = self::date($in, 'end_date', '終了日', $errors);
                if ($start && $end && $end < $start) $errors[] = '終了日は、開始日より後にしてください。';
                $months = (int) (is_scalar($in['months'] ?? null) ? $in['months'] : 3);
                $d += ['price' => self::number($in, 'price', '単価', 9999, $errors), 'start_date' => $start, 'end_date' => $end,
                    'months' => $months >= 1 && $months <= 6 ? $months : 3, 'settle_low' => self::number($in, 'settle_low', '精算幅の下限', 999, $errors),
                    'settle_high' => self::number($in, 'settle_high', '精算幅の上限', 999, $errors), 'workplace' => self::text($in, 'workplace', '勤務形態・場所', 255, $errors),
                    'remarks' => self::text($in, 'remarks', '備考', 2000, $errors)];
            } elseif ($r === 'next') {
                $d += ['comment' => self::text($in, 'comment', 'ひとこと', 1000, $errors)];
            } elseif ($r === 'hold') {
                $d += ['body' => self::text($in, 'body', '確認したいこと', 2000, $errors, true)];
            } elseif ($r === 'decline') {
                $d += self::declineInput($in, $errors);
            }
        }
        return [$d, $errors];
    }

    private static function declineInput(array $in, array &$errors): array
    {
        $reason = is_string($in['reason'] ?? null) ? $in['reason'] : '';
        if (!isset(PARK_LABELS['pvDeclineReason'][$reason])) $errors[] = '理由を選んでください。';
        return ['reason' => $reason, 'detail' => self::text($in, 'detail', '詳しく', 1000, $errors)];
    }

    private static function timeInput(array $in, array &$errors, bool $fromToday): array
    {
        $date = self::date($in, 'date', '面談の日付', $errors, true, $fromToday);
        $from = is_string($in['from'] ?? null) ? trim($in['from']) : '';
        $to = is_string($in['to'] ?? null) ? trim($in['to']) : '';
        if (!self::isTime($from)) $errors[] = '開始の時刻を入れてください。';
        if ($to !== '' && (!self::isTime($to) || $to <= $from)) $errors[] = '終了の時刻は、開始より後にしてください。';
        return ['date' => $date, 'from' => $from, 'to' => $to];
    }

    // ====================================================================
    // プロバイダーの返事（T2〜T13）。run() の中から呼ぶ。戻り：['summary' => [[見出し, 中身]], 'next' => 次の画面の URL]
    // ====================================================================

    public static function record(string $action, object $x, array $d, array &$after, ?object $iv = null): array
    {
        return match ($action) {
            'interview' => self::recordInterview($x, $d, $after, false),
            'reoffer' => self::recordInterview($x, $d, $after, true),
            'question' => self::recordQuestion($x, $d, $after),
            'decline' => self::recordDecline($x, $d, $after),
            'confirm' => self::recordConfirm($x, $d, $after, $iv),
            'result' => self::recordResult($x, $d, $after, $iv),
        };
    }

    // T2 面談を予定したい／T8c 候補の出し直し
    private static function recordInterview(object $x, array $d, array &$after, bool $reoffer): array
    {
        $case = $x->case;
        $e = $x->eg;
        $app = self::ensureApplication($case, $e, $x->staff->id ?? null);
        // 結果待ちの面談があれば、新しい回を作らず、候補を入れ替える
        $iv = DB::table('interviews')->where('application_id', $app->id)->where('result', 'pending')
            ->where(fn ($q) => $q->whereNull('stage')->orWhere('stage', '!=', 'canceled'))->orderByDesc('round')->first();
        $cands = array_map([self::class, 'slotText'], $d['slots']);
        $cut = fn (int $i) => isset($cands[$i]) ? mb_substr($cands[$i], 0, W::IV_CAND_MAX) : null;
        // v0.55.0 依頼のときに、担当者の同席（必要・不要・どちらでも良い）を選ぶ。依頼のあと、すぐエンジニアに回答してもらう
        $attend = $d['attend'] ?? 'either';
        $fields = [
            'stage' => 'eg_asked', 'scheduled_at' => null, 'style' => $d['style'], 'place' => $d['place'], 'online_info' => $d['online_info'], 'duration' => $d['duration'],
            'request_note' => $d['agenda'], 'pv_note' => $d['note'], 'cand1' => $cut(0), 'cand2' => $cut(1), 'cand3' => $cut(2),
            'eg_answer_note' => null, 'eg_answered_at' => null, 'sent_pv_at' => null, 'confirmed_at' => null, 'confirmed_via' => null, 'confirmed_by' => null,
            'notified_at' => null, 'notified_by' => null,
            'staff_note' => null, 'asked_at' => now_str(), 'asked_by' => null, 'attend_req' => $attend,
        ];
        // 必要＝同席する、不要＝同席しない。どちらでも良い＝担当者が決める（出し直しのときは、前の値を初期値として残す）
        if ($attend === 'must') $fields['staff_attend'] = 1;
        elseif ($attend === 'no') $fields['staff_attend'] = 0;
        if ($iv) {
            $ivId = (int) $iv->id;
            $round = (int) $iv->round;
            DB::table('interviews')->where('id', $ivId)->update($fields);
            DB::table('interview_slots')->where('interview_id', $ivId)->whereNull('superseded_at')->update(['superseded_at' => now_str()]);
        } else {
            $round = (int) DB::table('interviews')->where('application_id', $app->id)->max('round') + 1;
            // 面談の想定質問はエンジニアも読むので、プロバイダーの名前を消した議題から作る
            $ivId = (int) DB::table('interviews')->insertGetId($fields + ['application_id' => $app->id, 'round' => $round, 'title' => "{$round}次面談", 'result' => 'pending',
                'qa_json' => json_encode(Qa::generate((int) $case->id, (int) $e->id, self::scrubForHome($d['agenda'], $case)), JSON_UNESCAPED_UNICODE), 'created_at' => now_str()]);
        }
        self::addSlots($ivId, $d['slots'], 'pv');
        self::clearNextRelay((int) $app->id);
        self::setApp($app, 'interview');
        $actor = $x->actor;
        if (!DB::table('application_events')->where('application_id', $app->id)->where('status', 'doc_passed')->exists()) W::addEvent($app->id, 'doc_passed', '', $actor);
        W::addEvent($app->id, 'interview', "{$round}次面談の候補が届きました", $actor);
        PvLinks::revoke((int) $case->id, (int) $e->id);

        $list = implode("\n", array_map(fn ($c, $i) => ($i + 1).'. '.$c, $cands, array_keys($cands)));
        $style = lbl('ivStyle', $d['style']);
        $attendName = self::ATTEND[$attend];
        $summary = [['面談の候補', $list], ['所要時間', (string) $d['duration']], ['形式', $style], ['場所', (string) $d['place']],
            ['オンラインの方法・URL', (string) $d['online_info']], ['中心的な議題', (string) $d['agenda']], ['連絡事項', (string) $d['note']], ['担当者の同席', $attendName]];
        self::replyRow($x, $reoffer ? 'reoffer' : 'interview', $app, $ivId, $d['note'], ['slots' => $d['slots'], 'duration' => $d['duration'], 'style' => $d['style'],
            'place' => $d['place'], 'online_info' => $d['online_info'], 'agenda' => $d['agenda'], 'attend' => $attend]);

        $title = self::title($reoffer ? '面談の候補が出し直されました' : '面談の依頼が来ました', $case, $app, $round);
        $link = self::upperUrl($app);
        $body = "エンジニア：".id_title($e->code, $e->name)."\n".self::lines($summary)."\n\nエンジニアにも届いています。回答が届いたら、お知らせします。"
            .($attend === 'either' ? "\n同席するかは、プロバイダーへ日程を送るときに決めてください。" : '');
        // エンジニアには、プロバイダーの名前を消し、場所・URL は出さない（日時が決まってから知らせる）
        $egAttend = self::egAttendLine($attend, $attend === 'either' ? null : ($attend === 'must' ? 1 : 0), true);
        $safe = self::scrubForHome(self::lines([['面談の候補', $list], ['形式', $style], ['中心的な議題', (string) $d['agenda']], ['担当者の同席', rtrim($egAttend, '。')]]), $case);
        if ($x->via === 'staff') self::memo($after, $actor, $title, $body, $link);
        else self::tell($after, self::staffFor($case, (int) $e->id), $title, $body, $link);
        self::tellEg($after, (int) $e->id, $title, "面談の依頼が来ました。ご都合を回答してください。\n\n".$safe, "/eg/interviews/{$ivId}/answer");

        self::ack($x, $after, 'pv-ack', "【受付】{$case->title}", "次の内容を承りました。\n\n".self::lines($summary)."\n\nエンジニアの都合を確かめて、改めてご連絡いたします。");
        return ['summary' => $summary, 'next' => null];
    }

    // T3 確認事項がある
    private static function recordQuestion(object $x, array $d, array &$after): array
    {
        $app = self::ensureApplication($x->case, $x->eg, $x->staff->id ?? null);
        W::addEvent($app->id, 'pv_question', '', $x->actor);
        $iv = self::currentInterview((int) $app->id);
        $summary = [['確認したいこと', (string) $d['body']], ['回答の希望日', (string) ($d['reply_by'] ?? '')]];
        self::replyRow($x, 'question', $app, $iv->id ?? null, $d['body'], ['reply_by' => $d['reply_by'] ?? null]);
        $title = self::title('プロバイダーから確認事項が届きました', $x->case, $app);
        if ($x->via === 'staff') self::memo($after, $x->actor, $title, self::lines($summary), self::upperUrl($app));
        else self::tell($after, self::staffFor($x->case, (int) $x->eg->id), $title, self::lines($summary), self::upperUrl($app));
        self::ack($x, $after, 'pv-ack', "【受付】{$x->case->title}", "次の内容を承りました。\n\n".self::lines($summary)."\n\n確かめて、改めてご回答いたします。");
        return ['summary' => $summary, 'next' => null];
    }

    // T5 今回は見合わせる（応募の状態はまだ変えない。担当者がエンジニアに伝えたときに見送りにする）
    private static function recordDecline(object $x, array $d, array &$after): array
    {
        $case = $x->case;
        $app = self::ensureApplication($case, $x->eg, $x->staff->id ?? null);
        $iv = self::currentInterview((int) $app->id);
        DB::table('interviews')->where('application_id', $app->id)->whereIn('stage', self::OPEN_STAGES)->update(['stage' => 'canceled']);
        W::addEvent($app->id, 'pv_decline', '', $x->actor);
        PvLinks::revoke((int) $case->id, (int) $x->eg->id);
        $reason = lbl('pvDeclineReason', $d['reason']);
        $summary = [['理由', $reason], ['詳しく', (string) $d['detail']]];
        self::replyRow($x, 'decline', $app, $iv->id ?? null, $d['detail'], ['reason' => $d['reason']], true);
        self::tellDeclined($x, $app, $after, self::lines($summary));
        self::ack($x, $after, 'pv-ack', "【受付】{$case->title}", "次の内容を承りました。\n\n".self::lines($summary)."\n\nご検討いただき、ありがとうございました。");
        return ['summary' => $summary, 'next' => null];
    }

    private static function tellDeclined(object $x, object $app, array &$after, string $detail): void
    {
        $title = self::title('今回は見送りとなりました', $x->case, $app);
        $body = $detail."\n\nエンジニアへはまだ伝えていません。上位調整の画面の［エンジニアに伝える］から伝えてください。";
        if ($x->via === 'staff') self::memo($after, $x->actor, $title, $body, self::upperUrl($app));
        else self::tell($after, self::staffFor($x->case, (int) $x->eg->id), $title, $body, self::upperUrl($app));
        self::tellAdmins($after, $title, 'プロバイダーが見送りとしました。', self::upperUrl($app), $x->actor->id ?? null);
    }

    // T8 プロバイダーが日時を確定（v0.55.0 すぐ「決定」にして、エンジニアと担当者に自動で知らせる）
    private static function recordConfirm(object $x, array $d, array &$after, object $iv): array
    {
        $case = $x->case;
        $app = DB::table('applications')->find($iv->application_id);
        $when = $d['date'].' '.$d['from'].':00';
        $by = $x->actor->id ?? null;
        DB::table('interviews')->where('id', $iv->id)->update(['stage' => 'notified', 'scheduled_at' => $when, 'style' => $d['style'], 'place' => $d['place'],
            'online_info' => $d['online_info'], 'duration' => $d['to'] !== '' ? $d['to'].'まで' : $iv->duration, 'confirmed_at' => now_str(), 'confirmed_via' => $x->via, 'confirmed_by' => $by,
            'notified_at' => now_str(), 'notified_by' => $by]);
        $summary = self::whenSummary($d, $iv);
        if ($d['note'] ?? null) $summary[] = ['ひとこと', $d['note']];
        self::replyRow($x, 'confirm', $app, (int) $iv->id, $d['note'] ?? null, ['date' => $d['date'], 'from' => $d['from'], 'to' => $d['to'], 'slot' => $d['slot'] ?? null]);
        self::announceDecided($after, $x, $app, (int) $iv->id, $summary);
        self::confirmedMail($x, $app, $iv, $summary, $after, $d['date']);
        return ['summary' => $summary, 'next' => null];
    }

    // ⑤ 日時が決まったことを、エンジニアと担当者に自動で知らせる（確定のリンク・電話の代理記録の両方）。
    // エンジニアには、プロバイダーの名前を消した文だけ。担当者の代理記録（電話）のときは、担当者には自分あての控え
    private static function announceDecided(array &$after, object $x, object $app, int $ivId, array $summary): void
    {
        $iv = DB::table('interviews')->find($ivId);
        $case = $x->case;
        $e = $x->eg;
        $when = fmt_dt($iv->scheduled_at);
        W::addEvent($app->id, 'interview', "{$iv->round}次面談の日時が決まりました：{$when}", $x->actor);
        DB::table('applications')->where('id', $app->id)->update(['updated_at' => now_str()]);
        // 同席が決まっていない（空）ときは、同席の文は入れない
        $attend = $iv->staff_attend === null ? '' : self::egAttendLine($iv->attend_req ?? null, $iv->staff_attend);
        $egBody = self::scrubForHome(self::lines([['日時', $when], ['形式', $iv->style ? lbl('ivStyle', $iv->style) : ''], ['場所', (string) $iv->place],
            ['オンラインの方法・URL', (string) $iv->online_info]]), $case).($attend !== '' ? "\n\n{$attend}" : '');
        self::tellEg($after, (int) $e->id, self::title('面談が決まりました', $case, $app, (int) $iv->round), $egBody."\n\n面談の前に「面談対策の Q&A」に目を通してください。", "/interviews/{$ivId}");
        $title = self::title('プロバイダーが面談の日時を確定しました', $case, $app, (int) $iv->round);
        $body = self::lines($summary).(self::attendLine($iv) !== '' ? "\n\n担当者も同席します。" : '')."\n\nエンジニアにも知らせました。";
        if ($x->via === 'staff') self::memo($after, $x->actor, $title, $body, self::upperUrl($app));
        else self::tell($after, self::staffFor($case, (int) $e->id), $title, $body, self::upperUrl($app));
    }

    private static function whenSummary(array $d, object $iv): array
    {
        return [['日時', trim($d['date'].' '.$d['from'].($d['to'] !== '' ? '〜'.$d['to'] : ''))], ['形式', lbl('ivStyle', $d['style'])], ['場所', (string) $d['place']],
            ['オンラインの方法・URL', (string) $d['online_info']], ['中心的な議題', (string) $iv->request_note]];
    }

    // 「面談日程の確定」のメール（結果の入力のリンクつき）
    private static function confirmedMail(object $x, object $app, object $iv, array $summary, array &$after, string $date): void
    {
        [$linkId, $token, $expires] = PvLinks::issue('result', self::linkData($x, $app, (int) $iv->id), PvLinks::expiry($date));
        $line = self::attendLine(DB::table('interviews')->find($iv->id) ?: $iv);
        $attend = $line !== '' ? "\n\n{$line}" : '';
        $out = self::mail($x, $after, 'pv-confirmed', "【面談日程の確定】{$x->case->title}",
            "面談の日程が次のとおり確定しました。\n\n".self::lines($summary).$attend."\n\n面談のあと、結果を次のリンクからご入力ください。\n\n".PvLinks::block('result', $token, $expires));
        if ($out) DB::table('pv_links')->where('id', $linkId)->update(['outbox_id' => $out]);
    }

    // T10〜T13 面談の結果
    private static function recordResult(object $x, array $d, array &$after, object $iv): array
    {
        $case = $x->case;
        $e = $x->eg;
        $app = DB::table('applications')->find($iv->application_id);
        $round = (int) $iv->round;
        $r = $d['result'];
        $link = self::upperUrl($app);
        $ivUpd = ['stage' => 'done', 'result_at' => now_str(), 'result_via' => $x->via === 'link' ? 'link' : 'staff', 'result_by' => $x->actor->id ?? null,
            'result' => ['ok' => 'pass', 'next' => 'pass', 'hold' => 'hold', 'decline' => 'fail'][$r]];
        DB::table('interviews')->where('id', $iv->id)->update($ivUpd);
        PvLinks::revoke((int) $case->id, (int) $e->id);
        $source = self::staffFor($case, (int) $e->id);
        $notice = function (string $title, string $body) use (&$after, $x, $source, $link) {
            if ($x->via === 'staff') self::memo($after, $x->actor, $title, $body, $link);
            else self::tell($after, $source, $title, $body, $link);
        };
        $next = null;
        $block = '';
        $linkId = null;

        if ($r === 'ok') {
            self::clearRelay((int) $app->id); // 前の回の「未伝達」は、合格の連絡にまとめる
            self::setApp($app, 'won');
            W::addEvent($app->id, 'pv_ok', '', $x->actor);
            $end = $d['end_date'] ?: month_end($d['start_date'], $d['months'] - 1);
            $summary = [['結果', 'OK（採用）'], ['単価', $d['price'] !== null ? man($d['price']) : ''], ['開始日', $d['start_date']], ['終了日', $end],
                ['精算幅', $d['settle_low'] !== null || $d['settle_high'] !== null ? num_disp($d['settle_low']).'〜'.num_disp($d['settle_high']).' h' : ''],
                ['勤務形態・場所', (string) $d['workplace']], ['備考', (string) $d['remarks']]];
            self::replyRow($x, 'result_ok', $app, (int) $iv->id, $d['remarks'], ['price' => $d['price'], 'start_date' => $d['start_date'], 'end_date' => $end,
                'settle_low' => $d['settle_low'], 'settle_high' => $d['settle_high'], 'workplace' => $d['workplace']], true);
            $title = self::title('プロバイダーから合格の連絡がありました', $case, $app);
            // プロバイダーの単価は、案件を振られた企業には見せない（2026-12-09 TEZZO）。受注企業・管理者だけ
            $shownSummary = CaseHandler::sesSeesMoney((int) $app->ses_id, $case) ? $summary : array_values(array_filter($summary, fn ($row) => $row[0] !== '単価'));
            $notice($title, self::lines($shownSummary)."\n\nエンジニアへはまだ伝えていません。上位調整の画面から伝えて、契約を登録してください。");
            self::tellAdmins($after, $title, 'プロバイダーから合格の連絡がありました。', $link, $x->actor->id ?? null);
            W::refreshEngineerStatus((int) $e->id);
        } elseif ($r === 'next') {
            self::setApp($app, 'interviewed');
            W::addEvent($app->id, 'interviewed', "{$round}回目の面談の結果が届きました", $x->actor);
            $summary = [['結果', '次回の面談を調整したい'], ['ひとこと', (string) $d['comment']]];
            self::replyRow($x, 'result_next', $app, (int) $iv->id, $d['comment'], [], true);
            $notice("面談通過：{$case->title}（{$round}次・次回の面談へ）".Ids::tag($app->code), self::lines($summary)."\n\nエンジニアへはまだ伝えていません。上位調整の画面の［エンジニアに伝える］から伝えてください。");
            if ($x->via === 'link') {
                [$linkId, $token, $expires] = PvLinks::issue('reply', self::linkData($x, $app, null));
                $next = PvLinks::url($token, 'interview');
                $block = "\n\n次の面談の候補は、こちらからお願いいたします。\n\n".PvLinks::block('reply', $token, $expires);
            }
        } elseif ($r === 'hold') {
            self::setApp($app, 'interviewed');
            W::addEvent($app->id, 'pv_question', '', $x->actor);
            $summary = [['結果', '確認したいことがある'], ['確認したいこと', (string) $d['body']]];
            self::replyRow($x, 'result_hold', $app, (int) $iv->id, $d['body']);
            $notice(self::title('プロバイダーから面談後の確認事項が届きました', $case, $app), self::lines($summary));
        } else {
            // 応募の状態は変えない（担当者がエンジニアに伝えたときに見送りにする）
            W::addEvent($app->id, 'pv_decline', '', $x->actor);
            $summary = [['結果', '今回は見送る'], ['理由', lbl('pvDeclineReason', $d['reason'])], ['詳しく', (string) $d['detail']]];
            self::replyRow($x, 'result_decline', $app, (int) $iv->id, $d['detail'], ['reason' => $d['reason']], true);
            self::tellDeclined($x, $app, $after, self::lines($summary));
        }
        $out = self::ack($x, $after, 'pv-ack', "【受付】{$case->title}", "面談の結果を承りました。\n\n".self::lines($summary).$block);
        if ($out && $linkId) DB::table('pv_links')->where('id', $linkId)->update(['outbox_id' => $out]);
        return ['summary' => $summary, 'next' => $next];
    }

    // ====================================================================
    // v0.55.0 担当者が、エンジニアに日程を聞き直す（v0.56.0 から聞き直しだけ。はじめて聞く操作は無い）。入力はひとことだけ（T2b）。
    // 権限は UpperFlowController で確かめる
    // ====================================================================

    public static function ask($u, object $app, object $iv, array $in): array
    {
        $stages = ['eg_asked', 'eg_answered'];
        $bad = fn (string $msg) => ['type' => 'bad', 'msg' => $msg];
        if (in_array($app->status, ['rejected', 'withdrawn'], true)) return $bad('この応募は終わっています。');
        if (!in_array($iv->stage, $stages, true)) return $bad('いまはエンジニアに聞けません。');
        $errors = [];
        $note = self::text($in, 'note', 'エンジニアへのひとこと', 1000, $errors);
        if ($errors) return $bad(implode(' ', $errors));

        return self::run(function (array &$after) use ($u, $app, $iv, $stages, $note, $bad) {
            // 二重押し・同時押し：面談の行を押さえて、まだ聞ける段階かを確かめ直す
            $row = DB::table('interviews')->where('id', $iv->id)->lockForUpdate()->first();
            if (!$row || !in_array($row->stage, $stages, true)) return $bad('いまはエンジニアに聞けません。');
            // 候補ごとの回答（eg_ok）は残す（聞き直しのはじめの値）
            DB::table('interviews')->where('id', $row->id)->update(['stage' => 'eg_asked', 'staff_note' => $note,
                'asked_at' => now_str(), 'asked_by' => $u->id, 'eg_answered_at' => null]);

            [$case, $e] = self::parts($app);
            $round = (int) $row->round;
            $fresh = DB::table('interviews')->find($row->id);
            $list = self::askedSlots($fresh)->map(fn ($s, $i) => ($i + 1).'. '.self::slotText($s))->implode("\n");
            $attend = self::egAttendLine($fresh->attend_req, $fresh->attend_req === 'either' ? null : $fresh->staff_attend);
            $body = self::scrubForHome(self::lines([['担当者から', (string) $note], ['都合を聞きたい候補', $list], ['担当者の同席', rtrim($attend, '。')]]), $case);
            self::tellEg($after, (int) $e->id, self::title('担当者から面談の日程の確認が届きました', $case, $app, $round), $body."\n\nご都合を回答してください。", "/eg/interviews/{$row->id}/answer");
            self::memo($after, $u, self::title('エンジニアに面談の日程を聞き直しました', $case, $app, $round),
                'エンジニア：'.id_title($e->code, $e->name)."\n".$body, self::upperUrl($app));
            W::addEvent($app->id, 'interview', "{$round}次面談の日程をエンジニアに聞き直しました", $u);
            N::audit($u->id, 'upper-ask', $app->code);
            return ['type' => 'ok', 'msg' => 'エンジニアに日程を聞き直しました。回答が届いたら、お知らせします。'];
        });
    }

    // ====================================================================
    // エンジニアの日程の回答（エンジニア、または所属担当者の代理）。T6
    // ====================================================================

    public static function egAnswer($u, int $ivId, array $in, bool $proxy): array
    {
        $errors = [];
        $iv = DB::table('interviews')->find($ivId);
        // v0.56.0 反映前の pv_offered も、eg_asked と同じに受け付ける（担当者が聞く段は無い）
        $answerable = ['pv_offered', 'eg_asked', 'eg_answered'];
        if (!$iv || !in_array($iv->stage, $answerable, true)) return ['type' => 'bad', 'msg' => 'この面談の日程は、いまは回答できません。'];
        $slots = self::askedSlots($iv); // 聞かれた候補だけ受け取る
        $ok =array_map('intval', array_filter((array) ($in['ok'] ?? []), 'is_scalar'));
        $ok = array_values(array_intersect($ok, $slots->pluck('id')->map(fn ($v) => (int) $v)->all()));
        $none = !empty($in['none']);
        $alts = self::parseSlots($in['alts'] ?? [], $errors, '別案');
        if (count($alts) > self::MAX_EXTRA) $errors[] = '別案は '.self::MAX_EXTRA.' つまでです。';
        $comment = self::text($in, 'comment', 'ひとこと', 500, $errors);
        if ($none && $ok) $errors[] = '「どれも都合が合わない」を選ぶときは、「参加できる」の印を外してください。';
        if (!$none && !$ok) $errors[] = '参加できる候補に印を付けるか、「どれも都合が合わない」を選んでください。';
        if ($none && !$alts && $comment === null) $errors[] = '「どれも都合が合わない」ときは、別案かひとことを入れてください。';
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];

        return self::run(function (array &$after) use ($u, $iv, $slots, $ok, $in, $alts, $comment, $proxy, $answerable) {
            // 同時押し：面談の行を押さえて、段階と聞いている候補が変わっていないかを確かめ直す（プロバイダーへ送ったあとに戻さない）
            $row = DB::table('interviews')->where('id', $iv->id)->lockForUpdate()->first();
            if (!$row || !in_array($row->stage, $answerable, true)) return ['type' => 'bad', 'msg' => 'この面談の日程は、いまは回答できません。'];
            if (self::askedSlots($row)->pluck('id')->all() != $slots->pluck('id')->all()) return ['type' => 'bad', 'msg' => '聞かれている内容が変わりました。画面を開き直して、もう一度回答してください。'];
            $notes = is_array($in['note'] ?? null) ? $in['note'] : [];
            foreach ($slots as $s) {
                $note = is_string($notes[$s->id] ?? null) ? trim($notes[$s->id]) : '';
                DB::table('interview_slots')->where('id', $s->id)->update(['eg_ok' => in_array((int) $s->id, $ok, true) ? 1 : 0, 'eg_note' => $note === '' ? null : mb_substr($note, 0, 100)]);
            }
            // 前の別案は入れ替える
            DB::table('interview_slots')->where('interview_id', $iv->id)->where('source', 'eg')->whereNull('superseded_at')->update(['superseded_at' => now_str()]);
            self::addSlots((int) $iv->id, $alts, 'eg');
            DB::table('interviews')->where('id', $iv->id)->update(['stage' => 'eg_answered', 'eg_answer_note' => $comment, 'eg_answered_at' => now_str()]);

            $app = DB::table('applications')->find($iv->application_id);
            $case = DB::table('cases')->find($app->case_id);
            $e = DB::table('engineers')->find($app->engineer_id);
            $asked = $slots->pluck('id')->map(fn ($v) => (int) $v)->all();
            $answer = self::slots((int) $iv->id)->filter(fn ($s) => $s->source === 'eg' || in_array((int) $s->id, $asked, true))->map(fn ($s) =>($s->source === 'eg' ? '別案　' : ((int) $s->eg_ok === 1 ? '○　' : '×　'))
                .self::slotText($s).($s->eg_note ? '（'.$s->eg_note.'）' : ''))->implode("\n");
            $body = self::lines([['回答', $answer], ['ひとこと', (string) $comment]]);
            $title = self::title('エンジニアが面談の日程を回答しました', $case, $app, (int) $iv->round);
            self::tell($after, self::staffFor($case, (int) $e->id), $title, 'エンジニア：'.id_title($e->code, $e->name)."\n".$body, self::upperUrl($app), true, $u->id);
            self::tellEg($after, (int) $e->id, self::title('日程の回答を受け付けました', $case, $app, (int) $iv->round), self::scrubForHome($body, $case), "/eg/interviews/{$iv->id}/answer", false);
            N::audit($u->id, 'upper-eg-answer', $app->code.($proxy ? '（代理）' : ''));
            return ['type' => 'ok', 'msg' => $proxy ? 'エンジニアの回答を記録しました。' : 'ご都合を回答しました。担当者に知らせます。'];
        });
    }

    // ====================================================================
    // 受注担当者の操作（権限は UpperFlowController で確かめる）
    // ====================================================================

    // 画面に出す「エンジニアに伝える」文のはじめの値
    public static function relayDefault(object $reply, object $case): string
    {
        return match ($reply->kind) {
            'result_ok' => '面談の結果、プロバイダーから合格の連絡がありました。契約の内容は、追ってご連絡します。',
            'result_next' => '面談を通過しました。次の面談の日程は、決まり次第ご連絡します。',
            default => "今回の案件「{$case->title}」は、見送りとなりました。次の案件に向けて、引き続きご一緒します。",
        };
    }

    private static function parts(object $app): array
    {
        return [DB::table('cases')->find($app->case_id), DB::table('engineers')->find($app->engineer_id)];
    }

    private static function leakStop(object $e, string $text, bool $force): ?array
    {
        if ($force || !($kinds = ProviderReply::leaks($e, $text))) return null;
        return ['type' => 'bad', 'msg' => 'プロバイダーに出る文に '.implode('・', $kinds).' が残っています。直すか、「このまま送る」に印を付けてください。'];
    }

    // プロバイダーの確認事項に、まだ答えていないもの
    public static function openQuestion(Collection $replies): ?object
    {
        $q = $replies->whereIn('kind', ['question', 'result_hold'])->sortBy('id')->last();
        if (!$q) return null;
        $closed = $replies->whereIn('kind', ['staff_answer', 'result_ok', 'result_next', 'result_decline', 'decline'])->max('id');
        return (int) $q->id > (int) $closed ? $q : null;
    }

    // T4 プロバイダーの確認事項に答える
    public static function answer($u, object $app, array $in): array
    {
        $errors = [];
        $body = self::text($in, 'body', '回答', 2000, $errors, true);
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];
        [$case, $e] = self::parts($app);
        if (!self::openQuestion(DB::table('pv_replies')->where('application_id', $app->id)->get())) return ['type' => 'bad', 'msg' => 'お答えする確認事項はありません。'];
        if (in_array($app->status, ['rejected', 'withdrawn'], true)) return ['type' => 'bad', 'msg' => 'この応募は終わっています。'];
        if (!PvMail::provider($case)) return ['type' => 'bad', 'msg' => PvMail::NO_PROVIDER];
        if ($stop = self::leakStop($e, $body, !empty($in['force']))) return $stop;

        return self::run(function (array &$after) use ($u, $app, $case, $e, $body) {
            // 二重押し・同時押し：応募の行を押さえてから、まだ答えていないかを確かめ直す
            DB::table('applications')->where('id', $app->id)->lockForUpdate()->first();
            if (!self::openQuestion(DB::table('pv_replies')->where('application_id', $app->id)->get())) return ['type' => 'bad', 'msg' => 'お答えする確認事項はありません。'];
            $x = self::context($case, $e, null, $u);
            $kind = self::currentKind($app);
            $iv = self::currentInterview((int) $app->id);
            $main = "お問い合わせの件、ご回答いたします。\n\n{$body}";
            $linkId = null;
            // 渡せるリンクが無いとき（合格のあとなど）は、本文だけを送る
            if ($kind) {
                $date = $kind === 'result' && $iv && $iv->scheduled_at ? substr($iv->scheduled_at, 0, 10) : null;
                [$linkId, $token, $expires] = PvLinks::issue($kind, self::linkData($x, $app, $kind === 'reply' ? null : ($iv->id ?? null)), PvLinks::expiry($date));
                $main .= "\n\n".PvLinks::block($kind, $token, $expires);
            }
            $out = self::mail($x, $after, 'pv-answer', "【ご回答】{$case->title}", $main);
            if ($out && $linkId) DB::table('pv_links')->where('id', $linkId)->update(['outbox_id' => $out]);
            self::replyRow($x, 'staff_answer', $app, $iv->id ?? null, $body, [], false, $out);
            W::addEvent($app->id, 'pv_answer', '', $u);
            self::memo($after, $u, self::title('プロバイダーへ回答しました', $case, $app), $body, self::upperUrl($app));
            N::audit($u->id, 'upper-answer', $app->code);
            return ['type' => 'ok', 'msg' => 'プロバイダーへ回答を'.(N::canSend() ? '送りました。' : '送る準備をしました（送信の設定が無いため、保存だけしました）。')];
        });
    }

    // T7 プロバイダーへ日程を返す（v0.55.0 ③ 同席を決め、出られる候補に絞って送る）
    public static function sendPv($u, object $app, object $iv, array $in): array
    {
        if ($iv->stage !== 'eg_answered') return ['type' => 'bad', 'msg' => 'エンジニアの回答のあとに、プロバイダーへ日程を返せます。'];
        $bad = fn (string $msg) => ['type' => 'bad', 'msg' => $msg];
        $errors = [];
        $extra = self::parseSlots($in['extra'] ?? [], $errors, '追加の候補');
        if (count($extra) > self::MAX_EXTRA) $errors[] = '追加の候補は '.self::MAX_EXTRA.' つまでです。';
        $comment = self::text($in, 'comment', 'ひとこと', 1000, $errors);
        if ($errors) return $bad(implode(' ', $errors));

        // 同席：必要・不要は決まっている（変えられない）。どちらでも良い（と反映前の行）は、担当者が選ぶ
        $req = $iv->attend_req ?? null;
        $given = is_string($in['attend'] ?? null) && in_array($in['attend'], ['0', '1'], true) ? (int) $in['attend'] : null;
        $attend = $req === 'must' ? 1 : ($req === 'no' ? 0 : ($req === 'either' ? $given : ($given ?? ($iv->staff_attend === null ? null : (int) $iv->staff_attend))));
        if ($attend === null) return $bad('担当者が同席するかを選んでください。');
        // 出られる印（反映後の行で、同席するときだけ）。印を付けられるのは、エンジニアが参加できる候補と、エンジニアの別案
        $eligible = self::slots((int) $iv->id)->filter(fn ($s) => $s->source === 'eg' || ($s->source === 'pv' && (int) $s->eg_ok === 1))->pluck('id')->map(fn ($v) => (int) $v)->all();
        $marks = array_values(array_intersect(array_map('intval', array_filter((array) ($in['staff_ok'] ?? []), 'is_scalar')), $eligible));
        $useMarks = $req !== null && $req !== '' && $attend === 1;
        if ($useMarks && !$marks && !$extra && empty($in['none_ok'])) {
            return $bad('同席するときは、出られる候補に印を付けるか、候補を足してください。どれも出られないときは「候補なしで送る」に印を付けてください。');
        }
        [$case, $e] = self::parts($app);
        if (!PvMail::provider($case)) return ['type' => 'bad', 'msg' => PvMail::NO_PROVIDER];
        $shown = self::slots((int) $iv->id)->filter(fn ($s) => $s->source !== 'pv' || (int) $s->eg_ok === 1);
        $written = implode("\n", array_filter(array_merge([(string) $comment], $shown->map(fn ($s) => trim($s->eg_note.' '.$s->free_text))->all(), array_column($extra, 'free_text'))));
        if ($stop = self::leakStop($e, $written, !empty($in['force']))) return $stop;

        return self::run(function (array &$after) use ($u, $app, $iv, $case, $e, $extra, $comment, $attend, $marks, $req) {
            // 二重押し・同時押し：回答ありのままのときだけ、先へ進める
            if (!DB::table('interviews')->where('id', $iv->id)->where('stage', 'eg_answered')->update(['stage' => 'sent_pv', 'sent_pv_at' => now_str(), 'staff_attend' => $attend])) {
                return ['type' => 'bad', 'msg' => 'この日程は、もうプロバイダーへ送っています。'];
            }
            if ($req !== null && $req !== '') {
                // 出られる印を入れ直す（同席しないときは全部空）
                DB::table('interview_slots')->where('interview_id', $iv->id)->whereNull('superseded_at')->whereIn('source', ['pv', 'eg'])->update(['staff_ok' => null]);
                if ($attend === 1 && $marks) DB::table('interview_slots')->whereIn('id', $marks)->update(['staff_ok' => 1]);
            }
            $x = self::context($case, $e, null, $u);
            self::addSlots((int) $iv->id, $extra, 'staff');
            $list = self::selectable((int) $iv->id)->values()->map(fn ($s, $i) => ($i + 1).'. '.self::slotText($s).($s->eg_note ? '（'.$s->eg_note.'）' : '')
                .($s->source === 'eg' ? '［別案］' : ''))->implode("\n");
            $line = self::attendLine(DB::table('interviews')->find($iv->id));
            [$linkId, $token, $expires] = PvLinks::issue('confirm', self::linkData($x, $app, (int) $iv->id));
            $main = '面談の日程について、ご相談いたします。'."\n\n"
                .($list !== '' ? self::lines([['参加できる候補', $list]]) : '申し訳ありません。いただいた候補では都合が合いませんでした。')
                .($list !== '' && $line !== '' ? "\n\n{$line}" : '')
                .($comment ? "\n\n{$comment}" : '')."\n\n次のリンクから、日程の確定（または候補の出し直し）をお願いいたします。\n\n".PvLinks::block('confirm', $token, $expires);
            $out = self::mail($x, $after, 'pv-schedule', "【面談日程のご相談】{$case->title}", $main);
            if ($out) DB::table('pv_links')->where('id', $linkId)->update(['outbox_id' => $out]);
            self::replyRow($x, 'staff_to_pv', $app, (int) $iv->id, $comment, ['slots' => $list], false, $out);
            // 控えは自分の画面に出るので、他社のエンジニアの時刻の希望は、氏名・連絡先を伏せる
            self::memo($after, $u, self::title('面談の日程をプロバイダーへ送りました', $case, $app, (int) $iv->round), $list, self::upperUrl($app));
            N::audit($u->id, 'upper-send-pv', $app->code);
            return ['type' => 'ok', 'msg' => 'プロバイダーへ日程を'.(N::canSend() ? '送りました。' : '送る準備をしました（送信の設定が無いため、保存だけしました）。')];
        });
    }

    // プロバイダーの返事の代理記録（電話など）
    public static function staffRecord($u, object $app, array $in): array
    {
        $kind = is_string($in['kind'] ?? null) ? $in['kind'] : '';
        if (!in_array($kind, ['interview', 'question', 'decline', 'confirm', 'result'], true)) return ['type' => 'bad', 'msg' => '記録の種類を選んでください。'];
        if (in_array($app->status, ['rejected', 'withdrawn'], true) || ($app->status === 'won' && $kind !== 'question')) return ['type' => 'bad', 'msg' => 'この応募は、手続きが終わっています。'];
        $errors = [];
        $counterpart = self::text($in, 'counterpart', '相手', 100, $errors, $kind === 'confirm');
        if ($kind === 'confirm') return $errors ? ['type' => 'bad', 'msg' => implode(' ', $errors)] : self::phoneConfirm($u, $app, $in, $counterpart);

        $iv = null;
        if ($kind === 'result') {
            $iv = self::currentInterview((int) $app->id);
            if (!$iv || !in_array($iv->result, ['pending', 'hold'], true)) return ['type' => 'bad', 'msg' => '結果を記録できる面談がありません。'];
            $before = !$iv->scheduled_at || substr($iv->scheduled_at, 0, 10) > now()->format('Y-m-d');
            if ($before && empty($in['early'])) $errors[] = '面談の前の記録には、「面談の前ですが記録します」の印を付けてください。';
        }
        [$d, $more] = self::validate($kind, $in);
        $errors = array_merge($errors, $more);
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];
        [$case, $e] = self::parts($app);

        return self::run(function (array &$after) use ($u, $app, $case, $e, $kind, $d, $iv, $counterpart) {
            self::record($kind, self::context($case, $e, null, $u, $counterpart), $d, $after, $iv);
            N::audit($u->id, 'upper-record', $app->code.' '.$kind);
            return ['type' => 'ok', 'msg' => 'プロバイダーの返事を記録しました。'];
        });
    }

    // T8b 電話で確定した（v0.55.0 すぐ「決定」にして、エンジニアにも自動で知らせる。担当者には自分あての控え）
    private static function phoneConfirm($u, object $app, array $in, ?string $counterpart): array
    {
        $iv = self::currentInterview((int) $app->id);
        if (!$iv || !in_array($iv->stage, ['pv_offered', 'eg_asked', 'eg_answered', 'sent_pv'], true)) return ['type' => 'bad', 'msg' => '日程を調整中の面談がありません。先に、面談の依頼を記録してください。'];
        $errors = [];
        // v0.56.0 候補を選んで、日付・開始が空なら、候補の日時を使う（選べる候補だけ。合わないものは無視する）
        $slot = self::selectable((int) $iv->id)->firstWhere('id', (int) (is_scalar($in['slot_id'] ?? null) ? $in['slot_id'] : 0));
        if ($slot && $slot->kind === 'exact' && empty($in['date']) && empty($in['from'])) {
            $in['date'] = substr((string) $slot->slot_date, 0, 10);
            $in['from'] = (string) $slot->time_from;
            if (empty($in['to'])) $in['to'] = (string) $slot->time_to;
        }
        $d = self::timeInput($in, $errors, false) + self::styleInput($in, $errors, true);
        $memo = self::text($in, 'memo', 'メモ', 1000, $errors);
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];
        [$case, $e] = self::parts($app);
        $send = !empty($in['send_mail']);
        if ($send && !PvMail::provider($case)) return ['type' => 'bad', 'msg' => PvMail::NO_PROVIDER];
        if ($send && ($stop = self::leakStop($e, $d['place']."\n".$d['online_info'], !empty($in['force'])))) return $stop;
        // 同席：「どちらでも良い」か反映前の行（希望が空）のときだけ、送られてきた値を受け取る（必要・不要は決まった値）
        $given = is_string($in['attend'] ?? null) && in_array($in['attend'], ['0', '1'], true) ? (int) $in['attend'] : null;

        return self::run(function (array &$after) use ($u, $app, $iv, $case, $e, $d, $memo, $send, $counterpart, $given) {
            // 二重押し・同時押し：面談の行を押さえて、まだ調整中かを確かめ直す
            $iv = DB::table('interviews')->where('id', $iv->id)->lockForUpdate()->first();
            if (!$iv || !in_array($iv->stage, ['pv_offered', 'eg_asked', 'eg_answered', 'sent_pv'], true)) return ['type' => 'bad', 'msg' => 'この面談の日時は、もう決まっています。'];
            $x = self::context($case, $e, null, $u, $counterpart);
            $upd = ['stage' => 'notified', 'scheduled_at' => $d['date'].' '.$d['from'].':00', 'style' => $d['style'], 'place' => $d['place'],
                'online_info' => $d['online_info'], 'duration' => $d['to'] !== '' ? $d['to'].'まで' : $iv->duration, 'confirmed_at' => now_str(), 'confirmed_via' => 'phone', 'confirmed_by' => $u->id,
                'notified_at' => now_str(), 'notified_by' => $u->id];
            // どちらでも良い：担当者が決める前に電話で決まったときは、前の回の同席を引き継がない
            $req = $iv->attend_req ?? null;
            if (($req === 'either' || $req === null || $req === '') && in_array($iv->stage, ['eg_asked', 'eg_answered'], true)) {
                if ($given !== null) $upd['staff_attend'] = $given;
                elseif ($req === 'either') $upd['staff_attend'] = null;
            }
            DB::table('interviews')->where('id', $iv->id)->update($upd);
            PvLinks::revoke((int) $case->id, (int) $e->id);
            $summary = self::whenSummary($d, $iv);
            self::replyRow($x, 'phone_confirm', $app, (int) $iv->id, $memo, ['date' => $d['date'], 'from' => $d['from'], 'to' => $d['to']]);
            if ($send) self::confirmedMail($x, $app, $iv, $summary, $after, $d['date']);
            self::announceDecided($after, $x, $app, (int) $iv->id, $summary);
            N::audit($u->id, 'upper-phone-confirm', $app->code);
            return ['type' => 'ok', 'msg' => '日程を記録しました。エンジニアにも知らせました。'];
        });
    }

    // T9 エンジニアに日時を知らせる（反映前の「決定（エンジニアへ未連絡）」の行だけ）
    public static function notifyEg($u, object $app, object $iv, array $in): array
    {
        if ($iv->stage !== 'confirmed') return ['type' => 'bad', 'msg' => '日程が決まった面談だけ知らせられます。'];
        $errors = [];
        $text = self::text($in, 'text', 'ひとこと', 1000, $errors);
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];

        return self::run(function (array &$after) use ($u, $app, $iv, $text) {
            // 二重押し・同時押し：まだ知らせていないときだけ知らせる
            if (!DB::table('interviews')->where('id', $iv->id)->where('stage', 'confirmed')->update(['stage' => 'notified', 'notified_at' => now_str(), 'notified_by' => $u->id])) {
                return ['type' => 'bad', 'msg' => 'この面談の日時は、もう知らせています。'];
            }
            [$case, $e] = self::parts($app);
            $text = self::scrubForHome($text, $case);
            $when = fmt_dt($iv->scheduled_at);
            // 場所・URL にプロバイダーの名前などが入っていても、エンジニアには伏せる（announceDecided と同じ）
            $body = self::scrubForHome(self::lines([['日時', $when], ['形式', $iv->style ? lbl('ivStyle', $iv->style) : ''], ['場所', (string) $iv->place], ['オンラインの方法・URL', (string) $iv->online_info]]), $case)
                .((int) ($iv->staff_attend ?? 0) === 1 ? "\n\n担当者も同席します。" : '')
                .($text !== '' ? "\n\n{$text}" : '');
            W::addEvent($app->id, 'interview', "{$iv->round}次面談の日時が決まりました：{$when}", $u);
            DB::table('applications')->where('id', $app->id)->update(['updated_at' => now_str()]);
            $title = self::title('面談が決まりました', $case, $app, (int) $iv->round);
            self::tellEg($after, (int) $e->id, $title, $body."\n\n面談の前に「面談対策の Q&A」に目を通してください。", "/interviews/{$iv->id}");
            self::memo($after, $u, $title, $body, self::upperUrl($app));
            N::audit($u->id, 'upper-notify', $app->code);
            return ['type' => 'ok', 'msg' => 'エンジニアに、面談の日時を知らせました。'];
        });
    }

    // T14 結果・見合わせをエンジニアに伝える
    public static function relay($u, object $app, int $replyId, array $in): array
    {
        $errors = [];
        $text = self::text($in, 'text', 'エンジニアに伝える文', 2000, $errors, true);
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];

        return self::run(function (array &$after) use ($u, $app, $replyId, $text) {
            $row = DB::table('pv_replies')->where('id', $replyId)->where('application_id', $app->id)->where('relay_needed', 1)->whereNull('relayed_at')->lockForUpdate()->first();
            if (!$row) return ['type' => 'bad', 'msg' => 'この結果は、もう伝えています。'];
            [$case, $e] = self::parts($app);
            $text = self::scrubForHome($text, $case);
            DB::table('pv_replies')->where('id', $row->id)->update(['relayed_at' => now_str(), 'relayed_by' => $u->id, 'relay_text' => $text]);
            $data = json_decode((string) $row->data, true) ?: [];
            $head = ['result_ok' => 'プロバイダーから合格の連絡がありました', 'result_next' => '面談を通過しました'][$row->kind] ?? '今回は見送りとなりました';
            if (in_array($row->kind, ['decline', 'result_decline'], true)) {
                W::setStatus((int) $app->id, 'rejected', $u, empty($data['no_contract']) ? 'プロバイダー見送り' : '契約不成立', '', false);
            }
            $title = self::title($head, $case, $app);
            self::tellEg($after, (int) $e->id, $title, $text, "/applications/{$app->id}");
            self::memo($after, $u, $title, $text, self::upperUrl($app));
            N::audit($u->id, 'upper-relay', $app->code);
            return ['type' => 'ok', 'msg' => 'エンジニアに伝えました。'];
        });
    }

    // 契約に至らなかった（エンジニアに伝える行を作る）
    public static function noContract($u, object $app, array $in): array
    {
        if ($app->status !== 'won' || DB::table('contracts')->where('application_id', $app->id)->exists()) return ['type' => 'bad', 'msg' => '契約の登録を待っている応募だけ、取りやめられます。'];
        $errors = [];
        $memo = self::text($in, 'memo', 'メモ', 1000, $errors);
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];
        if (DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_decline')->where('relay_needed', 1)->whereNull('relayed_at')->exists()) {
            return ['type' => 'bad', 'msg' => 'もう記録しています。［エンジニアに伝える］で伝えてください。'];
        }
        return self::run(function (array &$after) use ($u, $app, $memo) {
            [$case, $e] = self::parts($app);
            $iv = self::currentInterview((int) $app->id);
            self::replyRow(self::context($case, $e, null, $u), 'result_decline', $app, $iv->id ?? null, $memo, ['no_contract' => true], true);
            N::audit($u->id, 'upper-no-contract', $app->code);
            return ['type' => 'ok', 'msg' => '契約に至らなかったと記録しました。［エンジニアに伝える］で伝えてください。'];
        });
    }

    // プロバイダーのリンクを送り直す（前のリンクは使えなくなる）
    public static function relink($u, object $app): array
    {
        [$case, $e] = self::parts($app);
        $kind = self::currentKind($app);
        if (!$kind) return ['type' => 'bad', 'msg' => 'この応募には、送り直すリンクがありません。'];
        if (!PvMail::provider($case)) return ['type' => 'bad', 'msg' => PvMail::NO_PROVIDER];

        return self::run(function (array &$after) use ($u, $app, $case, $e, $kind) {
            $x = self::context($case, $e, null, $u);
            $iv = self::currentInterview((int) $app->id);
            $date = $kind === 'result' && $iv && $iv->scheduled_at ? substr($iv->scheduled_at, 0, 10) : null;
            [$linkId, $token, $expires] = PvLinks::issue($kind, self::linkData($x, $app, $kind === 'reply' ? null : ($iv->id ?? null)), PvLinks::expiry($date));
            $pm = self::proposal((int) $case->id, (int) $e->id);
            $subject = ['confirm' => "【面談日程のご相談】{$case->title}", 'result' => "【面談日程の確定】{$case->title}"][$kind] ?? ($pm->subject ?? "【ご返事】{$case->title}");
            $out = self::mail($x, $after, 'pv-relink', $subject.'（再送）',
                "先にお送りしたご返事用のリンクは使えなくなりました。恐れ入りますが、次のリンクからお願いいたします。\n\n".PvLinks::block($kind, $token, $expires));
            if ($out) DB::table('pv_links')->where('id', $linkId)->update(['outbox_id' => $out]);
            N::audit($u->id, 'upper-relink', $app->code.' '.$kind);
            return ['type' => 'ok', 'msg' => 'プロバイダーへ新しいリンクを'.(N::canSend() ? '送りました。' : '送る準備をしました（送信の設定が無いため、保存だけしました）。')];
        });
    }

    // T15 契約を登録（条件と契約書つき）。戻りの id は契約の id
    public static function contract($u, object $app, array $in, array $files): array
    {
        if ($app->status !== 'won' || DB::table('contracts')->where('application_id', $app->id)->exists()) return ['type' => 'bad', 'msg' => '合格して、契約がまだの応募だけ登録できます。'];
        if (DB::table('pv_replies')->where('application_id', $app->id)->where('kind', 'result_decline')->where('relay_needed', 1)->whereNull('relayed_at')->exists()) {
            return ['type' => 'bad', 'msg' => '契約に至らなかったと記録されています。'];
        }
        $errors = [];
        $price = self::number($in, 'price', '契約の金額', 9999, $errors);
        if (!$price) $errors[] = '契約の金額を入れてください。';
        $start = self::date($in, 'start_date', '開始日', $errors, true);
        $end = self::date($in, 'end_date', '契約の終わり', $errors);
        if ($start && $end && $end < $start) $errors[] = '契約の終わりは、開始日より後にしてください。';
        $more = self::termsInput($in, $errors, CaseHandler::sesSeesMoney((int) $app->ses_id, (object) ['id' => $app->case_id, 'source_ses_id' => DB::table('cases')->where('id', $app->case_id)->value('source_ses_id')]) || ($u && $u->role === 'admin'));
        $label = is_string($in['label'] ?? null) ? $in['label'] : '';
        if ($why = ContractFiles::check($files, $label, null)) $errors[] = $why;
        if ($errors) return ['type' => 'bad', 'msg' => implode(' ', $errors)];

        try {
            $kid = W::makeContract((int) $app->id, ['price' => $price, 'start_date' => $start, 'end_date' => $end] + $more, $u, ['upper' => true]);
        } catch (\RuntimeException $e) {
            return ['type' => 'bad', 'msg' => $e->getMessage()];
        }
        ContractFiles::add($kid, $files, $label, $u);
        return ['type' => 'ok', 'msg' => '契約を記録しました。おめでとうございます。', 'id' => $kid];
    }

    // 契約内容・精算幅・プロバイダーの単価
    // $withPv が偽（案件を振られた企業）のときは、プロバイダーの単価を受け取らない（入力欄も出さない。今ある値も変えない）
    public static function termsInput(array $in, array &$errors, bool $withPv = true): array
    {
        $v = ['terms' => self::text($in, 'terms', '契約内容', 4000, $errors), 'settle_low' => self::number($in, 'settle_low', '精算幅の下限', 999, $errors),
            'settle_high' => self::number($in, 'settle_high', '精算幅の上限', 999, $errors)];
        if ($withPv) $v['pv_price'] = self::number($in, 'pv_price', 'プロバイダーの単価', 9999, $errors);
        return $v;
    }

    // ====================================================================
    // やること・一覧の印
    // ====================================================================

    // 応募 id ごとの「やること」（受注担当者の分）
    public static function flags(array $appIds): array
    {
        if (!$appIds) return [];
        $apps = DB::table('applications')->whereIn('id', $appIds)->get(['id', 'case_id', 'engineer_id', 'status']);
        $replies = DB::table('pv_replies')->whereIn('application_id', $appIds)->get()->groupBy('application_id');
        $ivs = DB::table('interviews')->whereIn('application_id', $appIds)->whereIn('stage', self::OPEN_STAGES)->get(['application_id', 'stage'])->groupBy('application_id');
        $contracts = DB::table('contracts')->whereIn('application_id', $appIds)->pluck('application_id')->flip();
        $links = DB::table('pv_links')->whereIn('case_id', $apps->pluck('case_id'))->whereIn('engineer_id', $apps->pluck('engineer_id'))->orderBy('id')->get()
            ->groupBy(fn ($l) => $l->case_id.'-'.$l->engineer_id);
        $now = now()->format('Y-m-d H:i:s');
        $out = [];
        foreach ($apps as $a) {
            if (in_array($a->status, ['rejected', 'withdrawn'], true)) continue;
            $rows = $replies->get($a->id, collect());
            $stages = $ivs->get($a->id, collect())->pluck('stage');
            $waiting = $rows->filter(fn ($r) => $r->relay_needed && !$r->relayed_at);
            $f = [];
            if (self::openQuestion($rows)) $f[] = self::FLAG_QUESTION;
            if ($stages->contains('eg_answered')) $f[] = self::FLAG_SEND;
            if ($stages->contains('confirmed')) $f[] = self::FLAG_NOTIFY;
            if ($waiting->isNotEmpty()) $f[] = self::FLAG_RELAY;
            if ($a->status === 'won' && !isset($contracts[$a->id]) && $rows->contains('kind', 'result_ok') && !$waiting->contains('kind', 'result_decline')) $f[] = self::FLAG_CONTRACT;
            $last = $links->get($a->case_id.'-'.$a->engineer_id)?->last();
            if ($a->status !== 'won' && !$stages->intersect(['pv_offered', 'eg_asked', 'eg_answered'])->count() && $last && !$last->used_at && !$last->revoked_at && (string) $last->expires_at < $now) $f[] = self::FLAG_EXPIRED;
            // プロバイダーが返事を待っているはずなのに、今の段階のリンクを送っていない（期限切れは上の印）。
            // プロバイダーの返事が無い応募・確認事項に未回答・プロバイダーの候補をこちらで調整中の間は出さない
            if ($rows->isNotEmpty() && !in_array(self::FLAG_QUESTION, $f, true) && ($kind = self::currentKind($a))) {
                $iv = self::currentInterview((int) $a->id);
                $alive = $links->get($a->case_id.'-'.$a->engineer_id, collect())->contains(fn ($l) => $l->kind === $kind && $l->outbox_id && !$l->used_at && !$l->revoked_at
                    && ($kind === 'reply' || (int) $l->interview_id === (int) ($iv->id ?? 0)));
                if (!$alive && !in_array($iv->stage ?? null, ['pv_offered', 'eg_asked', 'eg_answered'], true)) $f[] = self::FLAG_NOLINK;
            }
            if ($f) $out[(int) $a->id] = $f;
        }
        return $out;
    }

    // 上位調整で動いている応募の id
    private static function flowAppIds(): array
    {
        return DB::table('pv_replies')->pluck('application_id')
            ->merge(DB::table('interviews')->whereNotNull('stage')->pluck('application_id'))
            ->merge(DB::table('pv_links')->whereNotNull('application_id')->pluck('application_id'))->filter()->unique()->values()->all();
    }

    // v0.55.0 進行中の上位調整：結果が出て応募が終わる（見送り・取り下げ）か、契約を登録するまで、1件につき1行を出し続ける（⑦）。
    // 担当者に操作があるもの（act）を先に、残りは更新の新しい順。$sesId が null なら全社（管理者が見る）。
    // 中身は progress() から作る（同じ判定を2か所に書かない）
    public static function active(?int $sesId): array
    {
        // 担当者に操作があるときの、一行の文とボタンの文（now の種類ごと）
        $acts = [
            'question' => ['プロバイダーの確認事項に答える', '答える'],
            'relay' => ['結果をエンジニアに伝える', 'エンジニアに伝える'],
            'send' => ['プロバイダーへ日程を送る', '日程を送る'],
            'notify' => ['エンジニアに日時を知らせる', '知らせる'],
            'contract' => ['契約を登録する', '契約を登録'],
            'relink' => ['プロバイダーへリンクを送り直す', '送り直す'],
        ];
        $waits = ['wait_eg' => 'エンジニアの回答待ち', 'wait_pv' => 'プロバイダーの確定待ち', 'wait_result' => 'プロバイダーの結果待ち', 'wait_next' => '次の面談の依頼待ち', 'wait_reply' => 'プロバイダーの返事待ち'];
        // v0.56.0 一覧のボタンは段階で決まる（段階の番号 => [文, 色の class]）。色：ghost＝白地・緑文字、reg＝赤紫地・白文字、空＝緑地・白文字
        $stepBtn = [1 => ['開く', 'ghost'], 2 => ['候補日確認', 'ghost'], 3 => ['日程調整', 'reg'], 4 => ['提案日確認', 'ghost'], 5 => ['面談日確認', 'ghost'], 6 => ['結果確認', '']];
        // 段階と関係なく割り込む操作は、操作名のボタン（緑地・白文字）
        $cutIn = ['question' => '答える', 'relink' => '送り直す'];
        $apps = DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->join('engineers as e', 'e.id', '=', 'a.engineer_id')
            ->join('ses_companies as s', 's.id', '=', 'a.ses_id')
            ->whereIn('a.id', self::flowAppIds())->when($sesId !== null, fn ($q) => $q->where('a.ses_id', $sesId))
            ->orderByDesc('a.updated_at')->orderByDesc('a.id')
            ->get(['a.id', 'a.code', 'a.status', 'a.case_id', 'c.code as case_code', 'c.title', 'e.code as eg_code', 'e.name as eg_name', 's.code as ses_code', 's.name as ses_name']);
        $ids = $apps->pluck('id')->all();
        $replies = DB::table('pv_replies')->whereIn('application_id', $ids)->get()->groupBy('application_id');
        $pending = self::pendingRelay($ids);
        $out = [];
        foreach ($apps as $a) {
            $iv = self::currentInterview((int) $a->id);
            $p = self::progress($a, $iv, $replies->get($a->id, collect()), $pending->get($a->id, collect()), false);
            if ($p['now'] === 'closed') continue; // 応募が終わった（見送り・取り下げ）か、契約を登録した
            $act = isset($acts[$p['now']]);
            [$do] = $acts[$p['now']] ?? [$waits[$p['now']] ?? ($p['now'] === 'wait_interview' ? '面談 '.fmt_dt($iv->scheduled_at) : $p['say'])];
            $step = $p['at'] + 1;
            [$btn, $btnCls] = isset($cutIn[$p['now']]) ? [$cutIn[$p['now']], ''] : $stepBtn[$step];
            $out[] = ['id' => (int) $a->id, 'app' => $a->code, 'case_code' => $a->case_code, 'title' => $a->title, 'eg_code' => $a->eg_code, 'eg_name' => $a->eg_name,
                'ses_code' => $a->ses_code, 'ses_name' => $a->ses_name, 'step' => $step, 'step_name' => $p['steps'][$p['at']], 'who' => $p['turn'] ?? '—',
                'do' => $do, 'act' => $act, 'btn' => $btn, 'btn_cls' => $btnCls, 'row_cls' => $step === 3 ? 'adjust' : '', 'url' => "/applications/{$a->id}/upper"];
        }
        // 操作のあるものを先に（同じ中では、更新の新しい順のまま）
        usort($out, fn ($x, $y) => (int) $y['act'] <=> (int) $x['act']); // PHP 8 の usort は、同じ値の並びを変えない
        return $out;
    }

    // v0.55.0 段階の帯（いまどこか・次の対応はだれか）と、担当者の画面で出す「いまやること」の種類。
    // $iv は今の面談。エンジニアに見せるとき（$forEg）は、viewInterview を通した行を渡す（伝える前のことは出さない）
    // 戻り：['steps' => 6つの段の名前, 'at' => 今の段（0〜5）, 'turn' => '担当者'|'エンジニア'|'プロバイダー'|null, 'say' => 一行の説明, 'now' => 種類]
    public static function progress(object $app, ?object $iv, Collection $replies, Collection $pending, bool $forEg): array
    {
        $stage = $iv->stage ?? null;
        $at = self::STAGE_STEP[$stage] ?? ($iv && $iv->scheduled_at ? self::LAST_STEP : 0);
        // 決定のあと、面談の日を過ぎたら「結果通知」の段
        $past = $stage === 'notified' && $iv->scheduled_at && substr((string) $iv->scheduled_at, 0, 10) < now()->format('Y-m-d');
        if ($past) $at = self::LAST_STEP;
        $r = fn (string $now, ?string $turn, string $say, ?int $step = null) => ['steps' => self::FLOW_STEPS, 'at' => $step ?? $at, 'turn' => $turn, 'say' => $say, 'now' => $now];
        $contract = DB::table('contracts')->where('application_id', $app->id)->exists();
        $last = self::LAST_STEP;

        if (in_array($app->status, ['rejected', 'withdrawn'], true)) return $r('closed', null, 'この応募は終わりました。', $last);
        if (!$forEg && self::openQuestion($replies)) return $r('question', '担当者', 'プロバイダーから確認事項が届いています。回答を送ってください。');
        if ($contract) return $r('closed', null, '契約しました。', $last);
        // エンジニアには、担当者が伝える前の返事は出さない。面談が取りやめになった返事は、帯の最後（結果）に置く
        if (!$forEg && $pending->isNotEmpty()) return $r('relay', '担当者', 'プロバイダーの返事を、まだエンジニアに伝えていません。', $app->status === 'won' || !$iv ? $last : null);

        // v0.56.0 pv_offered（反映前の行）は eg_asked と同じ：プロバイダーの日程は担当者とエンジニアに同時に届き、エンジニアが先に回答する
        if (in_array($stage, ['pv_offered', 'eg_asked'], true)) {
            return $r('wait_eg', 'エンジニア', $forEg ? '面談の依頼が来ています。ご都合を回答してください。' : 'エンジニアの回答を待っています。');
        }
        if ($stage === 'eg_answered') {
            return $r('send', '担当者', $forEg ? '回答を受け付けました。担当者がプロバイダーへ送ります。' : 'エンジニアの回答が届きました。プロバイダーへ日程を送ってください。');
        }
        if ($stage === 'confirmed') return $r('notify', '担当者', '面談の日時が決まりました。エンジニアに知らせてください。');
        if ($app->status === 'won') return $r('contract', '担当者', $forEg ? '合格です。担当者が契約の手続きをしています。' : '合格です。契約を登録してください。', $last);
        // プロバイダーの対応のはずなのに、プロバイダーの手元に使えるリンクが無い
        if (!$forEg && array_intersect(self::flags([(int) $app->id])[(int) $app->id] ?? [], [self::FLAG_EXPIRED, self::FLAG_NOLINK])) {
            return $r('relink', '担当者', 'プロバイダーに使えるリンクがありません。リンクを送り直してください。');
        }
        // 面談を通過した（次回の面談）：エンジニアに伝えたあと、プロバイダーの次の依頼を待つ
        if ($iv && $iv->result === 'pass') {
            return $r('wait_next', 'プロバイダー', $forEg ? '面談を通過しました。次の面談の日程は、決まり次第お知らせします。' : '面談を通過しました。プロバイダーの次の面談の依頼を待っています。', self::LAST_STEP);
        }
        if ($stage === 'sent_pv') return $r('wait_pv', 'プロバイダー', 'プロバイダーが日時を確定するのを待っています。');
        if ($stage === 'notified') {
            $when = fmt_dt($iv->scheduled_at);
            if (!$past) {
                return $r('wait_interview', 'エンジニア・担当者', $forEg ? '面談の日時が決まっています（'.$when.'）。前に「面談対策の Q&A」に目を通してください。' : "面談は {$when} です。エンジニアにも知らせました。");
            }
            return $r('wait_result', 'プロバイダー', '面談のあと、プロバイダーの結果を待ちます。');
        }
        if ($iv && ($iv->result === 'hold' || (!$stage && $iv->result === 'pending' && $iv->scheduled_at))) return $r('wait_result', 'プロバイダー', 'プロバイダーの面談の結果を待っています。', $last);
        return $r('wait_reply', 'プロバイダー', 'プロバイダーの返事を待っています。');
    }

    // 担当企業の担当者の「今やること」（自社のエンジニアの応募だけ。ほかの企業の応募は出さない）
    public static function todos(int $sesId): array
    {
        $apps = DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->join('engineers as e', 'e.id', '=', 'a.engineer_id')
            ->whereIn('a.id', self::flowAppIds())->where('a.ses_id', $sesId)
            ->get(['a.id', 'a.ses_id', 'a.status', 'c.title', 'e.code as eg_code', 'e.name as eg_name']);
        $flags = self::flags($apps->pluck('id')->all());
        $asked = DB::table('interviews')->whereIn('application_id', $apps->pluck('id')->all())->where('stage', 'eg_asked')->pluck('application_id')->flip();
        $out = [];
        foreach ($apps as $a) {
            $who = id_title($a->eg_code, $a->eg_name);
            $url = "/applications/{$a->id}/upper";
            foreach ($flags[(int) $a->id] ?? [] as $f) $out[] = ['text' => "{$who} さん「{$a->title}」：{$f}", 'do' => '上位調整の画面で進める', 'url' => $url];
            if (isset($asked[$a->id]) && !in_array($a->status, ['rejected', 'withdrawn'], true)) {
                $out[] = ['text' => "{$who} さん「{$a->title}」：エンジニアの日程の回答待ち", 'do' => 'エンジニアに声をかける（代わりに記録もできます）', 'url' => $url];
            }
        }
        return $out;
    }
}
