/*
 * Visitor AJAX requests carry the language of the page that sends them, so a
 * quiz is checked in that language even when the browser sends no referrer
 * and the language cookie holds the language of another visit or tab.
 */
(function () {
	'use strict';
	var cfg = window.qtradFrontAjax;
	if (!cfg || !cfg.language || !cfg.url || !window.URL) { return; }
	// Relative addresses resolve against the document base, as the browser resolves them.
	function base() { return (window.document && window.document.baseURI) || window.location.href; }
	var target;
	try { target = new window.URL(cfg.url, base()); } catch (error) { return; }
	function tag(url) {
		try {
			var parsed = new window.URL(url, base());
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
		var Req = window.Request;
		window.fetch = function (input, init) {
			var self = this;
			if (typeof input === 'string' || input instanceof window.URL) { input = tag(String(input)); }
			else if (Req && input instanceof Req && !input.bodyUsed && tag(input.url) !== input.url) {
				// A request's address cannot change, so the same request is built again at the tagged address,
				// with its body read from a copy and every option kept.
				var request = input, url = tag(input.url);
				var rebuild = function (data) {
					var options = { method: request.method, headers: request.headers, mode: 'navigate' === request.mode ? 'same-origin' : request.mode, credentials: request.credentials, cache: request.cache, redirect: request.redirect, referrer: request.referrer, referrerPolicy: request.referrerPolicy, integrity: request.integrity, keepalive: request.keepalive, signal: request.signal };
					if (data !== undefined) { options.body = data; }
					var tagged;
					try { tagged = new Req(url, options); } catch (error) { tagged = request; }
					return send.call(self, tagged, init);
				};
				if (/^(GET|HEAD)$/i.test(request.method) || request.body === null) { return rebuild(undefined); }
				// A body is read before sending, which a request sent as the page unloads does not survive,
				// so a keepalive request goes out as it is; so does one whose body cannot be read, and fetch
				// reports that as it would.
				var copy = null;
				if (!request.keepalive) { try { copy = request.clone(); } catch (error) { copy = null; } }
				if (!copy) { return send.call(this, input, init); }
				return copy.arrayBuffer().then(rebuild);
			}
			return send.call(this, input, init);
		};
	}
})();
