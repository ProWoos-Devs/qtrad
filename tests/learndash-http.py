#!/usr/bin/env python3
"""LearnDash over HTTP: pages and the quiz's AJAX check in the language of the page that sent it."""
import html, http.cookiejar, json, os, re, shutil, subprocess, sys, unicodedata, urllib.parse, urllib.request
fixtures = json.load(open(sys.argv[1]))['fixtures']
base = os.environ.get('QTRAD_TEST_BASE', 'http://127.0.0.1:8931').rstrip('/')
checks = []
def check(name, passed, detail=None):
    checks.append(dict({'case': name, 'pass': bool(passed)}, **({} if passed or detail is None else {'detail': detail})))
def visible(body): return html.unescape(re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style)\b.*?</\1>', ' ', body, flags=re.S)))
def marker(text):
    match = re.search(r'\[:[a-z]{2,3}\]|\[:\]|\{:[a-z]{2,3}\}', text)
    return None if not match else ' '.join(text[max(0, match.start() - 120):match.start() + 60].split())
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))
def get(path): return opener.open(base + path, timeout=60).read().decode('utf-8')
def post(path, data, referer):
    headers = {'X-Requested-With': 'XMLHttpRequest'}
    if referer: headers['Referer'] = referer
    request = urllib.request.Request(base + path, data=urllib.parse.urlencode(data).encode(), headers=headers)
    return opener.open(request, timeout=60).read().decode('utf-8')
try:
    opener.open(base + '/wp-login.php', timeout=30).read()
    opener.open(urllib.request.Request(base + '/wp-login.php', data=urllib.parse.urlencode({'log': fixtures['student'], 'pwd': fixtures['password'], 'wp-submit': 'Log In', 'testcookie': '1', 'redirect_to': base + '/'}).encode()), timeout=60).read()
    check('student is logged in', any(cookie.name.startswith('wordpress_logged_in') for cookie in jar))
    q = fixtures['questions']
    for lang, prefix, title, question, free, cloze, message in (
            ('en', '', 'Sky quiz', 'Q-single in English', 'blue', 'blue', 'Right single'),
            ('de', '/de', 'Himmelsquiz', 'F-single auf Deutsch', 'blau', 'blau', 'Richtig single'),
            ('es', '/es', 'Prueba del cielo', 'P-single en español', 'azul', 'azul', 'Correcto single')):
        body = get(prefix + fixtures['course_path'])
        check(lang + ' course page has no language markers', marker(visible(body)) is None, marker(visible(body)))
        page = base + prefix + fixtures['quiz_path']
        body = get(prefix + fixtures['quiz_path'])
        text = visible(body)
        check(lang + ' quiz page has no language markers', marker(text) is None, marker(text))
        check(lang + ' quiz page shows its question', question in text)
        check(lang + ' quiz page title', title in text)
        materials = {'en': 'Read chapter one', 'de': 'Lies Kapitel eins', 'es': 'Lee el capítulo uno'}[lang]
        check(lang + ' quiz materials in the page language', materials in text)
        nonce = re.search(r"quiz_nonce\s*:\s*['\"]([0-9a-f]+)['\"]", body)
        check(lang + ' quiz nonce found', nonce)
        if not nonce: continue
        responses = {str(q['single']): {'response': [False, True, False]}, str(q['free_answer']): {'response': free}, str(q['cloze_answer']): {'response': [cloze]}}
        result = json.loads(post('/wp-admin/admin-ajax.php', {'action': 'ld_adv_quiz_pro_ajax', 'func': 'checkAnswers', 'data[quizId]': fixtures['pro_quiz'], 'data[quiz]': fixtures['quiz'], 'data[course_id]': fixtures['course'], 'data[quiz_nonce]': nonce.group(1), 'data[quiz_started]': '0', 'data[responses]': json.dumps(responses)}, page))
        graded = {k: bool(result.get(str(q[k]), {}).get('c')) for k in ('single', 'free_answer', 'cloze_answer')}
        check(lang + ' AJAX check grades the page language correct', graded == {'single': True, 'free_answer': True, 'cloze_answer': True}, graded)
        answer = result.get(str(q['single']), {}).get('e', {}).get('AnswerMessage', '')
        check(lang + ' AJAX message in the page language', message in answer and marker(answer) is None, answer)
    # A browser may send no Referer, or only the origin; the language cookie of the last page (Spanish) tells.
    body = get('/es' + fixtures['quiz_path'])
    nonce = re.search(r"quiz_nonce\s*:\s*['\"]([0-9a-f]+)['\"]", body)
    origin = urllib.parse.urlsplit(base)
    for name, referer in (('no referrer', None), ('origin-only referrer', origin.scheme + '://' + origin.netloc + '/')):
        if not nonce: break
        result = json.loads(post('/wp-admin/admin-ajax.php', {'action': 'ld_adv_quiz_pro_ajax', 'func': 'checkAnswers', 'data[quizId]': fixtures['pro_quiz'], 'data[quiz]': fixtures['quiz'], 'data[course_id]': fixtures['course'], 'data[quiz_nonce]': nonce.group(1), 'data[quiz_started]': '0', 'data[responses]': json.dumps({str(q['free_answer']): {'response': 'azul'}, str(q['single']): {'response': [False, True, False]}})}, referer))
        answer = result.get(str(q['single']), {}).get('e', {}).get('AnswerMessage', '')
        check('AJAX check with ' + name + ' uses the language cookie', bool(result.get(str(q['free_answer']), {}).get('c')) and 'Correcto single' in answer, answer)
    # The English page after the Spanish visit: the cookie still says Spanish, the page names its own language.
    body = get(fixtures['quiz_path'])
    nonce = re.search(r"quiz_nonce\s*:\s*['\"]([0-9a-f]+)['\"]", body)
    config = re.search(r'var qtradFrontAjax = (\{.*?\});', body)
    config = json.loads(config.group(1)) if config else {}
    check('English quiz page names its language for its AJAX requests', config.get('language') == 'en' and config.get('param') == 'qtrad_page_lang' and 'front-ajax.js' in body, config)
    cookie = [c.value for c in jar if c.name == 'qtrans_front_language']
    check('language cookie still holds the Spanish visit', cookie == ['es'], cookie)
    if nonce:
        result = json.loads(post('/wp-admin/admin-ajax.php?qtrad_page_lang=en', {'action': 'ld_adv_quiz_pro_ajax', 'func': 'checkAnswers', 'data[quizId]': fixtures['pro_quiz'], 'data[quiz]': fixtures['quiz'], 'data[course_id]': fixtures['course'], 'data[quiz_nonce]': nonce.group(1), 'data[quiz_started]': '0', 'data[responses]': json.dumps({str(q['free_answer']): {'response': 'blue'}, str(q['single']): {'response': [False, True, False]}})}, None))
        answer = result.get(str(q['single']), {}).get('e', {}).get('AnswerMessage', '')
        check('AJAX check without referrer from the English page grades English', bool(result.get(str(q['free_answer']), {}).get('c')) and 'Right single' in answer, [result.get(str(q['free_answer'])), answer])
    for lang, prefix, course in (('de', '/de', 'Astronomie'), ('es', '/es', 'Astronomía')):
        body = get(prefix + fixtures['profile_path'])
        text = visible(body)
        check(lang + ' profile has no language markers', marker(text) is None, marker(text))
        check(lang + ' profile lists the course in the page language', course in text)
    # Certificates: the link on the course page, the PDF in the page's language.
    pdftotext = shutil.which('pdftotext')
    check('pdftotext is available to read certificates', pdftotext)
    texts = {'en': 'Certificate of completion', 'de': 'Abschlusszertifikat', 'es': 'Certificado de finalización'}
    for engine, cert in sorted(fixtures.get('certificates', {}).items()):
        for lang, prefix in (('de', '/de'), ('es', '/es')):
            body = get(prefix + cert['course_path'])
            link = re.search(r'href="([^"]*cert-nonce=[^"]*)"', body)
            check(lang + ' ' + engine + ' certificate link on the course page', link)
            if not link or not pdftotext: continue
            url = html.unescape(link.group(1))
            check(lang + ' ' + engine + ' certificate link keeps the language', '/' + lang + '/' in url, url)
            pdf = opener.open(url, timeout=120).read()
            check(lang + ' ' + engine + ' certificate is a PDF', pdf[:4] == b'%PDF', pdf[:200])
            if pdf[:4] != b'%PDF': continue
            text = subprocess.run([pdftotext, '-', '-'], input=pdf, stdout=subprocess.PIPE, check=True).stdout.decode('utf-8', 'replace')
            # PDF text comes with ligatures such as fi; compatibility normalization undoes them.
            flat = ' '.join(unicodedata.normalize('NFKC', text).split())
            check(lang + ' ' + engine + ' certificate text in the page language', texts[lang] in flat and cert['title'][lang] in flat and marker(flat) is None, flat[:300])
except Exception as error:
    checks.append({'case': 'HTTP execution', 'pass': False, 'error': repr(error)})
print(json.dumps({'passed': sum(c['pass'] for c in checks), 'total': len(checks), 'cases': checks}, indent=2, ensure_ascii=False))
sys.exit(0 if checks and all(c['pass'] for c in checks) else 1)
