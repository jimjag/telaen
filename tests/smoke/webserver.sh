#!/bin/sh
# Run a real web server and PHP-FPM with the templates of scripts/webserver/,
# put a marked file at every private path and see that none comes back.
#   webserver.sh <apache|nginx|caddy>
# Apache runs on this machine (HTTPD and PHP_FPM can name the programs), nginx
# and Caddy in containers. TLN_WEB_PORT (18443) and the three ports after it are
# used. Exit status 77: skipped, because the server is not there.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
TEMPLATES=$ROOT/scripts/webserver
SERVER=${1:-}
case $SERVER in apache|nginx|caddy) ;; *) echo "usage: webserver.sh <apache|nginx|caddy>" >&2; exit 2 ;; esac
PORT=${TLN_WEB_PORT:-18443}; PLAIN=$((PORT + 1)); POP3=$((PORT + 2)); SMTP=$((PORT + 3))
PHP=${PHP:-php}
HOST=webmail.example.com
BASE=https://$HOST:$PORT
OPEN=http://127.0.0.1:$PLAIN
MARK=TLN-PRIVATE
ASSET_TYPES='css|js|png|svg|gif|jpe?g|webp|ico|woff2'
CHECKS=0; FAILED=0; WORK=; NAME=

skip() { echo "--- SKIPPED $SERVER: $*"; exit 77; }
die() { echo "webserver.sh: $*" >&2; exit 1; }

if [ "$SERVER" = apache ]; then
    PATH=$PATH:/opt/local/sbin:/usr/local/sbin:/usr/sbin
    [ "$(id -u)" != 0 ] || die "run it as an ordinary user"
    HTTPD=${HTTPD:-$(command -v httpd || command -v apache2)}
    [ -x "$HTTPD" ] || skip "Apache httpd is not installed"
    for MODULES in /usr/libexec/apache2 /usr/lib/apache2/modules /opt/local/lib/apache2/modules /usr/lib64/httpd/modules; do
        [ -f "$MODULES/mod_proxy_fcgi.so" ] && break
    done
    [ -f "$MODULES/mod_proxy_fcgi.so" ] || skip "mod_proxy_fcgi is not installed"
    PHP_FPM=${PHP_FPM:-$(command -v php-fpm82 || command -v php-fpm8.2 || command -v php-fpm)}
    [ -x "$PHP_FPM" ] || skip "PHP-FPM is not installed"
else
    # the images of this machine's own kind: PHP can crash when it is emulated
    unset DOCKER_DEFAULT_PLATFORM
    command -v docker >/dev/null || skip "Docker is not installed"
    docker info >/dev/null 2>&1 || skip "the Docker daemon is not running"
fi
for p in $PORT $PLAIN $POP3 $SMTP; do
    ! nc -z 127.0.0.1 "$p" 2>/dev/null || die "port $p is in use"
done

cleanup() {
    for p in "$WORK"/*.pid; do
        [ -f "$p" ] && kill "$(cat "$p")" 2>/dev/null
    done
    if [ -n "$NAME" ]; then
        docker logs "$NAME-web" >"$WORK/web.log" 2>&1
        docker logs "$NAME-php" >"$WORK/php.log" 2>&1
        docker rm -f "$NAME-web" "$NAME-php" >/dev/null 2>&1
        docker network rm "$NAME" >/dev/null 2>&1
        docker volume rm "$NAME" >/dev/null 2>&1
    fi
    echo "work directory: $WORK"
}
WORK=$(cd "$(mktemp -d "${TMPDIR:-/tmp}/telaen-web.XXXXXX")" && pwd -P) || exit 1
trap cleanup EXIT
trap 'exit 130' INT TERM

# A copy of the site, with private files where an upgrade or an editor may leave them
SITE=$WORK/telaen
WEB=$SITE/public_html
mkdir -p "$SITE" "$WORK/tls"
/bin/cp -R "$ROOT/public_html" "$ROOT/include" "$SITE/"

PLANTED='/inc/config/configv2.php
/inc/config/configv2.php~
/inc/config/configv2.php.bak
/inc/config/.configv2.php.swp
/inc/config/#configv2.php#
/inc/config/configv2-default.php
/inc/config/config.php.default
/inc/init.php
/inc/preinit.php
/inc/langs/en_US.php
/inc/langs/todo/sv_SE.php
/inc/news/news.system.php
/inc/news/news.system.php.default
/inc/themes/default/evil.php
/inc/vendor/evil.php
/inc/themes/default/login.tpl
/inc/themes/old/default/login.tpl
/inc/vendor/bootstrap/LICENSE
/inc/vendor/tinymce/license.md
/inc/vendor/tinymce/notices.txt
/inc/vendor/fonts/OFL.txt
/inc/vendor/VENDOR.md
/inc/themes/default/telaen.css.bak
/inc/.cvsignore
/docs/UPGRADE.txt
/docs/x.php
/extra/x.php
/extra/note.txt
/output/x.log
/patches/x.patch
/.git/config
/.htaccess
/.user.ini
/configv2.php.bak
/configv2.php~'

plant() {
    mkdir -p "$(dirname "$WEB$1")"
    case $1 in
        *.php) printf '<?php echo "%s %s";\n' "$MARK" "$1" ;;
        *) echo "$MARK $1" ;;
    esac > "$WEB$1"
}
while IFS= read -r p; do plant "$p"; done <<LIST
$PLANTED
LIST
echo "{\"$MARK\": \"composer.json\"}" > "$SITE/composer.json"

# one picture of each type that only a local theme would have
mkdir -p "$WEB/inc/themes/mine/images"
for t in gif jpg jpeg webp ico; do
    echo "a $t picture" > "$WEB/inc/themes/mine/images/a.$t"
done
# shows which PHP answers, and with which settings of the pool
cat > "$WEB/probe_fpm.php" <<'PROBE'
<?php
echo implode(' ', [PHP_SAPI, ini_get('upload_max_filesize'), ini_get('post_max_size'),
    ini_get('session.gc_probability'), ini_get('session.save_path')]);
PROBE

if [ "$SERVER" = apache ]; then
    DATA=$WORK/data; SESSIONS=$WORK/sessions
    mkdir -m 700 "$DATA" "$SESSIONS"
else
    DATA=/var/lib/telaen; SESSIONS=/var/lib/telaen-sessions
fi
cat > "$SITE/include/config/configv2.php" <<CONF
<?php
// $MARK settings
defined('I_AM_TELAEN') or die('Direct access not permitted');
\$config['display_all_errors'] = true;
\$config['temporary_directory'] = '$DATA/';
\$config['default_mail_server'] = '127.0.0.1';
\$config['default_protocol'] = 'pop3';
\$config['default_port'] = '$POP3';
\$config['default_security'] = '';
\$config['one_for_all_login_type'] = '%user%';
\$config['mailer_type'] = 'smtp';
\$config['smtp_server'] = '127.0.0.1:$SMTP';
CONF

if [ "$SERVER" != caddy ]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=$HOST" -addext "subjectAltName=DNS:$HOST" \
        -keyout "$WORK/tls/privkey.pem" -out "$WORK/tls/fullchain.pem" 2>/dev/null || die "openssl failed"
    /bin/cp "$WORK/tls/fullchain.pem" "$WORK/ca.pem"
fi

# fetch <base> <path> [curl args]: sets CODE; the answer is in $WORK/head and $WORK/body
fetch() {
    base=$1; path=$2; shift 2
    : > "$WORK/head"; : > "$WORK/body"
    CODE=$(curl -s -g --path-as-is --max-time 60 --cacert "$WORK/ca.pem" --resolve "$HOST:$PORT:127.0.0.1" \
        -D "$WORK/head" -o "$WORK/body" -w '%{http_code}' "$@" "$base$path")
}

# not a page: PHP of the open server runs as root, and would own what Telaen creates
wait_for() {
    i=0
    until fetch "$1" /inc/themes/default/telaen.css; [ "$CODE" != 000 ]; do
        i=$((i + 1))
        if [ $i -gt 100 ]; then
            [ -z "$NAME" ] || { docker logs "$NAME-web" 2>&1 | tail -20; docker logs "$NAME-php" 2>&1 | tail -20; }
            die "no server at $1"
        fi
        sleep 0.2
    done
}

bad() { echo "  FAILED: $*"; FAILED=$((FAILED + 1)); }

# check <what> <command...>: the command succeeds
check() {
    what=$1; shift
    CHECKS=$((CHECKS + 1))
    "$@" || bad "$what (status $CODE)"
}
status_is() { case " $1 " in *" $CODE "*) return 0 ;; *) return 1 ;; esac; }
body_has() { grep -qF -- "$1" "$WORK/body"; }
header_count() { [ "$(grep -ci "^$1:" "$WORK/head")" = "$2" ]; }

# refused <base> <path> <statuses>: what is behind the path does not come back
refused() {
    fetch "$1" "$(printf '%s' "$2" | sed 's/#/%23/g')" -L
    ! grep -q "$MARK" "$WORK/head" "$WORK/body" && status_is "$3"
}

start_apache() {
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
        # as the distributions have it
        printf '<Directory />\n    AllowOverride None\n    Require all denied\n</Directory>\n'
        echo "Include \"$WORK/vhost.conf\""
    } > "$WORK/httpd.conf"
    "$HTTPD" -f "$WORK/httpd.conf" -t || die "httpd refuses the configuration"
    # not -DFOREGROUND: httpd then signals this script as well when it stops
    "$HTTPD" -f "$WORK/httpd.conf" -k start || die "httpd did not start"
    wait_for "$BASE"
}

if [ "$SERVER" = apache ]; then
    ln -s "$ROOT/vendor" "$ROOT/telaen" "$SITE/"
    sed -e "s#/srv/telaen#$SITE#g" -e "s#/path/#$WORK/tls/#g" -e "s#/run/php/telaen.sock#$WORK/fpm.sock#g" \
        -e "s#<VirtualHost \*:443>#<VirtualHost 127.0.0.1:$PORT>#" "$TEMPLATES/apache.conf" > "$WORK/vhost.conf"
    # PHP-FPM runs as you here, so it cannot change users
    sed -e '/^user =/d' -e '/^group =/d' -e '/^listen\.owner =/d' -e '/^listen\.group =/d' \
        -e "s#/run/php/telaen.sock#$WORK/fpm.sock#" -e "s#/var/lib/telaen-sessions#$SESSIONS#" \
        "$TEMPLATES/fpm-pool.conf" > "$WORK/pool.conf"
    printf '[global]\nerror_log = %s\ndaemonize = no\ninclude = %s\n' "$WORK/fpm.log" "$WORK/pool.conf" > "$WORK/fpm.conf"
    "$PHP_FPM" -y "$WORK/fpm.conf" -F >>"$WORK/fpm.out" 2>&1 &
    echo $! > "$WORK/fpm.pid"
    "$PHP" "$HERE/mailsim.php" "$POP3" "$SMTP" "$ROOT/tests/fixtures/mail" "$WORK" 2>"$WORK/mailsim.log" &
    echo $! > "$WORK/mailsim.pid"
    # the server that blocks nothing, for proving the checks
    "$PHP" -S "127.0.0.1:$PLAIN" -t "$WEB" >"$WORK/open.log" 2>&1 &
    echo $! > "$WORK/open.pid"
    start_apache
else
    NAME=telaen-web-$$
    mkdir -p "$WORK/fpm" "$SITE/vendor" "$SITE/telaen"
    chmod -R a+rX "$SITE"
    /bin/cp "$TEMPLATES/fpm-pool.conf" "$WORK/fpm/pool.conf"
    NGINX_UID=
    if [ "$SERVER" = nginx ]; then
        IMAGE=nginx:stable
        NGINX_UID=$(docker run --rm "$IMAGE" id -u nginx) || die "cannot run $IMAGE"
        # the official image runs nginx as nginx, not as www-data
        sed 's/^\(listen\.[a-z]*\) = www-data$/\1 = nginx/' "$TEMPLATES/fpm-pool.conf" > "$WORK/fpm/pool.conf"
    else
        IMAGE=caddy:2
    fi
    printf '[global]\nerror_log = /proc/self/fd/2\ndaemonize = no\ninclude = /etc/telaen/pool.conf\n' > "$WORK/fpm/fpm.conf"
    cat > "$WORK/fpm/start.sh" <<START
set -e
useradd -r -M telaen
[ -z "$NGINX_UID" ] || useradd -r -M -o -u "$NGINX_UID" nginx
mkdir -p /var/lib /tmp/spool
mkdir -m 700 $DATA $SESSIONS
chown telaen:telaen $DATA $SESSIONS
php /smoke/mailsim.php $POP3 $SMTP /mail /tmp/spool &
php -S 0.0.0.0:8000 -t /srv/telaen/public_html >/tmp/open.log 2>&1 &
exec php-fpm -F -y /etc/telaen/fpm.conf
START
    docker network create "$NAME" >/dev/null && docker volume create "$NAME" >/dev/null || die "docker failed"
    docker run -d --name "$NAME-php" --network "$NAME" -p "127.0.0.1:$PLAIN:8000" \
        -v "$SITE:/srv/telaen:ro" -v "$ROOT/vendor:/srv/telaen/vendor:ro" -v "$ROOT/telaen:/srv/telaen/telaen:ro" \
        -v "$NAME:/run/php" -v "$WORK/fpm:/etc/telaen:ro" -v "$HERE:/smoke:ro" -v "$ROOT/tests/fixtures/mail:/mail:ro" \
        php:8.2-fpm sh /etc/telaen/start.sh >/dev/null || die "cannot start PHP-FPM"
    # the shipped file is used as it is
    if [ "$SERVER" = nginx ]; then
        docker run -d --name "$NAME-web" --network "$NAME" -p "127.0.0.1:$PORT:443" \
            -v "$SITE:/srv/telaen:ro" -v "$NAME:/run/php" -v "$WORK/tls:/path:ro" \
            -v "$TEMPLATES/nginx.conf:/etc/nginx/conf.d/default.conf:ro" "$IMAGE" >/dev/null || die "cannot start nginx"
        docker exec "$NAME-web" nginx -v
        docker exec "$NAME-web" nginx -t || die "nginx refuses the configuration"
    else
        # Caddy signs the certificate itself, since nothing can reach the host name
        printf '{\n\tlocal_certs\n\tskip_install_trust\n}\nimport /etc/telaen.caddy\n' > "$WORK/Caddyfile"
        docker run -d --name "$NAME-web" --network "$NAME" -p "127.0.0.1:$PORT:443" \
            -v "$SITE:/srv/telaen:ro" -v "$NAME:/run/php" -v "$WORK/Caddyfile:/etc/caddy/Caddyfile:ro" \
            -v "$TEMPLATES/Caddyfile:/etc/telaen.caddy:ro" "$IMAGE" >/dev/null || die "cannot start Caddy"
        docker exec "$NAME-web" caddy version
        i=0
        until docker cp "$NAME-web:/data/caddy/pki/authorities/local/root.crt" "$WORK/ca.pem" >/dev/null 2>&1; do
            i=$((i + 1)); [ $i -gt 50 ] && { docker logs "$NAME-web" 2>&1 | tail -20; die "Caddy made no certificate"; }
            sleep 0.2
        done
    fi
    wait_for "$OPEN"
    wait_for "$BASE"
    # the socket may come after the web server
    i=0
    until fetch "$BASE" /index.php; [ "$CODE" = 200 ] || [ $i -gt 50 ]; do i=$((i + 1)); sleep 0.2; done
fi

echo "--- a server that blocks nothing: every private path must be caught"
count=0
while IFS= read -r p; do
    count=$((count + 1)); CHECKS=$((CHECKS + 1))
    if refused "$OPEN" "$p" "403 404"; then
        bad "the check passes although nothing is blocked: $p"
    elif ! body_has "$MARK $p"; then
        bad "the open server did not return the marker of $p (status $CODE)"
    fi
done <<LIST
$PLANTED
LIST
echo "$count marked files, each served by the open server"

echo "--- private paths"
while IFS= read -r p; do
    check "served: $p" refused "$BASE" "$p" "403 404"
done <<LIST
$PLANTED
LIST

echo "--- other spellings of private paths"
VARIANTS='//inc/config/configv2.php
/inc//config/configv2.php
/./inc/config/configv2.php
/inc/themes/../config/configv2.php
/inc/themes/default/%2e%2e/%2e%2e/config/configv2.php
/inc/themes/default/..%2f..%2fconfig%2fconfigv2.php
/inc/themes/default/..\..\config\configv2.php
/inc/config%2fconfigv2.php
/%69nc/config/configv2.php
/inc/config/configv2%2ephp
/inc/config/configv2.php?x=.css
/inc/config/configv2.php%3f.css
/inc/config/configv2.php/x.css
/inc/config/configv2.php%00.css
/inc/config/configv2.php%0a
/inc/config/configv2.php.
/INC/config/configv2.php
/inc/themes/default/LOGIN.TPL
/inc/themes/default/login.tpl/x.png
/inc/themes/default/login.tpl%23.png
/inc/themes/default/evil.php/x.css
/inc/themes/default/evil.php%2fx.css
/inc/themes/default/
/inc/themes/
/inc/
/index.php/../inc/config/configv2.php
/index.php/x
/index.php/x.css
/index.php%0a
/Index.php
/inc/themes/default/../../../include/config/configv2.php
/%2e%2e/include/config/configv2.php
/inc/themes/%2e%2e/%2e%2e/%2e%2e/composer.json
/include/config/configv2.php
/composer.json'
while IFS= read -r p; do
    check "served or not refused: $p" refused "$BASE" "$p" "400 403 404"
done <<LIST
$VARIANTS
LIST

echo "--- pages and assets"
for p in / /index.php; do
    fetch "$BASE" "$p"
    check "no login page at $p" status_is 200
    check "not the login page at $p" body_has 'name="f_pass"'
    check "not one page policy at $p" header_count content-security-policy 1
done
for p in /nothere.php /nothere /inc/themes/default/nothere.css /inc/vendor/nothere.js; do
    fetch "$BASE" "$p"
    check "$p is not 404" status_is 404
done
assets=0
for f in $(cd "$WEB" && find inc/themes inc/vendor -type f | grep -E "\.($ASSET_TYPES)\$"); do
    assets=$((assets + 1))
    fetch "$BASE" "/$f"
    check "not served: $f" status_is 200
    check "not the file: $f" cmp -s "$WORK/body" "$WEB/$f"
    check "no single nosniff: $f" header_count x-content-type-options 1
done
echo "$assets assets"
check "no asset was found" test "$assets" -gt 20

echo "--- PHP-FPM and the pool"
fetch "$BASE" /probe_fpm.php
check "not PHP-FPM with the pool's settings: $(cat "$WORK/body")" \
    test "$(cat "$WORK/body")" = "fpm-fcgi 20M 25M 1 $SESSIONS"

echo "--- login over TLS"
JAR=$WORK/cookies.txt
fetch "$BASE" /process.php -c "$JAR" -b "$JAR" -d f_email=bob@example.com -d f_pass=secret -d f_doing_login=1
check "no redirect after login" status_is "302"
cookie=$(grep -i '^set-cookie: telaen=' "$WORK/head" | head -1)
check "no secure cookie: $cookie" sh -c 'printf "%s" "$1" | grep -qi "; *secure"' - "$cookie"
check "no HttpOnly cookie: $cookie" sh -c 'printf "%s" "$1" | grep -qi "; *httponly"' - "$cookie"
fetch "$BASE" /messages.php -c "$JAR" -b "$JAR"
check "no message list" status_is 200
check "not logged in" body_has 'logout.php'
if [ -z "$NAME" ]; then ls "$SESSIONS" > "$WORK/sessions.txt"; else docker exec "$NAME-php" ls "$SESSIONS" > "$WORK/sessions.txt"; fi
check "no session file in the pool's folder" grep -q '^sess_' "$WORK/sessions.txt"

echo "--- sizes"
# over the defaults of nginx (1M) and of PHP (2M)
head -c 3145728 /dev/zero > "$WORK/big.bin"
fetch "$BASE" /upload.php -b "$JAR" -F "userfile=@$WORK/big.bin"
check "a 3 MB upload failed" status_is 200
check "a 3 MB upload is not listed: $(head -c 200 "$WORK/body")" body_has '"name":"big.bin"'
# post_max_size and one byte more
head -c 26214400 /dev/zero > "$WORK/limit.bin"
fetch "$BASE" /index.php -H 'Content-Type: application/octet-stream' --data-binary "@$WORK/limit.bin"
check "a body of post_max_size is refused" status_is 200
printf x >> "$WORK/limit.bin"
fetch "$BASE" /index.php -H 'Content-Type: application/octet-stream' --data-binary "@$WORK/limit.bin"
check "a body over post_max_size is not refused" status_is 413

if [ "$SERVER" = apache ]; then
    echo "--- the second barrier: without the RedirectMatch line"
    kill "$(cat "$WORK/httpd.pid")"
    i=0
    while nc -z 127.0.0.1 "$PORT" 2>/dev/null; do i=$((i + 1)); [ $i -gt 50 ] && die "httpd did not stop"; sleep 0.1; done
    sed '/^ *RedirectMatch /d' "$WORK/vhost.conf" > "$WORK/vhost.bare"
    /bin/mv "$WORK/vhost.bare" "$WORK/vhost.conf"
    start_apache
    # proves that the line is gone
    fetch "$BASE" /docs/UPGRADE.txt
    check "the RedirectMatch line still applies" body_has "$MARK /docs/UPGRADE.txt"
    while IFS= read -r p; do
        case $p in
            /inc/*) check "served without RedirectMatch: $p" refused "$BASE" "$p" "403 404" ;;
        esac
    done <<LIST
$PLANTED
/inc/themes/default/evil.php/x.css
/inc/themes/default/login.tpl/x.png
/inc/config/configv2.php/x.css
/inc/themes/default/LOGIN.TPL
/INC/config/configv2.php
LIST
    fetch "$BASE" /inc/themes/default/telaen.css
    check "the style sheet is not served without RedirectMatch" status_is 200
fi

echo "--- $SERVER: $CHECKS checks, $FAILED failed"
[ "$FAILED" -eq 0 ] && [ "$CHECKS" -gt 0 ]
