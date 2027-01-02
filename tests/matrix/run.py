#!/usr/bin/env python3
"""Run one/all cells in disposable Docker containers; never touches a real site."""
import argparse
import hashlib
import json
import os
import re
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import time
import urllib.request
import uuid
import zipfile
import datetime

ROOT = Path(__file__).resolve().parents[2]
CELLS = json.loads((ROOT / 'tests/matrix/cells.json').read_text())

def command(args, *, check=True):
    result = subprocess.run(args, text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    if check and result.returncode:
        raise RuntimeError(f'{args[0:3]} exited {result.returncode}:\n{result.stdout}\n{result.stderr}')
    return result

def run_learndash(cell, site, php, wp_version, browser=False):
    """LearnDash is commercial: only a local copy named by QTRAD_LEARNDASH_ZIP is used, never committed or
    downloaded, and its results go to tests/results/learndash/, apart from the matrix results CI records."""
    archive = os.environ.get('QTRAD_LEARNDASH_ZIP')
    if not archive: return
    output = ROOT / 'tests/results/learndash' / cell['id']
    output.mkdir(parents=True, exist_ok=True)
    for previous in output.iterdir():
        if previous.is_file(): previous.unlink()
    with zipfile.ZipFile(archive) as package:
        header = package.read('sfwd-lms/sfwd_lms.php').decode('utf-8', 'replace')
        needs = re.search(r'Requires at least:\s*([0-9.]+)', header)
        version = re.search(r'Version:\s*([0-9.]+)', header)
        if needs and wp_version < tuple(int(part) for part in needs.group(1).split('.')):
            (output / 'skipped.txt').write_text(f"LearnDash {version.group(1) if version else '?'} needs WordPress {needs.group(1)}\n")
            return
        for name in package.namelist():
            if not name.startswith('sfwd-lms/') or '..' in Path(name).parts: raise RuntimeError('Unexpected plugin archive member')
        package.extractall(site / 'wp-content/plugins')
    print(f"{cell['id']}: local learndash {version.group(1) if version else '?'}", flush=True)
    command(php + ['tests/matrix/select-seo.php', '/site', 'learndash'])
    command(php + ['tests/matrix/learndash-install.php', '/site'])
    result = command(php + ['tests/learndash.php', '/site'], check=False)
    (output / 'learndash.json').write_text(result.stdout)
    (output / 'learndash.stderr.log').write_text(result.stderr)
    if result.returncode: raise RuntimeError('LearnDash checks failed')
    result = command(['python3', str(ROOT / 'tests/learndash-http.py'), str(output / 'learndash.json')], check=False)
    (output / 'learndash-http.json').write_text(result.stdout)
    (output / 'learndash-http.stderr.log').write_text(result.stderr)
    if (site / 'debug.log').exists(): shutil.copy(site / 'debug.log', output / 'wp-debug.log')
    if result.returncode: raise RuntimeError('LearnDash HTTP checks failed')
    if browser:
        result = command(['node', str(ROOT / 'tests/learndash-browser.cjs'), str(output / 'learndash.json')], check=False)
        (output / 'learndash-browser.json').write_text(result.stdout)
        (output / 'learndash-browser.stderr.log').write_text(result.stderr)
        if result.returncode: raise RuntimeError('LearnDash browser checks failed')
    shutil.rmtree(site / 'wp-content/plugins/sfwd-lms', ignore_errors=True)

def run_cell(cell, browser=False):
    output = ROOT / 'tests/results/matrix' / cell['id']
    output.mkdir(parents=True, exist_ok=True)
    for previous in output.iterdir():
        if previous.is_file(): previous.unlink()
    report = {'cell': cell, 'passed': False, 'suites': {}, 'source_sha256': {
        str(p.relative_to(ROOT)): hashlib.sha256(p.read_bytes()).hexdigest()
        for p in sorted((ROOT / 'qtrad').rglob('*')) if p.is_file()
    }}
    report['started_utc'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
    report['test_sha256'] = {
        str(p.relative_to(ROOT)): hashlib.sha256(p.read_bytes()).hexdigest()
        for p in sorted((ROOT / 'tests').rglob('*')) if p.is_file()
        and not set(p.relative_to(ROOT / 'tests').parts).intersection({'results', 'node_modules', '__pycache__', 'unloaded-plugins'})
    }
    token = 'qtrad-' + uuid.uuid4().hex[:12]
    work = Path(tempfile.mkdtemp(prefix=token + '-'))
    network, db, server = token + '-net', token + '-db', token + '-http'
    image = 'qtrad-matrix-php:' + cell['php']
    try:
        print(f"{cell['id']}: preparing isolated runtime", flush=True)
        build = command(['docker', 'build', '--build-arg', 'PHP_VERSION=' + cell['php'], '-t', image, str(ROOT / 'tests/matrix')])
        (output / 'build.log').write_text(build.stdout + build.stderr)
        report['php_image'] = command(['docker', 'image', 'inspect', image, '--format', '{{.Id}}']).stdout.strip()
        cache = Path(tempfile.gettempdir()) / 'qtrad-matrix-downloads'
        cache.mkdir(exist_ok=True)
        archive = cache / ('wordpress-' + cell['wordpress'] + '.tar.gz')
        if not archive.exists():
            urllib.request.urlretrieve('https://wordpress.org/' + archive.name, archive)
        report['wordpress_archive_sha256'] = hashlib.sha256(archive.read_bytes()).hexdigest()
        with tarfile.open(archive) as package:
            # WordPress packages contain ordinary files/directories under wordpress/.
            for entry in package.getmembers():
                if entry.issym() or entry.islnk() or not (entry.name == 'wordpress' or entry.name.startswith('wordpress/')) or '..' in Path(entry.name).parts:
                    raise RuntimeError('Unexpected archive member: ' + entry.name)
            package.extractall(work)
        site = work / 'wordpress'
        (site / '.qtrad-disposable').touch()
        shutil.copytree(ROOT / 'qtrad', site / 'wp-content/plugins/qtrad')
        (site / 'wp-content/mu-plugins').mkdir(exist_ok=True)
        shutil.copy(ROOT / 'tests/fixtures/wordpress-mu.php', site / 'wp-content/mu-plugins/qtrad-test.php')
        (site / 'wp-config.php').write_text("""<?php
define('DB_NAME', 'qtrad'); define('DB_USER', 'qtrad'); define('DB_PASSWORD', 'qtrad-disposable-only');
define('DB_HOST', 'db:3306'); define('DB_CHARSET', 'utf8mb4'); define('DB_COLLATE', '');
define('WP_DEBUG', true); define('WP_DEBUG_DISPLAY', false); define('WP_DEBUG_LOG', '/site/debug.log');
define('DISABLE_WP_CRON', true); define('WP_ENVIRONMENT_TYPE', 'local');
define('AUTH_KEY', 'qtrad-fixture-auth'); define('SECURE_AUTH_KEY', 'qtrad-fixture-secure');
define('LOGGED_IN_KEY', 'qtrad-fixture-login'); define('NONCE_KEY', 'qtrad-fixture-nonce');
define('AUTH_SALT', 'qtrad-fixture-auth-salt'); define('SECURE_AUTH_SALT', 'qtrad-fixture-secure-salt');
define('LOGGED_IN_SALT', 'qtrad-fixture-login-salt'); define('NONCE_SALT', 'qtrad-fixture-nonce-salt');
$table_prefix = 'qtrad_'; if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/'); require ABSPATH . 'wp-settings.php';
""")
        command(['docker', 'network', 'create', network])
        command(['docker', 'run', '-d', '--name', db, '--network', network, '--network-alias', 'db',
                 '-e', 'MYSQL_RANDOM_ROOT_PASSWORD=yes', '-e', 'MYSQL_DATABASE=qtrad',
                 '-e', 'MYSQL_USER=qtrad', '-e', 'MYSQL_PASSWORD=qtrad-disposable-only', cell['database']])
        client = 'mariadb' if cell['database'].startswith('mariadb') else 'mysql'
        for attempt in range(90):
            # Over TCP: the image's first-start server answers on the socket only, then restarts.
            ready = command(['docker', 'exec', db, client, '-h', '127.0.0.1', '-uqtrad', '-pqtrad-disposable-only', '-e', 'SELECT 1'], check=False)
            if ready.returncode == 0: break
            time.sleep(1)
        else: raise RuntimeError('Disposable database did not become ready')
        report['database_image'] = command(['docker', 'inspect', db, '--format', '{{.Image}}']).stdout.strip()
        php = ['docker', 'run', '--rm', '--network', network, '-v', str(ROOT) + ':/workspace:ro', '-v', str(site) + ':/site', image, 'php']
        command(php + ['tests/matrix/install.php', '/site'])
        for suite, args in [('codec', ['tests/codec.php']), ('wordpress', ['tests/wordpress.php', '/site', '--prepare-browser']),
                            ('readable', ['tests/readable.php', '/site']),
                            ('readable-restore', ['tests/readable-restore.php', '/site']),
                            ('readable-values', ['tests/readable-values.php', '/site']), ('readable-admin', ['tests/readable-admin.php', '/site'])]:
            if not (ROOT / args[0]).exists(): raise RuntimeError('Required suite is missing: ' + args[0])
            print(f"{cell['id']}: {suite}", flush=True)
            result = command(php + args, check=False)
            (output / (suite + '.json')).write_text(result.stdout)
            (output / (suite + '.stderr.log')).write_text(result.stderr)
            if result.returncode: raise RuntimeError(f'{suite} failed; see {output}')
            report['suites'][suite] = json.loads(result.stdout)
        command(['docker', 'run', '-d', '--name', server, '--network', network,
                 '-p', '127.0.0.1:8931:8931', '-v', str(ROOT) + ':/workspace:ro', '-v', str(site) + ':/site', image,
                 'php', '-S', '0.0.0.0:8931', '-t', '/site', '/workspace/tests/matrix/router.php'])
        if browser and cell.get('browser') and tuple(int(part) for part in cell['wordpress'].split('.')[:2]) >= (5, 9):
            axe = os.environ.get('QTRAD_AXE_PATH', str(ROOT / 'tests/node_modules/axe-core/axe.min.js'))
            # Readable content without qTrad in a real browser, before the other suites leave their fixtures on the
            # site. Its PHP suite prepares the site, opens the gate
            # with a fixture plugin, and cleans both away when it runs again without the flag.
            # The database is put back afterwards as it is now: the suites that follow count the posts of the site.
            keep = "D=$(command -v mariadb-dump || command -v mysqldump); $D --no-tablespaces -uqtrad -pqtrad-disposable-only qtrad > /tmp/before-readable.sql"
            back = "C=$(command -v mariadb || command -v mysql); $C -uqtrad -pqtrad-disposable-only qtrad < /tmp/before-readable.sql"
            command(['docker', 'exec', db, 'sh', '-c', keep])
            command(php + ['tests/wordpress.php', '/site', '--prepare-browser'])
            result = command(php + ['tests/readable-admin.php', '/site', '--prepare-browser'])
            (output / 'readable-admin-browser-fixture.json').write_text(result.stdout)
            result = command(['node', str(ROOT / 'tests/readable-admin.cjs'), str(output / 'readable-admin-browser-fixture.json'), axe], check=False)
            if result.returncode:
                # The built-in server can leave the first request waiting past the login's time limit.
                (output / 'readable-admin-browser-first.stderr.log').write_text(result.stderr)
                result = command(php + ['tests/readable-admin.php', '/site', '--prepare-browser'])
                (output / 'readable-admin-browser-fixture.json').write_text(result.stdout)
                result = command(['node', str(ROOT / 'tests/readable-admin.cjs'), str(output / 'readable-admin-browser-fixture.json'), axe], check=False)
            (output / 'readable-admin-browser.json').write_text(result.stdout)
            (output / 'readable-admin-browser.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('Readable content browser checks failed')
            report['suites']['readable-browser'] = json.loads(result.stdout)
            command(php + ['tests/readable-admin.php', '/site'])
            command(['docker', 'exec', db, 'sh', '-c', back])
        print(f"{cell['id']}: seo", flush=True)
        result = command(php + ['tests/seo.php', '/site'], check=False)
        (output / 'seo.json').write_text(result.stdout)
        (output / 'seo.stderr.log').write_text(result.stderr)
        if result.returncode: raise RuntimeError(f'seo failed; see {output}')
        report['suites']['seo'] = json.loads(result.stdout)
        if (ROOT / 'tests/seo-http.py').exists():
            result = command(['python3', str(ROOT / 'tests/seo-http.py'), str(output / 'seo.json')], check=False)
            (output / 'seo-http.json').write_text(result.stdout)
            (output / 'seo-http.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('SEO HTTP checks failed')
            report['suites']['seo-http'] = json.loads(result.stdout)
            wp_version = tuple(int(re.match(r'\d+', part).group(0)) for part in cell['wordpress'].split('.'))
            yoast_version = '28.6' if wp_version >= (6, 9) else ('25.9' if wp_version >= (6, 7) else '17.9')
            rank_version = '1.0.279' if wp_version >= (6, 7) else '1.0.76.1'
            report['seo_plugins'] = {}
            for owner, slug, version in [('yoast', 'wordpress-seo', yoast_version), ('rankmath', 'seo-by-rank-math', rank_version)]:
                print(f"{cell['id']}: real {owner} {version}", flush=True)
                archive = cache / (slug + '.' + version + '.zip')
                if not archive.exists(): urllib.request.urlretrieve('https://downloads.wordpress.org/plugin/' + archive.name, archive)
                with zipfile.ZipFile(archive) as package:
                    for name in package.namelist():
                        if not name.startswith(slug + '/') or '..' in Path(name).parts: raise RuntimeError('Unexpected plugin archive member')
                    package.extractall(site / 'wp-content/plugins')
                report['seo_plugins'][owner] = {'version': version, 'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest()}
                command(php + ['tests/matrix/select-seo.php', '/site', owner])
                bootstrap = command(php + ['tests/matrix/diagnose.php', '/site', '--refresh'])
                (output / (owner + '-bootstrap.json')).write_text(bootstrap.stdout)
                result = command(['python3', str(ROOT / 'tests/seo-http.py'), str(output / 'seo.json'), owner], check=False)
                (output / (owner + '-http.json')).write_text(result.stdout)
                (output / (owner + '-http.stderr.log')).write_text(result.stderr)
                if result.returncode: raise RuntimeError(owner + ' HTTP checks failed')
                report['suites'][owner + '-http'] = json.loads(result.stdout)
            command(php + ['tests/matrix/select-seo.php', '/site', 'core'])
            command(php + ['tests/matrix/diagnose.php', '/site', '--refresh'])
            # Real ACF (free): the newest release needs WordPress 6.2.
            acf_version = '6.8.10' if wp_version >= (6, 2) else '6.0.7'
            print(f"{cell['id']}: real acf {acf_version}", flush=True)
            archive = cache / ('advanced-custom-fields.' + acf_version + '.zip')
            if not archive.exists(): urllib.request.urlretrieve('https://downloads.wordpress.org/plugin/' + archive.name, archive)
            with zipfile.ZipFile(archive) as package:
                for name in package.namelist():
                    if not name.startswith('advanced-custom-fields/') or '..' in Path(name).parts: raise RuntimeError('Unexpected plugin archive member')
                package.extractall(site / 'wp-content/plugins')
            report['acf'] = {'version': acf_version, 'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest()}
            command(php + ['tests/matrix/select-seo.php', '/site', 'acf'])
            result = command(php + ['tests/acf.php', '/site'], check=False)
            (output / 'acf.json').write_text(result.stdout)
            (output / 'acf.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('ACF checks failed')
            report['suites']['acf'] = json.loads(result.stdout)
            # Real WooCommerce, the newest release each WordPress version supports.
            wc_version = '11.1.2' if wp_version >= (7, 0) else '10.9.4' if wp_version >= (6, 9) else '9.9.7' if wp_version >= (6, 7) else '8.9.5' if wp_version >= (6, 4) else '6.9.5'
            print(f"{cell['id']}: real woocommerce {wc_version}", flush=True)
            archive = cache / ('woocommerce.' + wc_version + '.zip')
            if not archive.exists(): urllib.request.urlretrieve('https://downloads.wordpress.org/plugin/' + archive.name, archive)
            with zipfile.ZipFile(archive) as package:
                for name in package.namelist():
                    if not name.startswith('woocommerce/') or '..' in Path(name).parts: raise RuntimeError('Unexpected plugin archive member')
                package.extractall(site / 'wp-content/plugins')
            report['woocommerce'] = {'version': wc_version, 'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest()}
            command(php + ['tests/matrix/select-seo.php', '/site', 'woocommerce'])
            result = command(php + ['tests/woocommerce.php', '/site'], check=False)
            (output / 'woocommerce.json').write_text(result.stdout)
            (output / 'woocommerce.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('WooCommerce checks failed')
            report['suites']['woocommerce'] = json.loads(result.stdout)
            result = command(['python3', str(ROOT / 'tests/woocommerce-http.py'), str(output / 'woocommerce.json')], check=False)
            (output / 'woocommerce-http.json').write_text(result.stdout)
            (output / 'woocommerce-http.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('WooCommerce HTTP checks failed')
            report['suites']['woocommerce-http'] = json.loads(result.stdout)
            # Real Complianz; it needs WordPress 5.9.
            if wp_version >= (5, 9):
                cmplz_version = '7.5.10'
                print(f"{cell['id']}: real complianz {cmplz_version}", flush=True)
                archive = cache / ('complianz-gdpr.' + cmplz_version + '.zip')
                if not archive.exists(): urllib.request.urlretrieve('https://downloads.wordpress.org/plugin/' + archive.name, archive)
                with zipfile.ZipFile(archive) as package:
                    for name in package.namelist():
                        if not name.startswith('complianz-gdpr/') or '..' in Path(name).parts: raise RuntimeError('Unexpected plugin archive member')
                    package.extractall(site / 'wp-content/plugins')
                report['complianz'] = {'version': cmplz_version, 'archive_sha256': hashlib.sha256(archive.read_bytes()).hexdigest()}
                command(php + ['tests/matrix/select-seo.php', '/site', 'complianz'])
                result = command(php + ['tests/complianz.php', '/site'], check=False)
                (output / 'complianz.json').write_text(result.stdout)
                (output / 'complianz.stderr.log').write_text(result.stderr)
                if result.returncode: raise RuntimeError('Complianz checks failed')
                report['suites']['complianz'] = json.loads(result.stdout)
                result = command(['python3', str(ROOT / 'tests/complianz-http.py'), str(output / 'complianz.json')], check=False)
                (output / 'complianz-http.json').write_text(result.stdout)
                (output / 'complianz-http.stderr.log').write_text(result.stderr)
                if result.returncode: raise RuntimeError('Complianz HTTP checks failed')
                report['suites']['complianz-http'] = json.loads(result.stdout)
                if browser and cell.get('browser'):
                    result = command(['node', str(ROOT / 'tests/complianz-browser.cjs')], check=False)
                    (output / 'complianz-browser.json').write_text(result.stdout)
                    (output / 'complianz-browser.stderr.log').write_text(result.stderr)
                    if result.returncode: raise RuntimeError('Complianz browser checks failed')
                    report['suites']['complianz-browser'] = json.loads(result.stdout)
                command(php + ['tests/complianz.php', '/site', '--clean-up'])
            run_learndash(cell, site, php, wp_version, browser)
            command(php + ['tests/matrix/select-seo.php', '/site', 'core'])
        # The language in the query, with every kind of permalink.
        cases = []
        for number, structure in enumerate(('/%postname%/', '/%postname%', '', '/index.php/%postname%/')):
            print(f"{cell['id']}: query URLs {structure or 'plain'}", flush=True)
            fixture = output / f'query-urls-{number}.json'
            fixture.write_text(command(php + ['tests/query-urls.php', '/site', structure]).stdout)
            result = command(['python3', str(ROOT / 'tests/query-urls-http.py'), str(fixture)], check=False)
            (output / f'query-urls-http-{number}.json').write_text(result.stdout)
            (output / f'query-urls-http-{number}.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('Query URL checks failed')
            cases += json.loads(result.stdout)['cases']
        report['suites']['query-urls'] = {'passed': len(cases), 'total': len(cases), 'cases': cases}
        command(php + ['tests/query-urls.php', '/site', '--clean-up'])
        if browser and cell.get('browser'):
            # SEO fixtures deliberately change site options; recreate browser context.
            result = command(php + ['tests/wordpress.php', '/site', '--prepare-browser'])
            (output / 'wordpress.json').write_text(result.stdout)
            axe = os.environ.get('QTRAD_AXE_PATH', str(ROOT / 'tests/node_modules/axe-core/axe.min.js'))
            result = command(['node', str(ROOT / 'tests/browser.cjs'), str(output / 'wordpress.json'), axe], check=False)
            (output / 'browser.json').write_text(result.stdout)
            (output / 'browser.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('Browser checks failed')
            report['suites']['browser'] = json.loads(result.stdout)
            command(php + ['tests/wordpress.php', '/site', '--prepare-browser'])
            result = command(['node', str(ROOT / 'tests/editing.cjs')], check=False)
            (output / 'editing.json').write_text(result.stdout)
            (output / 'editing.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('Editing checks failed')
            report['suites']['editing'] = json.loads(result.stdout)
        if cell.get('browser'):
            command(['docker', 'rm', '-f', server])
            command(php + ['tests/matrix/network.php', '/site'])
            result = command(php + ['tests/multisite.php', '/site'], check=False)
            (output / 'multisite.json').write_text(result.stdout)
            (output / 'multisite.stderr.log').write_text(result.stderr)
            if result.returncode: raise RuntimeError('Multisite checks failed')
            report['suites']['multisite'] = json.loads(result.stdout)
        report['passed'] = True
    except Exception as error:
        report['error'] = str(error)
        print(f"{cell['id']}: FAIL: {error}", flush=True)
    finally:
        if 'php' in locals():
            diagnostic = command(php + ['tests/matrix/diagnose.php', '/site'], check=False)
            (output / 'diagnostic.json').write_text(diagnostic.stdout + diagnostic.stderr)
        for name in (server, db):
            log = command(['docker', 'logs', name], check=False)
            (output / (name.rsplit('-', 1)[1] + '.log')).write_text(log.stdout + log.stderr)
            command(['docker', 'rm', '-fv', name], check=False)
        command(['docker', 'network', 'rm', network], check=False)
        if (work / 'wordpress/debug.log').exists(): shutil.copy(work / 'wordpress/debug.log', output / 'wp-debug.log')
        command(['docker', 'run', '--rm', '-v', str(work) + ':/cleanup', '--entrypoint', 'sh', image, '-c', 'rm -rf /cleanup/*'], check=False)
        shutil.rmtree(work, ignore_errors=True)
        report['completed_utc'] = datetime.datetime.now(datetime.timezone.utc).isoformat()
        (output / 'report.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n')
    print(f"{cell['id']}: {'PASS' if report['passed'] else 'FAIL'}", flush=True)
    return report['passed']

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cell', choices=[c['id'] for c in CELLS])
    parser.add_argument('--browser', action='store_true')
    args = parser.parse_args()
    selected = [c for c in CELLS if not args.cell or c['id'] == args.cell]
    successes = [run_cell(c, args.browser) for c in selected]
    raise SystemExit(0 if all(successes) else 1)
