<?php

namespace App\Http\Controllers;

use App\Services\Ids;
use App\Services\Inbound;
use App\Services\MailFetch;
use App\Services\Notifier as N;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// 案内メールへの返信メール（v0.12.0）。
// SES・担当者：自社が受注 SES の案件への返信だけを読む（見える範囲は Inbound::query が決める。見られない人には 404）。
// 管理者：受信したメールをすべて読み、紐付かなかったものを手で紐付ける。エンジニアは入れない（ルートで 403）。
class InboundController extends Controller
{
    const TABS = ['unlinked' => '未紐付け', 'linked' => '紐付け済み', 'ignored' => '対象外', 'all' => 'すべて'];

    // SES・担当者の一覧（管理者は管理者の一覧へ）
    public function index(Request $r)
    {
        $u = $r->user();
        if ($u->role === 'admin') return redirect('/admin/inbound');
        $q = Inbound::query($u)->orderByDesc('i.received_at')->orderByDesc('i.id');
        if ($case = (int) $r->query('case')) $q->where('i.case_id', $case);
        if ($eg = (int) $r->query('eg')) $q->where('i.engineer_id', $eg);
        if ($pm = (int) $r->query('pm')) $q->where('i.provider_mail_id', $pm); // プロバイダーへ送ったメールへの返事（v0.13.0）
        if ($x = (int) $r->query('extra')) $q->where('i.search_extra_id', $x); // 追加の宛先からの返信（v0.15.0）
        [$list, $pager] = page_slice($q->get());
        return view('inbound.index', compact('list', 'pager'));
    }

    // 管理者の一覧
    public function admin(Request $r)
    {
        $u = $r->user();
        $tab = array_key_exists((string) $r->query('tab'), self::TABS) ? (string) $r->query('tab') : 'unlinked';
        $counts = DB::table('inbound_mails')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all();
        $counts['all'] = array_sum($counts);
        $q = Inbound::query($u)->orderByDesc('i.received_at')->orderByDesc('i.id');
        if ($tab !== 'all') $q->where('i.status', $tab);
        if ($pm = (int) $r->query('pm')) $q->where('i.provider_mail_id', $pm);
        [$list, $pager] = page_slice($q->get());
        return view('admin.inbound', ['list' => $list, 'pager' => $pager, 'tab' => $tab, 'tabs' => self::TABS, 'counts' => $counts,
            'enabled' => Inbound::enabled(), 'lastFetch' => DB::table('settings')->where('key', 'inbound_last_fetch_at')->value('value')]);
    }

    // 詳細（SES・担当者・管理者で共通。管理者だけの欄は画面で分ける）
    public function show(Request $r, int $id)
    {
        $u = $r->user();
        $row = Inbound::visible($u, $id);
        abort_unless($row, 404);
        Inbound::markRead($u, $row);
        $data = ['m' => Inbound::masked($u, $row), 'isAdmin' => $u->role === 'admin', 'c' => $row->case_id ? DB::table('cases')->find($row->case_id) : null,
            'cm' => $row->case_mail_id ? DB::table('case_mails')->find($row->case_mail_id) : null, 'search' => null, 'sourceName' => null, 'notifyName' => null];
        // プロバイダーへの返信（v0.13.0）：エンジニアの返信ならその下書き、プロバイダーの返事なら送ったメール。結果の登録は持ち込み元の担当者だけ
        $isProv = ($row->sender_kind ?? 'eg') === 'provider';
        $data['pm'] = $isProv ? ($row->provider_mail_id ? DB::table('provider_mails')->find($row->provider_mail_id) : null)
            : DB::table('provider_mails')->where('inbound_mail_id', $id)->first();
        $data['isProvider'] = $isProv;
        // v0.45.1 結果の登録・下書きは担当企業（エンジニアが分かれば）。エンジニアが分からない返事だけ受注企業
        $data['canResult'] = $row->status === 'linked' && $data['c'] && ($row->engineer_id
            ? \App\Services\CaseHandler::isHandler($u, (int) $row->case_id, (int) $row->engineer_id)
            : \App\Services\CaseMail::canSend($u, $data['c']));
        $data['providerName'] = $isProv ? ($row->provider_name ?: null) : null;
        if ($u->role === 'admin' && $row->status === 'linked') {
            // 見える会社：エンジニアの返信はエンジニアの担当企業（v0.45.0）、それ以外は案件の今の受注 SES。
            // 知らせた会社（案内メールを送った会社）が違うことがあるのは、それ以外の返信だけ
            // v0.45.1 先方（プロバイダー）の返事もエンジニアが分かれば担当企業（inboundSes が決める）
            $isEg = $row->engineer_id && ($row->sender_kind ?? 'eg') !== 'extra';
            $viewId = $isEg ? \App\Services\CaseHandler::inboundSes($row) : $row->case_source;
            $data['sourceName'] = $viewId ? DB::table('ses_companies')->where('id', $viewId)->value('name') : null;
            $data['viewLabel'] = (int) $viewId === (int) $row->case_source ? '受注 SES' : (($row->sender_kind ?? 'eg') === 'provider' ? '担当企業' : 'エンジニアの企業');
            $data['notifyName'] = !$isEg && $row->ses_id && (int) $row->ses_id !== (int) $row->case_source ? $row->ses_name : null;
        }
        if ($u->role === 'admin' && $row->status === 'unlinked') $data['search'] = $this->search($r);
        // v0.47.0 このメールの案件・エンジニアの応募があり、扱える担当者なら、上位調整の画面へ行ける
        $app = $row->case_id && $row->engineer_id ? DB::table('applications')->where('case_id', $row->case_id)->where('engineer_id', $row->engineer_id)->first() : null;
        $data['upperApp'] = $app && \App\Services\UpperFlow::canView($u, $app) ? $app : null;
        return view('inbound.show', $data);
    }

    // 管理者が、案件 ID（CA-）から案内メールを探す。選んだ案内メールがあれば、確認の画面用に会社名も付ける
    private function search(Request $r): ?array
    {
        $raw = trim((string) $r->query('code'));
        if ($raw === '') return null;
        $code = Ids::normalize($raw);
        $case = $code && Ids::kindOf($code) === 'C' ? DB::table('cases')->where('code', $code)->first() : null;
        if (!$case) return ['code' => $raw, 'case' => null, 'mails' => collect(), 'pick' => null];
        $mails = DB::table('case_mails as m')->join('engineers as e', 'e.id', '=', 'm.engineer_id')->leftJoin('ses_companies as s', 's.id', '=', 'e.ses_id')
            ->where('m.case_id', $case->id)->select('m.id', 'm.sent_at', 'm.ses_id', 'm.engineer_id', 'e.name as eg_name', 'e.code as eg_code', 's.name as eg_ses_name')->orderByDesc('m.id')->get();
        $pick = ($pid = (int) $r->query('pick')) ? $mails->firstWhere('id', $pid) : null;
        // 紐付けると見える会社は、選んだ案内メールのエンジニアの担当企業（v0.45.0）
        $viewId = $pick ? \App\Services\CaseHandler::inboundSes((object) ['ses_id' => $pick->ses_id ?: $case->source_ses_id, 'engineer_id' => $pick->engineer_id,
            'sender_kind' => 'eg', 'case_mail_id' => $pick->id, 'case_id' => $case->id]) : null;
        $sourceName = $viewId ? DB::table('ses_companies')->where('id', $viewId)->value('name') : null;
        $viewLabel = (int) $viewId === (int) $case->source_ses_id ? '受注 SES' : 'エンジニアの企業';
        return ['code' => $raw, 'case' => $case, 'mails' => $mails, 'pick' => $pick, 'sourceName' => $sourceName, 'viewLabel' => $viewLabel];
    }

    // 元のメール（.eml）のダウンロード（管理者だけ）
    public function raw(Request $r, int $id)
    {
        $m = DB::table('inbound_mails')->find($id);
        abort_unless($m && $m->raw_path && Storage::disk('local')->exists($m->raw_path), 404);
        N::audit($r->user()->id, 'inbound-raw', "#$id");
        return Storage::disk('local')->download($m->raw_path, "inbound-{$id}.eml");
    }

    public function link(Request $r, int $id)
    {
        abort_unless(DB::table('inbound_mails')->where('id', $id)->exists(), 404);
        $res = Inbound::link($r->user(), $id, (int) $r->input('case_mail_id'), ((int) $r->input('case_id')) ?: null);
        return $this->go("/inbound/$id", $res['msg'], $res['type']);
    }

    public function unlink(Request $r, int $id)
    {
        abort_unless(DB::table('inbound_mails')->where('id', $id)->exists(), 404);
        $res = Inbound::unlink($r->user(), $id);
        return $this->go("/inbound/$id", $res['msg'], $res['type']);
    }

    public function ignore(Request $r, int $id)
    {
        abort_unless(DB::table('inbound_mails')->where('id', $id)->exists(), 404);
        $res = Inbound::ignore($r->user(), $id, str_in(mb_substr((string) $r->input('note'), 0, 500)));
        return $this->go("/inbound/$id", $res['msg'], $res['type']);
    }

    public function restore(Request $r, int $id)
    {
        abort_unless(DB::table('inbound_mails')->where('id', $id)->exists(), 404);
        $res = Inbound::restore($r->user(), $id);
        return $this->go("/inbound/$id", $res['msg'], $res['type']);
    }

    // ［今すぐ取り込む］。受信の設定が無ければ、何もしない
    public function fetch(Request $r)
    {
        if (!Inbound::imapEnabled()) return $this->go('/admin/inbound', '受信の設定がまだです（.env）。', 'warn');
        // 画面からは、時間切れ（max_execution_time）にならないよう通数を減らし、待てる時間も延ばす。残りは次の取り込みで読む
        @set_time_limit(120);
        $res = MailFetch::run(null, false, MailFetch::SCREEN_LIMIT);
        return $this->go('/admin/inbound', $res['msg'], $res['ok'] ? 'ok' : 'bad');
    }

    // 手元の PC（42_ParkII のバッチ）が Gmail から取った .eml（生の文）を、1通ずつ受け取る。合言葉 PARK_INBOUND_TOKEN で確かめる。
    // 紐付け・重複・自分宛ての扱いは、IMAP と同じ Inbound::ingest に任せる。Gmail の認証情報は公開版に置かない
    public function push(Request $r)
    {
        $token = (string) config('park.inbound.push_token');
        abort_unless($token !== '' && hash_equals($token, (string) $r->header('X-Park-Inbound-Token')), 403);
        $raw = (string) $r->getContent();
        if ($raw === '') return response()->json(['status' => 'empty'], 422);
        $res = Inbound::ingest($raw, 'push');
        return response()->json(['status' => $res['status'], 'id' => $res['id']]);
    }
}
