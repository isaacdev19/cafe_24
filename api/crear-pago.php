<?php
/**
 * POST /api/crear-pago.php
 * Recibe el carrito y los datos de envío, recalcula precios con el catálogo del servidor,
 * guarda el pedido y crea una order de pago en Mercado Pago (Checkout Pro, API de Orders).
 * Responde { init_point, pedido } para redirigir al comprador.
 */

declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_envia.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    c24_json(405, ['error' => 'Método no permitido']);
}

$input = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($input)) {
    c24_json(400, ['error' => 'Solicitud inválida']);
}

// Campo trampa contra bots: los humanos no lo ven.
if (!empty($input['website'])) {
    c24_json(400, ['error' => 'Solicitud inválida']);
}

try {
    $catalog = c24_catalog();
} catch (Throwable $e) {
    c24_log('crear-pago: ' . $e->getMessage());
    c24_json(503, ['error' => 'La tienda no está disponible en este momento']);
}

$cfg = c24_config();
if (!empty($catalog['vista_previa']) && empty($cfg['permitir_vista_previa'])) {
    c24_json(409, ['error' => 'vista_previa', 'mensaje' => 'Muy pronto podrás comprar en línea. Escríbenos y te ayudamos con tu pedido.']);
}
if ($cfg['mp_access_token'] === '') {
    c24_log('crear-pago: falta mp_access_token');
    c24_json(503, ['error' => 'Los pagos en línea aún no están activos']);
}

/* ---------- Validar cliente ---------- */
$c = is_array($input['cliente'] ?? null) ? $input['cliente'] : [];
$enviaActivo = c24_envia_activo();
$depCode = strtoupper(c24_clean($c['departamento'] ?? '', 2));
$cliente = [
    'nombre'       => c24_clean($c['nombre'] ?? '', 80),
    'email'        => c24_clean($c['email'] ?? '', 120),
    'telefono'     => preg_replace('/[^0-9+]/', '', (string) ($c['telefono'] ?? '')),
    'documento'    => preg_replace('/[^0-9A-Za-z-]/', '', c24_clean($c['documento'] ?? '', 20)),
    'departamento' => C24_DEPARTAMENTOS[$depCode] ?? c24_clean($c['departamento'] ?? '', 60),
    'ciudad'       => c24_clean($c['ciudad'] ?? '', 60),
    'barrio'       => c24_clean($c['barrio'] ?? '', 80),
    'direccion'    => c24_clean($c['direccion'] ?? '', 160),
    'notas'        => c24_clean($c['notas'] ?? '', 300),
];
$errors = [];
if (mb_strlen($cliente['nombre']) < 3) $errors[] = 'nombre';
if (!filter_var($cliente['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'email';
if (strlen(preg_replace('/\D/', '', $cliente['telefono'])) < 7) $errors[] = 'telefono';
if (mb_strlen($cliente['ciudad']) < 2) $errors[] = 'ciudad';
if (mb_strlen($cliente['direccion']) < 5) $errors[] = 'direccion';
if ($enviaActivo) {
    if (!isset(C24_DEPARTAMENTOS[$depCode])) $errors[] = 'departamento';
    if (strlen($cliente['documento']) < 5) $errors[] = 'documento';
}
if ($errors) {
    c24_json(422, ['error' => 'datos', 'campos' => $errors]);
}

/* ---------- Validar carrito contra el catálogo ---------- */
$cart = c24_validate_cart($catalog, $input['items'] ?? null);
if (!$cart) {
    c24_json(422, ['error' => 'carrito']);
}
[$items, $subtotal] = $cart;

/* ---------- Envío ---------- */
$envioCfg = $catalog['envio'] ?? [];
$envioDetalle = null;
if ($enviaActivo) {
    // La opción elegida viene firmada por cotizar-envio.php: precio, transportadora y destino no se pueden alterar.
    $opt = c24_envio_verificar((string) ($input['envio_opcion'] ?? ''));
    if (!$opt || ($opt['st'] ?? '') !== $depCode || ($opt['h'] ?? '') !== c24_envio_items_hash($items)) {
        c24_json(422, ['error' => 'envio', 'mensaje' => 'Elige de nuevo la opción de envío.']);
    }
    $porConfirmar = false;
    $envio = (int) $opt['p'];
    $envioDetalle = [
        'transportadora' => (string) $opt['ct'],
        'servicio'       => (string) $opt['sv'],
        'tiempo'         => (string) ($opt['dt'] ?? ''),
        'carrier'        => (string) $opt['c'],
        'service'        => (string) $opt['s'],
        'dane'           => (string) $opt['d'],
        'departamento'   => $depCode,
        'precio'         => $envio,
    ];
} else {
    $porConfirmar = !empty($envioCfg['por_confirmar']);
    $envio = 0;
    if (!$porConfirmar) {
        $envio = (int) ($envioCfg['costo'] ?? 0);
        $gratisDesde = $envioCfg['gratis_desde'] ?? null;
        if ($gratisDesde !== null && $subtotal >= (int) $gratisDesde) {
            $envio = 0;
        }
    }
}
$total = $subtotal + $envio;
foreach ($items as &$it) {
    unset($it['envio']);
}
unset($it);

/* ---------- Guardar pedido ---------- */
$ref = 'C24-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
$order = [
    'referencia'          => $ref,
    'creado'              => date('c'),
    'estado'              => 'pendiente_pago',
    'cliente'             => $cliente,
    'items'               => $items,
    'subtotal'            => $subtotal,
    'envio'               => $envio,
    'envio_por_confirmar' => $porConfirmar,
    'envio_detalle'       => $envioDetalle,
    'total'               => $total,
    'pagos'               => [],
    'historial'           => [['fecha' => date('c'), 'estado' => 'pendiente_pago']],
];
c24_order_save($order);

/* ---------- Order de Mercado Pago (Checkout Pro vía API de Orders) ---------- */
$site = rtrim($cfg['sitio'], '/');
// Pesos colombianos: Mercado Pago exige montos enteros, sin decimales (ej. "38000").
$amount = static function (int $v): string {
    return (string) $v;
};
$mpItems = [];
foreach ($items as $it) {
    $mpItems[] = [
        'title'         => mb_substr(implode(' · ', array_filter([$it['producto'], $it['presentacion'], $it['molienda']])), 0, 120),
        'external_code' => $it['producto_id'],
        'quantity'      => $it['cantidad'],
        'unit_price'    => $amount($it['precio']),
    ];
}
if ($envio > 0) {
    // El total de la order debe ser igual a la suma de los ítems, por eso el envío va como ítem.
    $mpItems[] = ['title' => $envioDetalle ? mb_substr('Envío · ' . $envioDetalle['transportadora'], 0, 120) : 'Envío', 'external_code' => 'envio', 'quantity' => 1, 'unit_price' => $amount($envio)];
}

$nameParts = explode(' ', $cliente['nombre'], 2);
$mpOrder = [
    'type'               => 'online',
    'processing_mode'    => 'manual',
    'total_amount'       => $amount($total),
    'external_reference' => $ref,
    // Mercado Pago rechaza un apellido vacío: si el cliente escribió un solo nombre, no se envía.
    'payer'              => array_filter([
        'email'      => $cliente['email'],
        'first_name' => $nameParts[0],
        'last_name'  => trim($nameParts[1] ?? ''),
    ], static fn($v) => $v !== ''),
    'items'              => $mpItems,
    'config'             => [
        'online' => [
            'success_url' => $site . '/gracias/?estado=aprobado',
            'pending_url' => $site . '/gracias/?estado=pendiente',
            'failure_url' => $site . '/checkout/?pedido=fallido',
            'auto_return' => 'approved',
        ],
    ],
];

try {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    $created = c24_mp_request('POST', '/v1/orders', $mpOrder, $uuid);
} catch (Throwable $e) {
    c24_log('crear-pago ' . $ref . ': ' . $e->getMessage());
    c24_json(500, ['error' => 'No pudimos iniciar el pago. Intenta de nuevo en unos minutos.']);
}

$checkoutUrl = (string) ($created['checkout_url'] ?? '');
if ($checkoutUrl === '') {
    c24_log('crear-pago ' . $ref . ': respuesta sin checkout_url');
    c24_json(500, ['error' => 'No pudimos iniciar el pago. Intenta de nuevo en unos minutos.']);
}
$order['mp_order_id'] = $created['id'] ?? null;
c24_order_save($order);

c24_json(200, ['init_point' => $checkoutUrl, 'pedido' => $ref]);
