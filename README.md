# Café 24 – Tienda online

Sitio de la tienda de Café 24 (HTML, CSS y JavaScript) con pagos por **Mercado Pago Checkout Pro (API de Orders)**
mediante un pequeño backend en PHP que corre en el mismo hosting de Hostinger.

## Estructura
- `index.html` – página principal (escritorio y móvil).
- `data/productos.json` – **catálogo editable**: productos, presentaciones con precio, moliendas y envío.
- `assets/js/config.js` – WhatsApp, correo y rutas.
- `assets/js/app.js` – catálogo, carrito lateral (vista previa) y página de checkout con redirección al pago.
- `checkout/` – página de finalizar compra: datos, dirección de envío, resumen del pedido y botón de pago.
- `api/crear-pago.php` – valida el carrito con los precios del servidor, guarda el pedido y crea la order de pago (`POST /v1/orders`).
- `api/webhook.php` – recibe las notificaciones (evento *Order*), verifica la firma, consulta la order (`GET /v1/orders/{id}`) y avisa por correo.
- `gracias/` – página de resultado (pago aprobado o pendiente).

## Configurar Mercado Pago (una sola vez)
Las llaves **no van en el repositorio**. Crea este archivo en el servidor, fuera de `public_html`:

```
/home/<usuario>/domains/cafe24.com.co/cafe24-privado/config.php
```

```php
<?php
return [
    'mp_access_token'       => 'APP_USR-...',    // Credenciales de producción → Access Token
    'mp_webhook_secret'     => '...',            // Webhooks → Clave secreta
    'email_pedidos'         => 'comercial@cafe24.com.co',
    'email_remitente'       => 'comercial@cafe24.com.co',
    'permitir_vista_previa' => false,            // true solo para probar con credenciales de prueba
];
```

En Mercado Pago Developers → tu aplicación → **Webhooks**, registra la URL
`https://cafe24.com.co/api/webhook.php` con el evento **Order (Mercado Pago)**. La aplicación debe crearse con *Checkout Pro* y *API de Orders*.

Los pedidos se guardan como archivos JSON en `cafe24-privado/pedidos/` y el registro de errores en `cafe24-privado/registro.log`.

## Antes de vender
- Reemplazar los productos de ejemplo en `data/productos.json` y poner `"vista_previa": false`.
- Definir el envío en `data/productos.json` (`por_confirmar`, `costo`, `gratis_desde`).
- Agregar el número de WhatsApp en `assets/js/config.js`.

## Publicación
Hostinger toma la rama `main` del repositorio y la publica en `public_html`.

## Sitio de prueba

- `prueba.cafe24.com.co` publica la rama `prueba`; `cafe24.com.co` publica la rama `main`.
- Flujo: cambios → rama `prueba` → revisión en el sitio de prueba → pasar a `main` → publicar la oficial.
- En el sitio de prueba aparece una franja amarilla "Sitio de prueba" y se envía `noindex` a los buscadores.
- Configuración privada del sitio de prueba (fuera de la carpeta pública, nunca en el repositorio):
  `/home/<usuario>/domains/prueba.cafe24.com.co/cafe24-privado/config.php`, con credenciales de prueba de
  Mercado Pago, `'sitio' => 'https://prueba.cafe24.com.co'` y `'permitir_vista_previa' => true`.

## Envíos con Envia.com

- En **Finalizar compra** el cliente elige departamento y ciudad; `api/cotizar-envio.php` busca el código DANE,
  cotiza con las transportadoras activas de la cuenta y muestra hasta 4 opciones (la más económica y la más rápida marcadas).
- Cada opción va firmada: `crear-pago.php` solo acepta precios que salieron de la cotización, y suma el envío como ítem en Mercado Pago.
- Cuando Mercado Pago confirma el pago, `webhook.php` crea la guía en Envia (una sola vez por pedido) y la incluye en los correos.
  Si la guía falla, el correo a la tienda avisa para crearla a mano en el panel de Envia.
- Peso y medidas de cada producto: campo `envio` en `data/productos.json` (`peso_kg`, `largo`, `ancho`, `alto` en cm) y `envio.empaque_kg`.
- Configuración privada (fuera de public_html, nunca en el repositorio):
  - `cafe24-privado/config.php`: `'envia_token' => '...'` (clave de producción de Envia).
  - `cafe24-privado/envia.php`: dirección de despacho (`envia_origen`: name, phone, street, number, district, city = código DANE, state, postalCode, identificationNumber).
  - Para pruebas con la clave de pruebas de Envia: `'envia_api_base' => 'https://api-test.envia.com'` y `'envia_queries_base' => 'https://queries.test.envia.com'`.
- Sin `envia_token`, la tienda vuelve al modo anterior (envío por confirmar).
