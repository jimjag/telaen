# What the drivers need to know about the markup of the pages. Sourced by lib.sh.
# Each helper reads the last response unless a file is named.

# reject_inline: the last page has no script, handler or javascript: address of its own.
# It reads the tags as a browser does. Markup it cannot follow to its end is reported too.
reject_inline() {
    found=$(perl -0777 -e '
        $_ = <> // "";
        my $s = "\\t\\n\\f\\r ";     # \s has one more, which is no space in HTML
        sub found { print "$_[0]; " }
        sub stop { found("unclosed $_[0]"); exit }
        /\S/ or stop("page");
        while (/</g) {
            if (/\G!--/gc) { /\G(?:-?>|.*?--!?>)/gcs or stop("comment"); next }
            if (/\G!\[CDATA\[/) { found("CDATA"); next }
            if (/\G(?:[!?]|\/(?![a-z]))/gci) { /\G[^>]*>/gc or stop("declaration"); next }
            /\G(\/?)([a-z][^$s\/>]*)/gci or next;
            my ($end, $tag) = ($1, lc $2);
            until (/\G[$s\/]*>/gc) {
                /\G[$s\/]*(=?[^$s\/>=]+|=)/gc or stop($tag);
                my ($name, $value) = (lc $1, "");
                if (/\G[$s]*=[$s]*/gc && !/\G(?=>)/gc) {
                    /\G(?|"([^"]*)"|\x27([^\x27]*)\x27|([^"\x27$s>][^$s>]*))/gc or stop($tag);
                    $value = $1;
                }
                next if $end;
                $value =~ s/&colon;/:/g;
                $value =~ s/&(?:Tab|NewLine);//g;
                $value =~ s/&#(?:x0*([0-9a-f]{1,6})|0*([0-9]{1,7}));?/chr(defined $1 ? hex $1 : $2)/gie;
                $value =~ tr/\t\n\r//d;
                found("$tag $name") if $name =~ /^on/ || $name eq "srcdoc";
                found("$tag $name=$1") if $value =~ /^[\x00-\x20]*(javascript:|data:(?!image\/))/i;
            }
            if (!$end && $tag =~ /^(?:script|style|title|textarea|iframe|xmp|noembed|noframes|noscript)$/) {
                /\G(.*?)(?=<\/${tag}[$s\/>])/gcsi or stop($tag);
                found("text of $tag") if $tag eq "script" ? $1 =~ /\S/ : $1 =~ /</;
            }
        }' "$LAST" 2>&1)
    [ -z "$found" ] || { echo "  UNEXPECTED in $(basename "$LAST"): inline script: $found"; FAILED=$((FAILED + 1)); }
}

# What reject_inline must report, and what it must let pass
while read -r verdict sample; do
    printf '<!DOCTYPE html><p>%b</p>' "$sample" > "$WORK/sample.html"
    got=$(LAST="$WORK/sample.html"; FAILED=0; reject_inline >/dev/null; [ "$FAILED" -eq 0 ] && echo safe || echo runs)
    [ "$got" = "$verdict" ] || { echo "  MISSING: reject_inline takes as $got: $sample"; FAILED=$((FAILED + 1)); }
done <<'SAMPLES'
runs <p onclick="XSS()">x</p>
runs <img src=x oNerror = XSS()>
runs <script>XSS()</script>
runs <script src="data:,XSS()"></script>
runs <a href="javascript:XSS()">x</a>
runs <a href=" java&#9;script&colon;XSS()">x</a>
runs <iframe srcdoc="&lt;img src=x onerror=parent.XSS()&gt;"></iframe>
runs <input value="" autofocus onfocus=XSS() y="">
runs <input value="" x==" autofocus onfocus=XSS() y="">
runs <input value="" x=\v" autofocus onfocus=XSS() y="">
runs <input autofocus title='a="' onfocus=XSS() alt='"'>
runs <a title="<textarea>" href=javascript:XSS() id=go alt="</textarea>">x</a>
runs <a title="&lt;textarea>" href=javascript:XSS() id=go alt="&lt;/textarea>">x</a>
runs <!-- <a title=" --><img src=x onerror=XSS()><!-- "> -->
runs </p title="><a title="><img src=x onerror=XSS()>">
runs <textarea></textarea><img src=x onerror=XSS()></textarea>
runs <svg><style><img src=x onerror=XSS()></style></svg>
safe <input value="&quot; onfocus=XSS">
safe <input value='" onfocus=XSS'>
safe <a title="a > b onclick=x" href="inc/a.js?b=javascript:">onclick="x" javascript:</a>
safe <textarea name="body">&lt;a onclick="x" href="javascript:XSS()"&gt; denied:javascript:XSS()</textarea>
safe <script src="inc/a.js"></script><!-- <p onclick="x"> -->
SAMPLES

# The shell: top bar, folder rail and panel.
#   expect_shell                                        the last page has it
#   expect_rail_folder <encoded folder> <escaped name>  the rail lists the folder under that name
#   rail_unread <encoded folder>                        the number beside it, nothing for none
#   expect_rail_unread <encoded folder> <number>        that number, 0 for none
expect_shell() {
    expect 'id="tlRail"'
    expect 'aria-label="Menu"'      # English in every language
    expect '</html>'
    reject '<span class="tl-nav-label"></span>'
    reject 'webmail.'
    expect 'id="tlCal"'
    reject_inline
}

# rail_folder <encoded folder>: its row in the rail
rail_folder() {
    perl -0pe 's/\s+/ /g; s/.*?(<ul class="tl-nav">.*?<\/ul>).*/$1/; s/<li/\n<li/g' "$LAST" \
        | LC_ALL=C grep -F -- "process.php?folder=$1\""
}

expect_rail_folder() {
    rail_folder "$1" | LC_ALL=C grep -qF -- "<span class=\"tl-nav-label\">$2</span>" \
        || { echo "  MISSING in the rail of $(basename "$LAST"): $1 as $2"; FAILED=$((FAILED + 1)); }
}

rail_unread() {
    rail_folder "$1" | sed -nE 's/.*<span class="tl-nav-count">([0-9]+)<.*/\1/p'
}

expect_rail_unread() {
    got=$(rail_unread "$1")
    rail_folder "$1" >/dev/null && [ "${got:-0}" = "$2" ] \
        || { echo "  MISSING in the rail of $(basename "$LAST"): $2 unread in $1, not '$got'"; FAILED=$((FAILED + 1)); }
}

# expect_shared_links <encoded folder> <token query>: Folders, Search, Empty trash
# and Log out name the folder and carry the token
expect_shared_links() {
    dir=$(printf '%s' "$1" | sed 's/+/%20/g')
    expect "href=\"folders.php?folder=$dir\""
    expect "href=\"search.php?folder=$dir\""
    expect "href=\"folders.php?empty=trash&amp;folder=$dir&amp;goback=true&amp;$2\""
    expect "href=\"logout.php?$2\""
}

# Forms.
#   expect_field <name> <escaped value>   an input of that name holds that value
#   expect_field_named <name>, reject_field_named <name>
expect_field() {
    expect "name=\"$1\" value=\"$2\""
}
expect_field_named() {
    expect "name=\"$1\""
}
reject_field_named() {
    reject "name=\"$1\""
}

# The login page.
expect_login_page() {
    reject_inline
    expect '<meta name="viewport"'
    expect 'data-tl-relogin'
    reject 'webmail.'
    files=$(grep -oE '(href|src)="inc/[^"]+"' "$LAST" | sed 's/^[^"]*"//; s/"$//')
    [ "$(echo "$files" | wc -l)" -ge 9 ] || { echo "  MISSING: files of the login page"; FAILED=$((FAILED + 1)); }
    for f in $files; do
        curl -sf -o /dev/null "$BASE/$f" || { echo "  MISSING: $f, named by the login page"; FAILED=$((FAILED + 1)); }
    done
}

# reject_missing_theme <key>: a listed theme that is not there is not offered
reject_missing_theme() {
    reject "value=\"$1\""
}

# reject_only_theme: with one theme there is nothing to choose
reject_only_theme() {
    reject 'name="tem"'
}

# The message list, and the search results, which have the same rows.

# message_rows [file]: each listed message on a line of its own
message_rows() {
    perl -0pe 's/\s+/ /g; s/<li class="tl-msg/\n$&/g; s/<\/li>/$&\n/g' "${1:-$LAST}" | LC_ALL=C grep '^<li class="tl-msg'
}

# uidl_of <subject> [file]: index and uidl of the listed message whose row mentions it
uidl_of() {
    message_rows "${2:-}" | LC_ALL=C grep -F -- "$1" | head -1 \
        | LC_ALL=C sed -nE 's/^<li [^>]*data-uidl="([0-9a-f]+)" data-ix="([0-9]*)".*/\2 \1/p'
}

# row_uidl <subject> [file]: only its uidl
row_uidl() {
    uidl_of "$@" | cut -d' ' -f2
}

# listed_uidls: the uidl of every listed message, in order
listed_uidls() {
    message_rows | LC_ALL=C sed -nE 's/^<li [^>]*data-uidl="([0-9a-f]+)".*/\1/p'
}

# first_uidl: the uidl of the first listed message
first_uidl() {
    listed_uidls | head -1
}

# row_link <subject>: where the address in that row leads, read as a browser reads it
row_link() {
    message_rows | LC_ALL=C grep -F -- "$1" | LC_ALL=C sed -nE 's/.*href="(newmsg\.php[^"]*)".*/\1/p' | head -1 \
        | "${PHP:-php}" -r 'echo str_replace(" ", "%20", html_entity_decode(trim((string) fgets(STDIN)), ENT_QUOTES));'
}

# expect_sorted <column> <ASC|DESC>: that heading alone is marked, and leads to the other order
expect_sorted() {
    if [ "$2" = ASC ]; then order=ascending; other=DESC; else order=descending; other=ASC; fi
    expect "sortby=$1&amp;sortorder=$other\" aria-sort=\"$order\""
    [ "$(grep -o 'aria-sort=' "$LAST" | wc -l)" -eq 1 ] \
        || { echo "  MISSING in $(basename "$LAST"): one sorted heading"; FAILED=$((FAILED + 1)); }
}

# reject_sorted: no heading is marked
reject_sorted() {
    reject 'aria-sort='
}

# expect_open_folder <escaped name>: the form of the list acts on that folder
expect_open_folder() {
    expect "<input type=\"hidden\" name=\"folder\" value=\"$1\">"
}

# expect_page_link <encoded folder> <number>: a link below the list to that page
expect_page_link() {
    expect "class=\"page-link\" href=\"messages.php?folder=$1&amp;pag=$2\">$2<"
}

# expect_over_quota: messages can be deleted, not opened or moved
expect_over_quota() {
    expect 'Not enough space in your inbox'
    expect '<li class="tl-msg'
    expect 'value="delete"'
    reject 'href="readmsg.php?'
    reject 'value="move"'
}

# stated_unread: how many unread messages the list page says there are
stated_unread() {
    n=$(LC_ALL=C grep -oE '<b>[0-9]+</b> unread' "$LAST" | head -1 | tr -dc 0-9)
    echo "${n:-0}"
}

# Search.
MSG_LINK='class="tl-msg-subject"><a href="readmsg.php?'
# expect_msg_link, reject_msg_link: whether a search result opens a message
expect_msg_link() {
    expect "$MSG_LINK"
}
reject_msg_link() {
    reject "$MSG_LINK"
}

# expect_found_over_quota: what a search finds is listed, but not opened
expect_found_over_quota() {
    expect 'Not enough space in your inbox'
    expect '<li class="tl-msg'
    reject 'href="readmsg.php?'
}

# The read page.

# expect_neighbour <encoded folder> <uidl>: it leads to that message
expect_neighbour() {
    expect "href=\"readmsg.php?folder=$1&amp;uidl=$2\""
}

# expect_viewable <file name>: the attachment opens in a tab of its own
expect_viewable() {
    expect "name=$1\" target=\"_blank\" rel=\"noopener\">"
}

# expect_download_only <file name>: its link is a plain one, so it is never opened
expect_download_only() {
    expect "name=$1\">"
}

# reject_turns: no character turns the order of text round
reject_turns() {
    if perl -ne '$found = 1 if /\xE2\x80[\xAA-\xAE]|\xE2\x81[\xA6-\xA9]/; END { exit !$found }' "$LAST"; then
        echo "  UNEXPECTED in $(basename "$LAST"): a character that turns text round"; FAILED=$((FAILED + 1))
    fi
}

# expect_sender <escaped address>: that address is shown beside From:, without a limit if it stands alone
expect_sender() {
    LC_ALL=C grep -qF -- "<span class=\"text-secondary\"><bdi dir=\"ltr\">&lt;$1&gt;</bdi>" "$LAST" && return
    line=$(LC_ALL=C grep -F -- "<bdi dir=\"ltr\">$1</bdi></a>" "$LAST" | LC_ALL=C grep -F 'tl-from-name')
    case $line in
        *tl-from-limit*|'') echo "  MISSING in $(basename "$LAST"): the whole address of the sender, $1"; FAILED=$((FAILED + 1)) ;;
    esac
}

# expect_headers <text>: the headers of the message hold it
expect_headers() {
    perl -0ne 'print $1 if /<div class="tl-headers"[^>]*>(.*?)<\/div>/s' "$LAST" | LC_ALL=C grep -qF -- "$1" \
        || { echo "  MISSING in the headers of $(basename "$LAST"): $1"; FAILED=$((FAILED + 1)); }
}

# The dialogs of the read page.

# expect_dialogs: it has the headers, the new contacts and the senders to block
expect_dialogs() {
    for id in tlHeaders tlCatch tlBlock; do
        expect "data-bs-target=\"#$id\""
        expect "id=\"$id\" tabindex=\"-1\""
    done
}

# offered <ckaval|fFilter>: how many addresses the last page offers
offered() {
    LC_ALL=C grep -oF -- "name=\"$1[]\"" "$LAST" | wc -l | tr -d ' '
}

# offers <catch|block_address> <address>: whether the form of that dialog has it
offers() {
    perl -0ne 'BEGIN { $f = shift } print $1 if m{(<form action="$f\.php".*?</form>)}s' "$1" "$LAST" \
        | LC_ALL=C grep -qF -- "value=\"$2\""
}
expect_offer() {
    offers "$1" "$2" || { echo "  MISSING in $(basename "$LAST"): $2 offered to $1.php"; FAILED=$((FAILED + 1)); }
}
reject_offer() {
    expect_dialogs
    ! offers "$1" "$2" || { echo "  UNEXPECTED in $(basename "$LAST"): $2 offered to $1.php"; FAILED=$((FAILED + 1)); }
}

# expect_dialog_done: the block or catch form leads back to the read page
expect_dialog_done() {
    at 'readmsg.php?folder='
    expect_shell
}

# Compose.

# upload <request name> [curl args...]: post to upload.php as the compose page does
upload() {
    name=$1; shift
    req "$name" upload.php -H 'Accept: application/json' -D "$WORK/headers.txt" "$@"
    grep -qi '^Content-Type: application/json' "$WORK/headers.txt" \
        || { echo "  MISSING: $name was not answered with JSON"; FAILED=$((FAILED + 1)); }
}

# uploaded: id and name of each file in that answer, one on a line
uploaded() {
    "${PHP:-php}" -r 'foreach (json_decode(file_get_contents($argv[1]), true) ?? [] as $f) {
        if (isset($f["size"], $f["type"])) { echo "$f[id] $f[name]\n"; } }' "$LAST"
}

# expect_contact <escaped name> <escaped address>: the address picker offers it
expect_contact() {
    expect "data-tl-name=\"$1\" data-tl-email=\"$2\""
}

# The preferences.

# expect_filter_cell <escaped text>: a cell of the filter list holds it
expect_filter_cell() {
    expect "<td class=\"text-break\">$1</td>"
}

# expect_prefs_tab <prefs|filters>: the page opens on that tab
expect_prefs_tab() {
    expect "id=\"tab-$1\" aria-controls=\"pane-$1\" aria-selected=\"true\""
    expect "class=\"tab-pane active\" id=\"pane-$1\""
}

# expect_no_move: without a folder to move to, a filter cannot move
expect_no_move() {
    expect '<option value="1" disabled>Move</option>'
}

# The address book.
#   contact_link <opt> [start of an encoded id]  the query of the first such link, as a browser reads it
#   expect_contact_row <encoded id>              it is listed, with its links
#   expect_contact_text <text>                   that text is shown, also if it is not UTF-8
#   expect_contact_result <role> <text>          the page says that in a notice
#   expect_contact_pages <number> <contacts>     that page is open and lists so many
#   expect_new_contact <number>                  the list of that page offers a new contact
#   expect_contact_back <number>                 Back leads to that page
#   contact_page                                 the field with which the form posts the page, if it has one
contact_link() {
    LC_ALL=C grep -oE "opt=$1&amp;id=${2:-}[^\"]*" "$LAST" | head -1 | sed 's/&amp;/\&/g'
}

expect_contact_row() {
    expect "href=\"addressbook.php?opt=display&amp;id=$1\""
    expect "href=\"addressbook.php?opt=edit&amp;id=$1\" title=\"Edit\" aria-label=\"Edit\""
    expect "href=\"addressbook.php?opt=expo&amp;id=$1\" title=\"Export\" aria-label=\"Export\""
    expect "href=\"addressbook.php?opt=dele&amp;id=$1&amp;$TOKEN\" title=\"Delete\" aria-label=\"Delete\""
}

expect_contact_text() {
    LC_ALL=C grep -qF -- ">$1<" "$LAST" \
        || { echo "  MISSING in $(basename "$LAST"): $1 as text of a contact"; FAILED=$((FAILED + 1)); }
}

expect_contact_result() {
    expect "role=\"$1\""
    expect "</i>$2</div>"
}

expect_contact_pages() {
    expect "<li class=\"page-item active\" aria-current=\"page\"><a class=\"page-link\" href=\"addressbook.php?pag=$1\">$1<"
    [ "$(grep -cF 'opt=edit&amp;id=' "$LAST")" -eq "$2" ] \
        || { echo "  MISSING in $(basename "$LAST"): $2 contacts on page $1"; FAILED=$((FAILED + 1)); }
}

expect_new_contact() {
    expect "href=\"addressbook.php?opt=new&amp;pag=$1\""
}

expect_contact_back() {
    if [ "$1" = 1 ]; then expect 'href="addressbook.php">Back</a>'; else expect "href=\"addressbook.php?pag=$1\">Back</a>"; fi
}

contact_page() {
    sed -nE 's/.*name="(pag)" value="([0-9]+)".*/\1=\2/p' "$LAST"
}

# The calendar: a month in the rail, a day's events in a dialog.

# a day that is also today has a second class
expect_event_day() {
    expect 'class="tl-cal-event'
}

# FRAGMENT: what is named in Accept to ask for a month or a day's events
FRAGMENT='text/html-fragment'

# expect_fragment: the answer is a part of a page
expect_fragment() {
    reject '<html'
    reject '<body'
    reject 'webmail.'
    reject_inline
}

# The print page: a page of its own, with one script.

# print_policy <text>: a policy header of the last page is exactly this
print_policy() {
    tr -d '\r' < "$WORK/headers.txt" | grep -qixF -- "Content-Security-Policy: $1" \
        || { echo "  MISSING in the headers of $(basename "$LAST"): $1"; FAILED=$((FAILED + 1)); }
}

# expect_print_page: needs the headers of the last page in headers.txt
expect_print_page() {
    expect '<!DOCTYPE html>'
    expect '<meta name="viewport"'
    # no other stylesheet: the class names of a mail would pick up its rules
    [ "$(grep -o '<link rel="stylesheet"[^>]*>' "$LAST")" = '<link rel="stylesheet" href="inc/themes/default/print.css">' ] \
        || { echo "  MISSING in $(basename "$LAST"): print.css as the only stylesheet"; FAILED=$((FAILED + 1)); }
    expect '<header>'
    expect '</html>'
    reject 'id="tlRail"'
    reject 'webmail.'
    nonce=$(tr -d '\r' < "$WORK/headers.txt" | sed -nE "s/^Content-Security-Policy: script-src 'self' 'nonce-([^']+)'.*/\1/p")
    print_policy "script-src 'self' 'nonce-$nonce'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'"
    print_policy "img-src 'self' data:; media-src 'self'"
    expect "<script type=\"text/javascript\" nonce=\"$nonce\">window.onload = function() { self.print(); };</script>"
    [ "$(grep -oi '<script' "$LAST" | wc -l)" -eq 1 ] \
        || { echo "  UNEXPECTED in $(basename "$LAST"): another script"; FAILED=$((FAILED + 1)); }
    if perl -0ne 'exit !(/<[^>]*\son[a-z]+\s*=/i || /href="\s*javascript:/i)' "$LAST"; then
        echo "  UNEXPECTED in $(basename "$LAST"): inline handler"; FAILED=$((FAILED + 1))
    fi
}
