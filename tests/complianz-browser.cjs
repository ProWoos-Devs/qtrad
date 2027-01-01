// Consent across languages in a real browser, on the fixture of complianz.php.
const { chromium } = require('playwright');
const base = process.env.QTRAD_TEST_BASE || 'http://127.0.0.1:8931';
const checks = [], errors = [];
const check = (name, expected, actual) => checks.push({ case: name, pass: JSON.stringify(expected) === JSON.stringify(actual), expected, actual });
(async () => {
  const browser = await chromium.launch();
  try {
    const visit = async (old) => {
      const context = await browser.newContext(), page = await context.newPage();
      page.on('pageerror', (error) => errors.push(error.message));
      for (const [path, marketing] of Object.entries(old)) {
        for (const [name, value] of Object.entries({ marketing, statistics: marketing, preferences: marketing, functional: 'allow', 'banner-status': 'dismissed' })) {
          await context.addCookies([{ name: 'cmplz_' + name, value, domain: new URL(base).hostname, path }]);
        }
      }
      return {
        page,
        async state(path) {
          await page.goto(base + path, { waitUntil: 'load' });
          await page.waitForFunction(() => window.cmplz_get_cookie && document.querySelector('.cmplz-cookiebanner'));
          await page.waitForTimeout(800);
          return page.evaluate(() => ({ asks: document.querySelector('.cmplz-cookiebanner').classList.contains('cmplz-show'), marketing: window.cmplz_get_cookie('marketing') }));
        },
        add: (name, value, path) => context.addCookies([{ name: 'cmplz_' + name, value, domain: new URL(base).hostname, path }]),
        paths: async () => [...new Set((await context.cookies()).filter((c) => c.name.startsWith('cmplz_')).map((c) => c.path))],
        close: () => context.close(),
      };
    };
    let v = await visit({});
    check('a new visitor is asked', true, (await v.state('/de/')).asks);
    await v.page.click('.cmplz-cookiebanner .cmplz-accept');
    await v.page.waitForTimeout(500);
    check('the choice is stored for the whole site', ['/'], await v.paths());
    check('accepted in German counts in Spanish', { asks: false, marketing: 'allow' }, await v.state('/es/'));
    await v.page.evaluate(() => window.cmplz_deny_all());
    await v.page.waitForTimeout(700);
    check('withdrawn in Spanish counts in German', { asks: false, marketing: 'deny' }, await v.state('/de/'));
    check('and in English', { asks: false, marketing: 'deny' }, await v.state('/'));
    await v.close();
    for (const [name, old, expected] of [
      ['an older consent for German only is asked again', { '/de/': 'allow' }, { asks: true, marketing: '' }],
      ['an older denial for German only is kept', { '/de/': 'deny' }, { asks: true, marketing: 'deny' }],
      ['consent withdrawn in German before does not come back', { '/': 'allow', '/de/': 'deny' }, { asks: false, marketing: 'deny' }],
      ['consent given in German before does not hide a denial', { '/': 'deny', '/de/': 'allow' }, { asks: false, marketing: 'deny' }],
      ['the same choice in both places stays', { '/': 'allow', '/de/': 'allow' }, { asks: false, marketing: 'allow' }],
      ['a choice for the whole site stays', { '/': 'deny' }, { asks: false, marketing: 'deny' }],
    ]) {
      v = await visit(old);
      check(name, expected, await v.state('/de/'));
      check(name + ', also on the next pages', expected, (await v.state('/es/'), await v.state('/de/')));
      check(name + ', no cookie of the language path is left', false, (await v.paths()).includes('/de/'));
      await v.close();
    }
    // Per service: withdrawn in one place stays withdrawn.
    v = await visit({ '/': 'allow', '/de/': 'allow' });
    await v.add('consented_services', '{"youtube":true,"vimeo":true,"maps":false}', '/');
    await v.add('consented_services', '{"youtube":true,"vimeo":false}', '/de/');
    await v.state('/de/');
    check('services keep every denial', { youtube: true, maps: false, vimeo: false }, await v.page.evaluate(() => JSON.parse(window.cmplz_get_cookie('consented_services'))));
    await v.close();
    // Another site with Complianz on the same host stores its choice on a path above; here the pages of /es/ stand for this site.
    v = await visit({ '/': 'allow', '/es/': 'deny' });
    await v.page.route('**/es/', async (route) => {
      const response = await route.fetch(), body = await response.text();
      await route.fulfill({ response, body: body.replace('"\\/es\\/","\\/"', '"\\/es\\/de\\/","\\/es\\/"') });
    });
    for (const turn of [1, 2]) check('the choice of another site on the host changes nothing, page ' + turn, { asks: false, marketing: 'deny' }, await v.state('/es/'));
    check('and this site\'s choice is still there', ['/', '/es/'], (await v.paths()).sort());
    await v.close();
  } catch (error) { errors.push(String(error)); }
  await browser.close();
  const passed = checks.filter((c) => c.pass).length;
  console.log(JSON.stringify({ passed, total: checks.length, errors, cases: checks }, null, 2));
  process.exit(!errors.length && passed === checks.length ? 0 : 1);
})();
