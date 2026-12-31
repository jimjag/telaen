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

# grab_uidl <subject>: uidl of a message in the last listing of Projects
grab_uidl() {
    perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$OUT"/*-moved.html | LC_ALL=C grep -F -- "$1" \
        | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1
}

req login-page index.php
expect 'name="f_pass"'
req login-bad-page 'index.php?err=1&lng=1&tem=0'
req login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req prefs preferences.php
expect 'name="real_name"'
expect '<option value="+0000" selected="selected">'
req prefs-save preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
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
expect 'Send one to alice@example.org?'
req read-plain-again "readmsg.php?folder=inbox&uidl=$U1"
reject 'sendReceipt'
req unread-plain process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req read-plain-unread "readmsg.php?folder=inbox&uidl=$U1"
reject 'sendReceipt'
req body-plain "show_body.php?folder=inbox&ix=$IX1&uidl=$U1"
expect 'Are you free for lunch on Friday?'
req read-multipart "readmsg.php?folder=inbox&ix=$IX2&uidl=$U2"
expect 'pixel.png'
expect 'notes.txt'
# the name of a picture or a text opens it in a window of its own
expect "name=pixel.png' onclick=\"window.open(this.href"
expect "name=notes.txt' onclick=\"window.open(this.href"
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
reject 'notes.txt'      # a reply does not send the files back
# an empty place in a header loses nobody
expect "name='to' value='zoe.reply@example.org, dan@example.org'"
expect "name='cc' value='carol@example.net, fay@example.net'"
req reply-gap-from newmsg.php -d rtype=reply -d "uidl=$U3" -d folder=inbox
expect "name='to' value='&quot;Prize Dept&quot; &lt;win@spam.example&gt;'"
req forward newmsg.php -d rtype=forward -d "uidl=$U2" -d folder=inbox
expect 'notes.txt'
req send newmsg.php -d todo=send -d 'to=alice@example.org' -d 'cc=Carol <carol@example.net>' -d bcc= \
    -d 'subject=Smoke test Zoë' --data-urlencode 'body=Hello from the smoke test.
Second line: Zoë, C:\dir' -d priority=3 -d folder=inbox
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
req upload-page upload.php
printf 'smoke attachment\n' > "$WORK/att.txt"
req compose-again newmsg.php
req upload upload.php -F "userfile=@$WORK/att.txt;type=text/plain"
req upload-twin upload.php -F "userfile=@$WORK/att.txt;type=text/plain"
req upload-long upload.php -F "userfile=@$WORK/att.txt;type=text/plain;filename=<b>$(printf 'n%.0s' $(seq 1 240)).txt"
expect '&lt;b&gt;nnn'
TWIN=$(grep -oE 'u__[0-9a-f]+' "$LAST" | head -1)
req upload-remove upload.php -d "rem=$TWIN"
reject "$TWIN"
[ "$(grep -c '>att.txt<' "$LAST")" -eq 1 ] || { echo "  MISSING: the other file of that name should remain"; FAILED=$((FAILED + 1)); }
req sent 'messages.php?folder=sent'
OWN=$(perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F 'HTML mail' | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1)

req folders folders.php
req folder-new folders.php -d newfolder=Projects
expect 'Projects'
req folder-list 'messages.php?folder=Projects'
req own-moved process.php -d decision=move -d aval_folders=Projects -d start_pos=0 -d end_pos=20 -d "msg_$OWN=1" -d folder=sent
req own-read "readmsg.php?folder=Projects&uidl=$OWN"
expect 'HTML mail'
reject 'sendReceipt'
req move process.php -d decision=move -d aval_folders=Projects -d start_pos=0 -d end_pos=20 -d "msg_$U3=1" -d folder=inbox
req moved 'messages.php?folder=Projects'
expect 'You have won'
req mark process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req unmark process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
# st_only_read is on, so only a message marked read goes to the trash
req mark-again process.php -d decision=mark -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req delete process.php -d decision=delete -d start_pos=0 -d end_pos=20 -d "msg_$U1=1" -d folder=inbox
req trash 'messages.php?folder=trash'
expect 'Lunch on Friday?'
req block "block_address.php?folder=Projects&uidl=$(grab_uidl 'You have won')"
expect 'win@spam.example'
req block-save block_address.php -d folder=Projects -d "uidl=$(grab_uidl 'You have won')" -d 'fFilter[]=0'
expect 'self.close'
req block-again "block_address.php?folder=Projects&uidl=$(grab_uidl 'You have won')"
reject 'win@spam.example'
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
expect '<td class="default">&lt;u&gt;x</td>'      # the filter's row, not the folder list
reject '<u>x'
req markup-del "folders.php?delfolder=%3Cu%3Ex&$TOKEN"

req search search.php
expect 'name=srcFrom'
req search-from search.php -d srcFrom=zoe@example.org
expect 'sum'
expect "readmsg('"
reject 'You have won'
req search-subject search.php --data-urlencode 'srcSubject=photo résumé'
expect 'photo'
req search-words search.php -d 'srcSubject=photo lunch'
reject "href=\"javascript:readmsg('"
req search-body search.php --data-urlencode 'srcBody=MON voilà'
expect 'photo'

req print "printmsg.php?folder=inbox&uidl=$U2" -D "$WORK/headers.txt"
expect 'mon <b>'
expect 'notes.txt'
reject '<script>alert'
grep -qi "^Content-Security-Policy: script-src 'self' 'nonce-" "$WORK/headers.txt" \
    || { echo "  MISSING: script policy on the print page"; FAILED=$((FAILED + 1)); }

req catch "catch.php?folder=inbox&uidl=$U2"
expect 'zoe@example.org'
req catch-save catch.php -d folder=inbox -d "uidl=$U2" -d 'ckaval[]=0'
expect 'self.close'
req catch-again "catch.php?folder=inbox&uidl=$U2"
reject 'zoe@example.org'
req ab addressbook.php
expect 'zoe@example.org'
req ab-new 'addressbook.php?opt=new'
# an image in an email can send a GET, which must not write to the book
req ab-add-no-token 'addressbook.php?opt=add' -d name=Eve -d email=eve@example.net
reject 'eve@example.net'
req ab-add "addressbook.php?opt=add&$TOKEN" -d 'name=Ann Lee' -d 'email=ann@example.com' -d 'street=1 Main St' -d city=Springfield \
    -d state=IL -d country=USA -d work=Acme -d phone=555-1 -d cell=555-2 -d 'note=met at conf' -d fax=
req ab-list addressbook.php
expect 'Ann Lee'
reject 'eve@example.net'
ABID=$(LC_ALL=C grep -o 'opt=display&id=[^"'"'"' ]*' "$LAST" | head -1 | sed 's/.*id=//')
req ab-display "addressbook.php?opt=display&id=$ABID"
expect 'ann@example.com'
req ab-edit "addressbook.php?opt=edit&id=$ABID"
expect "action=\"addressbook.php?$TOKEN\""
expect 'name="phone" value="555-1"'
expect 'name="cell" value="555-2"'
req ab-save-no-token "addressbook.php?opt=save&id=$ABID"
req ab-untouched "addressbook.php?opt=expo&id=$ABID"
expect 'ann@example.com'
expect '1 Main St'
# the edit form has no country field, so none is posted
req ab-save "addressbook.php?opt=save&id=$ABID&$TOKEN" -d 'name=Ann B. Lee' -d 'email=ann@example.com' -d 'street=2 Main St' \
    -d city=Springfield -d state=IL -d work=Acme -d phone=555-1 -d cell=555-2 -d note= -d fax=
req ab-renamed addressbook.php
expect 'Ann B. Lee'
ABID=$(LC_ALL=C grep -o 'opt=display&id=[^"'"'"' ]*' "$LAST" | head -1 | sed 's/.*id=//')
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
req quick 'quick_address.php?where=to'
expect 'ann@example.com'
req ab-dele-no-token "addressbook.php?opt=dele&id=$ABID"
expect 'ann@example.com'
req ab-dele "addressbook.php?opt=dele&id=$ABID&$TOKEN"
req ab-gone addressbook.php
reject 'ann@example.com'

# a contact edited before 2.0 holds each value twice over, and the first is the right one
"${PHP:-php}" -r 'echo base64_encode(serialize(["Old Card" => "BEGIN:VCARD\nVERSION:3.0\nFN:Old Card\n"
    ."TEL;TYPE=PREF,VOICE:555-1\nTEL;TYPE=CELL,VOICE:\nTEL;TYPE=PREF,VOICE:\nTEL;TYPE=CELL,VOICE:\nEND:VCARD\n"]));' \
    > "$(find "$WORK/data" -type d -name _infos)/addressbook.vcf"
req ab-old 'addressbook.php?opt=edit&id=Old+Card'
expect 'name="phone" value="555-1"'
req ab-odd "addressbook.php?opt=save&id=Old+Card&$TOKEN" -d 'name=Old Card' -d email=old@card.example \
    -d 'street=1 Main; Apt 2' -d city=Springfield -d state=IL -d work=Acme= -d phone=555-9 -d cell= -d note=
req ab-odd-edit 'addressbook.php?opt=edit&id=Old+Card'
expect 'value="1 Main, Apt 2"'
expect 'name="city" value="Springfield"'
expect 'name="work" value="Acme="'
expect 'name="phone" value="555-9"'
# the old form stored empty numbers first, and added the real ones after them
"${PHP:-php}" -r 'echo base64_encode(serialize([
    "Dan" => "BEGIN:VCARD\nVERSION:3.0\nFN:Dan\nTEL;TYPE=PREF,VOICE:\nTEL;TYPE=CELL,VOICE:\n"
        ."TEL;TYPE=PREF,VOICE:555-1\nTEL;TYPE=CELL,VOICE:555-2\nEND:VCARD\n",
    "Karl" => "BEGIN:VCARD\nVERSION:3.0\nFN:Karl\nEMAIL;TYPE=INTERNET,PREF:karl@example.org\n"
        ."ADR;TYPE=PREF,HOME:;;K\xf6nigstr. 1;K\xf6ln;;;\nNOTE:gr\xfc\xdfe\nEND:VCARD\n"]));' \
    > "$(find "$WORK/data" -type d -name _infos)/addressbook.vcf"
req ab-dan 'addressbook.php?opt=edit&id=Dan'
expect 'name="phone" value="555-1"'
expect 'name="cell" value="555-2"'
# a 1.x book is not UTF-8, so the form cannot show these; saving it must keep them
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
LINES=$(LC_ALL=C grep -o 'opt=display&id=Two[^"'"'"' ]*' "$LAST" | head -1 | sed 's/.*id=//')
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
req bad-catch "catch.php?folder=inbox&uidl=$U2"
expect 'zoe@example.org'
req bad-quick 'quick_address.php?where=to'
expect 'good@example.org'
expect 'cat@evil.example'
expect '</html>'
for id in Good Charset Typed No+end Two+cards No+text No+name J%3Frg Cat+NOTE Cat+NOTE+%282%29; do
    req bad-list addressbook.php
    expect "opt=dele&id=$id&"
    [ "$id" = No+end ] && expect '>No end</a>'
    for opt in display edit; do
        req "bad-$opt" "addressbook.php?opt=$opt&id=$id"
        expect '</html>'
    done
    req bad-delete "addressbook.php?opt=dele&id=$id&$TOKEN"
    req bad-deleted addressbook.php
    reject "id=$id&"
done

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
newest() { ls "$WORK"/spool/*.eml | tail -1; }
# spooled <header line>: the newest message in the spool has it
spooled() {
    tr -d '\r' < "$(newest)" | grep -qxF -- "$1" || { echo "  MISSING in $(basename "$(newest)"): $1"; FAILED=$((FAILED + 1)); }
}
req typed-save preferences.php -d action=savePrefs --data-urlencode "real_name=Pat O'Neil & Co" \
    --data-urlencode "reply_to=pat.o'neil@example.com" --data-urlencode "sig=Pat O'Neil & <script>alert(1)</script>" \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
expect 'name="real_name" size="30" value="Pat O&#039;Neil &amp; Co"'
FORM=$(form)
req typed-resave preferences.php -d "$FORM"
[ "$(form)" = "$FORM" ] || { echo "  MISSING: saving the form again changed it: $(form)"; FAILED=$((FAILED + 1)); }
expect 'value="pat.o&#039;neil@example.com"'
expect '>Pat O&#039;Neil &amp; &lt;script&gt;alert(1)&lt;/script&gt;</textarea>'
req typed-compose newmsg.php
expect 'Pat O&#039;Neil &amp; &lt;script&gt;alert(1)&lt;/script&gt;'
reject '&amp;#039;'
req typed-send newmsg.php -d todo=send -d to=alice@example.org --data-urlencode "cc=Pat <pat.o'neil@example.com>, carol@example.net" \
    -d bcc= -d subject=Typed-values -d body=x -d priority=3 -d requireReceipt=1 -d folder=inbox
spooled "From: Pat O'Neil & Co <pat.o'neil@example.com>"
spooled "Reply-To: Pat O'Neil & Co <pat.o'neil@example.com>"
req typed-sent 'messages.php?folder=sent'
UT=$(perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F Typed-values | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1)
req typed-read "readmsg.php?folder=sent&uidl=$UT"       # the reply needs it downloaded
req typed-reply-all newmsg.php -d rtype=replyall -d "uidl=$UT" -d folder=sent
expect "name='cc' value='carol@example.net'"      # our own address is left out
req typed-receipt ajax.php -d action=sendReceipt -d folder=sent -d "uidl=$UT"
expect 'success'
spooled "From: Pat O'Neil & Co <pat.o'neil@example.com>"
spooled "Reply-To: Pat O'Neil & Co <pat.o'neil@example.com>"
spooled "To: pat.o'neil@example.com"
# no receipt is offered for our own address
req typed-folder folders.php -d newfolder=Typed
req typed-move process.php -d decision=move -d aval_folders=Typed -d start_pos=0 -d end_pos=20 -d "msg_$UT=1" -d folder=sent
req typed-moved 'messages.php?folder=Typed'
UT=$(perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F Typed-values | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1)
req typed-unread process.php -d decision=unmark -d start_pos=0 -d end_pos=20 -d "msg_$UT=1" -d folder=Typed
req typed-own "readmsg.php?folder=Typed&uidl=$UT"
at "readmsg.php?folder=Typed&uidl=$UT"
expect 'Typed-values'
reject 'sendReceipt'
# in the HTML editor the signature is HTML, so it goes there escaped
req typed-html preferences.php -d "$(printf %s "$FORM" | sed 's/editor_mode=text/editor_mode=html/')"
req typed-compose-html newmsg.php
expect "name='sig' value='Pat O&amp;#039;Neil &amp;amp; &amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;'"
reject '&lt;script&gt;alert'      # what a textarea would hand the editor as a tag
req typed-array preferences.php -d "$(printf %s "$FORM" | sed 's/real_name=[^&]*/real_name%5B%5D=x/')"
expect 'name="real_name" size="30" value=""'
req typed-restore preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0

# a name in the list links to a new message for exactly that name and address
# linked <subject>: where the address in that row leads, read as a browser reads it
linked() {
    perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F -- "$1" | sed -nE 's/.*href="(newmsg\.php[^"]*)".*/\1/p' | head -1 \
        | "${PHP:-php}" -r 'echo str_replace(" ", "%20", html_entity_decode(trim((string) fgets(STDIN)), ENT_QUOTES));'
}
NASTY='value='\''&quot;Smith &amp; Sons #1&quot; <bob+tag@example.org>'\'
req link-as preferences.php -d action=savePrefs --data-urlencode 'real_name=Smith & Sons #1' \
    --data-urlencode 'reply_to=bob+tag@example.org' -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 \
    -d 'sig=-- Bob' -d timezone=-0300 -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
req link-send newmsg.php -d todo=send --data-urlencode 'to="Smith & Sons #1" <bob+tag@example.org>' -d cc= -d bcc= \
    -d subject=Both-ways -d body=x -d priority=3 -d folder=inbox
req link-send-odd newmsg.php -d todo=send --data-urlencode 'to="old@work.example" <new@home.example>' -d cc= -d bcc= \
    -d subject=Name-like-address -d body=x -d priority=3 -d folder=inbox
req link-sent 'messages.php?folder=sent'
TO=$(linked Both-ways); ODD=$(linked Name-like-address)
L=$(perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F Both-ways | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1)
req link-to "${TO:-no-link}"
expect "$NASTY"
req link-to-odd "${ODD:-no-link}"
expect 'value='\''&quot;old@work.example&quot; <new@home.example>'\'
# outside Sent the list shows, and links, the sender
req link-folder folders.php -d newfolder=Linked
req link-move process.php -d decision=move -d aval_folders=Linked -d start_pos=0 -d end_pos=20 -d "msg_$L=1" -d folder=sent
req link-moved 'messages.php?folder=Linked'
FROM=$(linked Both-ways)
req link-from "${FROM:-no-link}"
expect "$NASTY"
req link-restore preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
    -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0

# the script that pages share names the folder and carries the token
# shared_js: the last response has it
shared_js() {
    expect "function folderlist() { location = 'folders.php?folder=$JSF'; }"
    expect "function emptytrash() { location = 'folders.php?empty=trash&folder=$JSF&goback=true&$TOKEN'; }"
    expect "function goend() { location = 'logout.php?$TOKEN'; }"
    expect "function search() { location = 'search.php?folder=$JSF'; }"
}
JSF='Js+%27x%27+%24y'
req js-folder folders.php --data-urlencode "newfolder=Js 'x' \$y"
req js-sent 'messages.php?folder=sent'
J=$(perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F Name-like-address | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1)
req js-move process.php -d decision=move --data-urlencode "aval_folders=Js 'x' \$y" -d start_pos=0 -d end_pos=20 -d "msg_$J=1" -d folder=sent
req js-messages "messages.php?folder=$JSF"
shared_js
J=$(LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | head -1 | sed -E "s/.*'([0-9a-f]+)'.*/\1/")
req js-read "readmsg.php?folder=$JSF&uidl=$J"
at "readmsg.php"
shared_js
for page in folders search addressbook newmsg preferences; do
    req "js-$page" "$page.php?folder=$JSF"
    shared_js
done
req js-send "newmsg.php?folder=$JSF" -d todo=send -d to=alice@example.org -d cc= -d bcc= -d subject=Shared-script \
    -d body=x -d priority=3
shared_js

# an image in an email can name any of these; none may end the session
for stray in logout.php 'logout.php?token=0' readmsg.php download.php 'messages.php?folder=nowhere'; do
    req stray "$stray"
    req still-in 'messages.php?folder=inbox'
    reject 'name="f_pass"'
    expect "logout.php?$TOKEN"
done

req logout "logout.php?$TOKEN"
req after-logout 'messages.php?folder=inbox'
expect 'name="f_pass"'

# a second login: the cache was cleared, the mail is still on the server
req login-2 process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req messages-2 'messages.php?folder=inbox'
expect 'sum'
reject 'Lunch on Friday?'
U=$(LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | head -1 | sed -E "s/.*'([0-9a-f]+)'.*/\1/")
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
# row_uidl <subject>: uidl of the message in the last listing
row_uidl() {
    perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F -- "$1" \
        | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1
}
# listed <letters>: the Sized messages are listed in this order
listed() {
    got=$(LC_ALL=C grep -o 'Sized-[A-D]' "$LAST" | uniq | sed 's/Sized-//' | tr -d '\n')
    [ "$got" = "$1" ] || { echo "  MISSING in $(basename "$LAST"): order $1, not '$got'"; FAILED=$((FAILED + 1)); }
}
req sized-to 'process.php?folder=sent&pag=1&sortby=toname&sortorder=ASC'
expect 'images/arrow_up.gif'
set --
for s in A D B C; do      # stored in neither size order
    set -- "$@" -d "msg_$(row_uidl "Sized-$s")=1"
done
req sized-move process.php -d decision=move -d aval_folders=Sized -d start_pos=0 -d end_pos=20 "$@" -d folder=sent
req sized-down 'process.php?folder=Sized&pag=1&sortby=size&sortorder=DESC'
listed DCBA
req sized-up 'process.php?folder=Sized&pag=1&sortby=size&sortorder=ASC'
listed ABCD
expect 'images/arrow_up.gif'
SA=$(row_uidl Sized-A); SB=$(row_uidl Sized-B); SC=$(row_uidl Sized-C); SD=$(row_uidl Sized-D)
# rpp <messages per page>
rpp() {
    req "rpp-$1" preferences.php -d action=savePrefs -d 'real_name=Bob Tester' -d 'reply_to=bob@example.com' \
        -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d "rpp=$1" -d add_sig=1 -d 'sig=-- Bob' -d timezone=-0300 \
        -d display_images=1 -d editor_mode=text -d refresh_time=10 -d spamlevel=0
}
# a folder longer than a page is sorted as a whole
rpp 2
req sized-page-1 'messages.php?folder=Sized'
listed AB
req sized-page-2 'messages.php?folder=Sized&pag=2'
listed CD
rpp 20
# a folder without a To heading sorts by date instead, and shows that
req sized-no-to 'process.php?folder=Sized&pag=1&sortby=toname&sortorder=ASC'
expect "sort_colum = 'date';"
expect "sortby('date')\">Date:&nbsp;<img src=\"images/arrow_up.gif"
req sized-by-size 'process.php?folder=Sized&pag=1&sortby=size&sortorder=ASC'
req sized-read "readmsg.php?folder=Sized&uidl=$SB"
expect "readmsg.php?folder=Sized&uidl=$SA\""
expect "readmsg.php?folder=Sized&uidl=$SC\""
req sized-delete process.php -d decision=delete -d back=true -d start_pos=1 -d end_pos=2 -d pag=1 -d "msg_$SB=1" -d folder=Sized
at "readmsg.php?folder=Sized&pag=1&uidl=$SC"
req sized-left 'messages.php?folder=Sized'
listed ACD
req sized-delete-last process.php -d decision=delete -d back=true -d start_pos=2 -d end_pos=3 -d pag=1 -d "msg_$SD=1" -d folder=Sized
at 'messages.php?folder=Sized'
listed AC
# the POP3 inbox keeps the server's order, so it has no arrow
req sized-inbox 'process.php?folder=inbox&pag=1&sortby=date&sortorder=ASC'
if grep -q "'imap'" "$WORK/site/inc/config/configv2.php"; then
    expect 'images/arrow_up.gif'
else
    reject 'images/arrow_up.gif'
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
expect "name='to' value='&quot;Bob Tester&quot; &lt;bob@example.com&gt;, pat.o&#039;neil@example.com'"
expect "name='cc' value='a&amp;b@example.com'"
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
expect "value='&quot;José&quot; <josé@example.com>'"
# the browser's own check lets through what can be sent
if command -v node >/dev/null; then
    cat > "$WORK/check-mail.js" <<'JS'
const page = require('fs').readFileSync(process.argv[2], 'utf8');
const check = page.match(/function check_mail\(strmail\) \{[\s\S]*?\n\}/)[0];
const [good, bad] = [["josé@example.com", "o'@example.com", "bob@münchen.de", "Bob <a&b@example.com>",
    "pat.o'neil@example.com, bob@example.com (Bob)", 'Team: a@example.org, b@example.org'], ['bob', '@example.com', 'bob @example.com']];
const errors = new Function('list', 'var error_msg = []; ' + check + ' list.forEach(check_mail); return error_msg;');
if (errors(good).length) console.log('refused: ' + errors(good).join(' | '));
for (const b of bad) if (!errors([b]).length) console.log('accepted: ' + b);
console.log('done');
JS
    req check-mail newmsg.php
    GOT=$(node "$WORK/check-mail.js" "$LAST" 2>&1)
    [ "$GOT" = done ] || { echo "  UNEXPECTED from check_mail: $GOT"; FAILED=$((FAILED + 1)); }
fi

# IMAP folder names may end in a space, and "Work " is not "Work"
if grep -q "'imap'" "$WORK/site/inc/config/configv2.php"; then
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
    expect 'name="f_pass"'
    req spaced-login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
    req spaced-list folders.php
    TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
    # a read receipt asked for by a bare address goes to all of it
    req receipts 'messages.php?folder=Receipts'
    UR=$(LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | head -1 | sed -E "s/.*'([0-9a-f]+)'.*/\1/")
    req receipts-read "readmsg.php?folder=Receipts&uidl=$UR"
    req receipts-send ajax.php -d action=sendReceipt -d folder=Receipts -d "uidl=$UR"
    expect 'success'
    spooled "To: pat.o'neil@example.com"
    req spaced-open 'messages.php?folder=Work+'
    expect 'in [Work ]'
    expect "name='folder' value='Work '"
    UW=$(LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | head -1 | sed -E "s/.*'([0-9a-f]+)'.*/\1/")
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
if grep -q "'imap'" "$WORK/site/inc/config/configv2.php"; then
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
UA=$(perl -0pe 's/\n/ /g; s/<tr/\n<tr/g' "$LAST" | LC_ALL=C grep -F Ask-again | sed -nE "s/.*readmsg\([0-9]+,'([0-9a-f]+)'\).*/\1/p" | head -1)
req tls-read "readmsg.php?folder=sent&uidl=$UA"
# configure <line>: add it, and log in again, as the session keeps the configuration
configure() {
    printf '%s\n' "$1" >> "$WORK/site/inc/config/configv2.php"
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
configure "\$config['smtp_require_tls'] = false;"
SENT=$(sent_count)
ask_send tls-not-required Sent-anyway
[ "$(sent_count)" = "$((SENT + 1))" ] || { echo "  MISSING: a message with TLS not required"; FAILED=$((FAILED + 1)); }
# A refused login as someone else must not leave the earlier login in use
req takeover-try process.php -d 'f_email=alice@example.com' -d 'f_pass=wrong' -d 'f_doing_login=1'
expect 'Please check your username or password'
req takeover-inbox 'messages.php?folder=inbox'
expect 'name="f_pass"'
reject 'alice@example.com'
req takeover-own-login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req takeover-own-inbox 'messages.php?folder=inbox'
reject 'name="f_pass"'
report
