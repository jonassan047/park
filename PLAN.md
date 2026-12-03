# PLAN v0.38.2：「MySQL / PostgreSQL」のような“どちらか”の書き方を、必須・尚可の1項目にまとめる

TEZZO の依頼（2026-12-03。原文）「ここは１項目にまとめよう」。きっかけ：案件 CA-000008 の必須「・MySQL / PostgreSQL等のDB経験」（どちらか一方の意味）が、取り込みで MySQL と PostgreSQL の別々の必須2項目になり、必須の数が増えて合格の線が上がっていた。仕様（D1〜D10）は Leo が決定済み。変えないこと。版は v0.38.1 → v0.38.2。計画は park-planner、PLAN.md への書き込みは Leo（planner の席に Edit が無いため）。

- プレーヤー：
  - **PARK窓口担当者・一般担当者**：取り込み・案件の編集で、“どちらか”の書き方が「MySQL または PostgreSQL」の1項目になる。「エンジニアを検索」の必須の数が減り、どちらかに当たれば○。検索画面の「追加」で「MySQL または PostgreSQL」（「MySQL/PostgreSQL」でも同じ）と書くと1項目。
  - **管理者**：案件の画面・一覧で必須が「MySQL または PostgreSQL」と出る。技術マスタにこの語は増えない。読み直しのコマンド（D6）は Leo が動かす。
  - **エンジニア**：案件の画面・案内メール・面談の想定質問・スキルの「合わせる」の印で、どちらか項目が1項目として出て、どちらかの経験があれば足りる。
- **確認事項（グループ単位の影響）**：CA-000008 などを読み直すと、受注 SES だけでなく「紹介の依頼」を受けた他社の検索・他社のエンジニアの点数も変わる（見える範囲は変えない）。
- DB の変更なし（migrate なし）。メールの送信なし。データの削除なし（列の書き換えは D6 のコマンドだけ）。テストは架空の名前・`@example.test`。

## 0. 今の形

- `CaseKeywords::line()`：行そのものがマスタの語ならその名前。違えば `pick()`＝`scan()`（小文字・半角の文で `[名前, 始まり, 終わり]`）で別々に返す。`split()` で必須の名前を尚可から外す。`items()` は「、」で割り、「・」「/」で割った断片が全部マスタの語なら割る。
- `Matcher::hasSkill`：完全一致 → `sameSkill`（3文字以上は部分一致）→「・」「/」の断片。
- `CaseParser::finishSkills`：本文から `detect` した技術のうち必須に無いものを尚可に足す（今のままだと MySQL・PostgreSQL が尚可に足される）。
- 取り込み・保存・AI は `finishSkills` → `Workflow::saveCase` → `normalizeCaseSkills` → `keywordColumns`（`items` → `split`）。
- `park:case-keywords`：今の列を元の行とみなすので、分かれた CA-000008 は戻らない。元の行は `cases.required_lines`・`preferred_lines`。
- `case_searches.conditions`：検索画面は案件の今の値から作り直し、手で足した項目と外した印だけを `CaseSearch::key` で引き継ぐ。
- マスタ：「CI/CD」「PL/SQL」は1語。「C/C++」は無い（C は1字なので C++ だけ拾う）。「HTML/CSS」は無い。

## 1. 決定

> **レビュー後の修正（Leo、2026-12-03）**：「/」「／」は、同じ行に手がかり（等・など・いずれか・どれか・どちらか・any）があるときだけ“どちらか”（D1・A3・A4 のとおり）。下の D7・3-1・3-7・3-8・4 に「HTML/CSS は HTML または CSS」「OR_GAP」など古い書き方が残っているが、D1 が優先（実装は OR_GAP_WORD・OR_GAP_SLASH・OR_HINT）。`--or` は側（必須・尚可）ごとに判定する。
> **再レビュー後の修正（Leo、2026-12-03）**：手がかりは「/」の連なりの直後（最後の語の終わりから次の「、」「，」「,」「。」「（」「(」「)」「）」か行末まで）にあるときだけ効く（D1 の「同じ行に」より優先。実装は OR_HINT_END）。「等」は直前が漢字（同等・高等など）か直後が「級」なら手がかりにしない。`--or` は、元の行で単独の項目として拾われた名前を列に残し、まとまり済みかは中の名前の集まりで（順不同で）見る。

- **D1 まとめる条件**（レビューを受けて Leo が直した）：`line()` で拾った技術どうしの間の文字が“どちらか”の区切りだけ（前後の空白・全角空白は可）なら1項目。区切りは2種。**明示の区切り**（`OR_GAP_WORD`。いつでも“どちらか”）：`or`（大小文字を問わない）・`または`・`もしくは`・`あるいは`・`ないし`・`か`。**`/`・`／`**（`OR_GAP_SLASH`）：同じ行に“どちらか”の手がかり（`OR_HINT`：`等|など|いずれか|どれか|どちらか|のいずれ|any`）があるときだけ“どちらか”。無ければ今までどおり別々（求人票の「Java/Spring Boot」「PHP/Laravel」「React/TypeScript」は「両方」の意味が多いため）。検索画面の「追加」も同じ（「MySQL/PostgreSQL」は2項目、「MySQL または PostgreSQL」は1項目）。3つ以上続けば全部で1項目。「、」「・」「及び」「と」は今までどおり別々。
- **D2 保存の形**：中の技術をマスタの正式な名前にし、書いた順で `const OR_SEP = ' または ';` でつなぐ。同じ名前は1つにし、1つしか残らなければふつうの項目。
- **D3 判定**：中のどれか1つに当たれば当たり。返す経験は当たった中で `max(months, rank*12)` が一番大きいもの（同じなら先）。
- **D4 手入力**：検索画面の「追加」・案件の編集で「MySQL または PostgreSQL」と書けば同じ扱い。
- **D5 AI**：`finishSkills` → `split` を通るので同じ扱い。
- **D6 読み直し**：一斉には書き換えない。`park:case-keywords --or` で対象だけを出し、`--apply` のときだけ書き換える。
- **D7 マスタの1語・慣用**：マスタに1語で載っている書き方（CI/CD・PL/SQL）はその語のまま。「C/C++」は C++ の1項目（今どおり）。「HTML/CSS」は「HTML または CSS」。推薦文の `pickWithPos` は変えない。
- **D8 重なり**：必須のどちらか項目の中の技術は、尚可のふつうの項目に重ねない（`split` と `finishSkills` の両方）。
- **D9 検索の外した印**：前の検索で中の技術が全部外してあれば、どちらか項目も外したまま。1つでも外していなければオン。
- **D10 技術マスタ**：どちらか項目は `new` にせず、`SkillCatalog::ensure` に渡さない。

## 2. 受け入れ条件

| # | 条件 |
|---|---|
| A1 | 取り込みで「MySQL / PostgreSQL等のDB経験」→ 必須1項目「MySQL または PostgreSQL」。尚可に MySQL・PostgreSQL が足されない |
| A2 | 「PHP、Java」→ 2項目。「・PHP」「・Java」の2行も2項目 |
| A3 | 「Java or Python」「JavaまたはPython」「Java／Pythonのどちらか」「MySQL / PostgreSQL / Oracle のいずれか」→ 1項目。「Java／Python」「Java/Spring Boot」（手がかり無し）→ 2項目 |
| A4 | 「C/C++の開発経験」→「C++」。「CI/CD」→「CI/CD」。「HTML/CSS」→ HTML・CSS の2項目 |
| A5 | `items('MySQL または PostgreSQL、Java')` が `['MySQL または PostgreSQL', 'Java']` |
| A6 | 判定：MySQL だけ・PostgreSQL だけの人はどちらも○。両方ある人は長い方の年数。どちらも無い人は× |
| A7 | `Matcher::score` でも1項目。合う点に「必須 MySQL または PostgreSQL（…）」 |
| A8 | 検索の「追加」で「MySQL または PostgreSQL」「MySQL/PostgreSQL」→ 1項目（同じ鍵）。案件の編集で書いて保存 → 列にそのまま |
| A9 | AI の結果に「MySQL / PostgreSQL等のDB経験」があれば1項目 |
| A10 | 技術マスタに「MySQL または PostgreSQL」が足されない（取り込み・保存・読み直し・AI） |
| A11 | `park:case-keywords --or`：対象の案件ID・#id と変わる内容だけを出し、DB を変えない。`--apply` で列だけ書き換え、`audit_log` に `case-keywords-or`。手で直した案件は飛ばしてそう出す |
| A12 | 検索の条件：MySQL・PostgreSQL を両方外していれば、どちらか項目も外したまま。片方だけならオン。手で足した項目は残る |
| A13 | エンジニアの「合わせる」：MySQL・PostgreSQL の項目に必須の印。どちらかにチェックがあれば「あなたのスキルに無い必須」に出ない |
| A14 | マニュアル（ses・ses-steps・admin・admin-steps・engineer）と README に説明がある |
| A15 | 版が v0.38.2（ログイン画面・`config('park.version')`・V070SearchTest t23 を含むテスト） |

## 3. 作業手順

### 3-1 拾い出し（`app/Support/CaseKeywords.php`）
1. 定数：`const OR_SEP = ' または ';` と `const OR_GAP = '/^[\s　]*(?:\/|／|or|または|もしくは|あるいは|ないし|か)[\s　]*$/u';`。
2. `public static function alternatives(string $item): array`：`/\s*または\s*/u` で割り、空を除いて2つ以上ならその配列、違えば `[$item]`。
3. `line()`：`pick()` を、`scan()` の結果を組にまとめる private `group()` に変える。前の語の終わりから次の語の始まりまでの文字（scan と同じく小文字・半角にした文から `mb_substr`）が `OR_GAP` に合えば同じ組。組の中は重ねずに並べ、2つ以上なら `implode(OR_SEP)`。組どうしの同じものは1つ。行そのものがマスタの語のとき・新しい語のときは変えない。`pickWithPos` は変えない。
4. `split()`：必須を `alternatives` で開いた名前も、尚可のふつうの項目から外す。中の名前の集まりが同じ尚可のどちらか項目も外す。
5. `items()`：断片が「または」を含めば、「・」「/」で割らずに1項目。
6. 頭のコメントに「v0.38.2：“どちらか”の書き方は1項目（OR_SEP でつなぐ）」。

### 3-2 拾った後
1. `CaseParser::finishSkills`：`$reqN`・`$listN` を、項目を `alternatives` で開いた名前の `norm_skill` で作る（A1・D8）。
2. `Workflow::keywordColumns`・`normalizeCaseSkills`：変更なし（2回通しても同じ形になることをテストで確かめる）。

### 3-3 技術の名前として使っている所

| 場所 | 扱い |
|---|---|
| `Matcher::hasSkill` | **直す**。最初に `alternatives`。2つ以上なら1つずつ `hasSkill` を呼び、当たった中で `max((int)($s['months'] ?? 0), max(0, (int)($s['rank'] ?? -1)) * 12)` が最大のもの（同じなら先）。無ければ null |
| `Matcher::score`、`CaseSearch` の `judge`・`noteFor`・`body`・`caseLines`・`renderProper` | 変更なし（`hasSkill` 経由） |
| `CaseSearch::key` | **直す**。skill でどちらか項目なら `'skill:'.implode('|', 中の norm_skill を並べ替えたもの)` |
| `CaseSearch::conditions` | **直す**（D9） |
| `CaseSearch::skillName`・`addItems` | **直す**。`skillName`：どちらか項目なら中をマスタの正式名にしてつなぎ直す。`addItems`：マスタの語でも業務でもなく、`CaseKeywords::line($w)['skills']` が1つでそれがどちらか項目なら、その名前を使う |
| `Qa::projectsUsing` | **直す**。中のどれかに合う経歴 |
| `SkillChecks::caseMarks` | **直す**。印は中のどれかに合う項目。足りない必須は、中のどれにも本人のチェックが合わないときだけ |
| `EngineerController::sheet` | **直す**。`$want` を開いた名前で作る |
| `CaseAi`、`CaseController`、`CaseMail`、`AiJobs`、`ApplyBoard`・`CaseBoard`・`UpperBoard`・`ContractBoard`、画面 | 変更なし（比べる・表示するだけ） |
| `IntroSkills`（`pickWithPos`） | 変更なし |

最後に `grep -rn "skill_items\|required_skills\|preferred_skills\|hasSkill\|norm_skill" app resources/views` で、表に無い所が増えていないか確かめる。

### 3-4 読み直しのコマンド（`app/Console/Commands/CaseKeywords.php`）
1. signature に `{--or : 元の行に“どちらか”があり、列で別々になっている案件だけを1項目にまとめる}`。`--or` 無しの動きは変えない。
2. `--or`（`--id` と併用可）：対象は `required_lines` か `preferred_lines` が null でない案件（null は「元の行が無いので対象外：N 件」）。元の行を `line()` に通してどちらか項目を集め、同じ側の列にまだ無く、中の名前が全部ふつうの項目として並んでいれば、それらを除き、最初の名前の位置にどちらか項目を入れる。1つでも欠けていれば飛ばして「手で直されているので飛ばしました」。列以外は変えない。マスタに足さない。出力は `案件ID（#id）`、「必須：前 → 後」「尚可：前 → 後」、最後に「対象 N 件：CA-…」（案件名は出さない）。`--apply` のときだけ `required_skills`・`preferred_skills`・`updated_at` を書き、`N::audit(null, 'case-keywords-or', 案件ID)`。

### 3-5 公開版で読み直す（Leo）
1. `park-deploy.sh` で反映。
2. `php artisan park:case-keywords --or` で対象の件数と案件ID を記録し、CA-000008 が入っているか確かめる。
3. `php artisan park:case-keywords --or --apply`。
4. 確かめ：CA-000008 の必須が「MySQL または PostgreSQL」の1項目。もう一度「エンジニアを検索」を押すと一覧が作り直される。

### 3-6 版
`config/park.php` を `v0.38.2` に。`grep -rln "'v0.38.1'" tests` で出たファイルを全部 `'v0.38.2'` に（V070SearchTest の t23 の2か所を含む）。README の見出しなど経緯の文は変えない。

### 3-7 マニュアル・README
1. `ses.md`（必須・尚可の欄の説明）：「「MySQL / PostgreSQL」「Java または Python」のように、どちらか一方でよい書き方は、「MySQL または PostgreSQL」の1項目にまとめます（どちらかの経験があれば当たり）。「PHP、Java」のように「、」で並べたものは別々の項目です。」。検索の「追加」の説明に「どちらか一方でよい項目は「MySQL または PostgreSQL」と書くと1項目になります」、合格の説明に「どちらか項目は、どれか1つに当たれば当たりです」。
2. `ses-steps.md`・`admin.md`・`admin-steps.md`：同じ趣旨の短い文。
3. `engineer.md`（合わせるの説明）：「必須に「MySQL または PostgreSQL」のように書かれた項目は、どれか1つの経験があれば足ります（どちらにも印が付きます）。」
4. `README.md`：拾い出しの説明に、まとめる条件（`CaseKeywords::OR_SEP`）、マスタの1語はそのまま、判定は `Matcher::hasSkill` でどれか1つ、`park:case-keywords --or` を足す。「## デザイン」の直後に `### 必須・尚可の“どちらか”の項目（v0.38.2。2026-12-03）` の節（箇条3つ）。
5. Leo：41_Park-Project の `04_Manuals` の写しを写し直す。

### 3-8 テスト（`tests/Feature/V0382OrItemTest.php`。V0140CaseKeywordsTest と同じく `RefreshDatabase`・`$seed = true`・`SkillCatalog::sync()`）
1. `test_line_or_groups`（A1〜A4）：「MySQL / PostgreSQL等のDB経験」→ `['MySQL または PostgreSQL']`。「Java or Python」「JavaまたはPython」「Java／Python」「JavaかPython」→ `['Java または Python']`。「MySQL / PostgreSQL / Oracle のいずれか」→ 3つで1項目。「C/C++の開発経験」→ `['C++']`。「CI/CD」→ `['CI/CD']`。「HTML/CSS」→ `['HTML または CSS']`。「PHP、Java」→ 2つ。どれも `new` が null。
2. `test_items_keeps_or_item`（A5）。
3. `test_import_one_item`（A1・A10）：取り込みで `required_skills`＝「MySQL または PostgreSQL、Java」。尚可に MySQL・PostgreSQL が無い。`skill_terms` に `%または%` が無い。保存し直しても変わらない。
4. `test_judge_either`（A6・A7）。
5. `test_search_add_and_key`（A8・A12）。
6. `test_case_edit_manual`（A8）。
7. `test_ai_apply`（A9）。
8. `test_command_or`（A11）。
9. `test_eg_marks`（A13）。
10. 4つの立場：一般担当者も同じ判定。他社の担当者・管理者・エンジニアはその検索を開けない（今どおり 403）。
11. A14・A15。
12. `php artisan test` を全部流す。「/」を含む行が別々に拾われる前提の期待が落ちたら、D1 に合っていれば期待を直してコメントに「v0.38.2：どちらか項目」と書く。

## 4. 確認事項

- グループ単位：上のとおり。
- 「HTML/CSS」は方針どおり「HTML または CSS」になる。両方の意味の書き方の一覧（定数）を足す案は今回は入れない。
- 公開版への反映は常時了承の範囲（migrate なし）。`--or --apply` は 3-5 の手順で Leo が実行する。

---

# PLAN v0.38.1：エンジニアを検索の合格の線を「必須に2つ以上」に、並びを「当たった数の多い順」に

TEZZO の依頼（2026-12-03。原文）「ヒット0件ではシステムとして意味をなさないので、必須に2件以上ヒットしたものをヒット数でソートして一覧表示する形にしよう」。きっかけ：CA-000008 の「エンジニアを検索」で、必須8項目・合格線 3/4（6項目）のため対象58名が全員不合格（最高 5/8）で0件になった。仕様（下の D1〜D2）は Leo が決定済み。変えないこと。

> **Leo へ（commit の前に必ず）**：このファイルは Write で書き直したので、前の計画（v0.36.0 ほか）が外れている。commit の前に park で次を実行し、この下に戻してから commit する。
> ```
> printf '\n---\n\n' >> PLAN.md && git show HEAD:PLAN.md >> PLAN.md
> ```
> 版は v0.38.0 → v0.38.1。

- プレーヤー：
  - **PARK窓口担当者・一般担当者**（`role=ses`）：「エンジニアを選択」（`/searches/{sid}`）に並ぶ人が増え、並びが変わる。操作は変わらない。
  - **管理者**：検索は開けない（v0.11.0 から）。変わらない。マニュアルの説明だけ直す。
  - **エンジニア**：画面は変わらない。案内のメールが届く人が増えうる（担当者が選んで送ったときだけ）。
- **確認事項（グループ単位の影響）**：合格の線が下がるので、受注 SES の検索で、他社のエンジニア（「イニシャル（企業名[担当者名]）」の行）がこれまでより多く並ぶ。表示の範囲（何が見えるか）は変えない。
- DB の変更なし（migrate なし）。外部のライブラリなし。メールの送信・データの削除なし。テストは架空の名前・`@example.test`。

## 0. コードで確かめた今の形

- `app/Services/CaseSearch.php`
  - 276〜280 行 `passes(int $h, int $n)`：`$n === 0 || $h * 4 >= $n * 3`。
  - 325〜334 行 `sortRows`：`own` → `monthsSum` → `h` → `score` → `id`。
  - 349 行 `rows` が `pass = !$over && passes(h, n)`（priceOver の足切りはここ。変えない）。
- 画面 `cases/search-list.blade.php`：合格者を表に、「条件に届かなかった人：N名」を出す。変えない。
- 版：`config/park.php` の `'version' => 'v0.38.0'`。テストの多くが版の文字を確かめている（下の 3-4）。
- 変更の記録：README の「## デザイン」の直後に `### 題（v0.x.y。日付）` の節を足す形（v0.36.1 の節が見本）。

## 1. 決定（Leo）

- **D1 合格の条件**：`const MIN_REQ_HITS = 2;` を足し、`passes` を「n＝0 なら全員合格。それ以外は h >= min(MIN_REQ_HITS, n) なら合格」にする（必須1項目なら1つで合格）。尚可は足切りしない（今どおり）。希望単価の足切り（`priceOver`）はそのまま。
- **D2 並び**：`sortRows` を `own`（自社が先。表は今どおり分かれる）→ `h` 多い順 → `monthsSum` 多い順 → `score` 高い順 → `id` 小さい順にする（`h` と `monthsSum` を入れ替えるだけ）。

## 2. 受け入れ条件

| # | 条件 |
|---|---|
| A1 | 必須0項目：全員合格（希望単価の足切りは別） |
| A2 | 必須1項目：1つ当たれば合格、0なら不合格 |
| A3 | 必須2項目以上：2つ以上当たれば合格、1つ以下は不合格（例：8項目で h=5 は合格、h=1 は不合格） |
| A4 | 並びは自社→他社、それぞれ h の多い順。同じ h なら月数の合計の多い順→点数→id |
| A5 | 希望単価が案件の金額＋10万円以上の人は、h に関係なく並ばない（今どおり） |
| A6 | 他社の行の見え方（イニシャル（企業名[担当者名]）・年齢等は「—」）は変わらない |
| A7 | マニュアル（ses・ses-steps・admin・admin-steps）と README の説明が新しい条件・並びになっている |
| A8 | 版が v0.38.1（ログイン画面の表示・`config('park.version')`） |

## 3. 作業手順

### 3-1 コード（`app/Services/CaseSearch.php`）
1. クラスの定数のところに `const MIN_REQ_HITS = 2;`（コメント：必須に当たる数の下限。必須がこれより少ない案件は、その数全部。2026-12-03 TEZZO）。
2. `passes`：`return $n === 0 || $h >= min(self::MIN_REQ_HITS, $n);`。276 行のコメントを「必須のうち2つ以上（必須が1項目なら1つ）当たれば合格（必須が0項目なら全員合格）。尚可は足切りしない」に。
3. `sortRows`：`h` の比較を `monthsSum` の前に移す。325 行のコメントを「自社 → 他社。それぞれ、当たった必須の数 → 必須の技術の月数の合計 → 点数 → id の順」に。
4. ほかで `* 4 >= ` や 3/4 を前提にした所が無いことを `grep` で確かめる（調べた範囲では `passes` だけ）。

### 3-2 版
1. `config/park.php`：`'version' => 'v0.38.1'`。
2. テストの `'v0.38.0'` を全部 `'v0.38.1'` に（`tests/Feature` の RegistrationFoundationTest・SkillQuestionsTest・V0100CaseThreadTest・V0101CaseThreadPartnerTest・V0160PartnerComposeTest・V0190IntroTest・V0220ThemeTest・V0230WordsAndCeoTest・V0270ApplyBoardTest・V0280UpperBoardTest・V030RegressionTest・V0310ContractListTest・V0360EgScreensTest・V050CatalogTest・V060CaseAiTest・V070SearchTest・V080DirectMailTest・V081AffiliationTest・V090DisplayIdTest）。`app/Services/Ids.php`・マイグレーション・README 276 行の「v0.38.0 で ST- から変えた」は経緯なので変えない。

### 3-3 マニュアル・README（文は日本語のやさしい言い方で）
1. `resources/manuals/ses.md` 175 行：「必須の項目の4分の3以上（4項目なら3つ）に当たった人だけが並び」→「必須の項目のうち2つ以上（必須が1項目なら、その1つ）に当たった人だけが並び」。「それぞれ、必須の技術の経験が長い人が上です」→「それぞれ、必須に当たった数の多い人が上です（同じ数なら、必須の技術の経験が長い人が上）」。
2. `resources/manuals/ses-steps.md` 97 行：「必須の4分の3以上に当たった人が、…2つの表に並びます」→「必須の項目のうち2つ以上（必須が1項目ならその1つ）に当たった人が、…2つの表に、必須に当たった数の多い順で並びます」。
3. `resources/manuals/admin.md` 285 行：1 と同じ直し（「4分の3以上（4項目なら3つ）」と「経験の長い人が上」）。
4. `resources/manuals/admin-steps.md` 117 行：「（必須の4分の3以上に当たった人）」→「（必須の項目のうち2つ以上に当たった人。必須が1項目ならその1つ）」。
5. `README.md`：164 行の合格の決まりを `h >= min(2, n)`（`CaseSearch::MIN_REQ_HITS`）に、165 行の並びを「自社 → 他社、それぞれ h → 当たった必須の技術の経験月数の合計 → 点数 → id」に（v0.38.1 で変えた、と添える）。「## デザイン」の直後（今の v0.36.1 の節の上）に節を足す：
   `### エンジニアを検索の合格の線と並び（v0.38.1。2026-12-03）` ＋ 箇条 2 つ（合格：必須に2つ以上・1項目なら1つ・0項目なら全員。前は 3/4 で、必須の多い案件では0件になった／並び：当たった数の多い順が先、月数の合計はその次。マイグレーションなし。テストは `tests/Feature/V070SearchTest.php`）。
6. Leo：park のマニュアル・README を直したので、41_Park-Project の `04_Manuals` の写し（管理者・SES の `マニュアル.md`・`操作手順書.md`、README の写し）を写し直す。

### 3-4 テスト（`tests/Feature/V070SearchTest.php`）
1. `test_t1_pass_rule_boundaries`（111 行の表）を新しい境目に：`[0,0,true]`・`[1,0,false]`・`[1,1,true]`・`[2,1,false]`・`[2,2,true]`・`[3,1,false]`・`[3,2,true]`・`[4,1,false]`・`[4,2,true]`・`[8,1,false]`・`[8,2,true]`・`[8,5,true]`。あわせて `CS::MIN_REQ_HITS === 2` も確かめる。
2. `test_t3_order_and_months` は必須1項目なので今のまま通るはず（月数の順）。名前・コメントは変えなくてよい。
3. 新しいテスト `test_t3b_order_by_hits_first`（A4）：SES1 の案件、必須 `Java`・`SQL`・`AWS`（尚可なし）。自社 A＝3つとも短い経験（h=3、月数の合計は小）、自社 B＝Java・SQL だけ長い経験（h=2、月数の合計は A より大）、自社 C＝Java だけ（h=1）、他社 D＝3つとも（h=3）。SES1 で `CS::run` → `CS::rows` の合格の行が `[A, B, D]`（C は不合格）。B の `monthsSum` > A の `monthsSum` を確かめ、月数より h が先だとわかるようにする。技術の入れ方は t3 と同じ形（`[['Java','lang',月数]]`）。
4. 新しいテスト `test_t3c_many_required_not_empty`（A3。CA-000008 の形）：必須8項目の案件、自社の人を h=5・h=2・h=1 の3人。`/searches/{sid}` を SES1 で開き、h=5・h=2 が出て h=1 は出ない、「条件に届かなかった人：1名」、h=5 が h=2 より上（HTML の出現位置で比べる）。
5. 希望単価（A5）：今の価格の足切りのテストが通ることを確かめる（足さなくてよい。無ければ、h=3 でも希望単価が金額＋10万円の人は `pass` が false、を t3c に1行足す）。
6. 他社の見え方（A6）：今の他社の行のテスト（イニシャル（企業名[担当者名]））がそのまま通ること。
7. `php artisan test` を全部流す。3/4 を前提に「不合格」を確かめていたテスト（例：必須3項目で h=2 を不合格とみなす）が落ちたら、新しい条件に合わせて直す（期待を変えるのは条件の差の分だけ。ほかの確かめは消さない）。`V0150CaseDetailSelectTest` 197 行（n=1・h=1）・`V070SearchTest` t10（n=2・h=1 は不合格）は今のまま通るはず。

## 4. 確認事項・了承

- グループ単位：上の「確認事項」。他社のエンジニアの行が増える（見える範囲は同じ）。完了報告にも書く。
- 公開版への反映は常時了承の範囲（コードの更新・キャッシュ。migrate は無い）。メールの送信・データの削除は無い。

---

# PLAN v0.36.0：エンジニアの画面（ホームの実績・「案件」の応募／問合／見送の画面・「上位調整」）

TEZZO の依頼（2026-12-01。原文）「EG権限／ホーム ⇒実績を掲載する／届いた案件⇒タイトルは「案件」だけでよい　開くの前に、応募・問合・見送ボタンを設置　⇒それぞれに画面が必要　⇒問い合わせは履歴が残るように／応募・面談⇒「上位調整」に変更　SES画面と連動し、面談予定などを表示」。解釈と決定は Leo（下の D1〜D3）。

> **Leo へ（commit の前に必ず）**：このファイルは Write で書き直したので、前の計画（v0.35.0 ほか）が外れている。commit の前に park で次を実行し、この下に戻してから commit する。
> ```
> printf '\n---\n\n' >> PLAN.md && git show HEAD:PLAN.md >> PLAN.md
> ```
> 版は v0.35.1 → v0.36.0。

- プレーヤー：
  - **エンジニア**（`role=eg`）：この版で変わるのはエンジニアの画面だけ（ホーム・`/eg/offers`・`/eg/applications`、新しい 3 つの画面）。
  - **PARK窓口担当者・一般担当者**（`role=ses`）：画面は変わらない。上位調整一覧・応募の画面・面談の画面で記録したもの（面談依頼・日程・結果・契約）が、そのままエンジニアの「上位調整」に出る（連動。新しい操作は無い）。エンジニアの「問合」は今の「案件のやり取り」（`case_threads`）なので、今までどおり `/threads`・案件の画面・知らせで受ける。
  - **管理者**：変わらない（やり取りは読むだけ、のまま）。
  - **兼任の人**：エンジニアの立場で入ったときだけ新しい画面。担当者・管理者の立場では変わらない（`ActingRole` のまま）。
- **他社に見える・動く変更は無い**。エンジニアに見せるものは、今のエンジニア向け画面（`/cases/{id}`・`/applications/{id}`・`/interviews/{id}`・`/contracts/{id}`）で見せている範囲を超えない。
- DB の変更なし（migrate なし）。外部のライブラリなし。メールの一斉送信・データの削除なし。テストは架空の名前・`@example.test`。

## 0. コードで確かめた今の形

- メニュー：`layouts/app.blade.php` 28〜35 行の `'eg'`（「届いた案件」`/eg/offers`、「応募・面談」`/eg/applications`）。帯：181 行の `$bands`（`'/eg/offers' => '案件情報'`、`'/eg/applications' => '選考・応募情報'`）。戻る先：54 行（`/cases`・`/applications`・`/interviews`・`/contracts` → eg の一覧）。
- `EgController::home`：`eg/home.blade.php`。実績（契約）の欄は無い（`$contract` は「配属後のひとこと」用の稼働中 1 件だけ）。
- `EgController::offers`：`case_offers` × `cases`。列は ID・案件・相性・合う点・金額（`price_text`）・開始・状態・やり取り（未読／あり → `/cases/{id}#thread`）・［開く］。
- `EgController::applications`：本人の応募を全部（状態つき）、次の面談の日時。［開く］→ `/applications/{id}`。
- 応募：`cases/show.blade.php` 89〜95 行（確認の 3 つのチェック＋気になること）→ POST `/cases/{id}/apply`（`CaseController::apply`。3 つ全部か「気になること」が要る。中身の判定は `Workflow::apply`：募集中・退会／停止／仮登録でない・本人確認済み・応募済みでない）。成功で `/applications/{id}`、失敗で `/cases/{id}`。
- 見送り：同 96〜99 行（理由の選択 6 つ）→ POST `/cases/{id}/decline`（`CaseController::decline`、`role:eg`）。**サーバー側の確かめが無い**（下の D2-6）。
- やり取り：`partials/case-thread`（`$threads`・`$e`・`$why`・`$action`、中で `$c` を使う）。投稿は POST `/cases/{id}/threads/{eid}`（`CaseThreadController::store`。エンジニアは成功・失敗とも `/cases/{id}#thread` へ戻る）。書けるかは `CaseThread::canPost`（書けないときも履歴は読める）。既読は `CaseThread::markRead`。
- `Perms::caseView`（エンジニア）：案内（`case_offers`）か応募がある案件だけ。
- 上位調整：`UpperBoard::page`（SES 用。プロバイダーへの問合せ `provider_mails` と受信 `Inbound` を記録に混ぜる）と `partials/upper-sheet`（SES 用のリンク・氏名・プロバイダーへの問合せ履歴）。記録の作り方は `UpperBoard::records`（private）、`ivKind`・`candText`（public）。
- エンジニアが今見ている範囲：`/interviews/{id}` はタイトル・候補・形式・主旨（`request_note`）・日時・場所・結果・感想（`feedback`）を全員に出している。`/contracts/{id}` は期間・状態（と金額）。
- 実績：`ContractBoard::rows($sesId, $state, $engineerId)`（`k.*` を読む。金額の列も読むので、画面で出さないこと）。

## 1. 決定（Leo）

- **D1 ホームに「実績」**：本人の契約（今の所属・前の所属の全社分、契約中・終了とも）。金額・プロバイダー名・ほかの人の情報は出さない。0 件は「まだありません。」。
- **D2 「案件」**（`/eg/offers`）：
  1. メニュー名・ページの題・帯を全部「案件」。
  2. 各行の［開く］の前に［応募］［問合］［見送］。それぞれ専用の画面：`GET /eg/offers/{case}/apply`・`/question`・`/decline`。
  3. 応募：今の確認チェックつきのフォーム（同じ POST `/cases/{id}/apply`）。見送：理由の選択（同じ POST `/cases/{id}/decline`）。問合：今の `case_threads` の履歴と投稿（同じ POST `/cases/{id}/threads/{eid}`。新しい表は作らない）。
  4. できない状態はボタンを無効の見た目にし、理由を `title` に出す。直接 URL で開いたら、画面にフォームの代わりに理由を出す（200）。POST はサーバーで弾く。問合は書けないときも履歴は読める。
  5. 自分に案内（`case_offers`）が無い案件は、3 つの画面とも 404。
  6. `CaseController::decline` の穴を塞ぐ（案内が無い・応募済み・見送り済み・募集終了・理由が選択肢に無い）。
  7. 送ったあとの戻り先：新しい画面から送ったときは新しい画面（の流れ）へ、案件の画面から送ったときは今のまま（`from=offers` の印。値は決め打ちで照合し、任意の URL へは戻さない）。
  8. 今の案件の画面（`/cases/{id}`）のフォーム・やり取りは今のまま動くこと。
- **D3 「上位調整」**（`/eg/applications`。URL は変えない）：
  1. メニュー名・題・帯を「上位調整」。
  2. SES の上位調整一覧と同じ記録（面談依頼の候補・主旨、面談の日時と場所、結果と感想、契約）を本人分だけ。書類通過の前の応募も含め、本人の応募は全部出す（状態つき）。
  3. プロバイダーへの問合せ・受信メール（`provider_mails`・`inbound`）は絶対に出さない。金額も出さない。
  4. 面談の各項目は `/interviews/{id}` で今エンジニアに出している範囲だけ。SES が記録すれば、そのまま出る（同じ `interviews`・`contracts` を読む）。
  5. ほかの画面の、エンジニア向けの「応募・面談」の文も直す。

## 2. 仮定（Leo の判断で変えてよい）

- U1 実績の列：**契約 ID（`<x-code>`）｜案件（`<x-code>`＋案件名。`/cases/{id}` へのリンクは、`Perms::caseView` が通る＝応募がある、ので付けてよい）｜業務開始日｜今契約（始）（`Workflow::termStart`）｜今契約（至）｜状態（`badge('contractStatus')`）｜［開く］（`/contracts/{id}`）**。所属の企業の列は出さない。並びは契約中が先、そのあと新しい順（`start_date` 降順）。場所はホームの「あなたに届いた案件」の上（左の列の先頭）。
- U2 3 つの画面の上に、同じ案件の要約カード：`id_title(案件ID, 案件名)` を題に、金額（`CaseMail::priceFor($c, $eid)`）・開始・働き方／場所・相性（`Matcher::score`）と［案件の詳細を開く］。ページの題は「応募：CA-…　案件名」「問合：…」「見送：…」（`id_title` で ID とセット）。
- U3 3 つの画面を開いたら、案内の状態が `sent` なら `viewed` にする（案件の画面と同じ）。問合の画面を開いたら `markRead`（相手の発言を既読）。
- U4 無効の条件（サーバーの条件と同じ。判定は 1 か所 `App\Services\EgOffer` に置き、一覧・画面・POST で共用）：

| ボタン | 無効になるとき（理由の文） |
|---|---|
| 応募 | 応募済み（「応募済みです。上位調整で状況を見られます。」）／募集終了（「この案件は募集を終えました。」）／見送り済み（「見送り済みです。」）／退会・停止・仮登録（`Workflow::apply` と同じ文）／本人確認前（「ホームの『登録の内容の確認』を済ませてから応募してください。」） |
| 見送 | 応募済み（「応募済みです。やめるときは応募の画面の『取り下げ』から。」）／見送り済み／募集終了 |
| 問合 | 無効にしない（履歴はいつでも読める）。書けないときは画面で `CaseThread::canPost` の理由を出し、入力欄を出さない |

  順番は 応募済み → 見送り済み → 募集終了 → 本人の状態。
- U5 見送り済みの人の応募は、サーバーでも断る（`CaseController::apply` のエンジニア分。今は案件の画面にフォームが出ないだけで、POST は通る）。気が変わったときは担当者に問合で伝える、とマニュアルに書く。
- U6 「上位調整」の表（エンジニア用の部品を新しく作る。SES 用の `upper-sheet` は使わない＝問合せ履歴・氏名のリンク・`#contract` などの担当者向けの行き先を持ち込まないため）。応募ごとに 1 かたまり：
  - 見出しの行：**応募 ID（`<x-code>`、`/applications/{id}` へ）｜案件（`<x-code>`＋案件名、`/cases/{id}` へ）｜状態（`badge('appStatus')`）｜応募日｜案件始動日**。
  - その下に記録の行（新しい順）：**種類（「一次面談依頼」「二次面談」「契約」など。`UpperBoard::ivKind`）｜日付（無ければ「ー」）｜項目｜中身**。面談：タイトル／候補（依頼中だけ。`candText`）／日時・場所（予定のときだけ）／主旨／結果（結果が出たときだけ、`badge('ivResult')`＋感想）。種類の文字は `/interviews/{id}` へ。契約：`<x-code>`（`/contracts/{id}` へ）＋期間＋状態（金額なし）。
  - 記録が無いときは「まだ記録はありません。」。
  - 並び：応募の `updated_at` 降順。ページ送りは `page_slice`（今の一覧と同じ）。0 件は「まだ応募はありません。」。
  - 表の上に短い説明：「担当者が記録した面談の予定・結果・契約が、ここに出ます。」
- U7 帯の言葉：`/eg/offers` → 「案件」、`/eg/applications` → 「上位調整」。新しい 3 つの画面は帯なし（今の `$bands` は完全一致なので、何もしなければ出ない）。メニューで「案件」が選ばれた見た目になること（`TabTest` の判定を確かめ、前方一致でなければ `/eg/offers/` で始まる道を足す）。戻るボタンは `/eg/offers` へ。
- U8 ホームの「応募・選考」の欄は名前を「上位調整」にし、［上位調整を見る］（`/eg/applications`）を足す。中身は今のまま。ホームの「あなたに届いた案件」は今のまま（`DualRoleTest` が見ている）。案内メールの本文の「あなたに届いた案件の一覧」（`CaseMail.php` 154 行・`Workflow.php` 946 行）は自然な言い方なので変えない。

## 3. 受け入れ条件

| AC | 立場 | 条件 |
|---|---|---|
| AC1 | エンジニア | ホームに「実績」。本人の契約が全社分（前の所属の分も）、契約中・終了とも出る。各行に契約 ID・案件 ID＋案件名。金額・プロバイダー名・ほかの人は出ない。0 件は「まだありません。」 |
| AC2 | エンジニア | `/eg/offers` のメニュー名・題・帯が「案件」。「届いた案件」「案件情報」の文字がこの画面に無い |
| AC3 | エンジニア | 各行の［開く］の前に［応募］［問合］［見送］。それぞれ `/eg/offers/{case}/apply`・`/question`・`/decline` |
| AC4 | エンジニア | 応募の画面：確認 3 つ＋気になること。送ると応募ができ（`applications`）、`/applications/{id}` へ。条件が足りないと応募の画面へ戻り、理由が出る |
| AC5 | エンジニア・担当者 | 問合の画面：今までのやり取り（前の所属の分も）が出て、書ける。書いた文が `case_thread_posts` に残り、問合の画面に戻る。受注 SES の担当者に今までどおり知らせが届き、`/threads` で読める（連動） |
| AC6 | エンジニア | 見送の画面：理由を選んで送ると `case_offers.status=declined`・`decline_reason`、`/eg/offers` へ戻り「見送りました。」 |
| AC7 | エンジニア | できない状態（U4）はボタンが無効の見た目（リンクでない）。直接 URL では、フォームの代わりに理由。POST も弾かれ、DB は変わらない。問合は書けないときも履歴が見える |
| AC8 | エンジニア・ほか | 案内の無い案件の 3 つの画面は 404。担当者・管理者は 3 つの画面とも 403（`role:eg`） |
| AC9 | エンジニア | 案件の画面（`/cases/{id}`）の応募・見送り・やり取りは今までどおり動き、戻り先も今まで（`/cases/{id}`・`#thread`） |
| AC10 | エンジニア | POST `/cases/{id}/decline`：案内が無い→404、応募済み・見送り済み・募集終了・選択肢に無い理由→断って DB を変えない（知らせ・`case_mail_replies` も増えない） |
| AC11 | エンジニア | `/eg/applications` のメニュー名・題・帯が「上位調整」。URL は同じ |
| AC12 | エンジニア・担当者 | 本人の応募が全部（書類通過の前も、見送り・辞退も）状態つきで出る。担当者が記録した面談依頼（候補・主旨）・面談の日時と場所・結果と感想・契約が、そのまま出る |
| AC13 | エンジニア | 上位調整に、プロバイダーへの問合せ・受信メール（「問合せ」の行・`/provider-mails/`・`/inbound/` のリンク）、金額、ほかのエンジニアが出ない |
| AC14 | 全員 | エンジニア向けの「応募・面談」の文が無い（メニュー・題・マニュアル）。マニュアル・README・版（v0.36.0）が新しい形 |
| AC15 | 管理者・担当者 | 今の画面・テストが変わらない（回帰） |

## 4. 作業の手順

### ステップ 1 判定を 1 か所に（`app/Services/EgOffer.php` を新しく）
- `const DECLINE_REASONS = ['スキルが合わない', '金額が合わない', '時期が合わない', '場所・働き方が合わない', '内容に興味がない', 'その他'];`（`cases/show.blade.php` 96 行の配列をここへ移し、ビューから参照）。
- `offer(int $caseId, int $eid): ?object`（`case_offers` の 1 行）。
- `applyWhy(object $c, object $e, ?object $offer, ?object $app): ?string`・`declineWhy(...)`：U4 の表のとおり。文は `Workflow::apply` と食い違わないように（退会・停止・仮登録・本人確認は同じ判定）。
- `forList(int $eid, Collection $offers): array`：一覧の行ごとの理由をまとめて読む（応募は `applications` を `case_id` で 1 回、エンジニアは 1 回。N+1 にしない）。

### ステップ 2 ルート（`routes/web.php` の `role:eg` の組）
```
Route::get('/eg/offers/{case}/apply', [Eg::class, 'applyForm'])->whereNumber('case');
Route::get('/eg/offers/{case}/question', [Eg::class, 'questionForm'])->whereNumber('case');
Route::get('/eg/offers/{case}/decline', [Eg::class, 'declineForm'])->whereNumber('case');
```
POST は今のものを使う（新しく作らない）。

### ステップ 3 `EgController`
- 共通の `offerTarget($r, $case)`：案件が無い・案内が無い → `abort(404)`。`sent` → `viewed`（U3）。`$c`・`$e`・`$offer`・`$app`（本人の応募）・`fit`・金額の文を返す。
- `applyForm`：`$why = EgOffer::applyWhy(...)`。ビュー `eg/offer-apply`。
- `declineForm`：`$why = EgOffer::declineWhy(...)`、`reasons`。ビュー `eg/offer-decline`。
- `questionForm`：`CaseThread::withPosts(CaseThread::threadsFor(...))`、`markRead`、`$why = CaseThread::canPost(...)`。ビュー `eg/offer-question`。
- `offers`：`EgOffer::forList` の結果をビューへ。やり取りの列のリンク先を `/eg/offers/{case}/question` に。
- `home`：`results` = `ContractBoard::rows(null, ['active', 'ended'], $eid)` を U1 の並びに（金額の列はビューで使わない）。
- `applications`：`UpperBoard::forEngineer($eid)`（ステップ 5）の結果を `page_slice` して渡す。
- 頭のコメント（11 行）を「ホーム・案件・上位調整」に。

### ステップ 4 POST の直し（`CaseController`）
- `decline`（D2-6）：`$c = $this->load($id)`。`EgOffer::offer` が無ければ 404。`declineWhy` があれば戻して `bad`。`reason` が `DECLINE_REASONS` に無ければ `bad`。通ったときだけ今の 3 つ（`update`・`audit`・`CM::reply`）。戻り先は今と同じ `/eg/offers`（どちらの画面から来ても）。失敗の戻り先：`from=offers` なら `/eg/offers/{id}/decline`、無ければ `/cases/{id}`。
- `apply`：エンジニアで、案内が `declined` なら `bad`「見送り済みです。」（U5）。失敗の戻り先：`from=offers` なら `/eg/offers/{id}/apply`（`withInput()` でチェック・文を残す）、無ければ今の `/cases/{id}`。成功は今のまま `/applications/{id}`。
- `CaseThreadController::store`：エンジニアで `from=offers` なら戻り先を `/eg/offers/{id}/question`（成功・失敗とも。失敗は `withInput()`）。無ければ今の `/cases/{id}#thread`。
- `from` は `=== 'offers'` のときだけ効かせる（それ以外の値は無視）。

### ステップ 5 上位調整の読み方（`UpperBoard::forEngineer(int $eid): Collection`）
- 本人の応募を全部（状態を問わない）：`applications` × `cases`（`a.id, a.code, a.status, a.applied_at, a.updated_at, c.id, c.code, c.title, c.start_date`）。**`proposed_price`・`c.price` は読まない**。
- 面談：`interviews` を `application_id` で（`UpperBoard::fill` と同じ列。`qa_json`・`eg_memo` は要らない）。契約：`contracts`（`id, code, application_id, start_date, end_date, status, created_at`。**`price` は読まない**）。
- 記録は今の `records()` を使い、`$sent`・`$received` に空の `collect()` を渡す（**`provider_mails`・`Inbound` を読む処理を通らない**）。`records` は private のままでよい（同じクラスの中）。
- 他人の応募は `where('a.engineer_id', $eid)` だけで絞る（`ses_id` では絞らない＝前の所属の応募も出る）。

### ステップ 6 ビュー
- `eg/offers.blade.php`：題 `'案件'`。最後の列を `［応募］［問合］［見送］［開く］` に（`partials/eg-offer-buttons` を作ってもよい）。無効は `<span class="btn small is-off" aria-disabled="true" title="理由">応募</span>`。問合は未読があれば `問合（未読 n）`。
- `eg/offer-apply.blade.php`：要約カード（U2）＋ `$why` があれば理由のカード＋［案件に戻る］、無ければ `cases/show` 89〜95 行と同じフォーム（action は `/cases/{id}/apply`、hidden `from=offers`）。フォームは `cases/_eg_apply_form.blade.php` に切り出し、案件の画面と共用（案件の画面には `from` を付けない）。
- `eg/offer-decline.blade.php`：同じく。理由の選択は `EgOffer::DECLINE_REASONS`。`cases/_eg_decline_form.blade.php` に切り出して共用。
- `eg/offer-question.blade.php`：要約カード＋「担当者とのやり取り」（`partials.case-thread`、`$c` を渡す、`action` は `/cases/{id}/threads/{eid}`）。`case-thread` の `<form>` に hidden `from` を差せるよう、変数 `$from`（無ければ出さない）を足す。説明「書いたやり取りは、ここと案件の画面に残ります。」
- `eg/applications.blade.php`：題 `'上位調整'`。U6 の表（`partials/eg-upper-sheet.blade.php`。`/provider-mails/`・`/inbound/`・`/engineers/` へのリンクを書かない）。
- `eg/home.blade.php`：「実績」の欄（U1）、「応募・選考」→「上位調整」＋リンク（U8）。
- `layouts/app.blade.php`：30〜31 行を `['案件', [['/eg/offers', '案件']]]`・`['上位調整', [['/eg/applications', '上位調整']]]`。181 行の帯を `'/eg/offers' => '案件'`・`'/eg/applications' => '上位調整'`。U7 の選ばれた見た目・戻る先。
- `public/css/park.css`：`.btn.is-off { opacity: .4; pointer-events: none; cursor: default; }`（色は今の `.btn` のまま）。

### ステップ 7 文言・マニュアル・README・版
- grep：`応募・面談`・`届いた案件`（エンジニア向け）を `app`・`resources`・`README.md` で拾う。
- `resources/manuals/engineer.md`：1 章のメニューの説明、4 章（111・127・137・183 行の「届いた案件」→「案件」）に［応募］［問合］［見送］の画面の説明（無効のとき・問合の履歴は残る・見送り後に応募したいときは問合で）、5 章 144 行「応募・面談」→「上位調整」と、そこに出るもの（面談依頼・予定・結果・契約）、ホームの「実績」。
- `resources/manuals/engineer-steps.md`：83・87・92・154・157 行。4-1 に「案件」の画面のボタンの手順、4-2（面談が決まったら）に「上位調整で日時・場所を確かめる」、4-6 を「案件」の［問合］から。
- `manual/index.blade.php` の説明（「応募・面談の準備」）は活動の説明なので変えない。
- README：48 行（エンジニアの機能）を新しい画面名に。183・325・329 行の「届いた案件」を「案件（`/eg/offers`）」に。版の節（105 行の近く）に v0.36.0 を 2〜3 行（新しい道、`EgOffer`、`UpperBoard::forEngineer`、decline の確かめ、マイグレーションなし、テストのファイル名）。
- `config/park.php`：`v0.36.0`。版を見ているテスト（`v0.35.1` を grep）を直す。

### ステップ 8 確かめる
- `php artisan test` を全部通す。エンジニア（見本の `eg1`）で `/eg`・`/eg/offers`・3 つの画面・`/eg/applications` を開き、スクリーンショットで確かめる（できなければ「作ったが未確認」と書く）。担当者で `/threads`・`/ses/upper` が変わらないこと。

## 5. テスト

- 直す：「届いた案件」「応募・面談」「案件情報」「選考・応募情報」をエンジニアの画面で見ているテスト（grep。`DualRoleTest` 309 行はホームの「あなたに届いた案件」なので、そのまま通るはず）、版。
- 足す `tests/Feature/V0360EgScreensTest.php`（架空の名前・`@example.test`。企業 A（受注 SES）と B、A のエンジニア E1・E2、B のエンジニア E3。案件 C1（E1 に案内・募集中）、C2（E1 に案内・募集終了）、C3（E1 に案内・E1 が応募済み）、C4（E1 に案内・見送り済み）、C5（E1 に案内なし・E2 に案内）。E1 の応募 P1（`applied`）・P2（面談依頼→面談→契約まで、A の担当者が `/applications/{id}/interview`・`/interviews/{id}/result`・`/applications/{id}/contract` で記録）、P2 の案件に `provider_mails`（`question`・`sent`）と受信メールを 1 件ずつ。前の所属（B）のときの E1 の契約 1 件）：
  - T1（AC1）：E1 で `/eg` に「実績」、P2 の契約と前の所属の契約の `CT-`・`CA-`。契約の `price` の数字・プロバイダー名・E2 の名前が無い。契約の無い E2 は「まだありません。」。
  - T2（AC2・AC11）：`/eg/offers` のメニュー・`<h1>`・帯が「案件」、`/eg/applications` が「上位調整」。両画面に「届いた案件」「応募・面談」が無い。
  - T3（AC3・AC7）：C1 の行に 3 つのリンク（`/eg/offers/{C1}/apply` など）が［開く］より前。C2・C3・C4 の［応募］は `is-off`（リンクでない）、C3・C4・C2 の［見送］も `is-off`、［問合］はどれもリンク。
  - T4（AC4）：C1 の応募の画面で 3 つにチェックして POST（`from=offers`）→ `/applications/{id}`、`applications` が 1 件増え、`case_offers.status=applied`。チェックも文も無いと `/eg/offers/{C1}/apply` に戻り理由、増えない。本人確認前の E2 は C5 の応募の画面に理由が出てフォームが無い。
  - T5（AC5）：C1 の問合の画面で POST（`from=offers`）→ `/eg/offers/{C1}/question` に戻り、文が出る。`case_thread_posts` に 1 件。A の担当者にお知らせ、A の担当者の `/threads` に出る。担当者が返事を書くと、E1 の問合の画面に出て、開くと既読。C2（募集終了・応募なし）の問合の画面は履歴が出て入力欄が無い。
  - T6（AC6）：C1 の見送の画面で理由を選んで POST → `/eg/offers`、`declined` と理由。
  - T7（AC7・AC10）：C3・C4・C2 の見送の画面に理由が出てフォームが無い。POST `/cases/{C3}/decline` で `case_offers` が `applied` のまま、`case_mail_replies` が増えない。C4 にもう一度 POST で知らせ・記録が増えない。選択肢に無い理由で断られる。C4 に POST `/cases/{C4}/apply` で応募が増えない（U5）。
  - T8（AC8）：E1 で `/eg/offers/{C5}/apply`・`/question`・`/decline` が 404。POST `/cases/{C5}/decline` が 404。A の担当者・管理者で `/eg/offers/{C1}/apply` が 403。
  - T9（AC9）：E1 で `/cases/{C1}` から（`from` なし）応募の失敗が `/cases/{C1}`、やり取りの投稿が `/cases/{C1}#thread` に戻る（回帰）。
  - T10（AC12）：`/eg/applications` に P1（「応募」）と P2、C3 の応募が状態つきで出る。P2 の記録に面談依頼の候補・主旨、面談の日時・場所、結果の感想、契約の `CT-`。担当者が面談の日程を直すと（`/interviews/{id}/schedule`）、E1 の画面の日時が変わる。見送り（`rejected`）の応募も出る。
  - T11（AC13）：`/eg/applications` に「問合せ」「問合せ履歴」、`/provider-mails/`、`/inbound/`、契約・応募の金額の数字、E2 の名前が無い。
  - T12（AC15）：A の担当者で `/ses/upper` の中身（問合せの行を含む）が今と同じ（今のテストが無修正で通ること）。
  - T13（AC14）：`config('park.version') === 'v0.36.0'`。`resources/manuals/engineer*.md` に「応募・面談」「届いた案件」が無く、「上位調整」がある。

## 6. 気づいたこと（今回は直さない。Leo の判断）

- `/contracts/{id}`（`pipeline/contract.blade.php` 9 行）は、エンジニアにも契約の金額（`man($k->price)`）を出している。v0.16.0 の「プロバイダーからの金額はエンジニアの画面に出さない」と食い違う恐れがある。実績・上位調整からこの画面へリンクするので、出してよい金額かを Leo が確かめる（直すなら別の版）。

## 終わったら（Leo）
park-reviewer → park-tester → commit・push → `park-deploy.sh`（migrate なし）。41_Park-Project の `04_Manuals/エンジニア` の写し直し、`90_Histories/History.md`、`92_FromJoe/CURRENT.md`。

---

# PLAN v0.35.0：管理者の画面を SES の画面に合わせる（ダッシュボード・SES・エンジニア・案件・選考・上位調整・契約）

TEZZO の依頼（2026-12-01。全部「管理者」の機能）「ダッシュボード ⇒SES画面に準拠する ⇒案件は見るだけ、登録できない／SES・担当者 ⇒「SESを仮登録」ボタンを大きく ⇒SESで検索・ソートできる／エンジニア ⇒SES同様「実績」ボタン設置 ⇒SESで検索・ソートできる／案件 ⇒登録できない、見るだけ／選考・応募/上位調整/契約 ⇒SESの機能に準拠し、呼応して作業が捗るように手配する」。解釈と決定は Leo。

> **Leo へ（commit の前に必ず）**：前の計画（v0.34.0 ほか）は、このファイルを書き直したときに外れた。commit の前に park で次を実行し、この下に戻してから commit する。
> ```
> printf '\n---\n\n' >> PLAN.md && git show HEAD:PLAN.md >> PLAN.md
> ```
> v0.34.1（「P堤」→「P提」）は別の作業。その変更（`ses/dashboard.blade.php` ほか）は消さずに生かす。版は v0.34.1 → v0.35.0。

- プレーヤー：
  - **管理者**（`role=admin` の立場で入った人）：この版で変わるのは管理者だけ。案件を変える操作が全部なくなり（見るだけ）、選考・上位調整・契約は SES と同じ表を全社分で見られる。
  - **PARK窓口担当者・一般担当者**（`role=ses`）：画面も動きも変わらない。ただし `ApplyBoard`・`UpperBoard`・契約の一覧の処理を管理者と共用にするので、今の SES のテストが全部そのまま通ること（回帰）。案件の登録・編集は今までどおり受注 SES の担当者だけ。
  - **管理者が担当者を兼ねる人**：SES の立場で入れば今までどおり（`role` は選んだ立場。`ActingRole` で決まる）。管理者の立場で入ったときは見るだけ。
  - **エンジニア**：変わらない。
- **他社に見える・動く変更は無い**（SES に見えるものは増やさない。他社の企業名・人は、今までどおり管理者の画面にだけ出る）。
- DB の変更なし（migrate なし）。外部のライブラリなし。メール送信・データ削除なし。テストは架空の名前・`@example.test`。

## 0. コードで確かめた今の形

- 管理者のメニュー：`layouts/app.blade.php` の `$nav['admin']`。選考・応募＝`/admin/applications`（段階ごとのボード）、上位調整＝`/admin/inbound`（受信メール）だけ、契約＝`/admin/contracts`（金額・延長回数の表）・`/admin/invoices`。帯は `$bands`。
- `/admin`（`AdminController::dashboard` → `admin/dashboard.blade.php`）：役割の大きな絵（`partials.role-hero`）、はじめましょう（4 手順目が「案件を登録する」）、数字の帯、技術の確認、承認待ち、いま管理者がやること、募集中の案件（［案件を登録］あり）、登録の状況、ファネル、面談の予定、終わる契約、未読。
- `/ses`（`SesController::dashboard`）：たためる帯「稼働状況」（企業内／グループ内の 6 つの数）→ 帯「案件一覧」（`board-bar`：進捗/終了・自社/グループのチェック＋［案件を登録］）→ `table.case-board`（`CaseBoard::page`）→ ページ送り・件数・「表の見方」。
- 案件を変える道（`routes/web.php` の `role:admin,ses`）と今の管理者の扱い：

| 道 | 処理 | 今の管理者 |
|---|---|---|
| GET `/cases/new`・POST `/cases/import`・POST `/cases` | `CaseController::create`・`import`・`store` | **できる**（受注 SES を選んで登録） |
| GET `/cases/{id}/edit`・POST `/cases/{id}` | `edit`・`update`（`Perms::caseEdit`） | **できる** |
| POST `/cases/{id}/status` | `status`（`caseEdit`） | **できる**（案件の画面の「状態の変更」） |
| POST `/cases/{id}/ai-parse` | `aiParse`（`caseEdit`） | **できる** |
| POST `/ai-jobs/{id}/apply-case`・`/ai-jobs/{id}/drop`（案件の仕事） | `AiController::applyCase`・`drop` → `job()`（`caseEdit`） | **できる** |
| POST `/cases/{id}/distribute` | `distribute` | 403 済み |
| POST `/cases/{id}/recommend` | `recommend` | 403 済み（`role=ses` だけ） |
| `/cases/{id}/mail`・`mail/preview`・`mail/send`、`/case-mails/{id}/result`・`submitted`・`doc` | `CaseMailController`（`CM::canSend` は `role=ses` だけ） | 403 済み |
| `/case-mails/{id}/reply`・`handoff`・`outcome` | 同上（`canSend`／`PartnerTrack::canTrack`） | 403 済み |
| `/cases/{id}/search`・`keywords`、`/searches/...`、`/cases/{id}/referral/...` | `CaseSearchController`（`canUse`／`canOpen` は `role=ses` だけ） | 403 済み |
| `/provider-mails/{id}` の POST 全部、`/inbound/{id}/provider-draft`・`/case-mails/{id}/provider-draft` | `ProviderMailController`（中で管理者は 403） | 403 済み（GET は見るだけ） |
| POST `/cases/{id}/apply` | `CaseController::apply`（`caseView`） | 画面にボタンは無いが、道は通る |

  → 直すのは `Perms::caseEdit` から管理者を外すことと、`create`・`import`・`store`・`apply` に管理者の 403 を足すこと。`Perms::caseEdit` を使っているのは `CaseController`（edit・update・aiParse・show の AI 欄・status）、`AiController::job`、`cases/show.blade.php`（［編集］2 か所）、`cases/_card_case.blade.php`（元の文）。SES の判定（`source_ses_id` が自社）は変えない。
- 見るだけで残すもの：`/cases/{id}`（案件の画面。管理者は「案内」「配信済み」と、案内メール・プロバイダーへの返信の読み取り）、`/cases/{id}/threads/{eid}`（やり取り）、`/threads`、`/inbound`（受信メール。紐付け・対象外などは受信メールの仕事なので残す）、`/provider-mails/{id}`（GET）、`/admin/providers/cases`。
- 選考・契約の操作（管理者に残す）：`/applications/{id}`（`PipelineController::status`・`note`・`interview`・`contract`）、`/interviews/{id}`（qa・regen・result・schedule・AI）、`/contracts/{id}`（`extend`・`end`・`followup`）、請求（`/admin/invoices`）。
- `ApplyBoard`・`UpperBoard`・`CaseBoard` は、どれも `$u->ses_id`（自社）を前提に書いてある。`ApplyBoard::listUrl`・`detailUrl` は `/ses/applications` 決め打ち。契約の一覧は `SesController::contractList`（private）。
- 管理者の一覧の並び：`PARK_ORDERS = ['reg' => '登録順', 'company' => '企業ごと', 'kana' => '名前順']`（`helpers.php`）。`/admin/engineers`・`/admin/ses`（担当者の表示）は文字の検索（企業名・ID も当たる）と「企業ごと」の並びがすでにある。`/admin/ses?view=company` は絞り込み・並び替えが無い（企業名順で固定）。
- ［SES を仮登録］は `partials/ses-view-tabs.blade.php` 5 行（`btn small reg`。担当者・企業の両方の表示で使う）。
- `CaseThread::threadsFor` は管理者なら全部の本を返す。`Inbound::query($u)` は `role=ses` のときだけ自社に絞る（管理者は全部）。

## 1. 決定（Leo）

- D1 管理者は**案件を変えられない**（登録・取り込み・編集・状態の変更・AI の読み直しと反映・配信・推薦・EG検索・案内メール・応募の代行）。画面から入口を消し、サーバー側でも 403。見る・やり取り・メールの履歴を読むのは残す。
- D2 `/admin` は `/ses` と同じ組み立て（たためる「稼働状況」→「案件一覧」の表・10 件ずつ・表の見方）。今の管理者だけの欄は、その下のたためる帯「管理の状況」にまとめる。
- D3 選考・応募／上位調整／契約は、SES の 3 つの一覧と同じ表を全社分で出す（同じ部品・同じサービス）。「SES 企業」を選ぶと、**その企業の SES が見ている表と同じ中身**になる（電話で同じ表を開くため）。行ごとに SES 企業（`SE-`＋企業名）を出す。管理者の画面にボタン・入力欄は増やさない（見るだけ。選考の記録・契約の延長と終了は、今までどおり応募・契約の画面で）。
- D4 SES の画面・権限・数え方は変えない。処理を共用にするときは、SES の呼び方（引数なし）で今と同じ結果になるようにする。

## 2. 仮定（Leo の判断で変えてよい）

- U1 管理者のダッシュボードの表の列（SES の「EG検索・P提・G提・受注 P/G」の置き換え）：**ID｜案件｜必須項目｜案件受信日｜返信期日｜案件始動日｜受注SES｜応募｜見送｜提案｜上位｜受注｜［開く］**。受注SES＝案件の `source_ses_id` の `<x-code>`＋企業名（無ければ「未設定」）。応募＝全社の応募の数。見送・提案・上位は SES と同じ数え方（全社）。受注＝成約した SES の `<x-code>`（複数なら並べる）、成約なしで終了は「失」、ほかは空。
- U2 ダッシュボードのチェックは「進捗案件」「終了案件」（SES と同じ）。「自社案件／グループ案件」の代わりに「SES 企業」の選択（受注SES で絞る。はじめは「すべての SES 企業」）。
- U3 管理者の「稼働状況」の表：行＝参加中の SES 企業ごと（`<x-code>`＋企業名）＋最後に「グループ内（全社）」。列と数え方は SES と同じ 6 つ。
- U4 下書き（`status=draft`）の案件は、管理者の表には全部出す（管理者は今も全部見られる）。
- U5 役割の大きな絵（`partials.role-hero`）は、SES に合わせて `/admin` から外す。題は「ダッシュボード」のまま。「募集中の案件」の欄は「案件一覧」と重なるので外す（［案件を登録］も消える）。
- U6 契約の表の右端の空き列は、管理者の表では「SES企業」の列にする（`k.ses_id` の `<x-code>`＋企業名）。管理者の今の契約一覧の「金額」「延長」の列は、契約の詳細（`/contracts/{id}`）で見るものとして外す。
- U7 応募状況の表で、管理者の行の SES 企業は、応募があればその `ses_id`、無ければエンジニアの今の `ses_id`。
- U8 応募の詳細（管理者）は `/admin/applications/{case}/{eg}`。SES の詳細と同じ部品で、フォームは出さない（`can_act` は管理者では常に空）。プロバイダーへのメールは管理者も開けるので、リンクは出す。
- U9 管理者が過去に登録した、受注 SES の無い案件は、この版から誰も編集・案内できなくなる（4 章の影響）。手当ての仕組みは作らず、`/admin/cases` に「受注SES 未設定」で絞れる選択を置いて見えるようにする。

## 3. 受け入れ条件（AC）

### A ダッシュボード `/admin`
- A1 上から：（SES・エンジニア・案件がどれも 0 のとき）「PARK をはじめましょう」（手順は 3 つ：管理者・SES の仮登録・エンジニア。「案件を登録する」は無い）→ たためる帯「稼働状況」（`details.dash-work`、はじめは開く）→ 帯「案件一覧」→ 表 → ページ送り → 件数 → 「表の見方」→ たためる帯「管理の状況」。
- A2 「稼働状況」は U3 の表。数は `/ses` と同じ数え方（SES の「企業内」と、その企業の行の数が一致する）。
- A3 「案件一覧」の上の `board-bar` に、チェック「進捗案件」「終了案件」と「SES 企業」の選択（U2）。押す・選ぶとすぐ絞る。［案件を登録］は無い。
- A4 表は `table.case-board`（SES と同じクラス・見た目）、列は U1。10 件ずつ、件数の文は「全N件（10件ずつ）」。0 件は「当てはまる案件はありません。」。
- A5 「表の見方」は管理者向けの文（受注SES・応募・見送・提案・上位・受注の意味）。
- A6 「管理の状況」の中に、今の欄を全部残す：数字の帯（`x-stats`）、確認待ちの技術、参加の申し込み（承認待ち）、いま管理者がやること、登録の状況、応募 → 成約、面談の予定、1 か月以内に終わる契約、未読のメッセージ。
- A7 `/admin` のどこにも `/cases/new` へのリンクが無い。

### B SES・担当者 `/admin/ses`
- B1 ［SES を仮登録］は大きいボタン（`btn reg big`。今の `btn small reg` より文字・余白とも大きい）。担当者の表示・企業の表示の両方で同じ位置（タブの行の右）。
- B2 両方の表示に「SES 企業」の選択（`ses`：`SE-000011　企業名` の一覧。はじめは「すべての SES 企業」）。選ぶとその企業の行だけ。表示の切り替え（担当者／企業）で `ses` と `left` を引き継ぐ。
- B3 担当者の表示：今の検索・区分・登録状況・並び（登録順・企業ごと・名前順）はそのまま。「企業ごと」の名前は「SES企業ごと」にする。
- B4 企業の表示：文字の検索 `q`（企業名・企業 ID・PARK窓口担当者の氏名）と並び `order`（`name` 企業名順＝はじめ／`reg` 企業ID順／`joined` 参加日順）を足す。退会済みの切り替え・ページ送りはそのまま。

### C エンジニア `/admin/engineers`
- C1 各行の［退会］と［詳細］の間に［実績］（`btn small`。退会済みの行にも出す。SES の一覧と同じ）。
- C2 ［実績］は `/admin/engineers/{id}/results`：題は `id_title(EG-, 氏名)`、帯「実績一覧」、SES の実績一覧と同じ表で、そのエンジニアの全社の契約（前の所属の契約も）。右端の列は SES企業（U6）。チェック「契約期間中」「契約終了」。無い ID は 404。
- C3 「SES 企業」の選択（`ses`）で絞れる。並びの「SES企業ごと」（B3 と同じ名前）で SES 企業の ID 順に並ぶ。今の検索・稼働状況・退会済みの切り替えはそのまま。

### D 案件（見るだけ）
- D1 管理者の立場で、次は全部 403：GET `/cases/new`、POST `/cases/import`、POST `/cases`、GET `/cases/{id}/edit`、POST `/cases/{id}`、POST `/cases/{id}/status`、POST `/cases/{id}/ai-parse`、POST `/ai-jobs/{id}/apply-case`、POST `/ai-jobs/{id}/drop`（案件の仕事）、POST `/cases/{id}/apply`。DB は変わらない。（ほかの案件の道は今も 403。テストで確かめる。）
- D2 `/cases/{id}` を管理者で開くと、［編集］・「状態の変更」・「AI の読み直し」の欄・元の文が出ない。「案内」の欄の文は「受注 SES がまだ決まっていません。案件の「編集」で選んでください。」をやめ「受注 SES がまだ決まっていません。この案件は、SES の担当者が登録し直すまで案内できません。」。配信済み・やり取り・案内メール・プロバイダーへの返信の読み取りは今どおり。
- D3 PARK窓口担当者・一般担当者は、自社が受注 SES の案件を今どおり登録・編集・状態の変更・AI の読み直しができる（回帰）。管理者を兼ねる人が SES の立場で入ったときも同じ。
- D4 `/admin/cases`：［案件を登録］が無い。上に状態のタブ（今どおり）と「受注SES」の選択（`ses`：すべて／各 SES 企業／`none`＝受注SES 未設定）。表は `x-table`：ID｜案件（`/cases/{id}` への文字リンク）｜受注SES（`<x-code>`＋企業名／「未設定」）｜金額｜必須｜開始｜配信｜応募｜状態｜［開く］。

### E 選考・応募 `/admin/applications`
- E1 メニュー「選考・応募」の画面名と帯は「エンジニア応募状況一覧」。今の段階ごとのボードと「終わったもの」はやめる。
- E2 SES の `/ses/applications` と同じ表（`table.apply-sheet`、同じ列・チェック「進捗案件」「終了案件」・10 件ずつ）。チェックの横に「SES 企業」の選択（`ses`）。
- E3 「すべての SES 企業」のとき：返事か応募がある全部の案件と、全社のエンジニアの行。「SES 企業」を選んだとき：その企業でログインした SES の `/ses/applications` と、案件の行・エンジニアの行・状態・件数が同じ。
- E4 エンジニアの行：EG ID｜氏名（`/engineers/{id}` へのリンク）｜状態の文字（`/admin/applications/{case}/{eg}`＋今の `f`・`state`・`ses`・`page`）｜問合せ履歴（必須項目の列）｜**SES企業**（案件受信日〜案件始動日の 3 列ぶん、`<x-code>`＋企業名、U7）｜残りは空白。
- E5 詳細 `/admin/applications/{case}/{eg}`：SES の詳細と同じカード（案件・エンジニア（＋SES企業）・状態・進み具合・見送り理由・問合せ履歴）。フォームは無く、「次の操作」は「開ける画面」という名前で、［応募を開く］（`/applications/{id}`。選考の記録はここで）・下書き／送ったメール（`/provider-mails/{id}`）・［案件を開く］・やり取りのリンクだけ。文「管理者は見るだけです。返事の記録やプロバイダーへの連絡は、SES の担当者が行います。」。［← 戻る］は一覧の同じチェック・SES・ページへ。一覧に出ない組は 404。
- E6 SES・エンジニアは `/admin/applications...` が 403（今どおり `role:admin`）。管理者は `/ses/applications...` が 403（今どおり）。

### F 上位調整 `/admin/upper`
- F1 メニュー「上位調整」の下の段は「上位調整一覧」（先頭。タブを押すとこれが開く）・「受信メール」（`/admin/inbound`）。帯は「上位調整一覧」。
- F2 SES の `/ses/upper` と同じ表（`table.case-board.upper-board`、同じ列・記録の並び・10 件ずつ・表の見方は管理者向けの文）。「SES 企業」の選択（`ses`）。選んだときは、その企業の SES の `/ses/upper` と同じ中身（問合せは `Inbound::query` をその企業の SES として読む）。
- F3 氏名の欄の下に SES企業（`<x-code>`＋企業名。応募の `ses_id`）。行き先（EG-ID＝`/applications/{id}`、状態＝`/interviews/{id}`・`/provider-mails/{id}`・`/inbound/{id}`・`/contracts/{id}`）は全部管理者が開ける。

### G 契約 `/admin/contracts`
- G1 下の段は「エンジニア契約状況一覧」（帯も同じ）・「請求一覧」。
- G2 SES の `/ses/contracts` と同じ表（`table.apply-sheet.contract-sheet`、同じ列・チェック）。右端の列は SES企業（U6）。「SES 企業」の選択（`ses`、`k.ses_id` で絞る）。氏名は全員 `/engineers/{id}` へのリンク。
- G3 「自動更新」の文字から `/contracts/{id}` を開き、今どおり延長・終了ができる。

### H 共通
- H1 管理者の新しい画面の名前・行は、すべて ID とセット（企業 `SE-`、エンジニア `EG-`、案件 `CA-`、契約 `CT-`、応募 `AP-`）。
- H2 `/ses`・`/ses/applications`・`/ses/applications/{c}/{e}`・`/ses/upper`・`/ses/contracts`・`/ses/engineers/{id}/results` の HTML と見える範囲は変わらない（今のテストが無修正で通る）。

## 4. 影響（Leo の判断用。作業はしない）

- 受注 SES の無い案件（管理者が受注 SES を選ばずに登録した古い案件。v0.11.0 より前、`source_ses_id` が null）は、管理者が編集で受注 SES を決める道が無くなり、**誰も案内・編集・状態の変更ができない**（SES の `caseEdit` も `canSend` も自社が受注 SES の案件だけ）。推薦（`recommend`）は今どおり管理者に知らせが行くが、管理者は動かせない。件数は、実装のときに手元の DB を読むだけで数えて報告する（`php artisan tinker --execute="echo DB::table('cases')->whereNull('source_ses_id')->count();"`。公開版は `park-remote-status.sh` の範囲で見られなければ数えない）。手当て（SES が登録し直す／管理者に受注 SES の設定だけ残す）は TEZZO に上げる。
- 管理者が HTTP で案件を作っているテストが多い（`post('/cases'` などで約 20 ファイル）。テストの目的が「管理者の登録」でないものは、案件の受注 SES の担当者で作る（または `Workflow::saveCase($data, $sesUser)`）に替える。

## 5. 作り方

### ステップ 1 案件を見るだけにする（D）
1. `app/Support/Perms.php` `caseEdit`：`return $u->role === 'ses' && (int) $c->source_ses_id === (int) $u->ses_id;`（管理者を外す）。
2. `CaseController`：`create`・`import`・`store`・`apply` の頭に `abort_if($r->user()->role === 'admin', 403);`。`store` の管理者の分岐（受注 SES を選ぶ）と、成功の文の管理者の分は消す。`sesList` は空を返すだけにする（または消して `cases/form` の受注 SES の欄が出ないことを確かめる）。
3. `AiController::job`：案件の分岐は `Perms::caseEdit` だけで足りる（`in_array(role, ['admin','ses'])` は残してよい）。
4. `cases/show.blade.php`：管理者の「状態の変更」カード（55 行）を消す。「案内」カードの受注 SES 未設定の文を D2 の文に。
5. `admin/cases.blade.php`・`AdminController::cases`：D4（`ses` の選択、`none`、［案件を登録］を消す、文字リンク、「管理者」→「未設定」）。企業名と一緒に `s.code as ses_code` を読む。

### ステップ 2 共用の部品を作る（D3・D4・H2）
1. `AdminController` に `private function sesOptions(): array`（`kind='ses'`、退会済みを除く、`[id => id_title(code, name)]`、code 順）と `private function sesFilter(): ?int`（`query_str('ses')` が数字で、`sesOptions` にある id だけ。ほかは null）。
2. `ApplyBoard`：
   - `page($u, array $state, int $page, ?int $sid = -1)`・`pair($u, int $caseId, int $egId, ?int $sid = -1)`：`-1`（省略）なら `(int) $u->ses_id`（SES の今の呼び方）。管理者は `null`（全社）か企業の id。
   - `caseIds`・`cases`・`mails`・`fill`・`row` に `$sid`（null＝全社）を渡す。null のとき：`mails` は `reply != 'none'` の全部（`e.ses_id` と送り主の条件なし）、`cases` は下書きの条件なし、`applications` は `ses_id` の条件なし、代表の案内は新しい 1 通、履歴は全部・要点の伏せ（127〜129 行）と「受注 SES」の言い換えはしない、`row` の `own` は true・`$marks` と `$pms` は全部・`eg_state` は全員に。
   - 行に `ses_id`・`ses_code`・`ses_name`（U7。まとめて 1 回読む）を足す。SES の画面は使わない。
   - `query(array $in, bool $withSes = false)`：`$withSes` のとき `ses`（数字）も通す。`listUrl(array $q, string $base = '/ses/applications')`・`detailUrl(int $case, int $eg, array $q, string $base = '/ses/applications')`。
3. `UpperBoard::page($u, int $page, ?int $sid = -1)`：同じ考え方。null のとき応募の `ses_id` の条件なし、問合せの `provider_mails.ses_id` の条件なし、`Inbound::query($u)`（管理者＝全部）。企業を選んだときは `Inbound::query((object) ['role' => 'ses', 'ses_id' => $sid])`。`own` は管理者なら true。行に `ses_code`・`ses_name`（応募の `ses_id`）。
4. 契約：`app/Services/ContractBoard.php` を作り、`SesController::contractList` のクエリを移す。`rows(?int $sesId, array $state, ?int $engineerId): Collection`（`k.ses_id` の条件は `$sesId` があるときだけ。`ses_companies` を join して `ses_code`・`ses_name`）と `state(Request $r): array`（今の `f`・`state[]` の読み方）。`SesController::contractList` はこれを使う（結果は今と同じ）。
5. `CaseBoard`：SES の `page`・`fill` は触らない。`adminPage(array $state, ?int $ses, int $page): array` と `private adminFill($rows, $won)` を足す（U1・U4。`ended`・`SENT`・`UPPER` を使い回す。受注は `won` の `ses_id` から `ses_companies.code`）。
6. 「稼働状況」の数：`SesController::dashboard` の `$count` を `public static function workCounts(?int $ses): array` に出し、SES と管理者で使う（結果は今と同じ）。
7. 表の部品（`resources/views/partials/`）：SES のビューから表の部分を切り出し、`$asAdmin`（既定 false）で列を足す。SES のビューは include に置き換えるだけで HTML を変えない。
   - `apply-sheet.blade.php`（`ses/applications` 8〜34 行。`$asAdmin` のときエンジニアの行の SES企業の列＝E4、状態のリンク先は `$base`）
   - `upper-sheet.blade.php`（`ses/upper` 5〜64 行。`$asAdmin` のとき氏名の下に SES企業）
   - `contract-sheet.blade.php`（`ses/contracts` 10〜31 行。`$asAdmin` のとき右端の見出し「SES企業」と中身、氏名は全員リンク）
   - `board-pager.blade.php`（3 画面のページ送り。`$link` を受け取る）
   - `case-board` は SES と列が違うので、管理者は `admin/dashboard` に直接書く（クラスは同じ `case-board`）。

### ステップ 3 ダッシュボード（A）
1. `AdminController::dashboard(Request $r)`：今の値は全部残し、`openCases` を消す。`start` の 4 手順目を消す。足す：`rows`（U3：参加中の SES ごとに `SesController::workCounts($id)`、最後に `'グループ内（全社）' => workCounts(null)`。行の見出しは企業の code と name を持つ形）、`state`・`ses`・`filtered`（`f=1` のときだけ読む。はじめは進捗・終了の両方）、`board`（`CaseBoard::adminPage`）、`sesOptions`。
2. `admin/dashboard.blade.php` を A1 の順に組み直す。`role-hero` を外す。帯は SES と同じ `div.role-hero.slim`（「稼働状況」は `summary` の中、`data-remember="admin-work"`）。「管理の状況」は `<details class="dash-work" data-remember="admin-more" open>` の中に今の欄（`cols` の 2 列）を移す。表の見方は A5。ページ送りのリンクは `/admin?…#cases`。

### ステップ 4 SES・担当者（B）
1. `partials/ses-view-tabs.blade.php`：`$keep` に `ses` を足す。ボタンを `btn reg big` に。`public/css/park.css` に `.btn.big { font-size: 16px; padding: 12px 28px; }`（今の `.btn` より大きいことを画面で確かめ、数は合わせてよい）。
2. `AdminController::sesPeople`：`sesFilter()` で `u.ses_id` を絞る。ビューに `sesOptions`・`ses`。`ses-people.blade.php` の `filters` に選択を足す。
3. `AdminController::sesCompanies`：`q`・`order`（B4）・`ses`。`ses-index.blade.php` に `form.filters`（検索・SES 企業・並び・退会済み）を置く（今の `partials.left-toggle` はこのフォームに含める）。
4. `helpers.php` `PARK_ORDERS['company']` を「SES企業ごと」に（テストの「企業ごと」を grep して直す）。

### ステップ 5 エンジニア（C）
1. ルート（`role:admin` の `admin` の中）：`Route::get('/engineers/{id}/results', [Adm::class, 'engineerResults'])->whereNumber('id');`
2. `AdminController::engineerResults(Request $r, int $id)`：エンジニアが無ければ 404。`ContractBoard::rows($this->sesFilter(), ContractBoard::state($r), $id)`。ビュー `admin/contracts.blade.php`（ステップ 7 と共用、`$eg` があるとき題と帯「実績一覧」、フォームの行き先は `/admin/engineers/{id}/results`）。
3. `AdminController::engineers`：`sesFilter()` で絞る、`sesOptions` を渡す。`admin/engineers.blade.php`：`filters` に選択、18 行の［詳細］の前に `<a class="btn small" href="{{ url('/admin/engineers/'.$e->id.'/results') }}">実績</a>`（退会済みの行にも出す）。

### ステップ 6 選考・応募・上位調整（E・F）
1. ルート：`Route::get('/applications/{case}/{eg}', [Adm::class, 'application'])->whereNumber(['case', 'eg']);`、`Route::get('/upper', [Adm::class, 'upper']);`（どちらも `admin` の中）。
2. `AdminController::applications(Request $r)`：`SesController::applications` と同じ読み方に `ses` を足す。`ApplyBoard::page($r->user(), $state, $page, $this->sesFilter())`。ビュー `admin/applications.blade.php` を作り直し：`board-filter apply-filter`（チェック＋SES 企業の選択）→ `partials.apply-sheet`（`asAdmin`・`base='/admin/applications'`）→ ページ送り → 件数。
3. `AdminController::application(Request $r, int $case, int $eg)`：`ApplyBoard::pair($r->user(), $case, $eg, $this->sesFilter())`、無ければ 404。ビューは `ses.application` を使い、`asAdmin => true`、`isSource => true`、`keep => []`、`back => ApplyBoard::listUrl($q, '/admin/applications')`。`ses/application.blade.php` に `$asAdmin`（既定 false）で E5 の出し分け（SES の HTML は変えない）。
4. `AdminController::upper(Request $r)`：`UpperBoard::page($r->user(), $page, $this->sesFilter())`。ビュー `admin/upper.blade.php`：SES 企業の選択 → `partials.upper-sheet`（`asAdmin`）→ ページ送り（`ses` を引き継ぐ）→ 件数 → 表の見方（管理者向け：「プロバイダーが承認した応募を、全社分出します。面談の記録・契約は EG-ID から開く応募の画面で行います。」）。

### ステップ 7 契約（G）
1. `AdminController::contracts(Request $r)`：`ContractBoard::rows($this->sesFilter(), ContractBoard::state($r), null)`。`admin/contracts.blade.php` を作り直し：`board-filter apply-filter`（チェック「契約期間中」「契約終了」＋SES 企業）→ `partials.contract-sheet`（`asAdmin`）→ 件数。`$eg` のとき C2。

### ステップ 8 メニュー・帯（E1・F1・G1）
- `layouts/app.blade.php` `$nav['admin']`：
  - `['選考・応募', [['/admin/applications', 'エンジニア応募状況一覧']]]`
  - `['上位調整', [['/admin/upper', '上位調整一覧'], ['/admin/inbound', '受信メール']]]`
  - `['契約', [['/admin/contracts', 'エンジニア契約状況一覧'], ['/admin/invoices', '請求一覧']]]`
- `$bands`：`'/admin/applications' => 'エンジニア応募状況一覧'`、`'/admin/upper' => '上位調整一覧'`、`'/admin/contracts' => 'エンジニア契約状況一覧'`。
- 画面のタイトル（ブラウザのタブ）も同じ名前に。

### ステップ 9 マニュアル・README・版
1. `resources/manuals/admin.md`：15 行（管理者は案件を登録しない。SES の担当者が登録し、管理者は見るだけ）、38 行（はじめましょうの手順から「案件を登録する」を消す）、97 行（［SES を仮登録］は大きいボタン。SES 企業の選択・並び）、244 行の「案件を登録」の節を「案件を見る」に書き直す、307 行（応募・選考のボード → エンジニア応募状況一覧と詳細）、322 行（契約 → エンジニア契約状況一覧・SES企業の列・実績）。ダッシュボードの節を新しい組み立てに。上位調整一覧の節を足す。エンジニア一覧の［実績］。
2. `resources/manuals/admin-steps.md`：13 行（はじめましょう）、56 行、114 行の「案件を登録」の手順（管理者の手順から外し、「案件は SES が登録します」）、「いま管理者がやること」が「管理の状況」の中にあること。
3. `ses.md`・`ses-steps.md` を「管理者が案件を登録」「管理者が.*案件」で grep し、あれば直す（SES の操作は変えない）。
4. README：版の節に 2〜3 行。384 行の「`Perms::caseEdit`（管理者・その案件の SES・担当者）」を「その案件の SES・担当者だけ（管理者は見るだけ。v0.35.0）」。
5. `config/park.php` を `v0.35.0`。版を見るテスト（`v0.34.1` を grep）を全部直す。

### ステップ 10 確かめる
- `php artisan test` を全部通す。管理者・PARK窓口担当者でログインし、`/admin`・`/admin/ses`（両方の表示）・`/admin/engineers` と実績・`/admin/cases`・`/admin/applications` と詳細・`/admin/upper`・`/admin/contracts`、`/ses`・`/ses/applications`・`/ses/upper`・`/ses/contracts` を開いてスクリーンショットで確かめる（できなければ「作ったが未確認」）。

## 6. テスト

- 直す：管理者で案件を作っているテスト（4 章）。`/admin/applications`・`/admin/contracts`・`/admin/cases`・「PARK をはじめましょう」・「募集中の案件」を見ているテスト（`EmptyStateTest`・`ParkTest`・`TabTest`・`V0230WordsAndCeoTest`・`V0110AdminStaffDualTest` など。grep で拾う）は新しい画面の文に。「企業ごと」→「SES企業ごと」。版。
- 足す `tests/Feature/V0350AdminLikeSesTest.php`（架空の名前・`@example.test`。2 社 A・B、各社にエンジニア、A が受注 SES の案件・B が受注 SES の案件、A のエンジニアの応募・面談・契約、B のエンジニアの案内の返事）：
  - A1・A7：管理者で `/admin` に「稼働状況」「案件一覧」「管理の状況」「いま管理者がやること」「登録の状況」、`/cases/new` が無い。空の DB で「PARK をはじめましょう」に「案件を登録する」が無い。
  - A2：A の行の 6 つの数が、A の担当者の `/ses` の「企業内」と同じ。
  - A3・A4：`?f=1&state[]=ended` で終了の案件だけ。`ses=A` で A が受注 SES の案件だけ。受注の列に成約した SES の `SE-`。11 件で 2 ページ。
  - B1：`/admin/ses` と `?view=company` の両方に `btn reg big` の［SES を仮登録］。
  - B2・B4：`ses=A` で A の行だけ（両方の表示）。企業の表示の `q`・`order=reg`。表示の切り替えのリンクに `ses=` が付く。
  - C1・C2：`/admin/engineers` の行に `/admin/engineers/{id}/results`。開くと題が `EG-…　氏名`、その人の契約（A の分も前の所属の分も）、右端に `SE-`。無い ID は 404。SES は 403。C3：`ses=A` で A のエンジニアだけ。
  - D1：管理者で 3 章 D1 の道が全部 403、DB の `cases` が変わらない。ほかの案件の道（`/cases/{id}/mail`・`distribute`・`search`・`/case-mails/{id}/reply` など）も 403（回帰）。
  - D2：管理者の `/cases/{id}` に「編集」「状態の変更」「AI に読み直してもらう」が無い。
  - D3：A の一般担当者が A の案件を編集・状態の変更できる。管理者を兼ねる人が SES の立場で入っても同じ。
  - D4：`/admin/cases` に［案件を登録］が無い。`ses=none` で受注SES 未設定の案件だけ。
  - E2・E3：`/admin/applications` に A と B の両方のエンジニアの行と `SE-`。`ses=A` の案件・エンジニアの行・件数が、A の担当者の `/ses/applications` と同じ（`data-case`・`data-eg` の並びで比べる）。
  - E5：状態のリンクから `/admin/applications/{c}/{e}` が開き、フォーム（`<form method="post"`）が無く、［応募を開く］がある。一覧に出ない組は 404。
  - F：`/admin/upper` の下の段に「上位調整一覧」「受信メール」。A の書類通過の応募が出て `SE-`。`ses=B` で出ない。
  - G：`/admin/contracts` の右端に `SE-`、`ses=B` で A の契約が出ない、「自動更新」が `/contracts/{id}`。管理者がそこで延長できる（回帰）。
  - H2：SES の 3 つの一覧と実績、`/ses` は今のテストが無修正で通ること（新しいテストでは、A の担当者で開いて `SE-` の列・「SES企業」が出ないことも確かめる）。
  - 4 者：エンジニアで `/admin/...` の新しい道が全部 403（今の `role:admin` のまま）。

## 終わったら（Leo）
park-reviewer → park-tester → commit・push → `park-deploy.sh`（migrate なし）。41_Park-Project の `04_Manuals/管理者` の写し直し、`90_Histories/History.md`、`92_FromJoe/CURRENT.md`。4 章の受注 SES の無い案件の件数と手当ては TEZZO に上げる。

---

# PLAN v0.34.0：SES ダッシュボードの数字の大きさと、未確認・経験票の欄をエンジニア情報へ移す

TEZZO の依頼（2026-12-01「案件一覧のP提G提の数字を『開く』と同じフォントサイズに／『ご本人の確認がまだのエンジニア』は『本人未確認』、『経験票がまだのエンジニア』は『経験票未提出』としてエンジニア画面に移動／エンジニア一覧の下に、左右に中分類で分けて ID と名前（リンク）を列挙」）。解釈と決定は Leo。

> **Leo へ（commit の前に必ず）**：前の計画（v0.31.0 ほか）は、このファイルを書き直したときに外れた。commit の前に park で次を実行し、この下に戻してから commit する。
> ```
> printf '\n---\n\n' >> PLAN.md && git show HEAD:PLAN.md >> PLAN.md
> ```

- プレーヤー：変わるのは PARK窓口担当者・一般担当者（`role:ses`）の `/ses` と `/ses/engineers` だけ（2 人とも同じ見え方）。管理者・エンジニアの画面は変えない。他社に見える・動く変更は無い（自社のエンジニアだけを出す）。
- DB の変更なし（migrate なし）。外部のライブラリなし。メール送信・データ削除なし。

## 受け入れ条件
- AC1 `/ses` の案件一覧で、P堤・G堤の列の数字は 12px（`.btn.small` の［開く］と同じ）。強調の行（`td.num.on`）でも 12px。背景色・太字は今のまま。見送・提案・上位は今のまま（強調の行は 18px）。
- AC2 `/ses` に「ご本人の確認がまだのエンジニア」「経験票がまだのエンジニア」の欄が出ない。「エンジニアを登録しましょう」（自社 0 人）は今のまま。
- AC3 `/ses/engineers` の一番下（`mail-pick` bottom の後）に、左「本人未確認」・右「経験票未提出」の 2 枠（`.grid2`。860px 以下は 1 列）。
- AC4 各枠は 1 人 1 行で `<x-code :v="$e->code" />`＋氏名（`/engineers/{id}` へのリンク）。並びは EG 番号順。
- AC5 対象は自社（`ses_id`）の全エンジニアで、退会済み（`status='left'`）は除く。一覧のページ送り・並び・退会済み表示の切り替えに左右されない。
  - 本人未確認：`self_confirmed_at` が null。
  - 経験票未提出：`engineer_projects` に 1 行も無い。
- AC6 0 人の枠も出して「ありません。」。自社に（退会済みを除いて）エンジニアが 1 人もいないときは 2 枠とも出さない。
- AC7 各枠の頭に短い説明（`muted`）：本人未確認「ご本人がホームで「確認しました」を押すまで、案件に応募できません。」／経験票未提出「経験票がないと、合う案件が届きません。ご本人に声をかけてください。」

## 作り方
1. `resources/views/ses/dashboard.blade.php`：33 行の `@foreach` で最初の 2 つ（`$c->p`・`$c->g`）の `td` に `pg` のクラスを足す（`num pg`／`num pg on`）。56〜62 行（`$unconf` と 2 つのカード）を消す。
2. `public/css/park.css` 606 行（`.case-board td.num.on`）の後に `.case-board td.num.pg { font-size: 12px; }`（`.pg.on` にも効く詳しさにする）。キャッシュは `layouts/app.blade.php` の `?v=filemtime` が効くので、ほかは要らない。
3. `SesController::dashboard`：`noSheet` を消す（`$engs` は「エンジニアを登録しましょう」に使うので残す）。
4. `SesController::engineers`：ページ送りの `$list` とは別に読む。
   - `$mine = DB::table('engineers')->where('ses_id', $sid)->where('status', '!=', 'left')->orderBy('code')->get(['id', 'code', 'name', 'self_confirmed_at']);`
   - `$hasSheet = DB::table('engineer_projects')->whereIn('engineer_id', $mine->pluck('id'))->distinct()->pluck('engineer_id')->flip();`
   - ビューへ `'unconf' => $mine->whereNull('self_confirmed_at')->values()`、`'noSheet' => $mine->reject(fn ($e) => isset($hasSheet[$e->id]))->values()`、`'hasEngs' => $mine->isNotEmpty()`。
5. `resources/views/ses/engineers.blade.php`：40 行（`mail-pick` bottom）の後に `@if($hasEngs)<div class="grid2">` で 2 枚の `<x-card title="本人未確認">`・`<x-card title="経験票未提出">`（AC4・AC6・AC7）。中身は `<ul>` の 1 行 1 人。
6. マニュアル `resources/manuals/ses.md`：86 行「ダッシュボードの「経験票がまだのエンジニア」に名前が出ている方」→「エンジニア情報の一番下の「経験票未提出」に名前が出ている方」。88 行「ダッシュボードの「ご本人の確認がまだのエンジニア」に出ます」→「エンジニア情報の一番下の「本人未確認」に出ます」。ほかのマニュアル（`ses-steps.md` など）に同じ語があれば同じく直す（grep「確認がまだのエンジニア」「経験票がまだ」）。
7. 版：`config/park.php` を `v0.34.0`、版を見るテスト（`v0.33.0` を grep）を全部直す。README の版の節に 1〜2 行。
8. `php artisan test` を全部通す。SES でログインし、`/ses` の P堤・G堤と［開く］、`/ses/engineers` の下の 2 枠を開いて確かめる（スクリーンショット。できなければ「作ったが未確認」）。

## テスト
- 直す：`EmptyStateTest` 217・279 行 → `/ses` は `assertDontSee('経験票がまだのエンジニア')`、`/ses/engineers` で `assertSee('経験票未提出')`。`ParkTest` 220 行 → `/ses/engineers` で `assertSee('本人未確認')`。`ParkTest` 382 行（`park:status` の文）と `Todo.php` の「本人の確認がまだ」は変えない。
- 足す（`tests/Feature/V0340SesEngineerNoticeTest.php`。架空の名前・`@example.test`）：
  - AC1：P堤 > 0 の強調の行がある `/ses` の HTML で、P堤・G堤の `td` に `pg`、見送以降の `td.num` には無い。
  - AC2：`/ses` に旧見出し 2 つも新見出し 2 つも無い。
  - AC3〜AC5：自社に 未確認・経験票なし・両方そろった・退会済み（未確認かつ経験票なし）を 1 人ずつ、他社に未確認を 1 人。自社を 21 人以上にして `/ses/engineers?page=2` でも 2 枠の中身が同じ。各枠に該当者の EG- と `/engineers/{id}` のリンク。そろった人・退会済み・他社の人は出ない。
  - AC6：全員そろった企業で 2 枠とも「ありません。」。エンジニア 0 人の企業では枠が出ない。
  - 一般担当者でも同じ表示。

## 終わったら（Leo）
park-reviewer → park-tester → commit・push → `park-deploy.sh`（migrate なし）。41_Park-Project の `04_Manuals/SES` の写し直し、`90_Histories/History.md`、`92_FromJoe/CURRENT.md`。

---

# PLAN v0.31.0：SES の契約一覧を「エンジニア契約状況一覧」（261201 の Excel「契約」シート）の形にする

TEZZO の依頼（2026-12-01「契約をこのEXCELの契約シートの形にして」）。見本の画像：C:\Users\rock\AppData\Local\Temp\xk\c.png。決定は Leo。

## 仕様
- 対象は `/ses/contracts`（PARK窓口担当者・一般担当者）だけ。`/admin/contracts`・契約の詳細・見える範囲・操作の権限は変えない。外部ライブラリなし。
- 帯とメニューの名前（ブラウザのタブ名も）は「エンジニア契約状況一覧」。題の行は今どおり企業の ID と名前。
- チェック「契約期間中」（status=active）「契約終了」（status=ended）。作り・色・動きは `ses/applications` の `board-filter`（`f`・`state[]`、はじめは両方入り、押すとすぐ絞る）と同じ。
- 表は `ses/applications` の `apply-sheet` と同じ見た目（白地・黒細枠・1行で切って title に全文）。ボタン・札は置かない。列は順に：
  ID（案件の CA-、`x-code`）｜案件（`/cases/{id}` への文字リンク）｜必須項目（`skill_items` を「、」）｜EG-ID（`x-code`）｜氏名（今の所属が自社なら `/engineers/{id}` へリンク、移った人は文字だけ）｜契約締結日（`created_at` の日付）｜業務開始日（`start_date`）｜今契約（始）｜今契約（至）（`end_date`）｜契約条件｜契約満了日｜右端に見出しも中身も空の枠の列。
- 日付は見本と同じ YYYY-MM-DD（`fmt_date` が別の形なら、この一覧だけ見本の形にする）。日付と契約条件・満了日は中央寄せ。
- 契約条件：「自動更新」固定の文字で、`/contracts/{id}` へのリンク（`a.apply-link`。詳細へ行く道）。
- 契約満了日：status=ended なら `end_date`、それ以外は「ー」。
- 今契約（始）：新しい列 `contracts.term_start`（date、nullable。migration を足す）があればそれ。無ければ、延長 0 回は `start_date` の月の1日、延長ありは `end_date` の月の2か月前の1日（ただし `start_date` の月の1日より前にしない）。`end_date` が無ければ `start_date` の月の1日。
- `Workflow::extendContract` は、延長のとき `term_start` に前の `end_date` の翌日を入れる（前の end_date が無ければ今日）。
- 並びは status、案件の CA 番号、EG 番号（見本が番号順）。0件のときは1行の案内。件数は今の画面と同じくらいの小さい文。
- `config/park.php` の版を v0.31.0 にし、版を確かめるテストも直す。`resources/manuals` に契約一覧の説明があれば合わせる。
- テスト：列の並び・チェックの絞り込み・他社の契約が出ない・今契約（始）の4通り・延長で term_start が入る・満了日。架空の名前と `@example.test`。

---

# PLAN v0.29.0：SES の「エンジニア応募状況一覧」を見本どおりに作り直し、操作は新しい詳細画面へ

TEZZO の依頼（2026-11-30「選考・応募の画面が（見本と）全く違うので作り直して」＋見本の画像 excel.png）を、park-implementer がそのまま作れる形にした計画。決定は Leo（下の 1 章の D1〜D7 は変えない）。

> **Leo へ（commit の前に必ず）**：前の計画（v0.28.0 ほか）は、このファイルを書き直したときに外れた。commit の前に、park で次を実行して、この下に戻してから commit する（中身は `HEAD` の PLAN.md そのまま）。
> ```
> printf '\n---\n\n' >> PLAN.md && git show HEAD:PLAN.md >> PLAN.md
> ```

- プレーヤーは 4 つ：**管理者・PARK窓口担当者・一般担当者・エンジニア**。一覧と新しい詳細画面を開けるのは PARK窓口担当者と一般担当者（`role:ses`）。2 人の見え方・できることは同じ。管理者（`/admin/applications`）とエンジニア（`/eg/applications`）の画面は変えない（どちらも `/ses/...` は今までどおり 403）。
- DB の変更なし（migrate なし）。外部のライブラリは足さない。テストは架空の名前・`@example.test`。
- commit・push・公開版への反映は Leo。メールの送信・データの削除はしない。
- **他社に見える・動く変更は無い**（画面の組み替えだけ。見える範囲・操作の権限は v0.27.0 と同じ）。

## 0. コードで確かめた今の形

- 一覧：`SesController::applications`（`f`・`state[]`・`page` を読む）→ `ApplyBoard::page($u, $state, $page)` → `resources/views/ses/applications.blade.php`。表は `table.case-board.apply-board`、案件の行 `tr.apply-case[data-case]`、エンジニアの行 `tr.apply-eg[data-eg]`。エンジニアの行に、札（`.badge`）・進み具合・「問合せ履歴」（`<details>`）・操作（`td.apply-ops`：提案メール／PV 問い合わせ／受注 SES に提案を頼む／返事の記録／やり取り／応募を開く／下書き／送ったメール／選考の記録を始める／案件を開く／説明文）が全部入っている。表の下に「表の見方」。
- 行の中身は `ApplyBoard::row()` が作る（`state`・`cm`・`app`・`pm_draft`・`pm_sent`・`pm_questions`・`result`・`outcome`・`handoff_at`・`reason`・`by`・`history`・`thread_n`・`show_history`・`has_thread`・`can_thread`・`can_act`・`own`・`eg_state`）。`fill()` は private。
- 一覧へ戻す仕組み：`CaseMailController::appsBack()`（`back=apps` のとき、`f`・`state`・`page` を許した値だけで組み直して `/ses/applications?...`）。使っているのは `reply`・`handoff`。`submitted` は `/applications/{id}` へ、`provider-draft`（`ProviderMailController::fromCaseMail`）は `/provider-mails/{id}` へ移る。
- レイアウト：`/ses/applications/...` は `str_starts_with($path, '/ses/')` で「選考・応募」タブが選択中になる。帯（`$bands`）と題の行の企業 `id_title` は、`/ses/applications` ちょうどのときだけ。題の右の［← 戻る］は、ビューから `ttlBack` を渡せば、その URL へ。
- 版：`config/park.php` は `v0.28.0`。版を確かめるテストが多数（`v0.28.0` を grep）。

## 1. 決定（Leo。変えない）

- D1 一覧は見本の組み立てそのまま：今の帯「エンジニア応募状況一覧」、赤太字の「進捗案件」「終了案件」チェック、白地に黒い細枠の表（ヘッダー行も白）。列は ID／案件（4 列ぶん）／必須項目／案件受信日／返信期日／案件始動日／提案／検討／見送／応募。案件名・必須項目は 1 行で切る（…）。
- D2 エンジニアの行は 4 マスだけ：EG ID｜名前｜状態｜問合せ履歴。EG ID は案件の 4 列のうち 2 列目から（1 列目は字下げ）、問合せ履歴は必須項目の列。ID 列・字下げ・案件受信日より右は、枠も色も無い空白。札・ボタン・入力欄・補足文・進み具合・見送り理由は一覧に出さない。
- D3 状態は文字（応募依頼／問合せ／応募作成／応募／見送り）で、押すと詳細画面 `/ses/applications/{case}/{engineer}` へ。「問合せ履歴」は履歴があるとき（`show_history`）だけ文字を出し、押すと詳細画面の `#history` へ。
- D4 今の一覧の行の操作・情報は全部、詳細画面へ移す。権限の条件（`can_act`・`can_thread`・`own`・`$isSource`・案件が `open` か、など）は今のビューの条件をそのまま写す。見本の下の注記は、詳細画面の状態ごとの短い案内に使う。
- D5 「表の見方」は外す。10 件ずつのページ送りは残し、件数の文は小さく。
- D6 詳細画面からの操作のあとは詳細画面に戻る。［← 戻る］は一覧の同じチェック・ページへ。
- D7 `ApplyBoard` の数え方・状態の決め方・見える範囲は変えない。DB の変更なし。

## 2. 仮定（Leo の判断で変えてよい）

- U1 詳細画面の題（`<h1>`）は案件の `id_title($c->code, $c->title)`（例 `CA-000002　物流会社向け…`）。その下にエンジニアを `<x-code :v="$g->eg_code" />`＋名前で出す（ID と名前は必ずセット）。帯は出さない。
- U2 一覧の名前は、今と同じく自社の今の所属なら `/engineers/{id}` への文字のリンク、移った人は文字だけ。案件名も `/cases/{id}` への文字のリンク（ボタン・札ではないので D2 に反しない）。
- U3 状態の文字・「問合せ履歴」の文字は、色を付けない下線のリンク（`a.apply-link`。文字色は黒のまま）。
- U4 一覧から詳細へのリンクには、今のチェックとページを付ける（`?f=1&state[]=progress&page=2` など。はじめの状態＝チェック全部入り・1 ページ目なら何も付けない）。詳細画面はこれを許した値だけで読み直し、［← 戻る］と、フォームの hidden に使う。
- U5 ［提案メールを作る］［PVに問い合わせる］は、今どおり下書きの画面（`/provider-mails/{id}`）へ移る（書くための画面なので、D6 の「戻る」の対象外）。下書きの画面の戻り方は変えない。
- U6 ［選考の記録を始める］は、詳細画面から押したときは詳細画面へ戻り、文は「応募したことを記録しました。面談依頼が来たら、［応募を開く］の「面談依頼が来た」に入れてください。」。詳細画面以外（`back` なし）からは今どおり `/applications/{id}`。失敗（`RuntimeException`）のときも、詳細画面から押したなら詳細画面へ（`bad`）。
- U7 一覧の `back=apps`（一覧へ戻す）は、一覧からフォームが無くなっても受け付けを残す（ほかの画面からの影響を避ける。今のテスト C3 を残す）。

## 3. 受け入れ条件（AC）

### A 一覧（`/ses/applications`）
- A1 PARK窓口担当者・一般担当者で開くと、題の行は企業の `id_title`、帯「エンジニア応募状況一覧」、その下に赤太字の「進捗案件」「終了案件」チェック（はじめは両方入り。押すとすぐ絞る）。
- A2 表は `<table class="apply-sheet">`。見出しは `ID｜案件（colspan=4）｜必須項目｜案件受信日｜返信期日｜案件始動日｜提案｜検討｜見送｜応募`。白地・黒い細枠。
- A3 案件の行（`tr.apply-case[data-case]`）：`<x-code>`（CA-）、案件名（colspan=4、1 行で切る、`title` 属性に全文）、必須項目（`skill_items` を「、」で、1 行で切る、`title` 属性に全文）、3 つの日付（`fmt_date`。空は空欄）、件数 4 つ（`n_total`・`n_review`・`n_skip`・`n_applied`）。
- A4 エンジニアの行（`tr.apply-eg[data-eg]`）は 13 列ぶんで、枠のあるマスは 4 つだけ：`<x-code>`（EG-）／名前（U2）／状態の文字（`ApplyBoard::LABELS`。`/ses/applications/{case}/{eg}`＋U4 のクエリへのリンク）／問合せ履歴（`show_history` のときだけ「問合せ履歴」の文字。同じ詳細 URL＋`#history`）。前の 2 マス（ID 列・字下げ）と後ろの 7 マスは `td.blank`（枠なし）。
- A5 エンジニアの行に出さないもの：`.badge`、`<form>`、`<input>`、`<select>`、`<button>`、`class="btn`、`<details>`、`apply-progress`、「理由：」、「先方の結果」「最後の結果」、AP- の番号、`eg_state`（退会・休止）の補足、説明文（`muted`）。
- A6 並び・件数・0 件の文・10 件ずつ・ページ送りは今と同じ。件数の文「全n件（10件ずつ）」は `p.apply-count`（小さい字）。
- A7 「表の見方」（`board-help`）は出ない。

### B 詳細画面（`/ses/applications/{case}/{engineer}`。新しい）
- B1 開ける条件：その案件×エンジニアが、開いた人の一覧（`ApplyBoard` の見える範囲。チェック・ページは関係なし）に出る組であること。出ない組（他社のエンジニア・返事も応募も無い・他社の下書きの案件・数字でない）は 404。管理者・エンジニアは 403、ログインしていなければログインへ。
- B2 題は U1。右の［← 戻る］は一覧（U4 の同じチェック・ページ）。上のタブは「選考・応募」が選択中。
- B3 「案件」の欄：CA-＋案件名（`/cases/{id}` へ）、必須項目（全文）、案件受信日・返信期日・案件始動日。
- B4 「エンジニア」の欄：EG-＋名前（U2）、`eg_state` があれば小さく（退会・休止）。
- B5 「状態」の欄：状態の札（`ApplyBoard::LABELS`・`TONES`）と、状態ごとの短い案内（見本の注記から）：
  - 応募依頼：「担当者がプロバイダーへの提出を検討します。疑問があればプロバイダー・エンジニアに問い合わせ、よければ［提案メールを作る］で提案のメールを作って送ります。」
  - 問合せ：「担当者かプロバイダーへ問い合わせます。答えが出たら、応募依頼か見送りを選んで［記録］します。問い合わせた中身は、下の問合せ履歴に残ります。」
  - 見送り：「本人か担当者が見送りました。理由は下のとおりです。」
  - 応募作成：「応募（またはプロバイダーへの提案のメール）を作っていて、まだ送っていません。」
  - 応募：「プロバイダーへ出しました。その後の進み具合は下のとおりです。」
- B6 「進み具合」（応募のとき）：AP-（`/applications/{id}` へ）＋`badge('appStatus')`、先方の結果、最後の結果（今の `apply-progress` の中身そのまま）。
- B7 「見送り理由」（見送りのとき）：「理由：{reason}（{by}）」。
- B8 「次の操作」：今の `td.apply-ops` の中身を、条件ごとそのまま写す（提案メールを作る／PVに問い合わせる／受注 SES に提案を頼む＋ひとこと／募集を終えた案件の文／やり取り／返事の選択と［記録］／説明文 2 つ／案件を開く／応募を開く／下書きを開く／送ったメール／受注 SES に提案を頼みました（日付）／受注 SES が進めています／選考の記録を始める）。違いはフォームの hidden を `back=apply`＋`case`＋`eg`＋U4 の値にすることだけ。
- B9 「問合せ履歴」（`id="history"`）：今の `<details>` の中身（返事の記録・PV への問い合わせ・やり取りの件数とリンク）を、折りたたまず並べる。`show_history` が偽なら「問合せ履歴はありません。」。
- B10 他社のエンジニア・他社の企業名・金額・他社の要点は出ない（今の一覧と同じ範囲）。

### C 戻り先
- C1 詳細画面から［記録］（`/case-mails/{id}/reply`）・［受注 SES に提案を頼む］（`/handoff`）・［選考の記録を始める］（`/submitted`）を押すと、`/ses/applications/{case}/{eg}`（U4 のクエリ付き）へ戻り、今と同じ文が出る（`submitted` は U6）。
- C2 戻り先は、許した値だけで組み直す：`case`・`eg` は 1 以上の整数、`f` は `'1'` のときだけ、`state` は `progress`・`ended` だけ、`page` は 2 以上の整数だけ。`back` がほかの値・外の URL なら今の戻り先。`role` が `ses` でなければ今の戻り先。
- C3 `back=apps`（一覧へ）は今どおり（U7）。

### D 変えないもの
- D-1 `ApplyBoard::page()` の件数・状態・並び・見える範囲（V0270 の K2・A4・B 系テストがそのまま通る）。
- D-2 管理者の `/admin/applications`・エンジニアの `/eg/applications`。

### E 版・マニュアル
- E1 `config/park.php` を `v0.29.0`。版を見るテスト（`v0.28.0` を grep した全部）を `v0.29.0` に。
- E2 SES のマニュアル 2 つを直す（6 章）。

## 4. 作り方（ステップ）

1. **`ApplyBoard`**（数え方は触らない）
   - `public static function query(array $in): array` を足す：U4・C2 の規則で `['f' => 1, 'state' => [...]]`（`f` のときだけ）と `['page' => n]`（2 以上のときだけ）を返す。`$in` は `$r->all()`／`$r->query()` を想定（配列・文字の混じりでも落ちない）。
   - `public static function listUrl(array $q): string`（`/ses/applications`＋`http_build_query`）と `detailUrl(int $case, int $eg, array $q): string`（`/ses/applications/{case}/{eg}`＋クエリ）。
   - `public static function pair($u, int $caseId, int $egId): ?array` を足す：`page()` と同じ `$ids`（`mails($sid)` と自社の `applications`）に `$caseId` があり、同じ下書きの条件で案件が読めるときだけ、その案件に `ended` を付けて `fill($u, collect([$c]))` し、`$c->egs` から `engineer_id === $egId` を探す。無ければ null。返すのは `['case' => $c, 'eg' => $g]`。
2. **ルート**：`routes/web.php` の SES のグループ（`/applications` の下）に `Route::get('/applications/{case}/{eg}', [Ses::class, 'application'])->whereNumber(['case', 'eg']);`。
3. **`SesController`**
   - `applications()`：今のまま＋ビューに `q`（`ApplyBoard::query($r->query())`）を渡す。
   - `application(Request $r, int $case, int $eg)`：`ApplyBoard::pair()` が null なら `abort(404)`。`q` を作り、ビュー `ses.application` に `c`・`g`・`q`・`isSource`（`CaseMail::canSend($u, $c)`）・`back`（`listUrl($q)`）・`keep`（hidden 用：`['back' => 'apply', 'case' => $case, 'eg' => $eg] + $q`）を渡す。
4. **`CaseMailController`**：`appsBack()` を `applyBack(Request $r): ?string` に広げる。`role !== 'ses'` は null。`back === 'apps'` は今の動き（中身を `ApplyBoard::listUrl(ApplyBoard::query($r->all()))` に置き換えてよい。今のテスト C3 の URL の形 `?f=1&state%5B0%5D=progress` と `?page=3` が変わらないこと）。`back === 'apply'` は `case`・`eg` が 1 以上の整数のときだけ `ApplyBoard::detailUrl(...)`。`reply`・`handoff` は呼び名を替えるだけ。`submitted` は、成功・失敗の両方で `applyBack()` があればそこへ（U6 の文）。
5. **一覧のビュー** `resources/views/ses/applications.blade.php` を作り直す（A1〜A7）。
   - `<colgroup>` で 13 列の幅を決める（目安：ID 110・字下げ 120・EG ID 120・名前 120・状態 110・必須項目 330・日付 3 つ 105・件数 4 つ 46）。
   - 案件の行・エンジニアの行は A3・A4。hidden の `$keep` とフォームは全部消す。`<details class="board-help">` も消す。
   - ページ送りのリンクは今のまま（`$q` を使う）。件数は `<p class="apply-count">`。
6. **詳細のビュー** `resources/views/ses/application.blade.php`（新しい）：`@extends('layouts.app', ['title' => id_title($c->code, $c->title), 'ttlBack' => $back])`。B3〜B9 を `section.card` などの今の部品で縦に並べる。B8 は今の一覧の 54〜120 行を写し、`$keep`・`$filtered`・`$state` の hidden を `@foreach($keep as $k => $v)` 1 つに替える（`state` は配列なので `state[]` で出す）。
7. **CSS** `public/css/park.css`：`.apply-board`・`.apply-progress`・`.apply-history`・`.apply-ops` の一覧用の指定を消し、`table.apply-sheet` を足す。
   - `table-layout: fixed; border-collapse: collapse; background: #fff; font-size: 13px; width: 1450px;`、`th, td { border: 1px solid #222; padding: 6px 7px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }`、`th { background: #fff; font-weight: 400; text-align: left; }`（件数の見出しは中央）、日付は右寄せ、件数は中央。
   - `td.blank { border: none; background: transparent; }`、`a.apply-link { color: inherit; text-decoration: underline; }`、`.apply-count { font-size: 12px; }`。詳細画面の操作の並び用に `.apply-ops` 相当は詳細のクラス（例 `.apply-detail .ops`）で残す。
   - `.apply-filter label`（赤太字）は残す。
8. **版**：`config/park.php` を `v0.29.0`、版のテストを全部直す（E1）。
9. **README**：96 行の節の下に v0.29.0 を 2〜3 行（一覧は 4 マス、操作は `/ses/applications/{case}/{eg}`、戻り先は `back=apply`）。
10. **マニュアル**（6 章）。
11. **テスト**（5 章）→ `php artisan test` を全部通す。
12. **画面で確かめる**：SES のログインで一覧と詳細を開き、見本（帯・赤のチェック・白い表・4 マスの行・左右の空白）と並べて確かめる（スクリーンショット）。確かめられなければ「作ったが未確認」と書く。

## 5. テスト（`tests/Feature/V0270ApplyBoardTest.php` を直し、`V0290ApplyDetailTest.php` を足す）

道具：V0270 の `mail`・`app_`・`pm`・`board`・`egRow` を使う。`table_()` の正規表現は `<table class="apply-sheet">` に。詳細を開く道具 `detail($case, $eg, $as, $query='')` を足す。

V0270 の直し（数え方のテストはそのまま。画面の中身を見るテストは、見る場所を詳細画面に移す）：
- `test_a1_a3_a9…`：見出しの並びは同じ。`<summary>表の見方</summary>` が**無い**ことに。`v0.29.0`。
- `test_a4_a5_k3…`：札の正規表現を、状態の文字のリンク（`class="apply-link" href="…/ses/applications/{case}/{eg}"…>応募依頼</a>`）に。
- `test_a6…`・`test_k9…`・`test_c2_*`・`test_33…`（画面の部分）・`test_c4…`・`test_c5…`・`test_d1…`（D3 の部分）・`test_d3…`・`test_b4_moved…`（AP のリンク・`<form` 無し）：中身の確認を `detail()` の HTML に移す（期待する文字・URL は同じ）。`test_d1` の `<summary>問合せ履歴</summary>` は `id="history"` に、`test_d3` は「問合せ履歴はありません。」に。`test_c4` の `<details class="apply-history">` は `id="history"` に。
- `test_c2_partner…`：一覧からの handoff（`back=apps`）の戻り先の確認は残す（U7）。

V0290（新しい）：
- AC-A2/A4/A5：返事・応募・見送り・問合せ（履歴あり）・パートナーの行・移った人をそろえ、各エンジニアの行で、`<td` のうち `class="blank"` でないものが 4 つ、`badge`・`<form`・`<button`・`<details`・`btn`・「理由：」・AP- の番号・「先方の結果」が無い。問合せ履歴の文字は `show_history` のある行だけ、リンク先は詳細＋`#history`。
- AC-A4/U4：`?f=1&state[]=progress&page=2` で開いた一覧（11 件以上用意）の状態のリンクに、同じクエリが付く。はじめの状態のリンクにはクエリが付かない。
- AC-A7：`board-help` が無い。`apply-count` がある。
- AC-B1：自社の組は 200（PARK窓口担当者・一般担当者とも）。他社のエンジニアの組・返事なしだけの組・他社の下書き案件の組・無い id は 404。管理者・エンジニアは 403。ログアウトはリダイレクト。他社（B 社）から A 社の組は 404。
- AC-B2：`<h1>` が `CA-…　案件名`、［← 戻る］の href が一覧（クエリ付き）、`EG-…` と名前がある。
- AC-B5：5 つの状態それぞれで、案内の文が出る。
- AC-B8：v0.27.0 の `test_c2_source_buttons`・`test_c2_partner_row_handoff_and_k10`・`test_c2_neither_side…` と同じ条件で、ボタン・文が詳細画面に出る／出ない。hidden に `back=apply`・`case`・`eg` がある。
- AC-C1：詳細から `reply`（`back=apply, case, eg, f=1, state=[progress], page=2`）→ `/ses/applications/{case}/{eg}?f=1&state%5B0%5D=progress&page=2` へ、文「返事を記録しました。」。`handoff` も同じ（パートナーの B 社で）。`submitted` → 詳細へ（U6 の文）。二重に押しても応募は 1 件。
- AC-C2：`case=abc`・`eg=0`・`page=-1`・`state[]=https://evil.example`・`back=https://evil.example` で、外へ出ない（決まりの形か、今の戻り先）。他社・管理者・エンジニアの POST は今どおり 403。
- AC-B10：v0.27.0 の `test_b2_b3…` と同じデータで、詳細画面の HTML に他社の名前・イニシャル・EG-・企業名・金額・PV 名が無い。
- AC-D-1：`ApplyBoard::page()` の件数（`test_a4_a5_k3` の数）が変わらない。管理者の `/admin/applications` は「選考・応募情報」のまま。
- E1：版。

`ParkTest`・`EmptyStateTest` の `/ses/applications` は 200 のままか確かめる（0 件の文は同じ）。

## 6. マニュアル（`resources/manuals/`。写しは Leo が 41_Park-Project の `04_Manuals/SES` へ）

- `ses.md` の「6. 選考の状況」：
  - 一覧は「案件の行の下に、エンジニアの行（EG ID・名前・状態・問合せ履歴）」とだけ書く。
  - 「状態の文字を押すと、その人の詳細画面が開きます。進み具合・見送りの理由・次の操作・問合せ履歴は、詳細画面に出ます。」を足す。
  - 「次の操作（行の右の欄）」→「次の操作（詳細画面）」、「返事の記録：問合せ・見送りの行では」→「詳細画面で」、「問合せ履歴：押すと…見られます」→「一覧の『問合せ履歴』を押すと、詳細画面の問合せ履歴の所が開きます」。「表の下の『表の見方』にも、同じ説明があります。」は消し、「詳細画面に、状態ごとの短い案内が出ます。」に。
  - 「操作のあとは、詳細画面に戻ります。［← 戻る］で、同じ絞り込み・ページの一覧に戻ります。」を足す。
- `ses-steps.md`：
  - 4-17 の手順 2〜7 の頭に「状態の文字を押して詳細画面を開き、」を入れる。7 は「一覧の『問合せ履歴』を押すと、詳細画面のこれまでの返事と問い合わせが見られます」に。
  - 135・139 行の「エンジニア応募状況一覧で、その人の［応募を開く］」→「エンジニア応募状況一覧で、その人の状態を押し、詳細画面の［応募を開く］」。

## 7. 終わったら（Leo）

- park-reviewer → park-tester → commit・push → `park-deploy.sh`（migrate なし）。
- 41_Park-Project：`04_Manuals/SES` の写し直し、`90_Histories/History.md`、`92_FromJoe/CURRENT.md`。

---

# PLAN v0.28.0：SES・担当者の「上位調整一覧」（/ses/upper を新しく作る）

TEZZO の依頼（2026-11-30「上位調整はこういう画面」＋ 261130_上位調整.xlsx）を、park-implementer がそのまま作れる形にした計画。

> **Leo へ（commit の前に必ず）**：前の計画（v0.27.0・v0.23.0）は、このファイルを書き直したときに外れた。commit の前に、park で次を実行して、この下に戻してから commit する（中身は `HEAD` の PLAN.md そのまま）。
> ```
> printf '\n---\n\n' >> PLAN.md && git show HEAD:PLAN.md >> PLAN.md
> ```

- プレーヤーは 4 つ：**管理者・PARK窓口担当者・一般担当者・エンジニア**。この画面を開けるのは PARK窓口担当者と一般担当者（`role:ses`。担当者を兼ねる管理者は担当者の立場のとき）。2 人の見え方・できることは同じ。管理者の画面（`/admin/inbound`・`/admin/applications`）は変えない。エンジニアはこの画面を開けない。
- 外部のライブラリは足さない。名前・メール・合言葉はこのファイルにもテストにも書かない（テストは架空の名前、`@park.example`）。
- commit・push・公開版への反映（migrate を含む。今回は `interviews` に列を 5 つ足すだけ）は Leo。**メールの一斉送信・データの削除はしない**。

## 0. コードで確かめた今の形

- 今の「上位調整」タブ：`layouts/app.blade.php` 13 行（管理者 `['/admin/inbound', '受信メール']`）・24 行（SES `['/inbound', '返信メール']`）。帯は 179 行 `$bands` の「上位調整情報」。題の行を企業の `id_title` にする一覧は 169 行。`/provider-mails/*` は 65 行でこのタブを選択中にする。2026-11-30 の TEZZO の決定「上位調整は今はボタンがあるだけでよい（中身は順にやる）」の、その中身が今回。
- 選考の今の仕組み（作り直さない）：
  - 応募 `applications`（AP-）。状態 `applied → submitted（書類提出）→ doc_passed（書類通過）→ interview（面談調整）→ interviewed（面談済み）→ won（成約）`、ほかに `rejected`・`withdrawn`。出来事は `application_events`。**`applications.ses_id` はエンジニアの所属の企業**で、`Perms::app` は「管理者・その企業の担当者・本人」だけ。
  - 「書類通過より先」＝`CaseBoard::UPPER`（`doc_passed, interview, interviewed, won`）。SES ダッシュボードの「上位」の数もこれ（v0.26.0）。
  - 面談 `interviews`：`round`・`scheduled_at`（空可）・`place`・`result`（pending／pass／fail）・`feedback`・`qa_json`（面談スクリプト）・`eg_memo`・`request_note`（先方が確かめたいこと。スクリプトの材料）・`created_at`。作るのは `Workflow::scheduleInterview`（`POST /applications/{id}/interview`。日時が空でも作れ、本人に「面談が決まりました」と知らせる）、結果は `Workflow::interviewResult`（`POST /interviews/{id}/result`。fail は応募を見送りにする）。
  - 成約・契約：`Workflow::makeContract`（`POST /applications/{id}/contract`、応募の詳細の「成約を記録」［成約にする］。`interview`・`interviewed` のときだけ出る）。**ここで初めて `contracts`（CT-）の行ができ、`/ses/contracts` に出る**。同じ応募の 2 回目は断る。終了は `endContract`（`status='ended'` にするだけで消さない）。`/ses/contracts` は終了した契約も出す。契約の行を消す画面は無い。
  - PV（プロバイダー）とのやり取り：`provider_mails`（受注 SES の担当者が作る。`reply` interested／question／declined、`status` draft／sent）。PV からの返事は `inbound_mails`（`sender_kind='provider'`）。見える範囲は `Inbound::query($u)`（PV の返事は案件の今の受注 SES と管理者だけ）。先方の結果は `case_mails.result`（`CaseResult`）。
- PV は PARK にログインしない。PV の「承認」を PARK に入れる今の操作は、応募の詳細の［書類が通過した］（`status=doc_passed`）。
- 版：`config/park.php` は `v0.27.0`。

## 1. 仮定（仮置き。Leo の判断で変えてよい）

- U1 **「PV が承認した時点」＝応募が書類通過（`doc_passed`）に達した時点**。入口の条件は「自社の AP（`applications.ses_id = 自社`）で、今の状態か出来事のどれかが `CaseBoard::UPPER` にある」。ダッシュボードの「上位」と同じ物差し。その後に見送り・辞退・終わった契約になっても、履歴として出し続ける。
- U2 **出すのは自社のエンジニアの応募だけ**。他社が受注 SES の案件に自社のエンジニアが出た応募も出す（応募は自社のものなので）。自社が受注 SES の案件でも、他社のエンジニアの応募は出さない（今の `Perms::app` と同じ。パートナーの人は AP が無く面談の記録もないため、今の仕組みでは出す物が無い）。→ 末尾の「TEZZO に確かめる点」1。
- U3 **面談の記録の持ち方**：`interviews` 1 行＝記録 1 件。足す列は `title`（タイトル。面談の相手など）・`cand1`〜`cand3`（第一〜第三候補。自由な文）・`style`（`online`／`onsite`／空）。**主旨＝今の `request_note`**、**結果＝今の `feedback`**（と `result` の通過／見送り）。種別は `round` から「一次面談／二次面談／三次面談…」（4 以上は「n 次面談」）。`scheduled_at` が空で `result='pending'` の間は「〇次面談依頼」で日付は「ー」、日時が入ると「〇次面談」と日時の日付。
- U4 候補は日付の部品にせず自由な文（例「12/03 14:00〜15:00」）。先方の候補は幅のある書き方が多いため。
- U5 **問合せの記録**：その案件×エンジニアの、自社が送った PV への問い合わせ（`provider_mails.reply='question'`・`status='sent'`・`ses_id=自社`）と、自社に見える PV からの受信メール（`Inbound::query($u)` かつ `sender_kind='provider'`）を、1 通 1 件で出す。種別「問合せ」、日付は送信日／受信日、ラベル「ー」、内容は［問合せ履歴］（`/provider-mails/{id}`・`/inbound/{id}` へ）。この画面から問合せを新しく書く入口は作らない（今の［PVに問い合わせる］（エンジニア応募状況一覧・案件の画面）を使う）。
- U6 **契約の記録**：契約（CT-）があれば 1 件。種別「契約」、日付は開始日、内容は CT- のリンク・期間・状態（稼働中／終了）。金額は出さない。
- U7 **「契約する」**：今の［成約にする］の名前を［契約する］に変える（応募の詳細の見出しも「契約する」）。上位調整一覧の行の［契約する］は、応募の詳細のそのフォームへのリンク（`/applications/{id}#contract`）。中身（金額・開始日・終わり）は今の `makeContract` のまま。注記「契約するで初めて契約に表示される」「過去の契約も履歴として残る」は**今の作りと同じ**（新しく作る物は無い）。
- U8 「面談依頼を記録」は今の応募の詳細のフォーム（`/applications/{id}#interview`）に、タイトル・候補 3 つ・オンライン／実地を足す。日時は空のままでよい（依頼の状態）。日程が決まったら、面談の画面の新しい「日程・候補」で日時を入れる。
- U9 記録の並び：記録した時刻の新しい順（面談＝`created_at`、問合せ＝送信・受信の日時、契約＝`created_at`）。日付の欄に出すのは U3・U5・U6 の日付。Excel の例（二次面談依頼 → 問合せ 11/22 → 一次面談 11/18）がこの順になる。
- U10 帯は「上位調整一覧」（今の `role-hero slim`。画像は足さない）。案件は `cases.id` の大きい順に 10 件ずつ。進捗／終了のチェックは Excel に無いので作らない。
- U11 今の「返信メール」（`/inbound`）は消さず、上位調整のタブの 2 つ目に置く（タブを押すと上位調整一覧、下の段に「上位調整一覧」「返信メール」）。管理者のタブ（受信メール）と帯は変えない。

## 2. 受け入れ条件（AC）

### A 画面の形
- A1 PARK窓口担当者・一般担当者が上のタブ「上位調整」を押すと `/ses/upper` が開く。題の行は企業の `id_title`（例 `SE-000011　…`）、その下に帯「上位調整一覧」。下の段に「上位調整一覧」「返信メール」が出て、「返信メール」は今の `/inbound`。
- A2 表の見出しは「ID｜案件（4 列分）｜必須項目（2 列分）｜案件始動日」。
- A3 案件の行：`<x-code>`（CA-）、案件名（`/cases/{id}` へのリンク）、必須項目（`skill_items($c->required_skills)` を「、」でつなぐ）、案件始動日（`fmt_date`、空なら空欄）。
- A4 案件の行の下に、字下げでエンジニアの行。左に `<x-code>`（EG-）＋氏名（`/engineers/{id}` へのリンク）、その下に AP- のリンクと応募の状態（`badge('appStatus', …)`）。氏名の欄は、その人の記録の行の数だけ縦に結合（`rowspan`）。並びは EG- の順（`sort_reg`）。
- A5 右に記録を新しい順に積む（U9）。1 件は「種別｜日付」（記録の行ぶん縦に結合）＋右に「ラベル：内容」の行。
  - 面談依頼：タイトル／候補（「第一候補：…　第二候補：…　第三候補：…　オンライン」。空の候補は「未定」、形式が空なら出さない）／主旨。
  - 面談（日時あり）：タイトル／日時（`fmt_dt`）・場所／主旨／結果（`result` が pending 以外のとき。`badge('ivResult', …)`＋`feedback`）。
  - 問合せ：ー｜［問合せ履歴］（見出しの色のボタン）。
  - 契約：契約｜`<x-code>`（CT-。`/contracts/{id}` へ）・期間・`badge('contractStatus', …)`。
  - 記録が 0 件の人は「まだ記録はありません。」の 1 行。
- A6 エンジニアの行の操作（氏名の欄の下に小さなボタン）：［応募を開く］（`/applications/{id}`）／応募が `PipelineController::OPEN` のとき［面談依頼を記録］（`/applications/{id}#interview`）／状態が `interview`・`interviewed` で契約が無いとき［契約する］（`/applications/{id}#contract`）／面談の記録ごとに［開く］（`/interviews/{id}`。日程・候補・結果はそこで直す）。
- A7 10 件ずつ。11 件目からはページ送り（ダッシュボードと同じ形）。下に「全 n 件（10件ずつ）」。
- A8 0 件のとき、表の中に「プロバイダーが承認した（書類通過の）貴社のエンジニアの応募は、まだありません。」。
- A9 表の下に折りたたみ「表の見方」（3.3）。

### B 誰が出るか・出さないもの
- B1 出るのは U1 の応募だけ。`submitted` 止まり・書類通過の前の見送りは出ない。書類通過のあとの見送り・辞退・契約終了は出る。
- B2 **他社のエンジニアの氏名・イニシャル・EG-・企業名は、この画面に出ない**（SQL で `applications.ses_id = 自社` に絞る）。
- B3 金額（`cases.price`・`applications.proposed_price`・`contracts.price`・`case_mails.price_text`）とプロバイダーの名前・メールアドレスは出さない（select もしない）。
- B4 問合せは U5 の範囲だけ。他社が受注 SES の案件では、その会社の PV とのやり取りは出ない。
- B5 管理者は `/ses/upper` を開けない（今の `role:ses` の動きのまま）。エンジニアも開けない。管理者のタブ・帯・`/admin/inbound` は変わらない。

### C 面談の依頼・日程
- C1 応募の詳細の「面談依頼が来た（n 回目）」に、タイトル（100 字まで）・第一〜第三候補（各 60 字まで）・オンライン／実地／未定（ラジオ。初めは未定）を足す。「依頼の内容」の欄の名前を「主旨（先方が確かめたいこと）」にする（列は `request_note` のまま。面談スクリプトの材料も今どおり）。日時・場所は任意のまま。
- C2 日時が空で記録したとき、本人と SES へのお知らせの題は「面談の依頼が来ました：{案件}（n 次）」、本文に候補と形式を入れる（主旨・タイトルも本文に入れてよい。金額・PV の名前は入れない）。日時があれば今どおり「面談が決まりました」。
- C3 面談の画面 `/interviews/{id}` の「面談」の欄に、タイトル・候補・形式・主旨を出す（管理者・担当者・本人）。
- C4 面談の画面に、管理者・担当者だけの「日程・候補」の欄（`POST /interviews/{id}/schedule`）：タイトル・候補 3 つ・形式・主旨・日時・場所を直せる。
  - 日時が空 → 入った とき：応募の出来事に「n 次面談の日時が決まりました：日時／場所」を 1 行、本人と SES に「面談の日時が決まりました」を知らせる（今の面談の知らせと同じ出し方）。
  - 何も変わっていなければ「変わっていません。」で、記録も知らせも増やさない。
  - 応募が終わっている（OPEN でない）と「この応募は終わっています。」で断る。
  - 権限は今の面談の操作と同じ（`Perms::app`：管理者・その企業の担当者。他社の担当者は 403、エンジニアはルートで 403）。
- C5 結果の欄の「感想・元請けからの印象」を「結果（例：調整可能）・先方の印象」にする（列は `feedback` のまま）。

### D 契約
- D1 応募の詳細の「成約を記録」を「契約する」、ボタン［成約にする］を［契約する］、確かめの文を「契約として記録し、本人と SES に知らせます。よろしいですか？」にする。動き・お知らせの中身は今のまま。
- D2 契約すると `contracts` に 1 行でき、`/ses/contracts` と上位調整一覧の両方に出る。もう一度押しても 2 行目はできない（今どおり「この応募はすでに契約になっています」）。
- D3 契約を終了しても、`/ses/contracts` と上位調整一覧に「終了」で残る。

### E 全体
- E1 フッターの版が v0.28.0。
- E2 `php artisan test` が全部通る。
- E3 SES・エンジニア向けマニュアルが新しい画面・言葉に合っている（6 章）。

## 3. 仕様

### 3.1 migrate `2026_11_30_000002_interview_schedule.php`（足すだけ）

- `interviews` に `title` string(100) nullable、`cand1`・`cand2`・`cand3` string(60) nullable、`style` string(10) nullable。down は 5 列を落とす。
- helpers の `PARK_LABELS` に `ivStyle`：`['online' => 'オンライン', 'onsite' => '実地']`。

### 3.2 Service `app/Services/UpperBoard.php`

```php
class UpperBoard {
    const PER_PAGE = 10;
    public static function page($u, int $page): array; // ['rows' => 案件の行, 'total', 'page', 'pages']
    public static function ivKind(object $iv): string;  // 「二次面談依頼」「一次面談」など
}
```

- 手順：
  1. 自社の AP を読む：`applications` で `ses_id = 自社`、かつ（`status` が `UPPER`、または `application_events` に `UPPER` の状態がある）。select は `id, code, case_id, engineer_id, status` だけ。
  2. その `case_id` の案件を `cases` から `id, code, title, required_skills, start_date` で読み、`id` の大きい順、10 件ずつに切る。
  3. そのページの分だけ：`engineers`（`id, code, name`）、`interviews`（`application_id` で）、`contracts`（`application_id` で。`id, code, application_id, start_date, end_date, status, created_at`）、`provider_mails`（`case_id`・`engineer_id`・`reply='question'`・`status='sent'`・`ses_id=自社`。`id, case_id, engineer_id, sent_at`）、`Inbound::query($u)->where('i.sender_kind', 'provider')->whereIn('i.case_id', …)->whereIn('i.engineer_id', …)`（`i.id, i.case_id, i.engineer_id, i.received_at` だけを get）。
  4. エンジニアごとに記録の配列を作る：`['kind' => 種別, 'date' => 表示の日付か 'ー', 'lines' => [[ラベル, 内容], …], 'at' => 並べる時刻, 'link' => 開く先]`。`at` の降順。
- 案件の行：`id, code, title, skills, start_date, egs`。エンジニアの行：`engineer_id, eg_code, eg_name, app（id, code, status）, contract（あれば）, records`。
- 金額・PV の名前の列は読まない。

### 3.3 画面 `ses/upper.blade.php`・`SesController::upper`・ルート

- ルート：`role:ses` の `/ses` グループに `Route::get('/upper', [Ses::class, 'upper']);`。`role:admin,ses` のグループに `Route::post('/interviews/{id}/schedule', [Pip::class, 'schedule']);`。
- コントローラー：`view('ses.upper', ['board' => UpperBoard::page($r->user(), (int) $r->query('page', 1))])`。
- `@extends('layouts.app', ['title' => '上位調整一覧', 'wide' => true])`。
- レイアウト：SES の 24 行を `['上位調整', [['/ses/upper', '上位調整一覧'], ['/inbound', '返信メール']]]`。`$bands['/ses/upper'] = '上位調整一覧'`。169 行の一覧に `/ses/upper`。`back_target()` に `/ses/upper` → `/ses`。
- 表：`<table class="case-board upper-board">`、見出し 8 列（ID 1・案件 4・必須項目 2・案件始動日 1）。案件の行 `<tr class="upper-case">`。エンジニアの行は、記録の行ごとに `<tr class="upper-eg">`：1 列目は空、2〜3 列目（`colspan=2`、字下げ）に EG-・氏名・AP・操作（`rowspan`＝その人の記録の行の合計）、4 列目に種別と日付（`rowspan`＝その記録の行数）、5〜8 列目（`colspan=4`）に「ラベル：内容」。
- 「表の見方」（`<details class="board-help">`）：
  - プロバイダーが承認した（書類通過の）貴社のエンジニアの応募が出ます。面談の調整と、その履歴を残す画面です。
  - 右の記録は新しい順です。日付が「ー」のものは、日程がまだ決まっていない依頼です。
  - 面談の依頼が来たら［面談依頼を記録］で、タイトル・候補・主旨を残します。日程が決まったら、面談の［開く］で日時を入れます。
  - ［契約する］で契約を記録すると、契約の一覧にも出ます。終わった契約も、ここと契約の一覧に残ります。
  - ほかの企業のエンジニアは出ません。

### 3.4 面談の依頼・日程（`Workflow`・`PipelineController`・views）

- `Workflow::scheduleInterview`：`title`・`cand1..3`・`style` を `str_in` して保存（`style` は `online`／`onsite` 以外は null）。C2 の題・本文の出し分け（日時の有無）。
- 新しい `Workflow::updateInterview(int $ivId, array $d, $actor): array`（戻りは `['type', 'msg']`）：入力の検査（長さ、`style`、日時の形）→ 変化なし判定 → update → 日時が空から入ったときだけ出来事と知らせ（C4）。`request_note` を変えても面談スクリプトは作り直さない（今の［作り直す］で）。
- `PipelineController::schedule`：`$this->iv()` で権限 → 応募が OPEN でなければ断る → `updateInterview` → `/interviews/{id}` へ。
- `pipeline/application.blade.php`：面談の form に `id="interview"`、C1 の欄。成約の form に `id="contract"`、D1 の文。［書類が通過した］のそばに「プロバイダーが承認したら押します。上位調整一覧に出ます。」の 1 文。
- `pipeline/interview.blade.php`：C3 の表示、C4 の欄（`in_array($u->role, ['admin', 'ses'])` のとき）、C5 の名前。
- 入力の欄の placeholder：タイトル「お客様担当PMとの面談 など（個人名は書かない）」、候補「12/03 14:00〜15:00」。

### 3.5 プレーヤーごと

| | 管理者 | PARK窓口担当者 | 一般担当者 | エンジニア |
|---|---|---|---|---|
| `/ses/upper` | 開けない（今どおり。兼任なら担当者の立場で） | 開ける | 開ける（窓口と同じ） | 開けない |
| 面談依頼の記録（候補など） | 今どおりできる | 自社の応募でできる | 同じ | できない |
| 日程・候補の直し | できる | 自社の応募でできる | 同じ | できない（見るだけ） |
| 面談の画面のタイトル・候補・主旨 | 見る | 見る | 見る | 自分の分を見る |
| 契約する | 今どおり | 今どおり（名前が［契約する］） | 同じ | できない |
| 上位調整のタブ | 今のまま（受信メール） | 上位調整一覧／返信メール | 同じ | タブなし |

## 4. 警告（グループ全体に効く変更）

- W1 全企業の SES・担当者の「上位調整」タブの行き先が、返信メールから上位調整一覧に変わる（返信メールは下の段に残る）。
- W2 ［成約にする］が全員の画面で［契約する］になる（動きは同じ）。
- W3 他社に情報が見えるようになる変更は無い（B2〜B4 をテストで確かめる）。面談のタイトル・主旨は自由な文なので、個人名を書かないよう placeholder で促す。

## 5. テスト（新規 `tests/Feature/V0280UpperBoardTest.php`）

架空の企業 A（自社）・B（他社）、案件、エンジニア、プロバイダーを DB に直接作る（`V0270ApplyBoardTest` の作り方）。氏名は架空、メールは `@park.example`。

| AC | 立場と手順 | 確かめること |
|---|---|---|
| A1・A2・A9 | A の窓口・一般で `/ses/upper` | 200。帯「上位調整一覧」、見出しの 4 語、「表の見方」。`/ses/upper` と `/inbound`（返信メール）のリンク |
| B5 | 管理者・エンジニアで `/ses/upper` | 200 にならない（403）。管理者の画面のタブは「受信メール」のまま |
| B1・U1 | A の AP を `submitted`／`doc_passed`／`interview`／書類通過のあと `rejected`／書類通過の前に `rejected` | 2〜4 番目だけ出る |
| A3・A4 | `doc_passed` の AP | CA-・案件名・必須項目・始動日、EG-・氏名、AP-・「書類通過」 |
| A5・U9 | 1 回目の面談（日時あり・結果 pass・feedback「調整可能」）→ PV への問い合わせ（question・sent）→ 2 回目（日時なし・候補あり）の順に作る | 並びが「二次面談依頼」「問合せ」「一次面談」。依頼は「ー」と候補の行、一次面談に候補の行が無く結果が出る。［問合せ履歴］が `/provider-mails/{id}` |
| B2 | 同じ案件に B のエンジニアの `doc_passed` の AP | A の画面に B の氏名・EG-・企業名が無い |
| B3 | 案件の `price`、AP の `proposed_price`、契約の `price` に目立つ数字、案件にプロバイダー（目立つ名前） | どれも A の画面に出ない |
| B4 | B が受注 SES の案件に A のエンジニアの AP（`doc_passed`）と、B の PV への問い合わせ（sent） | A の画面に行は出るが、問合せの記録は出ない |
| A7 | 11 件の案件 | 1 ページ目 10 件、`page=2` に 1 件、「全11件」 |
| A8 | 該当なしの企業 | 0 件の文 |
| C1・C2 | A の担当者で `POST /applications/{id}/interview`（日時なし・タイトル・候補 3 つ・`style=online`） | `interviews` に値が入る。本人へのお知らせの題が「面談の依頼が来ました」 |
| C4 | `POST /interviews/{id}/schedule` で日時を入れる → 同じ値でもう一度 | 1 回目で出来事 1 行とお知らせ。2 回目は増えない。B の担当者は 403、エンジニアは 403。終わった応募は断られる |
| C3 | 本人で `/interviews/{id}` | タイトル・候補・主旨が出る。「日程・候補」の form は出ない |
| D1・D2 | `interview` の AP | 上位調整一覧に［契約する］（`#contract`）。`POST /applications/{id}/contract` で `contracts` 1 行、`/ses/contracts` と一覧に CT-。2 回目は 1 行のまま |
| D3 | 管理者で `POST /contracts/{id}/end` | `/ses/contracts` と一覧に「終了」で残る |
| E1 | どこかの画面 | `v0.28.0` |

- 今のテストで直すもの（grep）：「成約にする」「成約を記録」「面談が決まりました」（日時なしで作っているテスト）「感想・元請けからの印象」「依頼の内容」。期待の語を変えるだけで、確かめる中身は減らさない。SES のタブの「上位調整」の行き先を見ているテストがあれば `/ses/upper` に。

## 6. マニュアル（`resources/manuals/`）

- `ses.md`：新しい節「上位調整一覧」（何が出るか＝書類通過のあとの自社の応募、記録の種類と並び、「ー」の意味、［面談依頼を記録］［開く］［契約する］、契約は契約の一覧にも出て終わっても残ること、ほかの企業のエンジニアは出ないこと）。返信メールの所（183・193・243 行あたり）の「上のメニューの「上位調整」」を「上のメニューの「上位調整」の下の段の「返信メール」」に。
- `ses-steps.md`：108・191 行の「上位調整」を同じく「上位調整」→「返信メール」に。面談の依頼（タイトル・候補・主旨）→ 日時が決まったら面談の画面の「日程・候補」→ 結果 → ［契約する］の手順を足す。［書類が通過した］は「プロバイダーが承認したら押す」と 1 文。
- `engineer.md`・`engineer-steps.md`：面談の依頼のお知らせ（候補・形式が届く）、面談の画面にタイトル・候補・主旨が出ること。
- 管理者向けは変えない（画面が同じ）。ただし［成約にする］の語があれば［契約する］に。`04_Manuals` の写しは Leo。

## 7. 作業の手順（段階ごとにテストを通す）

**段階 1 面談の項目**
1. migrate（3.1）と `ivStyle`。
2. `scheduleInterview` の新しい項目と知らせの出し分け、`updateInterview`、`PipelineController::schedule`、ルート（3.4）。
3. 応募の詳細・面談の画面の欄と言葉（C1・C3〜C5・D1）。
4. 今のテストの語を直し、テスト C・D。

**段階 2 一覧**
5. `UpperBoard`（3.2）。
6. `SesController::upper`・`ses/upper.blade.php`・ルート・レイアウトのタブと帯と題・`back_target`・CSS（`upper-board` の字下げと縦の結合の罫線。今の `case-board` に合わせる）（3.3）。
7. テスト A・B。

**段階 3 仕上げ**
8. マニュアル（6 章）。DummySeed が面談を作っていれば、1 件に架空のタイトル・候補を入れる（無ければ足さない）。
9. `config/park.php` を `v0.28.0`。README に版と migrate が 1 本増えることを足す。
10. `php artisan test` 全体 → park-reviewer → park-tester。

**Leo がやること（実装の外）**：前の計画をこの下に戻す（冒頭の囲み）、commit・push、公開版への反映（`park-deploy.sh`。migrate は列の追加だけ）、`04_Manuals` の写し、公開版で SES の画面を開いて確かめる（帯・縦の結合・字下げ・記録の並び）。末尾の「TEZZO に確かめる点」を TEZZO へ。

## 8. TEZZO に確かめる点（答えで作る物が大きく変わる）

- Q1 **グループの案件で、受注 SES は他社のエンジニアの面談調整をこの画面で見る・記録するか**。今の仕組みでは、応募と面談の記録はエンジニアの所属の企業のもので、受注 SES からは見えない（パートナーの人は応募の記録自体が無い）。今回は「自社のエンジニアの応募」だけを出す（U2）。受注 SES にも出すなら、他社のエンジニアはイニシャルだけで出し、面談の記録を案件×エンジニアに持たせる作りになり、仕組みが大きく変わる。
- Q2 **「PV の承認」＝書類通過（［書類が通過した］を押した時点）でよいか**（U1）。「応募の通知を PV に送った時点」なら、出る応募がもっと前から増え、入口の条件と画面の説明が変わる。

---

# PLAN v0.27.0：SES・担当者の「エンジニア応募状況一覧」（/ses/applications の作り直し）

TEZZO の依頼（2026-11-30「SESの選考・応募画面はこの形で」＋ 261130_EG選考.xlsx のシート「EG応募選定」）を、park-implementer がそのまま作れる形にした計画。この下に、前の計画（v0.23.0）をそのまま残している。

- プレーヤーは 4 つ：**管理者・PARK窓口担当者・一般担当者・エンジニア**。この画面を開けるのは PARK窓口担当者と一般担当者（`role:ses`。担当者を兼ねる管理者は担当者の立場のとき）。2 人の見え方・できることは同じ（違いは今の権限の決まりのまま）。管理者の `/admin/applications` は変えない。エンジニアは今どおり開けない（ルートで 403）。
- 外部のライブラリは足さない。名前・メール・合言葉はこのファイルにもテストにも書かない（テストは架空の名前、`@park.example`）。
- commit・push・公開版への反映（migrate を含む。今回は表 1 つの追加と、今ある返事の写し）は Leo。**メールの送信・データの削除はしない**。

## 0. コードで確かめた今の形

- 今の画面：`SesController::applications`（111 行）が `applications` を `a.ses_id = 自社` で並べ、`ses/applications.blade.php` が「貴社の応募 → 成約」の図（`x-funnel`、`AdminController::funnel($sesId)`）と平らな表を出す。帯「選考・応募情報」は `layouts/app.blade.php` 178 行の `$bands`。メニューは 23 行 `['選考・応募', [['/ses/applications', '応募・選考一覧']]]`。題の行は企業の `id_title`（169 行）。
- この一覧に頼っている所：`list_url('applications')`（helpers.php 505 行。応募の詳細の「応募・選考の一覧に戻る」、題の行の［戻る］の戻り先）、`layouts/app.blade.php` 53 行（`/applications`・`/interviews` のタブの当たり）。どちらも URL だけなので、作り直しても壊れない。図（funnel）は SES ではここだけ。管理者のダッシュボード・レポートは `AdminController::funnel()` を使い続ける（関数は消さない）。テストは `EmptyStateTest` 208 行・`ParkTest` 93 行が 200 を見ているだけ。
- エンジニアの返事：`case_mails.reply`（`none`／`interested` 応募したい／`question` 質問あり／`declined` 見送り）・`reply_note`・`reply_via`（`ses`／`app`／`link`）・`replied_at`。書くのは `CaseMail::reply()`（188 行）だけで、**案件×エンジニアの全行を上書きする（履歴は残らない）**。呼ぶ所は 5 つ：`CaseController::apply`（310）・`decline`（321）、`CaseMailController::reply`（94）・`submitted`（142）、`ReplyController`（54。メールのリンク）、`ProviderReply::send`（285）。
- プロバイダー（PV）への返信：`provider_mails`（`reply` は interested／question／declined、`status` は draft／sent／discarded）。`POST /case-mails/{id}/provider-draft`（`ProviderMailController::fromCaseMail`。受注 SES の担当者だけ。partner の行は `handoff_at` があるときだけ）で下書きを作り（同じ案内メールの下書きがあればそれを開く）、`/provider-mails/{id}` で直して送る。意向 `question` の文は「条件について、確認したいことがあります」→ **PV への問い合わせは、この仕組みで足りる**（足りないのは「意向を question にして作る」入口だけ）。送ると、`interested` なら `case_mails.result='pending'` が付く（ProviderReply 286 行）。送っても `applications` はできない。
- 応募（AP）：`Workflow::apply`。案内メールの行の［応募する］`POST /case-mails/{id}/submitted` は AP を作って `submitted` にする（PV へまだ送っていなくても）。応募の詳細は「応募を確定させる」（PV への返信）を送るまで面談などを出さない（`pipeline/application` 4 行 `$confirmed`）。→ **AP の状態だけでは「PV へ出したか」は分からない**。案内メールのある人は `provider_mails` の送信で見る。
- パートナー（`case_mails.mode='partner'`、`ses_id`＝案内した自社）：返事の記録・［受注 SES に提案を頼む］（`handoff_at`）・最後の結果（`outcome`）は `PartnerTrack`。PV とのやり取りは受注 SES がする。パートナーの人には AP は通常できない。受注 SES が PV へ送ると `result` が付く。
- やり取り：`/cases/{id}/threads/{eid}`。エンジニアの所属の企業は読める（相手が受注 SES のときは読むだけ）。書き始められるのは `CaseThread::canStart`。
- 所属の変更：`Affiliation`。選考中の応募があると移せない。応募・契約・案内メールの記録は「そのときの会社の事実」として書き換えない。案内メールの操作の権限は「エンジニアの今の所属」で見る（`CaseMailController::ownEngineer`）。
- ダッシュボードの案件一覧：`CaseBoard`（10 件ずつ、`f=1&state[]=progress|ended`、終了＝どこかの受注があるか `status` が filled／closed）。
- DemoReset（`park:demo-reset`）は案件×エンジニアの `case_mails`・`provider_mails` などを消す。新しい表は消す対象に入っていない（足す。3.6）。
- 版：`config/park.php` は `v0.26.3`。

## 1. 仮定（仮置き。Leo の判断で変えてよい）

- K1 **言葉の対応**：応募依頼＝`reply='interested'`、問合せ＝`'question'`、見送り＝`'declined'`（と、PV へ出す前の AP の見送り・辞退）。この画面だけの呼び名にし、`CaseMail::REPLIES`（ほかの画面・テストが使う）は変えない。
- K2 **1 人の状態は 1 つ**。次の順で最初に当たったもの：
  1. **応募**：PV へ出した。＝その案件×エンジニアの `provider_mails` に `reply='interested'` かつ `status='sent'` がある、または案内メールの行に `result` か `outcome` がある（パートナーの行は受注 SES が送った印）、または案内メールの無い AP が `CaseBoard::SENT` に達した（古いデータ）。
  2. **見送り**：AP が `rejected`／`withdrawn` で、1 に当たらない（PV へ出す前の見送り・辞退）。
  3. **応募作成**：AP がある（1・2 に当たらない）、または `provider_mails` に `reply='interested'` の `draft` がある、またはパートナーの行で `handoff_at` がある。
  4. 返事で決める：`declined`→**見送り**、`question`→**問合せ**、`interested`→**応募依頼**。
  5. 返事なし（`none`）で AP も無い人は**出さない**（行にも件数にも入れない）。
  - レビューで追加：生きている AP（`rejected`／`withdrawn` 以外）が無く `reply='declined'` の人は、3 より先に**見送り**（受注 SES には下書きがあれば［下書きを開く］も出す）。AP や events が `submitted` より先（書類通過以上）なら、案内メールの有無にかかわらず**応募**。`submitted` だけで応募と見るのは、その企業が見る案内メールが無いとき。
- K3 **件数**（自社のエンジニアだけ）：検討＝応募依頼＋問合せ＋応募作成、見送＝見送り、応募＝応募、提案＝検討＋見送＋応募（＝並ぶ人数）。Excel の 1 行目の見本（提案 2・検討 1 で 3 人）は数が合わないので、Leo の読み取りの式に従う。PV に出した後に先方で見送り・辞退になった人は「応募」のまま（進み具合の欄に「見送り」）。ダッシュボードの「見送」は AP だけを数えるので、数が違ってよい（数える物が違う）。
- K4 **案件受信日**＝`cases.created_at`、**返信期日**＝`cases.deadline`（空なら空欄）、**案件始動日**＝`cases.start_date`、**必須項目**＝`skill_items($c->required_skills)` を「、」でつなぐ。並びは `cases.id` の大きい順、10 件ずつ。
- K5 **進捗案件／終了案件**は `CaseBoard` と同じ決め方（終了＝どこかの企業の受注 `applications.status='won'` があるか、`cases.status` が filled／closed）。はじめは両方に印。自社案件／グループ案件の選択は Excel に無いので作らない。
- K6 **どの人が自社か**：
  - 案内メールの行：エンジニアの**今の所属**が自社で、かつ（`case_mails.ses_id` が自社、`ses_id` が空、または `route='group'`）。前の所属の企業が送った自社ルートの案内は出さない。
  - AP の行：`applications.ses_id` が自社（今と同じ。移った人の過去の応募は、応募したときの企業に残る）。
  - 同じ案件×エンジニアの行は 1 つにまとめる（案内メールは自社が送った新しい 1 通を先に、無ければ新しい 1 通）。
- K7 **エンジニアの行の配置**（Excel の形）：ID の列は空（字下げ）、案件の列（4 列分）に `<x-code>`（EG-）＋氏名（`/engineers/{id}` へのリンク）＋状態の札、必須項目の列に「問合せ履歴」、残りの 7 列（案件受信日〜応募）をまとめて**次の操作**のボタンを置く（Excel に操作の場所が無いため。仮置き）。エンジニアの行の並びは EG- の順（`sort_reg`）。退会済み・停止中の人も記録として出し、名前の後ろに `engineer_state()` が「退会済み」「停止中」のときだけ小さく添える。
- K8 「応募作成」に、本人が PARK の画面で応募して AP ができた人も入る（AP はあるが PV へはまだ）。操作は［応募を開く］（応募の詳細の「応募を確定させる」へ）。
- K9 PV へ送ったあと AP が無い人（PV への返信を先に送った人）には［選考の記録を始める］（今の `POST /case-mails/{id}/submitted`）を出す。PV へ送るときに AP を自動で作ることは、今回はしない（流れが変わるため）。
- K10 **パートナー（自社が受注 SES でない案件で、自社から案内した人）の PV への問い合わせは作らない**。PV とやり取りするのは受注 SES で、SES から他社の担当者へ送る道（連絡メールは SES → エンジニアだけ）も無いため。行には「プロバイダーへの問い合わせは受注 SES が行います。［受注 SES に提案を頼む］のひとことに書けます。」と出す。必要なら次の版で検討。
- K11 「表の見方」は、ダッシュボードと同じ折りたたみ（`<details class="board-help">`）。今の「貴社の応募 → 成約」の図と平らな応募一覧はやめる（Excel に無いため）。
- K12 帯は「エンジニア応募状況一覧」。メニューの SES の項目名とブラウザのタブの名前も「エンジニア応募状況一覧」にそろえる（題の行は今どおり企業の ID と名前）。管理者の帯・メニューは「選考・応募情報」「応募・選考一覧」のまま。
- K13 「緑の写真の帯」は今の `role-hero slim`（`img/hero.jpg`）と同じ部品。新しい画像は足さない。

## 2. 受け入れ条件（AC）

### A 画面の形
- A1 SES・担当者が `/ses/applications` を開くと、題の行（企業の ID と名前）の下に帯「エンジニア応募状況一覧」が 1 つ出る。「選考・応募情報」は出ない。メニューの項目も「エンジニア応募状況一覧」。
- A2 帯の下に、赤字・太字の行で［□進捗案件　□終了案件］のチェック（`f=1&state[]=…`。変えると送る。JS なしは［表示］ボタン）。はじめは両方に印。両方外すと 0 件。
- A3 表の見出しは「ID｜案件（4 列分）｜必須項目｜案件受信日｜返信期日｜案件始動日｜提案｜検討｜見送｜応募」。
- A4 案件の行：`<x-code>`（CA-）、案件名（`/cases/{id}` へのリンク）、必須項目、3 つの日付（`fmt_date`）、4 つの件数（K3）。
- A5 案件の行の下に、その案件の自社のエンジニアの行が字下げで並ぶ（K7）。状態の札は 応募依頼・問合せ・応募作成・応募・見送り のどれか。
- A6 「応募」の人は、AP があれば `<x-code>`（AP-）を `/applications/{id}` へのリンクで出し、進み具合（`badge('appStatus', …)`：書類提出・書類通過・面談調整・面談済み・成約・見送り・辞退）を添える。案内メールの行に PV の結果（`CaseResult::RESULTS`：結果待ち・合格・不合格）や最後の結果（`PartnerTrack::OUTCOMES`）があれば、それも添える。
- A7 案件は新しい順に 10 件ずつ。11 件目からは下のページ送り（ダッシュボードと同じ形、選んだチェックを保つ）。下に「全 n 件（10件ずつ）」。
- A8 当てはまる案件が無いときは、表の中に「貴社のエンジニアの返事・応募がある案件は、まだありません。」。
- A9 表の下に折りたたみ「表の見方」（中身は 3.4）。「貴社の応募 → 成約」の図と平らな応募一覧は出ない。

### B 誰が出るか・出さないもの
- B1 出る案件は、自社のエンジニアに返事（`none` 以外）か AP がある案件だけ（K6）。返事なしの人は出ない。下書きの案件は、自社のもの以外は出ない（`CaseBoard` と同じ条件）。
- B2 **他社のエンジニアの氏名・イニシャル・EG-・企業名は、この画面のどこにも出ない**。件数も自社のエンジニアだけで数える（他社の数は出さない）。
- B3 金額（`cases.price`・`case_mails.price_text`・`applications.proposed_price`）とプロバイダーの名前・メールは、この画面に出さない。
- B4 エンジニアが A 社から B 社へ移ったとき：A 社の案内メールだけの行は、A 社にも B 社にも出ない。A 社のときの AP は A 社に出て、B 社には出ない。B 社に移ってから B 社が送った案内の返事は B 社に出る。
- B5 管理者の `/admin/applications` は今と同じ（帯・メニュー・中身）。エンジニアは `/ses/applications` を開けない（403）。

### C 次の操作（行から今の仕組みへ）
- C1 操作できるのは、今の権限の決まりと同じ人だけ（下の表の「出す条件」）。条件に合わない行には、ボタンを出さず短い文だけ出す。サーバー側の権限は今のまま（画面で隠すだけに頼らない）。
- C2 状態ごとのボタン：

| 状態 | 自社が受注 SES の案件（`CaseMail::canSend` かつ今の所属が自社） | 自社がパートナーとして案内した人（`PartnerTrack::canTrack`） | それ以外（他社が受注 SES の案件で、本人が PARK から返事・応募した人） |
|---|---|---|---|
| 応募依頼 | ［提案メールを作る］＝`POST /case-mails/{id}/provider-draft`（意向 interested。今の下書きがあれば開く）／［PVに問い合わせる］＝同じ URL に `intent=question`（3.3）／［やり取り］（EG への問い合わせ。C4） | ［受注 SES に提案を頼む］＝`POST /case-mails/{id}/handoff`（ひとこと任意、`募集中`だけ）／［やり取り］ | ［案件を開く］のみ（「返事は本人が PARK の画面で行います。」） |
| 問合せ | ［PVに問い合わせる］（`intent=question`）／［やり取り］／返事の選択（応募依頼・見送り・問合せ＋要点、［記録］＝`POST /case-mails/{id}/reply` に `back=apps`） | ［やり取り］／返事の選択（同じ）／K10 の文 | ［やり取り］（見えるときだけ）／［案件を開く］ |
| 応募作成 | AP があれば［応募を開く］（`/applications/{id}`）。PV への下書きがあれば［下書きを開く］（`/provider-mails/{id}`） | 「受注 SES に提案を頼みました（日付）」の文と［案件を開く］（`/cases/{id}#partner-mails`） | AP があれば［応募を開く］ |
| 応募 | AP があれば［応募を開く］。無ければ［選考の記録を始める］＝`POST /case-mails/{id}/submitted`（K9）。PV へ送ったメールは［送ったメール］（`/provider-mails/{id}`） | 最後の結果が未記録なら［案件を開く］（`#partner-mails` で記録） | AP があれば［応募を開く］ |
| 見送り | 理由と「本人／担当者」（C5）。返事の選択（見送りを取り消して応募依頼・問合せに戻せる。今の［記録］と同じ） | 同じ | 理由と「本人／担当者」だけ |

- C3 返事の選択（`/case-mails/{id}/reply`）を一覧から送ったとき（`back=apps`）は、記録のあと `/ses/applications`（今のチェックとページを保つ）へ戻り、「返事を記録しました。」が出る。`back` が無いときは今どおり案件の画面へ戻る。［受注 SES に提案を頼む］も `back=apps` で同じ。
- C4 ［やり取り］は、その案件×エンジニアのやり取りが自社に見えるとき（`CaseThread::threadsFor($u, …)` が 1 本以上）か、自社が書き始められるとき（`CaseThread::canStart`）だけ出す。
- C5 見送りの理由と誰が：案内メールの返事なら `reply_note`（空なら「理由の記録なし」）、`reply_via` が `app`・`link` なら「本人」、`ses` なら「担当者」。AP の見送り（`rejected`）は `reject_reason`＋`reject_note`・「担当者」、辞退（`withdrawn`）はその出来事の `note`・出来事を記録した人が `eg` なら「本人」、それ以外は「担当者」。

### D 問合せの履歴
- D1 返事を記録するたびに、新しい表 `case_mail_replies` に 1 行足す（上書きしない。3.2）。返事と要点が前と同じなら足さない（［応募する］などで同じ値を書き直しても増えない）。
- D2 migrate したとき、今ある返事（`reply` が `none` 以外）を 1 件ずつ写しておく（案件×エンジニアごとに 1 行、`replied_at` の日時で）。
- D3 エンジニアの行の「問合せ履歴」（必須項目の列）：履歴の中に `question` が 1 件でもある、PV への問い合わせ（`provider_mails.reply='question'`）がある、またはやり取りが見える人に出る。押すと開く折りたたみで、新しい順に「日時・返事（応募依頼／問合せ／見送り）・要点・本人／担当者」、PV への問い合わせ（下書き／送信済みと日付。受注 SES の人だけ `/provider-mails/{id}` へのリンク）、やり取りの発言の件数と［やり取り］のリンクを出す。やり取りの本文はここに出さない。
- D4 DemoReset は、その案件×エンジニアの `case_mail_replies` も、バックアップに入れてから消す（件数の表示にも出す）。

### E 全体
- E1 フッターの版が v0.27.0。
- E2 `php artisan test` が全部通る。
- E3 SES 向けマニュアル（`resources/manuals/ses.md`・`ses-steps.md`）が新しい画面に合っている（5 章）。

## 3. 仕様

### 3.1 新しい Service `app/Services/ApplyBoard.php`

```php
class ApplyBoard {
    const PER_PAGE = 10;
    const LABELS = ['request' => '応募依頼', 'question' => '問合せ', 'drafting' => '応募作成', 'applied' => '応募', 'declined' => '見送り'];
    public static function page($u, array $state, int $page): array; // ['rows' => 案件の行, 'total', 'page', 'pages']
}
```

- 手順：
  1. 自社のエンジニアの案内メールの行（K6）を、`reply != 'none'` で読む（`case_mails` × `engineers`）。自社の AP（`applications.ses_id = 自社`）を読む。両方の `case_id` を集める。
  2. その案件を `cases` から読み、下書きの条件（`status != 'draft'` か `source_ses_id = 自社`）と K5 の進捗／終了で絞り、`id` の大きい順。終了の判定は `CaseBoard` と同じ式を使う（`CaseBoard` に `public static function ended(object $c, $won): bool` を切り出して両方から呼ぶ。`CaseBoard` の結果は変えない）。
  3. 10 件ずつに切り、そのページの案件だけ、エンジニアごとに `provider_mails`（`case_id`・`engineer_id`）、`application_events`、`case_mail_replies`、見えるやり取りを読み、K2 で状態を決める。`K3` の件数を案件の行に付ける。
  4. 案件の行：`id, code, title, required_skills, created_at, deadline, start_date, status, source_ses_id, ended, n_total, n_review, n_skip, n_applied, egs`。エンジニアの行：`engineer_id, eg_code, eg_name, eg_state（退会済み・停止中のときだけ）, state, cm（代表の案内メールの行。無ければ null）, app（AP。無ければ null）, pm_draft, pm_sent, pm_questions, reason, by（本人／担当者）, history, thread_n, can_thread, can_act（'source'|'partner'|null）`。
- 他社のエンジニアは 1 の段階で読まない（`engineers.ses_id = 自社` と `applications.ses_id = 自社` の条件を SQL に入れる）。ビューでの出し分けに頼らない。
- 金額の列は select しない。

### 3.2 返事の履歴（migrate と `CaseMail::reply`）

- migrate `2026_11_30_000001_case_mail_replies.php`（足すだけ）：
  - `case_mail_replies`：`id`、`case_id`（index）、`engineer_id`（index）、`case_mail_id` nullable、`reply` string(12)、`note` text nullable、`via` string(10) nullable、`user_id` nullable、`created_at` dateTime。外部キーは付けない（`provider_mails` と同じく、記録を残すため）。
  - 写し（D2）：`case_mails` を `case_id, engineer_id` ごとに新しい 1 行（`id` の最大）で、`reply != 'none'` のものを `created_at = replied_at`（空なら `sent_at`）で入れる。`user_id` は空。
  - down は表を落とす。
- `CaseMail::reply(int $caseId, int $engineerId, string $reply, ?string $note, string $via, ?int $by = null)`：今の update のあと、更新した行があり、その案件×エンジニアの `case_mail_replies` の最新の `reply`・`note` と違うとき（最新が無いときも）、1 行足す（`case_mail_id` はその案件×エンジニアの新しい案内メールの `id`）。呼ぶ 5 か所のうち、ログインした人がいる所は `$by` に `$r->user()->id` を渡す（`ReplyController` は空）。
- 一覧の「本人／担当者」は `via` で決める（`app`・`link`＝本人、`ses`＝担当者）。

### 3.3 PV への問い合わせの入口

- `ProviderMailController::fromCaseMail`：`$r->input('intent')` が `question` のとき（ほかの値は無視）、`ProviderReply::draftFromCaseMail($id, $u, 'question')` を呼ぶ。
- `ProviderReply::draftFromCaseMail(int $caseMailId, $u, ?string $intent = null)`：
  - 同じ案内メールの下書きがあれば、今どおりそれを返す（意向は変えない。下書きの画面で選び直せる）。
  - 新しく作るときは、`$intent` が `INTENTS` にあればそれ、無ければ今の `intentOf($cm)`。
- 送ったあとの動き（`question` は `result` を付けない、返事が `none` なら返事を記録する）は今のまま。
- 権限は今のまま（受注 SES の担当者だけ。partner の行は `handoff_at` があるときだけ）。

### 3.4 画面 `ses/applications.blade.php`・`SesController::applications`

- コントローラー：`$filtered = $r->query('f') === '1'`、`$state` はダッシュボードと同じ読み方。`view('ses.applications', ['board' => ApplyBoard::page($r->user(), $state, (int) $r->query('page', 1)), 'state' => $state, 'filtered' => $filtered])`。`funnel` は渡さない。
- `@extends('layouts.app', ['title' => 'エンジニア応募状況一覧', 'wide' => true])`。
- レイアウト：`$bands['/ses/applications'] = 'エンジニア応募状況一覧'`、メニュー 23 行の SES の項目名を「エンジニア応募状況一覧」。
- 選択の行：`<form class="board-filter apply-filter">`、文字は赤・太字（CSS `.apply-filter label { color: var(--bad, #c00); font-weight: bold; }` 程度。今の色の変数があればそれを使う）。
- 表：`<table class="case-board apply-board">`。案件の行は `<tr class="apply-case">`、案件名のセルは `colspan="4"`。エンジニアの行は `<tr class="apply-eg">`、1 列目は空、2 列目 `colspan="4"` の中に `padding-left` で字下げした EG- と氏名と札、3 列目に問合せ履歴の `<details>`、4 列目 `colspan="7"` に次の操作。見出しの列数は 13（ID 1・案件 4・必須項目 1・日付 3・件数 4）。
- 状態の札：`<span class="badge …">`（応募依頼・問合せ・応募作成＝通常、応募＝ok、見送り＝muted 程度。今の `.badge` の種類から選ぶ）。
- 返事の選択（C2）：`<form method="post" action="/case-mails/{id}/reply" class="inline">` に `reply`（interested 応募依頼／question 問合せ／declined 見送り）・`note`・`back=apps`・今の `state[]`・`page` を hidden。
- 「表の見方」（`<details class="board-help"><summary>表の見方</summary>`）：
  - エンジニアからの返事は 3 種類です。
  - 応募依頼：担当者がプロバイダーへの提出を検討します。疑問があればプロバイダー・エンジニアに問い合わせ、よければ［提案メールを作る］で提案のメールを作って送ります。
  - 問合せ：担当者かプロバイダーへ問い合わせます。答えが出たら、応募依頼か見送りを選んで［記録］します。問い合わせの中身は「問合せ履歴」に残ります。
  - 見送り：本人か担当者が見送りました。理由も出ます。
  - 応募作成：応募（またはプロバイダーへの提案のメール）を作っていて、まだ送っていない人です。応募：プロバイダーへ出した人で、その後の進み具合も出ます。
  - 提案：並んでいる貴社のエンジニアの数（検討＋見送＋応募）。検討：応募依頼・問合せ・応募作成の数。見送：見送りの数。応募：プロバイダーへ出した数。返事の無いエンジニアは数えません。
  - ほかの企業のエンジニアは出ません。

### 3.5 戻り先（C3）

- `CaseMailController::reply`・`handoff`：`$r->input('back') === 'apps'` で、使う人が `role=ses` のとき、`/ses/applications?` ＋（`f=1`・`state[]`・`page` を、許した値だけ組み直して）へ戻す。それ以外は今どおり。

### 3.6 DemoReset

- `$plan` に `'case_mail_replies' => DB::table('case_mail_replies')->where('case_id', …)->where('engineer_id', …)->pluck('id')->all()` を足し、消す順の配列の `case_mails` の前に入れる（バックアップは今の仕組みで入る）。

### 3.7 プレーヤーごと

| | 管理者 | PARK窓口担当者 | 一般担当者 | エンジニア |
|---|---|---|---|---|
| `/ses/applications` | 開けない（今どおり。担当者を兼ねるときは担当者の立場で） | 開ける・C2 の操作 | 開ける・C2 の操作（窓口と同じ） | 開けない（403） |
| 返事の履歴 | 増える記録（画面は今のまま） | 一覧で見る | 一覧で見る | 自分の返事が記録される（画面は今のまま） |
| PV への問い合わせ | 下書き・送信は読むだけ（今どおり） | 受注 SES のとき作れる | 同じ | 出ない |
| `/admin/applications` | 今のまま | — | — | — |

## 4. 警告（グループ全体に効く変更）

- W1 公開版で migrate すると、**全企業の今ある返事が `case_mail_replies` に 1 件ずつ写る**（足すだけ。消す・書き換えるものは無い）。
- W2 SES・担当者の「選考・応募」画面が、全企業で一斉に新しい形になる。今の「貴社の応募 → 成約」の図と平らな応募一覧は無くなる（K11。管理者の画面とダッシュボードの数は変わらない）。応募の詳細へは、各エンジニアの行の［応募を開く］から行く。
- W3 他社に情報が見えるようになる変更は無い（B2・B3 をテストで確かめる）。

## 5. テスト（新規 `tests/Feature/V0270ApplyBoardTest.php`）

架空の企業 A（自社・受注 SES）・B（他社）、案件、エンジニアを DB に直接作る（`V0260CaseBoardTest` の作り方）。画面は A の PARK窓口担当者と一般担当者で開く。

| AC | 立場と手順 | 確かめること |
|---|---|---|
| A1・A3・A9 | A の窓口で `/ses/applications` | 200。「エンジニア応募状況一覧」が出て「選考・応募情報」「貴社の応募」が出ない。見出しの 10 語が出る。「表の見方」が出る |
| A1・B5 | 管理者で `/admin/applications`、エンジニアで `/ses/applications` | 管理者は今の帯「選考・応募情報」のまま。エンジニアは 403 |
| A4・A5・K2・K3 | A の自社エンジニア 3 人に案件 X の案内メール（interested・question・AP あり未送信）、案件 Y に（question・declined）、返事なしの 1 人 | X の件数が 提案 3・検討 3・見送 0・応募 0、Y が 2・1・1・0。札が 応募依頼・問合せ・応募作成・見送り。返事なしの人の氏名が出ない |
| A6・K2 | X の 1 人に `provider_mails`（interested・sent）と AP（`doc_passed`） | 札「応募」、AP- のリンク、「書類通過」。応募の件数 1 |
| K2 | AP を `rejected`（PV に出す前）／送信のあとに `rejected` | 前者は見送り、後者は応募のまま（進み具合「見送り」） |
| A2・K5 | 受注のある案件と募集中の案件、`?f=1&state[]=progress`／`ended`／なし | 進捗だけ・終了だけ・0 件 |
| A7 | 返事のある案件を 11 件 | 1 ページ目 10 件、`page=2` に 1 件、「全11件」 |
| A8 | 返事も AP も無い企業 | 「貴社のエンジニアの返事・応募がある案件は、まだありません。」 |
| B2 | 同じ案件に B のエンジニア（氏名・イニシャル・EG- を決めておく）の返事と AP | A の画面に B の氏名・イニシャル・EG-・企業名が出ない。件数に入らない |
| B3 | 案件の `price`、案内メールの `price_text`、AP の `proposed_price` に目立つ数字 | 画面にその数字が出ない |
| B4 | A のエンジニアに A が案内（返事あり）→ B へ所属を変える。別の案件で A のとき AP | A の画面に案内だけの行が無く、AP の行はある。B の画面にはどちらも無い |
| C2 | 受注 SES の窓口の画面 | 応募依頼の行に `/case-mails/{id}/provider-draft` の form と `intent` が question の form。問合せの行に `/reply` の form（`back=apps`） |
| C2 | B（パートナー）が自社のエンジニアに `mode=partner` で案内し interested | B の画面にその行と `/handoff` の form。PV へ問い合わせのボタンは無く、K10 の文 |
| C2 | 他社が受注の案件で、自社のエンジニアが PARK で返事しただけ | 操作のボタンが無く、「返事は本人が PARK の画面で行います。」 |
| C3 | `POST /case-mails/{id}/reply`（`reply=interested`・`back=apps`・`f=1`・`state[]=progress`） | `/ses/applications?f=1&state%5B0%5D=progress` へ戻る。`back` なしなら今どおり `/cases/{id}#mails` |
| C3 | 一般担当者で同じ操作 | 窓口と同じく通る（権限は今のまま。他社のエンジニアの行は 403） |
| 3.3 | 受注 SES の担当者で `POST /case-mails/{id}/provider-draft`（`intent=question`） | `provider_mails.reply='question'` の draft ができ、`/provider-mails/{id}` へ。下書きがすでにあれば新しく作らない。他社・partner で `handoff_at` なしは 403 |
| C5 | 本人がリンクで見送り（`reply_via=link`）／担当者が記録 | 「本人」／「担当者」と理由 |
| D1 | `/reply` を question→question（同じ要点）→interested の順に 3 回 | `case_mail_replies` が 2 行。`/case-mails/{id}/submitted` のあとも増えない（interested・同じ要点） |
| D2 | migrate の写し（テストでは、表を空にして migrate の写しの関数を呼ぶか、写しの SQL を共通の関数にして呼ぶ） | 返事のある案件×エンジニアごとに 1 行、`none` は写らない |
| D3 | question の履歴がある人 | 「問合せ履歴」の `<details>` に日時・「問合せ」・要点。やり取りの本文は出ない |
| D4 | `park:demo-reset` を `--yes` なしで | 件数の表に `case_mail_replies` が出る（`--yes` で消え、バックアップの JSON に入る） |
| E1 | どこかの画面 | `v0.27.0` |

- 今のテスト：`EmptyStateTest` 208 行・`ParkTest` 93 行（200 のまま通るはず）。`CaseMail::reply` の引数を足すので、呼ぶ所のテスト（返事の記録・リンクの返事・PV への送信）が通ることを確かめる。

## 5'. マニュアル（`resources/manuals/`）

- `ses.md` の「6. 選考の状況」（297〜301 行）：「エンジニア応募状況一覧」の説明に書き直す（チェック、表の列、件数の意味、5 つの状態、行の操作、問合せ履歴、ほかの企業のエンジニアは出ないこと）。「応募・選考」の画面という言い方を直す。
- `ses.md` 183・224 行あたり：返事の記録は、案件の画面に加えて、エンジニア応募状況一覧の行からもできる、と 1 文。PV への問い合わせ（［PVに問い合わせる］で意向「条件について確認したいことがあります」の下書き）を 258〜259 行の節に 1 文。
- `ses-steps.md`：133・137 行の「「応募・選考」で…」を「「エンジニア応募状況一覧」で…」に。4-3・4-4 の手順に、一覧からの操作（［提案メールを作る］［PVに問い合わせる］［記録］）を短く足す。
- 管理者・エンジニア向けは変えない（管理者の画面は同じ。エンジニアの画面も同じ）。`04_Manuals` の写しは Leo。

## 6. 作業の手順（段階ごとにテストを通して commit）

**段階 1 返事の履歴**
1. migrate `2026_11_30_000001_case_mail_replies.php`（表と写し。写しは関数にしてテストから呼べるように）。
2. `CaseMail::reply` に `$by` と履歴の 1 行（3.2）。呼ぶ 5 か所に `$by`。
3. DemoReset に `case_mail_replies`（3.6）。
4. テスト D1・D2・D4。

**段階 2 PV への問い合わせの入口**
5. `ProviderReply::draftFromCaseMail` の `$intent`、`fromCaseMail` の `intent`（3.3）。
6. `CaseMailController::reply`・`handoff` の `back=apps`（3.5）。
7. テスト 3.3・C3。

**段階 3 一覧**
8. `CaseBoard::ended()` を切り出す（`V0260CaseBoardTest` が通ることを確かめる）。
9. `ApplyBoard`（3.1）。
10. `SesController::applications`・`ses/applications.blade.php`・レイアウトの帯とメニュー・CSS（3.4）。
11. テスト A・B・C・K2。

**段階 4 仕上げ**
12. マニュアル（5'）。
13. `config/park.php` を `v0.27.0`。README に版と migrate が 1 本増えることを足す。
14. `php artisan test` 全体 → park-reviewer → park-tester。

**Leo がやること（実装の外）**：commit・push、公開版への反映（`park-deploy.sh`。migrate は表 1 つの追加と写しだけ）、`04_Manuals` の写し、公開版で SES の画面を開いて確かめる（帯・チェック・字下げの行・表の見方）。K10（パートナーの PV への問い合わせ）を次の版でやるかは、要るときに TEZZO へ。

---

# PLAN v0.23.0：戻るボタン・「企業」と「PARK窓口担当者」・企業代表者・状況の言葉の整理

TEZZO の依頼（2026-11-28）を、park-implementer がそのまま作れる形にした計画。前の計画は PLAN-v0220.md（v0.22.0）ほか。
この版に上書きする前の PLAN.md（中身は v0.16.0 以前の計画。PLAN-v0220.md とは別の内容）は、park の git の履歴に残っている。残すなら Leo が、この計画を commit する前に `git show HEAD:PLAN.md > PLAN-v0160.md` で書き出して一緒に commit する。

- プレーヤーは 4 つ：**管理者・PARK窓口担当者（旧 SES代表担当者）・一般担当者・エンジニア**。アプリでは窓口と一般はどちらも `users.role=ses`、区別は `ses_companies.rep_user_id`（`Requirements::isRep`・`staff_kind`）。
- 外部のライブラリは足さない。名前・メール・合言葉はこのファイルにもテストにも書かない（テストは架空の名前、`@park.example`）。
- 作る順は 7 章。段階ごとに `php artisan test` を通して commit → park-reviewer → park-tester。commit・push・公開版への反映（migrate を含む）は Leo。**メールの一斉送信はしない**（企業代表者の確認を各社に頼むメールは、送るなら TEZZO の了承が要る。この版の範囲外）。

## 0. コードで確かめた今の形

- 画面の題：全画面が `@extends('layouts.app', ['title' => …])`。題の行は `layouts/app.blade.php` 141 行の `<div class="ttl"><img class="sprig"><h1>{{ $title }}</h1></div>`（`$noTitle`・`$print` のときは出ない）。`x-card` は中の小見出し（`<header><h2>` と `actions` の欄）で、ページの題ではない。→ 戻るボタンは **`.ttl` の右端** に置く（レイアウト 1 か所）。
- 今ある「戻る」：フォームの［戻る］（保存の隣。取り消しの意味）と、本文の下の「〜一覧に戻る」（`cases/show`・`pipeline/*`・`inbound/show`・`threads/show`・`admin/ses-show` など。`resources/views` を「戻る」で grep すると 40 か所）。一覧のパスは `list_url($kind)`（helpers.php 455 行）。
- 「会社」：画面・メール・マニュアル・テストに広くある（`会社` は 157 ファイル・1406 か所。うち PLAN・コメント・テストの架空の社名を含む）。**「株式会社」「有限会社」「合同会社」「子会社」「証券会社」「カード会社」は社名・辞書の語なので変えない**（`DirectMerge::MRSY_NAME`、`ProviderReply` 99 行の正規表現、`SkillCatalogData`、テストの架空の社名）。
- 「SES代表担当者」：`Requirements::ROLE_NAMES['rep']`（23 行）、`RegistrationText`（60・87・91 行）、`Registration`（569・642 行ほか）、`AdminController`・`SesController` のメッセージ、views 18 ファイル、manuals 6 本、README、テスト。`staff_kind()` が `ROLE_NAMES` を引くので、ヘッダーの札・ログイン中の帯も同じ値で変わる。
- 企業の項目：`ses_companies` に `name`・`rep_name`/`rep_sei`/`rep_mei`（窓口の氏名。交代のとき `Registration` 573 行で新しい窓口の氏名にそろう）・`contact_*`（申し込んだ人）・`phone`・`postal_code`・`address` ほか。代表者（社長など）の列は無い。
- 企業の項目を入れる画面：①申込 `/apply`（`public/apply`、`Workflow::applySes`）②管理者の仮登録・承認 `/admin/ses/new`・`/admin/ses/{id}/approve`（`admin/ses-new` → `admin/ses-form` の mode=provisional、`Registration::provisionalSes`）③仮登録中の直し `/admin/ses/{id}/edit`（mode=provisional、`editProvisionalSes`）④申込中の直し（mode=pending）⑤本登録 `/invite/{token}`（`partials/register-fields`。項目は `Requirements::fields('ses', true)`、保存は `Registration::finishPending`）⑥足りない項目 `/register/complete`（同じ partial、`saveMissing`）⑦本登録のあとの編集：管理者 `/admin/ses/{id}/edit`（mode=registered）、窓口 `/ses/company/edit`（`ses/company-edit`、`Registration::companyInput`・`checkCompanyInput`）。見る画面：管理者 `admin/ses-show`、SES `ses/company`（窓口も一般も開ける。編集ボタンは `$isRep` だけ）。
- 「状態」の言葉（helpers.php）：
  - `PARK_LABELS['sesStatus']`＝企業：申込中・仮登録・参加中・停止・退会済み。
  - `user_state()`＝人のアカウント：仮登録（＋（期限切れ）（心当たりなし））・参加中・停止・退会済み。`engineer_state()` はこれに「仮登録（未送信）」「参加中（エンジニアの項目が未入力）」を足す。
  - `PARK_LABELS['engStatus']`＝エンジニアの仕事：待機中・提案中・稼働中・休止・退会済み。提案中・稼働中は応募・契約で自動（`Workflow` 992・1005・1089 行）、待機中・休止は本人・SES が編集で選ぶ（`EngineerController` 255 行）。休止は案内の候補から外れる（`CaseMail` 66 行・`CaseSearch` 224 行）。
  - **依頼文の「エンジニア一覧の『状態』列は engineer_state()」は正確ではない**：今は「状態」列＝`engStatus` のバッジ＋停止中のバッジ、「アカウント」列＝`engineer_state()`。絞り込みの「状態」は `engStatus`。同じ「状態」の語が、企業・人・仕事の 3 つに使われているのが問題の本体。
  - 停止したエンジニアは `users.active=0` になる（`Workflow::suspendEngineer`）ので、アカウントの側でも「停止」と出る。今は「状態」列の「停止中」バッジと二重になっている。
- 版：`config/park.php` の `version` は `v0.22.0`。

## 1. 仮定（Leo の判断で変えてよい）

- H1 **企業の「申込中」は「申込済み」にする**。依頼の推奨案は「申込中」だが、TEZZO の指定の文に「申込済み」とあり、申し込む人から見ると手続きは済んで管理者の確認を待つ状態なので。違えば `PARK_LABELS['sesStatus']['pending']` の 1 か所を直すだけ。
- H2 企業代表者のラジオの文は TEZZO の言葉どおり「窓口に同じ」「記入」。表示は「（窓口に同じ）」を添える。
- H3 企業代表者が「窓口に同じ」のときは、**PARK窓口担当者の今の氏名**（`Registration::repName($s)[0]`）を出す。窓口が替われば表示も替わる（保存した名前は持たない）。窓口の氏名がまだ無い（申込で空）ときは「—（窓口に同じ）」。
- H4 企業代表者は PARK のアカウントではないので **ID が無い**。「記入」の氏名は ID なしで出す（企業情報の中の項目で、ページの題に SE- がある）。「窓口に同じ」のときは窓口の ST- を添える。
- H5 フォームから `ceo_same` が来ない（古い画面・今のテストの POST）ときは「窓口に同じ」として扱う。画面のラジオは初めから「窓口に同じ」に印が付いているので、利用者が選ばずに送ることはない（＝必須を満たす）。
- H6 エンジニアには企業代表者を出さない（今もエンジニアは所属の企業名しか見ない）。他社の SES にも出さない（他社の企業情報を見る画面は無い）。
- H7 本文の下の今の「〜一覧に戻る」ボタンとフォームの［戻る］は消さない（題の行の［戻る］と並ぶが、テストと手順書の写真が今の位置を前提にしているため）。整理は次の版の候補。
- H8 上のタブで開く一覧（エンジニア一覧・案件一覧など）にも［戻る］を出し、戻り先はその立場のダッシュボードにする（「どのページも」に合わせる）。
- H9 退会したエンジニア（`engineers.status='left'`）の稼働状況は「—」と出し、退会は登録状況で「退会済み」と出す。`engStatus` の `left` の値（DB）は変えない。
- H10 送信済みのメール・お知らせ・監査の記録（DB の文）は、古い言葉（会社・SES代表担当者）のまま。書き換えない。

## 2. 受け入れ条件（AC）

### A 戻るボタン
- A1 ログインして確認コードを通った人（兼任の人は立場を選んだあと）が開く、題の行（`.ttl`）のある画面には、題の行の右端に［戻る］（`<a class="btn ghost small ttl-back noprint">戻る</a>`）が 1 つ出る。管理者・PARK窓口担当者・一般担当者・エンジニアのどの立場でも。
- A2 出さない画面：ダッシュボード（`/admin`・`/ses`・`/eg`）、`$noTitle` の画面（トップ `/`、区切りのページ `/start/*`、スキルシート、請求書。印刷用で独自の［戻る］がある）、ログイン前の画面（ログイン・申込・本登録・パスワード再設定・はじめの設定・返事のリンク `/r/…`・お知らせの文の画面）、確認コード・立場の選択・`/welcome`・`/register/complete`・`/eg/consent`（先に済ませる手続きの途中）。
- A3 戻り先は 3.1 の表の「親」。表に無い画面は、同じサイトから来ていれば `history.back()`、そうでなければ（直接開いた・別のサイトから）その立場のダッシュボード。
- A4 幅 360px でも、題と［戻る］が重ならず、題が折り返しても［戻る］は右に残る。
- A5 印刷では［戻る］が出ない（`noprint`）。

### B 呼び名（企業・PARK窓口担当者）
- B1 画面・メール・お知らせ・バリデーションの文・マニュアル（`resources/manuals/*.md`）・README の「会社」は「企業」になる（「会社情報」→「企業情報」、「会社名」→「企業名」、「所属の会社」→「所属の企業」、一覧の列「会社」→「企業」、SES・担当者一覧の表示切り替え［会社］→［企業］など）。社名・辞書の語（株式会社・有限会社・合同会社・子会社・証券会社・カード会社）は変えない。「自社」「他社」「全社」「貴社」はそのまま。
- B2 「SES代表担当者」は全部「PARK窓口担当者」になる（「次のSES代表担当者」→「次のPARK窓口担当者」、「SES代表担当者の交代」→「PARK窓口担当者の交代」、ヘッダーの札、ログイン中の帯、`staff_kind()`、本登録の画面の「PARK の○○として仮登録されています」、交代のお知らせの題と本文）。「一般担当者」「担当者」（総称）、業態としての「SES」（SES 企業・SES・担当者一覧・受注 SES など）はそのまま。
- B3 DB の列・値・URL・クエリ（`rep_user_id`・`view=company`・`kind=rep` など）は変えない。
- B4 3.2 の検査テスト（ファイルを読んで探す）で、views・manuals・メール文の定数に「会社」（社名の語を除く）と「SES代表担当者」が 0 件。

### C 企業代表者（必須）
- C1 企業の項目に「企業代表者」が加わる。入力はラジオ「〇 窓口に同じ　〇 記入［＿＿］」。初めは「窓口に同じ」に印。「記入」を選んだときだけ氏名を使い、空なら「企業代表者の氏名を入れてください。」で断る（50 文字まで、`clean_name` で整える）。
- C2 入れる画面：申込 `/apply`（申し込む人）、管理者の仮登録・承認・仮登録中の直し・申込中の直し・本登録後の編集（`admin/ses-form` の 3 つの mode すべて）、本登録 `/invite/{token}`（PARK窓口担当者の本登録だけ。確かめて直せる）、`/register/complete`（足りないときだけ）、窓口の企業情報の編集 `/ses/company/edit`。承認の画面は、申込で入れた値を初めから入れておく。
- C3 見る画面：管理者 `/admin/ses/{id}` と PARK窓口担当者・一般担当者 `/ses/company` の「企業情報」に「企業代表者」の行。「窓口に同じ」なら `<x-code>`（ST-）＋窓口の氏名＋「（窓口に同じ）」、「記入」なら記入した氏名。
- C4 直せる人：管理者（全企業）と、その企業の PARK窓口担当者。一般担当者は見るだけ（編集の画面は今どおり開けない／ボタンなし）。エンジニア・他社の SES には出ない。
- C5 窓口が替わる（管理者の交代、次の窓口の本登録で入れ替わる）と、「窓口に同じ」の企業は表示が新しい窓口の氏名になる。交代のお知らせの本文に「企業代表者は「窓口に同じ」のため、企業代表者の表示も新しい PARK窓口担当者の氏名になります。」を足す（「窓口に同じ」のときだけ）。「記入」の企業は変わらない。
- C6 migrate すると、今ある全企業が「窓口に同じ」になる（`ceo_same=1`、`ceo_name=null`）。足りない項目の画面に急に回される窓口はいない。
- C7 申込の受付メール（申し込んだ人あて）と管理者へのお知らせに企業代表者は足さない。受付メールの「会社名：」は「企業名：」に。

### D 状況の言葉
- D1 言葉を 3 つに分ける（表示だけ。DB の値は変えない）。

| 何の | 見出し・列の名前 | 値（DB → 表示） |
|---|---|---|
| 企業 | **参加状況** | pending 申込済み／provisional 仮登録中／active 参加中／suspended 停止中／left 退会済み |
| 人のアカウント（管理者・担当者・エンジニア） | **登録状況** | 仮登録中（＋（期限切れ）（心当たりなし）（未送信））／参加中（＋（エンジニアの項目が未入力））／停止中／退会済み |
| エンジニアの仕事 | **稼働状況** | available 待機中／proposing 提案中／working 稼働中／unavailable 休止中（left は「—」） |

- D2 見出し・列・絞り込みの「状態」を上の名前に変える：企業の詳細（管理者・SES）・SES・担当者一覧（企業の表示と人の表示）・管理者一覧と詳細と編集・担当者の詳細・管理者のダッシュボードの仮登録の表・エンジニア一覧（管理者・SES）の「状態」→「稼働状況」と「アカウント」→「登録状況」、絞り込み「すべての状態」→「すべての稼働状況」（エンジニア）／「すべての登録状況」（人）・企業の詳細のエンジニアの表・エンジニアの詳細（「状態」→「稼働状況」、「アカウント」→「登録状況」）・エンジニアの編集の「状態」→「稼働状況」・エンジニアのホームの「今の状態」→「稼働状況」・案件の案内（`cases/mail`・`cases/show` の候補）とエンジニアの詳細（`cases/search-member`）の名前の下の小さな文に「稼働状況：」を添える。
- D3 エンジニアの「停止中」は登録状況にだけ出す（稼働状況の欄のバッジ「停止中」をやめる）。`engineer_state()` は、退会済みでなく `suspended_at` があればアカウントの有無にかかわらず「停止中」。
- D4 エンジニアの絞り込み（稼働状況）の選択肢に「退会済み」を出さない（退会済みは今の「退会済みを表示する／しない」で選ぶ）。`?status=left` が来たら、今と同じく絞り込みに使う（壊れたリンクにしない）。
- D5 案件・応募・契約・請求・メール・受信・AI・技術マスタの「状態」は変えない。
- D6 欄外の説明：共通の部品 `<x-status-legend kind="ses|account|work" />`（`kind=account` は `:eg="true"` でエンジニアだけの 2 行を足す）を、表・項目の外のすぐ下に出す（置き場所は 3.4）。中身は 3.4 の文。1 行に 1 つの値と短い説明。
- D7 説明の値の語は `<b>` で出し、`.badge` の `<span>` にしない（一覧の行のバッジと見分けるため。今のテストの「停止中</span>」の判定ともぶつからない）。説明の文に「仮登録中（期限切れ）」のような行の値そのものの組み合わせを書かない（ページ全体で「出ない」を確かめているテストがあるため）。

### E 全体
- E1 フッターの版が v0.23.0。
- E2 `php artisan test` が全部通る（今のテストの期待の文字列は、新しい言葉に直す。消してよいのは言葉の置き換えだけで、確かめている中身は減らさない）。
- E3 マニュアル 6 本と README が新しい言葉・新しい項目・［戻る］に合っている。

## 3. 仕様

### 3.1 戻るボタン（layouts/app.blade.php・public/js/park.js・public/css/park.css）

- レイアウトに変数 `$back` を足す（`@extends` の配列で渡す）：文字列＝戻り先の URL／`false`＝出さない／渡さない＝ history。
- 出す条件：`$u && $passed && !$print && !($noTitle ?? false) && !$noPersonal && ($back ?? null) !== false && !in_array($path, ['/admin', '/ses', '/eg'], true)`。
- 形：`.ttl` の `</h1>` のあとに `<a class="btn ghost small ttl-back noprint" href="…">戻る</a>`。history のときは `data-back="history"` を付け、`href` はその立場のダッシュボード（今の立場の `/admin`・`/ses`・`/eg`）。
- park.js：`[data-back=history]` を押したとき、`document.referrer` が同じ origin で `history.length > 1` なら `preventDefault()` して `history.back()`。そうでなければ `href` のまま。
- CSS：`.ttl` を `display:flex; align-items:center; gap` に、`.ttl-back { margin-left:auto; flex:none; }`。h1 は `min-width:0` で折り返す。印刷で隠す。
- 戻り先（`'back' => …` を各 view の `@extends` に足す。`$base`・`list_url` は今の書き方に合わせる）：

| 画面 | 戻り先 |
|---|---|
| 管理者：`/admin/reports`・`/admin/ai`・`/admin/admins`・`/admin/settings`・`/admin/audit`・`/admin/ses`・`/admin/engineers`・`/admin/providers`・`/admin/cases`・`/admin/applications`・`/admin/contracts`・`/admin/invoices`・`/admin/messages`・`/admin/mail`・`/admin/inbound` | `/admin` |
| `/admin/skills` | `/admin/engineers` |
| `/admin/admins/new`・`/admin/admins/{id}` | `/admin/admins` |
| `/admin/admins/{id}/edit` | `/admin/admins/{id}` |
| `/admin/ses/new` | `/admin/ses` |
| `/admin/ses/{id}` | `/admin/ses?view=company` |
| `/admin/ses/{id}/edit`・`/approve`・`/users/new`・`/users/{uid}` | `/admin/ses/{id}` |
| `/admin/mail/{id}` | `/admin/mail` |
| プロバイダー（管理者・SES 共通の views）：一覧 | その立場のダッシュボード |
| プロバイダー：受けた案件（原文）・登録・詳細 | プロバイダーの一覧（`$base`） |
| プロバイダー：編集 | その詳細 |
| SES：`/ses/engineers`・`/ses/cases`・`/ses/applications`・`/ses/contracts`・`/ses/invoices`・`/ses/company` | `/ses` |
| `/ses/company/edit`・`/ses/company/users/new` | `/ses/company` |
| エンジニア：`/eg/offers`・`/eg/applications` | `/eg` |
| `/cases/new`・`/cases/{id}` | `list_url('cases')` |
| `/cases/{id}/edit`・`/cases/{id}/mail`・案内の確認の画面・`/searches/{sid}`（エンジニアを選択） | `/cases/{id}` |
| `/searches/{sid}/compose`・`/searches/{sid}/members/{eid}` | `/searches/{sid}` |
| `/cases/{id}/threads/{eid}` | 管理者・SES：`/threads`、エンジニア：`/cases/{id}` |
| `/engineers/{id}` | 本人（エンジニア）：`/eg`、ほか：`list_url('engineers')` |
| `/engineers/{id}/edit`・`/skills`・`/projects/*`・`/profile`・`/intro` | `/engineers/{id}` |
| `/engineers/{id}/messages` | 本人：`/eg`、ほか：`/engineers/{id}` |
| `/engineers/new` | 今のフォームの［戻る］と同じ（`$sesFixed` があれば `/admin/ses/{id}`、無ければ `list_url('engineers')`） |
| `/applications/{id}` | `list_url('applications')` |
| `/interviews/{id}` | `/applications/{aid}` |
| `/contracts/{id}` | `list_url('contracts')` |
| `/inbound/{id}` | 管理者：`/admin/inbound`、SES：`/inbound` |
| `/mails/{id}` | `/mails` |
| `/provider-mails/{id}` | 案件があれば `/cases/{id}`、無ければ history |
| `/account/profile` | `/account` |
| `/people/{id}/edit` | 今の `$back` |
| `/manual/{kind}`（ログイン中） | `/manual` |
| `/threads`・`/inbound`・`/mails`・`/mails/new`・`/notifications`・`/account`・`/manual` | history（無ければダッシュボード） |

- `false` を渡す画面：`account/welcome`・`account/complete`・`eg/consent`・`two-factor/challenge`・`public/login-role`（どれも `$passed` が偽のことが多いが、念のため明示）。

### 3.2 呼び名の置き換え

- 置き換えの表（表示する文だけ。コメントは直さなくてよいが、直してもよい）：

| 今 | 新 |
|---|---|
| SES代表担当者 | PARK窓口担当者 |
| 次のSES代表担当者 | 次のPARK窓口担当者 |
| 会社情報 | 企業情報 |
| 会社名 | 企業名 |
| 会社の電話番号・会社の郵便番号・会社の住所 | 企業の電話番号・企業の郵便番号・企業の住所（`Requirements` 46 行） |
| 所属の会社・この会社・その会社・前の会社・新しい会社・会社の全員 など | 所属の企業・この企業・その企業・前の企業・新しい企業・企業の全員 |
| 一覧の列・ボタン「会社」、表示の切り替え［会社］、「会社の表示で見る」 | 「企業」、［企業］、「企業の表示で見る」 |
| 「SES の会社」 | 「SES 企業」 |
| 会社を代表して（守秘義務の同意） | 企業を代表して |
| `AccountController` の項目名 `'ses_name' => 'SES名'` | `'企業正式名称'` |
| `PublicController::apply` の項目名 `'name' => '会社名'` | `'企業名'` |
| `ProviderReply` の注意の種類「会社名」 | 「企業名」 |
| `Requirements::ROLE_NAMES['rep']` | `'PARK窓口担当者'` |

- 対象：`resources/views/**`、`app/**` の画面・メール・お知らせ・flash・検査の文（`RegistrationText`・`Requirements`・`Registration`・`Workflow`・`DirectMerge`（お知らせの文「所属の会社が…」）・`EgStaff`・`CaseThread`・`Inbound`・`ProviderReply`・`DirectMail`・`AdminController`・`SesController`・`PublicController`・`AccountController`・`EngineerController` ほか grep の結果）、`resources/manuals/*.md`、`README.md`、`tests/**` の期待の文字列。
- 変えないもの：社名・辞書の語（0 章）、DB の列・値・URL、`database/migrations` の中身（終わった移行）、`PLAN-*.md`。
- 検査テスト（新規 `tests/Feature/V0230WordingTest.php`）：`resources/views` の全 blade と `resources/manuals/*.md` を読み、Blade のコメント `{{-- … --}}` を除き、社名の語（`株式会社|有限会社|合同会社|子会社|証券会社|カード会社`）を消してから、「会社」と「SES代表担当者」が 0 件であること。`app/Support/RegistrationText.php`・`app/Support/Requirements.php` も同じ（PHP の `//` コメントを除く）。

### 3.3 企業代表者

- migrate `2026_11_28_000001_ses_companies_ceo.php`（足すだけ）：`ses_companies.ceo_same` boolean not null default 1（`rep_mei` のあと）、`ceo_name` string(50) nullable。down は 2 列を落とす。既存の行は default で 1。
- helpers.php に `ceo_label(object $s): string`：`ceo_same` が真なら `(Registration::repName($s)[0] ?: '—').'（窓口に同じ）'`、偽なら `ceo_name`（空なら `—`）。ST- は view 側で `<x-code :v="$repCode" />` を前に置く（「窓口に同じ」のときだけ）。
- 入力の部品 `resources/views/partials/ceo-field.blade.php`（`$same`・`$name` を受ける）：見出し「企業代表者（必須）」、ラジオ `name="ceo_same"` 値 `1`「窓口に同じ」・`0`「記入」＋テキスト `name="ceo_name"`（`maxlength=50`、ラベル「企業代表者の氏名」）。JS なしでも送れる形（氏名の欄は常に出しておき、「窓口に同じ」のときは保存で無視する）。
- 検査（共通の関数を `Registration` に 1 つ。例 `ceoInput(array $all)`：整えた `['ceo_same' => 0|1, 'ceo_name' => ?string]` か、断る文を返す）：`ceo_same` が無い→ 1（H5）。`0`・`1` 以外→「企業代表者の選び方が正しくありません。」。`0` で氏名が空→「企業代表者の氏名を入れてください。」、51 文字以上→「企業代表者の氏名は50文字以内で入れてください。」。`1` のときは `ceo_name` を null にして保存する。
- 保存する所：`Workflow::applySes`（申込。管理者が登録する場合も）、`Registration::provisionalSes`（仮登録・承認）、`editProvisionalSes`、`AdminController` の企業の保存（mode=pending・registered）、`SesController` の `/ses/company`（窓口だけ。今の権限の確認のまま）、本登録 `finishPending`（窓口の本登録のとき）、`saveMissing`。
- 本登録・足りない項目：`Requirements::fields('ses', isRep=true)` に `'ceo_same' => ['label' => '企業代表者', 'mode' => CONFIRM, 'store' => 'company']` を足す（`ses_name` の後ろ）。`values()` は `ceo_same=1` なら `'1'`、`0` で氏名ありなら `'0'`、`0` で氏名なしなら null（＝足りない）。`register-fields` は `ceo_same` のとき `partials.ceo-field` を出す。`rules()` は `ceo_same` を `nullable|in:0,1`、`ceo_name` を `nullable|string|max:50|required_if:ceo_same,0`。`checkNotEmpty` は `ceo_same` を飛ばす。一般担当者・エンジニア・管理者の項目は変えない。
- 承認の画面（`sesApproveForm`）：申込の行の `ceo_same`・`ceo_name` を `$v` に入れる。
- 表示：`admin/ses-show`・`ses/company` の企業情報の `dl` で、「PARK窓口担当者」の次に `<dt>企業代表者</dt><dd>…</dd>`。
- 交代のお知らせ：`RegistrationText` の交代の本文に、`ceo_same` のときだけ C5 の 1 文を足す（引数を 1 つ足す）。
- 監査：企業代表者を変えたら、今の企業情報の保存と同じ監査に含める（氏名は監査の文に書かない。「企業代表者を変更」だけ）。

### 3.4 状況の言葉と欄外の説明

- helpers.php：
  - `sesStatus` を `['pending' => '申込済み', 'provisional' => '仮登録中', 'active' => '参加中', 'suspended' => '停止中', 'left' => '退会済み']`。
  - `engStatus` の `unavailable` を `休止中` に（`left` は残す。H9）。
  - `user_state()` の返す語：`仮登録`→`仮登録中`（`（期限切れ）`・`（心当たりなし）` も `仮登録中（…）`）、`停止`→`停止中`。`engineer_state()` の `仮登録（未送信）`→`仮登録中（未送信）`、D3 の停止中。`is_provisional_state()` は「仮登録」で始まるかのままで通る。
  - **語で比べている所を全部直す**：helpers.php 176 行（`'仮登録（期限切れ）'`）、`AdminController` 18 行 `PERSON_STATUSES`（表示を 仮登録中・停止中）・55 行 `=== '仮登録'`・141 行 `=== '停止'`、views の `$state === '停止'`（`admin/admin-show`・`admin/admins`・`admin/ses-show`・`admin/ses-user-show`・`ses/company`）、`admin/ses-index` 13 行 `!== '仮登録'`、`engineers/show` 29 行、`DummySeed` の `SES_LABEL`・`STATE_LABEL`（表示用）。比べるのは語でなく定数にしてもよい（例：`const ST_SUSPENDED = '停止中'`）。
  - 稼働状況の表示の関数 `work_badge(object $e)`：`status === 'left'` なら `—`、ほかは `badge('engStatus', …)`。
  - 説明の文の正本（定数 `PARK_STATUS_LEGEND`）：

**参加状況（企業）**
- 申込済み：参加のお申し込みを受け付け、管理者の確認を待っています。
- 仮登録中：管理者が確認し、PARK窓口担当者の本登録（ご案内から7日以内）を待っています。
- 参加中：PARK を使える状態です。
- 停止中：管理者が一時的に止めています。この企業の担当者はログインできません（再開できます）。
- 退会済み：PARK をやめた企業です。記録だけ残ります。

**登録状況（アカウント）**
- 仮登録中：ご案内のメールを送り、本人の本登録を待っています。期限が切れたもの・心当たりなしと返されたものは、後ろに（ ）で書きます。
- 参加中：本登録が済み、ログインできます。
- 停止中：一時的にログインできなくしています（再開できます）。
- 退会済み：ログインできません。記録だけ残ります。
- （エンジニアだけ）未送信：ログインのご案内をまだ送っていないエンジニアです。
- （エンジニアだけ）エンジニアの項目が未入力：ログインはできますが、エンジニアとしての登録がまだです。

**稼働状況（エンジニアの仕事）**
- 待機中：案件を探しています。案件のご案内の候補に出ます。
- 提案中：案件に応募して、選考が進んでいます（応募すると自動でこうなります）。
- 稼働中：契約した案件で働いています（契約を登録すると自動でこうなります）。
- 休止中：今は案件を受けません。ご案内の候補に出ません（本人か担当者が選びます）。

- 部品 `resources/views/components/status-legend.blade.php`：`@props(['kind', 'eg' => false])`。`<div class="status-legend noprint"><p class="muted"><b>{見出し}</b>とは</p><ul><li><b>{値}</b>：{説明}</li>…</ul></div>`。小さめの字（CSS `.status-legend { font-size:.85em; margin:.4em 0 1em; }`）。
- 置き場所（表・項目の外のすぐ下）：

| 画面 | 出す説明 |
|---|---|
| 管理者 SES・担当者一覧（企業の表示）`admin/ses-index` | ses |
| 管理者 SES・担当者一覧（人の表示）`admin/ses-people` | account・ses（企業の列に参加中以外の札が出るため） |
| 管理者 企業の詳細 `admin/ses-show` | 企業情報のカードの `dl` の下に ses、担当者の表の下に account、エンジニアの表の下に work と account(eg) |
| SES 企業の詳細 `ses/company`（窓口・一般） | 同上 |
| エンジニア一覧（管理者・SES） | 表（とページ送り）の下に work と account(eg) |
| エンジニアの詳細 `engineers/show`（管理者・SES・本人） | 基本の `dl` の下に work と account(eg) |
| エンジニアの編集 `engineers/form` | 稼働状況の選択のすぐ下に work |
| エンジニアのホーム `eg/home` | 数字の札の下に work |
| 管理者一覧・管理者の詳細・担当者の詳細 | account |

- SES ダッシュボードの数字の表の下の説明文に「稼働中・提案可（待機中と提案中）は、エンジニアの稼働状況で数えます。」を足す（帯の「稼働状況」の語はそのまま）。

### 3.5 プレーヤーごとの見え方（まとめ）

| | 管理者 | PARK窓口担当者 | 一般担当者 | エンジニア |
|---|---|---|---|---|
| 戻るボタン | 出る | 出る | 出る | 出る |
| 新しい呼び名 | 見る | 見る（札が「PARK窓口担当者のアカウント」） | 見る | 見る（所属の「企業名」） |
| 企業代表者 | 全企業を見る・直す（申込済み・仮登録中・参加中） | 自社を本登録で確かめる・企業情報で直す | 自社を見るだけ | 出ない |
| 参加状況 | 見る | 自社を見る | 自社を見る | 出ない |
| 登録状況 | 見る | 自社の人を見る | 自社の人を見る | 自分（詳細） |
| 稼働状況 | 見る・直す | 自社を見る・直す | 自社を見る・直す | 自分を見る・待機中／休止中を選ぶ |

## 4. 警告（グループ全体に効く変更）

- W1 呼び名・状況の言葉は、**全企業の全員の画面と、これから送るメール・お知らせ**で一斉に変わる（「SES代表担当者」→「PARK窓口担当者」、「会社」→「企業」、「申込中」→「申込済み」ほか）。送信済みのメール・お知らせ・監査の文は古いまま（H10）。
- W2 公開版で migrate すると、**今ある全企業の企業代表者が「窓口に同じ」**になり、企業情報に PARK窓口担当者の氏名が企業代表者として出る（その企業の窓口・一般担当者と管理者に見える。他社には見えない）。実際の代表者と違う企業は、窓口か管理者が直す必要がある。各社に直してもらうよう**連絡するなら、メールの送信になるので TEZZO の了承が要る**（この版では送らない）。
- W3 窓口の交代で、「窓口に同じ」の企業の企業代表者の表示が自動で変わる（交代のお知らせに 1 文を足して知らせる）。
- 他社に情報が見えるようになる変更は無い。

## 5. テスト（`tests/Feature`。新規は V0230 で始める）

| AC | 立場と手順 | 確かめること |
|---|---|---|
| A1・A3 | 管理者で `/admin/ses/1` を開く | `ttl-back` が 1 つ、`href` が `/admin/ses?view=company`。`data-back` なし |
| A1・A3 | PARK窓口担当者で `/ses/company/edit`、一般担当者で `/ses/company`、エンジニアで `/eg/offers` | 戻り先が `/ses/company`・`/ses`・`/eg` |
| A3 | 管理者で `/notifications` | `data-back="history"` と `href` が `/admin` |
| A1 | 案件 `/cases/{id}` を管理者・SES・エンジニアで | 戻り先が各立場の案件一覧（`/admin/cases`・`/ses/cases`・`/eg/offers`） |
| A2 | `/admin`・`/ses`・`/eg`・`/`・`/start/ses`・`/login`・`/engineers/{id}/sheet`・確認コードの画面・兼任の人の `/login/role` | `ttl-back` が無い |
| A5 | `ttl-back` の要素 | `noprint` が付いている |
| B1・B2 | 管理者で `/admin/ses/1`、窓口で `/ses/company`、一般で `/ses/company` | 「企業情報」「PARK窓口担当者」が出て、「会社情報」「SES代表担当者」が出ない。窓口のヘッダーの札が「PARK窓口担当者」 |
| B2 | 管理者が窓口を交代（`POST /admin/ses/{id}/rep`） | お知らせの題が「PARK窓口担当者が変わりました」 |
| B2 | 窓口を仮登録して本登録の画面 `/invite/{token}` | 「PARK窓口担当者として仮登録されています」 |
| B4 | 3.2 の検査テスト | 0 件 |
| C1・C2 | `/apply` に `ceo_same=0`・`ceo_name` 空で POST | 断られ、`ses_companies` が増えない。氏名ありなら `ceo_same=0`・`ceo_name` が入る。`ceo_same` なしなら `ceo_same=1` |
| C2 | 管理者で `/admin/ses/{申込済み}/approve` を開く | 申込で入れた「記入」と氏名が初めから入っている。承認の POST で値が保たれる |
| C2 | 管理者で `POST /admin/ses` に `ceo_same=0`・氏名 51 文字 | 断られる（「50文字以内」） |
| C2 | 窓口の本登録 `/invite/{token}` の画面 | 「企業代表者」のラジオが出る。一般担当者・エンジニアの本登録の画面には出ない。POST → 確認コードのあとに値が保存される |
| C3 | 管理者 `/admin/ses/{id}`、窓口・一般 `/ses/company` | 「企業代表者」の行。「窓口に同じ」なら ST- と窓口の氏名と「（窓口に同じ）」、「記入」なら記入した氏名 |
| C4 | 一般担当者で `GET /ses/company/edit`・`POST /ses/company` | 今と同じく断られ、`ceo_*` が変わらない。エンジニアで `/eg`・`/engineers/{自分}` に「企業代表者」の語が出ない |
| C5 | 「窓口に同じ」の企業で窓口を交代 | `/ses/company` の企業代表者が新しい窓口の氏名。お知らせの本文に C5 の 1 文。「記入」の企業では 1 文が無く、表示も変わらない |
| C6 | migrate 後（テストの DB）の既存の企業 | `ceo_same=1`。窓口でログインしても `/register/complete` に回されない |
| D1・D2 | 管理者 `/admin/ses?view=company`・`/admin/ses?view=people`・`/admin/engineers`、窓口 `/ses/engineers`、エンジニア `/eg` | 列・見出しが「参加状況」「登録状況」「稼働状況」。これらの表の見出しに「状態」が無い（案件などの画面は除く） |
| D1 | 申込済みの企業・休止のエンジニア・期限切れの仮登録の人 | 「申込済み」「休止中」「仮登録中（期限切れ）」 |
| D3 | 管理者がエンジニアを停止して `/engineers/{id}`・`/admin/engineers` | 登録状況が「停止中」。稼働状況の欄に「停止中」が出ない |
| D4 | `/admin/engineers` の稼働状況の選択肢 | 「退会済み」が無い。`?status=left` でも 200 |
| D6・D7 | 3.4 の表の各画面 | `class="status-legend` と見出し（「参加状況」とは など）が出る。説明の値が `<b>` |
| E1 | どこかの画面 | `v0.23.0` |

- 今のテストで直すもの（grep で探す）：「会社情報」「会社名」「SES代表担当者」「次のSES代表担当者」、`user_state` の `'仮登録'`・`'停止'` の assertSame（`AdminToAdminRegistrationTest`・`AdminToSesRegistrationTest`・`Step1AcceptanceTest`・`RegistrationFlowsTest` ほか）、`SuspendLeaveTest` の「停止中</span>」（D3 で場所が変わる）、`V0220ThemeTest` 167 行の `.ttl` の正規表現（`</h1>` のあとに［戻る］が入る。ログイン前の `/login` は今のまま）、`EmptyStateTest`・`ProfileAndDirectTest` などの「停止」。期待の語を変えるだけで、確かめる中身は残す。

## 6. マニュアル・README・用語集

- `resources/manuals/admin.md`・`admin-steps.md`・`ses.md`・`ses-steps.md`・`engineer.md`・`engineer-steps.md`：
  - 3.2 の置き換え（全部）。
  - 共通：「画面の題の右の［戻る］で、一つ前の画面（一覧など）に戻れます。」を、各マニュアルのはじめの画面の説明に 1 行。
  - 管理者・SES：「参加状況・登録状況・稼働状況」の節（3.4 の説明を短く。どの画面に出るか）。
  - 管理者：仮登録・承認・企業情報の編集の手順に「企業代表者（窓口に同じ／記入）」。
  - SES：本登録（窓口）と企業情報の編集の手順に「企業代表者」。一般担当者は見るだけ、と書く。
  - エンジニア：「状態」→「稼働状況」（待機中・休止中の選び方）、「アカウント」→「登録状況」。
- `README.md`：言葉の置き換え、版、migrate が 1 本増えること。
- `04_Manuals` の写し（41_Park-Project）は Leo が写し直す。
- **用語集（41_Park-Project の `06_Glossaries/用語集.md`）で Leo が直す項目**：
  - 10 行「担当者」：「PARK窓口担当者と一般担当者」に。
  - 11 行「SES代表担当者」：「PARK窓口担当者」の行を作り（企業に 1 人。2026-11-28 TEZZO が SES代表担当者から改名）、旧名は「使わない（2026-11-26〜11-27 に使った）」に。
  - 12 行「一般担当者」：「PARK窓口担当者以外の担当者」に。
  - 13 行「代表者」：「代表者」単独は今までどおり使わない。新しく「**企業代表者**」（企業を代表する人。社長など。PARK のアカウントではない。窓口に同じ／記入。2026-11-28 TEZZO）を足し、窓口（PARK窓口担当者）とは別の人と書く。
  - 14 行「仮登録」：状態の語は「仮登録中」。
  - 16 行「プレーヤー」：「管理者・PARK窓口担当者・一般担当者・EG」。
  - 新しい行：「企業」（PARK の画面では「会社」と言わず「企業」。業態の SES はそのまま。2026-11-28 TEZZO）、「参加状況」「登録状況」「稼働状況」（3.4 と同じ意味）。
  - あわせて 41_Park-Project の `CLAUDE.md`（「プレーヤー」の節の「SES代表担当者」）、`.claude/agents/park-*.md` の「SES代表担当者」も Leo が直す。

## 7. 作業の手順（段階ごとにテストを通して commit）

**段階 1 戻るボタン**
1. レイアウトに `$back` と出す条件・`ttl-back` を足す（3.1）。park.js に history の動き、park.css に `.ttl` の flex と `.ttl-back`。
2. 3.1 の表どおり、各 view の `@extends` に `'back' => …`（または `false`）を足す。
3. `V0220ThemeTest` 167 行の正規表現を直す。新規 `V0230BackTest`（5 章の A）。

**段階 2 状況の言葉**
4. helpers.php：`sesStatus`・`engStatus`・`user_state`・`engineer_state`（D3）・`work_badge`・`PARK_STATUS_LEGEND`。
5. 語で比べている所を全部直す（3.4 の一覧。`'停止'`・`'仮登録`・`'参加中'` を grep して漏れがないか）。
6. 見出し・列・絞り込みの名前（D2）、エンジニアの絞り込みから退会済みを外す（D4）、稼働状況の欄の「停止中」をやめる（D3）。
7. `x-status-legend` を作り、3.4 の表の場所に置く。SES ダッシュボードの説明文。
8. 今のテストの期待の語を直す。新規 `V0230StatusTest`（D）。

**段階 3 呼び名**
9. `Requirements::ROLE_NAMES`・`RegistrationText`・各 Service・Controller の文を 3.2 の表で置き換える。
10. views・manuals・README を置き換える（社名の語は残す）。
11. 今のテストの期待の語を直す。新規 `V0230WordingTest`（B。3.2 の検査を含む）。

**段階 4 企業代表者**
12. migrate を作る（3.3）。テストの DB で通ることだけ確かめる（手元・公開版の migrate は Leo）。
13. `ceo_label`・`partials/ceo-field`・`Registration::ceoInput`。
14. 申込・仮登録・承認・仮登録中の直し・申込中の直し・本登録後の編集（管理者・窓口）・本登録・足りない項目に入れる（3.3）。
15. 企業情報の表示 2 画面、交代のお知らせの 1 文、監査。
16. 新規 `V0230CeoTest`（C）。

**段階 5 仕上げ**
17. マニュアル 6 本・README（6 章）。
18. `config/park.php` を `v0.23.0`。
19. `php artisan test` 全体。→ park-reviewer → park-tester。

**Leo がやること（実装の外）**：前の PLAN.md の退避（冒頭）、commit・push、公開版への反映（`park-deploy.sh`。migrate は列 2 つの追加だけ）、`04_Manuals` の写し、用語集・CLAUDE.md・agents の言葉、W2 の連絡をするかの TEZZO への確認、公開版の画面の確認（企業の詳細の企業代表者・［戻る］・状況の説明）。
