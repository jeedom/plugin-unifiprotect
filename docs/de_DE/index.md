# UniFi Protect für Jeedom

Jeedom erkennt NVR, Kameras und Klingeln über die [offizielle UniFi Protect API](https://developer.ui.com/protect). Das Plugin aktualisiert die Gerätezustände über HTTPS und empfängt Kameraereignisse über WebSocket.

## Aktualisierung

Beim Update werden der gespeicherte Benutzername und das Passwort entfernt. Erstellen Sie einen API-Schlüssel und prüfen Sie Ihre Szenarien vor der Gerätesuche. Bestehende Geräte werden nur durch eine manuell gestartete Gerätesuche migriert: Die automatische tägliche Synchronisierung legt neue Geräte an, ändert aber keine Geräte der vorherigen Version. Die Synchronisierung verwendet vorhandene Geräte weiter und behält die IDs kompatibler Befehle bei.

Die API von Protect 7.4.119 liefert keinen Aufnahmestatus, keinen Aufnahmemodus, keine Ereignisbewertung, keinen letzten Kontakt und keine NVR-Telemetrie. Die zugehörigen Befehle werden bei der Synchronisierung entfernt. Benachrichtigungen einzelner Benutzer können nicht mehr geändert werden.

## Einrichtung

1. Öffnen Sie auf der UniFi-Konsole **Protect → Integrationen** oder **Einstellungen → Control Plane → Integrationen**. Erstellen und kopieren Sie einen API-Schlüssel mit Zugriff auf Protect.
2. Tragen Sie in Jeedom die lokale Adresse der Konsole, den HTTPS-Port (Standard 443) und den API-Schlüssel ein.
3. Speichern Sie die Einstellungen, wählen Sie **UniFi-Protect-Geräte suchen** und starten Sie den Daemon neu.
4. Passen Sie bei Bedarf das Aktualisierungsintervall der Gerätezustände an (Standard 3 Sekunden). Die Option **Live-Ereignisse deaktivieren** behält die bisherige Einstellung bei.

## Verfügbare Informationen

- Verbindungsstatus, Modell und MAC-Adresse, sofern verfügbar, sowie Protect-Version des NVR.
- Bei installiertem Kamera-Plugin werden die Kameras automatisch mit JPEG-Schnappschüssen angelegt.
- Letztes Ereignis mit Zeitpunkt, letzte Bewegung und letztes Klingeln. Bei intelligenter Zonenerkennung wird der erste erkannte Typ gemeldet, etwa `person` oder `vehicle`.

Der Daemon stellt die lokale WebSocket-Verbindung automatisch wieder her. Verpasste Ereignisse werden nicht nachgeladen. Die manuelle Aktualisierung ruft nur die Gerätezustände ab.
