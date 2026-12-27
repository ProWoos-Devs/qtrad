#!/usr/bin/env python3
"""Check rendered Complianz banners over HTTP on the disposable matrix fixture."""
import html, json, os, re, sys, urllib.request
fixtures = json.load(open(sys.argv[1]))['fixtures']
base = os.environ.get('QTRAD_TEST_BASE', 'http://127.0.0.1:8931')
checks = []
def check(name, passed, detail=None):
    checks.append(dict({'case': name, 'pass': bool(passed)}, **({} if passed or detail is None else {'detail': detail})))
def get(path, **headers):
    return urllib.request.urlopen(urllib.request.Request(base + path, headers=headers), timeout=30).read().decode('utf-8')
def settings(body):
    found = re.search(r'var complianz = (\{.*?\});', body)
    return json.loads(found.group(1)) if found else {}
try:
    # Twice: Complianz keeps some values between requests, and the first visitor must not decide for the others.
    for turn in (1, 2):
        for lang, prefix in (('en', '/'), ('de', '/de/'), ('es', '/es/')):
            name, code = f'{lang} {turn}: ', lang.upper()
            body = get(prefix)
            found = re.search(r'<div id="cmplz-cookiebanner-container">.*?(?=<script|</body)', body, re.S)
            banner = html.unescape(found.group(0)) if found else ''
            check(name + 'banner without language markers', banner and '[:' not in banner, banner[:300])
            check(name + 'banner texts', all(text + ' ' + code in banner for text in ('header', 'Message', 'accept', 'dismiss', 'view_preferences', 'save_preferences', 'functional_text', 'marketing_text')))
            data = settings(body)
            check(name + 'script settings without language markers', data and '[:' not in json.dumps(data, ensure_ascii=False))
            check(name + 'text of blocked content', data.get('placeholdertext') == 'Click {category} ' + code, data.get('placeholdertext'))
            link = data.get('page_links', {}).get('eu', {}).get('cookie-statement', {})
            check(name + 'policy link', link == {'title': 'Policy ' + code, 'url': base + prefix + 'qtrad-cookie-policy/'}, link)
            check(name + 'consent path for all languages', data.get('cookie_path') == '/', data.get('cookie_path'))
            old = '(' + json.dumps(prefix if lang != 'en' else '/en/').replace('/', r'\/') + ',"\\/")'
            check(name + 'old consent of this language is removed', old in body)
    for lang, prefix in (('en', '/'), ('de', '/de/'), ('es', '/es/')):
        code = lang.upper()
        body = get(prefix + 'qtrad-cookie-policy/')
        document = body[body.find('id="cmplz-document"'):]
        document = document[:document.find('<footer')]
        check(lang + ' policy document', 'Hotel ' + code in document and '[:' not in document)
        boxes = json.loads(get('/wp-json/complianz/v1/manage_consent_html?' + settings(body).get('locale', '')))
        check(lang + ' policy checkboxes', 'category_all ' + code in boxes and '[:' not in boxes, boxes[:300])
        waiting = json.loads(get(f"/wp-json/complianz/v1/consent-area/{fixtures['area']}/qta", Referer=base + prefix + 'qtrad-consent-area/'))
        check(lang + ' content that waited for consent', waiting == 'Waiting ' + code, waiting)
        # Each translation is a whole content of its own, with the same ID; a strict referrer policy sends the site's address only.
        for kind in ('block', 'shortcode', 'default'):
            block = 'qtb' if kind == 'block' else 'default' if kind == 'default' else 'qts'
            route = f"/wp-json/complianz/v1/consent-area/{fixtures[kind]}/{block}"
            found = json.loads(get(route, Referer=base + prefix + 'page/'))
            check(f'{lang} consented {kind} with one ID in every language', found == kind + ' ' + code, found)
            found = json.loads(get(route, Referer=base + '/', Cookie='qtrans_front_language=' + lang))
            check(f'{lang} consented {kind} by the language cookie', found == kind + ' ' + code, found)
except Exception as error:
    checks.append({'case': 'HTTP execution', 'pass': False, 'error': repr(error)})
print(json.dumps({'passed': sum(c['pass'] for c in checks), 'total': len(checks), 'cases': checks}, indent=2, ensure_ascii=False))
sys.exit(0 if checks and all(c['pass'] for c in checks) else 1)
