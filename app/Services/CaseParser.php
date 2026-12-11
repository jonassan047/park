<?php

namespace App\Services;

// 案件メールの本文から、案件票の項目を抜き出す（このPCの中だけで処理する。外部サービスには送らない）
class CaseParser
{
    const LABELS = [
        'title' => ['案件名', '件名', '案件', 'タイトル', 'PJ名', 'プロジェクト'],
        'price' => ['単価', '金額', '報酬', '予算', '月額'],
        'location' => ['場所', '勤務地', '最寄', '作業場所', '就業場所'],
        'start_date' => ['開始', '開始時期', '期間開始', '参画時期', '入場'],
        'period' => ['期間', '契約期間'],
        'required_skills' => ['必須', '必須スキル', '必須要件', 'MUST'],
        'preferred_skills' => ['尚可', '歓迎', '尚可スキル', '歓迎スキル', 'WANT', 'BETTER'],
        'interviews_count' => ['面談', '面談回数'],
        'headcount' => ['人数', '募集人数', '募集'],
        'description' => ['概要', '内容', '業務内容', '作業内容', '詳細'],
        'conditions' => ['備考', 'その他', '条件', '精算'],
    ];

    // 箇条書きの印（・ - * ● ○ ①〜⑳ と、(1)・（1）・1) の番号）。「４．単価」のような数字＋「．」は印にしない
    const BULLET = '/^(?:[・\-\*●○◯〇－]|[①-⑳]|[\(（]?\d+[\)）])\s*/u';
    // 必須・尚可を表す言葉（「必　須」のように間に空白があってもよい）
    const KIND = '必\s*須|尚\s*可|歓\s*迎|推\s*奨|MUST|WANT|BETTER';
    // 見出しの前の飾り
    const DECOR = '(?:<<|<|■|□|【|▼|\[|⇒|◆|◇|\()';

    private static function clean(string $l): string
    {
        return trim(preg_replace('/^[\s・●■◆◇□○\-\*＊【\[]+/u', '', $l));
    }

    // 前後の空白を消す（全角空白でも文字が壊れないよう trim() は使わない）
    private static function t(string $s): string
    {
        return preg_replace('/^[\s　]+|[\s　]+$/u', '', $s) ?? $s;
    }

    // 行頭の空白の数（子項目の深さを見る）
    private static function indentOf(string $raw): int
    {
        preg_match('/^[ \t　]*/u', $raw, $m);
        return mb_strlen($m[0]);
    }

    // 必須・尚可の見出しか調べる。見出しなら ['kind', 'body'（同じ行の本文）, 'bulleted']、違えば null
    private static function headingKind(string $l): ?array
    {
        if (preg_match(self::BULLET, $l)) return null; // 印で始まる行は見出しにしない
        $h = mb_convert_kana($l, 'as'); // 見出しの判定だけ半角にそろえる（1文字ずつの置き換えなので、位置は元の文と同じ）
        // 本体の無い見出し（◆スキル：・■スキル■・【スキル】・スキル要件：）は必須
        if (preg_match('/^(?<pre>'.self::DECOR.'*)\s*(?:スキル要件|スキル)\s*[\)\]】>■◆]*\s*(?<colon>[:：]?)\s*$/u', $h, $g) && ($g['pre'] !== '' || $g['colon'] !== '')) {
            return ['kind' => 'required', 'body' => '', 'bulleted' => false];
        }
        $re = '/^(?<pre>'.self::DECOR.'*)\s*(?:スキル要件|スキル)?\s*[\(\[]?\s*(?<kind>'.self::KIND.')\s*(?:スキル|要件|条件)?\s*(?:[・\/／]\s*経験)?(?<post>.*)$/iu';
        if (!preg_match($re, $h, $m, PREG_OFFSET_CAPTURE)) return null;
        $post = $m['post'][0];
        preg_match('/^(?<decor>[\)\]】>〕■◆□◇▼\s]*)(?<colon>[:：]?)\s*(?<body>.*)$/us', $post, $d, PREG_OFFSET_CAPTURE);
        $hasDecor = preg_replace('/\s+/u', '', $d['decor'][0]) !== '';
        $off = mb_strlen(substr($h, 0, $m['post'][1])) + mb_strlen(substr($post, 0, $d['body'][1]));
        $body = self::t(mb_substr($l, $off));
        // 「必須経験のある方は…」のような、ふつうの文の書き出しは見出しにしない
        if ($m['pre'][0] === '' && !$hasDecor && $d['colon'][0] === '' && $body !== '') return null;
        $bulleted = false;
        if (preg_match(self::BULLET, $body)) {
            $bulleted = true;
            $body = self::t(preg_replace(self::BULLET, '', $body, 1));
        } elseif (preg_match('/^[\(（※]/u', $body)) {
            if (str_starts_with($body, '※')) $note = $body; // 見出しと同じ行の「※…」は項目にしないが、捨てない（節の外の文として③の対象にする）
            $body = ''; // 「（いずれか）」「※…」のような注意書きは項目にしない
        }
        $k = strtoupper(preg_replace('/\s+/u', '', $m['kind'][0]));
        return ['kind' => in_array($k, ['必須', 'MUST'], true) ? 'required' : 'preferred', 'body' => $body, 'bulleted' => $bulleted, 'note' => $note ?? null];
    }

    // 「【概要】」のように、必須・尚可以外の見出しか（見出しのすぐ下の小見出しと見分ける）
    private static function isOtherLabel(string $inner): bool
    {
        $s = mb_convert_kana($inner, 'as');
        foreach (self::LABELS as $field => $labels) {
            if ($field === 'required_skills' || $field === 'preferred_skills') continue;
            foreach ($labels as $lb) if (str_starts_with($s, $lb)) return true;
        }
        return false;
    }

    // 次の見出しや項目名（単価： など）が来て、節が終わるか
    private static function endsSection(string $l, string $h, bool $marked): bool
    {
        if (preg_match('/^(?:■|【|◆|<<|▼)/u', $h)) return true;
        if (preg_match('/^\d+\.(?!\d)/', $h)) return true; // 「4．」のような番号の見出し
        // 8字以内の項目名＋コロン（ただし、コロンの左が技術マスタの名前なら、項目の文なので節を終えない）
        if (!$marked && preg_match('/^([^\s:]{1,8})\s*:/u', $h, $m) && !\App\Support\SkillCatalog::find($m[1])) return true;
        return false;
    }

    // 節の中の「1. Java」のような番号の項目か。そうなら印を外した文を返す（違えば null）。
    // 「４．単価」のように後ろが案件の項目名なら、番号の見出し（節の終わり）なので null
    private static function numberedItem(string $l, string $h): ?string
    {
        if (!preg_match('/^\d+\.\s*/', $h, $m)) return null;
        $rest = self::t(mb_substr($l, mb_strlen($m[0])));
        if ($rest === '' || self::isOtherLabel($rest)) return null;
        return $rest;
    }

    // 必須・尚可の行（読み方は parse と同じ。AI に渡す「規則の結果」もこれ）
    public static function ruleLines(string $text): array
    {
        $sec = self::sections($text);
        if (!$sec['required'] && !$sec['preferred']) {
            $b = self::oldBuckets(explode("\n", str_replace("\r", '', $text)));
            $sec = ['required' => $b['required_skills'] ?? [], 'preferred' => $b['preferred_skills'] ?? []];
        }
        // v0.50.0 見出しの外でも「必須」と書いてある文は、必須の行に入れる（M026）
        $sec['required'] = self::withMust($sec['required'], $text);
        return $sec;
    }

    // 比べるための形（空白を消し、全角半角・大文字小文字をそろえる）
    private static function normSentence($s): string
    {
        return mb_strtolower(mb_convert_kana(preg_replace('/\s+/u', '', (string) $s) ?? '', 'as'));
    }

    // 必須の行に、見出しの外で「必須」と書いてある文を足す（すでにある行と同じ文のときだけ足さない。含むだけでは捨てない）
    private static function withMust(array $req, string $text): array
    {
        $have = array_flip(array_map([self::class, 'normSentence'], $req));
        foreach (self::mustOutside($text) as $s) {
            if (isset($have[self::normSentence($s)])) continue;
            $req[] = $s;
            $have[self::normSentence($s)] = true;
        }
        return $req;
    }

    // ---------- v0.50.0 必須を①②③に分ける（マッチングのルール M026）----------
    // 「必須」と書いてある言葉（見出しの外の行にあるとき）
    const MUST_WORD = '/必須|\bMUST\b|マスト/u';
    // ③（本文から読み取る必須）の手がかり b：求める言い方
    const IMPLY_CUE = '/できる方|できること|書ける方|経験者|経験のある方|お持ちの方|が必要|必要です|が前提|前提とし|求めます|求む|限定|のみ|不可欠|(?<![概重主首摘需不])要(?![件約])|いただける方/u';
    // 必須・③の対象にしない文（国籍などの契約の条件）。行ではなく、文の単位で見る
    const EXCLUDE_WORD = '/国籍|年齢|外国籍|所属|再委託|個人事業主/u';
    const EXCLUDE_LABEL = ['title', 'price', 'location', 'start_date', 'period', 'interviews_count', 'headcount'];
    const EXCLUDE_EXTRA = ['精算', '締め切り', '締切', '応募期限'];
    // 「必須ではありません」「不問」のような打ち消し
    const NEGATE = '/必須(?:では|じゃ|ありません|としません|とはしません|なし|無し)|不問|必須とは(?:言えません|いえません)/u';
    // 「必須項目は以下」のような前置き
    const PREFACE = '/(?:必須|MUST)[^。]{0,8}?(?:は|を|が|も)?\s*(?:以下|下記)|(?:以下|下記)[^。]{0,8}(?:です|となります|の通り|のとおり)$|[：:]$/u';
    // 金額・精算・商流の言葉（案件の外に出せない。出すのは技術名だけ）
    const SENSITIVE = '/\d[\d,.]*\s*万?円|万円|単価|金額|精算|報酬|月額|\d+(?:\.\d+)?\s*[hH](?![a-zA-Z])|\d+\s*時間|商流|エンド直|元請|[一二三四]次請|プライム|URL|https?:\/\/|[\w.+-]+@[\w-]+\.[\w.-]+|株式会社|\(株\)|（株）|㈱|有限会社/u';

    // この行は、必須・③の対象にしない（案件名・単価などの項目の行）か。項目名が完全に一致し、すぐあとに「】」「：」が続くときだけ（「【案件概要】」「■募集背景：」は外さない）
    private static function isExcluded(string $l): bool
    {
        $labels = self::EXCLUDE_EXTRA;
        foreach (self::EXCLUDE_LABEL as $f) $labels = array_merge($labels, self::LABELS[$f]);
        $s = mb_convert_kana($l, 'as');
        foreach ($labels as $lb) {
            if (preg_match('/^[\s・●■◆◇□○\-\*＊【\[<＜]*'.preg_quote($lb, '/').'\s*(?:[】\]>＞]|[：:])/iu', $s)) return true;
        }
        return false;
    }

    // この文は、契約の条件（国籍・年齢など）か
    private static function isContract(string $s): bool
    {
        return preg_match(self::EXCLUDE_WORD, $s) === 1;
    }

    // 「必須」と書いてある文か（打ち消し「必須ではありません」・前置き「必須項目は以下」は除く）
    private static function mustWorded(string $s): bool
    {
        return preg_match(self::MUST_WORD, $s) === 1 && !preg_match(self::NEGATE, $s) && !self::isPreface($s) && mb_strlen($s) >= 4;
    }

    // 「必須項目は以下」のような前置きだけの文か。技術の言葉を含む文・長い文は前置きにしない（「Java経験必須、以下の環境」を捨てない。M026・M019）
    private static function isPreface(string $s): bool
    {
        if (!preg_match(self::PREFACE, $s)) return false;
        if (mb_strlen($s) > 20) return false;
        $r = \App\Support\CaseKeywords::line($s);
        return empty($r['skills']) && $r['new'] === null;
    }

    // この文は、案件の外（振られた企業・エンジニア）に出せない中身（金額・精算・社名・URL・メール・商流）を含むか。$case は元請けの伏せ字を見るため
    public static function sensitive(string $s, ?object $case = null, ?array $names = null): bool
    {
        if (preg_match(self::SENSITIVE, $s)) return true;
        foreach ($names ?? self::companyWords($case) as $w) if ($w !== '' && mb_stripos($s, $w) !== false) return true;
        return false;
    }

    // 行を、文（「。」と改行で区切る。箇条書きの印と、頭の項目名を外したもの）に分ける。対象外の行は捨てる
    private static function sentencesOf(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $l = self::t((string) $l);
            if ($l === '' || self::isExcluded($l)) continue;
            $l = self::t(preg_replace(self::BULLET, '', $l, 1) ?? $l);
            $l = self::t(preg_replace('/^[■◆□◇▼●○\s　]+/u', '', $l) ?? $l);
            // 頭の項目名：【概要】…（括弧）と、「概要：」のような既知の項目名
            if (preg_match('/^[■◆□\s]*[【\[]([^】\]]{1,12})[】\]]\s*(.*)$/us', $l, $m)) $l = self::t($m[2]);
            elseif (preg_match('/^([^\s：:]{1,8})[：:]\s*(.*)$/us', $l, $m) && self::isOtherLabel($m[1])) $l = self::t($m[2]);
            foreach (preg_split('/。|\R/u', $l) as $s) {
                $s = self::t((string) $s);
                if ($s === '' || self::isContract($s) || in_array($s, $out, true)) continue; // 国籍・年齢などの契約の条件の文は、文の単位で外す
                $out[] = $s;
            }
        }
        return $out;
    }

    // 見出しの外にある行のうち、「必須」「MUST」と書いてある文（①か②に入れる）。「必須ではありません」「不問」「必須項目は以下」は入れない
    public static function mustOutside(string $text): array
    {
        $out = [];
        foreach (self::sentencesOf(self::outsideLines($text)) as $s) {
            if (self::mustWorded($s)) $out[] = $s;
        }
        return $out;
    }

    // ③：本文から、「必須」とは書かれていないが、発注者が必須と考えていると読める文を、規則で拾う（3-3）。
    // $haveLines＝すでに必須（①②）・尚可に入れた文、$haveSkills＝①・尚可にある技術の名前、$dropped＝人が外した③の文、$case＝企業名を除くための案件（無くてよい）。戻り値は文の配列
    public static function implied(string $text, array $haveLines = [], array $haveSkills = [], array $dropped = [], ?object $case = null): array
    {
        $skip = array_flip(array_map([self::class, 'normSentence'], array_merge($haveLines, $dropped)));
        $haveN = array_flip(array_map('norm_skill', $haveSkills));
        $names = self::companyWords($case);
        $out = [];
        foreach (self::sentencesOf(self::outsideLines($text)) as $s) {
            if (isset($skip[self::normSentence($s)])) continue;
            if (preg_match(self::MUST_WORD, $s) || preg_match(self::NEGATE, $s)) continue; // 「必須」と書いてある文は①②のほうで読む。打ち消しの文（不問など）は入れない
            $r = \App\Support\CaseKeywords::line($s);
            $skills = $r['new'] === null ? $r['skills'] : []; // 英数字1語の「新しい技術」は、文の手がかりにしない
            $newTech = false; // a. 技術マスタの言葉があり、①にも尚可にも無い
            $newNames = [];
            foreach ($skills as $sk) {
                foreach (\App\Support\CaseKeywords::alternatives($sk) as $a) if (!isset($haveN[norm_skill($a)])) { $newTech = true; $newNames[$sk] = $sk; break; }
            }
            // 金額・精算・社名・URL・メール・商流の文は、そのまま出さない（振られた企業・エンジニアに見えるため）。中の技術名だけを③に残す
            if (self::sensitive($s, $case, $names)) {
                if (!$newNames) continue;
                $s = implode('、', array_values($newNames));
                if (isset($skip[self::normSentence($s)])) continue;
                $skip[self::normSentence($s)] = true;
                $out[] = $s;
                continue;
            }
            $cue = preg_match(self::IMPLY_CUE, $s) === 1; // b. 求める言い方
            if (!$newTech && !$cue) continue;
            if (mb_strlen($s) < 10 && !$skills) continue;
            $skip[self::normSentence($s)] = true;
            $out[] = $s;
        }
        return $out;
    }

    // ③を手元の AI に拾わせるときの材料：必須・尚可の節に入らなかった行の文（v0.53.0。3-3 の対象の文。契約の条件の文は外してある）
    public static function impliedSentences(string $text): array
    {
        return self::sentencesOf(self::outsideLines($text));
    }

    // ③に入れない企業名の言葉（案件の元請けの伏せ字・プロバイダーの名前）。振られた企業とエンジニアに企業名が見えないようにする
    public static function companyWords(?object $case): array
    {
        $w = [];
        if ($case && !empty($case->client_label)) $w[] = (string) $case->client_label;
        try {
            foreach (\Illuminate\Support\Facades\DB::table('providers')->pluck('name') as $n) if (mb_strlen((string) $n) >= 2) $w[] = (string) $n;
        } catch (\Throwable $e) {
        }
        return $w;
    }

    // 本文から、必須・尚可の項目を読む（規則。手元の AI も使わず、すぐ返す）
    public static function sections(string $text): array
    {
        $r = self::readSections($text);
        return ['required' => $r['required'], 'preferred' => $r['preferred']];
    }

    // 必須・尚可の節に入らなかった行（v0.50.0。③＝本文から読み取る必須の元）。箇条書きの印などは付いたまま
    public static function outsideLines(string $text): array
    {
        return self::readSections($text)['outside'];
    }

    // sections の本体。['required' => […], 'preferred' => […], 'outside' => 節に入らなかった行]
    private static function readSections(string $text): array
    {
        $out = ['required' => [], 'preferred' => []];
        $outside = [];     // 必須・尚可の節に入らなかった行
        $cur = null;       // いま読んでいる節（required／preferred）
        $n = 0;            // その節で読んだ項目の数
        $bulleted = false; // 箇条書きの節か
        $base = null;      // 最初の箇条書きの深さ
        $gap = false;      // 直前に空行があったか
        $lastNum = false;  // 直前の項目が「1. Java」のような番号の項目だったか
        foreach (explode("\n", str_replace("\r", '', $text)) as $raw) {
            $l = self::t($raw);
            if ($l === '') { $gap = true; continue; }
            if (preg_match('/^[\*＊=＝━─\-－_＿]{3,}/u', $l)) { $cur = null; continue; } // 区切り線
            $hd = self::headingKind($l);
            if ($hd) {
                $cur = $hd['kind']; $n = 0; $gap = false; $bulleted = $hd['bulleted']; $base = null; $lastNum = false;
                if ($hd['body'] !== '') { $out[$cur][] = $hd['body']; $n = 1; if ($bulleted) $base = self::indentOf($raw); }
                if (!empty($hd['note'])) $outside[] = $hd['note'];
                continue;
            }
            if ($cur === null) { $outside[] = $l; continue; }
            $h = mb_convert_kana($l, 'as');
            $indent = self::indentOf($raw);
            $marked = preg_match(self::BULLET, $l) === 1;
            // 見出しのすぐ下の小見出し（【テクニカルスキル】）は読み飛ばす
            if ($n === 0 && preg_match('/^【([^】]{1,15})】$/u', $l, $s)) {
                if (self::isOtherLabel($s[1])) $cur = null;
                continue;
            }
            // 深く下げた「-」の子項目と、「※」の補足は、前の項目に付ける
            if ($n > 0 && $base !== null && $indent > $base && preg_match('/^-\s*(.*)$/u', $l, $c)) {
                $out[$cur][array_key_last($out[$cur])] .= ' '.self::t($c[1]); $gap = false; continue;
            }
            if (str_starts_with($l, '※')) {
                // v0.50.0 「※金融業界の経験必須」のように「必須」と書いてある補足は、前の項目にくっつけず、別の必須の行にする（M026）
                if (self::mustWorded($l) && !self::isExcluded($l) && !self::isContract($l)) { $out['required'][] = self::t(mb_substr($l, 1)); $gap = false; continue; }
                if ($n > 0) $out[$cur][array_key_last($out[$cur])] .= ' '.$l;
                else $outside[] = $l; // 節の1行目の「※…」も捨てない（節の外の文として③の対象にする）
                $gap = false; continue;
            }
            // 「・必須：Java」「・尚可：Spring」のように、印を外すと見出しになる行は、その種類の節に切り替える
            if ($marked && ($hd = self::headingKind(self::t(preg_replace(self::BULLET, '', $l, 1))))) {
                $cur = $hd['kind']; $n = 0; $gap = false; $bulleted = $hd['bulleted']; $base = null; $lastNum = false;
                if ($hd['body'] !== '') { $out[$cur][] = $hd['body']; $n = 1; if ($bulleted) $base = $indent; }
                continue;
            }
            // 項目をまだ読んでいない、または前も番号の項目なら、「1. Java」は番号の項目として読む
            $num = ($n === 0 || $lastNum) ? self::numberedItem($l, $h) : null;
            if ($num !== null) $marked = true;
            if ($gap && $n > 0 && !$marked) { $cur = null; $gap = false; $outside[] = $l; continue; } // 空行のあとの印の無い行は、節の外
            if ($num === null && self::endsSection($l, $h, $marked)) { $cur = null; $outside[] = $l; continue; }
            $gap = false;
            $txt = $num ?? self::t(preg_replace(self::BULLET, '', $l, 1));
            if ($txt === '') continue;
            $lastNum = $num !== null;
            if ($marked) { $bulleted = true; $base ??= $indent; $out[$cur][] = $txt; $n++; }
            elseif ($bulleted && $n > 0) $out[$cur][array_key_last($out[$cur])] .= ' '.$txt; // 前の項目の続き
            else { $out[$cur][] = $txt; $n++; }
        }
        // 必須の節の中で「（尚可）」「（歓迎）」と書いてある行は、尚可へ移す
        $req = [];
        foreach ($out['required'] as $it) {
            if (preg_match('/[\(（]\s*(?:尚可|歓迎)\s*[\)）]/u', $it)) {
                $it = self::t(preg_replace('/[\(（]\s*(?:尚可|歓迎)\s*[\)）]/u', '', $it));
                if ($it !== '') $out['preferred'][] = $it;
            } else $req[] = $it;
        }
        $out['required'] = $req;
        $out['outside'] = $outside;
        return $out;
    }

    // 必須・尚可の行から、業務の拾い出しと本文の技術の追加をして、案件票の項目にそろえる（規則も AI の結果も同じ手順）
    // $dropped：人が外した③の文（また足さない）。v0.50.0（M026）：本文の技術を尚可には足さない。必須に書かれていない技術・求める言い方の文は③（「エンジニアに確認」に［必須③］で入れる）
    // $case：元請けの伏せ字などを見るための案件（無くてよい。取り込みの前は無い）
    public static function finishSkills(array $req, array $pref, string $text, array $dropped = [], ?object $case = null): array
    {
        // 見出しの外でも「必須」と書いてある文は、必須の行に足す（重なる行は split が1つにする）
        $req = self::withMust($req, $text);
        // 必須・尚可の各行から、技術マスタの言葉と業務を拾う。拾えない文は「エンジニアに確認」へ（v0.14.0。拾い出しは CaseKeywords。M026：必須の文は②、尚可の文は［尚可］の印つき）
        $k = \App\Support\CaseKeywords::split($req, $pref);
        $reqList = $k['required_skills'];
        $prefList = $k['preferred_skills'];
        // 本文全体から見つかる技術（取り込みの案内の表示用。必須・尚可には足さない）
        $detected = \App\Support\SkillCatalog::detect($text);
        // ③：本文から読み取る必須。必須・尚可に入れた文・技術と重ならないものだけ（どちらか項目の中の名前は implied が開いて比べる）
        $haveLines = array_merge($k['required_lines'], $k['preferred_lines']);
        $haveSkills = array_merge($k['required_before'], $prefList, array_map(fn ($l) => \App\Support\CaseConfirm::plain((string) $l), $k['confirm']));
        $three = self::implied($text, $haveLines, $haveSkills, $dropped, $case);
        // ②と尚可の文に、金額・精算・社名・URL・メール・商流が入っていたら外す（振られた企業・エンジニアに見えるため。中の技術はもう①・尚可の欄に拾えている）
        $names = self::companyWords($case);
        $k['confirm'] = array_values(array_filter($k['confirm'], function ($l) use ($case, $names) {
            $isText = \App\Support\CaseConfirm::pattern($l) === \App\Support\CaseConfirm::P2 || (\App\Support\CaseConfirm::side($l) === 'pref' && !\App\Support\CaseConfirm::hasAltNote(\App\Support\CaseConfirm::plain($l)));
            return !($isText && self::sensitive(\App\Support\CaseConfirm::plain($l), $case, $names));
        }));
        $threeMarks = array_map(fn ($s) => \App\Support\CaseConfirm::mark('req', $s, \App\Support\CaseConfirm::P3), $three);
        // 判定は①だけ。①が空（必須と書かれた技術・業務が無い）の案件だけ、③の文から拾える登録済みの技術を必須にする（M026。ヒットが0件にならないように）
        $reqEmpty = !$k['required_before'] && !$k['required_exp'];
        if ($reqEmpty && $three) {
            $idx = SkillChecks::formIndex();
            foreach ($three as $s) {
                foreach (\App\Support\CaseKeywords::line($s)['skills'] as $sk) {
                    if (!in_array($sk, $reqList, true) && SkillChecks::registrable($sk, $idx)) $reqList[] = $sk;
                }
            }
        }
        $confirm = \App\Support\CaseConfirm::mergeLines($k['confirm'], $threeMarks);
        return [
            'required_skills' => implode('、', $reqList),
            'preferred_skills' => implode('、', $prefList),
            'required_exp' => \App\Support\CaseExp::join($k['required_exp']),
            'preferred_exp' => \App\Support\CaseExp::join($k['preferred_exp']),
            'detected' => $detected,
            'confirm_items' => implode("\n", $confirm),
            'required_lines' => implode("\n", $k['required_lines']),
            'preferred_lines' => implode("\n", $k['preferred_lines']),
            'new_terms' => $k['new'],
        ];
    }

    // 今までの読み方：「見出し：」のあとの行を項目ごとにためる（[項目名 => 行の配列]）
    private static function oldBuckets(array $lines): array
    {
        $current = null; $buckets = [];
        foreach ($lines as $line) {
            $l = trim($line);
            if ($l === '') { $current = null; continue; }
            $matched = false;
            foreach (self::LABELS as $field => $labels) {
                foreach ($labels as $lb) {
                    $re = '/^[\s・●■◆◇□○\-\*＊【\[]*'.preg_quote($lb, '/').'[^】\]：:]{0,6}[】\]]?\s*[：:】\]]?\s*(.*)$/iu';
                    if (mb_strlen($l) < 120 && preg_match($re, $l, $m)) {
                        if ($field === 'period' && str_contains(mb_substr($l, 0, 6), '開始')) continue;
                        $current = $field; $buckets[$field] ??= [];
                        if (trim($m[1]) !== '') $buckets[$field][] = trim($m[1]);
                        $matched = true; break;
                    }
                }
                if ($matched) break;
            }
            if (!$matched && $current) $buckets[$current][] = self::clean($l);
        }
        return $buckets;
    }

    public static function parse(?string $text): array
    {
        $out = [];
        $lines = explode("\n", str_replace("\r", '', (string) $text));
        $buckets = self::oldBuckets($lines);
        foreach ($buckets as $k => $v) $out[$k] = implode(str_ends_with($k, 'skills') ? '、' : "\n", array_filter($v));
        // 必須・尚可は新しい読み方（sections）で読む。どちらも空なら、今までの読み方の結果を使う（読めていたメールを落とさない）
        $sec = self::ruleLines((string) $text);
        $fin = self::finishSkills($sec['required'], $sec['preferred'], (string) $text);
        $out = $fin + $out; // 必須・尚可・業務・本文の技術は finishSkills の結果を使う

        if (!empty($out['title'])) $out['title'] = mb_substr(str_replace(['【', '】', '[', ']'], '', explode("\n", $out['title'])[0]), 0, 80);
        else foreach ($lines as $l) if (trim($l) !== '') { $out['title'] = mb_substr(self::clean($l), 0, 80); break; }

        if (!empty($out['price'])) {
            $p = mb_convert_kana($out['price'], 'as');
            $out['price_note'] = $out['price'];
            preg_match_all('/(\d+(?:\.\d+)?)\s*万/u', $p, $m);
            $out['price'] = $m[1] ? max(array_map('floatval', $m[1])) : (preg_match('/\d{2,3}/', $p, $m2) ? (float) $m2[0] : null);
        }
        $all = mb_convert_kana((string) $text, 'as');
        // 働き方（2026-11-23 TEZZO）：「フルリモート」→リモート、「一部リモート」→一部リモート、どちらも無ければ出社（常駐）。
        // 「フルリモート不可」のように打ち消してあるものは数えない
        $ws = mb_convert_kana($all, 'KV');
        $ng = '(?!\s*[（(]?\s*(?:不可|NG|×|なし|無し))';
        if (preg_match('/(?:フルリモート|完全リモート|リモート\s*100\s*%)'.$ng.'/u', $ws)) $out['work_style'] = 'remote';
        elseif (preg_match('/(?:一部リモート|リモート併用|一部在宅)'.$ng.'/u', $ws)) $out['work_style'] = 'hybrid';
        else $out['work_style'] = 'onsite';
        if (!empty($out['interviews_count'])) $out['interviews_count'] = preg_match('/(\d)/', mb_convert_kana($out['interviews_count'], 'n'), $m) ? (int) $m[1] : 1;
        if (!empty($out['headcount'])) $out['headcount'] = preg_match('/(\d+)/', mb_convert_kana($out['headcount'], 'n'), $m) ? (int) $m[1] : 1;
        if (!empty($out['start_date'])) {
            $s = mb_convert_kana($out['start_date'], 'as');
            if (preg_match('/(20\d{2})[\/\-年](\d{1,2})/u', $s, $m)) $out['start_date'] = sprintf('%s-%02d-01', $m[1], $m[2]);
            elseif (preg_match('/(\d{1,2})\s*月/u', $s, $m)) {
                $mm = (int) $m[1]; $y = (int) date('Y');
                $out['start_date'] = sprintf('%d-%02d-01', $mm < (int) date('n') ? $y + 1 : $y, $mm);
            } elseif (preg_match('/即日|ASAP/iu', $s)) $out['start_date'] = today_str();
            else { $out['conditions'] = trim(($out['conditions'] ?? '')."\n開始：".$out['start_date']); unset($out['start_date']); }
        }
        if (preg_match('/(\d+)\s*年以上/u', $all, $m)) $out['min_years'] = (int) $m[1];
        return $out;
    }
}
