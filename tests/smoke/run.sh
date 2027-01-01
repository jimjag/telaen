#!/bin/sh
# Start a fresh site, run one driver against it, stop it.
#   run.sh <drive|hostile|browser> <pop3|imap> [port-offset]
# Give parallel runs different port offsets. The work directory is printed
# and kept, for looking into failures. The browser driver has a second walk,
# browser/hostile/, on a site of its own with the hostile messages.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
DRIVER=$1; PROTO=$2; OFF=${3:-0}
export TLN_HTTP_PORT=$((8143 + OFF)) TLN_POP3_PORT=$((8110 + OFF)) \
    TLN_IMAP_PORT=$((8144 + OFF)) TLN_SMTP_PORT=$((8125 + OFF)) \
    TLN_CHROME_PORT=$((9222 + OFF))
STATUS=0
WORK=
trap '[ -z "$WORK" ] || "$HERE/site.sh" stop "$WORK"' EXIT

walk() {
    WORK=$(mktemp -d "${TMPDIR:-/tmp}/telaen-smoke.XXXXXX")
    "$HERE/site.sh" start "$WORK" "$PROTO" >/dev/null || exit 1
    "$HERE/$DRIVER.sh" "$WORK" || STATUS=$?
    "$HERE/site.sh" stop "$WORK"
    echo "work directory: $WORK"
    WORK=
}

[ "$DRIVER" = hostile ] && export TLN_FIXTURES="$HERE/../fixtures/hostile"
walk
if [ "$DRIVER" = browser ]; then
    export TLN_FIXTURES="$HERE/../fixtures/hostile" TLN_BROWSER_WALK=hostile
    walk
fi
exit $STATUS
