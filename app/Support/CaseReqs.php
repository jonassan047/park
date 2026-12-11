<?php

namespace App\Support;

use App\Services\CaseSearch;

// 案件の必須を①②③に分けて、尚可と並べて出すための材料（v0.50.0。マッチングのルール M026）。
// 印（［必須①］など）の定義は CaseConfirm の1か所。ここは「案件・控えの行 → 区分ごとの並び」と、決まった見出しの文だけを持つ。
// 案件票・メール・応募の答えは、どれもここを通して小見出しに分ける（段階2以降も同じ）。
class CaseReqs
{
    // 小見出しの文（案件票。メールの小見出しは段階2で足す）
    const H1 = '① 必須と書かれたスキル';
    const H2 = '② 必須と書かれた条件';
    const H3 = '③ 本文から読み取った必須';
    const HPREF = '尚可';
    const NONE = 'なし';
    const AI_WAIT = '（AI の読み取りを待っています）';
    const BY3 = '①が無いため、③の技術で判定しています';
    const AI_TAG = '〔AI〕';
    const NO_REG = '（スキル登録に項目が無いもの：下の「ご確認ください」へ）';
    // 案内メール・応募の返事の小見出し（PLAN 6章）
    const MAIL_H2 = '【②必須と書かれている条件】';
    const MAIL_H3 = '【③本文から読み取った必須の条件】（発注者が求めていると読める点です。当てはまるかをお答えください）';

    // v0.51.0 応募の答え・精査・応募内容の見出し（「必須① X」「必須② X」「必須③ X」「尚可 X」）。〔AI〕は他の企業に出さないので、③は AI かどうかで変えない
    const ANS1 = '必須①';
    const ANS2 = '必須②';
    const ANS3 = '必須③';
    const ANS_PREF = '尚可';
    const ANS_OTHER = '確認';
    // 検索の条件の欄（エンジニアに確認）の小見出し
    const COND_R1X = '① 必須と書かれたスキル（スキル登録に項目が無いもの）';
    const COND_PREF = '尚可（スキル登録に項目が無いものと文）';
    const COND_OTHER = 'その他の確認';

    // 答えの見出しの頭：行の印から決める（印なしは「確認」）
    public static function answerLabel(string $line): string
    {
        return match (CaseConfirm::pattern($line)) {
            CaseConfirm::P1 => self::ANS1, CaseConfirm::P2 => self::ANS2, CaseConfirm::P3 => self::ANS3,
            default => CaseConfirm::side($line) === 'pref' ? self::ANS_PREF : self::ANS_OTHER,
        };
    }

    // 並べる順（①②③・尚可・その他）
    public static function answerOrder(string $line): int
    {
        return match (self::answerLabel($line)) { self::ANS1 => 1, self::ANS2 => 2, self::ANS3 => 3, self::ANS_PREF => 4, default => 5 };
    }

    // 「エンジニアに確認」の行（印つき）を、必須の区分ごとに分ける。キー（行の位置）は残す：['1' => [位置 => 行…], '2' => …, '3' => …]
    // 応募のフォームの回答欄の名前（confirm_ans[位置]）を変えないために、位置を保つ
    public static function askGroups(array $lines): array
    {
        $out = [CaseConfirm::P1 => [], CaseConfirm::P2 => [], CaseConfirm::P3 => []];
        foreach ($lines as $i => $l) {
            $p = CaseConfirm::pattern((string) $l);
            if ($p !== null) $out[$p][$i] = $l;
        }
        return $out;
    }

    // 応募の答えの確認事項（['item' => 印つきの行, 'answer' => …]）を、①②③・尚可の順に並べる（同じ区分の中は、もとの順）
    public static function sortAnswers(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => self::answerOrder((string) ($a['item'] ?? '')) <=> self::answerOrder((string) ($b['item'] ?? '')));
        return $rows;
    }

    // 検索の条件の「エンジニアに確認」の項目（['name' => 印つきの行, …]）を、小見出しごとに分ける。空の区分は出さない。
    // 戻り：[['head' => 見出し, 'items' => [項目…]], …]。項目のキー（鍵）は変えない
    public static function condSections(array $items): array
    {
        $buckets = ['r1' => [], 'r2' => [], 'r3' => [], 'pref' => [], 'other' => []];
        foreach ($items as $it) {
            $name = (string) ($it['name'] ?? '');
            $key = match (CaseConfirm::pattern($name)) {
                CaseConfirm::P1 => 'r1', CaseConfirm::P2 => 'r2', CaseConfirm::P3 => 'r3',
                default => CaseConfirm::side($name) === 'pref' ? 'pref' : 'other',
            };
            $buckets[$key][] = $it;
        }
        $heads = ['r1' => self::COND_R1X, 'r2' => self::H2, 'r3' => self::H3, 'pref' => self::COND_PREF, 'other' => self::COND_OTHER];
        $out = [];
        foreach ($heads as $k => $head) if ($buckets[$k]) $out[] = ['head' => $head, 'items' => $buckets[$k]];
        return $out;
    }

    // 案件の行から、区分ごとの並びを作る。
    //   r1＝①（スキル登録に項目があるスキルと業務）、r1x＝①のうちスキル登録に項目が無いもの（エンジニアに確認）、r2＝②の文、r3＝③の文、r3ai＝③のうち AI が拾った文（r3 にも入る）、
    //   pref＝尚可（スキルと業務）、prefText＝尚可のうち登録に項目が無いものと文（［尚可］）、other＝印なしの確認（尚可と同じ扱い。M024）
    public static function groups(object $c): array
    {
        $g = CaseConfirm::parseGroups($c->confirm_items ?? '');
        return self::build(
            array_merge(skill_items($c->required_skills ?? null), CaseExp::split($c->required_exp ?? null)),
            array_merge(skill_items($c->preferred_skills ?? null), CaseExp::split($c->preferred_exp ?? null)),
            $g
        );
    }

    // 行だけ（送ったメールの控えなど）から。スキルと業務の列が無いので、r1・pref は空
    public static function groupsOfLines($lines): array
    {
        return self::build([], [], CaseConfirm::parseGroups($lines));
    }

    private static function build(array $req, array $pref, array $g): array
    {
        $r1 = array_values(array_unique($req));
        $r1x = array_values(array_diff($g['r1'], $r1));
        $prefAll = array_values(array_unique($pref));
        $prefText = array_values(array_diff(array_unique(array_merge($g['pref'], $g['other'])), $r1, $r1x, $prefAll));
        return [
            'r1' => $r1, 'r1x' => $r1x, 'r2' => $g['r2'], 'r3' => $g['r3'], 'r3ai' => $g['r3ai'],
            'pref' => array_values(array_diff($prefAll, $r1, $r1x)), 'prefText' => $prefText,
            'other' => array_values(array_diff($g['other'], $r1, $r1x)),
        ];
    }

    // 案件票の編集の欄に入れる中身（1行に1項目）。['r1' => ①の欄, 'r2' => ②の欄, 'r3' => ③の欄, 'r3ai' => ③のうち AI の行, 'pref' => 尚可の欄, 'other' => その他の確認の欄]
    // どちらか項目の添え書きの行（登録に無い技術。項目から作り直される）は欄に出さない
    public static function formValues(object $c): array
    {
        $g = CaseConfirm::parseGroups($c->confirm_items ?? '');
        $noAlt = fn (array $names) => array_values(array_filter($names, fn ($n) => !CaseConfirm::hasAltNote($n)));
        return [
            'r1' => array_values(array_unique(array_merge(skill_items($c->required_skills ?? null), $noAlt($g['r1'])))),
            'r2' => $g['r2'], 'r3' => $g['r3'], 'r3ai' => $g['r3ai'],
            'pref' => array_values(array_unique(array_merge(skill_items($c->preferred_skills ?? null), $noAlt($g['pref'])))),
            'other' => $g['other'],
        ];
    }

    // 案件票の編集の欄（①・②・③・尚可・その他）から、「エンジニアに確認」の行を組み立てる（①と尚可の欄は、保存のとき CaseKeywords で言葉に分ける）。
    // 前からある③の行は印（③／③AI）をそのまま。新しく書いた文は［必須③］。③の欄から消えた文は、外した文（req3_dropped）に足す
    // 戻り値：['confirm' => 行をつないだ文（無ければ null）, 'dropped' => 外した③の文（無ければ null）]
    public static function fromForm(array $d, ?object $old): array
    {
        $oldLines = CaseKeywords::lines($old->confirm_items ?? '');
        $old3 = [];
        foreach ($oldLines as $l) if (CaseConfirm::pattern($l) === CaseConfirm::P3) $old3[(string) CaseConfirm::plain($l)] = $l;
        $out = CaseKeywords::lines($d['confirm_items'] ?? '');
        foreach (CaseKeywords::lines($d['req2_items'] ?? '') as $t) {
            $n = CaseConfirm::plain($t);
            if ($n !== '') $out[] = CaseConfirm::mark('req', $n, CaseConfirm::P2);
        }
        $kept = [];
        foreach (CaseKeywords::lines($d['req3_items'] ?? '') as $t) {
            $n = (string) CaseConfirm::plain($t);
            if ($n === '' || isset($kept[$n])) continue;
            $kept[$n] = true;
            $out[] = $old3[$n] ?? CaseConfirm::mark('req', $n, CaseConfirm::P3);
        }
        $dropped = CaseKeywords::lines($old->req3_dropped ?? '');
        foreach (array_keys($old3) as $n) if (!isset($kept[(string) $n])) $dropped[] = (string) $n;
        $dropped = array_values(array_filter(array_unique($dropped), fn ($n) => !isset($kept[(string) $n])));
        return ['confirm' => $out ? implode("\n", $out) : null, 'dropped' => $dropped ? implode("\n", $dropped) : null];
    }

    // ---------- v0.52.0 上位調整・先方への提案：1人のエンジニアの、①②③・尚可への対応 ----------
    const PROP_HEAD = '■必須条件への対応';
    const PROP_H1 = '【①必須と書かれたスキル】';
    const PROP_H2 = '【②必須と書かれた条件】';
    const PROP_H3 = '【③本文から読み取った必須の条件】';
    const PROP_PREF = '■アピール（尚可）';
    const NO_ANS = '（回答はまだありません）';
    const REG_OK = 'スキル登録あり';
    const NO_REG_REASON = '（スキル登録にありません。本人に確認してください）';

    // 案件の必須・尚可の項目に、そのエンジニアが合うか（スキル登録と経験の照合）。$idx＝Matcher::skillIndex、$exp＝SkillChecks::expMany の1人分。戻り：['req' => [行…], 'pref' => [行…]]（行は CaseSearch::judge と同じ）
    public static function fit(object $c, array $idx, array $exp): array
    {
        $items = ['req' => [], 'pref' => []];
        foreach (['req' => ['required_skills', 'required_exp'], 'pref' => ['preferred_skills', 'preferred_exp']] as $side => [$skillCol, $expCol]) {
            foreach (skill_items($c->$skillCol ?? null) as $n) $items[$side][] = ['name' => $n, 'kind' => 'skill'];
            foreach (CaseExp::split($c->$expCol ?? null) as $n) $items[$side][] = ['name' => $n, 'kind' => 'exp'];
        }
        $j = CaseSearch::judge($items, $idx, $exp);
        return ['req' => $j['req'], 'pref' => $j['pref']];
    }

    // 1人の応募の答え（apply_answers の1件。無ければ null）を、①②③・尚可に並べる。名前（エンジニアの氏名）は入らない。〔AI〕の印も出さない。
    // 戻り：['r1' => [[項目, 文]…], 'r2' => …, 'r3' => …, 'pref' => [[項目, 文]…], 'appeal' => アピールの文]。文が空のものは「まだ答えがない」こと
    public static function answerRows(object $c, array $fit, ?array $a): array
    {
        $g = self::groups($c);
        $said = [];
        foreach ($a['confirm'] ?? [] as $r) $said[CaseConfirm::plain((string) ($r['item'] ?? ''))] = trim((string) ($r['answer'] ?? ''));
        $reasons = [];
        foreach ($a['required'] ?? [] as $r) $reasons[(string) ($r['name'] ?? '')] = trim((string) ($r['reason'] ?? ''));
        $out = ['r1' => [], 'r2' => [], 'r3' => [], 'pref' => [], 'appeal' => trim((string) ($a['appeal'] ?? ''))];
        $usedSaid = [];
        $usedReason = [];
        // ①：スキル登録に項目があるものは、合うか。合わなかったものは本人の理由（無ければ、案内の時点では聞いていないので別の文）。登録に項目が無いものは本人の回答
        foreach ($fit['req'] as $row) {
            if ($row['hit']) $text = $row['label'] !== '' ? self::REG_OK.'（'.$row['label'].'）' : self::REG_OK;
            else {
                $usedReason[$row['name']] = true;
                $text = ($reasons[$row['name']] ?? '') !== '' ? $reasons[$row['name']] : self::NO_REG_REASON;
            }
            $out['r1'][] = [$row['name'], $text];
        }
        foreach (['r1' => $g['r1x'], 'r2' => $g['r2'], 'r3' => $g['r3']] as $k => $names) {
            foreach ($names as $n) {
                $usedSaid[$n] = true;
                $out[$k][] = [$n, $said[$n] ?? ''];
            }
        }
        // 尚可：合うものと、答えがあった文（尚可は任意なので、答えの無い文は出さない）
        foreach ($fit['pref'] as $row) if ($row['hit']) $out['pref'][] = [$row['name'], $row['label'] !== '' ? self::REG_OK.'（'.$row['label'].'）' : self::REG_OK];
        foreach ($g['prefText'] as $n) {
            $usedSaid[$n] = true;
            if (($said[$n] ?? '') !== '') $out['pref'][] = [$n, $said[$n]];
        }
        // 案件の文を直したあと・区分が変わったあとでも、答えを消さない：今の行に合わなかった答えは、答えの印の区分の下に足す
        foreach ($a['required'] ?? [] as $r) {
            $n = (string) ($r['name'] ?? '');
            if ($n !== '' && !isset($usedReason[$n]) && !isset($usedSaid[$n]) && trim((string) ($r['reason'] ?? '')) !== '') $out['r1'][] = [$n, trim((string) $r['reason'])];
        }
        foreach ($a['confirm'] ?? [] as $r) {
            $item = (string) ($r['item'] ?? '');
            $n = CaseConfirm::plain($item);
            $ans = trim((string) ($r['answer'] ?? ''));
            if ($n === '' || isset($usedSaid[$n]) || $ans === '') continue;
            $usedSaid[$n] = true;
            $k = match (CaseConfirm::pattern($item)) { CaseConfirm::P1 => 'r1', CaseConfirm::P2 => 'r2', CaseConfirm::P3 => 'r3', default => 'pref' };
            $out[$k][] = [$n, $ans];
        }
        return $out;
    }

    // 答えの並びに、中身があるか
    public static function hasRows(array $rows): bool
    {
        return $rows['r1'] || $rows['r2'] || $rows['r3'] || $rows['pref'] || $rows['appeal'] !== '';
    }

    // 先方への提案メール・上位調整の「この案件向けの要約」の文。中身が無ければ空。氏名・会社名を伏せるのは呼ぶ側（ProviderReply::reqBlock）
    // $scrub があれば、本人の答え（理由・回答・アピール）だけにかける（項目名＝案件の文は変えない）
    public static function proposalText(array $rows, ?callable $scrub = null): string
    {
        $s = fn (string $t) => $scrub && $t !== '' ? $scrub($t) : $t;
        $out = [];
        $req = [];
        foreach ([[self::PROP_H1, 'r1'], [self::PROP_H2, 'r2'], [self::PROP_H3, 'r3']] as [$head, $k]) {
            if (!$rows[$k]) continue;
            $req[] = $head;
            foreach ($rows[$k] as [$name, $text]) $req[] = '・'.$name.'：'.($text !== '' ? $s($text) : self::NO_ANS);
        }
        if ($req) $out[] = self::PROP_HEAD."\n".implode("\n", $req);
        $pref = [];
        foreach ($rows['pref'] as [$name, $text]) $pref[] = '・'.$name.'：'.$s($text);
        if ($rows['appeal'] !== '') $pref[] = '・'.str_replace("\n", "\n　", $s($rows['appeal']));
        if ($pref) $out[] = self::PROP_PREF."\n".implode("\n", $pref);
        return implode("\n\n", $out);
    }

    // 1行で見る所の件数の文：「必須 ①3・②2・③4／尚可 5」
    public static function summary(array $g): string
    {
        return '必須 ①'.(count($g['r1']) + count($g['r1x'])).'・②'.count($g['r2']).'・③'.count($g['r3']).'／尚可 '.(count($g['pref']) + count($g['prefText']));
    }

    // ①が無く、③の技術で判定しているか（案件票の注記用）。取り込みでは、必須と書かれた行が無いとき、③の文の登録済みの技術が必須の欄に入る（CaseParser::finishSkills）。
    // 保存のあとは見分ける印が無いので、「登録に無い①・必須の業務が無く、元の必須の文から技術が拾えず、必須の技術がすべて③の文から拾える」ときにそう見なす（②があってもよい。どちらか項目は中のどれかが③にあればよい）
    public static function judgedBy3(object $c, array $g): bool
    {
        if (!$g['r3'] || $g['r1x']) return false;
        $req = skill_items($c->required_skills ?? null);
        if (!$req || CaseExp::split($c->required_exp ?? null)) return false;
        $names = function (array $lines) {
            $out = [];
            foreach ($lines as $s) foreach (CaseKeywords::line((string) $s)['skills'] as $sk) foreach (CaseKeywords::alternatives($sk) as $a) $out[norm_skill($a)] = true;
            return $out;
        };
        $fromThree = $names($g['r3']);
        $fromLines = $names(CaseKeywords::lines($c->required_lines ?? null)); // 元の必須の文から①が拾えているなら、③の技術判定ではない
        foreach ($req as $item) {
            $any = false;
            foreach (CaseKeywords::alternatives($item) as $a) {
                if (isset($fromLines[norm_skill($a)])) return false;
                if (isset($fromThree[norm_skill($a)])) $any = true;
            }
            if (!$any) return false;
        }
        return true;
    }
}
