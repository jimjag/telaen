#!/bin/sh
# Install a copy of Telaen with scripts/install.php, then serve it with PHP-FPM
# and Apache from the configurations that the installer prints, and log in.
#   install.sh
# TLN_WEB_PORT (18543) and the two ports after it are used. HTTPD and PHP_FPM
# can name the programs. Exit status 77: only the installer was checked,
# because a server is not there.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
PHP=${PHP:-php}
PORT=${TLN_WEB_PORT:-18543}; POP3=$((PORT + 1)); SMTP=$((PORT + 2))
HOST=webmail.example.com
BASE=https://$HOST:$PORT
CHECKS=0; FAILED=0; CODE=; WORK=

die() { echo "install.sh: $*" >&2; exit 1; }
cleanup() {
    for p in "$WORK"/*.pid; do
        [ -f "$p" ] && kill "$(cat "$p")" 2>/dev/null
    done
    echo "work directory: $WORK"
}
bad() { echo "  FAILED: $*"; FAILED=$((FAILED + 1)); }
# check <what> <command...>: the command succeeds
check() {
    what=$1; shift
    CHECKS=$((CHECKS + 1))
    "$@" || { bad "$what (status $CODE)"; sed 's/^/    | /' "$WORK/out" | tail -20; }
}
status_is() { [ "$CODE" = "$1" ]; }
said() { grep -qF -- "$1" "$WORK/out"; }
not_said() { ! said "$1"; }
mode_is() { [ "$(ls -ld "$1" | cut -c1-10)" = "$2" ]; }

# installer <args>: sets CODE; what it printed is in $WORK/out
installer() {
    "$PHP" "$SITE/scripts/install.php" "$@" </dev/null >"$WORK/out" 2>&1
    CODE=$?
}

# The installer refuses a data folder under /tmp
PARENT=${TMPDIR:-$HOME}
case $PARENT in /tmp*|/private/tmp*|/var/tmp*) PARENT=$HOME ;; esac
[ "$(id -u)" != 0 ] || die "run it as an ordinary user"
for p in $PORT $POP3 $SMTP; do
    ! nc -z 127.0.0.1 "$p" 2>/dev/null || die "port $p is in use"
done
WORK=$(cd "$(mktemp -d "$PARENT/telaen-install.XXXXXX")" && pwd -P) || exit 1
trap cleanup EXIT
trap 'exit 130' INT TERM
: > "$WORK/out"

# A copy of the site, without any settings of this one
SITE=$WORK/telaen
WEB=$SITE/public_html
DATA=$WORK/data
mkdir -p "$SITE" "$WORK/tls" "$WORK/spool"
(cd "$ROOT" && tar -cf - --exclude='configv2.php*' --exclude='.configv2*' public_html include telaen scripts composer.json) \
    | (cd "$SITE" && tar -xf -) || die "cannot copy the site"
[ ! -e "$SITE/include/config/configv2.php" ] || die "the copy holds settings"
ln -s "$ROOT/vendor" "$SITE/vendor"

# what an earlier copy or an editor may have left in the web root
mkdir -p "$WEB/inc/config" "$WEB/inc/themes/mine"
echo '<?php // TLN-PLANTED' > "$WEB/inc/config/configv2.php~"
echo '<title>A theme in one piece</title>' > "$WEB/inc/themes/mine/login.tpl"

"$PHP" "$HERE/mailsim.php" "$POP3" "$SMTP" "$ROOT/tests/fixtures/mail" "$WORK/spool" 2>"$WORK/mailsim.log" &
echo $! > "$WORK/mailsim.pid"
i=0
until nc -z 127.0.0.1 "$POP3" 2>/dev/null; do
    i=$((i + 1)); [ $i -gt 50 ] && die "the mail server did not start"
    sleep 0.1
done

answers() {
    cat > "$WORK/answers.json" <<JSON
{"php_user": "$(id -un)", "data_folder": "$1", "mail_server": "127.0.0.1", "mail_protocol": "pop3",
 "mail_port": $POP3, "mail_login": "user", "smtp_server": "127.0.0.1:$SMTP", "test_connection": true,
 "move_old_files": true}
JSON
}

echo "--- before it is installed"
installer --check
check "--check passes without settings" status_is 1
check "the missing settings are not named" said 'include/config/configv2.php is missing'

echo "--- a data folder in the web root"
answers "$WEB/data"
installer --answers="$WORK/answers.json"
check "a data folder in the web root is accepted" status_is 1
check "the refusal does not say why" said 'inside the web root'
check "settings were written" test ! -e "$SITE/include/config/configv2.php"
check "the folder was made" test ! -e "$WEB/data"

echo "--- install"
answers "$DATA"
installer --answers="$WORK/answers.json"
check "the settings backup in the web root passes" status_is 1
check "the backup is not named" said 'public_html/inc/config/configv2.php~ holds settings'
check "the mail server was not tested" said 'the mail server answers'
check "the theme was not moved" test -f "$SITE/include/themes/mine/login.tpl"
check "the theme is still in the web root" test ! -e "$WEB/inc/themes/mine/login.tpl"
check "the settings are not mode 640" mode_is "$SITE/include/config/configv2.php" -rw-r-----
check "the data folder is not mode 700" mode_is "$DATA" drwx------
/bin/mv "$WEB/inc/config/configv2.php~" "$WORK/planted"
installer --check
check "the settings are read before the user of PHP is known" status_is 1
check "--php-user is not asked for" said '--php-user=USER'
installer --check --php-user="$(id -un)"
check "--check fails after the install" status_is 0

echo "--- a second run"
/bin/cp "$SITE/include/config/configv2.php" "$WORK/first.php"
answers "$WORK/other"
installer --answers="$WORK/answers.json"
check "a second run fails" status_is 0
check "the settings were rewritten" cmp -s "$WORK/first.php" "$SITE/include/config/configv2.php"
check "a second data folder was made" test ! -e "$WORK/other"

finish() {
    echo "--- install: $CHECKS checks, $FAILED failed"
    [ "$FAILED" -eq 0 ] && [ "$CHECKS" -gt 0 ] || exit 1
    exit "$1"
}
skip() { echo "--- SKIPPED the web server: $*"; finish 77; }

PATH=$PATH:/opt/local/sbin:/usr/local/sbin:/usr/sbin
HTTPD=${HTTPD:-$(command -v httpd || command -v apache2)}
[ -x "$HTTPD" ] || skip "Apache httpd is not installed"
for MODULES in /usr/libexec/apache2 /usr/lib/apache2/modules /opt/local/lib/apache2/modules /usr/lib64/httpd/modules; do
    [ -f "$MODULES/mod_proxy_fcgi.so" ] && break
done
[ -f "$MODULES/mod_proxy_fcgi.so" ] || skip "mod_proxy_fcgi is not installed"
PHP_FPM=${PHP_FPM:-$(command -v php-fpm82 || command -v php-fpm8.2 || command -v php-fpm)}
[ -x "$PHP_FPM" ] || skip "PHP-FPM is not installed"

echo "--- the configurations that it prints"
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=$HOST" -addext "subjectAltName=DNS:$HOST" \
    -keyout "$WORK/tls/privkey.pem" -out "$WORK/tls/fullchain.pem" 2>/dev/null || die "openssl failed"
mkdir -m 700 "$WORK/sessions"
"$PHP" "$SITE/scripts/install.php" --server=apache --host="$HOST" --socket="$WORK/fpm.sock" \
    --cert="$WORK/tls/fullchain.pem" --key="$WORK/tls/privkey.pem" >"$WORK/apache.conf" 2>"$WORK/out"
CODE=$?
check "--server=apache fails" status_is 0
"$PHP" "$SITE/scripts/install.php" --server=fpm --php-user="$(id -un)" --server-user="$(id -un)" \
    --socket="$WORK/fpm.sock" >"$WORK/printed-pool.conf" 2>"$WORK/out"
CODE=$?
check "--server=fpm fails" status_is 0
sed "s#<VirtualHost \*:443>#<VirtualHost 127.0.0.1:$PORT>#" "$WORK/apache.conf" > "$WORK/vhost.conf"
# PHP-FPM runs as you here, so it cannot change users
sed -e '/^user =/d' -e '/^group =/d' -e '/^listen\.owner =/d' -e '/^listen\.group =/d' \
    -e "s#/var/lib/telaen-sessions#$WORK/sessions#" "$WORK/printed-pool.conf" > "$WORK/pool.conf"
printf '[global]\nerror_log = %s\ndaemonize = no\ninclude = %s\n' "$WORK/fpm.log" "$WORK/pool.conf" > "$WORK/fpm.conf"

installer --check --php-user="$(id -un)" --php-fpm="$PHP_FPM" --fpm-config="$WORK/fpm.conf"
check "--check fails with PHP-FPM" status_is 0
check "the pool was not read" said 'pool [telaen]'
check "PHP-FPM or its pool is warned about" not_said 'warning:'

"$PHP_FPM" -y "$WORK/fpm.conf" -F >>"$WORK/fpm.out" 2>&1 &
echo $! > "$WORK/fpm.pid"
{
    echo "ServerRoot \"$WORK\""
    echo "ServerName $HOST"
    echo "Listen 127.0.0.1:$PORT"
    echo "PidFile \"$WORK/httpd.pid\""
    echo "ErrorLog \"$WORK/httpd-error.log\""
    echo "Mutex file:$WORK default"
    for m in mpm_prefork unixd authz_core log_config mime dir alias headers socache_shmcb ssl proxy proxy_fcgi; do
        [ ! -f "$MODULES/mod_$m.so" ] || echo "LoadModule ${m}_module $MODULES/mod_$m.so"
    done
    for f in /etc/apache2/mime.types /etc/mime.types /opt/local/etc/apache2/mime.types; do
        [ -f "$f" ] && { echo "TypesConfig $f"; break; }
    done
    printf '<Directory />\n    AllowOverride None\n    Require all denied\n</Directory>\n'
    echo "Include \"$WORK/vhost.conf\""
} > "$WORK/httpd.conf"
"$HTTPD" -f "$WORK/httpd.conf" -k start || die "httpd did not start"

# fetch <path> [curl args]: sets CODE to the HTTP status; the body is in $WORK/out
fetch() {
    path=$1; shift
    : > "$WORK/out"
    CODE=$(curl -s --max-time 60 --cacert "$WORK/tls/fullchain.pem" --resolve "$HOST:$PORT:127.0.0.1" \
        -c "$WORK/cookies.txt" -b "$WORK/cookies.txt" -o "$WORK/out" -w '%{http_code}' "$@" "$BASE$path")
}
i=0
until fetch /index.php; [ "$CODE" = 200 ]; do
    i=$((i + 1)); [ $i -gt 100 ] && break
    sleep 0.1
done

echo "--- the site"
check "no login page" status_is 200
check "not the login page" said 'name="f_pass"'
fetch /process.php -d f_email=bob@example.com -d f_pass=secret -d f_doing_login=1
check "no redirect after the login" status_is 302
fetch /messages.php
check "no message list" status_is 200
check "not logged in" said 'logout.php'
check "no data of the user in the data folder" test -d "$DATA/bob_127.0.0.1"
fetch /inc/config/configv2.php
check "the settings path is served" status_is 404

installer --check --php-user="$(id -un)" --php-fpm="$PHP_FPM" --fpm-config="$WORK/fpm.conf"
check "--check fails on the site in use" status_is 0

finish 0
