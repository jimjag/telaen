#!/bin/sh
# Start a fresh site, run one driver against it, stop it.
#   run.sh <drive|hostile> <pop3|imap> [port-offset]
# Give parallel runs different port offsets. The work directory is printed
# and kept, for looking into failures.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
DRIVER=$1; PROTO=$2; OFF=${3:-0}
export TLN_HTTP_PORT=$((8143 + OFF)) TLN_POP3_PORT=$((8110 + OFF)) \
    TLN_IMAP_PORT=$((8144 + OFF)) TLN_SMTP_PORT=$((8125 + OFF))
[ "$DRIVER" = hostile ] && export TLN_FIXTURES="$HERE/../fixtures/hostile"
WORK=$(mktemp -d "${TMPDIR:-/tmp}/telaen-smoke.XXXXXX")
trap '"$HERE/site.sh" stop "$WORK"' EXIT
"$HERE/site.sh" start "$WORK" "$PROTO" >/dev/null || exit 1
"$HERE/$DRIVER.sh" "$WORK"
STATUS=$?
echo "work directory: $WORK"
exit $STATUS
