/* Configuración de la tienda Café 24.
   Los productos, precios y el costo de envío se editan en data/productos.json.
   Las llaves de Mercado Pago NO van aquí: viven en el archivo privado del servidor. */
window.CAFE24_CONFIG = {
  catalogUrl: "/data/productos.json",
  checkoutUrl: "/api/crear-pago.php",
  shippingUrl: "/api/cotizar-envio.php",

  // Número de WhatsApp con indicativo, solo dígitos (ej. "573001234567").
  // Vacío: los botones de WhatsApp abren un correo.
  whatsapp: "",
  whatsappText: "Hola Café 24, quiero hacer un pedido.",
  email: "comercial@cafe24.com.co"
};
