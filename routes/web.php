<?php

use App\Http\Controllers\AccountController as Acc;
use App\Http\Controllers\AdminController as Adm;
use App\Http\Controllers\AiController as Ai;
use App\Http\Controllers\CaseController as Cas;
use App\Http\Controllers\CaseMailController as CMail;
use App\Http\Controllers\CaseSearchController as CSearch;
use App\Http\Controllers\CaseThreadController as Thr;
use App\Http\Controllers\DirectMailController as DMail;
use App\Http\Controllers\EgController as Eg;
use App\Http\Controllers\EngineerController as Eng;
use App\Http\Controllers\ProviderController as Prov;
use App\Http\Controllers\ProviderLinkController as PvL;
use App\Http\Controllers\ProviderMailController as PMail;
use App\Http\Controllers\UpperFlowController as Upper;
use App\Http\Controllers\FindController as Find;
use App\Http\Controllers\InboundController as Inb;
use App\Http\Controllers\ManualController as Man;
use App\Http\Controllers\PeopleController as People;
use App\Http\Controllers\PipelineController as Pip;
use App\Http\Controllers\PublicController as Pub;
use App\Http\Controllers\ReplyController as Rep;
use App\Http\Controllers\SesController as Ses;
use App\Http\Controllers\WorkReportController as WRep;
use App\Http\Controllers\TwoFactorController as TF;
use Illuminate\Support\Facades\Route;

Route::pattern('id', '[0-9]+');
Route::pattern('pid', '[0-9]+');
Route::pattern('sid', '[0-9]+');
Route::pattern('eid', '[0-9]+');

// ---------- ログイン前 ----------
Route::get('/', [Pub::class, 'home']);
Route::get('/login', [Pub::class, 'loginForm'])->name('login');
Route::post('/login', [Pub::class, 'login'])->middleware('throttle:10,1');
Route::post('/logout', [Pub::class, 'logout']);
Route::get('/setup', [Pub::class, 'setupForm']);
Route::post('/setup', [Pub::class, 'setup']);
Route::get('/apply', [Pub::class, 'applyForm']);
Route::post('/apply', [Pub::class, 'apply'])->middleware('throttle:5,1');
Route::get('/invite/{token}', [Pub::class, 'inviteForm']);
Route::post('/invite/{token}', [Pub::class, 'invite'])->middleware('throttle:20,1');
Route::post('/invite/{token}/decline', [Pub::class, 'decline'])->middleware('throttle:10,1');
Route::get('/reset/{token}', [Pub::class, 'resetForm']);
Route::post('/reset/{token}', [Pub::class, 'reset'])->middleware('throttle:20,1');
Route::get('/forgot', [Pub::class, 'forgotForm']);
Route::post('/forgot', [Pub::class, 'forgot'])->middleware('throttle:5,1');
// 手元の PC の AI とのやり取り（合言葉で確かめる）
Route::post('/ai/worker/next', [Ai::class, 'next'])->middleware('throttle:120,1');
Route::post('/ai/worker/{id}/result', [Ai::class, 'result'])->middleware('throttle:120,1');

// 案内メールの返事のリンク（v0.43.0：ログインが要る。本人のエンジニアだけ。確かめるのは ReplyController）
Route::get('/r/{token}/{answer}', [Rep::class, 'form'])->where('token', '[0-9a-f]{32}')->middleware('role');
Route::post('/r/{token}', [Rep::class, 'save'])->where('token', '[0-9a-f]{32}')->middleware(['role', 'throttle:20,1']);
// v0.44.0 プロバイダー（先方）がログインなしで開くリンク（1回だけ・期限つき。確かめるのは ProviderLinkController）
Route::get('/p/{token}/{action}', [PvL::class, 'form'])->where(['token' => '[0-9a-f]{48}', 'action' => '[a-z]+'])->middleware('throttle:60,1,pvget');
Route::post('/p/{token}/{action}', [PvL::class, 'save'])->where(['token' => '[0-9a-f]{48}', 'action' => '[a-z]+'])->middleware('throttle:20,1,pvpost');
Route::get('/manual', [Man::class, 'index']);
Route::get('/manual/{kind}', [Man::class, 'show']);
// 区切りのページ「ここからは SES／エンジニアの作業です」（ログインしなくても開ける）
Route::get('/start/{kind}', [Pub::class, 'start'])->whereIn('kind', ['ses', 'engineer']);

// ---------- 2要素認証（パスワードは通ったが、まだコードを入れていない人も開ける） ----------
Route::middleware('auth')->group(function () {
    Route::redirect('/two-factor/setup', '/two-factor/challenge'); // 認証アプリのころの道（古いリンク用）
    Route::get('/two-factor/challenge', [TF::class, 'challengeForm']);
    Route::post('/two-factor/challenge', [TF::class, 'challenge'])->middleware('throttle:10,1');
    Route::post('/two-factor/resend', [TF::class, 'resend'])->middleware('throttle:5,10');
});

// ---------- ログインした人（役割ごとに見え方が変わる共通の画面） ----------
Route::middleware('role')->group(function () {
    // 兼任の人が、ログインのときに立場を選ぶ（入ったあとは変えられない。切り替えの道は作らない）
    Route::get('/login/role', [Acc::class, 'roleForm']);
    Route::post('/login/role', [Acc::class, 'chooseRole'])->middleware('throttle:10,1');
    Route::get('/notifications', [Acc::class, 'notifications']);
    Route::get('/notifications/{id}', [Acc::class, 'openNotification']);
    Route::post('/notifications/read-all', [Acc::class, 'readAll']);
    Route::post('/notifications/read', [Acc::class, 'readSome']);
    Route::get('/welcome', [Acc::class, 'welcomeForm']);
    Route::post('/welcome', [Acc::class, 'welcome']);
    // 足りない項目の画面（必須項目や同意が足りない人は、ここだけを通れる）
    Route::get('/register/complete', [Acc::class, 'completeForm']);
    Route::post('/register/complete', [Acc::class, 'complete']);
    Route::get('/find', [Find::class, 'find']); // 「ID で探す」（v0.9.0）
    Route::get('/account', [Acc::class, 'show']);
    Route::post('/account', [Acc::class, 'update']);
    Route::get('/account/profile', [Acc::class, 'profile']);
    Route::post('/account/password', [Acc::class, 'password']);

    Route::get('/cases/{id}', [Cas::class, 'show']);
    Route::post('/cases/{id}/apply', [Cas::class, 'apply']);
    // 案件のやり取り（v0.10.0）：見える範囲・書ける条件は CaseThread が決める（見られない人は 404）
    Route::get('/cases/{id}/threads/{eid}', [Thr::class, 'show']);
    Route::post('/cases/{id}/threads/{eid}', [Thr::class, 'store'])->middleware('throttle:20,1');

    Route::get('/engineers/{id}', [Eng::class, 'show']);
    Route::get('/engineers/{id}/edit', [Eng::class, 'edit']);
    Route::post('/engineers/{id}', [Eng::class, 'update']);
    Route::get('/engineers/{id}/skills', [Eng::class, 'skills']);
    Route::post('/engineers/{id}/skills', [Eng::class, 'saveSkills']);
    Route::get('/engineers/{id}/projects/new', [Eng::class, 'projectForm']);
    Route::post('/engineers/{id}/projects', [Eng::class, 'saveProject']);
    Route::get('/engineers/{id}/projects/{pid}/edit', [Eng::class, 'projectForm']);
    Route::post('/engineers/{id}/projects/{pid}', [Eng::class, 'saveProject']);
    Route::post('/engineers/{id}/projects/{pid}/delete', [Eng::class, 'deleteProject']);
    Route::get('/engineers/{id}/sheet', [Eng::class, 'sheet']);
    Route::get('/engineers/{id}/profile', [Eng::class, 'profileForm']);
    Route::post('/engineers/{id}/profile', [Eng::class, 'saveProfile']);
    Route::post('/engineers/{id}/docs/generate', [Eng::class, 'generateDoc']);
    Route::post('/engineers/{id}/docs/upload', [Eng::class, 'uploadDoc']);
    Route::get('/engineers/{id}/docs/{fid}', [Eng::class, 'downloadDoc'])->whereNumber('fid');
    Route::post('/engineers/{id}/docs/{fid}/delete', [Eng::class, 'deleteDoc'])->whereNumber('fid');

    Route::post('/engineers/{id}/docs/{fid}/ai', [Ai::class, 'queueResume'])->whereNumber('fid');
    Route::post('/ai-jobs/{id}/project/{n}', [Ai::class, 'addProject'])->whereNumber('n');
    Route::post('/ai-jobs/{id}/drop', [Ai::class, 'drop']);
    Route::get('/applications/{id}', [Pip::class, 'show']);
    Route::get('/interviews/{id}', [Pip::class, 'interviewShow']);
    Route::get('/contracts/{id}', [Pip::class, 'contractShow']);
    Route::get('/contracts/{id}/reports', [WRep::class, 'index']);
    Route::get('/contracts/{id}/reports/{rid}', [WRep::class, 'show'])->whereNumber('rid'); // 業務報告（エンジニアは書く、担当者・管理者は読む）
});

Route::middleware('role:admin,ses')->group(function () {
    Route::get('/threads', [Thr::class, 'index']); // 案件のやり取りの一覧（v0.10.0）
    // 案内メールへの返信メール（v0.12.0）。見える範囲は Inbound が決める（見られない人は 404）
    Route::get('/inbound', [Inb::class, 'index']);
    Route::get('/inbound/{id}', [Inb::class, 'show']);
    Route::get('/cases/new', [Cas::class, 'create']);
    Route::post('/cases/import', [Cas::class, 'import']);
    Route::post('/cases', [Cas::class, 'store']);
    Route::get('/cases/{id}/edit', [Cas::class, 'edit']);
    Route::post('/cases/{id}', [Cas::class, 'update']);
    // v0.40.0 送信済の画面：案件票の［詳細］（読むだけ）と、案件提案先の［開く］（送ったメールの本文。読むだけ）
    Route::get('/cases/{id}/sheet', [Cas::class, 'sheet']);
    Route::get('/case-mails/{id}/sent', [CMail::class, 'sentView']);
    Route::get('/case-referrals/{stid}/sent', [CSearch::class, 'referralView']);
    Route::post('/cases/{id}/distribute', [Cas::class, 'distribute']);
    Route::get('/cases/{id}/mail', [CMail::class, 'form']);
    Route::post('/cases/{id}/mail/preview', [CMail::class, 'preview']);
    Route::post('/cases/{id}/mail/send', [CMail::class, 'send']);
    // エンジニア検索（v0.7.0）：案件の画面のキーワード → エンジニアを選択 → 詳細 → 送信（v0.15.0 で入口を案件の画面に移した）
    Route::get('/cases/{id}/search', [CSearch::class, 'form']);
    Route::post('/cases/{id}/search', [CSearch::class, 'run']);
    Route::post('/cases/{id}/keywords', [CSearch::class, 'keywords']);
    Route::get('/searches/{sid}', [CSearch::class, 'index']);
    Route::post('/searches/{sid}', [CSearch::class, 'save']);
    Route::post('/searches/{sid}/add', [CSearch::class, 'add']);
    Route::post('/searches/{sid}/extras', [CSearch::class, 'addExtras']);
    Route::post('/searches/{sid}/extras/{xid}/remove', [CSearch::class, 'removeExtra']);
    Route::post('/searches/{sid}/send', [CSearch::class, 'startCompose']); // 古い画面から来ても、直接は送らず作成画面へ（v0.16.0）
    // エンジニア・担当者を追加、作成画面（プロパー → 担当者の順）、紹介の依頼（v0.16.0）
    Route::post('/searches/{sid}/staff', [CSearch::class, 'addStaff']);
    Route::post('/searches/{sid}/staff/{stid}/remove', [CSearch::class, 'removeStaff']);
    Route::get('/searches/{sid}/compose', [CSearch::class, 'compose']);
    Route::post('/searches/{sid}/compose', [CSearch::class, 'startCompose']);
    Route::post('/searches/{sid}/compose/proper', [CSearch::class, 'sendProper'])->middleware('throttle:20,1');
    Route::post('/searches/{sid}/compose/draft', [CSearch::class, 'saveDraft']);
    Route::post('/searches/{sid}/compose/staff/{stid}', [CSearch::class, 'sendStaff'])->middleware('throttle:20,1');
    Route::post('/searches/{sid}/compose/staff/{stid}/skip', [CSearch::class, 'skipStaff']);
    Route::post('/cases/{id}/referral/{stid}/search', [CSearch::class, 'referralSearch']);
    Route::post('/cases/{id}/referral/{stid}/decline', [CSearch::class, 'referralDecline']);
    Route::post('/cases/{id}/referral/{stid}/restore', [CSearch::class, 'referralRestore']);
    Route::get('/searches/{sid}/members/{eid}', [CSearch::class, 'member']);
    Route::post('/searches/{sid}/members/{eid}', [CSearch::class, 'saveMember']);
    Route::post('/case-mails/{id}/reply', [CMail::class, 'reply']);
    Route::post('/case-mails/{id}/check', [CMail::class, 'check'])->middleware('throttle:60,1'); // 返信内容の精査（v0.39.0）。権限は ReplyCheck::canCheck（管理者・ほかの企業は 403）
    Route::post('/case-mails/{id}/result', [CMail::class, 'result']); // 先方の結果（v0.13.0）
    Route::get('/case-mails/{id}/doc/{kind}', [CMail::class, 'doc']);
    // プロバイダーへの返信（v0.13.0）。見られない人は 404、管理者の操作は 403（中で確かめる）
    Route::get('/provider-mails/{id}', [PMail::class, 'show']);
    Route::post('/provider-mails/{id}', [PMail::class, 'save']);
    Route::post('/provider-mails/{id}/send', [PMail::class, 'send'])->middleware('throttle:20,1');
    Route::post('/provider-mails/{id}/upper', [PMail::class, 'upper']);
    Route::post('/provider-mails/{id}/redraft', [PMail::class, 'redraft']);
    Route::post('/provider-mails/{id}/discard', [PMail::class, 'discard']);
    // v0.60.0 書類の添付と、不備の修正の流れ。権限は ProviderReply::canEdit／canView と DocFix::canEdit（管理者の操作は 403、ほかの企業は 404）
    Route::get('/provider-mails/{id}/doc/{kind}/{fid}', [PMail::class, 'doc'])->whereNumber('fid'); // v0.60.1 アップロードされた書類の1つを確かめる
    Route::get('/provider-mails/{id}/attachments/{aid}', [PMail::class, 'attachment'])->whereNumber('aid');
    Route::post('/provider-mails/{id}/doc-fix/followup', [PMail::class, 'followup'])->middleware('throttle:20,1');
    Route::post('/provider-mails/{id}/doc-fix/rerequest', [PMail::class, 'rerequest'])->middleware('throttle:20,1');
    Route::post('/provider-mails/{id}/doc-fix/cancel', [PMail::class, 'cancelFix'])->middleware('throttle:20,1');
    Route::post('/inbound/{id}/provider-draft', [PMail::class, 'fromInbound']);
    Route::post('/case-mails/{id}/provider-draft', [PMail::class, 'fromCaseMail']);
    Route::post('/cases/{id}/status', [Cas::class, 'status']);
    Route::get('/engineers/new', [Eng::class, 'create']);
    Route::post('/engineers', [Eng::class, 'store'])->middleware('throttle:20,1');
    Route::post('/engineers/{id}/invite', [Eng::class, 'invite']);
    // 仮登録の送り直し・直し・取り消し（権限は Registration::canManage で確かめる）
    Route::get('/people/{id}/edit', [People::class, 'edit']);
    Route::post('/people/{id}', [People::class, 'update'])->middleware('throttle:30,1');
    Route::post('/people/{id}/resend', [People::class, 'resend']);
    Route::post('/people/{id}/cancel', [People::class, 'cancel']);
    Route::post('/engineers/{id}/delete', [Eng::class, 'destroy']);
    Route::post('/engineers/{id}/suspend', [Eng::class, 'suspend']);
    Route::post('/engineers/{id}/resume', [Eng::class, 'resume']);
    Route::post('/engineers/{id}/affiliation', [Eng::class, 'affiliation']);
    Route::post('/engineers/{id}/staff', [Eng::class, 'staff']); // EG の担当者の付け替え（v0.17.0）
    // 推薦文（v0.19.0）：読めるのは管理者と自社の SES・担当者だけ。登録・更新・消すのは自社の SES・担当者だけ（管理者は 403。中で確かめる）
    Route::get('/engineers/{id}/intro', [Eng::class, 'intro']);
    Route::post('/engineers/{id}/intro', [Eng::class, 'saveIntro'])->middleware('throttle:20,1');
    Route::post('/engineers/{id}/intro/delete', [Eng::class, 'deleteIntro'])->middleware('throttle:20,1');
    // v0.45.1 ［受注 SES に提案を頼む］・最後の結果の記録は無くなった（案件を振られた企業が、先方へ直接出す）。ルートも無い（POST は 404）
    // 担当者の停止・再開・退会（管理者はどの会社でも、SES は自社の担当者だけ。中で確かめる）
    Route::post('/admin/ses/{id}/users/{uid}/suspend', [Adm::class, 'sesUserSuspend'])->where('uid', '[0-9]+');
    Route::post('/admin/ses/{id}/users/{uid}/resume', [Adm::class, 'sesUserResume'])->where('uid', '[0-9]+');
    Route::post('/admin/ses/{id}/users/{uid}/delete', [Adm::class, 'sesUserDelete'])->where('uid', '[0-9]+');
    Route::get('/invoices/{id}', [Pip::class, 'invoice']);
    // 選考（面談依頼の報告・面談スクリプト・結果・成約）。SES は自社の応募だけ
    Route::post('/applications/{id}/status', [Pip::class, 'status']);
    Route::post('/applications/{id}/note', [Pip::class, 'note']);
    Route::post('/applications/{id}/interview', [Pip::class, 'interview']);
    Route::post('/applications/{id}/contract', [Pip::class, 'contract']);
    Route::post('/interviews/{id}/qa', [Pip::class, 'qa']);
    Route::post('/interviews/{id}/regen', [Pip::class, 'regen']);
    Route::post('/interviews/{id}/result', [Pip::class, 'result']);
    Route::post('/interviews/{id}/schedule', [Pip::class, 'schedule']); // 日程・候補の直し（v0.28.0）
    // v0.44.0 上位調整（見るのは管理者・受注担当者・所属担当者、操作は受注担当者。権限は UpperFlowController）
    Route::get('/applications/{id}/upper', [Upper::class, 'show']);
    Route::post('/applications/{id}/upper/answer', [Upper::class, 'answer'])->middleware('throttle:20,1');
    Route::post('/applications/{id}/upper/record', [Upper::class, 'record']);
    Route::post('/applications/{id}/upper/relay', [Upper::class, 'relay']);
    Route::post('/applications/{id}/upper/relink', [Upper::class, 'relink'])->middleware('throttle:20,1');
    Route::post('/applications/{id}/upper/contract', [Upper::class, 'contract']);
    Route::post('/applications/{id}/upper/no-contract', [Upper::class, 'noContract']);
    Route::post('/interviews/{id}/upper/ask', [Upper::class, 'ask'])->middleware('throttle:20,1'); // エンジニアに日程を聞き直す（v0.55.0。v0.56.0 から聞き直しだけ）
    Route::post('/interviews/{id}/upper/eg-answer', [Upper::class, 'egAnswer']);
    Route::post('/interviews/{id}/upper/send-pv', [Upper::class, 'sendPv'])->middleware('throttle:20,1');
    Route::post('/interviews/{id}/upper/notify', [Upper::class, 'notify']);
    // 契約書・契約内容（読むのは管理者と受注担当者、足す・直すのは受注担当者）
    Route::post('/contracts/{id}/files', [Upper::class, 'addFiles']);
    Route::post('/contracts/{id}/files/{fid}/remove', [Upper::class, 'removeFile'])->whereNumber('fid');
    Route::post('/contracts/{id}/terms', [Upper::class, 'terms']);
    Route::post('/contracts/{id}/expire', [Pip::class, 'expire']); // 契約満了の登録（v0.61.0）
    Route::post('/contracts/{id}/expire/cancel', [Pip::class, 'expireCancel']);
    Route::post('/case-mails/{id}/submitted', [CMail::class, 'submitted']);
    Route::post('/interviews/{id}/ai', [Ai::class, 'queueScript']);
    Route::post('/ai-jobs/{id}/apply', [Ai::class, 'apply']);
    Route::post('/ai-jobs/{id}/apply-case', [Ai::class, 'applyCase']);
    Route::post('/cases/{id}/ai-parse', [Cas::class, 'aiParse']);
});

Route::middleware('role:admin,eg')->group(function () {
    Route::get('/engineers/{id}/messages', [Eng::class, 'messages']);
    Route::post('/engineers/{id}/messages', [Eng::class, 'postMessage']);
    Route::post('/contracts/{id}/followup', [Pip::class, 'followup']);
});

Route::middleware('role:ses,eg')->post('/applications/{id}/withdraw', [Pip::class, 'withdraw']);

// 連絡メール（v0.8.0）：管理者・SES（担当者）・エンジニアが、送れる範囲の人にメールを送る。範囲は DirectMail が決める
Route::middleware('role:admin,ses,eg')->group(function () {
    // 契約書のダウンロード（管理者・契約の企業の担当者・契約ご本人のエンジニア。可否は ContractFiles::canView）
    Route::get('/contracts/{id}/files/{fid}', [Upper::class, 'file'])->whereNumber('fid');
    Route::get('/mails', [DMail::class, 'index']);
    Route::get('/mails/new', [DMail::class, 'create']);
    Route::post('/mails', [DMail::class, 'store'])->middleware('throttle:10,1');
    Route::get('/mails/{id}', [DMail::class, 'show']);
});

// ---------- 管理者 ----------
Route::middleware('role:admin')->group(function () {
    Route::post('/contracts/{id}/extend', [Pip::class, 'extend']);
    Route::post('/contracts/{id}/end', [Pip::class, 'end']);
    // 受信メールの扱い（v0.12.0）：元のメールの取り出し、紐付け・外す・対象外・戻す
    Route::get('/inbound/{id}/raw', [Inb::class, 'raw']);
    Route::post('/inbound/{id}/link', [Inb::class, 'link']);
    Route::post('/inbound/{id}/unlink', [Inb::class, 'unlink']);
    Route::post('/inbound/{id}/ignore', [Inb::class, 'ignore']);
    Route::post('/inbound/{id}/restore', [Inb::class, 'restore']);

    Route::prefix('admin')->group(function () {
        Route::get('/inbound', [Inb::class, 'admin']);
        Route::post('/inbound/fetch', [Inb::class, 'fetch'])->middleware('throttle:6,1');
        Route::get('/', [Adm::class, 'dashboard']);
        Route::get('/ses', [Adm::class, 'sesIndex']);
        Route::get('/ses/new', [Adm::class, 'sesNew']);
        Route::post('/ses', [Adm::class, 'sesStore']);
        Route::get('/ses/{id}', [Adm::class, 'sesShow']);
        Route::get('/ses/{id}/edit', [Adm::class, 'sesEdit']);
        Route::get('/ses/{id}/users/new', [Adm::class, 'sesUserNew']);
        Route::get('/ses/{id}/users/{uid}', [Adm::class, 'sesUserShow'])->whereNumber('uid');
        Route::post('/ses/{id}/delete', [Adm::class, 'sesDelete']);
        Route::post('/ses/{id}', [Adm::class, 'sesUpdate']);
        Route::get('/ses/{id}/approve', [Adm::class, 'sesApproveForm']);
        Route::post('/ses/{id}/approve', [Adm::class, 'sesApprove']);
        Route::post('/ses/{id}/suspend', [Adm::class, 'sesSuspend']);
        Route::post('/ses/{id}/resume', [Adm::class, 'sesResume']);
        Route::post('/ses/{id}/users', [Adm::class, 'sesUsers'])->middleware('throttle:20,1');
        Route::post('/ses/{id}/rep', [Adm::class, 'changeRep']);
        // 管理者が、1つの会社の担当者を兼ねる・やめる（自分のことだけ。v0.11.0）
        Route::post('/ses/{id}/staff-dual', [Adm::class, 'staffDual']);
        Route::post('/ses/{id}/staff-dual/stop', [Adm::class, 'staffDualStop']);
        Route::get('/engineers', [Adm::class, 'engineers']);
        Route::get('/engineers/{id}/results', [Adm::class, 'engineerResults'])->whereNumber('id'); // エンジニア1人の実績一覧
        Route::post('/engineers/operator', [Adm::class, 'operator']);
        Route::get('/providers', [Prov::class, 'index']);
        Route::get('/providers/cases', [Prov::class, 'cases']); // 受けた案件（原文）。全社の分（v0.17.0）
        Route::get('/providers/new', [Prov::class, 'create']);
        Route::post('/providers', [Prov::class, 'store']);
        Route::get('/providers/{id}', [Prov::class, 'show'])->whereNumber('id');
        Route::get('/providers/{id}/edit', [Prov::class, 'edit'])->whereNumber('id');
        Route::post('/providers/{id}/delete', [Prov::class, 'destroy'])->whereNumber('id');
        Route::post('/providers/{id}', [Prov::class, 'update'])->whereNumber('id');
        Route::get('/cases', [Adm::class, 'cases']);
        Route::get('/applications', [Adm::class, 'applications']);
        Route::get('/applications/{case}/{eg}', [Adm::class, 'application'])->whereNumber(['case', 'eg']); // 案件×エンジニアの詳細（見るだけ）
        Route::get('/upper', [Adm::class, 'upper']); // 上位調整一覧
        Route::get('/contracts', [Adm::class, 'contracts']);
        Route::get('/invoices', [Adm::class, 'invoices']);
        Route::post('/invoices/build', [Adm::class, 'buildInvoices']);
        Route::post('/invoices/{id}/issue', [Adm::class, 'issueInvoice']);
        Route::post('/invoices/{id}/paid', [Adm::class, 'paidInvoice']);
        Route::get('/messages', [Adm::class, 'messages']);
        Route::get('/mail', [Adm::class, 'mail']);
        Route::get('/mail/{id}', [Adm::class, 'mailShow']);
        Route::post('/mail/{id}/resend', [Adm::class, 'resend']);
        Route::post('/mail/flush', [Adm::class, 'flush']);
        Route::post('/mail/broadcast', [Adm::class, 'broadcast']);
        Route::get('/reports', [Adm::class, 'reports']);
        Route::get('/settings', [Adm::class, 'settings']);
        Route::post('/settings', [Adm::class, 'saveSettings']);
        Route::post('/settings/testmail', [Adm::class, 'testMail']);
        Route::get('/admins', [Adm::class, 'adminsIndex']);
        Route::get('/admins/new', [Adm::class, 'adminNew']);
        Route::post('/admins', [Adm::class, 'admins']);
        Route::post('/admins/{id}/suspend', [Adm::class, 'adminSuspend']);
        Route::post('/admins/{id}/resume', [Adm::class, 'adminResume']);
        Route::post('/admins/{id}/delete', [Adm::class, 'adminDelete']);
        Route::get('/admins/{id}', [Adm::class, 'adminShow']);
        Route::get('/admins/{id}/edit', [Adm::class, 'adminEdit']);
        Route::post('/admins/{id}', [Adm::class, 'adminUpdate']);
        Route::get('/audit', [Adm::class, 'audit']);
        Route::get('/ai', [Ai::class, 'index']);
        Route::get('/skills', [Adm::class, 'skills']);
        Route::post('/skills', [Adm::class, 'addSkill']);
        Route::post('/skills/{id}', [Adm::class, 'updateSkill']);
        Route::post('/skills/{id}/merge', [Adm::class, 'mergeSkill']);
    });
});

// ---------- SES ----------
Route::middleware('role:ses')->prefix('ses')->group(function () {
    // プロバイダー：見る・登録するだけ（編集・削除は管理者）
    Route::get('/providers', [Prov::class, 'index']);
    Route::get('/providers/cases', [Prov::class, 'cases']); // 受けた案件（原文）。自社が受注 SES の分（v0.17.0）
    Route::get('/providers/new', [Prov::class, 'create']);
    Route::post('/providers', [Prov::class, 'store']);
    Route::get('/providers/{id}', [Prov::class, 'show'])->whereNumber('id');
    Route::get('/', [Ses::class, 'dashboard']);
    Route::get('/engineers', [Ses::class, 'engineers']);
    Route::get('/engineers/{id}/results', [Ses::class, 'results'])->whereNumber('id'); // エンジニア1人の実績一覧
    Route::get('/cases', [Ses::class, 'cases']);
    Route::get('/applications', [Ses::class, 'applications']);
    Route::get('/applications/{case}/{eg}', [Ses::class, 'application'])->whereNumber(['case', 'eg']); // 案件×エンジニアの詳細（v0.29.0）
    Route::get('/applications/{case}/{eg}/check', [Ses::class, 'applicationCheck'])->whereNumber(['case', 'eg']); // EG応募確認（v0.54.1。必須・尚可などの印→提案メールを作る）
    Route::post('/applications/{case}/add', [Ses::class, 'applicationAdd'])->whereNumber('case')->middleware('throttle:30,1'); // 一覧から EG・担当者を追加（v0.46.0）
    Route::get('/upper', [Ses::class, 'upper']); // 上位調整一覧（v0.28.0）
    Route::get('/contracts', [Ses::class, 'contracts']);
    Route::get('/invoices', [Ses::class, 'invoices']);
    Route::get('/company', [Ses::class, 'company']);
    Route::get('/company/edit', [Ses::class, 'companyEdit']);
    Route::post('/company', [Ses::class, 'saveCompany']);
    // 担当者の仮登録は SES だけ（担当者は 403）
    Route::get('/company/users/new', [Ses::class, 'userNew']);
    Route::post('/company/users', [Ses::class, 'userStore'])->middleware('throttle:20,1');
});

// ---------- エンジニア ----------
Route::middleware('role:eg')->group(function () {
    Route::get('/eg/consent', [Eg::class, 'consentForm']);
    Route::post('/eg/consent', [Eg::class, 'consent']);
    Route::get('/eg', [Eg::class, 'home']);
    Route::get('/eg/offers', [Eg::class, 'offers']);
    // 「案件」の応募・問合・見送の画面（v0.36.0）。送り先は /cases/{id}/… の今の道
    Route::get('/eg/offers/{case}/apply', [Eg::class, 'applyForm'])->whereNumber('case');
    Route::get('/eg/offers/{case}/question', [Eg::class, 'questionForm'])->whereNumber('case');
    Route::get('/eg/offers/{case}/decline', [Eg::class, 'declineForm'])->whereNumber('case');
    Route::get('/eg/applications', [Eg::class, 'applications']);
    Route::post('/contracts/{id}/reports', [WRep::class, 'store'])->middleware('throttle:20,1');
    Route::get('/eg/contracts', [Eg::class, 'contracts']); // 自分の契約の一覧（契約書も、ここから開く）
    // v0.44.0 面談の日程の回答（本人の分だけ）
    Route::get('/eg/interviews/{id}/answer', [Eg::class, 'answerForm']);
    Route::post('/eg/interviews/{id}/answer', [Eg::class, 'answer']);
    // v0.60.0 書類の修正のお願い（本人の分だけ）
    Route::get('/eg/doc-fixes/{id}', [Eg::class, 'docFix'])->whereNumber('id');
    Route::post('/eg/doc-fixes/{id}/upload', [Eg::class, 'docFixUpload'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/eg/doc-fixes/{id}/report', [Eg::class, 'docFixReport'])->whereNumber('id')->middleware('throttle:20,1');
    Route::post('/cases/{id}/decline', [Cas::class, 'decline']);
    Route::post('/interviews/{id}/memo', [Pip::class, 'memo']);
    Route::get('/eg/profile', fn () => redirect('/engineers/'.auth()->user()->engineer_id));
    Route::post('/engineers/{id}/confirm', [Eng::class, 'confirm']);
    Route::get('/eg/sheet', fn () => redirect('/engineers/'.auth()->user()->engineer_id.'/sheet'));
    Route::get('/eg/messages', fn () => redirect('/engineers/'.auth()->user()->engineer_id.'/messages'));
});
