# The login page of the refresh theme.

expect_login_page() {
    reject_inline
    expect '<meta name="viewport"'
    expect 'data-tl-relogin'
    reject 'themes/default/'
    reject 'webmail.'
    files=$(grep -oE '(href|src)="inc/[^"]+"' "$LAST" | sed 's/^[^"]*"//; s/"$//')
    [ "$(echo "$files" | wc -l)" -ge 9 ] || { echo "  MISSING: files of the login page"; FAILED=$((FAILED + 1)); }
    for f in $files; do
        curl -sf -o /dev/null "$BASE/$f" || { echo "  MISSING: $f, named by the login page"; FAILED=$((FAILED + 1)); }
    done
}

reject_missing_theme() {
    reject "value=\"$1\""
}

reject_only_theme() {
    reject 'name="tem"'
}
