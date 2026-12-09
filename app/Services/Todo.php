<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

// ホームのいちばん上の「今やること」。上から片付ければ、仕事が終わるように並べる。
// 1件は ['text' => 何のことか, 'do' => 何をするか, 'url' => 押すと開く画面]
class Todo
{
    public static function for($u): array
    {
        return match ($u->role) {
            'admin' => self::admin(),
            'ses' => self::ses((int) $u->ses_id, $u->engineer_id ? (int) $u->engineer_id : null),
            'eg' => self::eg((int) $u->engineer_id),
            default => [],
        };
    }

    private static function item(string $text, string $do, string $url): array
    {
        return compact('text', 'do', 'url');
    }

    // 応募のうち、次の手を打つ必要があるもの（SES・管理者で共通）
    private static function pipeline($q): array
    {
        $out = [];
        $weekAgo = date('Y-m-d H:i:s', strtotime('-3 days'));
        foreach ((clone $q)->where('a.status', 'submitted')->where('a.updated_at', '<', $weekAgo)->get() as $a) {
            $out[] = self::item("{$a->eg_name} さん「{$a->title}」：応募メールを送って3日たちました", '先方の返事を確かめる（面談依頼が来たら記録）', "/applications/{$a->id}");
        }
        $now = now_str();
        $ivs = DB::table('interviews as iv')->joinSub((clone $q)->select('a.id', 'c.title', 'e.name as eg_name'), 'x', 'x.id', '=', 'iv.application_id')
            ->where('iv.result', 'pending')->whereNull('iv.stage') // 上位調整の面談は、上位調整の「やること」で出す（v0.44.0）
            ->whereNotNull('iv.scheduled_at')->where('iv.scheduled_at', '<', $now)->select('iv.id', 'x.title', 'x.eg_name')->get();
        foreach ($ivs as $iv) $out[] = self::item("{$iv->eg_name} さん「{$iv->title}」：面談が終わりました", '結果を記録する', "/interviews/{$iv->id}");
        return $out;
    }

    private static function apps()
    {
        return DB::table('applications as a')->join('cases as c', 'c.id', '=', 'a.case_id')->join('engineers as e', 'e.id', '=', 'a.engineer_id')
            ->select('a.*', 'c.title', 'e.name as eg_name');
    }

    // SES の「今やること」は、ダッシュボードから外し、その件が起きた過程のタブの画面に出す（2026-11-28 TEZZO）。
    // 行き先の URL でタブを決める。どれにも当たらないものは「連絡・問合せ」
    public static function area(string $url): string
    {
        foreach (['cases' => ['/cases', '/provider-mails'], 'apps' => ['/applications', '/interviews'], 'contracts' => ['/contracts', '/invoices', '/ses/contracts', '/ses/invoices'], 'engineers' => ['/engineers']] as $area => $prefixes) {
            foreach ($prefixes as $pre) if ($url === $pre || str_starts_with($url, $pre.'/') || str_starts_with($url, $pre.'#')) return $area;
        }
        return 'contact';
    }

    public static function sesArea($u, string $area): array
    {
        if (!$u || $u->role !== 'ses') return [];
        return array_values(array_filter(self::for($u), fn ($t) => self::area($t['url']) === $area));
    }

    public static function ses(int $sesId, ?int $ownEngineerId = null): array
    {
        $out = [];
        $s = DB::table('ses_companies')->find($sesId);
        // 案内メールの返事
        // 受注 SES は、パートナー経由（mode=partner）以外の分。パートナー側の分は、下の「自社から案内したエンジニア」（v0.17.0）
        $mails = DB::table('case_mails as m')->join('cases as c', 'c.id', '=', 'm.case_id')->join('engineers as e', 'e.id', '=', 'm.engineer_id')
            ->where('c.status', 'open')
            ->where('c.source_ses_id', $sesId)->where(fn ($b) => $b->whereNull('m.mode')->orWhere('m.mode', '!=', CaseSearch::MODE_PARTNER))
            ->select('m.*', 'c.title', 'e.name', 'e.initials', 'e.ses_id as eg_ses_id')->get();
        $applied = DB::table('applications')->whereIn('case_id', $mails->pluck('case_id')->unique()->all())->get(['case_id', 'engineer_id'])
            ->map(fn ($a) => $a->case_id.'-'.$a->engineer_id)->all();
        foreach ($mails as $m) {
            if (in_array($m->case_id.'-'.$m->engineer_id, $applied)) continue;
            // 自社のエンジニアかは、案内メールの記録の route ではなく、エンジニアの今の会社で決める
            $who = (int) $m->eg_ses_id === $sesId ? $m->name : ($m->initials ?: 'グループの人');
            if ($m->reply === 'interested') $out[] = self::item("{$who} さんが「応募したい」：{$m->title}", '履歴書・業務経歴書を添えて、応募メールを先方に送り、「応募する」を押す', "/cases/{$m->case_id}#mails");
            if ($m->reply === 'question') $out[] = self::item("{$who} さんから質問：{$m->title}", ($m->reply_note ?: '内容を確かめて').'。答えて、返事を記録する', "/cases/{$m->case_id}#mails");
        }
        // パートナー側：自社から案内して、最後の結果が未記録の人（案件が終わっても、記録するまで残る。v0.17.0）。1人につき、上から最初に当たる1つ
        $partner = DB::table('case_mails as m')->join('cases as c', 'c.id', '=', 'm.case_id')->join('engineers as e', 'e.id', '=', 'm.engineer_id')
            ->where('m.mode', CaseSearch::MODE_PARTNER)->where('m.ses_id', $sesId)->whereNull('m.outcome')->orderBy('m.id')
            ->select('m.*', 'c.title', 'c.status as case_status', 'e.name', 'e.initials', 'e.ses_id as eg_ses_id')->get();
        foreach ($partner as $m) {
            $who = (int) $m->eg_ses_id === $sesId ? $m->name : ($m->initials ?: 'エンジニア');
            $link = "/cases/{$m->case_id}#partner-mails";
            if (in_array($m->result, ['passed', 'failed'], true)) $out[] = self::item("{$who} さん：先方の結果が出ました（{$m->title}）", '最後の結果（成約／不成約）を記録する', $link);
            elseif (in_array($m->case_status, ['filled', 'closed'], true)) $out[] = self::item("{$who} さん：案件が終わりました（{$m->title}）", '最後の結果を記録する', $link);
            elseif ($m->reply === 'interested' && !$m->handoff_at) $out[] = self::item("{$who} さんが「応募する」：{$m->title}", '受注 SES に提案を頼む', $link);
            elseif ($m->reply === 'declined') $out[] = self::item("{$who} さんが見送り：{$m->title}", '最後の結果（不成約）を記録する', $link);
            elseif ($m->reply === 'question') $out[] = self::item("{$who} さんから質問：{$m->title}", ($m->reply_note ?: '内容を確かめて').'。答えて、返事を記録する', $link);
            elseif ($m->reply === 'none') $out[] = self::item("{$who} さんの返事待ち：{$m->title}", '返事が来たら記録する', $link);
            else $out[] = self::item("{$who} さん：先方の結果待ち（{$m->title}）", '先方の結果待ち（受注 SES から届きます）', $link); // 提案を頼んだあと
        }
        // 受注 SES：パートナーから提案を頼まれて、プロバイダーへの返信をまだ送っていない人
        $handoffs = DB::table('case_mails as m')->join('cases as c', 'c.id', '=', 'm.case_id')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->join('ses_companies as p', 'p.id', '=', 'm.ses_id')
            ->where('m.mode', CaseSearch::MODE_PARTNER)->whereNotNull('m.handoff_at')->whereNull('m.outcome')->where('c.source_ses_id', $sesId)->where('c.status', 'open')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('provider_mails as pm')->whereColumn('pm.case_mail_id', 'm.id')->where('pm.status', 'sent'))
            ->orderBy('m.handoff_at')->select('m.case_id', 'c.title', 'e.initials', 'p.name as partner_name')->get();
        foreach ($handoffs as $h) $out[] = self::item('提案の依頼：'.($h->initials ?: 'エンジニア')."（{$h->partner_name}）{$h->title}", 'プロバイダーへの返信を作って送る', "/cases/{$h->case_id}#staffreq");
        // 自社が受注 SES で、まだ誰にも案内していない案件
        $cases = DB::table('cases as c')->where('c.source_ses_id', $sesId)->where('c.status', 'open')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('case_mails')->whereColumn('case_mails.case_id', 'c.id'))->get();
        foreach ($cases as $c) $out[] = self::item("新しい案件「{$c->title}」", 'エンジニアに案内する', "/cases/{$c->id}/mail");
        // 案件のやり取り：エンジニアの未読の発言
        foreach (CaseThread::unreadForSes($sesId, $ownEngineerId) as $t) $out[] = self::item(CaseThread::egNameRow($sesId, $t)." さんから案件の質問：{$t->title}", '読んで返事をする', "/cases/{$t->case_id}/threads/{$t->engineer_id}");
        // 案内メールへの返信メール（読んでいないもの。v0.12.0）
        foreach (Inbound::unreadForSes($sesId) as $i) {
            if (($i->sender_kind ?? 'eg') === 'provider') {
                $out[] = self::item(($i->provider_name ?: 'プロバイダー')." から返信：{$i->case_title}", '読んで、先方の結果を登録する', "/inbound/{$i->id}");
                continue;
            }
            if (($i->sender_kind ?? 'eg') === 'extra') {
                $who = ($i->extra_name ?? null) ?: '追加の宛先';
                $out[] = self::item(($who === '追加の宛先' ? $who : "追加の宛先（{$who}）")." から返信メール：{$i->case_title}", '読んで、必要なら返事をする', "/inbound/{$i->id}");
                continue;
            }
            $out[] = self::item(Inbound::senderLabel((object) ['role' => 'ses', 'ses_id' => $sesId], $i)." さんから返信メール：{$i->case_title}", '読んで、必要なら返事を記録する', "/inbound/{$i->id}");
        }
        // プロバイダーへの返信の下書き（送るか取りやめるまで出す。v0.13.0）
        $drafts = DB::table('provider_mails as p')->join('cases as c', 'c.id', '=', 'p.case_id')->leftJoin('engineers as e', 'e.id', '=', 'p.engineer_id')
            ->where('c.source_ses_id', $sesId)->where('p.status', 'draft')->orderBy('p.id')->select('p.id', 'c.title', 'e.initials')->get();
        foreach ($drafts as $d) $out[] = self::item("プロバイダーへの返信の下書き：{$d->title}（".($d->initials ?: 'エンジニア').'）', '確かめて、送るか取りやめる', "/provider-mails/{$d->id}");
        // 上位調整（先方の返事・面談の日程・結果・契約。v0.44.0）
        foreach (UpperFlow::todos($sesId) as $t) $out[] = $t;
        $out = array_merge($out, self::pipeline(self::apps()->where('a.ses_id', $sesId)));
        foreach (DB::table('engineers')->where('ses_id', $sesId)->whereNotNull('registered_at')->whereNull('self_confirmed_at')->get() as $e) {
            $out[] = self::item("{$e->name} さんの本人の確認がまだ", 'ご本人に声をかける（確認するまで応募できません）', "/engineers/{$e->id}");
        }
        return $out;
    }

    public static function eg(int $engineerId): array
    {
        $out = [];
        $e = DB::table('engineers')->find($engineerId);
        if (!$e) return [];
        if (!$e->self_confirmed_at) $out[] = self::item('登録の内容', '中身を確かめて「確認しました」を押す（済むまで応募できません）', '/eg#confirm');
        $offers = DB::table('case_offers as o')->join('cases as c', 'c.id', '=', 'o.case_id')->where('o.engineer_id', $engineerId)
            ->whereIn('o.status', ['sent', 'viewed'])->where('c.status', 'open')
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('applications as a')->whereColumn('a.case_id', 'o.case_id')->where('a.engineer_id', $engineerId))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('case_mails as m')->whereColumn('m.case_id', 'o.case_id')->where('m.engineer_id', $engineerId)->where('m.reply', '!=', 'none'))
            ->select('o.case_id', 'c.title')->get();
        foreach ($offers as $o) $out[] = self::item("案件のご案内「{$o->title}」", '中身を見て、応募するか見送るか返事をする', "/cases/{$o->case_id}");
        foreach (CaseThread::unreadForEg($engineerId) as $t) $out[] = self::item("担当者から返事「{$t->title}」", '読んで返事をする', "/cases/{$t->case_id}#thread");
        $ivs = DB::table('interviews as iv')->join('applications as a', 'a.id', '=', 'iv.application_id')->join('cases as c', 'c.id', '=', 'a.case_id')
            ->where('a.engineer_id', $engineerId)->where('iv.result', 'pending')->where(fn ($q) => $q->whereNull('iv.scheduled_at')->orWhere('iv.scheduled_at', '>=', now_str()))
            ->whereNotIn('a.status', ['rejected', 'withdrawn'])
            ->select('iv.id', 'iv.scheduled_at', 'iv.stage', 'c.title')->get();
        foreach ($ivs as $iv) {
            // 上位調整の面談：日程の回答待ちと、通達のあとの準備だけを出す（v0.44.0）
            if ($iv->stage === 'pv_offered') $out[] = self::item("面談の日程の回答「{$iv->title}」", '候補を見て、ご都合を回答する', "/eg/interviews/{$iv->id}/answer");
            elseif (!$iv->stage || $iv->stage === 'notified') $out[] = self::item("面談「{$iv->title}」".($iv->scheduled_at ? '（'.fmt_dt($iv->scheduled_at).'）' : ''), '面談スクリプトを読んで、答えを練習する', "/interviews/{$iv->id}");
        }
        foreach (Workflow::historyTodo($engineerId) as $k) $out[] = self::item("経歴の更新「{$k->title}」", $k->status === 'ended' ? '終わった案件の経歴を書く' : '経験票に追加する', "/engineers/{$engineerId}/projects/new?contract={$k->id}");
        return $out;
    }

    public static function admin(): array
    {
        $out = [];
        foreach (DB::table('ses_companies')->where('kind', 'ses')->where('status', 'pending')->get() as $s) $out[] = self::item("参加の申し込み：{$s->name}", '内容を確かめて承認する', "/admin/ses/{$s->id}");
        $out = array_merge($out, self::pipeline(self::apps()));
        $passed = self::apps()->where('a.status', 'interviewed')->where('a.updated_at', '<', date('Y-m-d H:i:s', strtotime('-14 days')))->get();
        foreach ($passed as $a) $out[] = self::item("{$a->eg_name} さん「{$a->title}」：面談を通って2週間", '成約か、次の面談か、見送りかを SES に確かめる', "/applications/{$a->id}");
        $n = DB::table('messages')->where('read_by_admin', false)->distinct()->count('engineer_id');
        if ($n) $out[] = self::item("エンジニアからのメッセージ（{$n}人）", '読んで返事をする', '/admin/messages');
        $n = DB::table('skill_terms')->where('reviewed', false)->count();
        if ($n) $out[] = self::item("技術マスタ：自動で足された技術（{$n}件）", '分類を確かめる', '/admin/skills');
        $n = DB::table('ai_jobs')->where('status', 'done')->count();
        if ($n) $out[] = self::item("AI の下書きができています（{$n}件）", '中身を確かめて、採用するか捨てる', '/admin/ai');
        $n = Inbound::unlinkedCount();
        if ($n) $out[] = self::item("どの案内メールへの返信か分からない受信メール（{$n}件）", '読んで、案内メールに紐付けるか、対象外にする', '/admin/inbound');
        return $out;
    }
}
