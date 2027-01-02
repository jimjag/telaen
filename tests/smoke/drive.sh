#!/bin/sh
# Walk the main pages of a site started by site.sh and report PHP diagnostics.
#   drive.sh <workdir> [base-url]
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
WORK=$1; BASE=${2:-http://127.0.0.1:${TLN_HTTP_PORT:-8143}}
. "$HERE/lib.sh"

req login-page index.php
expect_field_named f_pass
expect_login_page
reject 'error:</b>'
expect '<option value="en_US" selected="selected">English (US)</option>'
reject_only_theme      # there is one theme, so nothing to choose
req login-bad-page 'index.php?err=1&lng=1&tem=0'
expect '<b>System error:</b> Error connecting to the server'
req login-err-0 'index.php?err=0'
expect '<b>Login error:</b> Please check your username or password'
req login-err-2 'index.php?err=2'
expect '<b>System error:</b> Error getting your messages'
req login-err-4 'index.php?err=4'
expect '<b>Login error:</b> Your session is expired'
for e in err=3 err=x err= 'err%5B%5D=0'; do
    req login-err-other "index.php?$e"
    expect '<b>System error:</b> System failure'
done
req login-kept 'index.php?lng=de_DE&f_email=a%2Bb%40example.com'
expect '<option value="de_DE" selected="selected">'
expect 'value="a+b@example.com"'
# the login page of a site with other settings
CONFIG="$WORK/include/config/configv2.php"
/bin/cp "$CONFIG" "$WORK/configv2.kept"
cat >> "$CONFIG" <<'CONF'
$config['mail_server_type'] = 'ONE-FOR-EACH';
$config['mail_servers'] = [['domain' => 'one.example'], ['domain' => 'two.example']];
$config['themes']['gone'] = 'No such directory';
$config['themes']['second'] = 'A second one';
CONF
req login-servers 'index.php?six=1&f_user=bob'
expect_field_named f_user
reject_field_named f_email
expect 'value="bob"'
expect '<option value="1" selected="selected">@two.example</option>'
expect 'name="tem"'
expect 'value="second"'
reject_missing_theme gone
req login-second-theme 'index.php?tem=second'
expect '<title>A second theme</title>'
cat >> "$CONFIG" <<'CONF'
$config['mail_servers'] = [['domain' => 'one.example']];
$config['themes'] = [$config['default_theme'] => 'The only one'];
CONF
req login-one-server 'index.php?six=7'
expect '@one.example'
expect 'name="six" value="0"'
reject_only_theme
echo "\$config['allow_user_change_language'] = \$config['allow_user_change_theme'] = false;" >> "$CONFIG"
req login-no-choice index.php
expect_field_named f_pass
reject '<select'
/bin/cp "$WORK/configv2.kept" "$CONFIG"
req login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
# as shipped, a redirect names no host: behind a proxy PHP does not know the one the browser uses
tr -d '\r' < "$WORK/headers.txt" | grep -qiE '^Location: [a-z_]+\.php' \
    || { echo "  MISSING: a relative redirect after login"; FAILED=$((FAILED + 1)); }
for f in bootstrap/bootstrap.min.css bootstrap/bootstrap.bundle.min.js \
    bootstrap-icons/bootstrap-icons.min.css bootstrap-icons/fonts/bootstrap-icons.woff2 \
    fonts/source-sans-3-latin-wght-normal.woff2 fonts/source-sans-3-latin-ext-wght-normal.woff2 \
    fonts/source-sans-3-cyrillic-wght-normal.woff2 fonts/source-sans-3-greek-wght-normal.woff2 \
    tinymce/tinymce.min.js tinymce/themes/silver/theme.min.js tinymce/models/dom/model.min.js tinymce/icons/default/icons.min.js \
    tinymce/plugins/lists/plugin.min.js tinymce/plugins/link/plugin.min.js tinymce/plugins/autolink/plugin.min.js \
    tinymce/skins/ui/oxide/skin.min.css tinymce/skins/ui/oxide/content.min.css; do
    req vendor-file "inc/vendor/$f"
    case $code in '200 '*) served=yes ;; *) served=no ;; esac
    if [ $served = no ] || [ ! -s "$LAST" ] || ! cmp -s "$LAST" "$HERE/../../public_html/inc/vendor/$f"; then
        echo "  MISSING: inc/vendor/$f"; FAILED=$((FAILED + 1))
    fi
done
req prefs preferences.php
expect_field_named real_name
expect_shell
expect_prefs_tab prefs
expect 'No filters available.'
reject 'Preferences saved'
expect '<option value="+0000" selected="selected">'
req prefs-save preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
expect 'Preferences saved'
expect_prefs_tab prefs
req messages 'messages.php?folder=inbox'
expect_shell
expect 'Lunch on Friday?'
expect 'sum'
UNREAD=$(stated_unread)
set -- $(uidl_of 'Lunch on Friday'); IX1=${1:-0}; U1=${2:-none}
set -- $(uidl_of 'sum'); IX2=${1:-1}; U2=${2:-none}
set -- $(uidl_of 'You have won'); IX3=${1:-2}; U3=${2:-none}
echo "  uidls: $U1 $U2 $U3"
[ "$UNREAD" -eq 3 ] || { echo "  MISSING: the list page says $UNREAD are unread, not 3"; FAILED=$((FAILED + 1)); }
req rail folders.php
expect_shell
expect_rail_unread inbox "$UNREAD"
grep -q "'imap'" "$WORK/include/config/configv2.php" || reject 'delfolder='      # no folder but Telaen's own yet

req read-plain "readmsg.php?folder=inbox&ix=$IX1&uidl=$U1"
expect_shell
expect 'sendReceipt'
expect 'Lunch on Friday?'
expect 'Send one to alice@example.org?'
req read-plain-again "readmsg.php?folder=inbox&uidl=$U1"
reject 'sendReceipt'
req rail-read folders.php
expect_rail_unread inbox $((UNREAD - 1))
req unread-plain process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req read-plain-unread "readmsg.php?folder=inbox&uidl=$U1"
reject 'sendReceipt'
req body-plain "show_body.php?folder=inbox&ix=$IX1&uidl=$U1"
expect 'Are you free for lunch on Friday?'
expect 'target="_blank" rel="noopener noreferrer">http://example.org/menu</a>'
req read-multipart "readmsg.php?folder=inbox&ix=$IX2&uidl=$U2"
expect 'pixel.png'
expect 'notes.txt'
# the name of a picture or a text opens it in a tab of its own
expect_viewable pixel.png
expect_viewable notes.txt
req view-text "download.php?folder=inbox&ix=$IX2&uidl=$U2&name=notes.txt" -D "$WORK/headers.txt"
expect 'attached notes'
grep -qi '^Content-Type: text/plain; charset=utf-8' "$WORK/headers.txt" && grep -qi '^Content-Disposition: inline' "$WORK/headers.txt" \
    && grep -qi '^X-Content-Type-Options: nosniff' "$WORK/headers.txt" \
    || { echo "  MISSING: text attachment is not shown as text"; FAILED=$((FAILED + 1)); }
req body-multipart "show_body.php?folder=inbox&ix=$IX2&uidl=$U2"
expect 'sum'
reject '<script>'
reject 'onclick'
req read-html "readmsg.php?folder=inbox&ix=$IX3&uidl=$U3"
expect 'You have won'
req body-html "show_body.php?folder=inbox&ix=$IX3&uidl=$U3"
expect 'spam.example/claim'
req headers "readmsg.php?folder=inbox&ix=$IX1&uidl=$U1"
expect_headers 'plain-1@example.org'
req download "download.php?folder=inbox&ix=$IX2&uidl=$U2&name=notes.txt&down=1"
expect 'attached notes'
req download-inline "download.php?folder=inbox&ix=$IX2&uidl=$U2&name=pixel.png"

# the old pages and scripts are gone, and the dialog endpoints show no page of their own
gone gone-headers "headers.php?folder=inbox&uidl=$U1"
gone gone-picker 'quick_address.php?where=to'
for f in inc/js/common.js inc/js/newmsg_js.php inc/js/calendar.js inc/vendor/jquery-1.11.3.min.js inc/vendor/jquery.form.min.js \
    inc/vendor/editors/tinymce/tinymce.gzip.js inc/themes/default/webmail.js inc/themes/default/webmail.css \
    inc/themes/default/header.tpl inc/themes/default/login.tpl inc/themes/default/shell-top.tpl inc/themes/old/senti/login.tpl \
    inc/themes/orig/webmail.js inc/themes/orig/login.tpl images/logo.gif \
    redir.php get_message_list.php docs/NOTICE.txt docs/UPGRADE.txt \
    inc/vendor/VENDOR.md inc/vendor/bootstrap/LICENSE inc/vendor/bootstrap-icons/LICENSE inc/vendor/fonts/OFL.txt \
    inc/vendor/tinymce/license.md inc/vendor/tinymce/notices.txt \
    inc/vendor/bootstrap-icons/fonts/bootstrap-icons.woff inc/vendor/tinymce/skins/content/default/content.min.css; do
    gone gone-file "$f"
done
for page in catch.php block_address.php; do
    req gone-window "$page?folder=inbox&uidl=$U2"
    at "readmsg.php?folder=inbox&uidl=$U2"
done
req gone-event "event.php?edate=d_$(date +%Y%m)15"
at messages.php

req compose newmsg.php
expect_field_named subject
expect_shell
req compose-to 'newmsg.php?nameto=Alice&mailto=alice@example.org'
expect_field to '&quot;Alice&quot; &lt;alice@example.org&gt;'
req reply newmsg.php -d rtype=reply -d "uidl=$U1" -d folder=inbox
expect 'Lunch on Friday?'
req reply-all newmsg.php -d rtype=replyall -d "uidl=$U2" -d folder=inbox
reject 'notes.txt'      # a reply does not send the files back
# an empty place in a header loses nobody
expect_field to 'zoe.reply@example.org, dan@example.org'
expect_field cc 'carol@example.net, fay@example.net'
req reply-gap-from newmsg.php -d rtype=reply -d "uidl=$U3" -d folder=inbox
expect_field to '&quot;Prize Dept&quot; &lt;win@spam.example&gt;'
req forward newmsg.php -d rtype=forward -d "uidl=$U2" -d folder=inbox
expect 'notes.txt'
req send newmsg.php -d todo=send -d 'to=alice@example.org' -d 'cc=Carol <carol@example.net>' -d bcc= \
    -d 'subject=Smoke test Zoë' --data-urlencode 'body=Hello from the smoke test.
Second line: Zoë, C:\dir' -d priority=3 -d folder=inbox
expect 'This e-mail has been sent'
expect 'href="messages.php"'
expect_shell
[ -f "$WORK/spool/001.eml" ] && grep -q 'Hello from the smoke test' "$WORK/spool/001.eml" \
    || { echo "  MISSING: message did not reach the SMTP spool"; FAILED=$((FAILED + 1)); }
perl -MEncode -MMIME::QuotedPrint -MMIME::Base64 -0777 -ne '
    my ($s) = /^Subject: (.*)$/m; $s = decode("MIME-Header", $s); my ($h, $b) = split /\r\n\r\n/, $_, 2;
    $b = decode_qp($b) if $h =~ /quoted-printable/i; $b = decode_base64($b) if $h =~ /Encoding: base64/i;
    exit !($s =~ /Zo\x{eb}/ && $b =~ /test\.\r?\nSecond line: Zo\xc3\xab, C:\\dir/)' "$WORK/spool/001.eml" \
    || { echo "  MISSING: accents, line breaks or backslashes were lost in the sent message"; FAILED=$((FAILED + 1)); }
grep -q 'filename=pixel.png' "$WORK/spool/001.eml" && grep -q 'filename=notes.txt' "$WORK/spool/001.eml" \
    || { echo "  MISSING: the forwarded files were not sent"; FAILED=$((FAILED + 1)); }
req send-html newmsg.php -d todo=send -d 'to=alice@example.org' -d cc= -d bcc= -d is_html=true \
    -d 'subject=HTML mail' -d 'body=<p>Hello <b>bold</b></p>' -d priority=1 -d requireReceipt=1 -d folder=inbox
[ -f "$WORK/spool/002.eml" ] || { echo "  MISSING: HTML message did not reach the SMTP spool"; FAILED=$((FAILED + 1)); }
# a file that is gone must be reported, not left out in silence
req forward-again newmsg.php -d rtype=forward -d "uidl=$U2" -d folder=inbox
perl -e 'unlink glob $ARGV[0]' "$WORK/data/*/_attachments/*/*"
req send-missing newmsg.php -d todo=send -d 'to=alice@example.org' -d cc= -d bcc= -d 'subject=Lost file' \
    -d body=x -d priority=3 -d folder=inbox
expect 'notes.txt'
expect 'It was not possible to send this e-mail'
expect_shell
[ ! -f "$WORK/spool/003.eml" ] || { echo "  UNEXPECTED: sent without its files"; FAILED=$((FAILED + 1)); }
# the receipt goes to the address in the message, whatever else is posted
req receipt ajax.php -d action=sendReceipt -d folder=inbox -d "uidl=$U1" -d recipient=mallory@example.net \
    -d 'receipt_subj=Buy' -d 'receipt_msg=spam'
expect 'success'
grep -q '^To: alice@example.org' "$WORK/spool/003.eml" && grep -q 'Lunch on Friday' "$WORK/spool/003.eml" \
    && grep -qi '^Auto-Submitted: auto-replied' "$WORK/spool/003.eml" \
    && ! grep -qE 'mallory|Buy|spam\b' "$WORK/spool/003.eml" \
    && grep -qi 'charset=utf-8' "$WORK/spool/003.eml" \
    || { echo "  MISSING: a read receipt to the sender"; FAILED=$((FAILED + 1)); }
req receipt-twice ajax.php -d action=sendReceipt -d folder=inbox -d "uidl=$U1"
reject 'success'
[ ! -f "$WORK/spool/004.eml" ] || { echo "  UNEXPECTED: a second receipt"; FAILED=$((FAILED + 1)); }
req upload-page upload.php -D "$WORK/headers.txt"
grep -qi '^Content-Type: application/json' "$WORK/headers.txt" \
    || { echo "  MISSING: upload.php did not answer with JSON"; FAILED=$((FAILED + 1)); }
printf 'smoke attachment\n' > "$WORK/att.txt"
req compose-again newmsg.php
upload upload -F "userfile=@$WORK/att.txt;type=text/plain"
[ "$(uploaded | cut -d' ' -f2-)" = att.txt ] || { echo "  MISSING: the uploaded file in the list"; FAILED=$((FAILED + 1)); }
upload upload-twin -F "userfile=@$WORK/att.txt;type=text/plain"
upload upload-long -F "userfile=@$WORK/att.txt;type=text/plain;filename=<b>$(printf 'n%.0s' $(seq 1 240)).txt"
uploaded | grep -q '^u__[0-9a-f]* <b>nnn' || { echo "  MISSING: the long name in the list"; FAILED=$((FAILED + 1)); }
reject '<b>'
upload upload-tag -F "userfile=@$WORK/att.txt;type=text/plain;filename=<b>x.txt"
uploaded | grep -q ' <b>x\.txt$' || { echo "  MISSING: <b>x.txt in the list"; FAILED=$((FAILED + 1)); }
reject '<b>'
TWIN=$(uploaded | head -1 | cut -d' ' -f1)
upload upload-remove -d "rem=$TWIN"
reject "${TWIN:-no file}"
[ "$(uploaded | grep -c ' att\.txt$')" -eq 1 ] || { echo "  MISSING: the other file of that name should remain"; FAILED=$((FAILED + 1)); }
req sent 'messages.php?folder=sent'
OWN=$(row_uidl 'HTML mail')

req folders folders.php
req folders-german 'folders.php?lng=de_DE'
expect_shell
expect_rail_folder inbox Posteingang
req folders-english 'folders.php?lng=en_US'
req folder-new folders.php -d newfolder=Projects
expect 'Projects'
req folder-list 'messages.php?folder=Projects'
req own-moved process.php -d decision=move -d aval_folders=Projects -d start_pos=0 -d end_pos=20 -d "msg_$OWN=1" -d folder=sent
req own-read "readmsg.php?folder=Projects&uidl=$OWN"
expect 'HTML mail'
reject 'sendReceipt'
req move process.php -d decision=move -d aval_folders=Projects -d start_pos=0 -d end_pos=20 -d "msg_$U3=1" -d folder=inbox
req moved 'messages.php?folder=Projects'
MOVED=$LAST
expect 'You have won'
req mark process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req unmark process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
# st_only_read is on, so only a message marked read goes to the trash
req mark-again process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req delete process.php -d decision=delete -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req trash 'messages.php?folder=trash'
expect 'Lunch on Friday?'
BLOCK="readmsg.php?folder=Projects&uidl=$(row_uidl 'You have won' "$MOVED")"
req block "$BLOCK"
expect_offer block_address 'win@spam.example'
# the address that was shown for a number must still be the one it stands for
req block-stale block_address.php -d folder=Projects -d "uidl=$(row_uidl 'You have won' "$MOVED")" -d 'fFilter[]=0' -d 'address[0]=other@example.org'
req block-kept "$BLOCK"
expect_offer block_address 'win@spam.example'
req block-save block_address.php -d folder=Projects -d "uidl=$(row_uidl 'You have won' "$MOVED")" -d 'fFilter[]=0'
expect_dialog_done
req block-again "$BLOCK"
reject_offer block_address 'win@spam.example'
req block-listed preferences.php
expect 'win@spam.example'
expect '<option value="-0300" selected="selected">'
req empty-no-token 'folders.php?empty=trash&folder=inbox&goback=true'
req not-emptied 'messages.php?folder=trash'
expect 'Lunch on Friday?'
TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
req empty-folder "folders.php?empty=trash&folder=inbox&goback=true&$TOKEN"
req emptied 'messages.php?folder=trash'
reject 'Lunch on Friday?'
req folder-del-no-token 'folders.php?delfolder=Projects'
expect 'Projects'
req folder-del "folders.php?delfolder=Projects&$TOKEN"
reject 'delfolder=Projects'
req refresh 'process.php?refr=true&folder=inbox&pag=1'
req sort 'process.php?folder=inbox&pag=1&sortby=subject&sortorder=ASC'

# a "+" stays a "+" in links
req plus-new folders.php --data-urlencode newfolder=A+B
req plus-open 'messages.php?folder=A%2BB'
expect 'folder=A%2BB'
req plus-del "folders.php?delfolder=A%2BB&$TOKEN"
reject 'delfolder=A%2BB'

# a folder name is text, not markup
req markup-new folders.php --data-urlencode 'newfolder=<u>x'
req markup-filter preferences.php -d action=addFilter -d filter_type=1 -d filter_field=1 -d filter_match=no-one \
    --data-urlencode 'filter_folder=<u>x'
expect_filter_cell '&lt;u&gt;x'      # the filter's row, not the folder list
reject '<u>x'
expect_shell
expect 'Filter added'
expect_prefs_tab filters
# an action that does nothing stays on the tab too
req filter-delete-none preferences.php -d action=delFilter
expect_prefs_tab filters
reject 'Filter deleted'
req filter-refused-folder preferences.php -d action=addFilter -d filter_type=1 -d filter_field=1 -d filter_match=refused \
    -d filter_folder=nowhere
expect_prefs_tab filters
reject 'Filter added'
req filter-refused-empty preferences.php -d action=addFilter -d filter_type=2 -d filter_field=1 -d filter_match= -d filter_folder=
expect_prefs_tab filters
reject 'Filter added'
req filter-refused-short preferences.php -d action=addFilter -d filter_type=2
expect_prefs_tab filters
reject 'Filter added'
req filter-delete preferences.php -d action=delFilter -d 'filters_array[]=1'
expect 'Filter deleted'
expect_prefs_tab filters
expect_filter_cell 'win@spam.example'
reject 'no-one'
req markup-del "folders.php?delfolder=%3Cu%3Ex&$TOKEN"

req search search.php
expect_shell
expect_field_named srcFrom
reject_msg_link
reject 'No messages matching your criteria'
req search-from search.php -d srcFrom=zoe@example.org
expect_shell
expect 'sum'
expect_msg_link
reject 'You have won'
req search-subject search.php --data-urlencode 'srcSubject=photo résumé'
expect 'photo'
expect_msg_link
req search-words search.php -d 'srcSubject=photo lunch'
expect_shell
reject_msg_link
expect 'No messages matching your criteria'
req search-body search.php --data-urlencode 'srcBody=MON voilà'
expect 'photo'

req print "printmsg.php?folder=inbox&uidl=$U2" -D "$WORK/headers.txt"
expect 'mon <b>'
expect 'notes.txt'
reject '<script>alert'
grep -qi "^Content-Security-Policy: script-src 'self' 'nonce-" "$WORK/headers.txt" \
    || { echo "  MISSING: script policy on the print page"; FAILED=$((FAILED + 1)); }
expect_print_page
expect 'zoe@example.org'

CATCH="readmsg.php?folder=inbox&uidl=$U2"
req catch "$CATCH"
expect_offer catch 'zoe@example.org'
for shown in 'address[0]=dan@example.org' 'address[1]=zoe@example.org' 'address=zoe@example.org' 'address[0][]=zoe@example.org'; do
    req catch-stale catch.php -d folder=inbox -d "uidl=$U2" -d 'ckaval[]=0' -d "$shown"
    req catch-kept "$CATCH"
    expect_offer catch 'zoe@example.org'
done
req catch-save catch.php -d folder=inbox -d "uidl=$U2" -d 'ckaval[]=0'
expect_dialog_done
req catch-again "$CATCH"
reject_offer catch 'zoe@example.org'
expect_offer catch 'dan@example.org'
req catch-shown catch.php -d folder=inbox -d "uidl=$U2" -d 'ckaval[]=1' -d 'address[1]=dan@example.org'
req catch-dan "$CATCH"
reject_offer catch 'dan@example.org'
expect_offer catch 'carol@example.net'
# a number that was not offered, or nothing ticked and so no field, leads back all the same
for form in catch.php:ckaval block_address.php:fFilter; do
    req dialog-none "${form%:*}" -d folder=inbox -d "uidl=$U2"
    at "readmsg.php?folder=inbox&uidl=$U2"
    req dialog-unknown "${form%:*}" -d folder=inbox -d "uidl=$U2" -d "${form#*:}[]=99"
    at "readmsg.php?folder=inbox&uidl=$U2"
done
req ab addressbook.php
expect 'zoe@example.org'
expect_shell
req ab-new 'addressbook.php?opt=new'
expect_shell
expect 'name="opt" value="add"'
expect_field name ''
# an image in an email can send a GET, which must not write to the book
req ab-add-no-token 'addressbook.php?opt=add' -d name=Eve -d email=eve@example.net
reject 'eve@example.net'
req ab-add "addressbook.php?opt=add&$TOKEN" -d 'name=Ann Lee' -d 'email=ann@example.com' -d 'street=1 Main St' -d city=Springfield \
    -d state=IL -d country=USA -d work=Acme -d phone=555-1 -d cell=555-2 -d 'note=met at conf' -d fax=
expect_shell
expect_contact_result status 'The contact has been added'
req ab-list addressbook.php
expect 'Ann Lee'
reject 'eve@example.net'
ABID=$(contact_link display | sed 's/.*id=//')
req ab-display "addressbook.php?opt=display&id=$ABID"
expect_shell
expect 'ann@example.com'
for text in 'Ann Lee' '1 Main St' Springfield IL Acme 555-1 555-2 'met at conf'; do expect_contact_text "$text"; done
req ab-edit "addressbook.php?opt=edit&id=$ABID"
expect "action=\"addressbook.php?$TOKEN\""
expect_shell
expect_field phone 555-1
expect_field cell 555-2
expect '>met at conf</textarea>'
req ab-save-no-token "addressbook.php?opt=save&id=$ABID"
req ab-untouched "addressbook.php?opt=expo&id=$ABID"
expect 'ann@example.com'
expect '1 Main St'
# the edit form has no country field, so none is posted
req ab-save "addressbook.php?opt=save&id=$ABID&$TOKEN" -d 'name=Ann B. Lee' -d 'email=ann@example.com' -d 'street=2 Main St' \
    -d city=Springfield -d state=IL -d work=Acme -d phone=555-1 -d cell=555-2 -d note= -d fax=
expect_contact_result status 'The contact has been saved'
req ab-renamed addressbook.php
expect 'Ann B. Lee'
ABID=$(contact_link display | sed 's/.*id=//')
req ab-expo "addressbook.php?opt=expo&id=$ABID"
expect 'BEGIN:VCARD'
expect 'ann@example.com'
expect 'Ann B. Lee'
expect '2 Main St'
reject '1 Main St'
reject 'met at conf'
expect '555-1'
expect '555-2'
expect 'USA'
reject '<html'
req ab-namesake "addressbook.php?opt=add&$TOKEN" -d 'name=Ann B. Lee' -d 'email=other@example.org'
req ab-both addressbook.php
expect 'ann@example.com'
expect 'other@example.org'
printf '%s' "$("${PHP:-php}" -r 'echo base64_encode(serialize([["name"=>"Old Pal","email"=>"old@example.com"]]));')" \
    > "$(find "$WORK/data" -type d -name _infos)/addressbook.ucf"
req ab-import addressbook.php
expect 'old@example.com'
expect 'ann@example.com'
req compose-contacts newmsg.php
expect 'data-tl-email="ann@example.com"'
expect_contact 'Old Pal' old@example.com
req ab-dele-no-token "addressbook.php?opt=dele&id=$ABID"
expect 'ann@example.com'
req ab-dele "addressbook.php?opt=dele&id=$ABID&$TOKEN"
expect_contact_result status 'The contact has been deleted'
req ab-gone addressbook.php
reject 'ann@example.com'

# a contact edited before 2.0 holds each value twice over, and the first is the right one
"${PHP:-php}" -r 'echo base64_encode(serialize(["Old Card" => "BEGIN:VCARD\nVERSION:3.0\nFN:Old Card\n"
    ."TEL;TYPE=PREF,VOICE:555-1\nTEL;TYPE=CELL,VOICE:\nTEL;TYPE=PREF,VOICE:\nTEL;TYPE=CELL,VOICE:\nEND:VCARD\n"]));' \
    > "$(find "$WORK/data" -type d -name _infos)/addressbook.vcf"
req ab-old 'addressbook.php?opt=edit&id=Old+Card'
expect_field phone 555-1
req ab-odd "addressbook.php?opt=save&id=Old+Card&$TOKEN" -d 'name=Old Card' -d email=old@card.example \
    -d 'street=1 Main; Apt 2' -d city=Springfield -d state=IL -d work=Acme= -d phone=555-9 -d cell= -d note=
req ab-odd-edit 'addressbook.php?opt=edit&id=Old+Card'
expect_field street '1 Main, Apt 2'
expect_field city Springfield
expect_field work Acme=
expect_field phone 555-9
# the old form stored empty numbers first, and added the real ones after them
"${PHP:-php}" -r 'echo base64_encode(serialize([
    "Dan" => "BEGIN:VCARD\nVERSION:3.0\nFN:Dan\nTEL;TYPE=PREF,VOICE:\nTEL;TYPE=CELL,VOICE:\n"
        ."TEL;TYPE=PREF,VOICE:555-1\nTEL;TYPE=CELL,VOICE:555-2\nEND:VCARD\n",
    "Karl" => "BEGIN:VCARD\nVERSION:3.0\nFN:Karl\nEMAIL;TYPE=INTERNET,PREF:karl@example.org\n"
        ."ADR;TYPE=PREF,HOME:;;K\xf6nigstr. 1;K\xf6ln;;;\nNOTE:gr\xfc\xdfe\nEND:VCARD\n"]));' \
    > "$(find "$WORK/data" -type d -name _infos)/addressbook.vcf"
req ab-dan 'addressbook.php?opt=edit&id=Dan'
expect_field phone 555-1
expect_field cell 555-2
# a 1.x book is not UTF-8, so the form cannot show these; saving it must keep them
req ab-karl-display 'addressbook.php?opt=display&id=Karl'
expect_contact_text "$(printf 'K\366ln')"
req ab-karl-edit 'addressbook.php?opt=edit&id=Karl'
expect_field city ''
req ab-karl "addressbook.php?opt=save&id=Karl&$TOKEN" -d name=Karl -d email=karl@example.org -d street= -d city= \
    -d state= -d work= -d phone= -d cell= -d note=
req ab-karl-expo 'addressbook.php?opt=expo&id=Karl'
for text in 'K\366nigstr. 1' 'K\366ln' 'gr\374\337e'; do
    LC_ALL=C grep -qF -- "$(printf "$text")" "$LAST" || { echo "  MISSING: accented text of an old contact"; FAILED=$((FAILED + 1)); }
done
# a form for a contact that is gone must not make a new one
req ab-stale "addressbook.php?opt=save&id=Nobody&$TOKEN" -d name=Ghost -d email=ghost@example.org
expect 'addressbook.php?opt=new'      # the list, not an empty result page
req ab-no-ghost addressbook.php
reject 'ghost@example.org'
# a namesake keeps its place when the first one goes
req ab-zed "addressbook.php?opt=add&$TOKEN" -d name=Zed -d email=zed1@example.org
req ab-zed2 "addressbook.php?opt=add&$TOKEN" -d name=Zed -d email=zed2@example.org
req ab-zed-dele "addressbook.php?opt=dele&id=Zed&$TOKEN"
req ab-zed-save "addressbook.php?opt=save&id=Zed+%3Czed2%40example.org%3E&$TOKEN" -d name=Zed -d email=zed2@example.org
req ab-zed-list addressbook.php
expect 'id=Zed+%3Czed2%40example.org%3E'
# a second contact without a name can still be opened
req ab-anon "addressbook.php?opt=add&$TOKEN" -d name= -d email=anon1@example.org
req ab-anon2 "addressbook.php?opt=add&$TOKEN" -d name= -d email=anon2@example.org
req ab-anon-list addressbook.php
expect 'anon2@example.org'
reject 'id=+%3C'
# no line of a form can add one to the card
req ab-lines "addressbook.php?opt=add&$TOKEN" --data-urlencode "name=Two
EMAIL;TYPE=INTERNET:attacker@evil.example" -d email=two@example.org -d note=x%0AEND:VCARD -d phone=1%0D%0AFN:Three
req ab-lines-list addressbook.php
expect 'mailto=two%40example.org'
reject 'mailto=attacker'
LINES=$(contact_link display Two | sed 's/.*id=//')
req ab-lines-save "addressbook.php?opt=save&id=$LINES&$TOKEN" --data-urlencode "name=Six
EMAIL;TYPE=INTERNET:attacker@evil.example" --data-urlencode "email=six@example.org
FN:Seven" -d city=x%0AEND:VCARD
req ab-lines-saved addressbook.php
expect 'mailto=six%40example.org+FN%3ASeven'
reject 'mailto=attacker'
reject 'two%40example.org'
# nor can a name in the old book
"${PHP:-php}" -r 'echo base64_encode(serialize([["name" => "Pal\nEMAIL;TYPE=INTERNET:attacker@evil.example", "email" => "pal@example.org"]]));' \
    > "$(find "$WORK/data" -type d -name _infos)/addressbook.ucf"
req ab-lines-import addressbook.php
expect 'mailto=pal%40example.org'
reject 'mailto=attacker'
reject 'id=Pal%0A'
# cards that cannot be read stop no page, and can be deleted
"${PHP:-php}" -r 'echo base64_encode(serialize([
    "Good" => "BEGIN:VCARD\nVERSION:3.0\nFN:Good\nEMAIL;TYPE=INTERNET,PREF:good@example.org\nEND:VCARD\n",
    "Plain" => "BEGIN:VCARD\nVERSION:3.0\nFN:Plain\nEMAIL:plain@example.org\nEND:VCARD\n",
    "Charset" => "BEGIN:VCARD\nVERSION:3.0\nFN:Cat\nNOTE;CHARSET=x-none:y\nEMAIL;TYPE=INTERNET,PREF:cat@evil.example\nEND:VCARD\n",
    "Typed" => "BEGIN:VCARD\nVERSION:3.0\nFN;TYPE=a:Typed\nX_WORK;TYPE=a:b\nNOTE;TYPE=a:b\nEND:VCARD\n",
    "No end" => "BEGIN:VCARD\nFN:x\n",
    "Two cards" => str_repeat("BEGIN:VCARD\nFN:x\nEND:VCARD\n", 2),
    "Cat\nNOTE" => "BEGIN:VCARD\nFN:Cat\nNOTE\nEMAIL;TYPE=INTERNET,PREF:first@evil.example\nEND:VCARD\n",
    "Cat\rNOTE" => "BEGIN:VCARD\nFN:Cat\nNOTE\nEMAIL;TYPE=INTERNET,PREF:second@evil.example\nEND:VCARD\n",
    "J\xF6rg" => "BEGIN:VCARD\nFN:J\xF6rg\nEND:VCARD\n",
    "No text" => [1], "No name" => "BEGIN:VCARD\nEND:VCARD\n"]));' > "$(find "$WORK/data" -type d -name _infos)/addressbook.vcf"
req bad-read "readmsg.php?folder=inbox&uidl=$U2"
expect 'pixel.png'
expect_offer catch 'zoe@example.org'
req bad-compose newmsg.php
expect '</html>'
expect_contact Good good@example.org
expect_contact Cat cat@evil.example
expect_contact Plain plain@example.org
for id in Good Plain Charset Typed No+end Two+cards No+text No+name J%3Frg Cat+NOTE Cat+NOTE+%282%29; do
    req bad-list addressbook.php
    expect_contact_row "$id"
    expect_shell
    [ "$id" = No+end ] && expect '>No end</a>'
    [ "$id" = J%3Frg ] && expect_contact_text "$(printf 'J\366rg')"
    for opt in display edit; do
        req "bad-$opt" "addressbook.php?opt=$opt&id=$id"
        expect '</html>'
        expect_shell
        [ "$id" = No+end ] && expect_contact_result alert 'System error'
    done
    req bad-delete "addressbook.php?opt=dele&id=$id&$TOKEN"
    req bad-deleted addressbook.php
    reject "id=$id&"
done

# an empty book, and one of two pages
req ab-empty addressbook.php
expect_shell
expect 'addressbook.php?opt=new'
reject 'opt=edit'
"${PHP:-php}" -r 'foreach (range(10, 31) as $i) { $book["P$i"] = "BEGIN:VCARD\nVERSION:3.0\nFN:P$i\nEND:VCARD\n"; }
    echo base64_encode(serialize($book));' > "$(find "$WORK/data" -type d -name _infos)/addressbook.vcf"
req ab-page-1 addressbook.php
expect_contact_pages 1 20
expect 'addressbook.php?pag=2'
expect '<a class="page-link" href="addressbook.php?pag=2">Next</a>'
expect '>P10</a>'
req ab-page-2 'addressbook.php?pag=2'
expect_contact_pages 2 2
reject '>Next</a>'
expect '>P31</a>'
# a contact of the second page leads back there
expect_new_contact 2
SHOW=$(contact_link display P31); EDIT=$(contact_link edit P31); DELE=$(contact_link dele P31)
req ab-page-show "addressbook.php?$SHOW"
expect_contact_back 2
req ab-page-edit "addressbook.php?$EDIT"
expect_contact_back 2
PAGED=$(contact_page)
req ab-page-save "addressbook.php?$TOKEN" -d opt=save -d id=P31 -d name=P31 -d email=p31@example.org ${PAGED:+-d "$PAGED"}
expect_contact_result status 'The contact has been saved'
expect_contact_back 2
req ab-page-dele "addressbook.php?$DELE"
expect_contact_result status 'The contact has been deleted'
expect_contact_back 2
req ab-page-left 'addressbook.php?pag=2'
expect_contact_pages 2 1
reject '>P31</a>'
req ab-page-odd 'addressbook.php?opt=new&pag=2%22%3E%3Cxss%3E'
expect 'addressbook.php?pag=2'
reject '<xss'
req ab-page-word 'addressbook.php?opt=new&pag=x%22%3E%3Cxss%3E'
expect_contact_back 1
reject '<xss'
req ab-page-gone 'addressbook.php?pag=3'
at 'pag=2'

DAY=d_$(date +%Y%m)15
req event "event.php?edate=$DAY" -H "Accept: $FRAGMENT"
req event-save event.php -d "edate=$DAY" -d eventn=0 -d evsave=1 -d starthour=09 -d startmin=30 -d stophour=10 -d stopmin=15 \
    -d 'etext_0=<b>Standup</b><script>x()</script>'
at messages.php      # saved, though nothing asked for an answer it could show
req event-again "event.php?edate=$DAY" -H "Accept: $FRAGMENT"
expect 'Standup'
reject '<script>x()'
req cal ajax.php -H "Accept: $FRAGMENT" -d action=replaceCal -d "cal_year=$(date +%Y)" -d "cal_month=$(date +%m)"
expect_event_day
expect_fragment
# the same day and its events, as a script asks for them
req event-part "event.php?edate=$DAY" -H "Accept: $FRAGMENT"
expect 'Standup'
reject '<script>x()'
expect_fragment
EVENT=$(grep -oE 'value="e_[0-9]{8}_[0-9a-f]{10,}"' "$LAST" | head -1 | sed 's/^value="//; s/"$//')
event_json() {
    req "$1" event.php -H 'Accept: application/json' -d "edate=$2" -d eventn=0 -d "starthour=$3" -d startmin=30 -d stophour=23 -d stopmin=15 \
        --data-urlencode "etext_0=$4" -d "$5=1"
}
event_json event-json "$DAY" 11 'By script' evsave
expect '{"ok":true}'
event_json event-empty "$DAY" 11 ' ' evsave
expect '{"ok":false}'
event_json event-bad-hour "$DAY" 99 'Never' evsave
expect '{"ok":false}'
event_json event-gone "$EVENT" 09 '' evdelete
expect '{"ok":true}'
req event-left "event.php?edate=$DAY" -H "Accept: $FRAGMENT"
expect 'By script'
reject 'Standup'
reject 'Never'
req ping ajax.php -d action=pingSession

# what is typed in the preferences is stored as typed, and escaped where it is shown
cat > "$WORK/form.php" <<'PHP'
<?php // the preferences form of a page, as a browser would post it
$d = new DOMDocument();
@$d->loadHTML('<?xml encoding="UTF-8">'.file_get_contents($argv[1]));
$x = new DOMXPath($d);
$post = [];
foreach ($x->query('//form[@id="prefs_form"]//*[@name]') as $e) {
    $name = $e->getAttribute('name');
    if ($e->nodeName == 'select') {
        $o = $x->query('.//option[@selected]', $e)->item(0) ?? $x->query('.//option', $e)->item(0);
        $post[$name] = $o->getAttribute('value');
    } elseif ($e->nodeName == 'textarea') {
        $post[$name] = preg_replace('/\r?\n/', "\r\n", $e->textContent);
    } elseif ($e->getAttribute('type') != 'checkbox' || $e->hasAttribute('checked')) {
        $post[$name] = $e->getAttribute('value');
    }
}
echo http_build_query($post);
PHP
form() { "${PHP:-php}" "$WORK/form.php" "$LAST"; }
# saved_shown <name> <fields>: the form shows exactly the fields that were just posted
saved_shown() {
    req "$1" preferences.php -d action=savePrefs -d "$2"
    printf 'action=savePrefs&%s' "$2" | tr '&' '\n' | sort > "$WORK/posted.txt"
    form | tr '&' '\n' | sort > "$WORK/shown.txt"
    diff "$WORK/posted.txt" "$WORK/shown.txt" > "$WORK/prefs.diff" \
        || { echo "  MISSING in $(basename "$LAST"): not shown as saved:" $(grep '^[<>]' "$WORK/prefs.diff"); FAILED=$((FAILED + 1)); }
}
# every box ticked but unmark_read_on_exit, which the default configuration forces off, then none
saved_shown options-on "real_name=On&reply_to=on&timezone=%2B0530&editor_mode=html&save_trash=1&st_only_read=1&empty_trash_on_exit=1&spamlevel=7&empty_spam_on_exit=1&save_sent=1&rpp=50&refresh_time=25&display_images=1&require_receipt=1&sig=on&add_sig=1"
saved_shown options-off "real_name=Off&reply_to=off&timezone=-1100&editor_mode=text&spamlevel=3&rpp=100&refresh_time=15&sig=off"
newest() { ls "$WORK"/spool/*.eml | tail -1; }
# spooled <header line>: the newest message in the spool has it
spooled() {
    tr -d '\r' < "$(newest)" | grep -qxF -- "$1" || { echo "  MISSING in $(basename "$(newest)"): $1"; FAILED=$((FAILED + 1)); }
}
req typed-save preferences.php -d action=savePrefs --data-urlencode "real_name=Pat O'Neil & Co" \
    --data-urlencode "reply_to=pat.o'neil@example.com" --data-urlencode "sig=Pat O'Neil & <script>alert(1)</script>" \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
expect_field real_name 'Pat O&#039;Neil &amp; Co'
FORM=$(form)
req typed-resave preferences.php -d "$FORM"
[ "$(form)" = "$FORM" ] || { echo "  MISSING: saving the form again changed it: $(form)"; FAILED=$((FAILED + 1)); }
expect_field reply_to 'pat.o&#039;neil@example.com'
expect '>Pat O&#039;Neil &amp; &lt;script&gt;alert(1)&lt;/script&gt;</textarea>'
req typed-compose newmsg.php
expect 'Pat O&#039;Neil &amp; &lt;script&gt;alert(1)&lt;/script&gt;'
reject '&amp;#039;'
req typed-send newmsg.php -d todo=send -d to=alice@example.org --data-urlencode "cc=Pat <pat.o'neil@example.com>, carol@example.net" \
    -d bcc= -d subject=Typed-values -d body=x -d priority=3 -d requireReceipt=1 -d folder=inbox
spooled "From: Pat O'Neil & Co <pat.o'neil@example.com>"
spooled "Reply-To: Pat O'Neil & Co <pat.o'neil@example.com>"
req typed-sent 'messages.php?folder=sent'
UT=$(row_uidl Typed-values)
req typed-read "readmsg.php?folder=sent&uidl=$UT"       # the reply needs it downloaded
req typed-reply-all newmsg.php -d rtype=replyall -d "uidl=$UT" -d folder=sent
expect_field cc carol@example.net      # our own address is left out
req typed-receipt ajax.php -d action=sendReceipt -d folder=sent -d "uidl=$UT"
expect 'success'
spooled "From: Pat O'Neil & Co <pat.o'neil@example.com>"
spooled "Reply-To: Pat O'Neil & Co <pat.o'neil@example.com>"
spooled "To: pat.o'neil@example.com"
# no receipt is offered for our own address
req typed-folder folders.php -d newfolder=Typed
req typed-move process.php -d decision=move -d aval_folders=Typed -d start_pos=0 -d end_pos=20 -d "msg_$UT=1" -d folder=sent
req typed-moved 'messages.php?folder=Typed'
UT=$(row_uidl Typed-values)
req typed-unread process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$UT=1" -d folder=Typed
req typed-own "readmsg.php?folder=Typed&uidl=$UT"
at "readmsg.php?folder=Typed&uidl=$UT"
expect 'Typed-values'
reject 'sendReceipt'
# in the HTML editor the signature is HTML, so it goes there escaped
req typed-html preferences.php -d "$(printf %s "$FORM" | sed 's/editor_mode=text/editor_mode=html/')"
req typed-compose-html newmsg.php
expect_field sig 'Pat O&amp;#039;Neil &amp;amp; &amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;'
reject '&lt;script&gt;alert'      # what a textarea would hand the editor as a tag
req typed-array preferences.php -d "$(printf %s "$FORM" | sed 's/real_name=[^&]*/real_name%5B%5D=x/')"
expect_field real_name ''
req typed-restore preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0

# a name in the list links to a new message for exactly that name and address
NASTY='&quot;Smith &amp; Sons #1&quot; &lt;bob+tag@example.org&gt;'
req link-as preferences.php -d action=savePrefs --data-urlencode 'real_name=Smith & Sons #1' \
    --data-urlencode 'reply_to=bob+tag@example.org' -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 \
    -d 'sig=-- Bob' -d timezone=-0300 -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
req link-send newmsg.php -d todo=send --data-urlencode 'to="Smith & Sons #1" <bob+tag@example.org>' -d cc= -d bcc= \
    -d subject=Both-ways -d body=x -d priority=3 -d folder=inbox
req link-send-odd newmsg.php -d todo=send --data-urlencode 'to="old@work.example" <new@home.example>' -d cc= -d bcc= \
    -d subject=Name-like-address -d body=x -d priority=3 -d folder=inbox
req link-sent 'messages.php?folder=sent'
TO=$(row_link Both-ways); ODD=$(row_link Name-like-address)
L=$(row_uidl Both-ways)
req link-to "${TO:-no-link}"
expect_field to "$NASTY"
req link-to-odd "${ODD:-no-link}"
expect_field to '&quot;old@work.example&quot; &lt;new@home.example&gt;'
# outside Sent the list shows, and links, the sender
req link-folder folders.php -d newfolder=Linked
req link-move process.php -d decision=move -d aval_folders=Linked -d start_pos=0 -d end_pos=20 -d "msg_$L=1" -d folder=sent
req link-moved 'messages.php?folder=Linked'
FROM=$(row_link Both-ways)
req link-from "${FROM:-no-link}"
expect_field to "$NASTY"
req link-restore preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0

# the links that pages share name the folder and carry the token
JSF='Js+%27x%27+%24y'
req js-folder folders.php --data-urlencode "newfolder=Js 'x' \$y"
req js-sent 'messages.php?folder=sent'
J=$(row_uidl Name-like-address)
req js-move process.php -d decision=move --data-urlencode "aval_folders=Js 'x' \$y" -d start_pos=0 -d end_pos=20 -d "msg_$J=1" -d folder=sent
req js-messages "messages.php?folder=$JSF"
expect_shared_links "$JSF" "$TOKEN"
J=$(first_uidl)
req js-read "readmsg.php?folder=$JSF&uidl=$J"
at "readmsg.php"
expect_shared_links "$JSF" "$TOKEN"
for page in folders search addressbook newmsg preferences; do
    req "js-$page" "$page.php?folder=$JSF"
    expect_shared_links "$JSF" "$TOKEN"
done
req js-folder-rail "folders.php?folder=$JSF"
expect_shell
expect_rail_folder "$JSF" 'Js &#039;x&#039; $y'
req js-send "newmsg.php?folder=$JSF" -d todo=send -d to=alice@example.org -d cc= -d bcc= -d subject=Shared-script \
    -d body=x -d priority=3
expect_shared_links "$JSF" "$TOKEN"

# an image in an email can name any of these; none may end the session
for stray in logout.php 'logout.php?token=0' readmsg.php download.php 'messages.php?folder=nowhere'; do
    req stray "$stray"
    req still-in 'messages.php?folder=inbox'
    reject_field_named f_pass
    expect "logout.php?$TOKEN"
done

# The rail follows each change, though the counts of an IMAP server are kept for a while.
# Redirects are not followed, as the page they lead to may ask again by itself.
change() { req "$@" --max-redirs 0; }
# counted <name> <folder> <unread>: seen from the inbox, so that the folder is not the open one
counted() {
    req "$1" 'folders.php?folder=inbox'
    expect_rail_unread "$2" "$3"
}
# count_prefs <1|0>: whether only read messages go to the trash
count_prefs() {
    req count-prefs preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
        -d save_trash=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
        -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0 -d "st_only_read=$1"
}
count_prefs 0
req count-new folders.php -d newfolder=Counted
req count-start 'folders.php?folder=inbox'
SENT_NEW=$(rail_unread sent); SENT_NEW=${SENT_NEW:-0}
TRASH_NEW=$(rail_unread trash); TRASH_NEW=${TRASH_NEW:-0}
for s in One Two Three; do
    req "count-send-$s" newmsg.php -d todo=send -d to=alice@example.org -d cc= -d bcc= -d "subject=Count-$s" -d body=x \
        -d priority=3 -d folder=inbox
done
counted count-sent sent $((SENT_NEW + 3))
req count-list 'messages.php?folder=sent'
C1=$(row_uidl Count-One); C2=$(row_uidl Count-Two); C3=$(row_uidl Count-Three)
req count-none 'folders.php?folder=inbox'
expect_rail_unread Counted 0
change count-move process.php -d decision=move -d aval_folders=Counted -d start_pos=0 -d end_pos=20 -d folder=sent \
    -d "msg_$C1=1" -d "msg_$C2=1" -d "msg_$C3=1"
counted count-moved Counted 3
expect_rail_unread sent "$SENT_NEW"
req count-counted 'messages.php?folder=Counted'
C1=$(row_uidl Count-One); C2=$(row_uidl Count-Two)
req count-again 'folders.php?folder=inbox'
change count-mark process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d folder=Counted -d "msg_$C1=1"
counted count-marked Counted 2
# reading a message counts too, on its own page and on the next
req count-read "readmsg.php?folder=Counted&uidl=$C2"
expect_rail_unread Counted 1
counted count-was-read Counted 1
change count-unread process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d folder=Counted -d "msg_$C2=1"
counted count-is-unread Counted 2
change count-delete process.php -d decision=delete -d start_pos=0 -d end_pos=20 -d folder=Counted -d "msg_$C2=1"
counted count-deleted Counted 1
expect_rail_unread trash $((TRASH_NEW + 1))
req count-emptied "folders.php?empty=Counted&folder=inbox&$TOKEN"
expect_rail_unread Counted 0
expect_rail_unread trash $((TRASH_NEW + 2))
if grep -q "'imap'" "$WORK/include/config/configv2.php"; then
    # a message that comes later is counted from the next login on
    printf 'From: s@example.org\r\nTo: bob@example.com\r\nSubject: late\r\nMessage-ID: <late@x>\r\n\r\ntext\r\n' \
        > "$WORK/dv/mail/bob/.Counted/new/1583000098.Mlate.test"
    counted count-kept Counted 0
    req count-login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
    counted count-fresh Counted 1
    TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
fi
req count-del "folders.php?delfolder=Counted&$TOKEN"
reject 'delfolder=Counted'
count_prefs 1

req logout "logout.php?$TOKEN"
req after-logout 'messages.php?folder=inbox'
expect_field_named f_pass

# a second login: the cache was cleared, the mail is still on the server
req login-2 process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req messages-2 'messages.php?folder=inbox'
expect 'sum'
reject 'Lunch on Friday?'
U=$(first_uidl)
req read-2 "readmsg.php?folder=inbox&uidl=$U"
expect 'pixel.png'
req body-2 "show_body.php?folder=inbox&uidl=$U"
expect 'mon <b>'

# sorting, previous/next and deleting from the read page, in a folder of four sizes
req sized-new folders.php -d newfolder=Sized
for s in A:1 D:600 B:200 C:400; do
    req "sized-send-${s%:*}" newmsg.php -d todo=send -d to=alice@example.org -d cc= -d bcc= -d "subject=Sized-${s%:*}" \
        --data-urlencode "body=$(printf 'padding %.0s' $(seq 1 ${s#*:}))" -d priority=3 -d folder=inbox
done
# listed <letters>: the Sized messages are listed in this order
listed() {
    got=$(LC_ALL=C grep -o 'Sized-[A-D]' "$LAST" | uniq | sed 's/Sized-//' | tr -d '\n')
    [ "$got" = "$1" ] || { echo "  MISSING in $(basename "$LAST"): order $1, not '$got'"; FAILED=$((FAILED + 1)); }
}
req sized-to 'process.php?folder=sent&pag=1&sortby=toname&sortorder=ASC'
expect_sorted toname ASC
set --
for s in A D B C; do      # stored in neither size order
    set -- "$@" -d "msg_$(row_uidl "Sized-$s")=1"
done
req sized-move process.php -d decision=move -d aval_folders=Sized -d start_pos=0 -d end_pos=20 "$@" -d folder=sent
req sized-down 'process.php?folder=Sized&pag=1&sortby=size&sortorder=DESC'
listed DCBA
req sized-up 'process.php?folder=Sized&pag=1&sortby=size&sortorder=ASC'
listed ABCD
expect_sorted size ASC
SA=$(row_uidl Sized-A); SB=$(row_uidl Sized-B); SC=$(row_uidl Sized-C); SD=$(row_uidl Sized-D)
# rpp <messages per page>
rpp() {
    req "rpp-$1" preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
        -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d "rpp=$1" -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
        -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
}
# the form does not offer 0, but a request can hold it
rpp 0
BOOK="$(find "$WORK/data" -type d -name _infos | head -1)/addressbook.vcf"
/bin/cp "$BOOK" "$WORK/book.kept"
"${PHP:-php}" -r 'echo base64_encode(serialize([]));' > "$BOOK"
req rpp-none-book addressbook.php
expect 'addressbook.php?opt=new'
expect '</html>'
/bin/cp "$WORK/book.kept" "$BOOK"
for n in 0 -5; do
    rpp "$n"
    req "rpp-book$n" addressbook.php
    expect_contact_pages 1 1
    expect '>P10</a>'
    req "rpp-book-last$n" 'addressbook.php?pag=21'
    expect_contact_pages 21 1
    expect '>P30</a>'
done
rpp 0
req rpp-none 'messages.php?folder=drafts'
expect 'No new messages in your'
req rpp-none-full 'messages.php?folder=Sized'
expect Sized-A
# a folder longer than a page is sorted as a whole
rpp 2
req sized-page-1 'messages.php?folder=Sized'
listed AB
expect_page_link Sized 2
expect '<a class="page-link" href="messages.php?folder=Sized&amp;pag=2">Next</a>'
req sized-page-2 'messages.php?folder=Sized&pag=2'
listed CD
expect_page_link Sized 1
reject '>Next</a>'
rpp 20
# a folder without a To heading sorts by date instead, and shows that
req sized-no-to 'process.php?folder=Sized&pag=1&sortby=toname&sortorder=ASC'
expect_sorted date ASC
req sized-by-size 'process.php?folder=Sized&pag=1&sortby=size&sortorder=ASC'
req sized-read "readmsg.php?folder=Sized&uidl=$SB"
expect_neighbour Sized "$SA"
expect_neighbour Sized "$SC"
req sized-delete process.php -d decision=delete -d back=true -d start_pos=1 -d end_pos=2 -d pag=1 -d "msg_$SB=1" -d folder=Sized
at "readmsg.php?folder=Sized&pag=1&uidl=$SC"
req sized-left 'messages.php?folder=Sized'
listed ACD
req sized-delete-last process.php -d decision=delete -d back=true -d start_pos=2 -d end_pos=3 -d pag=1 -d "msg_$SD=1" -d folder=Sized
at 'messages.php?folder=Sized'
listed AC
# the POP3 inbox keeps the server's order, so it has no arrow
req sized-inbox 'process.php?folder=inbox&pag=1&sortby=date&sortorder=ASC'
if grep -q "'imap'" "$WORK/include/config/configv2.php"; then
    expect_sorted date ASC
else
    reject_sorted
fi

# a bare address goes to exactly that address
req bare-send newmsg.php -d todo=send --data-urlencode "to=pat.o'neil@example.com" \
    --data-urlencode 'cc=a&b@example.com' -d bcc= -d subject=Bare-addresses -d body=x -d priority=3 -d folder=inbox
spooled "To: pat.o'neil@example.com"
spooled "Cc: a&b@example.com"
req bare-sent 'messages.php?folder=sent'
UB=$(row_uidl Bare-addresses)
req bare-read "readmsg.php?folder=sent&uidl=$UB"
req bare-reply-all newmsg.php -d rtype=replyall -d "uidl=$UB" -d folder=sent
expect_field to '&quot;Bob Tester&quot; &lt;bob@example.com&gt;, pat.o&#039;neil@example.com'
expect_field cc 'a&amp;b@example.com'
# one recipient that cannot be sent to keeps the whole message back
sent_count() { ls "$WORK"/spool/*.eml | wc -l | tr -d ' '; }
SENT=$(sent_count)
# refused <name> <to> [cc]
refused() {
    req "$1" newmsg.php -d todo=send --data-urlencode "to=$2" -d "cc=${3-carol@example.net}" -d bcc= \
        -d subject=Refused -d body=x -d priority=3 -d folder=inbox
    expect "(to): "
    [ "$(sent_count)" = "$SENT" ] || { echo "  UNEXPECTED: $1 was sent"; FAILED=$((FAILED + 1)); SENT=$(sent_count); }
}
refused refused-two 'alice@example.org bob@example.org'
expect '(to): alice@example.org bob@example.org'
# taking the backslash out would send this to someone else
refused refused-backslash 'a\b@example.org'
expect '(to): a\b@example.org'
# PHPMailer only checks an address at a domain like this while it sends
refused refused-idn 'a..b@bücher.example'
expect '(to): a..b@'
# it is named when nobody else is left to send to, too
refused refused-alone 'alice@example.org bob@example.org' ''
expect '(to): alice@example.org bob@example.org'
refused refused-idn-alone 'a..b@bücher.example' ''
expect '(to): a..b@'
# without any recipient there is nothing to show: no script is needed to get away
req nobody-send newmsg.php -d todo=send -d to= -d cc= -d bcc= -d subject=Nobody -d body=x -d priority=3 -d folder=inbox
at 'index.php?err=3'
[ "$(sent_count)" = "$SENT" ] || { echo "  UNEXPECTED: sent to nobody"; FAILED=$((FAILED + 1)); }
req twice-send newmsg.php -d todo=send -d 'to=alice@example.org, alice@example.org' -d cc=alice@example.org -d bcc= \
    -d subject=Twice -d body=x -d priority=3 -d folder=inbox
[ "$(sent_count)" = "$((SENT + 1))" ] || { echo "  MISSING: a message to one address given twice"; FAILED=$((FAILED + 1)); }
spooled "To: alice@example.org"
# an empty place in a list loses nobody
req gap-send newmsg.php -d todo=send -d 'to=alice@example.org, , bob@example.org' \
    -d 'cc=carol@example.net, , dan@example.net' -d 'bcc=erin@example.net, , fay@example.net' -d subject=Gaps -d body=x \
    -d priority=3 -d folder=inbox
spooled "To: alice@example.org, bob@example.org"
spooled "Cc: carol@example.net, dan@example.net"
# a link to an address with accents fills the To field
req accent-to 'newmsg.php?nameto=Jos%C3%A9&mailto=jos%C3%A9@example.com'
expect_field to '&quot;José&quot; &lt;josé@example.com&gt;'
# the browser's own check lets through what can be sent
if command -v node >/dev/null; then
    cat > "$WORK/check-mail.js" <<'JS'
const script = require('fs').readFileSync(process.argv[2], 'utf8');
const [check] = script.match(/function badRecipients\(list\) \{[\s\S]*?\n  \}/);
const [good, bad] = [["josé@example.com", "o'@example.com", "bob@münchen.de", "Bob <a&b@example.com>",
    "pat.o'neil@example.com, bob@example.com (Bob)", 'Team: a@example.org, b@example.org'], ['bob', '@example.com', 'bob @example.com']];
const errors = new Function('list', check + ' return list.flatMap((text) => badRecipients(text));');
if (errors(good).length) console.log('refused: ' + errors(good).join(' | '));
for (const b of bad) if (!errors([b]).length) console.log('accepted: ' + b);
console.log('done');
JS
    GOT=$(node "$WORK/check-mail.js" "$HERE/../../public_html/inc/themes/default/telaen.js" 2>&1)
    [ "$GOT" = done ] || { echo "  UNEXPECTED from check_mail: $GOT"; FAILED=$((FAILED + 1)); }
fi

# IMAP folder names may end in a space, and "Work " is not "Work"
if grep -q "'imap'" "$WORK/include/config/configv2.php"; then
    cat > "$WORK/folders-cli.php" <<'PHP'
<?php
// make: the folders below, one message each. Always: print "[name]:messages" for every folder
require $argv[1];
$c = new Telaen\ImapClient(['host' => '127.0.0.1', 'port' => (int) $argv[2]]);
$c->connect('bob', 'secret') || exit("no login\n");
foreach (($argv[3] ?? '') == 'make' ? ['Work', 'Work ', 'Only ', 'Receipts'] : [] as $f) {
    $c->createFolder($f);
    $ask = $f == 'Receipts' ? "Disposition-Notification-To: pat.o'neil@example.com\r\n" : '';
    $c->append($f, "From: a@example.org\r\nTo: bob@example.com\r\n{$ask}Subject: in [$f]\r\nDate: Mon, 02 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
}
foreach ($c->folders() as $f) {
    echo "[$f]:", count($c->messages($f) ?: []), "\n";
}
PHP
    server() {  # what the server holds, for expect and reject
        LAST="$OUT/server.txt"
        "${PHP:-php}" "$WORK/folders-cli.php" "$HERE/../bootstrap.php" "${TLN_IMAP_PORT:-8144}" "$@" > "$LAST"
    }
    server make
    # the folder list is read at login
    req spaced-page folders.php
    TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
    req spaced-logout "logout.php?$TOKEN"
    expect_field_named f_pass
    req spaced-login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
    expect_shell
    expect_rail_unread Work 1      # never listed, so the store has 0 messages for it
    req spaced-list folders.php
    TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
    # a read receipt asked for by a bare address goes to all of it
    req receipts 'messages.php?folder=Receipts'
    UR=$(first_uidl)
    req receipts-read "readmsg.php?folder=Receipts&uidl=$UR"
    req receipts-send ajax.php -d action=sendReceipt -d folder=Receipts -d "uidl=$UR"
    expect 'success'
    spooled "To: pat.o'neil@example.com"
    req spaced-open 'messages.php?folder=Work+'
    expect 'in [Work ]'
    expect_open_folder 'Work '
    UW=$(first_uidl)
    req spaced-filter preferences.php -d action=addFilter -d filter_type=1 -d filter_field=1 \
        -d filter_match=no-such-sender -d filter_folder=Only+
    expect 'no-such-sender'
    req spaced-move process.php -d decision=move -d aval_folders=Only+ -d start_pos=0 -d end_pos=20 -d "msg_$UW=1" -d folder=Work+
    server
    expect '[Work ]:0'
    expect '[Only ]:2'
    req spaced-empty "folders.php?empty=Only+&folder=inbox&$TOKEN"
    server
    expect '[Only ]:0'
    expect '[Work]:1'
    req spaced-del "folders.php?delfolder=Work+&$TOKEN"
    server
    expect '[Work]:1'
    reject '[Work ]'
fi

# IMAP: the notice of spam that was moved stays until the Spam folder is opened
if grep -q "'imap'" "$WORK/include/config/configv2.php"; then
    # arrive <word>: deliver spam, and let the inbox be due for another look
    arrive() {
        printf 'From: s@example.org\r\nTo: bob@example.com\r\nSubject: *****SPAM***** %s\r\nMessage-ID: <%s@x>\r\n\r\ntext\r\n' "$1" "$1" \
            > "$WORK/dv/mail/bob/new/1583000099.M$1.test"
        "${PHP:-php}" -r '(new SQLite3(glob($argv[1])[0]))->exec("UPDATE folders SET refreshed=0 WHERE name=\"inbox\"");' \
            "$WORK/data/*/_infos/mboxes.db"
    }
    req spam-level preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
        -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
        -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=3
    arrive first
    req spam-moved 'messages.php?folder=inbox'
    expect 'You have Spam'
    reject '*****SPAM***** first'
    req spam-still 'messages.php?folder=inbox'
    expect 'You have Spam'
    req spam-refreshed 'process.php?refr=true&folder=inbox&pag=1'
    expect 'You have Spam'
    req spam-opened 'messages.php?folder=spam'
    expect '*****SPAM***** first'
    TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
    req spam-emptied "folders.php?empty=spam&folder=inbox&goback=true&$TOKEN"
    req spam-gone 'process.php?refr=true&folder=inbox&pag=1'
    reject 'You have Spam'
    # emptied without being opened, from the folder page and with the way back to the inbox
    arrive unopened
    req spam-unopened 'process.php?refr=true&folder=inbox&pag=1'
    expect 'You have Spam'
    # a second request sets havespam too
    req spam-unopened-again 'process.php?refr=true&folder=inbox&pag=1'
    expect 'You have Spam'
    req spam-emptied-unopened "folders.php?empty=spam&folder=inbox&$TOKEN"
    req spam-gone-unopened 'messages.php?folder=inbox'
    reject 'You have Spam'
    arrive unopened-back
    req spam-unopened-back 'messages.php?folder=inbox'
    expect 'You have Spam'
    req spam-emptied-back "folders.php?empty=spam&folder=inbox&goback=true&$TOKEN"
    reject 'You have Spam'
    # a search lists the inbox too
    arrive second
    req spam-searched search.php -d srcSubject=nothing-like-this
    req spam-after-search 'messages.php?folder=inbox'
    expect 'You have Spam'
    reject '*****SPAM***** second'
fi
# A server that is not this machine gets no password without TLS. mailsim offers
# no STARTTLS, and 0.0.0.0 reaches it without counting as this machine.
ask_send() {
    req "$1" newmsg.php -d todo=send -d to=alice@example.org -d cc= -d bcc= -d "subject=$2" -d body=x -d priority=3 \
        -d requireReceipt=1 -d folder=inbox
}
ask_send tls-asked Ask-again
req tls-sent 'messages.php?folder=sent'
UA=$(row_uidl Ask-again)
req tls-read "readmsg.php?folder=sent&uidl=$UA"
# configure <line>: add it, and log in again, as the session keeps the configuration
configure() {
    printf '%s\n' "$1" >> "$WORK/include/config/configv2.php"
    : > "$WORK/cookies.txt"
    req tls-login-page index.php
    req tls-login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
    req tls-inbox 'messages.php?folder=inbox'
}
configure "\$config['smtp_server'] = '0.0.0.0:${TLN_SMTP_PORT:-8125}';"
SENT=$(sent_count)
ask_send tls-refused-send Not-sent
[ "$(sent_count)" = "$SENT" ] || { echo "  UNEXPECTED: sent without TLS"; FAILED=$((FAILED + 1)); }
req tls-refused-receipt ajax.php -d action=sendReceipt -d folder=sent -d "uidl=$UA"
reject 'success'
[ "$(sent_count)" = "$SENT" ] || { echo "  UNEXPECTED: a receipt was sent without TLS"; FAILED=$((FAILED + 1)); }
configure "\$config['smtp_require_tls'] = false; \$config['systemNews'] = 'Offline on <b>Saturday</b>';"
req news folders.php
expect 'Offline on <b>Saturday</b>'
SENT=$(sent_count)
ask_send tls-not-required Sent-anyway
[ "$(sent_count)" = "$((SENT + 1))" ] || { echo "  MISSING: a message with TLS not required"; FAILED=$((FAILED + 1)); }
# where the configuration leaves the choice to the user, unmark_read_on_exit is shown as saved too
configure "\$config['default_preferences']['force_unmark_read'] = null;"
UNMARK="real_name=Bob&reply_to=bob&timezone=%2B0000&editor_mode=text&save_trash=1&spamlevel=0&save_sent=1&rpp=20&refresh_time=10&sig="
saved_shown unmark-on "$UNMARK&unmark_read_on_exit=1"
saved_shown unmark-off "$UNMARK"
# Over quota
/bin/cp "$CONFIG" "$WORK/configv2.quota"
configure "\$config['quota_limit'] = '1k'; unset(\$config['quota_limits']);"
req over-quota 'messages.php?folder=inbox'
expect 'Résumé and photo'
expect_over_quota
req over-quota-search search.php -d srcSubject=photo
expect 'Résumé and photo'
expect_found_over_quota
/bin/cp "$WORK/configv2.quota" "$CONFIG"
configure ''
# where the sanitizer is off, the pages that show mail still get no policy of the other pages
configure "\$config['sanitize_html'] = false; \$config['allow_scripts'] = true;"
SANITIZED=0
RAW=$(first_uidl)
req raw-read "readmsg.php?folder=inbox&uidl=$RAW"
req raw-body "show_body.php?folder=inbox&uidl=$RAW"
req raw-body-images "show_body.php?folder=inbox&uidl=$RAW&images=1"
req raw-print "printmsg.php?folder=inbox&uidl=$RAW"
SANITIZED=1
# a redirect by way of a page does without a script, which the policy would refuse
configure "\$config['redirects_use_meta'] = true;"
: > "$WORK/cookies.txt"
req meta-redirect messages.php
expect '<meta http-equiv="refresh" content="0;url=index.php?err=4">'
reject_inline
/bin/cp "$WORK/configv2.quota" "$CONFIG"
configure ''
# A refused login as someone else must not leave the earlier login in use
req takeover-try process.php -d 'f_email=alice@example.com' -d 'f_pass=wrong' -d 'f_doing_login=1'
expect 'Please check your username or password'
req takeover-inbox 'messages.php?folder=inbox'
expect 'name="f_pass"'
reject 'alice@example.com'
if grep -q "'imap'" "$WORK/include/config/configv2.php"; then
    # an account that is new and empty
    req empty-login process.php -d 'f_email=new@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
    req empty-folders folders.php
    expect_shell
    expect 'new@example.com'
    expect_rail_unread inbox 0
    reject 'delfolder='
    req empty-prefs preferences.php
    expect_shell
    expect 'No filters available.'
    expect_no_move
fi
req takeover-own-login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req takeover-own-inbox 'messages.php?folder=inbox'
reject 'name="f_pass"'

# A site that is set up by half says only that it is not ready; the error log says why
ROOT=$(cd "$HERE/../.." && pwd)
/bin/cp "$CONFIG" "$WORK/configv2.ready"
# redir.php and get_message_list.php read no settings
PAGES=$(cd "$ROOT/public_html" && ls *.php | grep -vxE 'redir\.php|get_message_list\.php')
[ "$(echo "$PAGES" | wc -l)" -ge 18 ] || { echo "  MISSING: pages to try"; FAILED=$((FAILED + 1)); }

not_ready() {
    req "$@" --max-redirs 0     # the page itself, not one it sends the browser on to
    case $code in
        '503 '*) ;;
        *) echo "  UNEXPECTED: $2 is answered with $code, not 503"; FAILED=$((FAILED + 1)) ;;
    esac
    [ "$(cat "$LAST")" = 'Telaen is not ready. The PHP error log says why.' ] \
        || { echo "  UNEXPECTED in $(basename "$LAST"): not the notice alone"; FAILED=$((FAILED + 1)); }
}
# with parameters, as a request must not be able to get past
every_page() { for p in $PAGES; do not_ready "$1" "$p?lng=de_DE&tem=second"; done; }
login() { "$1" "$2" process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1' -d 'lng=de_DE'; }
mark() { MARK=$(wc -l < "$WORK/php-error.log"); }
# logged <text>: a reason given since the last mark has it
logged() {
    tail -n "+$((MARK + 1))" "$WORK/php-error.log" | grep -F 'Telaen cannot run: ' | grep -qF -- "$1" \
        || { echo "  MISSING in the error log: $1"; FAILED=$((FAILED + 1)); }
}
unmade() { [ ! -e "$1" ] || { echo "  UNEXPECTED: $1 was made"; FAILED=$((FAILED + 1)); }; }
data_folder() {
    /bin/cp "$WORK/configv2.ready" "$CONFIG"
    printf '%s\n' "\$config['temporary_directory'] = '$1';" >> "$CONFIG"
}

# no settings file, also for a user who is logged in
: > "$WORK/cookies.txt"
login req ready-login
/bin/mv "$CONFIG" "$WORK/configv2.away"
mark
every_page no-settings
grep -qi '^Content-Type: text/plain' "$WORK/headers.txt" && grep -qi '^Cache-Control: no-store' "$WORK/headers.txt" \
    || { echo "  MISSING: a plain page that is not kept"; FAILED=$((FAILED + 1)); }
logged '../include/config/configv2.php is missing'
: > "$WORK/cookies.txt"
login not_ready no-settings-login
/bin/mv "$WORK/configv2.away" "$CONFIG"

# a settings file that names no data folder: the shipped placeholder is not made
echo '<?php' > "$CONFIG"
mark
every_page placeholder
login not_ready placeholder-login
logged 'set temporary_directory in'
unmade "$WORK/site/ChangeMe!"
unmade "$ROOT/public_html/ChangeMe!"

# without its slash, user folders would be made beside the data folder
data_folder "$WORK/data"
mark
not_ready no-slash index.php
login not_ready no-slash-login
logged "add a / to the end of temporary_directory $WORK/data, then move the user folders into it"
for d in "$WORK"/data?*; do unmade "$d"; done

data_folder "$WORK/nowhere/"
mark
not_ready no-folder index.php
login not_ready no-folder-login
logged "temporary_directory $WORK/nowhere/ does not exist"
unmade "$WORK/nowhere"

if [ "$(id -u)" != 0 ]; then
    mkdir "$WORK/closed"; chmod 500 "$WORK/closed"
    data_folder "$WORK/closed/"
    mark
    not_ready closed-folder index.php
    login not_ready closed-folder-login
    logged "PHP cannot write to temporary_directory $WORK/closed/"
    chmod 700 "$WORK/closed"
fi

# a theme without templates gives way to 'default'; only without both is there no page
/bin/cp "$WORK/configv2.ready" "$CONFIG"
echo "\$config['default_theme'] = 'gone';" >> "$CONFIG"
req theme-fallback index.php
expect_field_named f_pass
/bin/mv "$WORK/include/themes/default" "$WORK/theme.default"
mark
not_ready no-theme index.php
login not_ready no-theme-login
logged "no templates for default_theme 'gone' or for 'default'"
echo "\$config['default_theme'] = 'second';" >> "$CONFIG"
req chosen-theme index.php
expect '<title>A second theme</title>'
/bin/mv "$WORK/theme.default" "$WORK/include/themes/default"
/bin/cp "$WORK/configv2.ready" "$CONFIG"

# the settings a session keeps are checked too, and read again once they are put right
mkdir "$WORK/moved"
configure "\$config['temporary_directory'] = '$WORK/moved/';"
/bin/mv "$WORK/moved" "$WORK/moved.away"
/bin/cp "$WORK/configv2.ready" "$CONFIG"
mark
not_ready kept-settings 'messages.php?folder=inbox'
logged "temporary_directory $WORK/moved/ does not exist"
req put-right 'messages.php?folder=inbox'
expect_shell

# spare [php option]: a second server on the site. A new process has cached no path.
SPARE=$((${TLN_HTTP_PORT:-8143} + 10000))
KEPT=$BASE
spare() {
    "${PHP:-php}" "$@" -d display_errors=1 -d error_reporting=-1 -d output_buffering=4194304 \
        -d log_errors=1 -d error_log="$WORK/php-error.log" -d session.save_path="$WORK/data" \
        -S "127.0.0.1:$SPARE" -t "$WORK/site" >"$WORK/spare.log" 2>&1 &
    echo $! > "$WORK/spare.pid"
    BASE=http://127.0.0.1:$SPARE
    i=0
    until curl -s -o /dev/null "$BASE/inc/"; do
        i=$((i + 1)); [ $i -gt 50 ] && break
        sleep 0.1
    done
    kill -0 "$(cat "$WORK/spare.pid")" 2>/dev/null || { echo "  MISSING: a second web server"; FAILED=$((FAILED + 1)); }
}
spare_stop() {
    kill "$(cat "$WORK/spare.pid")" 2>/dev/null
    : > "$WORK/spare.pid"
    BASE=$KEPT
}

# no vendor folder: preinit.php looks for it from its own place, so the site gets a copy of that file
/bin/mv "$WORK/include/preinit.php" "$WORK/preinit.link"
/bin/cp "$ROOT/include/preinit.php" "$WORK/include/preinit.php"
ln -s "$ROOT/telaen" "$WORK/telaen"
spare
mark
not_ready no-vendor index.php
login not_ready no-vendor-login
logged 'vendor/autoload.php is missing'
spare_stop
/bin/mv "$WORK/preinit.link" "$WORK/include/preinit.php"

# -n reads no php.ini, and so loads none of the shared extensions
if "${PHP:-php}" -n -r 'exit(extension_loaded("mbstring") ? 0 : 1);'; then
    echo '--- mbstring is built into this PHP: a missing extension is not tried'
else
    spare -n
    mark
    not_ready no-extension 'index.php?lng=de_DE'      # reading lng takes mbstring
    login not_ready no-extension-login
    logged 'the PHP extension mbstring is not loaded'
    spare_stop
fi

: > "$WORK/cookies.txt"
req ready-again index.php
expect_field_named f_pass
report
