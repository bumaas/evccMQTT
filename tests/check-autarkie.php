<?php

declare(strict_types=1);

/**
 * Grüner Anteil und Autarkie am Standort:
 *  - evcc 0.321 hat greenShareHome/greenShareLoadpoints in autarkyHome/autarkyLoadpoints umbenannt;
 *    beide Schreibweisen landen in denselben Variablen;
 *  - evcc sendet einen Anteil von 0 bis 1, die Variablen zeigen Prozent.
 *
 * Der Mitschnitt von 0.321.1 entstand nachts, der Anteil ist dort durchgehend 0. Für einen Wert
 * dazwischen dienen die Nutzlasten aus 0.315.0 unter dem neuen Topicnamen.
 *
 * Aufruf: php tests/check-autarkie.php
 */

require_once __DIR__ . '/harness.php';

const UMBENANNT = ['greenShareHome' => 'autarkyHome', 'greenShareLoadpoints' => 'autarkyLoadpoints'];

/** Letzte nicht leere Nutzlast je Topic. */
function letzteWerte(string $name): array
{
    $werte = [];
    foreach (json_decode(file_get_contents(__DIR__ . "/fixtures/$name.json"), true, 512, JSON_THROW_ON_ERROR)['nachrichten'] as $m) {
        if ($m['payload'] !== '') {
            $werte[$m['topic']] = $m['payload'];
        }
    }
    return $werte;
}

function gleich(mixed $ist, float $soll): bool
{
    return is_float($ist) && abs($ist - $soll) < 1e-6;
}

$alt = letzteWerte('evcc-0.315.0');
$neu = letzteWerte('evcc-0.321.1');

foreach (UMBENANNT as $green => $autarky) {
    echo "== $green / $autarky\n";
    pruefe(!isset($neu["evcc/site/$green"]) && isset($neu["evcc/site/$autarky"]), "evcc 0.321.1 sendet nur noch $autarky");

    $inst = neueInstanz('evccSite');
    spieleMitschnitt($inst, 'evcc-0.315.0');
    $soll = (float) $alt["evcc/site/$green"] * 100;
    pruefe(gleich($inst->werte()[$green], $soll), "evcc 0.315.0: $green in Prozent ($soll): " . json_encode($inst->werte()[$green]));

    spieleMitschnitt($inst, 'evcc-0.321.1');
    pruefe(gleich($inst->werte()[$green], (float) $neu["evcc/site/$autarky"] * 100), "evcc 0.321.1: $autarky schreibt $green");
    pruefe(!in_array("evcc/site/$autarky", $inst->unerwartet(), true), "$autarky gilt nicht als unerwartet");

    empfange($inst, "evcc/site/$autarky", '0.885');
    pruefe(gleich($inst->werte()[$green], 88.5), "$autarky 0.885 ergibt 88,5 %: " . json_encode($inst->werte()[$green]));
    empfange($inst, "evcc/site/$autarky", '');
    pruefe(gleich($inst->werte()[$green], 88.5), 'leere Nutzlast lässt den Wert stehen');
}

ergebnis();
