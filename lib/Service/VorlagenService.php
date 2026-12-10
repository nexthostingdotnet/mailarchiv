<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Vorlagen (Plus „vorlagen“): Verfahrensdokumentation für die E-Mail-Archivierung und Muster für Löschkonzept und
 * Prüferzugang, vorbefüllt mit den Einstellungen dieser Installation. Nur auf Deutsch (GoBD/AO sind deutsches Recht).
 * Ausdrücklich Muster ohne Rechtsberatung – der Text muss vom Unternehmen geprüft und ergänzt werden.
 */
class VorlagenService {
	public const ARTEN = ['verfahrensdoku', 'loeschkonzept', 'prueferzugang'];

	public function __construct(
		private PostfachService $postfaecher,
		private RegelService $regeln,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	/** @return array{name: string, text: string} */
	public function erzeugen(string $art): array {
		$stand = gmdate('d.m.Y', $this->zeit->getTime());
		$kopf = "> **Muster ohne Rechtsberatung.** Diese Vorlage wurde automatisch aus den Einstellungen des Mail-Archivs erzeugt (Stand $stand). "
			. "Sie ersetzt keine Beratung durch Steuerberater oder Rechtsanwalt. Prüfen, ergänzen und freigeben muss sie das Unternehmen selbst.\n\n";
		return match ($art) {
			'verfahrensdoku' => ['name' => 'Verfahrensdokumentation-E-Mail-Archiv.md', 'text' => $kopf . $this->verfahrensdoku()],
			'loeschkonzept' => ['name' => 'Loeschkonzept-E-Mail-Archiv.md', 'text' => $kopf . $this->loeschkonzept()],
			'prueferzugang' => ['name' => 'Prueferzugang-Ablauf.md', 'text' => $kopf . $this->prueferzugang()],
			default => throw new \InvalidArgumentException('art'),
		};
	}

	private function postfachTabelle(): string {
		$t = "| Postfach | Art | Abruf alle | Zustand |\n|---|---|---|---|\n";
		foreach ($this->postfaecher->alleRoh() as $p) {
			$t .= '| ' . str_replace('|', '/', Zeile::str($p, 'name')) . ' | ' . Zeile::str($p, 'art') . ' | ' . Zeile::int($p, 'takt_min') . ' min | ' . Zeile::str($p, 'zustand') . " |\n";
		}
		return $t;
	}

	private function klassenTabelle(): string {
		$t = "| Aufbewahrungsklasse | Frist | Fristbeginn |\n|---|---|---|\n";
		foreach ($this->regeln->klassen() as $k) {
			$t .= '| ' . str_replace('|', '/', $k['name']) . ' | ' . ($k['monate'] / 12) . ' Jahre | '
				. ($k['beginn'] === 'jahresende' ? 'Ende des Kalenderjahres' : 'Datum der Mail') . " |\n";
		}
		return $t;
	}

	private function verfahrensdoku(): string {
		$auto = $this->konfig->autoLoeschen() ? 'automatisch nach Fristablauf' : 'erst nach Bestätigung durch eine verantwortliche Person';
		return <<<MD
# Verfahrensdokumentation E-Mail-Archivierung

## 1. Allgemeine Beschreibung
- Unternehmen: [Name, Anschrift]
- Verantwortlich für das Verfahren: [Name, Funktion]
- Rechtsgrundlagen: § 147 AO, § 257 HGB, GoBD (BMF-Schreiben in der jeweils gültigen Fassung)
- Zweck: Vollständige, gegen unbemerkte Veränderung gesicherte und jederzeit lesbare Aufbewahrung aufbewahrungspflichtiger E-Mails
  (Handels- und Geschäftsbriefe, Buchungsbelege) samt Anhängen.

## 2. Anwenderdokumentation
Archiviert werden die folgenden Postfächer:

{$this->postfachTabelle()}
- Mitarbeitende sehen im Archiv nur die ihnen zugewiesenen Postfächer.
- Gesucht wird über Volltext, Absender, Empfänger, Zeitraum und Ordner.
- Exporte enthalten die unveränderten Originale (.eml) mit SHA-256-Prüfsummen.

## 3. Technische Systemdokumentation
- Archivsystem: App „Mail-Archiv“ in der Nextcloud des Unternehmens, Betrieb: [eigener Server / Dienstleister]
- Abruf: IMAP mit TLS (verschlüsselte Verbindung, Zertifikat geprüft), nur lesend; der Server wird nicht verändert.
- Ablage: Jede Mail wird Byte für Byte unverändert gespeichert; der Dateiname ist ihre SHA-256-Prüfsumme.
  Gleiche Mails werden nur einmal gespeichert.
- Protokoll: Jede Archivierung, jeder Zugriff über Einsicht oder Prüferzugang, jeder Export und jede Löschung wird in
  einem verketteten Protokoll festgehalten (jeder Eintrag enthält den Hash des vorherigen).
- Tagessiegel: Der Stand der Kette wird täglich gesiegelt und [per E-Mail an: …] außerhalb des Systems hinterlegt.
- Integritätsprüfung: Täglich werden Prüfsummen eines Teils der Dateien neu berechnet, alle Dateien rollierend. Dazu
  werden Protokoll und Mail-Bestand in beide Richtungen abgeglichen (fehlende, untergeschobene oder gelöschte Mails,
  geänderte Fristen); vor jeder Löschung wird die Frist gegen das Protokoll geprüft.
- Aufbewahrungsfrist: Sie zählt ab dem Eingang im Archiv, nicht ab dem Datum, das der Absender in die Mail schreibt.
  Nicht vollständig indexierte Mails werden nie gelöscht.
- Schutzumfang: Gegen Nutzer und Administratoren der Oberfläche ist das Archiv revisionssicher: Sie können Mails,
  Fristen, Holds und Protokoll nicht unbemerkt ändern oder vorzeitig löschen.
- Direkter Datenbankzugriff: Jeder Protokolleintrag ist mit einem Schlüssel aus der Server-Konfiguration signiert.
  Vor jeder Löschung werden die ganze Protokollkette, Frist, Legal Holds, Speicherort und Archivierungsdaten gegen
  die signierten Einträge und die Datei selbst geprüft; bei einer Abweichung wird nichts gelöscht und die
  Verantwortlichen werden benachrichtigt. Änderungen direkt in der Datenbank werden so erkannt, aber nicht verhindert.
- Grenzen: Wer zusätzlich die Konfiguration und die Dateien des Servers ändern kann (Server-Administration), kann
  Protokoll, Signaturen und Siegel innerhalb des Systems neu schreiben. Das fällt nur über die außerhalb
  hinterlegten Tagessiegel bzw. den Zeitanker auf. Deshalb: Siegel-Mails außerhalb des Systems aufbewahren und
  [Häufigkeit, z. B. monatlich] mit der Seite „Integrität und Protokoll“ vergleichen; Server-Zugriff auf wenige
  Personen beschränken.
- Datensicherung: [Verfahren, Häufigkeit, Aufbewahrungsort der Sicherung]

## 4. Betriebsdokumentation
- Zugangsdaten der Postfächer liegen verschlüsselt in der Datenbank.
- Rollen: Verwalter (Einstellungen), Nutzer (eigene Postfächer), Revision (Einsicht nur mit Freigabe einer zweiten
  Person), Prüfer (zeitlich begrenzter Lesezugang ohne Nextcloud-Konto).
- Fehler beim Abruf werden den Verwaltern gemeldet und automatisch wiederholt.

## 5. Aufbewahrung und Löschung

{$this->klassenTabelle()}
- Gelöscht wird $auto. Mails mit Legal Hold werden nie gelöscht.
- Vor Fristablauf ist eine Löschung nur mit Freigabe einer zweiten Person möglich (z. B. Art. 17 DSGVO).

## 6. Internes Kontrollsystem
- Vier-Augen-Prinzip bei Einsicht und vorzeitiger Löschung
- Regelmäßige Kontrolle der Integritätsprüfung durch: [Name]
- Änderungen an diesem Verfahren werden mit Datum dokumentiert:

| Datum | Änderung | Freigabe |
|---|---|---|
| | | |
MD;
	}

	private function loeschkonzept(): string {
		return <<<MD
# Löschkonzept E-Mail-Archiv

## Fristen

{$this->klassenTabelle()}
## Ablauf
1. Das Archiv zeigt fällige Mails in der Löschliste (Frist abgelaufen, kein Legal Hold).
2. [Verantwortliche Person] prüft die Liste [monatlich / jährlich] und bestätigt die Löschung.
3. Zurück bleibt ein Protokolleintrag mit Prüfsumme, Datum und bestätigender Person – ohne Inhalt.
4. Legal Hold: Bei Rechtsstreit, Prüfung oder behördlicher Anforderung wird ein Hold gesetzt; er wird erst mit
   dokumentiertem Grund aufgehoben.

## Vorzeitige Löschung (z. B. Art. 17 DSGVO)
Nur mit Antrag und Freigabe durch eine zweite Person, nur wenn keine Aufbewahrungspflicht entgegensteht.
MD;
	}

	private function prueferzugang(): string {
		return <<<MD
# Ablauf Prüferzugang (Betriebsprüfung)

1. Prüfungsanordnung liegt vor: Zeitraum [von–bis], Prüfer/in [Name].
2. Zugang im Mail-Archiv anlegen: Name, Gültigkeit (höchstens 90 Tage), Postfächer und Zeitraum begrenzen.
3. Link und Passwort auf getrennten Wegen übergeben (z. B. Link per E-Mail, Passwort persönlich oder telefonisch).
4. Mails ohne steuerliche Bedeutung (z. B. private Korrespondenz, Betriebsrat) über Ausnahmen ausnehmen.
5. Nach Ende der Prüfung den Zugang sperren; das Protokoll dokumentiert jeden Zugriff.
6. Datenträgerüberlassung (Z3): Prüfungsexport mit Prüfsummen, Protokollauszug und Prüfbericht erstellen.
MD;
	}
}
