<?php

namespace App\Services;

use App\Services\Notifier as N;
use Illuminate\Support\Facades\DB;

// v0.39.0 返信内容の精査：エンジニアが「応募したい」と返した組を、提案メール（プロバイダーへの返信）にする前に、担当者が3段で確かめる。
// 必須チェック → 問合せチェック → その他条件チェック（この順。前の段が済まないと次は押せない）。どの段も、担当者が中身を見て［確かめた］を押す（自動では済にしない）。
// 記録は case_mails の check_*（新しい状態は作らない）。精査の操作で、ほかの人へのお知らせ・メールは出さない。
// 押せる人：受注 SES の担当者（自社のエンジニアの分）と、パートナー（自社から案内した分。受注 SES に提案を頼む前に）。管理者は読むだけ
class ReplyCheck
{
    const STEPS = ['required' => '必須チェック', 'question' => '問合せチェック', 'other' => 'その他条件チェック'];
    const COLUMNS = ['required' => 'check_required_at', 'question' => 'check_question_at', 'other' => 'check_other_at'];
    const MAX_NOTE = 500;
    const BLOCK = '先に返信内容の精査（必須・問合せ・その他条件）を済ませてください。';
    const NEED_REPLY = '先に返事を「応募したい」と記録し、返信内容の精査（必須・問合せ・その他条件）を済ませてください。';
    const PARTNER_BLOCK = 'パートナーの企業の返信内容の精査が済んでいません。パートナーが精査を済ませてから進めてください。';
    const NOT_INTERESTED ='応募したいの返事が来てから精査できます。';
    const ORDER = '前の段を先に確かめてください。';

    // 精査が要る組：返事が「応募したい」の案内
    public static function needed(object $cm): bool
    {
        return ($cm->reply ?? null) === 'interested';
    }

    public static function done(object $cm): bool
    {
        foreach (self::COLUMNS as $col) if (empty($cm->$col)) return false;
        return true;
    }

    // 次に確かめる段（全部済なら null）
    public static function next(object $cm): ?string
    {
        foreach (self::COLUMNS as $step => $col) if (empty($cm->$col)) return $step;
        return null;
    }

    // 精査できる立場がある行：パートナー経由（mode=partner）か、案件の受注 SES の自社のエンジニアの行。route=group の古い行などは対象外（止めない・材料も出さない）
    public static function applies(object $cm): bool
    {
        if (($cm->mode ?? null) === CaseSearch::MODE_PARTNER) return true;
        $source = (int) DB::table('cases')->where('id', $cm->case_id)->value('source_ses_id');
        return $source > 0 && (int) DB::table('engineers')->where('id', $cm->engineer_id)->value('ses_id') === $source;
    }

    // 止める文（止めなくてよいなら null）。$intent は、作る・送る下書きの意向（「応募したい」＝interested のときだけ止める。問い合わせ・見送りは止めない）。
    // 案内の返事が「応募したい」でなくても、下書きの意向が interested なら精査を求める（返事を記録してから精査する）。
    // パートナー経由の行は、受注 SES の側でも、パートナーの精査済み（done）が条件
    public static function gate(?object $cm, string $intent = 'interested'): ?string
    {
        if (!$cm || $intent !== 'interested' || !self::applies($cm) || self::done($cm)) return null;
        if (($cm->mode ?? null) === CaseSearch::MODE_PARTNER) return self::PARTNER_BLOCK;
        return self::needed($cm) ? self::BLOCK : self::NEED_REPLY;
    }

    // 受注 SES に提案を頼む前の止め（パートナーの側）
    public static function gateHandoff(object $cm): ?string
    {
        return self::needed($cm) && self::applies($cm) && !self::done($cm) ? self::BLOCK : null;
    }

    // 押せる人：受注 SES の自社のエンジニアの分（パートナー経由の行は除く）と、パートナーの自社から案内した分
    public static function canCheck($u, object $cm): bool
    {
        if (!$u || $u->role !== 'ses' || empty($u->ses_id)) return false;
        if (PartnerTrack::canTrack($u, $cm)) return true;
        if (($cm->mode ?? null) === CaseSearch::MODE_PARTNER) return false;
        $c = DB::table('cases')->find($cm->case_id);
        return $c && CaseMail::canSend($u, $c) && (int) DB::table('engineers')->where('id', $cm->engineer_id)->value('ses_id') === (int) $u->ses_id;
    }

    // 段を記録する。$step は required|question|other|reset。戻り：['type' => 'ok'|'bad'|'warn', 'msg' => 文]。呼ぶ側で canCheck を確かめる
    public static function record($u, int $mid, string $step, ?string $note): array
    {
        $cm = DB::table('case_mails')->find($mid);
        if (!$cm) return ['type' => 'bad', 'msg' => '案内が見つかりません。'];
        if ($step === 'reset') return self::reset($u, $cm);
        if (!isset(self::COLUMNS[$step])) return ['type' => 'bad', 'msg' => '確かめる段を選んでください。'];
        if (!self::needed($cm)) return ['type' => 'bad', 'msg' => self::NOT_INTERESTED];
        $note = str_in($note);
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE) return ['type' => 'bad', 'msg' => 'メモは '.self::MAX_NOTE.' 字までです。'];
        $col = self::COLUMNS[$step];
        if (!empty($cm->$col)) return ['type' => 'warn', 'msg' => 'すでに確かめています。'];
        // 前の段が済んでいること
        foreach (self::COLUMNS as $s => $c) {
            if ($s === $step) break;
            if (empty($cm->$c)) return ['type' => 'bad', 'msg' => self::ORDER];
        }
        // 同時に2人が押しても、1回だけ記録する（まだ空のときだけ更新）
        $upd = [$col => now_str(), 'check_by' => $u->id];
        if ($note !== null) $upd['check_note'] = $note;
        if (!DB::table('case_mails')->where('id', $mid)->whereNull($col)->update($upd)) return ['type' => 'warn', 'msg' => 'すでに確かめています。'];
        N::audit($u->id, 'reply-check', "#{$mid} {$step}");
        return ['type' => 'ok', 'msg' => '「'.self::STEPS[$step].'」を確かめました。'];
    }

    // やり直し：3段とメモを空にする
    private static function reset($u, object $cm): array
    {
        self::clear((int) $cm->id);
        N::audit($u->id, 'reply-check', "#{$cm->id} reset");
        return ['type' => 'ok', 'msg' => '精査をやり直せるようにしました。'];
    }

    // 3段・確かめた人・メモを空にする。案内メールの id で呼ぶ
    public static function clear(int $mid): void
    {
        DB::table('case_mails')->where('id', $mid)->update(['check_required_at' => null, 'check_question_at' => null, 'check_other_at' => null, 'check_by' => null, 'check_note' => null]);
    }

    // 本人の返事が「応募したい」以外に変わったとき：その案件×エンジニアの案内の精査を空にする（新しい答えで確かめ直す）
    public static function clearFor(int $caseId, int $engineerId): void
    {
        DB::table('case_mails')->where('case_id', $caseId)->where('engineer_id', $engineerId)
            ->update(['check_required_at' => null, 'check_question_at' => null, 'check_other_at' => null, 'check_by' => null, 'check_note' => null]);
    }

    // 「精査済（日時・確かめた人の名前）」。済でなければ null。$withName：名前を出すか
    public static function doneText(object $cm, bool $withName = true): ?string
    {
        if (!self::done($cm)) return null;
        // 確かめた人は、ID（CH-／AD-）と名前をセットで出す
        $u = $withName && !empty($cm->check_by) ? DB::table('users')->where('id', $cm->check_by)->first(['name', 'staff_code', 'admin_code']) : null;
        $by = $u ? id_title($u->staff_code ?: $u->admin_code, $u->name) : null;
        return '精査済（'.fmt_dt($cm->check_other_at).($by ? '・'.$by : '').'）';
    }

    // 3段の欄に並べる材料。読む人は、その案内のエンジニアを扱える担当者（自社のエンジニアの分）か管理者
    public static function material($u, object $cm): array
    {
        $c = DB::table('cases')->find($cm->case_id);
        $e = DB::table('engineers')->find($cm->engineer_id);
        $offer = DB::table('case_offers')->where('case_id', $cm->case_id)->where('engineer_id', $cm->engineer_id)->first();
        $app = DB::table('applications')->where('case_id', $cm->case_id)->where('engineer_id', $cm->engineer_id)->orderByDesc('id')->first();
        $lines = fn (?string $t) => array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $t)), fn ($x) => $x !== ''));
        $isPartnerRow = ($cm->mode ?? null) === CaseSearch::MODE_PARTNER;

        // 1. 必須：案件の必須、マッチしなかった必須、エンジニアに確認の項目と本人のひとこと
        $missing = [];
        foreach (explode(' / ', (string) ($offer->missing ?? '')) as $m) if (str_starts_with($m, '必須 ')) $missing[] = mb_substr($m, 3);
        // v0.40.0 「応募したい」のフォームの答え（見ている企業の分だけ。管理者は全部）。無ければ今までどおり reply_note
        $answers = ApplyAnswers::latest((int) $cm->case_id, (int) $cm->engineer_id, $u->role === 'ses' ? (int) ($u->ses_id ?? 0) : null);
        $required = ['skills' => skill_items($c->required_skills), 'missing' => $missing, 'confirm' => $lines($cm->confirm_items ?? ''), 'note' => $cm->reply_note, 'answers' => $answers];

        // 2. 問合せ：本人からの質問（履歴）、プロバイダーへの問い合わせ（受注 SES だけ）、やり取りの件数
        $sesId = (int) ($u->ses_id ?? 0);
        $asks = DB::table('case_mail_replies')->where('case_id', $cm->case_id)->where('engineer_id', $cm->engineer_id)->where('reply', 'question')
            ->when($u->role === 'ses', fn ($q) => $q->where('ses_id', $sesId))->orderBy('id')->get(['created_at', 'note']);
        // プロバイダーへの問い合わせは、受注 SES が行うもの。パートナーの行には出さない
        $pv = $isPartnerRow ? collect() : DB::table('provider_mails')->where('case_id', $cm->case_id)->where('engineer_id', $cm->engineer_id)->where('reply', 'question')
            ->where('status', '!=', 'discarded')->when($u->role === 'ses', fn ($q) => $q->where('ses_id', $sesId))->get(['id', 'status', 'sent_at', 'created_at']);
        $viewer = $u->role === 'ses' ? $u : (object) ['role' => 'ses', 'ses_id' => (int) ($e->ses_id ?? 0)];
        $threads = CaseThread::threadsFor($viewer, (int) $cm->case_id, $e);
        $threadN = $threads->isEmpty() ? 0 : DB::table('case_thread_posts')->whereIn('thread_id', $threads->pluck('id'))->count();
        $question = ['asks' => $asks, 'pv' => $pv, 'pvDraft' => $pv->contains('status', 'draft'), 'threadN' => $threadN];

        // 3. その他条件：開始・金額・場所と働き方、応募の画面からの応募の○と気になること
        $style = PARK_LABELS['workStyle'];
        $other = [
            'start' => ['case' => $c->start_date, 'eg' => $e->available_from ?? null],
            // 金額：受注 SES は案件の金額、パートナーは伝えた単価の文（price_text）
            'price' => $isPartnerRow || !($u->role === 'admin' || CaseMail::canSend($u, $c)) ? (string) ($cm->price_text ?? '') : ($c->price ? man($c->price) : ($c->price_note ?: '')),
            'min_price' => $e->min_price ?? null,
            'place' => trim((string) $c->location), 'case_style' => $style[$c->work_style] ?? $c->work_style, 'eg_style' => $style[$e->work_style ?? 'any'] ?? ($e->work_style ?? ''),
            'answers' => $answers,
            'app' => $app ? ['start_ok' => (bool) $app->start_ok, 'price_ok' => (bool) $app->price_ok, 'style_ok' => (bool) $app->style_ok, 'note' => $app->condition_note] : null,
        ];
        return ['required' => $required, 'question' => $question, 'other' => $other];
    }
}
