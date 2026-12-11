<?php

/**
 * Remitos y Comprobantes — Intellihelp
 *
 * Integración con los web services de ARCA:
 *  - Validación y resguardo cifrado del certificado y la clave privada.
 *  - WSAA: firma del pedido de acceso (CMS/PKCS#7) y ticket por servicio.
 *  - WSFEv1: estado, puntos de venta, último autorizado, FECAESolicitar (CAE) y
 *    FECompConsultar (recuperar una emisión cuya respuesta se perdió).
 *  - WSFECRED: obligación de recibir Factura de Crédito Electrónica MiPyME.
 *  - WSCDC: constatación del C.A.I. de los talonarios de remitos.
 *
 * La clave privada nunca sale del servidor: se recibe una sola vez por HTTPS,
 * se valida contra el certificado y se guarda cifrada. Las firmas se generan acá.
 *
 * @author    Brian Gabriel Sierra <bsierra@intellihelp.tech>
 * @copyright 2026 Intellihelp
 */

declare(strict_types=1);

const ARCA_ENVIRONMENTS = ['homologacion', 'produccion'];

const ARCA_ENVIRONMENT_NAMES = ['homologacion' => 'homologación', 'produccion' => 'producción'];

const ARCA_WSAA_URL = [
    'homologacion' => 'https://wsaahomo.afip.gov.ar/ws/services/LoginCms',
    'produccion' => 'https://wsaa.afip.gov.ar/ws/services/LoginCms',
];

const ARCA_WSFE_URL = [
    'homologacion' => 'https://wswhomo.afip.gov.ar/wsfev1/service.asmx',
    'produccion' => 'https://servicios1.afip.gov.ar/wsfev1/service.asmx',
];

const ARCA_WSFE_NS = 'http://ar.gov.afip.dif.FEV1/';

/** Tamaño máximo aceptado para cada archivo PEM. */
const ARCA_PEM_MAX = 16384;

/** Margen con el que se renueva el ticket de acceso antes de su vencimiento. */
const ARCA_TICKET_MARGIN_SECONDS = 300;

/**
 * Tipos de comprobante de WSFEv1 (tabla de comprobantes de ARCA) que emite un Responsable
 * Inscripto que factura sus operaciones: facturas y notas A y B. Sus recibos son de
 * cobranza (RG 1415, art. 10) y no se autorizan en ARCA.
 */
const ARCA_CBTE_TIPOS = [
    'factura' => ['A' => 1, 'B' => 6],
    'nd' => ['A' => 2, 'B' => 7],
    'nc' => ['A' => 3, 'B' => 8],
];

/** Factura de Crédito Electrónica MiPyME (Ley 27.440) y sus notas. */
const ARCA_CBTE_TIPOS_FCE = [
    'factura' => ['A' => 201, 'B' => 206],
    'nd' => ['A' => 202, 'B' => 207],
    'nc' => ['A' => 203, 'B' => 208],
];

/** Error informado por ARCA (falla del servicio o rechazo de la operación). */
final class ArcaException extends RuntimeException
{
}

/** ¿Es un ambiente válido? */
function arca_is_environment(mixed $environment): bool
{
    return is_string($environment) && in_array($environment, ARCA_ENVIRONMENTS, true);
}

/**
 * Tipo de comprobante de WSFEv1 para un documento de la aplicación.
 *
 * @param string $type    factura | recibo | nota
 * @param string $subtype credito | debito (solo notas)
 */
function arca_cbte_tipo(string $type, string $subtype, string $letter, bool $fce = false): ?int
{
    $family = match ($type) {
        'recibo' => '',
        'nota' => $subtype === 'debito' ? 'nd' : 'nc',
        default => 'factura',
    };

    return ($fce ? ARCA_CBTE_TIPOS_FCE : ARCA_CBTE_TIPOS)[$family][strtoupper($letter)] ?? null;
}

/**
 * Valida un par certificado / clave privada y devuelve sus datos.
 *
 * Comprueba que ambos sean PEM válidos, que la clave corresponda al certificado,
 * que el certificado esté vigente y que identifique un CUIT. Si la clave viene
 * protegida con contraseña, se devuelve ya descifrada para guardarla cifrada
 * con la clave de la aplicación.
 *
 * @return array{cuit: string, titular: string, emisor: string, serie: string, huella: string,
 *               valido_desde: string, valido_hasta: string, certificado: string, clave: string}
 */
function arca_inspect(string $certPem, string $keyPem, string $passphrase = ''): array
{
    $certPem = trim($certPem);
    $keyPem = trim($keyPem);
    if ($certPem === '' || $keyPem === '') {
        throw new InvalidArgumentException('Faltan el certificado o la clave privada');
    }
    if (strlen($certPem) > ARCA_PEM_MAX || strlen($keyPem) > ARCA_PEM_MAX) {
        throw new InvalidArgumentException('El certificado o la clave privada superan el tamaño esperado');
    }

    $cert = @openssl_x509_read($certPem);
    if ($cert === false) {
        throw new InvalidArgumentException(
            'El certificado no es un PEM X.509 válido (debe comenzar con -----BEGIN CERTIFICATE-----)'
        );
    }
    $key = @openssl_pkey_get_private($keyPem, $passphrase !== '' ? $passphrase : null);
    if ($key === false) {
        throw new InvalidArgumentException(
            str_contains($keyPem, 'ENCRYPTED')
                ? 'La clave privada está protegida y la contraseña no es correcta'
                : 'La clave privada no es un PEM válido (debe comenzar con -----BEGIN PRIVATE KEY-----)'
        );
    }
    if (!openssl_x509_check_private_key($cert, $key)) {
        throw new InvalidArgumentException('La clave privada no corresponde a este certificado');
    }
    $details = openssl_pkey_get_details($key);
    if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
        throw new InvalidArgumentException('La clave privada debe ser RSA (ARCA no acepta otros tipos)');
    }
    if (($details['bits'] ?? 0) < 2048) {
        throw new InvalidArgumentException('La clave privada debe ser RSA de 2048 bits o más');
    }

    $info = openssl_x509_parse($cert);
    $from = (int) ($info['validFrom_time_t'] ?? 0);
    $to = (int) ($info['validTo_time_t'] ?? 0);
    if ($to <= time()) {
        throw new InvalidArgumentException('El certificado venció el ' . date('d/m/Y', $to));
    }
    if ($from > time() + 300) {
        throw new InvalidArgumentException('El certificado todavía no está vigente: rige desde el ' . date('d/m/Y H:i', $from));
    }

    $cuit = preg_replace('/\D/', '', arca_dn_value($info['subject'] ?? [], 'serialNumber'));
    if (strlen($cuit) !== 11) {
        throw new InvalidArgumentException('El certificado no indica un CUIT (campo serialNumber del titular)');
    }

    if (!openssl_x509_export($cert, $certOut) || !openssl_pkey_export($key, $keyOut)) {
        throw new RuntimeException('No se pudo procesar el certificado: ' . (openssl_error_string() ?: 'error de OpenSSL'));
    }

    return [
        'cuit' => $cuit,
        'titular' => mb_substr(arca_dn_value($info['subject'] ?? [], 'CN'), 0, 160),
        'emisor' => mb_substr(arca_dn_value($info['issuer'] ?? [], 'CN'), 0, 160),
        'serie' => mb_substr((string) ($info['serialNumberHex'] ?? $info['serialNumber'] ?? ''), 0, 64),
        'huella' => (string) openssl_x509_fingerprint($cert, 'sha256'),
        'valido_desde' => date('Y-m-d H:i:s', $from),
        'valido_hasta' => date('Y-m-d H:i:s', $to),
        'certificado' => $certOut,
        'clave' => $keyOut,
    ];
}

/** Valor de un atributo de un nombre distinguido (puede venir repetido). */
function arca_dn_value(array $dn, string $field): string
{
    $value = $dn[$field] ?? '';

    return is_array($value) ? implode(', ', $value) : (string) $value;
}

/**
 * Guarda (o reemplaza) las credenciales de un ambiente, cifradas.
 *
 * @param array<string, string> $data Resultado de arca_inspect().
 */
function arca_save_credentials(PDO $pdo, array $config, string $environment, array $data, ?string $by): void
{
    $pdo->prepare(
        'INSERT INTO arca_credenciales
            (ambiente, cuit, titular, emisor, serie, huella, valido_desde, valido_hasta,
             certificado, clave, cargado, cargado_por)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
         ON DUPLICATE KEY UPDATE
            cuit = VALUES(cuit), titular = VALUES(titular), emisor = VALUES(emisor),
            serie = VALUES(serie), huella = VALUES(huella), valido_desde = VALUES(valido_desde),
            valido_hasta = VALUES(valido_hasta), certificado = VALUES(certificado),
            clave = VALUES(clave), cargado = VALUES(cargado), cargado_por = VALUES(cargado_por)'
    )->execute([
        $environment,
        $data['cuit'],
        $data['titular'],
        $data['emisor'],
        $data['serie'],
        $data['huella'],
        $data['valido_desde'],
        $data['valido_hasta'],
        crypto_encrypt($data['certificado'], $config, 'arca:' . $environment . ':certificado'),
        crypto_encrypt($data['clave'], $config, 'arca:' . $environment . ':clave'),
        $by,
    ]);
    // Un certificado nuevo invalida los tickets obtenidos con el anterior.
    $pdo->prepare('DELETE FROM arca_tickets WHERE ambiente = ?')->execute([$environment]);
}

/** Elimina las credenciales (y los tickets) de un ambiente. Devuelve si había algo cargado. */
function arca_delete_credentials(PDO $pdo, string $environment): bool
{
    $st = $pdo->prepare('DELETE FROM arca_credenciales WHERE ambiente = ?');
    $st->execute([$environment]);
    $pdo->prepare('DELETE FROM arca_tickets WHERE ambiente = ?')->execute([$environment]);

    return $st->rowCount() > 0;
}

/**
 * Datos públicos de las credenciales de un ambiente (nunca el certificado ni la clave).
 *
 * @return array<string, mixed>|null
 */
function arca_credentials_status(PDO $pdo, string $environment): ?array
{
    $st = $pdo->prepare(
        'SELECT cuit, titular, emisor, serie, huella, valido_desde, valido_hasta, cargado, cargado_por
           FROM arca_credenciales WHERE ambiente = ?'
    );
    $st->execute([$environment]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $days = (int) floor((strtotime((string) $row['valido_hasta']) - time()) / 86400);

    return [
        'cuit' => $row['cuit'],
        'titular' => $row['titular'],
        'emisor' => $row['emisor'],
        'serie' => $row['serie'],
        'huella' => $row['huella'],
        'valido_desde' => $row['valido_desde'],
        'valido_hasta' => $row['valido_hasta'],
        'dias_para_vencer' => $days,
        'vencido' => $days < 0,
        'cargado' => $row['cargado'],
        'cargado_por' => $row['cargado_por'],
    ];
}

/**
 * Credenciales descifradas, listas para firmar.
 *
 * @return array{cuit: string, certificado: string, clave: string}|null
 */
function arca_load_credentials(PDO $pdo, array $config, string $environment): ?array
{
    $st = $pdo->prepare('SELECT cuit, certificado, clave FROM arca_credenciales WHERE ambiente = ?');
    $st->execute([$environment]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }

    return [
        'cuit' => (string) $row['cuit'],
        'certificado' => crypto_decrypt((string) $row['certificado'], $config, 'arca:' . $environment . ':certificado'),
        'clave' => crypto_decrypt((string) $row['clave'], $config, 'arca:' . $environment . ':clave'),
    ];
}

/**
 * Ticket de acceso (token y firma) para un servicio, reutilizando el vigente.
 *
 * ARCA otorga un ticket por certificado y servicio con validez de hasta 12 horas
 * y rechaza pedir otro mientras el anterior siga vigente, por eso se guarda.
 *
 * @return array{token: string, sign: string, cuit: string, expira: string}
 */
function arca_ticket(PDO $pdo, array $config, string $environment, string $service = 'wsfe'): array
{
    $credentials = arca_load_credentials($pdo, $config, $environment);
    if ($credentials === null) {
        throw new ArcaException(
            'No hay un certificado de ARCA cargado para ' . ARCA_ENVIRONMENT_NAMES[$environment]
        );
    }

    $represented = arca_represented_cuit($pdo, $credentials['cuit']);
    $cached = arca_cached_ticket($pdo, $config, $environment, $service, $credentials['cuit']);
    if ($cached !== null) {
        return $cached + ['cuit_representado' => $represented];
    }

    // Un solo pedido de ticket a la vez: ARCA rechaza un segundo LoginCms mientras el
    // primero sigue vigente (alreadyAuthenticated).
    $lock = 'remitos_wsaa_' . $environment . '_' . $service;
    api_lock($pdo, $lock, 30);
    try {
        $cached = arca_cached_ticket($pdo, $config, $environment, $service, $credentials['cuit']);

        return ($cached ?? arca_request_ticket($pdo, $config, $environment, $service, $credentials))
            + ['cuit_representado' => $represented];
    } finally {
        api_unlock($pdo, $lock);
    }
}

/**
 * CUIT representado: el del emisor configurado en los ajustes. El certificado puede ser
 * del propio emisor o de un representante (persona) a quien la empresa le delegó el
 * servicio desde el Administrador de Relaciones de ARCA; en los dos casos la emisión se
 * invoca en nombre del emisor (Auth.Cuit de WSFEv1). La constatación (WSCDC) y la consulta
 * de obligados a recibir Factura de Crédito no son en nombre de nadie: usan la CUIT del
 * certificado. Si no hay un
 * emisor configurado, se usa el CUIT del certificado.
 */
function arca_represented_cuit(PDO $pdo, string $certificateCuit): string
{
    $cuit = preg_replace('/\D/', '', (string) (settings_get($pdo, 'emisor')['cuit'] ?? ''));

    return strlen($cuit) === 11 && api_cuit_valid($cuit) ? $cuit : $certificateCuit;
}

/** Ticket vigente guardado, o null. */
function arca_cached_ticket(PDO $pdo, array $config, string $environment, string $service, string $cuit): ?array
{
    $st = $pdo->prepare(
        'SELECT token, sign, expira FROM arca_tickets
          WHERE ambiente = ? AND servicio = ? AND expira > NOW() + INTERVAL ' . ARCA_TICKET_MARGIN_SECONDS . ' SECOND'
    );
    $st->execute([$environment, $service]);
    $cached = $st->fetch();
    if (!$cached) {
        return null;
    }

    return [
        'token' => crypto_decrypt((string) $cached['token'], $config, 'arca:' . $environment . ':' . $service . ':token'),
        'sign' => crypto_decrypt((string) $cached['sign'], $config, 'arca:' . $environment . ':' . $service . ':sign'),
        'cuit' => $cuit,
        'expira' => (string) $cached['expira'],
    ];
}

/**
 * Pide un ticket nuevo a WSAA y lo guarda cifrado.
 *
 * @param array{cuit: string, certificado: string, clave: string} $credentials
 */
function arca_request_ticket(PDO $pdo, array $config, string $environment, string $service, array $credentials): array
{

    $cms = arca_sign_cms(arca_login_request($service), $credentials['certificado'], $credentials['clave']);
    $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"'
        . ' xmlns:wsaa="http://wsaa.view.sua.dvadac.desein.afip.gov">'
        . '<soapenv:Header/><soapenv:Body><wsaa:loginCms><wsaa:in0>' . $cms . '</wsaa:in0></wsaa:loginCms>'
        . '</soapenv:Body></soapenv:Envelope>';

    try {
        $response = arca_soap(ARCA_WSAA_URL[$environment], $envelope, '');
    } catch (ArcaException $e) {
        if (str_contains($e->getMessage(), 'no tiene autorizado el servicio')) {
            $names = [
                'wsfe' => 'de facturación electrónica (wsfe)',
                'wscdc' => 'de constatación de comprobantes (wscdc)',
                'wsfecred' => 'de Factura de Crédito Electrónica MiPyME (wsfecred)',
            ];
            throw new ArcaException('El certificado no tiene autorizado el servicio ' . ($names[$service] ?? $service)
                . ' en ' . ARCA_ENVIRONMENT_NAMES[$environment] . '. Hay que asociarlo desde el Administrador de'
                . ' Relaciones de ARCA (en homologación, desde WSASS).');
        }
        throw $e;
    }
    $return = $response->getElementsByTagName('loginCmsReturn')->item(0);
    if ($return === null) {
        throw new ArcaException('ARCA no devolvió el ticket de acceso');
    }

    $ticket = arca_xml($return->textContent);
    if ($ticket === null) {
        throw new ArcaException('El ticket de acceso de ARCA no tiene el formato esperado');
    }
    $token = (string) $ticket->getElementsByTagName('token')->item(0)?->textContent;
    $sign = (string) $ticket->getElementsByTagName('sign')->item(0)?->textContent;
    $expiration = strtotime((string) $ticket->getElementsByTagName('expirationTime')->item(0)?->textContent);
    if ($token === '' || $sign === '' || $expiration === false) {
        throw new ArcaException('El ticket de acceso de ARCA está incompleto');
    }
    $expires = date('Y-m-d H:i:s', $expiration);

    $pdo->prepare(
        'INSERT INTO arca_tickets (ambiente, servicio, token, sign, expira) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE token = VALUES(token), sign = VALUES(sign), expira = VALUES(expira)'
    )->execute([
        $environment,
        $service,
        crypto_encrypt($token, $config, 'arca:' . $environment . ':' . $service . ':token'),
        crypto_encrypt($sign, $config, 'arca:' . $environment . ':' . $service . ':sign'),
        $expires,
    ]);

    return ['token' => $token, 'sign' => $sign, 'cuit' => $credentials['cuit'], 'expira' => $expires];
}

/** Servicios de ARCA que usa la aplicación y para qué. */
const ARCA_SERVICIOS = [
    'wsfe' => 'Facturas y notas de crédito y débito (CAE)',
    'wscdc' => 'Constatación del C.A.I. de los talonarios de remitos',
    'wsfecred' => 'Factura de Crédito Electrónica MiPyME',
];

/**
 * Qué servicios tiene autorizados el certificado: pide (o reutiliza) el ticket de cada uno.
 *
 * @return array<string, array{ok: bool, uso: string, detalle: string}>
 */
function arca_services_status(PDO $pdo, array $config, string $environment): array
{
    $out = [];
    foreach (ARCA_SERVICIOS as $service => $use) {
        try {
            arca_ticket($pdo, $config, $environment, $service);
            $out[$service] = ['ok' => true, 'uso' => $use, 'detalle' => ''];
        } catch (ArcaException $e) {
            $out[$service] = ['ok' => false, 'uso' => $use, 'detalle' => $e->getMessage()];
        }
    }

    return $out;
}

/** Pedido de acceso (TRA) para un servicio, válido por unos minutos alrededor de ahora. */
function arca_login_request(string $service): string
{
    $now = time();

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<loginTicketRequest version="1.0"><header>'
        . '<uniqueId>' . $now . '</uniqueId>'
        . '<generationTime>' . date('c', $now - 600) . '</generationTime>'
        . '<expirationTime>' . date('c', $now + 600) . '</expirationTime>'
        . '</header><service>' . htmlspecialchars($service, ENT_XML1) . '</service></loginTicketRequest>';
}

/**
 * Firma el pedido de acceso y devuelve el CMS en base64, como lo espera WSAA.
 *
 * openssl_pkcs7_sign() trabaja con archivos: se usan temporales que contienen
 * solo el pedido y el resultado firmado (la clave privada se pasa en memoria)
 * y se eliminan siempre al terminar.
 */
function arca_sign_cms(string $request, string $certPem, string $keyPem): string
{
    $dir = sys_get_temp_dir();
    $input = tempnam($dir, 'tra');
    $output = tempnam($dir, 'cms');
    if ($input === false || $output === false) {
        throw new RuntimeException('No se pudieron crear los archivos temporales para firmar');
    }

    try {
        @chmod($input, 0600);
        @chmod($output, 0600);
        file_put_contents($input, $request);
        // Firma con el contenido incluido (no separada), que es lo que requiere WSAA.
        if (!openssl_pkcs7_sign($input, $output, $certPem, $keyPem, [], 0)) {
            throw new RuntimeException('No se pudo firmar el pedido de acceso con el certificado cargado');
        }
        $smime = (string) file_get_contents($output);
    } finally {
        @unlink($input);
        @unlink($output);
    }

    // El resultado es un mensaje S/MIME: cabeceras, línea en blanco y el CMS en base64.
    $parts = preg_split('/\r?\n\r?\n/', $smime, 2);

    return preg_replace('/\s+/', '', $parts[1] ?? '');
}

/** Envía un mensaje SOAP y devuelve la respuesta. Las fallas SOAP se convierten en ArcaException. */
function arca_soap(string $url, string $envelope, string $action): DOMDocument
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $envelope,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Content-Type: text/xml; charset=utf-8',
            'SOAPAction: "' . $action . '"',
        ],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $body === '') {
        error_log('[remitos] ARCA sin respuesta (' . $url . '): ' . $error);
        throw new ArcaException('No se pudo conectar con ARCA. Volvé a intentar en unos minutos.');
    }

    $doc = arca_xml((string) $body);
    if ($doc === null) {
        error_log('[remitos] ARCA respondió HTTP ' . $status . ' con contenido no XML');
        throw new ArcaException('ARCA devolvió una respuesta inesperada (HTTP ' . $status . ')');
    }

    $fault = $doc->getElementsByTagName('faultstring')->item(0);
    if ($fault !== null) {
        $code = (string) $doc->getElementsByTagName('faultcode')->item(0)?->textContent;
        error_log('[remitos] Falla SOAP de ARCA: ' . $code . ' ' . trim($fault->textContent));
        throw new ArcaException(arca_fault_message($code, trim($fault->textContent)));
    }

    return $doc;
}

/**
 * Interpreta XML recibido de ARCA sin acceso a red ni definiciones de tipo de
 * documento (evita XXE y la resolución de entidades externas).
 */
function arca_xml(string $xml): ?DOMDocument
{
    if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
        return null;
    }
    $doc = new DOMDocument();

    return @$doc->loadXML($xml, LIBXML_NONET) ? $doc : null;
}

/** Traduce las fallas más frecuentes de WSAA a un mensaje accionable. */
function arca_fault_message(string $code, string $message): string
{
    $known = [
        'alreadyAuthenticated' => 'ARCA ya otorgó un ticket vigente a este certificado. Se podrá pedir uno nuevo '
            . 'cuando venza (hasta 12 horas).',
        'cms.cert.untrusted' => 'ARCA no reconoce el certificado en este ambiente: verificá que sea el emitido '
            . 'para homologación o para producción, según corresponda.',
        'cms.cert.expired' => 'ARCA informa que el certificado está vencido.',
        'notAuthorized' => 'El certificado no tiene autorizado el servicio pedido. '
            . 'Hay que asociarlo desde el Administrador de Relaciones de ARCA.',
        'generationTime' => 'ARCA rechazó el pedido por la hora del servidor. Volvé a intentar en unos minutos.',
    ];
    foreach ($known as $needle => $text) {
        if (str_contains($code, $needle) || str_contains($message, $needle)) {
            return $text;
        }
    }

    // El motivo que informa ARCA (p. ej. «[common_003] La CUIT … no se encuentra habilitado»),
    // sin marcas ni saltos de línea, para que quien lo lea sepa qué corregir.
    $reason = mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($message))), 0, 300);

    return 'ARCA rechazó el pedido' . ($reason !== '' ? ': ' . $reason
        : ($code !== '' ? ' (' . preg_replace('/[^\w.:-]/', '', $code) . ')' : '')) . '.';
}

/** Ejecuta una operación de WSFEv1. */
function arca_wsfe(string $environment, string $operation, string $innerXml): DOMDocument
{
    $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ar="' . ARCA_WSFE_NS . '">'
        . '<soap:Body><ar:' . $operation . '>' . $innerXml . '</ar:' . $operation . '></soap:Body></soap:Envelope>';

    return arca_soap(ARCA_WSFE_URL[$environment], $envelope, ARCA_WSFE_NS . $operation);
}

/** Primer valor de un elemento de WSFEv1 en la respuesta. */
function arca_wsfe_value(DOMDocument $doc, string $name): string
{
    return trim((string) $doc->getElementsByTagNameNS(ARCA_WSFE_NS, $name)->item(0)?->textContent);
}

/** Lanza una excepción si la respuesta de WSFEv1 trae errores. */
function arca_wsfe_assert(DOMDocument $doc): void
{
    $errors = $doc->getElementsByTagNameNS(ARCA_WSFE_NS, 'Err');
    if ($errors->length === 0) {
        return;
    }
    $messages = [];
    foreach ($errors as $error) {
        $code = trim((string) $error->getElementsByTagNameNS(ARCA_WSFE_NS, 'Code')->item(0)?->textContent);
        $msg = trim((string) $error->getElementsByTagNameNS(ARCA_WSFE_NS, 'Msg')->item(0)?->textContent);
        if ($code === '600' && str_contains($msg, 'lista de relaciones')) {
            throw new ArcaException('ARCA no encuentra la relación entre el certificado y el CUIT del emisor: el titular'
                . ' del certificado tiene que tener delegado el servicio de facturación electrónica de la empresa'
                . ' (Administrador de Relaciones de ARCA). Detalle: ' . $msg);
        }
        $messages[] = ($code !== '' ? '[' . $code . '] ' : '') . $msg;
    }
    throw new ArcaException('ARCA: ' . implode(' · ', $messages));
}

/**
 * Estado de los servidores de WSFEv1 (no requiere autenticación).
 *
 * @return array{app: string, db: string, auth: string}
 */
function arca_fe_dummy(string $environment): array
{
    $doc = arca_wsfe($environment, 'FEDummy', '');

    return [
        'app' => arca_wsfe_value($doc, 'AppServer'),
        'db' => arca_wsfe_value($doc, 'DbServer'),
        'auth' => arca_wsfe_value($doc, 'AuthServer'),
    ];
}

/** Bloque de autenticación de WSFEv1 (Auth.Cuit es el CUIT representado: el emisor). */
function arca_wsfe_auth(array $ticket): string
{
    $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    return '<ar:Auth><ar:Token>' . $x($ticket['token']) . '</ar:Token>'
        . '<ar:Sign>' . $x($ticket['sign']) . '</ar:Sign>'
        . '<ar:Cuit>' . $x($ticket['cuit_representado'] ?? $ticket['cuit']) . '</ar:Cuit></ar:Auth>';
}

/** Último número autorizado por ARCA para un punto de venta y tipo de comprobante. */
function arca_last_authorized(PDO $pdo, array $config, string $environment, int $pointOfSale, int $cbteTipo): int
{
    $ticket = arca_ticket($pdo, $config, $environment);
    $doc = arca_wsfe(
        $environment,
        'FECompUltimoAutorizado',
        arca_wsfe_auth($ticket) . '<ar:PtoVta>' . $pointOfSale . '</ar:PtoVta><ar:CbteTipo>' . $cbteTipo . '</ar:CbteTipo>'
    );
    arca_wsfe_assert($doc);

    return (int) arca_wsfe_value($doc, 'CbteNro');
}

/**
 * Puntos de venta habilitados en ARCA para web services (FEParamGetPtosVenta).
 *
 * @return array<int, array{numero: int, tipo: string, bloqueado: bool, baja: string}>
 */
function arca_points_of_sale(PDO $pdo, array $config, string $environment): array
{
    $doc = arca_wsfe($environment, 'FEParamGetPtosVenta', arca_wsfe_auth(arca_ticket($pdo, $config, $environment)));
    $out = [];
    foreach ($doc->getElementsByTagNameNS(ARCA_WSFE_NS, 'PtoVenta') as $node) {
        $get = static fn (string $n): string => trim((string) $node->getElementsByTagNameNS(ARCA_WSFE_NS, $n)->item(0)?->textContent);
        $baja = $get('FchBaja');
        $out[] = [
            'numero' => (int) $get('Nro'),
            'tipo' => $get('EmisionTipo'),
            'bloqueado' => $get('Bloqueado') === 'S',
            'baja' => $baja === 'NULL' ? '' : $baja,
        ];
    }
    if (!$out) {
        // Sin puntos de venta ARCA responde el error 602; cualquier otro error se informa.
        $codes = [];
        foreach ($doc->getElementsByTagNameNS(ARCA_WSFE_NS, 'Err') as $err) {
            $codes[] = trim((string) $err->getElementsByTagNameNS(ARCA_WSFE_NS, 'Code')->item(0)?->textContent);
        }
        if (array_diff($codes, ['602'])) {
            arca_wsfe_assert($doc);
        }
    }

    return $out;
}

/** Importe con dos decimales y punto, como lo espera WSFEv1 (a partir de centavos). */
function arca_amount(int $cents): string
{
    return number_format($cents / 100, 2, '.', '');
}

/**
 * Detalle de un comprobante para FECAESolicitar, a partir de datos ya validados. El
 * orden de los elementos sigue el esquema de WSFEv1.
 *
 * @param array{concepto: int, doc_tipo: int, doc_nro: string, numero: int, fecha: string, total: int, neto: int,
 *              iva: int, exento: int, no_gravado: int, serv_desde?: string, serv_hasta?: string, vto_pago?: string,
 *              cond_iva_receptor: int, alicuotas: array<int, array{id: int, base: int, importe: int}>,
 *              asociados?: array<int, array{tipo: int, pv: int, nro: int, cuit: string, fecha: string}>} $c
 */
function arca_cae_detail(array $c): string
{
    $x = static fn (string|int $v): string => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $xml = '<ar:FECAEDetRequest>'
        . '<ar:Concepto>' . $c['concepto'] . '</ar:Concepto>'
        . '<ar:DocTipo>' . $c['doc_tipo'] . '</ar:DocTipo>'
        . '<ar:DocNro>' . $x($c['doc_nro']) . '</ar:DocNro>'
        . '<ar:CbteDesde>' . $c['numero'] . '</ar:CbteDesde>'
        . '<ar:CbteHasta>' . $c['numero'] . '</ar:CbteHasta>'
        . '<ar:CbteFch>' . $x($c['fecha']) . '</ar:CbteFch>'
        . '<ar:ImpTotal>' . arca_amount($c['total']) . '</ar:ImpTotal>'
        . '<ar:ImpTotConc>' . arca_amount($c['no_gravado']) . '</ar:ImpTotConc>'
        . '<ar:ImpNeto>' . arca_amount($c['neto']) . '</ar:ImpNeto>'
        . '<ar:ImpOpEx>' . arca_amount($c['exento']) . '</ar:ImpOpEx>'
        . '<ar:ImpTrib>0.00</ar:ImpTrib>'
        . '<ar:ImpIVA>' . arca_amount($c['iva']) . '</ar:ImpIVA>';
    if ($c['concepto'] !== 1) {
        $xml .= '<ar:FchServDesde>' . $x($c['serv_desde'] ?? '') . '</ar:FchServDesde>'
            . '<ar:FchServHasta>' . $x($c['serv_hasta'] ?? '') . '</ar:FchServHasta>';
    }
    // FchVtoPago: obligatoria con servicios y en la Factura de Crédito (validación 10163); en
    // las notas de la Factura de Crédito no se informa.
    if (($c['vto_pago'] ?? '') !== '') {
        $xml .= '<ar:FchVtoPago>' . $x($c['vto_pago'] ?? '') . '</ar:FchVtoPago>';
    }
    $xml .= '<ar:MonId>PES</ar:MonId><ar:MonCotiz>1</ar:MonCotiz>'
        . '<ar:CondicionIVAReceptorId>' . $c['cond_iva_receptor'] . '</ar:CondicionIVAReceptorId>';
    if (!empty($c['asociados'])) {
        $xml .= '<ar:CbtesAsoc>';
        foreach ($c['asociados'] as $a) {
            $xml .= '<ar:CbteAsoc><ar:Tipo>' . $a['tipo'] . '</ar:Tipo><ar:PtoVta>' . $a['pv'] . '</ar:PtoVta>'
                . '<ar:Nro>' . $a['nro'] . '</ar:Nro>'
                . (($a['cuit'] ?? '') !== '' ? '<ar:Cuit>' . $x($a['cuit']) . '</ar:Cuit>' : '')
                . (($a['fecha'] ?? '') !== '' ? '<ar:CbteFch>' . $x($a['fecha']) . '</ar:CbteFch>' : '')
                . '</ar:CbteAsoc>';
        }
        $xml .= '</ar:CbtesAsoc>';
    }
    if (!empty($c['alicuotas'])) {
        $xml .= '<ar:Iva>';
        foreach ($c['alicuotas'] as $a) {
            $xml .= '<ar:AlicIva><ar:Id>' . $a['id'] . '</ar:Id><ar:BaseImp>' . arca_amount($a['base']) . '</ar:BaseImp>'
                . '<ar:Importe>' . arca_amount($a['importe']) . '</ar:Importe></ar:AlicIva>';
        }
        $xml .= '</ar:Iva>';
    }
    // Opcionales de la Factura de Crédito: 2101 CBU, 27 transferencia, 22 anulación (notas).
    if (!empty($c['opcionales'])) {
        $xml .= '<ar:Opcionales>';
        foreach ($c['opcionales'] as $o) {
            $xml .= '<ar:Opcional><ar:Id>' . $x($o['id']) . '</ar:Id><ar:Valor>' . $x($o['valor']) . '</ar:Valor></ar:Opcional>';
        }
        $xml .= '</ar:Opcionales>';
    }

    return $xml . '</ar:FECAEDetRequest>';
}

/** Observaciones o errores de una respuesta de WSFEv1 («[código] mensaje»). */
function arca_wsfe_messages(DOMDocument $doc, string $container, string $item): array
{
    $out = [];
    foreach ($doc->getElementsByTagNameNS(ARCA_WSFE_NS, $container) as $node) {
        foreach ($node->getElementsByTagNameNS(ARCA_WSFE_NS, $item) as $entry) {
            $code = trim((string) $entry->getElementsByTagNameNS(ARCA_WSFE_NS, 'Code')->item(0)?->textContent);
            $msg = trim((string) $entry->getElementsByTagNameNS(ARCA_WSFE_NS, 'Msg')->item(0)?->textContent);
            $out[] = ($code !== '' ? '[' . $code . '] ' : '') . mb_substr($msg, 0, 300);
        }
    }

    return $out;
}

/**
 * Solicita el CAE de un comprobante (FECAESolicitar).
 *
 * @return array{resultado: string, cae: string, vencimiento: string, observaciones: string[], errores: string[]}
 */
function arca_cae_request(PDO $pdo, array $config, string $environment, int $pointOfSale, int $cbteTipo, array $detail): array
{
    $ticket = arca_ticket($pdo, $config, $environment);
    $doc = arca_wsfe(
        $environment,
        'FECAESolicitar',
        arca_wsfe_auth($ticket)
            . '<ar:FeCAEReq><ar:FeCabReq><ar:CantReg>1</ar:CantReg><ar:PtoVta>' . $pointOfSale . '</ar:PtoVta>'
            . '<ar:CbteTipo>' . $cbteTipo . '</ar:CbteTipo></ar:FeCabReq>'
            . '<ar:FeDetReq>' . arca_cae_detail($detail) . '</ar:FeDetReq></ar:FeCAEReq>'
    );

    $resultado = '';
    $det = $doc->getElementsByTagNameNS(ARCA_WSFE_NS, 'FECAEDetResponse')->item(0);
    if ($det !== null) {
        $resultado = trim((string) $det->getElementsByTagNameNS(ARCA_WSFE_NS, 'Resultado')->item(0)?->textContent);
    }

    return [
        'resultado' => $resultado !== '' ? $resultado : arca_wsfe_value($doc, 'Resultado'),
        'cae' => arca_wsfe_value($doc, 'CAE'),
        'vencimiento' => arca_wsfe_value($doc, 'CAEFchVto'),
        'observaciones' => arca_wsfe_messages($doc, 'Observaciones', 'Obs'),
        'errores' => arca_wsfe_messages($doc, 'Errors', 'Err'),
    ];
}

/**
 * Consulta un comprobante ya autorizado (FECompConsultar). Sirve para recuperar el CAE
 * si la respuesta de FECAESolicitar se perdió por un corte de conexión.
 *
 * @return array{cae: string, vencimiento: string, total: string, doc_nro: string, fecha: string}|null
 */
function arca_cae_lookup(PDO $pdo, array $config, string $environment, int $pointOfSale, int $cbteTipo, int $number): ?array
{
    $ticket = arca_ticket($pdo, $config, $environment);
    $doc = arca_wsfe(
        $environment,
        'FECompConsultar',
        arca_wsfe_auth($ticket) . '<ar:FeCompConsReq><ar:CbteTipo>' . $cbteTipo . '</ar:CbteTipo>'
            . '<ar:CbteNro>' . $number . '</ar:CbteNro><ar:PtoVta>' . $pointOfSale . '</ar:PtoVta></ar:FeCompConsReq>'
    );
    $cae = arca_wsfe_value($doc, 'CodAutorizacion');
    if ($cae === '') {
        return null;
    }

    return [
        'cae' => $cae,
        'vencimiento' => arca_wsfe_value($doc, 'FchVto'),
        'total' => arca_wsfe_value($doc, 'ImpTotal'),
        'doc_nro' => arca_wsfe_value($doc, 'DocNro'),
        'fecha' => arca_wsfe_value($doc, 'CbteFch'),
    ];
}

/** Tipos de comprobante que se pueden consultar en ARCA (los que emite la aplicación). */
const ARCA_TIPOS_CONSULTA = [
    1 => 'Factura A', 2 => 'Nota de débito A', 3 => 'Nota de crédito A',
    6 => 'Factura B', 7 => 'Nota de débito B', 8 => 'Nota de crédito B',
    201 => 'Factura de Crédito MiPyME A', 202 => 'Nota de débito MiPyME A', 203 => 'Nota de crédito MiPyME A',
    206 => 'Factura de Crédito MiPyME B', 207 => 'Nota de débito MiPyME B', 208 => 'Nota de crédito MiPyME B',
];

/** Comprobantes que se traen como máximo en una consulta (uno por pedido a ARCA). */
const ARCA_CONSULTA_MAX = 20;

/**
 * Datos de un comprobante según la respuesta de FECompConsultar (ResultGet), o null si
 * ARCA no lo tiene. Se leen solo los hijos directos de ResultGet: los comprobantes
 * asociados repiten nombres como CbteFch o PtoVta.
 *
 * @return array<string, mixed>|null
 */
function arca_comprobante_desde_xml(DOMDocument $doc): ?array
{
    $result = $doc->getElementsByTagNameNS(ARCA_WSFE_NS, 'ResultGet')->item(0);
    if ($result === null) {
        return null;
    }
    $top = [];
    foreach ($result->childNodes as $node) {
        if ($node instanceof DOMElement) {
            $top[$node->localName] = $node;
        }
    }
    $get = static fn (string $name): string => isset($top[$name]) ? trim((string) $top[$name]->textContent) : '';
    $children = static function (string $container, string $item, array $fields) use ($top): array {
        $out = [];
        if (!isset($top[$container])) {
            return $out;
        }
        foreach ($top[$container]->getElementsByTagNameNS(ARCA_WSFE_NS, $item) as $entry) {
            $row = [];
            foreach ($fields as $field) {
                $row[$field] = trim((string) $entry->getElementsByTagNameNS(ARCA_WSFE_NS, $field)->item(0)?->textContent);
            }
            $out[] = $row;
        }

        return $out;
    };
    if ($get('CodAutorizacion') === '') {
        return null;
    }
    $cents = static fn (string $v): int => (int) round((float) $v * 100);

    return [
        'numero' => (int) $get('CbteDesde'),
        'fecha' => $get('CbteFch'),
        'concepto' => (int) $get('Concepto'),
        'doc_tipo' => (int) $get('DocTipo'),
        'doc_nro' => $get('DocNro'),
        'neto' => $cents($get('ImpNeto')),
        'iva' => $cents($get('ImpIVA')),
        'total' => $cents($get('ImpTotal')),
        'moneda' => $get('MonId'),
        'resultado' => $get('Resultado'),
        'tipo_autorizacion' => $get('EmisionTipo'),
        'cae' => $get('CodAutorizacion'),
        'vencimiento' => $get('FchVto'),
        'procesado' => $get('FchProceso'),
        'asociados' => $children('CbtesAsoc', 'CbteAsoc', ['Tipo', 'PtoVta', 'Nro']),
        'alicuotas' => $children('Iva', 'AlicIva', ['Id', 'BaseImp', 'Importe']),
        'opcionales' => $children('Opcionales', 'Opcional', ['Id', 'Valor']),
    ];
}

/**
 * Consulta en ARCA un comprobante emitido (FECompConsultar), con todos sus datos. Es la
 * forma de ver lo emitido en homologación: «Mis Comprobantes» de ARCA solo muestra producción.
 *
 * @return array<string, mixed>|null
 */
function arca_comprobante_consultar(PDO $pdo, array $config, string $environment, int $pointOfSale, int $cbteTipo, int $number): ?array
{
    $doc = arca_wsfe(
        $environment,
        'FECompConsultar',
        arca_wsfe_auth(arca_ticket($pdo, $config, $environment)) . '<ar:FeCompConsReq><ar:CbteTipo>' . $cbteTipo . '</ar:CbteTipo>'
            . '<ar:CbteNro>' . $number . '</ar:CbteNro><ar:PtoVta>' . $pointOfSale . '</ar:PtoVta></ar:FeCompConsReq>'
    );
    $found = arca_comprobante_desde_xml($doc);
    if ($found === null) {
        // 602: no existe el comprobante. Cualquier otro error se informa.
        $codes = [];
        foreach ($doc->getElementsByTagNameNS(ARCA_WSFE_NS, 'Err') as $err) {
            $codes[] = trim((string) $err->getElementsByTagNameNS(ARCA_WSFE_NS, 'Code')->item(0)?->textContent);
        }
        if (array_diff($codes, ['602'])) {
            arca_wsfe_assert($doc);
        }
    }

    return $found;
}

/* ------------------- WSFECRED · Factura de Crédito Electrónica MiPyME ------------------- */

const ARCA_WSFECRED_URL = [
    'homologacion' => 'https://fwshomo.afip.gov.ar/wsfecred/FECredService',
    'produccion' => 'https://serviciosjava.afip.gob.ar/wsfecred/FECredService',
];

const ARCA_WSFECRED_NS = 'http://ar.gob.afip.wsfecred/FECredService/';

/**
 * ¿El receptor está obligado a recibir Factura de Crédito Electrónica MiPyME, y desde qué
 * importe? (consultarMontoObligadoRecepcion). Es «gran empresa» del listado de ARCA.
 * Requiere el servicio «wsfecred» asociado al certificado.
 *
 * @return array{obligado: bool, monto: int}  monto en centavos
 */
function arca_fce_obligado(PDO $pdo, array $config, string $environment, string $cuitReceptor, string $dateIso): array
{
    $ticket = arca_ticket($pdo, $config, $environment, 'wsfecred');
    $x = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:fec="' . ARCA_WSFECRED_NS . '">'
        . '<soap:Body><fec:consultarMontoObligadoRecepcionRequest>'
        . '<authRequest><token>' . $x($ticket['token']) . '</token><sign>' . $x($ticket['sign']) . '</sign>'
        // La consulta del listado de obligados es pública: se hace con la CUIT del certificado,
        // sin requerir que el emisor le haya delegado el servicio (common_003).
        . '<cuitRepresentada>' . $x($ticket['cuit']) . '</cuitRepresentada></authRequest>'
        . '<cuitConsultada>' . $x($cuitReceptor) . '</cuitConsultada><fechaEmision>' . $x($dateIso) . '</fechaEmision>'
        . '</fec:consultarMontoObligadoRecepcionRequest></soap:Body></soap:Envelope>';
    $doc = arca_soap(ARCA_WSFECRED_URL[$environment], $envelope, ARCA_WSFECRED_NS . 'consultarMontoObligadoRecepcion');
    $xpath = new DOMXPath($doc);
    $value = static fn (string $n): string => trim((string) $xpath->query('//*[local-name()="' . $n . '"]')->item(0)?->textContent);
    $errors = [];
    foreach ($xpath->query('//*[local-name()="arrayErrores" or local-name()="arrayErroresFormato"]/*') as $e) {
        $errors[] = trim(preg_replace('/\s+/', ' ', (string) $e->textContent));
    }
    if ($errors) {
        throw new ArcaException('ARCA (Factura de Crédito): ' . implode(' · ', $errors));
    }

    return ['obligado' => $value('obligado') === 'S', 'monto' => (int) round((float) $value('montoDesde') * 100)];
}

/* --------------------- WSCDC · Constatación de comprobantes --------------------- */

const ARCA_WSCDC_URL = [
    'homologacion' => 'https://wswhomo.afip.gov.ar/WSCDC/service.asmx',
    'produccion' => 'https://servicios1.afip.gov.ar/WSCDC/service.asmx',
];

const ARCA_WSCDC_NS = 'http://servicios1.afip.gob.ar/wscdc/';

/**
 * Pedido de ComprobanteConstatar para un comprobante con C.A.I. Los remitos no tienen
 * importe: se informa en cero, como indica el manual de WSCDC (validación 110).
 *
 * Constatar no es una operación en nombre del emisor (cualquiera puede constatar un
 * comprobante): Auth.Cuit es la CUIT del certificado, y el emisor va en CuitEmisor. Con
 * la CUIT del emisor, ARCA exige que le haya delegado el servicio (error 600).
 */
function arca_constatar_request(array $ticket, string $cuitEmisor, int $pointOfSale, int $cbteTipo, int $number, string $dateYmd, string $cai): string
{
    $x = static fn (string|int $v): string => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:wsf="' . ARCA_WSCDC_NS . '">'
        . '<soap:Body><wsf:ComprobanteConstatar>'
        . '<wsf:Auth><wsf:Token>' . $x($ticket['token']) . '</wsf:Token><wsf:Sign>' . $x($ticket['sign']) . '</wsf:Sign>'
        . '<wsf:Cuit>' . $x($ticket['cuit']) . '</wsf:Cuit></wsf:Auth>'
        . '<wsf:CmpReq><wsf:CbteModo>CAI</wsf:CbteModo><wsf:CuitEmisor>' . $x($cuitEmisor) . '</wsf:CuitEmisor>'
        . '<wsf:PtoVta>' . $pointOfSale . '</wsf:PtoVta><wsf:CbteTipo>' . $cbteTipo . '</wsf:CbteTipo>'
        . '<wsf:CbteNro>' . $number . '</wsf:CbteNro><wsf:CbteFch>' . $x($dateYmd) . '</wsf:CbteFch>'
        . '<wsf:ImpTotal>0</wsf:ImpTotal><wsf:CodAutorizacion>' . $x($cai) . '</wsf:CodAutorizacion></wsf:CmpReq>'
        . '</wsf:ComprobanteConstatar></soap:Body></soap:Envelope>';
}

/**
 * Resultado de ComprobanteConstatar. Se busca por nombre local: el servicio no siempre
 * califica los elementos de la respuesta con su espacio de nombres.
 *
 * @return array{resultado: string, observaciones: string[], errores: string[]}
 */
function arca_constatar_result(DOMDocument $doc): array
{
    $xpath = new DOMXPath($doc);
    $value = static fn (string $name): string => trim((string) $xpath->query('//*[local-name()="' . $name . '"]')->item(0)?->textContent);
    $messages = static function (string $container, string $item) use ($xpath): array {
        $out = [];
        foreach ($xpath->query('//*[local-name()="' . $container . '"]/*[local-name()="' . $item . '"]') as $entry) {
            $code = trim((string) $xpath->query('./*[local-name()="Code"]', $entry)->item(0)?->textContent);
            $msg = preg_replace('/\s+/', ' ', trim((string) $xpath->query('./*[local-name()="Msg"]', $entry)->item(0)?->textContent));
            $out[] = ($code !== '' ? '[' . $code . '] ' : '') . mb_substr((string) $msg, 0, 300);
        }

        return $out;
    };

    return [
        'resultado' => $value('Resultado'),
        'observaciones' => $messages('Observaciones', 'Obs'),
        'errores' => $messages('Errors', 'Err'),
    ];
}

/**
 * Constata en ARCA (WSCDC) que un C.A.I. corresponde al CUIT, al punto de venta, al tipo
 * de comprobante, a un número y a una fecha: es la forma de validar un talonario antes
 * de usarlo. ARCA no ofrece un servicio para solicitar el C.A.I., solo para constatarlo.
 *
 * Requiere un certificado con el servicio «wscdc» asociado en ARCA.
 *
 * @return array{resultado: string, observaciones: string[], errores: string[]}
 */
function arca_cai_constatar(PDO $pdo, array $config, string $environment, string $cuitEmisor, int $pointOfSale, int $cbteTipo, int $number, string $dateYmd, string $cai): array
{
    $ticket = arca_ticket($pdo, $config, $environment, 'wscdc');
    $doc = arca_soap(
        ARCA_WSCDC_URL[$environment],
        arca_constatar_request($ticket, $cuitEmisor, $pointOfSale, $cbteTipo, $number, $dateYmd, $cai),
        ARCA_WSCDC_NS . 'ComprobanteConstatar'
    );

    return arca_constatar_result($doc);
}
