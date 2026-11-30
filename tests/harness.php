<?php

declare(strict_types=1);

/*
 * Gemeinsamer Testrahmen: bindet alle Module der Bibliothek an den offiziellen Kernel-Stub
 * (symcon/SymconStubs, Submodul tests/stubs, gepinnt auf be1e942).
 *
 * Einbinden mit require_once __DIR__ . '/harness.php'; Instanzen über neueInstanz().
 * MQTT-Nachrichten gehen über empfange() bzw. spieleMitschnitt() in die Instanz - mit
 * demselben ReceiveDataFilter wie im Echtbetrieb. Was ein Modul veröffentlicht, zeichnet
 * die Netz-Naht SendDataToParent() in $gesendet auf.
 */

require_once __DIR__ . '/stubs/autoload.php';

// PHP-Warnungen/-Notices sollen Tests abbrechen, nicht still durchlaufen.
set_error_handler(static function (int $nr, string $text, string $datei, int $zeile): bool {
    if (!(error_reporting() & $nr)) {
        return false;
    }
    if ($nr & (E_USER_ERROR | E_USER_WARNING | E_WARNING | E_NOTICE | E_USER_NOTICE | E_DEPRECATED)) {
        throw new ErrorException($text, 0, $nr, $datei, $zeile);
    }
    return false;
});

const MODULE = [
    'evccLoadPointId',
    'evccSite',
    'evccSiteAuxId',
    'evccSiteBatteryId',
    'evccSiteForecasts',
    'evccSitePvId',
    'evccSiteStatistics',
    'evccVehicleName',
];

foreach (MODULE as $modul) {
    require_once dirname(__DIR__) . '/' . $modul . '/module.php';
}

/** Netz-Naht und Beobachtungspunkte, gemeinsam für alle Module. */
trait EvccHarness
{
    /** @var list<array{0: string, 1: mixed}> jedes SetValue */
    public array $writes = [];
    /** @var list<array{Topic: string, Payload: string, Retain: bool}> jede veröffentlichte MQTT-Nachricht */
    public array $gesendet = [];

    protected function SetValue(string $Ident, mixed $Value): bool
    {
        $ok             = parent::SetValue($Ident, $Value);
        $this->writes[] = [$Ident, $Value];
        return $ok;
    }

    /** @var list<array{0: string, 1: string}> jedes SendDebug (Nachricht, Daten) */
    public array $debug = [];

    protected function SendDebug(string $Message, string $Data, int $Format): bool
    {
        $this->debug[] = [$Message, $Data];
        return true;
    }

    /** Topics, die das Modul als unerwartet verworfen hat (SendDebug '…::HINT'). */
    public function unerwartet(): array
    {
        $topics = [];
        foreach ($this->debug as [$nachricht, $daten]) {
            if (str_ends_with($nachricht, '::HINT') && str_starts_with($daten, 'unexpected topic: ')) {
                $topics[] = substr($daten, strlen('unexpected topic: '));
            }
        }
        return array_values(array_unique($topics));
    }

    protected function SendDataToParent(string $Data): string
    {
        $d                = json_decode($Data, true, 512, JSON_THROW_ON_ERROR);
        $this->gesendet[] = ['Topic' => $d['Topic'], 'Payload' => hex2bin($d['Payload']), 'Retain' => $d['Retain']];
        return '';
    }

    /** InstanceID ist in IPSModuleStrict geschützt. */
    public function id(): int
    {
        return $this->InstanceID;
    }

    /** Alle Variablenwerte der Instanz (Ident -> Wert), typgetreu aus dem Kernel-Stub. */
    public function werte(): array
    {
        $werte = [];
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $vid) {
            $obj = IPS_GetObject($vid);
            if ($obj['ObjectType'] === 2 /* Variable */) {
                $werte[$obj['ObjectIdent']] = GetValue($vid);
            }
        }
        return $werte;
    }

    /** Idents, die seit dem Anlegen mindestens einmal geschrieben wurden. */
    public function geschrieben(): array
    {
        return array_values(array_unique(array_column($this->writes, 0)));
    }

    /** @return list<array{Message: string, Type: int}> */
    public function logs(): array
    {
        return IPS\LogServer::getLogMessages((string) $this->InstanceID);
    }

    /** Öffentlicher Zugang zu RequestAction, wie ihn der Kernel beim Schalten einer Variable nutzt. */
    public function schalte(string $Ident, mixed $Wert): void
    {
        $this->RequestAction($Ident, $Wert);
    }

    /** Registrierte Nachrichten (SenderID => Nachrichten-IDs), wie GetMessageList() sie liefert. */
    public function nachrichten(): array
    {
        return $this->GetMessageList();
    }

    public function status(): int
    {
        return IPS_GetInstance($this->InstanceID)['InstanceStatus'];
    }
}

/**
 * Stellvertreter für den eingebauten MQTT Server. Der Kernel-Stub kennt ihn nicht; die Kenndaten
 * (Implemented, ChildRequirements …) stammen aus dem Mitschnitt tests/fixtures/mqtt-server-modul.json.
 */
final class MQTTServer extends IPSModuleStrict
{
}

final class evccLoadPointIdHarness extends evccLoadPointId { use EvccHarness; }
final class evccSiteHarness extends evccSite { use EvccHarness; }
final class evccSiteAuxIdHarness extends evccSiteAuxId { use EvccHarness; }
final class evccSiteBatteryIdHarness extends evccSiteBatteryId { use EvccHarness; }
final class evccSiteForecastsHarness extends evccSiteForecasts { use EvccHarness; }
final class evccSitePvIdHarness extends evccSitePvId { use EvccHarness; }
final class evccSiteStatisticsHarness extends evccSiteStatistics { use EvccHarness; }
final class evccVehicleNameHarness extends evccVehicleName { use EvccHarness; }

/**
 * Legt eine Instanz im Kernel-Stub an (Create + ApplyChanges laufen in createInstance).
 * $properties werden danach gesetzt und per IPS_ApplyChanges übernommen.
 */
function neueInstanz(string $modul, array $properties = []): object
{
    $info = json_decode(file_get_contents(dirname(__DIR__) . '/' . $modul . '/module.json'), true, 512, JSON_THROW_ON_ERROR);
    $id   = IPS\ObjectManager::registerObject(1 /* Instance */);
    IPS\InstanceManager::createInstance($id, [
        'ModuleID'   => $info['id'],
        'ModuleName' => $info['name'],
        'ModuleType' => $info['type'],
        'Class'      => $modul . 'Harness',
    ]);
    if ($properties !== []) {
        foreach ($properties as $name => $wert) {
            IPS_SetProperty($id, $name, $wert);
        }
        IPS_ApplyChanges($id);
    }
    return IPS\InstanceManager::getInstanceInterface($id);
}

/**
 * Stellt eine MQTT-Nachricht so zu, wie der MQTT-Server sie an seine Kinder gibt:
 * nur wenn der ReceiveDataFilter der Instanz auf das JSON passt.
 * Rückgabe: true, wenn die Nachricht die Instanz erreicht hat.
 */
function empfange(object $instanz, string $topic, string $payload, bool $retain = true): bool
{
    $json = json_encode([
        'DataID'           => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}',
        'PacketType'       => 3,
        'QualityOfService' => 0,
        'Retain'           => $retain,
        'Topic'            => $topic,
        'Payload'          => bin2hex($payload),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $filter = $instanz->GetReceiveDataFilter();
    if ($filter !== '' && preg_match('/' . $filter . '/', $json) !== 1) {
        return false;
    }
    $instanz->ReceiveData($json);
    return true;
}

/**
 * Spielt einen committeten Mitschnitt (tests/fixtures/<name>.json) in der aufgezeichneten
 * Reihenfolge in die Instanz ein. Rückgabe: Zahl der Nachrichten, die sie erreicht haben.
 */
function spieleMitschnitt(object $instanz, string $name): int
{
    $datei = __DIR__ . '/fixtures/' . $name . '.json';
    if (!is_file($datei)) {
        throw new RuntimeException("Mitschnitt fehlt: $datei");
    }
    $n = 0;
    foreach (json_decode(file_get_contents($datei), true, 512, JSON_THROW_ON_ERROR)['nachrichten'] as $m) {
        $n += empfange($instanz, $m['topic'], $m['payload'], $m['retain']) ? 1 : 0;
    }
    return $n;
}

/**
 * Legt einen MQTT Server mit dem angegebenen Status an und gibt seine ID zurück. Beim ersten Aufruf
 * lernt der ModuleLoader des Stubs die evcc-Module und den MQTT Server kennen; ohne das verweigert
 * IPS_ConnectInstance die Verbindung.
 */
function neuerMqttServer(int $status = IS_ACTIVE): int
{
    static $geladen = false;
    if (!$geladen) {
        IPS\ModuleLoader::loadLibrary(dirname(__DIR__) . '/library.json');
        $m      = json_decode(file_get_contents(__DIR__ . '/fixtures/mqtt-server-modul.json'), true, 512, JSON_THROW_ON_ERROR)['IPS_GetModule'];
        $ordner = sys_get_temp_dir() . '/evccMQTT-stub-mqttserver-' . getmypid();
        if (!is_dir($ordner)) {
            mkdir($ordner);
        }
        file_put_contents($ordner . '/module.json', json_encode([
            'id'                 => $m['ModuleID'],
            'name'               => $m['ModuleName'],
            'type'               => $m['ModuleType'],
            'vendor'             => $m['Vendor'],
            'aliases'            => $m['Aliases'],
            'parentRequirements' => $m['ParentRequirements'],
            'childRequirements'  => $m['ChildRequirements'],
            'implemented'        => $m['Implemented'],
            'prefix'             => $m['Prefix'],
            'url'                => $m['URL'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($ordner . '/module.php', "<?php\n// Klasse MQTTServer steht in tests/harness.php\n");
        IPS\ModuleLoader::loadSingleModule($ordner, $m['LibraryID']);
        $geladen = true;
    }
    $info = IPS\ModuleLoader::getModule('{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}');
    $id   = IPS\ObjectManager::registerObject(1 /* Instance */);
    IPS\InstanceManager::createInstance($id, $info);
    IPS\InstanceManager::setStatus($id, $status);
    return $id;
}

/**
 * Stellt eine Kernel-Nachricht so zu wie der Kernel: nur wenn die Instanz sie für diesen Sender
 * registriert hat. Rückgabe: true, wenn MessageSink aufgerufen wurde.
 */
function zustellen(object $instanz, int $sender, int $nachricht, array $daten = []): bool
{
    if (!in_array($nachricht, $instanz->nachrichten()[$sender] ?? [], true)) {
        return false;
    }
    $instanz->MessageSink(0, $sender, $nachricht, $daten);
    return true;
}

/** Setzt den Status eines MQTT Servers und meldet IM_CHANGESTATUS an die angegebenen Kinder. */
function serverStatus(int $server, int $status, object ...$kinder): void
{
    IPS\InstanceManager::setStatus($server, $status);
    foreach ($kinder as $kind) {
        zustellen($kind, $server, IM_CHANGESTATUS, [$status]);
    }
}

/** Verbindet eine Instanz mit einem Parent und meldet FM_CONNECT an sie selbst. */
function verbinde(object $instanz, int $parent): void
{
    IPS_ConnectInstance($instanz->id(), $parent);
    zustellen($instanz, $instanz->id(), FM_CONNECT, [$parent]);
}

/** Trennt eine Instanz von ihrem Parent und meldet FM_DISCONNECT an sie selbst. */
function trenne(object $instanz): void
{
    $parent = IPS_GetInstance($instanz->id())['ConnectionID'];
    IPS_DisconnectInstance($instanz->id());
    zustellen($instanz, $instanz->id(), FM_DISCONNECT, [$parent]);
}

/**
 * Bildet einen Neustart von Symcon nach: Der Objektbaum (Variablen, Verbindung, Log) bleibt, die
 * Instanz bekommt ein neues Modulobjekt, und Create() und ApplyChanges() laufen wie beim Kernelstart
 * mit den gespeicherten Properties. Der Stub kennt keinen Neustart; der Status wird dafür auf
 * IS_CREATING zurückgesetzt, sonst verweigert er die Register*-Aufrufe aus Create().
 * Rückgabe: das neue Modulobjekt.
 */
function neustart(object $instanz): object
{
    $id     = $instanz->id();
    $konfig = json_decode(IPS_GetConfiguration($id), true, 512, JSON_THROW_ON_ERROR);
    $r      = new ReflectionClass(IPS\InstanceManager::class);

    $instanzen                         = $r->getProperty('instances')->getValue();
    $instanzen[$id]['InstanceStatus'] = IS_CREATING;
    $r->getProperty('instances')->setValue(null, $instanzen);

    $neu             = new (get_class($instanz))($id);
    $objekte         = $r->getProperty('interfaces')->getValue();
    $objekte[$id]    = $neu;
    $r->getProperty('interfaces')->setValue(null, $objekte);

    $neu->Create();
    foreach ($konfig as $name => $wert) {
        IPS_SetProperty($id, $name, $wert);
    }
    $neu->ApplyChanges();
    return $neu;
}

$pruefungen = 0;
$fehler     = [];
function pruefe(bool $ok, string $text): void
{
    global $pruefungen, $fehler;
    $pruefungen++;
    if (!$ok) {
        $fehler[] = $text;
    }
    echo ($ok ? '  ok   ' : '  FEHL ') . $text . "\n";
}

/** Schlusszeile und Exit-Code - Format ist Pflicht (K2), rotgruen.php parst genau das. */
function ergebnis(): never
{
    global $pruefungen, $fehler;
    echo "\n$pruefungen Prüfungen, " . count($fehler) . " Fehler\n";
    exit($fehler === [] ? 0 : 1);
}

IPS\Kernel::reset(); // einmal je Testlauf; weitere Instanzen entstehen im selben Kernel
