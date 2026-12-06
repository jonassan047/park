# PLAN v0.39.0：フローの反映（新規案件の表示・送信後の行き先・見送りの理由・返信内容の精査）

TEZZO の依頼（2026-12-06）：TEZZO の Excel「261206_フロー.xlsx」（シート「フローと単語の整理」）のフローを、現行と矛盾しない範囲で反映する。反映するのは A〜D の4つだけ（TEZZO 決定）。版は v0.38.10 → **v0.39.0**。計画は park-planner。

- 正本のルール：`D:/Workspace/41_Park-Project/01_Rules/ダッシュボードの表示.md`（A・B・C の数え方）、`01_Rules/マッチングのルール.md` の M019・M020（D の必須チェックで参照するだけ。マッチングの判定・点数は変えない）。
- 反映しないもの：S社（他社の担当者）からプロバイダーへの直接応募（現行どおり［受注 SES に提案を頼む］まで）。「受注 SES」の呼び名（「受託SES」にしない）。管理者の画面の流れ。
- プレーヤー：管理者・PARK窓口担当者・一般担当者・エンジニア（窓口と一般担当者はどちらも `role=ses`。同じ企業なら同じ動き）。
- DB：migrate 1件（D の列を `case_mails` に足す）。メールの送信を増やさない（お知らせ＝ベルだけ）。データの削除なし。
- 名前を出すところは ID とセット（`<x-code>`＋名前、タイトルは `id_title()`）。他社のエンジニアはイニシャルのまま。
- テストは架空の名前・`@example.test`。外部サービスは使わない。
- 注：planner の席では Excel を開けなかった（シェルなし）。Excel の行の中身は Leo の依頼文（13・10・12・19・26〜28行目の引用）に拠った。食い違いがあれば Leo が直す。

---

## A. 新規案件の表示（ダッシュボードの案件一覧）

### 今の形
- `App\Services\CaseBoard::page()` が SES のダッシュボードの案件一覧を作る。他社の案件は、紹介の依頼が届いた分だけ（v0.38.10）。
- `CaseBoard::fill()` が行ごとに `$c->phase = CaseSearch::openPhase($u, $c)` を入れる。`openPhase()`：自社案件は「自社の誰かが送った＝`sent`／まだ＝`search`」、他社案件は「依頼なし＝`none`／自社から案内メールを送った＝`sent`／辞退していない依頼あり＝`search`／全部辞退＝`declined`」。送ったかは**企業単位**（D003）。
- 表示：`resources/views/ses/dashboard.blade.php` の `table.case-board`。色は `public/css/park.css`（緑地 `--blue3`、登録系ボタン `.btn.reg` は `#b0285f`、受注の色 `.res-p` など）。

### 仕様
- 「新規案件」＝ `phase === 'search'` かつ 案件の状態が `open` かつ 終了していない（`!$c->ended`）。自社案件（受注 SES）と、紹介の依頼が届いて自社がまだ送っていない他社の案件（S社）の両方。下書き（`draft`）・募集終了・辞退した依頼の案件は対象外。
- `CaseBoard::fill()` で `$c->is_new`（bool）を足す。判定は `CaseBoard::isNew($c)`（静的関数。B でも使う）。
- 表示：行に `class="is-new"`。行の地を薄い赤紫、`案件` のセルの頭に「新規案件」の印（`<span class="new-mark">新規案件</span>`）。進捗の緑地（`.on`）・受注の色のセルは、そのままの色を優先。
- 色（案。見た目は TEZZO が確かめる）：登録系ボタン `#b0285f` と同じ系統で、緑地 `#c2e2d1` と同じくらいの明るさ。
  - 行の地：`#f9e6ee`
  - 印：地 `#f0c3d5`／字 `#7d1c45`（太字・角丸 6px。`.search-todo` と同じ大きさ）
- 送ったら（自社の誰かが P・G どちらかに1通でも）、次に一覧を開いたときから印と地は消える（`phase` が `sent` になるため）。
- 「表の見方」に1行足す：「新規案件（赤紫）：取り込んだあと、まだ貴社から提案メール（エンジニアへの案内・紹介のお願い）を送っていない案件。送ると消えます。ほかの企業の案件は、紹介の依頼が届いて貴社がまだ送っていないとき」。
- 管理者のダッシュボード（`adminPage`）・エンジニアの画面は変えない。

### 受け入れ条件
- A1 受注 SES の担当者（窓口・一般とも）のダッシュボードで、取り込んだばかりの自社の募集中の案件の行が赤紫地で「新規案件」と出る。
- A2 同じ企業の誰かが P（自社エンジニアへの案内）か G（他社担当者への紹介のお願い）、または追加の宛先へ送ったあとは、その企業の全担当者の一覧で印が消える。
- A3 S社の担当者の一覧で、紹介の依頼が届き、まだ自社から案内を送っていない他社の案件の行が「新規案件」と出る。送ると消える。依頼を全部辞退した案件には出ない。
- A4 募集終了・下書き・終了案件の行には出ない。管理者のダッシュボードには出ない。
- A5 ID は今どおり `<x-code>` で出る（印を足しても ID・案件名は消えない）。

### 境界
- 同じ企業の担当者2人：どちらかが送れば両方とも消える（企業単位）。
- 依頼が2件あって1件だけ辞退：辞退していない依頼があれば新規案件。
- 0件：一覧が空なら今どおり「当てはまる案件はありません。」。
- 他社の案件の依頼が届く前：行ごと出ない（v0.38.10 のまま）。

### 影響
- 見える範囲は増えない（今出ている行に印を付けるだけ）。**グループ単位の警告なし**。

### 作業手順
1. `CaseBoard::isNew(object $c): bool` を足す（`$c->phase === 'search' && $c->status === 'open' && !$c->ended`）。`fill()` で `$c->is_new` を入れる。
2. `ses/dashboard.blade.php`：`<tr data-case>` に `is-new` の class、案件のセルの頭に印。「表の見方」に1行。
3. `park.css`：`.case-board tr.is-new td { background:#f9e6ee; }`（`.on`・`.res-*` は後ろで上書きされる順に置く）、`.case-board .new-mark { … }`。
4. 画面を PC 幅で開き、緑地・受注の色と並べてスクリーンショットで確かめる。

### テスト（`tests/Feature/V0390FlowTest.php`）
- 受注 SES の窓口でログイン → 自社の open 案件を作る → `GET /ses` → その行に `is-new` と「新規案件」。同じ企業の一般担当者で開いても同じ。
- 一般担当者で `sendProper` を通す（または `case_mails` に `ses_id` 付きで1行）→ 窓口の `GET /ses` で印なし。
- 他社案件：`case_search_staff`（`partner_ses_id`=自社、`sent_at` あり）→ S社の `GET /ses` で印あり。`declined_at` を入れる → 印なし。
- `status=closed`・`draft` の自社案件 → 印なし。管理者 `GET /admin` → 「新規案件」が出ない。

---

## B. 提案メール送信後の行き先

### 今の形
- 送る流れ：`CaseSearchController::startCompose` → `compose`（プロパー → 担当者の束の順。束は `CaseSearch::batch()`）。
- 送信：`sendProper`（エンジニアへ＝P）、`sendStaff`（担当者へ＝G。束の一番上＋チェックした同じ条件の担当者）、`skipStaff`（今回は送らない）。
- 戻り先：`private nextPath($s, $c)`＝「束に未送信の担当者がいれば `/searches/{sid}/compose`（＝次の担当者）、いなければ `/cases/{id}#mails`」。送信後の案件の画面は `openPhase` が `sent` なので「この案件の提案メールは送信済です」。
- S社（パートナー側）は `buildBatch` が何もしないので、`sendProper` のあとすぐ案件の画面。
- 古い `CaseMailController::send`（`/cases/{id}/mail/send`）は画面からのリンクが無い（views に参照なし）。今回は触らない。

### 仕様
- 送った案件の束が残っている間は、今までどおり次の担当者の作成画面へ（「担当者へ」「次の担当者」の段はそのまま）。
- 束が空になり、かつ この案件が自社にとって送信済（`openPhase === 'sent'`）になったら：
  1. **次の未送信の案件**＝その人のダッシュボードの案件一覧と同じ範囲・同じ並び（`id` の降順）で、A の「新規案件」の最初の1件（今の案件は除く）があれば `/cases/{次の id}` へ（`openPhase` が `search` なので「エンジニア情報絞込み」が開く）。メッセージ：「（送った内容）。次の新規案件 CA-xxxxxx（案件名）を開きました。」
  2. 無ければ `/ses#cases`（ダッシュボードの案件一覧）へ。メッセージ：「（送った内容）。新規案件は残っていません。案件一覧を開きました。」
- 束が空でも、自社がまだ1通も送っていない（全員を飛ばした・全部失敗）ときは、今までどおり `/cases/{id}#mails`。
- 送れなかった（`'bad'`）の戻り先は今までどおり（`nextPath`）。
- 対象：受注 SES の担当者（P・G）と S社の担当者（自社のエンジニアへの案内）。Excel の「（受注 SES の）案件一覧」は、どちらの立場でもその人のダッシュボードの案件一覧（`/ses#cases`）とする。

### 受け入れ条件
- B1 受注 SES の担当者がプロパーへ送り、束が残っていれば次の担当者の作成画面が開く（今どおり）。
- B2 最後の担当者へ送る（または最後を飛ばす）と、別の新規案件があればその案件の「エンジニア情報絞込み」が開き、メッセージに次の案件の ID と名前が出る。
- B3 新規案件が残っていなければ `/ses#cases` が開く。
- B4 S社の担当者が自社のエンジニアへ送ると、同じく次の新規案件（S社から見て）か一覧へ。
- B5 何も送れずに束が空になったときは、今どおり案件の画面。

### 境界
- 次の新規案件は「その人から見える」ものだけ（他社の案件は依頼が届いた分。下書きは自社だけ）。
- 同時に同じ企業の別の担当者が次の案件を送っていた：開いた時点で `sent` なら「送信済」の画面になるだけ（壊れない）。
- 1案件で P だけ送り、G の束は無い：`sendProper` のあと直接 1 か 2。

### 影響
- 画面の移り先だけ。**グループ単位の警告なし**。

### 作業手順
1. `CaseBoard::nextNew($u, int $exceptId): ?object` を足す。`page()` と同じ絞り（下書きは自社だけ、他社は依頼の届いた分、進捗だけ）で `id` の降順に回し、`openPhase` を1件ずつ見て最初の `isNew` を返す（全件の `openPhase` を先に取らない）。
2. `CaseSearchController` に `private afterSent(Request $r, object $s, object $c, string $msg)` を足す：束あり → compose、`openPhase($u,$c) !== 'sent'` → `/cases/{id}#mails`、`nextNew` あり → `/cases/{next}`、無し → `/ses#cases`。メッセージをつなげて `go()`。
3. `sendProper`・`sendStaff`・`skipStaff` の**成功時の return** を `afterSent` にする（`'bad'` の return は `nextPath` のまま）。
4. 送ったあとのお知らせ（`notifySender`）は今どおり。

### テスト
- 受注 SES：案件 X・Y（どちらも open・未送信、Y が新しい＝一覧で上）。X で検索 → プロパー1名＋担当者1名を選ぶ → `sendProper` → compose へ（束あり）→ `sendStaff` → `/cases/{Y}` へリダイレクト、flash に Y の ID。
- 続けて Y で送る → 新規案件なし → `/ses#cases`。
- 全員を `skipStaff` で飛ばし、プロパーも無し → `/cases/{X}#mails`。
- S社：依頼の届いた案件で自社のエンジニアへ `sendProper` → 次の新規案件か `/ses#cases`。

---

## C. 見送りの理由（エンジニア）

### 今の形
- メールのリンク：`CaseMail::send()` が本文に `/r/{token}/interested|question|declined` を入れる。`ReplyController::form` → `resources/views/public/reply.blade.php`（返事の選択＋ひとこと。ひとことは任意。「ご確認ください」の項目があると必須）→ `ReplyController::save`。
  - `save` は `CM::reply()`（`case_mails` の返事を上書き、`case_mail_replies` に履歴を足す）、`declined` なら `case_offers` を `status=declined`・`decline_reason = ひとこと ?: '見送り'`。送った担当者（`case_mails.sent_by`）とエンジニア本人にお知らせ。
  - 応募済み・見送り済み・募集終了でも、リンクからは見送りが記録できる（`EgOffer::declineWhy` を見ていない）。二重に押すとお知らせも2回出る。
- 画面の見送り：`/eg/offers/{case}/decline`（`eg/offer-decline.blade.php`）と案件の画面 → 共用の `cases/_eg_decline_form.blade.php`（理由 `EgOffer::DECLINE_REASONS` の選択だけ）→ `CaseController::decline`。`declineWhy` で断り、`case_offers` を条件付きで更新（二重防止）、`CM::reply(..., 'declined', 理由, 'app')`。**送った担当者へのお知らせが無い**（ダッシュボードの表示.md の「見送」のベルと食い違い）。
- 数え方：ダッシュボードの「見送」は `case_mails.reply === 'declined'` と `case_offers.status === 'declined'`（`CaseBoard::fill`）。応募状況一覧の「見送り」は `ApplyBoard::row` が `cm.reply` で決め、理由は `reply_note`。分析（管理者）は `case_offers.decline_reason` で集計。

### 仕様
- 見送りの処理を1か所にまとめる：`EgOffer::decline(int $caseId, int $eid, string $reason, ?string $note, string $via, ?int $by): array`（戻り `['ok'=>bool,'msg'=>string]`）。
  1. `declineWhy`（応募済み・見送り済み・募集終了）で断る。
  2. 理由は `DECLINE_REASONS` のどれか（必須）。「その他」のときはひとことが必須。ひとことは 500 字まで。
  3. `case_offers` を `status != declined` の条件付きで `declined`・`decline_reason = 理由`（集計がぶれないよう、選んだ言葉だけ）。0件更新なら「見送り済みです。」で終わる（お知らせを出さない）。`case_offers` が無い（古いデータ）ときは、`case_mails` があれば続ける。
  4. `CM::reply($caseId, $eid, 'declined', 理由.(ひとこと ? '：'.ひとこと : ''), $via, $by)` → 履歴（`case_mail_replies`）と `reply_note` に残る。応募状況一覧の「見送り理由」にもこれが出る。
  5. 送った担当者（`case_mails.sent_by`）にお知らせ（今の `ReplyController` と同じ題・同じリンク先。兼任の立場の扱いも同じ）。エンジニア本人の受付のお知らせはリンクのときだけ（画面のときは flash で足りる）。
  6. audit：`offer-decline`（画面）／`case-mail-reply`（リンク）は今どおりの action 名。
- 「案件を終える」＝**そのエンジニアにとってのこの案件**を終える（`case_offers` が見送り済み → ［応募］［見送］が押せない、応募状況一覧で「見送り」）。案件そのもの（`cases.status`）は閉じない。
- リンクの画面（`public/reply.blade.php`）：返事が「見送り」のとき、理由の選択（必須）とひとこと（「その他」は必須）を出す。返事の選択を変えたら、理由の欄の出し入れは `park.js` で（JS が無くてもサーバーで確かめる）。題は今どおり「案件見送り」。応募済み・見送り済み・募集終了なら、見送りの画面を開いた時点で理由（`declineWhy` の文）を出し、フォームを出さない（応募したい・質問の返事は今どおり受け付ける）。
- `ReplyController::save` の `declined` は `EgOffer::decline(..., 'link', null)` を使う。「ご確認ください」があるときのひとこと必須は今どおり（見送りでも）。
- 画面の見送り（`_eg_decline_form`）にも「ひとこと（任意。その他のときは必須）」の欄を足し、`CaseController::decline` も `EgOffer::decline(..., 'app', user id)` を使う。
- 担当者が代わりに記録する見送り（案内済メール・応募状況一覧の［記録］）は今どおり（理由は「要点」に書く。今回は必須にしない）。

### 受け入れ条件
- C1 メールの「見送る」リンクの画面に、理由の選択（必須）とひとことが出る。理由を選ばずに送ると記録されず、画面に戻ってエラーが出る。「その他」でひとことが空も同じ。
- C2 理由を選んで送ると、`case_offers.status=declined`・`decline_reason=選んだ理由`、`case_mails.reply=declined`・`reply_note=理由（：ひとこと）`、`case_mail_replies` に1行。送った担当者にお知らせ1件、エンジニアに受付のお知らせ1件。
- C3 見送ったあと、エンジニアの「案件」で［応募］［見送］が薄くなる（見送り済み）。応募状況一覧で「見送り」、理由と「本人」が出る。
- C4 応募済み・見送り済み・募集終了の案件でリンクの「見送る」を開くと、理由が出てフォームが出ない。POST しても記録されない。
- C5 画面の［見送］でも、同じ理由の欄＋ひとこと、送った担当者にお知らせ、履歴が残る（リンクと同じ結果）。
- C6 ダッシュボードの「見送」の数え方は変わらない（1人1件。同じ人の二重の見送りで増えない）。

### 境界
- 二重の送信（ボタン2回・リンクと画面の両方）：2回目は「見送り済みです。」、お知らせ・履歴は増えない。
- 停止中・退会済みのエンジニアのリンク：今どおり「ご返事を受け付けられません」。
- 他社のエンジニア（G）のリンク：お知らせの宛先は、案内を送った S社の担当者（今どおり）。名前は今どおり「グループのエンジニア」。
- 見送りのあと応募したくなった：今どおり［問合］で担当者へ（担当者が返事の記録で戻せる）。

### 影響
- 送った担当者（受注 SES か S社）へのお知らせが、画面の見送りでも出るようになる。宛先は案内を送った本人だけで、他社に見える情報は増えない。**グループ単位の警告なし**。
- `decline_reason` に入るのは選んだ言葉だけになる（リンクからの自由文が入らなくなる）。管理者の分析の集計がそろう。前に入った自由文は書き換えない。

### 作業手順
1. `EgOffer::decline()` と `EgOffer::MAX_NOTE = 500` を足す（上の 1〜6）。送った担当者へのお知らせは `ReplyController` の処理を移す。
2. `ReplyController::form`：`answer=declined` で `declineWhy` を見て、ダメなら `public.message` でその文。`save`：`declined` は `EgOffer::decline`、失敗は `redirect("/r/{token}/declined")->withInput()->withErrors()`。
3. `public/reply.blade.php`：理由の選択とひとことの欄（`declined` のとき）。`park.js` で返事の選択に合わせて出し入れ。
4. `_eg_decline_form.blade.php`：ひとことの欄。`CaseController::decline` を `EgOffer::decline` に。
5. マニュアル：`engineer.md`（4章の返事・「案件」の［見送］）、`engineer-steps.md`（リンクの返事・［見送］）。

### テスト
- `GET /r/{token}/declined` → 理由の select が出る。`POST /r/{token}`（answer=declined、reason なし）→ 302 で戻る、`case_offers.status` は変わらない。
- reason=金額が合わない → DB（C2 の各列）、`notifications` に送った担当者あて1件・本人あて1件、`case_mail_replies` 1行。もう一度 POST → 増えない。
- reason=その他・note 空 → エラー。note あり → `reply_note` が「その他：…」。
- 応募（`applications`）がある組で `POST declined` → 記録されない。案件を `closed` にして同じ。
- エンジニアでログイン → `POST /cases/{id}/decline`（reason・note）→ 送った担当者にお知らせ1件、`reply_note` に note。`GET /ses` の「見送」が1のまま（二重で増えない）。

---

## D. 返信内容の精査（応募したい → 提案メールの前に3段階）

### 今の形
- 「応募したい」の入り方は3つ：メールのリンク（`ReplyController`、`case_mails.reply=interested`。応募は作らない）／担当者の記録（`CaseMailController::reply`）／エンジニアの画面の応募（`CaseController::apply` → `Workflow::apply` で `applications.status=applied` を作る）。
- 担当者の画面：
  - 応募状況一覧の詳細 `ses/application.blade.php`（`ApplyBoard::pair`／`row`）。状態 `request`（応募依頼）で、受注 SES（`can_act=source`）は［提案メールを作る］［PVに問い合わせる］、S社（`can_act=partner`）は［受注 SES に提案を頼む］（`CaseMailController::handoff` → `PartnerTrack::handoff`）。状態 `drafting`（応募・下書き・提案の依頼あり）は［応募を開く］［下書きを開く］。
  - 応募の画面 `pipeline/application.blade.php` の「応募を確定させる」（下書きが無ければ `/case-mails/{id}/provider-draft`）。
  - 案件の画面 `cases/_card_mails.blade.php`：自社の人で返事が「応募する」なら［応募する］（`/case-mails/{id}/submitted` → `Workflow::apply`＋`submitted`。PARK の下書きを通さずに出した記録）。提案の依頼の表で［プロバイダーへの返信を作る］。
- 下書き：`ProviderMailController::fromCaseMail` → `ProviderReply::draftFromCaseMail`（意向は `intentOf($cm)`＝返事から）。受信メールからの下書き `fromInbound` もある。送信は `ProviderMailController::send`。
- 「エンジニアに確認」（M019）は `cases.confirm_items`、送ったときの項目は `case_mails.confirm_items`（返事のひとことが必須）。必須のチェック漏れ（M020）は `CaseMail::render` の `{必須の確認}`（`score['noCheck']`／`missing`）。マッチしなかった点は `case_offers.missing`。
- `CaseMail::send` は案件×エンジニアで `case_mails` を1行しか作らない（2通目は送らない）→ 精査の記録は `case_mails` の行に持てる。

### 仕様
- 新しい状態は作らない（応募状況一覧の状態は今の5つのまま）。`case_mails` に精査の記録の列を足す（migrate）：
  - `check_required_at`・`check_question_at`・`check_other_at`（datetime、null 可）
  - `check_by`（users.id、null 可。最後に確かめた人）
  - `check_note`（text、null 可。担当者のメモ。その企業の中だけで見せる）
- 3段階（この順。前の段が済まないと次は押せない）。どの段も、担当者が中身を見て［確かめた］を押す（自動では済にしない）：
  1. **必須チェック**：案件の必須項目、その人がマッチしなかった必須（`case_offers.missing` の「必須 …」）、「エンジニアに確認」の項目（`case_mails.confirm_items`）と本人のひとこと（`reply_note`）を並べる。「本人の答えとスキル表で、必須を満たすことを確かめた」。
  2. **問合せチェック**：問合せ履歴（`case_mail_replies` の question、PV への問い合わせ、やり取りの件数。今の「問合せ履歴」と同じ材料）を並べる。PV への問い合わせの下書きが残っていれば注意の1行。「エンジニア・プロバイダーへの問い合わせが片付いた（無ければ無し）ことを確かめた」。
  3. **その他条件チェック**：開始（案件の開始日・本人の動ける日）、金額（受注 SES は案件の金額と本人の下限、S社は伝えた単価の文 `price_text`）、場所・働き方、応募の画面からの応募なら `start_ok`・`price_ok`・`style_ok`・「気になること」。「開始・金額・働き方などの条件が合うことを確かめた」。
- 3段とも済んだら、精査済みの印「精査済（日時・確かめた人の名前）」を出し、次のボタンを押せるようにする。
- 止めるところ（サーバーでも確かめる。文：「先に返信内容の精査（必須・問合せ・その他条件）を済ませてください。」と精査の欄へのリンク）：
  - 受注 SES：`fromCaseMail`（`intent` が `question` でないとき＝提案メール）、`/case-mails/{id}/submitted`（案内済メールの［応募する］）、プロバイダーへの返信の送信 `ProviderMailController::send`（意向が `interested` で `case_mail_id` があるとき。受信メールから作った下書きの抜け道をふさぐ）。
  - S社：［受注 SES に提案を頼む］（`handoff`）。→ 受注 SES がその人の［プロバイダーへの返信を作る］を押すときは、S社の精査が済んでいる（推奨。確認事項 1）。
  - ［PVに問い合わせる］・返事の記録・やり取りは止めない。
- 精査の欄を出す画面：
  - 応募状況一覧の詳細（`ses/application.blade.php`）：状態 `request`・`drafting`（まだプロバイダーへ出していない）で、`can_act` が `source` か `partner` の人に操作つき。管理者は読むだけ（済の段と日時）。
  - 応募の画面（`pipeline/application.blade.php`）の「応募を確定させる」の上：自社の担当者（受注 SES）に操作つき。エンジニアには出さない。
  - 案件の画面の案内済メール：精査が済んでいない「応募する」の行は、［応募する］の代わりに［返信を精査する］（応募状況一覧の詳細へのリンク `ApplyBoard::detailUrl`）。提案の依頼の表には「精査済（S社）」だけ出す（メモは出さない）。
- やり直し：精査の欄に［精査をやり直す］（3段とメモを空に）。本人の返事が「応募したい」以外に変わったら（`CM::reply` で `reply !== 'interested'`）、3段を空に戻す（新しい答えで確かめ直す）。
- 記録：段ごとに audit（action `reply-check`、`#case_mail_id 段`）。精査の操作で、ほかの人へのお知らせ・メールは出さない。
- 新しい route：`POST /case-mails/{id}/check`（`step` = required|question|other|reset、`note`）。`role:admin,ses` の組に置き、中で権限を見る（管理者は 403）。
- 新しい service：`App\Services\ReplyCheck`（`STEPS`、`done($cm)`、`next($cm)`、`canCheck($u, $cm)`＝受注 SES の自社のエンジニアの分（`CM::canSend` かつ所属が自社。パートナー経由の行は除く）か、`PartnerTrack::canTrack`、`record($u, $cm, $step, $note)`、`reset(...)`）。
- 部分ビュー：`resources/views/cases/_reply_check.blade.php`（3つの画面で共用）。

### 受け入れ条件
- D1 エンジニアが「応募したい」と返した組で、受注 SES の担当者が応募状況一覧の詳細を開くと、精査の3段（必須・問合せ・その他条件）が出る。1段目だけが押せる。
- D2 3段を順に押すと「精査済」が出て、［提案メールを作る］が押せる。それまでは押せず、POST してもエラーで下書きが作られない（`provider_mails` が増えない）。
- D3 エンジニアが画面から応募した組（`applications.status=applied`）でも、応募の画面の「応募を確定させる」の前に同じ3段が出て、済むまで下書きが作れない。
- D4 案内済メールの［応募する］は、精査が済むまで［返信を精査する］になり、`/case-mails/{id}/submitted` を POST してもエラー。
- D5 精査が済んでいない組の「応募したい」の下書き（受信メールから作ったものを含む）は、送信がエラーになる。［PVに問い合わせる］の下書きは作れて送れる。
- D6 S社の担当者は、自社のエンジニアの組で3段を済ませるまで［受注 SES に提案を頼む］が押せない。受注 SES の提案の依頼の表に「精査済（S社）」が出る（メモは出ない）。
- D7 本人の返事が「質問あり」「見送り」に変わると、精査は空に戻る。
- D8 管理者は精査の状態を見られるが押せない（POST は 403）。エンジニアの画面には精査の欄が出ない。ほかの企業の担当者は POST が 403。
- D9 自動では進まない：精査を済ませても、下書き・応募は担当者が押すまで作られない。

### 境界
- 返事が `interested` でない組（質問・見送り・返事なし）：精査の欄は出ない。POST は「応募したいの返事が来てから精査できます。」。
- 段を飛ばして POST（2段目から）：「前の段を先に確かめてください。」。済の段をもう一度：何もしない（日時を変えない）。
- 募集を終えた案件：精査はできる（記録として）が、下書き・応募は今どおり止まる。
- 公開版にすでにある「応募したい」の下書き（未送信）：v0.39.0 から、送る前に精査が要る（送信がエラーになる）。送信済みのものには影響なし。
- 同時に2人が押す：条件付き更新（`whereNull(列)`）で1回だけ記録。

### 影響
- S社の［受注 SES に提案を頼む］の前に精査が要るようになる＝**他社（S社）の担当者の操作が変わる**。**グループ単位の警告**：参加中の全企業の担当者に効く。受注 SES 側の提案の依頼の表に「精査済（S社）」の印が出る（S社のメモ・名前以外の中身は出ない）。完了報告でも TEZZO に伝える。
- 公開版の未送信の「応募したい」の下書きが、精査が済むまで送れなくなる（件数は反映前に Leo が数える）。

### 作業手順
1. migrate：`database/migrations/2026_12_06_000001_add_reply_checks_to_case_mails.php`（5列。down で消す）。
2. `App\Services\ReplyCheck` を作る（上の関数）。`CM::reply()` の中で、`reply !== 'interested'` なら3段・メモ・`check_by` を空にする。
3. `CaseMailController::check`（route 追加）。戻り先は `applyBack` と同じ考え（`back=apply` なら詳細、`back=app` なら `/applications/{id}`）。
4. 止める：`ProviderMailController::fromCaseMail`（intent≠question）・`send`（interested かつ case_mail_id あり）、`CaseMailController::submitted`・`handoff`（`PartnerTrack::handoff` の前）。
5. 画面：`_reply_check.blade.php`、`ses/application.blade.php`（request・drafting）、`pipeline/application.blade.php`（「応募を確定させる」の上。ボタンは精査済みまで出さず、代わりに案内の1行）、`_card_mails.blade.php`（［返信を精査する］と「精査済（S社）」）。`ApplyBoard::row` で `cm` に精査の列を読み込む（`fill()` の get の列に足す）。
6. マニュアル：`ses.md`（6. 選考の状況に「返信内容の精査」、5. 案件の案内済メール・提案の依頼）、`ses-steps.md`（応募依頼の人の手順）、`admin.md`（読むだけで見られること）。

### テスト
- 受注 SES の自社エンジニアの組（`reply=interested`）：`POST /case-mails/{id}/provider-draft` → エラー、`provider_mails` 0件。`POST check step=question` → エラー（順番）。required → question → other の順に POST → 3列に日時。`provider-draft` → 下書き1件。
- `POST /case-mails/{id}/submitted`：精査前はエラー・`applications` 0件、後は1件。
- エンジニアの画面の応募 → `GET /applications/{id}` に精査の欄、精査前の `provider-draft` はエラー。
- 受信メールから作った interested の下書き（`provider_mails` に直接1行）→ `POST /provider-mails/{id}/send` がエラー（精査後は通る。送信は `N::canSend` が false の環境でも判定まで確かめる）。
- `intent=question` の下書きは精査なしで作れる。
- S社：自社エンジニアの partner の組で `POST /case-mails/{id}/handoff` → エラー、精査後は `handoff_at` が入る。受注 SES の `GET /cases/{id}` に「精査済（S社）」、`check_note` の文は出ない。
- `CM::reply(..., 'question')` → 3列が null。
- 管理者 `POST check` → 403。ほかの企業の担当者 → 403。エンジニアの `GET /applications/{id}` に「精査」が出ない。

---

## 全体の作業手順（実装の順）

1. 版：`config/park.php` を 0.39.0。版の文字を見ているテスト（`0.38.10` を含む `tests/Feature` のファイル）を 0.39.0 に。
2. A → B（B は A の `isNew` を使う）→ C → D の順に実装し、それぞれのテストを `tests/Feature/V0390FlowTest.php`（大きければ `V0390ReplyCheckTest.php` を分ける）に足す。
3. `php artisan test`（GENESIS は `.env` が無いので、使い捨ての `APP_KEY` で `vendor/bin/phpunit tests/Feature`）。前からの V0190IntroEdgeTest 1件の失敗は無関係。
4. マニュアル（`resources/manuals/` の ses・ses-steps・engineer・engineer-steps・admin）を直す。README の版と変更点。
5. 画面の確認：架空データで PC 幅（1366）。A の色（緑地・受注の色と並べる）、C のリンクの画面、D の3段の欄。スクリーンショット。

## Leo がやること（実装のあと）

- `01_Rules/ダッシュボードの表示.md` に A（新規案件の地と印の色、出す条件）と B（送信後の行き先）を書き、ルールの記録に D005 を足す。
- マニュアルの写し（`04_Manuals`）と README の写し。
- commit・push・公開版への反映（常時了承の範囲。migrate 1件あり）。反映の前に、公開版の未送信の「応募したい」の下書きの件数を読むだけで数え、完了報告に書く。
- 完了報告に、D のグループ単位の警告（S社の［受注 SES に提案を頼む］の前に精査が要る）を書く。

## 戻し方

- コードを戻すだけ（`git revert <commit>` して反映）。精査の5列は残す（null 可で害なし）。列も消すなら、`php artisan migrate:rollback --step=1` を先に流してすぐコードを戻す（その間は 500 になる。記録した精査は消える）。

---

## 確認事項（TEZZO に聞く点）

**1** G（他社のエンジニア）の精査は誰がするか
- 背景：Excel は「担当者が3段階で確かめる」。G の人は、本人とやり取りしているのは S社の担当者で、受注 SES にはイニシャルしか見えない。S社は［受注 SES に提案を頼む］までで、プロバイダーへ出すのは受注 SES（現行どおり）。
- a.（推奨）S社の担当者が、提案を頼む前に3段を済ませる。受注 SES には「精査済（S社）」だけ出る。理由：本人の答え・条件を知っているのは S社で、受注 SES は中身を見られないため。
- b. S社の精査に加え、受注 SES ももう一度3段を確かめる（二重。手間が増える）。
- c. 受注 SES だけが確かめる（S社は今どおり）。

**2** 見送りの理由の書かせ方
- 背景：Excel は「見送り画面で理由を書かせる」。今の画面の見送りは6つの理由から選ぶだけで、管理者の分析はこの言葉で集計している。
- a.（推奨）理由を選ぶ（必須）＋ひとこと（任意。「その他」のときは必須）。リンク・画面とも同じ。
- b. ひとこと（自由に書く文）も必須にする。

**3** 「新規案件」の出し方（見た目は TEZZO が確かめるもの）
- a.（推奨）行全体を薄い赤紫（`#f9e6ee`）にし、案件名の頭に「新規案件」の印（地 `#f0c3d5`／字 `#7d1c45`）。
- b. 行の地は変えず、印だけ。
- c. EG検索の列の「検索可」を、赤紫地の「新規案件」に置き換える。
