#!/bin/sh
# Build a throwaway copy of public_html/ and include/ through symlinks, with its
# own config, then start the mail servers and PHP's built-in server.
# IMAP is a private Dovecot; POP3 and SMTP come from mailsim.php.
#
#   site.sh start <workdir> <pop3|imap>     site.sh stop <workdir>
set -eu
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
CMD=$1; WORK=$2
PHP=${PHP:-php}
HTTP=${TLN_HTTP_PORT:-8143}; POP3=${TLN_POP3_PORT:-8110}; IMAP=${TLN_IMAP_PORT:-8144}; SMTP=${TLN_SMTP_PORT:-8125}

stop() {
    "$HERE/dovecot.sh" stop "$WORK"
    for p in "$WORK"/*.pid; do
        [ -f "$p" ] && kill "$(cat "$p")" 2>/dev/null || true
    done
}

if [ "$CMD" = stop ]; then stop; exit 0; fi
PROTO=${3:-pop3}
[ "$PROTO" = imap ] && MPORT=$IMAP || MPORT=$POP3

[ -e "$WORK/site" ] && { echo "$WORK is already in use; give a new directory" >&2; exit 1; }
mkdir -p "$WORK/site" "$WORK/include/config" "$WORK/data" "$WORK/spool"
for f in "$ROOT"/public_html/*; do
    ln -s "$f" "$WORK/site/"
done
for f in "$ROOT"/include/*; do
    case $(basename "$f") in config|themes) ;; *) ln -s "$f" "$WORK/include/" ;; esac
done
# a real folder, so that the walks have a second theme of their own
mkdir -p "$WORK/include/themes/second"
for f in "$ROOT"/include/themes/*; do
    ln -s "$f" "$WORK/include/themes/"
done
echo '<title>A second theme</title>' > "$WORK/include/themes/second/login.tpl"
ln -s "$ROOT/include/config/configv2-default.php" "$WORK/include/config/"
cat > "$WORK/include/config/configv2.php" <<CONF
<?php
defined('I_AM_TELAEN') or die('Direct access not permitted');
\$config['display_all_errors'] = true;
\$config['temporary_directory'] = '$WORK/data/';
\$config['default_mail_server'] = '127.0.0.1';
\$config['default_protocol'] = '$PROTO';
\$config['default_port'] = '$MPORT';
\$config['default_security'] = '${TLN_SECURITY:-}';
\$config['mail_verify_certificate'] = false;
\$config['one_for_all_login_type'] = '%user%';
\$config['mailer_type'] = 'smtp';
\$config['smtp_server'] = '127.0.0.1:$SMTP';
CONF

FIXTURES=${TLN_FIXTURES:-$ROOT/tests/fixtures/mail}
[ "$PROTO" = imap ] && "$HERE/dovecot.sh" start "$WORK" "$IMAP" "$FIXTURES"
"$PHP" "$HERE/mailsim.php" "$POP3" "$SMTP" "$FIXTURES" "$WORK/spool" 2>"$WORK/mailsim.log" &
echo $! > "$WORK/mailsim.pid"
: > "$WORK/php-error.log"
# Buffer output so a displayed warning cannot break a later header().
"$PHP" -d display_errors=1 -d error_reporting=-1 -d output_buffering=4194304 \
    -d log_errors=1 -d error_log="$WORK/php-error.log" -d session.save_path="$WORK/data" \
    -S "127.0.0.1:$HTTP" -t "$WORK/site" >"$WORK/http.log" 2>&1 &
echo $! > "$WORK/http.pid"
i=0
until curl -s -o /dev/null "http://127.0.0.1:$HTTP/index.php"; do
    i=$((i + 1)); [ $i -gt 50 ] && { echo "web server did not start" >&2; exit 1; }
    sleep 0.1
done
echo "http://127.0.0.1:$HTTP"
