/*
 * LearnDash question and quiz screens: answers, sort strings, messages, hints,
 * result texts and quiz materials show the language chosen in the editor's
 * language switcher. Each field posts one value with every language.
 */
(function () {
	'use strict';
	var cfg = window.qtradLearnDashConfig, codec = window.qtradCodec;
	if (!cfg || !codec) { return; }
	var langs = cfg.enabled || [], active = window.qtradEditLanguage || cfg.editLang || langs[0], entries = [], bound = [];
	var editors = ['correctMsg', 'incorrectMsg', 'tipMsg', 'cloze', 'assessment', 'learndash-quiz-display-content-settings_quiz_materials'];
	for (var i = 0; i < 15; i++) { editors.push('resultText_' + i); }

	function entryOf(node) {
		var index = bound.indexOf(node);
		return index < 0 ? null : entries[index];
	}
	function write(entry) {
		var value = codec.join(entry.texts, entry.format, langs, !!cfg.forceMarkers);
		if (entry.setStored) { entry.setStored(value); } else { entry.store.value = value; }
	}
	function describe(node) {
		node.lang = active;
		if (document.getElementById('qtrad-language-status')) { node.setAttribute('aria-describedby', 'qtrad-language-status'); }
	}
	function editorOf(entry) {
		var ed = entry.id && window.tinymce && window.tinymce.get(entry.id);
		return ed && ed.initialized && !ed.isHidden() ? ed : null;
	}
	/* The editor's text as WordPress saves it, without the paragraphs the visual editor adds. */
	function editorText(entry, ed) {
		ed.save();
		return entry.area.value;
	}
	function capture(entry) {
		if (entry.proxy) { entry.texts[active] = entry.proxy.value; }
		else {
			var ed = editorOf(entry);
			entry.texts[active] = ed ? editorText(entry, ed) : entry.area.value;
		}
		write(entry);
	}
	function present(entry) {
		var text = entry.texts[active] || '';
		if (entry.proxy) { entry.proxy.value = text; describe(entry.proxy); return; }
		entry.area.value = text;
		describe(entry.area);
		var ed = editorOf(entry);
		if (ed) {
			entry.presenting = true;
			// The text is stored as WordPress saves it, without paragraph tags; the visual editor needs them back.
			var shown = ed.getParam && ed.getParam('wpautop') && window.wp && window.wp.editor && window.wp.editor.autop ? window.wp.editor.autop(text) : text;
			try { ed.setContent(shown); } finally { entry.presenting = false; }
			if (ed.getBody()) { ed.getBody().setAttribute('lang', active); }
		}
	}

	/* Answer and sort string boxes: a visible box for the current language, the original keeps every language. */
	function bindPlain(field) {
		if (entryOf(field)) { return; }
		// LearnDash adds an answer by copying the first one, with this script's box inside; that copy is replaced.
		var next = field.nextElementSibling;
		if (next && next.classList.contains('qtrad-ld-proxy')) { next.parentNode.removeChild(next); }
		var proxy = document.createElement('textarea');
		proxy.className = field.className.replace(/\bwpProQuiz_\S+/g, '').trim() + ' qtrad-ld-proxy';
		proxy.rows = field.rows || 2;
		proxy.cols = field.cols || 50;
		proxy.style.cssText = field.style.cssText;
		var entry = { store: field, proxy: proxy, texts: codec.split(field.value, langs, false), format: codec.detect(field.value) || 'bracket' };
		field.hidden = true;
		field.setAttribute('aria-hidden', 'true');
		field.tabIndex = -1;
		field.parentNode.insertBefore(proxy, field.nextSibling);
		proxy.addEventListener('input', function () { entry.texts[active] = proxy.value; write(entry); });
		watchStore(entry);
		bound.push(field);
		entries.push(entry);
		present(entry);
	}

	/*
	 * LearnDash's "add media" appends the image, audio or video to the original box, which holds every language.
	 * What it appends goes to the language being edited; a whole new value is read again for every language.
	 */
	function watchStore(entry) {
		var field = entry.store, native = Object.getOwnPropertyDescriptor(window.HTMLTextAreaElement.prototype, 'value');
		if (!native || !native.get || !native.set) { return; }
		var own = false;
		entry.setStored = function (value) {
			own = true;
			try { field.value = value; } finally { own = false; }
		};
		Object.defineProperty(field, 'value', {
			configurable: true,
			get: function () { return native.get.call(field); },
			set: function (value) {
				value = value === null || value === undefined ? '' : String(value);
				if (own) { native.set.call(field, value); return; }
				var before = native.get.call(field);
				if (value === before) { return; }
				var added = value.indexOf(before) === 0 ? value.slice(before.length) : null;
				if (added !== null && !codec.detect(added)) {
					entry.texts[active] = (entry.texts[active] || '') + added;
				} else {
					entry.texts = codec.split(value, langs, false);
					entry.format = codec.detect(value) || entry.format;
				}
				write(entry);
				present(entry);
			}
		});
	}

	/* Rich text fields: the editor shows one language, a hidden field posts the value with every language. */
	function bindEditor(id) {
		var area = document.getElementById(id);
		if (!area || entryOf(area) || !area.getAttribute('name')) { return; }
		var store = document.createElement('input');
		store.type = 'hidden';
		store.name = area.getAttribute('name');
		store.className = 'qtrad-ld-store';
		var entry = { id: id, area: area, store: store, texts: codec.split(area.value, langs, false), format: codec.detect(area.value) || 'bracket' };
		area.removeAttribute('name');
		area.parentNode.insertBefore(store, area);
		area.addEventListener('input', function () { entry.texts[active] = area.value; write(entry); });
		bound.push(area);
		entries.push(entry);
		write(entry);
		present(entry);
		attach(window.tinymce && window.tinymce.get(id));
	}
	function attach(ed) {
		if (!ed || ed.qtradLearnDash) { return; }
		var entry = entryOf(document.getElementById(ed.id));
		if (!entry) { return; }
		ed.qtradLearnDash = true;
		ed.on('input change keyup undo redo ExecCommand', function () {
			if (entry.presenting || ed.isHidden()) { return; }
			entry.texts[active] = editorText(entry, ed);
			write(entry);
		});
		if (ed.initialized) { present(entry); }
		else { ed.on('init', function () { present(entry); }); }
	}

	function scan(root) {
		(root.querySelectorAll ? root : document).querySelectorAll('textarea.wpProQuiz_text').forEach(bindPlain);
		editors.forEach(bindEditor);
	}

	/* The Quiz Builder holds the language it was loaded in; another language needs a reload. */
	function builderNote() {
		var box = document.getElementById('learndash_quiz_builder'), note = document.getElementById('qtrad-ld-builder-note');
		if (!box) { return; }
		if (active === cfg.builderLang) { if (note) { note.parentNode.removeChild(note); } return; }
		if (!note) {
			note = document.createElement('div');
			note.id = 'qtrad-ld-builder-note';
			note.className = 'notice notice-info inline';
			note.setAttribute('role', 'status');
			var inside = box.querySelector('.inside') || box;
			inside.insertBefore(note, inside.firstChild);
		}
		var name = function (code) { return cfg.names[code] || code; };
		note.textContent = '';
		var text = document.createElement('p');
		text.textContent = cfg.builderNote.replace('%1$s', name(cfg.builderLang)).replace('%2$s', name(active));
		var link = document.createElement('a');
		link.className = 'button';
		link.href = cfg.reloadUrl.replace('__LANG__', encodeURIComponent(active));
		link.textContent = cfg.reloadLabel.replace('%s', name(active));
		text.appendChild(document.createTextNode(' '));
		text.appendChild(link);
		note.appendChild(text);
	}

	document.addEventListener('qtrad:language', function (event) {
		var lang = event.detail && event.detail.language;
		if (langs.indexOf(lang) < 0 || lang === active) { return; }
		entries.forEach(capture);
		active = lang;
		entries.forEach(present);
		builderNote();
	});
	/*
	 * LearnDash's "add graduation" finds a result text box by its field name, empties it and moves it into place.
	 * For that moment the boxes carry their names again; a result LearnDash empties starts empty in every language.
	 */
	document.addEventListener('click', function (event) {
		if (!event.target.closest || !event.target.closest('.addResult')) { return; }
		var results = entries.filter(function (entry) { return entry.id && entry.id.indexOf('resultText_') === 0; });
		var hidden = results.map(function (entry) { var item = entry.area.closest('li'); return !!(item && item.style.display === 'none'); });
		results.forEach(function (entry) {
			capture(entry);
			entry.area.setAttribute('name', entry.store.name);
			entry.store.removeAttribute('name');
		});
		window.setTimeout(function () {
			results.forEach(function (entry, index) {
				entry.store.setAttribute('name', entry.area.getAttribute('name'));
				entry.area.removeAttribute('name');
				var item = entry.area.closest('li');
				if (hidden[index] && item && item.style.display !== 'none') {
					langs.forEach(function (lang) { entry.texts[lang] = ''; });
					write(entry);
					present(entry);
				}
			});
		}, 0);
	}, true);
	document.addEventListener('submit', function () {
		entries.forEach(capture);
		// LearnDash empties the incorrect message of an essay question, which shows only the correct one.
		var type = document.querySelector('input[name="answerType"]:checked');
		if (type && type.value === 'essay') {
			entries.forEach(function (entry) { if (entry.id === 'incorrectMsg') { entry.store.value = ''; } });
		}
	}, true);

	function boot() {
		scan(document);
		if (window.tinymce && window.tinymce.on) { window.tinymce.on('AddEditor', function (event) { window.setTimeout(function () { attach(event.editor); }, 0); }); }
		if (window.MutationObserver) {
			new window.MutationObserver(function (records) {
				records.forEach(function (record) {
					record.addedNodes.forEach(function (node) { if (node.nodeType === 1) { scan(node); } });
				});
			}).observe(document.body, { childList: true, subtree: true });
		}
		builderNote();
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); }
	else { boot(); }
})();
