// SPDX-License-Identifier: GPL-3.0-or-later
// Two-factor set-up (D69): draws the otpauth URI of `.wk-mfa-qr[data-otpauth]` as a QR code with
// assets/qrcode.js, in the browser: the secret goes to no other server. When it cannot be drawn
// (script blocked or failed) a line says so and the key beside it is typed into the app instead.
// Also the "copy key" button, shown only here since it needs JavaScript.
(function () {
  'use strict';
  document.querySelectorAll('.wk-mfa-qr[data-otpauth]').forEach(function (box) {
    try {
      if (typeof qrcode !== 'function') {
        throw new Error('qrcode.js missing');
      }
      var qr = qrcode(0, 'M');
      qr.addData(box.getAttribute('data-otpauth'));
      qr.make();
      box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true, alt: { text: box.getAttribute('aria-label') || '' } });
    } catch (err) {
      box.classList.add('is-failed');
      box.textContent = box.getAttribute('data-failed') || '';
    }
  });
  document.querySelectorAll('[data-copy-target]').forEach(function (button) {
    var source = document.getElementById(button.getAttribute('data-copy-target'));
    if (!source || !navigator.clipboard) {
      return;
    }
    button.hidden = false;
    button.addEventListener('click', function () {
      navigator.clipboard.writeText(source.textContent.replace(/\s+/g, '')).then(function () {
        var label = button.querySelector('span');
        var was = label.textContent;
        label.textContent = button.getAttribute('data-copied') || was;
        setTimeout(function () { label.textContent = was; }, 1800);
      });
    });
  });
})();
