<?php

require_once __DIR__ . '/../DBObjects/GoodWeSesionDB.php';
require_once __DIR__ . '/../utils/HttpClient.php';

/** Otra instancia con la misma cuenta acaba de invalidar el token: no se pelea por el. */
class GoodWeSesionEnConflicto extends RuntimeException {}

/** Sesion del portal GoodWe reutilizada por SEMS y SEMS+. */
class GoodWeSesionService
{
    /**
     * Si GoodWe rechaza un token guardado hace menos de esto, es que otra instancia
     * (otro entorno, Bruno, la app de GoodWe) acaba de hacer login con la misma cuenta.
     * Volver a entrar la echaria a ella, y ella a nosotros: un bucle de logins. Se
     * falla y la cache sirve la ultima lectura buena; pasado el plazo se reintenta.
     */
    public const ENFRIAMIENTO_SEG = 60;

    /**
     * Login de SEMS+. El del portal antiguo (`api/v1/Common/CrossLogin` en
     * www.semsportal.com) se cerro el 22/10/2026: responde "Email or password error"
     * aunque la contraseña sea buena. La sesion de SEMS+ sigue valiendo para los
     * endpoints de datos del portal antiguo si se envia tal cual (client semsPlusWeb).
     */
    public const URL_LOGIN = 'https://eu-gateway.semsportal.com/web/sems/sems-user/api/v1/auth/cross-login';
    private const LOGIN_OK = '00000';

    private string $cuentaHash;

    public function __construct(
        private GoodWeSesionDB $almacen,
        private HttpClient $http,
        private string $url,
        private string $cuenta,
        private string $password,
        private string $urlLogin = self::URL_LOGIN
    ) {
        $this->cuentaHash = hash('sha256', rtrim($url, '/') . '|' . strtolower(trim($cuenta)));
    }

    public function obtener(): array
    {
        $guardada = $this->almacen->obtener($this->cuentaHash);
        return self::completa($guardada) ? $guardada : $this->renovar();
    }

    /**
     * Con token rechazado: renovar solo si otra peticion no lo ha hecho ya.
     * Sin token: crear una sesion si aun no hay una persistida.
     */
    public function renovar(?string $rechazado = null): array
    {
        $this->almacen->bloquear($this->cuentaHash);
        try {
            // Releer DESPUES del bloqueo: la peticion que esperaba reutiliza
            // el token recien guardado por la anterior sin expulsarla con otro login.
            $actual = $this->almacen->obtener($this->cuentaHash);
            if (self::completa($actual) && ($rechazado === null || $actual['token'] !== $rechazado)) {
                return $actual;
            }
            if ($rechazado !== null && self::completa($actual) && $actual['token'] === $rechazado) {
                $edad = $this->almacen->segundosDesdeGuardado($this->cuentaHash);
                if ($edad !== null && $edad < self::ENFRIAMIENTO_SEG) {
                    throw new GoodWeSesionEnConflicto('GoodWe rechazo una sesion de hace ' . $edad . ' s: otra instancia usa la misma cuenta');
                }
            }
            if (trim($this->cuenta) === '' || $this->password === '') {
                throw new RuntimeException('Faltan las credenciales de GoodWe');
            }

            // Igual que la web de SEMS+: contraseña en MD5 y Base64, y la cabecera
            // `token` vacia firmada con X-Signature (sha256 de "ms@uid@token").
            $anonima = json_encode(['uid' => '', 'timestamp' => 0, 'token' => '', 'client' => 'semsPlusWeb', 'version' => '', 'language' => 'en']);
            $ms = (int) (microtime(true) * 1000);
            $crudo = $this->http->post(
                $this->urlLogin,
                [
                    'Content-Type: application/json',
                    'token: ' . $anonima,
                    'X-Signature: ' . base64_encode(hash('sha256', $ms . '@@') . '@' . $ms),
                    'currentLang: en',
                ],
                json_encode([
                    'account' => $this->cuenta,
                    'pwd' => base64_encode(md5($this->password)),
                    'agreement' => 1,
                    'isLocal' => false,
                    'isChinese' => false,
                ], JSON_THROW_ON_ERROR)
            );
            $respuesta = json_decode((string) $crudo, true);
            $datos = $respuesta['data'] ?? null;
            if ((string) ($respuesta['code'] ?? '') !== self::LOGIN_OK || !is_array($datos)) {
                // Sin esta linea un login rechazado no dejaba rastro (codigo y traduccion de GoodWe, sin datos de la cuenta).
                error_log('GoodWe rechazo el inicio de sesion: code=' . ($respuesta['code'] ?? '?')
                    . ' translationCode=' . ($respuesta['translationCode'] ?? '-'));
                throw new RuntimeException('GoodWe rechazo el inicio de sesion');
            }
            if (!empty($datos['mfaRequired'])) {
                error_log('GoodWe pide doble factor para la cuenta del backend: hay que desactivarlo en SEMS+');
                throw new RuntimeException('GoodWe pide doble factor');
            }
            $cabecera = [
                'uid' => $datos['uid'] ?? null,
                'timestamp' => $datos['timestamp'] ?? null,
                'token' => $datos['token'] ?? null,
                'client' => $datos['client'] ?? 'semsPlusWeb',
                'version' => (string) ($datos['version'] ?? ''),
                'language' => $datos['language'] ?? 'en',
            ];
            if (!self::completa($cabecera)) {
                throw new RuntimeException('GoodWe devolvio una sesion incompleta');
            }
            // Solo se devuelve el nuevo token si su persistencia ha terminado bien.
            $this->almacen->guardar($this->cuentaHash, $cabecera);
            return $cabecera;
        } finally {
            $this->almacen->liberar($this->cuentaHash);
        }
    }

    private static function completa(?array $sesion): bool
    {
        if (!$sesion || !is_numeric($sesion['timestamp'] ?? null) || (float) $sesion['timestamp'] <= 0) {
            return false;
        }
        foreach (['token', 'uid', 'client', 'language'] as $clave) {
            if (!is_string($sesion[$clave] ?? null) || trim($sesion[$clave]) === '') {
                return false;
            }
        }
        // SEMS+ devuelve `version` vacia: tiene que existir, pero puede ser "".
        return is_string($sesion['version'] ?? null);
    }
}
