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
      ['an older choice for German only is asked again', { '/de/': 'allow' }, { asks: true, marketing: '' }],
      ['consent withdrawn in German before does not come back', { '/': 'allow', '/de/': 'deny' }, { asks: true, marketing: '' }],
      ['consent given in German before does not hide a denial', { '/': 'deny', '/de/': 'allow' }, { asks: true, marketing: '' }],
      ['the same choice in both places stays', { '/': 'allow', '/de/': 'allow' }, { asks: false, marketing: 'allow' }],
      ['a choice for the whole site stays', { '/': 'deny' }, { asks: false, marketing: 'deny' }],
    ]) {
      v = await visit(old);
      check(name, expected, await v.state('/de/'));
      check(name + ', no cookie of the language path is left', false, (await v.paths()).includes('/de/'));
      await v.close();
    }
  } catch (error) { errors.push(String(error)); }
  await browser.close();
  const passed = checks.filter((c) => c.pass).length;
  console.log(JSON.stringify({ passed, total: checks.length, errors, cases: checks }, null, 2));
  process.exit(!errors.length && passed === checks.length ? 0 : 1);
})();
