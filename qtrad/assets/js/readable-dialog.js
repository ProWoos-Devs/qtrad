/* Plugins screen: asks before qTrad is deactivated. Without this script the link deactivates as always. */
(function () {
  'use strict';
  var config = window.qtradReadableDialog;
  if (!config) return;
  var row = null;
  Array.prototype.forEach.call(document.querySelectorAll('tr[data-plugin]'), function (one) { if (one.getAttribute('data-plugin') === config.plugin) row = one; });
  var link = row && row.querySelector('.deactivate a');
  if (!link) return;
  var dialog = null, back = null;
  function element(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text) node.textContent = text;
    return node;
  }
  function close() {
    if (!dialog) return;
    dialog.parentNode.removeChild(dialog);
    dialog = null;
    document.removeEventListener('keydown', keys, true);
    if (back) back.focus();
  }
  function keys(event) {
    if (event.key === 'Escape' || event.key === 'Esc') { event.preventDefault(); event.stopPropagation(); return close(); }
    if (event.key !== 'Tab') return;
    var items = dialog.querySelectorAll('a[href], button'), first = items[0], last = items[items.length - 1];
    if (!dialog.contains(document.activeElement)) { event.preventDefault(); first.focus(); }
    else if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
  }
  function open(go) {
    back = document.activeElement || link;
    dialog = element('div', 'qtrad-readable-backdrop');
    var box = element('div', 'qtrad-readable-dialog'), title = element('h2', '', config.title), text = element('p', '', config.text), buttons = element('p', 'qtrad-readable-dialog__buttons');
    title.id = 'qtrad-readable-dialog-title';
    text.id = 'qtrad-readable-dialog-text';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-labelledby', title.id);
    box.setAttribute('aria-describedby', text.id);
    var readable = element('a', 'button button-primary', config.readable), plain = element('a', 'button', config.plain), cancel = element('button', 'button', config.cancel);
    readable.href = config.page;
    plain.href = link.href;
    if (go) plain.addEventListener('click', function (event) { event.preventDefault(); close(); go(); });
    cancel.type = 'button';
    cancel.addEventListener('click', close);
    dialog.addEventListener('mousedown', function (event) { if (event.target === dialog) close(); });
    buttons.appendChild(readable); buttons.appendChild(plain); buttons.appendChild(cancel);
    box.appendChild(title); box.appendChild(text); box.appendChild(buttons);
    dialog.appendChild(box);
    document.body.appendChild(dialog);
    document.addEventListener('keydown', keys, true);
    readable.focus();
  }
  link.addEventListener('click', function (event) {
    // A click with a modifier key, or a second one while the dialog is open, goes its usual way.
    if (dialog || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    open();
  });
  // The same for "Deactivate" in the list of bulk actions with qTrad ticked.
  var form = document.getElementById('bulk-action-form'), box = row.querySelector('.check-column input[type="checkbox"]'), sure = false;
  if (form && box) form.addEventListener('submit', function (event) {
    var picked = false;
    Array.prototype.forEach.call(form.querySelectorAll('select[name="action"], select[name="action2"]'), function (select) { if (select.value === 'deactivate-selected') picked = true; });
    if (sure || dialog || !picked || !box.checked) return;
    event.preventDefault();
    open(function () { sure = true; form.submit(); });
  });
})();
