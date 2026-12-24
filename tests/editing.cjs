/* Two writers, autosaves and entities in the real editors. Run only against the disposable
 * localhost fixture prepared by tests/wordpress.php: node tests/editing.cjs [block|classic]
 * Without an argument it runs both parts, as the release needs.
 */
const assert = require('node:assert/strict');
let chromium; try { ({chromium} = require('playwright')); } catch { ({chromium} = require('/usr/lib/node_modules/playwright')); }
(async () => {
  const base = process.env.QTRAD_TEST_BASE || 'http://127.0.0.1:8931', results = { checks: [], errors: [] };
  const check = (name, actual, expected = true) => results.checks.push({name, actual, expected, pass: JSON.stringify(actual) === JSON.stringify(expected)});
  const browser = await chromium.launch(), context = await browser.newContext(), page = await context.newPage();
  page.setDefaultTimeout(20000);
  page.on('pageerror', error => results.errors.push((error.stack || error.message).split('\n').slice(0, 4).join(' ')));
  try {
  // Not to the dashboard: it loads feeds and avatars, and a slow answer to one of them would end the run here.
  await page.goto(base + '/wp-login.php?redirect_to=' + encodeURIComponent(base + '/wp-admin/tools.php'));
  await page.locator('#user_login').fill('qtrad_auditor'); await page.locator('#user_pass').fill('qtrad-local-audit-only');
  await Promise.all([page.waitForURL('**/wp-admin/**', {waitUntil: 'domcontentloaded'}), page.locator('#wp-submit').click()]);
  await page.goto(base + '/wp-admin/post-new.php?qtrad_classic=1');
  const nonce = await page.evaluate(() => wp.apiFetch.nonceMiddleware.nonce);
  // A separate client: these requests do not pass through the editor on the page.
  const api = async (path, data, headers = {}) => {
    const response = await context.request.fetch(base + '/wp-json/wp/v2/' + path, {method: data ? 'POST' : 'GET', headers: {'X-WP-Nonce': nonce, ...headers}, ...(data ? {data} : {})});
    return response.json();
  };
  const paragraph = text => '<!-- wp:paragraph -->\n<p>' + text + '</p>\n<!-- /wp:paragraph -->';
  const all = '[:en]Hello[:de]Hallo[:es]Hola[:]', codeDe = paragraph('Das Tag &lt;b&gt; &amp;amp;'), code = '[:en]' + paragraph('The tag &lt;b&gt;') + '[:de]' + codeDe + '[:]';
  const create = async (status, content = code) => (await api('posts', {title: all, content, status})).id;
  const raw = async (id, type = 'posts') => { const post = await api(type + '/' + id + '?context=edit'); return {title: post.title.raw, content: (post.content || post.description).raw}; };
  const language = lang => page.locator('.qtrad-lsb__btn[data-qtrad-lang="' + lang + '"]').evaluate(button => button.click());
  const open = async (id, classic) => {
    await page.goto(base + '/wp-admin/post.php?post=' + id + '&action=edit' + (classic ? '&qtrad_classic=1' : ''));
    if (!classic) {
      await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.getCurrentPostId());
      const dialog = page.locator('.components-modal__header button').first(); if (await dialog.isVisible()) await dialog.press('Enter');
    }
    await page.locator('.qtrad-lsb__btn[data-qtrad-lang="en"]:enabled').waitFor({state: 'attached'});
    await page.waitForFunction(() => !window.tinymce || window.tinymce.editors.every(e => e.initialized && e.getBody()));
    // The editor opens in the language used last.
    await language('en');
  };
  const edit = title => page.evaluate(value => wp.data.dispatch('core/editor').editPost({title: value}), title);
  // WordPress then sends the meta boxes in a request that writes the whole post again. Nobody else saves in that moment here.
  const save = () => page.evaluate(async () => {
    await wp.data.dispatch('core/editor').savePost();
    const saved = wp.data.select('core/editor').didPostSaveRequestSucceed(), boxes = wp.data.select('core/edit-post');
    for (let i = 0; i < 200 && boxes && boxes.isSavingMetaBoxes(); i++) await new Promise(resolve => setTimeout(resolve, 50));
    return saved;
  });
  const shown = () => page.evaluate(() => [wp.data.select('core/editor').getEditedPostAttribute('title'), wp.data.select('core/editor').getEditedPostContent()]);
  const submit = () => Promise.all([page.waitForNavigation(), page.locator('#publish').click()]);

  let id;
  if (process.argv[2] !== 'classic') {
  // Block editor.
  id = await create('publish');
  await open(id);
  await api('posts/' + id, {title: 'Aktuell', qtrad_language: 'de'});
  await edit('Welcome');
  check('Saving English succeeds after German was changed elsewhere', await save());
  check('The newer German title and all HTML entities are kept', await raw(id), {title: '[:en]Welcome[:de]Aktuell[:es]Hola[:]', content: code});
  await language('de');
  check('The editor shows the newer German title', (await shown())[0], 'Aktuell');
  await edit('Weiter'); await language('en'); await edit('Again');
  check('Two languages are saved together', [await save(), (await raw(id)).title], [true, '[:en]Again[:de]Weiter[:es]Hola[:]']);
  await edit('Once more');
  check('The next save has no conflict with the one before', [await save(), (await raw(id)).title], [true, '[:en]Once more[:de]Weiter[:es]Hola[:]']);
  await api('posts/' + id, {content: paragraph('Newer text'), qtrad_language: 'en'});
  await edit('Title only');
  check('Saving a title does not undo a newer text in the same language', [await save(), (await raw(id)).content], [true, '[:en]' + paragraph('Newer text') + '[:de]' + codeDe + '[:]']);
  await page.waitForFunction(() => wp.data.select('core/block-editor').getBlocks().some(block => String(block.attributes.content).includes('Newer text')));
  check('The editor then shows the newer text', (await shown())[1].includes('Newer text'));
  await edit('Title again');
  check('and keeps it with the next save', [await save(), (await raw(id)).content.includes('Newer text')], [true, true]);

  for (const [button, title] of [['Save my version', '[:en]Mine[:de]Weiter[:es]Hola[:]'], ['Load the newer version', '[:en]Theirs[:de]Weiter[:es]Hola[:]']]) {
    await open(id);
    await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
    const mine = button === 'Save my version' ? 'Mine' : 'Mine again';
    await edit(mine);
    check(button + ': a text both changed is not saved', [await save(), (await raw(id)).title, (await shown())[0]], [false, '[:en]Theirs[:de]Weiter[:es]Hola[:]', mine]);
    const choice = page.getByRole('button', {name: button, exact: true}).first();
    await choice.waitFor();
    check(button + ': the notice names the text', await page.evaluate(() => wp.data.select('core/notices').getNotices().some(notice => notice.id === 'qtrad-conflict' && notice.content.includes('Title (English)'))));
    await choice.evaluate(node => node.click());
    if (button === 'Save my version') await page.waitForFunction(() => wp.data.select('core/editor').didPostSaveRequestSucceed() && !wp.data.select('core/editor').isSavingPost());
    else await page.waitForFunction(() => wp.data.select('core/editor').getEditedPostAttribute('title') === 'Theirs');
    check(button + ': result', (await raw(id)).title, title);
    if (button !== 'Save my version') { await edit('Theirs, continued'); check(button + ': the next save succeeds', [await save(), (await raw(id)).title], [true, '[:en]Theirs, continued[:de]Weiter[:es]Hola[:]']); }
  }

  await open(id);
  await page.route('**/wp-json/wp/v2/posts/' + id + '**', async route => { if (route.request().method() !== 'GET') await new Promise(resolve => setTimeout(resolve, 1200)); await route.continue(); });
  await edit('Sent');
  const saving = save(); await page.waitForTimeout(400); await edit('Typed during the save');
  check('Text typed during a save stays in the editor', [await saving, (await shown())[0], (await raw(id)).title.startsWith('[:en]Sent[')], [true, 'Typed during the save', true]);
  await page.unroute('**/wp-json/wp/v2/posts/' + id + '**');
  check('and is saved next', [await save(), (await raw(id)).title.startsWith('[:en]Typed during the save[')], [true, true]);

  id = await create('draft');
  await open(id);
  await api('posts/' + id, {title: 'Aktuell', qtrad_language: 'de'});
  await edit('Draft');
  await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
  check('A draft autosave keeps the newer German title', (await raw(id)).title, '[:en]Draft[:de]Aktuell[:es]Hola[:]');
  await edit('Draft, continued');
  check('Saving after an autosave has no conflict', [await save(), (await raw(id)).title], [true, '[:en]Draft, continued[:de]Aktuell[:es]Hola[:]']);

  // A tool saves German twice, before and after an autosave.
  id = await create('draft');
  await open(id);
  await api('posts/' + id, {title: 'Zwei', qtrad_language: 'de'});
  await edit('One'); await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
  await api('posts/' + id, {title: 'Drei', qtrad_language: 'de'});
  await edit('Two');
  check('A language nobody edited here never conflicts', [await save(), (await raw(id)).title], [true, '[:en]Two[:de]Drei[:es]Hola[:]']);
  await language('de'); await edit('Vier'); await language('en');
  check('An edit in a language not on screen keeps the post unsaved', await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty()));
  check('and is saved', [await save(), (await raw(id)).title, await page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty())], [true, '[:en]Two[:de]Vier[:es]Hola[:]', false]);

  // An edit in a language not on screen, while the one on screen is changed elsewhere.
  id = await create('publish');
  await open(id);
  await language('de'); await edit('Neu'); await language('en');
  await api('posts/' + id, {title: 'Elsewhere', qtrad_language: 'en'});
  check('Saving a language not on screen keeps newer texts', [await save(), (await raw(id)).title], [true, '[:en]Elsewhere[:de]Neu[:es]Hola[:]']);

  // An autosave that cannot save a text says so.
  const dirty = () => page.evaluate(() => wp.data.select('core/editor').isEditedPostDirty());
  id = await create('draft');
  await open(id);
  await edit('Mine');
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
  await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
  await page.waitForFunction(() => wp.data.select('core/notices').getNotices().some(notice => notice.id === 'qtrad-conflict'));
  check('A conflict in a draft autosave leaves the post unsaved', [(await raw(id)).title, (await shown())[0], await dirty()], ['[:en]Theirs[:de]Hallo[:es]Hola[:]', 'Mine', true]);
  await page.getByRole('button', {name: 'Save my version'}).first().click();
  await page.waitForFunction(() => !wp.data.select('core/editor').isSavingPost() && !wp.data.select('core/editor').isEditedPostDirty());
  check('and the choice saves it', (await raw(id)).title, '[:en]Mine[:de]Hallo[:es]Hola[:]');

  // The same draft: the newer text typed by hand settles a conflict.
  await edit('Mine again');
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
  await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
  await page.waitForFunction(() => wp.data.select('core/notices').getNotices().some(notice => notice.id === 'qtrad-conflict'));
  await edit('Theirs'); const settled = await save();
  const left = await page.evaluate(() => wp.data.select('core/notices').getNotices().some(notice => notice.id === 'qtrad-conflict'));
  await edit('Theirs, longer');
  check('Typing the newer text settles a conflict', [settled, left, await save(), (await raw(id)).title], [true, false, true, '[:en]Theirs, longer[:de]Hallo[:es]Hola[:]']);

  id = await create('publish');
  await open(id);
  await language('de'); await edit('Hello');
  check('A title equal to that of another language is an edit', [await dirty(), await save(), (await raw(id)).title, await dirty()], [true, true, '[:en]Hello[:de]Hello[:es]Hola[:]', false]);

  // Blocks written without line breaks, as a tool may do.
  const tight = '[:en]<!-- wp:paragraph --><p>c</p><!-- /wp:paragraph -->[:de]<!-- wp:paragraph --><p>d</p><!-- /wp:paragraph -->[:]';
  id = await create('publish', tight);
  await open(id);
  await language('de'); await page.waitForTimeout(400); await language('en'); await page.waitForTimeout(400);
  const looked = await page.evaluate(() => wp.data.select('core/editor').getEditedPostAttribute('qtrad_edits') || '');
  await edit('Looked');
  check('Looking at a language is no edit in the block editor', [looked, await save(), (await raw(id)).content], ['', true, tight]);

  // Undo and redo cross a change of language together with its texts.
  const plainText = content => content.replace(/<!--[^>]*-->|<\/?p>|\n/g, '');
  const now = () => page.evaluate(() => { const editor = wp.data.select('core/editor'); return [document.querySelector('.qtrad-lsb__btn.is-active').dataset.qtradLang, editor.getEditedPostAttribute('title'), editor.getEditedPostContent()]; }).then(([lang, title, content]) => [lang, title, plainText(content)].join('|'));
  const history = async action => { await page.evaluate(name => wp.data.dispatch('core/editor')[name](), action); await page.waitForTimeout(250); return now(); };
  const both = '[:en]' + paragraph('One') + '[:de]' + paragraph('Eins') + '[:]';
  const two = async () => { const post = (await api('posts', {title: '[:en]Hello[:de]Hallo[:]', content: both, status: 'publish'})).id; await open(post); await page.waitForTimeout(250); return post; };
  id = await two();
  await edit('Hello 2'); await language('de'); await edit('Hallo 2');
  check('Undo goes back through a change of language', [await history('undo'), await history('undo'), await history('undo')], ['de|Hallo|Eins', 'en|Hello 2|One', 'en|Hello|One']);
  check('Redo goes forward through it', [await history('redo'), await history('redo'), await history('redo')], ['en|Hello 2|One', 'de|Hallo|Eins', 'de|Hallo 2|Eins']);
  await history('undo'); await history('undo');
  check('Saving after an undo keeps every language its own text', [await save(), await raw(id)], [true, {title: '[:en]Hello 2[:de]Hallo[:]', content: both}]);
  await open(id);
  check('and so after a reload', await now(), 'en|Hello 2|One');

  // The same with the keyboard, in the text itself.
  id = await two();
  const canvas = () => page.frame({name: 'editor-canvas'}) || page;
  const type = async text => { await canvas().locator('.wp-block-paragraph, p.wp-block').first().click(); await page.keyboard.press('End'); await page.keyboard.type(text); await page.waitForTimeout(250); };
  const walk = async (key, end) => { const seen = []; for (let i = 0; i < 12; i++) { await page.keyboard.press(key); await page.waitForTimeout(150); const state = await now(); if (state !== seen[seen.length - 1]) seen.push(state); if (state === end) break; } return seen; };
  const unmixed = states => states.every(state => /^(en\|Hello\|One( two?| tw?)?|de\|Hallo\|Eins( zwei| zwe?| z)?)$/.test(state));
  await type(' two'); await language('de'); await page.waitForTimeout(250); await type(' zwei');
  const back = await walk('Control+z', 'en|Hello|One');
  check('Typed texts are undone in their own language', [unmixed(back), back[back.length - 1]], [true, 'en|Hello|One']);
  const forth = await walk('Control+Shift+z', 'de|Hallo|Eins zwei');
  check('and redone', [unmixed(forth), forth[forth.length - 1]], [true, 'de|Hallo|Eins zwei']);
  check('Both are saved', [await save(), (await raw(id)).content], [true, '[:en]' + paragraph('One two') + '[:de]' + paragraph('Eins zwei') + '[:]']);

  id = await two();
  await edit('Hello 2'); await language('de'); await edit('Hallo 2'); await save();
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
  await edit('Hallo 3'); await save();
  await history('undo'); await history('undo');
  check('Going back shows what somebody else saved meanwhile', await history('undo'), 'en|Theirs|One');
  await save();
  check('and keeps it', (await raw(id)).title.startsWith('[:en]Theirs['));

  // A language without texts on the screen.
  const saveable = () => page.evaluate(() => { const editor = wp.data.select('core/editor'); return [editor.isEditedPostSaveable(), editor.isEditedPostDirty()]; });
  for (const status of ['publish', 'draft']) {
    const english = '[:en]' + paragraph('One') + '[:]';
    id = (await api('posts', {title: '[:en]Hello[:es]Hola[:]', content: english, status})).id;
    await open(id);
    await edit('Changed'); await language('de');
    check(status + ': an edit can be saved while an empty language is shown', [await saveable(), await now()], [[true, true], 'de||']);
    const after = await api('posts/' + id + '?context=edit').then(() => save());
    const stored = await api('posts/' + id + '?context=edit');
    check(status + ': it is saved, and nothing else', [after, stored.title.raw, stored.content.raw, stored.excerpt.raw, (await saveable())[1]], [true, '[:en]Changed[:es]Hola[:]', english, '', false]);
    await edit('Neu'); await save(); await edit(''); await page.waitForTimeout(100);
    check(status + ': the last text of a language can be removed', [await save(), (await raw(id)).title, (await saveable())[1]], [true, '[:en]Changed[:es]Hola[:]', false]);
    await page.evaluate(() => { const editor = wp.data.select('core/editor'); wp.data.dispatch('core/editor').editPost({excerpt: editor.getEditedPostAttribute('excerpt') + 'Kurz'}); });
    check(status + ': an excerpt typed there is saved as typed', [await save(), (await api('posts/' + id + '?context=edit')).excerpt.raw], [true, '<!--:de-->Kurz<!--:-->']);
  }
  id = (await api('posts', {title: '[:en]Hello[:]', status: 'draft'})).id;
  await open(id);
  await edit('Hello 2'); await language('de');
  await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
  check('A draft autosave works there too', [(await raw(id)).title, await now()], ['[:en]Hello 2[:]', 'de||']);

  // Both languages without content: a block added after a change of language is saved.
  const insert = text => page.evaluate(value => wp.data.dispatch('core/block-editor').insertBlocks(wp.blocks.createBlock('core/paragraph', {content: value})), text).then(() => page.waitForTimeout(300));
  for (const steps of [['de'], ['de', 'en'], ['de', 'undo']]) {
    id = (await api('posts', {title: '[:en]Hello[:de]Hallo[:]', status: 'draft'})).id;
    await open(id); await page.waitForTimeout(300);
    for (const step of steps) { if (step === 'undo') await history('undo'); else await language(step); await page.waitForTimeout(300); }
    await insert('Added');
    const lang = (await now()).slice(0, 2);
    check('A block added to an empty text after ' + steps.join(', ') + ' is saved', [lang, await save(), plainText((await raw(id)).content.replace('<!--:' + lang + '-->', lang + ':'))], [steps.length > 1 ? 'en' : 'de', true, (steps.length > 1 ? 'en' : 'de') + ':Added']);
  }

  // An excerpt with an invisible character of its own: the one the editor adds is still not stored.
  const excerptText = text => page.evaluate(value => wp.data.dispatch('core/editor').editPost({excerpt: value}), text);
  id = (await api('posts', {title: '[:en]Hello[:de]Hallo[:]', excerpt: '[:de]ab[:]', status: 'publish'})).id;
  await open(id); await language('de');
  await excerptText('x\u200by');
  check('and typed as it is', [await save(), (await api('posts/' + id + '?context=edit')).excerpt.raw], [true, '[:de]x\u200by[:]']);
  await excerptText('a\u200bb'); await save();
  check('Such an excerpt is shown as it is', await page.evaluate(() => wp.data.select('core/editor').getEditedPostAttribute('excerpt')), 'a\u200bb');
  await page.evaluate(() => wp.data.dispatch('core/editor').editPost({title: '', excerpt: ''})); await page.waitForTimeout(200);
  check('and can be removed', [await save(), (await raw(id)).title, (await api('posts/' + id + '?context=edit')).excerpt.raw], [true, '[:en]Hello[:]', '']);

  // A text somebody else changed, in a field not edited here, is up to date after a save.
  id = await two();
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'}); await api('posts/' + id, {title: 'Ihrer', qtrad_language: 'de'});
  await page.evaluate(() => wp.data.dispatch('core/editor').editPost({excerpt: 'Short'})); await save();
  check('Another field shows the newer text after a save', await now(), 'en|Theirs|One');
  await edit('Mine'); await language('de');
  check('also in the other language', await now(), 'de|Ihrer|Eins');
  check('and can be edited without a conflict', [await save(), (await raw(id)).title], [true, '[:en]Mine[:de]Ihrer[:]']);

  id = (await api('posts', {title: '[:en]Hello[:]', status: 'publish'})).id;
  await open(id); await language('de'); await page.waitForTimeout(200);
  await excerptText('Hallo\u200b Welt');
  check('nor when typed around', [await save(), (await api('posts/' + id + '?context=edit')).excerpt.raw], [true, '<!--:de-->Hallo Welt<!--:-->']);

  id = (await api('posts', {title: '[:en]Hello[:]', status: 'publish'})).id;
  await open(id); await language('de'); await page.waitForTimeout(200); await edit('Hallo'); await save();
  await excerptText('a\u200bb');
  check('One of the text itself stays once the editor\'s own is gone', [await save(), (await api('posts/' + id + '?context=edit')).excerpt.raw], [true, '<!--:de-->a\u200bb<!--:-->']);

  // A "more" tag at the end belongs to the other language and stays there, also with later saves.
  id = (await api('posts', {title: '[:en]Hello[:de]Hallo[:]', content: '[:de]Tee[:]<!--more-->', status: 'publish'})).id;
  await open(id); await page.waitForTimeout(300);
  await page.evaluate(() => wp.data.dispatch('core/block-editor').resetBlocks([wp.blocks.createBlock('core/freeform', {content: 'New'})])); await page.waitForTimeout(300);
  const first = await save(), firstContent = (await raw(id)).content;
  await edit('Hello 2');
  check('A first text keeps the "more" tag of another language', [first, firstContent, await save(), (await raw(id)).content, (await saveable())[1]], [true, '[:en]New[:de]Tee[:]<!--more-->', true, '[:en]New[:de]Tee[:]<!--more-->', false]);

  // A plugin that writes to the post itself does not bring the newer text on screen.
  const pluginWrites = post => page.evaluate(path => wp.apiFetch({path, method: 'POST', data: {comment_status: 'closed'}}), '/wp/v2/posts/' + post).then(() => page.waitForTimeout(200));
  id = await two();
  await api('posts/' + id, {title: 'Theirs', content: paragraph('Their text'), qtrad_language: 'en'}); await pluginWrites(id);
  await excerptText('Short');
  check('A request of a plugin does not make the older text an edit', [await save(), (await raw(id)).title, plainText((await raw(id)).content), await now()], [true, '[:en]Theirs[:de]Hallo[:]', '[:en]Their text[:de]Eins[:]', 'en|Theirs|Their text']);
  id = await two();
  await language('de'); await edit('Hallo 2'); await language('en');
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'}); await pluginWrites(id);
  await excerptText('Short');
  check('nor with an edit in another language', [await save(), (await raw(id)).title], [true, '[:en]Theirs[:de]Hallo 2[:]']);
  id = await two();
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'}); await pluginWrites(id);
  await language('de'); await edit('Hallo 2');
  check('nor after a change of language', [await save(), (await raw(id)).title], [true, '[:en]Theirs[:de]Hallo 2[:]']);
  await language('en'); check('which then shows the newer text', await now(), 'en|Theirs|One');
  id = await two();
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'}); await pluginWrites(id);
  await edit('Mine');
  check('Typing in the older text is a conflict', [await save(), (await raw(id)).title], [false, '[:en]Theirs[:de]Hallo[:]']);

  await page.goto(base + '/wp-admin/post-new.php');
  await page.waitForFunction(() => window.wp?.data?.select('core/editor')?.getCurrentPostId());
  await page.locator('.qtrad-lsb__btn[data-qtrad-lang="de"]:enabled').waitFor({state: 'attached'});
  await language('en'); await edit('New'); await language('de'); await edit('Neu');
  await page.evaluate(() => wp.data.dispatch('core/editor').autosave());
  await edit('Neuer');
  const fresh = await page.evaluate(() => wp.data.select('core/editor').getCurrentPostId());
  check('A new post is saved in both languages', [await save(), (await raw(fresh)).title], [true, '<!--:en-->New<!--:--><!--:de-->Neuer<!--:-->']);

  }
  if (process.argv[2] !== 'block') {
  // Classic editor.
  id = await create('publish');
  await open(id, true);
  await api('posts/' + id, {title: 'Aktuell', qtrad_language: 'de'});
  await page.locator('#title').fill('Welcome');
  await submit();
  check('Classic save keeps the newer German title', (await raw(id)).title, '[:en]Welcome[:de]Aktuell[:es]Hola[:]');
  check('and the HTML entities of German', (await raw(id)).content.includes('Das Tag &lt;b&gt; &amp;amp;'));
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
  await page.locator('#title').fill('Mine');
  await submit();
  check('Classic save does not overwrite a text both changed', (await raw(id)).title, '[:en]Theirs[:de]Aktuell[:es]Hola[:]');
  check('It shows the unsaved text', await page.locator('#qtrad-unsaved-title-en').inputValue(), 'Mine');
  await page.locator('#title').fill('Mine');
  await submit();
  check('Saving it again succeeds and the notice is gone', [(await raw(id)).title, await page.locator('#qtrad-unsaved-title-en').count()], ['[:en]Mine[:de]Aktuell[:es]Hola[:]', 0]);

  id = await create('draft');
  await open(id, true);
  await api('posts/' + id, {title: 'Aktuell', qtrad_language: 'de'});
  const autosave = async () => {
    const answer = page.waitForResponse(response => response.url().includes('admin-ajax.php') && (response.request().postData() || '').includes('wp_autosave'));
    await page.evaluate(() => wp.autosave.server.triggerSave());
    await answer;
  };
  await page.locator('#title').fill('Autosaved');
  await autosave();
  check('Classic draft autosave keeps every translation', await raw(id).then(post => [post.title, post.content.includes(codeDe)]), ['[:en]Autosaved[:de]Aktuell[:es]Hola[:]', true]);
  await page.locator('#title').fill('Autosaved, continued');
  await Promise.all([page.waitForNavigation(), page.locator('#save-post').click()]);
  check('Saving the draft after its autosave has no conflict', [(await raw(id)).title, await page.locator('[id^="qtrad-unsaved"]').count()], ['[:en]Autosaved, continued[:de]Aktuell[:es]Hola[:]', 0]);

  // Preview: WordPress saves a draft, or an autosave of a published post, and this screen stays open.
  const preview = async () => { const popup = context.waitForEvent('page'); await page.locator('#post-preview').click(); const shown = await popup; await shown.waitForLoadState(); await shown.close(); };
  id = await create('draft');
  await open(id, true);
  await language('de'); await page.locator('#title').fill('Eins'); await language('en');
  await page.locator('#title').fill('One');
  await preview();
  check('A previewed draft has every edited language', (await raw(id)).title, '[:en]One[:de]Eins[:es]Hola[:]');
  await page.locator('#title').fill('Two');
  await Promise.all([page.waitForNavigation(), page.locator('#save-post').click()]);
  check('Saving after a preview has no conflict', [(await raw(id)).title, await page.locator('[id^="qtrad-unsaved"]').count()], ['[:en]Two[:de]Eins[:es]Hola[:]', 0]);
  id = await create('publish');
  await open(id, true);
  await page.locator('#title').fill('One');
  await preview();
  check('The preview of a published post keeps every language', [(await raw(id)).title, (await api('posts/' + id + '/autosaves?context=edit'))[0].title.raw], [all, '[:en]One[:de]Hallo[:es]Hola[:]']);

  // Changing a text back after an autosave.
  const plain = async text => { if (await page.evaluate(() => !!(window.tinymce && tinymce.get('content') && !tinymce.get('content').isHidden()))) await page.locator('#content-html').click(); await page.locator('#content').fill(text); };
  id = await create('draft', '[:en]Original[:de]d[:]');
  await open(id, true);
  await plain('Changed'); await autosave();
  const autosavedContent = (await raw(id)).content;
  await plain('Original');
  await Promise.all([page.waitForNavigation(), page.locator('#save-post').click()]);
  check('A text changed back after an autosave is saved', [autosavedContent, (await raw(id)).content], ['[:en]Changed[:de]d[:]', '[:en]Original[:de]d[:]']);
  // Now the plain field is the one WordPress opens.
  await open(id, true);
  check('The plain field is open', await page.evaluate(() => !window.tinymce || !tinymce.get('content') || tinymce.get('content').isHidden()));
  await page.locator('#content').fill('Typed');
  await page.locator('#content-tmce').click();
  await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized && !tinymce.get('content').isHidden());
  check('Text typed there reaches the visual editor', await page.evaluate(() => tinymce.get('content').getContent({format: 'text'}).trim()), 'Typed');
  await Promise.all([page.waitForNavigation(), page.locator('#save-post').click()]);
  check('and is saved as typed', (await raw(id)).content, '[:en]Typed[:de]d[:]');

  id = await create('draft', '[:en]c[:de]d[:]');
  await open(id, true);
  await page.locator('#title').fill('Mine');
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
  await autosave();
  await page.locator('#qtrad-conflict').waitFor();
  check('The classic screen reports a conflict of an autosave', [(await raw(id)).title, await page.locator('#title').inputValue(), await page.evaluate(() => !window.dispatchEvent(new Event('beforeunload', {cancelable: true})))], ['[:en]Theirs[:de]Hallo[:es]Hola[:]', 'Mine', true]);
  await Promise.all([page.waitForNavigation(), page.locator('#qtrad-conflict button').first().click()]);
  check('and saves the chosen version', [(await raw(id)).title, await page.locator('[id^="qtrad-unsaved"]').count()], ['[:en]Mine[:de]Hallo[:es]Hola[:]', 0]);

  id = await create('draft', '[:en]c[:de]d[:]');
  await open(id, true);
  await page.locator('#title').fill('Mine');
  await api('posts/' + id, {title: 'Theirs', qtrad_language: 'en'});
  await autosave(); await page.locator('#qtrad-conflict').waitFor();
  await page.locator('#title').fill('Theirs'); await autosave();
  await page.locator('#qtrad-conflict').waitFor({state: 'detached'});
  // WordPress may still see an unsaved draft and ask before leaving. That is its own decision, so only qTrad's question is tested.
  await page.evaluate(() => jQuery(window).off('beforeunload.edit-post'));
  check('The classic notice goes away with the conflict', [await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', {cancelable: true}))), (await raw(id)).title, await page.locator('#title').inputValue()], [true, '[:en]Theirs[:de]Hallo[:es]Hola[:]', 'Theirs']);

  // Visual, plain, another language and back is no edit.
  const inVisual = () => page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized && !tinymce.get('content').isHidden());
  id = await create('publish', '[:en]A<br>B[:de]d[:]');
  await open(id, true); await inVisual();
  await page.locator('#content-html').click(); await language('de'); await language('en'); await page.locator('#content-tmce').click(); await inVisual();
  await page.locator('#title').fill('Changed');
  await submit();
  check('Changing tabs and languages is no edit', [(await raw(id)).content, await page.locator('[id^="qtrad-unsaved"]').count()], ['[:en]A<br>B[:de]d[:]', 0]);

  // The visual editor.
  const lines = '[:en]One\n\nTwo[:de]Eins\n\nZwei[:]';
  id = await create('publish', lines);
  await open(id, true);
  const visual = page.locator('#content-tmce'); if (await visual.count()) await visual.click();
  await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized && !tinymce.get('content').isHidden());
  await language('de'); await language('en');
  await page.locator('#title').fill('Changed');
  await submit();
  check('Looking at a text in the visual editor does not change it', (await raw(id)).content, lines);
  await language('de');
  await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized);
  await page.evaluate(() => { const ed = tinymce.get('content'); ed.setContent(ed.getContent() + '<p>Drei</p>'); });
  await submit();
  check('An edit there keeps the paragraphs', (await raw(id)).content, '[:en]One\n\nTwo[:de]Eins\n\nZwei\n\nDrei[:]');
  id = await create('publish', '[:en]A\n\n&nbsp;\n\nB[:de]d[:]');
  await open(id, true);
  await page.waitForFunction(() => window.tinymce && tinymce.get('content') && tinymce.get('content').initialized && !tinymce.get('content').isHidden());
  await page.evaluate(() => { const ed = tinymce.get('content'); ed.dom.add(ed.getBody(), 'p', {}, 'C'); });
  await submit();
  check('and blank paragraphs', (await raw(id)).content, '[:en]A\n\n&nbsp;\n\nB\n\nC[:de]d[:]');

  // Undo in the visual editor stays in the language on screen.
  id = await create('publish', '[:en]One[:de]Eins[:]');
  await open(id, true); await inVisual();
  const inEditor = action => page.evaluate(name => { const ed = tinymce.get('content'); ed.undoManager[name](); return ed.getContent({format: 'text'}).trim(); }, action);
  const typeVisual = async text => { await page.evaluate(() => { const ed = tinymce.get('content'); ed.focus(); ed.selection.select(ed.getBody(), true); ed.selection.collapse(false); }); await page.keyboard.type(text); };
  await typeVisual(' two'); await language('de'); await typeVisual(' zwei');
  check('Undo in the visual editor does not reach another language', [await inEditor('undo'), await inEditor('undo'), await inEditor('undo')], ['Eins', 'Eins', 'Eins']);
  check('Redo neither', [await inEditor('redo'), await inEditor('redo')], ['Eins zwei', 'Eins zwei']);
  await submit();
  check('Both languages are saved', (await raw(id)).content, '[:en]One two[:de]Eins zwei[:]');

  // A first text, autosaved, keeps the "more" tag of another language.
  id = await create('draft', '[:de]Tee[:]<!--more-->');
  await open(id, true); await plain('New'); await autosave();
  await Promise.all([page.waitForNavigation(), page.locator('#save-post').click()]);
  check('The "more" tag of another language stays after an autosave', (await raw(id)).content, '[:en]New[:de]Tee[:]<!--more-->');
  await page.locator('#content-tmce').click();

  // The same with a change of language made in the plain field.
  id = await create('publish', '[:en]One[:de]Eins[:]');
  await open(id, true); await inVisual(); await typeVisual(' two');
  await page.locator('#content-html').click(); await language('de'); await page.locator('#content-tmce').click(); await inVisual(); await page.waitForTimeout(100);
  check('Undo after a change of language in the plain field stays in the language too', [await inEditor('undo'), await inEditor('undo'), await inEditor('undo')], ['Eins', 'Eins', 'Eins']);
  await submit();
  check('and both languages are saved', (await raw(id)).content, '[:en]One two[:de]Eins[:]');

  // A "more" tag at the end as the only edit.
  id = await create('publish', '[:en]Tea[:de]Tee[:]');
  await open(id, true); await plain('Tea<!--more-->'); await submit();
  check('A "more" tag added at the end is saved', (await raw(id)).content, '[:en]Tea[:de]Tee[:]<!--more-->');
  await plain('Tea'); await submit();
  check('and removed', (await raw(id)).content, '[:en]Tea[:de]Tee[:]');

  // Media.
  id = (await api('media', Buffer.from('R0lGODlhAQABAAAAACwAAAAAAQABAAA=', 'base64'), {'Content-Type': 'image/gif', 'Content-Disposition': 'attachment; filename="qtrad.gif"'})).id;
  await api('media/' + id, {title: all, description: '[:en]Text[:de]&lt;Text&gt;[:]', caption: '[:en]Caption[:de]Legende[:]'});
  await open(id, true);
  await language('de');
  check('The media screen edits one language', [await page.locator('#title').inputValue(), await page.locator('#attachment_content').inputValue(), await page.locator('#attachment_caption').inputValue()], ['Hallo', '&lt;Text&gt;', 'Legende']);
  await page.locator('#title').fill('Bild'); await page.locator('#attachment_caption').fill('Neue Legende');
  await submit();
  const media = await api('media/' + id + '?context=edit');
  check('Saving media keeps the other languages', [media.title.raw, media.description.raw, media.caption.raw], ['[:en]Hello[:de]Bild[:es]Hola[:]', '[:en]Text[:de]&lt;Text&gt;[:]', '[:en]Caption[:de]Neue Legende[:]']);
  }
  } finally { await browser.close(); console.log(JSON.stringify(results, null, 2)); }
  assert.equal(results.checks.filter(result => !result.pass).length, 0, 'Editing assertions failed');
  assert.deepEqual(results.errors, [], 'Browser JavaScript errors');
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
