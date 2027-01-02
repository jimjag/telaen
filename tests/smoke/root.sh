#!/bin/sh
# What scripts/install.php does as root, tried on a copy of the tree in a
# throwaway container with PHP-FPM.
#   root.sh
# Exit status 77: skipped, because Docker or the image is not there. The image
# (TLN_IMAGE, php:8.2-fpm) is not pulled.
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)

if [ "${1:-}" != inside ]; then
    IMAGE=${TLN_IMAGE:-php:8.2-fpm}
    skip() {
        echo "*** SKIPPED: nothing was tried as root, because $* ***" >&2
        exit 77
    }
    # the image of this machine's own kind: PHP-FPM crashes when it is emulated
    unset DOCKER_DEFAULT_PLATFORM
    command -v docker >/dev/null || skip "Docker is not installed"
    docker info >/dev/null 2>&1 || skip "the Docker daemon is not running"
    server=$(docker version --format '{{.Server.Arch}}')
    [ "$(docker image inspect "$IMAGE" --format '{{.Architecture}}' 2>/dev/null)" = "$server" ] \
        || skip "there is no $IMAGE image for $server here"

    WORK=$(cd "$(mktemp -d "${TMPDIR:-/tmp}/telaen-root.XXXXXX")" && pwd -P) || exit 1
    NAME=telaen-root-$$
    trap 'docker rm -f "$NAME" >/dev/null 2>&1; echo "work directory: $WORK"' EXIT
    trap 'exit 130' INT TERM
    mkdir "$WORK/src"
    (cd "$ROOT" && tar -chf - --exclude='configv2.php*' --exclude='.configv2*' \
        public_html include telaen scripts vendor composer.json tests/smoke/root.sh) \
        | (cd "$WORK/src" && tar -xf -) || { echo "cannot copy the tree" >&2; exit 1; }
    docker run --rm --name "$NAME" -v "$WORK/src:/src:ro" "$IMAGE" sh /src/tests/smoke/root.sh inside
    exit $?
fi

# In the container. Nothing outside it is touched.
[ "$(id -u)" = 0 ] && [ -e /.dockerenv ] || { echo "root.sh: 'inside' is for the container" >&2; exit 2; }
CHECKS=0; FAILED=0; CODE=; N=0
SITE=/srv/telaen
CONF=$SITE/include/config/configv2.php
I="php $SITE/scripts/install.php"

run() { "$@" >/tmp/out 2>&1; CODE=$?; }
# check <what> <command...>: the command succeeds
check() {
    what=$1; shift
    CHECKS=$((CHECKS + 1))
    "$@" || { echo "  FAILED: $what (status $CODE)"; sed 's/^/    | /' /tmp/out | tail -20; FAILED=$((FAILED + 1)); }
}
status_is() { [ "$CODE" = "$1" ]; }
said() { grep -qF -- "$1" /tmp/out; }
not_said() { ! said "$1"; }
not_run() { [ ! -e /tmp/ran ]; }
owned() { [ "$(stat -c '%U:%G %a' "$1")" = "$2" ]; }
aside() { N=$((N + 1)); [ ! -e "$1" ] && [ ! -L "$1" ] || /bin/mv "$1" "/tmp/aside.$N"; }

# fresh [owner]: a new copy of the tree, and no data folder
fresh() {
    aside "$SITE"; aside /var/lib/telaen; aside /tmp/ran
    mkdir -p "$SITE"
    (cd /src && tar -cf - public_html include telaen scripts vendor composer.json) | (cd "$SITE" && tar -xf -)
    chown -R "${1:-root:root}" "$SITE"
    chmod -R u+rwX,go+rX,go-w "$SITE"
}
data() { mkdir -p /var/lib/telaen; chown "$1" /var/lib/telaen; chmod 700 /var/lib/telaen; }
# settings <owner> <mode>: a settings file that says when it is run
settings() {
    printf '<?php\n$config["temporary_directory"] = "/var/lib/telaen/";\nfile_put_contents("/tmp/ran", "x");\n' > "$CONF"
    chown "$1" "$CONF"; chmod "$2" "$CONF"; aside /tmp/ran
}
answers() { echo "{$1, \"mail_server\": \"127.0.0.1\", \"mail_protocol\": \"pop3\"}" > /root/answers.json; }

# paste: run every command that the last run printed, as someone would
paste() {
    sed -n '/^To finish, run:/,/^[^ ]/s/^  //p' /tmp/out > /tmp/commands
    sh /tmp/commands >/tmp/pasted 2>&1 || { echo "  FAILED: a printed command fails"; cat /tmp/commands /tmp/pasted; FAILED=$((FAILED + 1)); }
}
# paste_until_content <command...>: run it and paste what it prints, three times at most
paste_until_content() {
    for round in 1 2 3; do
        run "$@"
        [ "$CODE" != 0 ] || return 0
        paste
    done
    run "$@"
}
as_php() { su -s /bin/sh www-data -c "$1"; }
# acl <path>...: let www-data write, as setfacl -R -m u:www-data:rwX does; the image has no setfacl
acl() {
    find "$@" -exec perl -e '
        my ($uid, $call) = (33, { aarch64 => 5, x86_64 => 188 }->{shift @ARGV});
        for my $path (@ARGV) {
            my $full = -d $path ? 7 : 6;
            my $acl = pack("V", 2);
            $acl .= pack("vvV", @$_) for [1, $full, 0xffffffff], [2, $full, $uid], [4, $full & 5, 0xffffffff],
                [16, $full, 0xffffffff], [32, $full & 5, 0xffffffff];
            my $name = "system.posix_acl_access";
            syscall($call, $path, $name, $acl, length $acl, 0) == 0 or die "$path: $!\n";
        }' "$(uname -m)" {} +
}
no_command_on() { ! sed -n '/^To finish, run:/,$p' /tmp/out | grep -qE -- "(chmod|chown|chgrp).* $1( |\$)"; }
# PHP can read all that it runs, and change none of the tree
php_reads_all() { [ -z "$(as_php "find $SITE/public_html $SITE/include $SITE/telaen $SITE/vendor \( -type d ! -executable -o -type f ! -readable \)" | head -3)" ]; }
php_writes_nothing() { [ -z "$(as_php "find $SITE -writable ! -type l" | head -3)" ]; }
login_page() { as_php "cd $SITE/public_html && php index.php" 2>/dev/null | grep -q 'name="f_pass"'; }

useradd -m deploy && useradd -m webby && useradd -r -d /nonexistent -s /usr/sbin/nologin telaen || exit 1
# there is no sudo here, and whoever pastes is root
printf '#!/bin/sh\nexec "$@"\n' > /usr/local/bin/sudo; chmod 755 /usr/local/bin/sudo
# as Debian has it: the pool that comes with PHP listens on a socket
mkdir -p /run/php
printf '\n[www]\nlisten = /run/php/php-fpm.sock\n' >> /usr/local/etc/php-fpm.d/zz-docker.conf

echo "--- install"
fresh
answers '"php_user": "www-data"'
run $I --answers=/root/answers.json
check "the install fails" status_is 0
check "the settings are not root's, for PHP to read" owned "$CONF" "root:www-data 640"
check "the data folder is not PHP's" owned /var/lib/telaen "www-data:www-data 700"
run $I --check --php-user=www-data
check "--check fails after the install" status_is 0
check "a good site is warned about" not_said 'warning:'
run $I --check
check "--check passes without knowing who PHP is" status_is 1
check "--php-user is not asked for" said '--php-user=USER'

echo "--- settings that others could have changed are not run"
for case in "www-data:www-data 640" "root:www-data 660" "root:root 660" "root:root 646" "deploy:deploy 640"; do
    fresh; data www-data; settings $case
    run $I --check --php-user=www-data
    check "settings of $case are run" not_run
    check "settings of $case pass" status_is 1
    check "settings of $case are not named" said 'was not read'
done
fresh; data www-data; settings root:www-data 640
run $I --check --php-user=www-data
check "good settings are not run" test -e /tmp/ran
check "good settings fail" status_is 0

echo "--- PHP that can write the settings"
fresh; data www-data; settings root:www-data 660
run $I --check --php-user=www-data
check "it is not a problem" said "problem: PHP, as www-data, can change $CONF"
fresh; data www-data; settings root:root 640
acl "$CONF"
check "the ACL lets no one write" as_php "test -w $CONF"
run $I --check --php-user=www-data
check "settings that an ACL opens are run" not_run

echo "--- sudo"
fresh deploy:deploy; data www-data; settings deploy:www-data 640
run env SUDO_UID="$(id -u deploy)" SUDO_USER=deploy $I --check --php-user=www-data
check "the files of the one who typed sudo are refused" test -e /tmp/ran
aside /tmp/ran
run $I --check --php-user=www-data
check "the files of a third user are run" not_run
check "no command puts it right" said "chown root $SITE/include"
fresh; data www-data; settings www-data:www-data 640
run env SUDO_UID="$(id -u www-data)" SUDO_USER=www-data $I --check --php-user=www-data
check "PHP's own files are trusted because it typed sudo" not_run

# without root, the variable that sudo sets says nothing
fresh deploy:deploy; data www-data; settings www-data:www-data 644
run su deploy -c "SUDO_UID=$(id -u www-data) $I --check --php-user=telaen"
check "SUDO_UID is believed without root" not_run

echo "--- the news, which the defaults run"
NEWS=$SITE/include/news/news.system.php
evil() { echo '<?php file_put_contents("/tmp/ran", "x");' > "$1"; }
fresh; data www-data; settings root:www-data 640
evil "$NEWS"; chown www-data "$NEWS"
run $I --check --php-user=www-data
check "news of the web user are run" not_run
fresh; data www-data; settings root:www-data 640; aside "$NEWS"
chown www-data "$SITE/include/news"
run $I --check --php-user=www-data
check "a folder where the web user can put news passes" status_is 1
check "it is not named" said "others can change $SITE/include/news"
answers '"php_user": "www-data"'
aside "$CONF"
run $I --answers=/root/answers.json
check "the install goes on beside it" test ! -e "$CONF"

echo "--- a linked public_html"
fresh; data www-data; settings root:www-data 640
mkdir -p /var/www/site/include/news
/bin/mv "$SITE/public_html" /var/www/site/public_html
ln -s /var/www/site/public_html "$SITE/public_html"
evil /var/www/site/include/news/news.system.php
chown -R www-data /var/www/site/include /var/www/site
run $I --check --php-user=www-data
check "news beside the link's target are run" not_run
check "a linked public_html passes" status_is 1
check "the link is not named" said 'public_html is a link'

echo "--- broken sites"
fresh; data www-data; settings root:www-data 640
echo 'die("stop");' >> "$CONF"
run $I --check --php-user=www-data
check "settings that exit pass" status_is 1
fresh; data root:root; settings root:www-data 640
run $I --check --php-user=www-data
check "a data folder PHP cannot write passes" status_is 1
check "it is not said" said 'PHP cannot write to temporary_directory'

echo "--- code that PHP owns"
fresh; data www-data; settings root:www-data 640
chown -R www-data "$SITE/public_html" "$SITE/vendor"
run $I --check --php-user=www-data
check "a web root of PHP's is not warned about" said "warning: PHP, as www-data, can change $SITE/public_html"
check "a vendor folder of PHP's is not warned about" said "warning: PHP, as www-data, can change $SITE/vendor"

echo "--- Composer is not run as root"
fresh; /bin/mv "$SITE/vendor/autoload.php" /tmp/autoload.php
printf '#!/bin/sh\ntouch /tmp/ran\n' > /usr/local/bin/composer; chmod 755 /usr/local/bin/composer
answers '"php_user": "www-data", "run_composer": true'
run $I --answers=/root/answers.json
check "Composer is run" not_run
aside /usr/local/bin/composer

echo "--- nothing is moved out of a folder of the web user"
fresh; mkdir -p "$SITE/public_html/inc/config"
echo '<?php' > "$SITE/public_html/inc/config/configv2.php"
chown -R www-data "$SITE/public_html/inc"
answers '"php_user": "www-data", "move_old_files": true'
run $I --answers=/root/answers.json
check "the settings are moved" test -e "$SITE/public_html/inc/config/configv2.php"

echo "--- typed answers, beside a pool of another name"
fresh
printf 'telaen\n/var/lib/telaen\none\n127.0.0.1\npop3\n\n\n\nno\nmail\n\n\nnginx\nmail.example.org\n\n\n' > /root/typed
$I < /root/typed > /tmp/out 2>&1; CODE=$?
check "the typed install fails" status_is 0
check "the closing check undoes the setup" not_said 'chown www-data'
check "the closing check gives the settings away" not_said 'chgrp www-data'
check "the data folder is not the typed user's" owned /var/lib/telaen "telaen:telaen 700"

echo "--- the printed pool, beside the one of PHP"
fresh
answers '"php_user": "telaen", "web_server": "nginx", "host_name": "mail.example.org"'
run $I --answers=/root/answers.json
check "the install fails" status_is 0
sed -n '/^----- PHP-FPM pool/,/^-----$/p' /tmp/out | sed '1d;$d' > /usr/local/etc/php-fpm.d/telaen.conf
check "no pool was printed" grep -q '^\[telaen\]' /usr/local/etc/php-fpm.d/telaen.conf
mkdir -p -m 700 /var/lib/telaen-sessions; chown telaen /var/lib/telaen-sessions
# timeout ends it with 124; a pool that cannot start ends it before that
run timeout 5 php-fpm -F
check "PHP-FPM does not start with the printed pool" status_is 124
check "PHP-FPM is not ready" said 'ready to handle connections'

echo "--- as root, the user of PHP is not guessed"
fresh
aside /usr/local/etc/php-fpm.d/telaen.conf
answers '"title": "x"'
run $I --answers=/root/answers.json
check "a user is guessed" said 'php_user is missing'
check "settings are written" test ! -e "$CONF"

echo "--- pasted: a tree unpacked with umask 077"
fresh; data www-data; settings root:www-data 640
chmod -R go= "$SITE"
check "the tree is not closed to PHP to begin with" sh -c '! su -s /bin/sh www-data -c "cat '"$SITE"'/include/preinit.php" >/dev/null 2>&1'
paste_until_content $I --check --php-user=www-data
check "--check is not content" status_is 0
check "PHP cannot read all of it" php_reads_all
check "PHP can change some of it" php_writes_nothing
check "there is no login page" login_page

echo "--- pasted: a tree of deploy, made with umask 007"
fresh deploy:deploy; data www-data; settings deploy:deploy 660
chmod -R u+rwX,g+rwX,o= "$SITE"
paste_until_content $I --check --php-user=www-data
check "--check is not content" status_is 0
check "PHP cannot read all of it" php_reads_all
check "PHP can change some of it" php_writes_nothing
check "there is no login page" login_page

echo "--- pasted: folders that a group may write, checked by deploy"
fresh deploy:deploy; data www-data; settings deploy:www-data 640
chmod 770 "$SITE/vendor" "$SITE/public_html"
paste_until_content su deploy -c "$I --check --php-user=www-data"
check "--check is not content" status_is 0
check "PHP cannot read all of it" php_reads_all
check "PHP can change some of it" php_writes_nothing

echo "--- pasted: a tree in a home, and root without sudo"
aside /home/deploy/telaen
fresh deploy:deploy; data www-data; settings deploy:www-data 640
/bin/cp -a "$SITE" /home/deploy/telaen
run php /home/deploy/telaen/scripts/install.php --check --php-user=www-data
check "the owner is not suggested" said 'sudo -u deploy php /home/deploy/telaen/scripts/install.php'
check "there is a command on the home folder" no_command_on /home/deploy
paste
check "the home folder is no longer deploy's" test "$(stat -c %U /home/deploy)" = deploy
echo "--- pasted: a tree in the home of PHP's own user, and deploy types sudo"
aside /home/webby/telaen
/bin/cp -a "$SITE" /home/webby/telaen; chown -R webby:webby /home/webby/telaen
run env SUDO_UID="$(id -u deploy)" SUDO_USER=deploy php /home/webby/telaen/scripts/install.php --check --php-user=webby
check "webby is not suggested" said 'sudo -u webby php'
check "there is a command on the home folder" no_command_on /home/webby
paste
check "the home folder is no longer webby's" test "$(stat -c %U /home/webby)" = webby

echo "--- pasted: a file in /tmp"
fresh; data www-data; settings root:www-data 640
/bin/cp /usr/local/etc/php-fpm.conf /tmp/fpm.conf
run $I --check --php-user=www-data --fpm-config=/tmp/fpm.conf
check "it is used" said 'was not used'
check "there is a command on /tmp" no_command_on /tmp
paste
check "/tmp is changed" owned /tmp "root:root 1777"

echo "--- PHP's user types sudo"
fresh deploy:deploy; data deploy; settings deploy:deploy 640
run env SUDO_UID="$(id -u deploy)" SUDO_USER=deploy $I --check --php-user=deploy
check "the way out is not given" said 'run this without sudo'
check "there is a chown" not_said 'chown '
aside /tmp/ran
run su deploy -c "$I --check --php-user=deploy"
check "without sudo it does not pass" status_is 0

echo "--- pasted: an ACL that lets PHP write the code"
fresh; data www-data; settings root:www-data 640
acl "$SITE/vendor" "$SITE/public_html"
check "the ACL lets no one write" as_php "test -w $SITE/vendor/autoload.php"
run $I --check --php-user=www-data
check "the ACL on vendor is not warned about" said "warning: $SITE/vendor"
paste_until_content $I --check --php-user=www-data
check "PHP can still change the code" php_writes_nothing
check "--check is not content" status_is 0

echo "--- root: $CHECKS checks, $FAILED failed"
[ "$FAILED" -eq 0 ] && [ "$CHECKS" -gt 0 ]
