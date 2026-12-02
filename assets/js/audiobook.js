// SPDX-License-Identifier: GPL-3.0-or-later
// The page read aloud (templates/partials/audiobook.php): a part that ends plays the next; one plays at a time
(function () {
  'use strict';
  document.querySelectorAll('[data-audiobook]').forEach(function (box) {
    var players = Array.prototype.slice.call(box.querySelectorAll('audio'));
    players.forEach(function (player, i) {
      player.addEventListener('play', function () {
        players.forEach(function (other) { if (other !== player) { other.pause(); } });
      });
      player.addEventListener('ended', function () {
        var next = players[i + 1];
        if (next) {
          next.play();
        }
      });
    });
  });
})();
