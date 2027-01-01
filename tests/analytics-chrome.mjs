// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent test isolated frames below browser automation interception
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createHash, X509Certificate} from 'node:crypto';
import {existsSync, readFileSync} from 'node:fs';
import {createServer} from 'node:https';
import {createServer as createProxy} from 'node:http';
import {createRequire} from 'node:module';
import {resolve} from 'node:path';
import {setTimeout as delay} from 'node:timers/promises';

const manifest = resolve(process.env.EE_BROWSER_MODULES, 'package.json');
const require = createRequire(manifest);
const bundled = existsSync(manifest) && JSON.parse(readFileSync(manifest, 'utf8')).name === 'playwright-core';
const {chromium} = require(bundled ? resolve(process.env.EE_BROWSER_MODULES) : 'playwright');
const source = readFileSync(new URL('../assets/js/ee-analytics-choice.js', import.meta.url));
const hosts = ['example.test', 'mc.yandex.ru', 'mc.yandex.com'];
const pem = execFileSync(process.env.EE_OPENSSL || 'openssl', [
    'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1', '-subj', '/CN=example.test',
    '-addext', 'subjectAltName=' + hosts.map(host => 'DNS:' + host).join(','), '-keyout', '-', '-out', '-',
], {stdio: ['ignore', 'pipe', 'ignore']});
const spki = new X509Certificate(pem).publicKey.export({type: 'spki', format: 'der'});
const fingerprint = createHash('sha256').update(spki).digest('base64');
const requests = [];
const frames = [];
const tag = `const queue = window.ym.a;
for (const [id, action, url] of queue) {
    if (action === 'hit') {
        const image = new Image();
        image.src = 'https://mc.yandex.com/watch/' + id + '?page-url=' + encodeURIComponent(url);
    }
}`;

// Terminate every allowed tunnel here. No DNS lookups, outbound sockets or upstream proxy.
const tls = createServer({cert: pem, key: pem}, (req, res) => {
    const host = req.headers.host;
    if (host === 'example.test') {
        if (req.url.startsWith('/session/frame')) {
            frames.push([req.method, req.url, req.headers['sec-fetch-dest'], req.headers.cookie, req.headers.referer]);
            return res.writeHead(200, {'Content-Type': 'text/html', 'Cache-Control': 'no-store'}).end(
                '<!doctype html><script>onmessage=e=>{if(e.source===parent)parent.postMessage(e.data,"*")}</script>');
        }
        if (req.url === '/choice.js') return res.writeHead(200, {'Content-Type': 'application/javascript'}).end(source);
        return res.writeHead(200, {'Content-Type': 'text/html'}).end(
            '<!doctype html><title>hiddenTitle</title><body>hiddenForm<script src="/choice.js"></script></body>');
    }
    requests.push({host, path: req.url, headers: req.headers});
    if (host === 'mc.yandex.ru' && req.url === '/metrika/tag.js') {
        return res.writeHead(200, {'Content-Type': 'application/javascript'}).end(tag);
    }
    res.writeHead(204).end();
});
const proxy = createProxy((req, res) => res.writeHead(403).end());
proxy.on('connect', (req, socket, head) => {
    if (!hosts.some(host => req.url === host + ':443')) return socket.destroy();
    socket.write('HTTP/1.1 200 Connection Established\r\n\r\n');
    if (head.length) socket.unshift(head);
    tls.emit('connection', socket);
});
await new Promise(resolve => proxy.listen(0, '127.0.0.1', resolve));
let browser;
try {
    browser = await chromium.launch({
        executablePath: process.env.EE_BROWSER_EXECUTABLE,
        args: [
            '--disable-background-networking', '--host-resolver-rules=MAP * ~NOTFOUND,EXCLUDE 127.0.0.1',
            '--proxy-server=http://127.0.0.1:' + proxy.address().port,
            '--ignore-certificate-errors-spki-list=' + fingerprint,
        ],
    });
    console.log('Chrome ' + browser.version() + ', synthetic HTTPS only');
    const page = await browser.newPage();
    await page.goto('https://example.test/?q=hiddenQuery#hiddenHash', {referer: 'https://example.test/hiddenRef'});
    await page.evaluate(async () => {
        window.api = EEAnalyticsChoice.configure({
            enabled: true, counterId: 123456, revision: 'v1', scope: 'public', ttlDays: 30, routes: {'/': '/home'},
        });
        await api.ready;
    });
    assert.equal(requests.length, 0);
    assert.equal(await page.evaluate(() => window.api.grant()), true);
    for (let n = 0; n < 100 && requests.length < 2; n++) await delay(50);
    assert.deepEqual(requests.map(r => [r.host, r.path]), [
        ['mc.yandex.ru', '/metrika/tag.js'],
        ['mc.yandex.com', '/watch/123456?page-url=https%3A%2F%2Fexample.test%2Fhome'],
    ]);
    for (const {headers} of requests) {
        assert.ok(!headers.referer && !headers.cookie && !/hidden/i.test(JSON.stringify(headers)));
    }
    assert.equal(await page.evaluate(() => window.api.revoke()), true);
    await page.evaluate(() => window.api.refresh());
    await delay(300);
    assert.equal(requests.length, 2);
    console.log('PASS: isolated frame loaded tag and one sanitized view, stopped after withdrawal');
    const site = await browser.newPage();
    await site.context().addCookies([{
        url: 'https://example.test/', name: 'consent', value: 'synthetic', httpOnly: true, secure: true, sameSite: 'Lax',
    }]);
    await site.goto('https://example.test/?q=hiddenQuery#hiddenHash');
    await site.evaluate(async () => {
        let saved = null;
        window.views = [];
        window.addEventListener('message', e => {
            if (e.source === document.querySelector('iframe')?.contentWindow && e.origin === 'null') views.push(e.data);
        });
        window.api = EEAnalyticsChoice.configure({
            enabled: true, counterId: 123456, revision: 'v1', scope: 'public', ttlDays: 30,
            routes: {'/': '/home', '/news': '/articles'},
            frame: {version: 1, path: '/session/frame', messageType: 'example-view'},
        }, {read: () => saved, write: async value => { saved = value; return true; }});
        await api.ready;
    });
    assert.equal(frames.length, 0);
    await site.evaluate(() => api.grant());
    await site.waitForFunction(() => views.length === 1);
    await site.evaluate(async () => {
        await api.revalidate();
        history.replaceState(null, '', '/news?user=hidden#hiddenHash');
        api.refresh();
    });
    await site.waitForFunction(() => views.length === 2);
    assert.deepEqual(await site.evaluate(() => views), [
        {type: 'example-view', page: '/home'}, {type: 'example-view', page: '/articles'},
    ]);
    assert.deepEqual(frames, Array(2).fill(['GET', '/session/frame', 'iframe', 'consent=synthetic', undefined]));
    assert.equal(await site.evaluate(() => {
        api.veto();
        api.refresh();
        return document.querySelector('iframe') === null;
    }), true);
    assert.equal(requests.length, 2);
    console.log('PASS: same-origin cookie, iframe destination, exact GET, public aliases and synchronous veto');
} finally {
    await browser?.close();
    proxy.close();
}
