# The print page of the refresh theme: a page of its own, with one script.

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
    [ "$(grep -o '<link rel="stylesheet"[^>]*>' "$LAST")" = '<link rel="stylesheet" href="inc/themes/refresh/print.css">' ] \
        || { echo "  MISSING in $(basename "$LAST"): print.css as the only stylesheet"; FAILED=$((FAILED + 1)); }
    expect '<header>'
    expect '</html>'
    reject 'id="tlRail"'
    reject 'webmail.'
    reject 'themes/default/'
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
