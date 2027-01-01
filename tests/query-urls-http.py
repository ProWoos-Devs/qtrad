#!/usr/bin/env python3
"""Open every link WordPress builds on a site with the language in the query (?lang=de): none may need a redirect."""
import html, http.client, json, os, re, sys
from urllib.parse import parse_qs, urlsplit
report = json.load(open(sys.argv[1]))
structure, f = report['structure'], report['fixtures']
base = os.environ.get('QTRAD_TEST_BASE', 'http://127.0.0.1:8931')
site = urlsplit(base)
name = structure or 'plain'
checks = []
def check(case, passed, detail=None):
    checks.append(dict({'case': name + ': ' + case, 'pass': bool(passed)}, **({} if passed or detail is None else {'detail': detail})))
def get(url, **headers):
    parts = urlsplit(url)
    client = http.client.HTTPConnection(site.hostname, site.port, timeout=60)
    client.request('GET', (parts.path or '/') + ('?' + parts.query if parts.query else ''), headers=dict({'Host': site.netloc, 'X-Qtrad-Resolved': '1'}, **{key.replace('_', '-'): value for key, value in headers.items()}))
    answer = client.getresponse()
    body = answer.read().decode('utf-8', 'replace')
    return answer.status, answer.getheader('Location') or '', json.loads(answer.getheader('X-Qtrad-Resolved') or '{}'), body
# What each link has to show: the object, and the page of it.
expected = {'attachment': {'id': f['attachment']}, 'embed': {'id': f['post'], 'embed': True}, 'tag': {'id': f['tag']}, 'tag feed': {'id': f['tag'], 'feed': True},
            'category': {'id': f['category']}, 'category feed': {'id': f['category'], 'feed': True}, 'author': {'id': 1}, 'author feed': {'id': 1, 'feed': True}, 'year': {}, 'search': {},
            'comment on page 1': {'id': f['post']}, 'comment on page 3': {'id': f['post'], 'cpage': 3}}
if structure.startswith('/index.php'):
    del expected['attachment'] # WordPress leaves index.php out of this address, so it is not found there.
    del expected['category'] # Linked with the stored base: an address under a translated one has no index.php.
for key in ('post', 'page', 'child'):
    expected.update({key: {'id': f[key], 'page': 0}, key + ' feed': {'id': f[key], 'feed': True}, key + ' part 2': {'id': f[key], 'page': 2}})
try:
    status, _, _, body = get(base + '/?lang=de', X_Qtrad_Links='1')
    links = json.loads(body)
    for key, want in expected.items():
        check(key + ' link exists', links.get(key))
    here = {'home': (base + '/?lang=de', 0)}
    # Not the category: under a translated base its numbered pages are linked with the stored one, in every URL mode.
    for key in ('tag', 'author', 'search'): here[key] = (links[key], f[key] if key in f else 1 if key == 'author' else 0)
    for key in ('post', 'page'): here[key] = (links[key], f[key])
    here['home with an argument'] = (base + '/?x=1&lang=de', 0)
    todo = [(key, links[key], want) for key, want in expected.items() if links.get(key)]
    for key, (url, number) in here.items():
        status, location, _, body = get(url, X_Qtrad_Links='1')
        check(key + ' lists its links', status == 200, [url, status, location])
        for link, target in json.loads(body).items():
            if not link.startswith('here: '): continue
            want = {'here: canonical': {'page': 0}, 'here: comments page 2': {'cpage': 2}, 'here: list of comment pages': {'cpage': 2}}.get(link, {'paged': 2})
            todo.append((key + ', ' + link[6:], target, dict({'id': number}, **want)))
        check(key + ' has a page 2', any(link.startswith('here: ') for link in json.loads(body)))
    for case, url, want in todo:
        status, location, found, body = get(url)
        want = dict(want, lang='de', **{'404': False})
        check(case, status == 200 and all(found.get(key) == value for key, value in want.items()), {'url': url, 'status': status, 'location': location, 'resolved': found, 'expected': want})
        check(case + ' has one query', url.count('?') == 1 and '/' not in urlsplit(url).query, url)
    # Page 2 names itself, not page 1, to search engines.
    for key in ('tag', 'author'):
        _, _, _, body = get(here[key][0], X_Qtrad_Links='1')
        second = json.loads(body).get('here: page 2', '')
        head = get(second)[3].split('</head>')[0]
        canonical = [html.unescape(url) for url in re.findall(r'<link rel="canonical" href="([^"]*)"', head)]
        german = [html.unescape(url) for url in re.findall(r'<link rel="alternate" hreflang="de[^"]*" href="([^"]*)"', head)]
        check(key + ', page 2: canonical', canonical == [second], [second, canonical])
        check(key + ', page 2: hreflang', german and set(german) == {second}, [second, german])
    # Every character of a search survives.
    _, _, _, body = get(base + '/?x=a%26b%2B%25%23+c&lang=de', X_Qtrad_Links='1')
    for link, target in json.loads(body).items():
        if link.startswith('here: '):
            query = parse_qs(urlsplit(target).query)
            check('argument with special characters, ' + link[6:], query.get('x') == ['a&b+%# c'] and '#' not in target and query.get('lang') == ['de'], target)
    # Addresses earlier versions published.
    if structure.startswith('/%'):
        slash = '/' if structure.endswith('/') else ''
        for old, new in (('/qtrad-query-page?lang=de/', '/qtrad-query-page/?lang=de'), ('/qtrad-query-post/?lang=de/2/', '/qtrad-query-post/2/?lang=de'),
                         ('/?lang=de/kategorie/qtrad-query-category/page/2/', '/kategorie/qtrad-query-category/page/2/?lang=de'), ('/kategorie/qtrad-query-category/?lang=de/feed/', '/kategorie/qtrad-query-category/feed/?lang=de'),
                         ('/?x=1&lang=de/page/2/', '/page/2/?x=1&lang=de'), ('/?lang=de//elsewhere.example/', '/elsewhere.example/?lang=de')):
            status, location, _, _ = get(base + old)
            check('old address ' + old, status == 302 and location == base + new, [status, location])
    if structure == '':
        status, location, _, _ = get(base + '/?lang=de?author=1')
        check('old address of an author', status == 302 and location == base + '/?author=1&lang=de', [status, location])
except Exception as error:
    checks.append({'case': name + ': HTTP execution', 'pass': False, 'error': repr(error)})
print(json.dumps({'passed': sum(c['pass'] for c in checks), 'total': len(checks), 'cases': checks}, indent=2, ensure_ascii=False))
sys.exit(0 if checks and all(c['pass'] for c in checks) else 1)
