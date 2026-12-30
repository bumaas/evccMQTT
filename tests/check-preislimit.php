<?php

declare(strict_types=1);

/**
 * Preislimits lassen sich abschalten (smartCostLimit am Ladepunkt, batteryGridChargeLimit am Standort):
 *  - Aus sendet "none" (evcc: isEmpty in server/mqtt_setter.go), An sendet den zuletzt bekannten Wert;
 *  - eine leere Nutzlast heißt „kein Limit" (evcc: nil löscht den Wert), der Betrag bleibt als Gedächtnis stehen;
 *  - eine Zahl, auch 0 oder negativ, heißt „Limit aktiv";
 *  - beim ersten Anlegen gilt ein bereits bekanntes Limit als aktiv;
 *  - der Schalter folgt dem Schalten sofort: evcc meldet nur Änderungen, ein falscher Startwert ließe sich
 *    sonst nicht korrigieren. Geht der Befehl nicht hinaus, bleibt er stehen;
 *  - der Betrag wird vor dem Schalter geschrieben, damit ein Ereignis auf den Schalter den neuen Betrag liest.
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

/** Spielt den Mitschnitt 0.321.1 nur bis zur Sekunde $bis ein. */
function spieleBis(object $inst, float $bis): void
{
    foreach (json_decode(file_get_contents(__DIR__ . '/fixtures/evcc-0.321.1.json'), true, 512, JSON_THROW_ON_ERROR)['nachrichten'] as $m) {
        if ($m['t'] < $bis) {
            empfange($inst, $m['topic'], $m['payload'], $m['retain']);
        }
    }
}

/** Update aus einer Modulversion ohne den Schalter: Variable entfernen, Symcon neu starten. */
function update(object $inst, string $aktiv): object
{
    $vid = @IPS_GetObjectIDByIdent($aktiv, $inst->id());
    if ($vid) {
        IPS_DeleteVariable($vid);
    }
    return neustart($inst);
}

/** Schaltet und gibt die gesendeten Befehle als "Topic = Payload" zurück. */
function befehle(object $inst, string $ident, mixed $wert): array
{
    $inst->gesendet = [];
    $inst->schalte($ident, $wert);
    return array_map(static fn(array $b): string => $b['Topic'] . ' = ' . $b['Payload'], $inst->gesendet);
}

const LIMITS = [
    // letzter Wert: Sekunde im Mitschnitt, zu der das Limit leer ist (Ausschalten bzw. evcc-Stopp)
    ['evccLoadPointId', 'smartCostLimit', 'smartCostLimitActive', 'evcc/loadpoints/1/smartCostLimit', 0.185, 60.0],
    ['evccSite', 'batteryGridChargeLimit', 'batteryGridChargeLimitActive', 'evcc/site/batteryGridChargeLimit', 0.08, 15.0],
];
$server = neuerMqttServer();

foreach (LIMITS as [$modul, $limit, $aktiv, $topic, $betrag, $leerBei]) {
    echo "== $modul/$limit\n";
    $inst = neueInstanz($modul);
    verbinde($inst, $server);
    pruefe(($inst->werte()[$aktiv] ?? null) === false, "$aktiv: frische Instanz ohne Limit steht auf aus");

    spieleMitschnitt($inst, 'evcc-0.321.1');
    pruefe(($inst->werte()[$aktiv] ?? null) === true, "$aktiv: nach dem Mitschnitt an");
    pruefe($inst->werte()[$limit] === $betrag, "$limit: nach dem Mitschnitt $betrag");
    $soll = $limit === 'smartCostLimit' ? [true, false, true, false, true] : [true, false, true];
    pruefe(verlauf($inst, $aktiv) === $soll, "$aktiv: folgt Neustart und Schalten: " . json_encode(verlauf($inst, $aktiv)));
    pruefe(verlauf($inst, $limit) === [$betrag], "$limit: Betrag bleibt durchgehend stehen: " . json_encode(verlauf($inst, $limit)));

    pruefe(befehle($inst, $aktiv, false) === ["$topic/set = none"], 'Aus sendet none: ' . json_encode($inst->gesendet));
    pruefe(($inst->werte()[$aktiv] ?? null) === false && $inst->werte()[$limit] === $betrag, 'die Anzeige folgt dem Schalten sofort');
    empfange($inst, $topic, '');
    pruefe(($inst->werte()[$aktiv] ?? null) === false && $inst->werte()[$limit] === $betrag, 'leere Nutzlast: aus, Betrag bleibt');
    pruefe(befehle($inst, $aktiv, true) === ["$topic/set = $betrag"], 'An sendet den gemerkten Betrag: ' . json_encode($inst->gesendet));
    pruefe(($inst->werte()[$aktiv] ?? null) === true, 'nach An steht die Anzeige sofort auf an');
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
    $inst = update($inst, $aktiv);
    pruefe(($inst->werte()[$aktiv] ?? null) === true, 'Update mit bekanntem Limit: Schalter startet auf an');

    // Limit in evcc längst gelöscht, dann Update: evcc antwortet auf none nicht, weil sich nichts ändert
    $inst = neueInstanz($modul);
    verbinde($inst, $server);
    spieleBis($inst, $leerBei);
    $inst = update($inst, $aktiv);
    pruefe($inst->werte()[$limit] === $betrag, "gelöschtes Limit, Update: Betrag $betrag steht noch da");
    befehle($inst, $aktiv, false);
    pruefe(($inst->werte()[$aktiv] ?? null) === false, 'gelöschtes Limit, Update: Aus stellt den falschen Startwert richtig');

    // Echtes Limit 0, dann Update: Startwert aus, An muss ihn ohne Antwort von evcc richtigstellen
    empfange($inst, $topic, '0');
    $inst = update($inst, $aktiv);
    befehle($inst, $aktiv, true);
    pruefe(($inst->werte()[$aktiv] ?? null) === true, 'Limit 0, Update: An stellt den Startwert richtig');

    // Reihenfolge: erst der Betrag, dann der Schalter
    empfange($inst, $topic, '');
    $inst->writes = [];
    empfange($inst, $topic, '0.25');
    pruefe(array_column($inst->writes, 0) === [$limit, $aktiv], 'Betrag wird vor dem Schalter geschrieben: ' . json_encode(array_column($inst->writes, 0)));

    // Ohne aktiven MQTT Server geht kein Befehl hinaus, die Anzeige bleibt
    serverStatus($server, IS_INACTIVE, $inst);
    befehle($inst, $aktiv, false);
    pruefe(($inst->werte()[$aktiv] ?? null) === true, 'MQTT Server nicht aktiv: Anzeige bleibt stehen');
    serverStatus($server, IS_ACTIVE, $inst);

    // Fehlerstatus 201: Warnung statt Befehl, die Anzeige bleibt
    IPS_SetProperty($inst->id(), 'topic', '');
    IPS_ApplyChanges($inst->id());
    try {
        befehle($inst, $aktiv, false);
    } catch (ErrorException) {
        // die Harness macht aus der Warnung eine Ausnahme
    }
    set_error_handler(static fn(): bool => true, E_USER_WARNING); // wie in Symcon: Warnung, danach läuft es weiter
    befehle($inst, $aktiv, false);
    restore_error_handler();
    pruefe($inst->gesendet === [] && ($inst->werte()[$aktiv] ?? null) === true, 'Status 201: nichts gesendet, Anzeige bleibt stehen');
}

ergebnis();
