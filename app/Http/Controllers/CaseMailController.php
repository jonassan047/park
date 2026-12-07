<?php

namespace App\Http\Controllers;

use App\Services\ApplyBoard;
use App\Services\CaseMail as CM;
use App\Services\CaseSearch;
use App\Services\CaseResult;
use App\Services\EngineerDocs;
use App\Services\Matcher;
use App\Services\Notifier as N;
use App\Services\PartnerTrack;
use App\Services\ReplyCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// 案件の案内メール：候補を絞る → メールを作る → 送る前の確かめ（提案）→ 送る → 返事の記録 → 書類のダウンロード
class CaseMailController extends Controller
{
    private function load(Request $r, int $id)
    {
        $c = DB::table('cases')->find($id);
        abort_unless($c, 404);
        abort_unless(CM::canSend($r->user(), $c), 403);
        return $c;
    }

    // その案内メールの相手が、操作する人の会社のエンジニアか（case_mails.route や ses_id ではなく、エンジニアの今の会社で決める。ses_id が空の古い行で他社の人に触れないため）
    private function ownEngineer(Request $r, object $m): bool
    {
        $u = $r->user();
        return $u->role === 'ses' && (int) DB::table('engineers')->where('id', $m->engineer_id)->value('ses_id') === (int) $u->ses_id;
    }

    // 送ったメールを読む（v0.40.0。送信済の画面の［開く］）。見られるのは、送った企業の担当者（受注 SES は自社の行、パートナーは自社から案内した行）と管理者。ほかは 404
    public function sentView(Request $r, int $id)
    {
        $u = $r->user();
        $m = DB::table('case_mails')->find($id);
        abort_unless($m, 404);
        $c = DB::table('cases')->find($m->case_id);
        abort_unless($c, 404);
        $isAdmin = $u->role === 'admin';
        abort_unless($isAdmin || PartnerTrack::canTrack($u, $m) || (CM::canSend($u, $c) && $m->mode !== CaseSearch::MODE_PARTNER), 404);
        $e = DB::table('engineers')->find($m->engineer_id);
        // 自社でないエンジニアの行（古い行・移った人）は開けない（氏名・メールアドレスを出さないため）
        abort_unless($e && ($isAdmin || (int) $e->ses_id === (int) $u->ses_id), 404);
        $to = [['label' => '宛先', 'code' => $e->code, 'text' => $e->name], ['label' => 'メールアドレス', 'code' => null, 'text' => $e->email ?: (string) DB::table('users')->where('engineer_id', $e->id)->value('email')]];
        return view('cases.sent-mail', ['c' => $c, 'to' => $to, 'sentAt' => $m->sent_at, 'subject' => $m->subject, 'body' => CM::hideReplyLinks((string) $m->body)]);
    }

    private function scope(Request $r): string
    {
        return $r->input('scope') === 'group' ? 'group' : 'own';
    }

    // v0.39.0 古い案内（/cases/{id}/mail）で、ほかの企業のエンジニアへ直接送ることは、新しく作れない（既存の行は残す）。
    // 他社のエンジニアへは「エンジニアを検索」から、その企業の担当者に紹介をお願いする（精査の対象外の行を増やさないため）
    private function refuseGroup(Request $r, int $id)
    {
        return $this->scope($r) === 'group'
            ? $this->go("/cases/$id", 'ほかの企業のエンジニアへは、直接案内できません。「エンジニアを検索」から、その企業の担当者に紹介をお願いしてください。', 'bad')
            : null;
    }

    // 2. 候補（DB の得意分野から提案。チェックで足す・外す）と、3. メールの中身
    public function form(Request $r, int $id)
    {
        $c = $this->load($r, $id);
        if ($c->status !== 'open') return $this->go("/cases/$id", '募集中の案件だけ案内できます。', 'bad');
        $scope = $this->scope($r);
        return view('cases.mail', ['c' => $c, 'scope' => $scope, 'th' => Matcher::threshold(), 'cands' => CM::candidates($r->user(), $c, $scope),
            'subject' => CM::defaultSubject($c), 'body' => CM::defaultBody()]);
    }

    // 4. 送る前の確かめ：一人ずつの本文と、提案を出す。個別のときは、ここで一人ずつ直せる
    public function preview(Request $r, int $id)
    {
        $c = $this->load($r, $id);
        if ($back = $this->refuseGroup($r, $id)) return $back;
        $u = $r->user();
        $scope = $this->scope($r);
        $allowed = collect(CM::candidates($u, $c, $scope))->keyBy(fn ($m) => $m['engineer']->id);
        $ids = array_values(array_filter(array_map('intval', (array) $r->input('engineer_id', [])), fn ($i) => $allowed->has($i) && !$allowed[$i]['sent']));
        if (!$ids) return back()->withInput()->with('flash', ['msg' => '送る相手を選んでください。', 'type' => 'bad']);
        $mode = $r->input('mode') === 'each' ? 'each' : 'same';
        $from = $u->role === 'ses' ? DB::table('ses_companies')->where('id', $u->ses_id)->value('name').' '.$u->name : (admin_sender($u) ? admin_sender($u).' '.$u->name : setting('operator_name'));
        $rows = [];
        foreach ($ids as $eid) {
            $m = $allowed[$eid];
            $rows[] = ['m' => $m, 'name' => $m['own'] ? $m['engineer']->name : ($m['engineer']->initials ?: '—').'（'.$m['engineer']->ses_name.'）',
                'subject' => (string) $r->input('subject'), 'body' => CM::render((string) $r->input('body'), $c, $m['engineer'], $m, $m['own'], $from),
                'suggest' => CM::suggestions($c, $m['engineer'], $m)];
        }
        return view('cases.mail-preview', ['c' => $c, 'scope' => $scope, 'mode' => $mode, 'rows' => $rows, 'canSend' => N::canSend()]);
    }

    public function send(Request $r, int $id)
    {
        $c = $this->load($r, $id);
        if ($back = $this->refuseGroup($r, $id)) return $back;
        $u = $r->user();
        $allowed = collect(CM::candidates($u, $c, $this->scope($r)))->keyBy(fn ($m) => $m['engineer']->id);
        $items = [];
        foreach ((array) $r->input('to', []) as $eid => $it) {
            if (!$allowed->has((int) $eid) || empty($it['send'])) continue;
            $items[(int) $eid] = ['subject' => (string) ($it['subject'] ?? ''), 'body' => (string) ($it['body'] ?? '')];
        }
        if (!$items) return $this->go("/cases/$id/mail", '送る相手がいません。', 'bad');
        $n = CM::send($u, $c, $items, $r->input('mode') === 'each' ? 'each' : 'same');
        return $this->go("/cases/$id", "{$n}名に案内メールを送りました。返事が来たら、下の「案内済メール」に記録してください。");
    }

    // 5. 返事の記録（SES に直接来た返信を入れる）。受注 SES の自社のエンジニアの分と、パートナーが自社から案内した分（v0.17.0）
    public function reply(Request $r, int $mid)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        $c = DB::table('cases')->find($m->case_id);
        abort_unless($c, 404);
        $track = PartnerTrack::canTrack($r->user(), $m);
        abort_unless($track || (CM::canSend($r->user(), $c) && $this->ownEngineer($r, $m)), 403); // 受注 SES は自社のエンジニアの分だけ。パートナーは自社から案内した分
        CM::reply($c->id, $m->engineer_id, (string) $r->input('reply'), str_in($r->input('note')), 'ses', (int) $r->user()->id);
        N::audit($r->user()->id, 'case-mail-reply', "#$mid ".$r->input('reply'));
        return $this->go($this->applyBack($r) ?? "/cases/{$c->id}".($track ? '#partner-mails' : '#mails'), '返事を記録しました。');
    }

    // 「エンジニア応募状況一覧」（back=apps）か、その詳細画面（back=apply）から送ったときの戻り先。許した値だけで組み直す。それ以外は null
    private function applyBack(Request $r): ?string
    {
        if ($r->user()->role !== 'ses') return null;
        $back = $r->input('back');
        if ($back === 'apps') return ApplyBoard::listUrl(ApplyBoard::query($r->all()));
        if ($back !== 'apply') return null;
        $id = fn ($v) => is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0 ? (int) $v : null;
        [$case, $eg] = [$id($r->input('case')), $id($r->input('eg'))];
        return $case && $eg ? ApplyBoard::detailUrl($case, $eg, ApplyBoard::query($r->all())) : null;
    }

    // v0.39.0 返信内容の精査の3段（step = required|question|other）と、やり直し（reset）。受注 SES の自社のエンジニアの分と、パートナーの自社から案内した分だけ。
    // 管理者・ほかの企業の担当者は 403
    public function check(Request $r, int $mid)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        abort_unless(ReplyCheck::canCheck($r->user(), $m), 403);
        $res = ReplyCheck::record($r->user(), $mid, (string) $r->input('step'), is_string($r->input('note')) ? $r->input('note') : null);
        return $this->go($this->checkBack($r, $m), $res['msg'], $res['type']);
    }

    // 精査のあとの戻り先：応募状況一覧の詳細（back=apply）、応募の画面（back=app。同じ案件×エンジニアの応募だけ）、それ以外は詳細
    private function checkBack(Request $r, object $m): string
    {
        if ($r->input('back') === 'app' && is_scalar($r->input('app')) && ctype_digit((string) $r->input('app'))) {
            $app = DB::table('applications')->where('id', (int) $r->input('app'))->where('case_id', $m->case_id)->where('engineer_id', $m->engineer_id)->value('id');
            if ($app) return "/applications/{$app}#reply-check";
        }
        return ($this->applyBack($r) ?? ApplyBoard::detailUrl($m->case_id, $m->engineer_id, [])).'#reply-check';
    }

    // 受注 SES に提案を頼む（パートナーが、返事が「応募する」の人について。v0.17.0）。管理者・ほかの会社は 403
    public function handoff(Request $r, int $mid)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        abort_unless(PartnerTrack::canTrack($r->user(), $m), 403);
        // v0.39.0 受注 SES に頼む前に、返信内容の精査（必須・問合せ・その他条件）を済ませる
        if (!$m->handoff_at && ($why = ReplyCheck::gateHandoff($m))) return $this->go($this->applyBack($r) ?? ApplyBoard::detailUrl($m->case_id, $m->engineer_id, []), $why, 'bad');
        $res = PartnerTrack::handoff($r->user(), $mid, is_string($r->input('note')) ? $r->input('note') : null);
        return $this->go($this->applyBack($r) ?? "/cases/{$m->case_id}#partner-mails", $res['msg'], $res['type']);
    }

    // 最後の結果（成約・不成約）を記録する（パートナーが、自社から案内した人について。v0.17.0）
    public function outcome(Request $r, int $mid)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        abort_unless(PartnerTrack::canTrack($r->user(), $m), 403);
        $res = PartnerTrack::outcome($r->user(), $mid, is_string($r->input('outcome')) ? $r->input('outcome') : '', is_string($r->input('note')) ? $r->input('note') : null);
        return $this->go("/cases/{$m->case_id}#partner-mails", $res['msg'], $res['type']);
    }

    // 先方の結果（結果待ち・合格・不合格）とメモの登録（v0.13.0）。持ち込み元の担当者だけ（管理者・ほかの会社・エンジニアは 403）。
    // 自社の エンジニアだけでなく、案内した他社の エンジニアの分も登録できる（ownEngineer は見ない）
    public function result(Request $r, int $mid)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        $c = $this->load($r, $m->case_id);
        // パートナー経由の分は、パートナーが提案を頼んだ人（handoff_at がある人）だけ、受注 SES が結果を登録できる（v0.17.0）
        abort_if($m->mode === CaseSearch::MODE_PARTNER && !$m->handoff_at, 403);
        $res = CaseResult::set($r->user(), $mid, (string) $r->input('result'), (string) $r->input('note'));
        return $this->go((string) $r->input('back') === 'inbound' && $r->input('inbound') ? '/inbound/'.(int) $r->input('inbound') : ((string) $r->input('back') === 'pm' && $r->input('pm') ? '/provider-mails/'.(int) $r->input('pm') : "/cases/{$c->id}#mails"), $res['msg'], $res['type']);
    }

    // 6 のあと：案件をくれた先（プロバイダー）へ応募メールを送信した（応募した）ことを記録する。ここから面談依頼・成約へ進む
    public function submitted(Request $r, int $mid)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        $c = $this->load($r, $m->case_id);
        abort_unless($this->ownEngineer($r, $m), 403);
        $back = $this->applyBack($r);
        // v0.39.0 精査が済むまで、応募の記録はできない（案内済メールの［返信を精査する］から）
        // （プロバイダーへの返信をすでに送った組は、精査の前の古い記録なので止めない）
        $replied = DB::table('provider_mails')->where('case_mail_id', $m->id)->where('status', 'sent')->exists();
        if (!$replied && ($why = ReplyCheck::gate($m))) return $this->go($back ?? ApplyBoard::detailUrl($m->case_id, $m->engineer_id, []).'#reply-check', $why, 'bad');
        try {
            $appId = \App\Services\Workflow::apply($c->id, $m->engineer_id, ['start_ok' => 1, 'price_ok' => 1, 'style_ok' => 1, 'skip_confirm' => 1, 'condition_note' => $m->reply_note ?: '担当者が本人に確認のうえ応募'], $r->user());
            \App\Services\Workflow::setStatus($appId, 'submitted', $r->user(), '', '応募メールを送信');
            CM::reply($c->id, $m->engineer_id, 'interested', $m->reply_note, $m->reply_via ?: 'ses', (int) $r->user()->id);
            if ($back) return $this->go($back, '応募したことを記録しました。面談依頼が来たら、［応募を開く］の「面談依頼が来た」に入れてください。');
            return $this->go("/applications/$appId", '応募したことを記録しました。面談依頼が来たら、この画面の「面談依頼が来た」に入れてください。');
        } catch (\RuntimeException $e) {
            return $this->go($back ?? "/cases/{$c->id}#mails", $e->getMessage(), 'bad');
        }
    }

    // 6. 案件をくれた先へ返すための書類（最新の履歴書・業務経歴書）。グループのほかの SES の人は、名前を伏せた業務経歴書だけ
    public function doc(Request $r, int $mid, string $kind)
    {
        $m = DB::table('case_mails')->find($mid);
        abort_unless($m, 404);
        $this->load($r, $m->case_id);
        // パートナー経由の分は、提案を頼まれた人（handoff_at がある人）の名前を伏せた業務経歴書だけ（v0.17.0）
        abort_if($m->mode === CaseSearch::MODE_PARTNER && (!$m->handoff_at || $kind !== 'careersheet-anon'), 403);
        abort_unless(in_array($kind, ['resume', 'careersheet', 'careersheet-anon'], true), 404);
        $foreign = $r->user()->role === 'ses' && (int) DB::table('engineers')->where('id', $m->engineer_id)->value('ses_id') !== (int) $r->user()->ses_id;
        if ($m->route === 'group' || $foreign) {
            abort_unless($kind === 'careersheet-anon' && $m->reply === 'interested', 403);
        }
        $fid = EngineerDocs::generate($m->engineer_id, $kind === 'resume' ? 'resume' : 'careersheet', $r->user(), $kind === 'careersheet-anon');
        $f = DB::table('engineer_files')->find($fid);
        N::audit($r->user()->id, 'doc-download', $f->filename);
        return Storage::disk(EngineerDocs::DISK)->download($f->path, $f->filename);
    }
}
