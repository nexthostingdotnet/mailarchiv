<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

// Bösartiger IMAP-Server für ImapAngriffTest (nur 127.0.0.1, eine Verbindung, danach Ende).
//   php falscher-imap-server.php <szenario>   gibt den Port auf stdout aus
$szenario = $argv[1] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0', $nr, $text);
if ($server === false) {
	fwrite(STDERR, $text);
	exit(1);
}
$name = (string)stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1) . "\n";
fflush(STDOUT);
$c = @stream_socket_accept($server, 20);
if ($c === false) {
	exit(1);
}
stream_set_timeout($c, 20);
switch ($szenario) {
	case 'http':
		// Ein interner HTTP-Dienst statt IMAP: seine Antwort darf nicht zurück zum Aufrufer
		fwrite($c, "HTTP/1.1 400 Bad Request intern-geheim\r\n\r\n");
		break;
	case 'starttls':
		fwrite($c, "* OK [CAPABILITY IMAP4rev1 STARTTLS] bereit\r\n");
		$z = (string)fgets($c);
		$tag = strtok($z, ' ');
		// OK und eine eingeschleuste Klartext-Zeile in einem Paket
		fwrite($c, $tag . " OK TLS jetzt\r\n* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN] eingeschleust\r\n");
		break;
	case 'zeile':
		fwrite($c, '* OK ' . str_repeat('x', 2 * 1024 * 1024));
		break;
	case 'literal':
		$z = (string)fgets($c);
		$tag = strtok($z, ' ');
		// klein angekündigt (RFC822.SIZE), aber ein riesiges Literal
		fwrite($c, "* 1 FETCH (UID 1 BODY[] {50000000}\r\n" . str_repeat('y', 4096));
		break;
}
usleep(300000);
fclose($c);
