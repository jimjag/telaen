// Behaviour of the pages of this theme, attached through data-tl-* attributes.
(function () {
  'use strict';

  // Looks for the field itself: the text of an event may hold its name.
  function isLoginPage(text) {
    var page = new DOMParser().parseFromString(text, 'text/html');
    return page.doctype !== null && page.querySelector('input[type=password][name=f_pass]') !== null;
  }

  // Ask the site and give back the answer. An ended session answers with the login page: go there.
  function tlFetch(url, options, accept) {
    options.credentials = 'same-origin';
    options.headers = { Accept: accept || '*/*' };
    return fetch(url, options).then(function (response) {
      return response.text().then(function (text) {
        if (/\/index\.php(\?|$)/.test(response.url) || isLoginPage(text)) {
          location.assign('index.php?err=4');
          return new Promise(function () {});
        }
        return text;
      });
    });
  }

  function tlPost(url, fields, accept) {
    var body = fields instanceof FormData ? fields : new URLSearchParams(fields);
    return tlFetch(url, { method: 'POST', body: body }, accept);
  }

  // Login: show the page again in the chosen language or theme, with what was typed.
  document.querySelectorAll('select[data-tl-relogin]').forEach(function (select) {
    select.addEventListener('change', function () {
      var fields = select.form.elements;
      var query = ['lng', 'tem', 'f_user', 'six', 'f_email'].map(function (name) {
        return name + '=' + encodeURIComponent(fields[name] ? fields[name].value : '');
      });
      location.replace('index.php?' + query.join('&'));
    });
  });

  // Header search: the scope names the field. Set again on submit, as a browser may restore the scope alone.
  document.querySelectorAll('select[data-tl-search-field]').forEach(function (scope) {
    ['change', 'submit'].forEach(function (event) {
      scope.form.addEventListener(event, function () {
        scope.form.querySelector('input[type=search]').name = scope.value;
      });
    });
  });

  // Preferences: a field is disabled while the one it needs is not ticked, or has another value.
  document.querySelectorAll('[data-tl-needs]').forEach(function (field) {
    var rule = field.getAttribute('data-tl-needs').split('=');
    var other = field.form.elements[rule[0]];
    function update() {
      field.disabled = rule.length > 1 ? other.value !== rule[1] : !other.checked;
      if (field.disabled && field.type === 'checkbox') field.checked = false;
    }
    other.addEventListener('change', update);
    window.addEventListener('pageshow', update); // a browser may restore the other field alone
    update();
  });

  // Calendar in the rail: change the month in place, and open the events of a day in the dialog.
  document.querySelectorAll('[data-tl-calendar]').forEach(function (box) {
    var dialog = document.getElementById('tlEvent');
    var dialogBody = dialog.querySelector('.modal-body');

    function fail(where) {
      var note = where.querySelector(':scope > .alert') || where.insertBefore(document.createElement('div'), where.firstChild);
      note.className = 'alert alert-danger';
      note.setAttribute('role', 'alert');
      note.textContent = box.dataset.tlError;
      note.scrollIntoView({ block: 'nearest' });
    }

    // Bootstrap ignores hide() until the dialog has slid in.
    var opening = false;
    dialog.addEventListener('show.bs.modal', function () { opening = true; });
    dialog.addEventListener('shown.bs.modal', function () { opening = false; });
    function closeDialog() {
      var modal = bootstrap.Modal.getInstance(dialog);
      if (opening) dialog.addEventListener('shown.bs.modal', function () { modal.hide(); }, { once: true });
      else modal.hide();
    }

    function focusOn(id) {
      var link = id && document.getElementById(id);
      if (link) link.focus({ preventScroll: true });
    }

    function showMonth(mon, year) {
      var fields = { action: 'replaceCal', cal_month: mon, cal_year: year };
      tlPost('ajax.php', fields, 'text/html-fragment').then(function (html) {
        if (html.indexOf('id="tlCal"') === -1) throw new Error('no calendar in the answer');
        var focused = box.contains(document.activeElement) && document.activeElement.id;
        box.innerHTML = html;
        focusOn(focused);
      }).catch(function () { fail(box); });
    }

    function showDay(id) {
      tlFetch('event.php?edate=' + encodeURIComponent(id), {}, 'text/html-fragment').then(function (html) {
        if (html.indexOf('name="edate"') === -1) throw new Error('no form in the answer');
        box.querySelectorAll(':scope > .alert').forEach(function (note) { note.remove(); });
        dialogBody.innerHTML = html;
        dialog.addEventListener('hidden.bs.modal', function () { focusOn(id); }, { once: true });
        bootstrap.Modal.getOrCreateInstance(dialog).show();
      }).catch(function () { fail(box); });
    }

    box.addEventListener('click', function (event) {
      var link = event.target.closest('a[data-tl-month], a[data-tl-day]');
      if (!link) return;
      event.preventDefault();
      if (link.dataset.tlMonth) showMonth(link.dataset.tlMonth, link.dataset.tlYear);
      else showDay(link.id);
    });

    dialog.addEventListener('submit', function (event) {
      event.preventDefault();
      var fields = new FormData(event.target);
      var buttons = dialogBody.querySelectorAll('button');
      fields.append(event.submitter.name, event.submitter.value);
      buttons.forEach(function (button) { button.disabled = true; });
      tlPost('event.php', fields, 'application/json').then(function (text) {
        if (!JSON.parse(text).ok) throw new Error('not saved');
        var shown = document.getElementById('tlCal').dataset;
        closeDialog();
        showMonth(shown.tlMon, shown.tlYear);
      }).catch(function () {
        buttons.forEach(function (button) { button.disabled = false; });
        fail(dialogBody);
      });
    });
  });

  // Read page: the frame is as high as the message in it.
  document.querySelectorAll('iframe[data-tl-fit]').forEach(function (frame) {
    var width;
    function fit() {
      var page = frame.contentDocument;
      width = frame.clientWidth;
      if (!page || !page.scrollingElement) {
        frame.style.height = '';
        return;
      }
      // measured at no height, as a document is never less high than its frame; the box keeps the page from jumping
      frame.parentNode.style.minHeight = frame.offsetHeight + 'px';
      frame.style.height = '0';
      // the scroll bar this brings must not take room from the text
      var bar = width - page.scrollingElement.clientWidth;
      frame.style.width = width + bar + 'px';
      var wide = page.scrollingElement.scrollWidth > width;
      var height = page.documentElement.scrollHeight + (wide ? bar : 0);
      frame.style.width = '';
      // more than enough first: a scroll bar that is there stays while the text beside it is too high
      frame.style.height = 2 * page.documentElement.scrollHeight + 'px';
      page.documentElement.getBoundingClientRect();
      frame.style.height = height + 'px';
      frame.parentNode.style.minHeight = '';
    }
    frame.addEventListener('load', fit);
    // it may have loaded before this script ran
    if (frame.contentDocument && frame.contentDocument.readyState === 'complete' && frame.contentWindow.location.href !== 'about:blank') {
      fit();
    }
    // a phone reports a new height each time its address bar comes or goes
    window.addEventListener('resize', function () {
      if (frame.clientWidth !== width) {
        fit();
      }
    });
  });

  // Read page: the notice goes once its link has loaded the pictures into the frame.
  document.querySelectorAll('[data-tl-images]').forEach(function (link) {
    link.addEventListener('click', function () {
      link.closest('.tl-notice').hidden = true;
    });
  });

  // Read page: Delete asks first.
  document.querySelectorAll('.tl-readform [data-tl-confirm]').forEach(function (button) {
    button.addEventListener('click', function (event) {
      if (!confirm(button.dataset.tlConfirm)) {
        event.preventDefault();
      }
    });
  });

  // Read page: the server names the receipt only when one is to be asked about.
  document.querySelectorAll('[data-tl-receipt]').forEach(function (box) {
    var data = box.dataset;
    window.addEventListener('load', function () {
      if (!confirm(data.tlQuestion)) {
        return;
      }
      tlPost('ajax.php', { action: data.tlReceipt, folder: data.tlFolder, uidl: data.tlUidl }).then(function (reply) {
        if (reply.indexOf('success') !== 0) {
          alert(reply.indexOf('error') === 0 ? reply : data.tlFailed);
        }
      }, function () {
        alert(data.tlFailed);
      });
    });
  });

  // Message list: select all, row highlight and the selected count.
  document.querySelectorAll('.tl-msgs').forEach(function (list) {
    var all = document.querySelector('input[name=chkall]');
    var count = document.querySelector('[data-tl-selcount]');
    if (!all || !count) return;
    var boxes = list.querySelectorAll('.tl-msg-check input');
    function sync() {
      var n = 0;
      boxes.forEach(function (box) {
        box.closest('.tl-msg').classList.toggle('tl-selected', box.checked);
        if (box.checked) n++;
      });
      all.checked = n > 0 && n === boxes.length;
      all.indeterminate = n > 0 && n < boxes.length;
      count.textContent = n;
      count.parentNode.hidden = !n;
    }
    all.addEventListener('change', function () {
      boxes.forEach(function (box) { box.checked = all.checked; });
      sync();
    });
    list.addEventListener('change', sync);
    window.addEventListener('pageshow', sync); // a browser may restore the boxes when it goes back
    sync();
  });

  // A dialog opened from a menu gives the focus back to the button of the menu: its own item is hidden by then.
  document.querySelectorAll('.dropdown-menu [data-bs-toggle="modal"]').forEach(function (item) {
    document.querySelector(item.dataset.bsTarget).addEventListener('hidden.bs.modal', function () {
      item.closest('.dropdown').querySelector('[data-bs-toggle="dropdown"]').focus();
    });
  });

  // Compose: the entries of an address list that hold no address at all. The server judges the rest.
  function badRecipients(list) {
    var entries = [], entry = '', quoted = false, open = false;
    if (list === '') return [];
    for (var i = 0; i < list.length; i++) {
      var c = list.charAt(i);
      if (c === '<') open = true;
      if (c === '>') open = false;
      if (c === '"') quoted = !quoted;
      if ((c === ',' || c === ';') && !quoted && !open) {
        entries.push(entry);
        entry = '';
      } else {
        entry += c;
      }
    }
    entries.push(entry);
    return entries.map(function (text) {
      var match = /.*<(.*)>/.exec(text);
      return match ? match[1] : text;
    }).filter(function (address) { return !/\S@\S/.test(address); });
  }

  function showAlert(box, text) {
    box.textContent = text;
    box.hidden = false;
    box.scrollIntoView({ block: 'center' });
  }

  document.querySelectorAll('form[data-tl-compose]').forEach(function (form) {
    var fields = form.elements, strings = form.dataset;
    var alertBox = document.querySelector('[data-tl-alert]');

    if (strings.tlHtml === '1' && window.tinymce) {
      tinymce.init({
        license_key: 'gpl',
        selector: '#body',
        base_url: 'inc/vendor/tinymce',
        suffix: '.min',
        promotion: false,
        branding: false,
        menubar: false,
        elementpath: false,
        plugins: 'lists link autolink',
        toolbar: 'undo redo | blocks | bold italic underline | bullist numlist blockquote | alignleft aligncenter alignright | link removeformat',
        toolbar_mode: 'wrap',
        invalid_elements: 'script,applet,iframe,object,embed', // the editor would turn the last two into frames
        convert_urls: false, // a link to this host would be sent without its host
        paste_data_images: false, // sent as data: addresses, which Telaen does not show in a mail
        paste_postprocess: function (editor, pasted) { // that option misses pictures inside HTML: they are blob: by then
          pasted.node.querySelectorAll('img[src^="blob:"], img[src^="data:"]').forEach(function (img) { img.remove(); });
        },
        content_css: strings.tlEditorCss
      });
    }

    form.addEventListener('submit', function (event) {
      var lists = [fields.to.value, fields.cc.value, fields.bcc.value];
      var bad = [].concat.apply([], lists.map(badRecipients));
      if (window.tinymce) tinymce.triggerSave();
      alertBox.hidden = true;
      if (!lists.join('').trim()) {
        event.preventDefault();
        showAlert(alertBox, strings.tlNoRecipients);
      } else if (bad.length) {
        event.preventDefault();
        showAlert(alertBox, [bad.length > 1 ? strings.tlBadMany : strings.tlBadOne]
          .concat(bad, bad.length > 1 ? strings.tlCheckMany : strings.tlCheckOne).join('\n'));
      }
    });
    // Enter in a field would press Send; some fields are outside the form element
    document.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' && event.target.tagName === 'INPUT' && event.target.form === form) event.preventDefault();
    });

    document.querySelectorAll('[data-tl-signature]').forEach(function (box) {
      box.addEventListener('change', function () {
        var editor = window.tinymce && window.tinymce.get('body');
        if (!box.checked) return;
        box.disabled = true;
        if (fields.is_html.value !== 'true') {
          fields.body.value += '\r\n\r\n----\r\n' + fields.sig.value;
        } else if (editor && editor.initialized) {
          editor.undoManager.transact(function () {
            // not sanitized here: newmsg.php has escaped the signature
            editor.dom.add(editor.getBody(), 'p', null, '<br>----<br>' + fields.sig.value);
          });
        } else {
          fields.body.value += '<br><br>----<br>' + fields.sig.value;
        }
      });
    });

    // The picker adds to the field whose button opened it.
    var target = null;
    document.querySelectorAll('[data-tl-picker]').forEach(function (button) {
      button.addEventListener('click', function () { target = fields[button.dataset.tlPicker]; });
    });
    var picker = document.getElementById('tlContacts'), slidIn = false;
    picker.addEventListener('shown.bs.modal', function () { slidIn = true; });
    picker.addEventListener('hide.bs.modal', function () { slidIn = false; });
    function closePicker() { bootstrap.Modal.getInstance(picker).hide(); }
    picker.querySelectorAll('[data-tl-email]').forEach(function (contact) {
      contact.addEventListener('click', function () {
        // a quote inside the name would end it, and the rest would be read as more recipients
        var name = contact.dataset.tlName.replace(/"/g, '');
        var address = name ? '"' + name + '" <' + contact.dataset.tlEmail + '>' : contact.dataset.tlEmail;
        if (target) target.value = target.value === '' ? address : target.value + ', ' + address;
        target = null; // a second click while it closes adds nothing
        // Bootstrap ignores hide() until the dialog has slid in
        if (slidIn) closePicker();
        else picker.addEventListener('shown.bs.modal', closePicker, { once: true });
      });
    });

    // Keep the session while a message is being written.
    window.setInterval(function () {
      tlPost('ajax.php', { action: 'pingSession' }).catch(function () {});
    }, 120000);
  });

  // Compose: files are sent and removed without leaving the page.
  document.querySelectorAll('form[data-tl-upload]').forEach(function (form) {
    var strings = form.dataset, input = form.querySelector('input[type=file]');
    var rows = form.querySelector('[data-tl-files]'), table = rows.closest('table');
    var alertBox = form.querySelector('[data-tl-upload-alert]');
    var progress = form.querySelector('.progress'), bar = form.querySelector('.progress-bar');
    var buttons = [form.querySelector('[type=submit]'), document.querySelector('[data-tl-send]')];

    function draw(files) {
      rows.replaceChildren.apply(rows, files.map(function (file) {
        var row = form.querySelector('[data-tl-file-row]').content.querySelector('tr').cloneNode(true);
        row.querySelectorAll('[data-tl-text]').forEach(function (cell) { cell.textContent = file[cell.dataset.tlText]; });
        row.querySelector('[data-tl-remove]').dataset.tlRemove = file.id;
        return row;
      }));
      table.hidden = !files.length;
      form.querySelector('[data-tl-no-files]').hidden = files.length > 0;
    }

    function move(percent) {
      bar.style.width = percent + '%';
      bar.textContent = percent + '%';
      progress.setAttribute('aria-valuenow', percent);
    }

    // Sending waits for this, or the message would go without the file.
    function busy(on) {
      buttons.forEach(function (button) { button.disabled = on; });
    }

    function post(body, done) {
      var request = new XMLHttpRequest();
      function failed() {
        busy(false);
        progress.hidden = true;
        showAlert(alertBox, strings.tlFailed);
      }
      alertBox.hidden = true;
      busy(true);
      request.open('POST', 'upload.php');
      request.setRequestHeader('Accept', 'application/json');
      request.upload.onprogress = function (event) {
        if (event.lengthComputable) move(Math.round(100 * event.loaded / event.total));
      };
      request.onerror = failed;
      request.onload = function () {
        var files = null;
        // an ended session answers with the login page
        if (/\/index\.php(\?|$)/.test(request.responseURL) || isLoginPage(request.responseText)) {
          location.assign('index.php?err=4');
          return;
        }
        try { files = JSON.parse(request.responseText); } catch (e) { /* not the list */ }
        if (!Array.isArray(files)) return failed();
        busy(false);
        progress.hidden = true;
        draw(files);
        done(files);
      };
      request.send(body);
    }

    form.addEventListener('submit', function (event) {
      var file = input.files[0], limit = Number(strings.tlLimit), before = rows.children.length;
      event.preventDefault();
      if (!file) return showAlert(alertBox, strings.tlNoFile);
      if (limit > 0 && file.size > limit) return showAlert(alertBox, strings.tlTooBig);
      move(0);
      progress.hidden = false;
      post(new FormData(form), function (files) {
        input.value = '';
        if (files.length <= before) showAlert(alertBox, strings.tlFailed);
      });
    });
    rows.addEventListener('click', function (event) {
      var button = event.target.closest('[data-tl-remove]');
      if (button) post(new URLSearchParams({ rem: button.dataset.tlRemove }), function () {});
    });
  });

  // Not sent: back to the message, as the browser kept it.
  document.querySelectorAll('[data-tl-back]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      event.preventDefault();
      history.back();
    });
  });
})();
