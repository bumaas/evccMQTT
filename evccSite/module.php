<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/libs/Themes.php';

use evccMQTT\Themes\Site;
use evccMQTT\Themes\SiteIdent;

use const evccMQTT\Themes\IPS_PRESENTATION;
use const evccMQTT\Themes\IPS_VAR_ACTION;
use const evccMQTT\Themes\IPS_VAR_IDENT;
use const evccMQTT\Themes\IPS_VAR_NAME;
use const evccMQTT\Themes\IPS_VAR_TYPE;
use const evccMQTT\Themes\IPS_VAR_VALUE;

require_once __DIR__ . '/../libs/helper/MQTTHelper.php';
require_once __DIR__ . '/../libs/helper/LimitHelper.php';

class evccSite extends IPSModuleStrict
{
    use MQTTHelper;
    use LimitHelper;

    private const string PROP_TOPIC = 'topic';
    private const array  IGNORED_ELEMENTS = ['pv', 'aux', 'battery', 'fatal', 'gridPowers', 'l1', 'l2', 'l3'];
    private const string STATISTICS_FLAG  = 'statistics';

    // evcc >= 0.321 hat diese Topics umbenannt; neuer Name => bisheriger Ident
    private const array RENAMED_ELEMENTS = [
        'autarkyHome'       => SiteIdent::GreenShareHome->value,
        'autarkyLoadpoints' => SiteIdent::GreenShareLoadPoints->value,
    ];

    public function Create(): void
    {
        //Never delete this line!
        parent::Create();
        $this->RegisterPropertyString(self::PROP_TOPIC, 'evcc/site/');

        $this->registerStatusMessages();
    }

    private function registerVariables(): void
    {
        $neuerSchalter = !$this->hasVariable(SiteIdent::BatteryGridChargeLimitActive->value);
        $pos           = 0;
        foreach (SiteIdent::idents() as $ident) {
            $VariableValues = Site::getIPSVariable($ident);
            $this->SendDebug(__FUNCTION__, sprintf('%s, VariableValues: %s', $ident, print_r($VariableValues, true)), 0);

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
            $this->initLimitActive(SiteIdent::BatteryGridChargeLimit->value, SiteIdent::BatteryGridChargeLimitActive->value);
        }
    }


    private function shouldBeIgnored(string $lastElement, string $penultimateElement, string $topic, string $MQTTTopic): bool
    {
        return in_array($lastElement, self::IGNORED_ELEMENTS)
               || is_numeric($penultimateElement)
               || is_numeric($lastElement)
               || str_starts_with($topic, $MQTTTopic . self::STATISTICS_FLAG);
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
        return $this->topicPrefix();
    }

    public function ReceiveData(string $JSONString): string
    {
        $MQTTTopic = $this->getMqttBaseTopic();
        $mqtt = $this->prepareMQTTData($JSONString, $MQTTTopic);
        if (is_null($mqtt)) {
            return '';
        }
        $mqtt['LastElement'] = self::RENAMED_ELEMENTS[$mqtt['LastElement']] ?? $mqtt['LastElement'];

        if ($this->shouldBeIgnored($mqtt['LastElement'], $mqtt['PenultimateElement'], $mqtt['Topic'], $MQTTTopic)) {
            $this->SendDebug(__FUNCTION__, 'ignored: ' . $mqtt['Topic'], 0);
        } elseif (Site::propertyIsValid($mqtt['LastElement'])) {
            $VariableValues = Site::getIPSVariable($mqtt['LastElement'], $mqtt['Payload']);
            if (!is_null($VariableValues[IPS_VAR_VALUE]) && !$this->SetValue($VariableValues[IPS_VAR_IDENT], $VariableValues[IPS_VAR_VALUE])) {
                $this->LogMessage(sprintf('ident: %s, value: %s', $VariableValues[IPS_VAR_IDENT], $VariableValues[IPS_VAR_VALUE]), KL_ERROR);
            }
        } elseif (Site::propertyIsValid($mqtt['PenultimateElement'] . '_' . $mqtt['LastElement'])) {
            $VariableValues = Site::getIPSVariable($mqtt['PenultimateElement'] . '_' . $mqtt['LastElement'], $mqtt['Payload']);
            if (!is_null($VariableValues[IPS_VAR_VALUE])) {
                $this->SetValue($VariableValues[IPS_VAR_IDENT], $VariableValues[IPS_VAR_VALUE]);
            }
        } elseif (Site::propertyIsValid($mqtt['PenultimateElement'] . ucfirst($mqtt['LastElement']))) {
            // seit evcc 0.301.0: Batterie-Aggregate liegen verschachtelt (z. B. battery/power -> batteryPower)
            $ident          = $mqtt['PenultimateElement'] . ucfirst($mqtt['LastElement']);
            $VariableValues = Site::getIPSVariable($ident, $mqtt['Payload']);
            if (!is_null($VariableValues[IPS_VAR_VALUE])) {
                $this->SetValue($VariableValues[IPS_VAR_IDENT], $VariableValues[IPS_VAR_VALUE]);
            }
        } else {
            $this->SendDebug(__FUNCTION__ . '::HINT', 'unexpected topic: ' . $mqtt['Topic'], 0);
        }
        // nach dem Betrag, damit ein Ereignis auf den Schalter schon den neuen Betrag liest
        if ($mqtt['LastElement'] === SiteIdent::BatteryGridChargeLimit->value) {
            $this->updateLimitActive(SiteIdent::BatteryGridChargeLimitActive->value, $mqtt['Payload']);
        }
        return '';
    }

    public function RequestAction($Ident, $Value): void
    {
        // Wandelt den String in das Enum-Objekt um
        $identEnum = SiteIdent::tryFrom($Ident);

        $mqttBaseTopic = rtrim($this->getMqttBaseTopic(), '/');

        switch ($identEnum) {
            case SiteIdent::PrioritySoc:
            case SiteIdent::BufferSoc:
            case SiteIdent::BufferStartSoc:
            case SiteIdent::ResidualPower:
            case SiteIdent::BatteryGridChargeLimit:
                $this->mqttCommand($mqttBaseTopic . '/' . $Ident . '/set', (string)$Value);
                break;
            case SiteIdent::BatteryGridChargeLimitActive:
                $limit = SiteIdent::BatteryGridChargeLimit->value;
                $this->switchLimit($mqttBaseTopic . '/' . $limit, $limit, $Ident, (bool)$Value);
                break;
            case SiteIdent::BatteryDischargeControl:
                $this->mqttCommand($mqttBaseTopic . '/' . $Ident . '/set', $Value ? 'true' : 'false');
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
