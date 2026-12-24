<?php
/**
 * Café 24 – utilidades compartidas del backend de pagos (Mercado Pago Checkout Pro).
 *
 * La configuración secreta NO vive en el repositorio. Se lee de un archivo privado
 * fuera de public_html:  /home/<usuario>/domains/cafe24.com.co/cafe24-privado/config.php
 * Ver README.md → "Configurar Mercado Pago".
 */

declare(strict_types=1);
date_default_timezone_set('America/Bogota');


function c24_private_dir(): string
{
    // public_html/api  →  public_html  →  domains/cafe24.com.co
    return dirname(__DIR__, 2) . '/cafe24-privado';
}

function c24_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $file = c24_private_dir() . '/config.php';
    $loaded = is_file($file) ? require $file : [];
    // Datos de despacho (dirección de origen de Envia): archivo privado aparte, opcional.
    $enviaFile = c24_private_dir() . '/envia.php';
    $envia = is_file($enviaFile) ? require $enviaFile : [];
    $config = array_merge([
        'mp_access_token'       => '',
        'mp_webhook_secret'     => '',
        'email_pedidos'         => 'comercial@cafe24.com.co',
        'email_remitente'       => 'comercial@cafe24.com.co',
        'sitio'                 => 'https://cafe24.com.co',
        'permitir_vista_previa' => false,
        'mp_api_base'           => 'https://api.mercadopago.com',
        // Envia.com (cotización de envíos y guías)
        'envia_token'           => '',
        'envia_api_base'        => 'https://api.envia.com',
        'envia_queries_base'    => 'https://queries.envia.com',
        'envia_transportadoras' => [],   // vacío = las que tenga activas la cuenta de Envia
        'envia_crear_guia'      => true, // crear la guía automáticamente al confirmarse el pago
        'envia_origen'          => [],   // dirección de despacho (ver envia.php)
    ], is_array($envia) ? $envia : [], is_array($loaded) ? $loaded : []);
    return $config;
}

function c24_json(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function c24_log(string $message): void
{
    $dir = c24_private_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    @file_put_contents($dir . '/registro.log', '[' . date('c') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/** Catálogo público (data/productos.json). */
function c24_catalog(): array
{
    $raw = @file_get_contents(dirname(__DIR__) . '/data/productos.json');
    $data = $raw ? json_decode($raw, true) : null;
    if (!is_array($data) || !isset($data['productos']) || !is_array($data['productos'])) {
        throw new RuntimeException('Catálogo no disponible');
    }
    return $data;
}

/* ---------------- Validación compartida (pago y cotización) ---------------- */

const C24_DEPARTAMENTOS = [
    'AM' => 'Amazonas', 'AN' => 'Antioquia', 'AR' => 'Arauca', 'AT' => 'Atlántico', 'DC' => 'Bogotá D.C.',
    'BL' => 'Bolívar', 'BY' => 'Boyacá', 'CL' => 'Caldas', 'CA' => 'Caquetá', 'CS' => 'Casanare',
    'CU' => 'Cauca', 'CE' => 'Cesar', 'CH' => 'Chocó', 'CO' => 'Córdoba', 'CN' => 'Cundinamarca',
    'GU' => 'Guainía', 'GA' => 'Guaviare', 'HU' => 'Huila', 'LG' => 'La Guajira', 'MA' => 'Magdalena',
    'ME' => 'Meta', 'NA' => 'Nariño', 'NS' => 'Norte de Santander', 'PU' => 'Putumayo', 'QU' => 'Quindío',
    'RI' => 'Risaralda', 'SA' => 'San Andrés y Providencia', 'SN' => 'Santander', 'SU' => 'Sucre',
    'TO' => 'Tolima', 'VC' => 'Valle del Cauca', 'VA' => 'Vaupés', 'VI' => 'Vichada',
];

function c24_clean($v, int $max): string
{
    $v = trim((string) preg_replace('/\s+/u', ' ', (string) $v));
    return mb_substr($v, 0, $max);
}

/** Valida los ítems del carrito contra el catálogo. Devuelve [items, subtotal] o null si algo no cuadra. */
function c24_validate_cart(array $catalog, $rawItems): ?array
{
    $byId = [];
    foreach ($catalog['productos'] as $p) {
        if (!empty($p['activo'])) {
            $byId[$p['id']] = $p;
        }
    }
    if (!is_array($rawItems) || !$rawItems || count($rawItems) > 30) {
        return null;
    }
    $items = [];
    $subtotal = 0;
    foreach ($rawItems as $ri) {
        $p = $byId[(string) ($ri['producto'] ?? '')] ?? null;
        $qty = (int) ($ri['cantidad'] ?? 0);
        if (!$p || $qty < 1 || $qty > 20) {
            return null;
        }
        $pres = null;
        foreach ($p['presentaciones'] as $opt) {
            if ($opt['nombre'] === ($ri['presentacion'] ?? null)) {
                $pres = $opt;
            }
        }
        $molienda = (string) ($ri['molienda'] ?? '');
        $moliendas = $p['moliendas'] ?? [];
        $moliendaOk = $moliendas ? in_array($molienda, $moliendas, true) : $molienda === '';
        if (!$pres || !$moliendaOk) {
            return null;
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
            'envio'        => $p['envio'] ?? null,
        ];
    }
    return [$items, $subtotal];
}

/* ---------------- Pedidos (archivos JSON privados) ---------------- */

function c24_orders_dir(): string
{
    $dir = c24_private_dir() . '/pedidos';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
        @file_put_contents(c24_private_dir() . '/.htaccess', "Require all denied\n");
    }
    return $dir;
}

function c24_valid_ref(string $ref): bool
{
    return (bool) preg_match('/^C24-\d{6}-[A-F0-9]{6}$/', $ref);
}

function c24_order_path(string $ref): string
{
    if (!c24_valid_ref($ref)) {
        throw new InvalidArgumentException('Referencia inválida');
    }
    return c24_orders_dir() . '/' . $ref . '.json';
}

function c24_order_save(array $order): void
{
    $path = c24_order_path($order['referencia']);
    $tmp = $path . '.tmp';
    file_put_contents($tmp, json_encode($order, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    rename($tmp, $path);
}

function c24_order_load(string $ref): ?array
{
    $path = c24_order_path($ref);
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : null;
}

/* ---------------- Mercado Pago ---------------- */

function c24_mp_request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
{
    $token = c24_config()['mp_access_token'];
    if ($token === '') {
        throw new RuntimeException('Falta el Access Token de Mercado Pago en la configuración privada');
    }
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    if ($idempotencyKey) {
        $headers[] = 'X-Idempotency-Key: ' . $idempotencyKey;
    }
    $ch = curl_init(rtrim(c24_config()['mp_api_base'], '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false) {
        throw new RuntimeException('No se pudo conectar con Mercado Pago: ' . $error);
    }
    $decoded = json_decode((string) $response, true);
    if ($status < 200 || $status >= 300) {
        $msg = 'error';
        if (is_array($decoded)) {
            $parts = [];
            foreach (($decoded['errors'] ?? []) as $err) {
                $parts[] = trim(($err['code'] ?? '') . ' ' . ($err['message'] ?? '') . ' ' . json_encode($err['details'] ?? [], JSON_UNESCAPED_UNICODE));
            }
            $msg = $parts ? implode(' | ', $parts) : (string) ($decoded['message'] ?? $decoded['error'] ?? substr((string) $response, 0, 500));
        }
        throw new RuntimeException('Mercado Pago respondió ' . $status . ': ' . $msg);
    }
    return is_array($decoded) ? $decoded : [];
}

/**
 * Valida la firma x-signature de las notificaciones (webhooks) de Mercado Pago.
 * Plantilla: id:[data.id];request-id:[x-request-id];ts:[ts];  (HMAC-SHA256 con la clave secreta)
 */
function c24_mp_signature_ok(string $dataId): bool
{
    $secret = c24_config()['mp_webhook_secret'];
    if ($secret === '') {
        return true; // sin clave configurada: el pago igual se verifica consultando la API
    }
    $signature = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
    $requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
    $ts = '';
    $v1 = '';
    foreach (explode(',', $signature) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) {
            continue;
        }
        if ($kv[0] === 'ts') {
            $ts = $kv[1];
        } elseif ($kv[0] === 'v1') {
            $v1 = $kv[1];
        }
    }
    if ($ts === '' || $v1 === '') {
        return false;
    }
    $id = ctype_alnum($dataId) ? strtolower($dataId) : $dataId;
    $manifest = '';
    if ($id !== '') {
        $manifest .= 'id:' . $id . ';';
    }
    if ($requestId !== '') {
        $manifest .= 'request-id:' . $requestId . ';';
    }
    $manifest .= 'ts:' . $ts . ';';
    return hash_equals(hash_hmac('sha256', $manifest, $secret), $v1);
}

/* ---------------- Correo ---------------- */

function c24_money(int $value): string
{
    return '$' . number_format($value, 0, ',', '.');
}

function c24_mail(string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    $cfg = c24_config();
    $from = $cfg['email_remitente'];
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: Café 24 <' . $from . '>',
        'Reply-To: ' . ($replyTo ?: $from),
    ];
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    return @mail($to, $encodedSubject, $body, implode("\r\n", $headers), '-f' . $from);
}

function c24_order_summary(array $order): string
{
    $lines = [];
    foreach ($order['items'] as $item) {
        $lines[] = sprintf(
            "- %d × %s (%s): %s",
            $item['cantidad'],
            $item['producto'],
            implode(' · ', array_filter([$item['presentacion'], $item['molienda']])),
            c24_money($item['precio'] * $item['cantidad'])
        );
    }
    $lines[] = '';
    $lines[] = 'Subtotal: ' . c24_money($order['subtotal']);
    $det = $order['envio_detalle'] ?? null;
    $lines[] = 'Envío' . ($det ? ' (' . $det['transportadora'] . ($det['servicio'] !== '' ? ' · ' . $det['servicio'] : '') . ')' : '') . ': '
        . ($order['envio_por_confirmar'] ? 'por confirmar' : c24_money($order['envio']));
    $lines[] = 'Total pagado: ' . c24_money($order['total']);
    return implode("\n", $lines);
}
