// @ee-align 257 | @ee-flow 11>3>8 | @ee-intent verify consent, isolation and revocation without contacting a provider
import assert from 'node:assert/strict';
import {existsSync} from 'node:fs';
import {readFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import {resolve} from 'node:path';
import {after, test} from 'node:test';
import {setTimeout as delay} from 'node:timers/promises';

const modules = process.env.EE_BROWSER_MODULES;
const manifest = modules && resolve(modules, 'package.json');
const require = createRequire(manifest || import.meta.url);
const bundled = manifest && existsSync(manifest) && JSON.parse(await readFile(manifest, 'utf8')).name === 'playwright-core';
const {chromium} = require(bundled ? resolve(modules) : 'playwright');
const source = await readFile(new URL('../assets/js/ee-analytics-choice.js', import.meta.url), 'utf8');
const browser = await chromium.launch({
    executablePath: process.env.EE_BROWSER_EXECUTABLE || undefined,
    args: ['--disable-background-networking', '--host-resolver-rules=MAP * ~NOTFOUND'],
});
after(() => browser.close());

const origin = 'https://example.test';
const asset = origin + '/assets/js/ee-analytics-choice.js';
const tag = 'https://mc.yandex.ru/metrika/tag.js';
const params = '?search=hiddenQuery&user=hiddenUser#hiddenHash';
const config = {
    enabled: true, counterId: 123456, revision: 'rev1', scope: 'public', ttlDays: 30,
    routes: {'/': '/home', '/about': '/about'}, goals: ['contact'],
};

const serverConfig = {
    ...config, goals: [], frame: {version: 1, path: '/test/frame', messageType: 'example-view'},
};
const frameUrl = origin + serverConfig.frame.path;

function serverFrame() {
    window.addEventListener('message', event => {
        let isolated = false;
        try { void parent.document; } catch (error) { isolated = error.name === 'SecurityError'; }
        console.log('ee-frame:' + JSON.stringify({
            data: event.data, sender: event.origin, fromParent: event.source === parent,
            isolated, origin: self.origin, referrer: document.referrer, href: location.href,
            ready: document.readyState,
        }));
    });
}

// Drain the queue as a delayed tag would, including Arguments objects.
function mockTag(watch) {
    let serviceWorker;
    try { serviceWorker = typeof navigator.serviceWorker; }
    catch (error) { serviceWorker = error.name; }
    console.log('ee-env:' + JSON.stringify({
        referrer: document.referrer, base: document.baseURI, title: document.title, href: location.href, serviceWorker,
    }));
    const queued = Array.from(window.ym?.a || []);
    window.ym = (...args) => {
        console.log('ee-ym:' + JSON.stringify(args));
        if (!watch || args[1] !== 'hit') return;
        // Exercise both CSP directives using the URL supplied by the actual hit.
        for (const host of ['mc.yandex.ru', 'mc.yandex.com']) {
            const url = 'https://' + host + '/watch/' + args[0] + '?page-url=' + encodeURIComponent(args[2]);
            fetch(url, {mode: 'no-cors'});
            const pixel = new Image();
            pixel.src = url;
        }
    };
    for (const args of queued) window.ym(...args);
}

function documentHtml(auto, legacy) {
    const settings = auto ? ' data-ee-analytics-config="' + JSON.stringify(config).replaceAll('"', '&quot;') + '"' : '';
    return '<!doctype html><title>hiddenTitle</title><body>'
        + '<main><form><input value="hiddenForm"></form><a href="mailto:hiddenContact@example.test">Contact</a>'
        + '<button data-ee-analytics-action="grant">Allow</button>'
        + '<button data-ee-analytics-action="deny">Decline</button>'
        + '<button data-ee-analytics-action="revoke">Withdraw</button></main>'
        + (legacy ? '' : '<script defer src="' + asset + '"' + settings + '></script>') + '</body>';
}

function choice(overrides = {}) {
    const now = Date.now();
    return {
        purpose: 'analytics', provider: 'yandex-metrica', counterId: config.counterId,
        scope: config.scope, revision: config.revision, decision: 'granted',
        decidedAt: now - 1000, expiresAt: now + 60000, ...overrides,
    };
}

async function until(check, description) {
    const end = Date.now() + 5000;
    while (!await check()) {
        assert.ok(Date.now() < end, description);
        await delay(20);
    }
}

// Page routes fulfill fixtures. The context aborts every other request, including popups.
function scenario(name, run) {
    test(name, {timeout: 30000}, async () => {
        // Playwright's serviceWorkers: 'block' touches navigator.serviceWorker in the opaque frame.
        // Keep Chromium offline and prohibit workers by CSP without injecting into that frame.
        const context = await browser.newContext({offline: true});
        const errors = [];
        function block(route) {
            errors.push('Unexpected request: ' + route.request().url());
            return route.abort();
        }
        await context.route('**/*', block);
        await context.routeWebSocket('**/*', socket => {
            errors.push('Unexpected WebSocket: ' + socket.url());
            return socket.close();
        });
        async function open({
            path = '/', suffix = params, referer = origin + '/hiddenReferrer',
            auto = false, before, holdTag, watch = false, server = false, legacy = false,
        } = {}) {
            const page = await context.newPage();
            page.setDefaultTimeout(5000);
            const calls = [];
            const tags = [];
            const watches = [];
            const environments = [];
            const frames = [];
            const messages = [];
            if (server) {
                await context.addCookies([{
                    name: 'synthetic', value: 'server-session', url: origin, secure: true, httpOnly: true,
                }]);
            }
            page.on('pageerror', error => errors.push(error.message));
            page.on('dialog', dialog => {
                errors.push('Unexpected dialog');
                return dialog.dismiss();
            });
            page.on('console', message => {
                if (message.text().startsWith('ee-ym:')) calls.push(JSON.parse(message.text().slice(6)));
                if (message.text().startsWith('ee-env:')) environments.push(JSON.parse(message.text().slice(7)));
                if (message.text().startsWith('ee-frame:')) messages.push(JSON.parse(message.text().slice(9)));
            });
            await page.route('**/*', async route => {
                const request = route.request();
                const url = new URL(request.url());
                if (request.method() !== 'GET') return block(route);
                if (server && request.url() === frameUrl && request.isNavigationRequest()
                    && request.frame() !== page.mainFrame()) {
                    const headers = await request.allHeaders();
                    // An intercepted Chromium request may precede Fetch Metadata header generation.
                    if ('sec-fetch-dest' in headers && headers['sec-fetch-dest'] !== 'iframe') {
                        errors.push('Wrong frame destination');
                    }
                    frames.push({
                        url: request.url(), resource: request.resourceType(), child: request.frame().parentFrame() === page.mainFrame(),
                        cookie: headers.cookie, referer: headers.referer,
                    });
                    return route.fulfill({
                        contentType: 'text/html',
                        headers: {'Content-Security-Policy': "default-src 'none'; script-src 'nonce-c3ludGhldGlj'; frame-ancestors 'self'"},
                        body: '<!doctype html><script nonce="c3ludGhldGlj">(' + serverFrame + ')()</script>',
                    });
                }
                if (url.origin === origin && request.isNavigationRequest() && request.frame() === page.mainFrame()) {
                    return route.fulfill({
                        contentType: 'text/html', body: documentHtml(auto, legacy),
                        headers: {'Content-Security-Policy': server
                            ? "worker-src 'none'; frame-src 'self'; script-src 'self'" : "worker-src 'none'"},
                    });
                }
                if (request.url() === asset) {
                    return route.fulfill({contentType: 'application/javascript', body: source});
                }
                const isWatch = watch && ['fetch', 'image'].includes(request.resourceType())
                    && ['https://mc.yandex.ru', 'https://mc.yandex.com'].includes(url.origin)
                    && url.pathname === '/watch/' + config.counterId;
                if (!isWatch && (request.url() !== tag || request.resourceType() !== 'script')) return block(route);
                if (request.frame() === page.mainFrame()) errors.push('Provider request in main frame');
                const headers = await request.allHeaders();
                if (headers.referer || headers.cookie || /hidden/i.test(JSON.stringify(headers) + request.url())) {
                    errors.push('Sensitive provider request');
                }
                if (isWatch) {
                    watches.push(request.resourceType() + ' ' + request.url());
                    return route.fulfill({
                        contentType: 'image/gif',
                        body: Buffer.from('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==', 'base64'),
                    });
                }
                tags.push(request.url());
                if (holdTag) await holdTag;
                await route.fulfill({contentType: 'application/javascript', body: '(' + mockTag + ')(' + watch + ')'});
            });
            if (before) await page.addInitScript(before);
            await page.goto(origin + path + suffix, {referer});
            assert.equal(await page.evaluate(() => window.EEAnalyticsChoice?.version), legacy ? undefined : '6.3.1');
            return {
                page, calls, tags, watches, frames, messages,
                async start(options = config) {
                    await page.evaluate(async options => {
                        window.api = window.EEAnalyticsChoice.configure(options, window.adapter);
                        await window.api.ready;
                    }, options);
                },
                state: () => page.evaluate(() => window.api.get()),
                async stopped(previousTags = 0, previousCalls = 0) {
                    await page.waitForFunction(() => !document.querySelector('iframe'));
                    assert.equal(await page.locator('noscript, img, iframe, script[src*="mc.yandex"]').count(), 0);
                    assert.equal(tags.length, previousTags);
                    assert.equal(calls.length, previousCalls);
                },
                async serverViewed(count = 1) {
                    await until(() => messages.length >= count, 'Missing alias for server frame');
                    assert.equal(messages.length, count);
                    assert.equal(frames.length, count);
                    assert.deepEqual(frames.at(-1), {
                        url: frameUrl, resource: 'document', child: true, cookie: 'synthetic=server-session', referer: undefined,
                    });
                    assert.equal(await page.evaluate(url => performance.getEntriesByName(url).at(-1)?.initiatorType, frameUrl), 'iframe');
                    assert.deepEqual(messages.at(-1), {
                        data: {type: 'example-view', page: '/home'}, sender: origin, fromParent: true,
                        isolated: true, origin: 'null', referrer: '', href: frameUrl, ready: 'complete',
                    });
                    const iframe = page.locator('iframe');
                    assert.equal(await iframe.getAttribute('sandbox'), 'allow-scripts');
                    assert.equal(await iframe.getAttribute('referrerpolicy'), 'no-referrer');
                    assert.equal(await iframe.getAttribute('credentialless'), null);
                    assert.equal(await iframe.getAttribute('srcdoc'), null);
                    assert.equal(tags.length, 0);
                },
                async viewed() {
                    await until(() => calls.some(call => call[1] === 'hit'), 'No synthetic hit');
                    assert.equal(tags.length, 1);
                    assert.deepEqual(calls.map(call => call[1]), ['init', 'hit']);
                    const frame = page.locator('iframe');
                    assert.equal(await frame.getAttribute('sandbox'), 'allow-scripts');
                    assert.equal(await frame.getAttribute('credentialless'), '');
                    assert.equal(await frame.getAttribute('referrerpolicy'), 'no-referrer');
                    const [id, , options] = calls[0];
                    assert.equal(id, config.counterId);
                    const url = origin + config.routes[new URL(page.url()).pathname];
                    assert.deepEqual(environments, [{
                        referrer: '', base: url, title: '', href: 'about:srcdoc', serviceWorker: 'SecurityError',
                    }]);
                    for (const [key, value] of Object.entries({
                        url, referrer: '', sendTitle: false, defer: true, clickmap: false,
                        trackLinks: false, trackHash: false, accurateTrackBounce: false,
                        webvisor: false, ecommerce: false, disableYtm: true, trackForms: false,
                    })) assert.equal(options[key], value, key);
                    assert.deepEqual(calls[1], [id, 'hit', url, {title: '', referer: ''}]);
                    assert.doesNotMatch(JSON.stringify(calls), /hidden|[?#]/i);
                },
            };
        }
        try {
            await run(open);
            assert.deepEqual(errors, []);
        } finally {
            await context.close();
        }
    });
}

scenario('No implicit consent, automatic UI or resource on an unconfigured page', async open => {
    const tab = await open({before: () => {
        localStorage.setItem('product', 'granted');
        localStorage.setItem('terms', 'accepted');
    }});
    const {page} = tab;
    const initial = await page.locator('body *').allTextContents();
    assert.equal(await page.locator('body > :not(script)').count(), 1);
    await tab.stopped();
    await tab.start();
    assert.equal(await tab.state(), 'unknown');
    await page.evaluate(() => window.api.goal('contact'));
    assert.deepEqual(await page.locator('body *').allTextContents(), initial);
    await tab.stopped();
});

scenario('Keyboard choice, persisted refusal and withdrawal in the existing interface', async open => {
    const tab = await open({auto: true});
    const {page} = tab;
    await page.getByText('Decline').press('Enter');
    await tab.start();
    await until(async () => await tab.state() === 'denied', 'Refusal was not recorded');
    await page.reload();
    await tab.start();
    assert.equal(await tab.state(), 'denied');
    await tab.stopped();
    await page.getByText('Allow').press('Space');
    await tab.viewed();
    await page.getByText('Withdraw').press('Enter');
    await until(async () => await tab.state() === 'revoked', 'Choice was not withdrawn');
    await tab.stopped(1, 2);
    assert.equal(await page.locator('button').count(), 3);
});

scenario('Sandbox CSP permits sanitized fetch and pixel requests on both watch hosts only after grant', async open => {
    const tab = await open({watch: true});
    await tab.start();
    await tab.stopped();
    assert.deepEqual(tab.watches, []);
    await tab.page.evaluate(() => window.api.grant());
    await tab.viewed();
    const expected = ['mc.yandex.com', 'mc.yandex.ru'].flatMap(host => {
        const url = 'https://' + host + '/watch/123456?page-url=' + encodeURIComponent(origin + '/home');
        return ['fetch ' + url, 'image ' + url];
    }).sort();
    await until(() => tab.watches.length >= expected.length, 'Missing fetch or pixel request on a watch host');
    assert.deepEqual(tab.watches.toSorted(), expected);
    await tab.page.evaluate(async () => {
        await window.api.revoke();
        await window.api.refresh();
        await window.api.goal('contact');
    });
    await tab.stopped(1, 2);
    await tab.page.reload();
    await tab.start();
    assert.equal(await tab.state(), 'revoked');
    await tab.stopped(1, 2);
    assert.deepEqual(tab.watches.toSorted(), expected);
});

scenario('One initialization, one sanitized view, allowed goal and change notifications', async open => {
    const tab = await open();
    const {page} = tab;
    await tab.start();
    await page.evaluate(async () => {
        window.changes = [];
        window.api.subscribe(state => window.changes.push(state));
        await window.api.grant();
    });
    await tab.viewed();
    await page.addScriptTag({url: asset});
    assert.ok(await page.evaluate(options => window.api === window.EEAnalyticsChoice.configure(options), config));
    await page.evaluate(async () => {
        history.replaceState(null, '', '/?other=hiddenOther#hiddenOther');
        await window.api.refresh();
        await window.api.goal('hiddenGoal');
        await window.api.goal('contact');
    });
    await until(() => tab.calls.length >= 3, 'Missing allowed goal');
    assert.deepEqual(tab.calls.slice(2), [[config.counterId, 'reachGoal', 'contact']]);
    await page.evaluate(async () => {
        await window.api.revoke();
        await window.api.goal('contact');
        await window.api.refresh();
    });
    assert.deepEqual(await page.evaluate(() => window.changes.filter(x => x !== 'unknown')), ['granted', 'revoked']);
    await tab.stopped(1, 3);
});

scenario('Only allowlisted SPA routes may activate the sandbox', async open => {
    const tab = await open({path: '/private'});
    await tab.start();
    await tab.page.evaluate(() => window.api.grant());
    await tab.stopped();
    const navigate = path => tab.page.evaluate(path => {
        history.pushState(null, '', path);
        return window.api.refresh();
    }, path + params);
    await navigate('/about');
    await tab.viewed();
    await navigate('/about/private');
    await tab.page.evaluate(() => window.api.goal('contact'));
    await tab.stopped(1, 2);
});

scenario('Strict navigation blocks a query, hash or referrer on startup and refresh', async open => {
    const strict = {...config, strictNavigation: true};
    for (const suffix of ['?hiddenQuery', '#hiddenHash']) {
        const clean = await open({suffix: '', referer: ''});
        assert.equal(await clean.page.evaluate(() => document.referrer), '');
        await clean.start(strict);
        await clean.page.evaluate(() => window.api.grant());
        await clean.viewed();
        await clean.page.evaluate(suffix => {
            history.pushState(null, '', '/' + suffix);
            window.api.refresh();
        }, suffix);
        await clean.stopped(1, 2);

        const dirty = await open({suffix, referer: ''});
        await dirty.start(strict);
        assert.equal(await dirty.state(), 'granted');
        await dirty.stopped();
    }
    const referred = await open({suffix: ''});
    assert.equal(referred.page.url(), origin + '/');
    assert.equal(await referred.page.evaluate(() => document.referrer), origin + '/hiddenReferrer');
    await referred.start(strict);
    assert.equal(await referred.state(), 'granted');
    await referred.page.evaluate(() => window.api.refresh());
    await referred.stopped();
});

scenario('BFCache restore stays stopped while the adapter rechecks a withdrawn grant', async open => {
    const tab = await open();
    const {page} = tab;
    await page.evaluate(record => {
        let reads = 0;
        window.adapter = {
            read: () => ++reads === 1 ? record : new Promise(resolve => {
                window.finishRead = () => resolve({...record, decision: 'revoked'});
            }),
            write: async () => true,
        };
    }, choice());
    await tab.start();
    await tab.viewed();
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', {persisted: true})));
    await tab.stopped(1, 2);
    await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true})));
    await page.waitForFunction(() => Boolean(window.finishRead));
    assert.equal(await page.evaluate(() => {
        document.dispatchEvent(new Event('visibilitychange'));
        window.api.refresh();
        return window.api.goal('contact');
    }), false);
    assert.equal(await tab.state(), 'unknown');
    await tab.stopped(1, 2);
    await page.evaluate(async () => {
        window.finishRead();
        await window.api.ready;
    });
    assert.equal(await tab.state(), 'revoked');
    await tab.stopped(1, 2);
});

async function fixedRecord(tab, record) {
    await tab.page.evaluate(record => {
        window.writes = [];
        window.adapter = {
            read: () => record,
            write: async value => {
                window.writes.push(value);
                return false;
            },
        };
    }, record);
    await tab.start();
}

scenario('Only matching, unexpired choices migrate without a new prompt or write', async open => {
    const tab = await open();
    for (const mismatch of [
        {purpose: 'product'}, {provider: 'other'}, {revision: 'rev0'},
        {scope: 'other'}, {counterId: 654321}, {expiresAt: Date.now() - 500},
    ]) {
        await fixedRecord(tab, choice(mismatch));
        assert.equal(await tab.state(), 'unknown', JSON.stringify(mismatch));
        assert.deepEqual(await tab.page.evaluate(() => window.writes), []);
        await tab.stopped();
        await tab.page.reload();
    }
    await fixedRecord(tab, choice());
    assert.equal(await tab.state(), 'granted');
    assert.deepEqual(await tab.page.evaluate(() => window.writes), []);
    await tab.viewed();
});

for (const decision of ['denied', 'revoked']) {
    scenario('Adapter preserves ' + decision + ' when grant cannot be recorded', async open => {
        const tab = await open();
        await fixedRecord(tab, choice({decision}));
        assert.equal(await tab.state(), decision);
        await tab.page.evaluate(() => window.api.grant());
        assert.ok([decision, 'unknown'].includes(await tab.state()));
        assert.deepEqual(await tab.page.evaluate(() => window.writes.map(value => value.decision)), ['granted']);
        await tab.stopped();
    });
}

scenario('Active authorization expires even without navigation', async open => {
    const tab = await open();
    await fixedRecord(tab, choice({expiresAt: Date.now() + 1800}));
    await tab.viewed();
    await tab.stopped(1, 2);
    assert.equal(await tab.state(), 'unknown');
    assert.equal(await tab.page.evaluate(() => window.api.goal('contact')), false);
});

scenario('Only an explicit server confirmation can start a new grant', async open => {
    const tab = await open();
    await tab.page.evaluate(() => {
        let saved = null;
        window.adapter = {
            read: () => saved,
            write: value => new Promise(resolve => {
                window.confirm = () => {
                    saved = {...value};
                    resolve(value.decision === 'granted');
                };
            }),
        };
    });
    await tab.start();
    await tab.page.evaluate(() => { window.pending = window.api.grant(); });
    await tab.stopped();
    assert.equal(await tab.page.evaluate(() => { window.confirm(); return window.pending; }), true);
    await tab.viewed();
    await tab.page.reload();
    await tab.start();
    await tab.stopped(1, 2);
});

async function startServer(tab, record, settings = serverConfig) {
    await tab.page.evaluate(record => {
        window.saved = record;
        window.reads = 0;
        window.writes = [];
        window.adapter = {
            read() {
                ++window.reads;
                return window.saved;
            },
            async write(value) {
                window.writes.push(value);
                window.saved = value;
                return true;
            },
        };
    }, record);
    await tab.start(settings);
}

scenario('Server frame waits for the current read, sends only the alias and revalidates in place', async open => {
    const tab = await open({server: true});
    const {page} = tab;
    await startServer(tab, null);
    await page.evaluate(() => {
        window.adapter.read = () => new Promise(resolve => { window.completeRead = resolve; });
        window.pending = window.api.revalidate();
    });
    await page.waitForFunction(() => Boolean(window.completeRead));
    await tab.stopped();
    assert.deepEqual(tab.frames, []);
    await page.evaluate(async record => {
        window.completeRead(record);
        await window.pending;
        window.saved = record;
        window.adapter.read = () => { ++window.reads; return window.saved; };
    }, choice());
    await tab.serverViewed();
    await page.evaluate(async () => {
        window.originalFrame = document.querySelector('iframe');
        await window.api.revalidate();
        window.api.refresh();
    });
    assert.ok(await page.evaluate(() => window.originalFrame === document.querySelector('iframe')));
    await tab.serverViewed();
    await page.evaluate(async () => {
        window.saved = {...window.saved, decision: 'denied'};
        await window.api.revalidate();
    });
    assert.equal(await tab.state(), 'denied');
    assert.deepEqual(await page.evaluate(() => [window.reads, window.writes]), [3, []]);
    assert.equal(tab.frames.length, 1);
    assert.equal(tab.messages.length, 1);
    await tab.stopped();
});

scenario('A confirmed write waits for a valid server record and respects its original expiry', async open => {
    const tab = await open({server: true});
    const {page} = tab;
    await startServer(tab, null);
    await page.evaluate(() => {
        window.adapter.read = () => new Promise(resolve => { window.completeRead = resolve; });
        window.pending = window.api.grant();
    });
    await page.waitForFunction(() => Boolean(window.completeRead));
    assert.deepEqual(await page.evaluate(() => window.writes.map(value => value.decision)), ['granted']);
    await tab.stopped();
    assert.deepEqual(tab.frames, []);
    assert.ok(await page.evaluate(() => {
        window.completeRead({...window.saved, expiresAt: Date.now() + 2000});
        return window.pending;
    }));
    await tab.serverViewed();
    await tab.stopped();
    assert.equal(await tab.state(), 'unknown');
    assert.equal(tab.frames.length, 1);
});

scenario('A successful write with an invalid read-back cannot authorize either provider mode', async open => {
    for (const settings of [config, serverConfig]) {
        const tab = await open({server: Boolean(settings.frame)});
        await startServer(tab, null, settings);
        for (const record of [null, choice({revision: 'rev0'}), choice({expiresAt: Date.now() - 1})]) {
            assert.equal(await tab.page.evaluate(record => {
                window.adapter.read = () => record;
                return window.api.grant();
            }, record), false);
            assert.equal(await tab.state(), 'unknown');
            await tab.stopped();
            assert.deepEqual(tab.frames, []);
        }
        assert.equal(await tab.page.evaluate(() => window.writes.length), 3);
    }
});

scenario('A pending grant read cannot override an immediate veto', async open => {
    const tab = await open({server: true});
    const {page} = tab;
    await startServer(tab, null);
    await page.evaluate(() => {
        window.adapter.read = () => new Promise(resolve => { window.completeRead = resolve; });
        window.pending = window.api.grant();
    });
    await page.waitForFunction(() => Boolean(window.completeRead));
    assert.equal(await page.evaluate(() => {
        window.api.veto('revoked');
        window.completeRead(window.saved);
        return window.pending;
    }), false);
    assert.equal(await tab.state(), 'revoked');
    assert.deepEqual(await page.evaluate(() => window.writes.map(value => value.decision)), ['granted']);
    await tab.stopped();
    assert.deepEqual(tab.frames, []);
});

for (const decision of ['denied', 'revoked']) {
    scenario('An existing ' + decision + ' signal vetoes synchronously without a server write', async open => {
        const tab = await open({server: true});
        const {page} = tab;
        const stale = choice();
        await startServer(tab, stale);
        await tab.serverViewed();
        assert.deepEqual(await page.evaluate(decision => {
            window.addEventListener('example:choice', event => window.api.veto(event.detail));
            window.dispatchEvent(new CustomEvent('example:choice', {detail: decision}));
            return [window.api.get(), document.querySelector('iframe') === null, window.writes.length];
        }, decision), [decision, true, 0]);
        await page.evaluate(() => window.api.revalidate());
        assert.equal(await tab.state(), decision);
        assert.deepEqual(await page.evaluate(() => window.writes), []);
        await page.reload();
        await startServer(tab, stale);
        assert.equal(await tab.state(), decision);
        await tab.stopped();
        assert.equal(tab.frames.length, 1);
        assert.ok(await page.evaluate(() => window.api.grant()));
        await tab.serverViewed(2);
        assert.deepEqual(await page.evaluate(() => window.writes.map(value => value.decision)), ['granted']);
    });
}

scenario('A legacy tab can veto a live frame by BroadcastChannel before a stale server reply', async open => {
    const tab = await open({server: true});
    const {page} = tab;
    const peer = await open({legacy: true});
    await startServer(tab, choice());
    await tab.serverViewed();
    await page.evaluate(() => {
        window.legacy = new BroadcastChannel('example-legacy');
        window.legacy.onmessage = event => {
            window.api.veto(event.data);
            window.observed = [window.api.get(), document.querySelector('iframe') === null, window.writes.length];
        };
        window.adapter.read = () => new Promise(resolve => { window.completeRead = resolve; });
        window.pending = window.api.revalidate();
    });
    await page.waitForFunction(() => Boolean(window.completeRead));
    await peer.page.evaluate(() => {
        window.legacy = new BroadcastChannel('example-legacy');
        window.legacy.postMessage('revoked');
    });
    await page.waitForFunction(() => Boolean(window.observed));
    assert.deepEqual(await page.evaluate(() => window.observed), ['revoked', true, 0]);
    await page.evaluate(async () => {
        window.completeRead(window.saved);
        await window.pending;
        window.adapter.read = () => window.saved;
        await window.api.revalidate();
        window.api.refresh();
    });
    assert.equal(await tab.state(), 'revoked');
    assert.deepEqual(await page.evaluate(() => window.writes), []);
    await tab.stopped();
    assert.equal(tab.frames.length, 1);
    assert.equal(tab.messages.length, 1);
});

scenario('A restored server frame needs a fresh read and a repeated validation sends no duplicate view', async open => {
    const tab = await open({server: true});
    const {page} = tab;
    await startServer(tab, choice());
    await tab.serverViewed();
    await page.evaluate(() => {
        window.adapter.read = () => new Promise(resolve => { window.completeRead = resolve; });
        window.dispatchEvent(new PageTransitionEvent('pagehide', {persisted: true}));
    });
    await tab.stopped();
    await page.evaluate(() => {
        window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted: true}));
        document.dispatchEvent(new Event('visibilitychange'));
        window.api.refresh();
    });
    await page.waitForFunction(() => Boolean(window.completeRead));
    await tab.stopped();
    assert.equal(tab.frames.length, 1);
    await page.evaluate(async () => {
        window.completeRead(window.saved);
        await window.api.ready;
    });
    await tab.serverViewed(2);
    await page.evaluate(async () => {
        window.adapter.read = () => window.saved;
        await window.api.revalidate();
        window.api.refresh();
    });
    await tab.serverViewed(2);
    assert.deepEqual(await page.evaluate(() => window.writes), []);
});

scenario('Server frames require a server adapter and only accept the versioned local schema', async open => {
    const tab = await open({server: true});
    await tab.start(serverConfig);
    await tab.page.evaluate(() => window.api.grant());
    assert.equal(await tab.state(), 'unknown');
    await tab.stopped();
    for (const override of [
        {version: 2}, {path: frameUrl}, {path: 'https://other.example.test/frame'}, {path: '//other.example.test/frame'},
        {path: '/test/frame?hidden'}, {path: '/test/frame#hidden'}, {path: '/test/../frame'},
        {sandbox: 'allow-same-origin'}, {allow: 'camera'}, {extra: 'hidden'}, {messageType: ''},
    ]) {
        await tab.page.reload();
        await startServer(tab, choice(), {...serverConfig, frame: {...serverConfig.frame, ...override}});
        assert.equal(await tab.state(), 'unknown', JSON.stringify(override));
        await tab.stopped();
    }
    assert.deepEqual(tab.frames, []);
    assert.deepEqual(tab.messages, []);
});

scenario('Adapter errors cannot authorize tracking', async open => {
    const tab = await open();
    await tab.page.evaluate(() => {
        window.adapter = {
            read: () => { throw new Error('Read failed'); },
            write: async () => { throw new Error('Write failed'); },
        };
    });
    await tab.start();
    await tab.page.evaluate(() => window.api.grant());
    assert.equal(await tab.state(), 'unknown');
    await tab.stopped();
});

scenario('Revocation wins when a pending grant is confirmed late', async open => {
    const tab = await open();
    const {page} = tab;
    await page.evaluate(() => {
        window.adapter = {
            read: () => null,
            write: async value => {
                if (value.decision !== 'granted') return true;
                return new Promise(resolve => { window.confirmGrant = resolve; });
            },
        };
    });
    await tab.start();
    await page.evaluate(() => { window.pending = window.api.grant(); });
    await page.waitForFunction(() => Boolean(window.confirmGrant));
    assert.equal(await tab.state(), 'unknown');
    await tab.stopped();
    await page.evaluate(async () => {
        const withdrawal = window.api.revoke();
        window.confirmGrant(true);
        await Promise.all([window.pending, withdrawal]);
    });
    assert.equal(await tab.state(), 'revoked');
    await tab.stopped();
});

scenario('Revoking with a tag in flight prevents late initialization', async open => {
    const {promise, resolve: release} = Promise.withResolvers();
    const tab = await open({holdTag: promise});
    await tab.start();
    try {
        await tab.page.evaluate(() => { window.pending = window.api.grant(); });
        await until(() => tab.tags.length === 1, 'No tag request to intercept');
        await tab.page.evaluate(() => { window.withdrawal = window.api.revoke(); });
        await tab.stopped(1);
    } finally {
        release();
    }
    await tab.page.evaluate(() => Promise.all([window.pending, window.withdrawal]));
    assert.equal(await tab.state(), 'revoked');
    await tab.stopped(1);
});

for (const staleServer of [false, true]) {
    scenario('Revocation reaches both tabs and survives reload' + (staleServer ? ' on failed write' : ''), async open => {
        const first = await open();
        const record = choice();
        async function start(tab) {
            if (staleServer) await fixedRecord(tab, record);
            else await tab.start();
        }
        await start(first);
        if (!staleServer) await first.page.evaluate(() => window.api.grant());
        await first.viewed();
        const second = await open();
        await start(second);
        await second.viewed();
        await second.page.evaluate(() => window.api.revoke());
        await until(async () => await first.state() === 'revoked', 'Other tab still active');
        assert.equal(await second.state(), 'revoked');
        for (const tab of [first, second]) {
            await tab.page.evaluate(() => window.api.goal('contact'));
            await tab.stopped(1, 2);
            await tab.page.reload();
            await start(tab);
            assert.equal(await tab.state(), 'revoked');
            await tab.stopped(1, 2);
        }
    });
}

scenario('Emergency stop closes the sandbox without erasing a valid decision', async open => {
    const tab = await open();
    await tab.start();
    await tab.page.evaluate(() => window.api.grant());
    await tab.viewed();
    await tab.page.evaluate(async () => {
        await window.api.disable();
        await window.api.refresh();
        await window.api.goal('contact');
    });
    await tab.stopped(1, 2);
    await tab.page.reload();
    await tab.start({...config, enabled: false});
    await tab.stopped(1, 2);
    const next = await open();
    await next.start();
    assert.equal(await next.state(), 'granted');
    await next.viewed();
});

scenario('Conflicting counter closes an active sandbox', async open => {
    const tab = await open();
    await tab.start();
    await tab.page.evaluate(() => window.api.grant());
    await tab.viewed();
    await tab.start({...config, counterId: 654321});
    assert.equal(await tab.state(), 'unknown');
    await tab.stopped(1, 2);
});

scenario('A pre-existing global tag is never called or replaced', async open => {
    const tab = await open({before: () => {
        window.foreignCalls = 0;
        window.foreign = window.ym = () => window.foreignCalls++;
    }});
    await tab.start();
    await tab.page.evaluate(() => window.api.grant());
    assert.equal(await tab.state(), 'unknown');
    assert.ok(await tab.page.evaluate(() => window.foreignCalls === 0 && window.ym === window.foreign));
    await tab.stopped();
});
