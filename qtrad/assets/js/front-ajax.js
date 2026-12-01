/*
 * Visitor AJAX requests carry the language of the page that sends them, so a
 * quiz is checked in that language even when the browser sends no referrer
 * and the language cookie holds the language of another visit or tab.
 */
(function () {
	'use strict';
	var cfg = window.qtradFrontAjax;
	if (!cfg || !cfg.language || !cfg.url || !window.URL) { return; }
	var target;
	try { target = new window.URL(cfg.url, window.location.href); } catch (error) { return; }
	function tag(url) {
		try {
			var parsed = new window.URL(url, window.location.href);
			if (parsed.host !== target.host || parsed.pathname !== target.pathname || parsed.searchParams.has(cfg.param)) { return url; }
			// The address stays as it was written; only the argument is added, before any fragment.
			// Spaces and control characters around it are dropped, as the browser itself drops them.
			url = url.replace(/^[\u0000-\u0020]+|[\u0000-\u0020]+$/g, '');
			var hash = url.indexOf('#'), head = hash < 0 ? url : url.slice(0, hash), tail = hash < 0 ? '' : url.slice(hash);
			var glue = head.indexOf('?') < 0 ? '?' : (/[?&]$/.test(head) ? '' : '&');
			return head + glue + encodeURIComponent(cfg.param) + '=' + encodeURIComponent(cfg.language) + tail;
		} catch (error) {
			return url;
		}
	}
	var open = window.XMLHttpRequest && window.XMLHttpRequest.prototype.open;
	if (open) {
		window.XMLHttpRequest.prototype.open = function (method, url) {
			var args = Array.prototype.slice.call(arguments);
			if (typeof url === 'string' || (window.URL && url instanceof window.URL)) { args[1] = tag(String(url)); }
			return open.apply(this, args);
		};
	}
	var send = window.fetch;
	if (send) {
		window.fetch = function (input, init) {
			if (typeof input === 'string' || input instanceof window.URL) { input = tag(String(input)); }
			return send.call(this, input, init);
		};
	}
})();
