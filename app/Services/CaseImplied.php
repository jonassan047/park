<?php

namespace App\Services;

use App\Services\Notifier as N;
use App\Support\CaseConfirm;
use App\Support\CaseKeywords;
use Illuminate\Support\Facades\DB;

// 案件の本文から、「必須と書かれていないが、発注者が求めている条件」を手元の AI に拾わせる（v0.53.0。マッチングのルール M026 の③）。
// 規則の③（CaseParser::implied）の取りこぼしを、AI で補う。足すだけで、消さない。判定には使わない（②③と同じく「エンジニアに確認」）。
// 案件の情報を外部のサービスには送らない（手元の AI だけ）。
class CaseImplied
{
    const KIND = 'case_implied';
    const MAX_TEXT = CaseAi::MAX_TEXT; // これより長い本文は AI に回さない
    const MAX_ADD = 20;                // 1回に足す行の上限

    const PROMPT = <<<'TXT'
次の文章は、IT エンジニアの案件の募集メールの一部です。
「必須」とは書かれていないが、発注者が応募する人に必ず求めていると読める条件を、本文の言葉のまま抜き出してください。

決まり：
- 本文に書いてある文を、そのまま使う。言い換えたり、足したりしない。
- 1つの条件を1つの項目にする。
- 単価・場所・期間・面談・国籍・年齢などの契約の条件、人柄などの一般論は入れない。
- 該当が無ければ空の配列にする。

次の JSON だけを返してください。
{"implied": ["…", "…"]}
TXT;

    // 手元の AI に渡す文（必須・尚可の節に入らなかった行の文。必須と書いてある文・打ち消しの文は規則のほうで読むので渡さない）
    public static function sentences(string $raw): array
    {
        return array_values(array_filter(CaseParser::impliedSentences($raw),
            fn ($s) => !preg_match(CaseParser::MUST_WORD, $s) && !preg_match(CaseParser::NEGATE, $s)));
    }

    // 仕事を入れられない理由（入れられるなら null）
    public static function blocked(object $case): ?string
    {
        if ((string) config('services.park_ai.token') === '') return 'AI はまだつながっていません。';
        $raw = trim((string) $case->raw_text);
        if ($raw === '') return '本文が無い案件は、AI に読み取ってもらえません。';
        if (mb_strlen($raw) > self::MAX_TEXT) return '本文が長いので AI に回していません。';
        if (!self::sentences($raw)) return '読み取る文がありません。';
        return null;
    }

    // $replace：登録・保存のとき true（順番待ち・できあがり済みの前の仕事を捨てて入れ直す）。false のときは、順番待ち・作業中があれば入れない
    public static function queue(int $caseId, $actor, bool $replace = false): ?int
    {
        $c = DB::table('cases')->find($caseId);
        if (!$c) return null;
        $open = fn () => DB::table('ai_jobs')->where('ref_type', 'case')->where('ref_id', $caseId)->where('kind', self::KIND);
        if (!$replace && (self::blocked($c) || $open()->whereIn('status', ['queued', 'running'])->exists())) return null;
        foreach ($open()->whereIn('status', $replace ? ['queued', 'done'] : ['done'])->get(['id']) as $old) {
            DB::table('ai_jobs')->where('id', $old->id)->update(['status' => 'dropped']);
        }
        if (self::blocked($c)) return null;
        $raw = (string) $c->raw_text;
        $user = implode("\n", self::sentences($raw));
        return AiJobs::queueImplied($caseId, [
            'prompt' => self::PROMPT."\n\n募集メール：\n".$user,
            'system' => self::PROMPT,
            'user' => $user,
            'options' => ['temperature' => 0],
            'text_hash' => sha1($raw),
        ], $actor);
    }

    // 比べるための形：空白・印・句読点を消し、全角半角・大文字小文字をそろえる
    private static function norm(string $s): string
    {
        $s = mb_strtolower(mb_convert_kana($s, 'asKV'));
        return preg_replace('/[\s　・●○◯〇－\-\*＊①-⑳、。,.，．：:]+/u', '', $s) ?? $s;
    }

    // AI の文のうち、③に足してよい文だけにする。
    // ・本文に無い言い方は捨てる（本文の行に近ければ、本文の言い方に直す）
    // ・金額・精算・社名・URL・メール・商流の文は、技術名だけにする（振られた企業・エンジニアに見えるため）
    // ・すでに ①②③・尚可にある文、人が外した③（req3_dropped）は足さない
    public static function pick(array $lines, object $case): array
    {
        $raw = (string) $case->raw_text;
        $have = [];
        foreach (preg_split('/\R/u', (string) $case->confirm_items) as $l) if (trim($l) !== '') $have[self::norm(CaseConfirm::plain($l))] = true;
        foreach ([$case->required_lines ?? null, $case->preferred_lines ?? null, $case->req3_dropped ?? null] as $col) {
            foreach (preg_split('/\R/u', (string) $col) as $l) if (trim($l) !== '') $have[self::norm(CaseConfirm::plain($l))] = true;
        }
        $haveSkills = array_flip(array_map('norm_skill', array_merge(skill_items($case->required_skills), skill_items($case->preferred_skills))));
        $names = CaseParser::companyWords($case);
        $out = [];
        foreach (CaseAi::restore($lines, $raw) as $row) {
            if ($row['mark'] === 'missing') continue;
            $s = trim((string) $row['text']);
            if ($s === '' || preg_match(CaseParser::MUST_WORD, $s) || preg_match(CaseParser::NEGATE, $s)) continue; // 「必須」と書いてある文は①②のほうで読む
            if (CaseParser::sensitive($s, $case, $names)) {
                $r = CaseKeywords::line($s);
                $skills = $r['new'] === null ? array_values(array_filter($r['skills'], fn ($k) => !isset($haveSkills[norm_skill($k)]))) : [];
                if (!$skills) continue;
                $s = implode('、', $skills);
            }
            $n = self::norm($s);
            if ($n === '' || isset($have[$n])) continue;
            $have[$n] = true;
            $out[] = $s;
            if (count($out) >= self::MAX_ADD) break;
        }
        return $out;
    }

    // 結果が届いたとき（AiJobs::finish が done にしたあとに呼ぶ）
    public static function settle(int $jobId): void
    {
        $j = DB::table('ai_jobs')->find($jobId);
        if (!$j || $j->status !== 'done') return;
        $by = $j->created_by ? (int) $j->created_by : null;
        $set = fn (string $status) => DB::table('ai_jobs')->where('id', $jobId)->update(['status' => $status]);
        $c = DB::table('cases')->find($j->ref_id);
        $in = json_decode((string) $j->input, true) ?: [];
        // 案件が無い・本文が変わった・提案メールを送った・募集を終えた：入れない
        if (!$c || sha1((string) $c->raw_text) !== ($in['text_hash'] ?? '') || CaseAi::sent($c) || !in_array($c->status, ['open', 'draft'], true)) { $set('dropped'); return; }
        $items = AiJobs::items($j);
        $add = $items ? self::pick($items['implied'], $c) : [];
        if (!$add) { $set('dropped'); N::audit($by, 'ai-implied-none', "#$jobId {$c->title}"); return; }
        $now = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $c->confirm_items)), fn ($x) => $x !== ''));
        $marks = array_map(fn ($s) => CaseConfirm::mark('req', $s, '3ai'), $add);
        $merged = CaseConfirm::mergeLines($now, $marks);
        DB::table('cases')->where('id', $c->id)->update(['confirm_items' => implode("\n", $merged), 'updated_at' => now_str()]);
        $set('applied');
        N::audit($by, 'ai-implied-add', "#$jobId {$c->title} ".count($add).'件');
        if ($c->registered_by) {
            N::notify((int) $c->registered_by, 'AI が本文から必須を '.count($add).' 件足しました：'.$c->title.Ids::tag($c->code ?? null),
                '「必須③」の欄に、手元の AI が本文から読み取った条件を足しました。案件の画面で確かめ、違うものは外してください。', "/cases/{$c->id}#reqs", false, 'case');
        }
    }
}
