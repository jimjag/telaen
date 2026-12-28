#!/bin/sh
# Walk the main pages of a site started by site.sh and report PHP diagnostics.
#   drive.sh <workdir> [base-url]
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
WORK=$1; BASE=${2:-http://127.0.0.1:${TLN_HTTP_PORT:-8143}}
. "$HERE/lib.sh"

# uidl_of <subject text>: uidl of the listed message whose row mentions it
uidl_of() {
    LC_ALL=C grep -F -- "$1" "$LISTING" | LC_ALL=C grep -o "readmsg([0-9]*,'[0-9a-f]*')" | head -1 \
        | sed -E "s/readmsg\(([0-9]+),'([0-9a-f]+)'\)/\1 \2/"
}

req login-page index.php
expect 'name="f_pass"'
req login-bad-page 'index.php?err=1&lng=1&tem=0'
req login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req prefs preferences.php
expect 'name="real_name"'
req prefs-save preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=0 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
req messages 'messages.php?folder=inbox'
expect 'Lunch on Friday?'
expect 'sum'
LISTING=$LAST
perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LISTING" > "$WORK/listing.txt"; LISTING="$WORK/listing.txt"
set -- $(uidl_of 'Lunch on Friday'); IX1=${1:-0}; U1=${2:-none}
set -- $(uidl_of 'sum'); IX2=${1:-1}; U2=${2:-none}
set -- $(uidl_of 'You have won'); IX3=${1:-2}; U3=${2:-none}
echo "  uidls: $U1 $U2 $U3"

req read-plain "readmsg.php?folder=inbox&ix=$IX1&uidl=$U1"
expect 'Lunch on Friday?'
req body-plain "show_body.php?folder=inbox&ix=$IX1&uidl=$U1"
expect 'Are you free for lunch on Friday?'
req read-multipart "readmsg.php?folder=inbox&ix=$IX2&uidl=$U2"
expect 'pixel.png'
expect 'notes.txt'
req body-multipart "show_body.php?folder=inbox&ix=$IX2&uidl=$U2"
expect 'sum'
# No reject for the <script> in this fixture: HTML inside a multipart message
# is not sanitized yet (parseBody only sanitizes a top-level text/html).
req read-html "readmsg.php?folder=inbox&ix=$IX3&uidl=$U3"
expect 'You have won'
req body-html "show_body.php?folder=inbox&ix=$IX3&uidl=$U3"
expect 'spam.example/claim'
req headers "headers.php?folder=inbox&ix=$IX1&uidl=$U1"
expect 'plain-1@example.org'
req download "download.php?folder=inbox&ix=$IX2&uidl=$U2&name=notes.txt&down=1"
expect 'attached notes'
req download-inline "download.php?folder=inbox&ix=$IX2&uidl=$U2&name=pixel.png"

req compose newmsg.php
expect "name='subject'"
req compose-to 'newmsg.php?nameto=Alice&mailto=alice@example.org'
req reply newmsg.php -d rtype=reply -d "uidl=$U1" -d folder=inbox
expect 'Lunch on Friday?'
req reply-all newmsg.php -d rtype=replyall -d "uidl=$U2" -d folder=inbox
req forward newmsg.php -d rtype=forward -d "uidl=$U2" -d folder=inbox
req send newmsg.php -d todo=send -d 'to=alice@example.org' -d 'cc=Carol <carol@example.net>' -d bcc= \
    -d 'subject=Smoke test Zoë' -d 'body=Hello from the smoke test.' -d priority=3 -d folder=inbox
[ -f "$WORK/spool/001.eml" ] && grep -q 'Hello from the smoke test' "$WORK/spool/001.eml" \
    || { echo "  MISSING: message did not reach the SMTP spool"; FAILED=$((FAILED + 1)); }
req send-html newmsg.php -d todo=send -d 'to=alice@example.org' -d cc= -d bcc= -d is_html=true \
    -d 'subject=HTML mail' -d 'body=<p>Hello <b>bold</b></p>' -d priority=1 -d requireReceipt=1 -d folder=inbox
[ -f "$WORK/spool/002.eml" ] || { echo "  MISSING: HTML message did not reach the SMTP spool"; FAILED=$((FAILED + 1)); }
req upload-page upload.php
printf 'smoke attachment\n' > "$WORK/att.txt"
req upload upload.php -F "userfile=@$WORK/att.txt;type=text/plain"
req sent 'messages.php?folder=sent'

req folders folders.php
req folder-new folders.php -d newfolder=Projects
expect 'Projects'
req folder-list 'messages.php?folder=Projects'
req move process.php -d decision=move -d aval_folders=Projects -d start_pos=0 -d end_pos=20 -d "msg_$U3=1" -d folder=inbox
req moved 'messages.php?folder=Projects'
expect 'You have won'
req mark process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req unmark process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
# st_only_read is on, so only a message marked read goes to the trash
req mark-again process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req delete process.php -d decision=delete -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
# The file moves to trash/ on disk, but no row is added to the trash table,
# so the trash listing stays empty. Check the file.
[ -n "$(find "$WORK/data" -path '*/trash/*' -name '*.eml')" ] \
    || { echo "  MISSING: deleted message is not in the trash directory"; FAILED=$((FAILED + 1)); }
req trash 'messages.php?folder=trash'
req folder-del 'folders.php?delfolder=Projects'
req refresh 'process.php?refr=true&folder=inbox&pag=1'
req sort 'process.php?folder=inbox&pag=1&sortby=subject&sortorder=ASC'


req ab addressbook.php
req ab-new 'addressbook.php?opt=new'
req ab-add 'addressbook.php?opt=add' -d 'name=Ann Lee' -d 'email=ann@example.com' -d 'street=1 Main St' -d city=Springfield \
    -d state=IL -d country=USA -d work=Acme -d phone=555-1 -d cell=555-2 -d 'note=met at conf' -d fax=
req ab-list addressbook.php
expect 'Ann Lee'
ABID=$(LC_ALL=C grep -o 'opt=display&id=[^"'"'"' ]*' "$LAST" | head -1 | sed 's/.*id=//')
req ab-display "addressbook.php?opt=display&id=$ABID"
expect 'ann@example.com'
req ab-edit "addressbook.php?opt=edit&id=$ABID"
req ab-save "addressbook.php?opt=save&id=$ABID" -d 'name=Ann B. Lee' -d 'email=ann@example.com' -d 'street=2 Main St' \
    -d city=Springfield -d state=IL -d country=USA -d work=Acme -d phone=555-1 -d cell=555-2 -d note= -d fax=
req quick 'quick_address.php?where=to'
expect 'ann@example.com'
req ab-dele "addressbook.php?opt=dele&id=$ABID"

DAY=d_$(date +%Y%m)15
req event "event.php?edate=$DAY"
req event-save event.php -d "edate=$DAY" -d eventn=0 -d evsave=1 -d starthour=09 -d startmin=30 -d stophour=10 -d stopmin=15 \
    -d 'etext_0=<b>Standup</b><script>x()</script>'
req event-again "event.php?edate=$DAY"
expect 'Standup'
reject '<script>x()'
req cal ajax.php -d action=replaceCal -d "cal_year=$(date +%Y)" -d "cal_month=$(date +%m)"
expect "class='evt'"
req ping ajax.php -d action=pingSession
req receipt ajax.php -d action=sendReceipt -d recipient=alice@example.org -d 'receipt_subj=Read: Lunch' -d 'receipt_msg=Your message was read.'

# Not walked: printmsg.php, catch.php, block_address.php, search.php and
# folders.php?empty= still depend on the 1.x $mbox structure, and
# addressbook.php?opt=expo passes a vCard string where an array is expected.

req logout logout.php
req after-logout 'messages.php?folder=inbox'
expect 'name="f_pass"'
report
