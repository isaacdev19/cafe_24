# Café 24 – Tienda online

Sitio estático (HTML, CSS y JavaScript) de la tienda de Café 24, basado en el diseño de Figma
y el manual de marca. El catálogo, el carrito y el pago funcionan con **Hostinger Ecommerce**
(canal de ventas personalizado, Storefront API v2) y el pago se hace en el checkout seguro de Hostinger.

## Estructura
- `index.html` – página principal (escritorio y móvil).
- `gracias/` – página de confirmación después del pago.
- `assets/css/styles.css` – estilos con los colores y tipografías de la marca.
- `assets/js/config.js` – **configuración editable**: canal de ventas, WhatsApp, correo, modo vista previa.
- `assets/js/app.js` – catálogo, selector de presentación/molienda, carrito y checkout.
- `assets/img/` – logo en vector, foto de portada e imágenes de vista previa.

## Publicación
Hostinger despliega la rama `main` en la carpeta pública del sitio (sitio estático, sin compilación).

## Pendiente antes de lanzar
- Cargar los productos reales en la tienda (opciones *Presentación* y *Molienda*) y poner
  `showDemoWhenEmpty: false` en `config.js`.
- Conectar la pasarela de pago y el costo de envío en el panel de la tienda.
- Agregar el número de WhatsApp en `config.js`.
- Registrar el dominio final como URL del canal de ventas.
