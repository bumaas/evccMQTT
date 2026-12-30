# evccMQTT — Projektwissen

Symcon-Modulbibliothek **„evcc"** (`library.json`, Kennung bumaas): integriert
[evcc](https://evcc.io) über MQTT in Symcon. 8 Module, je eines pro
evcc-Datenbereich:

| Modul | evcc-Bereich (MQTT-Topic) |
|---|---|
| `evccSite` | `evcc/site/` (Standort-Aggregate, schreibbare Regler) |
| `evccLoadPointId` | `evcc/loadpoints/<id>/` (Ladepunkt) |
| `evccVehicleName` | `evcc/vehicles/<name>/` (Fahrzeug) |
| `evccSitePvId` | `evcc/site/pv/<id>/` (einzelne PV-Anlage) |
| `evccSiteBatteryId` | `evcc/site/battery/devices/<id>/` (einzelne Batterie, evcc ≥ 0.301) |
| `evccSiteAuxId` | `evcc/site/aux/<id>/` (extern geregeltes Gerät) |
| `evccSiteStatistics` | `evcc/site/statistics/<scope>/` |
| `evccSiteForecasts` | `evcc/site/forecast/` |

## Architektur

- **`libs/Themes.php`** ist die zentrale Datendatei: pro Modul ein Backed-Enum
  (`<Name>Ident`, Werte = MQTT-Topic-Elemente = Variablen-Idents) und eine
  Theme-Klasse (`<Name> extends ThemeBasics`) mit `$properties`
  (Ident → `IPS_VAR_TYPE`, `IPS_PRESENTATION`, `IPS_VAR_NAME`, optional
  `IPS_VAR_ACTION`/`IPS_VAR_FACTOR`). Die module.php sind dünn:
  `registerVariables()` via `MaintainVariable`, `ReceiveData()` mappt
  Topic-Endelemente auf Idents, `RequestAction()` published `<topic>/<ident>/set`.
- **Presentations statt Profile**: `IPS_PRESENTATION` enthält direkt die
  `VARIABLE_PRESENTATION_*`-Arrays (Legacy-Profile gibt es nicht mehr).
- **Instanzstatus** (alle Module, Code in `MQTTHelper`): `registerStatusMessages()` am
  **Ende** von `Create()` (nach `SetStatus` ist die Instanz nicht mehr IS_CREATING, dann
  wirft der Stub bei jedem `Register*`), `watchParent()` am Ende von `ApplyChanges()`.
  Hop-by-Hop: IM_CHANGESTATUS auf dem Parent, FM_CONNECT/FM_DISCONNECT auf sich selbst.
  102 aktiv, 104 kein aktiver MQTT Server, 201 Topic leer, 202 Fahrzeugname leer
  (`evccVehicleName` überschreibt `configurationError()`). Im `status`-Abschnitt der
  form.json stehen nur 201/202; 102 und 104 behalten die Standardtexte von Symcon
  (Hausbrauch). Live am nuc mit Wegwerf-Instanz belegt (30.11.2026).
  Bei 201/202 verwerfen `prepareMQTTData()` und `mqttCommand()` alles (Schalten endet mit
  `E_USER_WARNING`, das Debug nennt jede verworfene Nachricht), die Kurzinfo bleibt leer: leeres
  Topic plus ID ergab sonst den Filter `.*1\/.*`. Ins Log kommt ein Fehlerstatus nicht beim Anlegen
  (Buffer `StatusNeu`, gesetzt in `Create()` bei KR_READY ohne Kinder), wohl aber nach Neustart und
  Modul-Reload; „Configuration is valid“ nur, wenn der Fehler im Log stand (Buffer `StatusGemeldet`).
  Entscheidung Burkhard 30.11.2026; Neustart im Test über `neustart()` in `tests/harness.php`. Das Basis-Topic
  kommt in jedem Modul aus `topicPrefix()` (genau ein abschließender `/`; Leerzeichen und `/` am Ende fallen
  zusammen weg, ein Feld nur aus Trennern wie `/ /` ergibt 201); Test
  `tests/check-konfigurationsfehler.php`.
- **Preislimits** (`LimitHelper`, Ladepunkt und Standort): Zu `smartCostLimit` und `batteryGridChargeLimit`
  gehört je ein Schalter `…LimitActive` ohne eigenes evcc-Topic. Aus sendet `none` (eine leere Nutzlast verwirft
  evcc, 0 ist ein echtes Limit), an den gemerkten Betrag. Von evcc heißt leer „kein Limit“, der Betrag bleibt stehen.
  evcc leert beim Beenden alle Topics, der Schalter geht beim Neustart also kurz auf aus (Mitschnitt 0.321.1).
  Startwert beim ersten Anlegen: an, wenn der Betrag ungleich 0 ist; das kann falsch sein. Weil evcc nur Änderungen
  meldet, stellt sich der Schalter beim Schalten selbst um (nur wenn der Befehl hinausgeht). `updateLimitActive()`
  erst nach dem Schreiben des Betrags aufrufen. Test `tests/check-preislimit.php`.
- **`libs/helper/`**: nur die drei Traits, die die Module wirklich einbinden:
  `MQTTHelper.php` (`prepareMQTTData()`/`mqttCommand()`, Instanzstatus, alle Module),
  `IdentHelper.php` (Ident-Migration, Ladepunkt und Prognosen) und `LimitHelper.php`. Ungenutzte Helfer
  nicht wieder ablegen; ein Store-Reviewer greppt auch toten Code (der frühere
  WebhookHelper rief `IPS_SetProperty` auf).

## Übersetzungskonzept (zweigleisig!)

1. **form.json-Captions und Variablennamen** (`IPS_VAR_NAME` läuft durch
   `$this->Translate()`) → `locale.json` **des jeweiligen Moduls** (de).
2. **Presentation-Texte** (OPTIONS-Captions wie „Off"/„Only PV", PREFIX) →
   zentrale **`libs/locale_profile.json`**, angewendet von
   `ThemeBasics::translatePresentationValue()` über `IPS_GetSystemLanguage()`.
   SUFFIXe sind Einheiten und werden nicht übersetzt.

## Tests / CI

- `C:/php/php tests/check_locale.php` — prüft beide Gleise auf Vollständigkeit
  (stubbt die IPS-Konstanten und lädt `libs/Themes.php` per Reflection;
  Exit-Code 1 bei fehlenden Übersetzungen). Bei neuen Variablen/Optionen in
  `Themes.php` schlägt der Check so lange fehl, bis die de-Schlüssel ergänzt sind.
- `C:/php/php tests/check_presentations.php` — prüft, dass jede Darstellung nur
  Parameter setzt, die es in dieser Darstellung gibt (Symcon 9.1 validiert das selbst).
- `C:/php/php tests/check-darstellungen-91.php` — prüft jede Darstellung aus `Themes.php`
  (samt Varianten) wie der 9.1-Kernel: Parameter je **Variablentyp** (z. B. kein
  `THOUSANDS_SEPARATOR` bei Strings) und **Unterfelder von OPTIONS/INTERVALS** (`Color` gibt es
  nur in der Aufzählung, die Wertanzeige will `ColorActive`/`ColorValue`). Regeln aus dem
  Mitschnitt `tests/fixtures/darstellungen-9.1.json` (`IPS_GetPresentation`); Gegenprobe sind die
  zwei echten, von 9.1 abgelehnten Darstellungen aus Neustadt. Ablehnungen bleiben am Modul still,
  sie fallen erst bei der Sync Remote auf.
- **Modultests gegen den Kernel-Stub:** `tests/stubs` ist das Submodul
  symcon/SymconStubs, gepinnt auf `be1e942` (nie `submodule update --remote`).
  `tests/harness.php` legt Instanzen aller 8 Module an (`neueInstanz($modul, $props)`),
  stellt MQTT-Nachrichten über den echten `ReceiveDataFilter` zu (`empfange()`,
  `spieleMitschnitt()`) und zeichnet Veröffentlichtes in `$gesendet` auf.
  Neue Module in `MODULE` eintragen — `check-variable-registration.php` schlägt sonst fehl.
  Der Stub verschickt keine Kernel-Nachrichten und kennt keinen MQTT Server:
  `neuerMqttServer()` legt einen Stellvertreter mit den Kenndaten aus dem Mitschnitt
  `tests/fixtures/mqtt-server-modul.json` an, `zustellen()`/`verbinde()`/`trenne()`/
  `serverStatus()` liefern Nachrichten nur bei bestehender Registrierung aus
  (`tests/check-instance-status.php`).
- **Fixtures sind echte Mitschnitte** (`tests/fixtures/evcc-<version>.json`), aufgenommen
  mit `tests/tools/mitschnitt.php aufnehmen` **während eines evcc-Neustarts** (sonst
  fehlen die Konfigurationswerte) und mit `… ablegen` anonymisiert (Standortname,
  EEBUS-Kennungen). Bei jedem Topic-Wechsel von evcc einen neuen Mitschnitt anlegen,
  den alten behalten — er belegt die Abwärtskompatibilität.
- `tests/check-readme.php` hält die README beim Code: Module, Formularfelder
  und -optionen, Standard-Topics, Prognosearten und die Tabelle der
  schaltbaren Variablen (zwischen `<!-- schaltbar:begin/end -->`) werden aus
  Code und `Themes.php` abgeleitet und in der README gesucht. Neue schaltbare
  Variable → Tabellenzeile ergänzen, sonst ist die CI rot. Verhaltensänderungen
  und Migrationshinweise prüft er nicht — die bleiben Handarbeit vor der Beta.
- CI: `.github/workflows/check.yml` (php -l, JSON-Validität, danach jede
  `tests/check*.php` per Glob) — Badge im README. Checkout mit `submodules: true`.

## Konventionen

- Version/Build/Datum in `library.json`; Commit-Subject
  `<version> build <NN>: <Beschreibung>` (Details: globale CLAUDE.md,
  „Build-/Versionspflege").
- evcc-Topic-Änderungen der Vergangenheit (für Kompatibilitätsfragen):
  `phases/set` → `phasesConfigured/set`; Batterie-Aggregate liegen seit
  evcc 0.301 verschachtelt (`battery/power` → Ident `batteryPower`,
  Sonderbehandlung in `evccSite::ReceiveData()`); evcc 0.316 Mode-Redesign
  (`pv` → `smart`, `minpv` → `alwaysCharge` off/on/once) — `evccLoadPointId`
  erkennt das Schema an den Daten (Attribut `smartModes`) und wählt die
  Darstellung über `IPS_PRESENTATION_VARIANTS` in `Themes.php`; evcc 0.321
  `greenShareHome/Loadpoints` → `autarkyHome/Loadpoints` (`RENAMED_ELEMENTS` in
  `evccSite`, Idents bleiben; Anteil 0..1, seit 1.4 als Prozent gespeichert).
- **`T:\modules\evccMQTT` ist das Live-Modulverzeichnis des nuc** — jede
  Dateiänderung wirkt sofort. Änderungen an Idents/Variablenlogik in einem
  Worktree außerhalb bauen und nach dem Übernehmen sofort `MC_ReloadModule`.
