# The message list of the refresh theme.

# message_rows [file]: each listed message on a line of its own
message_rows() {
    perl -0pe 's/\s+/ /g; s/<li class="tl-msg/\n$&/g; s/<\/li>/$&\n/g' "${1:-$LAST}" | LC_ALL=C grep '^<li class="tl-msg'
}

uidl_of() {
    message_rows "${2:-}" | LC_ALL=C grep -F -- "$1" | head -1 \
        | LC_ALL=C sed -nE 's/^<li [^>]*data-uidl="([0-9a-f]+)" data-ix="([0-9]*)".*/\2 \1/p'
}

row_uidl() {
    uidl_of "$@" | cut -d' ' -f2
}

listed_uidls() {
    message_rows | LC_ALL=C sed -nE 's/^<li [^>]*data-uidl="([0-9a-f]+)".*/\1/p'
}

first_uidl() {
    listed_uidls | head -1
}

row_link() {
    message_rows | LC_ALL=C grep -F -- "$1" | LC_ALL=C sed -nE 's/.*href="(newmsg\.php[^"]*)".*/\1/p' | head -1 \
        | "${PHP:-php}" -r 'echo str_replace(" ", "%20", html_entity_decode(trim((string) fgets(STDIN)), ENT_QUOTES));'
}

# the marked heading leads to the other order
expect_sorted() {
    if [ "$2" = ASC ]; then order=ascending; other=DESC; else order=descending; other=ASC; fi
    expect "sortby=$1&amp;sortorder=$other\" aria-sort=\"$order\""
    [ "$(grep -o 'aria-sort=' "$LAST" | wc -l)" -eq 1 ] \
        || { echo "  MISSING in $(basename "$LAST"): one sorted heading"; FAILED=$((FAILED + 1)); }
}

reject_sorted() {
    reject 'aria-sort='
}

expect_open_folder() {
    expect "<input type=\"hidden\" name=\"folder\" value=\"$1\">"
}

expect_page_link() {
    expect "class=\"page-link\" href=\"messages.php?folder=$1&amp;pag=$2\">$2<"
}

expect_over_quota() {
    expect 'Not enough space in your inbox'
    expect '<li class="tl-msg'
    expect 'value="delete"'
    reject 'href="readmsg.php?'
    reject 'value="move"'
}
