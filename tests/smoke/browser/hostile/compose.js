// Hostile mail in the editor: reply to and forward each message of tests/fixtures/hostile,
// then mail made for this editor, and the same markup put straight into it.
const payloads = {
    script: '<script>XSS()</script><img src="x" onerror="XSS()"><svg onload="XSS()"></svg><details open ontoggle="XSS()">d</details>',
    frames: '<iframe srcdoc="<script>top.XSS()</script>"></iframe><iframe src="javascript:top.XSS()"></iframe><object data="javascript:XSS()"></object><embed src="javascript:XSS()">',
    remote: '<object data="https://evil.invalid/o"></object><embed src="https://evil.invalid/e"><iframe src="https://evil.invalid/i"></iframe>',
    links: '<a href="javascript:XSS()">a</a><a href="&#106;ava&#9;script:XSS()">b</a><a href="data:text/html,<script>XSS()</script>">c</a>',
    svg: '<svg><a xlink:href="javascript:XSS()"><text>t</text></a><style><img src=x onerror=XSS()></style><script>XSS()</script></svg>',
    math: '<math><mtext><table><mglyph><style><!--</style><img title="--&gt;&lt;img src=x onerror=XSS()&gt;">',
    noscript: '<noscript><p title="</noscript><img src=x onerror=XSS()>"></noscript>',
    template: '<template><img src=x onerror=XSS()></template><xmp><img src=x onerror=XSS()></xmp>',
    breakout: '</textarea></blockquote></body><img src=x onerror=XSS()><script>XSS()</script>',
    form: '<form action="https://evil.invalid/"><input name="f"><button formaction="javascript:XSS()">go</button></form>',
    page: '<base href="https://evil.invalid/"><meta http-equiv="refresh" content="0;url=https://evil.invalid/"><link rel="stylesheet" href="https://evil.invalid/a.css"><style>@import "https://evil.invalid/b.css";</style>',
    // what TinyMCE itself writes, or reads back
    kept: '<!--mce:protected %3Cscript%3EXSS()%3C/script%3E--><!--mce:protected-base64 PHNjcmlwdD5YU1MoKTwvc2NyaXB0Pg==-->k',
    shadow: '<a href="https://ok.invalid/" data-mce-href="javascript:XSS()">a</a><img src="data:," data-mce-src="javascript:XSS()"><p style="color:red" data-mce-style="background:url(https://evil.invalid/c)">s</p>',
    content: '<span class="mceNonEditable" contenteditable="false" data-mce-content="<img src=x onerror=XSS()>">n</span><div data-mce-type="bookmark" data-mce-selected="1">m</div>',
};

const signature = 'Eve <sig><img src=x onerror=XSS()>';

module.exports = async (page, t) => {
    const post = (url, fields) => page.eval(`fetch(${JSON.stringify(url)}, { method: 'POST',
        body: new URLSearchParams(${JSON.stringify(fields)}) }).then((r) => r.text()).then(() => true)`);
    const listed = async (folder) => {
        await page.goto(`messages.php?folder=${folder}`);
        return page.eval("[...document.querySelectorAll('[data-uidl]')].map((e) => [e.dataset.uidl, e.textContent])");
    };
    const ready = "window.tinymce?.get('body')?.initialized === true";
    const answer = async (rtype, folder, uidl) => {
        await page.goto(`readmsg.php?folder=${folder}&uidl=${uidl}`);
        await page.click(`[name=rtype][value=${rtype}]`);
        await page.wait(ready, 15000);
        // time for what a picture that fails to load would run
        await page.eval('new Promise((done) => setTimeout(done, 100))');
    };
    // What could run or lead elsewhere, in the editor and in what it would send.
    const dangers = () => page.eval(`(() => {
        const editor = tinymce.get('body');
        const sent = new DOMParser().parseFromString(editor.getContent(), 'text/html');
        const found = [];
        for (const [where, root] of [['shown', editor.getBody()], ['sent', sent.documentElement]]) {
            for (const e of root.querySelectorAll('*')) {
                if (/^(script|iframe|frame|object|embed|applet|base|link|meta)$/i.test(e.localName)) found.push(where + ' ' + e.localName);
                for (const { name, value } of e.attributes) {
                    const plain = value.replace(/[\\0-\\x20]/g, '');
                    if (/^on/i.test(name) || /^(javascript|vbscript|data:text)/i.test(plain)) found.push(where + ' ' + e.localName + ' ' + name + '=' + value.slice(0, 60));
                }
            }
        }
        return [...new Set(found)].join(', ');
    })()`);
    const harmless = async (what) => {
        t.ok(!(await page.eval('window.xssRan === true')), `${what}: no script of the mail ran`);
        const found = await dangers();
        t.ok(found === '', `${what}: nothing that could run is in the editor: ${found}`);
        t.ok(page.url().endsWith('/newmsg.php'), `${what}: the page stays`);
    };
    // Edits make the editor read its content again.
    const edit = async (what) => {
        await page.eval(`(() => {
            const editor = tinymce.get('body');
            editor.selection.select(editor.getBody(), true);
            editor.execCommand('Bold');
            editor.execCommand('Undo');
            editor.execCommand('Redo');
            editor.execCommand('RemoveFormat');
        })()`);
        // the page puts one in the text by itself
        const signatures = () => page.eval(`tinymce.get('body').getBody().textContent.split(${JSON.stringify(signature)}).length - 1`);
        const before = await signatures();
        await page.click('[name=cksig]');
        t.ok(before > 0 && (await signatures()) === before + 1, `${what}: the signature is added as text, ${before} before and ${await signatures()} now`);
        await page.eval('new Promise((done) => setTimeout(done, 100))');
        await harmless(`${what}, edited`);
    };

    await page.before(`for (const name of ['XSS', 'XSSBODY', 'XSSJS']) window[name] = () => { top.xssRan = true; };`);
    await page.login();
    const prefs = { action: 'savePrefs', real_name: 'Bob', reply_to: 'bob@example.com', save_trash: 1, st_only_read: 1, save_sent: 1,
        rpp: 50, sig: signature, timezone: 0, display_images: 1, editor_mode: 'html', refresh_time: 10, spamlevel: 0 };
    await post('preferences.php', prefs);

    // the remote pictures of the mail are asked for and refused
    const refused = t.refuses('tracker.invalid');
    t.refuses('tracker.example');
    t.refuses('denied');    // what the sanitizer makes of a data: picture
    const inbox = await listed('inbox');
    t.ok(inbox.length === 12, `every hostile message is listed: ${inbox.length}`);
    for (const [i, [uidl]] of inbox.entries()) {
        for (const rtype of ['reply', 'replyall', 'forward']) {
            await answer(rtype, 'inbox', uidl);
            const what = `${rtype} ${i + 1}`;
            const [given, shown] = await page.eval(`(() => {
                const plain = (e) => e.textContent.replace(/\\s+|\\ufeff/g, '');
                return [plain(new DOMParser().parseFromString(document.querySelector('#body').defaultValue, 'text/html').body), plain(tinymce.get('body').getBody())];
            })()`);
            t.ok(given.length > 20 && given === shown, `${what}: the editor holds the whole message, ${shown.length} of ${given.length}`);
            await harmless(what);
            if (rtype === 'reply') await edit(what);
            if (rtype === 'reply') await page.shot(`hostile-reply-${i + 1}`);
        }
    }

    // mail made for this editor
    for (const [name, body] of Object.entries(payloads)) {
        await post('newmsg.php', { todo: 'send', to: 'bob@example.com', cc: '', bcc: '', subject: `For the editor: ${name}`,
            body: `<p>before</p>${body}<p>after</p>`, is_html: 'true', priority: 3, folder: 'inbox' });
    }
    const made = await listed('sent');
    for (const [name, body] of Object.entries(payloads)) {
        const uidl = made.find(([, text]) => text.includes(`For the editor: ${name}`))?.[0];
        t.ok(uidl !== undefined, `the ${name} mail is there`);
        if (!uidl) continue;
        await answer('reply', 'sent', uidl);
        t.ok((await page.eval("tinymce.get('body').getBody().textContent")).includes('before'), `${name}: the reply holds the mail`);
        await harmless(`${name} mail`);
        await edit(`${name} mail`);

        // without the sanitizer of the site before it
        if (name === 'page') {
            t.refuses('page policy base-uri refused');
            t.refuses("base-uri 'none'");
        }
        await page.eval(`tinymce.get('body').setContent(${JSON.stringify(`<p>straight</p>${body}`)})`);
        await page.eval('new Promise((done) => setTimeout(done, 100))');
        t.ok((await page.eval("tinymce.get('body').getBody().textContent")).includes('straight'), `${name}: the editor took it`);
        await harmless(`${name} put in`);
    }
    t.ok(refused() > 0, 'a remote picture was refused');
    t.ok(page.dialogs().length === 0, `no dialog was opened: ${page.dialogs()}`);
    t.ok(page.foreign().length === 0, `nothing was asked of another host: ${page.foreign()}`);

    // the checks above would notice: the page policy stops a handler and reports it, which fails the walk
    const stopped = t.refuses('page policy script-src-attr refused');
    t.refuses("'script-src 'self''");
    await page.eval(`tinymce.get('body').getBody().innerHTML = '<img src="data:," onerror="XSS()">'`);
    for (let i = 0; i < 100 && !stopped(); i++) await new Promise((resolve) => setTimeout(resolve, 50));
    t.ok(stopped() > 0 && !(await page.eval('window.xssRan === true')), 'a handler in the editor is stopped and reported');
    t.ok((await dangers()).startsWith('shown img onerror'), 'a handler in the editor is noticed');
};
