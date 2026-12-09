// v0.44.0 先方の画面の小さな手助け（無くても入力・送信はできる）
(function () {
  // 候補の行：4つ目より後の空の行はたたんでおき、「候補を足す」で1つずつ出す
  var rows = Array.prototype.slice.call(document.querySelectorAll('[data-slot-row]'));
  var add = document.querySelector('[data-slot-add]');
  var filled = function (row) {
    return Array.prototype.some.call(row.querySelectorAll('input, select'), function (el) { return el.name.indexOf('[kind]') < 0 && el.value !== ''; });
  };
  if (add && rows.length) {
    rows.forEach(function (row, i) { if (i >= 3 && !filled(row)) row.hidden = true; });
    add.hidden = !rows.some(function (r) { return r.hidden; });
    add.addEventListener('click', function () {
      var next = rows.filter(function (r) { return r.hidden; })[0];
      if (next) next.hidden = false;
      add.hidden = !rows.some(function (r) { return r.hidden; });
    });
  }

  // 日程の確定：選んだ候補の日付・時刻を、下の欄に入れる
  Array.prototype.forEach.call(document.querySelectorAll('[data-slot-pick]'), function (el) {
    el.addEventListener('change', function () {
      ['date', 'from', 'to'].forEach(function (k) {
        var input = document.querySelector('input[name="' + k + '"]');
        if (input) input.value = el.getAttribute('data-' + k) || '';
      });
    });
  });

  // 面談の結果：選んだ結果の欄だけを出す
  var picks = document.querySelectorAll('input[name="result"]');
  var show = function () {
    var on = document.querySelector('input[name="result"]:checked');
    Array.prototype.forEach.call(document.querySelectorAll('[data-result]'), function (box) {
      box.hidden = !on || box.getAttribute('data-result') !== on.value;
    });
  };
  if (picks.length) {
    Array.prototype.forEach.call(picks, function (el) { el.addEventListener('change', show); });
    show();
  }
})();
