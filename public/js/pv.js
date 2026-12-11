// v0.44.0 先方の画面の小さな手助け（無くても入力・送信はできる。欄の出し分けは CSS でする）
(function () {
  // 日程の確定：選んだ候補の日付・時刻を、下の欄に入れる
  Array.prototype.forEach.call(document.querySelectorAll('[data-slot-pick]'), function (el) {
    el.addEventListener('change', function () {
      ['date', 'from', 'to'].forEach(function (k) {
        var input = document.querySelector('input[name="' + k + '"]');
        if (input) input.value = el.getAttribute('data-' + k) || '';
      });
    });
  });
})();
