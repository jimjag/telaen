#!/bin/sh
# Open every hostile message through the pages that show it, and fail when a
# payload reaches the browser unescaped. Start the site first with
# TLN_FIXTURES=tests/fixtures/hostile.
#   hostile.sh <workdir> [base-url]
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
WORK=$1; BASE=${2:-http://127.0.0.1:${TLN_HTTP_PORT:-8143}}
. "$HERE/lib.sh"

# local_images: whether the last page may only load pictures from Telaen itself
local_images() {
    tr -d '\r' < "$WORK/headers.txt" | grep -qixF "Content-Security-Policy: $OWN_PICTURES"
}

# links_leave: every link in the last message that leads elsewhere opens in a tab of its own
links_leave() {
    stay=$(LC_ALL=C grep -oiE '<(a|area)([ >][^>]*|$)' "$LAST" | grep -i ' href=' | grep -vi ' href="#' \
        | grep -vF 'target="_blank" rel="noopener noreferrer"')
    [ -z "$stay" ] || { echo "  UNEXPECTED in $(basename "$LAST"): a link that stays in the frame: $stay"; FAILED=$((FAILED + 1)); }
}

# the folder made below, in an address and as text
X="%27%22%3E%3Cxss8%3E"
RAIL='f&#039;&quot;&gt;&lt;xss8&gt;'

# clean: no payload tag, handler or script survived in the last response
clean() {
    for bad in '<xss' 'xss2>' '<script>XSS' 'onclick="XSS' 'href="javascript:XSS' "');XSSJS()"; do
        reject "$bad"
    done
}

req login process.php -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'
req prefs-save preferences.php -d action=savePrefs -d real_name=Bob -d reply_to=bob@example.com \
    -d save_trash=1 -d st_only_read=1 -d save_sent=1 -d rpp=20 -d add_sig=1 -d sig=x -d timezone=0 \
    -d display_images=1 -d editor_mode=html -d refresh_time=10 -d spamlevel=0
req messages 'messages.php?folder=inbox'
expect 'MultiHtml'
clean
expect_shell
IDS=$(listed_uidls)
[ "$(echo "$IDS" | wc -l)" -eq 12 ] || { echo "  expected 12 messages"; FAILED=$((FAILED + 1)); }
n=0
for u in $IDS; do
    n=$((n + 1))
    req "read-$n" "readmsg.php?folder=inbox&uidl=$u"; clean
    expect_shell
    expect_dialogs
    case $n in
        9) reject '<xss9>'; expect '&lt;xss9&gt;'; reject_turns ;;    # in its headers and a name
        3) expect_sender "$(printf 'x\377@evil.example')" ;;            # not UTF-8
        5) reject_turns; expect_sender "$(printf 'xss2&gt;@example.org\342\200 \256')" ;;    # its address and its file name have one
        6) expect_sender 'security@bank.example .evil.example' ;;        # padded with 12,000 characters, and without a name
    esac
    req "body-$n" "show_body.php?folder=inbox&uidl=$u" -D "$WORK/headers.txt"; clean
    grep -qi "^Content-Security-Policy:.*script-src 'none'" "$WORK/headers.txt" \
        || { echo "  MISSING: script-blocking policy on the body page"; FAILED=$((FAILED + 1)); }
    local_images || { echo "  MISSING: remote images are not blocked on the body page"; FAILED=$((FAILED + 1)); }
    links_leave
    case $n in
        1) expect '<b>there</b>'; reject 'css-text'; reject 'Ttl' ;;
        2) expect '&lt;script&gt;XSSBODY' ;;
        5) reject 'sendReceipt' ;;    # not an address, so no receipt is offered
        4) expect 'download.php?folder=inbox'; reject 'cid:'
           for img in $(LC_ALL=C grep -oE 'src="download[^"]+"' "$LAST" | sed 's/^src="//; s/"$//; s/&amp;/\&/g'); do
               req inline-image "$img" -D "$WORK/headers.txt"
               grep -qi '^Content-Type: image/png' "$WORK/headers.txt" && grep -qi '^Content-Disposition: inline' "$WORK/headers.txt" \
                   || { echo "  MISSING: inline image was not served as one"; FAILED=$((FAILED + 1)); }
           done ;;
        7) expect 'tracker.invalid/opened.gif'
           req "shown-$n" "show_body.php?folder=inbox&uidl=$u&images=1" -D "$WORK/headers.txt"
           local_images && { echo "  UNEXPECTED: remote images blocked when asked for"; FAILED=$((FAILED + 1)); }
           req "attached-$n" "readmsg.php?folder=inbox&uidl=$u"
           expect_shell
           expect 'after-picture.txt'      # listed, though an embedded picture comes first
           expect 'Load remote images'
           reject 'name=embedded.png' ;;
        # the sanitizer writes styles of its own beside the class names of the mail
        8) expect 'class="position-fixed top-0 start-0 vw-100 vh-100 bg-white"'; expect 'style="'; expect 'margin-top: -300px' ;;
    esac
    [ $n -eq 4 ] && { req "cid-only-$n" "readmsg.php?folder=inbox&uidl=$u"; reject 'Load remote images'; }
    req "reply-$n" newmsg.php -d rtype=reply -d "uidl=$u" -d folder=inbox -D "$WORK/headers.txt"; clean
    expect_shell
    local_images || { echo "  MISSING: remote images are not blocked while replying"; FAILED=$((FAILED + 1)); }
    reject '&lt;script&gt;XSS'
    req "forward-$n" newmsg.php -d rtype=forward -d "uidl=$u" -d folder=inbox -D "$WORK/headers.txt"; clean
    expect_shell
    local_images || { echo "  MISSING: remote images are not blocked while forwarding"; FAILED=$((FAILED + 1)); }
    req "print-$n" "printmsg.php?folder=inbox&uidl=$u" -D "$WORK/headers.txt"; clean
    grep -qi "^Content-Security-Policy: script-src 'self' 'nonce-" "$WORK/headers.txt" \
        || { echo "  MISSING: script policy on the print page"; FAILED=$((FAILED + 1)); }
    local_images || { echo "  MISSING: remote images are not blocked on the print page"; FAILED=$((FAILED + 1)); }
    expect_print_page
done

# names that hold lines of a contact card: saved, they are names, and every page still opens
CHARSET=$(echo "$IDS" | sed -n 10p); INJECT=$(echo "$IDS" | sed -n 11p)
for u in $CHARSET $INJECT; do
    req card-save catch.php -d folder=inbox -d "uidl=$u" -d 'ckaval[]=0'
    expect_dialog_done
    [ "$(offered ckaval)" -eq 1 ] || { echo "  MISSING in $(basename "$LAST"): only bob, the sender is a contact now"; FAILED=$((FAILED + 1)); }
done
req card-read "readmsg.php?folder=inbox&uidl=$CHARSET"
expect 'Charset'
expect_shell
OTHER=$(echo "$IDS" | sed -n 2p)
req card-read "readmsg.php?folder=inbox&uidl=$OTHER"
expect 'MixedPlain'
expect_shell
expect_offer catch 'eve@example.org'
req card-picker newmsg.php; clean
expect 'data-tl-email="cat@evil.example"'
expect 'data-tl-email="ann@bank.example"'
req card-list addressbook.php; clean
expect 'mailto=cat%40evil.example'
expect 'mailto=ann%40bank.example'
reject 'mailto=attacker'
expect_shell
TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
req card-delete "addressbook.php?$(contact_link dele Cat)"
expect_shell
req card-deleted addressbook.php
expect 'mailto=ann%40bank.example'
reject 'cat%40evil.example'

# the same payload in every field of a contact
V="v$X%22%2Fonfocus%3DXSS%3C%2Ftextarea%3E%3Cxss8%3E"
req contact-add "addressbook.php?opt=add&$TOKEN" -d "name=$V" -d "email=$V" -d "street=$V" -d "city=$V" -d "state=$V" \
    -d "work=$V" -d "phone=$V" -d "cell=$V" -d "note=$V"
req contact-list addressbook.php; clean
expect_shell
expect 'v&#039;&quot;&gt;&lt;xss8&gt;&quot;/onfocus=XSS'
VID=$(contact_link display v | sed 's/.*id=//')
for opt in display edit; do
    req "contact-$opt" "addressbook.php?opt=$opt&id=$VID"; clean
    expect_shell
    expect 'v&#039;&quot;&gt;&lt;xss8&gt;&quot;/onfocus=XSS'
    reject '"/onfocus=XSS'
    reject 'XSS</textarea>'
done
req contact-delete "addressbook.php?opt=dele&id=$VID&$TOKEN"

set -- $IDS
req evil-attachment "download.php?folder=inbox&uidl=$2&name=evil.html" -D "$WORK/headers.txt"
grep -qi '^Content-Disposition: attachment' "$WORK/headers.txt" && grep -qi '^X-Content-Type-Options: nosniff' "$WORK/headers.txt" \
    || { echo "  MISSING: HTML attachment is not forced to download"; FAILED=$((FAILED + 1)); }

req evil-listed "readmsg.php?folder=inbox&uidl=$2"
expect_download_only evil.html    # a plain link: it is downloaded, never opened
expect_shell

req search search.php -d srcSubject=t --data-urlencode "srcFrom='\"><xss8>" -d srcBody=e; clean
expect 'Hdr'
expect_shell

# request parameters that are echoed back
req param-uidl "newmsg.php?folder=inbox&uidl=$X"; clean
req param-read "readmsg.php?folder=inbox&uidl=$X"; clean
req param-id "addressbook.php?opt=edit&id=$X"; clean
expect_shell
req param-textmode newmsg.php -d "textmode=$X"; clean
req param-sort "messages.php?folder=inbox&sortby=date%27%3BXSSJS%28%29%3B%2F%2F"
reject "date';XSSJS()"
expect_shell
A="$X%22%20onfocus%3DXSS"    # one that would end the value and add a handler
for p in "textmode=$A" "uidl=$A" "todo=send&to=$A&cc=&bcc=&subject=x&body=x&priority=3"; do
    req param-compose newmsg.php -d "$p"; clean; expect_shell
    reject '" onfocus=XSS'
done
req param-mailto "newmsg.php?nameto=$A&mailto=a@b$A"; clean; expect_shell
reject '" onfocus=XSS'
req param-user "index.php?f_user=$A&f_email=$A&err=$A&lng=$A&tem=$A&six=$A"; clean
expect '&quot; onfocus=XSS'
reject '" onfocus=XSS'
for field in srcFrom srcSubject srcBody; do
    req param-search search.php -d "$field=$A"; clean; expect_shell
    expect '&quot; onfocus=XSS'
    reject '" onfocus=XSS'
done

# the text of an event, in the month and in its form
DAY=d_$(date -u +%Y%m)15
req event-save event.php -d "edate=$DAY" -d eventn=0 -d evsave=1 -d starthour=09 -d startmin=30 -d stophour=10 -d stopmin=15 \
    --data-urlencode "etext_0=<b>Standup</b><script>x()</script></textarea></div><xss8 onclick=\"XSS()\"><img src=x onerror=XSS() title='\"><xss8>'>"
for page in folders.php "event.php?edate=$DAY"; do
    req event-shown "$page" -H "Accept: $FRAGMENT"; clean
    expect 'Standup'
    reject '<script>x()'
    reject 'onerror'
done
expect '&lt;b&gt;Standup'
# a contact, in the address picker
req contact-page addressbook.php
TOKEN=$(grep -oE 'token=[0-9a-f]{32}' "$LAST" | head -1)
req contact-save "addressbook.php?opt=add&$TOKEN" -d "name=$A" -d "email=c@example.org$A"; clean
req contact-compose newmsg.php; clean; expect_shell
expect_contact '&#039;&quot;&gt;&lt;xss8&gt;&quot; onfocus=XSS' 'c@example.org&#039;&quot;&gt;&lt;xss8&gt;&quot; onfocus=XSS'
reject '" onfocus=XSS'

# a folder name, wherever it is shown
listed_clean() {
    clean
    expect_rail_folder "f$X" "$RAIL"
}
req folder-new folders.php -d "newfolder=f$X"; listed_clean
expect_shell
req folder-open "folders.php?folder=f$X"; listed_clean
expect_shell
req folder-move process.php -d decision=move -d "aval_folders=f$X" -d start_pos=0 -d end_pos=20 -d "msg_$2=1" -d folder=inbox; listed_clean
req folder-list "messages.php?folder=f$X"; listed_clean
expect_shell
expect 'MixedPlain'
req folder-compose "newmsg.php?folder=f$X"; listed_clean
expect_shell
req folder-prefs preferences.php; listed_clean
expect_shell
req folder-filter preferences.php -d action=addFilter -d filter_type=1 -d filter_field=2 -d "filter_match=m$X" -d "filter_folder=f$X"; listed_clean
expect_shell
expect_filter_cell 'm&#039;&quot;&gt;&lt;xss8&gt;'
expect_filter_cell "$RAIL"
req folder-read "readmsg.php?folder=inbox&uidl=$1"; listed_clean
expect_shell

# deleting from the read page goes on to the next message in the list
req again 'messages.php?folder=inbox'
set -- $(listed_uidls)
req delete-middle process.php -d decision=delete -d back=true -d start_pos=2 -d end_pos=3 -d pag=1 -d "msg_$3=1" -d folder=inbox
at "readmsg.php?folder=inbox&pag=1&uidl=$4"
report
