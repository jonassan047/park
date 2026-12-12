<?php

namespace App\Services;

use App\Services\Notifier as N;
use Illuminate\Support\Facades\DB;

// SES が受けた案件を、エンジニアにメールで案内する（2026-10-16 tezzo の流れ）
// 1. 案件を登録 → 2. 候補を絞る（DB の得意分野から提案。SES が足す・外す）→ 3. メールを作る（同じ内容／個別）
// → 4. 送る（送る前に提案を出す）→ 5. 返事を記録 → 6. 書類を付けて、案件をくれた先に返す
class CaseMail
{
    const REPLIES = ['none' => '返事なし', 'interested' => '応募したい', 'question' => '質問あり', 'declined' => '見送り'];
    // 送り方（case_mails.mode）：same 同じ内容／each 個別／search エンジニア検索（v0.7.0）
    // partner＝パートナーの担当者が、自社のエンジニアに送った案内（v0.16.0）
    const MODES = ['same' => '同じ内容', 'each' => '個別', 'search' => 'エンジニア検索', 'partner' => '担当者経由'];
    const NO_PRICE = '担当者にご確認ください'; // 案内メールの単価の文が無いエンジニアに出す金額
    const PLACEHOLDERS = ['{呼び名}', '{案件名}', '{単価}', '{開始}', '{場所}', '{働き方}', '{必須}', '{確認事項}', '{必須の確認}', '{合う点}', '{送り主}', '{案件ID}'];

    // 誰が案内できるか：受注 SES の担当者だけ（v0.11.0 から、管理者は案内できない。
    // 管理者が担当者を兼ねているときは、担当者の立場でだけ案内できる）
    public static function canSend($u, $c): bool
    {
        return $u->role === 'ses' && !empty($c->source_ses_id) && (int) $c->source_ses_id === (int) $u->ses_id;
    }

    // エンジニアの画面に出す金額：そのエンジニアに届いた案内メールの単価の文（プロバイダーからの金額は出さない）。無ければ「担当者にご確認ください」
    public static function priceFor(object $c, int $engineerId): string
    {
        $t = DB::table('case_mails')->where('case_id', $c->id)->where('engineer_id', $engineerId)->orderByDesc('id')->value('price_text');
        return $t ?: self::NO_PRICE;
    }

    const PRICE_FROM_SOURCE = '受注 SES から伝えられます'; // 受注 SES ではない SES・担当者に出す、金額の欄の文

    // 受注 SES ではない SES・担当者に出す金額：自社あての紹介の依頼（送信済み・辞退していない）の新しい1件の単価の文。無ければ $fallback。
    // 受注 SES の人には、プロバイダーからの金額（無ければ「相談」）。プロバイダーからの金額は、受注 SES と管理者以外には出さない（v0.17.0）
    public static function priceForSes($u, object $c, string $fallback = self::PRICE_FROM_SOURCE): string
    {
        if (CaseHandler::canSeeMoney($u, $c)) return $c->price ? man($c->price) : '相談'; // v0.45.1 仮置き K3：紹介の依頼を受けた企業にも案件の金額
        return self::priceTextsForSes((int) $u->ses_id, [(int) $c->id])[(int) $c->id] ?? $fallback;
    }

    // 一覧用：案件の id でまとめて読む。[案件 id => 単価の文]（紹介の依頼が無い・単価の文が空の案件は入らない）
    public static function priceTextsForSes(int $sesId, array $caseIds): array
    {
        if (!$caseIds) return [];
        $out = [];
        $rows = DB::table('case_search_staff')->whereIn('case_id', $caseIds)->where('partner_ses_id', $sesId)->whereNotNull('sent_at')->whereNull('declined_at')->orderByDesc('id')->get(['case_id', 'price_text']);
        foreach ($rows as $r) if (!isset($out[(int) $r->case_id])) $out[(int) $r->case_id] = (string) $r->price_text; // 新しい1件だけ
        return array_filter($out, fn ($t) => $t !== '');
    }

    // 候補：own＝自社のエンジニア（名前が見える。SES から直接送る）、group＝グループのほかの SES の人（名前は伏せる。PARK から送る）
    public static function candidates($u, object $c, string $scope): array
    {
        $sesId = $u->role === 'ses' ? (int) $u->ses_id : null;
        // v0.45.0 ほかの企業のエンジニアは、その企業の案内・応募・これまでの返事で表示が変わらないようにする
        $list = Matcher::forCase($c->id, true, self::canSend($u, $c) ? $sesId : null);
        $sent = DB::table('case_mails')->where('case_id', $c->id)->pluck('reply', 'engineer_id')->all();
        $sentByMe = $sesId === null ? [] : DB::table('case_mails')->where('case_id', $c->id)->where('ses_id', $sesId)->pluck('reply', 'engineer_id')->all();
        $out = [];
        foreach ($list as $m) {
            $e = $m['engineer'];
            $own = $sesId === null || (int) $e->ses_id === $sesId;
            if ($scope === 'own' && !$own) continue;
            if ($scope === 'group' && $own) continue;
            if ($e->status === 'unavailable') continue;
            $out[] = $m + ['own' => $own, 'sent' => ($own ? $sent : $sentByMe)[$e->id] ?? null, 'past' => $own ? self::pastReplies($e->id) : null];
        }
        return $out;
    }

    // これまでの案内への返事（絞り込みを良くするための材料）
    public static function pastReplies(int $engineerId): array
    {
        $rows = DB::table('case_mails')->where('engineer_id', $engineerId)->get();
        $declines = DB::table('case_offers')->where('engineer_id', $engineerId)->whereNotNull('decline_reason')->pluck('decline_reason')->all();
        return ['sent' => $rows->count(), 'interested' => $rows->where('reply', 'interested')->count(), 'declined' => $rows->where('reply', 'declined')->count(),
            'reasons' => array_values(array_unique(array_merge($declines, $rows->where('reply', 'declined')->pluck('reply_note')->filter()->all())))];
    }

    public static function callName(object $e, bool $own): string
    {
        return $own ? ($e->nickname ?: $e->name) : (($e->nickname ?: ($e->initials ?: 'エンジニア')).'');
    }

    public static function defaultSubject(object $c): string
    {
        return "【案件のご案内】{$c->title}";
    }

    public static function defaultBody(): string
    {
        return "{呼び名} さん\n\nお疲れさまです。{送り主}です。\nあなたに合いそうな案件が届いたので、ご案内します。\n\n■案件：{案件名}\n■案件 ID：{案件ID}\n■単価：{単価}\n■開始：{開始}\n■場所・働き方：{場所}／{働き方}\n■必須：{必須}\n■ご確認ください：{確認事項}\n{必須の確認}\n■あなたに合う点：{合う点}\n\nご興味があれば、このメールに返信してください（条件で気になる点があれば、それも一緒に）。\n見送る場合も、理由をひとこと返信いただけると、次のご案内の参考にします。";
    }

    public static function render(string $tpl, object $c, object $e, array $score, bool $own, string $from): string
    {
        // 「エンジニアに確認」（人が確かめた文だけ。本文・元の行は入れない）。無ければ、■ご確認ください の行ごと消す
        // スキル登録に該当する項目が無い必須・尚可（印つきの行。M019）があれば、決まった文で出す。無ければ今までどおり「、」つなぎ
        $lines = array_filter(array_map('trim', preg_split('/\R/u', (string) ($c->confirm_items ?? ''))));
        $confirm = array_filter($lines, fn ($x) => \App\Support\CaseConfirm::side($x) !== null)
            ? "\n".implode("\n", \App\Support\CaseConfirm::textLines($lines, $c->code ?? null))
            : implode('、', $lines);
        // 必須のチェック漏れの確認（M020）：その人がマッチしなかった必須の項目（score の missing の「必須 …」）。全部マッチなら、行ごと消す
        // score の noCheck（チェックでマッチしなかった必須＋経歴だけでマッチした必須）があればそれ。無ければ missing の「必須 …」
        $missing = $score['noCheck'] ?? null;
        if ($missing === null) {
            $missing = [];
            foreach ($score['missing'] ?? [] as $m) if (str_starts_with((string) $m, '必須 ')) $missing[] = mb_substr((string) $m, 3);
        }
        $check = \App\Support\CaseConfirm::requiredCheck($missing, mail_url(isset($e->id) ? "/engineers/{$e->id}/skills" : '/login', isset($e->id) ? 'eg' : null), $lines);
        if ($check === '') $tpl = preg_replace('/^\{必須の確認\}[ \x{3000}]*(?:\R|$)/mu', '', $tpl) ?? $tpl;
        else $tpl = \App\Support\CaseConfirm::withSlot($tpl); // 本文に差し込みが無いときも、自動で足す
        $out = strtr($tpl, [
            '{必須の確認}' => $check,
            '{呼び名}' => self::callName($e, $own), '{案件名}' => $c->title, '{単価}' => $c->price ? man($c->price) : '相談',
            '{開始}' => $c->start_date ? fmt_date($c->start_date) : '相談', '{場所}' => $c->location ?: '—', '{働き方}' => lbl('workStyle', $c->work_style),
            '{必須}' => implode('、', skill_items($c->required_skills)) ?: '—', '{合う点}' => implode('、', array_slice($score['reasons'], 0, 4)) ?: '—', '{送り主}' => $from, '{案件ID}' => ($c->code ?? null) ?: '—',
            '{確認事項}' => $confirm,
        ]);
        if ($confirm === '') $out = preg_replace('/^■ご確認ください：[ \x{3000}]*(?:\R|$)/mu', '', $out) ?? $out;
        return $out;
    }

    // 送ったメールの本文を、担当者が読むために出すとき（v0.40.0）：本人の返事のリンク（/r/{token}/…）は「（返事のリンク）」に置き換える。
    // 担当者が開いて、本人の返事として記録されてしまわないように
    public static function hideReplyLinks(string $body): string
    {
        return preg_replace('#https?://\S+/r/[0-9a-f]{32}/\S+#', '（返事のリンク）', $body) ?? $body;
    }

    // 送る前の提案（送り過ぎ・条件のずれ・ほかの候補）
    public static function suggestions(object $c, object $e, array $score): array
    {
        $s = [];
        if ($score['score'] < Matcher::threshold()) $s[] = "点数が低め（{$score['score']}点）。送らないほうが、成約率は上がります";
        if ($score['missing']) $s[] = '足りない点：'.implode('、', $score['missing']).'。メールで経験を聞いてみてください';
        if ($c->price && $e->min_price && (float) $e->min_price > (float) $c->price) $s[] = 'エンジニアの下限の単価（'.man($e->min_price).'）が、案件（'.man($c->price).'）より高い';
        if ($c->start_date && $e->available_from && $e->available_from > $c->start_date) $s[] = 'エンジニアが動ける日（'.fmt_date($e->available_from).'）が、開始より後';
        if ($e->status === 'working') $s[] = '今は稼働中です';
        if (!$e->self_confirmed_at) $s[] = 'エンジニアが登録の内容をまだ確認していないので、応募は確認のあとになります';
        $p = self::pastReplies($e->id);
        if ($p['declined'] >= 2) $s[] = "これまでの案内を{$p['declined']}回見送っています".($p['reasons'] ? '（'.implode('、', array_slice($p['reasons'], 0, 3)).'）' : '');
        return $s;
    }

    // 送る。$items は [engineer_id => ['subject' => ..., 'body' => ...]]
    public static function send($u, object $c, array $items, string $mode): int
    {
        $sesId = $u->role === 'ses' ? (int) $u->ses_id : null;
        $n = 0;
        $idxs = Matcher::skillIndexMany(array_keys($items)); // 人数によらず、まとめて読む
        $exps = SkillChecks::expMany(array_keys($items));
        foreach ($items as $eid => $it) {
            // 仮登録・停止中・退会済・所属の会社が参加中でない人には送らない（配信 Workflow::distribute と同じ決まり）
            $e = Registration::usableEngineers(DB::table('engineers')->where('id', (int) $eid)
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('ses_companies')->whereColumn('ses_companies.id', 'engineers.ses_id')->where('ses_companies.status', 'active')))->first();
            if (!$e || DB::table('case_mails')->where('case_id', $c->id)->where('engineer_id', $e->id)->exists()) continue;
            $own = $sesId === null || (int) $e->ses_id === $sesId;
            $score = Matcher::score($c, $e, $idxs[$e->id] ?? [], $exps[$e->id] ?? []);
            $body = (string) $it['body'];
            // 返事のリンク：押すだけで PARK に記録され、送った人に知らせが届く（メールで返信してもよい）
            $token = bin2hex(random_bytes(16));
            // 返信先のトークン（v0.12.0）：返ってきたメールを、どの案内メールへの返事か探すための印。件名と本文にも入れる
            $inbound = Inbound::enabled(); // 受信が使えるときだけ、返信先を PARK にも向ける（使えないのに変えると、返信が誰にも届かない）
            [$tokenId, $replyToken] = ReplyTokens::issue(ReplyTokens::KIND_CASE_MAIL, (int) $c->id, $sesId, (int) $e->id, $inbound);
            $note = $own
                ? ($inbound ? "\n※このメールに返信すると、担当者と PARK に届きます。" : "\n※このメールに返信しても、担当者に届きます。")
                : ($inbound ? "\n※このメールに返信すると、PARK を通して案件の担当者に届きます。署名などの個人の連絡先は書かなくてかまいません。"
                    : "\n※PARK のグループの案件です。このメールへの返信は担当者に届かないので、上のリンクからお願いします。");
            $body .= "\n\n▼ご返事はこちらから（PARK にエンジニアとしてログインして答えます）\n"
                ."応募したい：".mail_url("/r/$token/interested", 'eg')."\n質問がある：".mail_url("/r/$token/question", 'eg')."\n見送る　　：".mail_url("/r/$token/declined", 'eg')
                .$note
                // PARK の画面で案件を開き、担当者への質問や応募ができるように（v0.10.0）
                ."\n\n▼案件の詳細（PARK にログインして見られます。担当者への質問もここから）\n".mail_url("/cases/{$c->id}", 'eg')
                ."\n▼あなたに届いた案件の一覧\n".mail_url('/eg/offers', 'eg')
                // 返信を探すための印（件名にも付ける）。消さないでもらう
                ."\n\n――――――――――\n［システム伝達項目・消さないでください］\n案内番号：PARK-".ReplyTokens::tagOf($replyToken)."\n案件 ID：".(($c->code ?? null) ?: '—');
            $to = $e->email ?: DB::table('users')->where('engineer_id', $e->id)->value('email');
            $ownReply = $own && $sesId ? $u->email : null; // 自社のエンジニアの返信は、送った担当者にも届ける
            $replyTo = $inbound ? Inbound::replyAddress($replyToken).($ownReply ? ', '.$ownReply : '') : $ownReply;
            $mark = ReplyTokens::subjectMark($replyToken);
            $subject = (string) $it['subject'];
            $sendSubject = str_contains($subject, $mark) ? $subject : rtrim($subject).' '.$mark;
            $outbox = N::queueMail($to, $e->name, $sendSubject, $body, 'case-mail', $replyTo, $u->role === 'admin' ? admin_sender($u) : null);
            $mailId = DB::table('case_mails')->insertGetId(['case_id' => $c->id, 'engineer_id' => $e->id, 'ses_id' => $sesId, 'sent_by' => $u->id, 'route' => $own ? 'own' : 'group', 'mode' => $mode,
                'subject' => $subject, 'body' => $body, 'score' => $score['score'], 'suggest' => implode(' / ', self::suggestions($c, $e, $score)), 'outbox_id' => $outbox, 'sent_at' => now_str(), 'token' => $token,
                // 検索から送ったとき、メールの「ご確認ください」に入れた項目（返事の画面で、お答えを必須にするのに使う）
                'confirm_items' => !empty($it['confirm']) ? implode("\n", $it['confirm']) : null,
                // v0.40.0 その人の「必須の確認」に出した名前と、尚可の項目名（「応募したい」のフォームが、メールと同じ項目を出すのに使う）
                // 渡されたとき（検索から送ったとき）は、空でも空の文字で残す（空＝全部マッチ・尚可なし。null は「前の版で送った」）
                'missing_items' => array_key_exists('missing', $it) ? implode("\n", (array) $it['missing']) : null,
                'pref_items' => array_key_exists('pref', $it) ? implode("\n", (array) $it['pref']) : null,
                // 送った単価の文（EG の画面に出す金額。本文の「■単価：」の行。v0.16.0）。画面の渡し方が無いときは本文から読む
                'price_text' => array_key_exists('price_text', $it) ? $it['price_text'] : CaseSearch::priceTextOf($body)]);
            ReplyTokens::attach($tokenId, ['case_mail_id' => $mailId, 'outbox_id' => $outbox, 'message_id' => $outbox ? DB::table('mail_outbox')->where('id', $outbox)->value('message_id') : null]);
            // 本人が PARK の画面からも見られるように（応募・見送りもできる）
            if (!DB::table('case_offers')->where('case_id', $c->id)->where('engineer_id', $e->id)->exists()) {
                DB::table('case_offers')->insert(['case_id' => $c->id, 'engineer_id' => $e->id, 'score' => $score['score'], 'reasons' => implode(' / ', $score['reasons']),
                    'missing' => implode(' / ', $score['missing']), 'sent_by' => $u->id, 'sent_at' => now_str()]);
            }
            // PARK のお知らせ（ベル）にも出す。メールは案内メールが行くので、お知らせからは送らない（v0.10.0）
            N::toEg($e->id, "案件のご案内が届きました：{$c->title}".Ids::tag($c->code ?? null), "案件「{$c->title}」のご案内が届きました。案件の詳細から、担当者への質問や応募ができます。", "/cases/{$c->id}", false, 'offer');
            if (!$own) {
                N::toSes($e->ses_id, "グループの案件が、貴社のエンジニアに届きました：{$c->title}".Ids::tag($c->code), "{$e->name} さんに、グループの案件「{$c->title}」のご案内が届きました。", "/cases/{$c->id}", true, 'offer-ses');
            }
            $n++;
        }
        N::audit($u->id, 'case-mail', "{$c->title} → {$n}名（".(self::MODES[$mode] ?? '同じ内容').'）');
        return $n;
    }

    // 返事を記録する（SES が受けた返信を入れる／本人が PARK の画面で応募・見送り）
    // $by は記録した人の users.id（メールのリンクからの返事は空）
    public static function reply(int $caseId, int $engineerId, string $reply, ?string $note, string $via, ?int $by = null): void
    {
        if (!isset(self::REPLIES[$reply])) return;
        $q = fn () => DB::table('case_mails')->where('case_id', $caseId)->where('engineer_id', $engineerId);
        $q()->update(['reply' => $reply, 'reply_note' => $note, 'reply_via' => $via, 'replied_at' => now_str()]);
        if ($reply !== 'interested') ReplyCheck::clearFor($caseId, $engineerId); // v0.39.0 返事が変わったら、新しい答えで精査し直す
        $mailId = $q()->orderByDesc('id')->value('id');
        if (!$mailId) return;
        // 返事の履歴（v0.27.0）：上書きせずに足す。同じ企業のやり取りで、返事と要点が前と同じなら足さない。
        // ses_id は、どの企業のやり取りか。ふつうはエンジニアの今の所属。
        // 移ったあとに、前の企業が自社で送った案内に記録するときは、前の企業
        $sesId = (int) DB::table('engineers')->where('id', $engineerId)->value('ses_id') ?: null;
        if ($via === 'ses' && $by) {
            $from = (int) DB::table('users')->where('id', $by)->value('ses_id');
            if ($from && $from !== $sesId && $q()->where('route', 'own')->where('ses_id', $from)->exists()) $sesId = $from;
        }
        $last = DB::table('case_mail_replies')->where('case_id', $caseId)->where('engineer_id', $engineerId)->where('ses_id', $sesId)->orderByDesc('id')->first();
        if ($last && $last->reply === $reply && (string) $last->note === (string) $note) return;
        DB::table('case_mail_replies')->insert(['case_id' => $caseId, 'engineer_id' => $engineerId, 'ses_id' => $sesId, 'case_mail_id' => $mailId,
            'reply' => $reply, 'note' => $note, 'via' => $via, 'user_id' => $by, 'created_at' => now_str()]);
    }

    // 今ある返事を、履歴に1件ずつ写す（案件×エンジニアごとに、返事のある新しい1通）。戻り：写した件数。
    // migrate は同じ処理を自分の中に持つ（こちらはテスト用）
    public static function copyReplies(): int
    {
        $ids = DB::table('case_mails')->where('reply', '!=', 'none')->groupBy('case_id', 'engineer_id')->selectRaw('max(id) as id')->pluck('id');
        $n = 0;
        foreach ($ids->chunk(200) as $chunk) {
            foreach (DB::table('case_mails')->whereIn('id', $chunk->all())->orderBy('id')->get() as $m) {
                $at = $m->replied_at ?: $m->sent_at;
                // どの企業のやり取りか：自社で送った案内は送った企業。ほかは今の所属（返事のあとに移っていたら、分からないので空＝どの画面にも出さない）
                if ($m->route === 'own' && $m->ses_id) $sesId = $m->ses_id;
                else $sesId = DB::table('audit_log')->where('action', Affiliation::KIND)->where('detail', 'like', '%エンジニア #'.$m->engineer_id.'：%')->where('at', '>=', $at)->exists()
                    ? null : DB::table('engineers')->where('id', $m->engineer_id)->value('ses_id');
                DB::table('case_mail_replies')->insert(['case_id' => $m->case_id, 'engineer_id' => $m->engineer_id, 'ses_id' => $sesId, 'case_mail_id' => $m->id,
                    'reply' => $m->reply, 'note' => $m->reply_note, 'via' => $m->reply_via, 'user_id' => null, 'created_at' => $at]);
                $n++;
            }
        }
        return $n;
    }
}
