/* Tools > qTrad: runs a step after the other without loading the page each time. Without this script every button sends its form and does one step. */
(function () {
  'use strict';
  var config = window.qtradReadable, status = document.getElementById('qtrad-readable-status');
  if (!config || !status || !window.wp || !window.wp.ajax) return;
  var next = { start: 'convert', undo: 'undo_go' };
  function say(text) {
    status.textContent = text;
    var line = document.querySelector('.qtrad-readable-progress');
    if (line) line.textContent = text;
  }
  // Leaving the page while its other scripts are still arriving would leave them half loaded.
  function loaded(then) {
    if (document.readyState === 'complete') then(); else window.addEventListener('load', then);
  }
  function run(form) {
    var data = {}, waits = 0, buttons = document.querySelectorAll('.qtrad-readable-form button');
    Array.prototype.forEach.call(form.elements, function (field) { if (field.name) data[field.name] = field.value; });
    data._wpnonce = config.nonce;
    Array.prototype.forEach.call(buttons, function (button) { button.disabled = true; });
    form.setAttribute('aria-busy', 'true');
    function stop(text) {
      say(text || config.stopped);
      if (window.wp.a11y) window.wp.a11y.speak(text || config.stopped, 'assertive');
      form.removeAttribute('aria-busy');
      Array.prototype.forEach.call(buttons, function (button) { button.disabled = false; });
    }
    function step() {
      window.wp.ajax.post('qtrad_readable', data).done(function (result) {
        if (result.error === 'busy' && waits++ < 30) {
          say(config.busy);
          return window.setTimeout(step, 2000);
        }
        if (result.error) return stop();
        waits = 0;
        say(result.text);
        data.op = next[data.op] || data.op;
        delete data.again;
        if (result.finished) return loaded(function () { window.location.replace(window.location.href.split('#')[0]); });
        step();
      }).fail(function (result) { stop(result && result.text); });
    }
    step();
  }
  Array.prototype.forEach.call(document.querySelectorAll('form[data-qtrad-run="click"], form[data-qtrad-run="auto"]'), function (form) {
    form.addEventListener('submit', function (event) {
      if (!form.checkValidity || form.checkValidity()) { event.preventDefault(); run(form); }
    });
  });
  var auto = document.querySelector('form[data-qtrad-run="auto"]');
  if (auto) run(auto);
})();
