# PLAN v0.45.0／v0.45.1 グループの見え方：振った案件は、振られた企業の自社案件と同じ

- 作成：2026-12-09（park-planner）
- 正本：`41_Park-Project/01_Rules/グループの見え方.md`（TEZZO 2026-12-09 の言葉）。あわせて `ダッシュボードの表示.md`・`マッチングのルール.md`。
- 呼び方：**A**＝案件の受注企業（`cases.source_ses_id`）。**B**＝A から紹介の依頼（`case_search_staff`）を受けた企業。**担当企業**＝その応募（案件×エンジニア）を扱う企業。
- **新しい決まりの芯**：案件×エンジニアの担当企業は、**エンジニアの企業**（応募があれば `applications.ses_id`、無ければ `engineers.ses_id`）。先方とのやり取り・上位調整・契約・返信メール・やり取りは、担当企業だけが見て操作する。A は自社のエンジニアの分だけ。A が B について知るのは「紹介の依頼を送った」ことと「B が獲得した」ことだけ。
- **グループ単位の変更の警告**：全企業に効く。A から見える範囲は狭くなり、B から見える範囲（先方の情報）は広くなる。B は先方へ自社の名前でメールを送ることになる。完了報告でも警告する。

---

## 0. 段階と順序（先方とのやり取りが止まる期間を作らない）

| 段階 | 版 | 中身 | A の操作への影響 |
|---|---|---|---|
| 1 | v0.45.0 | 先方とのやり取りに関わらない漏れを止める（件数・表・検索・お知らせ・やり取り・推薦） | 無し。［受注 SES に提案を頼む］と上位調整は今のまま動く |
| 2 | v0.45.1 | B が先方へ直接出せるようにし、**同じ反映で** A から B の分（提案の依頼・提案メール・上位調整・契約・返信メール）を外す。進行中の分は B へ引き継ぐ | A が見えなくなる時点で B が操作できる（同じ commit・同じ反映）ので、止まらない |

- 段階1の後も残る漏れ（段階2で止める）：提案の依頼の表（イニシャル）、上位調整一覧・上位調整の画面、契約の画面、先方の返信メール、A が作った B の提案メール。
- 段階2は1つの commit で反映する（途中の commit を公開版へ出さない）。反映の前に、公開版の件数（下の 6章）を読むだけで数える。

---

## 1. 受け入れ条件

| No | 条件 | 段階 |
|---|---|---|
| AC01 | A の案件一覧（ダッシュボード）の P提・見送・提案・上位は A のエンジニアだけを数える。G提は紹介の依頼を送った企業の数（1社1件）。B のエンジニアの案内・返事・応募では、どの列も変わらない | 1 |
| AC02 | A の受注の列が「G」になるのは、B（A 以外の企業）が**契約を登録した**ときだけ。それまでの B の応募・面談・先方の合格・見送りでは変わらない（終了にも移らない） | 1 |
| AC03 | B の案件一覧は B のエンジニアだけを数える（A・ほかの企業のエンジニアは数えない）。G提は空 | 1 |
| AC04 | A の案件の画面の「担当者への依頼」に、案内した人数・提案の依頼・成約の列を出さない（企業・担当者・送った日・状態だけ） | 1 |
| AC05 | A のエンジニア検索で、他社のエンジニアの行は、B が案内・応募しても**表示が変わらない**（「送信済み」も出ず、応募済みでも消えない） | 1 |
| AC06 | B のエンジニアの見送り・辞退で、A にお知らせ・メールを出さない（D009 の該当部分を無効にする） | 1 |
| AC07 | B のエンジニアの「案件のやり取り」の相手は B。A は読めず、A にお知らせも未読も出ない（今あるやり取りも） | 1 |
| AC08 | B の［推薦する］で A に届く知らせに、エンジニアのイニシャル・点数・合う点を入れない | 1 |
| AC09 | B のエンジニアの案内メールへの返信（エンジニアから）は、A に見えず、A にお知らせが出ない | 1 |
| AC10 | ［受注 SES に提案を頼む］を無くし、B が自社のエンジニアについて、先方への提案メールの下書き・送信をする（精査の3段は今のまま必要） | 2 |
| AC11 | B が送る提案メールは B の名前・B の担当者で出る。先方用リンク・返信先（No.）・上位調整・電話の代理記録・確認事項への回答・日程・通達・結果の伝達・契約・契約書はすべて B が操作し、A はできない（403） | 2 |
| AC12 | B に、案件の先方（プロバイダー）の企業名・担当者名・メールアドレスが見える。金額と元のメールは 5章の仮置きどおり | 2 |
| AC13 | A の画面（ダッシュボード・案件・上位調整一覧・選考・応募・返信メール・やり取り・プロバイダーへの返信・契約・やること・お知らせ）に、B のエンジニアの氏名・イニシャル・EG-・AP-・CT-・人数が出ない | 2 |
| AC14 | A が B の応募・面談・契約・提案メール・受信メール・やり取り・書類・契約書の URL を直接開くと「開けません」（403/404）。A あての先方の返信（No. 付き）が B のエンジニアのものでも、A には見えず B に届く | 2 |
| AC15 | B が契約を登録したとき、A の担当者に「獲得」のお知らせが1件届く（企業 `SE-…　企業名`・案件 `CA-…`・案件名だけ。エンジニア・AP-・CT-・金額は無し）。管理者には今のお知らせ | 2 |
| AC16 | 1つの案件に A と B（と C）が応募しても、先方の返事はそれぞれの企業に届き、互いに見えない | 2 |
| AC17 | 公開版の進行中のデータ（提案の依頼・A が送った提案メール・先方用リンク・面談・契約・返信メール・やり取り）は消さず、B が続きから操作できる | 2 |
| AC18 | 管理者は今までどおり全部を見る（操作の権限は今のまま） | 1・2 |

### 仮置き（TEZZO の言葉から決まらない点。推奨で決めた。Leo が確かめる）

- **K1 紹介の辞退は A に見せる（今のまま）**：辞退は B が A の依頼に答えるもので、エンジニアの情報を含まないため。「辞退」の表示・お知らせ・見送の数（1社1件）は残す。TEZZO の「知るのは獲得した時のみ」を字のまま取るなら消す（2か所の差し替えで済むように作る）。
- **K2 A が「獲得」を知る時点は、B が契約（CT-）を登録したとき**：先方の合格（R2 の `won`）は、B が本人に伝える前・契約に至らないこともあるため。
- **K3 B に案件の金額（プロバイダーの金額）と元のメールを見せる**（紹介の依頼が B に届いたあと）：「その後の扱いは B の自社案件とまったく同じ」で、B が先方と契約するため。紹介の依頼の「伝えられた単価」は参考として残す。**お金に関わるので Leo から TEZZO に確かめる**（違えば、金額・元のメールの表示だけを止める作りにする）。
- **K4 B の提案・契約の金額の初期値は、自社案件と同じ（案件の金額、先方の OK の単価）**。紹介の依頼の単価は使わない。K3 と一緒に確かめる。
- **K5 進行中の件の先方の見え方**：A が出したリンク・メールの続きを B が操作すると、先方の画面・メールの名乗りは B になり、最初の1回だけ「本件は、今後 {B の企業名} の {担当者} がご連絡いたします（{A の企業名} から引き継ぎました）」の1行を足す。
- **K6 B の［推薦する］は残す**（A の案件にまだ紹介の依頼が無いとき、B が関心を伝える道）。知らせは「{B} が、この案件に自社のエンジニアを出したいとのことです。紹介の依頼を送ると、{B} が直接進めます。」だけ。
- **K7 A の bell に今あるお知らせ（B のイニシャル入り）は消さない**（データを消さない決まり）。押した先は「開けません」の画面になる。
- **K8 プロバイダーの一覧・詳細の画面は今のまま**（受注企業だけ）。B には案件の画面と提案メールの画面に、先方の企業名・担当者・アドレスを文字で出す。

---

## 2. A に B のエンジニアの情報が出る場所（コードで確かめた一覧）

ルールのファイルの一覧（6か所）に無かったものは ★。

| No | 場所（コード） | 何が出るか | 直す段階 |
|---|---|---|---|
| L01 | `CaseBoard::fill`（A・B のダッシュボード） | B のエンジニアの案内・見送り・応募を G提・見送・提案・上位に数える。受注 G は先方の合格で出る。★B 側も A・C の人を G に数える | 1 |
| L02 ★ | `CaseBoard::wonFor`・`ended`・`nextNew` | 他社の `won` で案件が A・B の「終了」に移る | 1 |
| L03 | `CaseController::show` の `staffReq`（`_card_mails` の「担当者への依頼」） | 案内した人数・提案の依頼・成約の人数 | 1 |
| L04 ★ | `CaseSearch::pool` の `sent`、`Matcher::forCase` の応募済みの除外（A の検索） | B が送ると「送信済み」、B のエンジニアが応募すると一覧から消える | 1 |
| L05 | `UpperFlow::tellSourceClosed`（`Workflow::setStatus` から） | 見送り・辞退をイニシャルと理由で A へ | 1 |
| L06 | `CaseThread::partnerFor`・`visible`・`threadsFor`・`listQuery`・`unreadForSes`・`CaseController` の `caseThreads`・`_card_threads`・`Todo`（未読） | B のエンジニアの質問が A に届く（イニシャル（企業名）） | 1 |
| L07 ★ | `CaseController::recommend` | B の推薦がイニシャル・点数・合う点で A へ | 1 |
| L08 ★ | `Inbound::notify`・`Inbound::query`（エンジニアの返信）・`EgOffer`（見送りの返事を `sent_by` へ） | 古い直接案内（route=group）の B のエンジニアの返信・見送りが A へ | 1 |
| L09 | `PartnerTrack::handoff`・`outcome`・`handoffRows`、`_card_mails` の「提案の依頼」、`Todo`（提案の依頼）、`ReplyCheck` の「精査済（S社）」 | イニシャル・企業・頼まれた日・ひとこと・結果・成約の報告 | 2 |
| L10 | `CaseController::show` の `providerMails`・`_card_provider`、`ProviderReply::canView/canEdit`、`ProviderMailController` | B のエンジニアの提案メール（イニシャル）・下書き | 2 |
| L11 | `UpperBoard::page/fill`（A の上位調整一覧）、`UpperFlow::todos`・`flags` | B の応募（イニシャル・面談・候補・結果・契約） | 2 |
| L12 | `UpperFlow::isSource/canView/sourceStaff`、`UpperFlowController`、`resources/views/upper/show.blade.php` | 上位調整の画面と、各段のお知らせ（T2〜T15 の受注担当者あて） | 2 |
| L13 | `PipelineController::contractRow/contractShow`、`ContractFiles` | B のエンジニアの契約（イニシャル・金額）と契約書 | 2 |
| L14 | `Inbound::linkFields`・`notify`・`query`（先方の返事）、`Todo`（未読・黄色の帯） | B のエンジニアについての先方の返事（イニシャル） | 2 |
| L15 ★ | `CaseMailController`（`/case-mails/{id}/doc/careersheet-anon`・結果の登録）、`CaseResult` | B のエンジニアの業務経歴書（名前を伏せたもの）、先方の結果 | 2 |
| L16 ★ | `ApplyBoard::row`（`act`・`upper_marks`）、`SesController`（`isSource`） | A が B の人の詳細の操作口を持つ | 2 |
| L17 ★ | `PvLinks`／`PvMail`／`UpperFlow::context`（`sesId`＝リンクの企業か A） | 進行中の件で、先方への控えメールの返信先が A の担当者になる（A のメールボックスに届く） | 2 |
| L18 ★ | `Workflow::makeContract`（A が登録した本人の控え） | A が登録した B の契約の控え | 2 |
| L19 | CSV の出力 | 今は無い（`routes/web.php` に無いことを確かめた）。作るときはこの決まりに従う | — |

A に今も出てよいもの：A が検索で選んだ B のエンジニアのイニシャル（紹介の依頼の本文・依頼の［開く］・A の検索）。これは A が示した推薦なので変えない（ただし L04 のとおり、B の動きで変わらないこと）。

---

## 3. 段階1（v0.45.0）の仕様

### 3-1. ダッシュボードの数え方（`CaseBoard`）

- A（`source_ses_id`＝自社）の行：
  - `$who` に入れるのは、**自社のエンジニア**の応募・案内メール・配信だけ（`ses_id`＝自社）。
  - G提＝紹介の依頼を送った企業の数（`case_search_staff`、`sent_at` あり、`partner_ses_id` ごと1件）。B のエンジニアの案内・応募があっても1社1件のまま。
  - 見送の G 分＝その企業への依頼が全部辞退のときだけ1（K1）。
  - 提案・上位＝自社のエンジニアだけ。`sentProposals` は `provider_mails.ses_id`＝自社 かつ エンジニアが自社の人に絞る。
  - 受注：自社の `won` があれば P。無く、ほかの企業の**契約**（`contracts.case_id`＝案件、`ses_id`≠自社）があれば G。どちらも無く終了なら「失」（K2）。
  - 終了（`ended`）：自社の `won`、ほかの企業の契約、案件の状態 `filled`／`closed` のどれか。
- B（自社が受注企業でない）の行：`$who` は自社のエンジニアだけ。G提は空（「ー」は出さない、空欄）。受注は自社の `won` で P、無く終了なら「失」（他社の獲得は G にしない＝自社案件と同じ）。終了は自社の `won` か案件の `filled`／`closed`。
- `wonFor($sid)` を「自社の won」と「他社の契約」に分ける。`nextNew` も同じ `ended` を使う。
- 管理者（`adminFill`）は変えない。

### 3-2. 案件の画面の「担当者への依頼」（`_card_mails`・`CaseController::show`）

- 列は「企業名［担当者名］（`<x-code>` つき）・送った日・状態（依頼中／辞退）」だけ。`introduced`・`handoffN`・`wonN` は読まない。
- 下の説明文は「紹介をお願いした企業は、その企業の案件として進めます。結果は、その企業が獲得したときにお知らせします。」に変える。
- 「提案の依頼」の表（`$handoffs`）は段階1では残す（段階2で消す）。

### 3-3. 検索（`CaseSearch::pool`・`Matcher::forCase`）

- `pool` の `sent`：他社のエンジニア（`own=false`）には、**自社（`ses_id`＝見ている企業）が送った案内**だけを見る。B の `mode=partner` の案内は見ない。紹介の依頼で選んだ人は今の「依頼済み」のまま。
- 応募済みの除外：見ている企業が A のとき、**他社のエンジニアの応募は除外に使わない**（`Matcher::forCase` に除外する企業を渡す引数を足す。管理者・自社の人は今のまま）。他社の人をもう一度選んで依頼しても、B 側では既存の応募として扱われるだけ。
- **マッチングのルールとの関係（Leo が更新）**：M004「外す人：その案件に応募済みの人」に、「他社のエンジニアは、受注企業の検索では応募済みでも外さない（グループの見え方のため）」を足す新しいルールが要る。合否・点数・並びは変えない。
- 他社のエンジニアの稼働状況（提案中・稼働中）を A の検索・詳細に出していないことをテストで確かめる（出ていれば伏せる）。

### 3-4. お知らせ・やり取り・推薦

- `Workflow::setStatus`：`UpperFlow::tellSourceClosed` を呼ばない（関数は段階2で消す）。D009 の「他社の応募の見送り・辞退は受注担当者にも［見送］で知らせる」を無効にする（Leo がルールを更新）。
- `CaseThread::partnerFor`：いつもエンジニアの企業（`engineers.ses_id`）。受注企業へ向ける分岐を消す。
- 今のやり取りの付け替え（マイグレーション `2026_12_09_000002_thread_partner_home.php`）：`case_threads` に `partner_before` int null を足し、`partner_ses_id` が案件の `source_ses_id` で、`ses_id` と違う行は、`partner_before` に元の値を入れて `partner_ses_id`＝`ses_id` にする。`down()` で戻す。発言・未読は消さない（A の既読の印は使われなくなるだけ）。
- `CaseThread::visible/threadsFor/listQuery/unreadForSes`：SES は `ses_id`＝自社 または `partner_ses_id`＝自社。付け替えで A の行が無くなる。`unreadForSes` の「受注 SES ≠ 所属」の条件は外す。
- `CaseController::recommend`：A への文を K6 の文にする（イニシャル・点数・合う点を入れない）。管理者への文は今のまま。
- `EgOffer`（見送りの返事）：知らせる相手が `sent_by` でも、その人の企業がエンジニアの企業と違えば、エンジニアの企業の担当者（`EgStaff::of`）へ。
- `Inbound::notify`（エンジニアの返信）・`Inbound::query`：エンジニアの返信（`sender_kind` が eg・空）は、**エンジニアの企業**（3-5 の `CaseHandler::sesFor`）の担当者だけに見せ・知らせる。古い直接案内（route=group）の返信もこれで B へ移る。

### 3-5. 新しい道具 `app/Services/CaseHandler.php`（段階1で作り、段階2で広く使う）

- `sesFor(int $caseId, int $engineerId): ?int`：応募があれば `applications.ses_id`、無ければ `engineers.ses_id`。
- `isHandler($u, int $caseId, int $engineerId): bool`：`role='ses'` かつ `ses_id`＝`sesFor`。
- `staff(int $caseId, int $engineerId): Collection`：提案メールを送った人（`provider_mails.sent_by`。その企業で使える人のとき）→ エンジニアの担当者（`engineers.staff_user_id`）→ 企業の担当者の全員。

---

## 4. 段階2（v0.45.1）の仕様

### 4-1. ［受注 SES に提案を頼む］の置き換え

- B の案件の画面（紹介の依頼が届いた案件）・選考の詳細（`ApplyBoard`）・やること：［受注 SES に提案を頼む］を消し、自社案件と同じ操作を出す：精査の3段 →［**プロバイダーへの返信を作る**］（`ProviderReply::draftFromCaseMail`。`ses_id`＝B、名乗りは B）→ 下書き → 送信。［PVに問い合わせる］・［応募する］・書類（履歴書・業務経歴書・名前を伏せた業務経歴書）も B の自社のエンジニアの行に出す。
- 権限の入れ替え（`isSource`／`CaseMail::canSend` で決めていた所を `CaseHandler::isHandler` にする）：
  - `ProviderReply::canView/canEdit`：エンジニアのある行は `isHandler`。エンジニアの無い行（今は無い想定）は `provider_mails.ses_id`＝自社。
  - `ProviderMailController::fromCaseMail`（`handoff_at` の条件を消す）・`fromInbound`・`upper`。
  - `ProviderReply::draftFromInbound`：`mode=partner` の返信でも下書きを作る（`ses_id`＝案内した企業）。
  - `CaseMailController`：結果の登録・書類の取り出しは `isHandler`（`handoff_at` の条件を消す）。B は自社のエンジニアなので氏名つきの書類も出せる。
  - `ApplyBoard::row` の `act`：`own` かつ `isHandler` なら `source`。`partner` は使わない。`SesController` の `isSource` も同じ。
  - `ReplyCheck`：精査するのは担当企業。「精査済（S社）」の印は無くす。
  - `CaseResult`（先方の結果）：登録できるのは担当企業。
- 案件の画面の組み立て（`cases/show.blade.php`）：`$canHandle`（自社が受注企業か、紹介の依頼が自社に届いている）を足し、B にも「案内済メール（自社のエンジニアの分）」と「プロバイダーへの返信（自社の分）」を自社案件と同じ列で出す。A だけのもの（追加の宛先・担当者への依頼・案件の編集・AI 読み直し）は今のまま `$canMail`。「自社から案内したエンジニア」（`_card_partner_mails`）の表は、成約／不成約の欄・提案の依頼の欄を消し、上の表にまとめる。
- `PartnerTrack`：`handoff`・`outcome`・`handoffRows`・`receiver` のルートと画面を外す（関数は残してもよいが呼ばない）。`_card_mails` の「提案の依頼」の表、`Todo` の「提案の依頼」「受注 SES に提案を頼む」「先方の結果待ち（受注 SES から届きます）」、`ses/application.blade.php` の「受注 SES に提案を頼みました」を消す。過去に頼んだ印は、B の行の履歴に「（{日付} に受注企業へ提案を頼みました）」と小さく出す。

### 4-2. 上位調整・先方用リンク・契約・返信メールの権限

- `UpperFlow`：`isSource($u,$case)` → `isHandler($u,$app)`（`app.ses_id`＝自社）。`canView`＝管理者か担当企業。`isOutsider`＝エンジニアか、担当企業でない担当者。`sourceStaff` → `CaseHandler::staff`。`homeStaff` は空（担当企業＝所属企業）。`isPartner` を使う分岐（イニシャルで出す・`forSource`・所属担当者への二重の知らせ）はすべて「自社の人」の扱いになる。`hiddenWonIds`・`statusFor` は担当企業で判断。`lockedFor`：上位調整で動いている応募は、担当企業でない担当者は操作できない（実際には見えない）。
- `UpperFlow::context`／`linkData`：`sesId` と `staff` は**担当企業**（リンクの `ses_id` が A でも B を使う）。K5 の引き継ぎの1行は、`pv_links.ses_id` か送った提案メールの `ses_id` が担当企業と違うときの最初の1通だけ（`pv_replies` か `mail_outbox` で出したかを見る）。
- 先方の画面（`ProviderLinkController`・`layouts/pv`）：ヘッダーの企業名・担当者は担当企業。リンクの期限・使い切りは今のまま（A が出したリンクも使える）。
- `UpperFlowController`：141・148・161 行などの `isSource` を `isHandler` に。`sourceSes` の表示は「受注企業 `SE-…　名前`」として B にも出してよい（B は A から振られたことを知っているため）。
- `UpperBoard::page/fill`：応募は `applications.ses_id`＝自社 だけ（「自社が受注した案件の他社の応募」の条件を消す）。`full` は「自社の応募」なら真（B は先方の原文・名前も見る）。`forSource` の伏せ方は使わなくなる。
- `UpperFlow::todos/flags`：担当企業の応募だけ。
- 契約：`PipelineController::contractRow/contractShow` は `Perms::app`（＝契約の `ses_id`）と管理者だけ。`isSource` を消す。契約書（`ContractFiles`）の閲覧・追加・取り消しは担当企業と管理者（閲覧のみ）。`Workflow::makeContract` の「グループの案件の控え」の分岐は不要になる。
- 先方の返事（受信メール）：`Inbound::linkFields` の先方のトークン・`mode=partner` の振り分けは、エンジニアがいれば `CaseHandler::sesFor` を `ses_id` に入れる（A のトークンへの返事でも B へ）。`Inbound::query` は 3-4 と同じ（エンジニアのある行は担当企業、無い行は `i.ses_id`）。`Inbound::notify` の先方の返事も担当企業へ。`ProviderReply::send` の返信先（Reply-To）は送った B の担当者。

### 4-3. A に出す「獲得」（AC15）

- `Workflow::makeContract`：`applications.ses_id`≠`cases.source_ses_id` のとき、A の担当者（その企業へ紹介の依頼を送った人＝`case_search_staff.sent_by` で使える人、いなければ A の担当者全員）に、お知らせとメール1件：
  - 題：「グループの企業が案件を獲得しました：{案件名}［CA-…］」
  - 本文：「{SE-…　B の企業名} が、案件「{案件名}」を獲得しました。」だけ（エンジニア・AP-・CT-・金額・開始日を入れない）。リンクは `/cases/{id}`。
- `notice_head` に題を足す（段階［受注］）。同じ案件で2件目の獲得（人数2以上）でも、そのたびに1件（同じ企業の2件目も1件ずつ。人数は出さない）。
- 案件の状態（`filled`）が変わるのは今のまま。

### 4-4. 1つの案件に複数の企業が応募するとき（AC16）

- A・B・C は、それぞれ自社のエンジニアについて、自社の名前で提案メールを送る。先方用リンク（`pv_links.ses_id`）・お問い合わせ番号（`ReplyTokens.ses_id`）・返信先は送った企業。先方の返事は、リンク・番号から**エンジニアの担当企業**に届く（4-2）。
- A 自身のエンジニアは、今までどおり A が担当企業。A の画面には A の分だけが出る。
- 先方がエンジニアを特定しないメール（番号はあるがエンジニアの無い返事）を送ってきたら、番号を出した企業に届く（今のまま）。番号の無い返事は管理者の未紐付けに入り、管理者が担当企業へ紐付ける（今のまま）。先方の文に他社のエンジニアのことが書かれていても、PARK では伏せられない（心配な点）。
- 同じエンジニアの二重応募は今までどおり受け付けない。

### 4-5. B に新しく見えるもの（K3・K8）

| 項目 | B に | 備考 |
|---|---|---|
| 先方の企業名・担当者名・メールアドレス | 見える（案件の画面の案件票、提案メールの画面、上位調整の画面） | TEZZO の決定 |
| 案件の金額・金額のメモ・元のメール（`raw_text`） | 見える（K3 仮置き） | 紹介の依頼が届いたあと。お金なので TEZZO に確かめる |
| 紹介の依頼の単価 | 参考として今のまま出す | |
| PV の単価（`pv_price`）・電話の相手・契約書 | 自社の応募の分は見える | 担当企業なので |
| 受注企業（A） | `SE-…　名前` で見える（今のまま） | |
| A・ほかの企業のエンジニアの応募 | 見えない | 3-1・4-2 |

- `_card_case`（案件票）・`cases/show`（`$partnerSearch` で元のメールを隠している所）・`ProviderController`（K8 で変えない）を直す。案件の編集・AI 読み直しは A だけのまま。

---

## 5. 請求（成功報酬）への影響

- 契約（`contracts.ses_id`）は今までどおりエンジニアの企業＝B。請求（`Billing`）も B へ。A には B の獲得で請求は出ない（今のまま）。
- 変わる点：B の契約の金額（成功報酬の元）の初期値が、紹介の依頼の単価（A が B に伝えた額）から、先方の金額（案件の金額か、先方の OK の単価）になる（K4）。初期費用 7%・月額 3% の元が上がる。**お金に関わるので、Leo から TEZZO に確かめる**。決まるまでは仮置きで作る。
- 今ある契約の金額は変えない（請求書も作り直さない）。
- A に取り分が無いこと（案件を振っても A の収入にならない）は事業の決めごと。PARK では扱わない（必要なら TEZZO が決める）。

---

## 6. 公開版の既存データ（消さない）

| データ | 扱い |
|---|---|
| `case_mails`（`mode=partner`）の `handoff_*`・`result`・`outcome` | 残す。B の行の履歴として小さく出す。A には出さない |
| A が作った B のエンジニアの提案メール（`provider_mails.ses_id`＝A） | 残す。見える・直せるのは担当企業 B（下書きなら B が直して送れる。名乗りが A のままなので、下書きの画面に「受注企業が作った下書きです。［作り直す］で貴社の名乗りになります」）。送信済みは B が読むだけ |
| `pv_links`（`ses_id`＝A） | 残す（使える）。名乗り・返信先は担当企業 B（4-2、K5） |
| `pv_replies`・`interviews`・`interview_slots` | 残す。B が続きを操作 |
| `contracts`・`contract_files`（A が登録したもの） | 残す。B と管理者が見る |
| `inbound_mails`（`ses_id`＝A、エンジニアは B） | 残す。見るのは担当企業 B（行を書き換えない） |
| `case_threads` | 3-4 のマイグレーションで相手を B に（元の値は `partner_before`） |
| `app_notifications`（A あての B のイニシャル入り） | 残す（K7） |
| `mail_outbox`・`audit_log` | 残す（管理者だけ） |

- 反映の前に、Leo が公開版の件数を**読むだけ**で数える（了承の範囲を確かめてから）：進行中の提案の依頼（`handoff_at` あり・`outcome` 無し）、A が作った B の提案メール（下書き・送信済み）、使える先方用リンク、段階が途中の面談、`partner_ses_id` を付け替える `case_threads`。件数を完了報告に書く。
- 反映そのものではメールを送らない。B が最初に先方へ送るときに K5 の1行が付く。
- **心配な点**：A が前に送った提案メールの返信先（Reply-To）には A の担当者のアドレスが入っているので、先方がそのメールに返信すると A の担当者のメールボックスにも届く（PARK の外。止められない）。K5 の1行で、以後の連絡先が B になったことを先方に伝える。

---

## 7. 作業の手順（park-implementer）

### 段階1（v0.45.0）

1. `app/Services/CaseHandler.php`（3-5）。
2. `CaseBoard`（3-1）：`wonFor` の分け方、`ended`、`fill` の `$who`・G提・受注、`nextNew`。
3. `CaseController::show`・`_card_mails`（3-2）。
4. `CaseSearch::pool`・`Matcher::forCase`（3-3）。検索の画面・詳細に他社の稼働状況が出ていないかを確かめる。
5. `Workflow::setStatus`（tellSourceClosed を外す）、`CaseController::recommend`、`EgOffer`（3-4）。
6. マイグレーション `2026_12_09_000002_thread_partner_home.php` と `CaseThread` の各関数（3-4）。
7. `Inbound::notify`・`Inbound::query`（エンジニアの返信の分。3-4）。
8. 既存のテストの直し：`V0170PartnerTrackTest` などで、A が B の人数・見送りのお知らせ・やり取りを受ける前提の所。
9. 新しいテスト `tests/Feature/V0450GroupViewTest.php`（9章の段階1）。
10. マニュアル（8章の段階1）、`config/park.php` を `v0.45.0`、`README.md`。

### 段階2（v0.45.1。1つの commit）

11. `UpperFlow`（4-2）：`isHandler`・`canView`・`isOutsider`・人の決め方・`context`・`linkData`・K5 の1行・`todos`・`flags`・`hiddenWonIds`・`statusFor`。`tellSourceClosed` を消す。
12. `UpperFlowController`・`upper/show.blade.php`（受注担当者／所属担当者の出し分けを「担当企業」1つに）。
13. `UpperBoard`（4-2）。
14. `ProviderReply`（canView/canEdit・draftFromInbound）、`ProviderMailController`、`CaseMailController`、`CaseResult`、`ReplyCheck`、`ApplyBoard`、`SesController`（4-1）。
15. `PartnerTrack` のルート・画面・やることを外す（4-1）。`routes/web.php` から handoff・outcome のルートを外す。
16. `cases/show.blade.php`・`_card_mails`・`_card_provider`・`_card_partner_mails`・`_card_case`（4-1・4-5）。下書きの画面の注意書き（6章）。
17. `PipelineController`・`ContractFiles`・`Workflow::makeContract`（4-2・4-3）、`helpers.php` の `notice_head`。
18. `Inbound::linkFields`・`notify`（先方の返事。4-2）。
19. `ProviderLinkController`・`layouts/pv`（名乗り）。
20. 既存のテストの直し：`V0170PartnerTrackTest`・`V0270ApplyBoardTest`・`V0290ApplyDetailTest`・`V0350AdminLikeSesMoreTest`・`V0390ReplyCheckTest`・`V0440*`（受注担当者が他社のエンジニアを扱う前提の所を、担当企業が扱う前提に）。
21. 新しいテスト `V0451PartnerDirectTest.php`・`V0451LeakSweepTest.php`・`V0451HandoverTest.php`（9章）。
22. マニュアル（8章の段階2）、`config/park.php` を `v0.45.1`、`README.md`。
23. （Leo）`01_Rules` の更新（ダッシュボードの表示に D010：3-1 と 4-3 のベル、D009 の該当部分を無効に。マッチングのルールに 3-3 の新しいルール。グループの見え方の「今のシステムとの違い」を消す）、`04_Manuals` の写し、公開版の件数の確認（読むだけ）、commit・push・反映。K3・K4 を TEZZO に確かめる。

---

## 8. マニュアル

- `resources/manuals/ses.md`：
  - 段階1：「受注 SES がほかの SES・管理者の案件に、貴社のエンジニアを推薦する」（知らせにイニシャルを出さない）、「紹介の依頼を受けたとき」の最後の段落（担当者への依頼の表の列）、「エンジニアとのやり取り」（相手は所属企業。受注企業には届かない）、「返信メール」（他社のエンジニアの返信は受注企業に届かない）、ダッシュボードの数え方の説明があればそこも。
  - 段階2：「紹介の依頼を受けたとき」に、先方への提案・上位調整・契約を貴社が直接行うこと、先方の企業名・担当者・金額（K3）が見えること。「受注 SES ではない案件で、見えるもの・見えないもの」を書き直す。「紹介の依頼のあとの追跡」と「提案の依頼を受けたとき」を「グループの案件を貴社が進める」1つにまとめる。「プロバイダーへの返信」「プロバイダーからの結果報告」「上位調整一覧」「上位調整の画面」（受注企業の担当者 → 担当企業の担当者。所属企業の担当者の代理・伏せ方の説明を消す）、「6. 選考の状況」（［受注 SES に提案を頼む］を消す）、「7. 契約と請求」（グループの案件も貴社の契約・請求。金額は K4）。受注企業の側：振った案件は「獲得しました」の知らせだけが届くこと。
- `ses-steps.md`：同じ流れの手順。
- `engineer.md`・`engineer-steps.md`：グループの案件でも、やり取り・面談の連絡の相手は所属企業の担当者。
- `admin.md`・`admin-steps.md`：グループの案件の担当企業の考え方、提案の依頼が無くなったこと。

---

## 9. テスト（`tests/Feature`。メールは `array`、本物の先方へ送らない）

準備（共通）：企業 A（受注）・B・C、A の担当者、B の担当者2人、B のエンジニア EG-b1（イニシャル `R.K`）と EG-b2（イニシャル `Q.Z`、他に出ない文字）、A のエンジニア EG-a1。案件 CA（受注 A、先方 PV あり）。A が検索で EG-b1 を選び、B へ紹介の依頼。**B は EG-b1 を選ばず EG-b2 に案内**する。

### 段階1（`V0450GroupViewTest`）

| AC | 手順 → 確かめること |
|---|---|
| AC01 | B が EG-b2 に案内 → EG-b2 が「応募したい」→ B が応募の記録 → 面談の段階まで進める。各段で A の `/ses`（ダッシュボード）の CA の行が、G提＝1、見送・提案・上位が A の分だけ（0件なら空欄）で、変わらない |
| AC02 | 上に続けて、先方の合格（`won`）まで → A の受注は空のまま・終了に移らない。B が契約を登録 → A の受注が G・終了に移る |
| AC03 | A の EG-a1 も応募 → B の `/ses` の CA の行に A の分が数えられない（G提は空） |
| AC04 | A で `/cases/{CA}` → 「担当者への依頼」に「名」の数字の列が無い（HTML に「案内した人数」「提案の依頼」「成約」の見出しが無い） |
| AC05 | A の検索の画面を、B の案内の前と、EG-b2 の応募のあとで開く → パートナーの表の HTML（時刻を除く）が同じ。EG-b2 の行が消えず、「送信済み」も出ない |
| AC06 | EG-b2 が応募を取り下げ／B が見送り → A の担当者の `app_notifications` と `mail_outbox` に1件も増えない |
| AC07 | EG-b2 が案件のやり取りで質問 → 相手が B（`case_threads.partner_ses_id`＝B）。A の `/threads`・案件の画面・やることに出ない。A で `/cases/{CA}/threads/{EG-b2}` を開くと 403。マイグレーション前に A が相手だった行は、マイグレーションで B に替わり、`partner_before`＝A |
| AC08 | B が EG-b1 で［推薦する］→ A のお知らせの本文に `R.K`・点数・「合う点」が無く、B の企業名がある |
| AC09 | 古い直接案内（A が送った route=group）の EG-b2 の返信を取り込む → `inbound_mails` は残るが、A の `/inbound` に出ず、A にお知らせが無い。B の担当者に出る |
| AC18 | 管理者の案件一覧・案件の画面は前と同じ数字 |

### 段階2（`V0451PartnerDirectTest`・`V0451LeakSweepTest`・`V0451HandoverTest`）

| AC | 手順 → 確かめること |
|---|---|
| AC10 | B で EG-b2 の精査3段 →［プロバイダーへの返信を作る］→ 下書き（`ses_id`＝B、本文の名乗りが B）→ 送信。［受注 SES に提案を頼む］のボタン・ルートが無い（POST すると 404） |
| AC11 | 送信 → `mail_outbox` の差出人名が B の担当者、Reply-To が B の担当者、`pv_links.ses_id`＝B、`reply_tokens.ses_id`＝B。先方の画面のヘッダーが B。B が上位調整の各操作（代理記録・回答・日程・通達・伝達・契約・契約書）をできる。A が同じ POST をすると 403 |
| AC12 | B で `/cases/{CA}`・提案メールの画面 → 先方の企業名・担当者名・アドレスがある。K3 の金額と元のメールがある |
| AC13 | **掃除のテスト**（`V0451LeakSweepTest`）：AC10〜AC11 を契約まで進めたあと、A の担当者で次の画面を全部開き、HTML に `Q.Z`・EG-b2 の氏名・EG-b2 の EG-・AP-・CT- が無いこと：`/ses`、`/cases`、`/cases/{CA}`、`/cases/{CA}/sheet`、`/ses/upper`、`/ses/applications`（と詳細）、`/inbound`、`/threads`、`/contracts`、`/provider-mails` の一覧、やること、お知らせの一覧。A の `app_notifications`・A あての `mail_outbox` にも無いこと。`R.K` は A の検索・紹介の依頼の画面にだけあり、ほかの画面に無いこと |
| AC14 | A の担当者で、EG-b2 の `/applications/{id}`・`/applications/{id}/upper`・`/interviews/{id}`・`/contracts/{id}`・`/contracts/{id}/files/{fid}`・`/provider-mails/{id}`・`/inbound/{id}`（先方の返事）・`/case-mails/{id}/doc/careersheet-anon`・`/case-mails/{id}/sent` を GET → 403 か 404。A のトークンで来た先方の返事（エンジニア＝EG-b2）を取り込む → `inbound_mails.ses_id`＝B、A に見えず、B にお知らせ |
| AC15 | B が契約を登録 → A の担当者（依頼を送った人）に「グループの企業が案件を獲得しました：…［CA-…］」が1件。本文に B の `SE-` と企業名があり、`Q.Z`・EG-・AP-・CT-・金額が無い。`notice_head` が［受注］。管理者には今のお知らせ |
| AC16 | 同じ CA で A が EG-a1、B が EG-b2、C が EG-c1 の提案メールを送り、先方がそれぞれのリンクで「面談を予定したい」→ 各企業にだけ届く。A の上位調整一覧は EG-a1 だけ、B は EG-b2 だけ、C は EG-c1 だけ |
| AC17 | （`V0451HandoverTest`）段階2の前の形のデータを作る：B が［受注 SES に提案を頼む］済み、A が EG-b2 の提案メールを送信済み（`ses_id`＝A）、`pv_links`（`ses_id`＝A）、面談が `eg_answered`、A が作った下書き（別のエンジニア）、A が登録した契約と契約書。→ 段階2のコードで：B の上位調整の画面に面談が出て［先方へ日程を返す］ができ、送ったメールの名乗りが B で K5 の1行が1回だけ付く。A の古いリンクで先方が開くとヘッダーが B。A の下書きを B が開け、注意書きが出る。契約と契約書を B が見られる。A は全部 403。どの表の行数も減っていない |
| AC18 | 管理者は上の全部を見られる（上位調整の画面・契約書のダウンロード）。操作は今のまま見るだけ |

ほかに：紹介の依頼が無い他社の案件（3章の No.3）は B の一覧に出ないまま、0件の案件の画面が壊れない、兼任の管理者が B の担当者の立場でだけ操作できる、K1（辞退）を A が今までどおり見られる。

---

## 10. TEZZO の了承が要ること（実装者はしない）

- K3（B に案件の金額・元のメール）と K4・5章（成功報酬の元の金額）：お金に関わる。Leo が TEZZO に確かめる。仮置きで作り、違えば表示と初期値だけを戻す。
- 公開版の DB を読んで件数を数えること（了承の範囲を Leo が確かめる）。データの書き換えは、段階1のマイグレーション（やり取りの相手の付け替え。元の値を残す）だけ。削除はしない。
- 本物の先方へのメール送信は、担当者がアプリで行う操作。テストでは送らない。
- 公開版への反映は常時了承の範囲（コード・migrate・キャッシュ）。

## 11. 心配な点（完了報告にも書く）

- A の bell に、前に届いた B のイニシャル入りのお知らせが残る（K7）。
- 先方が A の古いメールに返信すると、A の担当者のメールボックスに直接届く（6章）。
- 先方が書いた文の中の他社のエンジニアのことは、PARK では伏せられない（4-4）。
- 段階1と段階2の間は、提案の依頼・上位調整でイニシャルが A に見えたまま（段階2で止める）。間を空けない。
- マッチングのルール（M004）とダッシュボードの表示（D009）を Leo が直す必要がある（3-3・3-4）。
