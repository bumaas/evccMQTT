<?php

declare(strict_types=1);

/*
 * Preislimits, die evcc auch ganz abschalten kann. Zu jedem gehören zwei Variablen: der Betrag und ein Schalter.
 * Ohne Limit sendet evcc eine leere Nutzlast; der Betrag bleibt dann stehen und geht beim Einschalten wieder an evcc.
 * Beim Beenden leert evcc alle Topics, der Schalter steht deshalb während eines Neustarts von evcc kurz auf aus.
 */
trait LimitHelper
{
    /** Nutzlast, mit der evcc ein Limit löscht (isEmpty in server/mqtt_setter.go); eine leere verwirft evcc. */
    private const string LIMIT_OFF = 'none';

    /** Führt den Schalter nach, wenn evcc das Limit sendet: Zahl = an (auch 0), leer = aus. Erst nach dem Betrag aufrufen. */
    private function updateLimitActive(string $activeIdent, string $payload): void
    {
        if ($payload === '' || is_numeric($payload)) {
            $this->SetValue($activeIdent, $payload !== '');
        }
    }

    /**
     * Sendet den gemerkten Betrag oder löscht das Limit in evcc. Der Schalter folgt sofort: evcc meldet nur
     * Änderungen, steht das Limit dort schon so, käme keine Antwort. Lehnt evcc ab, stimmt er erst wieder,
     * wenn evcc das Limit das nächste Mal sendet.
     */
    private function switchLimit(string $limitTopic, string $limitIdent, string $activeIdent, bool $active): void
    {
        $this->mqttCommand($limitTopic . '/set', $active ? (string) $this->GetValue($limitIdent) : self::LIMIT_OFF);
        if ($this->configurationError() === 0 && $this->HasActiveParent()) {
            $this->SetValue($activeIdent, $active);
        }
    }

    /**
     * Startwert eines gerade angelegten Schalters: evcc sendet das Limit erst bei der nächsten Änderung wieder,
     * ein schon bekannter Betrag gilt deshalb als aktiv. Das kann falsch sein (bis 1.3 blieb der Betrag eines
     * gelöschten Limits stehen), einmal Schalten stellt es richtig.
     */
    private function initLimitActive(string $limitIdent, string $activeIdent): void
    {
        if ((float) $this->GetValue($limitIdent) !== 0.0) {
            $this->SetValue($activeIdent, true);
        }
    }

    private function hasVariable(string $ident): bool
    {
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false;
    }
}
