# PLAN v0.46.0 エンジニア応募状況一覧：送った時点で出す・一覧から EG／担当者を追加

作成: 2026-12-11（park-planner）。前提の版: v0.45.2。

## 要求（TEZZO 2026-12-11、言葉のまま）

> SES権限、選考・応募画面
> エンジニア応募状況一覧へはエンジニア・担当者へメールを送った時点で表示される。
> また、この画面からEG・担当者の追加ができること。

## 守るルール（先に読む）

- `41_Park-Project/01_Rules/グループの見え方.md`：受注企業 A には、振った先 B のエンジニア・返事・辞退・紹介の有無を一切出さない。B に PV の金額・元のメールを出さない。
- `01_Rules/ダッシュボードの表示.md`：ダッシュボード・ベル・案件一覧の進捗は**変えない**（この画面だけの変更）。
- `01_Rules/マッチングのルール.md`：検索・合否・チェックの初期値（M015：合格した人には最初からチェック）は**変えない**。既存の検索画面をそのまま使う。

## 今のつくり（調べた結果）

- 一覧は `App\Services\ApplyBoard`。案件が出る条件は「自社のエンジニアの**返事がある**案内（`case_mails.reply != 'none'`）か、自社の応募（`applications`）」。返事なしの案内・担当者への依頼では出ない。
- 送る道は3つ：①検索→作成画面→`CaseSearch::sendProper`（`case_mails`＋`case_offers`）、②担当者への紹介の依頼 `CaseSearch::sendStaff`（`case_search_staff.sent_at`）、③案件の画面からの配信 `Workflow::distribute`（`case_offers` だけ）。
- **「自社の担当者への依頼」という仕組みは無い**。`CaseSearch::addStaff`／`findTargets` は他社の担当者だけを足せ、パートナー側（B）は担当者を足せない（`isPartnerSide` で false）。→ Leo の方針3の「B は自社の担当者も」「A は自社の担当者も」は今の権限に無いので、**担当者の追加は A（受注企業）が他社の担当者へ、だけ**にする（方針3の「既存の権限どおり」を優先。新しい送信処理は作らない）。
- 送ったあと（`openPhase === 'sent'`）は案件の画面に検索の欄が出ない。ただし `/searches/{sid}` は募集中なら開け、「送信済み」「依頼済み」の印と二重送信の防止（`sendProper` は送信済みを飛ばす、`sendStaff` は同じ担当者を飛ばす、`findTargets` は送信済み・依頼済みを出さない）が既にある。

## 受け入れ条件

| No | 条件 |
|---|---|
| U1 | 自社のエンジニアに案内メールを送った時点で、返事が無くても、その案件と行が一覧に出る。状態の文字は「**返事待ち**」。［応募書類作成］は出さない |
| U2 | 案件の画面からの配信（`case_offers` だけで `case_mails` が無い）も、送った時点で「返事待ち」の行が出る（仮置き P1） |
| U3 | 「返事待ち」の行も状態の文字から詳細画面が開ける。詳細では、案内に対して担当者が返事を記録できる（応募依頼・問合せ・見送り）。［提案メールを作る］は出さない |
| U4 | A が他社の担当者へ紹介の依頼を送った時点で、その案件と「担当者の行」が A の一覧に出る。行に出すのは **相手の企業（SE-＋名前）・担当者（CH-＋名前）・送った日** だけ。返事・辞退・紹介の有無・B のエンジニアは出さない |
| U5 | B に紹介の依頼が届いた時点で、その案件が B の一覧に出る。行は「紹介の依頼が届いた」自社の担当者（CH-＋名前）・依頼元（SE-＋企業名［CH-＋名前］）・届いた日。B 自身が辞退していれば「辞退」と出す（B 自身の情報なので出してよい） |
| U6 | 件数の列：提案＝自社が送った相手の数（エンジニアの行の全部〈返事待ちを含む〉＋A が送った担当者の行）。検討＝応募依頼＋問合せ＋応募作成。見送＝見送り。応募＝応募。B の「届いた依頼」の行は数えない。返事待ちは提案にだけ入る |
| U7 | 案件の行の下に［EG を追加］［担当者を追加］。押すと既存の「エンジニアを選択」（`/searches/{sid}`）の「エンジニア・担当者を追加」の欄が開き、既存の作成画面・送信処理で送る |
| U8 | 出す範囲：A（受注企業）は両方。B（紹介の依頼を受け、辞退していない）は［EG を追加］だけ。依頼を全部辞退した B・終了案件・募集中でない案件には出さない。サーバー側でも同じ条件で断る |
| U9 | すでに送った相手は二重に送らない。検索画面の「送信済み」「依頼済み」の印と、探す欄で出さない今の動きをそのまま使う |
| U10 | 一覧から入って送り終えたら（担当者の束が空になったら）、応募状況一覧へ戻る。戻り先のチェック・ページは `ApplyBoard::query()` で許した値だけで組み直す |
| U11 | PARK窓口担当者と一般担当者は同じ画面・同じ動き |
| U12 | 管理者の表（`/admin/applications` とその詳細）は変えない。共用の `ApplyBoard`・`partials/apply-sheet` を直しても、管理者の出力は今と同じ |
| U13 | 名前を出すところは ID とセット（EG-・CH-・SE-・CA-） |

## 仕様

### 1. 一覧に出る案件（SES の画面だけ。`$u->role === 'ses'`）

`ApplyBoard::caseIds()` を次の和にする（管理者は今のまま）。

- a. 自社のエンジニアへの案内（`mails()` の今の絞り方から `reply != 'none'` だけを外す）。
- b. 自社のエンジニアへの配信 `case_offers`（`engineers.ses_id = 自社`）。
- c. 自社が送った紹介の依頼：`case_search_staff.ses_id = 自社 AND sent_at IS NOT NULL AND partner_ses_id != 自社`。
- d. 自社に届いた紹介の依頼：`case_search_staff.partner_ses_id = 自社 AND sent_at IS NOT NULL`（辞退したものも含む）。
- e. 自社の応募（今のまま）。
- 下書きの案件の絞り（`cases()`）・進捗／終了の絞りは今のまま。

### 2. エンジニアの行の状態（`ApplyBoard::row()`）

- `LABELS`・`TONES` に `'waiting' => '返事待ち'`（tone は `mute`）を足す。
- 判定の順：今の applied → declined（応募）→ declined（案内の返事）→ drafting →（追加）**案内の返事が none、または案内が無く配信だけ → waiting**（配信の `case_offers.status = 'declined'` なら declined。理由は `decline_reason`、記録者は「本人」）→ question → request。
- 配信だけの行（`cm` が null）は `can_act = null`（返事を記録する案内メールが無いため）。

### 3. 担当者の行（SES の画面だけ。`$c->staff` に入れる）

- A（送った側）：`case_search_staff`（c の条件）。1担当者1行、送った日の順。出す項目：相手の企業 `ses_companies.code`＋`name`、担当者 `users.staff_code`＋`name`、`sent_at`、［開く］＝`/case-referrals/{stid}/sent`（既存。送った企業だけ開ける）。`declined_at`・`declined_note`・`engineer_ids` は**読まない**（SELECT に入れない）。
- B（受けた側）：`case_search_staff`（d の条件）。出す項目：受けた自社の担当者（CH-＋名前）、依頼元の企業（SE-＋名前）と送った人（`sent_by` の CH-＋名前）、届いた日、`declined_at` があれば「辞退」。［開く］＝`/cases/{id}#referral`（既存）。金額の文（`price_text`）・本文は出さない。
- 件数（U6）：`n_total = EG の行数 + A の担当者の行数`。`n_review`・`n_skip`・`n_applied` は今の数え方のまま（waiting は入らない）。

### 4. 表の部品（`partials/apply-sheet.blade.php`）

- `$asAdmin` の分岐は1文字も変えない。
- SES の分岐だけ：
  - 1つの案件の塊＝案件の行＋EG の行＋担当者の行＋追加の行。左の空き列（`td.blank`）の `rowspan` は「EG＋担当者＋追加の行」の数で、最初に出す行に置く（EG が0件で担当者だけの案件もある）。
  - 担当者の行（12列）：空き｜ID（担当者の CH-）｜氏名｜4列：A は「紹介の依頼を送りました　<x-code SE-> 企業名　送った日」／B は「紹介の依頼が届きました　依頼元 <x-code SE-> 企業名［<x-code CH-> 氏名］　届いた日」＋辞退なら「辞退」｜［開く］｜4列は空。
  - 追加の行（`$c->can_add_eg` か `$c->can_add_staff` のときだけ）：空き｜11列に POST のボタン ［EG を追加］［担当者を追加］。hidden に一覧の `$q`（`f`・`state[]`・`page`）を入れる。
- 空のときの文（SES だけ）：「貴社がエンジニア・担当者へ送った案件は、まだありません。」（管理者の文は今のまま）。

### 5. 一覧からの追加（新しい入口だけ。送る処理は既存）

- ルート：SES の群に `POST /ses/applications/{case}/add`（`whereNumber`、`throttle:30,1`）→ `SesController@applicationAdd`。入力 `kind` は `eg`／`staff` 以外 404。
- 出せるかの判定は1か所：`ApplyBoard::canAdd($u, $c): array{eg: bool, staff: bool}`。条件：SES・`status = 'open'`・`!CaseBoard::ended($c, CaseBoard::wonFor($sid))`・`CaseSearch::canUse()`。`staff` はさらに `CaseMail::canSend()`（受注企業）。一覧の表示とコントローラの両方で使う。満たさないとき：画面にボタンを出さない／POST は一覧へ戻して「この案件には、いま追加できません。」（bad）。
- 検索の用意：`CaseSearch::startFromBoard($u, $c): ?int`（新設。Services に置く）。
  1. 自分の検索（`case_id`＋`created_by`）があれば、それを使う（チェックはそのまま）。
  2. B（パートナー側）で無ければ、`liveRequest()` → `startFromRequest()`（依頼で名前の挙がった自社のエンジニアにチェック。今の［自社のエンジニアを検索する］と同じ）。
  3. A で無ければ、同じ企業のいちばん新しい検索の条件（無ければ `conditions($c, null)`）で `run()`。チェックの初期値は `run()` のまま（M015 に従う）。
- 戻り先の記録：`session()->put("apply_back.{$sid}", ApplyBoard::query($r->all()))`。
- 行き先：`/searches/{sid}#add`。flash は eg なら「追加するエンジニアを、一覧のチェックか下の欄で選んでください。」、staff なら「紹介をお願いする他社の担当者を、下の欄で企業名か氏名で探して足してください。」
- `cases/search-list.blade.php`：「エンジニア・担当者を追加」の card に `id="add"`。戻り先の記録があれば、上の操作に［応募状況一覧に戻る］（URL は `ApplyBoard::listUrl(記録の値)`）を足す。
- `CaseSearchController`：
  - `afterSent()`：束が空で、記録があれば `session()->pull()` して、その一覧へ戻す（メッセージは今の文。「案件の画面の…に記録してください」は「送った案件の…」に言い換える今の処理を通す）。記録が無ければ今のまま。
  - `nextPath()`・`compose()` の「送る相手は残っていません」：束が空で記録があれば一覧へ（pull しない）。
  - `run()`（案件の画面から検索し直したとき）：その検索の記録を `session()->forget()`（古い戻り先が残らないように）。
- 二重送信（U9）：新しい処理は作らない。今の「送信済み」「依頼済み」と `sendProper`・`sendStaff` の重複よけをそのまま使う。

### 6. 詳細画面（`ses/application.blade.php`）

- `$guides['waiting']`：「案内を送りました。本人の返事を待っています。返事がメールや電話で届いたときは、下で記録できます。」（ボタンの無い立場は「本人の返事を待っています。」）。
- 次の操作（waiting）：`can_act === 'source'` なら今の返事の記録フォーム（`/case-mails/{id}/reply`、応募依頼・問合せ・見送り、要点、hidden で back=apply）を出す。`can_thread` なら［やり取り］。`can_act` が無ければ「返事は本人が PARK の画面で行います。」＋［案件を開く］。
- ［提案メールを作る］・精査の欄（`$showCheck` は request/drafting だけ）は出さない（今の条件のままで出ない）。

### 7. 通知・メール

- 新しいメール・お知らせは無い。ベル・ダッシュボードの数え方は変えない。

### 8. データ

- **migrate は不要**（列・表を足さない。戻り先はセッション）。

## 仮置き（Leo が決める。違えば直す）

- P1：案件の画面からの配信（`case_offers` だけ）も「メールを送った」に含める。ダッシュボードの P提 が配信も数えているのにそろえるため。
- P2：［担当者を追加］は A だけ（他社の担当者）。自社の担当者への依頼は仕組みが無く、方針3の「既存の権限どおり」「新しい送信処理を作らない」を優先した。自社の担当者に頼む道が要るなら、別の要求として起こす。
- P3：提案の数に A の担当者の行を入れる（送った相手の数）。B の届いた依頼の行は入れない。
- P4：B の担当者の行に、B 自身の辞退は「辞退」と出す（A には出さない）。
- P5：一覧から新しく作る検索のチェックは `run()` の初期値のまま（合格者にチェック。M015）。
- P6：検索画面のボタンは2つとも同じ欄（`#add`）へ。違いは flash の文だけ。

## 境界の挙動

| 場合 | 挙動 |
|---|---|
| 管理者が `/admin/applications` を開く | 今と同じ（返事なしの行・担当者の行・追加の行は出ない） |
| エンジニアが POST `/ses/applications/{case}/add` | 403（role:ses） |
| ほかの企業の案件・依頼の届いていない他社の案件を POST | `canUse` が偽 → 一覧へ戻して bad |
| 依頼を全部辞退した B | 案件は一覧に出る（担当者の行に「辞退」）。追加のボタンは出さない。POST は bad |
| B が `kind=staff` を POST | bad（`canAdd()['staff']` が偽） |
| 終了案件・募集中でない案件 | ボタンを出さない。POST は bad |
| 自社の検索が既にある | 作り直さず、そのまま開く（チェックを壊さない） |
| 送る相手を選ばずに作成 | 今のまま「送る相手を選んでください。」 |
| 1通も送れなかった | 束が空で記録があれば一覧へ（bad の文）。無ければ今のまま |
| 戻り先の値に入れ子の配列・不正な page | `ApplyBoard::query()` で捨てる |
| 移った（退職・移籍した）エンジニアへの古い案内 | `mails()` の今の絞り（今の所属が自社）のまま。出ない |
| 他社のエンジニア | A の一覧にはどの形でも出ない（`mails`・`applications`・`case_offers` は自社のエンジニアだけ。担当者の行は B の情報を読まない） |
| 0件 | SES は新しい空の文、管理者は今の文 |

## 変えるファイル

- `app/Services/ApplyBoard.php`：`caseIds`／`mails`（SES のとき返事なしも）／配信の読み込み／`row`（waiting）／担当者の行／件数／`canAdd()`。
- `app/Services/CaseSearch.php`：`startFromBoard()`。
- `app/Http/Controllers/SesController.php`：`applicationAdd()`。
- `app/Http/Controllers/CaseSearchController.php`：`afterSent`・`nextPath`・`compose`・`run`・`index`（戻り先）。
- `routes/web.php`：POST `/ses/applications/{case}/add`。
- `resources/views/partials/apply-sheet.blade.php`（SES の分岐だけ）、`resources/views/ses/application.blade.php`、`resources/views/cases/search-list.blade.php`。
- CSS（必要なら）：担当者の行・追加の行の見た目（今のクラスを使い、色は足さない）。
- `config/park.php`・`README.md`：v0.46.0（版を確かめる既存テストも今までどおり上げる）。
- マニュアル：`resources/manuals/ses.md` の6章（「返事の無いエンジニアも出ません」を直す。返事待ち・担当者の行・追加のボタン）、`resources/manuals/ses-steps.md` の 4-17 に手順を足す（返事待ちの記録、［EG を追加］［担当者を追加］→ 送ると一覧へ戻る）、`resources/manuals/admin.md`・`admin-steps.md` の「SES の画面と同じ中身」に「返事待ち・担当者の行・追加のボタンは SES の画面だけ」と一文。エンジニア向けは変えない。写し（`41_Park-Project/04_Manuals`）は Leo が写し直す。

## 作業手順

1. `ApplyBoard`：`mails(?int $sid, bool $waiting = false)` にし、`page`／`pair` から `$u->role === 'ses'` を渡す。`caseIds` に配信と担当者の依頼（c・d）を足す（SES のときだけ）。
2. `fill`：配信の行（`case_offers`）を EG の組に混ぜる。`row` に waiting と配信の見送りを足す。
3. `fill`：担当者の行（A／B で読む列を分ける。A は辞退の列を読まない）と件数（U6）。`canAdd()` を足し、`$c->can_add_eg`・`$c->can_add_staff` を入れる（SES のときだけ）。
4. `apply-sheet`：SES の分岐に担当者の行・追加の行・rowspan・空の文。管理者の分岐は触らない。
5. `ses/application`：waiting の案内と操作。
6. `CaseSearch::startFromBoard()`、`SesController::applicationAdd()`、ルート。
7. `CaseSearchController`：戻り先の記録の読み書き。`search-list` に `id="add"` と［応募状況一覧に戻る］。
8. 既存テストの直し：`V0270ApplyBoardTest` の `test_a4_a5_k3_counts_and_labels`（無言 四郎が「返事待ち」で出る・X案件の件数が `[4, 3, 0, 0]`）、`test_b1_only_replies_or_applications_and_draft_cases`（返事なしだけ案件が出る。空の文の定数）。ほかに返事なしで「出ない」を前提にしたもの（`V0290ApplyDetailTest` の 40・101 行あたり）を確かめる。
9. 新しいテスト `tests/Feature/V0460ApplyBoardSentTest.php`（下）。
10. マニュアル・版・README。

## テスト（`tests/Feature/V0460ApplyBoardSentTest.php`）

企業 A（受注）・B（グループの他社）・C（無関係）、各社に PARK窓口担当者と一般担当者、管理者を用意。

| 条件 | 手順と確かめること |
|---|---|
| U1 | A の担当者が自社の EG1 に `sendProper`（または `case_mails` を reply=none で作る）→ A の窓口・一般の両方で GET `/ses/applications`：案件の CA-・EG1 の EG-＋氏名・「返事待ち」が出る。`応募書類作成` が出ない。`board()` の件数が `[1,0,0,0]` |
| U2 | `Workflow::distribute` で EG2 に配信だけ → 同じ案件に EG2 の「返事待ち」。EG2 が見送ると「見送り」、理由が出る |
| U3 | 「返事待ち」の行の詳細 GET `/ses/applications/{case}/{eg}` が 200。「提案メールを作る」が無い。返事の記録フォームがある。POST `/case-mails/{id}/reply`（reply=interested・back=apply）→ 詳細へ戻り「応募依頼」 |
| U4 | A が B の担当者へ `sendStaff` → A の一覧に案件・B の SE-＋企業名・担当者の CH-＋氏名・送った日。B が辞退（`CaseSearch::decline`）・B が自社の EG3 に送る・EG3 が応募、のどれのあとも、A の HTML に「辞退」・EG3 の氏名・イニシャル・EG- が出ない。A の件数の提案は 1 のまま |
| U5 | 同じ状態で B の一覧：案件・依頼元の A の SE-＋企業名［CH-＋氏名］・届いた日。B が辞退すると「辞退」。B が EG3 に送ると EG3 の「返事待ち」の行。B の HTML に PV の金額（`cases.price` の表示）・元のメールが出ない |
| U6 | 返事待ち1・応募依頼1・見送り1・応募1・A の担当者の行1 → A の件数 `[5,1,1,1]`。B の届いた依頼の行は B の件数に入らない |
| U7 | A で POST `/ses/applications/{case}/add`（kind=eg）→ `/searches/{sid}#add` へ。自分の検索が無ければ作られる。kind=staff も同じ所へ。flash の文 |
| U8 | B（依頼あり・辞退なし）の HTML に［EG を追加］があり［担当者を追加］が無い。B の kind=staff は bad。依頼を辞退した B・終了案件・`status != open` はボタンが無く、POST は bad。C の POST は bad。EG の POST は 403 |
| U9 | 送信済みの EG1 は検索画面で「送信済み」、探す欄に出ない。`sendStaff` を同じ担当者へもう一度 → 送られない（`mail_outbox` が増えない） |
| U10 | 一覧（`f=1&state[]=progress&page=2` を付けて）から add → 検索 → 作成 → `sendProper` → リダイレクト先が `/ses/applications?f=1&state[0]=progress&page=2` の形（`ApplyBoard::listUrl`）。`state[]` に配列の入れ子・`page=abc` を入れても捨てられる。案件の画面から `run` し直したあとは、今までどおり次の新規案件／`/ses#cases` |
| U11 | U1・U4・U7 を窓口と一般担当者の両方で回す |
| U12 | 同じデータで管理者の `/admin/applications` と詳細：返事待ちの行・担当者の行・追加のボタンが無い。`ApplyBoard::page($admin, …, null)` の件数が変更前と同じ値 |
| U13 | 上の各画面で、EG-・CH-・SE-・CA- が名前と並んで出る（`<x-code>`） |

## 了承が要る手順

- 無し（データの削除・メールの一斉送信・`.env` の変更は無い）。公開版への反映は常時了承の範囲（`park-deploy.sh`。migrate は無い）。

## Leo への申し送り

- 方針3の「自社の担当者への依頼」は今の仕組みに無いので、P2 のとおり外した。
- 「提案」の数え方（U6）は応募状況一覧だけの決まり。`01_Rules/ダッシュボードの表示.md` の2章の「数え方」の近くに、D012 として記録しておくとよい（ダッシュボードの数は変えない旨も）。
