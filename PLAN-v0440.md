# PLAN v0.44.0 プロバイダーの返事 → 面談調整 → 面談結果 → 契約

- 作成：2026-12-09（park-planner。前提は Leo の決定 1〜12）
- 今の終点：担当者がプロバイダー（PV）へ「応募したい」の提案メールを送る（`ProviderReply::send`）。v0.44.0 で、その先（PV の返事・面談調整・結果・契約）を PARK の中でたどれるようにする。
- 先に読むルール：`41_Park-Project/01_Rules/ダッシュボードの表示.md`（ベルと進捗の正本）。マッチングのルールには触れない（必須・尚可・検索は変えない）。
- 呼び方：「受注担当者」＝受注 SES の担当者（PV へ提案メールを送った人。`provider_mails.sent_by`）。「所属担当者」＝エンジニアの所属企業の担当者（`engineers.staff_user_id`）。自社案件では同じ企業。
- **グループ単位の変更の警告**：他社のエンジニアの面談・結果が、受注 SES の上位調整一覧と新しい画面に（イニシャルで）出るようになる。他社の担当者に届くお知らせも増える（6章の表）。完了報告でも警告し、返事待ちにする。

---

## 1. 受け入れ条件（TEZZO の依頼から。削らない）

| No | 条件 | 元の依頼 |
|---|---|---|
| AC01 | PV あての提案メール（応募したい）に、3択のリンク「面談を予定したい」「確認事項がある」「今回は見合わせる」が付く | ■PVへ届くメール |
| AC02 | 3択それぞれに専用の画面がある（EG の案件応募と同じ要領：案件の要約 → 入力 → 送信 → 受付の画面） | ■リンクした先の画面 |
| AC03 | 「面談を予定したい」の画面で、候補を初期3行・最大7つ出せる。各候補は「日時指定」か「大まか（日付＋午前／午後／夕方以降／終日、または自由記述）」を選べる | 面談日程調整 |
| AC04 | 同じ画面で、形式（オンライン／対面／どちらでも）を選べる。対面は場所が必須。オンラインは方法・URL（任意） | オンライン・対面 |
| AC05 | 同じ画面に、面談の中心的な議題の欄がある（必須） | 中心的議題 |
| AC06 | PV が面談の候補を送ったら、担当者（受注担当者・所属担当者）と EG に知らせる。確認事項・見合わせは担当者（受注担当者）にだけ知らせる | ■PVが送信 |
| AC07 | EG が候補から都合を答え（複数可・時刻の希望・別案・どれも不可）、担当者に報告される | EGが調整し担当者報告 |
| AC08 | 担当者が PV へ報告し調整する。電話で決めた場合も、担当者が画面に必ず記録できる（日時・相手・メモ。履歴に残る） | 担当者がPVへ報告＋調整 |
| AC09 | 決まった日程は PV → 担当者 → EG の順に届く。担当者が EG へ通達し、通達漏れが画面で分かる | 決定した日程を通達 |
| AC10 | 面談の結果を PV が4択（OK／次回面談調整／問合せ／見送り）で記入できる | ■面談 |
| AC11 | OK のとき、PV が契約条件を書いて終わる | OKの場合 |
| AC12 | 契約の画面に、契約内容を書ける。契約書を複数添付でき、あとから足せる（期間ごとのラベル） | 契約締結 |
| AC13 | 見送りは、見送りの処理（状態・ダッシュボード・お知らせ）をする | 見送りの場合 |
| AC14 | 次回面談調整・問合せは、最初の PV あてメールの流れ（3択）を繰り返す | それ以外は繰り返す |
| AC15 | すべての遷移で、案件進捗のダッシュボード（SES・管理者）、上位調整一覧、応募状況一覧、EG の画面が追従する | ■全体 |
| AC16 | 必要な場面で確認メール（控え）が送られる | ■全体 |
| AC17（Leo 1） | PV の画面はログイン不要の長い乱数リンク（No.xxx は使わない）。DB はハッシュ、期限つき、使い切り。GET は表示だけ、POST で記録 | |
| AC18（Leo 2） | PARK にログイン中の人（4プレーヤー全部）は PV の画面で答えられない。送信箱・記録では PV 用リンクを伏せる | |
| AC19（Leo 3） | PV の画面・メールに「PARK」の名前・ナビ・他の画面への導線を出さず、受注 SES の企業名を出す。EG はイニシャルだけ。氏名・連絡先・所属企業名・社内メモ・他社の単価を出さない | |
| AC20（Leo 4） | 担当者が PV の問合せに答える画面があり、答えのメールにも3択が付く。必要なら EG（他社は所属担当者）に確かめる道がある | |
| AC21（Leo 10） | 応募の記録（AP-）が無ければ PV の返事の時点で作る。面談・契約は今の `interviews`・`contracts` を使う。手で操作した場合と食い違わない | |

### 仮定（Leo の決定にない残りの判断。推奨で決めた）

- **R1** 「問合せ」で面談のあとに来た場合（結果を保留）は、答えのメールに3択ではなく **結果の4択** のリンクを付ける。3択には「OK」が無く、OK と言えなくなるため（AC14 の字句から少し外れる。理由つきで完了報告に書く）。面談の前の問合せと「次回面談調整」は、字句どおり3択を繰り返す。
- **R2** PV の「OK」で応募を `won`（受注）にする（ベルの「先方から合格の連絡がありました」＝受注、ダッシュボードの P／G もその時点で出る）。契約（CT-）の登録は担当者があとで行う。契約に至らなかったときは、担当者が［契約に至らなかった］で見送りにできる。
- **R3** PV の「見合わせる」「見送り」は、応募の状態をすぐには変えない。担当者が［本人に伝える］（理由の文を直せる）を押したときに `rejected` にし、EG と所属担当者に届く。それまでは担当者の画面・上位調整一覧・やること に「本人へ未伝達」を赤で出す（EG が担当者より先に知らないため）。
- **R4** 面談の結果の画面（PV）は、確定した日の 0:00 から開ける。前に開くと「面談の日以降にご入力ください」。担当者の代理記録は、面談の前なら［面談の前ですが記録します］の印が必要。
- **R5** 他社のエンジニアの通達も、受注担当者が PARK から行う（EG 本人と所属担当者に同じ内容が届く）。受注担当者には EG はイニシャルだけで、氏名は出ない（今の PartnerTrack と同じ）。
- **R6** PV の単価（契約条件の単価）は受注担当者と管理者だけが見る。他社のエンジニアの契約（CT-）の金額は、今までどおり応募の提示額（所属企業との金額）を初期値にする。請求（`Billing`）は変えない（`contracts.ses_id`＝エンジニアの所属）。
- **R7** 形式の「onsite」の呼び名を「実地」から「対面」に変える（TEZZO の言葉に合わせる）。「どちらでも」（either）を足す。
- **R8** リンクの期限：3択・日程確定は 30 日。結果は確定日＋30 日。担当者は［リンクを送り直す］で出し直せる（前のリンクは使えなくなる）。

---

## 2. 状態の遷移

### 2-1. 面談の段階（`interviews.stage`。新しい列。手で作った面談は空のまま＝今までどおり）

| 段階 | 意味 | 次へ進む操作 | 次の段階 |
|---|---|---|---|
| `pv_offered` | PV が候補を出した（EG の回答待ち） | EG が回答／担当者が代理で記録 | `eg_answered` |
| `eg_answered` | EG が回答した（担当者の確認待ち） | 担当者が［先方へ日程を返す］ | `sent_pv` |
| 〃 | | 担当者が［電話で確定した］ | `confirmed` |
| `sent_pv` | PV の確定待ち | PV が確定 | `confirmed` |
| 〃 | | PV が候補を出し直す | `pv_offered`（古い候補は `superseded_at`） |
| 〃 | | 担当者が［電話で確定した］ | `confirmed` |
| `confirmed` | 確定した（**本人へ未通達**） | 担当者が［本人に通達する］ | `notified` |
| `notified` | 通達済み（面談待ち・結果待ち） | PV が結果を入力／担当者が代理で記録 | `done` |
| `done` | 結果が出た | — | — |
| `canceled` | 取りやめ（見送り・取り下げ・出し直しで別の回へ） | — | — |

- どの段階でも PV の「見合わせる」・担当者の見送り・EG の取り下げで `canceled` になり、開いている PV 用リンクは `revoked_at` が入る。
- 手で操作したときのそろえ方（AC21）：
  - `Workflow::updateInterview` で日時が空から入った → `stage` が空でなければ `notified`（`confirmed_via='manual'`。今の処理が本人と SES に知らせているため）。
  - `Workflow::interviewResult`（手で結果）→ `stage='done'`、`result_via='staff'`。
  - `Workflow::setStatus` で `rejected`／`withdrawn` → 開いている面談は `canceled`、リンクは `revoked`。
  - PV の「面談を予定したい」が来たとき、結果待ちの面談（`result='pending'`）があれば、新しい回を作らず、その面談の候補を入れ替える（`stage='pv_offered'`、`scheduled_at` を空に）。

### 2-2. 応募の状態（`applications.status`。値は足さない）

| 出来事 | 応募が無いとき | 状態 | 足す出来事（`application_events.status`） |
|---|---|---|---|
| PV の返事（どれでも） | 作る（`UpperFlow::ensureApplication`） | 少なくとも `submitted` | `applied`（作ったとき）・`submitted`（まだ無ければ） |
| PV「面談を予定したい」 | 〃 | `interview` | `doc_passed`（まだ無ければ）・`interview` |
| PV「確認事項がある」 | 〃 | 変えない | `pv_question`（新） |
| 担当者が答えを送った | — | 変えない | `pv_answer`（新） |
| PV「見合わせる」 | 〃 | 変えない（R3） | `pv_decline`（新） |
| 担当者が［本人に伝える］（見合わせ・見送り） | — | `rejected`（理由「先方見送り」） | `rejected` |
| PV 結果「OK」 | — | `won`（R2） | `pv_ok`（新） |
| PV 結果「次回面談調整」 | — | `interviewed` | `interviewed` |
| PV 結果「問合せ」 | — | `interviewed` | `pv_question` |
| PV 結果「見送り」 | — | 変えない（R3。伝えたとき `rejected`） | `pv_decline` |
| 担当者が契約を登録 | — | `won` | `won`（今の `makeContract`） |
| 担当者が［契約に至らなかった］ | — | `rejected`（理由「契約不成立」） | `rejected` |

- `ensureApplication` は `Workflow::apply` を通さず、行を直接作る（本人の確認・停止中の検査で PV の返事を落とさないため。コードは `Ids::next('AP')`、`applied_by`＝提案メールを送った人、`proposed_price` は `apply` と同じ決め方）。「応募がありました」のお知らせは出さない（提案はもう済んでいるため）。`case_offers` を `applied` に、`refreshEngineerStatus` を呼ぶ。
- 新しい出来事の呼び名を `helpers.php` の `appStatus` に足す：`pv_question`＝先方の問合せ、`pv_answer`＝先方へ回答、`pv_decline`＝先方見合わせ、`pv_ok`＝先方採用。
- `refreshEngineerStatus`：`won` で契約がまだ無い応募は「提案中」に数える（R2 の間に待機中に戻らないため）。
- 面談の結果（`interviews.result`）に `hold`（保留・問合せ）を足す（`ivResult` に「保留（問合せ）」）。OK・次回は `pass`、見送りは `fail`。

---

## 3. DB の変更（足すだけ。`down()` で戻せる。外部キーは付けない＝`provider_mails` と同じ考え）

マイグレーション 1本：`2026_12_09_000001_upper_flow.php`

**新しい表 `pv_links`**（PV 用のリンク）
- `id`, `token_hash` char(64) unique（`hash('sha256', トークン)`。トークンは `bin2hex(random_bytes(24))`＝48字。DB に平文を置かない）
- `kind` string(10)：`reply`（3択）／`confirm`（日程確定）／`result`（結果4択）
- `case_id`, `engineer_id`, `application_id` null, `interview_id` null, `provider_mail_id` null, `provider_id` null, `ses_id`（受注 SES）, `issued_by` null
- `expires_at`, `used_at` null, `used_action` string(12) null, `revoked_at` null, `outbox_id` null, `created_at`
- index：`application_id`、(`case_id`,`engineer_id`)

**新しい表 `pv_replies`**（PV の返事と、担当者の代理記録・回答・伝達の記録。履歴）
- `id`, `case_id`, `engineer_id`, `application_id` null, `interview_id` null, `pv_link_id` null
- `kind` string(20)：`interview`／`question`／`decline`／`confirm`／`reoffer`／`result_ok`／`result_next`／`result_hold`／`result_decline`／`staff_answer`／`staff_to_pv`／`phone_confirm`
- `body` text null（自由記述）, `data` longText null（JSON：候補・条件・理由など）
- `via` string(8)：`link`（PV 本人）／`staff`（担当者の代理・電話）, `recorded_by` null, `counterpart` string(100) null（電話の相手。受注担当者と管理者だけが見る）
- `relay_needed` bool default 0, `relayed_at` null, `relayed_by` null, `relay_text` text null
- `outbox_id` null, `created_at`

**新しい表 `interview_slots`**（候補。最大7）
- `id`, `interview_id`, `seq` tinyint, `source` string(6)：`pv`／`eg`（別案）／`staff`
- `kind` string(6)：`exact`／`rough`, `slot_date` date null, `time_from` string(5) null, `time_to` string(5) null, `part` string(8) null（`am`／`pm`／`evening`／`allday`）, `free_text` string(60) null
- `eg_ok` tinyint null（1＝参加できる、0＝不可、空＝未回答）, `eg_note` string(100) null（時刻の希望）
- `superseded_at` null, `created_at`

**新しい表 `contract_files`**（契約書）
- `id`, `contract_id` index, `label` string(100)（例：初回 2027-01〜2027-03）, `filename` string(255), `path` string(255), `size` int, `uploaded_by`, `created_at`, `removed_at` null, `removed_by` null（取り消しは印だけ。ファイルは消さない）

**`interviews` に足す列**：`stage` string(12) null, `online_info` string(255) null, `duration` string(20) null, `pv_note` text null（PV の連絡事項）, `eg_answer_note` text null, `eg_answered_at`, `sent_pv_at`, `confirmed_at`, `confirmed_via` string(8) null（`link`／`phone`／`manual`）, `confirmed_by`, `notified_at`, `notified_by`, `result_at`, `result_via` string(8) null, `result_by`（日時・人は null 可）。議題は今の `request_note`、場所は `place`、回数は `round`、タイトルは「N次面談」を入れる。`cand1〜3` には先頭3つの候補の要約（60字で切る）も入れる（今の `UpperBoard::candText` がそのまま動くため）。

**`contracts` に足す列**：`terms` text null（契約内容）, `settle_low` decimal(5,1) null, `settle_high` decimal(5,1) null（精算幅 h）, `pv_price` decimal(6,1) null（PV の単価。受注担当者・管理者だけが見る）, `created_by` null。

---

## 4. 画面とルート

### 4-1. PV の画面（ログイン不要。`ProviderLinkController`。新しいレイアウト `layouts/pv.blade.php`）

| ルート | 中身 |
|---|---|
| `GET /p/{token}/{action}`（`token` は `[0-9a-f]{48}`、`throttle:60,1`） | 表示だけ（DB を変えない。開いた日時も書かない） |
| `POST /p/{token}/{action}`（`throttle:20,1`、CSRF あり） | 記録 |

`action` と使えるリンク：`reply` → `interview`／`question`／`decline`、`confirm` → `confirm`／`reoffer`／`decline`、`result` → `result`。合わない組み合わせは 404。

表示の前の検査（この順。どれかに当たれば文だけの画面）：
1. ログイン中（`auth()->check()`）→「PARK にログインしたままでは、先方用の画面で回答できません。ご自身あてのメールに答えないための決まりです。ログアウトしてから開き直してください。」と［ログアウト］（POST `/logout`）。この画面だけは PV に出ないので PARK と書いてよい。
2. トークンが無い・ハッシュが合わない → 404 の文「このリンクは使えません」。
3. `revoked_at` あり → 「このリンクは新しいご案内に置き換わりました。最新のメールのリンクからお願いいたします。」
4. 期限切れ → 「リンクの期限が切れています。お手数ですが、{受注 SES 名}の担当者へご連絡ください。」
5. `used_at` あり → 「{日時}にご回答をいただいています。変更があれば担当者へご連絡ください。」
6. 応募が `rejected`／`withdrawn`／（`result` 以外で）`won`、または案件が `open` でない（`result` は除く）→ 「この件は手続きが終わっています。」
7. `result` で面談の日の前（R4）→ 「面談の日（{日付}）以降にご入力ください。」

画面の共通の決まり（AC19）：
- ヘッダーは受注 SES の企業名と担当者名（`staff_label`）だけ。PARK の名前・ロゴ・ナビ・フッター・使い方へのリンクを出さない。`<title>` も「{受注 SES 名}」。
- `<meta name="robots" content="noindex,nofollow">`、応答ヘッダー `Referrer-Policy: no-referrer`（URL のトークンを外へ漏らさない）。
- 上に要約：案件名・お問い合わせ番号（提案メールの No.xxx）・エンジニアのイニシャル・回数。CA-／AP-／EG- などの PARK の ID は出さない（外の相手なので ID の決まりの例外。今の「イニシャルだけ」の決まりのまま）。
- 送信後は受付の画面（「承りました。{受注 SES 名}の担当者から追ってご連絡いたします。」と送った内容の写し）。

各画面の入力：
- **interview（面談を予定したい）／reoffer（候補の出し直し）**：候補（初期3行、［候補を追加］で最大7。JS が無ければ7行を全部出す）。各行：種類（日時指定／大まか）、日時指定＝日付＋開始時刻＋終了時刻（任意）、大まか＝日付＋時間帯（午前／午後／夕方以降／終日）か自由記述（60字、例：来週前半）。所要時間（任意。30分／45分／60分／90分／その他）。形式（オンライン／対面／どちらでも）。対面の場所（対面は必須、255字）。オンラインの方法・URL（任意、255字）。中心的な議題（必須、1000字）。連絡事項（任意、1000字）。
  - 検査：候補 1〜7 件。日付は今日以降。時刻は HH:MM、終了＞開始。大まかは時間帯か自由記述のどちらか。対面で場所が空は不可。
- **question（確認事項がある）**：確認したいこと（必須、2000字）、回答の希望日（任意、今日以降）。
- **decline（今回は見合わせる）**：理由（必須：スキル・経験が合わない／単価が合わない／時期が合わない／ほかの方で決まった／案件の中止・変更／その他）、詳しく（任意、1000字）。
- **confirm（日程の確定）**：エンジニアが参加できる候補と、担当者が足した候補をラジオで1つ選ぶ。確定の日付・開始時刻（必須。日時指定の候補は初期値）、終了時刻（任意）、形式・場所・URL（初期値は前の値。直せる。対面は場所必須）、ひとこと（任意）。下に［候補を出し直す］（reoffer）と［今回は見合わせる］（decline）の小さなリンク。
- **result（面談の結果）**：4択（OK／次回の面談を調整したい／確認したいことがある／今回は見送る）。
  - OK：単価（万円、任意）、開始日（必須）、初回の期間（1〜6か月、初期値3）か終了日、精算幅（下限・上限 h、任意）、勤務形態・場所（任意）、備考（任意、2000字）。
  - 次回：ひとこと（任意）。送信後の受付の画面に「続けて次の面談の候補をご入力ください」のボタン（新しい3択リンクの interview）。
  - 確認：確認したいこと（必須）。
  - 見送り：理由（decline と同じ選択肢）と詳しく。

記録の手順（POST）：トランザクションで `pv_links` の行を `lockForUpdate` → 上の検査をやり直す → `used_at IS NULL` を条件に `used_at`・`used_action` を入れる（0行なら使用済みの画面）→ 記録 → commit のあとでメールを送る（`ProviderReply::send` と同じ順）。

### 4-2. 担当者の画面「上位調整」（`UpperFlowController`、`role:admin,ses`）

| ルート | 中身 | だれが操作できるか |
|---|---|---|
| `GET /applications/{id}/upper` | 1応募の上位調整（タイトル `id_title(AP-, 案件名)`） | 見る：管理者・受注担当者・所属担当者（下の伏せ方） |
| `POST /applications/{id}/upper/answer` | 先方の確認事項に答える（メールに3択か4択） | 受注担当者 |
| `POST /applications/{id}/upper/record` | 先方の返事の代理記録（`kind`＝interview／question／decline／confirm（電話で確定）／result） | 受注担当者 |
| `POST /interviews/{id}/upper/eg-answer` | EG の回答の代理記録 | 所属担当者（自社案件なら受注担当者も同じ人） |
| `POST /interviews/{id}/upper/send-pv` | 先方へ日程を返す（confirm リンク） | 受注担当者 |
| `POST /interviews/{id}/upper/notify` | 本人に通達する | 受注担当者 |
| `POST /applications/{id}/upper/relay` | 結果・見合わせを本人に伝える（`pv_reply_id`、文を直せる） | 受注担当者 |
| `POST /applications/{id}/upper/relink` | PV 用リンクを送り直す（今の段階の種類。v0.44.0 より前の提案には3択を送る） | 受注担当者 |
| `POST /applications/{id}/upper/contract` | 契約を登録（`makeContract` に条件と添付を渡す） | 受注担当者 |
| `POST /applications/{id}/upper/no-contract` | 契約に至らなかった（→ 伝達の行を作る） | 受注担当者 |
| `POST /contracts/{id}/files` | 契約書を足す（複数、ラベルつき） | 受注担当者 |
| `GET /contracts/{id}/files/{fid}` | 契約書のダウンロード | 管理者・受注担当者 |
| `POST /contracts/{id}/files/{fid}/remove` | 契約書の取り消し（印だけ） | 受注担当者 |
| `POST /contracts/{id}/terms` | 契約内容・精算幅を直す | 受注担当者 |

権限は `UpperFlow` に集める：`isSource($u, $case)`＝`role='ses'` かつ `ses_id = cases.source_ses_id`。`isHome($u, $app)`＝`role='ses'` かつ `ses_id = applications.ses_id`。管理者は見るだけ（担当者を兼ねた管理者は、担当者の立場のときだけ操作できる。今の決まりどおり）。EG は 403。

画面の組み立て（上から）：
1. 要約：案件 `<x-code :v="case_code"/>`＋案件名、エンジニア（自社の人＝`<x-code :v="eg_code"/>`＋氏名、他社の人＝イニシャルだけ）、受注担当者・所属担当者（`<x-code>`＋氏名）、PV（受注担当者・管理者だけ：`<x-code :v="PV-"/>`＋名前）。
2. **やること**の帯（赤）：「先方の確認事項に未回答」「エンジニアの回答あり・先方へ未送付」「本人へ未通達」「結果を本人へ未伝達」「合格・契約の登録待ち」「PV 用リンクの期限切れ」。
3. 今の面談（段階のバッジ、候補の表＝候補ごとに PV の内容／EG の ○×・時刻の希望、確定日時、形式・場所・URL、議題、連絡事項）と、段階に合うボタン。
4. 先方とのやり取り（`pv_replies` の新しい順。代理記録は「担当者が電話で記録（記録した人 `<x-code>`＋氏名）」と出す）。
5. 契約（`won` で契約が無ければ登録の欄。初期値は PV の OK の条件。他社の人の金額は応募の提示額。添付は複数・ラベルつき）。
6. PV 用リンクの状態（種類・期限・使用済み）と［送り直す］。リンクの URL 自体は出さない（AC18）。

所属担当者（他社の場合）に見せないもの：PV の名前・PV の単価（`pv_price`）・電話の相手（`counterpart`）・PV の自由記述の原文（議題・連絡事項・理由は `UpperFlow::scrubForHome` で PV の企業名・担当者名を消したもの）・契約書。受注担当者に見せないもの：他社のエンジニアの氏名・EG-・連絡先（イニシャルだけ）。

### 4-3. EG の画面

| ルート | 中身 |
|---|---|
| `GET /eg/interviews/{id}/answer`（`role:eg`、本人だけ） | 日程の回答：案件 `<x-code>`＋名、回数、形式（場所・URL は通達のあとだけ出す）、議題（PV の企業名・担当者名を消したもの）、候補ごとに「参加できる」の印と時刻の希望（100字）、「どれも都合が合わない」、別案（大まか・日時指定、最大3件）、ひとこと（500字） |
| `POST /eg/interviews/{id}/answer` | 記録（`pv_offered`／`eg_answered` の間は何度でも直せる。直すたびに担当者へ知らせる） |

- 検査：1つ以上「参加できる」、または「どれも合わない」で別案かひとことが要る。
- EG の上位調整（`/eg/applications`、`UpperBoard::forEngineer`）の面談の行に、段階（日程の回答待ち・先方の確定待ち・決定・結果）と［日程を回答する］のボタン。PV の単価・PV の名前は出さない（今までどおり）。
- `/interviews/{id}`（今の面談の画面）に、通達した日時・場所・URL を出す。

### 4-4. 一覧の追従（AC15）

- `CaseBoard`（SES・管理者の案件一覧）：数え方は変えない。PV の返事で応募と出来事ができるので、上位（`doc_passed`・`interview`）・受注（`won`）がそのまま追従する。PV の見送り（伝達後 `rejected`）は `submitted` を通っているので「見送」には入らない（ルールどおり）。
- `UpperBoard::page`：受注 SES の画面には、**自社案件の他社エンジニアの応募も出す**（`applications.ses_id = 自社` または `cases.source_ses_id = 自社`）。他社の人はイニシャルだけで、エンジニアへのリンクを出さない（`own=false`）。各行に段階のバッジと［上位調整を開く］（`/applications/{id}/upper`）。記録の「問合せ」に `pv_replies` の question／staff_answer を足す。
- `ApplyBoard`（応募状況一覧）：状態の決め方は変えない。行に［上位調整］へのリンク（応募があるとき）と、「本人へ未通達／未伝達」の赤い印。
- `Todo`：受注担当者に上の「やること」、EG に「面談の日程の回答」、所属担当者に「エンジニアの日程の回答待ち」。
- 管理者のダッシュボード・上位調整一覧：同じデータを読むので追従。管理者の上位調整一覧からも `/applications/{id}/upper` を開ける（見るだけ）。

---

## 5. メールの文面（要点）

PV あて（`queueMail(..., plain: true)`。件名に [PARK] を付けない。差出人の名前は `staff_label`、Reply-To は今の `ProviderReply::send` と同じ）。署名は受注 SES 名＋担当者名。すべてに今のお問い合わせ番号（No.xxx）を付ける。

| 種類（`mail_outbox.kind`） | いつ | 件名 | 本文の要点 |
|---|---|---|---|
| `provider-mail`（今の提案メール） | 提案を送る | 今のまま | 今の本文のあとに「▼ご返事はこちらから」と3つの URL、期限。`provider_mails.body` には URL を入れない（`mail_outbox` だけ） |
| `pv-ack` | PV が送った（どれでも） | 【受付】{案件名} | 受け付けた内容の写し（候補・形式・議題／質問／理由／結果と条件）。次の流れ（「エンジニアの都合を確かめてご連絡します」など）。「次回」の控えには新しい3択の URL |
| `pv-answer` | 担当者が確認事項に答えた | 【ご回答】{案件名} | 答えの本文（担当者が書いたもの）と3択の URL（R1 の場合は結果の URL） |
| `pv-schedule` | 担当者が先方へ日程を返した | 【面談日程のご相談】{案件名} | エンジニアが参加できる候補・別案、担当者のひとこと、確定の URL |
| `pv-confirmed` | 確定した（PV が確定／担当者が電話で確定して［先方へ確定の連絡を送る］に印） | 【面談日程の確定】{案件名} | 確定の日時・形式・場所・URL・議題、結果の入力の URL（面談の日以降に使える） |
| `pv-relink` | 送り直し | 元の件名＋（再送） | 前のリンクが使えなくなったこと、新しい URL |

- 送る前に `ProviderReply::leaks` で、エンジニアの氏名・ふりがな・メール・電話・所属企業名が残っていないか確かめる（担当者・EG が書いた文が PV へ出るとき）。残っていれば止め、［このまま送る］の印で送れる（今の提案メールと同じ）。
- 案件にプロバイダーが無い・アドレスが正しくないときは、今と同じ文で止める。

PARK の中（EG・担当者・管理者）は `Notifier` のお知らせ（ベル＋メールの設定どおり）。題は必ず案件の ID の印（［AP-］か［CA-］）を付ける。題と段階は次の6章。

---

## 6. 遷移ごとの「だれに・何が届くか」

記号：メ＝メール、ベ＝ベル。「控え」は自分あてのベルだけ（メールなし）。段階＝`notice_head` が出す［段階］。

| 遷移 | 受注担当者 | 所属担当者（他社のとき。自社なら受注担当者と同じ） | EG | 管理者 | PV | 状態の変化 |
|---|---|---|---|---|---|---|
| T1 提案メール送信（今の処理） | 今のまま | 今のまま | 今のまま | — | 提案メール＋3択 | `pv_links(reply)` を作る |
| T2 PV「面談を予定したい」 | メ・ベ「面談の依頼が来ました：{案件}（N次）［AP-］」［上位］ | メ・ベ 同じ題（PV の名前を消した本文） | メ・ベ 同じ題（候補・形式・議題。場所・URL は出さない）→ 回答の画面へ | — | 控え `pv-ack` | 応募を作る／`interview`、面談 `pv_offered`、上位+1 |
| T3 PV「確認事項がある」 | メ・ベ「先方から確認事項が届きました：{案件}［AP-］」 | — | — | — | 控え `pv-ack` | 出来事 `pv_question` |
| T4 担当者が答えた | 控え「先方へ回答しました：…」 | — | — | — | `pv-answer`（3択） | 出来事 `pv_answer`、新しい `reply` リンク |
| T5 PV「見合わせる」 | メ・ベ「今回は見送りとなりました：{案件}［AP-］」［失注］（本文に「本人へはまだ伝えていません」） | — | — | ベ 同じ題［失注］ | 控え `pv-ack` | 出来事 `pv_decline`、面談 `canceled`、`relay_needed=1` |
| T6 EG が日程を回答 | メ・ベ「エンジニアが面談の日程を回答しました：{案件}（N次）［AP-］」［上位］ | ベ 同じ題 | 控え「日程の回答を受け付けました：…」 | — | — | 面談 `eg_answered` |
| T7 担当者が先方へ日程を返す | 控え「面談の日程を先方へ送りました：…」［上位］ | — | — | — | `pv-schedule`（confirm） | 面談 `sent_pv` |
| T8 PV が確定 | メ・ベ「先方が面談の日時を確定しました：{案件}（N次）［AP-］」［上位］（本文に「本人へ通達してください」） | — | — | — | 控え `pv-confirmed`（結果の URL） | 面談 `confirmed`、`scheduled_at` |
| T8b 担当者が電話で確定 | 控え 同じ題 | — | — | — | 印があれば `pv-confirmed` | 面談 `confirmed`（`via=phone`、相手・メモ） |
| T8c PV が候補を出し直す | メ・ベ「面談の候補が出し直されました：…」［上位］ | ベ 同じ題 | メ・ベ 同じ題 → 回答の画面へ | — | 控え `pv-ack` | 面談 `pv_offered`（古い候補は無効） |
| T9 担当者が本人に通達 | 控え「面談が決まりました：…」 | メ・ベ「面談が決まりました：{案件}（N次）［AP-］」［上位］ | メ・ベ 同じ題（日時・形式・場所・URL・担当者が直した文。Q&A の案内） | — | — | 面談 `notified` |
| T10 PV 結果 OK | メ・ベ「先方から合格の連絡がありました：{案件}［AP-］」［受注］（条件つき） | — | — | ベ 同じ題［受注］ | 控え `pv-ack` | 応募 `won`、面談 `done`/`pass`、`relay_needed=1`、受注 P/G |
| T11 PV 結果 次回 | メ・ベ「面談通過：{案件}（N次・次回の面談へ）［AP-］」［上位］ | — | — | — | 控え（新しい3択） | 応募 `interviewed`、面談 `done`/`pass`、`relay_needed=1` |
| T12 PV 結果 問合せ | メ・ベ「先方から面談後の確認事項が届きました：…」 | — | — | — | 控え | 応募 `interviewed`、面談 `done`/`hold` |
| T13 PV 結果 見送り | メ・ベ「今回は見送りとなりました：…」［失注］ | — | — | ベ 同じ題［失注］ | 控え | 面談 `done`/`fail`、`relay_needed=1` |
| T14 担当者が本人に伝える（T5・T10・T11・T13・契約不成立） | 控え | メ・ベ（見送り＝「今回は見送りとなりました：…」［失注］、OK＝「先方から合格の連絡がありました：…」［受注］、次回＝「面談を通過しました：…」［上位］） | メ・ベ 同じ題（担当者が直した文。PV の名前・単価は出さない） | — | — | 見送りは応募 `rejected`、`relayed_at` |
| T15 担当者が契約を登録 | 控え「成約しました：…［CT-］」 | メ・ベ 今の「成約しました」 | メ・ベ 今の「成約おめでとうございます」 | ベ「成約しました：…［CT-］」［受注］（新しく足す） | — | 契約 `active`、応募 `won`、案件 `filled`（人数に達したら） |
| T16 契約書を足す | 控え | — | — | — | — | `contract_files` |

- 自分の操作のメールは送らない（ルール「自分がした操作は、自分あての控えだけ」）。
- 管理者が出てくるのは、ルールの表の「受注・失注」と同じところだけ（ベルのみ）。
- `notice_head` に足す題：`エンジニアが面談の日程を回答しました`・`面談の日程を先方へ送りました`・`先方が面談の日時を確定しました`・`面談の候補が出し直されました` → 上位。`今回は見送りとなりました`（失注）・`先方から合格の連絡がありました`（受注）・`面談が決まりました`／`面談の依頼が来ました`／`面談を通過しました`／`面談通過`（上位）は今の表にある。
- **ルールの正本を直す（Leo）**：`01_Rules/ダッシュボードの表示.md` のベルの表に上の4つの題（上位）と、「PV の見合わせ・見送りは担当者が伝えるまで EG に届かない」「管理者の成約のベル」を D009 として足す。
- 今の `Workflow::setStatus('rejected')` の題「見送り：…」は［見送］になる（PV の不採用なのに見送に見える）。v0.44.0 の伝達は「今回は見送りとなりました：」を使う。今の手動の見送りの題は変えない（範囲外。完了報告で指摘する）。

### グループ（他社）のエンジニアのとき：だれに何が見えるか

| | 受注担当者 | 所属担当者 | EG |
|---|---|---|---|
| エンジニアの表示 | イニシャルだけ（ID・氏名なし） | `<x-code>`＋氏名 | 本人 |
| PV の名前 | 見える | 見えない | 見えない |
| PV の単価（`pv_price`）・契約条件の原文 | 見える | 見えない | 見えない |
| 候補・形式・議題 | 見える（原文） | 見える（PV の名前を消したもの） | 見える（同左。場所・URL は通達のあと） |
| 確定の日時・場所・URL | 見える | 見える（通達のあと） | 見える（通達のあと） |
| 電話の相手・メモ | 見える | 見えない | 見えない |
| 結果 | 見える | 伝えたあとに見える（伝えた文） | 伝えたあとに見える（伝えた文） |
| 契約（CT-）の画面 | 見える（金額は応募の提示額、EG はイニシャル） | 見える（今までどおり） | 見える（今までどおり） |
| 契約書（添付） | 見る・足す・取り消す | 見えない | 見えない |
| 届くお知らせ | 6章の表の「受注担当者」 | 6章の表の「所属担当者」 | 6章の表の「EG」 |

**他社に見える情報が増える点（警告）**：受注 SES の上位調整一覧・上位調整の画面に、他社のエンジニアの面談の段階・候補・EG の都合・結果が（イニシャルで）出る。所属担当者には、受注 SES の担当者名と、面談の段階・確定日時が届く。

### 契約書の権限（4プレーヤー）

| | 管理者 | 受注担当者（PARK窓口・一般） | 所属担当者（他社） | EG |
|---|---|---|---|---|
| 一覧を見る・ダウンロード | ○ | ○ | × | × |
| 足す・ラベルを付ける | × | ○ | × | × |
| 取り消す（印だけ） | × | ○ | × | × |

- 保存先：`Storage::disk('local')`（`storage/app/private`）の `contracts/{契約 id}/`。ファイル名は乱数（元の名前は DB）。公開ディレクトリに置かない。
- 拡張子：pdf・docx・doc・xlsx・xls・jpg・jpeg・png（`mimes` と拡張子の両方で検査）。1ファイル 10MB まで、1回 10 ファイルまで、1契約 50 ファイルまで。
- 配信：権限を確かめてから `download`（`Content-Disposition: attachment`、`X-Content-Type-Options: nosniff`）。取り消したものは 404。
- 記録：`N::audit`（ファイル名だけ。中身は書かない）。

---

## 7. 権限と守り（まとめ）

- PV の画面：ログイン中は答えられない（AC18）。GET は DB を変えない。POST は CSRF・使い切り・期限・`lockForUpdate`。
- PV 用リンクを伏せる：`Notifier::maskForScreen` に `#https?://\S+/p/[0-9a-f]{48}/\S+#` →「（先方用のリンク）」を足す（今の決まりどおり、送らず保存だけの設定では伏せない）。受信メールの本文の画面（`InboundController` の表示）でも同じ正規表現で伏せる（PV が引用して返信したとき）。`pv_replies.body`・`provider_mails.body` には URL を入れない。
- PV の受信メールの抜き出し：URL の見出しは今と同じ「▼ご返事はこちらから」（`ProviderReply::isCutLine` がそこで切る）。
- 担当者・EG の書いた文が PV へ出るとき：`ProviderReply::leaks` で止める。
- PV の書いた文が所属担当者・EG に出るとき：`UpperFlow::scrubForHome`（PV の企業名・担当者の姓名・メールを消す）。
- 外部のサービスに何も渡さない（AI も使わない）。

---

## 8. 作業の順番（park-implementer）

1. マイグレーション（3章）。`down()` で表と列を消す。`php artisan migrate` と `migrate:rollback --step=1` が通ること。
2. `helpers.php`：`appStatus`（pv_*）、`ivResult`（hold）、`ivStyle`（onsite＝対面、either＝どちらでも）、新しい呼び名（段階 `ivStage`、時間帯 `slotPart`、見送り理由 `pvDeclineReason`）。`notice_head` の題を足す。
3. `app/Services/PvLinks.php`：発行（48字、ハッシュ保存、期限）、探す（ハッシュで）、使う（ロックつき）、取り消し、URL を作る、本文に付ける文。
4. `app/Services/UpperFlow.php`：権限（isSource／isHome／canView）、ensureApplication、候補の検査と保存、PV の各返事の記録（T2〜T13）、担当者の操作（answer・send-pv・phone confirm・notify・relay・relink・no-contract・代理記録）、EG の回答、伏せ方（scrubForHome）、人の決め方（受注担当者＝`provider_mails.sent_by` が使えればその人、使えなければ受注 SES の全担当者／所属担当者＝`engineers.staff_user_id`、使えなければ所属企業の全担当者）、メールの文（5章）。お知らせは6章の表のとおり。
5. `Workflow` の小さな直し：`setStatus` に `$notify = true`（伝達のとき以外の PV 経由では false）、`rejected`／`withdrawn` で面談 `canceled`・リンク `revoked`。`updateInterview`・`interviewResult` で段階をそろえる。`makeContract` に `terms`・`settle_low/high`・`pv_price`・`created_by` と管理者のベル（T15）。`refreshEngineerStatus`（won で契約なし）。
6. `ProviderReply::send`：`reply='interested'` のとき `PvLinks` で `reply` リンクを発行し、`mail_outbox` の本文にだけ3択を付ける（`$outbox` を作る前に本文を組む）。
7. `ProviderLinkController` ＋ `layouts/pv.blade.php` ＋ `resources/views/pv/{interview,question,decline,confirm,result,message,done}.blade.php`。候補の行の追加は小さな JS（`public/js` に既存の書き方で。外部のライブラリは足さない）。
8. `UpperFlowController` ＋ `resources/views/upper/show.blade.php`（4-2）。契約書の追加・ダウンロード・取り消し（`ContractFiles` は `UpperFlow` の中か小さな `app/Services/ContractFiles.php`）。
9. EG：`EgController` に回答の画面（4-3）、`eg/interview-answer.blade.php`。`/eg/applications` と `/interviews/{id}` に段階・ボタン・通達の内容。
10. 一覧：`UpperBoard`（自社案件の他社の応募、段階、リンク、pv_replies の問合せ）、`ApplyBoard`（リンクと赤い印）、`Todo`（4-4）、契約の画面（`pipeline/contract.blade.php`：契約内容・契約書の欄、受注担当者の閲覧の権限と EG のイニシャル表示）。`PipelineController::contractRow` の権限に `UpperFlow::isSource` を足す（見るだけ。延長・終了は今のまま管理者）。
11. 伏せ方：`Notifier::maskForScreen`、受信メールの表示。
12. ルート（`routes/web.php`）：4-1 は `role` の外（ログイン不要）。4-2 は `role:admin,ses`、4-3 は `role:eg`。
13. テスト（9章）。
14. マニュアル：`resources/manuals/ses.md`・`ses-steps.md`（上位調整の画面、確認事項への回答、日程を返す、電話で確定、通達、伝達、契約と契約書、リンクの送り直し）、`engineer.md`・`engineer-steps.md`（日程の回答、通達の見方）、`admin.md`・`admin-steps.md`（上位調整を見る、契約書を見る）。PV 向けの説明は PARK のマニュアルに書かない（PV の画面の中の短い説明だけ）。
15. `config/park.php` の版を `v0.44.0`、`README.md`（新しい画面・ルート・表）。
16. （Leo）`01_Rules/ダッシュボードの表示.md` の D009、`04_Manuals` の写し、`90_Histories/History.md`、commit・push・公開版への反映（常時了承の範囲）。

---

## 9. テスト（`tests/Feature`。メールは `log`／`array`、本物の PV へは送らない）

ファイル：`V0440PvLinkTest.php`（PV の画面）、`V0440UpperFlowTest.php`（担当者・EG の流れ）、`V0440UpperBoardTest.php`（一覧の追従）、`V0440ContractFileTest.php`（契約書）。`$this->travelTo()` で日付を動かす。

| AC | 手順 → 確かめること |
|---|---|
| AC01 | 受注担当者で提案メール（interested）を送る → `mail_outbox.body` に `/p/{48字}/interview`・`/question`・`/decline` がある。`provider_mails.body` には無い。`pv_links` に `kind=reply`・`token_hash` が1行、平文のトークンは DB のどこにも無い（`pv_links`）。reply=question／declined の送信ではリンクができない |
| AC02 | 3つの URL を GET（ログインなし）→ 200、それぞれの入力欄。GET の前後で `pv_links`・`pv_replies`・`applications` の行数・`used_at` が変わらない |
| AC03 | interview を POST：候補3つ（日時指定2、大まか1）→ `interview_slots` 3行。候補8つ → エラー。0 → エラー。過去の日付 → エラー。終了≦開始 → エラー。大まかで時間帯も自由記述も空 → エラー |
| AC04 | 形式＝対面で場所が空 → エラー。オンラインで URL 空 → 通る |
| AC05 | 議題が空 → エラー。入れると `interviews.request_note` |
| AC06 | interview の POST → 受注担当者・所属担当者（他社の人の場合）・EG の `app_notifications` に「面談の依頼が来ました：…［AP-］」、`notice_head` が［上位］。EG のお知らせの本文に場所・PV の名前が無い。question・decline の POST → 受注担当者だけ（EG・所属担当者に無い） |
| AC07 | EG でログイン → `/eg/interviews/{id}/answer` で候補1と3に印、候補3に「14時以降」→ `interview_slots.eg_ok`・`eg_note`、`stage=eg_answered`、受注担当者のお知らせ。ほかの EG・担当者が開くと 403。何も選ばず送る → エラー |
| AC08 | 受注担当者で `/applications/{id}/upper` → ［先方へ日程を返す］→ `mail_outbox` に confirm の URL、`stage=sent_pv`。別の応募で［電話で確定した］（日時・相手・メモ）→ `stage=confirmed`、`confirmed_via=phone`、`pv_replies(kind=phone_confirm, counterpart)`、画面の履歴に出る。所属担当者の画面に相手の名前が出ない |
| AC09 | confirm を PV が POST → `scheduled_at`、`stage=confirmed`、受注担当者の画面に「本人へ未通達」（赤）、EG にまだお知らせなし → ［本人に通達する］→ `stage=notified`、EG・所属担当者に「面談が決まりました」、赤い印が消える |
| AC10 | 面談の日の前に result を GET → 「面談の日以降に」。`travelTo(面談の日)` → 4択が出る |
| AC11 | result=OK（開始日・単価・期間）→ `applications.status=won`、`pv_replies(result_ok)` に条件、受注担当者に［受注］のお知らせ、管理者にベル、EG にはまだ無し。案件一覧の受注列が P（自社）／G（他社の画面で） |
| AC12 | 受注担当者で契約を登録（PDF 2つ、ラベル「初回 2027-01〜03」）→ `contracts`（`terms`・`pv_price`）、`contract_files` 2行、ファイルは `storage/app/private/contracts/` にある（`public` に無い）。あとから1つ足す → 3行。`.exe` → エラー。11MB → エラー。管理者はダウンロードできる、所属担当者（他社）・EG は 403 |
| AC13 | result=見送り → `relay_needed=1`、応募はまだ `rejected` でない、EG の画面に見送りが出ない → ［本人に伝える］（文を直す）→ `rejected`、EG・所属担当者に「今回は見送りとなりました」［失注］、`relayed_at`。面談前の decline も同じ |
| AC14 | result=次回 → 控えメールに新しい3択の URL、受付の画面に次の候補のボタン、その URL で interview を出すと `round=2` の面談。result=問合せ → 担当者の答えのメールに結果の URL（R1）。面談前の question → 答えのメールに3択 |
| AC15 | 上の流れの各段で：SES の案件一覧の上位・受注、管理者の案件一覧、`/ses/upper`（他社の人もイニシャルで出る。氏名が HTML に無い）、`/ses/applications`、`/eg/applications` の段階が変わる。見送り（伝達後）は「見送」列に入らない |
| AC16 | PV の POST ごとに PV あての `pv-ack` が1通。担当者・EG の自分の操作は控えのベルだけで、自分あてのメールが無い |
| AC17 | 同じリンクで2回 POST → 2回目は使用済みの画面、記録は1つ。期限を過ぎて GET/POST → 期限切れの画面。送り直すと前のリンクは「置き換わりました」。トークンの形が違う → 404 |
| AC18 | 管理者・PARK窓口担当者・一般担当者・EG のそれぞれでログインして PV の URL を GET・POST → 回答の画面ではなく「ログインしたままでは…」、記録なし。送信できる設定（`mail.default=smtp` に切り替え）で管理者の送信箱を開く → `/p/` の URL が「（先方用のリンク）」 |
| AC19 | PV の画面の HTML に「PARK」・ナビ・`/ses`・`/admin` へのリンクが無く、受注 SES の企業名がある。EG の氏名・メール・電話・所属企業名・EG-・CA- が無く、イニシャルがある。PV あてメールの件名に [PARK] が無い。担当者の答えに EG の氏名を入れると送信が止まる |
| AC20 | question の POST → 受注担当者の画面に［答える］の欄と［エンジニアに確かめる］（今のやり取りの画面へ）→ 答えを送る → `pv-answer` に答えと3択、`pv_replies(staff_answer)` |
| AC21 | 応募が無い状態で interview の POST → `applications` が1行（`AP-`、`status=interview`、出来事 applied・submitted・doc_passed・interview）。手で面談依頼を作ってある応募に interview → 新しい回を作らず候補が入れ替わる。手で `rejected` にした応募のリンク → 「手続きが終わっています」 |

ほかに：0件（PV の返事が無い案件）の画面が壊れない、兼任の管理者が担当者の立場でだけ操作できる、退会・停止中の EG でも PV の返事は記録され EG にお知らせが行かない。

---

## 10. TEZZO の了承が要ること（実装者はしない）

- 本物の PV のアドレスへのメール送信は、担当者がアプリで行う操作。テスト・確認で本物の PV へ送らない（見本データの `@park.example` だけ）。
- データの削除はしない（契約書の取り消しは印だけ。マイグレーションの `down()` はロールバック用）。
- 公開版への反映は常時了承の範囲（コード・migrate・キャッシュ）。`.env` は変えない。

## 11. 心配な点（完了報告にも書く）

- PV に見える URL に `/park/` が入る（`https://www.jona.jp/park/p/…`）。差出人のアドレスも今の PARK のもの。「PARK の名前を出さない」を完全にするには別の URL（サブドメインなど）が要り、サーバーの設定変更＝TEZZO の了承が要る。v0.44.0 では変えない。
- `mail_outbox` には URL が平文で残る（届けるための記録。今の EG の返事のリンクと同じ）。`pv_links` 側はハッシュ。
- リンクを開いた人が PV 本人かは確かめられない（転送されれば別の人も答えられる）。使い切りと期限で抑える。
- R2（OK で `won`）で、案件が一覧の「終了」に移り、受注 P／G がすぐ出る。契約の登録漏れは「やること」で出す。
- R3（伝えるまで `rejected` にしない）で、担当者が伝え忘れると応募が進行中のまま残る。「やること」と上位調整一覧の赤い印で出す。
- 他社のエンジニアの契約は、請求が所属企業（`contracts.ses_id`）のまま。受注 SES が登録しても請求先は変わらない（今の決まりのまま。変えるなら別の版）。
- 上位の数は今の実装どおり「人ごとに1」（2次面談で増えない）。ルールの「来るたびに1つ増える」と字句が違う（今のまま）。
