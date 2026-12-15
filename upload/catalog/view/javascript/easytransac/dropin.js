(function () {
  var el = document.getElementById('easytransac-dropin');
  if (!el || !window.EasyDropin) {
    return;
  }
  var error = document.querySelector('.easytransac-dropin-error');
  var back = el.getAttribute('data-return');
  Promise.resolve(window.EasyDropin.init({ token: el.getAttribute('data-token'), container: el })).then(function (dropin) {
    if (!dropin || !dropin.on) {
      return;
    }
    // The order is confirmed by the shop with EasyTransac, not by these events.
    dropin.on('paymentSuccess', function () { setTimeout(function () { window.location.href = back; }, 4500); });
    dropin.on('paymentPending', function () { window.location.href = back; });
    dropin.on('paymentFailed', function () { if (error) { error.hidden = false; } });
  });
})();
