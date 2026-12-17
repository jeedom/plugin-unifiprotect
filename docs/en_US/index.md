# UniFi Protect for Jeedom

Jeedom connects directly to the UniFi console through the [official Protect Integration API](https://developer.ui.com/protect). The plugin discovers the NVR, cameras and chimes. It refreshes device states over HTTPS and receives live camera events via WebSocket.

## Upgrading

The upgrade removes the saved username and password. Prepare an API key and review scenarios before running device discovery. Existing devices are only migrated by a discovery you start yourself: the automatic daily sync creates new devices but leaves those from the previous version unchanged. Discovery reuses existing devices and preserves compatible command IDs. The following commands are removed from the profiles because the official Protect 7.4.119 API does not expose them.

- **Cameras** — recording state, reading and changing the recording mode, event score and last seen time.
- **Chimes** — last seen time.
- **NVR** — uptime, last seen time, SSH state, error code, CPU, memory and storage metrics.

Per-user notification settings are also unavailable.

## Setup

1. Open **Protect → Integrations** or **Settings → Control Plane → Integrations** on your UniFi console, depending on the version. Create and copy an API key with access to Protect.
2. In Jeedom, enter the console’s local IP address or hostname, HTTPS port (443 by default) and API key.
3. Save, click **Find UniFi Protect equipment** and restart the plugin daemon. Later changes to the address or the API key are picked up by the daemon without a restart.
4. Adjust the device refresh interval if needed (default 3 seconds). Live events use a separate connection. **Disable live events** retains the previous setting.

## Available information

- **NVR** — API availability and Protect version.
- **Cameras and chimes** — connection state. The plugin displays device models and MAC addresses when supplied by Protect.
- **Camera plugin** — if installed, cameras are created automatically with JPEG snapshots.

## Live events

The daemon receives new camera events, event times, last motion and doorbell rings. For smart zone detections, the event command reports the first detected type, such as `person` or `vehicle`. The last ring command is visible by default on recognized doorbells.

The daemon reconnects to the local WebSocket automatically. Events missed while disconnected are not replayed. A manual refresh only updates device states.
