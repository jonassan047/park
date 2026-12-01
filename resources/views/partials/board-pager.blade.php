{{-- 一覧の表の下のページ送り。$board は page・pages を持つ配列、$link はページ番号から URL を作る関数 --}}
@if($board['pages'] > 1)
<nav class="pager">
@if($board['page'] > 1)<a href="{{ $link($board['page'] - 1) }}">← 前へ</a>@endif
@for($n = 1; $n <= $board['pages']; $n++)@if($n === $board['page'])<b>{{ $n }}</b>@else<a href="{{ $link($n) }}">{{ $n }}</a>@endif @endfor
@if($board['page'] < $board['pages'])<a href="{{ $link($board['page'] + 1) }}">次へ →</a>@endif
</nav>
@endif
