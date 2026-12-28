# IP-Symcon EnergieDashboard

Ein IP-Symcon-Modul zur Auswertung fortlaufender Stromzählerstände (kWh) mit einer HTML-Oberfläche für IPSView.

## Funktionen

- Beliebig viele Verbrauchsquellen über den Modul-Konfigurator
- Fortlaufende Zählerstände als Quelle (kWh)
- Auswertung heute, gestern, aktueller/vorheriger Monat und Jahr
- Historische Tages-, Monats- und Jahreswerte
- Erkennung von Zählerrücksetzungen bzw. Zählerwechseln (keine negativen Verbräuche)
- HTML-Dashboard mit Kennzahlen, Verbrauchertabelle und Diagrammen
- JSON-Datenendpunkt für die HTML-Seite

## Installation

1. Repository als Modulverzeichnis in IP-Symcon einbinden.
2. Modul-Instanz **EnergieDashboard** anlegen.
3. Im Konfigurator die Verbrauchsquellen mit Name und Zählerstandsvariable hinzufügen.
4. HTML-Dashboard im Browser bzw. IPSView-WebView öffnen.

## Datenmodell und Berechnung

Das Modul protokolliert Zählerstände bei Änderungen und zusätzlich regelmäßig. Tageswerte werden aus dem letzten Stand vor bzw. am Tagesanfang und dem aktuellen Stand berechnet. Historische Tageswerte werden nach Tagesabschluss festgeschrieben. Damit hängt das Ergebnis nicht von einem exakt um Mitternacht eintreffenden Variablen-Update ab.

**Hinweis:** Für korrekte Tagesgrenzen muss IP-Symcon die Instanz während des Betriebs regelmäßig ausführen können. Bereits vor der Installation liegende Verbrauchs-Historie kann das Modul nicht rekonstruieren.

## Dashboard

Die Datei `web/index.html` kann über den Webserver von IP-Symcon ausgeliefert und in IPSView als WebView eingebunden werden. Der Datenendpunkt ist `web/api.php? instanceID=<ID>` (ohne Leerzeichen nach dem Fragezeichen: `web/api.php?instanceID=<ID>`).

Das IPSView-HTMLBox-Dashboard aktualisiert seine Diagramme über den in der Instanz einstellbaren Timer (Standard: 60 Sekunden, zulässig: 5 bis 3.600 Sekunden). Die Live-Leistungswerte werden unabhängig davon über den WebHook alle 5 Sekunden nachgeladen. Chart.js wird über ein CDN geladen; für vollständig offline betriebene Installationen kann die Bibliothek lokal abgelegt und der Script-Pfad in `index.html` angepasst werden.

## Einstellbare Diagrammskalen

- Kreisdiagramme: getrennte Maximal- und Rot-Grenzen für Verbrauch und Solar (Tag und Monat).
- Jahresvergleich Strom: gemeinsamer Balken-Maximalwert und eigene Rot-Grenze für den Verbrauch; Solar verläuft farblich umgekehrt von Rot nach Grün.
- Einzelverbraucher: gemeinsame Skala für Heute/Gestern sowie separate Jahresskala, jeweils mit Rot-Grenze.
- Wasser-Jahresdiagramm: eigener Maximalwert und eigene Rot-Grenze.

## Hinweise

- Werte müssen numerisch sein und Zählerstände in kWh darstellen.
- Ein niedrigerer Zählerstand wird als Reset/Wechsel behandelt; der betroffene Differenzzeitraum wird nicht als negativer Verbrauch gewertet.
- Bei neu hinzugefügten Quellen beginnt die Auswertung ab dem ersten erfassten Stand.
- Autor: **Malle**
