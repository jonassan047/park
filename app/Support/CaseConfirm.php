<?php

namespace App\Support;

// 「エンジニアに確認」の行の印と文（v0.38.3。マッチングのルール M019）。
// 案件の必須・尚可のうち、エンジニアのスキル登録に該当する項目が無いものは、合否・点数に使わず「エンジニアに確認」に入れる。
// そのときの行は、頭に印（［必須］・［尚可］）を付けて confirm_items に入れる。印の無い行は今までの M011 の行。
// 印の文字はここの定数だけで扱う（ほかで直書きしない）。
class CaseConfirm
{
    const REQ = '［必須］';
    const PREF = '［尚可］';

    const NOTE = '※不明箇所に関してはSES・担当者へお問い合わせください。';
    const CHECK_HEAD = "以下の項目も必須になっています。\nご確認の上、項目にチェックが抜けていた場合は追加をお願いします。";
    const OTHER_HEAD ='次の点についても、ご確認ください。';

    // 印を付ける。$side は req か pref
    public static function mark(string $side, string $name): string
    {
        return ($side === 'req' ? self::REQ : self::PREF).$name;
    }

    // 印の見つけ方（v0.38.3 L4）：前の空白（全角も）と、半角の [必須]・[尚可] にも寛容にする
    const MARK_RE = '/^[\s　]*[\[［][\s　]*(必須|尚可)[\s　]*[\]］][\s　]*/u';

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

    // 「エンジニアに確認」の節の、見出しの次から「・」までの行（返事が必須の一文は含めない）。
    // 並び：M019 の必須 → M019 の尚可 → ※（M019 があるとき1回）→ M011 の項目。
    // M011 だけのときは、今までどおり「・項目」だけ。$lines は印つきを含む行。$code は案件 ID（空なら「今回の案件では」）
    public static function textLines(array $lines, ?string $code): array
    {
        $p = self::parse($lines);
        $out = [];
        $label = $code ? "今回の案件{$code} では" : '今回の案件では';
        foreach (['req' => '必須', 'pref' => '尚可'] as $side => $word) {
            if (!$p[$side]) continue;
            $out[] = "{$label}{$word}項目として以下が設定されていますが、スキル登録項目に該当する項目が無かったため、ご確認の上応募のご判断をお願いいたします。";
            foreach ($p[$side] as $n) $out[] = '・'.$n;
        }
        if ($p['req'] || $p['pref']) {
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
