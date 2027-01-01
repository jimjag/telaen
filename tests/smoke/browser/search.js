// The search page of the refresh theme: the form, the header box, what is found and what is not,
// wide and narrow, with long names and in several languages.
module.exports = async (page, t) => {
    const text = (selector) => page.eval(`document.querySelector(${JSON.stringify(selector)})?.innerText.trim() ?? ''`);
    const count = (selector) => page.eval(`document.querySelectorAll(${JSON.stringify(selector)}).length`);
    // do what leads to another page, and wait for that one
    const follow = async (act) => {
        await page.eval('window.before = true');
        await act();
        await page.wait("window.before === undefined && document.readyState === 'complete'");
        await page.wait('document.fonts.ready.then(() => true)');
    };
    const post = (where, fields) => page.eval(`fetch(${JSON.stringify(where)}, { method: 'POST', body: new URLSearchParams(${JSON.stringify(fields)}) })
        .then((r) => r.text()).then(() => true)`);
    const save = (name) => post('preferences.php', { action: 'savePrefs', real_name: name, reply_to: 'bob@example.com', save_trash: 1,
        st_only_read: 1, save_sent: 1, rpp: 20, sig: '', timezone: 0, display_images: 1, editor_mode: 'text', refresh_time: 10, spamlevel: 0 });
    const send = (subject, body) => post('newmsg.php', { todo: 'send', to: 'alice@example.org', cc: '', bcc: '', subject, body, priority: 3, folder: 'inbox' });
    const search = async (fields, lng = '') => {
        await page.goto(`search.php${lng && `?lng=${lng}`}`);
        for (const [name, value] of Object.entries(fields)) await page.type(`main [name=${name}]`, value);
        await follow(() => page.click('main form [type=submit]'));
    };
    const headerSearch = async (scope, value) => {
        await page.goto('folders.php');
        await page.type('.tl-topsearch input', value);
        await page.eval(`(() => {
            const select = document.querySelector('.tl-topsearch select');
            select.value = '${scope}';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        })()`);
        await follow(() => page.click('.tl-topsearch [type=submit]'));
    };
    const found = () => page.eval("[...document.querySelectorAll('main .tl-msg')].map((e) => e.dataset.uidl).join()");
    const rowsFit = () => page.eval(`[...document.querySelectorAll('.tl-msg')].every((row) => {
        const box = row.getBoundingClientRect();
        return row.scrollWidth <= row.clientWidth && [...row.children].every((e) => e.getBoundingClientRect().right <= box.right);
    })`);
    const unnamed = () => page.eval(`[...document.querySelectorAll('main a, main button, main input:not([type=hidden])')]
        .filter((e) => e.checkVisibility({ visibilityProperty: true }))
        .filter((e) => !e.innerText?.trim() && !e.getAttribute('aria-label')?.trim() && ![...e.labels ?? []].some((l) => l.innerText.trim()))
        .map((e) => e.outerHTML.slice(0, 120)).join(' ')`);
    const nothing = 'No messages matching your criteria have been found';

    await page.login('refresh');
    const long = { folder: 'L'.repeat(60), subject: `Harbour ${'M'.repeat(300)}`, name: `Seeker ${'F'.repeat(120)}` };
    await save('Seeker');
    await send('Harbour dues', 'The crane is free on Monday.');
    await send('Harbour plan', 'Nothing new.');
    await save(long.name);
    await send(long.subject, 'x');
    await post('folders.php', { newfolder: long.folder });
    const idIn = async (folder, subject) => {
        await page.goto(`messages.php?folder=${folder}`);
        return page.eval(`[...document.querySelectorAll('.tl-msg')]
            .find((e) => e.querySelector('.tl-msg-subject').innerText.trim() === '${subject}')?.dataset.uidl ?? ''`);
    };
    const dues = await idIn('sent', 'Harbour dues');
    const plan = await idIn('sent', 'Harbour plan');
    const change = (decision, ...uidls) => post('process.php', { decision, aval_folders: long.folder, start_pos: 0, end_pos: 20, folder: 'sent',
        ...Object.fromEntries(uidls.map((uidl) => [`msg_${uidl}`, 1])) });
    await page.goto(`readmsg.php?folder=sent&uidl=${dues}`); // on IMAP only the text of an opened message is searched
    await change('mark', dues);
    await change('unmark', plan);
    await change('move', await idIn('sent', long.subject));
    const far = await idIn(long.folder, long.subject); // IMAP gives a moved message a new one
    t.ok(dues && plan && far, 'two messages are in Sent and one in its folder');

    for (const width of [1440, 820, 390]) {
        await page.width(width);
        await page.goto('search.php');
        await page.wait('document.fonts.ready.then(() => true)');
        t.ok(await text('h1') === 'Search', `at ${width} the page has its title`);
        t.ok(await page.eval("document.querySelector('#tlRail .active')?.textContent.trim() === 'Search'"), `at ${width} the rail marks Search`);
        t.ok(await page.eval(`/looking for\\.\\n\\s*Only read/.test(document.querySelector('main').innerText)`), `at ${width} the explanation has two lines`);
        t.ok(await count('main form input[type=text]') === 3, `at ${width} there are three fields`);
        t.ok(await count('.tl-msg') === 0 && !(await text('main')).includes(nothing), `at ${width} nothing is listed or missed before a search`);
        t.ok((await unnamed()) === '', `at ${width} every control has a name: ${await unnamed()}`);
        await t.fits();
        await page.shot('search');

        await search({ srcSubject: 'harbour' });
        t.ok((await found()).split(',').sort().join() === [dues, plan, far].sort().join(), `at ${width} the three messages are found: ${await found()}`);
        t.ok(await page.eval("document.querySelector('main [name=srcSubject]').value") === 'harbour', `at ${width} the field keeps what was asked`);
        t.ok(await page.eval(`[...document.querySelectorAll('.tl-msg')].find((e) => e.dataset.uidl === '${far}').querySelector('.tl-msg-folder').innerText.trim()`) === long.folder,
            `at ${width} a row names its folder`);
        t.ok(await count(`[data-uidl="${plan}"].tl-unread .bi-envelope-fill`) === 1, `at ${width} an unread message is marked`);
        t.ok(await count(`[data-uidl="${dues}"]:not(.tl-unread) .bi-envelope-open`) === 1, `at ${width} a read one is not`);
        t.ok((await unnamed()) === '', `at ${width} every control in the list has a name: ${await unnamed()}`);
        await t.fits();
        t.ok(await rowsFit(), `at ${width} a long subject, sender and folder stay in their row`);
        await page.shot('search-found');

        await search({ srcSubject: 'no-such-thing' });
        t.ok((await text('main')).includes(nothing) && await count('.tl-msg') === 0, `at ${width} a search without a result says so`);
        t.ok(await count('.tl-msghead') === 0, `at ${width} it has no headings`);
        await t.fits();
        await page.shot('search-none');
    }

    // the header box, whose scope names the field, finds what the page finds
    await page.width(1440);
    const asked = { srcFrom: ['seeker', [dues, plan, far]], srcSubject: ['dues', [dues]], srcBody: ['crane monday', [dues]] };
    for (const [field, [words, expected]] of Object.entries(asked)) {
        await search({ [field]: words });
        const byPage = await found();
        t.ok(byPage.split(',').sort().join() === expected.sort().join(), `${field} finds ${expected.length}: ${byPage}`);
        await headerSearch(field, words);
        t.ok(await found() === byPage, `the header box finds the same by ${field}: ${await found()}`);
        t.ok(await page.eval(`document.querySelector('main [name=${field}]').value`) === words, `and the page shows it in ${field}`);
    }

    for (const width of [1440, 390]) {
        await page.width(width);
        await search({ srcSubject: 'harbour' });
        // the link of the subject covers the rest of the row, but for the sender and the folder
        t.ok(await page.eval(`(() => {
            const row = document.querySelector('[data-uidl="${dues}"]');
            row.scrollIntoView({ block: 'center', behavior: 'instant' });
            const r = row.querySelector('.tl-msg-date').getBoundingClientRect();
            return document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2).closest('a') === row.querySelector('.tl-msg-subject a');
        })()`), `at ${width} the date leads to the message too`);
        await follow(() => page.click(`[data-uidl="${dues}"] .tl-msg-subject a`));
        t.ok(await page.eval(`location.pathname.endsWith('/readmsg.php') && location.search.includes('uidl=${dues}')`), `at ${width} the row opens the message`);
        t.ok((await text('main')).includes('Harbour dues'), `at ${width} and it is that one`);
        await search({ srcSubject: 'harbour' });
        await follow(() => page.click(`[data-uidl="${far}"] .tl-msg-folder`));
        t.ok(await page.eval(`location.pathname.endsWith('/messages.php') && new URLSearchParams(location.search).get('folder') === '${long.folder}'`),
            `at ${width} the folder opens: ${await page.url()}`);
    }

    // it_IT has entities in these strings, fr_FR bold text that does not end, others a line break written in another way or none
    const markup = /&\w+;|<\/?[a-z]/i;
    for (const lng of ['it_IT', 'de_DE', 'fr_FR', 'bg_BG', 'hy_AM', 'nl_NL', 'tr_TR', 'vi_VN', 'ja_JP', 'en_US']) {
        for (const width of [820, 390]) {
            await page.width(width);
            await search({ srcSubject: 'harbour' }, lng);
            t.ok(await count('.tl-msg') === 3, `the rows are listed in ${lng}`);
            t.ok(!markup.test(await text('main')), `no markup shows in ${lng}: ${(await text('main')).slice(0, 200)}`);
            t.ok((await unnamed()) === '', `every control has a name in ${lng}: ${await unnamed()}`);
            await t.fits();
            t.ok(await rowsFit(), `the rows fit in ${lng}`);
            await page.shot(`search-${lng}`);
        }
        await search({ srcSubject: 'no-such-thing' });
        t.ok((await text('main > :last-child')) !== '' && !markup.test(await text('main')), `a search without a result says so in ${lng}`);
        await t.fits();
    }

    // a folder whose name counts as false
    await page.width(1440);
    await send('Pier nought', 'x');
    await post('folders.php', { newfolder: '0' });
    await post('process.php', { decision: 'move', aval_folders: '0', start_pos: 0, end_pos: 20, folder: 'sent', [`msg_${await idIn('sent', 'Pier nought')}`]: 1 });
    for (const open of ['inbox', 'sent']) {
        await page.goto('search.php');
        await page.eval(`document.querySelector('main form').action = 'search.php?folder=${open}'`);
        await page.type('main [name=srcSubject]', 'nought');
        await follow(() => page.click('main form [type=submit]'));
        t.ok(await count('.tl-msg') === 1, `with ${open} open, the message in folder 0 is found`);
        t.ok(await text('.tl-msg .tl-msg-folder') === '0' && await count('.tl-msg .tl-msg-size') === 0, `with ${open} open, its row names folder 0`);
        t.ok(await count('.tl-msg a.tl-msg-folder[href="messages.php?folder=0"]') === 1, `with ${open} open, its row links to folder 0`);
        t.ok((await text('.tl-msg-from')).startsWith('Seeker'), `with ${open} open, its row shows the sender: ${await text('.tl-msg-from')}`);
    }

    // leave the account as it was
    await page.goto('folders.php');
    await follow(() => page.click('main a[href^="folders.php?delfolder=0&"]'));
    await follow(() => page.click(`main a[href^="folders.php?delfolder=${long.folder}"]`));
    await save('Bob');
};
