<?php

/**
 * Remitos y Comprobantes — Intellihelp
 *
 * Pruebas unitarias del servidor que no necesitan base de datos: importes
 * (api/lib/importes.php), CUIT (api/lib/http.php), el detalle que se envía a ARCA
 * (api/lib/arca.php), el ingreso con Google y la sesión.
 *
 *   php test/unitarias/importes.test.php
 *
 * Usa los mismos casos que calculos.test.js (casos-importes.json).
 *
 * @author    Brian Gabriel Sierra <bsierra@intellihelp.tech>
 * @copyright 2026 Intellihelp
 */

declare(strict_types=1);

// Sin estas extensiones el servidor no funciona: mejor un aviso claro que un error fatal.
$faltan = array_filter(['mbstring', 'openssl', 'json', 'curl', 'dom'], static fn (string $e): bool => !extension_loaded($e));
if ($faltan) {
    fwrite(STDERR, 'Faltan extensiones de PHP: ' . implode(', ', $faltan) . ' (ver test/LEEME.md)
');
    exit(2);
}

$api = dirname(__DIR__, 2) . '/app/api/lib';
require $api . '/http.php';
require $api . '/importes.php';
require $api . '/arca.php';
require $api . '/normativa.php';
require $api . '/google.php';
require $api . '/session.php';
require $api . '/users.php';

$fallas = 0;
$total = 0;

function verificar(bool $condicion, string $nombre): void
{
    global $fallas, $total;
    $total++;
    if (!$condicion) {
        $fallas++;
        echo "  ✗ $nombre\n";
    }
}

$casos = json_decode((string) file_get_contents(__DIR__ . '/casos-importes.json'), true, 512, JSON_THROW_ON_ERROR);

foreach ($casos['numeros'] as [$entrada, $esperado]) {
    $n = importe_numero($entrada);
    verificar($esperado === null ? $n === null : abs($n - $esperado) < 1e-9, "número «{$entrada}»");
}

foreach ($casos['totales'] as $caso) {
    $t = importe_totales($caso['doc']);
    verificar(
        ['neto' => $t['neto'], 'iva' => $t['iva'], 'total' => $t['total']] === $caso['centavos'] && $t['errores'] === [],
        'totales: ' . $caso['nombre'] . ' → ' . json_encode([$t['neto'], $t['iva'], $t['total']])
    );
}
verificar(importe_totales(['letra' => 'A', 'items' => [['cantidad' => '1', 'precio' => 'abc']]])['errores'] !== [], 'importe inválido informado');
foreach ($casos['totales'] as $caso) {
    if (isset($caso['alicuotas'])) {
        $detalle = array_map(static fn (array $x): array => [$x['alicuota'], $x['neto'], $x['iva']], importe_totales($caso['doc'])['alicuotas']);
        verificar($detalle === $caso['alicuotas'], 'por alícuota: ' . $caso['nombre'] . ' → ' . json_encode($detalle));
    }
}
foreach ($casos['invalidos'] as $caso) {
    verificar(count(importe_totales($caso['doc'])['errores']) === 1, 'inválido: ' . $caso['nombre']);
}
verificar(importe_alicuota('19') === null && importe_alicuota('10,5') === '10.5', 'alícuotas admitidas');

foreach ($casos['cuit'] as [$cuit, $valido]) {
    verificar(api_cuit_valid($cuit) === $valido, "CUIT «{$cuit}»");
}
verificar(api_date_dmy('31/02/2026') === '' && api_date_dmy('29/02/2028') === '29/02/2028', 'fechas del calendario');
verificar(api_bool('false') === false && api_bool('sí') === true && api_bool('x', true) === true, 'booleanos');

// Detalle de FECAESolicitar: importes con punto y dos decimales, y orden del esquema.
$xml = arca_cae_detail([
    'concepto' => 2, 'doc_tipo' => 80, 'doc_nro' => '20123456786', 'numero' => 15, 'fecha' => '20261104',
    'total' => 298764, 'neto' => 246912, 'iva' => 51852, 'exento' => 0, 'no_gravado' => 0,
    'serv_desde' => '20261101', 'serv_hasta' => '20261130', 'vto_pago' => '20261210', 'cond_iva_receptor' => 1,
    'alicuotas' => [['id' => 5, 'base' => 246912, 'importe' => 51852]],
    'asociados' => [['tipo' => 1, 'pv' => 1, 'nro' => 14, 'cuit' => '30711409757', 'fecha' => '']],
]);
verificar(str_contains($xml, '<ar:ImpTotal>2987.64</ar:ImpTotal>') && str_contains($xml, '<ar:ImpIVA>518.52</ar:ImpIVA>'), 'importes para ARCA');
verificar(strpos($xml, 'FchServDesde') < strpos($xml, 'MonId') && strpos($xml, 'CbtesAsoc') < strpos($xml, '<ar:Iva>'), 'orden del esquema WSFEv1');
verificar(!str_contains($xml, '<ar:CbteFch></ar:CbteFch>'), 'fecha del asociado vacía se omite');

// IVA por renglón: un AlicIva por alícuota, con su base y su importe (los mismos de importe_totales).
$mixto = importe_totales(['letra' => 'A', 'items' => [
    ['cantidad' => '1', 'precio' => '1.000', 'alicuota' => '21'],
    ['cantidad' => '2', 'precio' => '500', 'alicuota' => '10.5'],
]]);
$xmlMixto = arca_cae_detail([
    'concepto' => 1, 'doc_tipo' => 80, 'doc_nro' => '20123456786', 'numero' => 1, 'fecha' => '20261122',
    'total' => $mixto['total'], 'neto' => $mixto['neto'], 'iva' => $mixto['iva'], 'exento' => 0, 'no_gravado' => 0,
    'cond_iva_receptor' => 1,
    'alicuotas' => array_map(static fn (array $a): array => ['id' => IVA_ALICUOTAS[$a['alicuota']], 'base' => $a['neto'], 'importe' => $a['iva']], $mixto['alicuotas']),
]);
verificar(substr_count($xmlMixto, '<ar:AlicIva>') === 2
    && str_contains($xmlMixto, '<ar:AlicIva><ar:Id>5</ar:Id><ar:BaseImp>1000.00</ar:BaseImp><ar:Importe>210.00</ar:Importe></ar:AlicIva>')
    && str_contains($xmlMixto, '<ar:AlicIva><ar:Id>4</ar:Id><ar:BaseImp>1000.00</ar:BaseImp><ar:Importe>105.00</ar:Importe></ar:AlicIva>')
    && str_contains($xmlMixto, '<ar:ImpIVA>315.00</ar:ImpIVA>'), 'un AlicIva por alícuota (IVA por renglón)');
verificar(arca_xml('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>') === null, 'XML con DOCTYPE rechazado');

// WSCDC: pedido de constatación de un remito con C.A.I. (importe en cero) y lectura de la
// respuesta de ejemplo del manual de ARCA (validación 108, fecha fuera del rango del C.A.I.).
$pedido = arca_constatar_request(['token' => 'T', 'sign' => 'S', 'cuit' => '30711409757'], '30711409757', 1, 91, 25, '20261105', '75041234567890');
verificar(str_contains($pedido, '<wsf:CbteModo>CAI</wsf:CbteModo>') && str_contains($pedido, '<wsf:CbteTipo>91</wsf:CbteTipo>')
    && str_contains($pedido, '<wsf:ImpTotal>0</wsf:ImpTotal>') && str_contains($pedido, 'xmlns:wsf="http://servicios1.afip.gob.ar/wscdc/"'), 'pedido WSCDC');
// Constatar no es en nombre del emisor: Auth.Cuit es la CUIT del certificado (sin delegación, error 600).
$pedido = arca_constatar_request(
    ['token' => 'T', 'sign' => 'S', 'cuit' => '20123456786', 'cuit_representado' => '30711409757'],
    '30711409757',
    1,
    91,
    25,
    '20261105',
    '75041234567890'
);
verificar(
    str_contains($pedido, '<wsf:Cuit>20123456786</wsf:Cuit>') && str_contains($pedido, '<wsf:CuitEmisor>30711409757</wsf:CuitEmisor>'),
    'WSCDC: Auth con la CUIT del certificado y el emisor en CuitEmisor'
);
// Una falla SOAP muestra el motivo de ARCA, no solo el código.
$falla = arca_fault_message('ns3: Receiver', '[common_003] La CUIT del usuario representado 30711409757 no se encuentra habilitado');
verificar(str_contains($falla, '[common_003] La CUIT del usuario representado') && !str_contains($falla, '(ns3'), 'falla SOAP con el motivo de ARCA');
verificar(str_contains(arca_fault_message('cms.cert.expired', ''), 'vencido'), 'falla conocida de WSAA traducida');
$respuesta = arca_xml('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
    . '<ComprobanteConstatarResponse xmlns="http://servicios1.afip.gob.ar/wscdc/"><ComprobanteConstatarResult>'
    . '<CmpResp><CbteModo>CAI</CbteModo></CmpResp><Resultado>R</Resultado><Observaciones><Obs><Code>108</Code>'
    . '<Msg>La fecha consignada no se encuentra dentro del rango de fechas habilitadas para el CAI ingresado</Msg></Obs>'
    . '</Observaciones><FchProceso>20130912110834</FchProceso></ComprobanteConstatarResult></ComprobanteConstatarResponse>'
    . '</soap:Body></soap:Envelope>');
$r = arca_constatar_result($respuesta);
verificar($r['resultado'] === 'R' && str_starts_with($r['observaciones'][0] ?? '', '[108] La fecha consignada'), 'respuesta WSCDC rechazada');
$ok = arca_constatar_result(arca_xml('<a><Resultado>A</Resultado></a>'));
verificar($ok['resultado'] === 'A' && $ok['observaciones'] === [] && $ok['errores'] === [], 'respuesta WSCDC aprobada');

// Contenido obligatorio del remito (RG 1415, Anexo V).
$completo = [
    'fecha' => '05/11/2026',
    'cliente' => ['razonSocial' => 'X', 'condIVA' => 'Responsable Inscripto', 'cuit' => '20-12345678-6', 'domicilio' => 'Calle 1'],
    'items' => [['descripcion' => 'Bien', 'cantidad' => '1']],
    'transporte' => ['tipo' => 'propio'],
];
verificar(remito_faltantes($completo) === [], 'remito completo');
verificar(remito_faltantes(array_replace_recursive($completo, ['cliente' => ['condIVA' => 'Consumidor Final', 'cuit' => '', 'domicilio' => '']])) === [], 'consumidor final sin CUIT');
verificar(count(remito_faltantes(array_replace_recursive($completo, ['transporte' => ['tipo' => 'tercero']]))) === 3, 'transportista tercero');
verificar(in_array('la cantidad del ítem 1', remito_faltantes(array_replace($completo, ['items' => [['descripcion' => 'Bien']]])), true), 'cantidad obligatoria');

// Ingreso con Google: validación del token de identidad.
$g = ['client_id' => 'cliente.apps.googleusercontent.com', 'client_secret' => 'x', 'dominio' => 'intellihelp.tech'];
$base = ['iss' => 'https://accounts.google.com', 'aud' => $g['client_id'], 'exp' => 2000, 'iat' => 1000, 'nonce' => 'N1',
    'email' => 'ana@intellihelp.tech', 'email_verified' => true, 'hd' => 'intellihelp.tech'];
verificar(google_claims_problem($base, $g, 'N1', 1500) === null, 'token de Google válido');
verificar(google_claims_problem(['aud' => 'otro'] + $base, $g, 'N1', 1500) !== null, 'token para otra aplicación');
verificar(google_claims_problem($base, $g, 'N2', 1500) !== null, 'nonce distinto');
verificar(google_claims_problem($base, $g, 'N1', 3000) !== null, 'token vencido');
verificar(google_claims_problem(['email_verified' => false] + $base, $g, 'N1', 1500) !== null, 'correo sin verificar');
verificar(google_claims_problem(['hd' => 'gmail.com', 'email' => 'ana@gmail.com'] + $base, $g, 'N1', 1500) !== null, 'otro dominio');
verificar(google_claims_problem(['iss' => 'https://malicioso.example'] + $base, $g, 'N1', 1500) !== null, 'otro emisor');
$jwt = 'e30.' . rtrim(strtr(base64_encode(json_encode($base)), '+/', '-_'), '=') . '.firma';
verificar(google_claims($jwt)['email'] === 'ana@intellihelp.tech', 'lectura del token');
$url = google_auth_url($g, 'S', 'N', 'verificador', 'https://intellihelp.tech/remitos/api/google.php');
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
verificar($q['code_challenge_method'] === 'S256' && $q['hd'] === 'intellihelp.tech' && $q['scope'] === 'openid email profile'
    && $q['code_challenge'] === rtrim(strtr(base64_encode(hash('sha256', 'verificador', true)), '+/', '-_'), '='), 'URL de autorización con PKCE');

$hint = [];
parse_str((string) parse_url(google_auth_url($g, 'S', 'N', 'v', 'https://x/api/google.php', 'ana@intellihelp.tech'), PHP_URL_QUERY), $hint);
verificar(
    ($q['prompt'] ?? '') === 'select_account' && ($hint['login_hint'] ?? '') === 'ana@intellihelp.tech' && !isset($hint['prompt']),
    'reconfirmación con la cuenta de la sesión'
);

// Sesión: plazo en que el ingreso con Google vale como confirmación de identidad.
verificar(session_confirmation_valid(['confirmado' => 1000], 1000 + SESSION_CONFIRM_SECONDS), 'ingreso reciente confirma');
verificar(!session_confirmation_valid(['confirmado' => 1000], 1001 + SESSION_CONFIRM_SECONDS), 'ingreso vencido no confirma');
verificar(!session_confirmation_valid([], 1001), 'sin hora de confirmación');
verificar(!session_confirmation_valid(['confirmado' => 2000], 1000), 'hora de confirmación futura');

// Usuarios: solo correos del dominio de Google Workspace; endpoint de tokens solo local en pruebas.
$conGoogle = ['google' => $g];
verificar(user_email_problem('ana@intellihelp.tech', $conGoogle) === null, 'correo de Intellihelp');
verificar(user_email_problem('ana@gmail.com', $conGoogle) !== null && user_email_problem('ana@intellihelp.tech.ar', $conGoogle) !== null, 'correo de otro dominio');
verificar(user_email_problem('no es un correo', $conGoogle) !== null, 'correo inválido');
verificar(google_config($conGoogle)['token_url'] === GOOGLE_TOKEN_URL, 'endpoint de tokens de Google por defecto');
verificar(google_config(['google' => $g + ['token_url' => 'http://127.0.0.1:8766/token']])['token_url'] === 'http://127.0.0.1:8766/token', 'Google simulado local');
verificar(google_config(['google' => $g + ['token_url' => 'http://malicioso.example/token']])['token_url'] === GOOGLE_TOKEN_URL
    && google_config(['google' => $g + ['token_url' => 'https://127.0.0.1.malicioso.example/']])['token_url'] === GOOGLE_TOKEN_URL, 'endpoint de tokens ajeno ignorado');

// WSFEv1: Auth.Cuit es el CUIT representado (emisor), aunque el certificado sea de un representante.
$auth = arca_wsfe_auth(['token' => 'T', 'sign' => 'S', 'cuit' => '20123456786', 'cuit_representado' => '30711409757']);
verificar(str_contains($auth, '<ar:Cuit>30711409757</ar:Cuit>'), 'Auth.Cuit con el CUIT del emisor');
verificar(str_contains(arca_wsfe_auth(['token' => 'T', 'sign' => 'S', 'cuit' => '20123456786']), '<ar:Cuit>20123456786</ar:Cuit>'), 'Auth.Cuit sin emisor configurado');

// Condición frente al IVA: tabla de FEParamGetCondicionIvaReceptor (homologación, noviembre de 2026).
$arca = ['A' => [1, 6, 13, 16], 'B' => [4, 5, 7, 8, 9, 10, 15]];
foreach ($arca as $clase => $codigos) {
    $nuestros = array_values(array_map(static fn ($c) => $c['codigo'], array_filter(IVA_CONDICIONES, static fn ($c) => $c['clase'] === $clase)));
    sort($nuestros);
    verificar($nuestros === $codigos, "condiciones de IVA de la clase $clase");
}

// Factura de Crédito Electrónica MiPyME: CBU, tipos y opcionales (validaciones 10162, 10163 y 10168 de WSFEv1).
verificar(cbu_valid('0170099222000000678900') && !cbu_valid('0170099222000000678901') && !cbu_valid('123'), 'CBU con dígitos verificadores');
verificar(
    arca_cbte_tipo('factura', '', 'A', true) === 201 && arca_cbte_tipo('nota', 'credito', 'B', true) === 208
    && arca_cbte_tipo('nota', 'debito', 'A', true) === 202 && arca_cbte_tipo('recibo', '', 'A') === null && arca_cbte_tipo('factura', '', 'C') === null,
    'tipos de comprobante del emisor inscripto y de la Factura de Crédito'
);
$fceDet = arca_cae_detail(['concepto' => 1, 'doc_tipo' => 80, 'doc_nro' => '30500010912', 'numero' => 1, 'fecha' => '20261121',
    'total' => 121000, 'neto' => 100000, 'iva' => 21000, 'exento' => 0, 'no_gravado' => 0, 'cond_iva_receptor' => 1,
    'vto_pago' => '20261221', 'alicuotas' => [['id' => 5, 'base' => 100000, 'importe' => 21000]],
    'opcionales' => [['id' => '2101', 'valor' => '0170099222000000678900'], ['id' => '27', 'valor' => 'SCA']]]);
verificar(
    str_contains($fceDet, '<ar:FchVtoPago>20261221</ar:FchVtoPago>') && !str_contains($fceDet, 'FchServDesde')
    && strpos($fceDet, '</ar:Iva>') < strpos($fceDet, '<ar:Opcionales>')
    && str_contains($fceDet, '<ar:Opcional><ar:Id>2101</ar:Id><ar:Valor>0170099222000000678900</ar:Valor></ar:Opcional>'),
    'Factura de Crédito con vencimiento del pago, CBU y transferencia'
);

// FECompConsultar: se leen los datos propios del comprobante, no los del asociado
// (que repite CbteFch y PtoVta), con sus alícuotas; sin CAE no hay comprobante.
$consulta = arca_xml('<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
    . '<FECompConsultarResponse xmlns="http://ar.gov.afip.dif.FEV1/"><FECompConsultarResult><ResultGet>'
    . '<Concepto>1</Concepto><DocTipo>80</DocTipo><DocNro>30546689979</DocNro><CbteDesde>2</CbteDesde><CbteHasta>2</CbteHasta>'
    . '<CbteFch>20261211</CbteFch><ImpTotal>12100</ImpTotal><ImpTotConc>0</ImpTotConc><ImpNeto>10000</ImpNeto><ImpOpEx>0</ImpOpEx>'
    . '<ImpTrib>0</ImpTrib><ImpIVA>2100</ImpIVA><MonId>PES</MonId><MonCotiz>1</MonCotiz>'
    . '<CbtesAsoc><CbteAsoc><Tipo>1</Tipo><PtoVta>3</PtoVta><Nro>4</Nro><Cuit>30711409757</Cuit><CbteFch>20261201</CbteFch></CbteAsoc></CbtesAsoc>'
    . '<Iva><AlicIva><Id>5</Id><BaseImp>10000</BaseImp><Importe>2100</Importe></AlicIva></Iva>'
    . '<Resultado>A</Resultado><CodAutorizacion>86501158120973</CodAutorizacion><EmisionTipo>CAE</EmisionTipo>'
    . '<FchVto>20261221</FchVto><FchProceso>20261211150000</FchProceso><PtoVta>3</PtoVta><CbteTipo>3</CbteTipo>'
    . '</ResultGet></FECompConsultarResult></FECompConsultarResponse></soap:Body></soap:Envelope>');
$leido = arca_comprobante_desde_xml($consulta);
verificar($leido !== null && $leido['numero'] === 2 && $leido['fecha'] === '20261211' && $leido['total'] === 1210000
    && $leido['iva'] === 210000 && $leido['cae'] === '86501158120973' && $leido['vencimiento'] === '20261221'
    && $leido['asociados'] === [['Tipo' => '1', 'PtoVta' => '3', 'Nro' => '4']]
    && $leido['alicuotas'] === [['Id' => '5', 'BaseImp' => '10000', 'Importe' => '2100']], 'FECompConsultar leído sin mezclar el asociado');
verificar(
    arca_comprobante_desde_xml(arca_xml('<a xmlns="http://ar.gov.afip.dif.FEV1/"><ResultGet><CbteDesde>9</CbteDesde></ResultGet></a>')) === null,
    'FECompConsultar sin CAE: no hay comprobante'
);
verificar(count(ARCA_TIPOS_CONSULTA) === 12 && isset(ARCA_TIPOS_CONSULTA[201], ARCA_TIPOS_CONSULTA[8]), 'tipos consultables en ARCA');

echo $fallas === 0 ? "Pruebas unitarias del servidor: los $total casos pasaron\n" : "$fallas de $total casos fallaron\n";
exit($fallas === 0 ? 0 : 1);
