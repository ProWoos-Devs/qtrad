#!/usr/bin/env node
// LearnDash in Chromium: the quiz check from a page whose browser sends no referrer, and the
// "add media" button of an answer on the question screen.
'use strict';
const fs = require('fs');
const { chromium } = require('playwright');
const fixtures = JSON.parse(fs.readFileSync(process.argv[2], 'utf8')).fixtures;
const base = (process.env.QTRAD_TEST_BASE || 'http://127.0.0.1:8931').replace(/\/$/, '');
const checks = [];
function check(name, passed, detail) {
  const entry = { case: name, pass: !!passed };
  if (!passed && detail !== undefined) entry.detail = detail;
  checks.push(entry);
}
async function login(page, user, password) {
  await page.goto(base + '/wp-login.php');
  await page.fill('#user_login', user);
  await page.fill('#user_pass', password);
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
}

async function quizWithoutReferrer(browser) {
  const context = await browser.newContext();
  const page = await context.newPage();
  const calls = [];
  await login(page, fixtures.student, fixtures.password);
  // The Spanish visit leaves the language cookie at Spanish.
  await page.goto(base + '/es' + fixtures.quiz_path);
  await page.route('**/admin-ajax.php*', async (route) => {
    const headers = { ...route.request().headers() };
    delete headers.referer;
    const response = await route.fetch({ headers });
    const body = await response.text();
    calls.push({ url: route.request().url(), post: route.request().postData() || '', body });
    await route.fulfill({ response, body });
  });
  await page.goto(base + fixtures.quiz_path);
  // Requests an integration may send another way: a Request object, and a relative address under a base element.
  const sent = await page.evaluate(async (ajax) => {
    const form = new FormData();
    form.append('action', 'qtrad_probe_request');
    await window.fetch(new Request(ajax, { method: 'POST', body: form }));
    const baseElement = document.createElement('base');
    baseElement.href = new URL(ajax, location.href).pathname.replace(/[^/]*$/, '');
    document.head.appendChild(baseElement);
    await window.fetch('admin-ajax.php?action=qtrad_probe_relative', { method: 'POST' });
    baseElement.remove();
    return true;
  }, base + '/wp-admin/admin-ajax.php');
  const probe = (name) => calls.find((c) => c.url.includes(name) || decodeURIComponent(c.post).includes(name));
  const request = probe('qtrad_probe_request');
  check('a Request object sent from the English page names it, with its body kept', sent && request && new URL(request.url).searchParams.get('qtrad_page_lang') === 'en' && request.post.includes('qtrad_probe_request'), request || calls.map((c) => c.url));
  const relative = probe('qtrad_probe_relative');
  check('a relative address under a base element names the English page', relative && new URL(relative.url).searchParams.get('qtrad_page_lang') === 'en', relative || calls.map((c) => c.url));
  await page.click('input[name="startQuiz"]');
  await page.waitForTimeout(1500);
  let typed = false;
  for (let i = 0; i < 12 && !typed; i++) {
    const input = page.locator('.wpProQuiz_listItem:visible input.wpProQuiz_questionInput[type="text"]');
    if (await input.count()) { await input.first().fill('blue'); typed = true; break; }
    const next = page.locator('input[name="next"]:visible, input[name="skip"]:visible');
    if (!(await next.count())) break;
    await next.first().click();
    await page.waitForTimeout(500);
  }
  check('English quiz page reaches the free text question', typed);
  for (let i = 0; i < 12; i++) {
    const finish = page.locator('input[name="checkSingle"]:visible, input[name="endQuizSummary"]:visible');
    if (await finish.count()) { await finish.first().click(); await page.waitForTimeout(3000); break; }
    const next = page.locator('input[name="next"]:visible, input[name="skip"]:visible');
    if (!(await next.count())) break;
    await next.first().click();
    await page.waitForTimeout(500);
  }
  const done = page.locator('input[name="endQuizSummary"]:visible, input[name="checkSingle"]:visible');
  if (await done.count()) { await done.first().click(); await page.waitForTimeout(3000); }
  const call = calls.find((c) => decodeURIComponent(c.post).includes('func=checkAnswers'));
  check('quiz answer check sent', call, calls.map((c) => c.url));
  if (call) {
    check('quiz answer check names the English page', new URL(call.url).searchParams.get('qtrad_page_lang') === 'en', call.url);
    let free = null;
    try { free = Object.values(JSON.parse(call.body)).find((v) => v && v.e && v.e.type === 'free_answer'); } catch (error) { free = null; }
    check('"blue" is accepted on the English page after a Spanish visit, without referrer', free && free.c === true && free.e.c.includes('blue'), free || call.body.slice(0, 300));
  }
  await context.close();
}

async function answerMedia(browser) {
  const context = await browser.newContext({ viewport: { width: 1400, height: 1000 } });
  const page = await context.newPage();
  const errors = [];
  // wp-admin's page transitions report a skipped transition when a save leaves the page; that is not a script error.
  page.on('pageerror', (error) => { if (!/AbortError: Transition was skipped/.test(String(error))) errors.push(String(error)); });
  page.on('dialog', (dialog) => { errors.push('dialog: ' + dialog.message()); dialog.dismiss(); });
  await login(page, fixtures.editor, fixtures.editor_password);
  const edit = base + '/wp-admin/post.php?post=' + fixtures.question_posts.single + '&action=edit';
  const open = async () => {
    await page.goto(edit);
    await page.locator('.qtrad-ld-proxy:visible').first().waitFor({ timeout: 30000 });
    // LearnDash's telemetry opt-in covers the screen on a fresh install.
    await page.evaluate(() => document.querySelectorAll('.stellarwp-telemetry-modal, .components-modal__screen-overlay').forEach((n) => n.remove()));
  };
  const answer = () => page.evaluate(() => {
    const item = [...document.querySelectorAll('li')].find((li) => li.querySelector('textarea.wpProQuiz_text') && li.offsetParent);
    const html = item.querySelector('input[name$="[html]"]');
    return { shown: item.querySelector('.qtrad-ld-proxy').value, html: !!(html && html.checked) };
  });
  const shownIn = async (lang) => {
    await page.click('.qtrad-lsb__btn[data-qtrad-lang="' + lang + '"]');
    await page.waitForTimeout(300);
    return (await answer()).shown;
  };
  await open();
  const before = { en: await shownIn('en'), es: await shownIn('es'), de: await shownIn('de') };
  await page.locator('.addMedia:visible').first().click();
  await page.locator('.media-modal:visible').waitFor({ timeout: 30000 });
  // A new account's media window opens on the upload tab.
  const library = page.locator('.media-modal:visible .media-router button:has-text("Media Library"), .media-modal:visible .media-router a:has-text("Media Library")');
  if (await library.count()) { await library.first().click(); }
  await page.locator('.media-modal:visible li.attachment').first().waitFor({ timeout: 30000 });
  await page.locator('.media-modal:visible li.attachment').first().click();
  await page.locator('.media-modal:visible .media-button-select').click();
  await page.waitForTimeout(500);
  const added = await answer();
  check('media goes into the answer in the language being edited', added.shown.startsWith(before.de + '<img ') && added.html, { before: before.de, after: added });
  check('the other languages of the answer keep their text', (await shownIn('en')) === before.en && (await shownIn('es')) === before.es);
  await page.click('.qtrad-lsb__btn[data-qtrad-lang="de"]');
  const classic = await page.evaluate(() => !document.body.classList.contains('block-editor-page'));
  if (classic) { await Promise.all([page.waitForNavigation({ timeout: 60000 }), page.click('#publish')]); }
  else { await page.click('.editor-post-publish-button, .editor-post-save-draft'); await page.waitForTimeout(6000); }
  await open();
  const saved = { de: await shownIn('de'), en: await shownIn('en'), es: await shownIn('es') };
  check('saved answer keeps the media in the edited language only', saved.de.startsWith(before.de + '<img ') && saved.de === added.shown && saved.en === before.en && saved.es === before.es, saved);
  check('question screen has no script errors', errors.length === 0, errors);
  await context.close();
}

(async () => {
  const browser = await chromium.launch();
  for (const [name, run] of [['quiz without referrer', quizWithoutReferrer], ['answer media', answerMedia]]) {
    try { await run(browser); } catch (error) { checks.push({ case: name + ' execution', pass: false, error: String(error && error.stack || error) }); }
  }
  await browser.close();
  console.log(JSON.stringify({ passed: checks.filter((c) => c.pass).length, total: checks.length, cases: checks }, null, 2));
  process.exit(checks.length && checks.every((c) => c.pass) ? 0 : 1);
})();
