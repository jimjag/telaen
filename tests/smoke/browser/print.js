const fs = require('fs');
const path = require('path');

// The print page of the default theme: it asks to print, fits, and shows the mail
// as the mail has it, whatever class names that uses.
module.exports = async (page, t) => {
    const refused = t.refuses('http://tracker.example/x.gif'); // a picture in the mail
    await page.login('default');
    const address = await page.eval(`(async () => {
        const list = await (await fetch('messages.php?folder=inbox')).text();
        const ids = new Set([...list.matchAll(/(?:uidl=|readmsg\\(\\d+,')([0-9a-f]+)/g)].map((m) => m[1]));
        for (const id of ids) {
            const where = 'printmsg.php?folder=inbox&uidl=' + id;
            if ((await (await fetch(where)).text()).includes('notes.txt')) return where;
        }
    })()`);
    t.ok(address, 'a message with an attachment can be printed');

    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto(address);
        await page.wait('document.fonts.ready.then(() => true)');
        t.ok(await page.eval(`(() => {
            let asked = 0;
            self.print = () => { asked++; };
            window.onload?.();
            return asked === 1;
        })()`), `at ${width} the page asks to print`);
        t.ok(await page.eval("document.querySelector('h1')?.innerText.trim().length > 0"), `at ${width} the subject is the heading`);
        t.ok(await page.eval("document.querySelector('body > header')?.innerText.includes('zoe@example.org')"), `at ${width} the sender's address shows`);
        t.ok(await page.eval("document.querySelector('body > footer')?.innerText.includes('notes.txt')"), `at ${width} the attachment is listed`);
        await t.fits();
        await page.shot('print');
        await page.media('print');
        t.ok(await page.eval("getComputedStyle(document.body).backgroundColor === 'rgb(255, 255, 255)'"), `at ${width} the paper is white`);
        t.ok(await page.eval(`[...document.querySelectorAll('body > footer li')]
            .every((e) => [...e.querySelectorAll('a')].filter((a) => a.checkVisibility()).length === 1)`), `at ${width} no Download link goes to paper`);
        await t.fits();
        await page.shot('print-paper');
        await page.media('');
    }

    t.ok(refused() > 0, 'the remote picture of the mail is refused');

    // no rule may reach into the mail, so that its class names and ids mean nothing here
    const loose = await page.eval(`(() => {
        const found = [];
        const read = (rules) => { for (const r of rules) {
            if (r.selectorText) found.push(...r.selectorText.split(',').map((s) => s.trim()));
            if (r.cssRules) read(r.cssRules);
        } };
        for (const s of document.styleSheets) read(s.cssRules);
        const bad = found.filter((s) => !/^(:root|body|body > (header|main|footer)( > [a-z0-9]+(::?[a-z-]+(\([^()]*\))?)*)*)$/.test(s) || /^body > main ./.test(s));
        return found.length ? bad.join(', ') : 'no rules';
    })()`);
    t.ok(loose === '', `every rule names its place from the body down: ${loose.slice(0, 200)}`);

    // a mail that tries to cover the heads and to hide its text, sent to have it sanitized as any other
    const cover = fs.readFileSync(path.join(__dirname, '../../fixtures/hostile/08-cover.eml'), 'utf8').split('\n\n').slice(1).join('\n\n')
        // a picture that is refused is not drawn at its size
        .replace('http://tracker.example/x.gif', `${new URL(page.url()).origin}/inc/themes/default/images/telaen_logo.jpg`);
    await page.goto('messages.php?folder=sent');
    const covering = await page.eval(`(async () => {
        await (await fetch('newmsg.php', { method: 'POST', body: new URLSearchParams({ todo: 'send', to: 'alice@example.org', cc: '', bcc: '',
            subject: 'CoverHeads', is_html: 'true', body: ${JSON.stringify(cover)} }) })).text();
        const list = await (await fetch('messages.php?folder=sent')).text();
        const ids = new Set([...list.matchAll(/(?:uidl=|readmsg\\(\\d+,')([0-9a-f]+)/g)].map((m) => m[1]));
        for (const id of ids) {
            const where = 'printmsg.php?folder=sent&uidl=' + id;
            if ((await (await fetch(where)).text()).includes('HIDDEN1')) return where;
        }
    })()`);
    t.ok(covering, 'the covering mail can be printed');
    const covered = () => page.eval(`[...document.querySelectorAll('h1, dt, dd')].slice(0, 7).filter((e) => {
        scrollTo(0, 0);
        const r = e.getBoundingClientRect();
        for (let x = r.left + 1; x < r.right; x += 5) for (let y = r.top + 1; y < r.bottom; y += 4) {
            const top = document.elementFromPoint(x, y);
            if (top !== e && !e.contains(top) && !(top && top.contains(e))) return true;
        }
        return false;
    }).map((e) => e.innerText).join(', ')`);
    const hidden = () => page.eval(`[1, 2, 3, 4, 5, 6, 7].filter((n) => {
        const mail = document.querySelector('body > main') ?? document.querySelector('main');
        const e = [...mail.querySelectorAll('*')].find((e) => e.children.length === 0 && e.textContent.trim() === 'HIDDEN' + n);
        const r = e?.getBoundingClientRect();
        return !e || !e.checkVisibility({ visibilityProperty: true, opacityProperty: true }) || r.width < 10 || r.height < 10;
    }).join(', ')`);
    for (const width of [1440, 390]) {
        await page.width(width);
        for (const media of ['', 'print']) {
            const where = `at ${width}${media && ' on paper'}`;
            await page.media(media);
            await page.goto(covering);
            t.ok(await page.eval("document.querySelectorAll('h1, dt, dd').length >= 7"), `${where} the heads are there`);
            t.ok(await page.eval("document.querySelectorAll('main [style]').length > 2 && document.querySelector('main img').style.marginTop === '-300px' && document.querySelector('main img').height === 600"),
                `${where} the mail has the styles of the sanitizer`);
            t.ok((await covered()) === '', `${where} the mail covers no head: ${await covered()}`);
            t.ok((await hidden()) === '', `${where} the text of the mail shows: ${await hidden()}`);
            t.ok(await page.eval(`(() => {
                const s = getComputedStyle(document.querySelector('main table'));
                return s.backgroundColor === 'rgb(255, 204, 0)' && s.width === '300px';
            })()`), `${where} the colour and width that the mail asks for still count`);
            await page.shot(`print-cover${media && '-paper'}`);
            // Chrome shrinks a page to the paper by this width, so it has to count what is too wide
            if (media) t.ok(await page.eval(`(() => {
                document.querySelector('main').insertAdjacentHTML('beforeend', '<table width="2000"><tr><td>wide</td></tr></table>');
                return document.scrollingElement.scrollWidth >= 2000;
            })()`), `${where} wide mail is not cut off`);
            // what a site without the sanitizer lets through
            await page.eval(`document.querySelector('main').insertAdjacentHTML('afterbegin',
                '<div style="position:fixed;inset:0;z-index:2147483647;background:#fff">x</div><div style="margin-top:-400px;height:400px;position:relative;z-index:9;background:#fff">y</div>')`);
            t.ok((await covered()) === '', `${where} a position in the mail covers no head: ${await covered()}`);
        }
    }
    await page.media('');

    for (const lng of ['de_DE', 'bg_BG', 'hy_AM', 'tr_TR']) {
        await page.goto(`${address}&lng=${lng}`);
        t.ok(await page.eval("document.documentElement.lang.replace('-', '_')") === lng, `the page is in ${lng}`);
        t.ok(await page.eval("[...document.querySelectorAll('body > header dt, body > footer h2')].every((e) => e.innerText.trim())"), `every label shows in ${lng}`);
        await t.fits();
    }
    await page.goto('folders.php?lng=en_US');
};
