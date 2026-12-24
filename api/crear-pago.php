<?php
/**
 * POST /api/crear-pago.php
 * Recibe el carrito y los datos de envío, recalcula precios con el catálogo del servidor,
 * guarda el pedido y crea una preferencia de pago en Mercado Pago (Checkout Pro).
 * Responde { init_point, pedido } para redirigir al comprador.
 */

declare(strict_types=1);
require __DIR__ . '/_lib.php';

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
$clean = static function ($v, int $max): string {
    $v = trim(preg_replace('/\s+/u', ' ', (string) $v));
    return mb_substr($v, 0, $max);
};
$cliente = [
    'nombre'       => $clean($c['nombre'] ?? '', 80),
    'email'        => $clean($c['email'] ?? '', 120),
    'telefono'     => preg_replace('/[^0-9+]/', '', (string) ($c['telefono'] ?? '')),
    'documento'    => $clean($c['documento'] ?? '', 20),
    'departamento' => $clean($c['departamento'] ?? '', 60),
    'ciudad'       => $clean($c['ciudad'] ?? '', 60),
    'direccion'    => $clean($c['direccion'] ?? '', 160),
    'notas'        => $clean($c['notas'] ?? '', 300),
];
$errors = [];
if (mb_strlen($cliente['nombre']) < 3) $errors[] = 'nombre';
if (!filter_var($cliente['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'email';
if (strlen(preg_replace('/\D/', '', $cliente['telefono'])) < 7) $errors[] = 'telefono';
if (mb_strlen($cliente['ciudad']) < 2) $errors[] = 'ciudad';
if (mb_strlen($cliente['direccion']) < 5) $errors[] = 'direccion';
if ($errors) {
    c24_json(422, ['error' => 'datos', 'campos' => $errors]);
}

/* ---------- Validar carrito contra el catálogo ---------- */
$byId = [];
foreach ($catalog['productos'] as $p) {
    if (!empty($p['activo'])) {
        $byId[$p['id']] = $p;
    }
}
$rawItems = is_array($input['items'] ?? null) ? $input['items'] : [];
if (!$rawItems || count($rawItems) > 30) {
    c24_json(422, ['error' => 'carrito']);
}

$items = [];
$subtotal = 0;
foreach ($rawItems as $ri) {
    $p = $byId[(string) ($ri['producto'] ?? '')] ?? null;
    $qty = (int) ($ri['cantidad'] ?? 0);
    if (!$p || $qty < 1 || $qty > 20) {
        c24_json(422, ['error' => 'carrito']);
    }
    $pres = null;
    foreach ($p['presentaciones'] as $opt) {
        if ($opt['nombre'] === ($ri['presentacion'] ?? null)) {
            $pres = $opt;
        }
    }
    $molienda = (string) ($ri['molienda'] ?? '');
    if (!$pres || !in_array($molienda, $p['moliendas'], true)) {
        c24_json(422, ['error' => 'carrito']);
    }
    $price = (int) $pres['precio'];
    $subtotal += $price * $qty;
    $items[] = [
        'producto_id'  => $p['id'],
        'producto'     => $p['nombre'],
        'presentacion' => $pres['nombre'],
        'molienda'     => $molienda,
        'cantidad'     => $qty,
        'precio'       => $price,
        'imagen'       => $p['imagen'] ?? '',
    ];
}

/* ---------- Envío ---------- */
$envioCfg = $catalog['envio'] ?? [];
$porConfirmar = !empty($envioCfg['por_confirmar']);
$envio = 0;
if (!$porConfirmar) {
    $envio = (int) ($envioCfg['costo'] ?? 0);
    $gratisDesde = $envioCfg['gratis_desde'] ?? null;
    if ($gratisDesde !== null && $subtotal >= (int) $gratisDesde) {
        $envio = 0;
    }
}
$total = $subtotal + $envio;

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
    'total'               => $total,
    'pagos'               => [],
    'historial'           => [['fecha' => date('c'), 'estado' => 'pendiente_pago']],
];
c24_order_save($order);

/* ---------- Preferencia de Mercado Pago ---------- */
$site = rtrim($cfg['sitio'], '/');
$mpItems = [];
foreach ($items as $it) {
    $entry = [
        'id'          => $it['producto_id'],
        'title'       => $it['producto'] . ' · ' . $it['presentacion'] . ' · ' . $it['molienda'],
        'quantity'    => $it['cantidad'],
        'unit_price'  => $it['precio'],
        'currency_id' => 'COP',
    ];
    if ($it['imagen'] !== '') {
        $entry['picture_url'] = $site . '/' . ltrim($it['imagen'], '/');
    }
    $mpItems[] = $entry;
}

$nameParts = explode(' ', $cliente['nombre'], 2);
$preference = [
    'items'                => $mpItems,
    'payer'                => [
        'name'    => $nameParts[0],
        'surname' => $nameParts[1] ?? '',
        'email'   => $cliente['email'],
        'phone'   => ['number' => $cliente['telefono']],
    ],
    'back_urls'            => [
        'success' => $site . '/gracias/?estado=aprobado',
        'pending' => $site . '/gracias/?estado=pendiente',
        'failure' => $site . '/?pedido=fallido#tienda',
    ],
    'auto_return'          => 'approved',
    'notification_url'     => $site . '/api/webhook.php?source_news=webhooks',
    'external_reference'   => $ref,
    'statement_descriptor' => 'CAFE24',
    'metadata'             => ['pedido' => $ref],
];
if (!$porConfirmar && $envio > 0) {
    $preference['shipments'] = ['mode' => 'custom', 'cost' => $envio];
}

try {
    $pref = c24_mp_request('POST', '/checkout/preferences', $preference, $ref);
} catch (Throwable $e) {
    c24_log('crear-pago ' . $ref . ': ' . $e->getMessage());
    c24_json(502, ['error' => 'No pudimos iniciar el pago. Intenta de nuevo en unos minutos.']);
}

$order['preferencia_id'] = $pref['id'] ?? null;
c24_order_save($order);

c24_json(200, ['init_point' => $pref['init_point'] ?? '', 'pedido' => $ref]);
