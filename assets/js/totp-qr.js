// SPDX-License-Identifier: GPL-3.0-or-later
// Two-factor set-up (D69): draws the otpauth URI of `.wk-mfa-qr[data-otpauth]` as a QR code with
// assets/qrcode.js, in the browser: the secret goes to no other server. Without JavaScript the
// key shown beside it is typed into the authenticator app instead.
(function () {
  'use strict';
  document.querySelectorAll('.wk-mfa-qr[data-otpauth]').forEach(function (box) {
    if (typeof qrcode !== 'function') {
      return;
    }
    var qr = qrcode(0, 'M');
    qr.addData(box.getAttribute('data-otpauth'));
    qr.make();
    box.innerHTML = qr.createSvgTag({ cellSize: 4, margin: 2, scalable: true, alt: { text: box.getAttribute('aria-label') || '' } });
  });
})();
