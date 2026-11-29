# Backup und Wiederherstellung (ab 2.45.0)

Funktion „Backup“ (Schalter unter Funktionen, Standard aus), Tab „Backup“, Code in `n4s-apps/includes/backup.php` (Ablauf) und `backup-ui.php` (Oberfläche). Vorbild für den Umfang: UpdraftPlus (Free und Premium).

## Aufbau
- **Sicherungsordner** `wp-content/n4s-backups-<12 Zeichen zufällig>/` mit index.php, .htaccess und web.config (Abruf gesperrt). Downloads nur über admin-post mit Nonce.
- **Eine Sicherung** = Dateien mit der Kennung `JJJJMMTT-HHMMSS-xxxx`: `-db1.sql.gz` (Teile zu 8 MB, optional `.n4s` verschlüsselt), `-plugins.zip`, `-themes.zip`, `-uploads.zip`, `-others.zip`, `-core.zip` (Teile ab „Größe der ZIP-Teile“ MB werden `…2.zip`, `…3.zip`), `-manifest.json` (Adresse, Präfix, Versionen, Prüfsummen SHA-256). Verzeichnis in der Option `n4s_backup_sets`, Einstellungen in `n4s_backup`.
- **Aufträge in Schritten** (Zeitbudget höchstens 20 s je Schritt): Zustand in `job.json` im Sicherungsordner (nicht in der Datenbank, damit eine Wiederherstellung ihn nicht überschreibt), Sperre über `job.lock` (flock). Fortschritt per Ajax (Seite offen) und als Rückfall per WP-Cron (`n4s_backup_tick`). Der Ajax-Schritt wird zusätzlich mit einem Schlüssel des Auftrags erlaubt, damit eine Wiederherstellung der Benutzertabellen die Seite nicht abmeldet.
- **Zeitpläne**: Dateien und Datenbank getrennt (2/4/8/12 Stunden, täglich, wöchentlich, 2 Wochen, monatlich; ab täglich mit Uhrzeit), WP-Cron-Ereignisse `n4s_backup_files`, `n4s_backup_db`. Läuft schon ein Auftrag, neuer Versuch nach 10 Minuten.
- **Aufbewahrung**: Anzahl getrennt für Sicherungen mit Dateien und reine Datenbank-Sicherungen, zusätzlich nach Alter in Tagen; Sicherungen vor Update/Wiederherstellung: die letzten 3. Löschen wirkt auch auf den Speicherzielen.
- **Speicherziele** (mehrere gleichzeitig): lokaler Ordner auf dem Server (absoluter Pfad, z. B. anderes Laufwerk; im Web-Verzeichnis wird er gesperrt), FTP/FTPS (PHP-Erweiterung ftp), WebDAV (cURL), S3-kompatibel (AWS Signature V4, cURL-Streaming; AWS, Backblaze B2, Wasabi, MinIO), E-Mail (Dateien bis 10 MB). Mit „Lokal behalten“ aus wird nach erfolgreicher Übertragung die lokale Kopie gelöscht; fehlende Dateien holt die Wiederherstellung vom Ziel zurück.
- **Verschlüsselung** der Datenbank: AES-256-GCM in 1-MB-Blöcken, Schlüssel per PBKDF2 (SHA-256, 100 000 Runden) aus dem Passwort. Das Passwort liegt in `n4s_backup` (Datenbank), damit Zeitpläne verschlüsseln können.
- **Sicherung vor Updates** über den Filter `upgrader_pre_install`: Datenbank und das betroffene Plugin/Theme (bei WordPress-Updates nur die Datenbank).
- **Bericht** per Mail (immer / nur bei Warnung oder Fehler / nie) und Eintrag in den Aktivitäten.
- **Wiederherstellung** einzelner Bestandteile: Datenbank (Anweisungen zeilenweise, Präfix-Anpassung, Suchen und Ersetzen der Adresse auch in serialisierten Daten und JSON), Dateien (ZIP-Einträge geprüft, kein `..`, keine PHP-Dateien in Uploads; das laufende Plugin n4s Apps und der Sicherungsordner werden nie überschrieben). Vorher optional Sicherung der aktuellen Datenbank. Eigene Backup-Einstellungen und der Ordnername überstehen die Wiederherstellung.
- **Import/Export**: Dateien einer Sicherung hochladen (feste Namensform) oder in den Ordner kopieren und neu einlesen; Download einzelner Dateien. Damit Umzug auf eine andere Adresse.
- **KI** (Gruppe „Backup starten“): `n4s_list_backups` (lesen), `n4s_start_backup`. Wiederherstellen und Löschen nur im Tab.

## Nicht umgesetzt (gegenüber UpdraftPlus)
Dropbox, Google Drive, OneDrive, Azure, pCloud, Google Cloud und weitere Dienste mit eigener Entwickler-App/OAuth; SFTP/SCP (PHP-Erweiterung ssh2 meist nicht vorhanden); UpdraftVault; inkrementelle Sicherungen; Multisite (Netzwerk, Subsites); direkte Site-zu-Site-Migration (stattdessen Export/Import); Klonen und Staging (UpdraftClone); zentrale Verwaltung (UpdraftCentral); Anonymisierung von Benutzerdaten; Sperre der Einstellungen für andere Administratoren; WP-CLI; Sicherung von Verzeichnissen außerhalb von WordPress und fremden Datenbanken (nur Tabellen anderer Präfixe über „Alle Tabellen“); Verschlüsselung der Datei-ZIPs; Wiederherstellung einzelner Tabellen, Themes oder Plugins (nur ganze Bestandteile); altersgestaffelte Aufbewahrung („täglich eine Woche, dann wöchentlich“) – es gibt Anzahl und Höchstalter.

## Bekannte Grenzen
- Ein einzelner Upload großer Dateien zu FTP/WebDAV/S3 läuft in einem Schritt; sehr langsame Verbindungen können Zeitgrenzen des Servers treffen (daher ZIP-Teile ab 200 MB).
- Nicht getestet auf einer echten WordPress-Installation (nur mit Attrappen, lokalem WebDAV/S3-Testserver und einem Browser-Test der Oberfläche).
