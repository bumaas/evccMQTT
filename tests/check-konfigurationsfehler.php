<?php

declare(strict_types=1);

/**
 * Was der Instanzstatus über die Konfiguration sagt, gilt auch für den Datenfluss (Code-Review
 * 30.11.2026, Befund 1):
 *  - Bei 201 (Topic leer) und 202 (Fahrzeugname leer) verarbeitet die Instanz keine Nachricht und
 *    veröffentlicht keinen Befehl; ein Schaltversuch endet mit einer Warnung statt still.
 *    Vorher hing an das leere Topic noch die ID, der Filter `.*1\/.*` ließ evcc/loadpoints/1/…
 *    und fremde Topics wie evcc/site/pv/1/… durch, und Befehle gingen an `1/mode/set`.
 *  - Ein Topic ohne abschließenden Schrägstrich ("evcc/loadpoints") meint dasselbe wie mit
 *    ("evcc/loadpoints/"). Vorher stand die Instanz auf 102, bekam aber nie Daten
 *    (Basis-Topic `evcc/loadpoints1/`).
 *  - Leerzeichen am Rand von Topic und Fahrzeugname zählen nicht (Nachreview 30.11.2026, Befund 1).
 *  - Bei 201 nennt das Debug jede verworfene Nachricht mit dem Grund, und die Kurzinfo der Instanz
 *    bleibt leer statt eines Rests wie "/1/" (Nachreview 30.11.2026, Befunde 2 und 3).
 *
 * Eingespielt werden die echten Mitschnitte aus tests/fixtures/evcc-*.json.
 *
 * Aufruf: php tests/check-konfigurationsfehler.php
 */

require_once __DIR__ . '/harness.php';

/** Je schaltbarem Modul eine Variable, die evcc als Setter kennt (siehe check-request-action.php). */
const SCHALTBAR = [
    'evccLoadPointId' => ['limitSoc', 80],
    'evccSite'        => ['bufferSoc', 50.0],
];

/** Schaltet und liefert [veröffentlichte Nachrichten, ausgelöste Warnungen]. */
function schalteUndBeobachte(object $instanz, string $ident, mixed $wert): array
{
    $warnungen = [];
    set_error_handler(static function (int $nr, string $text) use (&$warnungen): bool {
        $warnungen[] = $text;
        return true;
    }, E_USER_WARNING | E_USER_NOTICE | E_USER_ERROR);
    $vorher = count($instanz->gesendet);
    try {
        $instanz->schalte($ident, $wert);
    } finally {
        restore_error_handler();
    }
    return [array_slice($instanz->gesendet, $vorher), $warnungen];
}

$mitschnitte = glob(__DIR__ . '/fixtures/evcc-*.json');
pruefe($mitschnitte !== [], 'mindestens ein Mitschnitt in tests/fixtures/');

foreach ($mitschnitte as $datei) {
    $name        = basename($datei, '.json');
    $nachrichten = json_decode(file_get_contents($datei), true, 512, JSON_THROW_ON_ERROR)['nachrichten'];

    $fahrzeug = '';
    foreach ($nachrichten as $m) {
        if (preg_match('#^evcc/vehicles/([^/]+)/title$#', $m['topic'], $t) === 1) {
            $fahrzeug = $t[1];
            break;
        }
    }
    $properties = ['evccVehicleName' => ['vehicleName' => $fahrzeug], 'evccSiteStatistics' => ['scope' => 'total']];

    foreach (MODULE as $modul) {
        if ($modul === 'evccVehicleName' && $fahrzeug === '') {
            continue; // Mitschnitt ohne Fahrzeug
        }
        echo "== $name / $modul\n";
        $props    = $properties[$modul] ?? [];
        $standard = IPS_GetProperty(neueInstanz($modul)->id(), 'topic');

        // Referenz: Standard-Topic
        $ref = neueInstanz($modul, $props);
        spieleMitschnitt($ref, $name);

        // Topic ohne abschließenden Schrägstrich
        $ohne = neueInstanz($modul, ['topic' => rtrim($standard, '/')] + $props);
        spieleMitschnitt($ohne, $name);
        $soll = $ref->geschrieben();
        $ist  = $ohne->geschrieben();
        sort($soll);
        sort($ist);
        pruefe($ist === $soll, sprintf('%s: Topic "%s" ohne Schrägstrich schreibt dieselben Variablen wie "%s" (%d statt %d)',
            $modul, rtrim($standard, '/'), $standard, count($ist), count($soll)));
        pruefe($ohne->werte() == $ref->werte(), "$modul: Topic ohne Schrägstrich liefert dieselben Werte");

        // Leerzeichen am Rand von Topic und Fahrzeugname (etwa aus der Zwischenablage) zählen nicht
        // (Nachreview 30.11.2026, Befund 1: Status 102, aber Basis-Topic "evcc/loadpoints/ /1/")
        $randProps = ['topic' => ' ' . $standard . ' '] + $props;
        if (isset($randProps['vehicleName'])) {
            $randProps['vehicleName'] .= ' ';
        }
        $rand = neueInstanz($modul, $randProps);
        spieleMitschnitt($rand, $name);
        $ist = $rand->geschrieben();
        sort($ist);
        pruefe($ist === $soll, sprintf('%s: Topic "%s" mit Leerzeichen schreibt dieselben Variablen (%d statt %d)',
            $modul, $randProps['topic'], count($ist), count($soll)));

        // Leerzeichen vor dem abschließenden Schrägstrich zählen ebenso wenig
        // (Code-Review 30.11.2026, Befund 2: Basis-Topic "evcc/loadpoints /1/", Status 102 ohne Daten)
        $vorSchraegstrich = rtrim($standard, '/') . ' /';
        $vor              = neueInstanz($modul, ['topic' => $vorSchraegstrich] + $props);
        spieleMitschnitt($vor, $name);
        $ist = $vor->geschrieben();
        sort($ist);
        pruefe($ist === $soll, sprintf('%s: Topic "%s" schreibt dieselben Variablen (%d statt %d)',
            $modul, $vorSchraegstrich, count($ist), count($soll)));

        // Topic nur aus Schrägstrichen und Leerzeichen ist leer: Status 201 wie in Beta 54
        // (Code-Review 30.11.2026, Befund 1: build 55 zeigte 102 und das Basis-Topic "/ /")
        foreach (['/', '/ /', ' / / ', "\t/"] as $nurTrenner) {
            $t = neueInstanz($modul, ['topic' => $nurTrenner] + $props);
            pruefe($t->status() === 201, sprintf('%s: Topic "%s" -> Status 201 (ist %d)', $modul, $nurTrenner, $t->status()));
        }

        // Topic leer: Status 201, nichts wird verarbeitet
        $leer = neueInstanz($modul, ['topic' => ''] + $props);
        pruefe($leer->status() === 201, "$modul: leeres Topic -> Status 201 (ist {$leer->status()})");
        $vorherWerte = $leer->werte();
        spieleMitschnitt($leer, $name);
        pruefe($leer->geschrieben() === [], "$modul: bei Status 201 wird kein Wert geschrieben ("
            . implode(', ', array_slice($leer->geschrieben(), 0, 5)) . ')');
        pruefe($leer->werte() == $vorherWerte, "$modul: bei Status 201 bleiben alle Variablen unverändert");
        // Nachreview 30.11.2026, Befunde 2 und 3: Das Verwerfen steht im Debug, die Kurzinfo zeigt kein Rest-Topic
        pruefe(verworfenImDebug($leer, 201), "$modul: bei Status 201 nennt das Debug verworfene Nachrichten mit dem Grund");
        $summary = IPS_GetObject($leer->id())['ObjectSummary'];
        pruefe($summary === '', "$modul: bei Status 201 bleibt die Kurzinfo leer (ist \"$summary\")");

        if (isset(SCHALTBAR[$modul])) {
            [$ident, $wert] = SCHALTBAR[$modul];

            [$refGesendet] = schalteUndBeobachte($ref, $ident, $wert);
            [$ohneGesendet] = schalteUndBeobachte($ohne, $ident, $wert);
            pruefe(count($refGesendet) === 1 && array_column($ohneGesendet, 'Topic') === array_column($refGesendet, 'Topic'),
                sprintf('%s: Schalten mit Topic ohne Schrägstrich geht an %s (ist %s)', $modul,
                    $refGesendet[0]['Topic'] ?? '?', json_encode(array_column($ohneGesendet, 'Topic'), JSON_UNESCAPED_SLASHES)));

            [$leerGesendet, $warnungen] = schalteUndBeobachte($leer, $ident, $wert);
            pruefe($leerGesendet === [], sprintf('%s: bei Status 201 wird nichts veröffentlicht (%s)', $modul,
                json_encode(array_column($leerGesendet, 'Topic'), JSON_UNESCAPED_SLASHES)));
            pruefe(count($warnungen) === 1 && str_contains($warnungen[0], 'No MQTT topic entered'),
                "$modul: Schalten bei Status 201 meldet den Grund als Warnung (" . json_encode($warnungen, JSON_UNESCAPED_UNICODE) . ')');
        }
    }

    if ($fahrzeug !== '') {
        echo "== $name / evccVehicleName ohne Namen\n";
        $fz = neueInstanz('evccVehicleName');
        pruefe($fz->status() === 202, "evccVehicleName: ohne Fahrzeugnamen Status 202 (ist {$fz->status()})");
        spieleMitschnitt($fz, $name);
        pruefe($fz->geschrieben() === [], 'evccVehicleName: bei Status 202 wird kein Wert geschrieben');
        // Keine Debug-Prüfung: Der Filter "evcc/vehicles//" lässt nichts durch, ReceiveData läuft nie
        $summary = IPS_GetObject($fz->id())['ObjectSummary'];
        pruefe($summary === '', "evccVehicleName: bei Status 202 bleibt die Kurzinfo leer (ist \"$summary\")");
    }
}

/** Hat ReceiveData mindestens eine Nachricht mit Hinweis auf den Fehlerstatus verworfen? */
function verworfenImDebug(object $instanz, int $status): bool
{
    foreach ($instanz->debug as [$nachricht, $daten]) {
        if ($nachricht === 'ReceiveData' && str_starts_with($daten, "discarded, status $status: ")) {
            return true;
        }
    }
    return false;
}

ergebnis();
