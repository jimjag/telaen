// The compose page: what is typed is sent, files, the address picker, the checks on
// the recipients, and a session that has ended.
const fs = require('fs');
const path = require('path');

const spool = path.join(process.argv[3], 'spool');

module.exports = async (page, t) => {
    const post = (url, fields) => page.eval(`fetch(${JSON.stringify(url)}, { method: 'POST',
        body: new URLSearchParams(${JSON.stringify(fields)}) }).then((r) => r.text())`);
    const prefs = (more) => post('preferences.php', { action: 'savePrefs', real_name: 'Bob', reply_to: 'bob@example.com',
        save_trash: 1, st_only_read: 1, save_sent: 1, rpp: 20, sig: 'Bob <the> Tester', timezone: 0, display_images: 1,
        editor_mode: 'text', refresh_time: 10, spamlevel: 0, ...more });
    const text = (selector) => page.eval(`document.querySelector(${JSON.stringify(selector)})?.innerText ?? ''`);
    const value = (name) => page.eval(`document.querySelector('[name=${name}]').value`);
    const shown = (selector) => page.eval(`!!document.querySelector(${JSON.stringify(selector)})?.checkVisibility()`);
    const mails = () => fs.readdirSync(spool).filter((name) => name.endsWith('.eml')).sort();
    const lastMail = () => {
        const [head, ...body] = fs.readFileSync(path.join(spool, mails().pop()), 'latin1').split('\r\n\r\n');
        const mail = body.join('\r\n\r\n');
        return `${head}\n\n${/^Content-Transfer-Encoding: base64/im.test(head) ? Buffer.from(mail, 'base64').toString()
            : mail.replace(/=\r\n/g, '').replace(/=([0-9A-F]{2})/g, (_, hex) => String.fromCharCode(parseInt(hex, 16)))}`;
    };
    // choose <name> <contents, a script expression>: as if picked in the file dialog
    const choose = (name, contents) => page.eval(`(() => {
        const files = new DataTransfer();
        files.items.add(new File([${contents}], ${JSON.stringify(name)}, { type: 'text/plain' }));
        document.querySelector('#userfile').files = files.files;
    })()`);
    const listed = () => page.eval("[...document.querySelectorAll('[data-tl-files] [data-tl-text=name]')].map((e) => e.textContent).join('|')");
    const requests = (name) => page.eval(`performance.getEntriesByType('resource').filter((e) => e.name.includes('${name}')).length`);
    const fits = async (where) => {
        await t.fits();
        const cut = await page.eval(`[...document.querySelectorAll('.tl-editor, .modal.show .modal-body, .alert')]
            .filter((e) => e.checkVisibility() && e.scrollWidth > e.clientWidth)
            .map((e) => e.className + ' is ' + e.scrollWidth + ' wide in ' + e.clientWidth).join(', ')`);
        t.ok(cut === '', `${where} nothing is cut: ${cut}`);
    };
    const upload = async (name, contents) => {
        await choose(name, contents);
        await page.click('[data-tl-upload] [type=submit]');
    };
    const composed = "location.pathname.endsWith('/newmsg.php') && document.readyState === 'complete' && document.querySelector('[data-tl-compose]') !== null";
    const compose = async (address = 'newmsg.php') => {
        await page.goto(address);
        await page.wait(composed);
    };
    const loggedOut = "location.search === '?err=4' && document.readyState === 'complete' && document.querySelector('[name=f_pass]') !== null";

    await page.login('default');
    await prefs({});

    // nothing yet: no contacts and no files
    await compose();
    t.ok(await page.eval("document.querySelector('#tlContacts .modal-body').textContent.trim() === 'No address available'"), 'the picker says that there are no contacts');
    await page.wait('document.fonts.ready.then(() => true)');
    t.ok(await page.eval("document.querySelector('h1').innerText === 'Compose mail'"), 'the page has its title');
    t.ok((await text('[data-tl-upload]')).includes('No attachments'), 'it says that there are no files');

    // nobody to send to
    let before = mails().length;
    await page.eval('window.stayed = true');
    await page.click('[data-tl-send]');
    await page.wait("!document.querySelector('[data-tl-alert]').hidden");
    t.ok((await text('[data-tl-alert]')).includes('at least one recipient'), 'a message to nobody is refused');
    await page.type('[name=to]', 'alice@example.org, bob, "x, y" <zoe>');
    await page.click('[data-tl-send]');
    await page.wait("document.querySelector('[data-tl-alert]').innerText.includes('zoe')");
    t.ok((await text('[data-tl-alert]')).split('\n').map((s) => s.trim()).filter(Boolean).slice(1, 3).join() === 'bob,zoe',
        'the bad addresses are named');
    await page.type('[name=to]', 'alice@example.org');
    await page.eval("document.querySelector('[data-tl-compose]').addEventListener('submit', () => { window.submitted = true; })");
    for (const name of ['subject', 'requireReceipt', 'cksig']) {
        await page.eval('window.submitted = false');
        await page.pressEnter(`[name=${name}]`);
        t.ok(await page.eval('window.submitted === false'), `Enter on ${name} does not send`);
    }
    t.ok(await page.eval('window.stayed === true') && mails().length === before, 'nothing was requested or sent');

    // typed text arrives, with the signature once
    const typed = 'Bonjour Zoë,\nA <b>second</b> line & more';
    await page.type('[name=to]', 'alice@example.org');
    await page.type('[name=subject]', 'Typed in a browser');
    await page.type('[name=body]', typed);
    t.ok(await page.eval("!document.querySelector('[name=cksig]').disabled"), 'the signature can be added');
    await page.click('[name=cksig]');
    t.ok((await value('body')).endsWith('----\nBob <the> Tester'), `the signature is added: ${await value('body')}`);
    t.ok(await page.eval("document.querySelector('[name=cksig]').disabled && document.querySelector('[name=cksig]').checked"), 'it cannot be added twice');
    await page.pressEnter('[data-tl-send]');
    await page.wait("document.readyState === 'complete' && document.querySelector('.alert-success') !== null");
    t.ok((await text('main')).includes('This e-mail has been sent'), 'the page says that it was sent');
    t.ok(mails().length === before + 1, 'one message was sent');
    let mail = Buffer.from(lastMail(), 'latin1').toString().replace(/\r\n/g, '\n');
    if (!mail.includes('Zoë')) mail = lastMail().replace(/\r\n/g, '\n');
    t.ok(mail.includes(typed) && /^To: alice@example.org$/m.test(mail), 'the text that was typed was sent');
    t.ok(mail.split('Bob <the> Tester').length === 2, 'with one signature');
    await t.fits();
    await page.shot('sent');
    await page.click('main a.btn');
    await page.wait("location.pathname.endsWith('/messages.php')");

    // a refused message, and back to it
    await compose();
    await page.type('[name=to]', 'a@example.org b@example.org');
    await page.type('[name=subject]', 'Refused');
    await page.type('[name=body]', 'Not lost');
    await page.click('[data-tl-send]');
    await page.wait("document.readyState === 'complete' && document.querySelector('.alert-danger:not([hidden])') !== null");
    t.ok((await text('main')).includes('a@example.org b@example.org'), 'the page names the address that was refused');
    for (const width of [390, 1440]) {
        await page.width(width);
        await t.fits();
        await page.shot('not-sent');
    }
    await page.click('[data-tl-back]');
    await page.wait(composed);
    t.ok((await value('body')).includes('Not lost'), 'the way back leads to the message');

    // files: progress, the list, removal
    await compose();
    await page.eval(`(() => {
        window.widths = [];
        const bar = document.querySelector('[data-tl-upload] .progress-bar');
        new MutationObserver(() => { if (bar.checkVisibility()) window.widths.push(bar.style.width); }).observe(bar, { attributes: true });
    })()`);
    await page.click('[data-tl-upload] [type=submit]');
    await page.wait("!document.querySelector('[data-tl-upload-alert]').hidden");
    t.ok((await text('[data-tl-upload-alert]')).includes('Select a file first.'), 'no file chosen is said');
    await upload('big.bin', "new Uint8Array(Number(document.querySelector('[data-tl-upload]').dataset.tlLimit) + 1)");
    await page.wait("document.querySelector('[data-tl-upload-alert]').innerText.includes('too big')");
    t.ok(await page.eval("Number(document.querySelector('[data-tl-upload]').dataset.tlLimit) > 0"), 'the page knows the limit');
    t.ok((await text('[data-tl-upload-alert]')).includes('The limit is 2M'), `the limit is named: ${await text('[data-tl-upload-alert]')}`);
    t.ok((await requests('upload.php')) === 0, 'neither was sent to the server');
    await upload('<b>notes.txt', "'x'.repeat(900000)");
    await page.wait("document.querySelector('[data-tl-files] tr') !== null");
    t.ok((await listed()) === '<b>notes.txt', `the file is listed by its name: ${await listed()}`);
    t.ok(await page.eval("window.widths.includes('100%')"), 'the bar was moved');
    t.ok(!(await shown('[data-tl-upload] .progress')) && !(await shown('[data-tl-upload-alert]')), 'the bar and the message are gone again');
    t.ok(await page.eval("document.querySelector('#userfile').value === '' && !document.querySelector('[data-tl-send]').disabled"), 'the next file can be chosen');
    await upload(`${'long-name-'.repeat(12)}.txt`, "'y'");
    await page.wait("document.querySelectorAll('[data-tl-files] tr').length === 2");
    for (const width of [390, 1440]) {
        await page.width(width);
        await fits(`with files at ${width}`);
        await page.shot('compose-files');
    }
    await page.click('[data-tl-files] tr:nth-child(1) button');
    await page.wait("document.querySelectorAll('[data-tl-files] tr').length === 1");
    t.ok((await listed()).startsWith('long-name-'), 'the other file stays');
    await page.click('[data-tl-files] tr:nth-child(1) button');
    await page.wait("document.querySelectorAll('[data-tl-files] tr').length === 0");
    t.ok(await shown('[data-tl-no-files]'), 'after the last one it says that there are none');
    await upload('kept.txt', "'the contents'");
    await page.wait("document.querySelector('[data-tl-files] tr') !== null");
    await page.type('[name=to]', 'alice@example.org');
    await page.type('[name=subject]', 'With a file');
    before = mails().length;
    await page.click('[data-tl-send]');
    await page.wait("document.querySelector('.alert-success') !== null");
    t.ok(mails().length === before + 1 && lastMail().includes('filename=kept.txt'), 'the file is sent');

    // the address picker
    const token = await page.eval("document.querySelector('[href^=\"logout.php\"]').search.slice(1)");
    for (const [name, email] of [['Zoë "Z, z" Quill', 'quill@example.net'], ['W'.repeat(120), `${'w'.repeat(60)}@example.org`]]) {
        await post(`addressbook.php?opt=add&${token}`, { name, email });
    }
    for (const width of [390, 1440]) {
        await page.width(width);
        await compose();
        await page.wait('document.fonts.ready.then(() => true)');
        await fits(`at ${width}`);
        await page.shot('compose');
        t.ok(await page.eval(`[...document.querySelectorAll('main input:not([type=hidden]), main select, main textarea')]
            .every((e) => e.labels.length || e.getAttribute('aria-label')?.trim())`), `at ${width} every field has a name`);
        await page.type('[name=cc]', 'first@example.org');
        for (const field of ['to', 'cc']) {
            await page.click(`[data-tl-picker=${field}]`);
            await page.wait("document.querySelector('.modal.show') !== null && getComputedStyle(document.querySelector('.modal.show')).opacity === '1'");
            if (field === 'to') {
                await fits(`in the picker at ${width}`);
                await page.shot('compose-picker');
            }
            await page.click('.modal.show [data-tl-email="quill@example.net"]');
            await page.wait("document.querySelector('.modal-backdrop') === null");
        }
        // a quote in a name would end it, and what follows would be read as more recipients
        t.ok((await value('to')) === '"Zoë Z, z Quill" <quill@example.net>', `the contact is in To: ${await value('to')}`);
        t.ok((await value('cc')) === 'first@example.org, "Zoë Z, z Quill" <quill@example.net>', `and after what Cc held: ${await value('cc')}`);
        t.ok((await value('bcc')) === '', 'Bcc is untouched');
    }

    // the editor
    const ready = "window.tinymce?.get('body')?.initialized === true";
    const content = () => page.eval("tinymce.get('body').getContent()");
    await prefs({ editor_mode: 'html', add_sig: 1 });
    for (const width of [390, 1440]) {
        await page.width(width);
        await compose();
        await page.wait(ready, 15000);
        t.ok(await page.eval("tinymce.majorVersion === '8' && tinymce.activeEditor === tinymce.get('body')"), 'the editor is TinyMCE 8');
        t.ok(await page.eval("document.querySelector('.tox-notification') === null"), 'the editor has no complaint, about a licence key or else');
        t.ok(await page.eval(`(async () => {
            const d = tinymce.get('body').getDoc();
            await d.fonts.ready;
            const s = getComputedStyle(d.body);
            return s.fontFamily.startsWith('"Source Sans 3"') && s.fontSize === '16px' && s.color === 'rgb(20, 35, 45)'
                && [...d.fonts].some((f) => f.status === 'loaded');
        })()`), 'the text in the editor has the type of the theme');
        const hidden = await page.eval(`[...document.querySelectorAll('.tox-toolbar button')]
            .filter((e) => { const r = e.getBoundingClientRect(); return r.width === 0 || r.right > innerWidth; }).map((e) => e.ariaLabel).join()`);
        t.ok(hidden === '' && await page.eval("document.querySelectorAll('.tox-toolbar button').length === 14"),
            `at ${width} the whole toolbar is in sight: ${hidden}`);
        await fits(`with the editor at ${width}`);
        await page.shot('compose-editor');
        t.ok(await page.eval("document.querySelector('[name=cksig]').disabled && document.querySelector('[name=cksig]').checked"),
            'a signature that is always added is shown so');
    }
    await prefs({ editor_mode: 'html' });
    await compose();
    await page.wait(ready, 15000);
    await page.type('[name=to]', 'alice@example.org');
    await page.type('[name=subject]', 'From the editor');
    await page.eval("tinymce.get('body').setContent('')");
    await page.insert('[id=body_ifr]', 'Typed <b> here');
    await page.eval("tinymce.get('body').selection.select(tinymce.get('body').getBody(), true)");
    await page.click('.tox-toolbar [data-mce-name=bold]');
    t.ok((await content()) === '<p><strong>Typed &lt;b&gt; here</strong></p>', `the toolbar works on what was typed: ${await content()}`);
    await page.click('.tox-toolbar [data-mce-name=link]');
    await page.wait("document.querySelector('.tox-dialog input[inputmode=url]') !== null");
    await page.type('.tox-dialog input[inputmode=url]', `${page.site}/wiki/Page?a=1#b`);
    await page.click('.tox-dialog__footer [data-mce-name=Save]');
    await page.wait("document.querySelector('.tox-dialog') === null");
    t.ok((await content()).includes(`href="${page.site}/wiki/Page?a=1#b"`), `a link to this host keeps its address: ${await content()}`);
    await page.click('[name=cksig]');
    t.ok(/Typed[\s\S]*----[\s\S]*Bob &lt;the&gt; Tester/.test(await content()), `the signature goes after the text in the editor: ${await content()}`);
    const signed = await content();
    await page.eval("tinymce.get('body').undoManager.undo()");
    t.ok((await content()).includes('Typed') && !(await content()).includes('Tester'), `the signature can be undone: ${await content()}`);
    await page.eval("tinymce.get('body').undoManager.redo()");
    t.ok((await content()) === signed, 'and put back');
    before = mails().length;
    await page.click('[data-tl-send]');
    await page.wait("document.querySelector('.alert-success') !== null");
    mail = lastMail();
    t.ok(mails().length === before + 1 && /<strong>.*Typed &lt;b&gt; here/.test(mail) && mail.includes(`${page.site}/wiki/Page?a=1#b`)
        && /Bob &lt;the&gt; Tester/.test(mail) && /^Content-Type: (text\/html|multipart\/alternative)/m.test(mail), 'what is in the editor is sent');

    // the signature is a paragraph of its own, whatever the message ends in
    await compose();
    await page.wait(ready, 15000);
    for (const [name, html] of Object.entries({
        paragraph: '<p>one <strong>two</strong></p>',
        list: '<p>one</p><ul><li>two</li><li>three</li></ul>',
        quote: '<blockquote><p>one</p></blockquote>',
        table: '<table><tbody><tr><td>one</td></tr></tbody></table>',
        div: '<div><div>one</div></div>',
        details: '<details open="open"><summary>one</summary><p>two</p></details>',
        'block that cannot be edited': '<p>one</p><div contenteditable="false">two</div>',
    })) {
        await page.eval(`(() => {
            const box = document.querySelector('[name=cksig]');
            box.checked = box.disabled = false;
            tinymce.get('body').setContent(${JSON.stringify(html)});
            tinymce.get('body').undoManager.add();
        })()`);
        const unsigned = await content();
        await page.click('[name=cksig]');
        const with1 = await content();
        t.ok(with1 === `${unsigned}\n<p><br>----<br>Bob &lt;the&gt; Tester</p>`, `the signature stands after a ${name}: ${with1}`);
        await page.eval("tinymce.get('body').undoManager.undo()");
        t.ok((await content()) === unsigned, `after a ${name} it can be undone: ${await content()}`);
        await page.eval("tinymce.get('body').undoManager.redo()");
        t.ok((await content()) === with1, `after a ${name} it can be put back: ${await content()}`);
    }

    // a picture that is pasted or dropped would be sent as a data: address, which Telaen does not show
    const put = (how, type) => page.eval(`(async () => {
        const editor = tinymce.get('body');
        editor.setContent('<p>Here</p>');
        editor.focus();
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 4;
        const png = await new Promise((done) => canvas.toBlob(done));
        const data = new DataTransfer();
        if ('${type}' === 'file') data.items.add(new File([png], 'p.png', { type: 'image/png' }));
        else data.setData('text/html', '<p>some <b>words</b><img src="' + canvas.toDataURL() + '"></p>');
        const line = editor.getBody().firstChild, box = line.getBoundingClientRect();
        const more = { bubbles: true, cancelable: true, clientX: box.left + 2, clientY: box.top + 5 };
        line.dispatchEvent('${how}' === 'paste' ? new ClipboardEvent('paste', { ...more, clipboardData: data })
            : new DragEvent('drop', { ...more, dataTransfer: data }));
        await new Promise((done) => setTimeout(done, 400));
        return editor.getContent();
    })()`);
    for (const how of ['paste', 'drop']) {
        const file = await put(how, 'file');
        t.ok(file === '<p>Here</p>', `${how} of a picture adds nothing: ${file.slice(0, 120)}`);
        const html = await put(how, 'html');
        t.ok(html.includes('<strong>words</strong>') && !html.includes('<img'), `${how} of text with a picture adds the text: ${html.slice(0, 160)}`);
    }

    // a refused message, and back to it in the editor
    await compose();
    await page.wait(ready, 15000);
    await page.type('[name=to]', 'a@example.org b@example.org');
    await page.type('[name=subject]', 'Refused');
    await page.insert('[id=body_ifr]', 'Not lost either');
    await page.click('[data-tl-send]');
    await page.wait("document.readyState === 'complete' && document.querySelector('.alert-danger:not([hidden])') !== null");
    await page.click('[data-tl-back]');
    await page.wait(`${composed} && ${ready}`, 15000);
    t.ok((await content()).includes('Not lost either'), `the way back leads to the message in the editor: ${await content()}`);
    t.ok(page.foreign().length === 0, `nothing was asked of another host: ${page.foreign()}`);
    await prefs({});

    // long words, and languages without the newer strings
    await page.width(390);
    for (const lng of ['de_DE', 'bg_BG', 'hy_AM', 'tr_TR']) {
        await compose(`newmsg.php?lng=${lng}`);
        await fits(`in ${lng}`);
        await page.shot(`compose-${lng}`);
    }
    await page.width(1440);
    await compose('newmsg.php?lng=en_US');

    // a session that has ended answers with the login page
    const remember = await page.before(`(() => {
        const start = window.setInterval;
        window.timers = [];
        window.setInterval = (run, ms, ...more) => { window.timers.push({ run, ms }); return start(run, ms, ...more); };
    })()`);
    await compose();
    const ping = "window.timers.find(({ ms }) => ms === 120000).run()";
    await page.eval(`${ping}, true`);
    await page.wait("performance.getEntriesByType('resource').some((e) => e.name.endsWith('/ajax.php'))");
    t.ok(await page.eval(composed), 'keeping the session stays on the page');
    await page.clearCookies();
    await page.eval(`${ping}, true`);
    await page.wait(loggedOut);
    t.ok(true, 'keeping an ended session leads to the login page');
    await remember.remove();

    for (const what of ['an upload', 'a removal']) {
        await page.login('default');
        await compose();
        if (what === 'a removal') {
            await upload('a.txt', "'a'");
            await page.wait("document.querySelector('[data-tl-files] tr') !== null");
        }
        await page.clearCookies();
        if (what === 'a removal') await page.click('[data-tl-files] button');
        else await upload('a.txt', "'a'");
        await page.wait(loggedOut);
        t.ok((await text('body')).includes('session is expired'), `${what} after the session has ended leads to the login page`);
    }
};
