# UniFi Protect for Jeedom

Jeedom connects directly to the UniFi console using the official Protect Integration API and an API key. It discovers the NVR, cameras and chimes, refreshes connection states and retrieves JPEG snapshots. The daemon subscribes to live camera events over WebSocket. Events missed while disconnected are not replayed.

See the [setup and migration guide](docs/en_US/index.md) or the [documentation en français](docs/fr_FR/index.md) for the features affected by the migration.
