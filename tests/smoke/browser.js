// Drive Chrome through a running site over the DevTools protocol.
//   node browser.js <devtools address> <workdir> <base url>
// Runs every browser/*.js in name order, or those of the directory in it that
// TLN_BROWSER_WALK names. Each exports async (page, t) => {} and
// starts logged out, 1440 wide. Console errors, uncaught exceptions, failed
// requests and page policy violations count as failures too.
const fs = require('fs');
const path = require('path');

const [address, work, base] = process.argv.slice(2);
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
process.exitCode = 1; // until the walk has ended well

let checks = 0;
let failed = 0;
let expected = []; // what t.expects() named, for the file that runs
let sent = []; // the address of every request of that file
let dialogs = []; // the text of every dialog it met
let answers = []; // what page.answerNext() was given
function fail(message) {
    const known = message.startsWith('UNEXPECTED') && expected.find((e) => message.includes(e.text));
    if (known) {
        known.seen = true;
        return;
    }
    failed++;
    console.log(`  ${message}`);
}

// Addresses that the page policy has to refuse, and how often it did: t.refuses(address).
const refusals = new Map();
function refused(text) {
    const known = [...refusals.keys()].filter((address) => text.includes(address));
    known.forEach((address) => refusals.set(address, refusals.get(address) + 1));
    return known.length > 0;
}

const socket = new WebSocket(address);
const calls = new Map();
let lastId = 0;
function send(method, params = {}, sessionId = undefined) {
    return new Promise((resolve, reject) => {
        const id = ++lastId;
        const timer = setTimeout(() => {
            calls.delete(id);
            reject(new Error(`no answer to ${method}`));
        }, 15000);
        calls.set(id, { resolve, reject, timer });
        socket.send(JSON.stringify({ id, method, params, sessionId }));
    });
}

const tabs = new Map(); // session id => what is known of that page, frame or worker
const running = new Map(); // request => its address, session and loader id
const loaded = new Set(); // loader ids whose load event has fired

// Chrome does not report the end of every request of a page that is left or closed.
function forget(sessionId, loaderId) {
    for (const [id, request] of running) {
        if (request.sessionId === sessionId && request.loaderId !== loaderId) running.delete(id);
    }
}

// The enable calls are answered before the page runs: it is held until the last one.
function watch(sessionId, target) {
    const tab = { targetId: target.targetId, url: target.url, type: target.type };
    tabs.set(sessionId, tab);
    const setup = [['Runtime.enable'], ['Log.enable'], ['Network.enable']];
    if (target.type === 'page' || target.type === 'iframe') {
        setup.push(['Page.enable'], ['Page.setLifecycleEventsEnabled', { enabled: true }],
            ['Page.addScriptToEvaluateOnNewDocument', {
                source: `addEventListener('securitypolicyviolation', (e) =>
                    console.error('page policy ' + e.violatedDirective + ' refused ' + e.blockedURI), true);`,
            }],
            ['Target.setAutoAttach', { autoAttach: true, waitForDebuggerOnStart: true, flatten: true }]);
    }
    setup.push(['Runtime.runIfWaitingForDebugger']);
    // Some kinds of target lack some of these.
    Promise.allSettled(setup.map(([method, params]) => send(method, params, sessionId)))
        .then(() => { tab.ready = true; });
}

const events = {
    'Target.attachedToTarget': ({ sessionId, targetInfo }) => watch(sessionId, targetInfo),
    'Target.detachedFromTarget': ({ sessionId }) => {
        tabs.delete(sessionId);
        forget(sessionId);
    },
    'Page.frameNavigated': ({ frame }, tab, sessionId) => {
        if (frame.id !== tab.targetId) return;
        tab.url = frame.url;
        forget(sessionId, frame.loaderId);
    },
    'Page.navigatedWithinDocument': ({ frameId, url }, tab) => {
        if (frameId === tab.targetId) tab.url = url;
    },
    'Page.lifecycleEvent': ({ name, loaderId }) => {
        if (name === 'load') loaded.add(loaderId);
    },
    // A dialog stops the page until it is answered.
    'Page.javascriptDialogOpening': ({ type, message }, tab, sessionId) => {
        dialogs.push(message);
        const answer = answers.shift();
        Promise.resolve(answer ? answer() : true).then((accept) => {
            console.log(`  ${accept ? 'accepted' : 'refused'} the ${type} dialog of ${tab.url}: ${message}`);
            return send('Page.handleJavaScriptDialog', { accept }, sessionId);
        }).catch(() => {});
    },
    'Runtime.consoleAPICalled': ({ type, args }, tab) => {
        if (type !== 'error' && type !== 'assert') return;
        const text = args.map((a) => a.value ?? a.description ?? a.type).join(' ');
        if (text.startsWith('page policy ') && refused(text)) return;
        fail(`UNEXPECTED console error on ${tab.url}: ${text}`);
    },
    'Runtime.exceptionThrown': ({ exceptionDetails: e }, tab) => {
        const text = e.exception?.description ?? e.exception?.value ?? e.text;
        fail(`UNEXPECTED exception on ${tab.url}: ${text} (${e.url ?? 'inline'}:${e.lineNumber + 1})`);
    },
    'Log.entryAdded': ({ entry }, tab) => {
        if (entry.source === 'security' && refused(entry.text)) return;
        // failed requests are reported from the Network events
        if (entry.level === 'error' && entry.source !== 'network') {
            fail(`UNEXPECTED ${entry.source} error on ${tab.url}: ${entry.text}`);
        }
    },
    'Network.requestWillBeSent': ({ requestId, loaderId, request }, tab, sessionId) => {
        running.set(requestId, { url: request.url, sessionId, loaderId });
        sent.push(request.url);
    },
    'Network.responseReceived': ({ response }, tab) => {
        // Chrome asks for this one by itself, whether or not a page names it
        if (response.url === `${base}/favicon.ico`) return;
        if (response.status >= 400) fail(`UNEXPECTED answer ${response.status} to ${response.url} on ${tab.url}`);
    },
    'Network.loadingFinished': ({ requestId }) => running.delete(requestId),
    'Network.loadingFailed': ({ requestId, errorText, canceled, blockedReason }, tab) => {
        const url = running.get(requestId)?.url ?? 'a request';
        running.delete(requestId);
        // the page policy reports what it refuses itself
        if (blockedReason === 'csp' || errorText === 'net::ERR_BLOCKED_BY_CSP') {
            sent = sent.filter((address) => address !== url);
            return;
        }
        // leaving a page cancels what it was still loading
        if (!canceled || blockedReason) fail(`UNEXPECTED ${blockedReason ?? errorText} for ${url} on ${tab.url}`);
    },
};

socket.addEventListener('message', ({ data }) => {
    const { id, method, params, sessionId, result, error } = JSON.parse(data);
    if (id) {
        const call = calls.get(id);
        if (!call) return;
        calls.delete(id);
        clearTimeout(call.timer);
        error ? call.reject(new Error(error.message)) : call.resolve(result);
    } else if (events[method]) {
        events[method](params, tabs.get(sessionId) ?? {}, sessionId);
    }
});
socket.addEventListener('close', () => {
    console.log('  MISSING: Chrome closed the connection');
    process.exit(1);
});

// until <what> <probe> [ms]: ask the probe until it answers with something true
async function until(what, probe, ms = 5000) {
    const end = Date.now() + ms;
    for (;;) {
        let reason = '';
        try {
            const answer = await probe();
            if (answer) return answer;
        } catch (e) {
            reason = ` (${e.message})`; // asked while the page was changing, or a bad expression
        }
        if (Date.now() > end) throw new Error(`gave up waiting for ${what}${reason}`);
        await sleep(50);
    }
}

async function openPage() {
    const { targetId } = await send('Target.createTarget', { url: 'about:blank' });
    const [session, tab] = await until('the new tab',
        () => [...tabs].find(([, known]) => known.targetId === targetId && known.ready));
    const call = (method, params) => send(method, params, session);
    let width;

    const page = {
        url: () => tab.url,
        // Whether an address that holds this text was asked for, and not refused by the page policy.
        requested: (text) => sent.some((url) => url.includes(text)),
        site: base,
        // What was asked of another host, and not refused by the page policy.
        foreign: () => sent.filter((url) => /^(https?|wss?|ftp):/.test(url) && !url.startsWith(`${base}/`)),
        dialogs: () => dialogs,
        // The next dialog is accepted if this gives true; it may do something first. Others are accepted.
        answerNext: (answer) => { answers.push(answer); },
        endSession: () => send('Storage.clearCookies'),
        // The address of the tab that this opens, once it has loaded; the tab is closed again.
        async opens(open) {
            const known = new Set(tabs.keys());
            await open();
            const [session, other] = await until('a new tab', () => [...tabs].find(([id, t]) =>
                !known.has(id) && t.type === 'page' && t.ready && t.url && t.url !== 'about:blank'));
            await until(`${other.url} to load`, async () => (await send('Runtime.evaluate',
                { expression: "document.readyState === 'complete'", returnByValue: true }, session)).result.value, 15000);
            await sleep(200); // what the page refuses is reported a little later
            const { url } = other;
            await send('Target.closeTarget', { targetId: other.targetId });
            await until('the tab to close', () => !tabs.has(session));
            return url;
        },
        async goto(where) {
            const { errorText, loaderId } = await call('Page.navigate', { url: new URL(where, `${base}/`).href });
            if (errorText) throw new Error(`${where}: ${errorText}`);
            if (loaderId) await until(`${where} to load`, () => loaded.has(loaderId), 15000);
        },
        async eval(expression) {
            const { result, exceptionDetails: e } = await call('Runtime.evaluate',
                { expression, returnByValue: true, awaitPromise: true });
            if (e) throw new Error(e.exception?.description ?? e.text);
            return result.value;
        },
        // The page before a click may still be there: wait for what only the next one has.
        wait: (expression, ms = 5000) => until(expression, () => page.eval(expression), ms),
        async hover(selector) {
            const spot = await page.eval(`(() => {
                const e = document.querySelector(${JSON.stringify(selector)});
                if (!e) return 'is not on the page';
                e.scrollIntoView({ block: 'center', inline: 'center', behavior: 'instant' });
                const r = e.getClientRects()[0];
                if (!r) return 'is hidden';
                const x = r.x + r.width / 2, y = r.y + r.height / 2;
                return e.contains(document.elementFromPoint(x, y)) ? { x, y } : 'is covered or off the page';
            })()`);
            if (typeof spot === 'string') throw new Error(`cannot point at ${selector}: it ${spot}`);
            await call('Input.dispatchMouseEvent', { type: 'mouseMoved', ...spot });
            return spot;
        },
        async click(selector) {
            const spot = await page.hover(selector);
            await page.clickAt(spot);
        },
        async clickAt(spot) {
            for (const type of ['mousePressed', 'mouseReleased']) {
                await call('Input.dispatchMouseEvent', { type, ...spot, button: 'left', clickCount: 1 });
            }
        },
        // Replaces what the field holds.
        async type(selector, text) {
            const focused = await page.eval(`(() => {
                const e = document.querySelector(${JSON.stringify(selector)});
                if (!e) return false;
                e.focus();
                e.value = '';
                return document.activeElement === e;
            })()`);
            if (!focused) throw new Error(`cannot type in ${selector}`);
            await call('Input.insertText', { text });
        },
        // Adds to what a frame that can be edited holds, where its cursor is.
        async insert(frame, text) {
            const focused = await page.eval(`(() => {
                const e = document.querySelector(${JSON.stringify(frame)});
                e?.contentDocument.body.focus();
                return e !== null && document.activeElement === e && e.contentDocument.body.isContentEditable;
            })()`);
            if (!focused) throw new Error(`cannot type in ${frame}`);
            await call('Input.insertText', { text });
        },
        async pressEnter(selector) {
            const focused = await page.eval(`(() => {
                const e = document.querySelector(${JSON.stringify(selector)});
                e?.focus();
                return e !== null && document.activeElement === e;
            })()`);
            if (!focused) throw new Error(`cannot press Enter on ${selector}`);
            const key = { key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13 };
            await call('Input.dispatchKeyEvent', { type: 'keyDown', text: '\r', ...key });
            await call('Input.dispatchKeyEvent', { type: 'keyUp', ...key });
        },
        // The next request comes without a session, as after a timeout.
        endSession: () => send('Storage.clearCookies'),
        async width(px) {
            width = px;
            await call('Emulation.setDeviceMetricsOverride',
                { width, height: 900, deviceScaleFactor: 1, mobile: false });
        },
        // 'print' shows the page as it goes to paper, '' as usual
        async media(media) {
            await call('Emulation.setEmulatedMedia', { media });
        },
        // Runs a script in every page from now on, before its own.
        async before(source) {
            const { identifier } = await call('Page.addScriptToEvaluateOnNewDocument', { source });
            return { remove: () => call('Page.removeScriptToEvaluateOnNewDocument', { identifier }) };
        },
        clearCookies: () => call('Network.clearBrowserCookies'),
        async shot(name) {
            const { data } = await call('Page.captureScreenshot', { format: 'png' });
            fs.mkdirSync(path.join(work, 'shots'), { recursive: true });
            fs.writeFileSync(path.join(work, 'shots', `${name}-${width}.png`), Buffer.from(data, 'base64'));
        },
        async login() {
            await page.goto('index.php');
            await page.type('[name=f_email]', 'bob@example.com');
            await page.type('[name=f_pass]', 'secret');
            await page.click('[type=submit]');
            await page.wait("document.readyState === 'complete' && !document.querySelector('[name=f_pass]')");
        },
    };
    return page;
}

async function main() {
    await new Promise((resolve) => { socket.addEventListener('open', resolve); });
    await send('Target.setAutoAttach', { autoAttach: true, waitForDebuggerOnStart: true, flatten: true });
    const page = await openPage();

    const dir = path.join(__dirname, 'browser', process.env.TLN_BROWSER_WALK ?? '');
    for (const file of fs.readdirSync(dir).filter((name) => name.endsWith('.js')).sort()) {
        const t = {
            ok(condition, message) {
                if (typeof condition?.then === 'function') throw new Error(`"${message}" checks a promise, await it`);
                checks++;
                if (!condition) fail(`MISSING in ${file}: ${message}, on ${page.url()}`);
            },
            // From now on this file expects it; the answer tells how often it has happened.
            refuses(address) {
                if (!refusals.has(address)) refusals.set(address, 0);
                return () => refusals.get(address);
            },
            async fits() {
                const [content, room] = await page.eval('[document.scrollingElement.scrollWidth, innerWidth]');
                t.ok(content <= room, `the page fits: it is ${content} wide in ${room}`);
                // these two hide or scroll what is too wide, so the page itself does not grow
                const cut = await page.eval(`[...document.querySelectorAll('main, .table-responsive')]
                    .filter((e) => e.scrollWidth > e.clientWidth)
                    .map((e) => e.className + ' is ' + e.scrollWidth + ' wide in ' + e.clientWidth).join(', ')`);
                t.ok(cut === '', `the content fits: ${cut}`);
            },
            // The browser will report an error that holds this text; it is a failure if it does not.
            expects(text) {
                expected.push({ text, seen: false });
            },
        };
        [expected, sent, dialogs, answers] = [[], [], [], []];
        try {
            await send('Storage.clearCookies');
            await page.width(1440);
            await require(path.join(dir, file))(page, t);
        } catch (e) {
            fail(`MISSING in ${file}: ${e.message}, on ${page.url()}`);
        }
        // Late errors belong to this file: go on after half a second with no request under way.
        let quiet = 0;
        await until('the last requests', () => {
            quiet = running.size === 0 ? quiet + 1 : 0;
            return quiet > 10;
        }).catch(() => {});
        for (const { url } of running.values()) fail(`UNEXPECTED in ${file}: no answer to ${url}, on ${page.url()}`);
        running.clear();
        for (const { text } of expected.filter((e) => !e.seen)) fail(`MISSING in ${file}: an error about ${text}`);
        refusals.clear();
    }
    console.log(`--- ${['browser', process.env.TLN_BROWSER_WALK].filter(Boolean).join(' ')}: ${checks} checks, ${failed} failed`);
    process.exit(failed > 0 || checks === 0 ? 1 : 0);
}

main().catch((e) => {
    console.log(`  MISSING: ${e.message}`);
    process.exit(1);
});
