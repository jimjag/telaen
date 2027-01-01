// The calendar in the rail of the default theme, and the dialog with a day's events.
const months = ['January', 'February', 'March', 'April', 'May', 'June', 'July',
    'August', 'September', 'October', 'November', 'December'];

module.exports = async (page, t) => {
    const shownMonth = () => page.eval(`(() => {
        const cal = document.querySelector('#tlCal');
        return { mon: +cal.dataset.tlMon, year: +cal.dataset.tlYear, title: cal.querySelector('caption').innerText.trim() };
    })()`);
    const waitMonth = (mon) => page.wait(`document.querySelector('#tlCal').dataset.tlMon === '${mon}'`);
    const day = ({ mon, year }, d) => `#d_${year}${String(mon).padStart(2, '0')}${String(d).padStart(2, '0')}`;
    const opened = () => page.wait(`(() => {
        const e = document.querySelector('#tlEvent.show');
        return !!e && getComputedStyle(e).opacity === '1' && getComputedStyle(e.firstElementChild).transform === 'none';
    })()`);
    const closed = () => page.wait("!document.querySelector('#tlEvent.show, #tlEvent[aria-modal], .modal-backdrop')");
    const forms = () => page.eval("document.querySelectorAll('#tlEvent form').length");
    const has = (selector) => page.eval(`document.querySelector(${JSON.stringify(selector)}) !== null`);
    // a mark that a new page would not have, and a field somebody was typing in
    const leaveMark = async (field) => {
        await page.type(field, 'Half-written');
        await page.eval('window.tlStays = true');
    };
    const stays = (field) => page.eval(`window.tlStays === true && document.querySelector(${JSON.stringify(field)}).value === 'Half-written'`);
    const openRail = async () => {
        await page.click('[data-bs-target="#tlRail"]');
        await page.wait("document.querySelector('#tlRail.show:not(.showing)') !== null");
    };
    const loginPage = () => page.wait("location.pathname.endsWith('/index.php') && location.search === '?err=4' && document.readyState === 'complete'");

    await page.login('default');
    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('folders.php');
        await page.wait('document.fonts.ready.then(() => true)');
        await leaveMark('[name=newfolder]');
        if (width === 390) await openRail();

        const now = await shownMonth();
        t.ok(now.title === `${months[now.mon - 1]} ${now.year}`, `at ${width} the calendar names its month: ${now.title}`);
        t.ok(await page.eval("document.querySelectorAll('#tlCal [aria-current=date]').length") === 1, `at ${width} one day is today`);
        await page.shot('calendar');

        const next = { mon: now.mon % 12 + 1, year: now.year + (now.mon === 12 ? 1 : 0) };
        await page.click('#tlCalNext');
        await waitMonth(next.mon);
        t.ok((await shownMonth()).title === `${months[next.mon - 1]} ${next.year}`, `at ${width} the next month is shown`);
        t.ok(!(await has('#tlCal [aria-current=date]')), `at ${width} no day of it is today`);
        t.ok(await page.eval("document.activeElement.id === 'tlCalNext'"), `at ${width} the button keeps the focus`);
        await page.click('#tlCalPrev');
        await waitMonth(now.mon);
        t.ok((await shownMonth()).year === now.year, `at ${width} the month before is shown`);
        await page.click('#tlCalNext');
        await waitMonth(next.mon);
        await page.click('#tlCalToday');
        await waitMonth(now.mon);
        t.ok(await has('#tlCal [aria-current=date]'), `at ${width} the name of the month leads back to today`);
        await page.click('#tlCalNext');
        await waitMonth(next.mon);
        t.ok(await stays('[name=newfolder]'), `at ${width} changing the month loads no page`);

        // a new event
        const tenth = day(next, 10);
        t.ok(!(await has(`${tenth}.tl-cal-event`)), `at ${width} the day has no event yet`);
        await page.click(tenth);
        await opened();
        t.ok(await page.eval("document.querySelector('#tlEvent .modal-title').innerText === 'Calendar Event'"), `at ${width} the dialog has its title`);
        t.ok(await page.eval(`document.querySelector('#tlEvent .modal-body').innerText.includes('${months[next.mon - 1].slice(0, 3)} 10, ${next.year}')`),
            `at ${width} the dialog names the day`);
        t.ok(await forms() === 1, `at ${width} it has one form, for a new event`);
        t.ok(!(await has('#tlEvent [name=evdelete]')), `at ${width} a new event cannot be deleted`);
        t.ok(await page.eval(`[...document.querySelectorAll('#tlEvent select, #tlEvent textarea')]
            .every((e) => e.labels.length === 1 || e.getAttribute('aria-label')?.trim())`), `at ${width} every field has a name`);
        t.ok(await page.eval(`[...document.querySelectorAll('#tlEvent .modal-body, #tlEvent .modal-content')]
            .every((e) => e.scrollWidth <= e.clientWidth && e.getBoundingClientRect().right <= innerWidth)`), `at ${width} the dialog fits`);
        await t.fits();
        await page.shot('event-dialog');

        await page.click('#tlEvent [name=evsave]');
        t.ok(await page.eval("document.querySelector('#tlEvent textarea').validity.valueMissing") && await has('#tlEvent.show'),
            `at ${width} an event without text is not sent`);
        await page.type('#tlEvent textarea', '   ');
        await page.click('#tlEvent [name=evsave]');
        await page.wait("document.querySelector('#tlEvent [role=alert]')?.innerText === 'System error'");
        t.ok(await has('#tlEvent.show'), `at ${width} an event the server refuses keeps the dialog open, with an error`);
        await page.shot('event-refused');

        await page.eval(`(() => {
            const form = document.querySelector('#tlEvent form').elements;
            form.starthour.value = '13';
            form.stophour.value = '14';
            form.stopmin.value = '45';
        })()`);
        await page.type('#tlEvent textarea', 'Dentist');
        await page.click('#tlEvent [name=evsave]');
        await closed();
        await page.wait(`document.querySelector('${tenth}.tl-cal-event') !== null`);
        t.ok(await stays('[name=newfolder]'), `at ${width} saving loads no page and leaves what was typed`);
        t.ok((await shownMonth()).mon === next.mon, `at ${width} the month stays the one shown`);
        t.ok(await page.eval(`document.querySelector('#tlCal .tl-cal-info').textContent.replace(/\\s+/g, ' ').includes('13:00 – 14:45 Dentist')`),
            `at ${width} the month has the event's times and text`);
        await page.shot('event-saved');

        // changed, then deleted
        await page.click(tenth);
        await opened();
        t.ok(await forms() === 2, `at ${width} the day has a form for its event and one for a new one`);
        t.ok(await page.eval(`(() => {
            const form = document.querySelector('#tlEvent form').elements;
            return [form.starthour, form.startmin, form.stophour, form.stopmin, form.etext_0].map((e) => e.value).join() === '13,00,14,45,Dentist';
        })()`), `at ${width} the first holds what was saved`);
        await page.shot('event-two');
        await page.type('#tlEvent textarea', 'Moved');
        await page.click('#tlEvent [name=evsave]');
        await closed();
        await page.wait("document.querySelector('#tlCal .tl-cal-info')?.textContent.includes('Moved')");
        t.ok(await page.eval("!document.querySelector('#tlCal').textContent.includes('Dentist')"), `at ${width} a changed event replaces the old one`);
        await page.click(tenth);
        await opened();
        await page.click('#tlEvent [name=evdelete]');
        await closed();
        await page.wait(`document.querySelector('${tenth}') !== null && document.querySelector('${tenth}.tl-cal-event') === null`);
        t.ok(await stays('[name=newfolder]'), `at ${width} deleting loads no page`);

        // an ended session leads to the login page, whichever request finds out
        await page.click(tenth);
        await opened();
        await page.type('#tlEvent textarea', 'Too late');
        await page.endSession();
        await page.click('#tlEvent [name=evsave]');
        await loginPage();
        t.ok(await page.eval("document.body.innerText.includes('Your session is expired')"), `at ${width} saving after the session ended says so`);
        await page.login('default');
        for (const link of ['#tlCalNext', day(now, 10)]) {
            await page.goto('folders.php');
            if (width === 390) await openRail();
            await page.endSession();
            await page.click(link);
            await loginPage();
            t.ok(await has('[name=f_pass]'), `at ${width} ${link} after the session ended leads to the login page`);
            await page.login('default');
        }
    }

    // sent while the dialog is still sliding in
    await page.width(1440);
    await page.goto('folders.php');
    const month = await shownMonth();
    const twelfth = day(month, 12);
    const quick = async (button, ms) => {
        await page.eval(`document.querySelector('#tlEvent').addEventListener('show.bs.modal', () => setTimeout(() => {
            const form = document.querySelector('#tlEvent form').elements;
            form.etext_0.value = 'Quick';
            form.${button}.click();
        }, ${ms}), { once: true })`);
        await page.click(twelfth);
        await page.wait(`(document.querySelector('${twelfth}.tl-cal-event') !== null) === ${button === 'evsave'}`);
        t.ok(await closed().then(() => true, () => false), `${button} after ${ms} ms closes the dialog`);
        await page.goto('folders.php');
    };
    for (const ms of [0, 50, 250]) {
        await quick('evsave', ms);
        await quick('evdelete', ms);
    }

    // the text of an event is not taken for the login page
    await page.click(twelfth);
    await opened();
    await page.type('#tlEvent textarea', 'The field is name="f_pass"');
    await page.click('#tlEvent [name=evsave]');
    await page.wait(`location.pathname.endsWith('/index.php') || document.querySelector('${twelfth}.tl-cal-event') !== null`);
    t.ok(await page.eval("location.pathname.endsWith('/folders.php')"), 'an event that names the password field is saved like any other');
    await page.goto('folders.php');
    await page.click(twelfth);
    await opened();
    await page.click('#tlEvent [name=evdelete]');
    await closed();
    await page.wait(`document.querySelector('${twelfth}.tl-cal-event') === null`);

    // but the login page is known by its form too, where the site gives it another address
    await page.eval(`fetch('index.php').then((r) => r.text()).then((html) => {
        window.fetch = () => Promise.resolve(new Response(html));
    })`);
    await page.click('#tlCalNext');
    await loginPage();
    t.ok(await has('[name=f_pass]'), 'the login page is known by its form');
    await page.login('default');

    // a half-written message is not lost
    await page.width(1440);
    await page.goto('newmsg.php');
    if (!(await has('#tlCal'))) {
        console.log('  not checked: an event saved on the compose page, which has no rail yet');
        return;
    }
    const eleventh = day(await shownMonth(), 11);
    await leaveMark('[name=subject]');
    await page.click(eleventh);
    await opened();
    await page.type('#tlEvent textarea', 'While writing');
    await page.click('#tlEvent [name=evsave]');
    await closed();
    await page.wait(`document.querySelector('${eleventh}.tl-cal-event') !== null`);
    t.ok(await stays('[name=subject]'), 'saving on the compose page leaves the typed text in place');
    await page.click(eleventh);
    await opened();
    await page.click('#tlEvent [name=evdelete]');
    await closed();
};
