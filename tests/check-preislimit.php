<?php

declare(strict_types=1);

/**
 * Preislimits lassen sich abschalten (smartCostLimit am Ladepunkt, batteryGridChargeLimit am Standort):
 *  - Aus sendet "none" (evcc: isEmpty in server/mqtt_setter.go), An sendet den zuletzt bekannten Wert;
 *  - eine leere Nutzlast heißt „kein Limit" (evcc: nil löscht den Wert), der Betrag bleibt als Gedächtnis stehen;
 *  - eine Zahl, auch 0 oder negativ, heißt „Limit aktiv";
 *  - beim ersten Anlegen gilt ein bereits bekanntes Limit als aktiv, danach zählt nur, was evcc sendet.
 *
 * Der Mitschnitt evcc-0.321.1 enthält einen Neustart mit gesetztem Limit und das Aus- und
 * Einschalten von smartCostLimit über den MQTT Server von Symcon.
 *
 * Aufruf: php tests/check-preislimit.php
 */

require_once __DIR__ . '/harness.php';

/** Verlauf eines Idents: jeder geschriebene Wert, der vom vorigen abweicht. */
function verlauf(object $inst, string $ident): array
{
    $werte = [];
    foreach ($inst->writes as [$i, $wert]) {
        if ($i === $ident && ($werte === [] || end($werte) !== $wert)) {
            $werte[] = $wert;
        }
    }
    return $werte;
}

/** Schaltet und gibt die gesendeten Befehle als "Topic = Payload" zurück. */
function befehle(object $inst, string $ident, mixed $wert): array
{
    $inst->gesendet = [];
    $inst->schalte($ident, $wert);
    return array_map(static fn(array $b): string => $b['Topic'] . ' = ' . $b['Payload'], $inst->gesendet);
}

const LIMITS = [
    ['evccLoadPointId', 'smartCostLimit', 'smartCostLimitActive', 'evcc/loadpoints/1/smartCostLimit', 0.185],
    ['evccSite', 'batteryGridChargeLimit', 'batteryGridChargeLimitActive', 'evcc/site/batteryGridChargeLimit', 0.08],
];

foreach (LIMITS as [$modul, $limit, $aktiv, $topic, $betrag]) {
    echo "== $modul/$limit\n";
    $inst = neueInstanz($modul);
    pruefe(($inst->werte()[$aktiv] ?? null) === false, "$aktiv: frische Instanz ohne Limit steht auf aus");

    spieleMitschnitt($inst, 'evcc-0.321.1');
    pruefe(($inst->werte()[$aktiv] ?? null) === true, "$aktiv: nach dem Mitschnitt an");
    pruefe($inst->werte()[$limit] === $betrag, "$limit: nach dem Mitschnitt $betrag");
    $soll = $limit === 'smartCostLimit' ? [true, false, true, false, true] : [true, false, true];
    pruefe(verlauf($inst, $aktiv) === $soll, "$aktiv: folgt Neustart und Schalten: " . json_encode(verlauf($inst, $aktiv)));
    pruefe(verlauf($inst, $limit) === [$betrag], "$limit: Betrag bleibt durchgehend stehen: " . json_encode(verlauf($inst, $limit)));

    pruefe(befehle($inst, $aktiv, false) === ["$topic/set = none"], 'Aus sendet none: ' . json_encode($inst->gesendet));
    pruefe(($inst->werte()[$aktiv] ?? null) === true, 'bis zur Bestätigung durch evcc bleibt die Anzeige auf an');
    empfange($inst, $topic, '');
    pruefe(($inst->werte()[$aktiv] ?? null) === false && $inst->werte()[$limit] === $betrag, 'leere Nutzlast: aus, Betrag bleibt');
    pruefe(befehle($inst, $aktiv, true) === ["$topic/set = $betrag"], 'An sendet den gemerkten Betrag: ' . json_encode($inst->gesendet));
    pruefe(befehle($inst, $limit, 0.2) === ["$topic/set = 0.2"], 'Schalten des Betrags sendet weiter die Zahl');

    empfange($inst, $topic, '0');
    pruefe(($inst->werte()[$aktiv] ?? null) === true && $inst->werte()[$limit] === 0.0, '0 ist ein echtes Limit');
    empfange($inst, $topic, '');
    empfange($inst, $topic, '-0.05');
    pruefe(($inst->werte()[$aktiv] ?? null) === true && $inst->werte()[$limit] === -0.05, 'negatives Limit ist aktiv');

    // Von selbst wieder auf an stellt es kein ApplyChanges
    empfange($inst, $topic, '');
    IPS_ApplyChanges($inst->id());
    pruefe(($inst->werte()[$aktiv] ?? null) === false, 'ApplyChanges ändert den Zustand nicht');

    // Update aus einer Modulversion ohne die Variable: Betrag ist da, Schalter fehlt noch
    empfange($inst, $topic, (string) $betrag);
    $vid = @IPS_GetObjectIDByIdent($aktiv, $inst->id());
    if ($vid) {
        IPS_DeleteVariable($vid);
    }
    $inst = neustart($inst);
    pruefe(($inst->werte()[$aktiv] ?? null) === true, 'Update mit bekanntem Limit: Schalter startet auf an');
}

ergebnis();
