<?php

namespace App\Services;

use App\Services\Notifier as N;
use Illuminate\Support\Facades\DB;

// v0.60.0 書類の直しの依頼。応募メールで「不備あり」にした書類を、本人（エンジニア）に直してもらい、直ったら追加でプロバイダーへ送る。
// v0.60.1 本人は、直したファイルをアップロードして報告する（PARK の登録を直して書き出す形はやめた）。
// 状態：requested（修正依頼中）→ reported（修正報告済）→ sent（追加送信済）。取り消しは cancelled。
// 案件×エンジニアで、開いている依頼（requested・reported）は1つだけ。担当企業の担当者だけが進める（管理者は読むだけ）。
class DocFix
{
    const KIND = 'doc-fix';                     // お知らせ・メールの種類
    const STATUSES = ['requested' => '修正依頼中', 'reported' => '修正報告済（確認待ち）', 'sent' => '追加送信済', 'cancelled' => '取り消し'];
    const OPEN = ['requested', 'reported'];     // 開いている依頼
    const MAX_NOTE = 1000;                      // 不備の内容の字数
    const MAX_EG_NOTE = 500;                    // 本人のひとことの字数

    // ---------- 探す・見える ----------

    public static function find(int $id): ?object
    {
        return DB::table('doc_fix_requests')->find($id);
    }

    public static function openFor(int $caseId, int $egId): ?object
    {
        return DB::table('doc_fix_requests')->where('case_id', $caseId)->where('engineer_id', $egId)->whereIn('status', self::OPEN)->orderByDesc('id')->first();
    }

    // 開いている依頼があればそれ、無ければ最後の依頼
    public static function lastFor(int $caseId, int $egId): ?object
    {
        return self::openFor($caseId, $egId)
            ?? DB::table('doc_fix_requests')->where('case_id', $caseId)->where('engineer_id', $egId)->orderByDesc('id')->first();
    }

    // 応募メール（または追加送付のメール）に結び付く依頼
    public static function forMail(object $pm): ?object
    {
        if (!empty($pm->doc_fix_id)) return self::find((int) $pm->doc_fix_id);
        return DB::table('doc_fix_requests')->where('provider_mail_id', $pm->id)->orderByDesc('id')->first();
    }

    // 操作できるのは、今の担当企業の担当者で、依頼の企業と同じときだけ（移籍前の依頼は動かさない）
    public static function canEdit($u, object $fix): bool
    {
        return CaseHandler::isHandler($u, (int) $fix->case_id, (int) $fix->engineer_id) && (int) $fix->ses_id === (int) $u->ses_id;
    }

    public static function docsText(object $fix): string
    {
        $names = array_filter([$fix->resume ? EngineerDocs::KINDS['resume'] : null, $fix->careersheet ? EngineerDocs::KINDS['careersheet'] : null]);
        return implode('・', $names);
    }

    // ---------- 依頼を作る・足す（応募メールを送るトランザクションの中から） ----------

    // 不備ありで送ったとき。開いている依頼があれば、書類の種類と不備の内容を足す。戻り：[依頼の id, 頼んだ回数]
    public static function open(object $pm, $u, bool $resume, bool $careersheet, ?string $note): array
    {
        $now = now_str();
        $note = trim((string) $note);
        $cur = DB::table('doc_fix_requests')->where('case_id', $pm->case_id)->where('engineer_id', $pm->engineer_id)->where('ses_id', (int) $u->ses_id)->whereIn('status', self::OPEN)->lockForUpdate()->orderByDesc('id')->first();
        if ($cur) {
            $times = (int) $cur->times + ($cur->status === 'reported' ? 1 : 0);
            $merged = $cur->note && $note !== '' ? $cur->note."\n".$note : ($note !== '' ? $note : $cur->note);
            // v0.60.1 「依頼のあとにアップロードした」の基準を新しくするため、足したときも頼んだ日時・人を更新する
            DB::table('doc_fix_requests')->where('id', $cur->id)->update(['resume' => $cur->resume || $resume, 'careersheet' => $cur->careersheet || $careersheet, 'note' => $merged,
                'status' => 'requested', 'provider_mail_id' => $pm->id, 'times' => $times, 'requested_by' => $u->id, 'requested_at' => $now, 'updated_at' => $now]);
            return [(int) $cur->id, $times];
        }
        $id = (int) DB::table('doc_fix_requests')->insertGetId(['case_id' => $pm->case_id, 'engineer_id' => $pm->engineer_id, 'ses_id' => (int) $u->ses_id, 'provider_mail_id' => $pm->id,
            'resume' => $resume, 'careersheet' => $careersheet, 'note' => $note !== '' ? $note : null, 'status' => 'requested', 'requested_by' => $u->id, 'requested_at' => $now,
            'times' => 1, 'created_at' => $now, 'updated_at' => $now]);
        return [$id, 1];
    }

    // 追加のメールを送ったとき（送るトランザクションの中から）。開いていなければ false
    public static function markSent(int $fixId, int $pmId): bool
    {
        return (bool) DB::table('doc_fix_requests')->where('id', $fixId)->whereIn('status', self::OPEN)
            ->update(['status' => 'sent', 'followup_mail_id' => $pmId, 'sent_at' => now_str(), 'updated_at' => now_str()]);
    }

    // ---------- 本人（エンジニア）の操作 ----------

    // 依頼した書類の種類
    public static function kindsOf(object $fix): array
    {
        return array_values(array_filter(EngineerDocs::OFFICIAL_KINDS, fn ($k) => !empty($fix->{$k})));
    }

    // v0.60.1 依頼のあと（頼んだ日時より後）にアップロードされた正式な書類。依頼した書類ごとに、新しい順。戻り：[種類 => 行の一覧]
    public static function uploadedSince(object $fix): array
    {
        $out = [];
        foreach (self::kindsOf($fix) as $k) {
            $out[$k] = EngineerDocs::official((int) $fix->engineer_id, $k)->filter(fn ($f) => (string) $f->created_at > (string) $fix->requested_at)->values();
        }
        return $out;
    }

    // v0.60.1 依頼の画面からのアップロード（依頼中だけ。種類は依頼した書類のどれか）
    public static function upload($u, object $fix, \Illuminate\Http\UploadedFile $file, string $kind, ?string $title): array
    {
        if ($fix->status !== 'requested') return ['type' => 'bad', 'msg' => 'この依頼は、いまはアップロードできません。'];
        if (!in_array($kind, self::kindsOf($fix), true)) return ['type' => 'bad', 'msg' => '依頼されていない書類です。'];
        $case = DB::table('cases')->find($fix->case_id);
        $title = trim((string) $title) !== '' ? trim((string) $title) : EngineerDocs::KINDS[$kind].'（'.($case->code ?? '案件').' の直し）';
        EngineerDocs::store((int) $fix->engineer_id, $file, $kind, $title, $u);
        return ['type' => 'ok', 'msg' => EngineerDocs::KINDS[$kind].'をアップロードしました。'];
    }

    public static function report($u, object $fix, ?string $note): array
    {
        $note = trim((string) $note);
        if (mb_strlen($note) > self::MAX_EG_NOTE) return ['type' => 'bad', 'msg' => 'ひとことは '.self::MAX_EG_NOTE.' 字までにしてください。'];
        if ($fix->status === 'reported') return ['type' => 'bad', 'msg' => 'もう報告しています。'];
        if ($fix->status !== 'requested') return ['type' => 'bad', 'msg' => 'この依頼は終わっています。'];
        // 依頼した書類が、すべて依頼のあとにアップロードされていること
        $up = self::uploadedSince($fix);
        foreach ($up as $k => $rows) {
            if ($rows->isEmpty()) return ['type' => 'bad', 'msg' => EngineerDocs::KINDS[$k].'がまだアップロードされていません。アップロードしてから押してください。'];
        }
        $now = now_str();
        $done = DB::table('doc_fix_requests')->where('id', $fix->id)->where('status', 'requested')
            ->update(['status' => 'reported', 'eg_note' => $note !== '' ? $note : null, 'reported_by' => $u->id, 'reported_at' => $now, 'updated_at' => $now]);
        if (!$done) return ['type' => 'bad', 'msg' => 'もう報告しています。'];
        $fix = self::find((int) $fix->id);
        $case = DB::table('cases')->find($fix->case_id);
        $e = DB::table('engineers')->find($fix->engineer_id);
        N::audit($u->id, 'doc-fix-report', self::detail($fix, $case, $e));
        // 担当企業の担当者に知らせる（案件を振った企業には出さない）
        $link = $fix->provider_mail_id ? "/provider-mails/{$fix->provider_mail_id}#doc-fix" : '/ses/applications';
        $names = [];
        foreach ($up as $rows) $names[] = $rows->first()->filename;
        $body = id_title($e->code, $e->name)." さんが、案件「{$case->title}」の".self::docsText($fix)."の直したファイルをアップロードしました。\n"
            .'アップロードしたファイル：'.implode('、', $names)."\n"
            .($note !== '' ? "本人のひとこと：{$note}\n" : '')."書類を確かめて、プロバイダーへ追加で送ってください。";
        foreach (CaseHandler::staff((int) $fix->case_id, (int) $fix->engineer_id) as $s) {
            N::notify((int) $s->id, '書類を直しました：'.$case->title.Ids::tag($case->code ?? null), $body, $link, true, self::KIND, 'ses');
        }
        return ['type' => 'ok', 'msg' => '担当者に知らせました。'];
    }

    // ---------- 担当者の操作 ----------

    // 追加送付の下書きを作る（同じ依頼の下書きが残っていれば、それを開く）。戻り：type・msg・id
    public static function followup($u, object $fix): array
    {
        return DB::transaction(function () use ($u, $fix) {
            $f = DB::table('doc_fix_requests')->where('id', $fix->id)->lockForUpdate()->first();
            if (!$f || !in_array($f->status, self::OPEN, true)) return ['type' => 'bad', 'msg' => 'この依頼は終わっています。', 'id' => null];
            $existing = DB::table('provider_mails')->where('doc_fix_id', $f->id)->where('status', 'draft')->orderBy('id')->value('id');
            if ($existing) return ['type' => 'ok', 'msg' => '', 'id' => (int) $existing];
            return ['type' => 'ok', 'msg' => '追加のメールの下書きを作りました。', 'id' => ProviderReply::draftDocs($u, $f)];
        });
    }

    // 修正報告済の依頼を、もう一度頼む
    public static function rerequest($u, object $fix, ?string $note): array
    {
        $note = trim((string) $note);
        if (mb_strlen($note) > self::MAX_NOTE) return ['type' => 'bad', 'msg' => '不備の内容は '.self::MAX_NOTE.' 字までにしてください。'];
        if ($fix->status !== 'reported') return ['type' => 'bad', 'msg' => 'もう頼んでいるか、終わっている依頼です。'];
        $now = now_str();
        $done = DB::table('doc_fix_requests')->where('id', $fix->id)->where('status', 'reported')
            ->update(['status' => 'requested', 'times' => (int) $fix->times + 1, 'note' => $note !== '' ? $note : $fix->note, 'requested_by' => $u->id, 'requested_at' => $now, 'updated_at' => $now]);
        if (!$done) return ['type' => 'bad', 'msg' => 'もう頼んでいるか、終わっている依頼です。'];
        $fix = self::find((int) $fix->id);
        N::audit($u->id, 'doc-fix-rerequest', self::detail($fix, null, null));
        self::tellEg($fix, $u, true);
        return ['type' => 'ok', 'msg' => 'もう一度、直しをお願いしました。'];
    }

    public static function cancel($u, object $fix): array
    {
        $now = now_str();
        $done = DB::table('doc_fix_requests')->where('id', $fix->id)->whereIn('status', self::OPEN)
            ->update(['status' => 'cancelled', 'closed_by' => $u->id, 'closed_at' => $now, 'updated_at' => $now]);
        if (!$done) return ['type' => 'bad', 'msg' => 'この依頼は終わっています。'];
        // 追加送付の下書きが残っていれば、一緒に取りやめる
        DB::table('provider_mails')->where('doc_fix_id', $fix->id)->where('reply', ProviderReply::REPLY_DOCS)->where('status', 'draft')
            ->update(['status' => 'discarded', 'note' => '依頼を取り消したため', 'updated_by' => $u->id, 'updated_at' => $now]);
        $fix = self::find((int) $fix->id);
        $case = DB::table('cases')->find($fix->case_id);
        N::audit($u->id, 'doc-fix-cancel', self::detail($fix, $case, null));
        N::toEg((int) $fix->engineer_id, '書類の直しのお願いを取り消しました：'.$case->title.Ids::tag($case->code ?? null),
            "案件「{$case->title}」の書類の直しのお願いは、取り消されました。直さなくて大丈夫です。", "/eg/doc-fixes/{$fix->id}", false, self::KIND, (int) $u->id);
        return ['type' => 'ok', 'msg' => '依頼を取り消しました。'];
    }

    // ---------- お知らせ ----------

    // 本人への「直しのお願い」（ベル＋メール）。もう一度のときは「（n回目）」。本文に、プロバイダーの名前は出さない
    // $missing：まだアップロードされていなかった書類の種類（本文に「まだアップロードされていません」と添える）
    public static function tellEg(object $fix, $u, bool $again = false, array $missing = []): void
    {
        $case = DB::table('cases')->find($fix->case_id);
        $n = (int) $fix->times;
        $head = '書類の直しのお願い'.($again || $n > 1 ? "（{$n}回目）" : '');
        $note = trim(UpperFlow::scrubForHome((string) $fix->note, $case));
        $none = implode('', array_map(fn ($k) => EngineerDocs::KINDS[$k]."は、まだアップロードされていません。\n", array_filter($missing, fn ($k) => isset(EngineerDocs::KINDS[$k]))));
        $body = "案件「{$case->title}」について、".self::docsText($fix)."に直してほしいところがあります。\n\n"
            .($note !== '' ? "不備の内容：\n{$note}\n\n" : '')
            .($none !== '' ? $none."\n" : '')
            .'担当者：'.staff_label($u)."\n\n".self::docsText($fix)."のファイルを直して（まだ上げていなければ用意して）アップロードし、画面の［アップロードしました］を押してください。";
        N::toEg((int) $fix->engineer_id, $head.'：'.$case->title.Ids::tag($case->code ?? null), $body, "/eg/doc-fixes/{$fix->id}", true, self::KIND, (int) $u->id);
    }

    // 追加のメールを送ったことを、本人に知らせる（ベルだけ）
    public static function tellSent(object $fix, $u): void
    {
        $case = DB::table('cases')->find($fix->case_id);
        N::toEg((int) $fix->engineer_id, '書類をプロバイダーへ送りました：'.$case->title.Ids::tag($case->code ?? null),
            "案件「{$case->title}」の修正した書類を、担当者がプロバイダーへ送りました。", "/eg/doc-fixes/{$fix->id}", false, self::KIND, (int) $u->id);
    }

    // 監査ログの詳細
    public static function detail(object $fix, ?object $case, ?object $e): string
    {
        $case ??= DB::table('cases')->find($fix->case_id);
        $e ??= DB::table('engineers')->find($fix->engineer_id);
        return "依頼 #{$fix->id} 案件 ".($case->code ?? $fix->case_id).' '.($e->code ?? "EG#{$fix->engineer_id}").'（'.self::docsText($fix).'）';
    }

    // ---------- 今やること（Todo から） ----------

    public static function sesTodos(int $sesId): array
    {
        $out = [];
        $rows = DB::table('doc_fix_requests as f')->join('cases as c', 'c.id', '=', 'f.case_id')->join('engineers as e', 'e.id', '=', 'f.engineer_id')
            ->where('f.ses_id', $sesId)->whereIn('f.status', self::OPEN)->orderBy('f.id')
            ->select('f.id', 'f.case_id', 'f.engineer_id', 'f.status', 'f.provider_mail_id', 'c.title', 'c.code as case_code', 'e.code as eg_code', 'e.name as eg_name')->get();
        foreach ($rows as $f) {
            if (CaseHandler::sesFor((int) $f->case_id, (int) $f->engineer_id) !== $sesId) continue; // 移籍した人の依頼は、前の企業に出さない
            $url = $f->provider_mail_id ? "/provider-mails/{$f->provider_mail_id}#doc-fix" : '/provider-mails';
            $who = id_title($f->eg_code, $f->eg_name);
            $out[] = $f->status === 'reported'
                ? ['text' => "{$who} さん「{$f->title}」".Ids::tag($f->case_code).'：書類の直しの報告が届きました', 'do' => '書類を確かめて、プロバイダーへ追加で送る', 'url' => $url]
                : ['text' => "{$who} さん「{$f->title}」".Ids::tag($f->case_code).'：書類の直し待ち', 'do' => '本人に声をかける（直っていれば追加で送れます）', 'url' => $url];
        }
        return $out;
    }

    public static function egTodos(int $engineerId): array
    {
        $out = [];
        $rows = DB::table('doc_fix_requests as f')->join('cases as c', 'c.id', '=', 'f.case_id')->where('f.engineer_id', $engineerId)->where('f.status', 'requested')
            ->orderBy('f.id')->select('f.id', 'c.title', 'c.code as case_code')->get();
        foreach ($rows as $f) $out[] = ['text' => "書類の直しのお願い「{$f->title}」".Ids::tag($f->case_code), 'do' => '直したファイルをアップロードして、［アップロードしました］を押す', 'url' => "/eg/doc-fixes/{$f->id}"];
        return $out;
    }
}
