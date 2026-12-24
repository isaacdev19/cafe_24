<?php
/**
 * Café 24 – integración con Envia.com (cotización de envíos y creación de guías).
 * La clave de Envia vive solo en la configuración privada (config.php), nunca aquí.
 */

declare(strict_types=1);

/** ¿Está configurado Envia? (clave y dirección de despacho completas) */
function c24_envia_activo(): bool
{
    $cfg = c24_config();
    $o = $cfg['envia_origen'];
    return $cfg['envia_token'] !== ''
        && is_array($o)
        && !empty($o['street']) && !empty($o['city']) && !empty($o['state']) && !empty($o['phone']);
}

/** Petición a Envia. Lanza excepción si falla o si la respuesta trae "meta": "error". */
function c24_envia_request(string $method, string $url, ?array $body = null, bool $auth = true, int $timeout = 25): array
{
    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    if ($auth) {
        $headers[] = 'Authorization: Bearer ' . c24_config()['envia_token'];
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('No se pudo conectar con Envia: ' . $err);
    }
    return c24_envia_decode((string) $raw, $status);
}

function c24_envia_decode(string $raw, int $status): array
{
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('Envia respondió ' . $status . ' sin JSON: ' . mb_substr(trim(strip_tags($raw)), 0, 160));
    }
    if (($data['meta'] ?? '') === 'error' || $status >= 400) {
        $e = is_array($data['error'] ?? null) ? $data['error'] : $data;
        $msg = (string) ($e['message'] ?? $e['description'] ?? (is_string($data['error'] ?? null) ? $data['error'] : ''));
        if ($status === 401) {
            $msg = 'clave rechazada (revisa que la clave de Envia sea del mismo ambiente que las direcciones: pruebas o producción) ' . $msg;
        }
        throw new RuntimeException('Envia ' . $status . ' [' . ($e['code'] ?? '?') . '] ' . mb_substr($msg, 0, 240));
    }
    return $data;
}

/* ---------------- Caché sencilla en la carpeta privada ---------------- */

function c24_cache_get(string $key, int $ttl)
{
    $f = c24_private_dir() . '/cache/' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.json';
    if (is_file($f) && filemtime($f) > time() - $ttl) {
        return json_decode((string) file_get_contents($f), true);
    }
    return null;
}

function c24_cache_set(string $key, $value): void
{
    $dir = c24_private_dir() . '/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    @file_put_contents($dir . '/' . preg_replace('/[^a-z0-9_-]/i', '_', $key) . '.json', json_encode($value, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/** Código DANE (8 dígitos) de un municipio a partir del nombre y el departamento. */
function c24_envia_dane(string $state, string $city): array
{
    $key = 'dane_' . $state . '_' . mb_strtolower($city);
    if ($hit = c24_cache_get($key, 30 * 86400)) {
        return $hit;
    }
    $res = c24_envia_request('POST', rtrim(c24_config()['envia_api_base'], '/') . '/locate', [
        'city' => $city, 'state' => $state, 'country' => 'CO',
    ], false, 12);
    $code = (string) ($res['city'] ?? '');
    if (!preg_match('/^\d{8}$/', $code)) {
        throw new RuntimeException('Ciudad no encontrada');
    }
    $out = ['dane' => $code, 'nombre' => (string) ($res['name'] ?? $city)];
    c24_cache_set($key, $out);
    return $out;
}

/** Transportadoras activas en la cuenta para envíos nacionales en Colombia. */
function c24_envia_transportadoras(): array
{
    $cfg = c24_config();
    if (!empty($cfg['envia_transportadoras'])) {
        return array_values($cfg['envia_transportadoras']);
    }
    // La lista depende del ambiente (pruebas o producción) y de la clave: se guarda aparte para cada uno.
    $cacheKey = 'transportadoras_' . substr(hash('sha256', $cfg['envia_queries_base'] . '|' . $cfg['envia_token']), 0, 12);
    if ($hit = c24_cache_get($cacheKey, 86400)) {
        return $hit;
    }
    try {
        $res = c24_envia_request('GET', rtrim($cfg['envia_queries_base'], '/') . '/available-carrier/CO/0/1', null, true, 12);
    } catch (Throwable $e) {
        c24_log('envia transportadoras: ' . $e->getMessage() . ' (se usan las principales de Colombia)');
        return ['servientrega', 'interrapidisimo', 'coordinadora', 'tcc', 'deprisa', 'envia'];
    }
    $names = [];
    foreach (($res['data'] ?? []) as $c) {
        if (!empty($c['name'])) {
            $names[] = (string) $c['name'];
        }
    }
    $names = array_values(array_unique($names));
    if ($names) {
        c24_cache_set($cacheKey, $names);
    }
    return $names;
}

/** Paquete único con el peso y tamaño del pedido (datos de envío de cada producto en el catálogo). */
function c24_envia_paquete(array $catalog, array $items, int $subtotal): array
{
    $cfgEnvio = $catalog['envio'] ?? [];
    $peso = (float) ($cfgEnvio['empaque_kg'] ?? 0.1);
    $volumen = 0.0;
    $maxL = 0.0;
    $maxW = 0.0;
    $porId = [];
    foreach ($catalog['productos'] as $p) {
        $porId[$p['id']] = $p['envio'] ?? null;
    }
    foreach ($items as $it) {
        // Los pedidos guardados no traen los datos de envío: se toman del catálogo.
        $e = $it['envio'] ?? ($porId[$it['producto_id'] ?? ''] ?? null);
        $e = is_array($e) ? $e : [];
        $q = (int) $it['cantidad'];
        $peso += (float) ($e['peso_kg'] ?? 0.3) * $q;
        $l = (float) ($e['largo'] ?? 20);
        $w = (float) ($e['ancho'] ?? 12);
        $h = (float) ($e['alto'] ?? 8);
        $volumen += $l * $w * $h * $q;
        $maxL = max($maxL, $l);
        $maxW = max($maxW, $w);
    }
    $alto = max(5, (int) ceil($volumen / max(1, $maxL * $maxW)));
    return [
        'type'          => 'box',
        'content'       => 'Café',
        'amount'        => 1,
        'weight'        => round(max(0.1, $peso), 2),
        'weightUnit'    => 'KG',
        'lengthUnit'    => 'CM',
        'declaredValue' => $subtotal,
        'dimensions'    => ['length' => (int) ceil($maxL + 2), 'width' => (int) ceil($maxW + 2), 'height' => $alto + 2],
    ];
}

function c24_envia_origen(): array
{
    $o = c24_config()['envia_origen'];
    $dane = (string) ($o['city'] ?? '');
    return [
        'name'                 => (string) ($o['name'] ?? 'Café 24'),
        'company'              => (string) ($o['company'] ?? 'Café 24'),
        'email'                => (string) ($o['email'] ?? c24_config()['email_pedidos']),
        'phone'                => (string) ($o['phone'] ?? ''),
        'street'               => (string) ($o['street'] ?? ''),
        'number'               => (string) ($o['number'] ?? 'S/N'),
        'district'             => (string) ($o['district'] ?? ''),
        'city'                 => $dane,
        'state'                => (string) ($o['state'] ?? ''),
        'country'              => 'CO',
        'postalCode'           => (string) ($o['postalCode'] ?? $dane),
        'reference'            => (string) ($o['reference'] ?? ''),
        'identificationNumber' => (string) ($o['identificationNumber'] ?? ''),
    ];
}

/** Cotiza con cada transportadora en paralelo. Devuelve tarifas en COP, ordenadas por precio. */
function c24_envia_cotizar(array $destino, array $paquete): array
{
    $cfg = c24_config();
    $carriers = c24_envia_transportadoras();
    if (!$carriers) {
        throw new RuntimeException('La cuenta de Envia no tiene transportadoras activas para Colombia');
    }
    $url = rtrim($cfg['envia_api_base'], '/') . '/ship/rate/';
    $mh = curl_multi_init();
    $handles = [];
    foreach ($carriers as $carrier) {
        $body = [
            'origin'      => c24_envia_origen(),
            'destination' => $destino,
            'packages'    => [$paquete],
            'shipment'    => ['type' => 1, 'carrier' => $carrier],
            'settings'    => ['currency' => 'COP'],
        ];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $cfg['envia_token']],
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$carrier] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $st === CURLM_OK);

    $rates = [];
    $seen = [];
    $answered = 0;
    $lastError = '';
    foreach ($handles as $carrier => $ch) {
        $raw = (string) curl_multi_getcontent($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        try {
            $res = c24_envia_decode($raw, $status);
        } catch (Throwable $e) {
            c24_log('envia cotizar ' . $carrier . ': ' . $e->getMessage());
            $lastError = $e->getMessage();
            continue;
        }
        $answered++;
        foreach (($res['data'] ?? []) as $r) {
            $currency = strtoupper((string) ($r['currency'] ?? ''));
            $price = (float) ($r['totalPrice'] ?? 0);
            $service = (string) ($r['service'] ?? '');
            $key = $carrier . '|' . $service;
            if ($currency !== 'COP' || $price <= 0 || $service === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $rates[] = [
                'carrier'     => $carrier,
                'carrier_txt' => (string) ($r['carrierDescription'] ?? $r['carrier'] ?? $carrier),
                'service'     => $service,
                'service_txt' => (string) ($r['serviceDescription'] ?? $service),
                'price'       => (int) ceil($price),
                'dias'        => (string) ($r['deliveryEstimate'] ?? ''),
                'dias_num'    => (int) ($r['deliveryDate']['dateDifference'] ?? 0),
            ];
        }
    }
    curl_multi_close($mh);
    if ($answered === 0) {
        // Ninguna transportadora respondió bien (clave rechazada, Envia caído...): es un error, no "sin cobertura".
        throw new RuntimeException('Ninguna transportadora respondió. Último error: ' . $lastError);
    }
    usort($rates, static fn($a, $b) => $a['price'] <=> $b['price']);
    return $rates;
}

/* ---------------- Opciones firmadas (para que el precio no se pueda alterar) ---------------- */

function c24_envio_items_hash(array $items): string
{
    $parts = [];
    foreach ($items as $it) {
        $parts[] = $it['producto_id'] . '|' . $it['presentacion'] . '|' . $it['cantidad'];
    }
    sort($parts);
    return substr(hash('sha256', implode(';', $parts)), 0, 16);
}

function c24_envio_key(): string
{
    $cfg = c24_config();
    return hash('sha256', 'c24-envio|' . $cfg['envia_token'] . '|' . $cfg['mp_access_token']);
}

function c24_envio_firmar(array $payload): string
{
    $b = rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    return $b . '.' . hash_hmac('sha256', $b, c24_envio_key());
}

function c24_envio_verificar(string $token): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2 || !hash_equals(hash_hmac('sha256', $parts[0], c24_envio_key()), $parts[1])) {
        return null;
    }
    $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
    if (!is_array($data) || (int) ($data['exp'] ?? 0) < time()) {
        return null;
    }
    return $data;
}

/* ---------------- Guía ---------------- */

/** Crea la guía del pedido pagado. Devuelve los datos de la guía. */
function c24_envia_crear_guia(array $order): array
{
    $catalog = c24_catalog();
    $det = $order['envio_detalle'];
    $cl = $order['cliente'];
    $destino = [
        'name'                 => $cl['nombre'],
        'email'                => $cl['email'],
        'phone'                => $cl['telefono'],
        'street'               => $cl['direccion'],
        'number'               => 'S/N',
        'district'             => $cl['barrio'] ?? '',
        'city'                 => $det['dane'],
        'state'                => $det['departamento'],
        'country'              => 'CO',
        'postalCode'           => $det['dane'],
        'reference'            => mb_substr($cl['notas'] ?? '', 0, 100),
        'identificationNumber' => $cl['documento'],
    ];
    $paquete = c24_envia_paquete($catalog, $order['items'], (int) $order['subtotal']);
    $res = c24_envia_request('POST', rtrim(c24_config()['envia_api_base'], '/') . '/ship/generate/', [
        'origin'      => c24_envia_origen(),
        'destination' => $destino,
        'packages'    => [$paquete],
        'shipment'    => ['type' => 1, 'carrier' => $det['carrier'], 'service' => $det['service'], 'orderReference' => $order['referencia']],
        'settings'    => ['printFormat' => 'PDF', 'printSize' => 'STOCK_4X6', 'currency' => 'COP', 'comments' => 'Pedido ' . $order['referencia']],
    ], true, 45);
    $g = $res['data'][0] ?? null;
    if (!is_array($g) || empty($g['trackingNumber'])) {
        throw new RuntimeException('Envia no devolvió número de guía');
    }
    return [
        'numero'    => (string) $g['trackingNumber'],
        'rastreo'   => (string) ($g['trackUrl'] ?? ''),
        'etiqueta'  => (string) ($g['label'] ?? ''),
        'costo'     => $g['totalPrice'] ?? null,
        'moneda'    => $g['currency'] ?? null,
        'saldo'     => $g['currentBalance'] ?? null,
        'envio_id'  => $g['shipmentId'] ?? null,
        'creada'    => date('c'),
    ];
}
