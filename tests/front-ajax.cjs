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
  URL,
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
console.log(passed + ' front AJAX address cases passed.');
