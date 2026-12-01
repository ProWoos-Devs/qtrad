#!/usr/bin/env node
// assets/js/front-ajax.js: visitor AJAX requests to the site's admin-ajax.php carry the page language,
// and every address keeps its exact spelling apart from that one added argument.
'use strict';
const path = require('path');
const assert = require('assert');
const opened = [];
global.window = {
  qtradFrontAjax: { url: 'http://example.test/wp-admin/admin-ajax.php', param: 'qtrad_page_lang', language: 'de' },
  location: { href: 'http://example.test/de/kurs/' },
  document: { baseURI: 'http://example.test/de/kurs/' },
  URL,
  Request,
  XMLHttpRequest: function () {},
  fetch: function (input) { return input; },
};
window.XMLHttpRequest.prototype.open = function (method, url) { opened.push([method, url, arguments.length]); };
require(path.join(__dirname, '../qtrad/assets/js/front-ajax.js'));
const cases = [
  ['//example.test/wp-admin/admin-ajax.php', '//example.test/wp-admin/admin-ajax.php?qtrad_page_lang=de'],
  ['http://example.test/wp-admin/admin-ajax.php?action=a%20b+c&flag', 'http://example.test/wp-admin/admin-ajax.php?action=a%20b+c&flag&qtrad_page_lang=de'],
  ['/wp-admin/admin-ajax.php?', '/wp-admin/admin-ajax.php?qtrad_page_lang=de'],
  ['/wp-admin/admin-ajax.php?a=1&', '/wp-admin/admin-ajax.php?a=1&qtrad_page_lang=de'],
  ['/wp-admin/admin-ajax.php#x?y', '/wp-admin/admin-ajax.php?qtrad_page_lang=de#x?y'],
  ['/wp-admin/admin-ajax.php ', '/wp-admin/admin-ajax.php?qtrad_page_lang=de'],
  ['/wp-admin/admin-ajax.php?qtrad_page_lang=es', '/wp-admin/admin-ajax.php?qtrad_page_lang=es'],
  ['http://other.test/wp-admin/admin-ajax.php', 'http://other.test/wp-admin/admin-ajax.php'],
  ['/wp-json/wp/v2/posts', '/wp-json/wp/v2/posts'],
];
let passed = 0;
for (const [input, expected] of cases) {
  const xhr = new window.XMLHttpRequest();
  xhr.open('POST', input, true);
  assert.strictEqual(opened[opened.length - 1][1], expected, 'XHR ' + JSON.stringify(input));
  assert.strictEqual(opened[opened.length - 1][2], 3, 'XHR keeps its other arguments');
  assert.strictEqual(window.fetch(input), expected, 'fetch ' + JSON.stringify(input));
  assert.strictEqual(new URL(window.fetch(input), 'http://example.test/').searchParams.get('qtrad_page_lang') !== null || expected === input, true);
  passed++;
}
const object = new URL('http://example.test/wp-admin/admin-ajax.php?x=1');
assert.strictEqual(window.fetch(object), 'http://example.test/wp-admin/admin-ajax.php?x=1&qtrad_page_lang=de', 'fetch URL object');
passed++;
// A relative address resolves against the document base, as the browser resolves it.
window.document.baseURI = 'http://example.test/wp-admin/';
assert.strictEqual(window.fetch('admin-ajax.php'), 'admin-ajax.php?qtrad_page_lang=de', 'relative address with a base element');
window.document.baseURI = 'http://example.test/de/kurs/';
assert.strictEqual(window.fetch('admin-ajax.php'), 'admin-ajax.php', 'relative address elsewhere');
passed += 2;
// A Request is built again at the tagged address with its method, headers and body.
(async () => {
  const body = new URLSearchParams({ action: 'wp_pro_quiz_admin_ajax', func: 'checkAnswers' });
  const sent = await window.fetch(new Request('http://example.test/wp-admin/admin-ajax.php?x=1', { method: 'POST', body, headers: { 'X-Test': 'kept' }, credentials: 'include' }));
  assert.strictEqual(sent.url, 'http://example.test/wp-admin/admin-ajax.php?x=1&qtrad_page_lang=de', 'Request address');
  assert.deepStrictEqual([sent.method, sent.headers.get('x-test'), sent.credentials, await sent.text()], ['POST', 'kept', 'include', body.toString()], 'Request keeps its options and body');
  assert.ok(/^application\/x-www-form-urlencoded/.test(sent.headers.get('content-type')), 'Request keeps its content type');
  const get = await window.fetch(new Request('http://example.test/wp-admin/admin-ajax.php?action=a'));
  assert.strictEqual(get.url, 'http://example.test/wp-admin/admin-ajax.php?action=a&qtrad_page_lang=de', 'GET Request address');
  const other = new Request('http://example.test/wp-json/wp/v2/posts', { method: 'POST', body: 'x' });
  assert.strictEqual(await window.fetch(other), other, 'other Request unchanged');
  // A keepalive request with a body goes out at once, as sent, since the page may be unloading.
  const unload = new Request('http://example.test/wp-admin/admin-ajax.php', { method: 'POST', body: 'unload=1', keepalive: true });
  assert.strictEqual(window.fetch(unload), unload, 'keepalive Request sent synchronously');
  // A locked body is left to fetch, which rejects it, instead of throwing from the call.
  const locked = new Request('http://example.test/wp-admin/admin-ajax.php', { method: 'POST', body: new ReadableStream({ start(c) { c.enqueue(new TextEncoder().encode('x')); c.close(); } }), duplex: 'half' });
  locked.body.getReader();
  assert.strictEqual(window.fetch(locked), locked, 'locked Request passed to fetch');
  passed += 5;
  console.log(passed + ' front AJAX address cases passed.');
})().catch((error) => { console.error(error); process.exit(1); });
