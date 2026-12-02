{{-- 「案件内容」の欄の、AI の読み直しの状態（1行。v0.37.0）。比べる表は出さない（2026-12-02 TEZZO「比較は不要」）。
     登録のときに AI が規則と違う読み方をした案件（ボタンで頼んだものではない）だけ、使うかどうかのボタンを出す --}}
@isset($ai)
@php $aj = $ai['job']; @endphp
@if(!config('park.case_ai_wip') && $aj)
@if(in_array($aj->status, ['queued', 'running']))
<p class="note">AI が読み直しています（1件 1〜4分ほど。手元の PC が止まっていると進みません）。終わると、必須・尚可がそのまま入れ替わります。</p>
@elseif($aj->status === 'applied')
<p class="muted">{{ $ai['manual'] ? 'AI で読み直しました' : 'AI で読んだ結果です' }}（{{ fmt_dt($aj->done_at) }}）。</p>
@elseif($aj->status === 'failed')
<p class="muted">AI で読めませんでした（{{ $aj->error }}）。規則で読んだ結果のままです。</p>
@elseif($aj->status === 'dropped' && $ai['skip'])
<p class="muted">AI が必須・尚可を読めなかったので、今のままにしました。</p>
@elseif($aj->status === 'done' && !$ai['stale'])
<p class="note">AI の読み方が、規則で読んだ結果と違います。今は規則で読んだ結果です。
<x-post :action="'/ai-jobs/'.$aj->id.'/apply-case'" label="AI の結果を使う" cls="small" /> <x-post :action="'/ai-jobs/'.$aj->id.'/drop'" label="今のままにする" cls="ghost small" /></p>
@endif
@endif
@endisset
