# PLAN v0.60.1 添付は「アップロードした書類」だけにする（PARK が書き出した版・名前を伏せた版はやめる）

- 作成：2026-12-14（park-planner）。今の版：`config/park.php` の `v0.60.0`（公開版に反映済み）→ **v0.60.1**。v0.60.0 の計画は Git の履歴にある。
- **TEZZO の決定（2026-12-14）**：「名前を伏せた版はカット。この状態では PV に見せられない。正式に EG が上げたもの（アップロードした書類）のみ今回の対象とする」。v0.60.0 の仮置き **P1（両方とも名前を伏せた版）・P3（直す＝PARK の登録を直す）・P6（添付の中身の確かめ）は無効**。
- 先に読んだルール：`01_Rules/グループの見え方.md`（応募メール・添付は担当企業だけ。振った A社には何も増やさない＝v0.60.0 のまま）、`01_Rules/ダッシュボードの表示.md`（ベルの題・数え方は変えない）、`01_Rules/マッチングのルール.md`（必須・尚可・判定に触れない。食い違いなし）。
- 呼び方：PV＝プロバイダー、EG＝エンジニア、担当者＝担当企業の担当者（PARK窓口担当者・一般担当者。`CaseHandler::isHandler`）。

## 0. 今の事実（v0.60.0 のつくり）

- アップロード：`EngineerController::uploadDoc`（`/engineers/{id}/docs/upload`。`loadForEdit`＝`Perms::engineer`：本人の EG・そのエンジニアの所属企業の担当者・管理者）→ `EngineerDocs::store`。`engineer_files` に `kind`（resume／careersheet／other）・`generated=false`・`uploaded_by`。mimes `pdf,xlsx,xls,docx,doc,jpg,jpeg,png,txt,csv`、10MB まで。画面の種類の初期値は「その他の書類」（`engineers/show.blade.php:105`）。
- 応募メールの作成画面（`/provider-mails/{id}`）の［ダウンロードして確認］＝`ProviderMailController::doc` が `EngineerDocs::generate(..., anon: true)` で**書き出して**落とし、`provider_mails.{kind}_file_id` に入れる。送るとき `ProviderReply::checkDocs` が `*_file_id` の行を確かめ、`EngineerDocs::textOf` ＋ `Inbound::leakKinds` で中身に氏名・連絡先が残っていれば止める。`Notifier::attach` が `mail-attachments/{outbox}/` へ写す（拡張子・mime は xlsx 決め打ち）。
- 書類の直し：`DocFix`（requested → reported → sent／cancelled）。EG の画面 `eg/doc-fix.blade.php` は「PARK の登録を直して書き出す」作り。
- 名前を伏せた版：**業務経歴書の伏せた版（`careersheet($id, true)`）は v0.60.0 より前からあり、ほかでも使う**（`engineers/show` の書き出し、`/engineers/{id}/sheet?anon=1`、グループのパートナーの `careersheet-anon`＝`CaseMailController::doc`、`PipelineController:58`、V0170・V0450 などのテスト）→ **残す**。**履歴書の伏せた版（`resume($id, true)`・`prefecture()`・`resume-anon`）は v0.60.0 で足しただけ**で、PV 向けの流れ以外に使い道が無い → **消す**。

## 1. 受け入れ条件

| # | 条件 |
|---|---|
| AC1 | 応募メール（応募したい）・追加送付の作成画面の「添付書類」に、書類（履歴書・業務経歴書）ごとに、そのエンジニアの**正式な書類**（2-1）を新しい順に出す（ファイル名・題名・上げた日時・上げた人）。PARK が書き出したもの（`generated=true`）・「その他の書類」は出さない。 |
| AC2 | 正式な書類が1つも無い書類の行には「**EG が未アップロード**」と出し、「添付する」は選べない（押せない。サーバーも止める）。選べるのは「不備あり（修正後に送る）」「添付しない」。 |
| AC3 | 行の各ファイルに［ダウンロードして確認］。押すと、**アップロードされたファイルそのもの**が落ち、その版がその下書きの「確認した版」になる（`*_file_id`）。複数あれば、確認した版が添付される（選び直しは、別の版の［ダウンロードして確認］）。何も確認していない行で「添付する」を選んで送ると止まる。 |
| AC4 | 送ると、確認した版が**バイト一致で**添付される（写しは `mail_attachments`。v0.60.0 の仕組み）。ファイル名は `履歴書_{イニシャル}.{元の拡張子}`、mime は拡張子に合わせる（pdf・xlsx・docx など）。 |
| AC5 | 確認した版より新しい正式な書類があれば、その行に「確認した版より新しい書類が上がっています」と出す（止めない）。 |
| AC6 | 添付の中身の確かめ（`textOf`＋`leakKinds`）はしない。氏名・連絡先が入っていても止めない・警告も出さない。**本文**の確かめ（氏名・ふりがな・メール・電話・企業名が残れば止める、「このまま送る」）は今のまま。 |
| AC7 | 画面の注意書きを実態に合わせる：「本文ではエンジニアをイニシャルで伝えます。添付する履歴書・業務経歴書は本人（または担当者）がアップロードしたファイルそのままで、氏名・連絡先が入っています」。「名前を伏せた版」「PARK が書き出し」の文は、PV 向けの流れから全部消す。 |
| AC8 | 不備ありで送ったとき、本文の「■添付書類」の段は、正式な書類が**有れば**「（書類名）は、内容に不備があるため、修正のうえ改めてお送りいたします。」、**無ければ**「（書類名）は、準備が整い次第、改めてお送りいたします。」。画面の見本・確認の窓も同じ。 |
| AC9 | 不備ありで送ると、EG に「書類の直しのお願い」（ベル＋メール）：「（書類名）のファイルを直して（まだ上げていなければ用意して）アップロードし、［アップロードしました］を押してください」。未アップロードだった書類は「まだアップロードされていません」と添える。 |
| AC10 | EG の依頼の画面（`/eg/doc-fixes/{id}`）に、依頼した書類ごとの**アップロード欄**（種類は固定）と、依頼のあとに上げたファイルの一覧を出す。上げると `engineer_files`（kind 固定・`generated=false`・`uploaded_by`＝本人）に入る。requested のときだけ上げられる。 |
| AC11 | ［アップロードしました（担当者に知らせる）］は、依頼したすべての書類について、**依頼のあと**（`requested_at` より後）に正式な書類が上がっていなければ押せない（サーバーも止める：「履歴書がまだアップロードされていません」）。押すと reported、担当者にベル＋メール（今のまま）。 |
| AC12 | 追加送付の下書きでは、依頼のあとに上がった最新の版の行に「依頼のあとに上がった最新の版」と印を付ける（既定のおすすめ）。確認・添付の決まりは AC3・AC4 と同じ。 |
| AC13 | SES の［追加のメールを作る］・［もう一度直しを頼む］・［取り消す］、本人の報告を待たずに送れること、権限（管理者は読むだけ・A社は 404・EG は本人だけ）は v0.60.0 のまま。 |
| AC14 | v0.60.0 で作った下書きの `*_file_id` が書き出した版（`generated=true`）を指していたら、「確認していない」扱い（送ると止まる。もう一度選んで確認すれば送れる）。 |
| AC15 | 履歴書の伏せた版（`resume-anon`）はやめる：`/case-mails/{id}/doc/resume-anon` は 404、SES の画面のリンク「履歴書（名前を伏せる）」は消える。業務経歴書の伏せた版・スキルシートの `?anon=1` は今のまま。 |
| AC16 | 監査：`provider-mail-doc`（確認したファイル）・`doc-upload`（EG の依頼の画面からも）・送信の detail「添付：…」。ID のルール：上げた人は `<x-code>`＋名前（担当者）／「本人」。 |
| AC17 | ダッシュボードの数・ベルの段階は変わらない。 |

## 2. 仕様

### 2-1. 正式な書類（`EngineerDocs::official($engineerId, $kind)`）

`engineer_files` の行で、次を全部満たすもの。新しい順（`created_at` desc, `id` desc）。

- `engineer_id` が同じ、`kind` が `resume`／`careersheet`、`generated = false`（ファイルが残っているかは、確認・送信のときに見る）
- `uploaded_by` が次のどちらか（**仮置き Q1**）
  - 本人の EG（`users.role='eg'` かつ `users.engineer_id = engineer_id`）
  - そのエンジニアの**今の**所属企業の担当者（`users.role='ses'` かつ `users.ses_id = engineers.ses_id`）＝代理
- 管理者が上げたもの・`uploaded_by` が空のもの（古い行）は含めない。

`EngineerDocs::isOfficial(object $file, object $e): bool` も作り、確認（ダウンロード）・送信・報告の判定はこれ1つで行う。画面に出す「上げた人」は、本人なら「本人」、担当者なら `<x-code :v="staff_code"/> 氏名（代理）`。

### 2-2. データ

- **マイグレーションは足さない**（列・表は v0.60.0 のものを使う）。
- `provider_mails.{kind}_file_id`：意味を「確認した**正式な書類**の `engineer_files.id`」に変える。
- 書き出した版を指す古い値は、そのまま残し、画面・送信で「確認していない」扱いにする（AC14。データは書き換えない）。

### 2-3. SES（担当企業の担当者）の画面と操作

1. 応募メール・追加送付の作成画面（`provider-mails/show.blade.php`）
   - 「添付書類」の表を、書類ごとのブロックに変える：見出し（履歴書／業務経歴書）→ 正式な書類の一覧（新しい順に5件まで。超えた分は「ほか N 件はエンジニアの詳細の『データ領域』にあります」。自社のエンジニアなら `/engineers/{id}#docs` へのリンク）→ 各行：題名・ファイル名・サイズ・上げた日時・上げた人・［ダウンロードして確認］（`GET /provider-mails/{id}/doc/{kind}/{fid}`）・確認した版なら「確認済み（この版を添付します）」。
   - 正式な書類が無い：「**EG が未アップロード**」。「添付する」のラジオは `disabled`。注記「不備あり（修正後に送る）を選ぶと、本人にアップロードをお願いします。」
   - 確認した版より新しい正式な書類がある：AC5 の注意。
   - 追加送付（`reply=docs`）：依頼の `requested_at` より後の最新の版に「依頼のあとに上がった最新の版」（AC12）。依頼のあとに何も上がっていなければ「依頼のあとのアップロードはまだありません」。
   - 扱いのラジオ（`DOC_CHOICES`）・不備の内容の欄・「■添付書類」の見本は v0.60.0 のまま。見本の JS に、書類ごとの「正式な書類が有るか」（`@js`）を渡し、AC8 の2つの文を出し分ける。
   - v0.60.0 の `stale`（登録の更新日と比べる）と `docLeaks`（中身の確かめの赤い枠）は消す。`force` の欄は本文の `leaks` があるときだけ。
   - 注意書き（28行目・56行目）を AC7 の文に替える。
2. 送ったあとの画面：「添付した書類」・「書類の直し」欄は v0.60.0 のまま。
3. SES の画面の書類リンク（`ses/application.blade.php:46`・`cases/_card_mails.blade.php:23`）から「履歴書（名前を伏せる）」を消す（ほかのリンクは残す）。

### 2-4. EG（本人）の画面と操作（`eg/doc-fix.blade.php`）

- 「直す」の欄を作り直す：「書類は、あなたがアップロードしたファイルをそのまま担当者がプロバイダーへ送ります。直したファイル（PDF・Excel・Word など、10MB まで）をアップロードしてください。」
- 依頼した書類ごとに：
  - アップロードの form（`POST /eg/doc-fixes/{id}/upload`、`multipart`、`kind` は hidden で固定、`file` 必須、`title` 任意）。requested のときだけ出す。
  - 依頼のあとに上げたファイル（2-1 の正式な書類のうち `created_at > requested_at`）：ファイル名・日時・［開く］（今の `/engineers/{eid}/docs/{fid}`）。無ければ「まだアップロードしていません」。
  - 前に上げたファイルがあれば「前に上げた版：ファイル名（日時）」（参考。報告の条件にはならない）。
- ［詳しいプロフィールを直す］［経歴・スキルを直す］［書き出して確かめる］は消す（PARK の書き出しは添付に使わないため）。
- ［アップロードしました（担当者に知らせる）］（今の［修正しました］の言い換え。`POST /eg/doc-fixes/{id}/report`）。依頼した書類のどれかが依頼のあとに上がっていなければ `disabled` と「履歴書をアップロードしてから押してください」。
- ToDo（`DocFix::egTodos`）の「すること」：「直したファイルをアップロードして、［アップロードしました］を押す」。

### 2-5. 管理者・PV

- 管理者：v0.60.0 のまま（読むだけ。添付の名前・写しの［開く］）。お知らせなし。
- PV：本文（イニシャル）＋添付（アップロードされたファイル。氏名入り）を受け取る。

### 2-6. 通知（v0.60.0 の題のまま。`notice_head()` の表も変えない）

| いつ | だれへ | 題 | 本文の変更 |
|---|---|---|---|
| 不備ありで送った／もう一度 | EG（ベル＋メール） | 書類の直しのお願い（n回目） | 「登録の内容を直して［修正しました］」→「（書類名）のファイルを直して（まだ上げていなければ用意して）アップロードし、［アップロードしました］を押してください」。未アップロードだった書類は「（書類名）は、まだアップロードされていません。」を足す |
| EG が報告 | 担当企業の担当者（ベル＋メール） | 書類を直しました | 「…を直しました」→「…の直したファイルをアップロードしました」。上げたファイル名を足す |
| 追加送付・取り消し | EG（ベル） | 今のまま | — |

PV の名前は EG あての文に出さない（今のまま）。

### 2-7. サーバーの処理

- `ProviderMailController::doc($id, $kind, $fid)`（ルートを `GET /provider-mails/{id}/doc/{kind}/{fid}` に変える。古い `/doc/{kind}` は消す＝404）
  - `edit`（canEdit）、下書き・`engineer_id` あり・`reply` が interested／docs・kind が DOC_KINDS。
  - `engineer_files` の `fid` が同じエンジニア・同じ kind・`isOfficial`・ファイルあり、でなければ 404。
  - `*_file_id = fid`（`where status=draft`）、監査 `provider-mail-doc`「#pm 履歴書 file#fid（ファイル名）」、`Storage::download($f->path, $f->filename)`（**元のファイル名・元の中身**。書き出さない）。
- `ProviderReply::checkDocs`
  - `attach`：`*_file_id` の行が同じエンジニア・同じ kind・`isOfficial`（generated の行はここで外れる＝AC14）でなければ「{書類}を添付するには、先に［ダウンロードして確認］を押してください。」。ファイルが無ければ「…が見つかりません。もう一度選んで確かめてください。」。正式な書類が1つも無いのに attach → 「{書類}は、まだアップロードされていません。」。
  - `textOf`／`leakKinds` の確かめを消す（AC6）。`$force` は本文の確かめにだけ効く。
  - `$files[] = [path, pvFilename($e, $k, ext), mime]`。合計 10MB の確かめは今のまま（超えたら「添付が大きすぎます（合計 10MB まで）。PDF にするなど、小さい版をアップロードしてもらってください。」）。
  - `defect` の書類について、正式な書類が有るかを返す（AC8 の文の出し分け、AC9 の「まだアップロードされていません」）。
- `ProviderReply::docsBlock($reply, $resume, $careersheet, array $hasFile = [])`：`defect` で `hasFile[k]` が false なら `DOC_LINES['missing']`（新しい行「%sは、準備が整い次第、改めてお送りいたします。」）。`hasFile` を渡さない呼び方は今までの文（互換）。
- `Notifier::attach($outboxId, $files)`：`$files` の3つ目（mime）を受ける（無ければ xlsx。前の呼び方と互換）。写しの拡張子は先方のファイル名の拡張子。
- `EngineerDocs`
  - `MIMES`（拡張子 → mime。pdf・xlsx・xls・docx・doc・jpg/jpeg・png・txt・csv）と `UPLOAD_RULE`（`required|file|max:10240|mimes:…`。`uploadDoc` と EG のアップロードで共通）。
  - `official()`・`isOfficial()`（2-1）。
  - `pvFilename($e, $kind, string $ext = 'xlsx')`。
  - 消す：`resume()` の `$anon` 引数と伏せた版の分岐、`prefecture()`、`textOf()`。`generate()` の `$anon` は業務経歴書のときだけ効くようにする（引数は残す）。コメントの「v0.60.0 プロバイダーへ送る版」を消す。
- `CaseMailController::doc`：kind から `resume-anon` を外す（404）。
- `DocFix`
  - `open()`：開いている依頼に足すときも `requested_at = now`・`requested_by = 送った人` にする（「依頼のあと」の基準を新しくするため）。
  - `uploadedSince(object $fix): array`：依頼した書類ごとに、`requested_at` より後の正式な書類（新しい順）。
  - `report()`：`uploadedSince` で依頼した書類のどれかが空なら `bad`「{書類}がまだアップロードされていません。アップロードしてから押してください。」。本文（2-6）。
  - `upload($u, $fix, UploadedFile, $kind, $title)`：status が requested、kind が依頼した書類、でなければ `bad`。`EngineerDocs::store`（`uploaded_by`＝本人）。題名が空なら「{書類}（{CA-…} の直し）」。
  - `tellEg()`・`egTodos()`・`sesTodos()` の文（2-4・2-6）。
- `EgController::docFixUpload($id)`：`fixOfMine` → `validate(EngineerDocs::UPLOAD_RULE)` → `DocFix::upload` → `/eg/doc-fixes/{id}` へ。`docFix()` に `uploaded`（`uploadedSince`）・`older`（前の版）を渡す。
- ルート：`role:eg` の群に `POST /eg/doc-fixes/{id}/upload`（`whereNumber`・`throttle:20,1`）。`role:admin,ses` の群の `GET /provider-mails/{id}/doc/{kind}` を `…/doc/{kind}/{fid}`（`whereNumber('fid')`）に変える。

### 2-8. 権限（v0.60.0 から変わる所だけ）

| 操作 | 担当企業の担当者 | 管理者 | A社など他社 | EG |
|---|---|---|---|---|
| 正式な書類を［ダウンロードして確認］ | ○ | 403 | 404 | 403（ルート） |
| `/eg/doc-fixes/{id}/upload` | 403（ルート） | 403 | 403 | 本人の依頼・requested だけ（他人は 404） |

### 2-9. 境界

- 確認したあとでファイルが消された（データ領域の［削除］）→ 送ると止まる（AC3）。送ったあとなら写しが残る（v0.60.0）。
- 確認したあとで本人が新しい版を上げた → 止めない。AC5 の注意だけ。
- 依頼のあとに上がったのが担当者（代理）の版だけ → 本人の報告の条件を満たす（2-1 に入るため）。担当者は報告を待たずに追加送付もできる。
- 本人が［アップロードしました］のあとに上げ直したい → 依頼の画面では上げられない（reported）。詳細のデータ領域で上げれば、担当者の画面に新しい版として出る（AC5）。
- エンジニアが移籍 → 前の企業の担当者が上げた版は正式な書類から外れる（2-1 の「今の」所属）。依頼は v0.60.0 の P8 のまま。
- 種類を「その他」で上げた → 出ない。データ領域の種類の欄に「応募メールに添付するときは『履歴書』『業務経歴書』を選んでください」と注記を足す（`engineers/show.blade.php`）。
- 画像（jpg・png）・txt・csv も、種類が履歴書・業務経歴書なら添付できる（仮置き Q4）。
- 2人で同時に送る・同時に取り消す → v0.60.0 のまま。

### 2-10. 個人情報

- 先方に渡るのは、本人・担当者がアップロードしたファイル（氏名・連絡先入り）。TEZZO の決定で許す。**本文**は今までどおりイニシャル（`ProviderReply` の決まりと `leaks` は残す）。`ProviderReply` のクラスの説明（13行目）に「添付はアップロードされた書類のまま（v0.60.1 TEZZO の決定）」を足す。
- グループの見え方とは食い違わない（添付は担当企業の応募メールだけ。A社は見られない）。
- 外部のサービス・AI には渡さない。データの削除はしない。

## 3. 作業の手順（park-implementer）

1. `EngineerDocs`：`MIMES`・`UPLOAD_RULE`・`official()`・`isOfficial()`・`pvFilename(…, $ext)`。`resume()` の `$anon`・`prefecture()`・`textOf()` を消す。`generate()` の `$anon` は careersheet だけ。
2. `EngineerController::uploadDoc` を `UPLOAD_RULE` に。`engineers/show.blade.php` の種類の注記。
3. `CaseMailController::doc` から `resume-anon`。`ses/application.blade.php`・`cases/_card_mails.blade.php` のリンク。
4. `Notifier::attach` の mime・拡張子。
5. `ProviderReply`：`DOC_LINES['missing']`、`docsBlock()` の `$hasFile`、`checkDocs()`（2-7）、`sendTx()` の段の作り（`hasFile` を渡す）と `DocFix::open` 後の EG への知らせ（未アップロードの書類）、クラスの説明。
6. `ProviderMailController`：`doc($id, $kind, $fid)`、`show()` の `docRows`（書類ごとの正式な書類の一覧・確認した版・新しい版の有無・依頼のあとの最新・`hasFile`）。`docLeaks`・`stale` を消す。
7. `provider-mails/show.blade.php`：2-3 のとおり。JS の見本に `hasFile`。
8. `DocFix`：`open()` の `requested_at`、`uploadedSince()`、`upload()`、`report()` の条件と本文、`tellEg()`・`egTodos()`・`sesTodos()` の文。
9. `EgController::docFix`・`docFixUpload`、`eg/doc-fix.blade.php`（2-4）。
10. `routes/web.php`（2-7）。
11. `config/park.php` を `v0.60.1`。README の変更履歴に v0.60.1、README 93行目（履歴書の伏せた版・仮置き P1）の段を「v0.60.1 でやめた」に直す。
12. マニュアル（5章）。
13. テスト（4章）。`php artisan test` を全部（前からの V0190IntroEdgeTest 1件は落ちてよい）。

## 4. テスト

`tests/Feature/V0600DocFixTest.php` を v0.60.1 に合わせて直し、新しい分は `tests/Feature/V0601UploadedDocsTest.php`。`Storage::fake('local')`、ファイルは `UploadedFile::fake()->create('rireki.pdf', 20, 'application/pdf')` など。

**V0600DocFixTest（47件）の追従**

- 共通の手順（「ダウンロードして確認」する helper）：書き出しではなく、本人で `POST /engineers/{eid}/docs/upload`（kind 指定）→ 担当者で `GET /provider-mails/{id}/doc/{kind}/{fid}` に変える。これで AC2〜AC13・AC15・AC17 などの残りはそのまま通る想定。
- 書き直す：`test_ac1_…anon_file`（→ 元のファイルが落ち、`*_file_id` が入る、`engineer_files` は増えない）、`test_ac3_both_attached_same_bytes_and_names`（ファイル名 `履歴書_AB.pdf` など・mime）、`test_ac3_empty_initials…`（`pvFilename($e,'resume','pdf')`）。
- 消す（置き換え）：`test_ac14_phone_left_in_attachment…`（→ V0601 の「氏名・電話入りでも止まらない」）、`test_ac16_ids_and_initials_only` の `textOf` の部分（→ 本文にイニシャルがあり氏名が無い、を残す）。
- 報告（report）を押すテスト（`test_ac7_…`・`test_ac8_…`・`test_ac11_…` など）：報告の前に、依頼のあとの本人のアップロードを足す。
- 不備ありで送るテストで「内容に不備があるため」を見ているもの：正式な書類が有る前提にそろえる（無い場合は V0601 の AC8）。
- `test_version_is_0600` → `v0.60.1`。

**V0601UploadedDocsTest（AC ごと。立場・どこで・何を押すと・何が出るか）**

| AC | 手順 |
|---|---|
| AC1 | 本人が履歴書（kind=resume）・その他（other）を上げ、担当者で書き出し（generate）もする → 担当者で `/provider-mails/{下書き}` に、上げた履歴書のファイル名と「本人」が出て、書き出した版・その他は出ない。管理者が上げた行・`uploaded_by` 空の行も出ない。担当者（代理）が上げた行は「（代理）」と `CH-…` 付きで出る。 |
| AC2 | 業務経歴書を上げていない → 「EG が未アップロード」、`careersheet_doc=attach` で送信 → 止まる、`status=draft`。 |
| AC3 | 2つ上げ、古い方を確認 → `resume_file_id`＝古い方。新しい方を確認 → 入れ替わる。別のエンジニアの fid・generate の fid・other の fid で `GET …/doc/resume/{fid}` → 404。確認せずに attach で送信 → 止まる。 |
| AC4 | PDF を上げて確認 → 送信 → `mail_attachments.filename`＝`履歴書_AB.pdf`、`mime`＝`application/pdf`、写しの中身が上げたファイルとバイト一致。`Notifier::attachments(new Email, $m)` で添付の mime が pdf。 |
| AC5 | 確認のあとに本人が新しい版を上げる → 画面に「確認した版より新しい書類が上がっています」、送信は通る（確認した版が付く）。 |
| AC6 | 氏名・電話入りのファイル（txt に氏名と電話を書いたもの）を上げて確認 → 送信が `force` なしで通る、画面に赤い枠が出ない。本文に氏名を入れる → 今までどおり止まる。 |
| AC7 | 作成画面に「名前を伏せた版」の文字が無く、「氏名・連絡先が入っています」がある。 |
| AC8 | 履歴書なし・業務経歴書ありで両方 defect → 本文に「履歴書は、準備が整い次第、改めてお送りいたします。」「業務経歴書は、内容に不備があるため、…」。 |
| AC9 | 上の送信で EG あてメールに「アップロード」「履歴書は、まだアップロードされていません」、PV の名前なし。 |
| AC10 | EG で `GET /eg/doc-fixes/{id}` → アップロード欄（依頼した書類だけ）。`POST …/upload`（kind=resume）→ `engineer_files` に `kind=resume・generated=0・uploaded_by=本人`、画面に出る。依頼していない kind → bad。reported・cancelled のとき → bad。ほかの EG → 404、SES → 403。11MB → バリデーションで止まる。 |
| AC11 | 依頼のあとに上げずに `POST …/report` → bad「まだアップロードされていません」、status は requested。依頼の前に上げてあった版だけ → 同じく bad。上げてから → reported、担当者にベル＋メール（本文にファイル名）。両方依頼で片方だけ上げた → bad。 |
| AC12 | 追加送付の下書きで、依頼のあとに上げた最新の版に「依頼のあとに上がった最新の版」。確認 → attach → 送信で付く。 |
| AC13 | V0600 の AC9〜AC12 のテストがそのまま通る。 |
| AC14 | v0.60.0 の形の下書き（`resume_file_id`＝generate した行、`resume_doc=attach`）を送る → 止まる。正式な書類を確認し直す → 送れる。 |
| AC15 | 担当者で `/case-mails/{id}/doc/resume-anon` → 404、`/case-mails/{id}/doc/careersheet-anon` → 今までどおり。`ses/application` に「履歴書（名前を伏せる）」が無い。 |
| AC16 | `audit_log` に `provider-mail-doc`（ファイル名つき）、EG の依頼の画面からの `doc-upload`。 |
| AC17 | 追加送付のあと、ダッシュボードの「提案」の数が変わらない（V0600 のテストで足りる）。 |
| 境界 | 移籍：前の企業の担当者が上げた版は、新しい企業の画面に出ない。担当者（代理）が依頼のあとに上げた版だけで、本人の報告が通る。開いている依頼に足したとき `requested_at` が新しくなる。 |

## 5. マニュアル（`resources/manuals/`。直したら Leo が `04_Manuals` に写す）

- `ses-steps.md`：119・120・229〜231行目（［ダウンロードして確認］は本人が上げたファイル、未アップロードの表示、伏せた版・「履歴書（名前を伏せる）」のリンクを消す、追加送付は「依頼のあとに上がった最新の版」）。
- `ses.md`：74行目（データ領域：応募メールに添付するのは種類を履歴書・業務経歴書にして上げたファイル。代理で上げられる）、211・286〜288・364行目（伏せた版→アップロードした書類、■添付書類の「準備が整い次第」の文）。
- `engineer-steps.md`：4-2a（129〜136行目）を「直したファイルをアップロード →［アップロードしました］」に。
- `engineer.md`：91行目（応募メールに添付されるのは、あなたが種類を履歴書・業務経歴書にして上げたファイル。氏名・連絡先が入ったまま先方に渡る）、93〜100行目。
- `admin.md`：251行目（「名前を伏せた履歴書・業務経歴書（Excel）」→「本人・担当者がアップロードした履歴書・業務経歴書」）。179行目は「業務経歴書は名前を伏せた版も」に直す。332・394行目（スキルシート・書き出す書類の話）は残す。

## 6. 仮置き（Leo が決める。違えば直す）

- **Q1 正式な書類＝本人の EG ＋ 今の所属企業の担当者（代理）が上げたもの**。管理者が上げたもの・上げた人の分からない古い行は含めない。理由：TEZZO の「正式に EG が上げたもの」は「PARK が書き出したもの」との対比で、本人がメールで渡したファイルを担当者が代わりに上げる場面がふつうにあるため。画面には「本人」／「担当者（代理）」を出して区別する。**本人の分だけに絞るなら、`isOfficial` の担当者の条件を外すだけ**。
- **Q2 添付の中身の確かめはやめる**（警告も出さない）。理由：氏名入りは TEZZO が許した。PDF・Word・画像は読めず、確かめが中途半端になる。本文の確かめは残す（本文はイニシャルのまま）。
- **Q3 本文はイニシャルのまま、添付は氏名入り**。画面の注意書きでそう書く。本文も実名にするかは別の件（今回は TEZZO の決定の範囲＝添付だけ）。
- **Q4 添付できる形式はアップロードで許しているもの全部**（pdf・xlsx・xls・docx・doc・jpg・png・txt・csv）。合計 10MB まで（v0.60.0 のまま）。
- **Q5 先方のファイル名は `履歴書_{イニシャル}.{元の拡張子}`**（元のファイル名は使わない。「最新_修正3」などがそのまま出ないように）。
- **Q6 未アップロードで不備ありにしたときの先方への文は「準備が整い次第、改めてお送りいたします」**（「内容に不備がある」と書くと事実と違うため）。PV に見える文なので、Leo が確かめる。
- **Q7 報告の条件は「依頼のあと（`requested_at` より後）に、依頼したすべての書類の正式な書類が上がっている」**。開いている依頼に書類を足したときも `requested_at` を新しくする。
- **Q8 依頼の画面のアップロードは requested のときだけ**。報告のあとに直したいときは、データ領域で上げる（担当者の画面に「新しい版」と出る）。
- **Q9 v0.60.0 の古い下書きの `*_file_id`（書き出した版）はデータを書き換えず、画面・送信で「確認していない」扱い**。
- **Q10 履歴書の伏せた版（`resume-anon`・`prefecture`）は消す。業務経歴書の伏せた版は、スキルシート・グループのパートナーの流れで使うので残す**。

## 7. 了承が要るもの

- 公開版への反映（コードの更新・キャッシュ。今回は migrate なし）は常時了承の範囲（Leo が `park-deploy.sh`）。
- 実際の PV へのメール送信は、担当者が画面で押したときだけ。データの削除はしない（古い書き出しの行・写しも残す）。
