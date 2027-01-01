// What opens in a tab of its own: the links of a mail, an attachment that can be
// shown, the print page. And the page policy, which refuses a script in a page.
module.exports = async (page, t) => {
    await page.login();
    const address = (path) => `${page.site}/${path}`;

    // a mail with links that would stay in the frame, or take the whole page, and two files
    const sent = await page.eval(`(async () => {
        const send = async (url, body) => (await fetch(url, { method: 'POST', body })).text();
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 4;
        const png = await new Promise((done) => canvas.toBlob(done));
        for (const file of [new File(['attached text'], 'tab.txt', { type: 'text/plain' }), new File([png], 'tab.png', { type: 'image/png' })]) {
            const form = new FormData();
            form.append('userfile', file);
            await send('upload.php', form);
        }
        const mail = (subject, body, is_html) => send('newmsg.php', new URLSearchParams({ todo: 'send', to: 'alice@example.org',
            cc: '', bcc: '', subject, body, is_html, priority: 3, folder: 'inbox' }));
        const site = ${JSON.stringify(page.site)};
        await mail('LinksOut', '<p><a id="plain" href="' + site + '/folders.php?from=plain">one</a></p>'
            + '<p><a id="top" target="_top" href="' + site + '/folders.php?from=top">two</a></p>'
            + '<p><a id="self" target="_self" rel="opener" href="' + site + '/folders.php?from=self">three</a></p>'
            + '<p><a id="jump" target="_top" href="#end">down</a></p>' + '<p>filler</p>'.repeat(80)
            + '<p id="end">the end</p>', 'true');
        await mail('TextOut', 'see ' + site + '/folders.php?from=text', 'false');
        const list = new DOMParser().parseFromString(await (await fetch('messages.php?folder=sent')).text(), 'text/html');
        const rows = [...list.querySelectorAll('[data-uidl]')];
        return ['LinksOut', 'TextOut'].map((s) => rows.find((row) => row.textContent.includes(s))?.dataset.uidl);
    })()`);
    t.ok(sent.every(Boolean), `both mails are in Sent: ${sent}`);

    const frame = "document.querySelector('iframe[name=msgbody]')";
    const read = async (uidl) => {
        await page.goto(`readmsg.php?folder=sent&uidl=${uidl}`);
        await page.wait(`${frame}.contentDocument.readyState === 'complete' && ${frame}.contentWindow.location.pathname.endsWith('/show_body.php')`);
    };
    // where the link is on the screen, once it is scrolled into sight
    const spotOf = (selector) => page.eval(`(() => {
        const a = ${frame}.contentDocument.querySelector(${JSON.stringify(selector)});
        a.scrollIntoView({ block: 'center', behavior: 'instant' });
        const outer = ${frame}.getBoundingClientRect(), r = a.getClientRects()[0];
        return { x: outer.x + r.x + r.width / 2, y: outer.y + r.y + r.height / 2 };
    })()`);
    const follow = async (uidl, selector, from) => {
        await read(uidl);
        const spot = await spotOf(selector);
        let opened = '';
        try {
            opened = await page.opens(() => page.clickAt(spot));
        } catch (e) {
            opened = e.message;
        }
        t.ok(opened === address(`folders.php?from=${from}`), `the ${from} link opens its page in a new tab: ${opened}`);
        t.ok(page.url() === address(`readmsg.php?folder=sent&uidl=${uidl}`), `after the ${from} link the read page stays: ${page.url()}`);
        t.ok(await page.eval(`${frame}.contentWindow.location.pathname.endsWith('/show_body.php')`), `after the ${from} link the frame stays`);
    };
    for (const from of ['plain', 'top', 'self']) await follow(sent[0], `#${from}`, from);
    await follow(sent[1], 'a', 'text');

    // a jump within the mail stays on the page, and brings its goal into sight
    await read(sent[0]);
    const inSight = `(() => {
        const y = ${frame}.getBoundingClientRect().y + ${frame}.contentDocument.querySelector('#end').getBoundingClientRect().y;
        return y >= 0 && y < innerHeight;
    })()`;
    const jump = await spotOf('#jump');
    t.ok(!(await page.eval(inSight)), 'the goal of the jump starts out of sight');
    await page.clickAt(jump);
    let jumped = true;
    try {
        await page.wait(`${frame}.contentWindow.location.hash === '#end' && ${inSight}`);
    } catch (e) {
        jumped = e.message;
    }
    t.ok(jumped === true, `a jump within the mail stays in the frame: ${jumped}`);
    t.ok(page.url() === address(`readmsg.php?folder=sent&uidl=${sent[0]}`), `after the jump the read page stays: ${page.url()}`);

    await read(sent[0]);
    for (const name of ['tab.txt', 'tab.png']) {
        if (name === 'tab.png') {
            // Chrome's picture viewer styles itself, which the policy of download.php refuses
            t.refuses("default-src 'none'");
            t.refuses('style-src-attr refused inline');
        }
        const link = `.tl-attachment-meta a[title="${name}"]`;
        t.ok((await page.opens(() => page.click(link))).includes(`name=${name}`), `${name} is shown in a new tab`);
    }
    await page.click('.tl-toolbar .dropdown > button');
    await page.wait("document.querySelector('.tl-toolbar .dropdown-menu.show') !== null");
    t.ok((await page.opens(() => page.click('.tl-toolbar .dropdown-menu a[href^="printmsg.php"]'))).includes('printmsg.php?'),
        'the print page opens in a new tab');

    // last, as from here on a refused script is expected
    await page.goto('messages.php?folder=inbox');
    const refused = t.refuses('script-src-elem refused inline');
    t.refuses("'script-src 'self''");
    t.ok(await page.eval(`(() => {
        const s = document.createElement('script');
        s.textContent = 'window.ranInline = true';
        document.body.append(s);
        return window.ranInline !== true;
    })()`), 'a script written into a page does not run');
    await page.wait('true');
    await new Promise((resolve) => setTimeout(resolve, 200));
    t.ok(refused() > 0, 'and the page policy says so');
};
