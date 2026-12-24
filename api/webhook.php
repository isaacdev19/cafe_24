<?php
/**
 * POST /api/webhook.php
 * Notificaciones de Mercado Pago (evento "Order"). Verifica la firma, consulta la order en la
 * API (fuente de verdad), actualiza el pedido y avisa por correo cuando el pago se acredita.
 */

declare(strict_types=1);
require __DIR__ . '/_lib.php';
require __DIR__ . '/_envia.php';

$body = json_decode((string) file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];

// PHP convierte el parámetro "data.id" de la URL en "data_id".
$type = (string) ($_GET['type'] ?? $body['type'] ?? '');
$dataId = (string) ($_GET['data_id'] ?? ($body['data']['id'] ?? ''));

c24_log('webhook recibido: type=' . ($type !== '' ? $type : '-') . ' id=' . ($dataId !== '' ? substr($dataId, 0, 64) : '-') . ' action=' . substr((string) ($body['action'] ?? '-'), 0, 40));

if ($type !== 'order' || $dataId === '') {
    c24_json(200, ['ok' => true, 'ignorado' => true]);
}
if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $dataId)) {
    c24_json(400, ['error' => 'id inválido']);
}
if (!c24_mp_signature_ok($dataId)) {
    c24_log('webhook: firma inválida para order ' . $dataId);
    c24_json(401, ['error' => 'firma inválida']);
}

try {
    $mp = c24_mp_request('GET', '/v1/orders/' . rawurlencode($dataId));
} catch (Throwable $e) {
    c24_log('webhook ' . $dataId . ': ' . $e->getMessage());
    c24_json(500, ['error' => 'no se pudo consultar la order']); // Mercado Pago reintentará
}

$ref = (string) ($mp['external_reference'] ?? '');
if (!c24_valid_ref($ref)) {
    c24_log('webhook ' . $dataId . ': referencia desconocida "' . $ref . '"');
    c24_json(200, ['ok' => true]);
}
$order = c24_order_load($ref);
if (!$order) {
    c24_log('webhook ' . $dataId . ': pedido no encontrado ' . $ref);
    c24_json(200, ['ok' => true]);
}
if (!empty($order['mp_order_id']) && $order['mp_order_id'] !== ($mp['id'] ?? null)) {
    c24_log('webhook ' . $ref . ': la order ' . $dataId . ' no corresponde al pedido');
    c24_json(200, ['ok' => true]);
}

$status = (string) ($mp['status'] ?? '');
$detail = (string) ($mp['status_detail'] ?? '');
$paid = (float) ($mp['total_paid_amount'] ?? 0);
$currency = strtoupper((string) ($mp['currency'] ?? ''));

$map = [
    'processed'       => 'pagado',
    'processing'      => 'pago_en_revision',
    'action_required' => 'accion_requerida',
    'failed'          => 'pago_rechazado',
    'canceled'        => 'pago_cancelado',
    'expired'         => 'vencido',
    'refunded'        => 'reembolsado',
    'charged_back'    => 'contracargo',
];
if ($status === 'created') {
    $newState = $detail === 'waiting_payment' ? 'pago_pendiente' : $order['estado'];
} else {
    $newState = $map[$status] ?? ('mp_' . $status);
}

// Protección: lo pagado y la moneda deben coincidir con el pedido guardado.
if ($newState === 'pagado' && (($currency !== '' && $currency !== 'COP') || (int) round($paid) < (int) $order['total'])) {
    $newState = 'revisar_monto';
    c24_log('webhook ' . $ref . ': pagado ' . $paid . ' ' . $currency . ' no coincide con total ' . $order['total']);
}

$payment = $mp['transactions']['payments'][0] ?? [];
$wasPaid = $order['estado'] === 'pagado';
$order['mp_order_id'] = $mp['id'] ?? $dataId;
$order['mp'] = [
    'estado'      => $status,
    'detalle'     => $detail,
    'pagado'      => $paid,
    'pago_id'     => $payment['id'] ?? null,
    'medio'       => $payment['payment_method']['id'] ?? null,
    'tipo'        => $payment['payment_method']['type'] ?? null,
    'actualizado' => date('c'),
];
// Un pedido pagado solo cambia por reembolso, contracargo o revisión.
$allowedAfterPaid = ['reembolsado', 'contracargo', 'revisar_monto'];
if ((!$wasPaid || in_array($newState, $allowedAfterPaid, true)) && $order['estado'] !== $newState) {
    $order['estado'] = $newState;
    $order['historial'][] = ['fecha' => date('c'), 'estado' => $newState, 'mp' => $status . '/' . $detail];
}
c24_order_save($order);

/* ---------- Guía de envío con Envia (una sola vez por pedido) ---------- */
$guiaError = null;
if ($order['estado'] === 'pagado' && !empty($order['envio_detalle']) && empty($order['guia'])
    && c24_envia_activo() && !empty(c24_config()['envia_crear_guia'])) {
    // Candado: si llegan dos notificaciones a la vez, solo una crea la guía (cada guía cuesta).
    $lock = @fopen(c24_orders_dir() . '/' . $ref . '.guia.lock', 'x');
    if ($lock) {
        fclose($lock);
        try {
            $order['guia'] = c24_envia_crear_guia($order);
            $order['historial'][] = ['fecha' => date('c'), 'estado' => 'guia_creada', 'guia' => $order['guia']['numero']];
            c24_log('webhook ' . $ref . ': guía ' . $order['guia']['numero'] . ' creada con ' . $order['envio_detalle']['carrier']);
        } catch (Throwable $e) {
            $guiaError = $e->getMessage();
            $order['guia_error'] = ['fecha' => date('c'), 'mensaje' => mb_substr($guiaError, 0, 300)];
            c24_log('webhook ' . $ref . ': no se pudo crear la guía: ' . $guiaError);
        }
        c24_order_save($order);
    }
}

/* ---------- Correos al acreditarse por primera vez ---------- */
if (!$wasPaid && $order['estado'] === 'pagado' && empty($order['correo_enviado'])) {
    $cfg = c24_config();
    $det = $order['envio_detalle'] ?? null;
    $guia = $order['guia'] ?? null;
    $envioTxt = '';
    if ($det) {
        $envioTxt = "\nEnvío: {$det['transportadora']}" . ($det['servicio'] !== '' ? " · {$det['servicio']}" : '')
            . ($det['tiempo'] !== '' ? " ({$det['tiempo']})" : '') . "\n";
        if ($guia) {
            $envioTxt .= "Guía: {$guia['numero']}\n"
                . ($guia['etiqueta'] !== '' ? "Etiqueta para imprimir: {$guia['etiqueta']}\n" : '')
                . ($guia['rastreo'] !== '' ? "Rastreo: {$guia['rastreo']}\n" : '');
        } elseif ($guiaError !== null || !empty($order['guia_error'])) {
            $envioTxt .= "ATENCIÓN: no se pudo crear la guía automáticamente. Créala en el panel de Envia.\n";
        } else {
            $envioTxt .= "La guía se crea en el panel de Envia.\n";
        }
    }
    $cl = $order['cliente'];
    $summary = c24_order_summary($order);
    $medio = $order['mp']['medio'] ? ' (' . $order['mp']['medio'] . ')' : '';

    $toShop = "Nuevo pedido pagado: {$ref}\n\n"
        . $summary . "\n\n"
        . "Cliente: {$cl['nombre']}\n"
        . "Correo: {$cl['email']}\n"
        . "Teléfono: {$cl['telefono']}\n"
        . ($cl['documento'] !== '' ? "Documento: {$cl['documento']}\n" : '')
        . "Dirección: {$cl['direccion']}" . (($cl['barrio'] ?? '') !== '' ? ", barrio {$cl['barrio']}" : '') . ", {$cl['ciudad']}" . ($cl['departamento'] !== '' ? ", {$cl['departamento']}" : '') . "\n"
        . ($cl['notas'] !== '' ? "Notas: {$cl['notas']}\n" : '')
        . $envioTxt
        . "\nMercado Pago: order {$order['mp_order_id']}{$medio}.\n";
    c24_mail($cfg['email_pedidos'], 'Nuevo pedido pagado ' . $ref, $toShop, $cl['email']);

    $toCustomer = "Hola {$cl['nombre']},\n\n"
        . "¡Gracias por tu compra en Café 24! Recibimos tu pago del pedido {$ref}.\n\n"
        . $summary . "\n\n"
        . "Molemos tu café justo antes de enviarlo a: {$cl['direccion']}, {$cl['ciudad']}.\n"
        . ($order['envio_por_confirmar'] ? "Te contactaremos para confirmar el costo y la fecha de envío.\n" : '')
        . ($det ? "Lo enviaremos con {$det['transportadora']}" . ($det['tiempo'] !== '' ? " (tiempo estimado: {$det['tiempo']})" : '') . ".\n" : '')
        . ($guia ? "Número de guía: {$guia['numero']}\n" . ($guia['rastreo'] !== '' ? "Sigue tu envío aquí: {$guia['rastreo']}\n" : '') : '')
        . "\nSi tienes preguntas, responde este correo.\n\n"
        . "Café 24 · El Sabor del Tiempo\n" . rtrim($cfg['sitio'], '/') . "\n";
    c24_mail($cl['email'], 'Recibimos tu pedido ' . $ref . ' · Café 24', $toCustomer, $cfg['email_pedidos']);

    $order['correo_enviado'] = date('c');
    c24_order_save($order);
}

c24_json(200, ['ok' => true]);
