<?php

/**
 * Remitos y Comprobantes — Intellihelp
 *
 * Pruebas unitarias del envío por SMTP (api/lib/smtp.php y correo_enviar en api/lib/correo.php)
 * sin red: un servidor SMTP simulado contesta cada comando y guarda lo que recibió.
 *
 *   php test/unitarias/correo.test.php
 *
 * @author    Brian Gabriel Sierra <bsierra@intellihelp.tech>
 * @copyright 2026 Intellihelp
 */

declare(strict_types=1);

$faltan = array_filter(['mbstring'], static fn (string $e): bool => !extension_loaded($e));
if ($faltan) {
    fwrite(STDERR, 'Faltan extensiones de PHP: ' . implode(', ', $faltan) . ' (ver test/LEEME.md)' . PHP_EOL);
    exit(2);
}

$api = dirname(__DIR__, 2) . '/app/api/lib';
require $api . '/smtp.php';
require $api . '/correo.php';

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

/** Servidor SMTP simulado: responde según el comando y anota todo lo que recibe. */
final class SmtpFalso
{
    /** @var string[] */
    public array $comandos = [];
    public string $datos = '';
    public bool $cifrado = false;
    private bool $enDatos = false;
    /** @var string[] */
    private array $pendientes = ["220 smtp-relay.gmail.com ESMTP\r\n"];

    /** @param array<string, string> $fallar prefijo de comando → respuesta de error */
    public function __construct(private bool $starttls = true, private array $fallar = [], private bool $tlsOk = true)
    {
    }

    public function leer_linea(): ?string
    {
        return array_shift($this->pendientes);
    }

    public function escribir(string $texto): void
    {
        if ($this->enDatos) {
            $this->datos .= $texto;
            if (str_ends_with($this->datos, "\r\n.\r\n")) {
                $this->enDatos = false;
                $this->pendientes[] = "250 2.0.0 OK aceptado\r\n";
            }

            return;
        }
        $cmd = rtrim($texto, "\r\n");
        $this->comandos[] = $cmd;
        foreach ($this->fallar as $prefijo => $respuesta) {
            if (str_starts_with($cmd, $prefijo)) {
                $this->pendientes[] = $respuesta . "\r\n";

                return;
            }
        }
        $this->pendientes[] = match (true) {
            str_starts_with($cmd, 'EHLO') => $this->starttls ? "250-smtp-relay.gmail.com\r\n250-STARTTLS\r\n250 AUTH LOGIN\r\n" : "250-smtp-relay.gmail.com\r\n250 AUTH LOGIN\r\n",
            $cmd === 'STARTTLS' => "220 2.0.0 Listo para TLS\r\n",
            $cmd === 'AUTH LOGIN' => "334 VXNlcm5hbWU6\r\n",
            $cmd === base64_encode('ithos@intellihelp.tech') => "334 UGFzc3dvcmQ6\r\n",
            $cmd === base64_encode('clave-secreta') => "235 2.7.0 Aceptado\r\n",
            str_starts_with($cmd, 'MAIL FROM'), str_starts_with($cmd, 'RCPT TO') => "250 2.1.0 OK\r\n",
            $cmd === 'DATA' => "354 Adelante\r\n",
            $cmd === 'QUIT' => "221 2.0.0 Chau\r\n",
            default => "500 5.5.1 Comando desconocido\r\n",
        };
        if ($cmd === 'DATA') {
            $this->enDatos = true;
        }
        // Las respuestas de varias líneas se entregan de a una, como un socket real.
        $this->pendientes = array_merge(...array_map(
            static fn (string $r): array => preg_split('/(?<=\r\n)(?=.)/s', $r) ?: [$r],
            $this->pendientes
        ));
    }

    public function cifrar(): bool
    {
        $this->cifrado = $this->tlsOk;

        return $this->tlsOk;
    }
}

/** Ejecuta $fn y devuelve [mensaje, código] de la excepción, o null si no tiró. */
function error_de(callable $fn): ?array
{
    try {
        $fn();

        return null;
    } catch (Throwable $e) {
        return [$e->getMessage(), $e->getCode()];
    }
}

$smtp = ['host' => 'smtp-relay.gmail.com', 'puerto' => 587, 'usuario' => 'ithos@intellihelp.tech', 'clave' => 'clave-secreta'];

// ---- Diálogo completo ----
$srv = new SmtpFalso();
$mensaje = "From: <soporte@intellihelp.tech>\r\nSubject: x\r\n\r\nHola\r\n.linea con punto\r\nfin\r\n";
smtp_enviar_mensaje($smtp, 'soporte@intellihelp.tech', ['cliente@example.com', 'copia@example.com'], $mensaje, static function (string $h, int $p) use ($srv) {
    verificar($h === 'smtp-relay.gmail.com' && $p === 587, 'se conecta al relay de Google en el 587');

    return $srv;
});
verificar($srv->cifrado, 'sube a TLS antes de autenticarse');
$iStarttls = array_search('STARTTLS', $srv->comandos, true);
$iAuth = array_search('AUTH LOGIN', $srv->comandos, true);
verificar($iStarttls !== false && $iAuth !== false && $iStarttls < $iAuth, 'STARTTLS va antes de AUTH LOGIN');
verificar(in_array('MAIL FROM:<soporte@intellihelp.tech>', $srv->comandos, true), 'el sobre sale desde el remitente');
verificar(in_array('RCPT TO:<cliente@example.com>', $srv->comandos, true) && in_array('RCPT TO:<copia@example.com>', $srv->comandos, true), 'un RCPT TO por cada destinatario y copia');
verificar(str_contains($srv->datos, "\r\n..linea con punto\r\n"), 'duplica el punto al inicio de línea (transparencia de DATA)');
verificar(str_ends_with($srv->datos, "fin\r\n.\r\n"), 'termina el mensaje con CRLF.CRLF');
verificar(end($srv->comandos) === 'QUIT', 'cierra con QUIT');

// ---- Errores ----
$e = error_de(fn () => smtp_enviar_mensaje($smtp, 'soporte@intellihelp.tech', ['a@example.com'], $mensaje, fn () => new SmtpFalso(false)));
verificar($e !== null && str_contains($e[0], 'STARTTLS'), 'sin STARTTLS no se manda nada (ni la clave)');
$e = error_de(fn () => smtp_enviar_mensaje($smtp, 'soporte@intellihelp.tech', ['a@example.com'], $mensaje, fn () => new SmtpFalso(true, [], false)));
verificar($e !== null && str_contains($e[0], 'TLS'), 'si el certificado no valida, se corta');
$rechazo = new SmtpFalso(true, [base64_encode('clave-secreta') => '535 5.7.8 clave-secreta no es valida ' . base64_encode('clave-secreta')]);
$e = error_de(fn () => smtp_enviar_mensaje($smtp, 'soporte@intellihelp.tech', ['a@example.com'], $mensaje, fn () => $rechazo));
verificar($e !== null && $e[1] === 535, 'la autenticación rechazada lleva el código SMTP');
verificar($e !== null && !str_contains($e[0], 'clave-secreta') && !str_contains($e[0], base64_encode('clave-secreta')), 'el error nunca muestra la clave');
$e = error_de(fn () => smtp_enviar_mensaje($smtp, 'soporte@intellihelp.tech', ['a@example.com'], $mensaje, fn () => new SmtpFalso(true, ['RCPT TO' => '550 5.1.1 no existe'])));
verificar($e !== null && $e[1] === 550, 'un destinatario rechazado corta el envío');
$e = error_de(fn () => smtp_enviar_mensaje($smtp, "soporte@intellihelp.tech>\r\nRCPT TO:<x@evil.example", ['a@example.com'], $mensaje, fn () => new SmtpFalso()));
verificar($e !== null && $e[0] === 'SMTP: dirección de correo inválida', 'no se pueden inyectar comandos por la dirección');
$e = error_de(fn () => smtp_enviar_mensaje(['clave' => ''] + $smtp, 'soporte@intellihelp.tech', ['a@example.com'], $mensaje, fn () => new SmtpFalso()));
verificar($e !== null && str_contains($e[0], 'clave'), 'sin clave no intenta conectarse');

// ---- correo_enviar: elige SMTP si está configurado ----
putenv('REMITOS_CORREO_DIR');
$srv = new SmtpFalso();
$GLOBALS['_remitos_smtp_conexion'] = fn () => $srv;
$config = ['correo' => ['remitente' => 'soporte@intellihelp.tech', 'empresa' => 'INTELLIHELP S.A.', 'smtp' => $smtp]];
$cuerpo = ['html' => '<p>Hola</p>', 'texto' => 'Hola'];
$ok = correo_enviar($config, ['cliente@example.com'], ['copia@example.com'], 'bsierra@intellihelp.tech', 'Factura A 0001-00000001 · INTELLIHELP S.A.', $cuerpo, ['nombre' => 'factura.pdf', 'datos' => '%PDF-1.4 prueba']);
verificar($ok, 'con smtp configurado, el envío sale por SMTP');
verificar(in_array('MAIL FROM:<soporte@intellihelp.tech>', $srv->comandos, true), 'sale desde la casilla configurada');
verificar(in_array('RCPT TO:<cliente@example.com>', $srv->comandos, true) && in_array('RCPT TO:<copia@example.com>', $srv->comandos, true), 'llega al destinatario y a la copia');
verificar(preg_match('/^To: cliente@example\.com\r$/m', $srv->datos) === 1 && preg_match('/^Cc: copia@example\.com\r$/m', $srv->datos) === 1, 'el mensaje lleva To y Cc');
verificar(preg_match('/^Reply-To: bsierra@intellihelp\.tech\r$/m', $srv->datos) === 1, 'las respuestas van a quien lo envió');
verificar(preg_match('/^Subject: Factura A 0001-00000001 =\?UTF-8\?Q\?=C2=B7/m', $srv->datos) === 1 && preg_match('/^Date: /m', $srv->datos) === 1 && preg_match('/^Message-ID: <[0-9a-f]+@intellihelp\.tech>\r$/m', $srv->datos) === 1, 'asunto codificado, fecha y Message-ID del dominio');
verificar(str_contains($srv->datos, 'filename="factura.pdf"') && str_contains($srv->datos, base64_encode('%PDF-1.4 prueba')), 'adjunta el PDF');

$GLOBALS['_remitos_smtp_conexion'] = fn () => new SmtpFalso(true, ['RCPT TO' => '550 5.1.1 no existe']);
$log = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
verificar(correo_enviar($config, ['nadie@example.com'], [], 'bsierra@intellihelp.tech', 'x', $cuerpo, null) === false, 'si el servidor rechaza, devuelve false (la API responde 502)');
ini_set('error_log', (string) $log);

echo $fallas === 0 ? "✓ $total pruebas del envío por SMTP\n" : "✗ $fallas de $total pruebas fallaron\n";
exit($fallas === 0 ? 0 : 1);
