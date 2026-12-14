<?php

/**
 * Alta de un cliente de la app en Zoho, incluido el caso en que Zoho YA lo tiene.
 *
 * Zoho rechaza con DUPLICATE_DATA toda ficha que repita un campo unico. Antes eso
 * acababa en un 500 y el administrador leia "El servidor del proveedor no responde",
 * cuando lo que pasaba es que el cliente ya estaba en el CRM. Reglas:
 *
 *  - Mismo email y ficha libre (o ya de este usuario): se ENLAZA escribiendo el idApp.
 *    Es el cliente del CRM que entra en la app, o uno dado de baja que vuelve.
 *  - Mismo email pero la ficha es de otro usuario de la app: no se toca.
 *  - Coincide cualquier otro dato (nombre, movil, NIF...): es otra persona, hay muchos
 *    "Pedro López". Solo el email bloquea un alta, asi que se crea igual: el nombre
 *    lleva el email al lado y el resto de datos repetidos se mandan vacios.
 *
 * Las llamadas a Zoho entran por $enviar, asi las pruebas no tocan el CRM real.
 */
class ZohoAltaCliente
{
    // Contrato con el frontend (data.motivo): de aqui sale el mensaje que ve el usuario.
    public const YA_VINCULADO = 'zoho_ya_vinculado';
    public const VARIAS_FICHAS = 'zoho_varias_fichas';
    public const DATO_REPETIDO = 'zoho_dato_repetido';
    public const NO_DISPONIBLE = 'zoho_no_disponible';

    /** Datos distintos que pueden chocar uno detras de otro (nombre, movil, NIF). */
    private const MAX_REINTENTOS = 3;

    /**
     * Devuelve el JSON de Zoho como array, o null si Zoho contesta 204 sin cuerpo.
     * @var callable(array, string, string, string, array): (array|null)
     */
    private $enviar;

    /** @param callable $enviar Misma firma que ZohoController::enviarDatosZoho(). */
    public function __construct(callable $enviar)
    {
        $this->enviar = $enviar;
    }

    /**
     * @return array Respuesta de Zoho si sale bien (con 'vinculado' => true si la ficha ya
     *               existia), o ['error' => true, 'motivo' => ..., 'campo' => ..., 'message' => ...].
     */
    public function crear(array $body, string $email, string $idApp): array
    {
        $respuesta = ($this->enviar)($body, 'POST', 'Clientes', '', []);
        if (!is_array($respuesta)) {
            return $this->fallo(self::NO_DISPONIBLE, 'Respuesta de Zoho ilegible');
        }
        if (empty($respuesta['error'])) {
            return $respuesta;
        }
        if (($respuesta['codigo'] ?? null) !== 'DUPLICATE_DATA') {
            return $this->fallo(self::NO_DISPONIBLE, $respuesta['message'] ?? 'Error de Zoho sin detalle');
        }

        $campo = $respuesta['detalles']['api_name'] ?? null;
        $resultado = $this->resolverDuplicado($email, $idApp, $campo, $respuesta['detalles']['id'] ?? null);

        // Lo unico que no puede repetirse es el email, y resolverDuplicado() ya lo ha
        // comprobado: si llega aqui, el email es nuevo y choca otro dato.
        if (($resultado['motivo'] ?? null) === self::DATO_REPETIDO && $campo !== null) {
            return $this->crearSinRepetir($body, $email, $campo);
        }
        return $resultado;
    }

    /**
     * Vuelve a mandar el alta cambiando solo el dato que choca. Zoho avisa de un campo
     * cada vez, asi que puede hacer falta mas de una vuelta.
     */
    private function crearSinRepetir(array $body, string $email, string $campo): array
    {
        for ($intento = 0; $intento < self::MAX_REINTENTOS; $intento++) {
            if ($campo === 'email') {
                break; // Nunca deberia pasar: el email repetido ya se ha resuelto antes.
            }
            if ($campo === 'Account_Name') {
                $nombre = trim((string) ($body['data'][0]['Account_Name'] ?? ''));
                $body['data'][0]['Account_Name'] = $nombre === '' ? $email : "$nombre ($email)";
            } else {
                $body['data'][0][$campo] = '';
            }

            $respuesta = ($this->enviar)($body, 'POST', 'Clientes', '', []);
            if (is_array($respuesta) && empty($respuesta['error'])) {
                return $respuesta;
            }
            if (!is_array($respuesta) || ($respuesta['codigo'] ?? null) !== 'DUPLICATE_DATA') {
                $detalle = is_array($respuesta) ? ($respuesta['message'] ?? 'sin detalle') : 'respuesta ilegible';
                return $this->fallo(self::NO_DISPONIBLE, $detalle);
            }
            $siguiente = $respuesta['detalles']['api_name'] ?? null;
            // El mismo campo otra vez (el nombre con el email tambien existe): no hay mas que probar.
            if ($siguiente === null || $siguiente === $campo) {
                break;
            }
            $campo = $siguiente;
        }
        return $this->fallo(self::DATO_REPETIDO, 'Zoho sigue rechazando el alta', $campo);
    }

    private function resolverDuplicado(string $email, string $idApp, ?string $campo, ?string $idFicha): array
    {
        $fichas = $this->buscar('Clientes/search', '', ['criteria' => '(email:equals:' . $email . ')']);
        // El buscador de Zoho va con retraso: una ficha recien creada aun no sale, pero
        // el propio rechazo suele traer su id.
        if (!$fichas && $idFicha) {
            $fichas = $this->buscar('Clientes', $idFicha, []);
        }
        // Enlazar a la ficha de otra persona es peor que fallar: el email se comprueba siempre.
        $fichas = array_values(array_filter(
            $fichas,
            fn($f) => isset($f['id']) && $this->normalizar($f['email'] ?? '') === $this->normalizar($email)
        ));

        if (!$fichas) {
            return $this->fallo(self::DATO_REPETIDO, 'Zoho ya tiene otra ficha con el mismo dato', $campo);
        }

        $propias = array_values(array_filter($fichas, fn($f) => (string) ($f['idApp'] ?? '') === $idApp));
        if (!$propias && count($fichas) > 1) {
            return $this->fallo(self::VARIAS_FICHAS, 'Hay varias fichas en Zoho con ese email', $campo);
        }

        $ficha = $propias[0] ?? $fichas[0];
        $idAppFicha = trim((string) ($ficha['idApp'] ?? ''));
        if ($idAppFicha !== '' && $idAppFicha !== $idApp) {
            return $this->fallo(self::YA_VINCULADO, "La ficha de Zoho es del usuario $idAppFicha", $campo);
        }

        return $this->vincular((string) $ficha['id'], $idApp);
    }

    /** Solo el enlace y el estado: los datos que ya tuviera la ficha del CRM no se pisan. */
    private function vincular(string $idFicha, string $idApp): array
    {
        $body = ['data' => [['id' => $idFicha, 'idApp' => $idApp, 'Usuario_en_la_app' => 'Activo']]];
        $respuesta = ($this->enviar)($body, 'PUT', 'Clientes', $idFicha, []);

        if (!is_array($respuesta)) {
            return $this->fallo(self::NO_DISPONIBLE, 'No se pudo enlazar la ficha: respuesta de Zoho ilegible');
        }
        if (!empty($respuesta['error'])) {
            return $this->fallo(self::NO_DISPONIBLE, 'No se pudo enlazar la ficha de Zoho: ' . ($respuesta['message'] ?? 'sin detalle'));
        }
        return $respuesta + ['vinculado' => true];
    }

    private function buscar(string $endpoint, string $id, array $query): array
    {
        $respuesta = ($this->enviar)([], 'GET', $endpoint, $id, $query);
        // Sin coincidencias Zoho contesta 204 sin cuerpo, que llega aqui como null.
        return is_array($respuesta) && is_array($respuesta['data'] ?? null) ? $respuesta['data'] : [];
    }

    private function normalizar($email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    private function fallo(string $motivo, string $mensaje, ?string $campo = null): array
    {
        return [
            'error' => true,
            'motivo' => $motivo,
            'campo' => $campo,
            'message' => $mensaje . ($campo ? " (campo: $campo)" : ''),
        ];
    }
}
