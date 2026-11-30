<?php

declare(strict_types=1);

/**
 * Für jedes Modul: Der Instanzstatus zeigt, ob die Instanz überhaupt Daten bekommen kann
 * (Store-Review Punkt 3). Ohne aktiven MQTT Server steht sie auf 104, mit leerem Topic auf 201,
 * das Fahrzeug ohne Namen auf 202; nur wenn alles passt, auf 102.
 *
 * Den Status des MQTT Servers verfolgt die Instanz Hop für Hop: Sie registriert IM_CHANGESTATUS
 * auf ihrem Parent und FM_CONNECT/FM_DISCONNECT auf sich selbst. Der Kernel-Stub verschickt keine
 * Nachrichten; zustellen() liefert sie so aus wie der Kernel, nur bei bestehender Registrierung.
 *
 * Aufruf: php tests/check-instance-status.php
 */

require_once __DIR__ . '/harness.php';

const KEIN_TOPIC        = 201;
const KEIN_FAHRZEUGNAME = 202;

/** Pflichtangaben je Modul, damit überhaupt Topics ankommen können. */
const GUELTIG = ['evccVehicleName' => ['vehicleName' => 'db:6']];

foreach (MODULE as $modul) {
    echo "== $modul\n";

    // Formular: jeder eigene Fehlerstatus hat eine Beschriftung; 102 und 104 behalten den
    // Standardtext von Symcon (Hausbrauch, keine eigenen Einträge)
    $form   = json_decode(file_get_contents(dirname(__DIR__) . "/$modul/form.json"), true, 512, JSON_THROW_ON_ERROR);
    $codes  = array_column($form['status'] ?? [], 'caption', 'code');
    pruefe(!isset($codes[IS_ACTIVE]) && !isset($codes[IS_INACTIVE]), "$modul: form.json überschreibt 102 und 104 nicht");
    $soll   = [KEIN_TOPIC];
    if ($modul === 'evccVehicleName') {
        $soll[] = KEIN_FAHRZEUGNAME;
    }
    foreach ($soll as $code) {
        pruefe(($codes[$code] ?? '') !== '', "$modul: form.json beschreibt Status $code");
    }

    // ohne Parent
    $m = neueInstanz($modul, GUELTIG[$modul] ?? []);
    $logsNachAnlegen = count($m->logs()); // ein Fahrzeug ist vor dem Setzen des Namens kurz auf 202
    pruefe($m->status() === IS_INACTIVE, "$modul: ohne MQTT Server Status 104 (ist {$m->status()})");
    pruefe(in_array(FM_CONNECT, $m->nachrichten()[$m->id()] ?? [], true), "$modul: FM_CONNECT auf sich selbst registriert");
    pruefe(in_array(FM_DISCONNECT, $m->nachrichten()[$m->id()] ?? [], true), "$modul: FM_DISCONNECT auf sich selbst registriert");

    // mit aktivem MQTT Server verbunden
    $s1 = neuerMqttServer(IS_ACTIVE);
    verbinde($m, $s1);
    pruefe(in_array(IM_CHANGESTATUS, $m->nachrichten()[$s1] ?? [], true), "$modul: IM_CHANGESTATUS auf dem MQTT Server registriert");
    pruefe($m->status() === IS_ACTIVE, "$modul: am aktiven MQTT Server Status 102 (ist {$m->status()})");

    // MQTT Server wird inaktiv und wieder aktiv
    serverStatus($s1, IS_INACTIVE, $m);
    pruefe($m->status() === IS_INACTIVE, "$modul: MQTT Server inaktiv -> Status 104 (ist {$m->status()})");
    serverStatus($s1, IS_ACTIVE, $m);
    pruefe($m->status() === IS_ACTIVE, "$modul: MQTT Server wieder aktiv -> Status 102 (ist {$m->status()})");

    // MQTT Server mit Fehlerstatus (z. B. Port belegt) zählt als nicht aktiv
    serverStatus($s1, 200, $m);
    pruefe($m->status() === IS_INACTIVE, "$modul: MQTT Server im Fehlerstatus -> Status 104 (ist {$m->status()})");
    serverStatus($s1, IS_ACTIVE, $m);

    // getrennt
    trenne($m);
    pruefe($m->status() === IS_INACTIVE, "$modul: vom MQTT Server getrennt -> Status 104 (ist {$m->status()})");
    pruefe(!isset($m->nachrichten()[$s1]), "$modul: Registrierung am alten MQTT Server aufgehoben");

    // an einen anderen MQTT Server gehängt, der zunächst inaktiv ist
    $s2 = neuerMqttServer(IS_INACTIVE);
    verbinde($m, $s2);
    pruefe($m->status() === IS_INACTIVE, "$modul: am inaktiven MQTT Server Status 104 (ist {$m->status()})");
    serverStatus($s2, IS_ACTIVE, $m);
    pruefe($m->status() === IS_ACTIVE, "$modul: zweiter MQTT Server wird aktiv -> Status 102 (ist {$m->status()})");
    serverStatus($s1, IS_INACTIVE, $m);
    pruefe($m->status() === IS_ACTIVE, "$modul: der alte MQTT Server ändert nichts mehr (ist {$m->status()})");

    // 102/104 sind Betriebszustände, keine Fehler: nichts im Log
    pruefe(neueLogs($m, $logsNachAnlegen) === [], "$modul: Wechsel zwischen 102 und 104 schreiben nichts ins Log");

    // leeres Topic schlägt den Parent-Status und steht als Klartext im Log (MCP-Regel 3)
    $vorher = count($m->logs());
    IPS_SetProperty($m->id(), 'topic', '');
    IPS_ApplyChanges($m->id());
    pruefe($m->status() === KEIN_TOPIC, "$modul: leeres Topic -> Status 201 (ist {$m->status()})");
    $neu = neueLogs($m, $vorher);
    pruefe(count($neu) === 1 && $neu[0]['Type'] === KL_ERROR && str_contains($neu[0]['Message'], 'No MQTT topic entered') && str_contains($neu[0]['Message'], 'topic'),
        "$modul: Status 201 steht einmal als Fehler mit Feldname im Log (" . json_encode(array_column($neu, 'Message'), JSON_UNESCAPED_UNICODE) . ')');
    $vorher = count($m->logs());
    serverStatus($s2, IS_INACTIVE, $m);
    serverStatus($s2, IS_ACTIVE, $m);
    IPS_ApplyChanges($m->id());
    pruefe($m->status() === KEIN_TOPIC, "$modul: leeres Topic bleibt 201, auch wenn der MQTT Server wechselt (ist {$m->status()})");
    pruefe(neueLogs($m, $vorher) === [], "$modul: solange 201 bleibt, keine weitere Logzeile");
    $vorher = count($m->logs());
    IPS_SetProperty($m->id(), 'topic', IPS_GetProperty(neueInstanz($modul)->id(), 'topic'));
    IPS_ApplyChanges($m->id());
    pruefe($m->status() === IS_ACTIVE, "$modul: Topic wieder eingetragen -> Status 102 (ist {$m->status()})");
    $neu = neueLogs($m, $vorher);
    pruefe(count($neu) === 1 && $neu[0]['Type'] === KL_MESSAGE && str_contains($neu[0]['Message'], 'Configuration is valid'),
        "$modul: Behebung wird einmal gemeldet (" . json_encode(array_column($neu, 'Message'), JSON_UNESCAPED_UNICODE) . ')');
}

/** Logzeilen der Instanz ab Position $ab. */
function neueLogs(object $instanz, int $ab): array
{
    return array_slice($instanz->logs(), $ab);
}

echo "== evccVehicleName ohne Namen\n";
$fz = neueInstanz('evccVehicleName');
verbinde($fz, neuerMqttServer(IS_ACTIVE));
pruefe($fz->status() === KEIN_FAHRZEUGNAME, "evccVehicleName: ohne Fahrzeugnamen Status 202 (ist {$fz->status()})");
$fehlerLog = array_values(array_filter($fz->logs(), fn($l) => $l['Type'] === KL_ERROR));
pruefe(count($fehlerLog) === 1 && str_contains($fehlerLog[0]['Message'], 'No vehicle name entered') && str_contains($fehlerLog[0]['Message'], 'vehicleName'),
    'evccVehicleName: Status 202 steht einmal als Fehler mit Feldname im Log (' . json_encode(array_column($fehlerLog, 'Message'), JSON_UNESCAPED_UNICODE) . ')');
IPS_SetProperty($fz->id(), 'vehicleName', 'db:6');
IPS_ApplyChanges($fz->id());
pruefe($fz->status() === IS_ACTIVE, "evccVehicleName: mit Fahrzeugnamen Status 102 (ist {$fz->status()})");

ergebnis();
