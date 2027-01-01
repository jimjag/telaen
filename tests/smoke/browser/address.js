// The address book of the default theme: an empty book, a contact from its form to its
// deletion, odd and long contacts at each width, and the pages of a longer book.
module.exports = async (page, t) => {
    const text = (selector) => page.eval(`document.querySelector(${JSON.stringify(selector)})?.innerText.trim() ?? ''`);
    const count = (selector) => page.eval(`document.querySelectorAll(${JSON.stringify(selector)}).length`);
    const value = (name) => page.eval(`document.querySelector('main [name=${name}]').value`);
    // click what leads to another page, and wait for that one
    const follow = async (selector) => {
        await page.eval('window.before = true');
        await page.click(selector);
        await page.wait("window.before === undefined && document.readyState === 'complete'");
    };
    const post = (where, fields) => page.eval(`fetch(${JSON.stringify(where)}, { method: 'POST', body: new URLSearchParams(${JSON.stringify(fields)}) })
        .then((r) => r.text()).then(() => true)`);
    const unnamed = () => page.eval(`[...document.querySelectorAll('main a, main button, main input:not([type=hidden]), main textarea')]
        .filter((e) => e.checkVisibility() && !(e.innerText?.trim() && e.tagName !== 'TEXTAREA'))
        .filter((e) => !e.getAttribute('aria-label')?.trim() && ![...e.labels ?? []].some((l) => l.innerText.trim()))
        .map((e) => e.outerHTML.slice(0, 120)).join(' ')`);
    const names = () => page.eval("[...document.querySelectorAll('.tl-rowlink')].map((a) => a.innerText.trim()).join('|')");
    const row = (name) => page.eval(`[...document.querySelectorAll('main tbody tr')]
        .findIndex((r) => r.querySelector('.tl-rowlink').innerText.trim() === ${JSON.stringify(name)}) + 1`);
    const inRow = async (name, what) => `main tbody tr:nth-child(${await row(name)}) ${what}`;
    const railed = () => page.eval("document.querySelector('#tlRail .active')?.textContent.trim() === 'Address book'");
    const newContact = 'main a[href="addressbook.php?opt=new"]';
    // in an address, the page reads "&" and not "&amp;"
    const edit = 'a[href*="&id="][aria-label=Edit]';
    const remove = 'a[href*="&token="][aria-label=Delete]';

    await page.login('default');
    const token = await page.eval(`document.querySelector('a[href^="logout.php"]').href.split('token=')[1]`);
    const add = (fields) => post(`addressbook.php?opt=add&token=${token}`, fields);

    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('addressbook.php');
        await page.wait('document.fonts.ready.then(() => true)');
        t.ok((await text('h1')) === 'Address book' && await railed(), `at ${width} the page has its title, and its place in the rail`);
        t.ok((await text(newContact)) === 'New contact', `at ${width} an empty book offers a new contact`);
        t.ok(await count('main table') === 0 && await count('main .pagination') === 0, `at ${width} an empty book has no table and no pages`);
        t.ok((await unnamed()) === '', `at ${width} every control has a name: ${await unnamed()}`);
        await t.fits();
        await page.shot('address-empty');
    }

    await page.width(1440);
    await page.goto('addressbook.php');
    await follow(newContact);
    t.ok(await railed(), 'the form keeps its place in the rail');
    t.ok((await unnamed()) === '', `every field of the form has a name: ${await unnamed()}`);
    t.ok(await value('name') === '' && await value('note') === '', 'the form of a new contact is empty');
    await page.shot('address-new');
    const ann = { name: 'Ann "Quote" <b>Lee</b>', email: 'ann@example.com', street: '1 Main St', city: 'Springfield', state: 'IL', work: 'Acme & Sons',
        phone: '555-1', cell: '555-2', note: 'met at conf' };
    for (const [field, typed] of Object.entries(ann)) await page.type(`main [name=${field}]`, typed);
    await follow('main [type=submit]');
    t.ok((await text('main [role=status]')) === 'The contact has been added', 'adding a contact says so');
    await page.shot('address-added');
    await follow('main a[href="addressbook.php"]');
    t.ok((await names()) === ann.name, `the contact is listed: ${await names()}`);
    t.ok((await text('main tbody td:nth-child(2) a')) === ann.email, 'with its address');
    t.ok(await page.eval(`(() => {
        const to = new URL(document.querySelector('main tbody td:nth-child(2) a').href);
        return to.pathname.endsWith('/newmsg.php') && to.searchParams.get('nameto') === ${JSON.stringify(ann.name)}
            && to.searchParams.get('mailto') === ${JSON.stringify(ann.email)};
    })()`), 'the address leads to a message to this contact');
    t.ok(await page.eval(`fetch(document.querySelector('main a[aria-label=Export]').href).then(async (r) =>
        r.headers.get('content-type').startsWith('text/vcard') && (await r.text()).includes('ann@example.com'))`), 'Export gives the card');

    await follow('main .tl-rowlink');
    const shown = await page.eval("[...document.querySelectorAll('main dd')].map((e) => e.innerText.trim()).join('|')");
    t.ok(shown === Object.values(ann).join('|'), `the contact is shown as it was typed: ${shown}`);
    await page.shot('address-display');
    await follow('main a[href="addressbook.php"]');

    await follow(`main ${edit}`);
    for (const [field, typed] of Object.entries(ann)) t.ok(await value(field) === typed, `the form holds the ${field}: ${await value(field)}`);
    await page.shot('address-edit');
    await page.type('main [name=name]', 'Ann Lee');
    await follow('main [type=submit]');
    t.ok((await text('main [role=status]')) === 'The contact has been saved', 'saving a contact says so');
    await follow('main a[href="addressbook.php"]');
    t.ok((await names()) === 'Ann Lee', `the contact has its new name: ${await names()}`);

    await follow(`main ${remove}`);
    t.ok((await text('main [role=status]')) === 'The contact has been deleted', 'deleting a contact says so');
    await follow('main a[href="addressbook.php"]');
    t.ok(await count('main table') === 0 && await count(newContact) === 1, 'the book is empty again');

    // without a name, without an address, with nothing, with long ones, and a name that turns the text round
    const long = { name: 'N'.repeat(120), email: `${'m'.repeat(64)}@${'d'.repeat(60)}.example`, street: 'S'.repeat(120), city: 'C'.repeat(60),
        work: 'W'.repeat(120), phone: '5'.repeat(40), note: `${'long note '.repeat(60)}${'x'.repeat(200)}` };
    await add({ name: '', email: 'nameless@example.org' });
    await add({ name: '', email: '' });
    await add({ name: 'No Address', email: '' });
    await add({ name: 'Turned \u202Egro.elpmaxe@bob', email: 'turned@example.org' });
    await add({ name: 'Anneliese Hoffmann-Brandt', email: 'a.hoffmann-brandt@example.com' });
    await add(long);
    for (const width of [1440, 1000, 820, 390]) {
        await page.width(width);
        await page.goto('addressbook.php');
        t.ok(await count('main tbody tr') === 6, `at ${width} every contact has a row`);
        t.ok((await unnamed()) === '', `at ${width} every control has a name: ${await unnamed()}`);
        t.ok(await page.eval(`[...document.querySelectorAll('main tbody tr')].every((r) =>
            r.querySelectorAll('.tl-iconbtn').length === 3 && r.scrollWidth <= r.clientWidth
            && [...r.querySelectorAll('a')].every((a) => a.getBoundingClientRect().right <= r.getBoundingClientRect().right))`),
            `at ${width} each row holds its links`);
        t.ok(await count('main tbody td:nth-child(2) a') === 4, `at ${width} only a contact with an address has a link to write to`);
        t.ok(!(await names()).includes('\u202E'), `at ${width} no name turns the text round`);
        await t.fits();
        await page.shot('address-list');
        await follow(await inRow(long.name, '.tl-rowlink'));
        t.ok((await text('main dd')) === long.name, `at ${width} the long contact is shown`);
        await t.fits();
        await page.shot('address-long');
        await page.goto('addressbook.php');
        await follow(await inRow(long.name, edit));
        t.ok(await value('email') === long.email, `at ${width} the long contact can be edited`);
        await t.fits();
        await page.shot('address-form');
    }
    await page.goto('addressbook.php');
    await follow(await inRow('nameless@example.org', '.tl-rowlink'));
    t.ok(await page.eval("document.querySelector('main').innerText.includes('nameless@example.org')"), 'a contact without a name can be opened');

    for (const lng of ['de_DE', 'fr_FR', 'bg_BG', 'ca_ES', 'it_IT', 'nl_NL']) {
        for (const width of [820, 390]) {
            await page.width(width);
            await page.goto(`addressbook.php?lng=${lng}`);
            t.ok(await page.eval("document.documentElement.lang.replace('-', '_')") === lng, `the page is in ${lng}`);
            t.ok((await unnamed()) === '', `every control has a name in ${lng}: ${await unnamed()}`);
            await t.fits();
            await page.shot(`address-${lng}`);
            await page.goto('addressbook.php?opt=new');
            t.ok((await unnamed()) === '', `every field has a name in ${lng}: ${await unnamed()}`);
            await t.fits();
        }
    }
    await page.goto('addressbook.php?lng=en_US');

    // pages of ten
    const prefs = await page.eval(`fetch('preferences.php').then((r) => r.text()).then((html) =>
        Object.fromEntries(new FormData(new DOMParser().parseFromString(html, 'text/html').getElementById('prefs_form'))))`);
    await post('preferences.php', { ...prefs, rpp: '10' });
    for (let i = 10; i < 24; i++) await add({ name: `P${i}`, email: `p${i}@example.org` });
    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('addressbook.php');
        t.ok(await count('main tbody tr') === 10 && (await text('.pagination .active')) === '1', `at ${width} the first page lists ten contacts`);
        const first = await names();
        await t.fits();
        await page.eval("document.querySelector('.pagination').scrollIntoView({ behavior: 'instant', block: 'end' })");
        await page.shot('address-pages');
        await follow('.pagination li:last-child a');
        t.ok(await count('main tbody tr') === 10 && (await text('.pagination .active')) === '2', `at ${width} Next leads to ten more`);
        t.ok(!(await names()).split('|').some((n) => first.split('|').includes(n)), `at ${width} none of them was on the first page`);
        t.ok(await count('.pagination li.disabled') === 1, `at ${width} there is no page after the last`);
    }

    // work on the second page leads back to it
    const back = 'main a.btn[href="addressbook.php?pag=2"]';
    const onSecond = async () => {
        await follow(back);
        return (await text('.pagination .active')) === '2';
    };
    await follow('main .tl-pagehead a');
    t.ok(await onSecond(), 'Back from the form of a new contact leads to the second page');
    await follow('main .tl-rowlink');
    t.ok(await onSecond(), 'Back from a contact leads to the second page');
    await follow(`main ${edit}`);
    await follow('main [type=submit]');
    t.ok(await onSecond(), 'Back leads to the second page after a contact is saved');

    await post('preferences.php', { ...prefs, rpp: '200' });
    await page.goto('addressbook.php');
    t.ok(await count('main tbody tr') === 20 && await count('.pagination') === 0, 'one page for all needs no page links');
    // leave an empty book and the settings as they were
    await page.eval(`(async () => { for (const a of document.querySelectorAll('main ${remove}')) await fetch(a.href); })()`);
    await post('preferences.php', prefs);
    await page.goto('addressbook.php');
    t.ok(await count('main table') === 0, 'every contact could be deleted');
};
