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
