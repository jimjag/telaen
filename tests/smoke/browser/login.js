// The login page leads to the inbox, with its messages: wide, narrow, in German,
// and with an error.
const fs = require('fs');
const path = require('path');

const config = path.join(process.argv[3], 'include/config/configv2.php');

async function login(page) {
    await page.type('[name=f_email]', 'bob@example.com');
    await page.type('[name=f_pass]', 'secret');
    await page.click('[type=submit]');
    await page.wait("document.readyState === 'complete' && !document.querySelector('[name=f_pass]')");
}

module.exports = async (page, t) => {
    await page.goto('index.php');
    await login(page);
    t.ok(await page.eval("location.pathname.endsWith('/messages.php')"), 'login ends at messages.php');
    t.ok(await page.eval("document.body.innerText.includes('Lunch on Friday?')"), 'the inbox lists a message');
    await page.shot('inbox');

    const inGerman = async () => {
        await page.goto('index.php');
        await page.type('[name=f_email]', 'a+b&c=d@example.com');
        await page.eval(`(() => {
            const select = document.querySelector('[name=lng]');
            select.value = 'de_DE';
            select.dispatchEvent(new Event('change', { bubbles: true }));
        })()`);
        await page.wait("document.readyState === 'complete' && document.body.innerText.includes('Willkommen')");
    };

    for (const width of [1440, 390]) {
        await page.width(width);
        await page.goto('index.php');
        await page.wait('document.fonts.ready.then(() => true)');
        t.ok(await page.eval("document.activeElement.name === 'f_email'"), `at ${width} the first field has the focus`);
        t.ok(await page.eval("[...document.fonts].some((f) => f.family.includes('Source Sans 3') && f.status === 'loaded')"), `at ${width} the font is loaded`);
        t.ok(await page.eval('[...document.images].every((i) => i.naturalWidth > 0)'), `at ${width} the logo is drawn`);
        t.ok(await page.eval(`[...document.querySelectorAll('form input:not([type=hidden]), form select')]
            .every((e) => e.labels.length === 1 && e.labels[0].innerText.trim())`), `at ${width} every field has a label`);
        t.ok(await page.eval("!document.querySelector('[name=tem]')"), `at ${width} one theme leaves nothing to choose`);
        await t.fits();
        await page.shot('login');

        await page.goto('index.php?err=0');
        t.ok(await page.eval("document.querySelector('[role=alert]')?.innerText.includes('Please check your username')"),
            `at ${width} an error is shown`);
        await t.fits();
        await page.shot('login-error');

        await inGerman();
        t.ok(await page.eval("document.documentElement.lang === 'de-DE'"), 'the page says it is in German');
        t.ok(await page.eval("document.querySelector('[type=submit]').innerText.trim() === 'Anmelden'"), 'the button is in German');
        t.ok(await page.eval("document.querySelector('[name=f_email]').value === 'a+b&c=d@example.com'"), 'the address is kept');
        await t.fits();
        await page.shot('login-german');

        await page.goto('index.php');
        await login(page);
        t.ok(await page.eval("document.body.innerText.includes('Lunch on Friday?')"), `at ${width} login ends at the inbox`);
    }

    // with a second theme listed there is one to keep across a change of language
    const kept = fs.readFileSync(config);
    fs.appendFileSync(config, "$config['themes']['second'] = 'A second one';\n");
    try {
        await inGerman();
        t.ok(await page.eval("document.querySelector('[name=tem]')?.value === 'default' && location.search.includes('tem=default')"),
            'the theme is kept');
    } finally {
        fs.writeFileSync(config, kept);
    }
};
