# Browser-Gesamttest

`./test/run.sh` startet PHP und headless Chrome in einem Temp-Ordner und prüft die Seite
(Login, Rollen, Benutzerverwaltung, Plan, Sperren, gleichzeitige Eingaben, XSS, Druck, Handy-Breite).

Voraussetzungen: `php`, `google-chrome`, `python3` mit `websocket-client`.
Die echten Daten außerhalb des Projekts werden nicht verwendet. Ergebnis: Zeile `ERGEBNIS: n/n bestanden`.

Der Test kennt die Plan-Struktur (24 + 20 Zeilen, 16 graue Felder, 113 Felder). Wird der Plan geändert,
müssen die Erwartungen in `fulltest.py` angepasst werden.
