// The dialogs of the read page of the default theme: the headers, new contacts and senders to block.
module.exports = async (page, t) => {
    const post = (where, fields) => page.eval(`fetch(${JSON.stringify(where)}, { method: 'POST',
        body: new URLSearchParams(${JSON.stringify(fields)}) }).then((r) => r.text()).then(() => true)`);
    const uidl = async (folder, subject) => {
        const found = await page.eval(`fetch('messages.php?folder=${folder}').then((r) => r.text()).then((html) => {
            const row = [...new DOMParser().parseFromString(html, 'text/html').querySelectorAll('tr, [data-uidl]')]
                .filter((e) => e.textContent.includes(${JSON.stringify(subject)})).pop();
            return row?.dataset.uidl ?? row?.innerHTML.match(/readmsg\\(\\d+,'([0-9a-f]+)'/)?.[1];
        })`);
        if (!found) throw new Error(`${folder} does not list ${subject}`);
        return found;
    };
    const open = async (folder, id, more = '') => {
        await page.goto(`readmsg.php?folder=${folder}&uidl=${id}${more}`);
        await page.wait('document.fonts.ready.then(() => true)');
    };
    const show = async (id) => {
        if (id === 'tlHeaders') {
            await page.click('.tl-toolbar .dropdown > button');
            await page.wait("document.querySelector('.tl-toolbar .dropdown-menu.show') !== null");
        }
        await page.click(`[data-bs-target="#${id}"]`);
        await page.wait(`(() => {
            const e = document.querySelector('#${id}.show');
            return !!e && getComputedStyle(e).opacity === '1' && getComputedStyle(e.firstElementChild).transform === 'none';
        })()`);
    };
    const close = async (id) => {
        await page.click(`#${id} .btn-close`);
        await page.wait(`!document.querySelector('#${id}.show, #${id}[aria-modal], .modal-backdrop')`);
    };
    // sends the form and waits for the page that follows
    const save = async (id) => {
        await page.eval('window.tlOld = true');
        await page.click(`#${id} [type=submit]`);
        await page.wait("window.tlOld !== true && document.readyState === 'complete'");
    };
    const text = (selector) => page.eval(`document.querySelector(${JSON.stringify(selector)}).innerText.trim()`);
    // a dialog hides or scrolls what is too wide, so the page does not grow
    const fits = async (id, what) => {
        const cut = await page.eval(`[...document.querySelectorAll('#${id} .modal-content, #${id} .modal-body, #${id} .modal-body *')]
            .filter((e) => (e.clientWidth && e.scrollWidth > e.clientWidth + 1) || e.getBoundingClientRect().right > innerWidth)
            .map((e) => e.outerHTML.slice(0, 80)).join(' ')`);
        t.ok(cut === '', `${what} the dialog fits: ${cut}`);
        await t.fits();
    };
    const titles = { tlHeaders: 'Header', tlCatch: 'Add to address book', tlBlock: 'Block sender' };

    await page.login('default');
    const photo = await uidl('inbox', 'sum\u00e9 and photo');
    const prize = await uidl('inbox', 'You have won');

    t.expects('tracker.example/x.gif');     // refused by the policy of the body page
    for (const width of [1440, 390]) {
        await page.width(width);
        await open('inbox', photo);
        for (const [id, title] of Object.entries(titles)) {
            t.ok(await page.eval(`!document.querySelector('#${id}').checkVisibility()`), `at ${width} ${id} is closed at first`);
            const button = await page.eval(`(() => {
                const e = document.querySelector('[data-bs-target="#${id}"]');
                return [e.type, e.innerText.trim() || e.getAttribute('aria-label') || e.textContent.trim()];
            })()`);
            t.ok(button[0] === 'button' && button[1] === title, `at ${width} its button is named: ${button}`);
            await show(id);
            t.ok(await text(`#${id} .modal-title`) === title, `at ${width} ${id} has its title`);
            t.ok(await page.eval(`[...document.querySelectorAll('#${id} input[type=checkbox]')].every((e) => e.labels.length === 1 && e.labels[0].innerText.trim())`),
                `at ${width} every box of ${id} has a name`);
            await fits(id, `at ${width} ${id}:`);
            await page.shot(`dialog-${id}`);
            await close(id);
            const focus = await page.eval("document.activeElement.getAttribute('data-bs-target') ?? document.activeElement.getAttribute('aria-label')");
            t.ok(focus === (id === 'tlHeaders' ? 'More' : `#${id}`), `at ${width} closing ${id} gives the focus back: ${focus}`);
        }
    }
    await page.width(1440);

    // the headers, each on a line of its own
    await show('tlHeaders');
    const lines = (await text('#tlHeaders .modal-body')).split('\n');
    t.ok(lines.some((l) => /^Subject: /.test(l)) && lines.some((l) => /^From: .*zoe/i.test(l)), `the headers are shown as lines: ${lines.slice(0, 3)}`);
    await close('tlHeaders');

    // one contact of several
    const offered = (id) => page.eval(`[...document.querySelectorAll('#${id} .tl-mail')].map((e) => e.textContent.replace(/[<>\\s]/g, ''))`);
    const contacts = await offered('tlCatch');
    t.ok(contacts.includes('zoe@example.org') && contacts.length > 1, `the message has new contacts: ${contacts}`);
    const tick = (id, only) => page.eval(`document.querySelectorAll('#${id} .form-check').forEach((e) => {
        e.querySelector('input').checked = e.textContent.includes(${JSON.stringify(only)});
    })`);
    const isRead = (id) => page.eval(`location.pathname.endsWith('/readmsg.php') && new URLSearchParams(location.search).get('uidl') === '${id}'`);
    await show('tlCatch');
    await tick('tlCatch', 'nobody');
    await save('tlCatch');
    t.ok(await isRead(photo), 'with nobody ticked the message is shown again');
    t.ok((await offered('tlCatch')).join() === contacts.join(), 'and nobody is added');
    await show('tlCatch');
    await tick('tlCatch', 'zoe@example.org');
    await save('tlCatch');
    t.ok(await isRead(photo), 'saving a contact returns to the message');
    t.ok((await offered('tlCatch')).join() === contacts.filter((c) => c !== 'zoe@example.org').join(), 'the contact is no longer offered, the others are');
    t.ok(await page.eval("fetch('addressbook.php').then((r) => r.text()).then((html) => html.includes('zoe@example.org'))"), 'the address book has it');

    // the boxes are numbered: sent again, the number of the first would be somebody else
    await show('tlCatch');
    await tick('tlCatch', 'dan@example.org');
    await page.eval(`(() => {
        window.tlOld = true;
        const button = document.querySelector('#tlCatch [type=submit]');
        setTimeout(() => { button.click(); setTimeout(() => button.click(), 5); });
    })()`);
    await page.wait("window.tlOld !== true && document.readyState === 'complete'");
    await open('inbox', photo);
    const left = contacts.filter((c) => !['zoe@example.org', 'dan@example.org'].includes(c)).join();
    t.ok((await offered('tlCatch')).join() === left, `two clicks add the one that was ticked: ${await offered('tlCatch')} are left`);

    // another tab has added somebody since: the numbers on this page are old
    await show('tlCatch');
    await tick('tlCatch', 'carol@example.net');
    await post('catch.php', { folder: 'inbox', uidl: photo, 'ckaval[]': 0 });
    await save('tlCatch');
    t.ok((await offered('tlCatch')).join() === 'carol@example.net,fay@example.net', `an old number adds nobody else: ${await offered('tlCatch')} are left`);
    await show('tlCatch');
    await tick('tlCatch', 'carol@example.net');
    await save('tlCatch');
    t.ok((await offered('tlCatch')).join() === 'fay@example.net', 'and the page that follows adds the one that is ticked');

    // a sender
    await open('inbox', prize);
    t.ok((await offered('tlBlock')).join() === 'win@spam.example', 'the sender can be blocked');
    await show('tlBlock');
    await save('tlBlock');
    t.ok(await isRead(prize), 'blocking returns to the message');
    await show('tlBlock');
    t.ok(await text('#tlBlock .modal-body') === 'No address available', 'a blocked sender is not offered again');
    await page.shot('dialog-empty');
    await page.goto('preferences.php');
    await page.click('#tab-filters');
    await page.wait("document.querySelector('#pane-filters').checkVisibility()");
    const row = await page.eval(`[...document.querySelectorAll('#pane-filters tbody tr')].map((e) => e.innerText.replace(/\\s+/g, ' ').trim())
        .find((s) => s.includes('win@spam.example'))`);
    t.ok(/Delete/.test(row ?? ''), `the Filters tab has a filter that deletes: ${row}`);
    // or it would delete that message
    await page.eval(`(() => {
        window.tlOld = true;
        [...document.querySelectorAll('#pane-filters tbody tr')].find((e) => e.textContent.includes('win@spam.example')).querySelector('button').click();
    })()`);
    await page.wait("window.tlOld !== true && document.readyState === 'complete'");
    t.ok(await page.eval("!document.querySelector('#pane-filters').textContent.includes('win@spam.example')"), 'the filter is deleted again');

    // names and addresses made to mislead or to be too wide
    const far = `bank@bank.example.${'account-verification.'.repeat(5)}evil.example`;
    await post('newmsg.php', { todo: 'send', cc: '', bcc: '', subject: `Dialogs${'S'.repeat(300)}`, body: 'x', priority: 3, folder: 'inbox',
        to: `"${'N'.repeat(120)}" <n@example.org>, "Bank\u202E\u2069 Security" <moc.knab@evil.example>, "bank@bank.example ${'and more '.repeat(60)}" <long@evil.example>, ${far}` });
    const odd = await uidl('sent', 'DialogsSSS');
    for (const width of [1440, 390]) {
        await page.width(width);
        await open('sent', odd);
        const count = (await offered('tlCatch')).length;
        t.ok(count >= 4, `at ${width} the odd names are offered: ${count}`);
        for (const id of ['tlCatch', 'tlHeaders']) {
            await show(id);
            await fits(id, `at ${width}, with odd names, ${id}:`);
            await page.shot(`dialog-odd-${id}`);
            // the headers have such characters encoded; hostile.sh has some that are not
            if (id === 'tlCatch') {
                t.ok(await page.eval("!/[\\u202A-\\u202E\\u2066-\\u2069]/.test(document.querySelector('#tlCatch').textContent)"), `at ${width} no name turns text round`);
                const tall = await page.eval(`Math.max(...[...document.querySelectorAll('#tlCatch .form-check')].map((e) => {
                    return e.querySelector('.tl-mail').getBoundingClientRect().top - e.getBoundingClientRect().top;
                }))`);
                t.ok(tall < 90, `at ${width} the address stands close below the start of its name: ${tall}`);
                const whole = await page.eval(`[...document.querySelectorAll('#tlCatch .tl-mail')].every((e) => getComputedStyle(e).overflow === 'visible')`);
                t.ok(whole && (await offered(id)).includes(far), `at ${width} no address is cut`);
            }
            await close(id);
        }
    }

    // long words, and a text with an entity in it
    for (const lng of ['de_DE', 'bg_BG', 'hy_AM', 'it_IT', 'vi_VN', 'en_US']) {
        await open('sent', odd, `&lng=${lng}`);
        for (const id of ['tlCatch', 'tlBlock']) {
            await show(id);
            t.ok(await text(`#${id} .modal-title`) !== '' && !(await text(`#${id} .modal-body`)).includes('&'), `${id} has its texts in ${lng}`);
            await fits(id, `in ${lng} ${id}:`);
            await close(id);
        }
    }
};
