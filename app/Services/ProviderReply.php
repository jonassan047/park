<?php

namespace App\Services;

use App\Services\Notifier as N;
use App\Support\CaseReqs;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// エンジニアの返事を、案件のプロバイダーに伝える（v0.13.0。R16）。
// エンジニアの返信が案内メールに紐付くと、プロバイダーあての「下書き」が自動でできる。担当者が確かめて［送信］を押したときだけ送る（勝手には送らない）。
// プロバイダー（PARK の外）に出る エンジニアは、イニシャルだけ。氏名・ふりがな・メール・電話は伏せ、残っていれば送る前に止める。
// 添付はアップロードされた書類のまま（v0.60.1 TEZZO の決定）。氏名・連絡先が入っていても、添付の中身は確かめない（本文だけ確かめる）。
class ProviderReply
{
    const KIND = 'provider-mail';              // お知らせ・メールの種類
    const MAX_QUOTE = 2000;                    // 下書きに入れる、エンジニアの返信の字数
    const MAX_SUBJECT = 200;
    const MAX_BODY = 20000;
    const NO_COMMENT = '（エンジニアのコメントはありません）';
    const STATUSES = ['draft' => '下書き', 'sent' => '送信済み', 'discarded' => '取りやめ'];
    // 意向 => [意向の文, 締めの文]
    const INTENTS = [
        // v0.60.0 書類のことは、送るときに足す「■添付書類」の段が受け持つ（前の締めにあった「別途お送りいたします」は、その段へ移した）
        'interested' => ['参画を希望しています', 'ご検討のほど、よろしくお願いいたします。'],
        'question' => ['条件について、確認したいことがあります', '上記について、ご回答いただけますと幸いです。'],
        'declined' => ['今回は見送りたいとのことです', 'せっかくご紹介いただいたのに申し訳ありません。またの機会によろしくお願いいたします。'],
    ];
    // v0.60.0 書類の扱い（応募メールの作成画面で、書類ごとに選ぶ）
    const REPLY_DOCS = 'docs';                 // 追加送付（修正した書類を、あとから送る）の reply の値
    const DOC_KINDS = ['resume', 'careersheet'];
    const DOC_CHOICES = ['attach' => '確認しました。この版を添付する', 'defect' => '不備あり（修正後に送る）', 'none' => '添付しない'];
    // 「■添付書類」の段の1行（%s は書類名）
    const DOC_LINES = [
        'attach' => '%sは、添付しています。',
        'defect' => '%sは、内容に不備があるため、修正のうえ改めてお送りいたします。',
        'none' => '%sは、別途お送りいたします。',
        'missing' => '%sは、準備が整い次第、改めてお送りいたします。', // v0.60.1 不備あり・でも正式な書類がまだ無いとき
    ];
    const OLD_CLOSING = 'スキルシート（業務経歴書）は、別途お送りいたします。'; // 前の版の下書きに残っている1文（段と重なるので消す）

    // ---------- 見える・直せる ----------

    // 見えるか：管理者は全社、SES・担当者は担当企業のとき（v0.45.1）。エンジニアは見えない
    public static function canView($u, object $pm): bool
    {
        if (!$u) return false;
        if ($u->role === 'admin') return true;
        return self::canEdit($u, $pm);
    }

    // 直す・送る・取りやめるのは、担当企業の担当者だけ（エンジニアのいる行は、そのエンジニアの担当企業。いない行は、作った企業）。
    // 管理者は読むだけ（担当者を兼ねた管理者は、担当者の立場で）。案件を振った企業は、振った先のエンジニアの分に触れない
    public static function canEdit($u, object $pm): bool
    {
        if (!$u || $u->role !== 'ses' || empty($u->ses_id)) return false;
        if ($pm->engineer_id) return CaseHandler::isHandler($u, (int) $pm->case_id, (int) $pm->engineer_id);
        return (int) $pm->ses_id === (int) $u->ses_id;
    }

    // ---------- 文面 ----------

    // 送るときに本文の最後（署名の前）へ足す「■添付書類」の段。画面の見本（JS）と同じ文。
    // 応募（interested）は両方の書類を、追加送付（docs）は添付する書類だけを書く。書くものが無ければ空
    // $hasFile：書類ごとの「正式な書類が有るか」。不備ありで、無いときは「準備が整い次第」の文にする（渡さなければ今までの文）
    public static function docsBlock(string $reply, ?string $resume, ?string $careersheet, array $hasFile = []): string
    {
        $lines = [];
        foreach (['resume' => $resume, 'careersheet' => $careersheet] as $k => $mode) {
            $mode = in_array((string) $mode, array_keys(self::DOC_CHOICES), true) ? (string) $mode : 'none'; // 選んでいない（空）は「添付しない」
            if ($reply === self::REPLY_DOCS && $mode !== 'attach') continue;
            if ($mode === 'defect' && array_key_exists($k, $hasFile) && !$hasFile[$k]) $mode = 'missing';
            $lines[] = sprintf(self::DOC_LINES[$mode], EngineerDocs::KINDS[$k]);
        }
        return $lines ? "■添付書類\n".implode("\n", $lines) : '';
    }

    // 件名と本文をルールで作る。$quote は、エンジニアの返信から取り出して伏せたもの（空なら「コメントなし」）
    // v0.52.0 $answers は、そのエンジニアの応募の答え（見ている企業の分だけ。無ければ null）。「応募したい」の提案には、必須条件への対応とアピールを入れる
    public static function compose(object $case, ?object $provider, string $sesName, ?object $e, string $reply, string $quote, ?array $answers = null): array
    {
        [$intent, $closing] = self::INTENTS[$reply] ?? self::INTENTS['interested'];
        $initials = ($e->initials ?? null) ?: 'エンジニア';
        $head = $provider ? $provider->name."\n".trim($provider->sei.($provider->mei ?? '')).' 様' : 'ご担当者 様';
        $quoted = trim($quote) === '' ? self::NO_COMMENT : implode("\n", array_map(fn ($l) => trim($l) === '' ? '' : '　'.$l, preg_split('/\r\n|\r|\n/', trim($quote))));
        $req = $reply === 'interested' ? self::reqBlock($case, $e, $answers) : '';
        $body = $head."\n\n"
            ."いつもお世話になっております。{$sesName}です。\n"
            ."ご紹介いただいた案件「{$case->title}」について、エンジニアの意向を確認しましたので、ご連絡いたします。\n\n"
            ."■エンジニア：{$initials}\n"
            ."■エンジニアの意向：{$intent}\n"
            ."■エンジニアからのコメント：\n{$quoted}\n\n"
            .($req !== '' ? $req."\n\n" : '')
            .$closing;
        return ['subject' => '【ご返事】'.$case->title, 'body' => $body];
    }

    // v0.52.0 「必須条件への対応」（①②③）と「アピール（尚可）」の文。氏名・所属の会社名・URL は消す（先方に出るため）。中身が無ければ空
    public static function reqBlock(object $case, ?object $e, ?array $answers, ?array $rows = null): string
    {
        if (!$e) return '';
        if ($rows === null) {
            $exp = SkillChecks::expMany([(int) $e->id])[(int) $e->id] ?? [];
            $rows = CaseReqs::answerRows($case, CaseReqs::fit($case, Matcher::skillIndex((int) $e->id), $exp), $answers);
        }
        // 伏せるのは本人の答え（理由・回答・アピール）だけ。案件の文（項目名）は、所属の会社名と同じ言葉があっても削らない
        return CaseReqs::proposalText($rows, fn (string $t) => self::scrubText($e, $t));
    }

    // 先方に出る文から、エンジニアの氏名・連絡先・所属の会社名・URL を消す（extract と同じ伏せ方）
    public static function scrubText(object $e, string $text): string
    {
        $text = preg_replace('~https?://\S+~u', '', $text);
        $hide = self::companyWords($e);
        usort($hide, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_unique($hide) as $w) $text = str_ireplace($w, '', $text);
        return trim(Inbound::scrubEngineer($e, $text, ($e->initials ?? null) ?: 'エンジニア'));
    }

    // 下書きに入れる、応募の答え。見ている企業（$sesId）の分だけ読む（企業が決まらなければ読まない）
    private static function answersOf(object $case, ?object $e, ?int $sesId): ?array
    {
        return $e && $sesId ? ApplyAnswers::latest((int) $case->id, (int) $e->id, $sesId) : null;
    }

    // エンジニアの返信の本文から、本人が書いた要点だけを取り出す（引用・署名・案内メールの写し・返事のリンク・URL を取り除き、エンジニアの氏名・連絡先を伏せる）
    // $inbound があれば、その差出人の名前・アドレスも伏せる
    public static function extract(string $body, ?object $e, ?object $inbound = null): string
    {
        $keep = [];
        foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
            if (self::isCutLine($line)) break; // ここから下は、引用・署名・案内メールの写し
            $keep[] = $line;
        }
        $text = implode("\n", $keep);
        // 返事のリンクや返信先のトークンを、プロバイダーに出さない
        $text = preg_replace('~https?://\S+~u', '', $text);
        $text = preg_replace('/[A-Za-z0-9._-]+\+[a-z0-9]{'.ReplyTokens::LENGTH.'}@[A-Za-z0-9.-]+/', '', $text);
        // 先に伏せてから切る（切る場所で、伏せる言葉が半端に残らないように）
        $hide = $e ? self::companyWords($e) : [];
        if ($inbound) {
            foreach ([$inbound->from_name ?? null, $inbound->from_email ?? null] as $v) {
                $v = trim((string) $v);
                if (mb_strlen($v) >= 2) $hide[] = $v;
            }
        }
        usort($hide, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach (array_unique($hide) as $w) $text = str_ireplace($w, '', $text); // 会社名・差出人は、置き換えずに消す
        if ($e) $text = Inbound::scrubEngineer($e, $text, ($e->initials ?? null) ?: 'エンジニア');
        $text = trim(preg_replace("/\n{3,}/", "\n\n", $text));
        if (mb_strlen($text) > self::MAX_QUOTE) $text = mb_substr($text, 0, self::MAX_QUOTE).'…（以下略）';
        return $text;
    }

    // エンジニアの所属の会社名（持ち込み元が自社でも伏せる）。「株式会社」などを除いた形も含む
    private static function companyWords(object $e): array
    {
        $name = trim((string) DB::table('ses_companies')->where('id', $e->ses_id ?? 0)->value('name'));
        if (mb_strlen($name) < 2) return [];
        $words = [$name];
        $core = trim(preg_replace('/(株式会社|有限会社|合同会社|\(株\)|（株）|㈱)/u', '', $name));
        if ($core !== $name && mb_strlen($core) >= 2) $words[] = $core;
        return $words;
    }

    // 引用・署名・システム伝達項目の始まりの行か
    private static function isCutLine(string $line): bool
    {
        $t = trim($line);
        if (str_starts_with($t, '>')) return true;
        if (preg_match('/^-{2,}\s*Original Message\s*-{2,}/i', $t)) return true;
        if (preg_match('/^On .+ wrote:\s*$/i', $t)) return true;
        if (preg_match('/\d{4}年\d{1,2}月\d{1,2}日.*[:：]\s*$/u', $t) || preg_match('/のメッセージ\s*[:：]?\s*$/u', $t) || preg_match('/書きました[:：]?\s*$/u', $t)) return true;
        // 日本語のメールソフトの引用の頭：「2026/11/20 10:00、PARK <…>のメール:」「…のメール:」「<…@…>:」
        if (preg_match('/のメール\s*[:：]\s*$/u', $t) || preg_match('/<[^<>\s]+@[^<>\s]+>\s*[:：]\s*$/u', $t)) return true;
        if (preg_match('/^(差出人|From)\s*[:：]/iu', $t)) return true;
        if (str_starts_with($t, '――――――――――')) return true;
        if (rtrim($line) === '--') return true; // 署名の区切り（-- ）
        if (str_starts_with($t, '［システム伝達項目') || str_starts_with($t, '▼ご返事はこちらから')) return true;
        return false;
    }

    // 本文に残っている、エンジニアの登録の値の種類（「氏名」「ふりがな」「メール」「電話」「会社名」）
    public static function leaks(object $e, string $text): array
    {
        $kinds = Inbound::leakKinds($e, $text);
        // 会社名：決まり文句の「いつもお世話になっております。○○です。」（送る会社の名のり）は数えない
        $plain = preg_replace('/^いつもお世話になっております。.*です。\s*$/mu', '', $text);
        foreach (self::companyWords($e) as $w) {
            if (stripos($plain, $w) !== false) { $kinds[] = '企業名'; break; }
        }
        return $kinds;
    }

    // ---------- 下書きを作る ----------

    // 受信メール（エンジニアの返信）から、下書きを 1 つ作る。作らないときは null。戻り：作った行の id
    public static function draftFromInbound(int $inboundId): ?int
    {
        $m = DB::table('inbound_mails')->find($inboundId);
        if (!$m || $m->status !== 'linked' || ($m->sender_kind ?? 'eg') !== 'eg' || $m->auto || !$m->case_id || !$m->ses_id) return null;
        if ($m->from_mismatch) return null; // 登録と違うアドレス・別人からの返信（管理者が手で紐付けたプロバイダーの返事も）は、自動では作らない
        if (Inbound::fromStaff((string) $m->from_email, (int) $m->ses_id)) return null; // 担当者自身からの返信
        $case = DB::table('cases')->find($m->case_id);
        if (!$case) return null;
        if (DB::table('provider_mails')->where('inbound_mail_id', $inboundId)->exists()) return null;

        $cm = $m->case_mail_id ? DB::table('case_mails')->find($m->case_mail_id) : null;
        // v0.45.1 パートナーの担当者が送った案内への返信も、担当企業（案内を送った企業）が先方へ直接返すので、下書きを作る
        $e = $m->engineer_id ? DB::table('engineers')->find($m->engineer_id) : null;
        // ほかの企業のエンジニアの返信（前に直接送った案内）は、下書きを作らない（送った企業に中身を見せない）
        if ($e && CaseHandler::sesFor((int) $case->id, (int) $e->id) !== (int) $m->ses_id) return null;
        $reply = self::intentOf($cm);
        $text = self::compose($case, self::providerOf($case), self::sesName((int) $m->ses_id), $e, $reply, self::extract((string) $m->body_text, $e, $m), self::answersOf($case, $e, (int) $m->ses_id));
        try {
            return (int) DB::table('provider_mails')->insertGetId(self::row($case, (int) $m->ses_id, $e, $cm, $inboundId, $reply, $text, null));
        } catch (QueryException $ex) {
            // 同時に取り込まれて、同じ受信メールの行がもうあるとき（unique）は、何もしない
            if (str_contains(strtolower($ex->getMessage()), 'unique') || str_contains(strtolower($ex->getMessage()), 'duplicate')) return null;
            throw $ex;
        }
    }

    // 案内メールの行から作る（受信メールが無いとき。返事のリンクで「応募したい」が来た・電話で聞いた、など）。同じ案内メールの下書きがあれば、それを返す
    // $intent：新しく作るときの意向（PV への問い合わせは 'question'）。無ければ案内メールの返事から
    public static function draftFromCaseMail(int $caseMailId, $u, ?string $intent = null): int
    {
        $cm = DB::table('case_mails')->find($caseMailId);
        $existing = DB::table('provider_mails')->where('case_mail_id', $caseMailId)->where('status', 'draft')->orderBy('id')->value('id');
        if ($existing) return (int) $existing;
        $case = DB::table('cases')->find($cm->case_id);
        $e = DB::table('engineers')->find($cm->engineer_id);
        $reply = $intent !== null && isset(self::INTENTS[$intent]) ? $intent : self::intentOf($cm);
        $text = self::compose($case, self::providerOf($case), self::sesName((int) $u->ses_id), $e, $reply, '', self::answersOf($case, $e, (int) $u->ses_id));
        return (int) DB::table('provider_mails')->insertGetId(self::row($case, (int) $u->ses_id, $e, $cm, null, $reply, $text, (int) $u->id));
    }

    // 下書き・取りやめの行を、元（受信メールか案内メール）から作り直す。取りやめた下書きを戻すのもこれ
    public static function redraft($u, int $id): array
    {
        $pm = DB::table('provider_mails')->find($id);
        if (!$pm) return ['type' => 'bad', 'msg' => '下書きが見つかりません。'];
        if ($pm->status === 'sent') return ['type' => 'bad', 'msg' => 'もう送っています。作り直せません。'];
        if ($pm->reply === self::REPLY_DOCS) return ['type' => 'bad', 'msg' => '書類の追加送付の下書きは、作り直せません。文を直すか、取りやめてください。'];
        $case = DB::table('cases')->find($pm->case_id);
        $e = $pm->engineer_id ? DB::table('engineers')->find($pm->engineer_id) : null;
        $cm = $pm->case_mail_id ? DB::table('case_mails')->find($pm->case_mail_id) : null;
        $in = $pm->inbound_mail_id ? DB::table('inbound_mails')->find($pm->inbound_mail_id) : null;
        $reply = self::intentOf($cm);
        // 登録と違うアドレスからの返信は、本人のものと確かめられないので、中身を引かない
        $quote = $in && !$in->from_mismatch ? self::extract((string) $in->body_text, $e, $in) : '';
        $text = self::compose($case, self::providerOf($case), self::sesName((int) $u->ses_id), $e, $reply, $quote, self::answersOf($case, $e, (int) ($u->ses_id ?? $pm->ses_id ?? 0)));
        // 送ったあとに作り直さないよう、状態を条件に入れる
        $done = DB::table('provider_mails')->where('id', $id)->whereIn('status', ['draft', 'discarded'])->update(['provider_id' => $case->provider_id ?? null, 'reply' => $reply, 'subject' => $text['subject'], 'body' => $text['body'],
            'status' => 'draft', 'note' => null, 'updated_by' => $u->id, 'updated_at' => now_str()]);
        if (!$done) return ['type' => 'bad', 'msg' => 'もう送っています。作り直せません。'];
        N::audit($u->id, 'provider-mail-redraft', "#$id");
        return ['type' => 'ok', 'msg' => '元から作り直しました。'];
    }

    // 意向：案内メールの返事。返事なしなら「応募したい」から始める
    private static function intentOf(?object $cm): string
    {
        return $cm && isset(self::INTENTS[$cm->reply]) ? $cm->reply : 'interested';
    }

    private static function providerOf(object $case): ?object
    {
        return !empty($case->provider_id) ? DB::table('providers')->find($case->provider_id) : null;
    }

    private static function sesName(int $sesId): string
    {
        return (string) DB::table('ses_companies')->where('id', $sesId)->value('name');
    }

    private static function row(object $case, int $sesId, ?object $e, ?object $cm, ?int $inboundId, string $reply, array $text, ?int $by): array
    {
        // v0.60.0 応募（interested）の書類は、まだ選んでいない（空）。画面で書類ごとに選ばせる
        $doc = $reply === 'interested' && $e ? '' : 'none';
        return ['case_id' => $case->id, 'ses_id' => $sesId, 'provider_id' => $case->provider_id ?? null, 'engineer_id' => $e->id ?? null, 'case_mail_id' => $cm->id ?? null,
            'inbound_mail_id' => $inboundId, 'reply' => $reply, 'subject' => $text['subject'], 'body' => $text['body'], 'status' => 'draft',
            'resume_doc' => $doc, 'careersheet_doc' => $doc,
            'created_by' => $by, 'created_at' => now_str(), 'updated_at' => now_str()];
    }

    // v0.60.0 追加送付（修正した書類をあとから送る）の下書きを作る。$fix は、開いている依頼（DocFix::followup が確かめ済み）
    public static function draftDocs($u, object $fix): int
    {
        $case = DB::table('cases')->find($fix->case_id);
        $e = DB::table('engineers')->find($fix->engineer_id);
        $initials = ($e->initials ?? null) ?: 'エンジニア';
        $text = [
            'subject' => '【書類送付】'.$case->title,
            'body' => self::greeting($case, (int) $u->ses_id)
                ."先日ご提案いたしました案件「{$case->title}」のエンジニア（{$initials}）について、修正後の書類をお送りいたします。\n"
                .'ご確認のほど、よろしくお願いいたします。',
        ];
        // 不備だった書類は、まだ選んでいない（必ず選ばせる）。それ以外は「添付しない」
        return (int) DB::table('provider_mails')->insertGetId(['case_id' => $case->id, 'ses_id' => (int) $u->ses_id, 'provider_id' => $case->provider_id ?? null, 'engineer_id' => $e->id,
            'case_mail_id' => null, 'inbound_mail_id' => null, 'reply' => self::REPLY_DOCS, 'subject' => $text['subject'], 'body' => $text['body'], 'status' => 'draft',
            'parent_id' => $fix->provider_mail_id, 'doc_fix_id' => $fix->id,
            'resume_doc' => $fix->resume ? '' : 'none', 'careersheet_doc' => $fix->careersheet ? '' : 'none',
            'created_by' => $u->id, 'created_at' => now_str(), 'updated_at' => now_str()]);
    }

    // 宛名と名のり（追加送付の下書きの頭）
    private static function greeting(object $case, int $sesId): string
    {
        $provider = self::providerOf($case);
        $head = $provider ? $provider->name."\n".trim($provider->sei.($provider->mei ?? '')).' 様' : 'ご担当者 様';
        return $head."\n\nいつもお世話になっております。".self::sesName($sesId)."です。\n";
    }

    // ---------- 直す・取りやめる ----------

    // $docs：書類の選択（v0.60.0）。画面の docs_form があるときだけ渡す（resume_doc・careersheet_doc・fix_note）。無ければ書類の欄は触らない
    public static function save($u, int $id, string $reply, string $subject, string $body, ?array $docs = null): array
    {
        $pm = DB::table('provider_mails')->find($id);
        if (!$pm || $pm->status !== 'draft') return ['type' => 'bad', 'msg' => '下書きだけ直せます。'];
        if ($pm->reply === self::REPLY_DOCS) $reply = self::REPLY_DOCS; // 追加送付の意向は変えられない（選ぶ欄も出さない）
        elseif (!isset(self::INTENTS[$reply])) return ['type' => 'bad', 'msg' => '本人の意向を選んでください。'];
        $subject = trim($subject);
        if ($subject === '' || mb_strlen($subject) > self::MAX_SUBJECT) return ['type' => 'bad', 'msg' => '件名は 1〜'.self::MAX_SUBJECT.' 字で入れてください。'];
        if (trim($body) === '' || mb_strlen($body) > self::MAX_BODY) return ['type' => 'bad', 'msg' => '本文は 1〜'.self::MAX_BODY.' 字で入れてください。'];
        // 意向を変えても、本文は変えない（直した文を消さない）。意向の文を変えたいときは［作り直す］
        $set = ['reply' => $reply, 'subject' => $subject, 'body' => $body, 'updated_by' => $u->id, 'updated_at' => now_str()];
        // 書類の選択（応募・追加送付の下書きだけ。追加送付は「不備あり」を選べない）
        if ($docs !== null && $pm->engineer_id && in_array($reply, ['interested', self::REPLY_DOCS], true)) {
            $allowed = $reply === self::REPLY_DOCS ? ['attach', 'none'] : array_keys(self::DOC_CHOICES);
            foreach (['resume_doc', 'careersheet_doc'] as $k) {
                $v = (string) ($docs[$k] ?? '');
                if (!in_array($v, $allowed, true)) return ['type' => 'bad', 'msg' => '履歴書・業務経歴書それぞれの扱い（'.implode('・', array_map(fn ($c) => self::DOC_CHOICES[$c], $allowed)).'）を選んでください。'];
                $set[$k] = $v;
            }
            $note = trim((string) ($docs['fix_note'] ?? ''));
            if (mb_strlen($note) > DocFix::MAX_NOTE) return ['type' => 'bad', 'msg' => '不備の内容は '.DocFix::MAX_NOTE.' 字までにしてください。'];
            $set['fix_note'] = in_array('defect', [$set['resume_doc'], $set['careersheet_doc']], true) && $note !== '' ? $note : null;
        }
        $done = DB::table('provider_mails')->where('id', $id)->where('status', 'draft')->update($set);
        if (!$done) return ['type' => 'bad', 'msg' => '下書きだけ直せます（もう送った・取りやめた可能性があります）。'];
        return ['type' => 'ok', 'msg' => '保存しました。まだ送っていません。'];
    }

    public static function discard($u, int $id, ?string $note): array
    {
        $done = DB::table('provider_mails')->where('id', $id)->where('status', 'draft')->update(['status' => 'discarded', 'note' => $note, 'updated_by' => $u->id, 'updated_at' => now_str()]);
        if (!$done) return ['type' => 'bad', 'msg' => '下書きだけ取りやめられます。'];
        N::audit($u->id, 'provider-mail-discard', "#$id");
        return ['type' => 'ok', 'msg' => '取りやめました。必要なら［作り直す］で戻せます。'];
    }

    // ---------- 送る ----------

    // 戻り：['type' => 'ok'|'bad', 'msg' => 文]。権限（canEdit）は呼ぶ側で確かめる
    // v0.60.1 添付する書類と不備の書類を確かめる（応募・追加送付の下書き）。添付できるのは、確認した「正式な書類」（アップロードされたファイル）だけ。
    // 添付の中身（氏名・連絡先）は確かめない。
    // 戻り：止める理由の文、または [添付する [[写す元, 先方のファイル名, mime]…], 不備の書類の種類…, 書類ごとの「正式な書類が有るか」]
    private static function checkDocs(object $pm, object $e): string|array
    {
        $isDocs = $pm->reply === self::REPLY_DOCS;
        $files = [];
        $defects = [];
        $hasFile = [];
        $total = 0;
        $disk = Storage::disk(EngineerDocs::DISK);
        foreach (self::DOC_KINDS as $k) {
            $mode = (string) $pm->{$k.'_doc'};
            $label = EngineerDocs::KINDS[$k];
            $hasFile[$k] = EngineerDocs::official((int) $e->id, $k)->isNotEmpty();
            if ($mode === 'defect') {
                if ($isDocs) return "追加のメールでは、{$label}を「不備あり」にできません。";
                $defects[] = $k;
                continue;
            }
            if ($mode !== 'attach') continue;
            if (!$hasFile[$k]) return "{$label}は、まだアップロードされていません。";
            // 確認した版が、正式な書類でなければ（前の版の下書きに残る、PARK が書き出した版など）「確認していない」扱い
            $fid = $pm->{$k.'_file_id'};
            $f = $fid ? DB::table('engineer_files')->where('id', $fid)->where('engineer_id', $e->id)->where('kind', $k)->first() : null;
            // v0.62.3 確認（ダウンロード）を押していなくても、［添付する］を選べば、いちばん新しい正式な書類を添付する（TEZZO 2026-12-14）
            if (!$f || !EngineerDocs::isOfficial($f, $e)) $f = EngineerDocs::official((int) $e->id, $k)->first();
            if (!$disk->exists($f->path)) return "{$label}が見つかりません。もう一度選んで確かめてください。";
            $total += (int) $disk->size($f->path);
            $ext = strtolower(pathinfo((string) $f->filename, PATHINFO_EXTENSION)) ?: strtolower(pathinfo((string) $f->path, PATHINFO_EXTENSION));
            $files[] = [$f->path, EngineerDocs::pvFilename($e, $k, $ext), EngineerDocs::MIMES[$ext] ?? 'application/octet-stream'];
        }
        if ($total > Notifier::MAX_ATTACH) return '添付が大きすぎます（合計 '.(Notifier::MAX_ATTACH / 1024 / 1024).'MB まで）。PDF にするなど、小さい版をアップロードしてもらってください。';
        if ($isDocs && !$files) return '追加で送る書類を選んでください。';
        return [$files, $defects, $hasFile];
    }

    public static function send($u, int $id, bool $force): array
    {
        $outbox = null;
        $after = []; // commit のあとにする仕事（本人へのお知らせ。メールをすぐ送るので、途中で巻き戻っても二重に出ないように）
        try {
            $res = self::sendTx($u, $id, $force, $outbox, $after);
        } catch (\DomainException $ex) {
            return ['type' => 'bad', 'msg' => $ex->getMessage()]; // 添付の準備に失敗（トランザクションは戻っている）
        }
        // 状態の更新が済んでから送る。送れなかったときは、メールの記録（mail_outbox）に失敗として残る
        if ($res['type'] === 'ok') {
            if ($outbox && N::canSend()) N::deliver((int) $outbox);
            foreach ($after as $job) $job();
        }
        return $res;
    }

    private static function sendTx($u, int $id, bool $force, &$outbox, array &$after): array
    {
        try {
            $res = DB::transaction(function () use ($u, $id, $force, &$outbox, &$after) {
            $pm = DB::table('provider_mails')->where('id', $id)->lockForUpdate()->first();
            if (!$pm) return ['type' => 'bad', 'msg' => '下書きが見つかりません。'];
            if ($pm->status === 'sent') return ['type' => 'bad', 'msg' => 'もう送っています。'];
            if ($pm->status === 'discarded') return ['type' => 'bad', 'msg' => '取りやめた下書きです。［作り直す］で戻してください。'];

            // 宛先は、送るときの案件のプロバイダー
            $case = DB::table('cases')->find($pm->case_id);
            $pv = $case && $case->provider_id ? DB::table('providers')->find($case->provider_id) : null;
            if (!$pv || !filter_var((string) $pv->email, FILTER_VALIDATE_EMAIL)) {
                return ['type' => 'bad', 'msg' => '案件にプロバイダーが付いていないか、メールアドレスが正しくありません。案件の編集でプロバイダーを選んでから送ってください。'];
            }
            if ($pm->subject === '' || mb_strlen($pm->subject) > self::MAX_SUBJECT || trim($pm->body) === '' || mb_strlen($pm->body) > self::MAX_BODY) {
                return ['type' => 'bad', 'msg' => '件名と本文を確かめてください（件名は '.self::MAX_SUBJECT.' 字まで、本文は '.self::MAX_BODY.' 字まで）。'];
            }
            $e = $pm->engineer_id ? DB::table('engineers')->find($pm->engineer_id) : null;
            if ($e && !$force && ($kinds = self::leaks($e, $pm->subject."\n".$pm->body))) {
                return ['type' => 'bad', 'msg' => '本文に '.implode('・', $kinds).' が残っています。直すか、「このまま送る」に印を付けてください。'];
            }

            // v0.60.0 書類：追加送付は元の応募メールと依頼を確かめる。添付と不備は、応募・追加送付の下書きで確かめる
            $isDocs = $pm->reply === self::REPLY_DOCS;
            $parent = null;
            $fix = null;
            if ($isDocs) {
                $parent = $pm->parent_id ? DB::table('provider_mails')->find($pm->parent_id) : null;
                $fix = $pm->doc_fix_id ? DocFix::find((int) $pm->doc_fix_id) : null;
                if (!$parent || $parent->status !== 'sent' || !$fix || !$e) return ['type' => 'bad', 'msg' => '元の応募メールか、書類の直しの依頼が見つかりません。'];
                if (!DocFix::canEdit($u, $fix)) throw new \DomainException('この書類の直しの依頼は、貴社の担当ではありません。');
                if (!in_array($fix->status, DocFix::OPEN, true)) return ['type' => 'bad', 'msg' => 'この書類の直しの依頼は終わっています（取り消された・もう送っています）。'];
            }
            $files = [];
            $defects = [];
            $hasFile = [];
            if ($e && in_array($pm->reply, ['interested', self::REPLY_DOCS], true)) {
                $chk = self::checkDocs($pm, $e);
                if (is_string($chk)) return ['type' => 'bad', 'msg' => $chk];
                [$files, $defects, $hasFile] = $chk;
            }

            $sesName = self::sesName((int) $u->ses_id);
            // 追加送付は、元のメールと同じ問い合わせ番号を使う（先方の返事が元のメールに結び付く）。無ければ新しく発行
            $reuse = $parent && $parent->reply_token_id ? DB::table('reply_tokens')->find($parent->reply_token_id) : null;
            if ($reuse) {
                [$tokenId, $token] = [(int) $reuse->id, (string) $reuse->token];
            } else {
                [$tokenId, $token] = ReplyTokens::issue(ReplyTokens::KIND_PROVIDER, (int) $case->id, (int) $u->ses_id, $e ? (int) $e->id : null, Inbound::enabled());
            }
            $tag = ReplyTokens::tagOf($token);
            // 返信先：PARK（トークン）と、送った担当者。受信が使えないときは担当者だけ
            $replyTo = Inbound::enabled() ? Inbound::replyAddress($token).', '.$u->email : $u->email;
            $subject = rtrim($pm->subject).' '.ReplyTokens::providerMark($token);
            // v0.44.0 提案（応募したい）のメールには、先方がご返事できるリンクを付ける。下書きの本文（provider_mails）には URL を残さない
            $linkId = null;
            $block = '';
            if ($pm->reply === 'interested' && $e) {
                [$linkId, $linkToken, $expires] = PvLinks::issue('reply', ['case_id' => $case->id, 'engineer_id' => $e->id, 'ses_id' => (int) $u->ses_id,
                    'application_id' => DB::table('applications')->where('case_id', $case->id)->where('engineer_id', $e->id)->value('id'),
                    'provider_mail_id' => $id, 'provider_id' => $pv->id, 'issued_by' => $u->id]);
                $block = "\n\n".PvLinks::block('reply', $linkToken, $expires);
            }
            // v0.45.1 別の企業（案件を振った企業）が作った下書きを送るときは、冒頭の名のりを送る企業にそろえる
            $draftBody = rtrim($pm->body);
            if ($pm->ses_id && (int) $pm->ses_id !== (int) $u->ses_id && ($old = self::sesName((int) $pm->ses_id)) !== '') {
                $draftBody = str_replace("いつもお世話になっております。{$old}です。", "いつもお世話になっております。{$sesName}です。", $draftBody);
            }
            // v0.60.0 「■添付書類」の段を、署名の前に足す（前の版の下書きに残る「別途お送りいたします」の1文は、段と重なるので消す）
            if ($e && in_array($pm->reply, ['interested', self::REPLY_DOCS], true)) {
                $draftBody = rtrim(str_replace(self::OLD_CLOSING, '', $draftBody));
                if (($docBlock = self::docsBlock($pm->reply, $pm->resume_doc, $pm->careersheet_doc, $hasFile)) !== '') $draftBody .= "\n\n".$docBlock;
            }
            $body = $draftBody."\n\n{$sesName}\n{$u->name}".$block
                ."\n\n――――――――――\nお問い合わせ番号：No.{$tag}\n（ご返信の際は、件名の番号を消さないでください）";
            $outbox = N::queueMail($pv->email, trim($pv->sei.($pv->mei ?? '')), $subject, $body, self::KIND, $replyTo, staff_label($u), true, false); // 実際の送信は、commit のあと（途中で失敗して巻き戻っても、二重に送らないため）
            // 追加送付は、元のメールへの返信として届ける
            if ($parent && $outbox && $parent->outbox_id && ($pid = DB::table('mail_outbox')->where('id', $parent->outbox_id)->value('message_id'))) {
                DB::table('mail_outbox')->where('id', $outbox)->update(['in_reply_to' => $pid]);
            }
            if ($files) N::attach((int) $outbox, $files); // 送った時点の写しを残す。足りない・大きすぎれば DomainException（トランザクションごと戻る）
            if ($linkId) DB::table('pv_links')->where('id', $linkId)->update(['outbox_id' => $outbox]);
            $now = now_str();
            DB::table('provider_mails')->where('id', $id)->update(['ses_id' => (int) $u->ses_id, 'provider_id' => $pv->id, 'status' => 'sent', 'to_email' => $pv->email,
                'to_name' => $pv->name.' '.trim($pv->sei.($pv->mei ?? '')).' 様', 'sent_by' => $u->id, 'sent_at' => $now, 'outbox_id' => $outbox, 'reply_token_id' => $tokenId, 'updated_at' => $now]);
            if (!$reuse) ReplyTokens::attach($tokenId, ['provider_mail_id' => $id, 'outbox_id' => $outbox, 'message_id' => $outbox ? DB::table('mail_outbox')->where('id', $outbox)->value('message_id') : null]);

            // 案内メールの返事と結果
            if ($pm->case_mail_id && ($cm = DB::table('case_mails')->find($pm->case_mail_id))) {
                if ($cm->reply === 'none') CaseMail::reply((int) $cm->case_id, (int) $cm->engineer_id, $pm->reply, null, 'ses', (int) $u->id);
                if ($pm->reply === 'interested' && !$cm->result) {
                    DB::table('case_mails')->where('id', $cm->id)->update(['result' => 'pending', 'result_by' => $u->id, 'result_at' => $now]);
                }
            }

            // v0.60.0 書類の直しの依頼：不備ありで送ったら作る（本人へ）。追加で送ったら、依頼を「追加送信済」に（本人へ）
            if ($pm->reply === 'interested' && $defects) {
                [$fixId, ] = DocFix::open($pm, $u, in_array('resume', $defects, true), in_array('careersheet', $defects, true), $pm->fix_note);
                $fixNow = DocFix::find($fixId);
                N::audit($u->id, 'doc-fix-request', DocFix::detail($fixNow, $case, $e));
                $missing = array_values(array_filter($defects, fn ($k) => empty($hasFile[$k]))); // まだアップロードされていない書類（本人への文に添える）
                $after[] = fn () => DocFix::tellEg(DocFix::find($fixId), $u, false, $missing);
            }
            if ($isDocs && $fix) {
                // 同時に取り消されたときは、送った記録ごと戻す（DomainException）
                if (!DocFix::markSent((int) $fix->id, $id)) throw new \DomainException('この書類の直しの依頼は終わっています（取り消された・もう送っています）。');
                $after[] = fn () => DocFix::tellSent(DocFix::find((int) $fix->id), $u);
            }

            // お知らせ（メールなし）
            $tail = '：'.$case->title.Ids::tag($case->code ?? null);
            if ($e && !$isDocs) {
                N::toEg((int) $e->id, 'プロバイダーへご返事を伝えました'.$tail, "案件「{$case->title}」について、担当者がプロバイダーへあなたのご返事を伝えました。", "/cases/{$case->id}", false, self::KIND);
                if ((int) $e->ses_id !== (int) $u->ses_id) {
                    // パートナーの案内の行なら、お知らせの行き先は「自社から案内したエンジニア」の表
                    $anchor = (isset($cm) && $cm && ($cm->mode ?? null) === CaseSearch::MODE_PARTNER) ? '#partner-mails' : '';
                    N::toSes((int) $e->ses_id, 'グループの案件で、貴社のエンジニアのご返事をプロバイダーへ伝えました'.$tail, "{$e->name} さんのご返事を、{$sesName}がプロバイダーへ伝えました。", "/cases/{$case->id}{$anchor}", false, self::KIND);
                }
            }
            $extra = ($files ? '｜添付：'.implode('・', array_map(fn ($f) => $f[1], $files)) : '').($defects ? '｜不備：'.implode('・', array_map(fn ($k) => EngineerDocs::KINDS[$k], $defects)) : '');
            N::audit($u->id, 'provider-mail-send', "#$id 案件 ".($case->code ?? $case->id).' → '.($pv->code ?? "プロバイダー#{$pv->id}").'（'.(CaseMail::REPLIES[$pm->reply] ?? ($isDocs ? '書類の追加送付' : $pm->reply)).'）'.$extra);
            return ['type' => 'ok', 'msg' => $pv->name.' '.$pv->sei.' 様へ'.(N::canSend() ? '送りました。' : '送る準備をしました（送信の設定が無いため、保存だけしました）。')];
        });
        } catch (\Throwable $ex) {
            // 巻き戻ったときは、作った添付の写しも消す（ファイルは巻き戻らないため）
            if ($outbox) \Illuminate\Support\Facades\Storage::disk(EngineerDocs::DISK)->deleteDirectory("mail-attachments/{$outbox}");
            throw $ex;
        }
        return $res;
    }
}
