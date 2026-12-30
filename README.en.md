![evccMQTT Logo](/docs/pictures/logo.png)
# evccMQTT

[![Checks](https://github.com/bumaas/evccMQTT/actions/workflows/check.yml/badge.svg)](https://github.com/bumaas/evccMQTT/actions/workflows/check.yml)

[Deutsche Fassung](README.md)

Integrates **[evcc](https://evcc.io)** into **Symcon** via MQTT: charge points at the wallbox, vehicles, PV system, home battery, externally controlled devices, statistics and forecasts. Charge mode, charge limit, charging current and phase switching can be set from Symcon, for example for PV surplus charging of the electric car, as well as the home battery rules such as priority, buffer, discharge lock and grid charging.

> **evcc 0.320 and newer:** evcc only speaks MQTT 5, the Symcon MQTT Server only MQTT 3.1.1. Connected directly, evcc no longer starts. How to carry on with a Mosquitto bridge is described in [Note: MQTT 5 from evcc 0.320.0](#note-mqtt-5-from-evcc-03200).

## Table of contents

1. [Requirements](#1-requirements)
2. [Included modules](#2-included-modules)
3. [Installation](#3-installation)
4. [Configuration in Symcon](#4-configuration-in-symcon)
5. [Operation and notes](#5-operation-and-notes)
6. [License](#6-license)
7. [Donations](#7-donations)

## 1. Requirements

- Symcon 8.1 or newer
- a running evcc installation with MQTT output enabled
- an **MQTT Server** instance in Symcon that evcc sends its data to
- from evcc 0.320 on, additionally a broker with MQTT 5 between evcc and Symcon, e.g. Mosquitto as a bridge (see [Note: MQTT 5 from evcc 0.320.0](#note-mqtt-5-from-evcc-03200))

## 2. Included modules

- evcc site (`evccSite`)
- evcc charge point (`evccLoadPointId`)
- evcc PV system (`evccSitePvId`)
- evcc battery (`evccSiteBatteryId`)
- evcc externally controlled device (`evccSiteAuxId`)
- evcc vehicle (`evccVehicleName`)
- evcc statistics (`evccSiteStatistics`)
- evcc forecasts (`evccSiteForecasts`)

## 3. Installation

1. Install the module from the Module Store.
2. Create an **MQTT Server** instance in Symcon if there is none yet. Set a free port in its **Server Socket** (e.g. `1883`).
3. Enter this server as MQTT broker in evcc: address of the Symcon computer and the port from step 2, topic `evcc`. From evcc 0.320 on, enter the Mosquitto of the bridge here instead, and the address and port of the MQTT Server in the bridge configuration (see [Note: MQTT 5 from evcc 0.320.0](#note-mqtt-5-from-evcc-03200)).
4. Create one instance of the matching module for each evcc area you need. Symcon connects them to the MQTT Server.

## 4. Configuration in Symcon

### MQTT Server (important)

Up to version 0.319, evcc connects directly to the MQTT Server in Symcon. From evcc 0.320 on this no longer works because of MQTT 5, and a bridge sits in between (see [Note: MQTT 5 from evcc 0.320.0](#note-mqtt-5-from-evcc-03200)). These must match:

- the port in the Server Socket of the MQTT Server and the port entered in evcc or in the bridge
- user name and password, if set in the MQTT Server
- the topic prefix in evcc and in the instances (see below)

If no data arrives, the cause is usually here or in the topic prefix.

### MQTT topic base

By default the modules use the topic prefix `evcc/`; the full default topic of each module is listed below.  
If evcc is configured with a different prefix, adjust `topic` in the instances accordingly. The trailing slash may be omitted, `evcc/loadpoints` and `evcc/loadpoints/` work the same. Spaces at the beginning or end of topic and vehicle name are ignored, also before the trailing slash.

### Module-specific fields

- **evcc site**  
  Field: `topic`  
  Default `topic`: `evcc/site/`

- **evcc charge point (loadpoint)**  
  Fields: `topic`, `loadPointId`  
  Default `topic`: `evcc/loadpoints/`  
  Example: `loadPointId = 1` corresponds to topics like `evcc/loadpoints/1/...`

- **evcc PV system**  
  Fields: `topic`, `sitePvId`  
  Default `topic`: `evcc/site/pv/`  
  Example: `sitePvId = 1` corresponds to topics like `evcc/site/pv/1/...`

- **evcc battery**  
  Fields: `topic`, `siteBatteryId`  
  Default `topic`: `evcc/site/battery/devices/`  
  Example: `siteBatteryId = 1` corresponds to topics like `evcc/site/battery/devices/1/...`  
  Note: Up to evcc 0.300.x the values were located under `evcc/site/battery/1/...` (without `devices/`), see the migration note below.

- **evcc externally controlled device (aux)**  
  Fields: `topic`, `siteAuxId`  
  Default `topic`: `evcc/site/aux/`  
  Example: `siteAuxId = 1` corresponds to topics like `evcc/site/aux/1/...`

- **evcc vehicle**  
  Fields: `topic`, `vehicleName`  
  Default `topic`: `evcc/vehicles/`  
  Example: `vehicleName = mycar` corresponds to topics like `evcc/vehicles/mycar/...`  
  `vehicleName` is the internal name of the vehicle in evcc, not its title. Vehicles created in the evcc user interface are named `db:<number>` there (e.g. `db:6`).

- **evcc statistics**  
  Fields: `topic`, `scope`  
  Default `topic`: `evcc/site/statistics/`  
  Supported values for `scope`: `30d`, `365d`, `thisYear`, `total`

- **evcc forecasts**  
  Field: `topic`  
  Default: `evcc/site/forecast/`  
  Supported forecast data: `co2`, `feedIn`, `grid`, `planner`, `temperature` and the solar forecast (scale, time series and, for each of `today`, `tomorrow`, `dayAfterTomorrow`, the yield in Wh and `complete` = complete/partial)

  From evcc 0.314 on, evcc sends one message with complete JSON per forecast type: `.../forecast/solar` contains `scale`, `today`, `tomorrow`, `dayAfterTomorrow` and the time series, the other topics contain the rate list as `[[start, end, value], ...]` with timestamps in Unix seconds. Older evcc versions that spread these values over single topics (`solar/scale`, `solar/today/yield` …) are still supported.

## 5. Operation and notes

### Writing values to evcc

These variables can be switched in Symcon. The module sends the new value to evcc as MQTT command `<topic>/<ident>/set`; the variable shows it as soon as evcc confirms it.

| Module | Switchable variables |
|---|---|
| evcc site (`evccSite`) | `prioritySoc` Priority SoC, `bufferSoc` Buffer SoC, `bufferStartSoc` Buffer Start SoC, `residualPower` Residual Power, `batteryDischargeControl` Battery Discharge Control, `batteryGridChargeLimit` Battery Gridcharge Limit, `batteryGridChargeLimitActive` Battery Gridcharge Limit Active |
| evcc charge point (`evccLoadPointId`) | `mode` Mode, `alwaysCharge` Always Charge (evcc 0.316 and newer), `limitSoc` Limit SoC, `limitEnergy` Limit Energy, `phasesConfigured` Phases Configured, `minCurrent` Min Current, `maxCurrent` Max Current, `smartCostLimit` Smart Cost Limit, `smartCostLimitActive` Smart Cost Limit Active, `enableThreshold` Enable Threshold, `disableThreshold` Disable Threshold |

The other modules only display values.

### Switching price limits on and off

For evcc a price limit of 0 is a real limit of 0 €/kWh. Each limit therefore has its own switch: "Smart Cost Limit Active" at the charge point (`smartCostLimitActive`) and "Battery Gridcharge Limit Active" at the site (`batteryGridChargeLimitActive`).

- Off removes the limit in evcc. The amount remains in Symcon.
- On sets the limit to this amount again.
- Switching the amount itself also turns the limit on.

The switch changes immediately, and the next message from evcc corrects it. If evcc rejects the command, for example while the optimizer runs in automatic mode, the switch is only right again once evcc sends the limit the next time.

When it is first created, the switch is on as soon as an amount other than 0 is known. If the limit was already removed in evcc earlier, this is wrong. Switching it off once corrects it.

evcc clears all values when it shuts down. During a restart of evcc the switch is therefore briefly off, even if a limit is set.

### Instance status

The status of each instance shows whether it can receive data at all:

| Status | Meaning |
|---|---|
| 102 Instance is active | The instance is connected to an active MQTT Server and has a topic. |
| 104 Instance is inactive | The MQTT Server is missing, or it (or its Server Socket) is not active. |
| 201 No MQTT topic entered | The `topic` field is empty. |
| 202 No vehicle name entered | evcc vehicle only: `vehicleName` is empty. |

201 and 202 are also written to the log as errors, the fix as "Configuration is valid". If an entry is missing when an instance is created, for example the vehicle name, only the status shows it. After a restart of Symcon, an instance that is still incomplete appears in the log again. As long as one of them is present, the instance processes no messages, and switching a variable ends with a warning instead of a command to evcc.

The status does not tell whether evcc actually sends. If it shows 102 and still no values arrive, the cause lies with evcc itself or with topic and ID (see below).

### Common mistakes

- wrong topic prefix
- wrong ID (e.g. `loadPointId`, `sitePvId`)
- wrong vehicle name (`vehicleName`)
- MQTT parent not connected or wrongly authenticated
- evcc 0.320 or newer connected directly to the MQTT Server without a bridge: evcc does not start (see [Note: MQTT 5 from evcc 0.320.0](#note-mqtt-5-from-evcc-03200))

### Migration note: battery topics from evcc 0.301.0

With evcc **0.301.0** (February 2026, [PR #24887](https://github.com/evcc-io/evcc/pull/24887)) the MQTT structure of the battery changed:

- The data of each battery is now located under `evcc/site/battery/devices/<n>/...` instead of `evcc/site/battery/<n>/...`.
- The aggregated battery values (`power`, `soc`, `energy`, `capacity`) are now nested under `evcc/site/battery/...` instead of flat keys `batteryPower`, `batterySoc` etc.

Effects:

- **evcc battery:** For existing instances, change the `topic` field once from `evcc/site/battery/` to `evcc/site/battery/devices/`. New instances already use this value by default.
- **evcc site:** The aggregated battery values are read from the new nested structure automatically, no change needed.
- **PV and aux** are not affected.

### Note: charge modes from evcc 0.316.0

With evcc **0.316.0** (September 2026, [PR #32490](https://github.com/evcc-io/evcc/pull/32490)) the charge modes were reorganised:

- "Only PV" (`pv`) became "Smart" (`smart`).
- "Min + PV" (`minpv`) is gone. The same behaviour is now achieved with "Smart" and the new setting **Always Charge** (`alwaysCharge`: Off, Permanent, Until end of charge). evcc resets "Until end of charge" itself when the vehicle is unplugged.

The **evcc charge point** module detects the evcc version itself: as soon as evcc sends the new values, the charge mode offers Off/Smart/Now and the variable "Always Charge" is created. With older evcc versions it stays at Off/Only PV/Min + PV/Now. No change to the instance is needed.

Scripts that compare the charge mode with `pv` or `minpv` must be adapted: from 0.316 on evcc only reports `smart`. evcc still accepts switching with the old values.

### Note: autarky instead of green share from evcc 0.321.0

evcc **0.321.0** renamed `greenShareHome` and `greenShareLoadpoints` to `autarkyHome` and `autarkyLoadpoints`. The **evcc site** module writes both versions to the same variables "Green Share Home" and "Green Share Loadpoints" (idents `greenShareHome` and `greenShareLoadpoints`).

The calculation in evcc has changed as well: up to 0.320, power from the home battery counted fully as green, from 0.321 on only with the PV share of the stored energy. If you charge the battery from the grid, you will therefore see lower values.

These two variables now contain percentages from 0 to 100. Previously they held the share from 0 to 1 followed by a percent sign. Scripts that evaluate the value must be adapted, and older values in an archive still use the old scale.

### Note: MQTT 5 from evcc 0.320.0

Since evcc **0.320.0** (November 2026, [PR #36610](https://github.com/evcc-io/evcc/pull/36610)) evcc only connects via MQTT 5. The Symcon MQTT Server only supports MQTT 3.1.1 and rejects the connection. evcc then does not start, the user interface reports a startup error and the log shows:

```
FATAL mqtt failed configuring mqtt: error connecting: failed to connect to mqtt://<address>:<port>: EOF
```

Instead of `EOF` it may also say `context deadline exceeded`. The change is intended in evcc, a way back to MQTT 3.1.1 is not planned ([evcc-io/evcc#36687](https://github.com/evcc-io/evcc/issues/36687)).

**Workaround with a Mosquitto bridge:** A small Mosquitto runs on the evcc computer, and evcc talks to it via MQTT 5. Mosquitto forwards the messages via MQTT 3.1.1 to the MQTT Server in Symcon and the commands from Symcon back to evcc. Nothing changes in Symcon, instances and variables stay as they are.

On Debian or Raspberry Pi OS:

```
sudo apt install mosquitto
sudo nano /etc/mosquitto/conf.d/evcc-bridge.conf
```

Content of the file, `<Symcon-IP>` and `<Port>` are the address and port of the MQTT Server in Symcon:

```
# Local broker for evcc only
listener 1883 127.0.0.1
allow_anonymous true

# Bridge to the MQTT Server in Symcon (MQTT 3.1.1 only)
connection symcon
address <Symcon-IP>:<Port>
bridge_protocol_version mqttv311
try_private false
cleansession true
clientid evcc-bridge

# Messages from evcc out, commands (.../set) from Symcon in
topic evcc/# out 0
topic evcc/+/+/set in 0
topic evcc/+/+/+/set in 0
topic evcc/+/+/+/+/set in 0
topic evcc/+/+/+/+/+/set in 0
```

Then restart Mosquitto and enable it at boot:

```
sudo systemctl restart mosquitto
sudo systemctl enable mosquitto
```

In evcc, enter `localhost:1883` as MQTT broker and restart evcc. A few details:

- `try_private false` is important. Otherwise Mosquitto marks the connection as a bridge in the protocol version, and Symcon rejects it again.
- If user name and password are set in the MQTT Server in Symcon, add `remote_username` and `remote_password` to the `connection` block.
- If the topic prefix in evcc is not `evcc`, change it in all `topic` lines.
- `topic evcc/# both 0` works instead of the five `topic` lines, but then Symcon sends every message from evcc back to the bridge as an echo.
- If evcc runs in a container or Mosquitto on a different computer, give the `listener` an address that evcc can reach instead of `127.0.0.1`, and enter it in evcc.

**With your own broker:** If you already run Mosquitto or another broker with MQTT 5, connect evcc to it directly and create an **MQTT Client** in Symcon that is connected to this broker. The evcc instances work on the MQTT Client just as on the MQTT Server; move existing instances over to the client.

**Only as a delay:** If you cannot set up the bridge right away, stay on evcc 0.319.1 for now and hold the package (`sudo apt-mark hold evcc`). Every future evcc version requires MQTT 5.

## 6. License

[CC BY-NC-SA 4.0](https://creativecommons.org/licenses/by-nc-sa/4.0/)

## 7. Donations

Using the module is free of charge. Nobody should feel obliged, but if you like the module, I am happy about a donation.

<a href="https://www.paypal.me/bumaas" target="_blank"><img src="https://www.paypalobjects.com/de_DE/DE/i/btn/btn_donate_LG.gif" border="0" /></a>
