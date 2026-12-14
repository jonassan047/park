# PLAN v0.60.0 応募メールに履歴書・業務経歴書を添付する／不備は本人に修正を頼み、直したら追加で送る

- 作成：2026-12-14（park-planner）。今の版：`config/park.php` の `v0.59.0` → **v0.60.0**。前の計画（v0.56.0）は Git の履歴にある。
- 先に読んだルール：`41_Park-Project/01_Rules/グループの見え方.md`（担当企業＝エンジニアの企業だけが進める。振った企業 A には何も増やさない）、`01_Rules/ダッシュボードの表示.md`（ベルの題は案件 ID から。自分の操作は控えだけ。数え方は変えない）、`01_Rules/マッチングのルール.md`（今回は必須・尚可・判定に触れない。M027 の「先方に出す文から社名・URL を消す」の考え方だけ添付にも当てる）。
- 呼び方：PV＝プロバイダー、EG＝エンジニア、担当者＝担当企業の担当者（PARK窓口担当者・一般担当者のどちらも。`CaseHandler::isHandler`。権限は今のまま）。PARK の「職務経歴書」は「業務経歴書」（`EngineerDocs::KINDS`）。
- 要求（TEZZO 2026-12-14 原文の要約）：SES が PV へ応募メールを送るとき、履歴書・業務経歴書を作成画面でダウンロードして確かめ、よければそのまま添付。不備があれば「後日送る」旨を書いて送り、同時に EG へ修正の依頼（画面とメール）。EG が直したら SES へ報告、SES は確かめて PV へ追加のメールを送る。

## 0. 今の事実（調べた結果）

- 応募メールの作成画面＝`/provider-mails/{id}`（`ProviderMailController::show`、`resources/views/provider-mails/show.blade.php` の下書きの欄）。入口は「選考・応募」の［応募書類作成］→ `/ses/applications/.../check`（`apply-check.blade.php`）→ `POST /case-mails/{id}/provider-draft` → 下書き。送るのは `ProviderReply::send`（トランザクションの中で `Notifier::queueMail(..., deliverNow: false)`、commit のあとに `Notifier::deliver`）。
- **メールに添付する仕組みは無い。** `mail_outbox` に添付の列・表は無く、`Notifier::deliver` は `Mail::raw` で本文だけを送る。`Mail::raw` のクロージャの `$msg`（`Illuminate\Mail\Message`）は `attach($path, ['as' => …, 'mime' => …])` が使えるので、Mailable は要らない。表と deliver の数行を足せばよい（外部ライブラリは足さない）。
- 書類：`EngineerDocs::generate($id, 'resume'|'careersheet', $actor, $anon)` が Excel を `storage/app/private/engineers/{id}/` に作り、`engineer_files` に1行足す（版ごとに残る）。**名前を伏せた版は業務経歴書だけ**（`careersheet(..., anon: true)`：氏名→イニシャル、ふりがな・現住所を出さない）。履歴書は氏名・ふりがな・生年月日・住所・電話・E-mail を全部出す。
- SES が書類を落とす入口：`GET /case-mails/{id}/doc/{resume|careersheet|careersheet-anon}`（`CaseMailController::doc`。担当企業の担当者だけ）。`ses/application.blade.php` と `cases/_card_mails.blade.php` にリンク。
- **PV に出るエンジニアはイニシャルだけ**（`ProviderReply` の決まり。本文に氏名・ふりがな・メール・電話・企業名が残ると送る前に止め、「このまま送る」で送れる）。`show.blade.php` にも「プロバイダーには…イニシャルで伝わります。企業名・氏名・連絡先は伝わりません」と出している。
- 「応募したい」の下書きの締めは「スキルシート（業務経歴書）は、別途お送りいたします。」（`ProviderReply::INTENTS['interested']`）。
- 通知：`Notifier::toEg`／`notify`（ベル＋メール。`$mail=false` でベルだけ）、担当企業の知らせ先は `CaseHandler::staff($caseId, $egId)`（送った人 → EG の担当者 → 企業の担当者全員）。ベルの題の段階は `notice_head()` の表で決まる。
- ToDo：`Todo::ses`・`Todo::eg`。SES の ToDo は URL でタブが決まる（`/provider-mails` は「案件」タブ）。
- EG が書類の元を直す画面：`/engineers/{id}/profile`（学歴・職歴・資格・志望動機など＝履歴書）、`/engineers/{id}`（職務概要・経験票・スキル＝業務経歴書）。EG 本人も開ける（`Perms::engineer`）。
- `provider_mails` を「最新の1通」で読む所：`ApplyBoard.php:186`（pm_sent／pm_draft）、`CaseHandler.php:30`、`PvMail.php:29`、`PipelineController.php:49`、`ProviderReply::draftFromCaseMail`（case_mail_id の下書き）、`ProviderMailController::fromCaseMail:175`、`Todo.php:102`、`CaseController.php:204`。追加送付の行が混ざると誤動作するので、3-2 の決め方で避ける。

## 1. 受け入れ条件

| # | 条件 |
|---|---|
| AC1 | 応募メール（意向「応募したい」）の作成画面に「添付書類」の欄が出る。履歴書・業務経歴書の行ごとに［ダウンロードして確認］があり、押すと**先方に送る版**（名前を伏せた版）の Excel が落ちる。 |
| AC2 | 行ごとに「確認しました。この版を添付する」／「不備あり（修正後に送る）」／「添付しない」を選ぶ（3つの中から1つ・必須）。「添付する」は、その下書きで［ダウンロードして確認］を押した版だけ選べる（押していなければサーバーが止める）。 |
| AC3 | 送ると、「添付する」を選んだ書類が、**ダウンロードして確認したのと同じファイル**で PV へのメールに添付される。ファイル名は `履歴書_{イニシャル}.xlsx`・`業務経歴書_{イニシャル}.xlsx`。 |
| AC4 | 送るときに本文の最後（署名の前）へ「■添付書類」の段を自動で足す。不備ありの書類は「（書類名）は、内容に不備があるため、修正のうえ改めてお送りいたします。」、添付しない書類は「（書類名）は、別途お送りいたします。」。画面の「送るときに自動で足します」の文と、送信前の確認の窓にもこの段を出す。 |
| AC5 | どの書類が不備か（履歴書／業務経歴書／両方）を選べ、不備があるときは「本人への修正のお願い（不備の内容）」を書ける（任意・1000字まで）。 |
| AC6 | 不備ありで送った時点で「書類の修正依頼」（状態：**修正依頼中**）ができ、EG にベル＋メールで修正のお願いが届く（どの書類か・不備の内容・直す画面へのリンク）。EG のホームの「今やること」にも出る。 |
| AC7 | EG は自分の依頼の画面で、直す画面（詳しいプロフィール／経歴・スキル）へ進め、自分で書類を書き出して確かめられ、［修正しました（担当者に知らせる）］を押せる（ひとこと任意・500字まで）。押すと状態が**修正報告済**になり、担当企業の担当者にベル＋メールが届く。 |
| AC8 | SES には確認待ちが出る：ToDo（「書類の修正の報告が届きました」）、元の応募メールの画面の「書類の修正」欄、応募の内容の画面（`ses/application`）の状態。 |
| AC9 | SES は元の応募メールの画面から［追加のメールを作る］で追加送付の下書きを作り、最新の書類を［ダウンロードして確認］して「添付する」を選び、PV へ送れる。送った行は `provider_mails` に `parent_id`＝元の応募メールで残り、件名の問い合わせ番号は元のメールと同じ、メールは元のメールへの返信（In-Reply-To）として届く。状態は**追加送信済**。EG にベル（メールなし）。 |
| AC10 | 本人がまだ報告していなくても（修正依頼中）、SES は確認のうえ追加のメールを送れる（本人が停止中・電話で直した、などで止まらないように）。 |
| AC11 | SES は修正報告済の依頼を［もう一度修正を頼む］（修正依頼中に戻り、EG にまたベル＋メール）、修正依頼中・修正報告済の依頼を［取り消す］（EG にベルだけ）ができる。 |
| AC12 | 権限：操作できるのは、そのエンジニアの担当企業の担当者（PARK窓口・一般）だけ。管理者は読むだけ（操作は 403）。ほかの企業（案件を振った A社を含む）には、画面は 404、お知らせも出ない。EG は自分の依頼だけ（ほかの EG の依頼は 404）。 |
| AC13 | 添付は送った時点の写しを別に保存し、あとで EG・SES が書類を消しても、送った記録とメールの再送（管理者の「メール」画面）に影響しない。1通の添付は合計 10MB まで。 |
| AC14 | 添付の中身に、エンジニアの氏名・ふりがな・メール・電話が残っていたら、本文と同じく送る前に止め、「このまま送る」で送れる。 |
| AC15 | 監査ログ：ダウンロード・依頼・報告・もう一度・取り消し・送信（添付の書類名つき）を残す。 |
| AC16 | 画面の名前は ID とセット（案件 CA-・エンジニア EG-・企業 SE-）。PV に出すのはイニシャルだけ。EG に出す画面・メールに PV の名前は出さない。 |
| AC17 | ダッシュボードの数（P提・G提・見送・提案・上位・受注）は変わらない（追加送付は「提案」に数えない）。 |

## 2. 仕様

### 2-1. 状態

`doc_fix_requests.status`：

| 値 | 表示 | 次 |
|---|---|---|
| `requested` | 修正依頼中 | EG の［修正しました］→ `reported`／SES の追加送付 → `sent`／SES の［取り消す］→ `cancelled` |
| `reported` | 修正報告済（確認待ち） | SES の追加送付 → `sent`／［もう一度修正を頼む］→ `requested`／［取り消す］→ `cancelled` |
| `sent` | 追加送信済 | おわり |
| `cancelled` | 取り消し | おわり |

- 案件×エンジニアで、開いている依頼（requested・reported）は1つだけ。2つ目の不備ありの送信は、新しく作らず、開いている依頼に書類の種類を足して不備の内容を書き足す（EG にはまた届く）。
- 移すときは `where('status', 今の値)` を条件に update し、0件なら「もう○○されています」と返す（二重押し・同時操作）。

### 2-2. データ（マイグレーション `2026_12_14_000002_doc_fix.php`。足すだけ・外部キーなし）

- `provider_mails` に列を足す
  - `parent_id`（nullable・index）：追加送付のとき、元の応募メール
  - `doc_fix_id`（nullable）：追加送付のとき、どの依頼の分か
  - `resume_doc`・`careersheet_doc`（string(8)、default `none`）：`attach`／`defect`／`none`
  - `resume_file_id`・`careersheet_file_id`（nullable）：［ダウンロードして確認］で作った `engineer_files.id`（確認した版）
  - `fix_note`（text, nullable）：不備の内容（本人へのお願い）
- 追加送付の行は `reply = 'docs'`（新しい値。`CaseMail::REPLIES` には足さず、画面では「書類の追加送付」と出す）、`case_mail_id = null`（案内メールに結び付けない＝`draftFromCaseMail`・`fromCaseMail`・`PipelineController` の「最新の下書き」に混ざらない）。
- 新しい表 `doc_fix_requests`：`id`、`case_id`、`engineer_id`、`ses_id`（担当企業）、`provider_mail_id`（不備ありで送った元の応募メール）、`resume`・`careersheet`（bool。不備の書類）、`note`（SES の不備の内容）、`status`、`requested_by`・`requested_at`、`eg_note`（EG のひとこと）、`reported_by`・`reported_at`、`followup_mail_id`、`sent_at`、`closed_by`・`closed_at`（取り消し）、`times`（頼んだ回数。default 1）、`created_at`・`updated_at`。index：(`case_id`,`engineer_id`)、`status`。ID の印（prefix）は付けない（CA-＋EG- で呼ぶ）。
- 新しい表 `mail_attachments`：`id`、`outbox_id`（index）、`path`（`mail-attachments/{outbox_id}/…`）、`filename`（先方に見える名前）、`mime`、`size`、`created_at`。
- `mail_outbox` に `in_reply_to`（string(255), nullable）を足す（追加送付を元のメールへの返信にするため）。

### 2-3. 書類（先方に送る版）

- `EngineerDocs::resume($id, bool $anon = false)` に名前を伏せた版を足す：氏名→イニシャル（無ければ「イニシャル未設定」）、ふりがな・住所のふりがな・電話・E-mail は空、生年月日は「満N歳」だけ、現住所は都道府県まで（先頭の「〇〇都／道／府／県」。取れなければ空）。学歴・職歴・資格・志望動機・本人希望は今のまま。
- `generate()` は `resume` でも `$anon` を受ける（ラベル「履歴書（名前を伏せた版）」、path の末尾 `_anon`）。`CaseMailController::doc` の kind に `resume-anon` を足す（`ses/application.blade.php` のリンクにも「履歴書（名前を伏せる）」を足す）。
- 先方に送るのは**両方とも名前を伏せた版**（仮置き P1）。
- `EngineerDocs::textOf(string $path): string`：Excel の全セルの文字をつないで返す（`PhpOffice\PhpSpreadsheet\IOFactory`。もう入っている）。送る前に `Inbound::leakKinds($e, textOf(...))` で氏名・ふりがな・メール・電話を確かめる（企業名は職歴に普通に出るので見ない。仮置き P6）。

### 2-4. 画面と操作（プレーヤーごと）

**SES（PARK窓口担当者・一般担当者。担当企業の人）**

1. 応募メールの作成画面（`/provider-mails/{id}`、`reply = interested` の下書き、`engineer_id` あり）
   - 「プロバイダーへの送信本文」の欄の、本文の下に「添付書類」の表：行＝履歴書・業務経歴書。列＝［ダウンロードして確認］（`GET /provider-mails/{id}/doc/{resume|careersheet}`）、ダウンロードした日時（無ければ「まだ確かめていません」）、選ぶ欄（ラジオ3つ、`name="resume_doc"`／`careersheet_doc`、`required`）。
   - 「不備あり」が1つでも選ばれたら「本人への修正のお願い（不備の内容）」の欄（`fix_note`）を出す（JS で出し入れ。値はいつも送る）。注記：「本人に届きます。プロバイダーの名前は書かないでください。」
   - 「送るときに…自動で足します」の文の下に、選んだ内容から作った「■添付書類」の段を出す（JS で選ぶたびに書き換え）。確認の窓にも同じ段を足す。
   - ［保存］でも選んだ内容と不備の内容を保存する（`ProviderReply::save` に引数を足す。`docs_form=1` の hidden があるときだけ読む）。
   - ダウンロードのあとでエンジニアの登録が変わっていたら（`engineers.updated_at` ＞ ファイルの `created_at`）、その行に「ダウンロードのあとで登録が変わりました。もう一度ダウンロードして確かめてください。」（止めはしない）。
   - 意向が「問い合わせ」「見送り」の下書きには欄を出さない（添付しない）。
2. 送ったあとの応募メールの画面（同じ URL、`status = sent`）
   - 「添付した書類」：ファイル名（［開く］で送った写しを落とせる。`GET /provider-mails/{id}/attachments/{aid}`）。
   - 依頼があれば「書類の修正」欄（`id="doc-fix"`）：状態のバッジ、不備の書類、不備の内容、頼んだ日・人（`<x-code>`＋名前）、本人の報告（日時・ひとこと）、追加送付のメール（あれば［開く］）。ボタン：［追加のメールを作る］（requested・reported。requested のときは確認の窓「本人の修正の報告はまだです。作りますか？」）、［もう一度修正を頼む］（reported。不備の内容の欄つき）、［取り消す］（requested・reported）。
3. 追加送付の下書き（`/provider-mails/{new}`、`reply = docs`）
   - 件名の初期値「【書類送付】{案件名}」、本文の初期値（宛名・名乗り・「先日ご提案いたしました案件「{案件名}」のエンジニア（{イニシャル}）について、修正後の書類をお送りいたします。ご確認のほど、よろしくお願いいたします。」）。意向の選ぶ欄は出さない。
   - 添付書類の表は 1 と同じ。選べるのは「添付する」「添付しない」だけ（不備ありは無し）。初期値：依頼で不備だった書類は未選択（必ず選ばせる）、それ以外は「添付しない」。「添付する」が1つも無ければ送れない（「追加で送る書類を選んでください」）。
   - ［追加のメールを作る］を2回押しても、同じ依頼の下書きが残っていればそれを開く（2つ作らない）。
4. 応募の内容の画面（`ses/application.blade.php`）・「選考・応募」の一覧（`partials/apply-sheet.blade.php`）
   - 状態の欄と［応募済］の下に「書類：修正依頼中／修正報告済（確認待ち）／追加送信済」を小さく出す（開いている依頼か、最後の依頼）。
5. ToDo（`Todo::ses`）
   - reported：「{EG-ID　氏名} さん「{案件名}」：書類の修正の報告が届きました」／「書類を確かめて、プロバイダーへ追加で送る」／`/provider-mails/{元}#doc-fix`
   - requested：「{EG-ID　氏名} さん「{案件名}」：書類の修正待ち」／「本人に声をかける（直っていれば追加で送れます）」／同じ URL
   - 追加送付の下書きは、今の「プロバイダーへの返信の下書き」の行に出る（題を「書類の追加送付の下書き」にする）。

**EG（本人）**

1. 依頼の画面 `GET /eg/doc-fixes/{id}`（本人の依頼だけ。ほかは 404）
   - 帯：`書類の修正のお願い　{CA-ID}　{案件名}`。出すもの：不備の書類、不備の内容（`UpperFlow::scrubForHome` で PV の企業名・担当者・メールを消して出す）、頼んだ担当者（企業名 氏名）、頼んだ日、状態。
   - 直す入口：履歴書→［詳しいプロフィールを直す］（`/engineers/{eid}/profile`）、業務経歴書→［経歴・スキルを直す］（`/engineers/{eid}`）。［書き出して確かめる］（今の `POST /engineers/{eid}/docs/generate`。本人には伏せない版で出る＝今のまま）。
   - ［修正しました（担当者に知らせる）］＋ひとこと（任意）：`POST /eg/doc-fixes/{id}/report`。requested のときだけ。reported・sent・cancelled では押せず、状態の文を出す。
2. ToDo（`Todo::eg`）：requested のとき「書類の修正のお願い「{案件名}」」／「書類の元（プロフィール・経歴）を直して、［修正しました］を押す」／`/eg/doc-fixes/{id}`。
3. EG は添付のファイル・PV の名前・送った本文を見ない。

**管理者**

- 応募メールの画面で、添付した書類の名前・写しの［開く］・「書類の修正」欄を読める（ボタンは出さない。POST は 403）。
- 管理者の「メール」画面の詳細に「添付：ファイル名（サイズ）」を出す（中身のダウンロードは出さない）。
- お知らせは届かない（今の提案メールと同じ）。

**PV**：メール（添付つき・「■添付書類」の段）を受け取るだけ。追加送付は同じ問い合わせ番号・元のメールへの返信として届く。返事のリンク（PvLinks）は追加送付には付けない。

### 2-5. 通知（だれから、だれへ）

題は保存のとき「（言葉）：{案件名}［CA-…］」（今の `$tail` と同じ作り）。`notice_head()` の表に `'/^(書類の修正のお願い|書類を修正しました|書類をプロバイダーへ送りました|書類の修正のお願いを取り消しました)：/u' => '提案'` を足す。

| いつ | だれへ | 題 | ベル | メール | リンク |
|---|---|---|---|---|---|
| 不備ありで送った | EG | 書類の修正のお願い | ○ | ○ | `/eg/doc-fixes/{id}` |
| もう一度頼んだ | EG | 書類の修正のお願い（{n}回目） | ○ | ○ | 同上 |
| EG が［修正しました］ | 担当企業の担当者（`CaseHandler::staff`） | 書類を修正しました | ○ | ○ | `/provider-mails/{元}#doc-fix` |
| 追加のメールを送った | EG | 書類をプロバイダーへ送りました | ○ | × | `/eg/doc-fixes/{id}` |
| 取り消した | EG | 書類の修正のお願いを取り消しました | ○ | × | 同上 |

- メールの本文に PV の名前を出さない（EG あて）。EG の氏名は SES あてだけ（`EG-ID　氏名`）。
- 操作した本人には出さない（`$exceptUserId`）。控えは出さない（今の提案メールの送信と同じ）。
- 振った企業（案件の `source_ses_id` が担当企業と違うとき）には何も出さない。

### 2-6. 送信（`ProviderReply::send` を広げる）

1. 下書きの `reply` が `interested` か `docs` で `engineer_id` があるとき、`resume_doc`・`careersheet_doc` を確かめる：`attach` は `*_file_id` があり、その `engineer_files` 行が同じエンジニアで、ファイルが残っていること（無ければ「先に［ダウンロードして確認］を押してください」「書類が見つかりません。もう一度ダウンロードしてください」）。`docs` は `defect` 不可・`attach` 1つ以上。
2. 添付の中身の確かめ（2-3 の textOf ＋ leakKinds）。残っていて `force` でなければ止める（本文の確かめと同じ文・同じ「このまま送る」）。
3. 本文：`interested` は「■添付書類」の段を署名の前に足す。添付が1つでもあれば、本文から「スキルシート（業務経歴書）は、別途お送りいたします。」の1文を消す（矛盾しないように）。`INTENTS['interested']` の締めは「ご検討のほど、よろしくお願いいたします。」に変える（段が「別途」を受け持つ）。`docs` は「■添付書類」の段だけ足す。
4. 問い合わせ番号：`interested` は今のまま新しく発行。`docs` は元の応募メールの `reply_token_id` を使う（新しく作らない。`ReplyTokens::attach` もしない＝PV の返信は元のメールに結び付く）。`mail_outbox.in_reply_to` に元のメールの `message_id`。`PvLinks` は `interested` だけ（今のまま）。
5. `queueMail` のあと、`Notifier::attach($outboxId, [[engineer_files の path, 先方のファイル名], …])`：`mail-attachments/{outbox_id}/` へ写して `mail_attachments` に行を足す。合計 10MB を超えたら止める（トランザクションごと戻す。写したファイルは消す）。
6. `interested` で不備ありが1つでもあれば `DocFix::open(...)`（2-1。開いている依頼があれば足す）→ EG へ通知（commit のあと）。`docs` は依頼を `sent` に（`followup_mail_id`・`sent_at`）→ EG へ通知。
7. `docs` では `case_mails` の返事・結果（`CaseMail::reply`、`result = pending`）、「プロバイダーへご返事を伝えました」の通知はしない。
8. 監査：`provider-mail-send` の detail に「添付：履歴書・業務経歴書」「不備：履歴書」を足す。

### 2-7. Notifier

- `deliver()`：`mail_attachments` を読み、`Mail::raw` のクロージャで `self::attachments($msg, $m)` を呼ぶ。`attachments()` は `headers()` と同じく、Symfony の `Email`（テスト）には `attachFromPath`、Laravel の `Message` には `attach($path, ['as', 'mime'])`。ファイルが無ければ例外 → 今の catch で `failed`（error「添付のファイルが見つかりません」）。
- `headers()`：`in_reply_to` があれば `In-Reply-To` と `References` を付ける（Symfony のときだけ。Message-ID と同じ扱い）。
- 管理者の再送（今の `deliver` の呼び直し）でも添付が付く。

### 2-8. 権限のまとめ

| 操作 | 担当企業の担当者 | 管理者 | ほかの企業の担当者（A社など） | EG |
|---|---|---|---|---|
| 応募メールの書類のダウンロード・選ぶ・送る | ○（`PR::canEdit`） | 403 | 404 | ルートで 403 |
| 送った添付の写しを開く | ○ | ○（`PR::canView`） | 404 | 403 |
| 依頼の欄を見る | ○ | ○（読むだけ） | 404 | — |
| 追加のメールを作る・もう一度・取り消す | ○ | 403 | 404 | 403 |
| `/eg/doc-fixes/{id}` を見る・報告 | — | —（ルートは role:eg） | — | 本人だけ（他人は 404） |

- 担当企業の判定はいつも「今の」`CaseHandler::isHandler`（エンジニアが移籍したら、移った先の企業になる＝今の決まりのまま）。
- 依頼の行の `ses_id` と今の担当企業が違えば、SES の操作は 404（移籍前の依頼は動かさない。仮置き P8）。

### 2-9. 境界の挙動

- 押していない書類を「添付する」で送る → 止める（AC2）。
- 2人が同時に送る → `lockForUpdate` で1通だけ（今のまま）。2人が同時に［追加のメールを作る］→ 依頼の行を `lockForUpdate`、下書きは1つ。
- EG が［修正しました］を2回 → 2回目は「もう報告しています」。取り消し・送信済のあと → 「この依頼は終わっています」。
- EG が停止中・退会済 → EG への通知は届かない（`egUsers` の今の決まり）。SES は AC10 で進められる。SES の依頼の欄に「本人は停止中のため、お知らせは届きません」を出す。
- 案件にプロバイダーが無い・アドレスが正しくない → 今の `NO_PROVIDER` で止める（追加送付も同じ）。
- 案件が「終了」でも、追加送付は送れる（担当者の判断。画面に「この案件は終了しています」と注記）。
- 元の応募メールの書類が0件（不備も添付も無し＝全部「添付しない」）→ 依頼は作らない。今までどおり。
- イニシャルが空のエンジニア → 先方のファイル名は `履歴書_エンジニア.xlsx`。
- 下書き画面を開いたまま、ほかの担当者が送った → 今の「もう送っています」。
- 反映前に作られた下書き（`resume_doc` が `none`）→ 画面で選ぶまで送信ボタンは押せる（`required` は画面だけ）。`docs_form` の無い送信（今のテスト・古い画面）は「添付しない」として今までどおり送る（仮置き P5）。

### 2-10. 個人情報・保存

- 先方に出す書類は名前を伏せた版だけ（2-3）。ファイル名もイニシャル。
- 添付の写しは `storage/app/private/mail-attachments/`（公開されない）。消す仕組みは作らない（データの削除は TEZZO の了承が要るため。古い写しの整理は別の件）。
- 外部のサービスへは何も渡さない（AI も使わない）。

## 3. 作業の手順（park-implementer）

1. マイグレーション `2026_12_14_000002_doc_fix.php`（2-2。down も書く）。
2. `EngineerDocs`：`resume($id, $anon)`、`generate` の resume の伏せた版、`textOf()`、先方用のファイル名を返す `pvFilename($e, $kind)`。
3. `CaseMailController::doc` に `resume-anon`、`ses/application.blade.php`・`cases/_card_mails.blade.php` にリンク。
4. `Notifier`：`attach()`、`attachments()`、`deliver()` の添付、`headers()` の In-Reply-To、`queueMail` は変えない。
5. 新しいサービス `app/Services/DocFix.php`：`open()`（作る／足す）、`report()`、`rerequest()`、`cancel()`、`followupDraft()`、`markSent()`、`canEdit($u, $fix)`（`CaseHandler::isHandler` ＋ ses_id 一致）、`openFor($caseId, $egId)`、`labels`、通知と監査。状態の移し方は 2-1。
6. `ProviderReply`：`INTENTS['interested']` の締め、`save()` に書類の選択と不備の内容、`send()` を 2-6 のとおり、`docsBlock()`（「■添付書類」の段を作る。画面の JS と同じ文）、`draftDocs()`（追加送付の下書きを作る）。`canEdit` は今のまま（reply=docs も同じ）。
7. `ProviderMailController`：`doc($id, $kind)`（GET。下書き・canEdit・engineer_id あり。伏せた版を generate して `*_file_id` に入れ、監査 `provider-mail-doc`、ダウンロード）、`attachment($id, $aid)`（GET。canView）、`followup($id)`・`rerequest($id)`・`cancelFix($id)`（POST。DocFix へ）。`show()` に依頼・添付・ダウンロード済みの情報を渡す。`upper()` は reply=docs で 404。
8. ルート（`role:admin,ses` の群）：`GET /provider-mails/{id}/doc/{kind}`、`GET /provider-mails/{id}/attachments/{aid}`、`POST /provider-mails/{id}/doc-fix/followup`・`/rerequest`・`/cancel`（throttle:20,1）。`role:eg` の群：`GET /eg/doc-fixes/{id}`、`POST /eg/doc-fixes/{id}/report`（throttle:20,1）。
9. `EgController`：`docFix($id)`・`docFixReport($id)`。ビュー `resources/views/eg/doc-fix.blade.php`。
10. `provider-mails/show.blade.php`：添付書類の表・不備の内容・「■添付書類」の見本・確認の窓、送った後の添付・「書類の修正」欄、reply=docs の見出し「書類の追加送付」（帯も）。JS は今のビューの書き方（インライン）に合わせる。
11. `provider_mails` を読む所の手当て：`ApplyBoard.php:186` は `reply != 'docs'`、`Todo.php:102` の題、`CaseController.php:204`（案件の画面の一覧で「書類の追加送付」と出す）、`InboundController`・`Inbound` は変えない（token は元のメールのまま）。`CaseBoard`・`UpperBoard`・`UpperFlow` は reply で絞っているので変えない（確かめるだけ）。
12. `Todo::ses`・`Todo::eg`（2-4）。`ApplyBoard`／`apply-sheet.blade.php`・`ses/application.blade.php` の書類の状態。
13. `helpers.php` の `notice_head()` に段階の行（2-5）。
14. 管理者の「メール」画面の詳細（`AdminController` の 675 行あたりとビュー）に添付の名前。
15. `config/park.php` を `v0.60.0`。README の変更履歴。
16. マニュアル（下の 5）。
17. テスト（下の 4）。`php artisan test` を全部流す（前からの V0190IntroEdgeTest 1件は落ちてよい）。今のテストで「別途お送りいたします」を見ているものは、新しい締めに合わせて直す。

## 4. テスト（`tests/Feature/V0600DocFixTest.php` ほか。`Storage::fake('local')`）

| AC | 手順（立場・どこで・何を押すと・何が出るか） |
|---|---|
| AC1・2 | 担当企業の担当者で `GET /provider-mails/{下書き}` → 「添付書類」・［ダウンロードして確認］が出る。`GET …/doc/resume` → 200・xlsx、`provider_mails.resume_file_id` が入る、`engineer_files` に `_anon` の行。押さずに `resume_doc=attach` で送信 → 止まり「先に［ダウンロード…」、`status` は draft のまま。 |
| AC3 | 両方ダウンロード → `attach` で送信 → `mail_attachments` 2行（filename `履歴書_{イニシャル}.xlsx` など）、写しのファイルが `mail-attachments/{outbox}/` にある、中身がダウンロードしたファイルと同じ（バイト一致）。`Notifier::attachments(new Email, $m)` で Email の添付が2つ。 |
| AC4 | 履歴書 `defect`・業務経歴書 `attach` で送信 → `mail_outbox.body` に「■添付書類」「履歴書は、内容に不備があるため、修正のうえ改めてお送りいたします。」、「別途お送りいたします」が無い。`none` だけ → 「別途お送りいたします。」が入る。 |
| AC5・6 | 上の送信で `doc_fix_requests` 1行（resume=1・careersheet=0・note・status=requested）。EG の `app_notifications` に「書類の修正のお願い：…［CA-…］」、`mail_outbox` に EG あて1通（PV の名前を含まない）。EG で `/eg` → ToDo に出る。 |
| AC7 | EG で `GET /eg/doc-fixes/{id}` → 200、不備の内容（PV の企業名を入れておき、消えていること）。`POST …/report` → status=reported、担当者に「書類を修正しました」のベル＋メール。もう一度 POST → 「もう報告しています」、通知は増えない。 |
| AC8 | 担当者で `/ses` の ToDo・`/provider-mails/{元}` の「書類の修正」欄・`ses/application` に「修正報告済」。 |
| AC9 | 担当者で `POST …/doc-fix/followup` → `reply=docs`・`parent_id`・`case_mail_id=null` の下書き。もう一度 → 同じ id。ダウンロード→attach→送信 → status=sent、`reply_token_id` が元と同じ、`mail_outbox.in_reply_to` が元の `message_id`、件名に同じ番号、依頼は `sent`、EG にベル（メールなし）、`pv_links` は増えない、`case_mails.result` は変わらない。 |
| AC10 | requested のまま followup → 作れて送れる。 |
| AC11 | reported で rerequest → requested・times=2・EG に「（2回目）」。cancel → cancelled・EG にベルだけ。cancelled のあと followup → 止まる。 |
| AC12 | 管理者で各 POST → 403、`GET /provider-mails/{元}` → 200（ボタンなし）。案件を振った A社の担当者で `GET /provider-mails/{B社の元}`・各 POST → 404、A社の担当者にお知らせ0件。ほかの EG で `/eg/doc-fixes/{id}` → 404。SES で `/eg/doc-fixes/{id}` → 403。 |
| AC13 | 送ったあと `engineer_files` の行とファイルを消す → `Notifier::deliver($outbox)`（mail.default を送れる設定にして）で添付が付く。10MB を超える偽のファイルで送る → 止まり、`mail_attachments`・写しが残らない。 |
| AC14 | エンジニアの電話番号を職歴の文に入れて伏せた版を作る → 送信が止まる、`force=1` で送れる。 |
| AC15 | `audit_log` に `provider-mail-doc`・`doc-fix-request`・`doc-fix-report`・`doc-fix-rerequest`・`doc-fix-cancel`、`provider-mail-send` の detail に「添付：」。 |
| AC16 | EG の画面の帯に `CA-…　案件名`、SES の ToDo に `EG-…　氏名`。伏せた版の履歴書に氏名・電話・E-mail が無く、イニシャルがある（`textOf`）。 |
| AC17 | 追加送付のあと、SES のダッシュボードの「提案」の数と「選考・応募」の［応募済］が変わらない（`ApplyBoard` の pm_sent が元のメールのまま）。 |
| 境界 | `notice_head('書類を修正しました：x［CA-000001］')` が `['CA-000001','提案',…]`。問い合わせ・見送りの下書きに「添付書類」が出ない。`docs_form` なしの送信は今までどおり（今のテストが通る）。 |

## 5. マニュアル（`resources/manuals/`。直したら Leo が `04_Manuals` に写す）

- `ses.md`・`ses-steps.md`：応募メールの「添付書類」（ダウンロードして確認 → 添付する／不備あり／添付しない）、不備のときの流れ（本人へのお願い → 報告 → ［追加のメールを作る］）、もう一度・取り消し。PV には名前を伏せた版が届くこと。
- `engineer.md`・`engineer-steps.md`：「書類の修正のお願い」が届いたら、直す画面 → 書き出して確かめる → ［修正しました］。
- `admin.md`：応募メールの画面の添付・書類の修正の欄は読むだけ、「メール」画面に添付の名前が出る。

## 6. 仮置き（Leo が決める。違えば直す）

- **P1** 先方に送る書類は、履歴書も業務経歴書も**名前を伏せた版**（イニシャル・連絡先なし・住所は都道府県まで）。理由：今の決まり「PV に出るエンジニアはイニシャルだけ。氏名・連絡先は伝わらない」（`ProviderReply`・作成画面の文）と合わせるため。**TEZZO の「履歴書を添付」は氏名入りの履歴書を出す意図かもしれず、今の決まりと食い違う可能性がある**（作業の進め方の d）。氏名入りを出すなら、伏せた版の代わりに実名版を選べる欄を足すだけで済む。
- **P2** 「確認済み」の印は、別のチェックではなく、ラジオの「確認しました。この版を添付する」で兼ねる。添付するのは［ダウンロードして確認］で作ったその版（あとで登録が変わっても差し替えない。注意の文だけ出す）。
- **P3** EG の「修正」は、PARK の登録（プロフィール・経歴・スキル）を直すこと。EG がファイルを上げて差し替える道は作らない（先方に出すのは、いつも PARK が書き出した伏せた版にするため）。
- **P4** 不備の内容は任意（1000字）。EG に出すときは PV の企業名・担当者・メールを消す。
- **P5** 書類の選択は画面では必須、サーバーは `docs_form=1` のときだけ確かめる（古い下書き・今のテストは「添付しない」として今までどおり）。
- **P6** 添付の中身の確かめは、氏名・ふりがな・メール・電話だけ（企業名は職歴に出るので見ない）。
- **P7** 追加送付は `provider_mails` の新しい行（`reply='docs'`・`parent_id`・`case_mail_id=null`）。問い合わせ番号は元のメールと同じ、返事のリンクは付けない、「提案」には数えない。
- **P8** 依頼は、作ったときの担当企業のもの。エンジニアが移籍したら、前の企業の依頼は動かせない（新しい企業で新しく応募する）。
- **P9** SES は本人の報告を待たずに追加送付できる（AC10）。案件が終了していても送れる。
- **P10** 添付は1通 10MB まで。写しは消さずに残す（整理は TEZZO の了承を取ってから別の件で）。
- **P11** 管理者にはお知らせを出さない。メール画面では添付の名前だけ（中身は応募メールの画面から）。
- **P12** ベルの段階は「提案」。Leo が `01_Rules/ダッシュボードの表示.md` の1章の表に5つの題を足し、記録に D018 を書く。

## 7. 了承が要るもの

- 公開版への反映（コード・migrate）は常時了承の範囲（Leo が `park-deploy.sh`）。
- 実際の PV へのメール送信は、担当者が画面で押したときだけ（PARK から勝手には送らない）。データの削除はしない。
