<?php

namespace App\Services;

use App\Support\CaseConfirm;
use App\Support\CaseExp;
use App\Support\CaseReqs;
use Illuminate\Support\Facades\DB;

// v0.40.0 「応募したい」のフォームの答え。メールのリンクとエンジニアの画面の、2か所で同じフォームを使う。
// 上から 案件の要約／登録で確認できなかったスキルと確認事項（すべて必須）／尚可（アピールは任意）。条件の3つのチェックとメッセージは 2026-12-08 にやめた（前の答えの cond・message は読めるまま）。
// 答えは apply_answers に1回ごとに1行足す（上書きしない）。案内メールの reply_note には、短いまとめ（summary）を入れる。
class ApplyAnswers
{
    const MAX_REASON = 300;   // 必須の理由（字）
    const MAX_CONFIRM = 500;  // 確認事項への回答（字）
    const MAX_FREE = 2000;    // アピール・その他のメッセージ（字）
    const MAX_NOTE = 2000;    // reply_note に入れるまとめ（字）
    const SHORT = 60;         // 一覧に出す1つ分の長さ（字）

    // 項目の改行つなぎの文を行の配列にする
    private static function lines(?string $t): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $t)), fn ($x) => $x !== ''));
    }

    // 0〜4 に出す項目。$cm は本人に届いた案内メール（無ければ null）。
    // 送ったときの項目（missing_items・pref_items）が null の古い案内は、今の案件と本人のスキルから計算する
    public static function material(object $c, object $e, ?object $cm = null): array
    {
        $cm ??= DB::table('case_mails')->where('case_id', $c->id)->where('engineer_id', $e->id)->orderByDesc('id')->first();
        // 案内メールが無い（配信など）ときは、案件の「エンジニアに確認」の行を使う（②③の取りこぼしを防ぐ。M026）
        $confirm = self::lines($cm ? ($cm->confirm_items ?? null) : ($c->confirm_items ?? null));
        $idx = Matcher::skillIndex($e->id);
        $reqExp = CaseExp::split($c->required_exp ?? null);
        $prefExp = CaseExp::split($c->preferred_exp ?? null);
        $exp = ($reqExp || $prefExp) ? (SkillChecks::expMany([$e->id])[$e->id] ?? []) : [];

        // 1. マッチしなかった必須
        if ($cm && ($cm->missing_items ?? null) !== null) {
            $missing = self::lines($cm->missing_items);
        } else {
            $skip = array_map(fn ($l) => CaseConfirm::plain((string) $l), $confirm);
            $missing = array_values(array_filter(array_unique(Matcher::score($c, $e, $idx, $exp)['noCheck']), fn ($n) => !in_array($n, $skip, true)));
        }
        // 3. 尚可の項目と、本人がマッチした印
        $pref = ($cm && ($cm->pref_items ?? null) !== null) ? self::lines($cm->pref_items) : array_merge(skill_items($c->preferred_skills), $prefExp);
        $prefHit = [];
        foreach ($pref as $n) if (isset($exp[$n]) || Matcher::hasSkill($idx, $n)) $prefHit[] = $n;

        // 0. あなたに合う点（メールと同じ書き方）
        $items = ['req' => [], 'pref' => []];
        foreach (skill_items($c->required_skills) as $n) $items['req'][] = ['name' => $n, 'kind' => 'skill'];
        foreach ($reqExp as $n) $items['req'][] = ['name' => $n, 'kind' => 'exp'];
        foreach (skill_items($c->preferred_skills) as $n) $items['pref'][] = ['name' => $n, 'kind' => 'skill'];
        foreach ($prefExp as $n) $items['pref'][] = ['name' => $n, 'kind' => 'exp'];
        $j = CaseSearch::judge($items, $idx, $exp);
        $fit = [];
        foreach (['req', 'pref'] as $side) foreach ($j[$side] as $it) if ($it['hit']) $fit[] = $it['name'].($it['label'] ? '（'.$it['label'].'）' : '');

        // 見本（261208）：必須の欄で答えてもらうのは［必須］の確認事項だけ。［尚可］と印なしの項目は、尚可の一覧に入れる（回答は任意＝アピールの欄）
        $asks = array_values(array_filter($confirm, fn ($l) => CaseConfirm::side($l) === 'req'));
        $others = CaseConfirm::parse($confirm);
        $prefList = array_values(array_unique(array_merge($others['pref'], $pref, $others['other'])));

        $price = $cm && $cm->price_text ? $cm->price_text : CaseMail::NO_PRICE;
        return ['cm' => $cm, 'price' => $price, 'req' => array_merge(skill_items($c->required_skills), $reqExp), 'fit' => $fit,
            'missing' => $missing, 'confirm' => $asks, 'pref' => $pref, 'prefList' => $prefList, 'prefHit' => $prefHit];
    }

    // 入力を、文字だけの形にそろえる（配列などの変な値は空にする）
    public static function clean(array $in): array
    {
        $s = fn ($v) => is_scalar($v) ? trim(str_replace("\r\n", "\n", (string) $v)) : '';
        // 欄の名前：req_reason[]（必須の理由）・confirm_ans[]（確認事項の回答）。返事の選択（answer）・見送りの理由（reason）と重ならない名前にしている
        $out = ['req_reason' => [], 'confirm_ans' => [], 'appeal' => $s($in['appeal'] ?? '')];
        foreach (['req_reason', 'confirm_ans'] as $k) foreach ((array) ($in[$k] ?? []) as $i => $v) $out[$k][(int) $i] = $s($v);
        // 理由は、欄の位置ではなく項目名（req_name[]）で突き合わせる（案件の項目が変わったあとに送られても、ずれた欄に入らない）
        $out['reason_by_name'] = [];
        foreach ((array) ($in['req_name'] ?? []) as $i => $n) {
            $n = $s($n);
            if ($n !== '' && isset($out['req_reason'][(int) $i])) $out['reason_by_name'][$n] = $out['req_reason'][(int) $i];
        }
        return $out;
    }

    // 入力を確かめる。戻り：[欄の名前 => 文] のエラー（空なら通る）。欄の名前は req_reason.0・confirm_ans.0・appeal
    public static function validate(array $in, array $mat): array
    {
        $in = self::clean($in);
        $err = [];
        foreach ($mat['missing'] as $i => $name) {
            $v = trim((string) ($in['reason_by_name'][$name] ?? '')); // 今の項目に答えが無ければ、足りない分としてエラー
            if ($v === '') $err["req_reason.$i"] = "「{$name}」の理由を書いてください。";
            elseif (mb_strlen($v) > self::MAX_REASON) $err["req_reason.$i"] = '理由は '.self::MAX_REASON.' 字までです。';
        }
        foreach ($mat['confirm'] as $i => $line) {
            $v = trim((string) ($in['confirm_ans'][$i] ?? ''));
            if ($v === '') $err["confirm_ans.$i"] = '「'.CaseConfirm::plain($line).'」への回答を書いてください。';
            elseif (mb_strlen($v) > self::MAX_CONFIRM) $err["confirm_ans.$i"] = '回答は '.self::MAX_CONFIRM.' 字までです。';
        }
        if (mb_strlen(trim((string) ($in['appeal'] ?? ''))) > self::MAX_FREE) $err['appeal'] = 'アピールポイントは '.self::MAX_FREE.' 字までです。';
        return $err;
    }

    // 答えの形（JSON にする前）。validate を通った入力から作る
    public static function build(array $in, array $mat): array
    {
        $in = self::clean($in);
        $required = [];
        foreach ($mat['missing'] as $i => $name) $required[] = ['name' => $name, 'reason' => (string) ($in['reason_by_name'][$name] ?? '')];
        $confirm = [];
        foreach ($mat['confirm'] as $i => $line) $confirm[] = ['item' => $line, 'answer' => (string) ($in['confirm_ans'][$i] ?? '')];
        return ['required' => $required, 'confirm' => $confirm, 'pref' => $mat['prefHit'], 'appeal' => trim((string) ($in['appeal'] ?? ''))];
    }

    // 保存する（1回答えるごとに1行足す）。戻り：まとめ（reply_note に入れる文。無ければ null）
    public static function save(object $c, object $e, ?object $cm, array $answers, string $via, ?int $applicationId = null): ?string
    {
        DB::table('apply_answers')->insert(['case_id' => $c->id, 'engineer_id' => $e->id, 'case_mail_id' => $cm->id ?? null, 'application_id' => $applicationId,
            'ses_id' => $e->ses_id ?: null, 'via' => $via, 'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE), 'created_at' => now_str(), 'updated_at' => now_str()]);
        return self::summary($answers);
    }

    // 短いまとめ（改行つなぎ。reply_note・お知らせ用）。2000字まで
    public static function summary(array $a): ?string
    {
        $out = [];
        foreach (self::parts($a) as $p) $out[] = $p['label'].'：'.$p['text'];
        if (!$out) return null;
        return mb_substr(implode("\n", $out), 0, self::MAX_NOTE);
    }

    // まとめの部品：[['label' => '必須 Spring Boot', 'text' => '…'], …]。答えの空の項目は入れない
    public static function parts(array $a): array
    {
        $out = [];
        // v0.51.0 ①②③の区別を残す：マッチしなかった必須は①、確認事項は印の区分（①②③）の順に
        foreach ($a['required'] ?? [] as $r) $out[] = ['label' => CaseReqs::ANS1.' '.$r['name'], 'text' => (string) $r['reason']];
        foreach (CaseReqs::sortAnswers($a['confirm'] ?? []) as $r) $out[] = ['label' => CaseReqs::answerLabel((string) $r['item']).' '.CaseConfirm::plain((string) $r['item']), 'text' => (string) $r['answer']];
        if (trim((string) ($a['appeal'] ?? '')) !== '') $out[] = ['label' => 'アピール', 'text' => $a['appeal']];
        if (trim((string) ($a['message'] ?? '')) !== '') $out[] = ['label' => 'その他', 'text' => $a['message']];
        return $out;
    }

    // 一覧用：1つ60字で切ったまとめの行（全文は title と詳細画面）
    public static function short(array $a): array
    {
        return array_map(fn ($p) => ['full' => $p['label'].'：'.$p['text'], 'text' => mb_strimwidth($p['label'].'：'.$p['text'], 0, self::SHORT * 2, '…')], self::parts($a));
    }

    // 新しい1件。$sesId は見ている企業（管理者は null＝企業を問わない）。無ければ null。戻り：答え＋ 'at'（日時）・'via'
    public static function latest(int $caseId, int $engineerId, ?int $sesId): ?array
    {
        $row = DB::table('apply_answers')->where('case_id', $caseId)->where('engineer_id', $engineerId)
            ->when($sesId !== null, fn ($q) => $q->where('ses_id', $sesId))->orderByDesc('id')->first();
        if (!$row) return null;
        return (json_decode((string) $row->answers, true) ?: []) + ['at' => $row->created_at, 'via' => $row->via];
    }

    // v0.52.0 上位調整用：応募した企業（ses_id）ごとの新しい1件。キーは "case-eng-ses"。読むのは $sesIds の企業の答えだけ（振った企業が、振られた企業の答えを読まない）
    public static function latestByCompany(array $caseIds, array $engineerIds, array $sesIds): array
    {
        $sesIds = array_values(array_filter(array_map('intval', $sesIds)));
        if (!$caseIds || !$engineerIds || !$sesIds) return [];
        $out = [];
        foreach (DB::table('apply_answers')->whereIn('case_id', $caseIds)->whereIn('engineer_id', $engineerIds)->whereIn('ses_id', $sesIds)->orderBy('id')->get() as $r) {
            $out[$r->case_id.'-'.$r->engineer_id.'-'.$r->ses_id] = (json_decode((string) $r->answers, true) ?: []) + ['at' => $r->created_at, 'via' => $r->via];
        }
        return $out;
    }

    // 複数の組の新しい1件を、まとめて読む。$pairs＝[[case_id, engineer_id], …]。戻り：["case-eng" => 答え]
    public static function latestMany(array $caseIds, array $engineerIds, ?int $sesId): array
    {
        if (!$caseIds || !$engineerIds) return [];
        $rows = DB::table('apply_answers')->whereIn('case_id', $caseIds)->whereIn('engineer_id', $engineerIds)
            ->when($sesId !== null, fn ($q) => $q->where('ses_id', $sesId))->orderBy('id')->get();
        $out = [];
        foreach ($rows as $r) $out[$r->case_id.'-'.$r->engineer_id] = (json_decode((string) $r->answers, true) ?: []) + ['at' => $r->created_at, 'via' => $r->via]; // 新しい行が後で上書き
        return $out;
    }
}
