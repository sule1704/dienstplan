# Einsatzplan Veranstaltungen 2027

Webseite, in der Vereinsmitglieder sich für Dienste bei den Veranstaltungen eintragen
(Prunksitzungen, Kinderfasching, Jukebox Party, Umzug). Mit Benutzerverwaltung und Rollen.
Das Layout stammt aus `Dienstplan.ods`.

## Features

- **Zwei Blätter (Tabs)**
  - *Prunksitzungen:* 23.01., 29.01., 30.01.2027
  - *Kinderfasching / Jukeboxparty / Umzug:* 05.–07.02.2027
- **Plan nach Vorlage:** Zeilen nach Aufgabe (Eingang, Küche, Getränkeausschank, Kuchen, Springer, …), Farben und Rahmen
  aus der ODS, Hallenöffnungszeiten pro Veranstaltung, Zähler „Belegt x / y“ im Kopf.
- **Gesperrte Felder:** Graue Felder (und die fest belegte Zeile „Austräger“ = Abiturienten) kann niemand ausfüllen,
  auch kein Admin. Die Sperre gilt serverseitig.
- **Anmeldung für alle:** Ohne Login ist nichts sichtbar, auch nicht die Daten.
- **Rollen**
  - `user`: füllt **leere** Felder; bestehende Einträge bleiben unverändert und lassen sich nicht löschen.
  - `admin`: ändert und löscht alles, setzt Blätter zurück, verwaltet Benutzer.
- **Benutzerverwaltung (Admin):** anlegen (Rolle wählbar), Passwort zurücksetzen, löschen.
  Das eigene Konto lässt sich nicht löschen.
- **Passwörter:** Neue und zurückgesetzte Konten müssen beim ersten Login ein eigenes Passwort setzen (mind. 6 Zeichen).
  Jeder kann sein Passwort ändern (dafür ist das aktuelle nötig). Admins sehen einen Hinweis, solange jemand noch kein
  persönliches Passwort hat.
- **Gleichzeitiges Arbeiten:** Wer ein leeres Feld zuerst speichert, gewinnt; die Seite des Zweiten zeigt danach den Serverstand.
- **Drucken / PDF** (Druckansicht mit beiden Blättern) und **Handy-Ansicht** (Tabelle scrollt waagerecht).

## Architektur

Eine einzige Datei, `index.php`, enthält Backend und Oberfläche. Es gibt keine Datenbank und keine Abhängigkeiten.

```
Browser ── HTML/CSS/JS (inline in index.php) ──┐
                                               │  fetch: ?action=data (GET), ?action=save (POST, JSON)
                                               ▼
                                    index.php (PHP, Sessions)
                                               │
                           ┌───────────────────┴──────────────────┐
                    ../users.json                     ../dienstplan2027_data.json
                (Benutzer, bcrypt-Hashes)                 (Einträge des Plans)
```

### Routing (`?action=…`)

| Aktion | Methode | Zugriff | Zweck |
|---|---|---|---|
| *(keine)* | GET | angemeldet | Plan anzeigen |
| `login` / `logout` | GET/POST | alle | An- und Abmelden |
| `change_password` | GET/POST | angemeldet | Passwort ändern (auch Pflichtwechsel) |
| `data` | GET | angemeldet | Plan als JSON |
| `save` | POST (JSON) | angemeldet | Plan speichern, Rechte je nach Rolle |
| `users` | GET | Admin | Benutzerverwaltung |
| `add_user`, `delete_user`, `reset_password` | POST | Admin | Benutzer ändern |

### Daten

- **`../users.json`:** Liste aus `username`, `password` (bcrypt), `role` (`admin`/`user`), `must_change`.
  Beim ersten Aufruf ohne Datei entsteht das Konto `admin` / `admin` mit Pflicht zum Passwortwechsel.
- **`../dienstplan2027_data.json`:** pro Blatt (`prunk`, `fasching`) eine Liste von Zeilen mit je drei Spalten (Texte).
  Einträge werden nach **Zeilennummer** gespeichert.
- Beide Dateien liegen **ein Verzeichnis über** `index.php` (relativ zur Datei, nicht zum Arbeitsverzeichnis).
  Pfade lassen sich mit den Umgebungsvariablen `DIENSTPLAN_USERS` und `DIENSTPLAN_DATA` überschreiben.

### Plan-Struktur

Der Plan ist an **zwei Stellen** beschrieben und muss dort übereinstimmen:

- `PLAN` (PHP, oben): Zeilenanzahl und gesperrte Felder je Blatt, für die Prüfung auf dem Server.
- `SHEETS` (JavaScript, unten): Bezeichnungen, Farben, Gruppen (Rahmen), Veranstaltungen, gesperrte Felder, für die Anzeige.

Wer Zeilen **mitten** in einen Plan mit Einträgen einfügt, verschiebt die Einträge darunter.

### Sicherheit

- Sitzungen mit eigenem Cookie-Namen (`dienstplan_sid`), `HttpOnly`, `SameSite=Lax`, bei HTTPS zusätzlich `Secure`.
- CSRF-Token bei allen schreibenden Anfragen (Formulare und `save`).
- Der angemeldete Benutzer wird bei **jeder** Anfrage gegen `users.json` geprüft: Gelöschte Konten sind sofort ausgesperrt,
  Rollenänderungen gelten sofort.
- Login: 0,5 s Verzögerung nach Fehlversuchen, gleiche Meldung für falsches Passwort und unbekannten Benutzer.
- Eingaben: Benutzernamen nur Buchstaben, Ziffern und `. _ - @` Leerzeichen; Einträge getrimmt und auf 100 Zeichen begrenzt;
  Ausgabe überall HTML-escaped (kein XSS).
- Speichern und Benutzerdatei laufen unter Dateisperre (`flock`), damit gleichzeitige Anfragen sich nicht überschreiben.
- Rechte werden **auf dem Server** durchgesetzt; die Oberfläche blendet nur aus.

## Installation

Voraussetzung: PHP (Arrow-Functions, also ab 7.4) mit Sessions. `mbstring` ist optional.

1. `index.php` auf den Webserver legen.
2. Der Ordner **über** `index.php` muss für PHP **beschreibbar** und **nicht im Webroot** liegen, sonst wären
   `users.json` und die Plandaten abrufbar.
3. Beim ersten Aufruf als `admin` / `admin` anmelden und **sofort** ein eigenes Passwort setzen. Sonst kann jeder, der die
   Seite zuerst aufruft, das Konto übernehmen.
4. Über **HTTPS** ausliefern, sonst gehen Passwörter im Klartext über die Leitung.

Lokal ausprobieren: `php -S localhost:8000` im Projektordner, dann <http://localhost:8000/index.php> öffnen.

## Tests

`./test/run.sh` startet PHP und headless Chrome in einem Temp-Ordner und führt 124 Browser-Prüfungen aus
(Login, Rollen, Benutzerverwaltung, Plan, Sperren, gleichzeitige Eingaben, XSS, Druck, Handy-Breite).
Details in [`test/README.md`](test/README.md). Die echten Daten werden nicht berührt.

## Grenzen

- Keine Sperre nach vielen Fehlversuchen (nur die Verzögerung), kein Änderungsprotokoll.
- Speichert ein Admin, ersetzt sein Stand den gesamten Plan; bei zwei Admins gleichzeitig gewinnt der letzte.
- Der Plan lässt sich nur im Code ändern (`PLAN` und `SHEETS`), nicht in der Oberfläche.
