// The message list of the default theme: select, mark, sort, move and open, wide and
// narrow, with long names and in several languages.
module.exports = async (page, t) => {
    const text = (selector) => page.eval(`document.querySelector(${JSON.stringify(selector)})?.innerText.trim() ?? ''`);
    const count = (selector) => page.eval(`document.querySelectorAll(${JSON.stringify(selector)}).length`);
    const shown = (selector) => page.eval(`(() => {
        const e = document.querySelector(${JSON.stringify(selector)});
        const r = e?.getBoundingClientRect();
        return !!e && e.checkVisibility({ visibilityProperty: true }) && r.left >= 0 && r.right <= innerWidth;
    })()`);
    const unread = async (folder) => Number(await page.eval(`document.querySelector('#tlRail a[href="process.php?folder=${folder}"] .tl-nav-count')?.textContent ?? 0`));
    // click what leads to another page, and wait for that one
    const follow = async (selector) => {
        await page.eval('window.before = true');
        await page.click(selector);
        await page.wait("window.before === undefined && document.readyState === 'complete'");
    };
    const post = (where, fields) => page.eval(`fetch(${JSON.stringify(where)}, { method: 'POST', body: new URLSearchParams(${JSON.stringify(fields)}) })
        .then((r) => r.text()).then(() => true)`);
    const save = (name) => post('preferences.php', { action: 'savePrefs', real_name: name, reply_to: 'bob@example.com', save_trash: 1,
        st_only_read: 1, save_sent: 1, rpp: 20, sig: '', timezone: 0, display_images: 1, editor_mode: 'text', refresh_time: 10, spamlevel: 0 });
    const send = (to, subject) => post('newmsg.php', { todo: 'send', to, cc: '', bcc: '', subject, body: 'x', priority: 3, folder: 'inbox' });
    // what a row holds is cut short on purpose, but nothing of it may leave the row
    const rowsFit = () => page.eval(`[...document.querySelectorAll('.tl-msg')].every((row) => {
        const box = row.getBoundingClientRect();
        return row.scrollWidth <= row.clientWidth && [...row.children].every((e) => e.getBoundingClientRect().right <= box.right);
    })`);
    const unnamed = () => page.eval(`[...document.querySelectorAll('main a, main button, main input:not([type=hidden]), main select')]
        .filter((e) => e.checkVisibility({ visibilityProperty: true }))
        .filter((e) => !(e.innerText?.trim() && e.tagName !== 'SELECT') && !e.getAttribute('aria-label')?.trim())
        .map((e) => e.outerHTML.slice(0, 120)).join(' ')`);
    const checkbox = '.tl-msg-check input';
    const named = (subject) => page.eval(`[...document.querySelectorAll('.tl-msg')]
        .find((e) => e.querySelector('.tl-msg-subject').innerText.trim() === ${JSON.stringify(subject)})?.dataset.uidl`);
    const rowOf = (uidl) => `[data-uidl="${uidl}"]`;

    await page.login('default');
    for (const width of [1440, 820, 390]) {
        await page.width(width);
        await page.goto('messages.php?folder=inbox');
        await page.wait('document.fonts.ready.then(() => true)');
        const rows = await count('.tl-msg');
        t.ok(rows === 3, `at ${width} three messages are listed, not ${rows}`);
        t.ok(await page.eval("document.querySelector('#tlRail .active').textContent.includes('Inbox')"), `at ${width} the rail marks the inbox`);
        t.ok((await text('.tl-summary')).startsWith('You have 3 messages, '), `at ${width} the page says how many there are`);
        t.ok(!(await shown('[data-tl-selcount]')), `at ${width} no count shows before anything is selected`);
        t.ok((await unnamed()) === '', `at ${width} every control has a name: ${await unnamed()}`);
        await t.fits();
        t.ok(await rowsFit(), `at ${width} the rows hold what is in them`);
        await page.shot('list');

        await page.click('[name=chkall]');
        t.ok(await count(`${checkbox}:checked`) === rows, `at ${width} select all checks every row`);
        t.ok(await count('.tl-msg.tl-selected') === rows, `at ${width} every row is marked`);
        t.ok(await shown('[data-tl-selcount]') && await text('[data-tl-selcount]') === String(rows), `at ${width} the count is the number of rows`);
        await page.click(checkbox);
        t.ok(await text('[data-tl-selcount]') === String(rows - 1), `at ${width} the count follows a single box`);
        t.ok(await page.eval("document.querySelector('[name=chkall]').indeterminate"), `at ${width} select all shows that some are selected`);
        await t.fits();
        await page.shot('list-selected');
        await page.click('[name=chkall]');
        await page.click('[name=chkall]');
        t.ok(await count(`${checkbox}:checked`) === 0 && !(await shown('[data-tl-selcount]')), `at ${width} select all clears every row`);
    }

    await page.width(1440);
    await page.goto('messages.php?folder=inbox');
    // another walk may have read it
    await page.click(`${rowOf(await named('You have won'))} ${checkbox}`);
    await follow('[name=decision][value=unmark]');
    const before = await unread('inbox');
    t.ok(before > 0 && before === await count('.tl-msg.tl-unread'), `the rail counts the unread rows: ${before}`);
    const uidl = await named('You have won'); // it asks for no receipt, which read.js needs unasked
    const row = rowOf(uidl);
    await page.click(`${row} ${checkbox}`);
    await follow('[name=decision][value=mark]');
    t.ok(await unread('inbox') === before - 1, 'Mark as read lowers the number in the rail');
    t.ok(await count(`${row}.tl-unread`) === 0, 'and its row is no longer marked unread');
    await page.click(`${row} ${checkbox}`);
    await follow('[name=decision][value=unmark]');
    t.ok(await unread('inbox') === before, 'Mark as unread raises it again');

    // long and odd content, and a folder that can be sorted on POP3 too
    const long = { subject: 'M'.repeat(300),from: 'F'.repeat(120), to: 'T'.repeat(120) };
    await save(long.from);
    await send(`"${long.to}" <alice@example.org>`, long.subject);
    await send('carol@example.net', 'Apples');
    await send('dan@example.net', 'Zebras');
    await post('folders.php', { newfolder: 'Listed' });
    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('messages.php?folder=Listed');
        t.ok((await page.eval("document.querySelector('main').innerText")).includes('No new messages in your Listed'), `at ${width} an empty folder says so`);
        t.ok(await count(`main [type=checkbox]`) === 0 && await count('main [name=decision]') === 0, `at ${width} it has nothing to select or do`);
        t.ok(await shown('main a[href^="process.php?folder=Listed"]'), `at ${width} it can be refreshed`);
        await t.fits();
        await page.shot('list-empty');
        await page.goto('messages.php?folder=sent');
        t.ok(await page.eval(`document.querySelector('main').innerText.includes('${long.to}')`), `at ${width} Sent shows the recipient`);
        await t.fits();
        t.ok(await rowsFit(), `at ${width} a long recipient stays in its row`);
    }

    await page.width(1440);
    await page.goto('messages.php?folder=sent');
    for (const subject of [long.subject, 'Apples', 'Zebras']) await page.click(`${rowOf(await named(subject))} ${checkbox}`);
    await page.eval("document.querySelector('[name=aval_folders]').value = 'Listed'");
    await follow('[name=decision][value=move]');
    await page.goto('messages.php?folder=Listed');
    t.ok(await count('.tl-msg') === 3, 'Move moves what is selected');

    // Characters that turn the text round, or that show as nothing, must not change what a row says.
    const odd = [
        { name: '\u202EknaB ruoY', subject: 'Odd-1 \u202Egpj.exe', from: 'knaB ruoY', shows: 'Odd-1 gpj.exe' },
        { name: `bank${'\u2003'.repeat(40)}end`, subject: `Odd-2${'\u00a0'.repeat(40)}end`, from: 'bank end', shows: 'Odd-2 end' },
        { name: '\u3164', subject: 'Odd-3 \u2066x\u2069', from: '[Sender unknown]', shows: 'Odd-3 x' },
        { name: '\u200B', subject: '\u200B', from: '[Sender unknown]', shows: '[No subject]' },
    ];
    await post('folders.php', { newfolder: 'Odd' });
    for (const { name, subject } of odd) {
        await save(name);
        await send('alice@example.org', subject);
        // the newest is the one just sent
        await page.goto('process.php?folder=sent&pag=1&sortby=date&sortorder=DESC');
        const sent = await page.eval(`[...document.querySelectorAll('.tl-msg')].find((e) =>
            e.querySelector('.tl-msg-subject').textContent.includes(${JSON.stringify(subject.slice(0, 5))})
            || ['', '\\u200B', '[No subject]'].includes(e.querySelector('.tl-msg-subject').textContent.trim()))?.dataset.uidl`);
        await post('process.php', { decision: 'move', aval_folders: 'Odd', start_pos: 0, end_pos: 20, folder: 'sent', [`msg_${sent}`]: 1 });
    }
    await page.goto('messages.php?folder=Odd');
    const said = await page.eval(`[...document.querySelectorAll('.tl-msg')].map((e) => ['.tl-msg-from', '.tl-msg-subject'].map((s) => {
        const link = e.querySelector(s + ' a');
        return { shown: link.textContent, title: link.title, apart: link.children.length === 1 && link.firstElementChild.tagName === 'BDI' };
    }))`);
    t.ok(said.length === odd.length, `the four odd messages are listed, not ${said.length}`);
    for (const { from, shows } of odd) {
        t.ok(said.some(([who, what]) => who.shown.trim() === from && who.title.trim() === from && what.shown.trim() === shows && what.title.trim() === shows),
            `a row says "${from}", "${shows}": ${JSON.stringify(said)}`);
    }
    t.ok(said.flat().every((e) => e.apart), 'the direction of each text is its own');
    await page.goto('messages.php?folder=Listed');

    const first = () => text('.tl-msg-subject');
    // the order is kept for the account; the marked heading's link has the other one
    const order = await page.eval(`(() => {
        const heading = document.querySelector('.tl-msghead [aria-sort]');
        const to = new URL(heading.href);
        to.searchParams.set('sortorder', heading.ariaSort === 'ascending' ? 'ASC' : 'DESC');
        return to.href;
    })()`);
    const sorted = () => page.eval("[...document.querySelectorAll('.tl-msghead [aria-sort]')].map((e) => e.innerText.trim() + ' ' + e.ariaSort).join()");
    await follow('.tl-msghead a[href*="sortby=subject"]');
    t.ok(await sorted() === 'Subject ascending', `sorting by Subject marks that heading: ${await sorted()}`);
    t.ok(await first() === 'Apples', 'and sorts the rows');
    await follow('.tl-msghead a[href*="sortby=subject"]');
    t.ok(await sorted() === 'Subject descending' && await first() === 'Zebras', 'the same heading turns the order round');

    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('messages.php?folder=Listed');
        // a long sender comes back from its encoded header in parts, with spaces between them
        t.ok(await page.eval(`[...document.querySelectorAll('.tl-msg')].some((e) => e.querySelector('.tl-msg-subject').innerText.trim() === '${long.subject}'
            && e.querySelector('.tl-msg-from').innerText.replace(/\\s/g, '') === '${long.from}')`),
        `at ${width} the long subject and sender are there`);
        await t.fits();
        t.ok(await rowsFit(), `at ${width} a long subject and sender stay in their row`);
        await page.shot('list-long');
    }
    await page.click('main [data-bs-toggle=dropdown]');
    await page.wait("document.querySelector('main .dropdown-menu.show') !== null");
    t.ok(await count('main .dropdown-menu a') === 4 && await shown('main .dropdown-menu'), 'the narrow page has the four orders in a menu');
    t.ok((await text('main .dropdown-menu .active')) === 'Subject', 'the menu marks the one in use');
    await page.shot('list-sort');
    await follow('main .dropdown-menu a[href*="sortby=size"]');
    t.ok((await page.url()).includes('/messages.php'), 'the menu sorts the list');
    t.ok(await page.eval("document.querySelector('main .dropdown-menu .active').textContent.trim() === 'Size'"), 'by the chosen order');

    for (const lng of ['de_DE', 'fr_FR', 'bg_BG', 'hy_AM', 'nl_NL', 'tr_TR', 'vi_VN', 'en_US']) {
        for (const width of [820, 390]) {
            await page.width(width);
            await page.goto(`messages.php?folder=inbox&lng=${lng}`);
            await page.click('[name=chkall]');
            t.ok((await unnamed()) === '', `every control has a name in ${lng}: ${await unnamed()}`);
            await t.fits();
            t.ok(await rowsFit(), `the rows fit in ${lng}`);
            await page.shot(`list-${lng}`);
        }
    }

    // the name leads to a new message, the rest of the row to this one
    await page.width(390);
    await page.goto('messages.php?folder=inbox');
    await follow(`${row} .tl-msg-from a`);
    t.ok(await page.eval("location.pathname.endsWith('/newmsg.php')"), 'the sender leads to a new message');
    await page.goto('messages.php?folder=inbox');
    await follow(`${row} .tl-msg-subject a`);
    t.ok(await page.eval(`location.pathname.endsWith('/readmsg.php') && location.search.includes('uidl=${uidl}')`), 'the subject opens the message');

    // leave the account as it was
    await page.width(1440);
    await page.goto(order);
    await page.goto('folders.php');
    await follow('main a[href^="folders.php?delfolder=Listed"]');
    await follow('main a[href^="folders.php?delfolder=Odd"]');
    await save('Bob');
};
