# PLAN v0.47.0 先方の画面のデザイン／面談の依頼からの流れ（担当者の同席 → 本人に相談）／上位調整の画面の作り直し

- 作成：2026-12-11（park-planner。前提は TEZZO の依頼と Leo の方針 1〜6）
- 今の版：v0.46.1。上位調整の仕様は `PLAN-v0440.md`（v0.45.1 で「先方とのやり取りは担当企業＝エンジニアの企業の担当者だけ」に変わった。`UpperFlow::isHandler`）。この版でもその権限は変えない。
- 先に読むルール：`41_Park-Project/01_Rules/グループの見え方.md`（受注企業は振った先の応募を何も知らない → この版で増やす画面・お知らせも、担当企業の中だけ）、`01_Rules/ダッシュボードの表示.md`（ベル・進捗の数え方は変えない）。マッチングのルールには触れない（検索・必須・尚可は変えない）。
- 呼び方：「担当者」＝担当企業の担当者（PARK窓口担当者・一般担当者のどちらも。`UpperFlow::staffFor`）。「本人」＝エンジニア。「先方」＝プロバイダー（PV）。

## TEZZO の依頼（言葉のまま）

> PVの応募メールへの応答（面談時間設定）画面がチープすぎる。管理者・SES・EGに準ずるようなデザインにして欲しい。
> PVからの面談依頼が来てからの遷移が分かりづらいのでここはもう一度整理して画面を作り直して欲しい。
> SES画面の上にあるTAB「上位調整の一覧」「返信メール」のTABは何を意味しているのかが分からないのでこれはやめて分かりやすい方法にする。
> 面談に際して、担当者の同席が必要な場合、不要な場合がある。それをまず担当者が判断し、EGとコンセンサスを取る。なので、PV⇒担当者⇒EGという流れになる。ただ、PVが面談要請した時点でEGにはわかるようにしたい。

---

## 1. 受け入れ条件（削らない）

| No | 条件 | 元 |
|---|---|---|
| AC01 | 先方の画面（`layouts/pv` と `pv/*` の全部：interview・reoffer・question・decline・confirm・result・done・message）が PARK 本体と同じ見た目（`park.css`、ロゴ付きヘッダー、題の行、hero の帯、カード、ボタン、同じフォント・配色） | 依頼1・Leo1 |
| AC02 | 先方の画面にメニュー・ログイン者の情報・PARK の中へのリンク（`/ses`・`/admin`・`/manual`・`/login`・ロゴのリンクなど）を出さない。出す情報は今より増やさない（企業名・担当者名・件名・お問い合わせ番号・イニシャル・回数。例外は AC12 の同席の一文） | Leo1 |
| AC03 | 候補日の入力は、指定の仕方（日時を指定／大まかに指定）に応じて要る欄だけ出す（日時＝日付・開始・終了、大まか＝日付・時間帯・自由記述）。JS が無くても出し分けと送信ができる | Leo1 |
| AC04 | 先方の画面がスマホ幅（375px）でも横にはみ出さず、入力・送信できる | Leo1 |
| AC05 | 面談の段階に `eg_asked`（本人の回答待ち）を足し、流れを `pv_offered（担当者の確認待ち）→ eg_asked → eg_answered → sent_pv → confirmed → notified → done` にする | 依頼4・Leo2 |
| AC06 | 先方が面談を依頼した時点で、担当者には「やること」とお知らせ、本人にはベル＋メールで「面談の依頼が来ました。担当者が確認しています（回答はまだ不要です）」。本人は候補・形式・議題を見られる（場所・URL・先方の名前は今までどおり出さない）。この段階では本人は回答できない | 依頼4・Leo2 |
| AC07 | 担当者が「同席する／同席しない」を選ぶ。同席するときは自分が出られる候補に印を付け、印の付いた候補だけを本人に聞く。本人へのひとことを添えて［本人に相談する］で `eg_asked` になり、本人にベル＋メール | 依頼4・Leo2 |
| AC08 | 本人は、同席の有無と担当者のひとことを見て、参加できる候補・別案・ひとこと（同席についての意見もここ）を回答する（`eg_answered`）。担当者が先方へ送るまで直せる | 依頼4・Leo2 |
| AC09 | 担当者は `eg_asked`／`eg_answered` のあと、同席を変えて本人に相談し直せる（`eg_asked` に戻り、本人にもう一度知らせる） | Leo2 |
| AC10 | 担当者が先方へ日程を送る（今の `send-pv`）。同席するときは、先方への文に「当日は担当者も同席いたします」を入れる | Leo2 |
| AC11 | 先方が候補を出し直したら `pv_offered` に戻る。同席の選択は前の値を初期値にする（担当者の印・本人の回答は新しい候補では空） | Leo2 |
| AC12 | 担当者が電話で聞いた本人の回答の代理記録と、電話で日時を確定する操作は残す | Leo2 |
| AC13 | 反映前から `pv_offered`／`eg_answered` の行が、そのまま先へ進められる（`pv_offered` は担当者の［本人に相談する］から、`eg_answered` は［先方へ日程を送る］から）。`interviews.stage` の型を確かめ、新しい列はマイグレーションで足す | Leo2 |
| AC14 | 担当者の応募ごとの画面（`/applications/{id}/upper`）の上に段階の帯（いまどこか・番はだれか：担当者／本人／先方）、その下に「いまやること」を1つだけ大きなカードで出す | 依頼2・Leo3 |
| AC15 | それ以外（面談の内容、先方とのやり取り、届いたメール、代理記録、先方用のリンク、この応募の情報）は下にまとめ、たまに使う操作は折りたたむ | Leo3 |
| AC16 | 本人の画面（`/eg/interviews/{id}/answer` と `/eg/applications`）にも同じ段階の帯と「いまの番」を出す | Leo4 |
| AC17 | SES と管理者の「上位調整」タブの下の段（「上位調整一覧」「返信メール」／「上位調整一覧」「受信メール」）をやめる。「上位調整」を押すと1画面で、上に「あなたの番」（次にやることがある応募を1件1行・やること・ボタン1つ）、下に今の一覧 | 依頼3・Leo5 |
| AC18 | 応募に結び付く受信メールは、その応募の上位調整の画面から読める。結び付かないものは、上位調整の画面に「届いたメール（未読N件）」の区画とリンクで出す。`/inbound`・`/inbound/{id}`・`/admin/inbound` などの URL は残す | Leo5 |
| AC19 | 上部の「プロバイダーからメールが届きました」の帯は今までどおり出し、押した先から上位調整の画面へたどれる | Leo5 |
| AC20 | ダッシュボード・ベルの数え方は変えない。`eg_asked` が増えても、ラベル・色・やること・ベルの［段階］に漏れが無い | Leo6 |
| AC21 | マニュアル（`resources/manuals`）と README の該当箇所を直す。`config/park.php` の版は `v0.47.0` | Leo6 |
| AC22 | 名前を出すところは ID とセット（AP-・CA-・EG-・SE-・CH-・PV-）。先方の画面は今の決まり（ID を出さず、イニシャル）のまま | 決まり |

### 仮定（Leo の方針にない細部。推奨で決めた）

- **R1** 同席の値は面談の回（`interviews`）に持つ。先方が候補を出し直しても消さない（AC11 の「前の値を初期値」）。
- **R2** 本人の回答の代理記録は `eg_asked`／`eg_answered` のときだけ。`pv_offered` のときは、まず［本人に相談する］を押す（同席の判断を飛ばさないため）。電話で日時を確定する操作は `pv_offered`／`eg_asked`／`eg_answered`／`sent_pv` で使える（今の3段階に `eg_asked` を足す）。
- **R3** 同席するのに出られる候補が1つも無いときは、送れない（「同席しない」にするか、先方に出し直しを頼む＝代理記録の［面談を予定したい］で候補を入れ直す）。
- **R4** 同席の一文は、先方への `pv-schedule`（AC10）に加えて `pv-confirmed`（確定の控え）と、本人への通達（「面談が決まりました」）にも入れる。先方の確定の画面（confirm）にも同じ一文を出す（メールと同じ内容なので、情報は増えない）。
- **R5** 同席の値が空（反映前の行）は「同席しない」と同じに扱う。画面には「未選択」と出す。
- **R6** 管理者は見るだけ。管理者の「上位調整」の上の区画は「担当者の番」（全社。企業の ID と名前つき。ボタンは［開く］だけ）。
- **R7** 先方の画面のフォントは本体と同じ（`M PLUS Rounded 1c`。本体と同じ Google Fonts の読み込み。新しいライブラリではない）。`Referrer-Policy: no-referrer` は今のままなので、URL のトークンは外へ出ない。
- **R8** 本人の「あなたの番」は、`eg_asked`（日程を回答する）と、通達済みの面談（Q&A を見る）だけ。

---

## 2. 段階と番

### 2-1. 面談の段階（`interviews.stage`）

型は今のまま `string(12)`（`2026_12_09_000001_upper_flow.php`）。`eg_asked` は 8 字なので入る。型は変えない。

| 段階 | ラベル（`ivStage`） | 色（`PARK_TONE`） | 番 | 次へ進む操作 → 次の段階 |
|---|---|---|---|---|
| `pv_offered` | 担当者の確認待ち（今は「日程の回答待ち」） | warn | 担当者 | 担当者［本人に相談する］→ `eg_asked`／電話で確定 → `confirmed` |
| `eg_asked`（新） | 本人の回答待ち | warn | 本人 | 本人が回答／担当者が代理 → `eg_answered`／担当者が相談し直す → `eg_asked`／電話で確定 → `confirmed` |
| `eg_answered` | 先方へ未送付（今のまま） | warn | 担当者 | ［先方へ日程を送る］→ `sent_pv`／相談し直す → `eg_asked`／電話で確定 → `confirmed` |
| `sent_pv` | 先方の確定待ち | info | 先方 | 先方が確定 → `confirmed`／出し直し → `pv_offered`／電話で確定 → `confirmed` |
| `confirmed` | 決定（本人へ未通達） | warn | 担当者 | ［本人に通達する］→ `notified` |
| `notified` | 決定 | ok | 先方（面談・結果待ち） | 先方の結果／代理記録 → `done` |
| `done`／`canceled` | 今のまま | | 下の 2-2 | |

- `UpperFlow::OPEN_STAGES` に `eg_asked` を足す（`closeFlow`・`recordDecline`・`flags` が漏れなく閉じる・数える）。
- `maskInterview`（本人に見せる行）：`eg_asked` はそのまま見せる（場所・URL・日時は今までどおり通達まで伏せる）。

### 2-2. 段階の帯（担当者・本人・管理者で共通の部品）

新しい関数 `UpperFlow::progress(object $app, ?object $iv, Collection $replies, Collection $pending, bool $forEg): array` → `['steps' => [...7つ], 'at' => 今の番号, 'turn' => '担当者'|'本人'|'先方'|null, 'say' => 一行の説明]`。部品 `resources/views/partials/upper-steps.blade.php`。

帯の7つ：①面談の依頼 ②担当者の確認（同席） ③本人の回答 ④先方へ日程を送付 ⑤先方の確定 ⑥本人へ通達 ⑦面談・結果。

番の決め方（上から先に当たったもの）：
1. 応募が `rejected`／`withdrawn`、または契約あり → 番なし（「終わりました」／「契約しました」）。
2. 先方の確認事項に未回答（`openQuestion`）→ 担当者。
3. 本人へ未伝達（`pendingRelay`）→ 担当者。
4. 面談の段階で上の表の「番」。
5. 合格で契約がまだ（`FLAG_CONTRACT`）→ 担当者。
6. 面談が無く先方の返事も無い → 先方（返事待ち）。

本人の帯（`$forEg`）は、本人に見せる段階（`viewInterview` のあと）で決める。通達の前の `confirmed` は今までどおり `sent_pv` に見え、番は「先方」。未伝達の結果も出さない（番は「担当者」と出さず「先方」のまま）。

---

## 3. DB（足すだけ。`down()` で戻せる）

マイグレーション `database/migrations/2026_12_11_000001_upper_attend.php`

- `interviews` に足す：`staff_attend` tinyint null（1＝同席する、0＝同席しない、空＝未選択）、`staff_note` text null（担当者から本人へのひとこと）、`asked_at` datetime null、`asked_by` unsignedBigInteger null。
- `interview_slots` に足す：`staff_ok` tinyint null（1＝担当者が出られる。同席しないときは空）。
- `stage` の型は変えない（2-1）。データの書き換えもしない（AC13・R5）。

---

## 4. 処理（`app/Services/UpperFlow.php` ほか）

### 4-1. 先方が面談を依頼（T2）・出し直し（T8c）を直す：`recordInterview`

- 段階は今のまま `pv_offered`。`asked_at`・`asked_by`・`staff_note` は空に戻す。`staff_attend` は消さない（R1）。
- 担当者（`staffFor`）へ：題は今のまま「面談の依頼が来ました：{案件}（N次）［AP-］」（出し直しは「面談の候補が出し直されました」）。本文の最後に「同席するかを決めて、本人に相談してください。」
- 本人へ（ベル＋メール）：題は今のまま。本文は候補・形式・議題（先方の名前を消したもの）と「担当者が確認しています。回答はまだ不要です。担当者から相談が届いたら、ご都合を回答してください。」。リンクは今の `/eg/interviews/{id}/answer`（見るだけの画面になる）。今の「ご都合を回答してください。」は消す。

### 4-2. 新：担当者が本人に相談する（T2b）`UpperFlow::ask($u, object $app, object $iv, array $in): array`

- 使える段階：`pv_offered`・`eg_asked`・`eg_answered`（それ以外は「いまは本人に相談できません。」）。応募が `rejected`／`withdrawn` なら不可。
- 入力：`attend`（`1`／`0` 必須。無ければ「同席するかを選んでください。」）、`staff_ok[]`（先方の候補の id。`source='pv'`・`superseded_at` 空のものだけ受ける）、`note`（本人へのひとこと 1000 字、任意）。
- 検査：`attend=1` で `staff_ok` が0件 →「同席するときは、出られる候補に1つ以上印を付けてください。どれも出られないときは「同席しない」にするか、先方に候補の出し直しを頼んでください。」（R3）。
- 記録（`run` の中）：面談の行を `lockForUpdate` → 段階が上の3つのままか確かめ直す（二重押し対策）→ `stage='eg_asked'`、`staff_attend`、`staff_note`、`asked_at`、`asked_by`、`eg_answered_at=null`。先方の候補の `staff_ok` を入れ直す（同席しないときは全部空）。**聞かない候補**（同席するのに印が無い候補）の `eg_ok`・`eg_note` は空にする。聞く候補の前の `eg_ok`・`eg_note` は残す（相談し直しの初期値）。
- お知らせ：本人へベル＋メール「担当者から面談の日程の相談が届きました：{案件}（N次）［AP-］」（相談し直しのときも同じ題。本文の先頭に「相談し直しです。」）。本文は同席の有無（「担当者も同席します」／「担当者は同席しません」）、担当者のひとこと（`scrubForHome`）、聞く候補の一覧、リンク `/eg/interviews/{id}/answer`。担当者は自分あての控え（ベルだけ）「本人に面談の日程を相談しました：…［AP-］」。
- `W::addEvent($app->id, 'interview', "{$round}次面談の日程を本人に相談しました", $u)`、`N::audit($u->id, 'upper-ask', 応募コード)`。

### 4-3. 本人の回答（T6）`egAnswer` を直す

- 使える段階を `['eg_asked', 'eg_answered']` にする（`pv_offered` は「担当者が確認しています。相談が届いてから回答してください。」で止める）。代理（`$proxy`）も同じ（R2）。
- 聞く候補＝`source='pv'` かつ（`staff_attend=1` なら `staff_ok=1` のものだけ、それ以外は全部）。`ok[]`・`note[]` はこの候補だけ受ける。聞かない候補の `eg_ok`・`eg_note` は触らない（空のまま）。
- それ以外（別案・ひとこと・検査・お知らせ）は今のまま。

### 4-4. 先方へ日程を送る（T7）`sendPv`

- `staff_attend=1` なら、本文の「参加できる候補」のあとに「当日は担当者も同席いたします。」を入れる（AC10）。
- `selectable()` は今のまま（`eg_ok=1` の先方の候補＋別案＋担当者の候補）。聞かなかった候補は `eg_ok` が空なので入らない。

### 4-5. そのほかの直し

- `recordConfirm`・`confirmedMail`・`phoneConfirm`（`send_mail`）：`staff_attend=1` なら `pv-confirmed` の本文に「当日は担当者も同席いたします。」（R4）。`phoneConfirm` の使える段階に `eg_asked` を足す。
- `notifyEg`：`staff_attend=1` なら本人への本文に「担当者も同席します。」。
- `flags()`：`FLAG_ASK = '面談の依頼あり・本人へ未相談'` を足し、段階に `pv_offered` があれば出す。`FLAG_NOLINK` を出さない段階に `eg_asked` を足す（`pv_offered`・`eg_asked`・`eg_answered`）。
- `todos()`：今の「エンジニアの日程の回答待ち」（`pv_offered` のとき）を、`eg_asked` のときに変える（`$offered` の条件を `eg_asked` に）。`pv_offered` は `FLAG_ASK` で「やること」に出る。
- `currentKind()`：変えない（`pv_offered`・`eg_asked`・`eg_answered` は default の `reply`）。画面の［リンクを送り直す］の注意文（`relinkWarn`）の段階に `eg_asked` を足す。
- 新：`UpperFlow::askedSlots(object $iv): Collection`（4-3 の聞く候補。本人の画面・代理の画面・担当者の画面で使う）。
- 新：`UpperFlow::turns(?int $sesId): array`（「あなたの番」。5章）。`todos()` と同じ応募の集め方で、応募1件につき1行：`['app' => AP-, 'case' => CA-＋案件名, 'eg' => EG-＋氏名, 'ses' => 管理者のときだけ SE-＋企業名, 'do' => やること, 'btn' => ボタンの文, 'url' => '/applications/{id}/upper']`。やることは `progress()` の番が「担当者」のものだけ、次の順で1つ：確認事項に答える／結果を本人に伝える／本人に相談する（同席を決める）／先方へ日程を送る／本人に通達する／契約を登録する／先方へリンクを送り直す（期限切れ・未送付）。
- `Todo::eg`：`pv_offered` の「面談の日程の回答」をやめ、`eg_asked` で「面談の日程の回答「…」／担当者からの相談を見て、ご都合を回答する」。`pv_offered` は出さない（回答不要）。
- `helpers.php`：`ivStage`（2-1 の表）、`PARK_TONE['eg_asked']='warn'`、`notice_head` の［上位］に `担当者から面談の日程の相談が届きました`・`本人に面談の日程を相談しました` を足す（663〜664 行の並び）。
- `Workflow`：`updateInterview`・`interviewResult` の段階のそろえ方は今のまま（`eg_asked` でも「空でなければ notified／done」で正しい）。

### 4-6. 先方の確定の入力を JS なしでも楽に（confirm）

`validate('confirm')`：選んだ候補が日時指定（`kind='exact'`）で、`date`・`from` が空なら、候補の日付・開始・終了を使う（JS が無くても、候補を選ぶだけで送れる）。大まかな候補を選んで日付・開始が空なら、今までどおりエラー。

---

## 5. 画面

### 5-1. 先方の画面（`layouts/pv.blade.php` を作り直し、`pv/*` 全部をこの枠に）

枠（AC01・AC02・AC04）：
- `<head>`：今の `noindex`・`referrer`・`viewport` のまま。本体と同じフォントの読み込みと `park.css?v=…`。`<title>` は今のまま（`{企業名} | PARK`）。
- `<body class="pv theme-guest">`（本体の緑の配色）。
- ヘッダー（`header.top pv-head`）：左にロゴ（`img/dome.png` と「PARK」「SES とエンジニアが集う庭」。**リンクにしない**＝`<span class="logo">`）、右に「{企業名}」「担当：{担当者名}」。ベル・タブ・使い方・ログアウト・検索の欄は出さない。
- 題の行（`.ttl`）：`<h1>` に画面の名前（`ProviderLinkController::TITLES`。受付の画面は「承りました」、文だけの画面は「ご案内」）。［戻る］は出さない。
- hero の帯（`.role-hero.slim`）：件名（案件名）。件名が無い画面（404・ログイン中）は出さない。
- カード「ご案内の内容」（`x-card` は使わず、同じ class の `<section class="card">`。部品がログインを前提にしていないかは実装で確かめる）：件名・お問い合わせ番号・対象の方（イニシャル）・面談（N回目）。今と同じ4つだけ。
- エラーは `.flash.bad`。フッターは「PARK」の印と版だけ（相談先のメール・リンクは出さない）。
- `pv.js` は今の場所のまま読む（無くても動く）。

各画面の入力（欄の名前は今のまま。サーバーの検査も今のまま）：
- **interview／reoffer**：カード「面談の候補」→ 候補の行（5-4）を初めに3行、残り4行は `<details><summary>候補をさらに足す（7つまで）</summary>` の中（JS 不要）。カード「面談の形式」→ 所要時間、形式（ラジオ：オンライン／対面／どちらでも）、場所、オンラインの方法・URL。形式のラジオと2つの欄を同じ `fieldset` の兄弟に置き、CSS だけで「オンライン → URL だけ」「対面 → 場所だけ」「どちらでも・未選択 → 両方」を出し分ける。カード「議題・連絡事項」。送信ボタン（`.btn` の大きいもの）と「ご回答は1回だけです」。
- **question／decline**：カード1つ。今の欄のまま。
- **confirm**：候補はラジオのカード状の一覧（日時・本人の時刻の希望・［こちらからの候補］）。`staff_attend=1` なら一覧の上に「当日は担当者も同席いたします。」（R4）。日付・開始・終了の欄は「候補が日時指定なら空のままで構いません」（4-6）。形式・場所・URL は interview と同じ出し分け。下の「候補を出し直す」「今回は見合わせる」はボタン（`.btn.ghost.small`）の並び。
- **result**：4択のラジオと4つの `fieldset` を兄弟に置き、CSS だけで選んだ結果の欄だけ出す（JS の `data-result` の切り替えは消してよい）。未選択のときは4つとも出さない。
- **done**：「承りました。{企業名}の担当者から追ってご連絡いたします。」と送った内容（`dl.dl`）、次の候補のボタン（今のまま）。
- **message**：文1つと、ログイン中なら［ログアウト］（今のまま）。

スマホ（AC04）：`max-width: 560px` で、候補の行の欄を1列、ヘッダーの企業名をロゴの下へ、ボタンは幅いっぱい。

### 5-2. 候補の行（`partials/slot-rows.blade.php` を作り直し。先方・本人の別案・担当者の追加・代理記録で共用）

- 引数：`$name`、`$count`、`$open`（初めから出す行の数。既定は `$count`）、`$label`。`$open` より後の行は `<details>` の中。
- 1行（`fieldset.slot-row`）：
  - 指定の仕方＝ラジオ2つ（`{name}[i][kind]` の `exact`／`rough`。既定 `exact`、`old()` を引き継ぐ）。見た目はつながったボタン（`.seg`）。
  - その兄弟に `div.slot-exact`（日付・開始・終了）と `div.slot-rough`（日付・時間帯・自由記述）。CSS：`.slot-row input[value=rough]:checked ~ .slot-exact { display:none }`、`.slot-row input[value=exact]:checked ~ .slot-rough { display:none }`。
  - 日付の欄は2つの `div` にそれぞれ置き、名前を `{name}[i][date]` と `{name}[i][date_r]` に分ける。`UpperFlow::parseSlots` で、`kind='rough'` なら `date_r`（空なら `date`）、`exact` なら `date`（空なら `date_r`）を日付にする（隠れた欄の値で上書きされないように）。
- `pv.js` の「4行目からたたむ」処理は消す（`details` に置き換え）。「候補を選ぶと日付を入れる」は残す。

### 5-3. 担当者の応募ごとの画面（`upper/show.blade.php` を作り直し。`UpperFlowController::show` に `progress`・`askedSlots`・届いたメールを足す）

上から（AC14・AC15）：
1. 題の行・帯：今のまま（`id_title(AP-, id_title(CA-, 案件名))`、帯「上位調整　…」）。
2. **段階の帯**（`partials/upper-steps`）：7つの段の丸と線、今の段を強調、済んだ段は薄く。右に「いまの番：担当者／本人／先方」の札。下に1行で エンジニア（`<x-code>`＋氏名）・先方（管理者と担当者：`<x-code :v="PV-">`＋名前）。
3. **いまやること**（大きなカード `x-card class="now-card"`。1つだけ）。担当者（`isHandler`）のときは入力とボタン、管理者は同じ見出しと説明だけ（「担当者の番です」。ボタンなし）：

| 優先 | いつ | カードの見出し | 中身（主ボタン） |
|---|---|---|---|
| 1 | 先方の確認事項に未回答 | 先方の確認事項に答える | 確認事項の本文、回答の欄、［先方へ回答を送る］、［エンジニアに確かめる］（今のまま） |
| 2 | 本人へ未伝達がある | 結果を本人に伝える | いちばん古い未伝達1件の文の欄と［本人に伝える］。ほかにもあれば「ほかに N 件」 |
| 3 | `pv_offered` | 同席を決めて、本人に相談する | 先方の候補の一覧（各行に「出られる」の印）、形式・議題・連絡事項、ラジオ「同席する／同席しない」（初期値は `staff_attend`）、本人へのひとこと、［本人に相談する］。印の列は「同席するときだけ」と書き、CSS で「同席しない」のときは薄くする |
| 4 | `eg_answered` | 先方へ日程を送る | 本人の回答（候補ごとの ○×・時刻の希望・別案・ひとこと）、同席の有無、担当者から候補を足す（折りたたみ）、先方へのひとこと、［先方へ日程を送る］ |
| 5 | `confirmed` | 本人に通達する | 決まった日時・形式・場所・URL、ひとこと、［面談の日時を本人に知らせる］ |
| 6 | 合格で契約がまだ | 契約を登録する | 今の契約の欄（R はそのまま）。［契約に至らなかった］は折りたたみ |
| 7 | リンクの期限切れ・未送付 | 先方へリンクを送り直す | ［リンクを送り直す］ |
| 8 | `eg_asked` | 本人の回答待ち | 相談した内容（同席・ひとこと・聞いた候補・送った日時）。主ボタンなし |
| 9 | `sent_pv` | 先方の確定待ち | 送った候補と日時 |
| 10 | `notified` | 面談・先方の結果待ち | 面談の日時。面談の日を過ぎたら「先方の結果がまだです。電話で聞いたら、下の［先方の返事を代わりに記録する］から記録してください」 |
| 11 | 面談も返事も無い | 先方の返事待ち | 提案を送った日 |
| 12 | 終わった応募 | この応募は終わっています | 状態のバッジ |

   カードの下に、その段階で使える「たまに使う操作」を `<details>` で並べる：
   - `eg_asked`・`eg_answered`：「同席を変えて本人に相談し直す」（3 と同じ入力。初期値は今の値）、「本人の回答を代わりに記録する（電話など）」（`partials/eg-answer-form`。聞く候補だけ）。
   - `pv_offered`・`eg_asked`・`eg_answered`・`sent_pv`：「電話などで日時が決まった」（今のフォーム）。
4. その下（いつも、ほとんど折りたたみ）：
   - カード「面談の内容（N回目）」：候補の表（候補／出した人／担当者の印／本人の回答）、日時・所要時間・形式・場所・URL・議題・連絡事項・同席・担当者のひとこと・本人のひとこと、［面談の画面（Q&A）］。
   - カード「先方とのやり取り」：今のタイムライン（`staff_ask`＝「本人に相談」も出す。下の注）。
   - カード「届いたメール」（5-6）。
   - `<details>`「先方の返事を代わりに記録する（電話など）」：今の4つのフォーム（面談を予定したい・見合わせる・確認事項・面談の結果）。
   - `<details>`「先方用のリンク」：今の表と［リンクを送り直す］（7 で出していれば重ねない）。
   - カード「この応募」：今の dl（応募 ID・案件・エンジニア・受注企業・担当企業・担当者・プロバイダー・状態）。
   - ［上位調整に戻る］（行き先は今のまま）。
- 注：相談の記録は `pv_replies` に足さない（先方とのやり取りではないため）。タイムラインには `application_events` の「…本人に相談しました」を出さず、カード「面談の内容」に送った日時（`asked_at`）と相談した人（`asked_by` の `<x-code>`＋氏名）を出す。
- 新しいルート：`POST /interviews/{id}/upper/ask`（`UpperFlowController::ask`。`isHandler` でなければ 403、`throttle:20,1`）。

### 5-4. 本人の画面

- `/eg/interviews/{id}/answer`（`EgController::answerForm` に `progress`・`askedSlots`・同席を渡す）：
  - 上に段階の帯（本人の見え方）と「いまの番」。
  - `pv_offered`：カード「面談の依頼が来ました」＝「担当者が確認しています。回答はまだ不要です。担当者から相談が届いたら、ここで回答します。」と、候補の一覧（見るだけ）・形式・議題。
  - `eg_asked`：カード「担当者からの相談」＝同席（「担当者も同席します」／「担当者は同席しません」）、担当者のひとこと、相談の日時。その下にカード「ご都合の回答」＝聞かれた候補だけの回答フォーム。ひとことの欄の説明に「同席についてのご意見もここに」。
  - `eg_answered`：同じ2枚と「回答を受け付けています。担当者が先方へ送るまでは、直して送り直せます。」。
  - それ以外：今の「いまの状況」。
  - `open`（回答できるか）の条件を `['eg_asked', 'eg_answered']` に。
- `/eg/applications`（`partials/eg-upper-sheet`・`UpperBoard::forEngineer`）：
  - 表の上に「あなたの番」（R8。1件1行：AP-・CA-＋案件名・やること・ボタン1つ。無ければ「いま、あなたの番の応募はありません。」）。
  - 各応募の状態の欄に、段階のバッジと「いまの番：担当者／本人／先方」。ボタン：`eg_asked`＝［日程を回答する］、`eg_answered`＝［回答を直す］、`pv_offered`＝［依頼の内容を見る］（ghost）。`forEngineer` の `answer_id` は `pv_offered`・`eg_asked`・`eg_answered` で入れ、`$a->turn` を足す。
- 同じボタンの出し分けを `eg/home.blade.php`（面談の予定）と `pipeline/application.blade.php`（本人のとき）にも入れる（`pv_offered` の［日程を回答する］を［依頼の内容を見る］に、`eg_asked` に［日程を回答する］）。

### 5-5. 「上位調整」タブを1画面に（AC17）

- `layouts/app.blade.php` の `$nav`：
  - SES：`['上位調整', [['/ses/upper', '上位調整']]]`（返信メールを外す）。
  - 管理者：`['上位調整', [['/admin/upper', '上位調整']]]`（受信メールを外す）。
  - 下の段は画面が1つなので出なくなる（今の `count(...) > 1` のまま）。
  - 選択中：`/inbound…`・`/provider-mails…` は SES なら `/ses/upper`、管理者は `/admin/upper`。`/admin/inbound…` も `/admin/upper`（今の 61・68 行を置き換え）。
- `ses/upper.blade.php`（題は今のまま「上位調整一覧」。帯もそのまま）：
  1. カード「あなたの番（N件）」：`UpperFlow::turns($u->ses_id)` を表（`<table class="my-turn">`。`case-board`・`upper-board`・`data-eg` は使わない＝今のテストの取り出し方とぶつからない）で。列：応募（`<x-code>` AP-）／エンジニア（`<x-code>` EG-＋氏名）／案件（`<x-code>` CA-＋案件名）／やること／［ボタン］。0件は「いま、あなたの番の応募はありません。」。
  2. 区画「届いたメール」（5-6）：「応募に結び付かない届いたメール（未読 N 件）」と［届いたメールを見る］（`/inbound`）。0件でも区画とリンクは出す。
  3. 見出し「すべての応募」の下に今の表（`partials/upper-sheet`）とページ送り・件数・表の見方。
  - 表の見方の古い文（「貴社が受注した案件では、グループの企業のエンジニアもイニシャルで出ます…」）は v0.45.1 の決まりと違うので、「貴社のエンジニアの応募だけが出ます（ほかの企業に振った案件の応募は出ません）」に直す。
- `admin/upper.blade.php`：上に「担当者の番（N件）」（`UpperFlow::turns(null)`。企業の列 `<x-code>` SE-＋名前、ボタンは［開く］。企業の選び（`?ses=`）があればその企業だけ）。区画「どの案内メールへの返信か分からない受信メール（N件）」と［受信メールを見る］（`/admin/inbound`。数は `Inbound::unlinkedCount()`）。その下に今の表。
- `/inbound`（`inbound/index`）：題を「届いたメール」にし、先頭に［上位調整に戻る］（`/ses/upper`）。帯は今のまま「上位調整情報」。`/admin/inbound` は題「受信メール」のまま、先頭に［上位調整に戻る］（`/admin/upper`）。
- 上部の帯「プロバイダーからメールが届きました」（`layouts/app` 153〜157 行）：文・数え方は今のまま。行き先も今のまま（1件＝`/inbound/{id}`、複数＝`/inbound`）。`inbound/show` に、その受信メールの案件・エンジニアの応募があり担当者が開ける（`isHandler`）とき、［この応募の上位調整を開く］（`/applications/{id}/upper`）を出す（AC19）。

### 5-6. 届いたメールの出し分け（AC18）

- 「応募に結び付く」＝受信メールに `case_id` と `engineer_id` があり、その組の応募（`applications`）がある。
- 担当者の応募ごとの画面のカード「届いたメール」：`Inbound::query($u)->where('i.case_id', 案件)->where('i.engineer_id', エンジニア)`（管理者も自分の権限の `query`）。受け取った日時・差出人（`Inbound::masked`）・件名・未読の札・［開く］（`/inbound/{id}`）。0件は「まだありません。」。
- 上位調整の画面の区画の数：`Inbound::query($u)` から上の「結び付く」ものを除き、`ses_read_at` が空・`auto` が空のもの。
- `/inbound` の一覧は今のまま全部を出す（URL・中身を変えない）。

### 5-7. CSS（`public/css/park.css` の末尾に足す。今の決まりに合わせ、色は `var(--blue)` などの変数）

`.pv`（先方の枠：ヘッダーの並び、`main` の幅 760px）、`.pv-head`、`.seg`（つながったラジオ）、`.slot-row`・`.slot-exact`・`.slot-rough` の出し分け、形式の出し分け、結果の出し分け、`.flow-steps`（帯。折り返す。スマホで縦並び）、`.turn`（番の札：担当者・本人・先方で色を分ける。地は薄く字は濃く、まわりの薄い緑から浮かない色）、`.now-card`（太い枠と少し大きい見出し）、`.my-turn`。`@media (max-width: 560px)` でスマホの並び。

---

## 6. お知らせ・メール（だれに・何が）

記号：メ＝メール、ベ＝ベル、控え＝自分あてのベルだけ。［段階］は `notice_head`。

| 遷移 | 担当者 | 本人 | 先方 | 管理者 |
|---|---|---|---|---|
| T2 先方「面談を予定したい」／T8c 出し直し | メ・ベ 今の題［上位］＋「同席を決めて相談してください」 | メ・ベ 今の題［上位］＋「担当者が確認しています。回答はまだ不要です」 | 控え `pv-ack`（今のまま） | — |
| T2b 担当者が本人に相談（新・相談し直しも） | 控え「本人に面談の日程を相談しました：…［AP-］」［上位］ | メ・ベ「担当者から面談の日程の相談が届きました：{案件}（N次）［AP-］」［上位］ | — | — |
| T6 本人が回答（今のまま） | メ・ベ「エンジニアが面談の日程を回答しました」［上位］ | 控え | — | — |
| T7 先方へ日程を送る | 控え（今のまま） | — | `pv-schedule`（同席なら一文） | — |
| T8・T8b 確定 | 今のまま | — | `pv-confirmed`（同席なら一文） | — |
| T9 本人に通達 | 控え | メ・ベ「面談が決まりました」（同席なら一文） | — | — |

- ほか（T3〜T5・T10〜T16）は今のまま。
- 受注企業（振った側）には、何も増やさない（グループの見え方）。管理者のベルも増やさない。
- ダッシュボードの数え方（`CaseBoard`・`ApplyBoard`）は変えない。上位は応募の状態・出来事で数えていて、`eg_asked` では応募の状態が変わらないため（AC20）。
- **ルールの正本（Leo）**：`01_Rules/ダッシュボードの表示.md` のベルの表の「上位」に、上の2つの題を D014 として足す（数え方は変えない）。

---

## 7. 守ること

- 先方の画面：GET は DB を変えない、POST は使い切り・期限・`lockForUpdate`・ログイン中は答えられない（今のまま）。PARK の中へのリンクを置かない（AC02）。
- 本人に見せる文は `scrubForHome`（担当者のひとこと・候補・議題）。本人に場所・URL・日時は通達まで出さない（今のまま）。
- 先方へ出る文（担当者のひとこと）は `ProviderReply::leaks` で止める（今の `sendPv` のまま）。同席の一文は固定の文なので検査の外。
- 外部のサービスに何も渡さない（AI も使わない）。フォントは本体と同じ読み込み（R7）。

---

## 8. 作業の順番（park-implementer）

1. マイグレーション（3章）。`php artisan migrate`、`migrate:rollback --step=1`、もう一度 `migrate` が通ること。
2. `helpers.php`：`ivStage`・`PARK_TONE`・`notice_head`。
3. `UpperFlow`：`OPEN_STAGES`、`FLAG_ASK`、`askedSlots`、`ask`、`progress`、`turns`、`recordInterview`・`egAnswer`・`sendPv`・`confirmedMail`・`phoneConfirm`・`notifyEg`・`flags`・`todos`・`parseSlots`（`date_r`）・`validate('confirm')`（4-6）。
4. `UpperFlowController`：`show` に `progress`・`askedSlots`・届いたメール・相談した人、`ask` を足す。`routes/web.php` に `POST /interviews/{id}/upper/ask`。
5. `partials/upper-steps.blade.php`（新）、`upper/show.blade.php`（作り直し）、`partials/eg-answer-form`（聞く候補だけ・同席の表示）。
6. 本人：`EgController::answerForm`・`answer`（段階のメッセージ）、`eg/interview-answer`、`UpperBoard::forEngineer`（`answer_id`・`turn`）、`partials/eg-upper-sheet`、`eg/applications`（あなたの番）、`eg/home`、`pipeline/application`、`Todo::eg`。
7. 一覧：`layouts/app`（タブ・選択中）、`ses/upper`、`admin/upper`、`SesController::upper`・`AdminController::upper`（`turns`・届いたメールの数を渡す）、`inbound/index`・`admin/inbound`（戻るボタン・題）、`inbound/show`（上位調整を開く）。
8. 先方：`layouts/pv`、`pv/*`、`partials/slot-rows`、`public/js/pv.js`、`ProviderLinkController`（confirm に `staff_attend` を渡す）。
9. `public/css/park.css`（5-7）。
10. テスト（9章）と、壊れるテストの直し（10章）。
11. マニュアル：`ses.md`・`ses-steps.md`（上位調整の1画面・あなたの番・届いたメール、段階の帯といまやること、同席を決めて本人に相談する・相談し直す、代理記録、先方の画面の見た目）、`engineer.md`・`engineer-steps.md`（依頼が来た時点のお知らせ＝回答不要、担当者の相談が届いてから回答、同席の見方、あなたの番）、`admin.md`・`admin-steps.md`（タブが1つになったこと、担当者の番、受信メールへの行き方）。「返信メール」「受信メール」のタブの説明を消す。
12. `config/park.php` を `v0.47.0`、`README.md`（138 行の段階の並びに `eg_asked`、新しいルート、上位調整のタブ）。
13. 画面の確認：先方の画面（interview・confirm・result・done・message）を PC 幅とスマホ幅（375px）、担当者の上位調整（各段階）、本人の回答の画面、`/ses/upper`・`/admin/upper` を実際に開いて確かめる。開けないときは「作ったが未確認」と書き、どの URL を見ればよいかを報告に書く。
14. （Leo）`ダッシュボードの表示.md` の D014、`04_Manuals` の写し、`90_Histories/History.md`、commit・push・公開版への反映（常時了承の範囲。`migrate` を含む）。

---

## 9. テスト（`tests/Feature/V0470UpperRedesignTest.php`。メールは送らない設定。先方は見本の `@example.test` だけ）

`V0440FlowTest` の道具（`propose`・`token`・`pvPost`・`request`・`screens`）と同じ作りにする。

| AC | 手順 → 確かめること |
|---|---|
| AC01 | ログインなしで interview・question・decline・confirm・result の URL と、使用済み・期限切れ・404 の画面を GET → 200（404 は 404）。HTML に `css/park.css`、`class="logo"`、`class="ttl"`、`role-hero`、`class="card` がある。done（POST の後）も同じ |
| AC02 | 上の全画面の HTML に `href="…/ses`・`/admin`・`/manual`・`/login`・`/notifications`・`/account`・`/find` が無い。ロゴが `<a` でない。`class="tabs"`・`bell` が無い。エンジニアの氏名・EG-・CA-・AP-・メール・電話・PV の名前が無い。企業名・件名・`No.`・イニシャルがある |
| AC03 | interview の HTML：各行に `[kind]` のラジオ2つ、`slot-exact` と `slot-rough` がある。JS なしの POST で、rough の行に `date_r`・`part` だけ（`date`・`from` 空）→ `interview_slots` に `kind=rough`・`slot_date`・`part`。exact の行に `date`・`from` と、隠れた `date_r` に別の日付 → `slot_date` は `date`。候補4つ目以降が `<details>` の中にある。confirm：日時指定の候補を選び `date`・`from` を空で POST → `scheduled_at` が候補の日時（4-6）。大まかな候補で空 → エラー |
| AC04 | 先方の画面の HTML に `name="viewport"`、park.css に `.pv` の `@media (max-width: 560px)` がある（見た目は 8 章 13 で確かめる） |
| AC05 | `ivStage` に `eg_asked`、`PARK_TONE['eg_asked']` がある。`UpperFlow::OPEN_STAGES` に入っている。先方の見合わせ（decline）で `eg_asked` の面談が `canceled` になる |
| AC06 | 先方が interview を POST → `stage=pv_offered`。担当者のお知らせ「面談の依頼が来ました」、`flags` に `FLAG_ASK`、`Todo::ses` にそのやること。本人のお知らせ（メールの設定あり）の本文に「回答はまだ不要」、場所・PV の名前が無い。本人が `/eg/interviews/{id}/answer` を GET → 200、議題と候補が見え、`name="ok[]"` が無い。本人が POST → `bad`、`stage` は `pv_offered` のまま。`Todo::eg` に日程の回答が無い |
| AC07 | 担当者が `/interviews/{id}/upper/ask`：`attend` 無し → bad。`attend=1`・`staff_ok` 無し → bad。`attend=1`・`staff_ok=[候補1,候補3]`・`note` → `stage=eg_asked`、`staff_attend=1`、候補1・3 の `staff_ok=1`、候補2 は空、`asked_by`。本人に「担当者から面談の日程の相談が届きました」（題の［段階］が［上位］）、担当者に控え。本人の回答の画面に候補1・3 だけの `ok[]`、「担当者も同席します」とひとこと。ほかの企業の担当者・本人・管理者が POST → 403。二重に POST しても本人へのお知らせは 2 件（相談し直しの扱い）で、段階は `eg_asked` |
| AC08 | 本人が候補1に印・ひとことで回答 → `eg_answered`、担当者にお知らせ。候補2（聞いていない）の id を `ok[]` に混ぜても `eg_ok` は空のまま。もう一度直して回答 → 受け付ける |
| AC09 | `eg_answered` で担当者が `attend=0` で相談し直す → `stage=eg_asked`、`staff_ok` が全部空、本人に「相談し直しです」のお知らせ、本人の画面に先方の候補が全部出る。`sent_pv` で ask を POST → bad |
| AC10 | `attend=1` のまま `eg_answered` → send-pv → `mail_outbox`（`pv-schedule`）の本文に「当日は担当者も同席いたします」。`attend=0` の別の応募では無い。confirm の画面にも同じ一文（`attend=1` のとき） |
| AC11 | `sent_pv` で先方が reoffer → `stage=pv_offered`、`staff_attend` は前の値のまま、新しい候補の `staff_ok`・`eg_ok` は空、`asked_at` 空。担当者の画面の同席のラジオで前の値が `checked` |
| AC12 | `eg_asked` で担当者が `/interviews/{id}/upper/eg-answer`（代理）→ `eg_answered`。`pv_offered` で代理 → bad。`eg_asked` で電話で確定（`upper/record` kind=confirm）→ `confirmed`、`confirmed_via=phone` |
| AC13 | 反映前の形の行（`stage=pv_offered`、新しい列は空）を作り、担当者の画面が 200、いまやることが「同席を決めて、本人に相談する」→ ask で `eg_asked`。`stage=eg_answered`・新しい列は空の行で send-pv が通り、本文に同席の一文が無い。`migrate:rollback` の `down()` が新しい列だけを消す（マイグレーションのテストか手で確かめる） |
| AC14 | 担当者の画面：各段階（pv_offered・eg_asked・eg_answered・sent_pv・confirmed・notified・done）で `class="flow-steps"` があり、今の段に `aria-current="step"`、番の札が表どおり（担当者・本人・担当者・先方・担当者・先方）。`now-card` のカードがちょうど1つで、見出しが 5-3 の表どおり |
| AC15 | 担当者の画面で「先方の返事を代わりに記録する」「先方用のリンク」「電話などで日時が決まった」が `<details>` の中。「面談の内容」「先方とのやり取り」「届いたメール」「この応募」が `now-card` より後にある（`assertSeeInOrder`） |
| AC16 | 本人の回答の画面と `/eg/applications` に `flow-steps` といまの番。通達の前の `confirmed` で、本人の帯は「先方の確定待ち」の段・番は先方（決まったことが出ない）。`eg_asked` の応募が `/eg/applications` の「あなたの番」に1行、［日程を回答する］ |
| AC17 | SES（PARK窓口・一般の両方）の `/ses/upper`：`class="subtabs"` が無い、タブ「上位調整」が `class="tab on"`、「あなたの番」に `pv_offered`・`eg_answered`・`confirmed` の応募がそれぞれ1行（AP-・EG-・CA- の `<x-code>`、ボタン1つ）、`eg_asked`・`sent_pv` の応募は出ない。下に今の表（`<table class="case-board upper-board">`）。管理者の `/admin/upper`：subtabs が無い、「担当者の番」に SE- つきの行。`/inbound`・`/inbound/{id}`・`/admin/inbound` を開いてもタブ「上位調整」が選択中。ほかの企業に振った応募は、振った企業の「あなたの番」に出ない |
| AC18 | 応募の組（案件・エンジニア）に先方から受信メールを1通入れる → 担当者の応募ごとの画面のカード「届いたメール」に件名と `/inbound/{id}`。結び付かない受信メールを1通入れる → `/ses/upper` の区画に「未読 1 件」と `/inbound` へのリンク。開いたあと 0 件。`/inbound` の一覧には両方が出る |
| AC19 | 先方からの未読があるとき、`/ses` に「プロバイダーからメールが届きました」の帯と `/inbound/{id}`。その画面に［この応募の上位調整を開く］（`/applications/{id}/upper`） |
| AC20 | 通しの流れ（提案 → 依頼 → 相談 → 回答 → 送付 → 確定 → 通達 → 結果）の前後で、SES・管理者の案件一覧の上位・受注の数が v0.46.1 と同じ（`eg_asked` を挟んでも上位は1）。`notice_head('担当者から面談の日程の相談が届きました：…［AP-1］')` と `notice_head('本人に面談の日程を相談しました：…')` が［上位］。各段階で管理者・担当者・本人の画面が 200（`screens()`） |
| AC21 | `config('park.version') === 'v0.47.0'`、`/login` に `v0.47.0`。`/manual` の SES・エンジニア・管理者の本文に「本人に相談する」「回答はまだ不要」が出て、「返信メール」タブの説明が無い |
| AC22 | 担当者の画面・「あなたの番」・本人の画面で、エンジニア・案件・応募・企業の名前の前に `<x-code>`（`class="code"` の要素）がある。名前だけの行が無い |

ほかに：0件（上位調整の応募が無い企業）の `/ses/upper` が壊れない／兼任の管理者は担当者の立場のときだけ ask できる／停止中のエンジニアでも依頼の記録は残り、本人へのお知らせは今の決まりどおり。

---

## 10. 壊れそうな既存テスト（直す）

| ファイル | 場所 | なぜ | 直し方 |
|---|---|---|---|
| 版の確かめ（25 ファイル）：`RegistrationFoundationTest`・`SkillQuestionsTest`・`V0100CaseThreadTest`・`V0101CaseThreadPartnerTest`・`V0160PartnerComposeTest`・`V0190IntroTest`・`V0220ThemeTest`・`V0230WordsAndCeoTest`・`V0270ApplyBoardTest`・`V0280UpperBoardTest`・`V030RegressionTest`・`V0310ContractListTest`・`V0360EgScreensTest`・`V0382OrItemTest`・`V050CatalogTest`・`V060CaseAiTest`・`V070SearchTest`・`V080DirectMailTest`・`V081AffiliationTest`・`V090DisplayIdTest` ほか | `'v0.46.1'` | 版が変わる | `'v0.47.0'` |
| `V0440FlowTest` | `test_whole_flow_from_proposal_to_contract`（164 行：本人が `pv_offered` で回答） | 回答は相談のあと | 162 行の前に担当者の `upper/ask`（`attend=0`）を足し、`eg_asked` を確かめてから回答。2回目の依頼（213 行〜）は電話で確定なのでそのまま |
| `V0440FlowTest` | `test_decline_during_scheduling_is_hidden_until_relayed`（423〜425 行） | 同上 | 423 行の前に ask を足す |
| `V0440FlowTest` | `screens()`・327 行（`/eg/interviews/{id}/answer` を開く） | 開けるのは今のまま（200） | 直さなくてよいはず。落ちたら中身を確かめる |
| `V0440FlowTest` | 158 行（本人に「面談の依頼が来ました」が1件） | 題は変えない | そのまま通るはず |
| `V0350AdminLikeSesMoreTest` | 248 行（`/admin/upper` の `subtabs`・「受信メール」） | 下の段をやめる | 「subtabs が無い」「担当者の番」「`/admin/inbound` へのリンク」を確かめる形に |
| `V0350AdminLikeSesTest` | 254〜255 行（`class="on">上位調整一覧</a>`） | 下の段が無い | `href="…/admin/upper" class="tab on"` と、`/admin/inbound` へのリンクに |
| `V0280UpperBoardTest` | 97〜106 行 | 帯「上位調整一覧」・表の見出し・`/inbound` のリンクは残す設計 | 通るはず。表の取り出し（`<table class="case-board upper-board">` がちょうど1つ）を守るため、「あなたの番」に同じ class を使わない |
| `V0280UpperBoardTest` | 112〜116 行（`/admin/inbound` に「受信メール」と `/admin/upper`） | 題は「受信メール」のまま、戻るボタンで `/admin/upper` | 通るはず |
| `V0350AdminLikeSesTest` | `rows()`（全部の `<tr>` を集める）を使う比べ | 「担当者の番」の行が増える | 行に `data-eg` を付けない。企業の比べで落ちたら、比べる表を `upper-board` に絞る |
| `V0120InboundTest` | 391・395 行（`Todo::ses` の「返信メール」） | やることの文は変えない | そのまま |
| `V0120InboundTest`・`V0150CaseDetailSelectTest` | 案件の画面の「返信メール N 件」 | 案件の画面は変えない | そのまま |
| `V0360EgScreensTest` | `/eg/applications` の中身 | 「あなたの番」が上に増える | 落ちたら、表の部分で比べる形に |
| `V0451PartnerDirectTest` | 上位調整の権限 | 変えない | そのまま |

---

## 11. TEZZO の了承が要ること（実装者はしない）

- 本物の先方のアドレスへのメール送信はしない（テストは見本のアドレスだけ）。データの削除はしない（`down()` はロールバック用）。
- 公開版への反映（コード・`migrate`・キャッシュ）は常時了承の範囲で Leo が行う。`.env` は変えない。
- 見た目（先方の画面・段階の帯・番の札の色）は TEZZO が確かめるもの。完了報告に、見る URL（先方の画面は見本の応募で出したリンク、`/applications/{id}/upper`、`/ses/upper`、`/eg/interviews/{id}/answer`）を書く。

## 12. 心配な点（完了報告にも書く）

- 反映の時点で `pv_offered` の面談があると、本人はそれまで回答できていたのに、担当者が相談するまで回答できなくなる。公開版の `pv_offered` の件数を `park:status` などで確かめ、あれば担当者に知らせる（Leo）。
- `:checked ~` の出し分けは、ラジオと欄を同じ親の兄弟に置く必要がある。部品（`x-field`）で包むと兄弟でなくなるので、先方の画面と `slot-rows` は素の HTML で書く。
- 先方の画面で本体の `park.css` を読むので、本体の CSS を直すと先方の画面も変わる。`.pv` の下に閉じた書き方にし、本体の class の意味を変えない。
- 受信メールの「結び付く」判定は案件とエンジニアの組だけで見る。先方が別のエンジニアの話を同じメールに書いた場合は、今までどおり分けられない（グループの見え方の「ぶつかる可能性」と同じ）。
