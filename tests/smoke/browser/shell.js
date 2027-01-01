// The shell of the refresh theme, seen on the Folders page: the rail beside the page or
// as a drawer, the account menu, the header search, and many or long folder names.
module.exports = async (page, t) => {
    const shown = (selector) => page.eval(`(() => {
        const e = document.querySelector(${JSON.stringify(selector)});
        const r = e?.getBoundingClientRect();
        return !!e && e.checkVisibility({ visibilityProperty: true }) && r.right > 0 && r.left < innerWidth;
    })()`);
    const openRail = async () => {
        await page.click('[data-bs-target="#tlRail"]');
        await page.wait("document.querySelector('#tlRail.show:not(.showing)') !== null");
    };
    const unnamed = () => page.eval(`[...document.querySelectorAll('a, button, input:not([type=hidden]), select')]
        .filter((e) => e.checkVisibility({ visibilityProperty: true }))
        .filter((e) => !(e.innerText?.trim() && e.tagName !== 'SELECT') && !e.getAttribute('aria-label')?.trim()
            && !e.labels?.length && !e.querySelector('img[alt]:not([alt=""])'))
        .map((e) => e.outerHTML.slice(0, 120)).join(' ')`);
    const railFits = () => page.eval("(() => { const r = document.querySelector('#tlRail'); return r.scrollWidth <= r.clientWidth; })()");
    const linked = (name) => page.eval(`[...document.querySelectorAll('#tlRail .tl-nav-label')].some((e) => e.textContent === ${JSON.stringify(name)})`);

    await page.login('refresh');
    await page.goto('folders.php');
    // the server's month: Chrome may be in another time zone
    const eventDay = `d_${await page.eval("(() => { const d = document.querySelector('#tlCal').dataset; return d.tlYear + d.tlMon.padStart(2, '0'); })()")}15`;
    await page.eval(`fetch('event.php', { method: 'POST', body: new URLSearchParams({ edate: '${eventDay}', eventn: 0, evsave: 1,
        starthour: '09', startmin: '30', stophour: '10', stopmin: '15', etext_0: 'See https://example.org/${'x'.repeat(200)}' }) }).then((r) => r.text()).then(() => true)`);
    // the text of an event shows only while its day is pointed at, and stays in the rail
    const eventStaysInRail = async (width) => {
        t.ok(await page.eval("document.querySelector('#tlCal .tl-cal-info')?.textContent.includes('xxx')"), `at ${width} the calendar has the event`);
        t.ok(!(await shown('#tlCal .tl-cal-info')), `at ${width} its text is hidden`);
        t.ok(await railFits(), `at ${width} an event leaves the rail as wide as it was`);
        await page.hover(`#${eventDay}`);
        t.ok(await shown('#tlCal .tl-cal-info'), `at ${width} its text shows when the day is pointed at`);
        t.ok(await railFits(), `at ${width} its text stays in the rail`);
        t.ok(await page.eval(`(() => {
            const [e, r] = ['#tlCal .tl-cal-info', '#tlRail'].map((s) => document.querySelector(s).getBoundingClientRect());
            return e.left >= r.left && e.right <= r.right;
        })()`), `at ${width} its box is inside the rail`);
        await page.shot('event');
    };
    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('folders.php');
        await page.wait('document.fonts.ready.then(() => true)');
        t.ok(await page.eval("document.querySelector('h1').innerText === 'Folders'"), `at ${width} the page has its title`);
        t.ok(await page.eval("document.querySelector('#tlRail .active').textContent.trim() === 'Folders'"), `at ${width} the rail marks Folders`);
        t.ok(await page.eval('[...document.images].every((i) => i.naturalWidth > 0)'), `at ${width} the images are drawn`);
        await t.fits();
        await page.shot('folders');

        await page.click('.tl-user');
        await page.wait("document.querySelector('.dropdown-menu.show') !== null");
        t.ok(await shown('.dropdown-menu a[href="preferences.php"]'), `at ${width} the account menu has Preferences`);
        t.ok(await shown('.dropdown-menu a[href^="logout.php?token="]'), `at ${width} the account menu has Log out`);
        t.ok(await page.eval("document.querySelector('.dropdown-menu').innerText.includes('bob@example.com')"), `at ${width} it names the account`);
        await t.fits();
        await page.shot('account');
        await page.click('.tl-user');

        t.ok((await unnamed()) === '', `at ${width} every control has a name: ${await unnamed()}`);
        if (width === 1440) {
            t.ok(await shown('#tlRail'), 'the rail is beside the page');
            await eventStaysInRail(width);
            continue;
        }
        t.ok(!(await shown('#tlRail')), 'the rail is hidden before the menu button is pressed');
        await openRail();
        t.ok(await shown('#tlRail a[href="newmsg.php"]'), 'the menu button shows the rail');
        t.ok(await railFits(), 'nothing in the rail is wider than it');
        await page.shot('rail');
        await eventStaysInRail(width);
    }

    // long words and large numbers, and languages without the newer strings
    for (const lng of ['en_US', 'de_DE', 'fr_FR', 'bg_BG', 'hy_AM', 'nl_NL', 'tr_TR', 'vi_VN']) {
        await page.goto(`folders.php?lng=${lng}`);
        t.ok(await page.eval("document.documentElement.lang.replace('-', '_')") === lng, `the page is in ${lng}`);
        await page.eval("document.querySelectorAll('tbody .tl-num').forEach((e, i) => { e.textContent = i % 2 ? '312.4M' : '1432/120'; })");
        await t.fits();
        await page.shot(`folders-${lng}`);
        await openRail();
        t.ok(await railFits(), `the rail fits in ${lng}`);
        t.ok((await unnamed()) === '', `every control has a name in ${lng}: ${await unnamed()}`);
        await page.shot(`rail-${lng}`);
    }
    await page.goto('folders.php?lng=en_US');

    // the scope decides which field the header search posts
    await page.width(1440);
    await page.goto('folders.php');
    await page.type('.tl-topsearch input', 'alice');
    await page.eval(`(() => {
        const select = document.querySelector('.tl-topsearch select');
        select.value = 'srcFrom';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    })()`);
    await page.click('.tl-topsearch [type=submit]');
    await page.wait("location.pathname.endsWith('/search.php') && document.readyState === 'complete'");
    t.ok(await page.eval("[...document.querySelectorAll('[name=srcFrom]')].some((e) => e.value === 'alice')"), 'the header search looks at From');

    // the form and the links of the page itself
    await page.goto('folders.php');
    await page.type('[name=newfolder]', 'Made here');
    await page.click('main form [type=submit]');
    await page.wait(`document.readyState === 'complete' && document.querySelector('main a[href^="folders.php?delfolder=Made"]') !== null`);
    t.ok(await linked('Made here'), 'a new folder is in the rail');
    await page.click('main a[href^="folders.php?delfolder=Made"]');
    await page.wait(`document.readyState === 'complete' && location.search.includes('delfolder')`);
    t.ok(!(await linked('Made here')), 'a deleted folder has left the rail');

    const long = 'L'.repeat(60);
    for (const name of [long, ...Array.from({ length: 40 }, (_, i) => `Many ${i + 1}`)]) {
        await page.eval(`fetch('folders.php', { method: 'POST', body: new URLSearchParams({ newfolder: ${JSON.stringify(name)} }) }).then((r) => r.text()).then(() => true)`);
    }
    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('folders.php');
        t.ok(await linked(long) && await linked('Many 40'), `at ${width} the rail lists the long name and the last of many`);
        await t.fits();
        t.ok(await railFits(), `at ${width} the long name fits the rail`);
        await page.shot('folders-many');
    }
    await openRail();
    t.ok(await page.eval(`(() => {
        const r = document.querySelector('#tlRail');
        r.scrollTop = 1e6;
        return r.scrollTop > 0 && getComputedStyle(r).overflowY === 'auto';
    })()`), 'the open rail scrolls');
    await page.shot('rail-many');
    await page.click('#tlRail a[href="addressbook.php"]');
    await page.wait("location.pathname.endsWith('/addressbook.php')");
};
