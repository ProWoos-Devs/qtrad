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
  /* The block editor compares the texts on screen with the ones it saw saved last. It would call the
   * post saved with edits in another language, or with one that gives this language the same title as
   * another. An edit of its own keeps the post unsaved then. */
  function keepUnsaved(select, lang) {
    var waiting = fields.map(function (key) {
      var all = edits(key), list = Object.keys(all).filter(function (code) { return code !== lang && all[code].from !== all[code].to; });
      if (key !== 'content' && select.getCurrentPostAttribute) {
        var value = select.getEditedPostAttribute(key);
        if (typeof value === 'string' && value !== (loaded[key][lang] || '') && value === select.getCurrentPostAttribute(key)) list.push(lang);
      }
      return list.join();
    }).join(';').replace(/^;+$/, '') || undefined;
    if (select.getEditedPostAttribute('qtrad_edits') !== waiting) wp.data.dispatch('core/editor').editPost({ qtrad_edits: waiting }, { undoIgnore: true });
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
    // What WordPress itself would send, with blank paragraphs kept.
    return ed.save({ set_dirty: false });
  }
  // Without blocks, blank lines stand for paragraphs, which the visual editor needs as tags.
  function paragraphs(ed) { return ed.getParam('wpautop', true) && window.wp && wp.editor && wp.editor.autop && wp.editor.removep; }
  function showContent(ed, text) {
    if (ed) ed.setContent(paragraphs(ed) ? wp.editor.autop(text) : text);
    shown = { text: text, value: classicContent() };
  }
  // The visual editor writes HTML its own way. That alone is no edit.
  function unshown(value) { return shown && value === shown.value ? shown.text : value; }
  function typed() { return unshown(field('content').value.replace(/<span[^>]*\sclass="mce_SELRES_(?:start|end)"[^>]*>[^<]*<\/span>/g, '')); }
  // Nor is the way the block editor writes the blocks of a text it was given.
  var written = {};
  function same(value, text) {
    if (value === text) return true;
    if (!text || typeof value !== 'string' || !window.wp || !wp.blocks || !wp.blocks.parse) return false;
    if (written.text !== text) {
      var write = wp.blocks.__unstableSerializeAndClean || wp.blocks.serialize;
      written = { text: text, value: write ? write(wp.blocks.parse(text)) : text };
    }
    return value === written.value;
  }
  function fromStore(key, value) {
    var text = loaded[key][state.active] || '';
    return key === 'content' && same(value, text) ? text : value;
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
        state[key][state.active] = key === 'content' ? unshown(classicContent()) : node.value;
      });
    } else {
      var select = editor(); if (!select) return;
      fields.forEach(function (key) {
        var value = select.getEditedPostAttribute(key);
        if (typeof value === 'string') state[key][state.active] = fromStore(key, value);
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
          var current = select.getEditedPostAttribute(key);
          if (key === 'content' ? !same(current, value) : current !== value) attrs[key] = value;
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
        keepUnsaved(select, lang);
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
  function report(conflicts, stored) {
    if (fields.some(function (key) { return conflicts[key] && conflicts[key].length; })) offerChoice({ conflicts: conflicts, stored: stored });
    else if (state.classic) classicNotice();
    else if (wp.data.dispatch('core/notices')) wp.data.dispatch('core/notices').removeNotice('qtrad-conflict');
  }
  function offerChoice(data) {
    var notices = state.classic ? null : wp.data.dispatch('core/notices'), text = cfg.conflict || {}, list = [];
    if (!state.classic && (!notices || !notices.createWarningNotice)) return;
    function each(use) {
      fields.forEach(function (key) {
        if (!data.conflicts[key]) return;
        var texts = codec.split(data.stored[key], enabled, false);
        data.conflicts[key].forEach(function (lang) { use(key, lang, texts[lang] || ''); });
      });
    }
    each(function (key, lang) { list.push((text[key] || key) + ' (' + (cfg.names && cfg.names[lang] || lang) + ')'); });
    function done() { if (notices) notices.removeNotice('qtrad-conflict'); else classicNotice(); }
    var message = String(text.text || '%s').replace('%s', list.join(', ')), actions = [
      { label: text.mine, onClick: function () {
        each(function (key, lang, theirs) { loaded[key][lang] = theirs; delete sent[key][lang]; });
        done();
        if (notices) { wp.data.dispatch('core/editor').savePost(); return; }
        var button = document.getElementById('save-post');
        if (button) button.click();
      } },
      { label: text.other, onClick: function () {
        capture();
        each(function (key, lang, theirs) { loaded[key][lang] = state[key][lang] = theirs; delete sent[key][lang]; });
        done();
        present(state.active, true);
      } }
    ];
    if (notices) notices.createWarningNotice(message, { id: 'qtrad-conflict', actions: actions }); else classicNotice(message, actions);
  }
  // The same notice on the classic screen; without a message it goes away.
  function classicNotice(message, actions) {
    var box = document.getElementById('qtrad-conflict'), form = document.getElementById('post');
    if (box) box.parentNode.removeChild(box);
    state.conflict = !!message;
    if (!message) return;
    box = document.createElement('div');
    box.id = 'qtrad-conflict'; box.className = 'notice notice-warning'; box.setAttribute('role', 'alert');
    var line = document.createElement('p');
    line.textContent = message;
    box.appendChild(line);
    line = document.createElement('p');
    actions.forEach(function (action) {
      var button = document.createElement('button');
      button.type = 'button'; button.className = 'button'; button.textContent = action.label;
      button.addEventListener('click', action.onClick);
      line.appendChild(button); line.appendChild(document.createTextNode(' '));
    });
    box.appendChild(line);
    form.parentNode.insertBefore(box, form);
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
          if (key in data) {
            // Explicit multilingual requests already contain a complete value.
            var value = typeof data[key] === 'object' && data[key] !== null ? data[key].raw : data[key];
            if (codec.hasTags(value)) { complete.push(key); return; }
          } else if (!Object.keys(edits(key)).length) return;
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
            var conflicts = post.qtrad_conflicts || {};
            // An autosave that changed the draft becomes the post in the editor: as shown, not with every
            // language. A text that was not saved is not shown as saved.
            if (Number(post.id) === Number(id)) fields.forEach(function (key) {
              if (complete.indexOf(key) >= 0 || !post[key] || typeof post[key].raw !== 'string') return;
              var refused = conflicts[key] && conflicts[key].indexOf(state.active) >= 0;
              displayed[key] = Object.assign({}, post[key], { raw: (refused ? codec.split(post.qtrad_stored[key], enabled, false) : before.state[key])[state.active] || '' });
            });
            if (post.qtrad_stored && Number(post.id) === Number(id)) report(conflicts, post.qtrad_stored);
            return displayed;
          }
          if (post.qtrad_stored) report({}, post.qtrad_stored);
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
      ed.on('init', function () {
        // Until now the text was typed in the plain field, where WordPress has just marked the cursor.
        if (field('content')) state.content[state.active] = typed();
        showContent(ed, state.content[state.active] || '');
        mark(state.active);
      });
      // Shown again after the plain field, with the text from there.
      ed.on('show', function () {
        var again = shown = { text: typed(), value: classicContent() };
        // WordPress then takes its cursor mark out.
        window.setTimeout(function () { if (shown === again && !ed.isHidden()) again.value = classicContent(); }, 0);
      });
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
      // A preview has a window of its own and leaves this screen open.
      if (!form.target) state.conflict = false;
    }
    // WordPress takes the answer to an autosave for a complete save.
    window.addEventListener('beforeunload', function (event) { if (state.conflict) { event.preventDefault(); event.returnValue = ''; } });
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
        if (autosaved && data && data.qtrad_stored) {
          var conflicts = data.qtrad_conflicts || {};
          settle(autosaved, data.qtrad_stored, conflicts, true);
          report(conflicts, data.qtrad_stored);
        }
        if (data && data.wp_autosave) autosaved = null;
      });
    }
    return true;
  }
  function bindBlock() {
    if (!editor()) return false;
    installFetch();
    var wasSaving = false, seen = '';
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
            if (value === update.shown || value === update.text || key === 'content' && (same(value, update.shown) || same(value, update.text))) return;
            loaded[key][state.active] = update.start;
          }
          if (codec.hasTags(value)) state[key] = codec.split(value, enabled, false);
          else if (typeof value === 'string') state[key][state.active] = fromStore(key, value);
        });
        present(state.active);
      }
      if (saving || !select.getCurrentPostAttribute) return;
      var now = JSON.stringify(['title', 'excerpt'].map(function (key) { return [select.getEditedPostAttribute(key), select.getCurrentPostAttribute(key)]; }));
      if (now === seen) return;
      seen = now;
      state.presenting = true;
      try { keepUnsaved(select, state.active); } finally { state.presenting = false; }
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
