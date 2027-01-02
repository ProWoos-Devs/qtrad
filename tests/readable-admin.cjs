/* Readable content without qTrad in a real browser: the dialog of the Plugins screen, the page under Tools
 * with and without JavaScript, deactivating, editing, activating again and answering the questions.
 * Run only against the disposable localhost fixture prepared by
 * php tests/readable-admin.php /site --prepare-browser:
 * node tests/readable-admin.cjs results-of-that-run.json [path/to/axe.min.js]
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
let chromium; try { ({chromium} = require('playwright')); } catch { ({chromium} = require('/usr/lib/node_modules/playwright')); }
(async () => {
  const base = process.env.QTRAD_TEST_BASE || 'http://127.0.0.1:8931', results = { checks: [], accessibility: [], errors: [], requests: [] };
  const text = fs.readFileSync(process.argv[2], 'utf8'), fixture = JSON.parse(text.slice(text.indexOf('{\n'))).fixture;
  const axePath = process.argv[3] || __dirname + '/node_modules/axe-core/axe.min.js';
  const check = (name, actual, expected = true) => results.checks.push({name, actual, expected, pass: JSON.stringify(actual) === JSON.stringify(expected)});
  const browser = await chromium.launch();
  const tools = base + '/wp-admin/tools.php?page=qtrad-readable', plugins = base + '/wp-admin/plugins.php';
  const login = async context => {
    const page = await context.newPage();
    // PHP's built-in server can leave a request waiting for half a minute before it starts on it.
    page.setDefaultTimeout(120000);
    page.on('requestfailed', request => results.requests.push(page.url() + ' > ' + request.url().slice(0, 140) + ' ' + request.failure().errorText));
    page.on('response', response => { if (response.status() >= 500) results.requests.push(page.url() + ' > ' + response.status() + ' ' + response.url().slice(0, 140)); });
    page.on('pageerror', error => results.errors.push(page.url() + ' ' + (error.stack || error.message).split('\n').slice(0, 4).join(' ')));
    await page.goto(base + '/wp-login.php?redirect_to=' + encodeURIComponent(base + '/wp-admin/tools.php'));
    await page.locator('#user_login').fill('qtrad_auditor'); await page.locator('#user_pass').fill('qtrad-local-audit-only');
    await Promise.all([page.waitForURL('**/wp-admin/**', {waitUntil: 'domcontentloaded'}), page.locator('#wp-submit').click()]);
    // Leaving before its scripts have arrived would end in errors of a page nobody looks at.
    await page.waitForLoadState('load');
    return page;
  };
  const row = 'tr[data-plugin="qtrad/qtrad.php"]';
  const click = (page, locator) => Promise.all([page.waitForNavigation({waitUntil: 'domcontentloaded'}), locator.click()]);
  const button = (page, name) => page.locator('.qtrad-readable button, .qtrad-readable a.button').filter({hasText: name}).first();
  try {
  // Without JavaScript.
  const plainContext = await browser.newContext({javaScriptEnabled: false}), plain = await login(plainContext);
  await plain.goto(plugins);
  await click(plain, plain.locator(row + ' .deactivate a'));
  check('Without JavaScript the link deactivates as always', [await plain.locator(row + ' .activate a').count(), await plain.locator('.qtrad-readable-dialog').count()], [1, 0]);
  await click(plain, plain.locator(row + ' .activate a'));
  check('Activating again with nothing converted starts nothing', [await plain.locator(row + ' .deactivate a').count(), await plain.locator('.notice a[href*="qtrad-readable"]').count()], [1, 0]);
  await plain.goto(tools);
  check('Without JavaScript: the page explains the limit', await plain.locator('.qtrad-readable .notice-warning').innerText().then(t => t.includes('before qTrad is turned off')));
  await click(plain, button(plain, 'Preview'));
  for (let i = 0; i < 30 && await button(plain, 'Go on with the preview').count(); i++) await click(plain, button(plain, 'Go on with the preview'));
  check('Without JavaScript: the preview counts posts and accordions, and warns about the addresses', [/\d+ posts would change/.test(await plain.locator('.qtrad-readable').innerText()), await plain.locator('.qtrad-readable li').filter({hasText: 'Deutsch: an accordion in'}).count(), await plain.locator('.qtrad-readable li').filter({hasText: '/de/'}).count(), await plain.locator('.qtrad-readable-example').count()], [true, 1, 1, 1]);
  await click(plain, button(plain, 'Make the content readable'));
  for (let i = 0; i < 60 && await button(plain, 'Go on').count(); i++) await click(plain, button(plain, 'Go on'));
  check('Without JavaScript: step by step to the end', [await plain.locator('h2').filter({hasText: 'The content is readable without qTrad'}).count(), await plain.locator('a.button-primary').filter({hasText: 'Deactivate qTrad'}).count()], [1, 1]);
  await click(plain, button(plain, 'Undo'));
  for (let i = 0; i < 60 && await button(plain, 'Go on').count(); i++) await click(plain, button(plain, 'Go on'));
  check('Without JavaScript: undone, the page offers the preview again', await button(plain, 'Preview').count() > 0);
  await plainContext.close();

  // With JavaScript.
  const context = await browser.newContext(), page = await login(context);
  await page.goto(base + '/wp-admin/post-new.php?qtrad_classic=1');
  const nonce = await page.evaluate(() => wp.apiFetch.nonceMiddleware.nonce);
  const api = async (path, data) => {
    const response = await context.request.fetch(base + '/wp-json/wp/v2/' + path, {method: data ? 'POST' : 'GET', headers: {'X-WP-Nonce': nonce}, ...(data ? {data} : {})});
    return {status: response.status(), body: await response.json()};
  };
  const raw = async (id, type = 'posts') => { const post = (await api(type + '/' + id + '?context=edit')).body; return {title: post.title.raw, content: post.content.raw}; };
  const before = {one: await raw(fixture.one), two: await raw(fixture.two, 'pages'), three: await raw(fixture.three), four: await raw(fixture.four)};
  check('Undone without JavaScript: the posts have their languages', [before.one.title, before.one.content.startsWith('[:en]')], ['[:en]Lighthouse[:de]Leuchtturm[:es]Faro[:]', true]);
  const axe = async (scope, name) => {
    await page.addScriptTag({path: axePath});
    const report = await page.evaluate(async selector => {
      const result = await axe.run({include: [[selector]]}, {runOnly: {type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']}});
      return {violations: result.violations.map(v => ({id: v.id, impact: v.impact, nodes: v.nodes.map(n => n.target)})), passes: result.passes.length};
    }, scope);
    results.accessibility.push({name, ...report});
  };

  // B1: the dialog.
  await page.goto(plugins);
  const link = page.locator(row + ' .deactivate a'), dialog = page.locator('.qtrad-readable-dialog');
  const href = await link.getAttribute('href');
  await link.focus(); await page.keyboard.press('Enter');
  await dialog.waitFor();
  const focused = () => page.evaluate(() => document.activeElement.textContent);
  check('The dialog opens from the keyboard, is named and described, and the first choice has the focus', [await dialog.getAttribute('role'), await dialog.getAttribute('aria-modal'), await page.evaluate(() => { const d = document.querySelector('.qtrad-readable-dialog'); return [document.getElementById(d.getAttribute('aria-labelledby')).textContent, !!document.getElementById(d.getAttribute('aria-describedby'))]; }), await focused()], ['dialog', 'true', ['Before you deactivate qTrad', true], 'Make translations readable first']);
  const order = [];
  for (let i = 0; i < 3; i++) { await page.keyboard.press('Tab'); order.push(await focused()); }
  await page.keyboard.press('Shift+Tab'); order.push(await focused());
  check('Tab stays inside the dialog, in both directions', order, ['Just deactivate', 'Cancel', 'Make translations readable first', 'Cancel']);
  await axe('.qtrad-readable-dialog', 'Dialog of the Plugins screen');
  await page.keyboard.press('Escape');
  check('Escape closes it and the focus is back on the link', [await dialog.count(), await page.evaluate(() => document.activeElement.closest('.deactivate') !== null)], [0, true]);
  await link.click(); await dialog.waitFor();
  await dialog.locator('button').filter({hasText: 'Cancel'}).click();
  check('Cancel closes it, and qTrad is still active', [await dialog.count(), await link.count()], [0, 1]);
  // The same through the list of bulk actions.
  await page.locator(row + ' .check-column input[type="checkbox"]').check();
  await page.locator('#bulk-action-selector-top').selectOption('deactivate-selected');
  await page.locator('#doaction').click();
  await dialog.waitFor();
  await dialog.locator('button').filter({hasText: 'Cancel'}).click();
  check('"Deactivate" in the bulk actions with qTrad ticked asks too, and Cancel leaves qTrad active', [await dialog.count(), await link.count(), new URL(page.url()).pathname.endsWith('plugins.php')], [0, 1, true]);
  await page.locator(row + ' .check-column input[type="checkbox"]').uncheck();
  await page.locator('#bulk-action-selector-top').selectOption('-1');
  await link.click(); await dialog.waitFor();
  check('"Just deactivate" is the link of WordPress', await dialog.locator('a').filter({hasText: 'Just deactivate'}).getAttribute('href'), new URL(href, plugins).href);
  await click(page, dialog.locator('a').filter({hasText: 'Make translations readable first'}));
  check('"Make translations readable first" leads to the page under Tools', page.url(), tools);

  // The run.
  await click(page, button(page, 'Preview'));
  await page.locator('.qtrad-readable-example').waitFor();
  check('The preview runs by itself and shows its result', /\d+ posts would change/.test(await page.locator('.qtrad-readable').innerText()));
  await axe('.qtrad-readable', 'Tools page after the preview');
  await page.locator('#qtrad-readable-label').fill('More languages');
  await click(page, button(page, 'Make the content readable'));
  await page.locator('h2').filter({hasText: 'The content is readable without qTrad'}).waitFor({timeout: 180000}).catch(async error => { results.errors.push('The run did not end: ' + await page.locator('.qtrad-readable').innerText()); throw error; });
  const readable = await raw(fixture.one);
  check('The run goes to the end by itself: the post is readable, with the heading that was typed', [readable.title, readable.content.includes('[:'), readable.content.includes('More languages</h2>'), readable.content.includes('qtrad-lang-de')], ['Lighthouse', false, true, true]);
  await axe('.qtrad-readable', 'Tools page when the content is readable');
  const refused = await api('posts/' + fixture.one, {title: 'Changed'});
  check('A converted post cannot be saved while qTrad is on', [refused.status, refused.body.code, (await raw(fixture.one)).title], [409, 'qtrad_readable_converted', 'Lighthouse']);
  await page.goto(plugins);
  check('No dialog any more once the content is converted', await page.evaluate(() => typeof window.qtradReadableDialog), 'undefined');
  await page.goto(tools);
  await click(page, button(page, 'Deactivate qTrad'));
  check('The button deactivates qTrad', await page.locator(row + ' .activate a').count(), 1);

  // The site without qTrad.
  await page.goto(base + '/?p=' + fixture.one);
  const shown = await page.evaluate(() => ({text: (document.querySelector('details.qtrad-translation').closest('article, main') || document.body).innerText, langs: Array.from(document.querySelectorAll('details.qtrad-translation div[lang]')).map(e => e.getAttribute('lang')), open: Array.from(document.querySelectorAll('details.qtrad-translation')).map(e => e.open)}));
  check('Without qTrad the post shows English, two closed accordions with their languages, and no markers', [shown.text.includes('The way'), shown.text.includes('[:'), shown.langs, shown.open], [true, false, ['de', 'es'], [false, false]]);
  await page.locator('details.qtrad-lang-de summary').focus(); await page.keyboard.press('Enter');
  check('An accordion opens from the keyboard', await page.locator('details.qtrad-lang-de').evaluate(e => e.open && e.innerText.includes('Der Weg')));

  // Edits without qTrad: a word in German, the Spanish accordion of a page deleted (M11), all accordions of a post deleted (M12).
  const now = {one: await raw(fixture.one), two: await raw(fixture.two, 'pages'), three: await raw(fixture.three), four: await raw(fixture.four)};
  const cut = (content, from, to) => { const start = content.indexOf(from), end = content.indexOf(to, start) + to.length; assert.ok(start >= 0 && end > start, 'Not in the text: ' + from); return content.slice(0, start) + content.slice(end); };
  await api('posts/' + fixture.one, {content: now.one.content.replace('Der Weg zweitens', 'Der Weg zum Leuchtturm')});
  await api('pages/' + fixture.two, {content: cut(now.two.content, '<!-- wp:details {"className":"qtrad-translation qtrad-lang-es"', '<!-- /wp:details -->')});
  await api('posts/' + fixture.three, {content: now.three.content.slice(0, now.three.content.indexOf('<!-- wp:group {"className":"qtrad-translations')).trimEnd()});
  // A German paragraph dragged out of its accordion to the top, a word changed in Spanish and the title changed, all in one post.
  const dragged = '<!-- wp:paragraph -->\n<p>Der Brunnen zweitens</p>\n<!-- /wp:paragraph -->';
  assert.ok(now.four.content.includes(dragged), 'Not in the text: ' + dragged);
  const moved = dragged + '\n\n' + now.four.content.replace(dragged, '').replace('La fuente segundo', 'La fuente grande');
  await api('posts/' + fixture.four, {content: moved, title: 'Old square'});

  // Back.
  await page.goto(plugins);
  await click(page, page.locator(row + ' .activate a'));
  const notice = page.locator('.notice a[href*="qtrad-readable"]');
  check('After activating, a notice says that the translations are coming back', await notice.count(), 1);
  await click(page, notice);
  await page.locator('#qtrad-review').waitFor({timeout: 120000});
  const cards = page.locator('.qtrad-readable-question');
  check('The way back runs by itself and ends with three entries to decide', await cards.count(), 3);
  const back = {one: await raw(fixture.one), two: await raw(fixture.two, 'pages'), three: await raw(fixture.three), four: await raw(fixture.four)};
  check('Moved text: the text of the post is as it was in every language, and the title changed in the same save is merged', [back.four.content, back.four.title], [before.four.content, before.four.title.replace('Square', 'Old square')]);
  check('The German edit is in German, English and Spanish are as before', back.one.content, before.one.content.replace('Der Weg zweitens', 'Der Weg zum Leuchtturm'));
  check('Until somebody decides, the deleted languages are back', [back.two.content, back.three.content, back.two.title], [before.two.content, before.three.content, before.two.title]);
  await axe('.qtrad-readable', 'Tools page with the review list');
  await page.goto(base + '/wp-admin/edit.php');
  check('Every admin screen says how many entries wait, and it cannot be dismissed', [await page.locator('.notice-warning').filter({hasText: '3 edits made while the plugin was off need your decision'}).count(), await page.locator('.notice-warning.is-dismissible').filter({hasText: 'need your decision'}).count()], [1, 0]);

  // B6: answered both ways.
  await page.goto(tools);
  const card = id => page.locator('.qtrad-readable-post').filter({has: page.locator('h3 a[href*="post=' + id + '&"]')});
  check('M11 names the language and shows the text that would go', [await card(fixture.two).locator('h4').innerText().then(t => t.includes('Español')), await card(fixture.two).locator('.qtrad-readable-text').first().innerText().then(t => t.includes('Los barcos'))], [true, true]);
  await click(page, card(fixture.two).locator('button').filter({hasText: 'Remove this language from the post'}));
  check('M11 "remove": Spanish is gone from the page, German stays, the answer is confirmed', [(await raw(fixture.two, 'pages')).content.includes('Los barcos'), (await raw(fixture.two, 'pages')).content.includes('Die Boote'), await page.locator('.notice-success').count(), await cards.count()], [false, true, 1, 2]);
  const entry = card(fixture.four);
  check('Moved text: one entry names the line and where it went, shows both versions, and offers nothing but to close it', [await entry.locator('.qtrad-readable-question').count(), await entry.locator('.qtrad-readable-moved').innerText().then(t => t.includes('Der Brunnen zweitens') && t.includes('Deutsch') && t.includes('the main text')), await entry.locator('.qtrad-readable-text').nth(1).innerText().then(t => t.includes('La fuente grande')), await entry.locator('button').allInnerTexts()], [1, true, true, ['I have what I need, close this entry']]);
  // What the entry shows is copied into the post by hand, with qTrad, before it is closed.
  const byHand = await api('posts/' + fixture.four, {content: back.four.content.replace('La fuente segundo', 'La fuente grande')});
  await click(page, entry.locator('button').filter({hasText: 'I have what I need, close this entry'}));
  check('Moved text: closed after the Spanish word was put in by hand: that edit and the title stay, German has its paragraph, one entry less', [byHand.status, (await raw(fixture.four)).content, (await raw(fixture.four)).title, await cards.count()], [200, before.four.content.replace('La fuente segundo', 'La fuente grande'), before.four.title.replace('Square', 'Old square'), 1]);
  await click(page, card(fixture.three).locator('button').filter({hasText: 'Keep this language'}));
  check('M12 "keep": all languages stay, nothing is open', [(await raw(fixture.three)).content, await cards.count(), await page.locator('.qtrad-readable').innerText().then(t => t.includes('Nothing is open.') || !t.includes('need your decision'))], [before.three.content, 0, true]);
  await page.goto(base + '/wp-admin/edit.php');
  check('The notice is gone', await page.locator('.notice').filter({hasText: 'need your decision'}).count(), 0);
  await page.goto(tools);
  check('The page offers the preview again', await button(page, 'Preview').count() > 0);
  } finally { await browser.close(); console.log(JSON.stringify(results, null, 2)); }
  assert.equal(results.checks.filter(result => !result.pass).length, 0, 'Readable admin assertions failed');
  assert.deepEqual(results.accessibility.flatMap(result => result.violations), [], 'Accessibility violations');
  assert.deepEqual(results.errors, [], 'Browser JavaScript errors');
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
