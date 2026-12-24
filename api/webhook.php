<?php
/**
 * POST /api/webhook.php
 * Notificaciones de Mercado Pago. Verifica la firma, consulta el pago en la API
 * (fuente de verdad), actualiza el pedido y avisa por correo cuando se aprueba.
 */

declare(strict_types=1);
require __DIR__ . '/_lib.php';

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];

// PHP convierte el parámetro "data.id" de la URL en "data_id".
$type = (string) ($_GET['type'] ?? $_GET['topic'] ?? $body['type'] ?? $body['topic'] ?? '');
$dataId = (string) ($_GET['data_id'] ?? $_GET['id'] ?? ($body['data']['id'] ?? ''));

if ($type !== 'payment' || $dataId === '') {
    c24_json(200, ['ok' => true, 'ignorado' => true]);
}
if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $dataId)) {
    c24_json(400, ['error' => 'id inválido']);
}
if (!c24_mp_signature_ok($dataId)) {
    c24_log('webhook: firma inválida para pago ' . $dataId);
    c24_json(401, ['error' => 'firma inválida']);
}

try {
    $payment = c24_mp_request('GET', '/v1/payments/' . rawurlencode($dataId));
} catch (Throwable $e) {
    c24_log('webhook ' . $dataId . ': ' . $e->getMessage());
    c24_json(500, ['error' => 'no se pudo consultar el pago']); // Mercado Pago reintentará
}

$ref = (string) ($payment['external_reference'] ?? '');
if (!c24_valid_ref($ref)) {
    c24_log('webhook ' . $dataId . ': referencia desconocida "' . $ref . '"');
    c24_json(200, ['ok' => true]);
}
$order = c24_order_load($ref);
if (!$order) {
    c24_log('webhook ' . $dataId . ': pedido no encontrado ' . $ref);
    c24_json(200, ['ok' => true]);
}

$status = (string) ($payment['status'] ?? 'unknown');
$amount = (float) ($payment['transaction_amount'] ?? 0);
$currency = (string) ($payment['currency_id'] ?? '');
$map = [
    'approved'     => 'pagado',
    'authorized'   => 'pago_autorizado',
    'pending'      => 'pago_pendiente',
    'in_process'   => 'pago_en_revision',
    'in_mediation' => 'en_mediacion',
    'rejected'     => 'pago_rechazado',
    'cancelled'    => 'pago_cancelado',
    'refunded'     => 'reembolsado',
    'charged_back' => 'contracargo',
];
$newState = $map[$status] ?? ('mp_' . $status);

// Protección: el monto y la moneda deben coincidir con el pedido guardado.
if ($status === 'approved' && ($currency !== 'COP' || (int) round($amount) < (int) $order['total'])) {
    $newState = 'revisar_monto';
    c24_log('webhook ' . $ref . ': monto ' . $amount . ' ' . $currency . ' no coincide con total ' . $order['total']);
}

$wasPaid = $order['estado'] === 'pagado';
$order['pagos'][(string) $payment['id']] = [
    'estado'         => $status,
    'detalle'        => $payment['status_detail'] ?? null,
    'medio'          => $payment['payment_method_id'] ?? null,
    'tipo'           => $payment['payment_type_id'] ?? null,
    'monto'          => $amount,
    'actualizado'    => date('c'),
];
// Un pago aprobado no se pisa con notificaciones de otros intentos rechazados.
if (!($wasPaid && in_array($newState, ['pago_rechazado', 'pago_cancelado', 'pago_pendiente', 'pago_en_revision'], true))) {
    if ($order['estado'] !== $newState) {
        $order['estado'] = $newState;
        $order['historial'][] = ['fecha' => date('c'), 'estado' => $newState, 'pago' => (string) $payment['id']];
    }
}
c24_order_save($order);

/* ---------- Correos al aprobarse por primera vez ---------- */
if (!$wasPaid && $order['estado'] === 'pagado' && empty($order['correo_enviado'])) {
    $cfg = c24_config();
    $cl = $order['cliente'];
    $summary = c24_order_summary($order);

    $toShop = "Nuevo pedido pagado: {$ref}\n\n"
        . $summary . "\n\n"
        . "Cliente: {$cl['nombre']}\n"
        . "Correo: {$cl['email']}\n"
        . "Teléfono: {$cl['telefono']}\n"
        . ($cl['documento'] !== '' ? "Documento: {$cl['documento']}\n" : '')
        . "Dirección: {$cl['direccion']}, {$cl['ciudad']}" . ($cl['departamento'] !== '' ? ", {$cl['departamento']}" : '') . "\n"
        . ($cl['notas'] !== '' ? "Notas: {$cl['notas']}\n" : '')
        . "\nPago Mercado Pago #{$payment['id']} ({$payment['payment_method_id']}).\n";
    c24_mail($cfg['email_pedidos'], 'Nuevo pedido pagado ' . $ref, $toShop, $cl['email']);

    $toCustomer = "Hola {$cl['nombre']},\n\n"
        . "¡Gracias por tu compra en Café 24! Recibimos tu pago del pedido {$ref}.\n\n"
        . $summary . "\n\n"
        . "Molemos tu café justo antes de enviarlo a: {$cl['direccion']}, {$cl['ciudad']}.\n"
        . ($order['envio_por_confirmar'] ? "Te contactaremos para confirmar el costo y la fecha de envío.\n" : '')
        . "\nSi tienes preguntas, responde este correo.\n\n"
        . "Café 24 · El Sabor del Tiempo\n" . rtrim($cfg['sitio'], '/') . "\n";
    c24_mail($cl['email'], 'Recibimos tu pedido ' . $ref . ' · Café 24', $toCustomer, $cfg['email_pedidos']);

    $order['correo_enviado'] = date('c');
    c24_order_save($order);
}

c24_json(200, ['ok' => true]);
