#!/bin/sh
# Run a private Dovecot as the current user. Mailbox "bob" is filled from a
# directory of .eml files; any other user name works too and starts empty.
# The password is "secret".
#   dovecot.sh start <workdir> <port> <fixture-dir>    dovecot.sh stop <workdir>
# IMAPS is on port + 1, POP3 on + 2, POP3S on + 3. Keep <workdir> short: socket paths have a limit.
set -eu
PATH=$PATH:/opt/local/sbin:/usr/sbin:/usr/local/sbin
CMD=$1; D=$2/dv
if [ "$CMD" = stop ]; then
    [ -f "$D/dovecot.conf" ] && dovecot -c "$D/dovecot.conf" stop 2>/dev/null || true
    exit 0
fi
PORT=$3; FIXTURES=$4
mkdir -p "$D/mail/bob/cur" "$D/mail/bob/new" "$D/mail/bob/tmp" "$D/mail/bob/.Archive/cur" "$D/mail/bob/.Archive/new" "$D/mail/bob/.Archive/tmp"
n=0
for f in "$FIXTURES"/*.eml; do
    n=$((n + 1))
    # cur/ without flags: seen by the server, not read by the user
    cat "$f" > "$D/mail/bob/cur/$((1583000000 + n)).M$n.test:2,"
done
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost \
    -addext subjectAltName=DNS:localhost,IP:127.0.0.1 -keyout "$D/key.pem" -out "$D/cert.pem" 2>/dev/null
U=$(id -un); G=$(id -gn)
cat > "$D/dovecot.conf" <<CONF
protocols = imap pop3
listen = 127.0.0.1
base_dir = $D/run
state_dir = $D/state
log_path = $D/log
ssl = yes
ssl_cert = <$D/cert.pem
ssl_key = <$D/key.pem
disable_plaintext_auth = no
auth_mechanisms = plain login
default_vsz_limit = 0
default_internal_user = $U
default_internal_group = $G
default_login_user = $U
first_valid_uid = 1
mail_location = maildir:$D/mail/%u
passdb {
  driver = static
  args = password=secret
}
userdb {
  driver = static
  args = uid=$(id -u) gid=$(id -g) home=$D
}
namespace inbox {
  inbox = yes
  separator = .
  mailbox Bin {
    special_use = \\Trash
  }
}
service imap-login {
  chroot =
  vsz_limit = 0
  inet_listener imap {
    port = $PORT
  }
  inet_listener imaps {
    port = $((PORT + 1))
    ssl = yes
  }
}
service pop3-login {
  chroot =
  vsz_limit = 0
  inet_listener pop3 {
    port = $((PORT + 2))
  }
  inet_listener pop3s {
    port = $((PORT + 3))
    ssl = yes
  }
}
service anvil {
  chroot =
}
CONF
dovecot -c "$D/dovecot.conf" >/dev/null 2>&1 </dev/null
i=0
until nc -z 127.0.0.1 "$PORT" 2>/dev/null; do
    i=$((i + 1)); [ $i -gt 50 ] && { cat "$D/log" >&2; exit 1; }
    sleep 0.1
done
