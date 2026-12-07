=== YoLogistico para WooCommerce ===
Contributors: yologistico
Tags: envíos, logística, seguimiento, entregas
Requires at least: 6.3
Tested up to: 6.7
Requires PHP: 7.4
WC requires at least: 8.0
WC tested up to: 9.4
Stable tag: 1.7.11
License: GPLv2 or later

Muestra en cada pedido el avance de la recogida y la entrega hechas por YoLogistico, y permite marcar la ubicación exacta en el checkout.

== Description ==

* Caja «YoLogistico» en el pedido (compatible con HPOS): tarjetas de Recogida y Entrega con estado, fecha, ventana, unidad y los pasos que tu empresa de logística decidió compartir.
* Crea solo los webhooks de pedido (creado / actualizado / eliminado) al guardar la conexión del panel.
* Los pedidos llegan solos a YoLogistico por webhook (cola online). El botón «Enviar a YoLogistico» y los estados automáticos son opcionales (reintento / marca en la tienda).
* Al desinstalar limpia opciones, webhooks del plugin y transients.
* Edición del punto de entrega desde el pedido mientras no esté en ruta; si ya salió, avisa que hay que contactar al centro de control.
* Botón «Seguir mi envío» para el comprador en Mi cuenta y en los correos (solo enlaces de dominios permitidos).
* Mapa OpenStreetMap en el checkout (clásico, bloques y shortcode) para enviar latitud/longitud a YoLogistico. El cliente puede guardar varias ubicaciones y cambiarlas por pedido.
* Recibe el avance por un endpoint firmado (HMAC SHA-256 con marca de tiempo) y descarta mensajes repetidos o viejos.
* Compatible con HPOS y checkout por bloques (extensión Store API `yologistico`).

== Installation ==

1. Sube el .zip en Plugins → Añadir nuevo → Subir plugin y actívalo.
2. Ve a WooCommerce → YoLogistico y pega el ID de la tienda y el secreto (panel de YoLogistico → Ajustes → Tiendas en línea).
3. Activa el mapa de ubicación exacta y ajusta el centro del mapa a tu zona de entrega.
4. En el panel de YoLogistico, marca «La tienda tiene el plugin de YoLogistico».

== Changelog ==

= 1.7.11 =
* Detectar bien la última versión: cruza update.json con Releases y no borra la oferta al buscar.

= 1.7.10 =
* Nombre de marca unificado: YoLogistico (sin tilde), como en la identidad oficial.

= 1.7.9 =
* Aclarar que los pedidos llegan solos a la cola de YoLogistico por webhook; el botón es un reintento.
* Si ya está marcado y el webhook falló, «Reenviar a YoLogistico» vuelve a disparar order.updated.

= 1.7.8 =
* Logo oficial de YoLogistico en ajustes y en la oferta de actualización.

= 1.7.7 =
* Quitar enlaces al panel y a descargas; espaciado más cómodo en ajustes.
* Al merge a main, CI publica sola la etiqueta y los ZIP de descarga.

= 1.7.6 =
* Ajustes más compactos: menos espacio en blanco y detalles plegados si ya está conectado.

= 1.7.5 =
* Botón «Buscar actualizaciones» y caché que se limpia al comprobar de nuevo.
* Versión de prueba del actualizador automático.

= 1.7.4 =
* Botón «Actualizar ahora» en ajustes: WordPress descarga e instala solo.
* El ZIP de actualización usa la URL con versión (evita 404 de /latest/).

= 1.7.3 =
* Al entregar en YoLogistico, el pedido de WooCommerce pasa a Completado automáticamente.

= 1.7.0 =
* Pantalla de ajustes más clara para quien no es técnico: checklist, pasos numerados y lenguaje sencillo.
* Traducción al inglés actualizada (languages/yologistico-en_US).

= 1.6.0 =
* Actualizaciones desde GitHub Releases.

= 1.4.0 =
* Crear solos los 3 webhooks de WooCommerce al guardar ID, URL y secreto del panel.
* Al desinstalar: borrar opciones, webhooks del plugin y transients; al desactivar, pausar webhooks.

= 1.3.1 =
* Evitar que JWT/Wordfence bloqueen el endpoint de avance con 401 antes de comprobar la firma.
* Avisar claramente si falta el secreto en WooCommerce → YoLogistico.

= 1.3.0 =
* Envío a YoLogistico gestionado por el comercio: botón en el pedido; opcionalmente estados de Woo que lo marcan solos.
* Sin marca `_yologistico_dispatch` YoLogistico no crea el trabajo (el webhook se ignora).

= 1.2.0 =
* Actualizar pin y datos del pedido hacia YoLogistico solo antes de «en ruta».
* Si el envío ya está en ruta o más avanzado, mostrar aviso de contactar al centro de control.
* Incluye la corrección del checkout por bloques (pin marcado que no se enviaba) y botones del mapa.

= 1.1.1 =
* Corregir pedido bloqueado con pin ya marcado en checkout por bloques (reenvío de lat/lng al Store API).
* Mejorar estilo de los botones Buscar / Usar mi ubicación.

= 1.1.0 =
* Mapa de entrega (Leaflet + Nominatim) en checkout clásico, bloques y shortcode.
* Ubicaciones guardadas por cliente (última usada, varias direcciones, editable por pedido).
* Meta `_yologistico_lat` / `_yologistico_lng` para YoLogistico.

= 1.0.0 =
* Primera versión.
