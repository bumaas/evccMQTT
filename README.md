![evccMQTT Logo](/docs/pictures/logo.png)
# evccMQTT

[![Checks](https://github.com/bumaas/evccMQTT/actions/workflows/check.yml/badge.svg)](https://github.com/bumaas/evccMQTT/actions/workflows/check.yml)

[English version](README.en.md)

Bindet **[evcc](https://evcc.io)** über MQTT in **Symcon** ein: Ladepunkte an der Wallbox, Fahrzeuge, PV-Anlage, Hausbatterie, extern geregelte Geräte, Statistik und Prognosen. Aus Symcon lassen sich Lademodus, Ladelimit, Ladestrom und Phasenumschaltung stellen, etwa fürs PV-Überschussladen des E-Autos, dazu die Regeln der Hausbatterie wie Vorrang, Puffer, Entladesperre und Netzladen.

> **evcc 0.320 und neuer:** evcc spricht nur noch MQTT 5, der MQTT Server von Symcon nur MQTT 3.1.1. Direkt verbunden startet evcc nicht mehr. Wie es mit einer Mosquitto-Bridge weitergeht, steht unter [Hinweis: MQTT 5 ab evcc 0.320.0](#hinweis-mqtt-5-ab-evcc-03200).

## Inhaltsverzeichnis

1. [Voraussetzungen](#1-voraussetzungen)
2. [Enthaltene Module](#2-enthaltene-module)
3. [Installation](#3-installation)
4. [Konfiguration in Symcon](#4-konfiguration-in-symcon)
5. [Betrieb und Hinweise](#5-betrieb-und-hinweise)
6. [Lizenz](#6-lizenz)
7. [Spenden](#7-spenden)

## 1. Voraussetzungen

- Symcon ab Version 8.1
- laufende evcc-Installation mit aktivierter MQTT-Ausgabe
- in Symcon eine Instanz **MQTT Server**, an die evcc seine Daten sendet
- ab evcc 0.320 zusätzlich ein Broker mit MQTT 5 zwischen evcc und Symcon, etwa Mosquitto als Bridge (siehe [Hinweis: MQTT 5 ab evcc 0.320.0](#hinweis-mqtt-5-ab-evcc-03200))

## 2. Enthaltene Module

- evcc Standort (`evccSite`)
- evcc Ladepunkt (`evccLoadPointId`)
- evcc PV Anlage (`evccSitePvId`)
- evcc Batterie (`evccSiteBatteryId`)
- evcc extern geregeltes Gerät (`evccSiteAuxId`)
- evcc Fahrzeug (`evccVehicleName`)
- evcc Statistikdaten (`evccSiteStatistics`)
- evcc Prognosen (`evccSiteForecasts`)

## 3. Installation

1. Modul über den Module Store installieren.
2. In Symcon eine Instanz **MQTT Server** anlegen, falls noch keine vorhanden ist. Im zugehörigen **Server Socket** einen freien Port einstellen (z. B. `1883`).
3. In evcc diesen Server als MQTT-Broker eintragen: Adresse des Symcon-Rechners und der Port aus Schritt 2, Topic `evcc`. Ab evcc 0.320 trägt man hier den Mosquitto der Bridge ein und Adresse und Port des MQTT Servers in deren Konfiguration (siehe [Hinweis: MQTT 5 ab evcc 0.320.0](#hinweis-mqtt-5-ab-evcc-03200)).
4. Pro gewünschtem evcc-Bereich eine Instanz des entsprechenden Moduls anlegen. Symcon verbindet sie mit dem MQTT Server.

## 4. Konfiguration in Symcon

### MQTT Server (wichtig)

Bis Version 0.319 verbindet sich evcc direkt mit dem MQTT Server in Symcon. Ab evcc 0.320 geht das wegen MQTT 5 nicht mehr, dann sitzt eine Bridge dazwischen (siehe [Hinweis: MQTT 5 ab evcc 0.320.0](#hinweis-mqtt-5-ab-evcc-03200)). Stimmen müssen:

- der Port im Server Socket des MQTT Servers und der in evcc bzw. in der Bridge eingetragene Port
- Benutzername und Passwort, falls im MQTT Server gesetzt
- das Topic-Präfix in evcc und in den Instanzen (siehe unten)

Wenn keine Daten ankommen, liegt die Ursache meist hier oder im Topic-Präfix.

### MQTT Topic Basis

Standardmäßig verwenden die Module das Topic-Präfix `evcc/`; das vollständige Standard-Topic je Modul steht unten.  
Ist in evcc ein anderes Präfix konfiguriert, muss `topic` in den Instanzen entsprechend angepasst werden. Der abschließende Schrägstrich darf fehlen, `evcc/loadpoints` und `evcc/loadpoints/` wirken gleich. Leerzeichen am Anfang oder Ende von Topic und Fahrzeugname zählen nicht, auch nicht vor dem abschließenden Schrägstrich.

### Modul-spezifische Felder

- **evcc Standort (Site)**  
  Feld: `topic`  
  Standard-`topic`: `evcc/site/`

- **evcc Ladepunkt (Loadpoint)**  
  Felder: `topic`, `loadPointId`  
  Standard-`topic`: `evcc/loadpoints/`  
  Beispiel: `loadPointId = 1` entspricht Topics wie `evcc/loadpoints/1/...`

- **evcc PV Anlage**  
  Felder: `topic`, `sitePvId`  
  Standard-`topic`: `evcc/site/pv/`  
  Beispiel: `sitePvId = 1` entspricht Topics wie `evcc/site/pv/1/...`

- **evcc Batterie**  
  Felder: `topic`, `siteBatteryId`  
  Standard-`topic`: `evcc/site/battery/devices/`  
  Beispiel: `siteBatteryId = 1` entspricht Topics wie `evcc/site/battery/devices/1/...`  
  Hinweis: Bis evcc 0.300.x lagen die Werte unter `evcc/site/battery/1/...` (ohne `devices/`), siehe Migrationshinweis unten.

- **evcc Extern geregeltes Gerät (Aux)**  
  Felder: `topic`, `siteAuxId`  
  Standard-`topic`: `evcc/site/aux/`  
  Beispiel: `siteAuxId = 1` entspricht Topics wie `evcc/site/aux/1/...`

- **evcc Fahrzeug (Vehicle)**  
  Felder: `topic`, `vehicleName`  
  Standard-`topic`: `evcc/vehicles/`  
  Beispiel: `vehicleName = meinauto` entspricht Topics wie `evcc/vehicles/meinauto/...`  
  `vehicleName` ist der interne Name des Fahrzeugs in evcc, nicht sein Titel. Fahrzeuge, die in der evcc-Oberfläche angelegt wurden, heißen dort `db:<Nummer>` (z. B. `db:6`).

- **evcc Statistikdaten**  
  Felder: `topic`, `scope`  
  Standard-`topic`: `evcc/site/statistics/`  
  Unterstützte Werte für `scope`: `30d`, `365d`, `thisYear`, `total`

- **evcc Prognosen (Forecasts)**  
  Feld: `topic`  
  Standard: `evcc/site/forecast/`  
  Unterstützte Forecast-Daten: `co2`, `feedIn`, `grid`, `planner`, `temperature` sowie die Solarprognose (Skalierung, Zeitreihe und je `today`, `tomorrow`, `dayAfterTomorrow` der Ertrag in Wh und `complete` = vollständig/teilweise)

  Ab evcc 0.314 sendet evcc je Prognoseart eine Nachricht mit vollständigem JSON: `.../forecast/solar` enthält `scale`, `today`, `tomorrow`, `dayAfterTomorrow` und die Zeitreihe, die übrigen Topics enthalten die Ratenliste als `[[start, ende, wert], ...]` mit Zeitstempeln in Unix-Sekunden. Ältere evcc-Versionen, die diese Werte auf Einzeltopics (`solar/scale`, `solar/today/yield` …) verteilen, werden weiterhin unterstützt.

## 5. Betrieb und Hinweise

### Schreiben von Werten nach evcc

Diese Variablen lassen sich in Symcon schalten. Das Modul sendet den neuen Wert als MQTT-Befehl `<topic>/<Ident>/set` an evcc; die Variable zeigt ihn an, sobald evcc ihn bestätigt.

<!-- schaltbar:begin -->
| Modul | Schaltbare Variablen |
|---|---|
| evcc Standort (`evccSite`) | `prioritySoc` Priorisierung SoC, `bufferSoc` Puffer SoC, `bufferStartSoc` Puffer Start SoC, `residualPower` Sollarbeitspunkt Überschussregelung, `batteryDischargeControl` Batterie Entladen Steuerung, `batteryGridChargeLimit` Batterie Netzladen Preislimit, `batteryGridChargeLimitActive` Batterie Netzladen Preislimit aktiv |
| evcc Ladepunkt (`evccLoadPointId`) | `mode` Lademodus, `alwaysCharge` Dauerhaft laden (ab evcc 0.316), `limitSoc` Ladelimit SoC, `limitEnergy` Ladelimit Energie, `phasesConfigured` Phasen konfiguriert, `minCurrent` Min. Ladestrom, `maxCurrent` Max. Ladestrom, `smartCostLimit` Intelligente Preisgrenze, `smartCostLimitActive` Preislimit aktiv, `enableThreshold` Einschaltgrenze, `disableThreshold` Abschaltgrenze |
<!-- schaltbar:end -->

Die übrigen Module zeigen nur Werte an.

### Preislimits ein- und ausschalten

Ein Preislimit von 0 ist für evcc ein echtes Limit von 0 €/kWh. Zum Abschalten gibt es deshalb je Limit einen eigenen Schalter: „Preislimit aktiv“ am Ladepunkt (`smartCostLimitActive`) und „Batterie Netzladen Preislimit aktiv“ am Standort (`batteryGridChargeLimitActive`).

- Aus löscht das Limit in evcc. Der Betrag bleibt in Symcon stehen.
- An setzt das Limit wieder auf diesen Betrag.
- Wird der Betrag selbst geschaltet, ist das Limit damit an.

Der Schalter stellt sich sofort um, die nächste Meldung von evcc korrigiert ihn. Lehnt evcc den Befehl ab, etwa bei eingeschalteter Automatik des Optimierers, stimmt er erst wieder, wenn evcc das Limit das nächste Mal sendet.

Beim ersten Anlegen steht der Schalter auf an, sobald ein Betrag ungleich 0 bekannt ist. Wurde das Limit in evcc schon früher gelöscht, stimmt das nicht. Einmal Ausschalten stellt es richtig.

evcc leert beim Beenden alle Werte. Der Schalter steht deshalb während eines Neustarts von evcc kurz auf aus, auch wenn ein Limit gesetzt ist.

### Instanzstatus

Der Status jeder Instanz zeigt, ob sie überhaupt Daten bekommen kann:

| Status | Bedeutung |
|---|---|
| 102 Instanz ist aktiv | Die Instanz hängt an einem aktiven MQTT Server und hat ein Topic. |
| 104 Instanz ist inaktiv | Es fehlt der MQTT Server, oder er (bzw. sein Server Socket) ist nicht aktiv. |
| 201 Kein MQTT Topic eingetragen | Das Feld `topic` ist leer. |
| 202 Kein Fahrzeugname eingetragen | Nur evcc Fahrzeug: `vehicleName` ist leer. |

201 und 202 stehen zusätzlich als Fehler im Log, die Behebung als „Konfiguration ist gültig“. Fehlt beim Anlegen einer Instanz eine Angabe, etwa der Fahrzeugname, zeigt das nur der Status; nach einem Neustart von Symcon steht eine weiter unvollständige Instanz wieder im Log. Solange einer der beiden ansteht, verarbeitet die Instanz keine Nachrichten, und das Schalten einer Variable endet mit einer Warnung statt mit einem Befehl an evcc.

Ob evcc tatsächlich sendet, zeigt der Status nicht. Steht er auf 102 und es kommen trotzdem keine Werte, liegt es an evcc selbst oder an Topic und ID (siehe unten).

### Typische Fehlerquellen

- falsches Topic-Präfix
- falsche ID (z. B. `loadPointId`, `sitePvId`)
- falscher Fahrzeugname (`vehicleName`)
- MQTT-Parent nicht verbunden oder falsch authentifiziert
- evcc ab 0.320 ohne Bridge direkt am MQTT Server: evcc startet nicht (siehe [Hinweis: MQTT 5 ab evcc 0.320.0](#hinweis-mqtt-5-ab-evcc-03200))

### Migrationshinweis: Batterie-Topics ab evcc 0.301.0

Mit evcc **0.301.0** (Februar 2026, [PR #24887](https://github.com/evcc-io/evcc/pull/24887)) wurde die MQTT-Struktur der Batterie geändert:

- Die Daten je Batterie liegen nun unter `evcc/site/battery/devices/<n>/...` statt `evcc/site/battery/<n>/...`.
- Die aggregierten Batteriewerte (`power`, `soc`, `energy`, `capacity`) liegen nun verschachtelt unter `evcc/site/battery/...` statt als flache Keys `batteryPower`, `batterySoc` usw.

Auswirkungen:

- **evcc Batterie:** Bei bestehenden Instanzen das Feld `topic` einmalig von `evcc/site/battery/` auf `evcc/site/battery/devices/` anpassen. Neue Instanzen verwenden diesen Wert bereits als Standard.
- **evcc Standort:** Die aggregierten Batteriewerte werden ab dieser Modulversion automatisch aus der neuen, verschachtelten Struktur gelesen, eine Anpassung ist nicht nötig.
- **PV und Aux** sind von der Änderung nicht betroffen.

### Hinweis: Lademodi ab evcc 0.316.0

Mit evcc **0.316.0** (September 2026, [PR #32490](https://github.com/evcc-io/evcc/pull/32490)) wurden die Lademodi neu geordnet:

- Aus „Nur PV" (`pv`) wurde „Smart" (`smart`).
- „Min + PV" (`minpv`) entfällt. Dasselbe Verhalten erreicht man jetzt mit „Smart" und der neuen Einstellung **Dauerhaft laden** (`alwaysCharge`: Aus, Dauerhaft, Bis Ladeende). „Bis Ladeende" setzt evcc beim Abstecken selbst zurück.

Das Modul **evcc Ladepunkt** erkennt die evcc-Version selbst: Sobald evcc die neuen Werte sendet, bietet der Lademodus Aus/Smart/Schnell an, und die Variable „Dauerhaft laden" wird angelegt. Mit älteren evcc-Versionen bleibt es bei Aus/Nur PV/Min + PV/Schnell. Eine Anpassung an der Instanz ist nicht nötig.

Skripte, die den Lademodus auf `pv` oder `minpv` vergleichen, müssen angepasst werden: evcc meldet ab 0.316 nur noch `smart`. Schalten mit den alten Werten nimmt evcc weiterhin an.

### Hinweis: Autarkie statt grüner Anteil ab evcc 0.321.0

evcc **0.321.0** hat `greenShareHome` und `greenShareLoadpoints` in `autarkyHome` und `autarkyLoadpoints` umbenannt. Das Modul **evcc Standort** schreibt beide Fassungen in dieselben Variablen „Grüner Anteil Zuhause“ und „Grüner Anteil Ladepunkte“ (Idents `greenShareHome` und `greenShareLoadpoints`).

Auch die Berechnung in evcc ist anders: Bis 0.320 zählte Strom aus der Hausbatterie voll als grün, ab 0.321 nur noch mit dem PV-Anteil des gespeicherten Stroms. Wer die Batterie aus dem Netz lädt, sieht deshalb niedrigere Werte.

Die beiden Variablen enthalten jetzt Prozentwerte von 0 bis 100. Bisher stand dort der Anteil von 0 bis 1 mit einem Prozentzeichen dahinter. Skripte, die den Wert auswerten, müssen angepasst werden, und in einem Archiv liegen ältere Werte noch in der alten Skala.

### Hinweis: MQTT 5 ab evcc 0.320.0

Seit evcc **0.320.0** (November 2026, [PR #36610](https://github.com/evcc-io/evcc/pull/36610)) verbindet sich evcc nur noch per MQTT 5. Der MQTT Server von Symcon kann nur MQTT 3.1.1 und weist die Verbindung ab. evcc startet dann nicht, die Oberfläche zeigt „Fehler beim Starten“ und im Log steht:

```
FATAL mqtt failed configuring mqtt: error connecting: failed to connect to mqtt://<Adresse>:<Port>: EOF
```

Statt `EOF` kann dort auch `context deadline exceeded` stehen. Die Umstellung ist in evcc gewollt, ein Rückweg zu MQTT 3.1.1 ist nicht vorgesehen ([evcc-io/evcc#36687](https://github.com/evcc-io/evcc/issues/36687)).

**Abhilfe mit einer Mosquitto-Bridge:** Auf dem evcc-Rechner läuft ein kleiner Mosquitto, mit dem evcc per MQTT 5 spricht. Mosquitto reicht die Meldungen per MQTT 3.1.1 an den MQTT Server in Symcon weiter und die Befehle aus Symcon zurück an evcc. In Symcon bleibt alles, wie es ist, Instanzen und Variablen ändern sich nicht.

Unter Debian oder Raspberry Pi OS:

```
sudo apt install mosquitto
sudo nano /etc/mosquitto/conf.d/evcc-bridge.conf
```

Inhalt der Datei, `<Symcon-IP>` und `<Port>` sind Adresse und Port des MQTT Servers in Symcon:

```
# Lokaler Broker nur für evcc
listener 1883 127.0.0.1
allow_anonymous true

# Bridge zum MQTT Server in Symcon (nur MQTT 3.1.1)
connection symcon
address <Symcon-IP>:<Port>
bridge_protocol_version mqttv311
try_private false
cleansession true
clientid evcc-bridge

# Meldungen von evcc hinaus, Befehle (.../set) aus Symcon herein
topic evcc/# out 0
topic evcc/+/+/set in 0
topic evcc/+/+/+/set in 0
topic evcc/+/+/+/+/set in 0
topic evcc/+/+/+/+/+/set in 0
```

Danach Mosquitto neu starten und für den Systemstart aktivieren:

```
sudo systemctl restart mosquitto
sudo systemctl enable mosquitto
```

In evcc unter MQTT als Broker `localhost:1883` eintragen und evcc neu starten. Ein paar Einzelheiten dazu:

- `try_private false` ist wichtig. Sonst kennzeichnet Mosquitto die Verbindung in der Protokollversion als Bridge, und Symcon lehnt sie wieder ab.
- Sind im MQTT Server in Symcon Benutzername und Passwort gesetzt, gehören `remote_username` und `remote_password` mit in den `connection`-Block.
- Heißt das Topic-Präfix in evcc nicht `evcc`, ist es in allen `topic`-Zeilen anzupassen.
- Statt der fünf `topic`-Zeilen geht auch `topic evcc/# both 0`. Dann schickt Symcon aber jede Meldung von evcc als Echo an die Bridge zurück.
- Läuft evcc in einem Container oder Mosquitto auf einem anderen Rechner, beim `listener` statt `127.0.0.1` eine Adresse angeben, die evcc erreicht, und diese in evcc eintragen.

**Mit eigenem Broker:** Wer ohnehin einen Mosquitto oder einen anderen Broker mit MQTT 5 betreibt, verbindet evcc direkt damit und legt in Symcon einen **MQTT Client** an, der mit diesem Broker verbunden ist. Die evcc-Instanzen arbeiten am MQTT Client genauso wie am MQTT Server, bestehende Instanzen hängt man an den Client um.

**Nur als Aufschub:** Wer die Bridge nicht gleich einrichten kann, bleibt vorerst bei evcc 0.319.1 und hält das Paket an (`sudo apt-mark hold evcc`). Jede künftige evcc-Version setzt MQTT 5 voraus.

## 6. Lizenz

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)

## 7. Spenden

Die Nutzung des Moduls ist kostenfrei. Niemand sollte sich verpflichtet fühlen, aber wenn das Modul gefällt, freue ich mich über eine Spende.

<a href="https://www.paypal.me/bumaas" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a>
