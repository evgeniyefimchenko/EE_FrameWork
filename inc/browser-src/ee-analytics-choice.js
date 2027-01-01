// @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-intent honor independent choices and stop external requests on withdrawal
/* EE_FrameWork 6.3.1 - optional analytics choice, contract v1 */
(() => {
    'use strict';
    const version = '6.3.1';
    const previous = window.EEAnalyticsChoice;
    if (previous) {
        if (previous.version !== version) previous.disable?.();
        return;
    }

    const token = value => typeof value === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/.test(value);
    const path = value => typeof value === 'string' && /^\/[A-Za-z0-9._~/-]*$/.test(value)
        && !value.includes('//') && !value.split('/').some(part => part === '.' || part === '..');
    const day = 86400000;
    const subscribers = new Set();
    let config, adapter, key, current, frame, framePage, timer, channel, blocked;
    let frameLoaded = false;
    let generation = 0, disabled = false, failed = false, suspended = false, rechecking = false;
    let ready = Promise.resolve();

    function normalize(input) {
        if (input?.enabled !== true || !Number.isSafeInteger(input.counterId) || input.counterId < 1
            || !token(input.revision) || !token(input.scope) || !Number.isInteger(input.ttlDays)
            || input.ttlDays < 1 || input.ttlDays > 365 || !input.routes
            || (input.strictNavigation !== undefined && typeof input.strictNavigation !== 'boolean')
            || typeof input.routes !== 'object' || Array.isArray(input.routes)) return null;
        const routes = Object.entries(input.routes);
        const goals = input.goals === undefined ? [] : input.goals;
        if (!routes.length || !routes.every(([from, to]) => path(from) && path(to))
            || !Array.isArray(goals) || !goals.every(g => typeof g === 'string' && /^[A-Za-z][A-Za-z0-9_-]{0,63}$/.test(g))) {
            return null;
        }
        let serverFrame = null;
        if (input.frame !== undefined) {
            const option = input.frame;
            if (option?.version !== 1 || Object.keys(option).sort().join(',') !== 'messageType,path,version'
                || !path(option.path) || option.path === '/' || !token(option.messageType) || goals.length) return null;
            serverFrame = {version: 1, path: option.path, messageType: option.messageType};
        }
        return {
            counterId: input.counterId, revision: input.revision, scope: input.scope, ttlDays: input.ttlDays,
            routes: Object.fromEntries(routes), goals: [...new Set(goals)], strictNavigation: input.strictNavigation === true,
            frame: serverFrame,
        };
    }

    // This function runs only in an opaque sandbox. No reference to the site's window or its DOM.
    function provider(id, url, goals) {
        const ym = window.ym = function () { (ym.a = ym.a || []).push(arguments); };
        ym.l = Date.now();
        ym(id, 'init', {
            url, referrer: '', sendTitle: false, defer: true, disableYtm: true,
            clickmap: false, trackLinks: false, trackHash: false, trackForms: false,
            accurateTrackBounce: false, ecommerce: false, webvisor: false,
        });
        ym(id, 'hit', url, {title: '', referer: ''});
        window.addEventListener('message', event => {
            if (event.source === parent && event.origin === new URL(url).origin && goals.includes(event.data)) {
                window.ym(id, 'reachGoal', event.data);
            }
        });
        const script = document.createElement('script');
        script.referrerPolicy = 'no-referrer';
        script.src = 'https://mc.yandex.ru/metrika/tag.js';
        document.head.append(script);
    }

    function stop() {
        frame?.remove();
        frame = framePage = null;
        frameLoaded = false;
        clearTimeout(timer);
    }

    function page() {
        if (!config || disabled || suspended || !Object.hasOwn(config.routes, location.pathname)) return null;
        if (config.strictNavigation && (location.search || location.hash || document.referrer)) return null;
        return location.origin + config.routes[location.pathname];
    }

    function notifyServerFrame() {
        if (!frameLoaded || !frame?.isConnected || framePage !== page() || get() !== 'granted' || window.ym) return;
        frameLoaded = false;
        // allow-scripts alone creates an opaque origin. Send only the configured public alias.
        frame.contentWindow.postMessage({type: config.frame.messageType, page: config.routes[location.pathname]}, '*');
    }

    function start(url) {
        if (frame?.isConnected && framePage === url) return notifyServerFrame();
        stop();
        const el = document.createElement('iframe');
        el.hidden = true;
        el.setAttribute('sandbox', 'allow-scripts');
        el.setAttribute('aria-hidden', 'true');
        el.referrerPolicy = 'no-referrer';
        frame = el;
        framePage = url;
        if (config.frame) {
            // Resolve against the actual origin, ignoring any document base. Keep site cookies on this GET.
            el.addEventListener('load', () => {
                if (frame !== el) return;
                frameLoaded = true;
                notifyServerFrame();
            }, {once: true});
            el.src = location.origin + config.frame.path;
            document.body.append(el);
            return;
        }
        const args = JSON.stringify([config.counterId, url, config.goals]).replaceAll('<', '\\u003c');
        el.setAttribute('credentialless', '');
        el.srcdoc = '<!doctype html><meta name="referrer" content="no-referrer">'
            + '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; '
            + 'script-src \'unsafe-inline\' https://mc.yandex.ru/metrika/tag.js; '
            + 'img-src https://mc.yandex.ru https://mc.yandex.com; '
            + 'connect-src https://mc.yandex.ru https://mc.yandex.com; worker-src \'none\'">'
            + '<base href="' + url + '"><title></title><script>(' + provider.toString() + ')(...' + args + ')</script>';
        document.body.append(el);
    }

    function negative(value) {
        return value?.decision === 'denied' || value?.decision === 'revoked';
    }

    function valid(value) {
        const now = Date.now();
        return value?.decision === 'granted' && value.provider === 'yandex-metrica'
            && value.purpose === 'analytics' && value.scope === config.scope
            && value.counterId === config.counterId && value.revision === config.revision
            && Number.isSafeInteger(value.decidedAt) && value.decidedAt > 0 && value.decidedAt <= now
            && Number.isSafeInteger(value.expiresAt) && value.expiresAt > now
            && value.expiresAt - value.decidedAt <= config.ttlDays * day;
    }

    function get() {
        if (!config || disabled || rechecking) return 'unknown';
        if (negative(current)) return current.decision;
        return valid(current) ? 'granted' : 'unknown';
    }

    function paint() {
        const decision = get();
        document.querySelectorAll('[data-ee-analytics-status]').forEach(node => {
            node.textContent = node.dataset[failed ? 'error' : decision] ?? '';
        });
        document.querySelectorAll('[data-ee-analytics-action]').forEach(node => {
            if (node.dataset.eeAnalyticsAction === 'revoke') node.hidden = decision !== 'granted';
            if (node.dataset.eeAnalyticsAction === 'deny') node.hidden = decision === 'granted';
        });
    }

    function refresh() {
        if (!config) return;
        const url = page();
        if (rechecking) {
            if (!valid(current) || !url || url !== framePage || window.ym) stop();
            return;
        }
        if (get() !== 'granted' || !url || !document.body || window.ym) {
            stop();
        } else {
            start(url);
        }
        clearTimeout(timer);
        if (get() === 'granted') {
            timer = setTimeout(refresh, Math.min(2147483647, current.expiresAt - Date.now()));
        } else if (current?.decision === 'granted') {
            update(null);
            return;
        }
        paint();
    }

    function update(value, error = false) {
        rechecking = false;
        const before = current?.decision || 'unknown';
        current = negative(value) || valid(value) ? {...value} : null;
        failed = error;
        refresh();
        const decision = get();
        if (decision === before) return;
        window.dispatchEvent(new CustomEvent('ee:analytics-choice', {detail: {decision}}));
        subscribers.forEach(fn => {
            try { fn(decision); } catch { /* An observer must not prevent withdrawal. */ }
        });
    }

    function record(decision) {
        const decidedAt = Date.now();
        return {
            purpose: 'analytics', provider: 'yandex-metrica', counterId: config.counterId,
            revision: config.revision, scope: config.scope, decision, decidedAt,
            expiresAt: decidedAt + config.ttlDays * day,
        };
    }

    // An explicit local veto takes precedence over a stale grant in a remote store.
    async function read(keepFrame = false) {
        if (!config || disabled) return;
        rechecking = true;
        if (!keepFrame) stop();
        else refresh();
        const attempt = ++generation;
        try {
            const local = JSON.parse(localStorage.getItem(key));
            const value = blocked || (negative(local) || !adapter ? local : await adapter.read());
            if (attempt === generation) {
                const latest = JSON.parse(localStorage.getItem(key));
                update(negative(latest) ? latest : value);
            }
        } catch {
            if (attempt === generation) update(negative(current) ? current : null, true);
        }
    }

    async function grant() {
        if (disabled || !config || window.ym || rechecking || suspended) return false;
        if (get() === 'granted') return true;
        const attempt = ++generation;
        let value = record('granted');
        try {
            const before = localStorage.getItem(key);
            if (adapter) {
                if (await adapter.write({...value}) !== true) throw new Error();
                if (attempt !== generation) return false;
                value = await adapter.read();
            }
            if (attempt !== generation || localStorage.getItem(key) !== before) return false;
            if (!valid(value)) {
                update(negative(value) ? value : blocked || null, true);
                return false;
            }
            // A server-confirmed grant must be revalidated through the adapter on every load.
            if (adapter) localStorage.removeItem(key);
            else localStorage.setItem(key, JSON.stringify(value));
            blocked = null;
            update(value);
            return true;
        } catch {
            if (attempt === generation) update(negative(current) ? current : null, true);
            return false;
        }
    }

    function veto(decision = 'revoked') {
        if (!config || !['revoked', 'denied'].includes(decision)) return false;
        ++generation;
        stop();
        blocked = record(decision);
        let saved = true;
        try { localStorage.setItem(key, JSON.stringify(blocked)); } catch { saved = false; }
        try { channel?.postMessage(decision); } catch { /* The storage event is independent. */ }
        update(blocked, !saved);
        return saved;
    }

    async function reject(decision) {
        if (!config) return false;
        const attempt = generation + 1;
        let saved = veto(decision);
        const value = blocked;
        if (attempt !== generation) return false;
        try {
            if (adapter && await adapter.write({...value}) !== true) saved = false;
        } catch { saved = false; }
        if (attempt === generation && !saved) update(value, true);
        return saved;
    }

    function disable() {
        ++generation;
        disabled = true;
        stop();
        if (config) update(null);
        return api;
    }

    function configure(input, storage = null) {
        const next = normalize(input);
        if (disabled || !next || !['https:', 'http:'].includes(location.protocol) || window.ym
            || (next.frame && !storage)
            || (storage !== null && (typeof storage?.read !== 'function' || typeof storage?.write !== 'function'))) {
            return disable();
        }
        if (config) {
            if (JSON.stringify(config) !== JSON.stringify(next) || storage !== adapter) return disable();
            refresh();
            return api;
        }
        config = next;
        adapter = storage;
        key = 'ee:analytics:yandex-metrica:v1:' + config.scope + ':' + config.counterId;
        window.addEventListener('storage', event => {
            if (event.key === key || event.key === null) {
                ready = read();
            }
        });
        try {
            channel = new BroadcastChannel(key);
            channel.onmessage = ({data}) => {
                if (data === 'revoked' || data === 'denied') {
                    ++generation;
                    blocked = record(data);
                    update(blocked);
                }
            };
        } catch { /* The storage event also works in browsers without BroadcastChannel. */ }
        window.addEventListener('pagehide', () => { ++generation; suspended = true; stop(); });
        window.addEventListener('pageshow', event => {
            if (event.persisted) { suspended = false; ready = read(); }
        });
        window.addEventListener('popstate', refresh);
        window.addEventListener('hashchange', refresh);
        window.navigation?.addEventListener('currententrychange', refresh);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) refresh();
        });
        document.addEventListener('click', event => {
            const button = event.target.closest?.('[data-ee-analytics-action]');
            const action = button?.dataset.eeAnalyticsAction;
            if (['grant', 'deny', 'revoke'].includes(action)) {
                event.preventDefault();
                api[action]();
            }
        });
        ready = read();
        return api;
    }

    const api = Object.freeze({
        version, configure, get, grant, deny: () => reject('denied'), revoke: () => reject('revoked'),
        disable, refresh, veto, revalidate() { return ready = read(true); }, get ready() { return ready; },
        subscribe(fn) {
            if (typeof fn !== 'function') throw new TypeError('Expected a choice listener.');
            subscribers.add(fn);
            return () => subscribers.delete(fn);
        },
        goal(name) {
            refresh();
            if (rechecking || !frame?.isConnected || config.frame || !config.goals.includes(name) || arguments.length !== 1) return false;
            frame.contentWindow.postMessage(name, '*');
            return true;
        },
    });
    window.EEAnalyticsChoice = api;
    function boot() {
        for (const node of document.querySelectorAll('[data-ee-analytics-config]')) {
            try { configure(JSON.parse(node.dataset.eeAnalyticsConfig)); } catch { disable(); }
        }
        refresh();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, {once: true});
    else boot();
})();
