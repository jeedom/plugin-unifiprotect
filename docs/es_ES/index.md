# UniFi Protect para Jeedom

Jeedom utiliza la [API oficial de UniFi Protect](https://developer.ui.com/protect) para descubrir el NVR, las cámaras y los timbres. Consulta los estados por HTTPS y recibe los eventos en directo por WebSocket.

## Actualización

La actualización elimina el usuario y la contraseña guardados. Prepare una clave API y revise los escenarios antes de buscar los dispositivos. Los equipos existentes solo se migran con una búsqueda lanzada manualmente: la sincronización automática diaria crea los nuevos equipos, pero no modifica los de la versión anterior. La sincronización reutiliza los equipos y conserva los identificadores de los comandos compatibles.

La API de Protect 7.4.119 no proporciona el estado ni el modo de grabación de las cámaras, la puntuación del evento, la última comunicación ni la telemetría del NVR. Los comandos correspondientes se eliminan al sincronizar. Tampoco se pueden modificar las notificaciones por usuario.

## Configuración

1. Abra **Protect → Integraciones** o **Configuración → Control Plane → Integraciones** en la consola UniFi. Cree una clave API con acceso a Protect y cópiela.
2. Introduzca la dirección local de la consola, el puerto HTTPS (443 por defecto) y la clave API en Jeedom.
3. Guarde la configuración, seleccione **Buscar equipos UniFi Protect** y reinicie el demonio.
4. Ajuste el intervalo de actualización de los estados si es necesario (3 segundos por defecto). Los eventos en directo usan una conexión independiente y están siempre activos.

## Información disponible

- Estado de conexión, modelo y dirección MAC si están disponibles, y versión de Protect en el NVR.
- Si está instalado el complemento Cámara, se crean automáticamente las cámaras con instantáneas JPEG.
- Último evento, fecha, último movimiento y última llamada al timbre. Para las detecciones inteligentes de zona se utiliza el primer tipo detectado, por ejemplo `person` o `vehicle`.

El demonio se vuelve a conectar automáticamente al WebSocket local. Los eventos ocurridos durante el corte no se recuperan. La actualización manual solo consulta los estados.
