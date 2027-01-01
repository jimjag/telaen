# The address book of the default theme.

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
