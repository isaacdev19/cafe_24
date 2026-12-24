<?php
/**
 * POST /api/cotizar-envio.php
 * Cotiza el envío del carrito con Envia.com para el departamento y la ciudad del cliente.
 * Responde { disponible, ciudad, opciones: [{ id, transportadora, servicio, precio, dias, etiqueta }] }.
 * Cada opción lleva una firma: crear-pago.php solo acepta precios que salieron de aquí.
 */

declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_envia.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    c24_json(405, ['error' => 'Método no permitido']);
}
if (!c24_envia_activo()) {
    c24_json(200, ['disponible' => false]);
}

$input = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($input)) {
    c24_json(400, ['error' => 'Solicitud inválida']);
}

try {
    $catalog = c24_catalog();
} catch (Throwable $e) {
    c24_json(503, ['error' => 'La tienda no está disponible en este momento']);
}

$state = strtoupper(c24_clean($input['departamento'] ?? '', 2));
$city = c24_clean($input['ciudad'] ?? '', 60);
if (!isset(C24_DEPARTAMENTOS[$state])) {
    c24_json(422, ['error' => 'departamento']);
}
if (mb_strlen($city) < 2) {
    c24_json(422, ['error' => 'ciudad']);
}
$cart = c24_validate_cart($catalog, $input['items'] ?? null);
if (!$cart) {
    c24_json(422, ['error' => 'carrito']);
}
[$items, $subtotal] = $cart;

try {
    $loc = c24_envia_dane($state, $city);
} catch (Throwable $e) {
    c24_log('cotizar-envio: ciudad "' . $city . '" (' . $state . '): ' . $e->getMessage());
    c24_json(422, ['error' => 'ciudad', 'mensaje' => 'No encontramos esa ciudad en ' . rtrim(C24_DEPARTAMENTOS[$state], '.') . '. Revisa cómo está escrita.']);
}

$destino = [
    'city'       => $loc['dane'],
    'state'      => $state,
    'country'    => 'CO',
    'postalCode' => $loc['dane'],
];
$paquete = c24_envia_paquete($catalog, $items, $subtotal);

try {
    $rates = c24_envia_cotizar($destino, $paquete);
} catch (Throwable $e) {
    c24_log('cotizar-envio: ' . $e->getMessage());
    c24_json(500, ['error' => 'cotizacion', 'mensaje' => 'No pudimos cotizar el envío en este momento. Intenta de nuevo en unos minutos.']);
}
if (!$rates) {
    c24_json(200, ['disponible' => true, 'ciudad' => $loc['nombre'], 'opciones' => [], 'mensaje' => 'Por ahora no hay transportadoras disponibles para esa ciudad. Escríbenos y te ayudamos con tu pedido.']);
}

// Hasta 4 opciones: las más económicas, y siempre la más rápida.
$fastest = null;
foreach ($rates as $r) {
    if ($r['dias_num'] > 0 && ($fastest === null || $r['dias_num'] < $fastest['dias_num'] || ($r['dias_num'] === $fastest['dias_num'] && $r['price'] < $fastest['price']))) {
        $fastest = $r;
    }
}
$chosen = array_slice($rates, 0, 4);
if ($fastest && !in_array($fastest, $chosen, true)) {
    $chosen[3] = $fastest;
}

$hash = c24_envio_items_hash($items);
$exp = time() + 3 * 3600;
$nice = static function (string $s): string {
    $map = ['interrapidisimo' => 'Interrapidísimo', 'servientrega' => 'Servientrega', 'coordinadora' => 'Coordinadora', 'tcc' => 'TCC',
            'deprisa' => 'Deprisa', 'envia' => 'Envía', 'fedex' => 'FedEx', 'dhl' => 'DHL', '99minutos' => '99 minutos', 'mensajerosurbanos' => 'Mensajeros Urbanos'];
    $k = strtolower(preg_replace('/[^a-z0-9]/i', '', $s));
    return $map[$k] ?? ucfirst($s);
};

$out = [];
foreach ($chosen as $i => $r) {
    $tags = [];
    if ($i === 0) $tags[] = 'Más económico';
    if ($fastest && $r === $fastest) $tags[] = 'Más rápido';
    $out[] = [
        'id'             => c24_envio_firmar([
            'c' => $r['carrier'], 's' => $r['service'], 'p' => $r['price'], 'd' => $loc['dane'], 'st' => $state,
            'h' => $hash, 'exp' => $exp, 'ct' => $nice($r['carrier']), 'sv' => $r['service_txt'], 'dt' => $r['dias'],
        ]),
        'transportadora' => $nice($r['carrier']),
        'servicio'       => $r['service_txt'],
        'precio'         => $r['price'],
        'dias'           => $r['dias'],
        'etiqueta'       => implode(' · ', $tags),
    ];
}

c24_json(200, ['disponible' => true, 'ciudad' => $loc['nombre'], 'opciones' => $out]);
