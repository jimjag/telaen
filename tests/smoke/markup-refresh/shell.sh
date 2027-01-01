# The shell of the refresh theme: top bar, folder rail and panel.

# on_shell: whether the last page has the shell, and not the old header
on_shell() {
    grep -qF 'id="tlRail"' "$LAST"
}

expect_shell() {
    expect 'id="tlRail"'
    expect 'aria-label="Menu"'      # English in every language
    expect '</html>'
    reject '<span class="tl-nav-label"></span>'
    reject 'webmail.'
    reject 'jquery'
    reject 'calendar.js'
    reject 'themes/default/'
    expect 'id="tlCal"'
    reject_inline
}

# rail_folder <encoded folder>: its row in the rail
rail_folder() {
    perl -0pe 's/\s+/ /g; s/.*?(<ul class="tl-nav">.*?<\/ul>).*/$1/; s/<li/\n<li/g' "$LAST" \
        | LC_ALL=C grep -F -- "process.php?folder=$1\""
}

expect_rail_folder() {
    on_shell || return 0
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

expect_shared_links() {
    on_shell || { expect_shared_script "$@"; return; }
    dir=$(printf '%s' "$1" | sed 's/+/%20/g')
    expect "href=\"folders.php?folder=$dir\""
    expect "href=\"search.php?folder=$dir\""
    expect "href=\"folders.php?empty=trash&amp;folder=$dir&amp;goback=true&amp;$2\""
    expect "href=\"logout.php?$2\""
}
