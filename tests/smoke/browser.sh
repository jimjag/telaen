#!/bin/sh
# Walk a site started by site.sh in headless Chrome, with a profile of its own
# in the work directory. Needs Node 22 or later. CHROME names another browser.
#   browser.sh <workdir> [base-url]
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
WORK=$1; BASE=${2:-http://127.0.0.1:${TLN_HTTP_PORT:-8143}}
CHROME=${CHROME:-/Applications/Google Chrome.app/Contents/MacOS/Google Chrome}

skip() {
    echo "--- browser walk skipped: $1 not found"
    exit 0
}
command -v node >/dev/null || skip 'Node'
node -e 'process.exit(typeof WebSocket === "undefined" ? 1 : 0)' || skip 'Node 22'
command -v "$CHROME" >/dev/null || skip 'Chrome'

# The first login of an account is sent to the preferences, so have it over with.
curl -s -o /dev/null "$BASE/process.php" -d 'f_email=bob@example.com' -d 'f_pass=secret' -d 'f_doing_login=1'

# The resolver rule keeps the walk on this machine: any other host is not found.
"$CHROME" --headless=new --remote-debugging-port="${TLN_CHROME_PORT:-9222}" --user-data-dir="$WORK/chrome" \
    --no-first-run --no-default-browser-check --use-mock-keychain --disable-sync --disable-extensions \
    --disable-background-networking --disable-component-update \
    --host-resolver-rules='MAP * ~NOTFOUND, EXCLUDE 127.0.0.1' about:blank >"$WORK/chrome.log" 2>&1 &
PID=$!
trap 'kill "$PID" 2>/dev/null; wait "$PID" 2>/dev/null' EXIT
trap 'exit 1' INT TERM

# Take the address from this Chrome's own log: another browser may hold the port.
i=0
until ADDRESS=$(sed -n 's/^DevTools listening on //p' "$WORK/chrome.log") && [ -n "$ADDRESS" ]; do
    i=$((i + 1))
    if [ $i -gt 100 ] || ! kill -0 "$PID" 2>/dev/null; then
        echo "Chrome did not start:" >&2; tail -5 "$WORK/chrome.log" >&2; exit 1
    fi
    sleep 0.1
done
node "$HERE/browser.js" "$ADDRESS" "$WORK" "$BASE"
STATUS=$?
# Nothing is under inc/ unless a browser asks for it. The second walk opens too few pages to say.
if [ -z "${TLN_BROWSER_WALK:-}" ]; then
    sed -n 's|.*]: GET /\(inc/[^ ?]*\).*|\1|p' "$WORK/http.log" | LC_ALL=C sort -u >"$WORK/asked"
    # other themes are a developer's own; a phone asks for the touch icon, and the test mail has no Greek
    (cd "$HERE/../../public_html" && find inc -type f ! -name .DS_Store \( ! -path 'inc/themes/*' -o -path 'inc/themes/default/*' \)) |
        grep -vxF -e inc/themes/default/images/touch-icon.png -e inc/vendor/fonts/source-sans-3-greek-wght-normal.woff2 |
        LC_ALL=C sort >"$WORK/shipped"
    UNASKED=$(LC_ALL=C comm -23 "$WORK/shipped" "$WORK/asked")
    if [ ! -s "$WORK/shipped" ] || [ -n "$UNASKED" ]; then
        echo "--- UNEXPECTED: FAIL, nothing asked for these files in public_html:"
        echo "$UNASKED"
        STATUS=1
    fi
fi
if [ -s "$WORK/php-error.log" ]; then
    echo "--- UNEXPECTED: PHP logged errors, in $WORK/php-error.log"
    head -5 "$WORK/php-error.log"
    STATUS=1
fi
exit $STATUS
