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

// Drain the queue as a delayed tag would, including Arguments objects.
function mockTag() {
    let serviceWorker;
    try { serviceWorker = typeof navigator.serviceWorker; }
    catch (error) { serviceWorker = error.name; }
    console.log('ee-env:' + JSON.stringify({
        referrer: document.referrer, base: document.baseURI, title: document.title, href: location.href, serviceWorker,
    }));
    const queued = Array.from(window.ym?.a || []);
    window.ym = (...args) => console.log('ee-ym:' + JSON.stringify(args));
    for (const args of queued) window.ym(...args);
}

function documentHtml(auto) {
    const settings = auto ? ' data-ee-analytics-config="' + JSON.stringify(config).replaceAll('"', '&quot;') + '"' : '';
    return '<!doctype html><title>hiddenTitle</title><body>'
        + '<main><form><input value="hiddenForm"></form><a href="mailto:hiddenContact@example.test">Contact</a>'
        + '<button data-ee-analytics-action="grant">Allow</button>'
        + '<button data-ee-analytics-action="deny">Decline</button>'
        + '<button data-ee-analytics-action="revoke">Withdraw</button></main>'
        + '<script defer src="' + asset + '"' + settings + '></script></body>';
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
        async function open({path = '/', auto = false, before, holdTag} = {}) {
            const page = await context.newPage();
            page.setDefaultTimeout(5000);
            const calls = [];
            const tags = [];
            const environments = [];
            page.on('pageerror', error => errors.push(error.message));
            page.on('dialog', dialog => {
                errors.push('Unexpected dialog');
                return dialog.dismiss();
            });
            page.on('console', message => {
                if (message.text().startsWith('ee-ym:')) calls.push(JSON.parse(message.text().slice(6)));
                if (message.text().startsWith('ee-env:')) environments.push(JSON.parse(message.text().slice(7)));
            });
            await page.route('**/*', async route => {
                const request = route.request();
                const url = new URL(request.url());
                if (request.method() !== 'GET') return block(route);
                if (url.origin === origin && request.isNavigationRequest() && request.frame() === page.mainFrame()) {
                    return route.fulfill({
                        contentType: 'text/html', body: documentHtml(auto),
                        headers: {'Content-Security-Policy': "worker-src 'none'"},
                    });
                }
                if (request.url() === asset) {
                    return route.fulfill({contentType: 'application/javascript', body: source});
                }
                if (request.url() !== tag || request.resourceType() !== 'script') return block(route);
                if (request.frame() === page.mainFrame()) errors.push('Tag in main frame');
                const headers = await request.allHeaders();
                if (headers.referer || headers.cookie || JSON.stringify(headers).includes('hidden')) {
                    errors.push('Sensitive tag request');
                }
                tags.push(request.url());
                if (holdTag) await holdTag;
                await route.fulfill({contentType: 'application/javascript', body: '(' + mockTag + ')()'});
            });
            if (before) await page.addInitScript(before);
            await page.goto(origin + path + params, {referer: origin + '/hiddenReferrer'});
            assert.equal(await page.evaluate(() => window.EEAnalyticsChoice.version), '6.3.0');
            return {
                page, calls, tags,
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
                async viewed() {
                    await until(() => calls.some(call => call[1] === 'hit'), 'No synthetic hit');
                    assert.equal(tags.length, 1);
                    assert.deepEqual(calls.map(call => call[1]), ['init', 'hit']);
                    const frame = page.locator('iframe');
                    assert.equal(await frame.getAttribute('sandbox'), 'allow-scripts');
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
        window.adapter = {
            read: () => null,
            write: value => new Promise(resolve => {
                window.confirm = () => resolve(value.decision === 'granted');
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
