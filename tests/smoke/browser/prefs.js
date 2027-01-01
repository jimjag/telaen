// The preferences of the refresh theme: two tabs, options that depend on another one,
// and filters that are added and deleted one by one.
module.exports = async (page, t) => {
    const checked = (name) => page.eval(`document.querySelector('[name=${name}]').checked`);
    // the select, not the hidden field of the same name
    const disabled = (name) => page.eval(`document.querySelector('[name=${name}]:not([type=hidden])').disabled`);
    const alert = () => page.eval("document.querySelector('.tab-pane.active .alert')?.innerText.trim() ?? ''");
    const matches = () => page.eval("[...document.querySelectorAll('#pane-filters tbody tr')].map((r) => r.cells[2]?.innerText ?? '').join('|')");
    const choose = (name, value) => page.eval(`(() => {
        const select = document.querySelector('select[name=${name}]');
        select.value = ${JSON.stringify(value)};
        select.dispatchEvent(new Event('change', { bubbles: true }));
    })()`);
    // submits, and waits for the page that answers
    const submit = async (selector) => {
        await page.eval('window.left = true');
        await page.click(selector);
        await page.wait("!window.left && document.readyState === 'complete'");
    };
    const openTab = async (name) => {
        await page.click(`#tab-${name}`);
        await page.wait(`document.querySelector('#pane-${name}').checkVisibility()
            && document.querySelector('#tab-${name}').getAnimations().length === 0`);
    };
    const add = async (match, type, folder) => {
        await openTab('filters');
        await page.type('[name=filter_match]', match);
        await choose('filter_type', type);
        if (folder) await choose('filter_folder', folder);
        await submit('#filter_add');
    };
    const unnamed = () => page.eval(`[...document.querySelectorAll('main a, main button, main input:not([type=hidden]), main select, main textarea')]
        .filter((e) => e.checkVisibility() && (e.matches('select, textarea') || !e.innerText?.trim()))
        .filter((e) => !e.getAttribute('aria-label')?.trim() && ![...e.labels ?? []].some((l) => l.innerText.trim()))
        .map((e) => e.outerHTML.slice(0, 120)).join(' ')`);
    const post = (where, fields) => page.eval(`fetch('${where}', { method: 'POST', body: new URLSearchParams(${JSON.stringify(fields)}) })
        .then((r) => r.text()).then(() => true)`);

    await page.login('refresh');
    await page.goto('preferences.php');
    await page.wait('document.fonts.ready.then(() => true)');
    t.ok(await page.eval("document.querySelector('h1').innerText === 'Preferences'"), 'the page has its title');
    t.ok(await page.eval("document.querySelector('#pane-prefs').checkVisibility() && !document.querySelector('#pane-filters').checkVisibility()"),
        'it opens on the first tab');

    // the second trash option needs the first
    if (!(await checked('save_trash'))) await page.click('[name=save_trash]');
    t.ok(!(await disabled('st_only_read')), 'the second trash option can be chosen');
    if (!(await checked('st_only_read'))) await page.click('[name=st_only_read]');
    await page.click('[name=save_trash]');
    t.ok(await disabled('st_only_read') && !(await checked('st_only_read')), 'without the first trash option the second is off and disabled');
    const name = await page.eval("document.querySelector('[name=real_name]').value");
    await page.type('[name=real_name]', 'Bob "Quote" <b>');
    await submit('#prefs_form [type=submit]');
    t.ok((await alert()) === 'Preferences saved', 'saving says so');
    t.ok(await page.eval(`document.querySelector('[name=real_name]').value === 'Bob "Quote" <b>'`), 'the name is kept as typed');
    t.ok(await disabled('st_only_read') && !(await checked('save_trash')), 'the page opens with the second trash option disabled');
    await page.shot('prefs-saved');
    await page.click('[name=save_trash]');
    t.ok(!(await disabled('st_only_read')), 'the first trash option enables the second');
    await page.type('[name=real_name]', name);
    await submit('#prefs_form [type=submit]');
    t.ok(await checked('save_trash'), 'the first trash option is saved');

    // no filters
    await openTab('filters');
    t.ok(await page.eval("document.querySelector('#pane-filters').innerText.includes('No filters available.')"), 'no filters says so');
    const own = await page.eval("document.querySelector('select[name=filter_folder]').options.length"); // the IMAP account has one
    t.ok(await page.eval("document.querySelector('[name=filter_type]').value") === (own ? '1' : '2') && await disabled('filter_folder') === !own,
        `with ${own} folders to move to, ${own ? 'Move' : 'Delete'} is offered first`);
    await t.fits();
    await page.shot('prefs-filters-none');

    const long = 'F'.repeat(60);
    for (const newfolder of ['Boatyard', long]) await post('folders.php', { newfolder });
    await page.goto('preferences.php');
    await openTab('filters');
    t.ok(!(await disabled('filter_folder')), 'the folder can be chosen for Move');
    await choose('filter_type', '4');
    t.ok(await disabled('filter_folder'), 'the folder is disabled for Mark read');
    await page.click('#filter_add');
    t.ok(await page.eval("document.querySelector('[name=filter_match]').matches(':invalid') && document.querySelector('#pane-filters').checkVisibility()"),
        'a filter without a text is not sent');

    await add('digest@boats.example', '1', 'Boatyard');
    t.ok((await alert()) === 'Filter added', 'adding a filter says so, on the Filters tab');
    t.ok((await matches()) === 'digest@boats.example', `the filter is listed: ${await matches()}`);
    t.ok(await page.eval("document.querySelector('#pane-filters tbody').innerText.includes('Boatyard')"), 'with its folder');
    await add('offers@varnish.example', '2');
    await add('notices@example.com', '4');
    await add('x'.repeat(200), '1', long);
    t.ok((await matches()) === `digest@boats.example|offers@varnish.example|notices@example.com|${'x'.repeat(200)}`, 'filters without a folder are added too');

    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('preferences.php');
        await t.fits();
        t.ok((await unnamed()) === '', `at ${width} every preference has a name: ${await unnamed()}`);
        await page.shot('prefs');
        await page.eval('scrollTo(0, 1e6)');
        await page.shot('prefs-end');
        await page.eval('scrollTo(0, 0)');
        await openTab('filters');
        await t.fits();
        t.ok((await unnamed()) === '', `at ${width} every filter control has a name: ${await unnamed()}`);
        await page.shot('prefs-filters');
        await page.eval('scrollTo(0, 1e6)');
        await page.shot('prefs-filters-end');
        await page.eval('scrollTo(0, 0)');
    }

    await page.hover('#pane-filters tbody tr:nth-child(1) td:nth-child(3)');
    t.ok(await page.eval(`(() => {
        const row = document.querySelector('#pane-filters tbody tr');
        const colour = (e) => getComputedStyle(e).backgroundColor;
        return colour(row) !== 'rgba(0, 0, 0, 0)' && [...row.cells].every((c) => ['rgba(0, 0, 0, 0)', colour(row)].includes(colour(c)));
    })()`), 'on a phone the whole row is marked when pointed at');

    await submit('#filter_delete_selected');
    t.ok(await page.eval("document.querySelector('#pane-filters').checkVisibility()") && (await alert()) === ''
        && (await matches()).split('|').length === 4, 'with no row ticked nothing is deleted, and the Filters tab stays');
    await openTab('filters');

    // a ticked row stays when another one is deleted by its own button
    await page.click('#pane-filters tbody tr:nth-child(1) [type=checkbox]');
    await submit('#pane-filters tbody tr:nth-child(2) button[name="filters_array[]"]');
    t.ok((await alert()) === 'Filter deleted', 'deleting a filter says so, on the Filters tab');
    t.ok((await matches()) === `digest@boats.example|notices@example.com|${'x'.repeat(200)}`, `only that row is gone: ${await matches()}`);
    await page.click('#pane-filters tbody tr:nth-child(1) [type=checkbox]');
    await page.click('#pane-filters tbody tr:nth-child(3) [type=checkbox]');
    await submit('#filter_delete_selected');
    t.ok((await matches()) === 'notices@example.com', `the ticked rows are gone: ${await matches()}`);

    // long words, and labels whose bold is closed badly
    for (const lng of ['en_US', 'de_DE', 'fr_FR', 'bg_BG', 'ca_ES', 'hy_AM', 'nl_NL', 'tr_TR', 'vi_VN']) {
        await page.goto(`preferences.php?lng=${lng}`);
        t.ok(await page.eval("document.documentElement.lang.replace('-', '_')") === lng, `the page is in ${lng}`);
        await t.fits();
        t.ok(await page.eval("[...document.querySelectorAll('main b')].every((b) => b.parentElement.matches('label') && !b.children.length)"),
            `bold stays inside its label in ${lng}`);
        t.ok((await unnamed()) === '', `every preference has a name in ${lng}: ${await unnamed()}`);
        await page.shot(`prefs-${lng}`);
        await openTab('filters');
        await t.fits();
        t.ok((await unnamed()) === '', `every filter control has a name in ${lng}: ${await unnamed()}`);
        await page.shot(`prefs-filters-${lng}`);
    }
    await page.goto('preferences.php?lng=en_US');
    await openTab('filters');
    await submit('#pane-filters tbody button[name="filters_array[]"]');
    t.ok(await page.eval("document.querySelector('#pane-filters').innerText.includes('No filters available.')"), 'the last filter can be deleted');

    // leave no folder behind for the files that follow
    const token = await page.eval(`document.querySelector('a[href^="logout.php"]').href.split('token=')[1]`);
    for (const folder of ['Boatyard', long]) await page.goto(`folders.php?delfolder=${folder}&folder=inbox&token=${token}`);
};
