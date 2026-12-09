"""Exercise the repository .htaccess in isolated Apache HTTP/TLS vhosts; no app code runs."""
from pathlib import Path
import http.client
import socket
import ssl
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[2]

def free_port():
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        return sock.getsockname()[1]

with tempfile.TemporaryDirectory(prefix='ildra-canonical-') as temporary:
    base = Path(temporary)
    web = base / 'www'
    web.mkdir()
    (web / '.htaccess').write_text((ROOT / '.htaccess').read_text())
    for file in ['account', 'site.php', 'page.php', 'stripe_misc_webhook.php', 'email_ses_webhook.php']:
        (web / file).write_text('INERT_CANONICAL_FIXTURE')
    (web / 'scripts').mkdir()
    (web / 'scripts' / 'canary.php').write_text('DENY_CANARY')
    key, certificate = base / 'key.pem', base / 'certificate.pem'
    subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                    '-subj', '/CN=localhost', '-keyout', str(key), '-out', str(certificate)],
                   check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    http_port, https_port, proxy_port = free_port(), free_port(), free_port()
    config = base / 'httpd.conf'
    config.write_text(f'''ServerRoot "{base}"
PidFile "{base}/httpd.pid"
Listen 127.0.0.1:{http_port}
Listen 127.0.0.1:{https_port}
Listen 127.0.0.1:{proxy_port}
ServerName localhost
LoadModule mpm_event_module /usr/lib/apache2/modules/mod_mpm_event.so
LoadModule authz_core_module /usr/lib/apache2/modules/mod_authz_core.so
LoadModule rewrite_module /usr/lib/apache2/modules/mod_rewrite.so
LoadModule dir_module /usr/lib/apache2/modules/mod_dir.so
LoadModule socache_shmcb_module /usr/lib/apache2/modules/mod_socache_shmcb.so
LoadModule setenvif_module /usr/lib/apache2/modules/mod_setenvif.so
LoadModule ssl_module /usr/lib/apache2/modules/mod_ssl.so
ErrorLog "{base}/error.log"
DocumentRoot "{web}"
<Directory "{web}">
AllowOverride All
Options FollowSymLinks
Require all granted
</Directory>
<VirtualHost 127.0.0.1:{http_port}>
ServerName enduranceridingireland.com
</VirtualHost>
<VirtualHost 127.0.0.1:{https_port}>
ServerName enduranceridingireland.com
SSLEngine on
SSLCertificateFile "{certificate}"
SSLCertificateKeyFile "{key}"
</VirtualHost>
<VirtualHost 127.0.0.1:{proxy_port}>
ServerName enduranceridingireland.com
# This fixture vhost represents a trusted upstream TLS terminator.
SetEnvIf Request_URI ".*" HTTPS=on
</VirtualHost>
''')
    subprocess.run(['/usr/sbin/apache2', '-t', '-f', str(config)], check=True, capture_output=True)
    server = subprocess.Popen(['/usr/sbin/apache2', '-X', '-f', str(config)], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    def request(host, path='/account', secure=False, method='GET', extra=None):
        connection = http.client.HTTPSConnection('127.0.0.1', https_port, context=ssl._create_unverified_context(), timeout=4) if secure else http.client.HTTPConnection('127.0.0.1', http_port, timeout=4)
        headers = {'Host': host, **(extra or {})}
        connection.request(method, path, body=b'fixture=1' if method == 'POST' else None, headers=headers)
        response = connection.getresponse()
        result = response.status, response.getheader('Location'), response.read()
        connection.close()
        return result
    try:
        for _ in range(60):
            try:
                if request('dev-ildra.witecanvas.com')[0] == 200:
                    break
            except OSError:
                time.sleep(.05)
        else:
            raise AssertionError('Apache fixture failed: ' + (base / 'error.log').read_text())
        paths = ['/', '/account', '/account?auth=reset', '/account?auth=reset-sent',
                 '/account?reset=a%2Bb%26c&next=%2Ffoo%3Fx%3D1', '/account?auth=register',
                 '/path%20with%20spaces?x=%23hash&y=two+words', '/path%25percent?x=%2520', '/stripe_misc_webhook.php?x=1', '/email_ses_webhook.php?x=1']
        for path in paths:
            for host, secure in [('enduranceridingireland.com', False), ('www.enduranceridingireland.com', False), ('www.enduranceridingireland.com', True), ('WWW.ENDURANCERIDINGIRELAND.COM:443', True)]:
                for method in ['GET', 'HEAD', 'POST']:
                    status, location, _ = request(host, path, secure, method)
                    assert (status, location) == (308, 'https://enduranceridingireland.com' + path), (host, path, method, status, location)
        for path in paths[:6] + ['/stripe_misc_webhook.php', '/email_ses_webhook.php']:
            for method in ['GET', 'HEAD', 'POST']:
                status, location, _ = request('enduranceridingireland.com', path, True, method)
                assert location is None and status not in [301,302,303,307,308], (path, method, status, location)
        for host in ['dev-ildra.witecanvas.com:28085', 'dev-ildra.witecanvas.com:28086', 'ildra.witecanvas.com', 'old-ildra.witecanvas.com', 'enduranceridingireland.com.evil.invalid']:
            for secure in [False, True]:
                assert request(host, '/account?auth=reset&token=fixture', secure)[:2] == (200, None), host
        assert request('enduranceridingireland.com', '/path%3Fquery%23fragment?x=1')[0] == 403, 'Apache encoded-question-mark protection changed'
        assert request('enduranceridingireland.com', extra={'X-Forwarded-Proto':'https'})[0] == 308, 'Untrusted header bypassed HTTPS redirect'
        assert request('enduranceridingireland.com', secure=True, extra={'X-Forwarded-Proto':'http'})[:2] == (200, None), 'TLS request looped'
        proxy = http.client.HTTPConnection('127.0.0.1', proxy_port, timeout=4)
        proxy.request('GET', '/account', headers={'Host':'enduranceridingireland.com'})
        response = proxy.getresponse()
        assert response.status == 200 and response.getheader('Location') is None, 'Trusted TLS environment looped'
        response.read(); proxy.close()
        for secure in [False, True]:
            assert request('enduranceridingireland.com', '/scripts/canary.php', secure)[0] == 403, 'Scripts deny changed'
        print('Canonical redirects passed: actual Apache HTTP/TLS, production HTTPS/non-www, paths/query escaping, GET/HEAD/POST, login/recovery, direct webhooks, development ports, spoofed forwarded headers and scripts denial. Inert fixtures only.')
    finally:
        server.terminate()
        try:
            server.wait(timeout=5)
        except subprocess.TimeoutExpired:
            server.kill()
            server.wait()
