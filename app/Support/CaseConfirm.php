<?php

namespace App\Support;

// 「エンジニアに確認」の行の印と文（v0.38.3。マッチングのルール M019）。
// 案件の必須・尚可のうち、エンジニアのスキル登録に該当する項目が無いものは、合否・点数に使わず「エンジニアに確認」に入れる。
// そのときの行は、頭に印（［必須］・［尚可］）を付けて confirm_items に入れる。印の無い行は今までの M011 の行。
// 印の文字はここの定数だけで扱う（ほかで直書きしない）。
class CaseConfirm
{
    // v0.50.0（M026）：必須を①②③に分ける印。印の定義はここの1か所だけ（段階2以降もここを使う）
    //   ①＝「必須」と書かれていて、言葉で拾えたもの（スキル登録に項目が無いもの）
    //   ②＝「必須」と書かれているが、言葉では拾えない文
    //   ③＝「必須」とは書かれていないが、本文から必須と読めるもの（REQ3AI は手元の AI が拾ったもの）
    const REQ = '［必須］'; // 前の版の印。①として読む（新しくは付けない）
    const REQ1 = '［必須①］';
    const REQ2 = '［必須②］';
    const REQ3 = '［必須③］';
    const REQ3AI = '［必須③AI］';
    const PREF = '［尚可］';

    // 必須の区分（pattern() の戻り）
    const P1 = '1';
    const P2 = '2';
    const P3 = '3';

    const NOTE = '※不明箇所に関してはSES・担当者へお問い合わせください。';
    const CHECK_HEAD = "以下の項目も必須になっています。\nご確認の上、項目にチェックが抜けていた場合は追加をお願いします。";
    const OTHER_HEAD ='次の点についても、ご確認ください。';

    // 印を付ける。$side は req か pref。$pattern は必須の区分（'1'・'2'・'3'・'3ai'。省くと①）
    public static function mark(string $side, string $name, ?string $pattern = null): string
    {
        if ($side !== 'req') return self::PREF.$name;
        $head = match (strtolower((string) $pattern)) { self::P2 => self::REQ2, self::P3 => self::REQ3, '3ai' => self::REQ3AI, default => self::REQ1 };
        return $head.$name;
    }

    // 印の見つけ方（v0.38.3 L4）：前の空白（全角も）と、半角の [必須]・[尚可] にも寛容にする。v0.50.0：［必須①］［必須②］［必須③］［必須③AI］も読む
    const MARK_RE = '/^[\s　]*[\[［][\s　]*(必須|尚可)[\s　]*(③AI|[①②③])?[\s　]*[\]］][\s　]*/u';

    // 必須の行の区分：'1'・'2'・'3'（必須でない行・印なしは null）。古い［必須］は①
    public static function pattern(string $line): ?string
    {
        if (!preg_match(self::MARK_RE, $line, $m) || $m[1] !== '必須') return null;
        return match ($m[2] ?? '') { '②' => self::P2, '③', '③AI' => self::P3, default => self::P1 };
    }

    // 手元の AI が拾った③の行か
    public static function isAi(string $line): bool
    {
        return preg_match(self::MARK_RE, $line, $m) === 1 && ($m[2] ?? '') === '③AI';
    }

    // 印を外した名前
    public static function plain(string $line): string
    {
        $line = trim($line);
        return trim((string) (preg_replace(self::MARK_RE, '', $line, 1) ?? $line));
    }

    // 行の印：req・pref・null（印なし）
    public static function side(string $line): ?string
    {
        if (!preg_match(self::MARK_RE, $line, $m)) return null;
        return $m[1] === '必須' ? 'req' : 'pref';
    }

    // どちらか項目（「PHP または AIエンジニア」）の中に、スキル登録に項目が無い技術があるとき、項目は必須（尚可）に残しつつ、その技術に添える印つきの名前（M2）
    const ALT_SUFFIX_RE = '/（「.+」のうち、スキル登録に項目が無いもの）$/u';

    public static function altName(string $name, string $item): string
    {
        return $name.'（「'.$item.'」のうち、スキル登録に項目が無いもの）';
    }

    // 添え書きを外した名前（登録の判定に使う）
    public static function baseName(string $name): string
    {
        return trim((string) (preg_replace(self::ALT_SUFFIX_RE, '', $name) ?? $name));
    }

    // 添え書きの中の、どちらか項目（「PHP または AIエンジニア」）。添え書きが無ければ null
    public static function altItem(string $name): ?string
    {
        return preg_match('/（「(.+)」のうち、スキル登録に項目が無いもの）$/u', $name, $m) ? $m[1] : null;
    }

    // 必須・尚可の欄（$cols＝両方の項目名）と食い違う印つきの行を外す（M019）：
    // ・欄に同じ名前が戻っている印つきの行　・どちらか項目の添え書きの行で、その項目が欄から消えたもの
    public static function prune(array $lines, array $cols): array
    {
        $in = array_flip(array_map('strval', $cols));
        $out = [];
        foreach ($lines as $l) {
            if (self::side((string) $l) !== null) {
                $name = self::plain((string) $l);
                $item = self::altItem($name);
                if ($item !== null ? !isset($in[$item]) : isset($in[$name])) continue;
            }
            $out[] = $l;
        }
        return $out;
    }

    public static function hasAltNote(string $name): bool
    {
        return preg_match(self::ALT_SUFFIX_RE, $name) === 1;
    }

    // 案内の本文に {必須の確認}（M020 の節）の差し込みが無いとき、足す：「■ご確認ください」「■尚可」「■あなたに合う点」のうち、あるいちばん前の節の前。無ければ本文の最後（返事のリンクは、送るときに後ろに付く）
    public static function withSlot(string $text): string
    {
        if (str_contains($text, '{必須の確認}')) return $text;
        // v0.40.0 並びは 必須 → 必須の確認 → ご確認ください → 尚可 → あなたに合う点。ご確認ください・尚可の節があれば、その前に入れる
        foreach (['■ご確認ください', '■あればアピール', '■尚可', '■あなたに合う点'] as $head) {
            if (preg_match('/^'.preg_quote($head, '/').'/mu', $text)) return preg_replace('/^('.preg_quote($head, '/').')/mu', "{必須の確認}\n\n\$1", $text, 1) ?? $text;
        }
        return rtrim($text)."\n\n{必須の確認}";
    }

    // 行の並び（配列か改行つなぎの文）を、['req' => [名前…], 'pref' => [名前…], 'other' => [文…]] に分ける。
    // 空行は捨てる。印を外した名前で重ならないようにし、必須にある名前は尚可から外す
    public static function parse($lines): array
    {
        if (!is_array($lines)) $lines = preg_split('/\R/u', (string) $lines);
        $out = ['req' => [], 'pref' => [], 'other' => []];
        foreach ($lines as $l) {
            $l = trim((string) $l);
            if ($l === '') continue;
            $side = self::side($l);
            $name = self::plain($l);
            if ($name === '') continue;
            if ($side === null) { if (!in_array($name, $out['other'], true)) $out['other'][] = $name; continue; }
            if (!in_array($name, $out[$side], true)) $out[$side][] = $name;
        }
        $out['pref'] = array_values(array_filter($out['pref'], fn ($n) => !in_array($n, $out['req'], true)));
        return $out;
    }

    // 行の並びを、必須の区分ごとに分ける：['r1' => [①の名前…], 'r2' => [②の文…], 'r3' => [③の文…], 'r3ai' => [③のうち AI が拾った文…], 'pref' => [尚可…], 'other' => [印なし…]]。
    // 空行は捨て、同じ区分の中で同じ名前は1つにする（印を外した名前で比べる）。r3ai は r3 にも入る
    public static function parseGroups($lines): array
    {
        if (!is_array($lines)) $lines = preg_split('/\R/u', (string) $lines);
        $out = ['r1' => [], 'r2' => [], 'r3' => [], 'r3ai' => [], 'pref' => [], 'other' => []];
        foreach ($lines as $l) {
            $l = trim((string) $l);
            if ($l === '') continue;
            $name = self::plain($l);
            if ($name === '') continue;
            $key = match (self::pattern($l)) {
                self::P1 => 'r1', self::P2 => 'r2', self::P3 => 'r3',
                default => self::side($l) === 'pref' ? 'pref' : 'other',
            };
            if (in_array($name, $out[$key], true)) continue;
            $out[$key][] = $name;
            if ($key === 'r3' && self::isAi($l)) $out['r3ai'][] = $name;
        }
        return $out;
    }

    // 「エンジニアに確認」の節の、見出しの次から「・」までの行（返事が必須の一文は含めない）。
    // 並び：M019 の必須 → M019 の尚可 → ※（M019 があるとき1回）→ M011 の項目。
    // M011 だけのときは、今までどおり「・項目」だけ。$lines は印つきを含む行。$code は案件 ID（空なら「今回の案件では」）
    public static function textLines(array $lines, ?string $code): array
    {
        // v0.50.0（M026）M019 の決まった文は、スキル登録に項目が無い①と尚可だけ。②③は小見出しの下に並べる（決まった文は付けない。②③は登録の話ではないため）
        $g = self::parseGroups($lines);
        $p = ['req' => $g['r1'], 'pref' => array_values(array_diff($g['pref'], $g['r1'], $g['r2'], $g['r3'])), 'other' => $g['other']];
        $out = [];
        $label = $code ? "今回の案件{$code} では" : '今回の案件では';
        $block = function (string $side, string $word) use (&$out, $p, $label) {
            if (!$p[$side]) return;
            // 尚可は任意。拾えなかった文も入るので、M019 の決まった文は付けない（v0.51.0 レビュー L2。M022・M023）
            $out[] = $side === 'pref'
                ? "{$label}尚可項目として以下も挙がっています。お持ちの場合はアピールしてください（任意）。"
                : "{$label}{$word}項目として以下が設定されていますが、スキル登録項目に該当する項目が無かったため、ご確認の上応募のご判断をお願いいたします。";
            foreach ($p[$side] as $n) $out[] = '・'.$n;
        };
        $block('req', '必須');
        foreach ([[CaseReqs::MAIL_H2, $g['r2']], [CaseReqs::MAIL_H3, $g['r3']]] as [$head, $names]) {
            if (!$names) continue;
            $out[] = $head;
            foreach ($names as $n) $out[] = '・'.$n;
        }
        $block('pref', '尚可');
        if ($p['req'] || $p['pref'] || $g['r2'] || $g['r3']) {
            $out[] = self::NOTE;
            if ($p['other']) $out[] = self::OTHER_HEAD;
        }
        foreach ($p['other'] as $n) $out[] = '・'.$n;
        return $out;
    }

    // 必須のチェック漏れの確認の節（v0.38.3。マッチングのルール M020）。その人がマッチしなかった必須の項目を示し、スキル表のチェック漏れなら足してもらう。
    // 「エンジニアに確認」（返事が必須の節）とは別の節で、返事は必須にしない。$names が空（全部マッチ）なら ''。$url はスキル登録の画面
    // $confirmLines：案件の「エンジニアに確認」の行。印つきの行（M019）と同じ名前は、重ねて出さない
    public static function requiredCheck(array $names, ?string $url, array $confirmLines = []): string
    {
        $skip = array_map(fn ($l) => self::plain((string) $l), $confirmLines);
        $out = [];
        foreach ($names as $n) {
            $n = trim((string) $n);
            if ($n !== '' && !in_array($n, $out, true) && !in_array($n, $skip, true)) $out[] = $n;
        }
        if (!$out) return '';
        return self::CHECK_HEAD."\n".implode("\n", array_map(fn ($n) => '・'.$n, $out)).($url ? "\nスキル登録の画面：".$url : '');
    }

    // 今の行に、足す行を後ろに足す。印を外した名前で重ならない。
    // 同じ名前の印なしの行が今あれば、印つきの行に置き換える（必須だったことが伝わるように。M019 L1）。戻り値は行の配列
    public static function mergeLines(array $now, array $add): array
    {
        $out = array_values(array_filter(array_map(fn ($x) => trim((string) $x), $now), fn ($x) => $x !== ''));
        $at = [];
        foreach ($out as $i => $l) $at[self::plain($l)] ??= $i;
        foreach ($add as $l) {
            $l = trim((string) $l);
            if ($l === '') continue;
            $name = self::plain($l);
            if (isset($at[$name])) {
                if (self::side($out[$at[$name]]) === null && self::side($l) !== null) $out[$at[$name]] = $l;
                continue;
            }
            $out[] = $l;
            $at[$name] = count($out) - 1;
        }
        return $out;
    }
}
