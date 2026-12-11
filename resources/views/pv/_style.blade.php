{{-- 面談の形式と、場所・URL。ラジオと欄を同じ親の中に並べ、CSS だけで出し分ける（オンライン＝URL だけ／対面＝場所だけ）
     $choices：選べる形式／$style・$place・$onlineInfo：はじめの値 --}}
<fieldset class="style-pick">
    <legend>面談の形式<i>必須</i></legend>
    @foreach ($choices as $k)
        <input type="radio" class="seg-in" id="style-{{ $k }}" name="style" value="{{ $k }}" required @checked(old('style', $style) === $k)><label class="seg" for="style-{{ $k }}">{{ lbl('ivStyle', $k) }}</label>
    @endforeach
    <label class="field f-place"><span>場所（対面のときは必須）</span><input type="text" name="place" maxlength="255" value="{{ old('place', $place) }}"></label>
    <label class="field f-online"><span>オンラインの方法・URL（任意）</span><input type="text" name="online_info" maxlength="255" value="{{ old('online_info', $onlineInfo) }}"></label>
</fieldset>
