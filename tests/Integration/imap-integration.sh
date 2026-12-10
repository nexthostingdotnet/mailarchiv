#!/bin/bash
# SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Integrationstests mailarchiv gegen eine eigene Test-Nextcloud und den Wegwerf-Dovecot (dovecot.sh, 127.0.0.1:8130/8131).
#   bash tests/Integration/imap-integration.sh <instanz> [vorbereiten|ohne-plus|mit-plus|sicherheit-2|sicherheit-3|sicherheit-4|sicherheit-5|plus-aus|aufraeumen]
# Ohne zweites Argument laufen vorbereiten, ohne-plus, mit-plus, sicherheit-2 bis sicherheit-5 und plus-aus nacheinander.
# sicherheit-2/-3 stellen die Angriffe aus der zweiten und dritten Sicherheitsprüfung nach, teils direkt auf der
# Datenbank (nur SQLite).
# Nur erfundene Testdaten. Passwörter entstehen zufällig, liegen nur in $D (root, 600) und werden nie ausgegeben.
set -uo pipefail
HIER=$(cd "$(dirname "$0")" && pwd)
OPS=$(cd "$HIER/../../../../ops/wsl" && pwd)
. "$OPS/_gemeinsam.sh"
nur_root
INST=${1:?Instanz fehlt}
SCHRITT=${2:-alles}
nc_pfad "$INST" >/dev/null
D=/srv/nc-dev/ma-dovecot
PWD_NC=$D/nc-nutzer.txt
NCP=$(nc_pfad "$INST")
if [ "$INST" = nextcloud ] || [ "$INST" = bestand ]; then PORT=8090; else PORT=$(case "$INST" in a) echo 8091 ;; b) echo 8092 ;; c) echo 8093 ;; *) cat "$NC_BASIS/$INST/port" ;; esac); fi
BASE=http://localhost:$PORT
NCLOG=$(occ "$INST" config:system:get logfile 2>/dev/null || true)
[ -n "$NCLOG" ] || NCLOG=$(occ "$INST" config:system:get datadirectory)/nextcloud.log
DOVE() { bash "$HIER/dovecot.sh" "$@"; }
DOVEADM() { doveadm -c "$D/dovecot.conf" "$@"; }

OK=0; FEHL=0
pruefe() { local n=$1; shift; if "$@"; then OK=$((OK + 1)); echo "  ok     $n"; else FEHL=$((FEHL + 1)); echo "  FEHLER $n"; fi; }
gleich() { [ "$1" = "$2" ] || { echo "         erwartet '$2', ist '$1'" >&2; return 1; }; }
enthaelt() { case "$1" in *"$2"*) return 0 ;; *) echo "         '$2' fehlt in: ${1:0:300}" >&2; return 1 ;; esac; }
fehlt() { case "$1" in *"$2"*) echo "         '$2' darf nicht vorkommen" >&2; return 1 ;; *) return 0 ;; esac; }
mind() { [ "$1" -ge "$2" ] 2>/dev/null || { echo "         erwartet >= $2, ist '$1'" >&2; return 1; }; }

imap_pw() { grep "^$1:" "$D/passwd" | sed 's/^[^:]*:{PLAIN}//'; }
nc_pw() { grep "^$1 " "$PWD_NC" | cut -d' ' -f2; }
# JSON-Feld aus $BODY (ocs.data wird ausgepackt), Pfad mit Punkten, Zahlen für Listenindex
j() { printf '%s' "$BODY" | php -r '$d=json_decode(stream_get_contents(STDIN),true); if(isset($d["ocs"])){$d=$d["ocs"]["data"];} foreach(explode(".",$argv[1]) as $k){ if($k===""){continue;} $d=is_array($d)?($d[$k]??null):null; } echo is_bool($d)?($d?"true":"false"):(is_array($d)?json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES):(string)$d);' "${1:-}"; }
# curl mit Zugangsdaten über Konfigurationsdatei (nicht in der Prozessliste)
nc_curl() { local u=$1; shift; curl -s -K <(printf 'user = "%s:%s"\n' "$u" "$(nc_pw "$u")") "$@"; }
# api <nutzer|-> <METHODE> <pfad> [json] → $CODE, $BODY
api() {
	local u=$1 m=$2 p=$3 d=${4:-} aus
	local args=(-X "$m" -H 'OCS-APIRequest: true' -H 'Accept: application/json' -H 'Content-Type: application/json' -w '\n%{http_code}')
	[ -n "$d" ] && args+=(--data-binary "$d")
	if [ "$u" = - ]; then aus=$(curl -s "${args[@]}" "$BASE/ocs/v2.php/apps/mailarchiv/api/v1/$p"); else aus=$(nc_curl "$u" "${args[@]}" "$BASE/ocs/v2.php/apps/mailarchiv/api/v1/$p"); fi
	CODE=${aus##*$'\n'}; BODY=${aus%$'\n'*}
}
# seite <nutzer> <pfad unter /apps/mailarchiv> → $CODE, Inhalt in $D/seite.bin
seite() { CODE=$(nc_curl "$1" -o "$D/seite.bin" -w '%{http_code}' "$BASE/index.php/apps/mailarchiv$2"); }
abholen() { api ma-admin POST "verwaltung/postfaecher/$1/abholen"; }
# Lizenzänderung per occ erreicht den Webserver erst, wenn dessen App-Konfigurations-Zwischenspeicher abläuft
warte_plus() {
	local i
	for i in $(seq 1 120); do
		api ma-admin GET verwaltung/postfaecher
		[ "$(j kontingent.plus)" = "$1" ] && { echo "  (Webserver sieht Plus=$1 nach ${i}s)"; return 0; }
		sleep 1
	done
	return 1
}
gesamt() { api "$1" GET "mails?limit=1${2:+&$2}"; j gesamt; }
mail_id() { api "$1" GET "mails?limit=50&q=$2"; j treffer.0.id; }

# Test-Dovecot läuft auf 127.0.0.1: für die Schritte nach ohne_plus „lokale Server erlauben“ einschalten
lokal_an() { occ "$INST" config:app:set mailarchiv lokale_server --value=true --type=boolean >/dev/null; }

vorbereiten() {
	echo "== Vorbereitung ($INST)"
	ss -ltn | grep -q '127.0.0.1:8131 ' || DOVE start
	if [ "$(DOVEADM mailbox status -u anna@example.test messages INBOX 2>/dev/null)" = "" ] || [ "$(DOVEADM mailbox status -u anna@example.test messages INBOX | grep -o '[0-9]*')" = 0 ]; then
		DOVE mails "$HIER/mails/anna" anna@example.test INBOX >/dev/null
		DOVE mails "$HIER/mails/anna-sent" anna@example.test Sent >/dev/null
		DOVE mails "$HIER/mails/ben" ben@example.test INBOX >/dev/null
	fi
	# Test-CA nur in diese Instanz, Ports 8130/8131 freigeben
	occ "$INST" security:certificates | grep -q mailarchiv-test-ca.crt || { cp "$D/ca.crt" /tmp/mailarchiv-test-ca.crt; chmod 644 /tmp/mailarchiv-test-ca.crt; occ "$INST" security:certificates:import /tmp/mailarchiv-test-ca.crt >/dev/null; rm -f /tmp/mailarchiv-test-ca.crt; }
	occ "$INST" config:system:set mailarchiv.imap_ports 0 --value 8130 --type integer >/dev/null
	occ "$INST" config:system:set mailarchiv.imap_ports 1 --value 8131 --type integer >/dev/null
	# „lokale Server erlauben“ ist ab Werk aus; ohne_plus prüft die Sperre und schaltet sie dann für den Test frei
	occ "$INST" config:app:delete mailarchiv lokale_server >/dev/null 2>&1 || true
	# Wegwerf-Nutzer
	[ -f "$PWD_NC" ] || { install -m 600 /dev/null "$PWD_NC"; }
	for g in ma-revision ma-verwaltung; do occ "$INST" group:add "$g" >/dev/null 2>&1 || true; done
	for u in ma-admin ma-anna ma-ben ma-fremd ma-revisor ma-verwalter; do
		if ! grep -q "^$u " "$PWD_NC"; then
			pw=$(zufall 28)
			(cd "$NCP" && OC_PASS="$pw" sudo --preserve-env=OC_PASS -u nc php occ user:add --password-from-env --display-name="Test $u" "$u" >/dev/null 2>&1) || true
			echo "$u $pw" >> "$PWD_NC"
		fi
	done
	occ "$INST" group:adduser admin ma-admin >/dev/null 2>&1 || true
	occ "$INST" group:adduser ma-revision ma-revisor >/dev/null 2>&1 || true
	occ "$INST" group:adduser ma-verwaltung ma-verwalter >/dev/null 2>&1 || true
	occ "$INST" admin-delegation:add 'OCA\MailArchiv\Settings\AdminSettings' ma-verwaltung >/dev/null 2>&1 || true
	echo "  Nutzer, Gruppen, Test-CA und Ports bereit"
}

ohne_plus() {
	echo "== Ohne Plus"
	local A IA PA
	A=$(imap_pw anna@example.test)
	api - GET verwaltung/uebersicht
	pruefe "ohne Anmeldung → 401" gleich "$CODE" 401
	api ma-fremd GET verwaltung/uebersicht
	pruefe "normaler Nutzer → Verwaltung 403" gleich "$CODE" 403
	api ma-verwalter GET verwaltung/uebersicht
	pruefe "delegierter Verwalter → Verwaltung 200" gleich "$CODE" 200
	api ma-admin GET verwaltung/uebersicht
	pruefe "Admin → Verwaltung 200" gleich "$CODE" 200
	# Plus-Seite: Admins und delegierte Archivverwalter (AuthorizedAdminSetting im Lizenzpaket), sonst niemand
	for w in ma-admin:200 ma-verwalter:200 ma-fremd:403; do
		CODE=$(nc_curl "${w%%:*}" -o /dev/null -w '%{http_code}' -H 'OCS-APIRequest: true' "$BASE/index.php/apps/mailarchiv/lizenz")
		pruefe "Plus-Stand für ${w%%:*} → ${w##*:}" gleich "$CODE" "${w##*:}"
	done

	# SSRF-Sperre: lokale/private Server sind ab Werk gesperrt, auch über DNS (localhost → 127.0.0.1)
	for h in localhost 127.0.0.1 10.1.2.3 192.168.1.1 169.254.169.254 '[::1]'; do
		api ma-admin POST verwaltung/postfaecher/test "{\"host\":\"$h\",\"port\":8130,\"sicherheit\":\"starttls\",\"benutzer\":\"x\",\"passwort\":\"y\"}"
		pruefe "Verbindungstest $h gesperrt → 422 lokal" gleich "$CODE/$(j fehler)" 422/lokal
	done
	api ma-admin POST verwaltung/postfaecher "{\"postfach\":{\"art\":\"imap\",\"name\":\"X\",\"host\":\"127.0.0.1\",\"port\":8131,\"sicherheit\":\"ssl\",\"benutzer\":\"x\",\"passwort\":\"y\"}}"
	pruefe "Postfach mit 127.0.0.1 anlegen → 400 lokal" gleich "$CODE/$(j fehler)" 400/lokal
	api ma-verwalter PUT verwaltung/einstellungen '{"einstellungen":{"lokale_server":true}}'
	pruefe "delegierter Verwalter darf lokale Server nicht erlauben → 403" gleich "$CODE/$(j fehler)" 403/nur_admin
	api ma-admin PUT verwaltung/einstellungen '{"einstellungen":{"lokale_server":true}}'
	pruefe "Admin erlaubt lokale Server (Testaufbau) → 200" gleich "$CODE/$(j lokale_server)" 200/true

	api ma-admin POST verwaltung/postfaecher/test "{\"host\":\"localhost\",\"port\":8130,\"sicherheit\":\"starttls\",\"benutzer\":\"anna@example.test\",\"passwort\":\"$A\"}"
	pruefe "Verbindungstest STARTTLS 200" gleich "$CODE" 200
	pruefe "Verbindungstest listet INBOX und Sent" enthaelt "$BODY" '"pfad":"Sent"'
	api ma-admin POST verwaltung/postfaecher/test "{\"host\":\"localhost\",\"port\":8131,\"sicherheit\":\"ssl\",\"benutzer\":\"anna@example.test\",\"passwort\":\"falsch-$A\"}"
	pruefe "falsches Passwort → 422 anmeldung" gleich "$CODE/$(j fehler)" 422/anmeldung
	api ma-admin POST verwaltung/postfaecher/test "{\"host\":\"localhost\",\"port\":25,\"sicherheit\":\"ssl\",\"benutzer\":\"x\",\"passwort\":\"y\"}"
	pruefe "nicht freigegebener Port → 422 port" gleich "$CODE/$(j fehler)" 422/port
	api ma-admin POST verwaltung/postfaecher/test "{\"host\":\"localhost\",\"port\":8130,\"sicherheit\":\"keine\",\"benutzer\":\"x\",\"passwort\":\"y\"}"
	pruefe "unverschlüsselt abgewiesen" test "$CODE" != 200

	api ma-admin POST verwaltung/postfaecher "{\"postfach\":{\"art\":\"imap\",\"name\":\"Anna\",\"adresse\":\"anna@example.test\",\"host\":\"localhost\",\"port\":8131,\"sicherheit\":\"ssl\",\"benutzer\":\"anna@example.test\",\"passwort\":\"$A\"},\"zugriffe\":[{\"art\":\"nutzer\",\"wer\":\"ma-anna\"}]}"
	pruefe "erstes Postfach anlegen (gratis)" gleich "$CODE" 200
	PA=$(j id); echo "$PA" > "$D/postfach-anna"
	api ma-admin POST verwaltung/postfaecher "{\"postfach\":{\"art\":\"imap\",\"name\":\"Ben\",\"host\":\"localhost\",\"port\":8131,\"sicherheit\":\"ssl\",\"benutzer\":\"ben@example.test\",\"passwort\":\"x\"}}"
	pruefe "zweites Postfach ohne Plus → 403 plus_noetig" gleich "$CODE/$(j fehler)/$(j funktion)" 403/plus_noetig/postfaecher
	for r in "POST verwaltung/halt {\"name\":\"x\",\"grund\":\"y\",\"filter\":{\"adressen\":[\"a@example.test\"]}} halt" \
		"POST verwaltung/klassen/vorschlag {} fristen" \
		"PUT verwaltung/kennungen {\"kennungen\":[]} journal" \
		"POST verwaltung/postfaecher/mehrere {\"csv\":\"a@example.test;x\"} postfaecher"; do
		set -- $r
		api ma-admin "$1" "$2" "$3"
		pruefe "$1 $2 ohne Plus → 403 plus_noetig" gleich "$CODE/$(j fehler)/$(j funktion)" "403/plus_noetig/$4"
	done
	api ma-admin POST verwaltung/pruefer '{"name":"x","tage":5,"filter":{}}'
	pruefe "Prüferzugang ohne Plus → 403 plus_noetig" gleich "$CODE/$(j fehler)" 403/plus_noetig
	api ma-anna POST suchen '{"name":"x","abfrage":{"q":"x"}}'
	pruefe "Suche speichern ohne Plus → 403 plus_noetig" gleich "$CODE/$(j fehler)" 403/plus_noetig
	CODE=$(nc_curl ma-admin -o /dev/null -w '%{http_code}' -X POST -H 'OCS-APIRequest: true' --data 'art=verfahrensdoku' "$BASE/index.php/apps/mailarchiv/verwaltung/vorlage")
	pruefe "Vorlage ohne Plus → 403" gleich "$CODE" 403

	abholen "$PA"
	pruefe "Abholen 200" gleich "$CODE" 200
	pruefe "Abholen fertig" gleich "$(j fertig)" true
	pruefe "Nutzerin sieht 5 Mails (4 Eingang, 1 Gesendet)" gleich "$(gesamt ma-anna)" 5
	pruefe "Fremder Nutzer sieht 0 Mails" gleich "$(gesamt ma-fremd)" 0
	pruefe "Suche Rechnung → 2 Treffer" gleich "$(gesamt ma-anna q=Rechnung)" 2
	pruefe "Suche Größe (ISO-8859-1) → 1 Treffer" gleich "$(gesamt ma-anna 'q=Gr%C3%B6%C3%9Fe')" 1
	pruefe "Gesendet als ausgehend erkannt" gleich "$(gesamt ma-anna richtung=aus)" 1

	IA=$(mail_id ma-anna Angebote)
	api ma-anna GET "mails/$IA"
	local html; html=$(j html)
	pruefe "Newsletter: HTML vorhanden" mind "${#html}" 20
	pruefe "kein <script>" fehlt "$html" '<script'
	pruefe "kein onload" fehlt "$html" 'onload'
	pruefe "kein Tracker" fehlt "$html" 'tracker.example.test'
	pruefe "kein javascript:" fehlt "$html" 'javascript:'
	pruefe "kein <form>" fehlt "$html" '<form'
	pruefe "externe Inhalte gezählt" mind "$(j blockiert)" 1
	pruefe "Betreff RFC 2047 dekodiert" enthaelt "$(j betreff)" 'Die besten Angebote'
	api ma-fremd GET "mails/$IA"
	pruefe "fremde Mail → 404" gleich "$CODE" 404
	seite ma-fremd "/mail/$IA/original"
	pruefe "fremdes Original → 404" gleich "$CODE" 404

	local IR SHA
	IR=$(mail_id ma-anna Oktober)
	api ma-anna GET "mails/$IR"
	pruefe "Rechnung: 1 Anhang" gleich "$(j anhaenge.0.name)" rechnung-0815.txt
	SHA=$(j sha256)
	seite ma-anna "/mail/$IR/original"
	pruefe "Original laden 200" gleich "$CODE" 200
	pruefe "Original = gespeicherte Prüfsumme" gleich "$(sha256sum < "$D/seite.bin" | cut -d' ' -f1)" "$SHA"
	# Byte-Treue: IMAP liefert CRLF; ohne CR muss es exakt die Testdatei sein
	local ROH; ROH=$(ls "$HIER"/mails/anna/01-*.eml)
	pruefe "Original byte-gleich mit Quelle (bis auf CRLF)" gleich "$(tr -d '\r' < "$D/seite.bin" | sha256sum | cut -d' ' -f1)" "$(sha256sum < "$ROH" | cut -d' ' -f1)"
	seite ma-anna "/mail/$IR/anhang/1"
	pruefe "Anhang laden" enthaelt "$(cat "$D/seite.bin")" 'Rechnung 2026-0815'

	abholen "$PA"
	pruefe "zweites Abholen: keine Dubletten" gleich "$(gesamt ma-anna)" 5
	DOVEADM save -u anna@example.test -m INBOX < "$HIER/mails/ben/02-intern.eml"
	abholen "$PA"
	pruefe "neue Mail wird abgeholt" gleich "$(gesamt ma-anna)" 6
	local UV1 UV2
	UV1=$(DOVEADM mailbox status -u anna@example.test uidvalidity Sent | grep -o '[0-9]*')
	DOVEADM mailbox delete -u anna@example.test -s Sent >/dev/null 2>&1 || DOVEADM mailbox delete -u anna@example.test Sent
	DOVEADM mailbox create -u anna@example.test Sent
	DOVEADM save -u anna@example.test -m Sent < "$HIER/mails/anna-sent/01-antwort.eml"
	UV2=$(DOVEADM mailbox status -u anna@example.test uidvalidity Sent | grep -o '[0-9]*')
	pruefe "UIDVALIDITY hat sich geändert" test "$UV1" != "$UV2"
	abholen "$PA"
	pruefe "nach UIDVALIDITY-Wechsel keine Dubletten" gleich "$(gesamt ma-anna)" 6

	occ "$INST" mailarchiv:pruefen --voll >/dev/null 2>&1
	pruefe "Integrität (Dateien, Kette, Siegel) ok" gleich "$?" 0
	local DATEI DATA
	DATA=$(occ "$INST" config:system:get datadirectory)
	DATEI=$(find "$DATA"/appdata_*/mailarchiv/eml -name "$SHA.eml" | head -1)
	if [ -n "$DATEI" ]; then
		cp -p "$DATEI" "$D/sicherung.eml"
		printf 'X' >> "$DATEI"
		occ "$INST" mailarchiv:pruefen --voll >/dev/null 2>&1; RC=$?
		pruefe "manipulierte Datei wird erkannt (occ mailarchiv:pruefen)" gleich "$RC" 2
		cp -p "$D/sicherung.eml" "$DATEI"
		occ "$INST" mailarchiv:pruefen --voll >/dev/null 2>&1; RC=$?
		pruefe "nach Wiederherstellen wieder ok" gleich "$RC" 0
	else
		pruefe "gespeicherte Datei gefunden" false
	fi
	api ma-anna GET "mails/$IR"
	pruefe "ohne Fristklasse: unbegrenzt aufbewahrt (keine Löschfrist)" gleich "$(j frist_bis)" ''
	pruefe "keine Zugangsdaten im Nextcloud-Log" test "$(grep -c -F -e "$A" "$NCLOG")" = 0
	pruefe "keine Zugangsdaten im Dovecot-freien Log der App" test "$(grep 'passwort' "$NCLOG" | grep -vc '"fehler":"kein_passwort"')" = 0
}

mit_plus() {
	echo "== Mit Plus (Attrappe, Paket 2 Postfächer)"
	local K B PB
	lokal_an
	ss -ltn | grep -q '127.0.0.1:8110 ' || bash "$OPS/lizenz-attrappe.sh" start >/dev/null
	bash "$OPS/lizenz-attrappe.sh" eintragen "$INST" >/dev/null
	K=$(bash "$OPS/lizenz-attrappe.sh" befehl lizenz mailarchiv a9 2)
	printf '%s\n' "$K" | occ "$INST" mailarchiv:lizenz:setzen >/dev/null 2>&1
	pruefe "Webserver sieht Plus an" warte_plus true
	pruefe "Plus aktiv" gleich "$(occ "$INST" mailarchiv:lizenz:status --json | php -r '$j=json_decode(stream_get_contents(STDIN),true); echo ($j["plus_an"]??false)===true?"ja":"nein";')" ja
	api ma-admin POST verwaltung/klassen/vorschlag '{}'
	pruefe "Fristklassen-Vorschlag mit Plus" gleich "$CODE" 200
	api ma-admin GET verwaltung/fristen
	local KL; KL=$(j klassen.0.id)
	pruefe "Fristklassen 10/8/6 Jahre angelegt" enthaelt "$BODY" '"monate":120'
	B=$(imap_pw ben@example.test)
	api ma-admin POST verwaltung/postfaecher "{\"postfach\":{\"art\":\"imap\",\"name\":\"Ben\",\"adresse\":\"ben@example.test\",\"host\":\"localhost\",\"port\":8131,\"sicherheit\":\"ssl\",\"benutzer\":\"ben@example.test\",\"passwort\":\"$B\",\"klasse_id\":$KL},\"zugriffe\":[{\"art\":\"nutzer\",\"wer\":\"ma-ben\"}]}"
	pruefe "zweites Postfach mit Plus" gleich "$CODE" 200
	PB=$(j id); echo "$PB" > "$D/postfach-ben"
	api ma-admin POST verwaltung/postfaecher "{\"postfach\":{\"art\":\"imap\",\"name\":\"Carla\",\"host\":\"localhost\",\"port\":8131,\"sicherheit\":\"ssl\",\"benutzer\":\"carla@example.test\",\"passwort\":\"x\"}}"
	pruefe "drittes Postfach: Paket voll → 403 paket_voll" gleich "$CODE/$(j fehler)" 403/paket_voll
	abholen "$PB"
	pruefe "Ben: 2 Mails" gleich "$(gesamt ma-ben)" 2
	pruefe "Anna sieht Bens interne Mail nicht (nur ihre Kopie)" gleich "$(gesamt ma-anna q=Gehaltsrunde)" 1
	api ma-ben GET "mails/$(mail_id ma-ben Gehaltsrunde)"
	pruefe "Ben: Frist aus Klasse gesetzt (Jahre in der Zukunft)" mind "$(j frist_bis)" "$(( $(date +%s) + 5 * 365 * 86400 ))"
	api ma-admin POST verwaltung/halt '{"name":"Fall Mietvertrag","grund":"Rechtsstreit (Test)","filter":{"suche":"Mietvertrag"}}'
	pruefe "Legal Hold anlegen" gleich "$CODE" 200
	api ma-admin POST verwaltung/pruefer '{"name":"Betriebsprüfung Test","tage":5,"filter":{"adressen":["anna@example.test"]},"darfExport":true}'
	pruefe "Prüferzugang anlegen" gleich "$CODE" 200
	local LINK PPW TOKEN
	LINK=$(j link); PPW=$(j passwort); TOKEN=${LINK##*/p/}
	rm -f "$D/pruefer.cookies"
	curl -s -c "$D/pruefer.cookies" -b "$D/pruefer.cookies" -o "$D/seite.bin" "$BASE/index.php/apps/mailarchiv/p/$TOKEN"
	local RT; RT=$(grep -o 'data-requesttoken="[^"]*"' "$D/seite.bin" | head -1 | cut -d'"' -f2)
	CODE=$(curl -s -c "$D/pruefer.cookies" -b "$D/pruefer.cookies" -o "$D/seite.bin" -w '%{http_code}' -H "requesttoken: $RT" -H 'Content-Type: application/json' --data '{"passwort":"falsch"}' "$BASE/index.php/apps/mailarchiv/p/$TOKEN/anmelden")
	pruefe "Prüfer: falsches Passwort → 403" gleich "$CODE" 403
	CODE=$(curl -s -c "$D/pruefer.cookies" -b "$D/pruefer.cookies" -o "$D/seite.bin" -w '%{http_code}' "$BASE/index.php/apps/mailarchiv/p/$TOKEN/mails")
	pruefe "Prüfer ohne Anmeldung → keine Mails" test "$CODE" != 200
	CODE=$(curl -s -c "$D/pruefer.cookies" -b "$D/pruefer.cookies" -o "$D/seite.bin" -w '%{http_code}' -H "requesttoken: $RT" -H 'Content-Type: application/json' --data-binary @<(printf '{"passwort":"%s"}' "$PPW") "$BASE/index.php/apps/mailarchiv/p/$TOKEN/anmelden")
	pruefe "Prüfer: richtiges Passwort" gleich "$CODE" 200
	CODE=$(curl -s -c "$D/pruefer.cookies" -b "$D/pruefer.cookies" -o "$D/seite.bin" -w '%{http_code}' "$BASE/index.php/apps/mailarchiv/p/$TOKEN/mails")
	BODY=$(cat "$D/seite.bin")
	pruefe "Prüfer sieht nur den Umfang (Annas 6 Mails)" gleich "$CODE/$(j gesamt)" 200/6
	rm -f "$D/pruefer.cookies"
	api ma-admin PUT verwaltung/einstellungen '{"einstellungen":{"revisor_gruppe":"ma-revision"}}'
	pruefe "Revisionsgruppe setzen" gleich "$CODE" 200
	api ma-revisor POST einsicht '{"grund":"Verdacht (Test)","filter":{"adressen":["ben@example.test"]},"tage":3}'
	pruefe "Revisor beantragt Einsicht" gleich "$CODE" 200
	api ma-fremd POST einsicht '{"grund":"x","filter":{"adressen":["ben@example.test"]},"tage":3}'
	pruefe "Nicht-Revisor kann keine Einsicht beantragen" test "$CODE" != 200
	api ma-admin GET verwaltung/protokoll
	pruefe "Protokoll enthält Prüfer-Anmeldung" enthaelt "$BODY" 'pruefer_anmeldung'
	pruefe "Sicherheit-2 Nr. 20: Trefferliste des Prüfers protokolliert" enthaelt "$BODY" 'pruefer_suche'
}

# SQL direkt auf der Datenbank der Instanz (nur SQLite): stellt Angriffe mit Datenbankzugriff nach. Tabellen mit Präfix.
sql() {
	local data dbn
	data=$(occ "$INST" config:system:get datadirectory); dbn=$(occ "$INST" config:system:get dbname)
	local pref; pref=$(occ "$INST" config:system:get dbtableprefix 2>/dev/null)
	[ -f "$data/${dbn:-owncloud}.db" ] || { echo "SQLite-Datei fehlt" >&2; return 1; }
	sudo -u nc php -r '$p=new PDO("sqlite:".$argv[1]); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->setAttribute(PDO::ATTR_TIMEOUT, 30); $s=$p->query(str_replace("#_", $argv[3], $argv[2])); foreach($s->fetchAll(PDO::FETCH_NUM) as $r){echo implode("|",array_map(fn($v)=>$v===null?"":$v,$r)),"\n";}' "$data/${dbn:-owncloud}.db" "$1" "${pref:-oc_}"
}
# Abgleich Protokoll ↔ Bestand (occ, ungedrosselt): „ok“ oder die Zeilen „Mail <id>: <art>“
abgleich() {
	local aus; aus=$(occ "$INST" mailarchiv:pruefen 2>&1)
	if printf '%s' "$aus" | grep -q '^Abgleich Protokoll/Bestand: ok'; then echo ok; else printf '%s' "$aus" | grep '^  Mail'; fi
}

# Sicherheit-2: jeder Befund als nachgestellter Angriff (läuft nach mit_plus, Plus an)
sicherheit_2() {
	echo "== Sicherheit-2 (Angriffe nachgestellt)"
	local PA PB H X Y Z IMP JETZT A
	lokal_an
	PA=$(cat "$D/postfach-anna"); PB=$(cat "$D/postfach-ben")
	JETZT=$(date +%s)
	A=$(imap_pw anna@example.test)
	if [ "$(occ "$INST" config:system:get dbtype)" != sqlite3 ]; then echo "  (nur mit SQLite: Datenbank-Angriffe übersprungen)"; fi

	# Nr. 7: Zugangsdaten gehen nie an einen anderen Server
	api ma-verwalter PUT "verwaltung/postfaecher/$PA" '{"postfach":{"host":"127.0.0.2"}}'
	pruefe "Nr. 7: nur Server ändern ohne Passwort → 400 passwort_neu" gleich "$CODE/$(j fehler)" 400/passwort_neu
	api ma-verwalter PUT "verwaltung/postfaecher/$PA" '{"postfach":{"port":8130,"sicherheit":"starttls"}}'
	pruefe "Nr. 7: Port/Verfahren ändern ohne Passwort → 400 passwort_neu" gleich "$CODE/$(j fehler)" 400/passwort_neu
	sql "UPDATE #_ma_postfach SET host='127.0.0.2' WHERE id=$PA" >/dev/null
	abholen "$PA"
	pruefe "Nr. 7: Server in der Datenbank umgeschrieben → Passwort geht nicht raus (kein_passwort)" gleich "$(j fehler)" kein_passwort
	sql "UPDATE #_ma_postfach SET host='localhost' WHERE id=$PA" >/dev/null
	api ma-admin PUT "verwaltung/postfaecher/$PA" "{\"postfach\":{\"host\":\"localhost\",\"port\":8130,\"sicherheit\":\"starttls\",\"passwort\":\"$A\"}}"
	pruefe "Nr. 7: mit neuem Passwort geht die Änderung" gleich "$CODE" 200
	abholen "$PA"
	pruefe "Nr. 7: danach holt das Postfach wieder ab" gleich "$CODE/$(j fertig)" 200/true

	# Nr. 8: keine Selbstzuweisung durch delegierte Verwalter, Schutzeinstellungen nur für Admins
	# (seit Sicherheit-3 vergeben nur echte Admins überhaupt Zugriffe)
	api ma-verwalter PUT "verwaltung/postfaecher/$PA/zugriffe" '{"zugriffe":[{"art":"nutzer","wer":"ma-anna"},{"art":"nutzer","wer":"ma-verwalter"}]}'
	pruefe "Nr. 8: Verwalter gibt sich selbst Zugriff → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	api ma-verwalter PUT "verwaltung/postfaecher/$PA/zugriffe" '{"zugriffe":[{"art":"nutzer","wer":"ma-anna"},{"art":"gruppe","wer":"ma-verwaltung"}]}'
	pruefe "Nr. 8: Verwalter gibt seiner Gruppe Zugriff → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	pruefe "Nr. 8: Verwalter sieht danach keine Mails" gleich "$(gesamt ma-verwalter)" 0
	api ma-admin PUT "verwaltung/postfaecher/$PA/zugriffe" '{"zugriffe":[{"art":"nutzer","wer":"ma-anna"}]}'
	pruefe "Nr. 8: Admin vergibt Zugriffe" gleich "$CODE" 200
	api ma-verwalter POST verwaltung/pruefer '{"name":"Ich","tage":5,"filter":{"adressen":["anna@example.test"]},"darfExport":true}'
	pruefe "Nr. 8: Verwalter legt sich keinen Prüferzugang an → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	for e in '"revisor_gruppe":"ma-verwaltung"' '"siegel_empfaenger":"verwalter@example.test"' '"auto_loeschen":true'; do
		api ma-verwalter PUT verwaltung/einstellungen "{\"einstellungen\":{$e}}"
		pruefe "Nr. 8: Verwalter ändert ${e%%:*} nicht → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	done

	# Nr. 10: Frist ab Archiveingang, Legal Hold greift sofort (vor dem Index)
	api ma-admin POST verwaltung/halt '{"name":"S2 Ben","grund":"Sicherheit-2 (Test)","filter":{"adressen":["ben@example.test"]}}'
	pruefe "Legal Hold für Ben anlegen" gleich "$CODE" 200
	H=$(j id)
	DOVEADM save -u ben@example.test -m INBOX < "$HIER/mails/sicherheit2/01-altdatum.eml"
	occ "$INST" mailarchiv:abholen --postfach "$PB" >/dev/null 2>&1
	X=$(sql "SELECT id FROM #_ma_mail ORDER BY id DESC LIMIT 1")
	pruefe "Nr. 10: Mail mit Date 2005 ist noch nicht indexiert" gleich "$(sql "SELECT index_stand FROM #_ma_mail WHERE id=$X")" 0
	pruefe "Nr. 10: Legal Hold greift sofort (vor dem Index)" mind "$(sql "SELECT halt FROM #_ma_mail WHERE id=$X")" 1
	pruefe "Nr. 10: Frist zählt ab Archiveingang, nicht ab Date 2005" mind "$(sql "SELECT frist_bis FROM #_ma_mail WHERE id=$X")" "$(( JETZT + 5 * 365 * 86400 ))"
	occ "$INST" mailarchiv:index >/dev/null 2>&1

	# Nr. 52: Legal Hold nur zu zweit aufheben
	api ma-admin POST "verwaltung/halt/$H/aufheben" '{"grund":"Verfahren beendet (Test)"}'
	pruefe "Nr. 52: Aufheben wird nur beantragt" gleich "$CODE" 200
	api ma-admin GET verwaltung/halt
	pruefe "Nr. 52: Hold bleibt bis zur Bestätigung aktiv" gleich "$(j 0.aufgehoben_am)" ''
	api ma-admin POST "verwaltung/halt/$H/aufheben" '{"grund":"nochmal"}'
	pruefe "Nr. 52: zweiter Antrag → 400 schon_beantragt" gleich "$CODE/$(j fehler)" 400/schon_beantragt
	api ma-admin POST "verwaltung/halt/$H/aufhebung" '{"freigeben":true}'
	pruefe "Nr. 52: Antragsteller bestätigt selbst → 403 selbst" gleich "$CODE/$(j fehler)" 403/selbst
	api ma-verwalter POST "verwaltung/halt/$H/aufhebung" '{"freigeben":true}'
	pruefe "Nr. 52: zweite Person bestätigt" gleich "$CODE" 200
	api ma-admin GET verwaltung/halt
	pruefe "Nr. 52: Hold ist aufgehoben" mind "$(j 0.aufgehoben_am)" 1
	pruefe "Nr. 52: Mail ist frei" gleich "$(sql "SELECT halt FROM #_ma_mail WHERE id=$X")" 0

	# Nr. 9: Fristmanipulation, gelöschte und eingeschobene Zeilen
	pruefe "Nr. 9: Abgleich vor dem Angriff ok" gleich "$(abgleich)" ok
	local FRIST; FRIST=$(sql "SELECT frist_bis FROM #_ma_mail WHERE id=$X")
	sql "UPDATE #_ma_mail SET frist_bis=1000 WHERE id=$X" >/dev/null
	pruefe "Nr. 9: verkürzte Frist fällt im Abgleich auf" enthaelt "$(abgleich)" "Mail $X: frist"
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-2 Test"}'
	pruefe "Nr. 9: App löscht die Mail mit manipulierter Frist nicht" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$X AND geloescht_am IS NULL")" 1
	api ma-admin GET "verwaltung/protokoll?art=loeschung_verweigert"
	pruefe "Nr. 9: Weigerung protokolliert (frist_abweichung)" enthaelt "$BODY" 'frist_abweichung'
	sql "UPDATE #_ma_mail SET frist_bis=$FRIST WHERE id=$X" >/dev/null
	sql "DROP TABLE IF EXISTS s2_sicherung" >/dev/null
	sql "CREATE TABLE s2_sicherung AS SELECT * FROM #_ma_mail WHERE id=$X" >/dev/null
	sql "DELETE FROM #_ma_mail WHERE id=$X" >/dev/null
	pruefe "Nr. 9: gelöschte Zeile fällt auf" enthaelt "$(abgleich)" "Mail $X: zeile_fehlt"
	occ "$INST" mailarchiv:pruefen >/dev/null 2>&1
	pruefe "Nr. 9: occ mailarchiv:pruefen meldet die Abweichung (Rückgabe 2)" gleich "$?" 2
	sql "INSERT INTO #_ma_mail SELECT * FROM s2_sicherung" >/dev/null
	sql "UPDATE s2_sicherung SET id=id+100000, sha256='$(printf 'e%.0s' $(seq 64))', msgid_hash=NULL" >/dev/null
	sql "INSERT INTO #_ma_mail SELECT * FROM s2_sicherung" >/dev/null
	pruefe "Nr. 9: eingeschobene Zeile fällt auf" enthaelt "$(abgleich)" "Mail $((X + 100000)): ohne_protokoll"
	sql "DELETE FROM #_ma_mail WHERE id=$((X + 100000))" >/dev/null
	sql "DROP TABLE s2_sicherung" >/dev/null
	pruefe "Nr. 9: nach dem Zurücksetzen wieder ok (Frist aus dem Protokoll)" gleich "$(abgleich)" ok

	# Nr. 21: eine Mail, deren Zerlegen den Prozess abbricht, blockiert den Index nicht
	Y=$(sql "SELECT MIN(id) FROM #_ma_mail WHERE geloescht_am IS NULL")
	sql "UPDATE #_ma_mail SET index_stand=0, index_versuche=2 WHERE id=$Y" >/dev/null
	DOVEADM save -u anna@example.test -m INBOX < "$HIER/mails/sicherheit2/02-journal-kopf.eml"
	occ "$INST" mailarchiv:abholen --postfach "$PA" >/dev/null 2>&1
	Z=$(sql "SELECT id FROM #_ma_mail ORDER BY id DESC LIMIT 1")
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	pruefe "Nr. 21: zweimal abgebrochene Mail wird übersprungen (Stand 9)" gleich "$(sql "SELECT index_stand FROM #_ma_mail WHERE id=$Y")" 9
	pruefe "Nr. 21: nachfolgende Mail wird trotzdem indexiert" mind "$(sql "SELECT CASE WHEN index_stand IN (1,2) THEN 1 ELSE 0 END FROM #_ma_mail WHERE id=$Z")" 1
	sql "UPDATE #_ma_mail SET index_stand=0, index_versuche=0 WHERE id=$Y" >/dev/null
	occ "$INST" mailarchiv:index >/dev/null 2>&1

	# Nr. 23: Journal-Kopf in einem normalen Postfach wird nicht ausgepackt, Importe sind gekennzeichnet
	api ma-anna GET "mails/$Z"
	pruefe "Nr. 23: angezeigt wird die äußere Mail, nicht die eingebettete" gleich "$(j betreff)" 'Aussen S2'
	pruefe "Nr. 23: abgerufene Mail ist nicht als Import markiert" gleich "$(j importiert)" false
	K=$(bash "$OPS/lizenz-attrappe.sh" befehl lizenz mailarchiv a9 9)
	printf '%s\n' "$K" | occ "$INST" mailarchiv:lizenz:setzen >/dev/null 2>&1
	local i; for i in $(seq 1 120); do api ma-admin GET verwaltung/postfaecher; [ "$(j kontingent.erlaubt)" = 9 ] && break; sleep 1; done
	api ma-admin POST verwaltung/postfaecher '{"postfach":{"art":"import","name":"Altbestand S2"},"zugriffe":[{"art":"nutzer","wer":"ma-anna"}]}'
	pruefe "Import-Postfach anlegen" gleich "$CODE" 200
	IMP=$(j id)
	cp "$HIER/mails/sicherheit2/03-import.eml" /tmp/ma-s2-import.eml; chmod 644 /tmp/ma-s2-import.eml
	occ "$INST" mailarchiv:import "$IMP" /tmp/ma-s2-import.eml >/dev/null 2>&1; rm -f /tmp/ma-s2-import.eml
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	api ma-anna GET "mails/$(sql "SELECT id FROM #_ma_mail ORDER BY id DESC LIMIT 1")"
	pruefe "Nr. 23: importierte Mail ist als Import gekennzeichnet" gleich "$(j importiert)/$(j betreff)" 'true/Import S2'

	# Nr. 22: Zugriffe gelöschter Nutzer und Gruppen verschwinden, ein neues Konto mit gleicher ID erbt nichts
	local pw
	pw=$(zufall 28)
	(cd "$NCP" && OC_PASS="$pw" sudo --preserve-env=OC_PASS -u nc php occ user:add --password-from-env --display-name="Test ma-weg" ma-weg >/dev/null 2>&1)
	sed -i '/^ma-weg /d' "$PWD_NC"; echo "ma-weg $pw" >> "$PWD_NC"
	occ "$INST" group:add ma-weggruppe >/dev/null 2>&1
	api ma-admin PUT "verwaltung/postfaecher/$PA/zugriffe" '{"zugriffe":[{"art":"nutzer","wer":"ma-anna"},{"art":"nutzer","wer":"ma-weg"},{"art":"gruppe","wer":"ma-weggruppe"}]}'
	pruefe "Nr. 22: Zugriff für ma-weg vergeben" mind "$(gesamt ma-weg)" 1
	occ "$INST" user:delete ma-weg >/dev/null 2>&1
	occ "$INST" group:delete ma-weggruppe >/dev/null 2>&1
	pruefe "Nr. 22: Zuweisungen gelöschter Nutzer und Gruppen entfernt" gleich "$(sql "SELECT COUNT(*) FROM #_ma_zugriff WHERE wer IN ('ma-weg','ma-weggruppe')")" 0
	api ma-admin GET "verwaltung/protokoll?art=nutzer_entfernt"
	pruefe "Nr. 22: Entfernen protokolliert" enthaelt "$BODY" 'ma-weg'
	pw=$(zufall 28)
	(cd "$NCP" && OC_PASS="$pw" sudo --preserve-env=OC_PASS -u nc php occ user:add --password-from-env --display-name="Test ma-weg" ma-weg >/dev/null 2>&1)
	sed -i '/^ma-weg /d' "$PWD_NC"; echo "ma-weg $pw" >> "$PWD_NC"
	pruefe "Nr. 22: neues Konto mit gleicher ID sieht nichts" gleich "$(gesamt ma-weg)" 0
	occ "$INST" user:delete ma-weg >/dev/null 2>&1; sed -i '/^ma-weg /d' "$PWD_NC"

	# Nr. 20 und 47: Export wird vor dem Senden protokolliert, Halt-Vorschau protokolliert
	rm -f /tmp/ma-s2-export.zip
	occ "$INST" mailarchiv:export /tmp/ma-s2-export.zip --postfach "$PA" >/dev/null 2>&1
	pruefe "Nr. 20: Export erstellt" test -s /tmp/ma-s2-export.zip
	rm -f /tmp/ma-s2-export.zip
	pruefe "Nr. 20: Export vor dem Senden protokolliert, Abschluss danach" gleich "$(sql "SELECT (SELECT MAX(seq) FROM #_ma_protokoll WHERE art='export') < (SELECT MAX(seq) FROM #_ma_protokoll WHERE art='export_fertig')")" 1
	api ma-admin POST verwaltung/halt/vorschau '{"filter":{"suche":"Gehaltsrunde"}}'
	api ma-admin GET "verwaltung/protokoll?art=halt_vorschau"
	pruefe "Nr. 47: Halt-Vorschau protokolliert (Suchwort)" enthaelt "$BODY" 'Gehaltsrunde'
	pruefe "Kette und Abgleich nach allen Angriffen wieder ok" gleich "$(abgleich)" ok
}

# PHP auf der SQLite-Datei der Instanz mit der Kette-Klasse der App: $p (PDO), $t (Tabellenpräfix), $a (weitere Argumente),
# $sig(hash) = Signatur wie die App sie bildet (Schlüssel aus `secret` der config.php; nur wer die config.php lesen kann)
db_php() {
	local data dbn pref code=$1; shift
	data=$(occ "$INST" config:system:get datadirectory); dbn=$(occ "$INST" config:system:get dbname)
	pref=$(occ "$INST" config:system:get dbtableprefix 2>/dev/null)
	install -m 644 "$HIER/../../lib/Service/Kette.php" /tmp/ma-s3-kette.php
	sudo -u nc php -r 'require "/tmp/ma-s3-kette.php"; use OCA\MailArchiv\Service\Kette; $p=new PDO("sqlite:".$argv[1]); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $p->setAttribute(PDO::ATTR_TIMEOUT, 30); $t=$argv[2];
		$CONFIG=[]; include $argv[3]."/config/config.php"; $K=hash_hmac("sha256","nh-mailarchiv-protokoll-v1",$CONFIG["secret"],true); $sig=fn(string $h): string => hash_hmac("sha256",$h,$K); unset($CONFIG);
		$a=array_slice($argv,4); '"$code" "$data/${dbn:-owncloud}.db" "${pref:-oc_}" "$NCP" "$@"
	rm -f /tmp/ma-s3-kette.php
}
# Angriff „eine alte Zeile ändern und nur ihren eigenen Hash neu rechnen“ (ohne config.php, Signatur bleibt alt): zeile_umschreiben <seq> '<PHP auf $d>'
zeile_umschreiben() {
	db_php '$s=$p->prepare("SELECT * FROM {$t}ma_protokoll WHERE seq=?"); $s->execute([$a[0]]); $z=$s->fetch(PDO::FETCH_ASSOC); $d=json_decode($z["daten"],true); eval($a[1]);
		$h=Kette::hash($z["vorher"],(int)$z["seq"],(int)$z["zeit"],$z["art"],$z["akteur"],$z["bezug"],$d);
		$p->prepare("UPDATE {$t}ma_protokoll SET daten=?, hash=? WHERE seq=?")->execute([Kette::json($d),$h,$a[0]]);' "$1" "$2"
}
# Eintrag sauber verkettet und signiert anhängen (wie ein Abbruch ihn hinterlassen hätte, oder ein Angreifer mit der
# config.php): anhaengen <art> <bezug> <json> [Sekunden zurück]
anhaengen() {
	db_php '$k=$p->query("SELECT seq,hash FROM {$t}ma_protokoll ORDER BY seq DESC LIMIT 1")->fetch(PDO::FETCH_NUM); $seq=(int)$k[0]+1; $d=json_decode($a[2],true); $z=time()-(int)($a[3]??0); $b=$a[1]===""?null:$a[1];
		$h=Kette::hash($k[1],$seq,$z,$a[0],"system",$b,$d);
		$p->prepare("INSERT INTO {$t}ma_protokoll (seq,zeit,art,akteur,bezug,daten,vorher,hash,sig) VALUES (?,?,?,?,?,?,?,?,?)")->execute([$seq,$z,$a[0],"system",$b,Kette::json($d),$k[1],$h,$sig($h)]);' "$1" "$2" "$3" "${4:-0}"
}
# Dasselbe ohne Signatur: Angreifer, der nur in die Datenbank schreiben kann (Sicherheit-4 Nr. 94)
anhaengen_ohne_sig() {
	db_php '$k=$p->query("SELECT seq,hash FROM {$t}ma_protokoll ORDER BY seq DESC LIMIT 1")->fetch(PDO::FETCH_NUM); $seq=(int)$k[0]+1; $d=json_decode($a[2],true); $z=time(); $b=$a[1]===""?null:$a[1];
		$p->prepare("INSERT INTO {$t}ma_protokoll (seq,zeit,art,akteur,bezug,daten,vorher,hash,sig) VALUES (?,?,?,?,?,?,?,?,?)")->execute([$seq,$z,$a[0],"system",$b,Kette::json($d),$k[1],Kette::hash($k[1],$seq,$z,$a[0],"system",$b,$d),hash("sha256",$k[1])]);' "$1" "$2" "$3"
}
# Zeile nachträglich signieren (Testaufräumen nach einem Angriff ohne Signatur): signieren_seq <seq>
signieren_seq() {
	db_php '$s=$p->prepare("SELECT hash FROM {$t}ma_protokoll WHERE seq=?"); $s->execute([$a[0]]); $h=$s->fetchColumn(); $p->prepare("UPDATE {$t}ma_protokoll SET sig=? WHERE seq=?")->execute([$sig($h),$a[0]]);' "$1"
}
# Grund der letzten zurückgenommenen Löschung einer Mail
abbruch_grund() { sql "SELECT json_extract(daten,'\$.grund') FROM #_ma_protokoll WHERE art='loeschung_abgebrochen' AND json_extract(daten,'\$.mail')=$1 ORDER BY seq DESC LIMIT 1"; }
# Feld aus dem letzten Prüf-Eintrag
letzte_pruefung() { sql "SELECT json_extract(daten,'\$.$1') FROM #_ma_protokoll WHERE art='pruefung' ORDER BY seq DESC LIMIT 1"; }
kette_zeile() { occ "$INST" mailarchiv:pruefen 2>&1 | grep '^Protokollkette'; }
# Ordner der Merker außerhalb der Datenbank (Hochwasser, Erst-Signatur) in den App-Daten
merker_ordner() { echo "$(occ "$INST" config:system:get datadirectory)/appdata_$(occ "$INST" config:system:get instanceid)/mailarchiv/integritaet"; }
# Stand einer Installation vor der ersten Signatur (0.4.0) nachstellen: Signaturen leer, Merker und Hochwasser weg. Das
# geht nur mit Zugriff auf die App-Daten (Test); wer nur die Datenbank ändern kann, erreicht diesen Zustand nicht.
frisch_simulieren() {
	rm -f "$(merker_ordner)/kette-hoch.json" "$(merker_ordner)/signiert.json"
	occ "$INST" files:scan-app-data mailarchiv >/dev/null 2>&1
	occ "$INST" config:app:delete mailarchiv hochwasser_an >/dev/null 2>&1
	sql "UPDATE #_ma_protokoll SET sig=NULL" >/dev/null
}
# Ganzes Protokoll sichern und zurückspielen (Aufräumen nach Angriffen, die Zeilen löschen oder einfügen)
prot_sichern() { sql "DROP TABLE IF EXISTS s5_prot" >/dev/null; sql "CREATE TABLE s5_prot AS SELECT * FROM #_ma_protokoll" >/dev/null; }
prot_zurueck() { sql "DELETE FROM #_ma_protokoll" >/dev/null; sql "INSERT INTO #_ma_protokoll SELECT * FROM s5_prot" >/dev/null; sql "DROP TABLE s5_prot" >/dev/null; }
# Grund der letzten Löschsperre und der letzten verweigerten Löschung einer Mail
sperre_grund() { sql "SELECT json_extract(daten,'\$.grund') FROM #_ma_protokoll WHERE art='loeschung_gesperrt' ORDER BY seq DESC LIMIT 1"; }
verweigert_grund() { sql "SELECT json_extract(daten,'\$.grund') FROM #_ma_protokoll WHERE art='loeschung_verweigert' AND json_extract(daten,'\$.mail')=$1 ORDER BY seq DESC LIMIT 1"; }

# Sicherheit-3: jeder Befund zu mailarchiv als nachgestellter Angriff (läuft nach sicherheit_2, Plus an)
sicherheit_3() {
	echo "== Sicherheit-3 (Angriffe nachgestellt)"
	local PA PB A K M S F Y X H N i ANT JETZT HALTE PR
	lokal_an
	PA=$(cat "$D/postfach-anna"); PB=$(cat "$D/postfach-ben")
	A=$(imap_pw anna@example.test)
	JETZT=$(date +%s)
	if [ "$(occ "$INST" config:system:get dbtype)" != sqlite3 ]; then echo "  (nur mit SQLite: Datenbank-Angriffe übersprungen)"; return 0; fi

	# Nr. 75: alte Protokollzeile ändern und ihren Hash neu rechnen – die tägliche Prüfung geht die ganze Kette durch
	K=$(sql "SELECT MIN(seq) FROM #_ma_protokoll WHERE art='archiviert'")
	sql "DROP TABLE IF EXISTS s3_zeile" >/dev/null; sql "CREATE TABLE s3_zeile AS SELECT * FROM #_ma_protokoll WHERE seq=$K" >/dev/null
	zeile_umschreiben "$K" '$d["frist_bis"]=1000;'
	local L1 L2; L1=$(kette_zeile); L2=$(kette_zeile)
	pruefe "Nr. 75: geänderte alte Zeile fällt nach spätestens zwei täglichen Läufen auf (ohne --voll)" enthaelt "$L1 $L2" 'Protokollkette: ABWEICHUNG'
	sql "UPDATE #_ma_protokoll SET daten=(SELECT daten FROM s3_zeile), hash=(SELECT hash FROM s3_zeile) WHERE seq=$K" >/dev/null
	pruefe "Nr. 75: nach dem Zurücksetzen Kette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'

	# Nr. 75: Frist im Anlage-Eintrag samt eigenem Hash und in der Tabelle verkürzt – Löschen prüft den Nachfolger
	M=$(sql "SELECT id FROM #_ma_mail WHERE geloescht_am IS NULL AND halt=0 AND frist_bis IS NOT NULL AND index_stand IN (1,2) ORDER BY id LIMIT 1")
	K=$(sql "SELECT seq FROM #_ma_protokoll WHERE art IN ('archiviert','importiert') AND json_extract(daten,'\$.mail')=$M")
	F=$(sql "SELECT frist_bis FROM #_ma_mail WHERE id=$M")
	sql "DROP TABLE IF EXISTS s3_zeile" >/dev/null; sql "CREATE TABLE s3_zeile AS SELECT * FROM #_ma_protokoll WHERE seq=$K" >/dev/null
	zeile_umschreiben "$K" '$d["frist_bis"]=1000;'
	sql "UPDATE #_ma_mail SET frist_bis=1000 WHERE id=$M" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-3 Test"}'
	pruefe "Nr. 75: Löschen gesperrt, solange die Kette abweicht (Sicherheit-5 Nr. 117 a)" gleich "$CODE/$(j fehler)/$(j grund)" 409/loeschen_gesperrt/kette_fehler
	pruefe "Nr. 75: Mail mit umgeschriebenem Anlage-Eintrag wird nicht gelöscht" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$M AND geloescht_am IS NULL")" 1
	pruefe "Nr. 75: Sperre protokolliert (kette_fehler)" gleich "$(sperre_grund)" kette_fehler
	sql "UPDATE #_ma_protokoll SET daten=(SELECT daten FROM s3_zeile), hash=(SELECT hash FROM s3_zeile) WHERE seq=$K" >/dev/null
	sql "UPDATE #_ma_mail SET frist_bis=$F WHERE id=$M" >/dev/null
	sql "DROP TABLE s3_zeile" >/dev/null

	# Nr. 78: Abgleich läuft in Fenstern durch und merkt sich den vollständigen Durchlauf
	pruefe "Nr. 78: Abgleich ok" gleich "$(abgleich)" ok
	pruefe "Nr. 78: vollständiger Durchlauf im Prüf-Eintrag vermerkt" gleich "$(letzte_pruefung abgleich_fertig)" 1

	# Nr. 76 und 23: Altbestand ohne Anlage-Eintrag (Grabstein, Import aus alter Version) – Übernahme per Migration
	S=$(printf 'd%.0s' $(seq 64))
	X=$(( $(sql "SELECT MAX(id) FROM #_ma_mail") + 1 ))
	sql "DROP TABLE IF EXISTS s3_mail" >/dev/null; sql "CREATE TABLE s3_mail AS SELECT * FROM #_ma_mail WHERE id=$M" >/dev/null
	sql "UPDATE s3_mail SET id=$X, sha256='$S', speicher_schluessel='alt/$S', msgid_hash=NULL, quelle=NULL, halt=0, geloescht_am=$JETZT, betreff=NULL, absender=NULL, absender_name=NULL, empfaenger_kurz=NULL" >/dev/null
	sql "INSERT INTO #_ma_mail SELECT * FROM s3_mail" >/dev/null; sql "DROP TABLE s3_mail" >/dev/null
	anhaengen importiert "$S" '{"groesse":1}'
	pruefe "Nr. 76: Altbestand ohne Anlage-Eintrag fällt auf" enthaelt "$(abgleich)" "Mail $X: ohne_protokoll"
	# Übernahme gibt es nur bei der einmaligen Erst-Signatur (Sicherheit-5 Nr. 109): Installation vor 0.4.1 nachstellen
	frisch_simulieren
	occ "$INST" migrations:execute mailarchiv 1005Date20261224000000 >/dev/null 2>&1
	pruefe "Nr. 76: Erst-Signatur einer frischen Installation signiert alles" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE sig IS NULL")" 0
	pruefe "Nr. 76: nach der Übernahme ist der Abgleich ok" gleich "$(abgleich)" ok
	pruefe "Nr. 76: Übernahme protokolliert (gelöscht)" gleich "$(sql "SELECT json_extract(daten,'\$.geloescht') FROM #_ma_protokoll WHERE art='bestand_uebernommen' AND json_extract(daten,'\$.mail')=$X")" 1
	pruefe "Nr. 23: Herkunft aus dem alten Import-Eintrag nachgetragen" gleich "$(sql "SELECT quelle FROM #_ma_mail WHERE id=$X")" import
	pruefe "Nr. 23: abgerufene Mails ohne Herkunft gelten als Abruf" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE quelle IS NULL")" 0
	occ "$INST" migrations:execute mailarchiv 1005Date20261224000000 >/dev/null 2>&1
	pruefe "Nr. 76: zweiter Lauf übernimmt nichts doppelt" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE art='bestand_uebernommen' AND json_extract(daten,'\$.mail')=$X")" 1

	# Nr. 77: Mail ohne Index – sichtbar, wird später wiederholt, zuletzt gemeldet, einzeln löschbar
	Y=$(sql "SELECT id FROM #_ma_mail WHERE betreff='Aussen S2' AND geloescht_am IS NULL")
	sql "UPDATE #_ma_mail SET index_stand=0, index_versuche=2, index_runden=0 WHERE id=$Y" >/dev/null
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	pruefe "Nr. 77: abgebrochene Mail steht auf 9" gleich "$(sql "SELECT index_stand FROM #_ma_mail WHERE id=$Y")" 9
	api ma-admin GET verwaltung/uebersicht
	pruefe "Nr. 77: Übersicht zählt sie" mind "$(j index_fehler)" 1
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	pruefe "Nr. 77: vor dem Abstand kein neuer Versuch" gleich "$(sql "SELECT index_stand FROM #_ma_mail WHERE id=$Y")" 9
	sql "UPDATE #_ma_mail SET index_versuch_am=$((JETZT - 7 * 3600)) WHERE id=$Y" >/dev/null
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	pruefe "Nr. 77: nach dem Abstand neu versucht und indexiert (Runde 2)" gleich "$(sql "SELECT index_stand IN (1,2), index_runden FROM #_ma_mail WHERE id=$Y")" '1|1'
	sql "UPDATE #_ma_mail SET index_stand=0, index_versuche=2, index_runden=3 WHERE id=$Y" >/dev/null
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	pruefe "Nr. 77: nach der letzten Runde bleibt Stand 9" gleich "$(sql "SELECT index_stand FROM #_ma_mail WHERE id=$Y")" 9
	pruefe "Nr. 77: Admins bekommen eine Meldung" mind "$(sql "SELECT COUNT(*) FROM #_notifications WHERE app='mailarchiv' AND object_id='index_fehler:stand' AND user='ma-admin'")" 1
	api ma-anna POST "mails/$Y/loeschantrag" '{"grund":"Art. 17 DSGVO (Test)"}'
	ANT=$(j antrag)
	api ma-admin POST "verwaltung/loeschantraege/$ANT" '{"freigeben":true}'
	pruefe "Nr. 77: mit laufendem Volltext-Hold bleibt sie (Treffer unbekannt)" gleich "$(j ergebnis)/$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$Y AND geloescht_am IS NULL")" nicht_moeglich/1
	# Holds ordentlich aufheben (in der Tabelle allein sperrt es seit Sicherheit-5 Nr. 110 b das Löschen) und danach gleich
	# wieder anlegen
	HALTE=$(sql "SELECT id FROM #_ma_halt WHERE aufgehoben_am IS NULL")
	sql "DROP TABLE IF EXISTS s3_halt" >/dev/null; sql "CREATE TABLE s3_halt AS SELECT * FROM #_ma_halt WHERE aufgehoben_am IS NULL" >/dev/null
	for H in $HALTE; do
		api ma-admin POST "verwaltung/halt/$H/aufheben" '{"grund":"Test Nr. 77"}'
		api ma-verwalter POST "verwaltung/halt/$H/aufhebung" '{"freigeben":true}'
	done
	api ma-anna POST "mails/$Y/loeschantrag" '{"grund":"Art. 17 DSGVO (Test)"}'
	ANT=$(j antrag)
	api ma-admin POST "verwaltung/loeschantraege/$ANT" '{"freigeben":true}'
	pruefe "Nr. 77: ohne Volltext-Hold einzeln zu zweit löschbar" gleich "$(j ergebnis)" geloescht
	for H in $HALTE; do api ma-admin POST verwaltung/halt "$(sql "SELECT json_object('name',name,'grund',grund,'filter',json(filter)) FROM s3_halt WHERE id=$H")"; done
	sql "DROP TABLE s3_halt" >/dev/null
	pruefe "Nr. 77: Holds wieder aktiv" gleich "$(sql "SELECT COUNT(*) FROM #_ma_halt WHERE aufgehoben_am IS NULL")" "$(printf '%s\n' $HALTE | grep -c .)"

	# Nr. 79: Abbruch zwischen Löscheintrag und Grabstein – die Prüfung holt die Löschung nach (Frist abgelaufen und
	# protokolliert, wie es nach einer echten Frist-Löschung wäre; Sicherheit-4 Nr. 94 prüft das frisch)
	M=$(sql "SELECT m.id FROM #_ma_mail m WHERE m.geloescht_am IS NULL AND m.halt=0 AND m.index_stand IN (1,2) AND NOT EXISTS (SELECT 1 FROM #_ma_protokoll p WHERE json_extract(p.daten,'\$.mail')=m.id AND json_extract(p.daten,'\$.frist_bis') IS NOT NULL) ORDER BY (m.betreff='Import S2') DESC, m.id LIMIT 1")
	S=$(sql "SELECT sha256 FROM #_ma_mail WHERE id=$M")
	anhaengen klasse "$S" "{\"mail\":$M,\"klasse\":null,\"frist_bis\":$((JETZT - 100))}"
	sql "UPDATE #_ma_mail SET frist_bis=$((JETZT - 100)) WHERE id=$M" >/dev/null
	anhaengen geloescht "$S" "{\"mail\":$M,\"grund\":\"frist\"}"
	pruefe "Nr. 79: abgebrochene Löschung nachgeholt, Abgleich ok" gleich "$(abgleich)" ok
	pruefe "Nr. 79: Mail ist jetzt gelöscht (Grabstein)" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$M AND geloescht_am IS NOT NULL")" 1
	M=$(sql "SELECT id FROM #_ma_mail WHERE halt>0 AND geloescht_am IS NULL ORDER BY id LIMIT 1")
	anhaengen geloescht "$(sql "SELECT sha256 FROM #_ma_mail WHERE id=$M")" "{\"mail\":$M,\"grund\":\"frist\"}"
	pruefe "Nr. 79: steht die Mail unter Hold, wird die Löschung zurückgenommen" gleich "$(abgleich)/$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$M AND geloescht_am IS NULL")" ok/1

	# Nr. 79: Suchwörter nur für echte Admins, Schalter nur für echte Admins, Drossel und keine Meldungsflut
	api ma-verwalter GET "verwaltung/protokoll?art=halt_vorschau"
	pruefe "Nr. 79: delegierter Verwalter sieht das Suchwort nicht" fehlt "$BODY" 'Gehaltsrunde'
	pruefe "Nr. 79: … sondern „verborgen“" enthaelt "$BODY" 'verborgen'
	api ma-admin GET "verwaltung/protokoll?art=halt_vorschau"
	pruefe "Nr. 79: echter Admin sieht es" enthaelt "$BODY" 'Gehaltsrunde'
	api ma-verwalter PUT verwaltung/einstellungen '{"einstellungen":{"anker_an":false}}'
	pruefe "Nr. 79: Verwalter schaltet den Zeitanker nicht ab → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	PR=$(sql "SELECT MAX(id) FROM #_ma_pruefer")
	api ma-verwalter PUT "verwaltung/pruefer/$PR/ausnahmen" '{"mails":[1]}'
	pruefe "Nr. 79: Verwalter setzt keine Prüfer-Ausnahmen → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	for i in $(seq 1 31); do api ma-admin PUT "verwaltung/postfaecher/$PA/zugriffe" '{"zugriffe":[{"art":"nutzer","wer":"ma-anna"}]}'; [ "$CODE" = 429 ] && break; done
	pruefe "Nr. 79: Zuweisungen gedrosselt (429)" gleich "$CODE" 429
	pruefe "Nr. 79: Betroffene hat eine Meldung, nicht 30" gleich "$(sql "SELECT COUNT(*) FROM #_notifications WHERE app='mailarchiv' AND object_id='zuweisung:$PA' AND user='ma-anna'")" 1
	sql "DELETE FROM #_ratelimit_entries" >/dev/null 2>&1

	# Nr. 8: nur echte Admins vergeben Zugriffe, auch beim Anlegen und über Journal-Kennungen
	N=$(sql "SELECT COUNT(*) FROM #_ma_postfach")
	api ma-verwalter POST verwaltung/postfaecher '{"postfach":{"art":"import","name":"S3 Verwalter"},"zugriffe":[{"art":"nutzer","wer":"ma-fremd"}]}'
	pruefe "Nr. 8: Verwalter legt Postfach mit Zugriff an → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin
	pruefe "Nr. 8: … und es entsteht kein Postfach" gleich "$(sql "SELECT COUNT(*) FROM #_ma_postfach")" "$N"
	api ma-verwalter PUT verwaltung/kennungen '{"kennungen":[{"nutzer":"ma-fremd","adresse":"anna@example.test"}]}'
	pruefe "Nr. 8: Verwalter vergibt Journal-Kennung → 403 nur_admin" gleich "$CODE/$(j fehler)" 403/nur_admin

	# Nr. 10: Legal Hold nach Zeitraum fasst auch Mails mit gefälschtem Date (Eingang/Archivierung im Zeitraum)
	X=$(sql "SELECT id FROM #_ma_mail WHERE betreff='Altdatum S2' AND geloescht_am IS NULL")
	[ -n "$X" ] || X=$(sql "SELECT id FROM #_ma_mail WHERE datum < 1200000000 AND geloescht_am IS NULL ORDER BY id DESC LIMIT 1")
	api ma-admin POST verwaltung/halt "{\"name\":\"S3 Zeitraum\",\"grund\":\"Sicherheit-3 (Test)\",\"filter\":{\"von\":$((JETZT - 86400)),\"bis\":$((JETZT + 86400))}}"
	H=$(j id)
	pruefe "Nr. 10: Mail mit Date 2005, heute archiviert, liegt im Hold" mind "$(sql "SELECT halt FROM #_ma_mail WHERE id=$X")" 1
	api ma-admin POST "verwaltung/halt/$H/aufheben" '{"grund":"Test beendet"}'
	api ma-verwalter POST "verwaltung/halt/$H/aufhebung" '{"freigeben":true}'

	# Nr. 22: gelöschte Revisor-Gruppe wird aus der Einstellung entfernt
	occ "$INST" group:add ma-revtest >/dev/null 2>&1
	api ma-admin PUT verwaltung/einstellungen '{"einstellungen":{"revisor_gruppe":"ma-revtest"}}'
	occ "$INST" group:delete ma-revtest >/dev/null 2>&1
	pruefe "Nr. 22: Revisor-Gruppe nach dem Löschen leer" gleich "$(occ "$INST" config:app:get mailarchiv revisor_gruppe)" ''
	occ "$INST" group:add ma-revtest >/dev/null 2>&1
	pruefe "Nr. 22: gleichnamige neue Gruppe bekommt keine Revisor-Rechte" gleich "$(occ "$INST" config:app:get mailarchiv revisor_gruppe)" ''
	occ "$INST" group:delete ma-revtest >/dev/null 2>&1
	api ma-admin PUT verwaltung/einstellungen '{"einstellungen":{"revisor_gruppe":"ma-revision"}}'

	# Gesamtprüfung C: zweiter Import einer anderen Datei mit gleichem Namen – alle Mails sichtbar
	local IMP2 V1 V2
	IMP2=$(sql "SELECT id FROM #_ma_postfach WHERE art='import' ORDER BY id DESC LIMIT 1")
	mkdir -p /tmp/ma-s3-a /tmp/ma-s3-b
	for t in a b; do
		printf 'From - Mon Dec  7 10:00:00 2026\nFrom: Import <imp@example.test>\nTo: anna@example.test\nSubject: Gleichname %s1\nDate: Mon, 7 Dec 2026 10:00:00 +0100\nMessage-ID: <gleich-%s1@example.test>\n\nErste Mail %s.\n\nFrom - Mon Dec  7 10:01:00 2026\nFrom: Import <imp@example.test>\nTo: anna@example.test\nSubject: Gleichname %s2\nDate: Mon, 7 Dec 2026 10:01:00 +0100\nMessage-ID: <gleich-%s2@example.test>\n\nZweite Mail %s.\n' "$t" "$t" "$t" "$t" "$t" "$t" > "/tmp/ma-s3-$t/gleich.mbox"
		chmod 755 "/tmp/ma-s3-$t"; chmod 644 "/tmp/ma-s3-$t/gleich.mbox"
		occ "$INST" mailarchiv:import "$IMP2" "/tmp/ma-s3-$t/gleich.mbox" >/dev/null 2>&1
	done
	rm -rf /tmp/ma-s3-a /tmp/ma-s3-b
	occ "$INST" mailarchiv:index >/dev/null 2>&1
	V1=$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE betreff LIKE 'Gleichname %'")
	V2=$(sql "SELECT COUNT(DISTINCT v.mail_id) FROM #_ma_vorkommen v JOIN #_ma_mail m ON m.id=v.mail_id WHERE m.betreff LIKE 'Gleichname %'")
	pruefe "Gesamtprüfung C: vier Mails aus zwei gleichnamigen Dateien, alle mit Vorkommen" gleich "$V1/$V2" 4/4
	pruefe "Gesamtprüfung C: alle vier in der Suche" gleich "$(gesamt ma-anna q=Gleichname)" 4

	# Nr. 51: anderer Server mit gleichem Benutzernamen ist ein anderes Konto
	api ma-admin PUT "verwaltung/postfaecher/$PA" "{\"postfach\":{\"host\":\"127.0.0.1\",\"passwort\":\"$A\"}}"
	pruefe "Nr. 51: Serverwechsel bei Postfach mit Mails → 400 identitaet" gleich "$CODE/$(j fehler)" 400/identitaet

	pruefe "Kette und Abgleich nach allen Angriffen wieder ok" gleich "$(abgleich)" ok
	pruefe "Protokollkette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'
}

siegel_zeile() { occ "$INST" mailarchiv:pruefen 2>&1 | grep '^Siegel'; }

# Sicherheit-4: jeder Befund zu mailarchiv als nachgestellter Angriff (läuft nach sicherheit_3, Plus an)
sicherheit_4() {
	echo "== Sicherheit-4 (Angriffe nachgestellt)"
	local M S K N X H SEQ TAG DATEI AUS JETZT
	lokal_an
	JETZT=$(date +%s)
	if [ "$(occ "$INST" config:system:get dbtype)" != sqlite3 ]; then echo "  (nur mit SQLite: Datenbank-Angriffe übersprungen)"; return 0; fi

	pruefe "Nr. 94: jeder Protokolleintrag ist signiert (Erst-Signatur und jeder neue Eintrag)" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE sig IS NULL OR sig=''")" 0
	pruefe "Kette vor den Angriffen ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'

	# Nr. 94 a: nur mit Schreibzugriff auf die Datenbank „geloescht“ für eine Mail mit laufender Frist anhängen
	M=$(sql "SELECT id FROM #_ma_mail WHERE geloescht_am IS NULL AND halt=0 AND (frist_bis IS NULL OR frist_bis > $JETZT) AND index_stand IN (1,2) ORDER BY id LIMIT 1")
	S=$(sql "SELECT sha256 FROM #_ma_mail WHERE id=$M")
	anhaengen_ohne_sig geloescht "$S" "{\"mail\":$M,\"grund\":\"frist\"}"
	SEQ=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	AUS=$(occ "$INST" mailarchiv:pruefen 2>&1)
	pruefe "Nr. 94: Löscheintrag ohne gültige Signatur – Kette meldet die Abweichung" enthaelt "$AUS" 'Protokollkette: ABWEICHUNG'
	pruefe "Nr. 94: … und die Mail wird nicht nachgelöscht" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$M AND geloescht_am IS NULL")" 1

	# Nr. 94 b: derselbe Eintrag mit gültiger Signatur (Angreifer mit config.php, oder ein echter Abbruch) – Frist läuft
	signieren_seq "$SEQ"
	sql "DELETE FROM #_notifications WHERE app='mailarchiv' AND object_id LIKE 'abweichung:%'" >/dev/null
	pruefe "Nr. 94: signierter Löscheintrag bei laufender Frist wird zurückgenommen, Abgleich ok" gleich "$(abgleich)" ok
	pruefe "Nr. 94: … Mail und Datei bleiben" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$M AND geloescht_am IS NULL")" 1
	pruefe "Nr. 94: … Grund im Protokoll: frist" gleich "$(abbruch_grund "$M")" frist
	pruefe "Nr. 94: … Admins bekommen eine Meldung" mind "$(sql "SELECT COUNT(*) FROM #_notifications WHERE app='mailarchiv' AND object_id LIKE 'abweichung:%' AND user='ma-admin'")" 1

	# Nr. 94 c/d: Einzel-Löschung ohne Freigabe durch eine zweite Person; Eintrag älter als 24 Stunden
	anhaengen geloescht "$S" "{\"mail\":$M,\"grund\":\"einzeln\"}"
	pruefe "Nr. 94: „einzeln“ ohne Freigabe wird nicht nachgeholt" gleich "$(abgleich)/$(abbruch_grund "$M")" ok/ohne_freigabe
	anhaengen geloescht "$S" "{\"mail\":$M,\"grund\":\"frist\"}" 90000
	pruefe "Nr. 94: Löscheintrag älter als 24 Stunden wird nicht nachgeholt" gleich "$(abgleich)/$(abbruch_grund "$M")" ok/zu_alt
	pruefe "Nr. 94: Mail nach allen Versuchen noch da" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$M AND geloescht_am IS NULL")" 1

	# Nr. 106: Startpunkt der rollierenden Prüfung in der App-Konfiguration vorsetzen – wirkt nicht mehr
	N=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	occ "$INST" config:app:set mailarchiv kette_lauf_ab --value="$N" --type=integer >/dev/null
	K=$(sql "SELECT MIN(seq) FROM #_ma_protokoll WHERE art='archiviert'")
	sql "DROP TABLE IF EXISTS s4_zeile" >/dev/null; sql "CREATE TABLE s4_zeile AS SELECT * FROM #_ma_protokoll WHERE seq=$K" >/dev/null
	zeile_umschreiben "$K" '$d["frist_bis"]=1000;'
	pruefe "Nr. 106: vorgesetzter Startpunkt wirkt nicht – die erste Prüfung findet die alte Zeile" enthaelt "$(kette_zeile)" 'Protokollkette: ABWEICHUNG'
	# … auch kein gefälschter (unsignierter) Prüf-Eintrag mit Fortsetzung „ganz hinten“
	anhaengen_ohne_sig pruefung '' '{"kette_fertig":false,"kette_weiter":999999,"abgleich_fertig":false,"abgleich_weiter":999999}'
	X=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	occ "$INST" mailarchiv:pruefen >/dev/null 2>&1
	pruefe "Nr. 106: gefälschter Prüf-Eintrag verschiebt den Start nicht (ganze Kette geprüft)" mind "$(letzte_pruefung kette_geprueft)" "$((X - 5))"
	sql "UPDATE #_ma_protokoll SET daten=(SELECT daten FROM s4_zeile), hash=(SELECT hash FROM s4_zeile) WHERE seq=$K" >/dev/null
	signieren_seq "$X"
	# Nr. 106: mehr als 100 Fehler zählen nicht als vollständiger Durchlauf
	X=$(sql "SELECT MIN(seq) FROM #_ma_protokoll")
	sql "DROP TABLE IF EXISTS s4_sig" >/dev/null; sql "CREATE TABLE s4_sig AS SELECT seq, sig FROM #_ma_protokoll WHERE seq < $((X + 105))" >/dev/null
	sql "UPDATE #_ma_protokoll SET sig='kaputt' WHERE seq < $((X + 105))" >/dev/null
	occ "$INST" mailarchiv:pruefen >/dev/null 2>&1
	pruefe "Nr. 106: über 100 Fehler – der Durchlauf gilt nicht als vollständig" gleich "$(letzte_pruefung kette_fertig)" 0
	pruefe "Nr. 106: … die nächste Prüfung setzt dahinter fort" mind "$(letzte_pruefung kette_weiter)" "$((X + 100))"
	sql "UPDATE #_ma_protokoll SET sig=(SELECT s.sig FROM s4_sig s WHERE s.seq=#_ma_protokoll.seq) WHERE seq IN (SELECT seq FROM s4_sig)" >/dev/null
	sql "DROP TABLE s4_sig" >/dev/null
	kette_zeile >/dev/null
	pruefe "Nr. 106: nach dem Zurücksetzen Kette wieder ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'
	# Nr. 106: die Erst-Signatur prüft die Kette vorher – bei gebrochener Kette wird nichts signiert oder übernommen
	# (frische Installation nachgestellt; eine schon signierte signiert nie wieder, Sicherheit-5 Nr. 109)
	frisch_simulieren
	N=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	zeile_umschreiben "$K" '$d["frist_bis"]=1000;'
	occ "$INST" migrations:execute mailarchiv 1005Date20261224000000 >/dev/null 2>&1
	pruefe "Nr. 106: Erst-Signatur über gebrochener Kette signiert nichts" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE seq<=$N AND sig IS NOT NULL")" 0
	pruefe "Nr. 106: … und vermerkt den Abbruch" gleich "$(sql "SELECT json_extract(daten,'\$.kette_ok') || json_extract(daten,'\$.zustand') FROM #_ma_protokoll WHERE art='bestand_migration' ORDER BY seq DESC LIMIT 1")" 0kette_gebrochen
	sql "UPDATE #_ma_protokoll SET daten=(SELECT daten FROM s4_zeile), hash=(SELECT hash FROM s4_zeile) WHERE seq=$K" >/dev/null
	sql "DROP TABLE s4_zeile" >/dev/null
	# Sicherheit-5 Nr. 117 b: die abgebrochene Erst-Signatur nach der Klärung per occ beenden
	AUS=$(occ "$INST" mailarchiv:signieren 2>&1)
	pruefe "Sicherheit-5 Nr. 117 b: occ mailarchiv:signieren setzt die abgebrochene Erst-Signatur fort" enthaelt "$AUS" 'Zustand: fortgesetzt'
	pruefe "Sicherheit-5 Nr. 117 b: … danach ist alles signiert" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE sig IS NULL")" 0
	pruefe "Sicherheit-5 Nr. 117 b: … und ein weiterer Lauf tut nichts" enthaelt "$(occ "$INST" mailarchiv:signieren 2>&1)" 'Zustand: schon'

	# Rest von 18: Siegel-Zeile entfernen, ganze Kette samt Siegeln löschen
	api ma-admin POST verwaltung/integritaet/siegel
	TAG=$(sql "SELECT tag FROM #_ma_siegel ORDER BY id DESC LIMIT 1")
	occ "$INST" mailarchiv:pruefen >/dev/null 2>&1
	DATEI="$(occ "$INST" config:system:get datadirectory)/appdata_$(occ "$INST" config:system:get instanceid)/mailarchiv/integritaet/kette-hoch.json"
	pruefe "Rest von 18: Hochwasser liegt außerhalb der Datenbank" test -s "$DATEI"
	sql "DROP TABLE IF EXISTS s4_siegel" >/dev/null; sql "CREATE TABLE s4_siegel AS SELECT * FROM #_ma_siegel WHERE tag='$TAG'" >/dev/null
	sql "DELETE FROM #_ma_siegel WHERE tag='$TAG'" >/dev/null
	pruefe "Rest von 18: gelöschte Siegel-Zeile fällt auf (signierter Eintrag ohne Zeile)" enthaelt "$(siegel_zeile)" "$TAG"
	sql "INSERT INTO #_ma_siegel SELECT * FROM s4_siegel" >/dev/null; sql "DROP TABLE s4_siegel" >/dev/null
	sql "DROP TABLE IF EXISTS s4_prot" >/dev/null; sql "CREATE TABLE s4_prot AS SELECT * FROM #_ma_protokoll" >/dev/null
	sql "DROP TABLE IF EXISTS s4_siegel" >/dev/null; sql "CREATE TABLE s4_siegel AS SELECT * FROM #_ma_siegel" >/dev/null
	sql "DELETE FROM #_ma_protokoll" >/dev/null; sql "DELETE FROM #_ma_siegel" >/dev/null
	pruefe "Rest von 18: ganz gelöschte Kette meldet nicht „in Ordnung“" enthaelt "$(siegel_zeile)" kette_gekuerzt
	sql "DELETE FROM #_ma_protokoll" >/dev/null; sql "INSERT INTO #_ma_protokoll SELECT * FROM s4_prot" >/dev/null
	sql "DELETE FROM #_ma_siegel" >/dev/null; sql "INSERT INTO #_ma_siegel SELECT * FROM s4_siegel" >/dev/null
	sql "DROP TABLE s4_prot" >/dev/null; sql "DROP TABLE s4_siegel" >/dev/null
	pruefe "Rest von 18: nach dem Zurückspielen Siegel ok" gleich "$(siegel_zeile)" 'Siegel: ok'

	# Rest von 79: Suchwörter und Adressen in den Listen von Holds, Prüferzugängen und Einsichten
	api ma-admin POST verwaltung/halt '{"name":"S4 Suche","grund":"Sicherheit-4 (Test)","filter":{"suche":"Geheimprojekt Nordlicht","adressen":["chef@example.test"]}}'
	H=$(j id)
	api ma-verwalter GET verwaltung/halt
	pruefe "Rest von 79: Verwalter sieht das Suchwort eines Holds nicht" fehlt "$BODY" 'Nordlicht'
	pruefe "Rest von 79: … und keine Adresse, sondern „verborgen“" gleich "$(printf '%s' "$BODY" | grep -c 'chef@example.test')/$(printf '%s' "$BODY" | grep -c verborgen)" 0/1
	api ma-admin GET verwaltung/halt
	pruefe "Rest von 79: echter Admin sieht es" enthaelt "$BODY" 'Nordlicht'
	api ma-verwalter GET verwaltung/pruefer
	pruefe "Rest von 79: Verwalter sieht Adressen der Prüferzugänge nicht" fehlt "$BODY" 'anna@example.test'
	api ma-verwalter GET verwaltung/einsicht
	pruefe "Rest von 79: Verwalter sieht Adressen der Einsichten nicht" fehlt "$BODY" 'ben@example.test'
	api ma-admin POST "verwaltung/halt/$H/aufheben" '{"grund":"Test beendet"}'
	api ma-verwalter POST "verwaltung/halt/$H/aufhebung" '{"freigeben":true}'

	# Nr. 78: „vollständig prüfen“ im Web läuft mit Zeitgrenze, der Rest folgt im täglichen Lauf
	api ma-admin POST verwaltung/integritaet/pruefen '{"voll":true}'
	pruefe "Nr. 78: Web-Prüfung „vollständig“ antwortet" gleich "$CODE" 200
	pruefe "Nr. 78: … Fortsetzung steht im signierten Prüf-Eintrag" gleich "$(letzte_pruefung voll)/$(sql "SELECT sig IS NOT NULL FROM #_ma_protokoll WHERE art='pruefung' ORDER BY seq DESC LIMIT 1")" 1/1

	pruefe "Abgleich nach allen Angriffen ok" gleich "$(abgleich)" ok
	pruefe "Protokollkette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'
	pruefe "Siegel ok" gleich "$(siegel_zeile)" 'Siegel: ok'
}

# Sicherheit-5: jeder Befund zu mailarchiv als nachgestellter Angriff (läuft nach sicherheit_4, Plus an). Angreifer kann in
# die Datenbank schreiben, hat aber weder die config.php noch die App-Daten.
sicherheit_5() {
	echo "== Sicherheit-5 (Angriffe nachgestellt)"
	local A A2 B C H X N RC AUS PB APP DB JETZT ZEHN HALT FB KL AM
	lokal_an
	JETZT=$(date +%s); ZEHN=$((JETZT + 10 * 365 * 86400))
	PB=$(cat "$D/postfach-ben")
	if [ "$(occ "$INST" config:system:get dbtype)" != sqlite3 ]; then echo "  (nur mit SQLite: Datenbank-Angriffe übersprungen)"; return 0; fi
	APP=$(dirname "$(merker_ordner)")
	pruefe "Kette vor den Angriffen ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'
	pruefe "Nr. 109: Merker der Erst-Signatur liegt außerhalb der Datenbank" test -s "$(merker_ordner)/signiert.json"

	# Köder: Mails ohne protokollierte Frist; A bekommt eine echte, abgelaufene Frist (wie nach einer Klassen-Zuordnung)
	A=$(sql "SELECT m.id FROM #_ma_mail m WHERE m.geloescht_am IS NULL AND m.halt=0 AND m.index_stand IN (1,2) AND NOT EXISTS (SELECT 1 FROM #_ma_protokoll p WHERE json_extract(p.daten,'\$.mail')=m.id AND json_extract(p.daten,'\$.frist_bis') IS NOT NULL) ORDER BY (m.betreff LIKE 'Gleichname%') DESC, m.id LIMIT 1")
	A2=$(sql "SELECT m.id FROM #_ma_mail m WHERE m.geloescht_am IS NULL AND m.halt=0 AND m.index_stand IN (1,2) AND m.id<>$A AND NOT EXISTS (SELECT 1 FROM #_ma_protokoll p WHERE json_extract(p.daten,'\$.mail')=m.id AND json_extract(p.daten,'\$.frist_bis') IS NOT NULL) ORDER BY (m.betreff LIKE 'Gleichname%') DESC, m.id LIMIT 1")
	B=$(mail_id ma-anna Mietvertrag)
	H=$(sql "SELECT id FROM #_ma_halt WHERE name='Fall Mietvertrag' AND aufgehoben_am IS NULL ORDER BY id DESC LIMIT 1")
	anhaengen klasse "$(sql "SELECT sha256 FROM #_ma_mail WHERE id=$A")" "{\"mail\":$A,\"klasse\":null,\"frist_bis\":$((JETZT - 100))}"
	sql "UPDATE #_ma_mail SET frist_bis=$((JETZT - 100)) WHERE id=$A" >/dev/null
	pruefe "Köder bereit (zwei Mails ohne Frist, eine Mail im Hold)" test -n "$A" -a -n "$A2" -a -n "$B" -a -n "$H"

	# Nr. 109: Fälschung anhängen (Hold „aufgehoben“), alle Signaturen leeren, Merker in der Datenbank löschen, Migration
	# erneut auslösen. Der signierte Merker außerhalb der Datenbank steht auf „fertig“: nichts wird signiert.
	anhaengen_ohne_sig halt_aufgehoben '' "{\"halt\":$H,\"mails\":1}"
	X=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	sql "DROP TABLE IF EXISTS s5_sig" >/dev/null; sql "CREATE TABLE s5_sig AS SELECT seq, sig FROM #_ma_protokoll" >/dev/null
	sql "UPDATE #_ma_protokoll SET sig=NULL" >/dev/null
	occ "$INST" config:app:delete mailarchiv hochwasser_an >/dev/null 2>&1
	sql "DELETE FROM #_migrations WHERE app='mailarchiv' AND version LIKE '1005%'" >/dev/null
	occ "$INST" migrations:execute mailarchiv 1005Date20261224000000 >/dev/null 2>&1
	pruefe "Nr. 109: erneut ausgelöste Migration signiert nichts, auch nicht die Fälschung" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE sig IS NOT NULL")" 0
	AUS=$(occ "$INST" mailarchiv:signieren 2>&1)
	pruefe "Nr. 109: … ebenso occ mailarchiv:signieren (Zustand schon)" enthaelt "$AUS" 'Zustand: schon'
	AUS=$(occ "$INST" mailarchiv:signieren --alles-neu 2>&1); RC=$?
	pruefe "Nr. 109: Neu-Signieren verweigert, solange nach dem Hochwasser Unsigniertes steht" gleich "$RC/$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE sig IS NOT NULL")" 2/0
	pruefe "Nr. 109: … mit Grund" enthaelt "$AUS" 'unsigniert_nach_hochwasser'
	sql "UPDATE #_ma_protokoll SET sig=(SELECT s.sig FROM s5_sig s WHERE s.seq=#_ma_protokoll.seq)" >/dev/null
	sql "DROP TABLE s5_sig" >/dev/null
	sql "DELETE FROM #_ma_protokoll WHERE seq=$X" >/dev/null
	pruefe "Nr. 109: nach dem Zurücksetzen Kette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'

	# Nr. 123 (Signatur): nach einem geänderten `secret` oder einer zurückgespielten Sicherung alles neu signieren – nur occ
	AUS=$(occ "$INST" mailarchiv:signieren --alles-neu 2>&1); RC=$?
	pruefe "Nr. 123: occ mailarchiv:signieren --alles-neu signiert neu" gleich "$RC" 0
	pruefe "Nr. 123: … protokolliert (neu_signiert)" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE art='neu_signiert' AND akteur='occ'")" 1
	pruefe "Nr. 123: … Kette danach ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'

	# Nr. 110 a: Speicherort der fälligen Mail A auf die Datei der geschützten Mail B gesetzt
	FB="$APP/$(sql "SELECT speicher_schluessel FROM #_ma_mail WHERE id=$B")"
	sql "DROP TABLE IF EXISTS s5_mail" >/dev/null; sql "CREATE TABLE s5_mail AS SELECT id, speicher_schluessel, frist_bis, halt, klasse_id, archiviert_am FROM #_ma_mail WHERE id IN ($A,$A2,$B)" >/dev/null
	sql "UPDATE #_ma_mail SET speicher_schluessel=(SELECT speicher_schluessel FROM #_ma_mail WHERE id=$B) WHERE id=$A" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 110 a: Mail mit fremdem Speicherort wird nicht gelöscht" gleich "$CODE/$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$A AND geloescht_am IS NULL")" 200/1
	pruefe "Nr. 110 a: … Grund speicher_abweichung" gleich "$(verweigert_grund "$A")" speicher_abweichung
	pruefe "Nr. 110 a: … die Datei der geschützten Mail bleibt" test -s "$FB"
	sql "UPDATE #_ma_mail SET speicher_schluessel=(SELECT speicher_schluessel FROM s5_mail WHERE id=$A) WHERE id=$A" >/dev/null
	# Gegenprobe: dieselbe Mail mit echter, abgelaufener Frist und richtigem Speicherort wird gelöscht
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 110: Gegenprobe – fällige Mail mit stimmigen Daten wird gelöscht" gleich "$CODE/$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$A AND geloescht_am IS NOT NULL")" 200/1
	pruefe "Nr. 110: … Datei der Mail im Hold noch da" test -s "$FB"

	# Nr. 110 b: Hold nur in der Tabelle aufgehoben, Mail B aus dem Hold genommen und fällig gemacht
	HALT=$(sql "SELECT halt FROM #_ma_mail WHERE id=$B")
	sql "UPDATE #_ma_halt SET aufgehoben_am=$JETZT WHERE id=$H" >/dev/null
	sql "UPDATE #_ma_mail SET halt=0, frist_bis=$((JETZT - 100)) WHERE id=$B" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 110 b: Hold nur in der Tabelle aufgehoben – Löschen gesperrt" gleich "$CODE/$(j fehler)/$(j grund)" 409/loeschen_gesperrt/halt_abweichung
	pruefe "Nr. 110 b: … Mail im Hold bleibt" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$B AND geloescht_am IS NULL")" 1
	pruefe "Nr. 110 b: … Sperre protokolliert" gleich "$(sperre_grund)" halt_abweichung
	sql "UPDATE #_ma_halt SET aufgehoben_am=NULL WHERE id=$H" >/dev/null
	sql "DROP TABLE IF EXISTS s5_halt" >/dev/null; sql "CREATE TABLE s5_halt AS SELECT filter FROM #_ma_halt WHERE id=$H" >/dev/null
	sql "UPDATE #_ma_halt SET filter='{\"suche\":\"xyz\"}' WHERE id=$H" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 110 b: Filter des Holds in der Tabelle entschärft – Löschen gesperrt" gleich "$CODE/$(j grund)" 409/halt_abweichung
	sql "UPDATE #_ma_halt SET filter=(SELECT filter FROM s5_halt) WHERE id=$H" >/dev/null; sql "DROP TABLE s5_halt" >/dev/null
	sql "DROP TABLE IF EXISTS s5_haltz" >/dev/null; sql "CREATE TABLE s5_haltz AS SELECT * FROM #_ma_halt WHERE id=$H" >/dev/null
	sql "DELETE FROM #_ma_halt WHERE id=$H" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 110 b: Hold-Zeile gelöscht – Löschen gesperrt" gleich "$CODE/$(j grund)" 409/halt_abweichung
	sql "INSERT INTO #_ma_halt SELECT * FROM s5_haltz" >/dev/null; sql "DROP TABLE s5_haltz" >/dev/null
	sql "UPDATE #_ma_mail SET frist_bis=(SELECT frist_bis FROM s5_mail WHERE id=$B) WHERE id=$B" >/dev/null
	# … Index der Mail B geleert und aus dem Hold genommen: vor dem Löschen wird der Index aus der Datei neu gebaut
	sql "DELETE FROM #_ma_treffer WHERE mail_id=$B" >/dev/null
	sql "DROP TABLE IF EXISTS s5_hm" >/dev/null; sql "CREATE TABLE s5_hm AS SELECT * FROM #_ma_halt_mail WHERE mail_id=$B" >/dev/null
	sql "DELETE FROM #_ma_halt_mail WHERE mail_id=$B" >/dev/null
	api ma-anna POST "mails/$B/loeschantrag" '{"grund":"Art. 17 DSGVO (Test)"}'
	api ma-admin POST "verwaltung/loeschantraege/$(j antrag)" '{"freigeben":true}'
	pruefe "Nr. 110 b: Index geleert – Einzel-Löschung findet die Mail im Hold trotzdem" gleich "$(j ergebnis)/$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$B AND geloescht_am IS NULL")" nicht_moeglich/1
	pruefe "Nr. 110 b: … Grund halt" gleich "$(verweigert_grund "$B")" halt
	pruefe "Nr. 110 b: … Index wieder aufgebaut" mind "$(sql "SELECT COUNT(*) FROM #_ma_treffer WHERE mail_id=$B")" 1
	sql "INSERT INTO #_ma_halt_mail SELECT * FROM s5_hm" >/dev/null; sql "DROP TABLE s5_hm" >/dev/null
	sql "UPDATE #_ma_mail SET halt=$HALT WHERE id=$B" >/dev/null

	# Nr. 110 c: Klasse geleert, Archivierungszeit zurückdatiert, Ordner zurückgesetzt – der neue Abruf signiert keine
	# abgelaufene Frist
	C=$(sql "SELECT m.id FROM #_ma_mail m JOIN #_ma_vorkommen v ON v.mail_id=m.id WHERE v.postfach_id=$PB AND m.geloescht_am IS NULL AND m.klasse_id IS NOT NULL ORDER BY m.id LIMIT 1")
	KL=$(sql "SELECT klasse_id FROM #_ma_mail WHERE id=$C"); AM=$(sql "SELECT archiviert_am FROM #_ma_mail WHERE id=$C")
	N=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	sql "UPDATE #_ma_mail SET klasse_id=NULL, archiviert_am=1000 WHERE id=$C" >/dev/null
	sql "UPDATE #_ma_ordner SET letzte_uid=0 WHERE postfach_id=$PB" >/dev/null
	abholen "$PB"
	pruefe "Nr. 110 c: erneuter Abruf läuft" gleich "$CODE" 200
	pruefe "Nr. 110 c: … keine neue, kürzere Frist signiert" gleich "$(sql "SELECT COUNT(*) FROM #_ma_protokoll WHERE seq>$N AND art='klasse' AND json_extract(daten,'\$.mail')=$C AND json_extract(daten,'\$.frist_bis')<$JETZT")" 0
	pruefe "Nr. 110 c: … Frist der Mail läuft weiter" mind "$(sql "SELECT frist_bis FROM #_ma_mail WHERE id=$C")" "$JETZT"
	sql "UPDATE #_ma_mail SET klasse_id=$KL, archiviert_am=$AM WHERE id=$C" >/dev/null

	# Nr. 117 a: spätere Verlängerung aus dem Protokoll gelöscht und die Frist zurückgesetzt – die Lücke sperrt das Löschen
	anhaengen klasse "$(sql "SELECT sha256 FROM #_ma_mail WHERE id=$A2")" "{\"mail\":$A2,\"klasse\":null,\"frist_bis\":$ZEHN}"
	X=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	sql "UPDATE #_ma_mail SET frist_bis=$ZEHN WHERE id=$A2" >/dev/null
	api ma-admin POST verwaltung/integritaet/pruefen '{"voll":false}'
	sql "DROP TABLE IF EXISTS s5_zeile" >/dev/null; sql "CREATE TABLE s5_zeile AS SELECT * FROM #_ma_protokoll WHERE seq=$X" >/dev/null
	sql "DELETE FROM #_ma_protokoll WHERE seq=$X" >/dev/null
	sql "UPDATE #_ma_mail SET frist_bis=$((JETZT - 100)) WHERE id=$A2" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 117 a: gelöschte Verlängerung – Löschen gesperrt" gleich "$CODE/$(j fehler)/$(j grund)" 409/loeschen_gesperrt/kette_fehler
	pruefe "Nr. 117 a: … Mail bleibt" gleich "$(sql "SELECT COUNT(*) FROM #_ma_mail WHERE id=$A2 AND geloescht_am IS NULL")" 1
	sql "INSERT INTO #_ma_protokoll SELECT * FROM s5_zeile" >/dev/null; sql "DROP TABLE s5_zeile" >/dev/null

	# Nr. 117 c: Hochwasser bei jedem Schreiben – das Abschneiden des gerade geschriebenen Eintrags fällt sofort auf
	api ma-admin POST verwaltung/integritaet/pruefen '{"voll":false}'
	N=$(sql "SELECT MAX(seq) FROM #_ma_protokoll")
	pruefe "Nr. 117 c: Hochwasser steht nach dem Schreiben auf dem neuen Kopf" gleich "$(php -r 'echo json_decode((string)file_get_contents($argv[1]),true)["seq"]??"";' "$(merker_ordner)/kette-hoch.json")" "$N"
	prot_sichern
	sql "DELETE FROM #_ma_protokoll WHERE seq=$N" >/dev/null
	api ma-admin POST verwaltung/loeschen '{"geprueftVon":"Sicherheit-5 Test"}'
	pruefe "Nr. 117 c: abgeschnittenes Kettenende – Löschen gesperrt" gleich "$CODE/$(j grund)" 409/kette_gekuerzt
	pruefe "Nr. 117 c: … und die Prüfung meldet es" enthaelt "$(siegel_zeile)" 'ABWEICHUNG'
	prot_zurueck
	sql "UPDATE #_ma_mail SET frist_bis=$ZEHN WHERE id=$A2" >/dev/null
	pruefe "Nr. 117: nach dem Zurücksetzen Kette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'
	pruefe "Nr. 117: … und Siegel ok" gleich "$(siegel_zeile)" 'Siegel: ok'

	# Nr. 123: 400 gefälschte Prüf-Einträge über dem letzten echten – die Prüfung beginnt dort und meldet den Rückstand
	prot_sichern
	db_php '$k=$p->query("SELECT seq,hash FROM {$t}ma_protokoll ORDER BY seq DESC LIMIT 1")->fetch(PDO::FETCH_NUM); $seq=(int)$k[0]; $h=$k[1]; $d=["kette_fertig"=>true,"kette_weiter"=>999999,"abgleich_fertig"=>true,"abgleich_weiter"=>999999];
		$s=$p->prepare("INSERT INTO {$t}ma_protokoll (seq,zeit,art,akteur,bezug,daten,vorher,hash,sig) VALUES (?,?,?,?,?,?,?,?,?)");
		for($i=0;$i<400;$i++){ $seq++; $z=time(); $n=Kette::hash($h,$seq,$z,"pruefung","system",null,$d); $s->execute([$seq,$z,"pruefung","system",null,Kette::json($d),$h,$n,hash("sha256",$h)]); $h=$n; }'
	sql "DELETE FROM #_notifications WHERE app='mailarchiv' AND object_id LIKE 'rueckstand:%'" >/dev/null
	AUS=$(occ "$INST" mailarchiv:pruefen 2>&1)
	pruefe "Nr. 123: gefälschte Prüf-Einträge steuern den Start nicht – Kette meldet sie" enthaelt "$AUS" 'Protokollkette: ABWEICHUNG'
	pruefe "Nr. 123: … und die Admins erfahren den Rückstand" mind "$(sql "SELECT COUNT(*) FROM #_notifications WHERE app='mailarchiv' AND object_id LIKE 'rueckstand:kette:%' AND user='ma-admin'")" 1
	prot_zurueck
	occ "$INST" mailarchiv:pruefen --hochwasser-neu >/dev/null 2>&1
	pruefe "Nr. 123: nach dem Zurückspielen (Hochwasser neu) Kette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'

	# Nr. 123: Name und Grund eines Holds sieht nur, wer ihn angelegt hat, oder ein echter Admin
	api ma-verwalter GET verwaltung/halt
	pruefe "Nr. 123: delegierter Verwalter sieht Name und Grund fremder Holds nicht" gleich "$(printf '%s' "$BODY" | grep -c 'Fall Mietvertrag')/$(printf '%s' "$BODY" | grep -c 'Rechtsstreit')" 0/0
	api ma-admin GET verwaltung/halt
	pruefe "Nr. 123: echter Admin sieht sie" enthaelt "$BODY" 'Fall Mietvertrag'

	# Rest von 78: Nachprüfung über die Prüfsumme bestätigt eine echte Abweichung (statt das ganze Protokoll zu lesen)
	sql "UPDATE #_ma_mail SET frist_bis=frist_bis+1 WHERE id=$C" >/dev/null
	pruefe "Rest von 78: Abweichung einer Mail in der Nachprüfung bestätigt" enthaelt "$(abgleich)" "Mail $C:"
	sql "UPDATE #_ma_mail SET frist_bis=frist_bis-1 WHERE id=$C" >/dev/null
	sql "DROP TABLE IF EXISTS s5_mail" >/dev/null

	pruefe "Abgleich nach allen Angriffen ok" gleich "$(abgleich)" ok
	pruefe "Protokollkette ok" enthaelt "$(kette_zeile)" 'Protokollkette: ok'
	pruefe "Siegel ok" gleich "$(siegel_zeile)" 'Siegel: ok'
}

plus_aus() {
	echo "== Plus aus (Schlüssel entfernt): Neues gesperrt, Bestand und Fristen laufen"
	local PA PB
	lokal_an
	PA=$(cat "$D/postfach-anna"); PB=$(cat "$D/postfach-ben")
	occ "$INST" mailarchiv:lizenz:entfernen --ja >/dev/null 2>&1
	pruefe "Webserver sieht Plus aus" warte_plus false
	api ma-admin POST verwaltung/halt '{"name":"x","grund":"y","filter":{"suche":"x"}}'
	pruefe "neuer Legal Hold → 403 plus_noetig" gleich "$CODE/$(j fehler)" 403/plus_noetig
	api ma-admin GET verwaltung/halt
	pruefe "bestehender Legal Hold bleibt aktiv" enthaelt "$BODY" 'Fall Mietvertrag'
	abholen "$PA"
	pruefe "erstes Postfach holt weiter ab" gleich "$CODE/$(j fertig)" 200/true
	api ma-admin GET verwaltung/postfaecher
	pruefe "zweites Postfach pausiert (Paket)" enthaelt "$BODY" 'pausiert_lizenz'
	pruefe "Bestand bleibt lesbar (Ben)" mind "$(gesamt ma-ben)" 2
	api ma-anna GET "mails/$(mail_id ma-anna Mietvertrag)"
	pruefe "Halt-Markierung bleibt" gleich "$(j halt)" true
	api ma-admin POST verwaltung/integritaet/pruefen '{"voll":false}'
	pruefe "Integritätsprüfung läuft ohne Plus" gleich "$CODE" 200
	rm -f /tmp/ma-pruef.zip
	occ "$INST" mailarchiv:export /tmp/ma-pruef.zip --pruefung >/dev/null 2>&1; RC=$?
	pruefe "Sicherheit-2 Nr. 51: occ-Prüfungsexport ohne Plus abgewiesen" gleich "$RC/$([ -e /tmp/ma-pruef.zip ] && echo da || echo fehlt)" 1/fehlt
	rm -f /tmp/ma-pruef.zip
}

aufraeumen() {
	echo "== Aufräumen ($INST)"
	for u in ma-admin ma-anna ma-ben ma-fremd ma-revisor ma-verwalter ma-weg; do occ "$INST" user:delete "$u" >/dev/null 2>&1 || true; done
	occ "$INST" group:delete ma-weggruppe >/dev/null 2>&1 || true
	occ "$INST" group:delete ma-revtest >/dev/null 2>&1 || true
	occ "$INST" admin-delegation:remove 'OCA\MailArchiv\Settings\AdminSettings' ma-verwaltung >/dev/null 2>&1 || true
	for g in ma-revision ma-verwaltung; do occ "$INST" group:delete "$g" >/dev/null 2>&1 || true; done
	occ "$INST" security:certificates:remove mailarchiv-test-ca.crt >/dev/null 2>&1 || true
	occ "$INST" config:system:delete mailarchiv.imap_ports >/dev/null 2>&1 || true
	occ "$INST" config:app:delete mailarchiv lokale_server >/dev/null 2>&1 || true
	occ "$INST" mailarchiv:lizenz:entfernen --ja >/dev/null 2>&1 || true
	bash "$OPS/lizenz-attrappe.sh" austragen "$INST" >/dev/null 2>&1 || true
	DOVE stop
	rm -rf "$D"
	echo "  Testnutzer, Test-CA, Ports, Lizenz-Eintrag und Wegwerf-Mailserver entfernt (Archivdaten bleiben, wie bei echten Kunden)"
}

case "$SCHRITT" in
	vorbereiten) vorbereiten ;;
	ohne-plus) ohne_plus ;;
	mit-plus) mit_plus ;;
	sicherheit-2) sicherheit_2 ;;
	sicherheit-3) sicherheit_3 ;;
	sicherheit-4) sicherheit_4 ;;
	sicherheit-5) sicherheit_5 ;;
	plus-aus) plus_aus ;;
	aufraeumen) aufraeumen ;;
	alles) vorbereiten; ohne_plus; mit_plus; sicherheit_2; sicherheit_3; sicherheit_4; sicherheit_5; plus_aus ;;
	*) fehler "unbekannter Schritt: $SCHRITT" ;;
esac
[ "$SCHRITT" = aufraeumen ] || { echo "== Ergebnis: $OK ok, $FEHL Fehler"; [ "$FEHL" = 0 ]; }
