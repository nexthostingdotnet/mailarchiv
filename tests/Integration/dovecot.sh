#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Wegwerf-Dovecot für mailarchiv-Integrationstests: nur 127.0.0.1, Ports 8130 (STARTTLS) und 8131 (IMAPS),
# erfundene Testpostfächer. start | stop | mails
set -euo pipefail
D=/srv/nc-dev/ma-dovecot
KONF=$D/dovecot.conf
case "${1:-start}" in
start)
	install -d -m 700 "$D"
	install -d -m 755 "$D/run" "$D/state"
	install -d -o mail -g mail -m 700 "$D/mail"
	if [ ! -f "$D/ca.crt" ]; then
		openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=mailarchiv Test-CA" -keyout "$D/ca.key" -out "$D/ca.crt" 2>/dev/null
		openssl req -newkey rsa:2048 -nodes -subj "/CN=localhost" -keyout "$D/server.key" -out "$D/server.csr" 2>/dev/null
		printf 'subjectAltName=DNS:localhost,IP:127.0.0.1\nbasicConstraints=CA:FALSE\nextendedKeyUsage=serverAuth\n' > "$D/ext.cnf"
		openssl x509 -req -in "$D/server.csr" -CA "$D/ca.crt" -CAkey "$D/ca.key" -CAcreateserial -days 30 -extfile "$D/ext.cnf" -out "$D/server.crt" 2>/dev/null
		chmod 600 "$D"/*.key
	fi
	if [ ! -f "$D/passwd" ]; then
		: > "$D/passwd"
		for u in anna ben carla; do
			echo "$u@example.test:{PLAIN}$(openssl rand -hex 12)" >> "$D/passwd"
		done
		chmod 640 "$D/passwd"; chgrp dovecot "$D/passwd"
	fi
	cat > "$KONF" <<EOF
base_dir = $D/run
state_dir = $D/state
log_path = $D/dovecot.log
protocols = imap
listen = 127.0.0.1
ssl = required
ssl_cert = <$D/server.crt
ssl_key = <$D/server.key
ssl_dh = </usr/share/dovecot/dh.pem
ssl_min_protocol = TLSv1.2
disable_plaintext_auth = yes
auth_mechanisms = plain login
first_valid_uid = 8
mail_location = maildir:~/Maildir
default_internal_user = dovecot
default_login_user = dovenull
passdb {
  driver = passwd-file
  args = scheme=PLAIN username_format=%u $D/passwd
}
userdb {
  driver = static
  args = uid=mail gid=mail home=$D/mail/%u
}
namespace inbox {
  inbox = yes
  separator = /
  mailbox Sent {
    special_use = \Sent
    auto = create
  }
  mailbox Junk {
    special_use = \Junk
    auto = create
  }
  mailbox Trash {
    special_use = \Trash
    auto = create
  }
}
service imap-login {
  inet_listener imap {
    address = 127.0.0.1
    port = 8130
  }
  inet_listener imaps {
    address = 127.0.0.1
    port = 8131
    ssl = yes
  }
}
service auth {
  unix_listener auth-userdb {
    mode = 0600
    user = mail
  }
}
EOF
	chmod 755 "$D"
	# Ausgaben lösen, sonst hält der Dienst die Pipe des Aufrufers offen
	dovecot -c "$KONF" </dev/null >/dev/null 2>&1
	sleep 1
	ss -ltn | grep -E '127.0.0.1:813[01] ' || { tail -20 "$D/dovecot.log"; exit 1; }
	echo "Dovecot läuft auf 127.0.0.1:8130/8131"
	;;
stop)
	if [ -f "$D/run/master.pid" ]; then
		doveadm -c "$KONF" stop || kill "$(cat "$D/run/master.pid")" || true
	fi
	sleep 1
	pgrep -af "dovecot -c $KONF" || echo "Dovecot gestoppt"
	;;
mails)
	# Testmails (erfunden) aus Verzeichnis $2 in Postfach $3, Ordner $4
	for f in "$2"/*.eml; do
		doveadm -c "$KONF" save -u "$3" -m "${4:-INBOX}" < "$f"
	done
	doveadm -c "$KONF" mailbox status -u "$3" "messages uidvalidity" '*'
	;;
esac
