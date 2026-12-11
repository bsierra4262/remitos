<?php

/**
 * Remitos y Comprobantes — Intellihelp
 *
 * Credenciales de ARCA (certificado X.509 y clave privada) por ambiente.
 *
 *   GET    arca.php                                       (leer)  Estado de las credenciales.
 *   POST   arca.php {accion: 'cargar', ambiente, certificado, clave, frase?}
 *                                                         (admin) Valida y guarda cifrado.
 *   POST   arca.php {accion: 'probar', ambiente}          (crear) Verifica servidores y acceso.
 *   POST   arca.php {accion: 'consultar', ambiente, tipo, pv?, cantidad?, hasta?}
 *                                                         (leer)  Comprobantes registrados en ARCA
 *                                                         (FECompUltimoAutorizado + FECompConsultar).
 *   POST   arca.php {accion: 'quitar', ambiente}          (admin) Elimina las credenciales.
 *   DELETE arca.php?ambiente=…                            (clave maestra) Ídem, para integraciones.
 *
 * Con sesión de usuario, cargar o quitar el certificado exige haber confirmado la
 * identidad con Google en los últimos 15 minutos (si no, 403 con `reconfirmar_google`
 * y la aplicación ofrece confirmarla). El método DELETE es solo para la clave maestra: la aplicación usa la acción 'quitar'.
 *
 * El certificado puede ser del emisor o de un representante con el servicio delegado en
 * ARCA («Administrador de Relaciones de Clave Fiscal»): los pedidos se hacen siempre en
 * nombre del CUIT del emisor de los ajustes, y la relación la confirma «Probar conexión».
 *
 * Las respuestas nunca incluyen el certificado ni la clave: solo sus datos
 * públicos (titular, CUIT, vigencia y huella SHA-256). La carga exige rol de
 * administrador (o la clave maestra) y una conexión HTTPS.
 *
 * @author    Brian Gabriel Sierra <bsierra@intellihelp.tech>
 * @copyright 2026 Intellihelp
 */

declare(strict_types=1);

$config = require __DIR__ . '/bootstrap.php';
api_headers('GET, POST, DELETE, OPTIONS');
$pdo = api_db($config);

/** Ambiente pedido o error 400. */
function arca_environment_param(mixed $value): string
{
    if (!arca_is_environment($value)) {
        api_error(400, 'Ambiente inválido (homologacion o produccion)');
    }

    return $value;
}

$method = api_method();

if ($method === 'GET') {
    auth_require($pdo, $config, 'leer', 'arca');
    $status = [];
    foreach (ARCA_ENVIRONMENTS as $environment) {
        $status[$environment] = arca_credentials_status($pdo, $environment);
    }
    api_respond(200, ['ok' => true, 'ambientes' => $status]);
}

$body = $method === 'POST' ? api_body() : [];

if ($method === 'POST' && ($body['accion'] ?? '') !== 'quitar') {
    $action = (string) ($body['accion'] ?? '');

    if ($action === 'cargar') {
        api_require_https();
        $auth = auth_require($pdo, $config, 'admin', 'arca');
        auth_confirm_identity($auth);
        $environment = arca_environment_param($body['ambiente'] ?? null);

        try {
            $data = arca_inspect(
                is_string($body['certificado'] ?? null) ? $body['certificado'] : '',
                is_string($body['clave'] ?? null) ? $body['clave'] : '',
                is_string($body['frase'] ?? null) ? $body['frase'] : ''
            );
        } catch (InvalidArgumentException $e) {
            audit_event($pdo, 'Certificado de ARCA rechazado (' . ARCA_ENVIRONMENT_NAMES[$environment] . ')', [
                'categoria' => 'arca', 'nivel' => 'error', 'detalle' => $e->getMessage(), 'estado' => 422,
            ]);
            api_error(422, $e->getMessage());
        }

        // El certificado puede ser del emisor o de un representante con el servicio delegado
        // (Administrador de Relaciones de ARCA): la relación la verifica «Probar conexión».
        $emisorCuit = preg_replace('/\D/', '', (string) (settings_get($pdo, 'emisor')['cuit'] ?? ''));

        arca_save_credentials($pdo, $config, $environment, $data, $auth['nombre']);
        audit_event($pdo, 'Certificado de ARCA cargado (' . ARCA_ENVIRONMENT_NAMES[$environment] . ')', [
            'categoria' => 'arca',
            'detalle' => 'CUIT ' . $data['cuit']
                . ($emisorCuit !== '' && $emisorCuit !== $data['cuit'] ? ' (representante del emisor ' . $emisorCuit . ')' : '')
                . ' · vence ' . date('d/m/Y', (int) strtotime($data['valido_hasta']))
                . ' · huella ' . substr($data['huella'], 0, 16) . '…',
        ]);
        api_respond(201, ['ok' => true, 'ambiente' => $environment, 'credencial' => arca_credentials_status($pdo, $environment)]);
    }

    if ($action === 'probar') {
        $auth = auth_require($pdo, $config, 'crear', 'arca');
        $environment = arca_environment_param($body['ambiente'] ?? null);
        if (arca_credentials_status($pdo, $environment) === null) {
            api_error(409, 'No hay un certificado de ARCA cargado para ' . ARCA_ENVIRONMENT_NAMES[$environment], [
                'sin_credenciales' => true,
            ]);
        }

        try {
            $servers = arca_fe_dummy($environment);
            $ticket = arca_ticket($pdo, $config, $environment);
            $points = arca_points_of_sale($pdo, $config, $environment);
            $services = arca_services_status($pdo, $config, $environment);
        } catch (ArcaException $e) {
            audit_event($pdo, 'Conexión con ARCA fallida (' . ARCA_ENVIRONMENT_NAMES[$environment] . ')', [
                'categoria' => 'arca', 'nivel' => 'error', 'detalle' => $e->getMessage(), 'estado' => 502,
            ]);
            api_error(502, $e->getMessage());
        }

        // El punto de venta configurado tiene que estar habilitado en ARCA para web services.
        $configured = (int) (settings_get($pdo, 'emisor')['ptoVenta'] ?? 0);
        $numbers = [];
        foreach ($points as $p) {
            if (!$p['bloqueado'] && $p['baja'] === '') {
                $numbers[] = $p['numero'];
            }
        }
        $warning = null;
        if (!$numbers) {
            $warning = 'ARCA no informa puntos de venta habilitados para web services en este CUIT: hay que darlo de alta'
                . ' en «Administración de puntos de venta y domicilios» con el sistema «Factura Electrónica - Web Services».';
        } elseif ($configured > 0 && !in_array($configured, $numbers, true)) {
            $warning = 'El punto de venta ' . $configured . ' no está habilitado en ARCA para web services. Habilitados: '
                . implode(', ', $numbers) . '.';
        }
        audit_event($pdo, 'Conexión con ARCA verificada (' . ARCA_ENVIRONMENT_NAMES[$environment] . ')', [
            'categoria' => 'arca',
            'detalle' => 'emisor ' . $ticket['cuit_representado'] . ' · certificado ' . $ticket['cuit']
                . ' · puntos de venta ' . (implode(', ', $numbers) ?: 'ninguno')
                . ' · servicios ' . implode(', ', array_map(static fn ($k, $v) => $k . ($v['ok'] ? ' sí' : ' no'), array_keys($services), $services)),
        ]);
        api_respond(200, [
            'ok' => true,
            'ambiente' => $environment,
            'servidores' => $servers,
            'cuit' => $ticket['cuit_representado'],
            'cuit_certificado' => $ticket['cuit'],
            'puntos_venta' => $points,
            'servicios' => $services,
            'aviso' => $warning,
            'ticket_vence' => $ticket['expira'],
        ]);
    }

    /* Comprobantes registrados en ARCA: el último autorizado y los anteriores, uno por uno. */
    if ($action === 'consultar') {
        auth_require($pdo, $config, 'leer', 'arca');
        $environment = arca_environment_param($body['ambiente'] ?? null);
        $credential = arca_credentials_status($pdo, $environment);
        if ($credential === null || $credential['vencido']) {
            api_error(409, 'No hay un certificado vigente de ARCA para ' . ARCA_ENVIRONMENT_NAMES[$environment], ['sin_credenciales' => true]);
        }
        $cbteTipo = (int) ($body['tipo'] ?? 0);
        if (!isset(ARCA_TIPOS_CONSULTA[$cbteTipo])) {
            api_error(400, 'Tipo de comprobante inválido');
        }
        $pointOfSale = (int) ($body['pv'] ?? 0) ?: (int) (settings_get($pdo, 'emisor')['ptoVenta'] ?? 0);
        if ($pointOfSale < 1 || $pointOfSale > 99998) {
            api_error(400, 'Punto de venta inválido (1 a 99998)');
        }
        $count = max(1, min(ARCA_CONSULTA_MAX, (int) ($body['cantidad'] ?? 10)));
        @set_time_limit(150);

        try {
            $last = arca_last_authorized($pdo, $config, $environment, $pointOfSale, $cbteTipo);
            $to = (int) ($body['hasta'] ?? 0);
            $to = $to >= 1 ? min($to, $last) : $last;
            $from = max(1, $to - $count + 1);
            $found = [];
            for ($n = $to; $n >= $from && $to > 0; $n--) {
                $found[$n] = arca_comprobante_consultar($pdo, $config, $environment, $pointOfSale, $cbteTipo, $n);
            }
        } catch (ArcaException $e) {
            api_error(502, $e->getMessage());
        }

        // Qué comprobante del sistema corresponde a cada número (mismo tipo, punto de venta y ambiente).
        $inSystem = [];
        if ($found) {
            $st = $pdo->prepare(
                'SELECT id, numero_int, cliente, estado, cae FROM comprobantes
                  WHERE cbte_tipo = ? AND pto_vta = ? AND ambiente = ? AND numero_int BETWEEN ? AND ?'
            );
            $st->execute([$cbteTipo, str_pad((string) $pointOfSale, 5, '0', STR_PAD_LEFT), $environment, $from, $to]);
            foreach ($st->fetchAll() as $row) {
                $inSystem[(int) $row['numero_int']] = ['id' => $row['id'], 'cliente' => (string) $row['cliente'], 'estado' => $row['estado'],
                    'cae' => (string) $row['cae']];
            }
        }
        $out = [];
        foreach ($found as $n => $c) {
            $out[] = ['numero' => $n, 'arca' => $c, 'sistema' => $inSystem[$n] ?? null];
        }
        api_respond(200, [
            'ok' => true,
            'ambiente' => $environment,
            'tipo' => $cbteTipo,
            'tipo_nombre' => ARCA_TIPOS_CONSULTA[$cbteTipo],
            'pv' => $pointOfSale,
            'ultimo' => $last,
            'desde' => $from,
            'hasta' => $to,
            'comprobantes' => $out,
        ]);
    }

    api_error(400, 'Acción desconocida');
}

if ($method === 'DELETE' || ($method === 'POST' && ($body['accion'] ?? '') === 'quitar')) {
    $auth = auth_require($pdo, $config, 'admin', 'arca');
    if ($method === 'DELETE' && isset($auth['usuario'])) {
        api_error(405, 'Con sesión de usuario, el certificado se quita con POST {accion: "quitar"} (con la identidad confirmada con Google)');
    }
    auth_confirm_identity($auth);
    $environment = arca_environment_param($method === 'DELETE' ? ($_GET['ambiente'] ?? null) : ($body['ambiente'] ?? null));
    if (!arca_delete_credentials($pdo, $environment)) {
        api_error(404, 'No hay credenciales cargadas para ' . ARCA_ENVIRONMENT_NAMES[$environment]);
    }
    audit_event($pdo, 'Certificado de ARCA eliminado (' . ARCA_ENVIRONMENT_NAMES[$environment] . ')', [
        'categoria' => 'arca',
    ]);
    api_respond(200, ['ok' => true, 'ambiente' => $environment]);
}

api_error(405, 'Método no permitido');
