(function () {
  'use strict';
  var cfg = window.qtradEditorConfig, codec = window.qtradCodec;
  if (!cfg || !codec || cfg.editorMode === 'raw') return;
  var enabled = cfg.enabled || [], fields = ['title', 'content', 'excerpt'];
  var state = { active: enabled.indexOf(cfg.editLang) >= 0 ? cfg.editLang : enabled[0], formats: {}, ready: false, presenting: false };
  // What the server last gave us and what we last sent, by field and language: a save names both, so newer texts are not overwritten.
  var loaded = {}, sent = {}, newer = {}, shown = null, stored = cfg.raw || {};
  fields.forEach(function (key) {
    state[key] = codec.split(stored[key] || '', enabled, false);
    loaded[key] = copy(state[key]); sent[key] = {};
    state.formats[key] = cfg.writeFormat !== 'keep' ? cfg.writeFormat : codec.detect(stored[key]) || 'comment';
  });
  function copy(texts) { return Object.assign(Object.create(null), texts); }
  function edits(key) {
    var changed = {};
    Object.keys(Object.assign({}, loaded[key], state[key])).forEach(function (lang) {
      var from = loaded[key][lang] || '', to = state[key][lang] || '';
      if (from === to && !(lang in sent[key])) return;
      changed[lang] = { from: from, to: to };
      if (lang in sent[key]) changed[lang].sent = sent[key][lang].slice();
    });
    return changed;
  }
  // The fields given go to the server; whether they get there is known only from an answer.
  function takeEdits(keys) {
    var all = {};
    keys.forEach(function (key) {
      all[key] = edits(key);
      Object.keys(all[key]).forEach(function (lang) { sent[key][lang] = (sent[key][lang] || []).concat(all[key][lang].to).slice(-3); });
    });
    return all;
  }
  function snapshot(complete, partial) {
    var before = { state: {}, loaded: {}, complete: complete, partial: partial };
    fields.forEach(function (key) { before.state[key] = copy(state[key]); before.loaded[key] = copy(loaded[key]); });
    return before;
  }
  /* Languages edited but not on screen. The block editor looks only at the texts it shows,
   * so it would call the post saved and leave these out of a save. */
  function hidden(key, lang) {
    var all = edits(key);
    return Object.keys(all).filter(function (code) { return code !== lang && all[code].from !== all[code].to; });
  }
  function mark(lang, announce) {
    state.active = lang;
    var hidden = document.getElementById('qtrad_edit_lang');
    if (hidden) hidden.value = lang;
    document.querySelectorAll('.qtrad-lsb__btn').forEach(function (button) {
      var selected = button.getAttribute('data-qtrad-lang') === lang;
      button.classList.toggle('is-active', selected);
      button.setAttribute('aria-pressed', selected ? 'true' : 'false');
      button.disabled = false;
    });
    var locale = (cfg.locales && cfg.locales[lang] || lang).replace(/_/g, '-');
    var dir = cfg.directions && cfg.directions[lang] || 'ltr';
    function apply(doc, canvas) {
      if (canvas && doc.body) { doc.body.setAttribute('lang', locale); doc.body.setAttribute('dir', dir); }
      doc.querySelectorAll('#title, #content, #excerpt, .editor-post-title__input, .block-editor-writing-flow, .editor-post-excerpt textarea').forEach(function (node) {
        node.setAttribute('lang', locale); node.setAttribute('dir', dir);
      });
    }
    apply(document, false);
    document.querySelectorAll('iframe[name="editor-canvas"], .editor-visual-editor iframe').forEach(function (frame) {
      try {
        if (frame.contentDocument) {
          apply(frame.contentDocument, true);
          observeDocument(frame.contentDocument);
        }
        if (!frame.qtradLanguageBound) { frame.qtradLanguageBound = true; frame.addEventListener('load', function () { mark(state.active); }); }
      } catch (error) { /* A third-party cross-origin canvas cannot be accessed. */ }
    });
    var ed = window.tinymce && window.tinymce.get('content');
    if (ed && ed.getBody()) { ed.getBody().setAttribute('lang', locale); ed.getBody().setAttribute('dir', dir); }
    if (window.qtradEditLanguage !== lang) {
      window.qtradEditLanguage = lang;
      // Integrations with their own fields on this screen follow the editing language.
      if (typeof window.CustomEvent === 'function' && document.dispatchEvent) document.dispatchEvent(new window.CustomEvent('qtrad:language', { detail: { language: lang } }));
    }
    var status = document.getElementById('qtrad-language-status');
    if (status && announce) status.textContent = (cfg.languageMessage || 'Editing %s.').replace('%s', cfg.names[lang] || lang);
  }
  var observedDocuments = [];
  function observeDocument(doc) {
    if (!window.MutationObserver || !doc.body || observedDocuments.indexOf(doc) >= 0) return;
    observedDocuments.push(doc);
    new window.MutationObserver(function () { if (state.ready) mark(state.active); }).observe(doc.body, {childList:true, subtree:true});
  }
  // The media screen names its description and caption fields differently.
  function field(key) {
    return document.getElementById(key) || (key === 'title' ? null : document.getElementById(key === 'content' ? 'attachment_content' : 'attachment_caption'));
  }
  function editor() {
    if (!window.wp || !wp.data) return null;
    var select = wp.data.select('core/editor');
    return select && select.getEditedPostAttribute ? select : null;
  }
  function classicContent() {
    var ed = window.tinymce && window.tinymce.get('content'), node = field('content');
    if (!ed || !ed.initialized || !ed.getBody() || ed.isHidden()) return node ? node.value : '';
    return paragraphs(ed) ? wp.editor.removep(ed.getContent()) : ed.getContent();
  }
  // Without blocks, blank lines stand for paragraphs, which the visual editor needs as tags.
  function paragraphs(ed) { return ed.getParam('wpautop', true) && window.wp && wp.editor && wp.editor.autop && wp.editor.removep; }
  function showContent(ed, text) {
    if (ed) ed.setContent(paragraphs(ed) ? wp.editor.autop(text) : text);
    // The visual editor writes HTML its own way. That alone is no edit.
    shown = classicContent();
  }
  function preserveBlockIds(next, previous) {
    return next.map(function (block, index) {
      var old = previous[index];
      if (old && old.name === block.name && old.clientId) {
        block.clientId = old.clientId;
        block.innerBlocks = preserveBlockIds(block.innerBlocks || [], old.innerBlocks || []);
      }
      return block;
    });
  }
  function capture() {
    if (state.classic) {
      fields.forEach(function (key) {
        var node = field(key);
        if (!node) return;
        var value = key === 'content' ? classicContent() : node.value;
        if (key !== 'content' || value !== shown) state[key][state.active] = value;
      });
    } else {
      var select = editor(); if (!select) return;
      fields.forEach(function (key) {
        var value = select.getEditedPostAttribute(key);
        if (typeof value === 'string') state[key][state.active] = value;
      });
    }
  }
  function present(lang, announce) {
    if (state.presenting) return;
    state.presenting = true;
    try {
      mark(lang, announce);
      if (state.classic) {
        fields.forEach(function (key) { var node = field(key); if (node) node.value = state[key][lang] || ''; });
        var ed = window.tinymce && window.tinymce.get('content');
        showContent(ed && ed.initialized && ed.getBody() && !ed.isHidden() ? ed : null, state.content[lang] || '');
      } else {
        var select = editor(); if (!select) return;
        var attrs = {};
        fields.forEach(function (key) {
          var value = state[key][lang] || '';
          if (select.getEditedPostAttribute(key) !== value) attrs[key] = value;
        });
        if (Object.keys(attrs).length) {
          if ('content' in attrs && wp.blocks) {
            var blockDispatch = wp.data.dispatch('core/block-editor');
            if (blockDispatch && blockDispatch.resetBlocks) {
              var blockSelect = wp.data.select('core/block-editor');
              var previous = blockSelect && blockSelect.getBlocks ? blockSelect.getBlocks() : [];
              blockDispatch.resetBlocks(preserveBlockIds(wp.blocks.parse(attrs.content), previous));
            }
          }
          wp.data.dispatch('core/editor').editPost(attrs);
        }
        // An edit of its own keeps the post unsaved while there are such languages.
        var waiting = fields.map(function (key) { return hidden(key, lang).join(); }).join(';').replace(/^;+$/, '') || undefined;
        if (select.getEditedPostAttribute('qtrad_edits') !== waiting) wp.data.dispatch('core/editor').editPost({ qtrad_edits: waiting });
      }
    } finally { state.presenting = false; }
  }
  function packed() {
    capture();
    return {
      title: codec.join(state.title, state.formats.title, enabled, cfg.forceMarkers),
      content: codec.joinContent(state.content, state.formats.content, enabled, cfg.forceMarkers),
      excerpt: codec.join(state.excerpt, state.formats.excerpt, enabled, cfg.forceMarkers)
    };
  }
  /* After a save: go on from what is stored now. Texts nobody edited here take over the
   * stored ones, which may be newer; what was typed during the save stays an edit. */
  function settle(before, now, conflicts, autosave) {
    capture();
    before.complete.concat(before.partial).forEach(function (key) {
      if (typeof now[key] !== 'string') return;
      var texts = codec.split(now[key], enabled, false), whole = before.complete.indexOf(key) >= 0;
      if (whole) {
        if (!autosave) { state[key] = texts; loaded[key] = copy(texts); sent[key] = {}; }
        return;
      }
      Object.keys(Object.assign({}, before.state[key], texts)).forEach(function (lang) {
        var old = before.state[key][lang] || '', start = before.loaded[key][lang] || '', text = texts[lang] || '';
        var edited = old !== start, touched = (state[key][lang] || '') !== old;
        if (conflicts[key] && conflicts[key].indexOf(lang) >= 0) return;
        if (edited) {
          loaded[key][lang] = text; delete sent[key][lang];
          if (!touched && lang !== state.active) state[key][lang] = text;
        } else if (!autosave && !touched) {
          loaded[key][lang] = state[key][lang] = text; delete sent[key][lang];
          if (lang === state.active && text !== old) newer[key] = { shown: old, start: start, text: text };
        }
      });
    });
  }
  /* Somebody else changed a text that was also edited here. */
  function offerChoice(data) {
    var notices = wp.data.dispatch('core/notices'), text = cfg.conflict || {}, list = [];
    if (!notices || !notices.createWarningNotice) return;
    function each(use) {
      fields.forEach(function (key) {
        if (!data.conflicts[key]) return;
        var texts = codec.split(data.stored[key], enabled, false);
        data.conflicts[key].forEach(function (lang) { use(key, lang, texts[lang] || ''); });
      });
    }
    each(function (key, lang) { list.push((text[key] || key) + ' (' + (cfg.names && cfg.names[lang] || lang) + ')'); });
    notices.createWarningNotice(String(text.text || '%s').replace('%s', list.join(', ')), { id: 'qtrad-conflict', actions: [
      { label: text.mine, onClick: function () {
        each(function (key, lang, theirs) { loaded[key][lang] = theirs; delete sent[key][lang]; });
        notices.removeNotice('qtrad-conflict');
        wp.data.dispatch('core/editor').savePost();
      } },
      { label: text.other, onClick: function () {
        capture();
        each(function (key, lang, theirs) { loaded[key][lang] = state[key][lang] = theirs; delete sent[key][lang]; });
        notices.removeNotice('qtrad-conflict');
        present(state.active, true);
      } }
    ] });
  }
  function installFetch() {
    if (!wp.apiFetch || !wp.apiFetch.use) return;
    wp.apiFetch.use(function (options, next) {
      var select = editor(), id = select && select.getCurrentPostId && select.getCurrentPostId();
      var method = (options.method || 'GET').toUpperCase();
      var target = String(options.path || options.url || '').split('?')[0];
      var base = '/' + (cfg.restNamespace || 'wp/v2') + '/' + (cfg.restBase || 'posts') + '/' + id;
      if (options.url) {
        try {
          var parsed = new window.URL(target, window.location.href), root = new window.URL(cfg.restRoot, window.location.href);
          target = parsed.origin === root.origin && parsed.pathname.indexOf(root.pathname) === 0 ? '/' + parsed.pathname.slice(root.pathname.length) : '';
        } catch (error) { target = ''; }
      }
      var own = id && (target === base || target === base + '/autosaves');
      if (state.ready && own && /^(POST|PUT|PATCH)$/.test(method) && options.data) {
        var payload = packed(), data = Object.assign({}, options.data), complete = [], partial = [];
        fields.forEach(function (key) {
          if (!(key in data)) {
            if (!hidden(key, state.active).length) return;
            data[key] = payload[key];
          }
          // Explicit multilingual requests already contain a complete value.
          var value = typeof data[key] === 'object' && data[key] !== null ? data[key].raw : data[key];
          if (codec.hasTags(value)) { complete.push(key); return; }
          data[key] = payload[key];
          partial.push(key);
        });
        var before = snapshot(complete, partial);
        data.qtrad_edits = takeEdits(partial);
        data.qtrad_language = state.active;
        if (cfg.fieldNonce) data.qtrad_editor_nonce = cfg.fieldNonce;
        options = Object.assign({}, options, { data: data });
      }
      var result = next(options);
      var autosave = target.indexOf('/autosaves') >= 0;
      if (before && result && result.then) {
        return result.then(function (post) {
          if (!post || !post.id) return post;
          var displayed = Object.assign({}, post);
          if (post.qtrad_stored) settle(before, post.qtrad_stored, post.qtrad_conflicts || {}, autosave);
          delete displayed.qtrad_stored; delete displayed.qtrad_conflicts;
          if (autosave) {
            // An autosave that changed the draft becomes the post in the editor: as shown, not with every language.
            if (Number(post.id) === Number(id)) fields.forEach(function (key) {
              if (complete.indexOf(key) < 0 && post[key] && typeof post[key].raw === 'string') displayed[key] = Object.assign({}, post[key], { raw: before.state[key][state.active] || '' });
            });
            return displayed;
          }
          fields.forEach(function (key) {
            if (!post[key] || typeof post[key].raw !== 'string') return;
            // Keep the store's saved value consistent with the visible language,
            // so presenting translated fields does not make a successful save dirty.
            displayed[key] = Object.assign({}, post[key], { raw: codec.split(post[key].raw, enabled, false)[state.active] || '' });
          });
          return displayed;
        }, function (error) {
          if (error && error.code === 'qtrad_translation_conflict' && error.data && error.data.stored) offerChoice(error.data);
          throw error;
        });
      }
      return result;
    });
  }
  function bindClassic() {
    var form = document.getElementById('post');
    if (!form || !fields.some(field)) return false;
    state.classic = state.ready = true;
    present(state.active, true);
    function bindRichEditor(ed) {
      if (!ed || ed.id !== 'content' || ed.qtradLanguageBound) return;
      ed.qtradLanguageBound = true;
      ed.on('init', function () { showContent(ed, state.content[state.active] || ''); mark(state.active); });
    }
    if (window.tinymce && window.tinymce.on) {
      bindRichEditor(window.tinymce.get('content'));
      window.tinymce.on('AddEditor', function (event) { bindRichEditor(event.editor); });
    }
    function submit() {
      capture();
      var flag = document.getElementById('qtrad_js'), changes = document.getElementById('qtrad_edits');
      // A preview leaves this screen open, so the texts sent are remembered too.
      if (changes) changes.value = JSON.stringify(takeEdits(fields.filter(field)));
      if (flag) flag.value = '1';
    }
    // WordPress submits a preview through jQuery, which does not tell native listeners.
    if (window.jQuery) window.jQuery(form).on('submit', submit); else form.addEventListener('submit', submit);
    if (window.jQuery) {
      // WordPress gives the data of an autosave to this event before sending it. A draft takes
      // the changes, a revision of a published post the complete texts.
      var autosaved = null;
      window.jQuery(document).on('before-autosave', function (event, data) {
        if (!data) return;
        var values = packed();
        autosaved = snapshot([], fields.filter(field));
        data.qtrad_edits = JSON.stringify(takeEdits(fields.filter(field)));
        data.post_title = values.title; data.content = values.content; data.excerpt = values.excerpt;
      }).on('heartbeat-tick', function (event, data) {
        if (autosaved && data && data.qtrad_stored) settle(autosaved, data.qtrad_stored, data.qtrad_conflicts || {}, true);
        if (data && data.wp_autosave) autosaved = null;
      });
    }
    return true;
  }
  function bindBlock() {
    if (!editor()) return false;
    installFetch();
    var wasSaving = false;
    function observe() {
      var select = editor(); if (!select || state.presenting) return;
      if (!state.ready) {
        if (!select.getCurrentPostId || !select.getCurrentPostId()) return;
        fields.forEach(function (key) {
          var value = select.getEditedPostAttribute(key);
          if (codec.hasTags(value)) { state[key] = codec.split(value, enabled, false); loaded[key] = copy(state[key]); state.formats[key] = cfg.writeFormat !== 'keep' ? cfg.writeFormat : codec.detect(value); }
          else if (typeof value === 'string') state[key][state.active] = value;
        });
        state.ready = true;
        present(state.active, true);
      }
      var saving = !!(select.isSavingPost && select.isSavingPost());
      var finished = wasSaving && !saving;
      // Update before dispatching: subscriptions can fire synchronously.
      wasSaving = saving;
      if (finished) {
        fields.forEach(function (key) {
          var value = select.getEditedPostAttribute(key), update = newer[key];
          if (update) {
            delete newer[key];
            // Typed on in the older text in the meantime: the next save asks which one to keep.
            if (value === update.shown || value === update.text) return;
            loaded[key][state.active] = update.start;
          }
          if (codec.hasTags(value)) state[key] = codec.split(value, enabled, false);
          else if (typeof value === 'string') state[key][state.active] = value;
        });
        present(state.active);
      }
    }
    wp.data.subscribe(observe);
    observe();
    return true;
  }
  document.addEventListener('click', function (event) {
    var button = event.target.closest && event.target.closest('.qtrad-lsb__btn');
    if (!button || !state.ready) return;
    var lang = button.getAttribute('data-qtrad-lang');
    if (enabled.indexOf(lang) < 0 || lang === state.active) return;
    capture(); present(lang, true);
    // Keep keyboard focus on the activated language button.
  });
  var attempts = 0;
  function boot() {
    if (bindClassic() || bindBlock()) { observeDocument(document); return; }
    if (++attempts < 100) window.setTimeout(boot, 100);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
