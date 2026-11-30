<?php

declare(strict_types=1);

trait MQTTHelper
{
    public const MQTT_SERVER            = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    public const DATA_ID_MQTT_SERVER_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const PT_PUBLISH             = 3; //Packet Type Publish
    private const QOS_0                  = 0; //Quality of Service 0

    private const SET_FLAG         = '/set';


    private function mqttCommand(string $topic, $payload, bool $retain = false): void
    {
        // Bei 201/202 wäre das Topic unvollständig (z. B. "1/mode/set"); der Anwender sieht den Grund als Warnung
        $fehler = $this->configurationError();
        if ($fehler !== 0) {
            $this->SendDebug(__FUNCTION__, sprintf('not sent, status %d: %s', $fehler, $topic), 0);
            trigger_error($this->statusText($fehler), E_USER_WARNING);
            return;
        }
        $this->SendDebug(__FUNCTION__, sprintf('Topic: %s, Payload: %s',  $topic, $payload), 0);
        $data['DataID']           = self::DATA_ID_MQTT_SERVER_TX;
        $data['PacketType']       = self::PT_PUBLISH;
        $data['QualityOfService'] = self::QOS_0;
        $data['Retain']           = $retain;
        $data['Topic']            = $topic;
        $data['Payload']          = bin2hex((string)$payload);

        $result                   = $this->SendDataToParent(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        if ($result === false) {
            $this->LogMessage(sprintf('Failed to send MQTT command to topic: %s', $topic), KL_ERROR);
        } elseif ($result !== '') {
            $this->SendDebug(__FUNCTION__, sprintf('Unexpected parent response: %s', (string)$result), 0);
        }
    }

    /**
     * Dekodiert die von IPS kommenden MQTT-Daten.
     */
    protected function decodeMQTTData(string $JSONString): array
    {
        $data = json_decode($JSONString, true, 512, JSON_THROW_ON_ERROR);
        $topic = $data['Topic'];
        $payload = hex2bin($data['Payload']);

        $mqttSubTopics = $this->getMqttSubTopics($topic);

        return [
            'Topic'              => $topic,
            'Payload'            => $payload,
            'SubTopics'          => $mqttSubTopics,
            'LastElement'        => $this->getLastElement($mqttSubTopics),
            'PenultimateElement' => $this->getPenultimateElement($mqttSubTopics)
        ];
    }

    private function getMqttSubTopics(string $topic): array
    {
        return explode('/', $topic);
    }

    private function getLastElement(array $mqttSubTopics): string
    {
        return end($mqttSubTopics);
    }

    private function getPenultimateElement(array $mqttSubTopics): string
    {
        return $mqttSubTopics[count($mqttSubTopics) - 2];
    }

    private function isReceivedSetTopic(string $topic): bool
    {
        return str_ends_with($topic, self::SET_FLAG);
    }

    /**
     * Bereitet die MQTT-Daten auf und prüft auf Basis-Gültigkeit.
     *
     * @param string $JSONString
     * @param string $MQTTTopic
     * @return array|null
     */
    protected function prepareMQTTData(string $JSONString, string $MQTTTopic): ?array
    {
        // Bei 201/202 passt der Empfangsfilter auf fremde Topics (leeres Topic plus ID ergibt ".*1\/.*")
        $fehler = $this->configurationError();
        if ($fehler !== 0) {
            $topic = json_decode($JSONString, true)['Topic'] ?? '';
            $this->SendDebug('ReceiveData', sprintf('discarded, status %d: %s', $fehler, $topic), 0);
            return null;
        }
        if (empty($MQTTTopic) || $MQTTTopic === '/') {
            return null;
        }

        $this->SendDebug('ReceiveData', 'JSONString: ' . $JSONString, 0);
        $mqtt = $this->decodeMQTTData($JSONString);
        $this->SendDebug('ReceiveData', sprintf('Topic: %s, Payload: %s', $mqtt['Topic'], $mqtt['Payload']), 0);

        if ($this->isReceivedSetTopic($mqtt['Topic'])) {
            return null;
        }

        return $mqtt;
    }

    /*
     * Instanzstatus: zeigt, ob die Instanz Daten bekommen kann.
     * 102 alles in Ordnung, 104 MQTT Server fehlt oder ist nicht aktiv, ab 201 fehlt eine Angabe
     * im Formular (Texte im status-Abschnitt der form.json).
     * Den MQTT Server verfolgt die Instanz Hop für Hop: IM_CHANGESTATUS auf dem Parent,
     * FM_CONNECT/FM_DISCONNECT auf sich selbst (Vorbild MQTT Client).
     */
    private const int STATUS_NO_TOPIC = 201;

    /** Fehlerstatus => [Text wie in der form.json, Formularfeld]; steht beim Eintreten auch im Log (MCP-Regel 3). */
    private const array STATUS_LOG = [
        201 => ['No MQTT topic entered', 'topic'],
        202 => ['No vehicle name entered', 'vehicleName'],
    ];

    /** Buffer: gerade vom Anwender angelegt, der erste Fehlerstatus kommt nicht ins Log. */
    private const string BUFFER_NEU = 'StatusNeu';
    /** Buffer: Fehlerstatus, der im Log steht; nur dann wird die Behebung gemeldet. */
    private const string BUFFER_GEMELDET = 'StatusGemeldet';

    /** Im Create() aufrufen. */
    private function registerStatusMessages(): void
    {
        // Neu angelegt heißt: Kernel läuft schon und die Instanz hat noch keine Variablen. Beim Kernelstart
        // und beim Neuladen des Moduls läuft Create() für bestehende Instanzen, ein Fehler gehört dann ins Log.
        if (IPS_GetKernelRunlevel() === KR_READY && IPS_GetChildrenIDs($this->InstanceID) === []) {
            $this->SetBuffer(self::BUFFER_NEU, '1');
        }
        $this->SetStatus(IS_INACTIVE);
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);
    }

    /** Im ApplyChanges() und bei FM_CONNECT/FM_DISCONNECT: Registrierung auf den aktuellen Parent umziehen, Status neu setzen. */
    private function watchParent(): void
    {
        $parentID = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        foreach ($this->GetMessageList() as $senderID => $messages) {
            if ($senderID !== $parentID && in_array(IM_CHANGESTATUS, $messages, true)) {
                $this->UnregisterMessage($senderID, IM_CHANGESTATUS);
            }
        }
        if ($parentID > 0) {
            $this->RegisterMessage($parentID, IM_CHANGESTATUS);
        }
        $this->updateInstanceStatus();
    }

    /**
     * Das Feld topic mit genau einem abschließenden Schrägstrich: "evcc/loadpoints" meint dasselbe wie "evcc/loadpoints/".
     * Leerzeichen am Rand zählen nicht, auch nicht vor dem Schrägstrich ("evcc/loadpoints /"). Ein Feld nur aus
     * Schrägstrichen und Leerzeichen ergibt "/" und damit Status 201.
     */
    private function topicPrefix(): string
    {
        return rtrim(trim($this->ReadPropertyString('topic')), " \t\n\r\0\x0B/") . '/';
    }

    /** Fehlende Angabe im Formular als Statuscode, 0 wenn alles da ist. Module mit weiteren Pflichtfeldern überschreiben das. */
    private function configurationError(): int
    {
        return trim($this->topicPrefix(), '/') === '' ? self::STATUS_NO_TOPIC : 0;
    }

    /** Text eines Fehlerstatus wie in der form.json, übersetzt; unbekannte Codes als Nummer. */
    private function statusText(int $status): string
    {
        return isset(self::STATUS_LOG[$status]) ? $this->Translate(self::STATUS_LOG[$status][0]) : sprintf('Status %d', $status);
    }

    private function updateInstanceStatus(): void
    {
        $neu = $this->GetBuffer(self::BUFFER_NEU) === '1';
        if ($neu) {
            $this->SetBuffer(self::BUFFER_NEU, '');
        }
        $status = $this->configurationError();
        if ($status === 0) {
            $status = $this->HasActiveParent() ? IS_ACTIVE : IS_INACTIVE;
        }
        $alt = $this->GetStatus();
        if ($alt === $status) {
            return;
        }
        $this->SendDebug(__FUNCTION__, sprintf('Status %d -> %d', $alt, $status), 0);
        $this->SetStatus($status);
        if ($status >= IS_EBASE) {
            if ($neu) {
                // Gerade angelegt, die Pflichtangabe fehlt noch: Das zeigt der Status im Formular
                $this->SendDebug(__FUNCTION__, 'new instance, status not logged', 0);
                return;
            }
            $feld = self::STATUS_LOG[$status][1] ?? '';
            $this->LogMessage($this->statusText($status) . ($feld !== '' ? sprintf(' (%s = "%s")', $feld, $this->ReadPropertyString($feld)) : ''), KL_ERROR);
            $this->SetBuffer(self::BUFFER_GEMELDET, (string) $status);
        } elseif ($this->GetBuffer(self::BUFFER_GEMELDET) !== '') {
            $this->LogMessage($this->Translate('Configuration is valid'), KL_MESSAGE);
            $this->SetBuffer(self::BUFFER_GEMELDET, '');
        }
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        switch ($Message) {
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->watchParent();
                break;
            case IM_CHANGESTATUS:
                $this->updateInstanceStatus();
                break;
        }
    }
}
