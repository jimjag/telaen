// The read page of the refresh theme: the frame of the body, remote images, the attachments,
// the actions, and the question whether to send a receipt.
const fs = require('fs');
const path = require('path');

const spool = path.join(process.argv[3], 'spool');
const long = { subject: 'S'.repeat(300), name: 'N'.repeat(120), receiptTo: "pat.o'neil@example.com" };

module.exports = async (page, t) => {
    const post = (where, fields) => page.eval(`fetch(${JSON.stringify(where)}, { method: 'POST',
        body: new URLSearchParams(${JSON.stringify(fields)}) }).then((r) => r.text()).then(() => true)`);
    // the row of the message in the list of either theme names its uidl
    const uidl = async (folder, subject) => {
        const found = await page.eval(`fetch('messages.php?folder=${folder}').then((r) => r.text()).then((html) => {
            const row = [...new DOMParser().parseFromString(html, 'text/html').querySelectorAll('tr, [data-uidl]')]
                .filter((e) => e.textContent.includes(${JSON.stringify(subject.slice(0, 20))})).pop();
            return row?.dataset.uidl ?? row?.innerHTML.match(/readmsg\\(\\d+,'([0-9a-f]+)'/)?.[1];
        })`);
        if (!found) throw new Error(`${folder} does not list ${subject.slice(0, 30)}`);
        return found;
    };
    const open = async (folder, id, more = '') => {
        await page.goto(`readmsg.php?folder=${folder}&uidl=${id}${more}`);
        await page.wait('document.fonts.ready.then(() => true)');
    };
    const prefs = (name, replyTo) => post('preferences.php', { action: 'savePrefs', real_name: name, reply_to: replyTo,
        save_trash: 1, st_only_read: 0, save_sent: 1, rpp: 20, sig: '', timezone: '-0300', display_images: 1, editor_mode: 'text',
        refresh_time: 10, spamlevel: 0 });
    const mail = (subject, body, more = {}) => post('newmsg.php', { todo: 'send', to: 'alice@example.org', cc: '', bcc: '',
        subject, body, priority: 3, folder: 'inbox', ...more });
    const frame = () => page.eval(`(() => {
        const f = document.querySelector('iframe[name=msgbody]');
        const d = f.contentDocument;
        const all = d.createRange();
        all.selectNodeContents(d.body);
        // without the scroll bar of a message that is too wide
        return { height: d.scrollingElement.clientHeight, document: d.documentElement.scrollHeight, content: all.getBoundingClientRect().bottom };
    })()`);
    // the document is never less high than its frame, so its content is measured too
    const frameFits = async (what) => {
        const { height, document, content } = await frame();
        t.ok(Math.abs(height - document) <= 4 && height >= content && height - content <= 40,
            `${what} the frame is as high as the message: ${height}, document ${document}, content ${content}`);
        return height;
    };
    const unnamed = () => page.eval(`[...document.querySelectorAll('main a, main button, main select, main iframe')]
        .filter((e) => e.checkVisibility({ visibilityProperty: true }))
        .filter((e) => !(e.innerText?.trim() && e.tagName !== 'SELECT') && !e.getAttribute('aria-label')?.trim() && !e.title.trim())
        .map((e) => e.outerHTML.slice(0, 120)).join(' ')`);

    // Characters that turn the order of the text round, or make room, must not change what stands beside them.
    const looksTrue = async () => {
        const turn = '\u202E';
        const out = '\u2069\u202E';       // ends an isolate first
        const hebrew = '\u05D1\u05E0\u05E7';   // turns a number that follows it
        const pad = '\u00a0\u2003'.repeat(500);
        const send = async (subject, name, fields = {}) => {
            await prefs(name, 'moc.knab@evil.com');
            await mail(subject, 'x', fields);
            return uidl('sent', subject.slice(0, 5));
        };
        const turned = [];
        for (const [i, c] of [turn, out, hebrew].entries()) {
            turned.push(await send(`Turn${i}${c}`, `Bank Security${c}`,
                { to: `"To${c}" <moc.knab@evil.com>, 2nd@example.org`, cc: `"Cc${c}" <moc.cc@evil.com>, 4th@example.org` }));
        }
        const paddedSubject = await send(`Pad-1${pad}From: bank@example.org`, 'Bob');
        const paddedName = await send('Pad-2', `bank@example.org${pad}x`);
        const longName = await send('Pad-3', `bank@example.org${' and more'.repeat(200)}`);
        const longAddress = `security@bank.example.${'account-verification-service.'.repeat(4)}evil.example`;
        await prefs('', longAddress);
        await mail('Alone', 'x');
        const alone = await uidl('sent', 'Alone');
        await prefs('Bob', 'bob@example.com');

        for (const width of [1440, 390]) {
            await page.width(width);
            for (const id of turned) {
                await open('sent', id);
                // each line is drawn from left to right, as it is stored
                const wrong = await page.eval(`(() => {
                    const wrong = [];
                    const walk = document.createTreeWalker(document.querySelector('.tl-read'), NodeFilter.SHOW_TEXT);
                    let last, block;
                    while (walk.nextNode()) {
                        const text = walk.currentNode.data;
                        const inside = walk.currentNode.parentNode.closest('h1, dt, dd, a, small');
                        const line = inside?.closest('dd') ?? inside;
                        if (line !== block) last = undefined;
                        block = line;
                        for (let i = 0; i < text.length; i++) {
                            if (!/[\\w@.:<>;,]/.test(text[i])) continue;
                            const r = document.createRange();
                            r.setStart(walk.currentNode, i);
                            r.setEnd(walk.currentNode, i + 1);
                            const box = r.getBoundingClientRect();
                            if (last && Math.abs(box.top - last.top) < 3 && box.left < last.left) { wrong.push(line.textContent.trim()); break; }
                            last = box;
                        }
                    }
                    return wrong;
                })()`);
                t.ok(wrong.length === 0, `at ${width} nothing is drawn backwards: ${JSON.stringify(wrong)}`);
                const titles = await page.eval(`[...document.querySelectorAll('.tl-read [title]')].map((e) => e.title).filter((s) => /[\u202A-\u202E\u2066-\u2069]/.test(s))`);
                t.ok(titles.length === 0, `at ${width} no title can be drawn backwards: ${JSON.stringify(titles)}`);
                await page.shot(`read-turned-${turned.indexOf(id)}`);
            }
            for (const [what, id, address] of [['subject', paddedSubject, 'moc.knab@evil.com'], ['name', paddedName, 'moc.knab@evil.com'],
                ['name that is long', longName, 'moc.knab@evil.com']]) {
                await open('sent', id);
                const place = await page.eval(`(() => {
                    const e = [...document.querySelectorAll('.tl-heads dd:nth-of-type(1) .text-secondary')].find((e) => e.textContent.includes('${address}'));
                    const r = e?.getBoundingClientRect();
                    return r && { bottom: r.bottom, seen: e.contains(document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)) };
                })()`);
                t.ok(place && place.seen && place.bottom < 400, `at ${width} a padded ${what} leaves the address in sight: ${JSON.stringify(place)}`);
                await t.fits();
                await page.shot(`read-padded-${what.replaceAll(' ', '-')}`);
            }
            await open('sent', alone);
            const end = await page.eval(`(() => {
                const e = document.querySelector('.tl-from-name');
                const w = document.createTreeWalker(e, NodeFilter.SHOW_TEXT);
                while (w.nextNode() && !w.currentNode.data.trim());
                const text = w.currentNode.data;
                const r = document.createRange();
                r.setStart(w.currentNode, text.length - 1);
                r.setEnd(w.currentNode, text.length);
                const box = r.getBoundingClientRect();
                return { text, seen: e.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2)),
                    cut: [e, e.parentNode].some((p) => getComputedStyle(p).overflow !== 'visible') };
            })()`);
            t.ok(end.text === longAddress && end.seen && !end.cut, `at ${width} an address that stands alone is shown to its end: ${JSON.stringify(end)}`);
            await t.fits();
            await page.shot('read-alone');
            await open('sent', paddedSubject);
            t.ok(await page.eval(`(() => {
                const h = document.querySelector('h1');
                h.scrollTop = 1e6;
                return h.scrollTop > 0 && h.scrollTop + h.clientHeight >= h.scrollHeight - 1 && h.scrollWidth <= h.clientWidth;
            })()`), `at ${width} the rest of a long subject can be scrolled to`);
        }
        await page.width(1440);
    };

    await page.login('refresh');

    // a receipt is asked for once, and sent
    const lunch = await uidl('inbox', 'Lunch on Friday?');
    const receipts = () => fs.readdirSync(spool).filter((f) => /^Subject: Read: Lunch/m.test(fs.readFileSync(path.join(spool, f), 'latin1')));
    await open('inbox', lunch);
    t.ok(page.dialogs().length === 1 && page.dialogs()[0].includes('Send one to alice@example.org?'),
        `the first opening asks whether to send a receipt: ${page.dialogs()}`);
    for (let i = 0; i < 100 && !receipts().length; i++) await new Promise((resolve) => setTimeout(resolve, 50));
    t.ok(receipts().length === 1, 'a yes sends the receipt');
    await open('inbox', lunch);
    t.ok(page.dialogs().length === 1, `the second opening does not ask, and nothing went wrong: ${page.dialogs()}`);
    t.ok(await page.eval("document.querySelector('#tlRail .active').textContent.includes('Inbox')"), 'the rail marks the inbox');

    // the picture of a tracker: refused at first, asked for by the link
    const photo = await uidl('inbox', 'sum\u00e9 and photo');
    const tracker = 'tracker.example/x.gif';
    t.expects(tracker);
    for (const width of [1440, 390]) {
        await page.width(width);
        await open('inbox', photo);
        t.ok(await page.eval("document.querySelector('h1').innerText === 'R\u00e9sum\u00e9 and photo'"), `at ${width} the page has the subject`);
        t.ok(await frameFits(`at ${width}`) < 600, `at ${width} a short message has a short frame`);
        t.ok(await page.eval("getComputedStyle(document.querySelector('iframe').contentDocument.body).color === 'rgb(20, 35, 45)'"),
            `at ${width} the message has the colour of the theme`);
        t.ok(await page.eval(`(() => {
            const a = [...document.querySelectorAll('.tl-attachments a')].filter((e) => e.textContent.trim());
            return a.length === 2 && a.every((e) => e.target === '_blank' && e.rel === 'noopener');
        })()`), `at ${width} a picture and a text open in a tab of their own`);
        t.ok((await unnamed()) === '', `at ${width} every control has a name: ${await unnamed()}`);
        t.ok(await page.eval("(() => { const h = document.querySelector('h1'); return h.scrollHeight <= h.clientHeight; })()"), `at ${width} a short subject has no scroll bar`);
        await t.fits();
        await page.shot('read');

        await page.click('.tl-toolbar .dropdown > button');
        await page.wait("document.querySelector('.tl-toolbar .dropdown-menu.show') !== null");
        t.ok(await page.eval(`['printmsg.php?', 'download.php?'].every((where) =>
            [...document.querySelectorAll('.tl-toolbar .dropdown-menu a')].some((a) => a.getAttribute('href').startsWith(where)))`),
        `at ${width} the menu has Print and Download`);
        await t.fits();
        await page.shot('read-menu');
        await page.click('.tl-toolbar .dropdown > button');

        if (width === 1440) t.ok(!page.requested(tracker), 'the remote picture is not asked for');
        const before = await page.eval('scrollY');
        await page.click('.tl-notice a');
        await page.wait("!document.querySelector('.tl-notice').checkVisibility()");
        await page.wait("document.querySelector('iframe').contentWindow.location.search.includes('images=1') && document.querySelector('iframe').contentDocument.readyState === 'complete'");
        t.ok(page.requested(tracker), `at ${width} the link asks for the remote picture`);
        t.ok(await page.eval('scrollY') >= before && page.url().includes('readmsg.php'), `at ${width} the page stays`);
        await frameFits(`at ${width}, with its pictures,`);
    }

    // long words, a long message, and a sender that is asked about after the session has ended
    for (const newfolder of ['Reading', 'Asking']) await post('folders.php', { newfolder });
    await prefs(long.name, long.receiptTo);
    await mail(long.subject, 'x', { requireReceipt: 1 });
    await prefs('Bob', 'bob@example.com');
    await mail('Tall', Array.from({ length: 120 }, (_, i) => `Line ${i}, with enough words that it takes more than one line on a narrow screen.`).join('\n'));
    await mail('Go away', 'x');
    const ids = {};
    for (const [subject, folder] of [[long.subject, 'Asking'], ['Tall', 'Reading'], ['Go away', 'Reading']]) {
        await post('process.php', { decision: 'move', aval_folders: folder, start_pos: 0, end_pos: 20, folder: 'sent',
            [`msg_${await uidl('sent', subject)}`]: 1 });
        ids[subject] = await uidl(folder, subject);
    }

    await page.width(1440);
    await open('Reading', ids.Tall);
    const wide = await frameFits('at 1440');
    t.ok(wide > 1000, 'a tall message has a tall frame');
    await page.eval('scrollTo(0, 700)');
    await page.width(390);
    await page.wait(`document.querySelector('iframe').clientHeight > ${wide} + 100`);
    await frameFits('made narrower,');
    await page.width(1440);
    await page.wait(`Math.abs(document.querySelector('iframe').clientHeight - ${wide}) <= 4`);
    await frameFits('made wider,');
    t.ok(await page.eval('scrollY') > 0, 'the page stays where it was scrolled to');

    // a picture that is made narrower keeps its shape; a line, and one that is not there, keep their height
    await page.eval("document.querySelector('iframe').style.height = '9000px'");     // room, so that no scroll bar comes
    const icon = 'inc/themes/refresh/images/touch-icon.png';
    for (const [what, src, width, height, room] of [['wide', icon, 2000, 1000], ['wide, missing', 'data:image/gif,x', 2000, 1000],
        ['flat', icon, 600, 10], ['flat, missing', 'data:image/gif,x', 600, 10], ['wide, in a table,', icon, 2000, 1000, 'table']]) {
        const size = await page.eval(`new Promise((done) => {
            const d = document.querySelector('iframe').contentDocument;
            const i = d.createElement('img');
            i.onload = i.onerror = () => done([i.offsetWidth, i.offsetHeight]);
            i.alt = 'image';
            i.width = ${width};
            i.height = ${height};
            i.src = '${src}';
            if (${!!room}) {
                d.body.insertAdjacentHTML('beforeend', '<table width="100%"><tr><td></td></tr></table>');
                d.querySelector('table:last-of-type td').append(i);
            } else {
                d.body.append(i);
            }
        })`);
        t.ok(size[0] <= 720 && Math.abs(size[1] - size[0] * height / width) <= (room ? 5 : 1), `a ${what} picture is not distorted: ${size}`);
    }

    // a width that is no number leaves the height as the mail gives it
    for (const width of ['auto', '']) {
        const size = await page.eval(`new Promise((done) => {
            const d = document.querySelector('iframe').contentDocument;
            const i = d.createElement('img');
            i.onload = () => done([i.offsetWidth, i.offsetHeight].join('x'));
            i.setAttribute('width', '${width}');
            i.setAttribute('height', '40');
            i.src = '${icon}';
            d.body.append(i);
        })`);
        t.ok(size === '40x40', `a picture with width="${width}" and height="40" is 40 high: ${size}`);
    }

    await looksTrue();

    // the actions
    for (const [type, starts] of [['reply', 'Re: Tall'], ['replyall', 'Re: Tall'], ['forward', 'Fw: Tall']]) {
        await open('Reading', ids.Tall);
        await page.click(`[name=rtype][value=${type}]`);
        await page.wait("location.pathname.endsWith('/newmsg.php') && document.readyState === 'complete'");
        const subject = await page.eval("document.querySelector('[name=subject]').value");
        t.ok(subject.toLowerCase() === starts.toLowerCase(), `${type} starts a message: ${subject}`);
    }
    const asked = page.dialogs().length;
    await open('Reading', ids['Go away'], '&pag=1');
    page.answerNext(() => false);
    await page.click('button[name=decision][value=delete]');
    t.ok(page.dialogs().length === asked + 1 && page.dialogs()[asked].includes('Do you really want to delete'), 'Delete asks first');
    await uidl('Reading', 'Go away');
    t.ok(page.url().includes('readmsg.php'), 'a no leaves the message where it is');
    await page.click('button[name=decision][value=delete]');
    await page.wait(`!location.search.includes('${ids['Go away']}') && document.readyState === 'complete'`);
    t.ok(await uidl('trash', 'Go away'), 'a yes deletes it');
    await open('Reading', ids.Tall);
    await page.eval("document.querySelector('[name=aval_folders]').value = 'trash'");
    await page.click('button[name=decision][value=move]');
    await page.wait(`!location.search.includes('${ids.Tall}') && document.readyState === 'complete'`);
    t.ok(await uidl('trash', 'Tall'), 'Move takes it to the chosen folder');
    t.ok(page.dialogs().length === asked + 2, `Move does not ask: ${page.dialogs().slice(asked + 2)}`);

    // an ended session answers the receipt with the login page
    page.answerNext(() => page.endSession().then(() => true));
    await page.goto(`readmsg.php?folder=Asking&uidl=${ids[long.subject]}`);
    await page.wait("location.pathname.endsWith('/index.php') && location.search === '?err=4'");
    t.ok(page.dialogs().pop().includes(`Send one to ${long.receiptTo}?`), 'the question names the address');

    await page.login('refresh');
    for (const width of [1440, 390]) {
        await page.width(width);
        await open('Asking', ids[long.subject]);
        await t.fits();
        await page.shot('read-long');
    }
    for (const lng of ['de_DE', 'fr_FR', 'bg_BG', 'hy_AM', 'nl_NL', 'tr_TR', 'vi_VN', 'en_US']) {
        await page.goto(`readmsg.php?folder=inbox&uidl=${photo}&lng=${lng}`);
        await t.fits();
        t.ok((await unnamed()) === '', `every control has a name in ${lng}: ${await unnamed()}`);
        await page.shot(`read-${lng}`);
    }
};
