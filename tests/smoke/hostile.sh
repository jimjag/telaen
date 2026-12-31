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
    grep -qi "^Content-Security-Policy:.*img-src 'self' data:" "$WORK/headers.txt"
}

# clean: no payload tag, handler or script survived in the last response
clean() {
    for bad in '<xss' '<script>XSS' 'onclick="XSS' 'href="javascript:XSS' "');XSSJS()"; do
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
IDS=$(LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | sed -E "s/.*'([0-9a-f]+)'.*/\1/" | uniq)
[ "$(echo "$IDS" | wc -l)" -eq 9 ] || { echo "  expected 9 messages"; FAILED=$((FAILED + 1)); }
n=0
for u in $IDS; do
    n=$((n + 1))
    req "read-$n" "readmsg.php?folder=inbox&uidl=$u"; clean
    req "body-$n" "show_body.php?folder=inbox&uidl=$u" -D "$WORK/headers.txt"; clean
    grep -qi "^Content-Security-Policy:.*script-src 'none'" "$WORK/headers.txt" \
        || { echo "  MISSING: script-blocking policy on the body page"; FAILED=$((FAILED + 1)); }
    local_images || { echo "  MISSING: remote images are not blocked on the body page"; FAILED=$((FAILED + 1)); }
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
           expect 'after-picture.txt'      # listed, though an embedded picture comes first
           expect 'Load remote images'
           reject 'name=embedded.png' ;;
    esac
    [ $n -eq 4 ] && { req "cid-only-$n" "readmsg.php?folder=inbox&uidl=$u"; reject 'Load remote images'; }
    req "reply-$n" newmsg.php -d rtype=reply -d "uidl=$u" -d folder=inbox -D "$WORK/headers.txt"; clean
    local_images || { echo "  MISSING: remote images are not blocked while replying"; FAILED=$((FAILED + 1)); }
    reject '&lt;script&gt;XSS'
    req "forward-$n" newmsg.php -d rtype=forward -d "uidl=$u" -d folder=inbox -D "$WORK/headers.txt"; clean
    local_images || { echo "  MISSING: remote images are not blocked while forwarding"; FAILED=$((FAILED + 1)); }
    req "headers-$n" "headers.php?folder=inbox&uidl=$u"; clean
    req "print-$n" "printmsg.php?folder=inbox&uidl=$u" -D "$WORK/headers.txt"; clean
    grep -qi "^Content-Security-Policy: script-src 'self' 'nonce-" "$WORK/headers.txt" \
        || { echo "  MISSING: script policy on the print page"; FAILED=$((FAILED + 1)); }
    local_images || { echo "  MISSING: remote images are not blocked on the print page"; FAILED=$((FAILED + 1)); }
    req "catch-$n" "catch.php?folder=inbox&uidl=$u"; clean
    req "block-$n" "block_address.php?folder=inbox&uidl=$u"; clean
done

# names that hold lines of a contact card: saved, they are names, and every page still opens
CHARSET=$(echo "$IDS" | sed -n 8p); INJECT=$(echo "$IDS" | sed -n 9p)
for u in $CHARSET $INJECT; do
    req card-save catch.php -d folder=inbox -d "uidl=$u" -d 'ckaval[]=0'
    expect 'self.close'
    req card-again "catch.php?folder=inbox&uidl=$u"
    expect 'bob@example.com'
    reject '.example</td>'    # the sender is a contact now
done
OTHER=$(echo "$IDS" | sed -n 6p)
req card-read "readmsg.php?folder=inbox&uidl=$OTHER"
expect 'Neighbour'
req card-catch "catch.php?folder=inbox&uidl=$OTHER"
expect 'eve@example.org'
req card-quick 'quick_address.php?where=to'; clean
expect 'cat@evil.example&gt;'
expect 'ann@bank.example&gt;'
req card-list addressbook.php; clean
expect 'mailto=cat%40evil.example'
expect 'mailto=ann%40bank.example'
reject 'mailto=attacker'
ID=$(LC_ALL=C grep -o 'opt=dele&id=Cat[^"]*' "$LAST" | head -1)
req card-delete "addressbook.php?$ID"
req card-deleted addressbook.php
expect 'mailto=ann%40bank.example'
reject 'cat%40evil.example'

set -- $IDS
req evil-attachment "download.php?folder=inbox&uidl=$2&name=evil.html" -D "$WORK/headers.txt"
grep -qi '^Content-Disposition: attachment' "$WORK/headers.txt" && grep -qi '^X-Content-Type-Options: nosniff' "$WORK/headers.txt" \
    || { echo "  MISSING: HTML attachment is not forced to download"; FAILED=$((FAILED + 1)); }

req evil-listed "readmsg.php?folder=inbox&uidl=$2"
expect "name=evil.html'>"    # a plain link: it is downloaded, never opened

req search search.php -d srcSubject=t --data-urlencode "srcFrom='\"><xss8>" -d srcBody=e; clean
expect 'Hdr'

# request parameters that are echoed back
X="%27%22%3E%3Cxss8%3E"
req param-uidl "newmsg.php?folder=inbox&uidl=$X"; clean
req param-read "readmsg.php?folder=inbox&uidl=$X"; clean
req param-id "addressbook.php?opt=edit&id=$X"; clean
req param-textmode newmsg.php -d "textmode=$X"; clean
req param-sort "messages.php?folder=inbox&sortby=date%27%3BXSSJS%28%29%3B%2F%2F"
reject "date';XSSJS()"
req param-user "index.php?f_user=$X&f_email=$X&err=$X"; clean

# a folder name, wherever it is shown
req folder-new folders.php -d "newfolder=f$X"; clean
req folder-move process.php -d decision=move -d "aval_folders=f$X" -d start_pos=0 -d end_pos=20 -d "msg_$2=1" -d folder=inbox; clean
req folder-list "messages.php?folder=f$X"; clean
expect 'MixedPlain'
req folder-compose "newmsg.php?folder=f$X"; clean
req folder-prefs preferences.php; clean
req folder-read "readmsg.php?folder=inbox&uidl=$1"; clean

# deleting from the read page goes on to the next message in the list
req again 'messages.php?folder=inbox'
set -- $(LC_ALL=C grep -oE "readmsg\([0-9]+,'[0-9a-f]+'\)" "$LAST" | sed -E "s/.*'([0-9a-f]+)'.*/\1/" | uniq)
req delete-middle process.php -d decision=delete -d back=true -d start_pos=2 -d end_pos=3 -d pag=1 -d "msg_$3=1" -d folder=inbox
at "readmsg.php?folder=inbox&pag=1&uidl=$4"
report
