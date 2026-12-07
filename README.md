# YoLogistico para WooCommerce

Plugin que muestra en cada pedido de WooCommerce el avance de la **recogida** y la **entrega** que hace YoLogistico, da al comprador el botón «Seguir mi envío» y (opcional) un **mapa OpenStreetMap** en el checkout para marcar la ubicación exacta.

> Parte del Plan 3 (tiendas en línea). El plugin **registra solo** los webhooks nativos de WooCommerce, **muestra** el avance y **guarda** `_yologistico_lat` / `_yologistico_lng` en el pedido.

## Qué hace

| Pieza | Detalle |
|---|---|
| Webhooks | Al guardar ID + URL + secreto del panel, crea/actualiza `order.created`, `order.updated` y `order.deleted`. No hay que crearlos a mano. Al desactivar se pausan; al desinstalar se borran con el resto de opciones y transients. |
| Caja en el pedido | Tarjetas de Recogida/Entrega con avance. Botón «Reenviar a YoLogistico» también si ya está marcado (fuerza otro `order.updated`). Punto de entrega editable mientras no esté en ruta; si ya salió, aviso de contactar al centro de control. |
| Llegada a YoLogistico | Automática por webhook (`order.created` / `order.updated`): el pedido cae en la **cola online** sin fecha ni unidad. «Recuperar pedidos» en el panel es solo respaldo. |
| Comprador | Etapa y botón «Seguir mi envío» en Mi cuenta → Pedidos y en los correos del pedido. |
| Mapa de entrega | Leaflet + Nominatim (proxy AJAX). Checkout clásico, shortcode `[yologistico_delivery_map]` y checkout por bloques (Store API `extensions.yologistico`). El cliente puede guardar varias ubicaciones; se recuerda la última y se puede cambiar por pedido. |
| Endpoint | `POST /wp-json/yologistico/v1/shipment`, firmado. |
| Compatibilidad | HPOS y checkout por bloques declarados. No usa `get_post_meta`. No pelea con otros plugins: extensión de Store API con namespace propio. |
| Idiomas | Español por defecto; inglés incluido (`languages/yologistico-en_US.po`). Plantilla en `languages/yologistico.pot`. |

## Seguridad

- Firma `X-Yologistico-Signature: t=<unix>,v1=<hex>` con `v1 = HMAC-SHA256("<t>.<cuerpo>", secreto)`, ventana de ±300 s, comparación en tiempo constante.
- `X-Yologistico-Event-Id` (UUID): un mensaje repetido en 10 minutos se ignora.
- Un mensaje más viejo que el último guardado no lo pisa.
- `external_ref` debe ser un pedido existente. Cuerpo máximo 64 KB.
- Todo se limpia antes de guardarse (lista blanca de claves, texto plano, topes) y se escapa al mostrarse.
- Los enlaces de seguimiento solo se muestran si el dominio está permitido (por defecto `yologistico.com` y sus subdominios).
- El secreto se guarda sin autocarga y no se vuelve a mostrar.

## Instalar (en una tienda de pruebas)

1. Descarga el ZIP público (última versión):  
   https://github.com/giankocr/yologistico-woocommerce/releases/latest/download/yologistico-woocommerce.zip  
   (enlace directo; no hace falta navegar por GitHub).
2. WordPress → Plugins → Añadir nuevo → Subir plugin → Activar.
   - Si el plugin **ya está instalado**, WordPress ofrece la actualización en **Plugins → Actualizaciones** (o la instala solo). El dueño de la tienda no entra a GitHub.
3. En el panel de YoLogistico: Ajustes → **Tiendas en línea** → Conectar tienda → WooCommerce. Copia el **ID**, la **dirección del webhook** y el **secreto** (se muestra una sola vez).
4. En WooCommerce → **YoLogistico**, pega ID, URL del webhook y secreto → **Guardar**. El plugin crea solo los 3 webhooks (no hace falta Ajustes → Avanzado → Webhooks).
5. Opcional (para «Recuperar pedidos» y para escribir sin plugin): WooCommerce → Ajustes → Avanzado → API REST → clave de Lectura/Escritura, y pégala en «Claves» en el panel de YoLogistico.
6. En el panel de YoLogistico, en la tienda, marca «La tienda tiene el plugin de YoLogistico» y enciende «Recibir pedidos».

Requisitos del lado de YoLogistico: la llave global `ECOMMERCE_INTEGRATIONS_ENABLED=true` y la funcionalidad «Tiendas en línea» encendida en la organización (las dos están apagadas por defecto).

## Desarrollo

```bash
composer install
vendor/bin/phpunit          # pruebas sin WordPress (firma, limpieza, reglas del endpoint)
python3 bin/i18n.py         # regenera la plantilla .pot y compila los .mo
python3 bin/build-zip.py    # crea dist/yologistico-woocommerce-<versión>.zip
```

Los archivos en `assets/img/` son copias del isotipo/logo oficiales de `brand/`
(en el monorepo). Si la marca cambia, vuelve a copiarlos desde ahí; no se regeneran
solo en este repo.

## 1.7.11

- El buscador de actualizaciones cruza `update.json` y la API de Releases (elige la más nueva).
- Ya no se borra la oferta justo después de inyectarla; fallos de red no se confunden con «al día».

## 1.7.10

- Nombre de marca unificado a **YoLogistico** (sin tilde), alineado con `brand/`.

## 1.7.9

- Los pedidos llegan solos a la cola por webhook; el botón es un reintento.
- Si el pedido ya está «Marcado» y aún no hay trabajo, el botón **Reenviar** vuelve a guardar y dispara otro `order.updated`.

## 1.7.8

- Logo oficial (copia de `brand/`) en la cabecera de ajustes y en Plugins → Actualizaciones.

## 1.7.7

- Sin enlaces al panel ni a descargas (el comercio solo configura en WooCommerce).
- Espaciado más cómodo: ni vacío ni pegado.
- Al hacer merge a `main`, CI etiqueta `vX.Y.Z` y publica la release con los ZIP (si esa versión aún no existe).

## 1.7.6

- Pantalla de ajustes más compacta: oculta textos y checklist cuando la tienda ya está conectada; opciones avanzadas en bloques plegables.

## 1.7.5

- **Buscar actualizaciones** en ajustes (limpia la caché y vuelve a consultar).
- Al pulsar «Comprobar de nuevo» en Escritorio → Actualizaciones, también se refresca la oferta.

## 1.7.4

- Botón **Actualizar ahora** en WooCommerce → YoLogistico: WordPress descarga e instala solo.
- El manifiesto apunta al ZIP con versión (`…/vX.Y.Z/yologistico-woocommerce-X.Y.Z.zip`) para evitar 404.

## 1.7.3

- Cuando YoLogistico marca el envío como **entregado**, el pedido de WooCommerce pasa a **Completado** solo (no toca cancelados ni reembolsados).

## 1.7.2

- Actualizaciones **públicas** sin entrar a GitHub: manifiesto `update.json` + ZIP estable `yologistico-woocommerce.zip`; WordPress actualiza desde Plugins.
- Repositorio del plugin público; workflow que publica la release al etiquetar `vX.Y.Z`.

## 1.7.1

- Evitar el hueco bajo la barra del escritorio (`.php-error #adminmenuback { margin-top: 2em }`): un aviso residual del chequeo de GitHub ya no deja `body.php-error`.

## 1.7.0

- Ajustes pensados para quien gestiona la tienda (no para desarrolladores): checklist de conexión, pasos numerados, interruptores y casillas en lugar de jerga (`webhook`, `secreto`, `lat/lng`).
- Traducción al inglés completa de los textos nuevos (`languages/yologistico-en_US.po`).

## 1.6.0

- Actualizaciones desde **GitHub Releases**: si el plugin ya está instalado, WordPress muestra la nueva versión y puede instalarla sola.
- Para publicar: subir la versión en el PR y hacer merge a `main`. El workflow crea la etiqueta `vX.Y.Z` y adjunta los ZIP solo si esa release aún no existe.

## 1.5.3

- Quitar `admin_body_class` y la dependencia de `common` en el CSS de ajustes (hueco bajo la barra superior / menú lateral en hosts Atomic).
- CSS solo bajo `#yl-yologistico-settings`, sin tocar el chrome del escritorio.

## 1.5.2

- Ajustes con markup nativo de WordPress (`.wrap`, `nav-tab`, `notice`, `form-table`, `.button`).
- CSS mínimo acotado a `#yl-yologistico-settings` (no global).
- Sin emojis en el estado de webhooks (evita caracteres rotos por codificación).

## 1.5.1

- Ajustes en pestañas (Conexión, Envío, Seguimiento, Mapa, Cómo conectar).
- Enlaces directos al panel (Tiendas en línea) y al ZIP de Releases.
- En Plugins instalados: Ajustes, Cómo conectar y Abrir panel.

## 1.5.0

- Pantalla de ajustes con estado de conexión (ID, URL, secreto, webhooks).
- Aviso de que los pedidos se programan en el panel («Cola online»).
- Caja del pedido: bloque de envío más claro.
