{{-- エンジニアの応募のフォーム（案件の画面と「案件」の応募の画面で共用）。$c は案件。$from は戻り先の印（無ければ付けない）。
     v0.40.0 から、メールのリンクの「応募したい」と同じフォーム（cases/_apply_answers） --}}
@php
$egMe = \Illuminate\Support\Facades\DB::table('engineers')->find((int) auth()->user()->engineer_id);
$egMat = \App\Services\ApplyAnswers::material($c, $egMe);
@endphp
<form method="post" action="{{ url('/cases/'.$c->id.'/apply') }}">@csrf
@if(!empty($from))<input type="hidden" name="from" value="{{ $from }}">@endif
@include('cases._apply_answers', ['c' => $c, 'e' => $egMe, 'mat' => $egMat, 'askUrl' => url('/cases/'.$c->id.'#thread')])
<button class="btn">この案件に応募する</button></form>
