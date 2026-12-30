<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/Themes.php';

use evccMQTT\Themes\LoadPointId;
use evccMQTT\Themes\LoadPointIdIdent;

use const evccMQTT\Themes\IPS_PRESENTATION;
use const evccMQTT\Themes\IPS_VAR_ACTION;
use const evccMQTT\Themes\IPS_VAR_IDENT;
use const evccMQTT\Themes\IPS_VAR_NAME;
use const evccMQTT\Themes\IPS_VAR_TYPE;
use const evccMQTT\Themes\IPS_VAR_VALUE;

require_once __DIR__ . '/../libs/helper/MQTTHelper.php';
require_once __DIR__ . '/../libs/helper/IdentHelper.php';
require_once __DIR__ . '/../libs/helper/LimitHelper.php';

class evccLoadPointId extends IPSModuleStrict
{
    use MQTTHelper;
    use IdentHelper;
    use LimitHelper;

    private const string PROP_TOPIC       = 'topic';
    private const string PROP_LOADPOINTID = 'loadPointId';
    private const array  IGNORED_ELEMENTS = [
        'chargerPhysicalPhases',
        'chargeCurrents',
        'l1',
        'l2',
        'l3',
        'chargerIcon',
        'vehicleClimaterActive',
        'planTime',
    ];

    // evcc >= 0.316 ("Mode Redesign"): Modi off/smart/now plus alwaysCharge statt off/pv/minpv/now
    private const string ATTR_SMART_MODES = 'smartModes';


    public function Create(): void
    {
        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyString(self::PROP_TOPIC, 'evcc/loadpoints/');
        $this->RegisterPropertyInteger(self::PROP_LOADPOINTID, 1);

        $this->RegisterAttributeBoolean(self::ATTR_SMART_MODES, false);
        $this->registerStatusMessages();
    }

    private function registerVariables(): void
    {
        // bis build 40 falsch geschrieben, evcc sendet das Topic in dieser Schreibweise
        $this->migrateIdents(['Priority' => LoadPointIdIdent::Priority->value]);

        $smartModes    = $this->ReadAttributeBoolean(self::ATTR_SMART_MODES);
        $neuerSchalter = !$this->hasVariable(LoadPointIdIdent::SmartCostLimitActive->value);
        $pos           = 0;
        foreach (LoadPointIdIdent::idents() as $ident) {
            // alwaysCharge erst anlegen, wenn evcc es kennt; eine vorhandene Variable bleibt
            // auch bei einer Rückkehr zu einer älteren evcc-Version stehen (Archiv)
            if ($ident === LoadPointIdIdent::AlwaysCharge->value && !$smartModes) {
                ++$pos;
                continue;
            }
            $variante       = ($ident === LoadPointIdIdent::Mode->value && $smartModes) ? 'smart' : null;
            $VariableValues = LoadPointId::getIPSVariable($ident, null, $variante);
            $this->SendDebug(__FUNCTION__, sprintf('%s, VariableValues: %s', $ident, print_r($VariableValues, true)), 0);

            // Position wird hier fortlaufend gesetzt
            $this->MaintainVariable(
                $VariableValues[IPS_VAR_IDENT],
                $this->Translate($VariableValues[IPS_VAR_NAME]),
                $VariableValues[IPS_VAR_TYPE],
                $VariableValues[IPS_PRESENTATION],
                ++$pos,
                true
            );

            if ($VariableValues[IPS_VAR_ACTION]) {
                $this->EnableAction($ident);
            }
        }
        if ($neuerSchalter) {
            $this->initLimitActive(LoadPointIdIdent::SmartCostLimit->value, LoadPointIdIdent::SmartCostLimitActive->value);
        }
    }


    public function ApplyChanges(): void
    {
        //Never delete this line!
        parent::ApplyChanges();
        $this->registerVariables();

        //Setze Filter für ReceiveData
        $MQTTTopic          = $this->getMqttBaseTopic();
        $requiredRegexMatch = '.*' . str_replace('/', '\/', $MQTTTopic) . '.*';
        $this->SendDebug(__FUNCTION__, 'ReceiveDataFilter: ' . $requiredRegexMatch, 0);
        $this->SetReceiveDataFilter($requiredRegexMatch);

        $this->SetSummary($this->configurationError() === 0 ? $MQTTTopic : '');
        $this->watchParent();
    }

    private function getMqttBaseTopic(): string
    {
        return $this->topicPrefix() . $this->ReadPropertyInteger(self::PROP_LOADPOINTID) . '/';
    }

    private function shouldBeIgnored(string $lastElement, string $penultimateElement, string $topic, string $MQTTTopic): bool
    {
        return in_array($lastElement, self::IGNORED_ELEMENTS)
               || is_numeric($lastElement);
    }


    public function ReceiveData(string $JSONString): string
    {
        $MQTTTopic = $this->getMqttBaseTopic();
        $mqtt      = $this->prepareMQTTData($JSONString, $MQTTTopic);
        if (is_null($mqtt)) {
            return '';
        }

        $this->erkenneModusSchema($mqtt['LastElement'], $mqtt['Payload']);

        if ($this->shouldBeIgnored($mqtt['LastElement'], $mqtt['PenultimateElement'], $mqtt['Topic'], $MQTTTopic)) {
            $this->SendDebug(__FUNCTION__, 'ignored: ' . $mqtt['Topic'], 0);
        } elseif (LoadPointId::propertyIsValid($mqtt['LastElement'])) {
            $VariableValues = LoadPointId::getIPSVariable($mqtt['LastElement'], $mqtt['Payload']);
            if (!is_null($VariableValues[IPS_VAR_VALUE]) && !$this->SetValue($VariableValues[IPS_VAR_IDENT], $VariableValues[IPS_VAR_VALUE])) {
                $this->LogMessage(sprintf('ident: %s, value: %s', $VariableValues[IPS_VAR_IDENT], $VariableValues[IPS_VAR_VALUE]), KL_ERROR);
            }
        } else {
            $this->SendDebug(__FUNCTION__ . '::HINT', 'unexpected topic: ' . $mqtt['Topic'], 0);
        }
        // nach dem Betrag, damit ein Ereignis auf den Schalter schon den neuen Betrag liest
        if ($mqtt['LastElement'] === LoadPointIdIdent::SmartCostLimit->value) {
            $this->updateLimitActive(LoadPointIdIdent::SmartCostLimitActive->value, $mqtt['Payload']);
        }
        return '';
    }

    /**
     * Erkennt an den Daten, welches Modus-Schema evcc spricht, und stellt die Variablen darauf um:
     * ein alwaysCharge-Topic oder der Modus smart heißen evcc >= 0.316, pv/minpv eine ältere Version
     * (so auch nach einer Rückkehr zu einer älteren evcc-Version). off/now sagen nichts aus.
     */
    private function erkenneModusSchema(string $element, string $payload): void
    {
        $smart = match (true) {
            $element === LoadPointIdIdent::AlwaysCharge->value && $payload !== ''        => true,
            $element === LoadPointIdIdent::Mode->value && $payload === 'smart'           => true,
            $element === LoadPointIdIdent::Mode->value && in_array($payload, ['pv', 'minpv'], true) => false,
            default                                                                      => null,
        };
        if ($smart === null || $smart === $this->ReadAttributeBoolean(self::ATTR_SMART_MODES)) {
            return;
        }
        $this->WriteAttributeBoolean(self::ATTR_SMART_MODES, $smart);
        $this->SendDebug(__FUNCTION__, $smart ? 'evcc >= 0.316: Modi off/smart/now, alwaysCharge' : 'evcc < 0.316: Modi off/pv/minpv/now', 0);
        $this->registerVariables();
    }

    public function RequestAction($Ident, $Value): void
    {
        // Wandelt den String in das Enum-Objekt um
        $identEnum = LoadPointIdIdent::tryFrom($Ident);

        if (!$identEnum) {
            $this->LogMessage(sprintf('Invalid Ident: %s', $Ident), KL_ERROR);
            return;
        }

        $mqttBaseTopic = rtrim($this->getMqttBaseTopic(), '/');
        switch ($identEnum) {
            case LoadPointIdIdent::Mode:
            case LoadPointIdIdent::AlwaysCharge:
            case LoadPointIdIdent::LimitSoc:
            case LoadPointIdIdent::LimitEnergy:
            case LoadPointIdIdent::MinCurrent:
            case LoadPointIdIdent::MaxCurrent:
            case LoadPointIdIdent::EnableThreshold:
            case LoadPointIdIdent::DisableThreshold:
            case LoadPointIdIdent::SmartCostLimit:
            case LoadPointIdIdent::PhasesConfigured:
                $this->mqttCommand($mqttBaseTopic . '/' . $Ident . '/set', (string)$Value);
                break;
            case LoadPointIdIdent::SmartCostLimitActive:
                $limit = LoadPointIdIdent::SmartCostLimit->value;
                $this->switchLimit($mqttBaseTopic . '/' . $limit, $limit, $Ident, (bool)$Value);
                break;
            default:
                $this->LogMessage(sprintf('Invalid Action: %s, Value: %s', $Ident, $Value), KL_ERROR);
                break;
        }
    }

    public function GetCompatibleParents(): string
    {
        return json_encode(['type' => 'connect', 'moduleIDs' => [self::MQTT_SERVER]], JSON_THROW_ON_ERROR);
    }
}
