<?php
require_once __DIR__ . '/../utils/HttpClient.php';
require_once __DIR__ . '/../models/GoodWe.php';
require_once __DIR__ . '/../services/PrecioService.php';
require_once __DIR__ . '/GoodWeSemsPlus.php';
require_once __DIR__ . '/GoodWeSesionService.php';
require_once __DIR__ . '/CacheApiService.php';
require_once __DIR__ . '/GoodWeCachePolitica.php';
require_once __DIR__ . '/GeocodificadorService.php';


class GoodWeService
{
    private $httpClient;
    private $precioService;
    private GoodWeSesionService $sesion;
    private ?CacheApiService $cache = null;

    public function __construct()
    {
        new GoodWe();
        $this->httpClient = new HttpClient();
        $this->sesion = new GoodWeSesionService(
            new GoodWeSesionDB(), $this->httpClient,
            (string) GoodWe::$url, (string) GoodWe::$account, (string) GoodWe::$pwd,
            (string) ($_ENV['GOODWE_LOGIN_URL'] ?? GoodWeSesionService::URL_LOGIN)
        );
        $this->precioService = new PrecioService();
        $this->cache = new CacheApiService(Conexion::getInstance()->getConexion());
    }

    /** Una sola politica de sesion y reintento para todos los endpoints del portal. */
    private function peticionConSesion(string $metodo, string $url, array $datos = [], bool $formulario = false): string
    {
        $politica = GoodWeCachePolitica::para($url, $datos);
        if ($this->cache === null || $politica === null) {
            return $this->peticionSinCache($metodo, $url, $datos, $formulario);
        }
        // Solo se cachea el JSON del proveedor, antes de calcular precios o filtrar
        // plantas/alertas del usuario. El router comprueba los permisos CADA vez.
        $respuesta = $this->cache->recordarProtegido(
            'GoodWe', GoodWeCachePolitica::identidad((string) GoodWe::$account, $metodo, $url, $datos),
            $politica['ttl'], $politica['max_edad'],
            fn() => json_decode($this->peticionSinCache($metodo, $url, $datos, $formulario), true),
            [GoodWeCachePolitica::class, 'esValida']
        );
        return json_encode($respuesta, JSON_THROW_ON_ERROR);
    }

    private function peticionSinCache(string $metodo, string $url, array $datos, bool $formulario): string
    {
        $sesion = $this->sesion->obtener();
        for ($intento = 0; $intento < 2; $intento++) {
            $headers = [
                'Content-Type: ' . ($formulario ? 'application/x-www-form-urlencoded; charset=UTF-8' : 'application/json'),
                'Token: ' . json_encode($sesion, JSON_THROW_ON_ERROR),
            ];
            $crudo = $metodo === 'GET'
                ? $this->httpClient->get($url, $headers, $datos)
                : $this->httpClient->post($url, $headers, json_encode($datos, JSON_THROW_ON_ERROR));
            $respuesta = json_decode((string) $crudo, true);
            if (!is_array($respuesta)) {
                throw new RuntimeException('GoodWe no devolvio una respuesta JSON valida');
            }
            $sinSesion = in_array((string) ($respuesta['code'] ?? ''), ['100002', GoodWeSemsPlus::SIN_SESION], true);
            if (!$sinSesion) {
                return (string) $crudo;
            }
            if ($intento === 0) {
                $sesion = $this->sesion->renovar($sesion['token']);
            }
        }
        throw new RuntimeException('GoodWe rechazo la sesion renovada');
    }

    //Llamada en tiempo real a la energia que genera la planta, en postman corresponde con la llamada POST GetPowerFlow
    public function getPlantPowerRealtime($powerStationId)
    {
        try {
            // Solo SEMS+: GetPowerflow del portal antiguo responde "system error" desde su cierre.
            $plus = $this->peticionSemsPlus('GET', GoodWeSemsPlus::RUTA_FLUJO . '?stationId=' . rawurlencode($powerStationId));
            $flujo = GoodWeSemsPlus::flujoComoPowerflow($plus);
            $respuesta = [
                'hasError' => false, 'code' => 0, 'msg' => 'success',
                'data' => ['stationId' => (string) $powerStationId, 'powerflow' => $flujo, 'hasPowerflow' => $flujo !== null],
            ];
            if (isset($plus['_cache'])) {
                $respuesta['_cache'] = $plus['_cache'];
            }
            return $respuesta;
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Graficas de la planta, servidas desde SEMS+.
     *
     * El portal antiguo (GetPlantPowerChart / GetChartByPlant) contesta con
     * `lines: null` desde que GoodWe lo dio de baja. Se piden los mismos datos
     * a SEMS+ y GoodWeSemsPlus los devuelve con la forma de siempre.
     *
     * `$data` llega de getChartByPlantCuerpo(): con `full_script` es la curva de
     * potencia del dia; si no, `range` (2/3/4) y `chartIndexId` (3/5/7/8).
     */
    public function GetChartByPlant($data)
    {
        try {
            $planta = (string) ($data['id'] ?? '');
            $fecha = (string) ($data['date'] ?? date('Y-m-d'));

            if (isset($data['full_script'])) {
                $plus = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_CURVA, GoodWeSemsPlus::cuerpoCurva($planta, $fecha));
                return GoodWeSemsPlus::respuestaCurva($planta, $plus);
            }

            $cuerpo = GoodWeSemsPlus::cuerpoEstadisticas($planta, $data['range'] ?? 2, $fecha);
            $plus = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_ESTADISTICAS, $cuerpo);
            return GoodWeSemsPlus::respuestaEstadisticas($planta, (string) ($data['chartIndexId'] ?? '3'), $plus);
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Peticion al gateway de SEMS+ con el token de CrossLogin.
     *
     * SEMS+ contesta C0602 si el token no vale (caducado, o porque otro login
     * con la misma cuenta lo ha invalidado: GoodWe solo admite una sesion por
     * cuenta). Se hace login y se reintenta UNA vez.
     */
    private function peticionSemsPlus(string $metodo, string $ruta, ?array $cuerpo = null, string $servicio = 'sems-plant'): array
    {
        $base = rtrim($_ENV['GOODWE_PLUS_URL'] ?? 'https://eu-gateway.semsportal.com/web/sems/sems-plant/api', '/') . '/';
        // Mismo gateway para los demas servicios de SEMS+ (las alarmas viven en sems-alarm).
        if ($servicio !== 'sems-plant') {
            $base = str_replace('/sems-plant/', '/' . $servicio . '/', $base);
        }
        $respuesta = json_decode($this->peticionConSesion($metodo, $base . $ruta, $cuerpo ?? []), true);
        if (($respuesta['code'] ?? null) !== GoodWeSemsPlus::OK) {
            throw new RuntimeException('SEMS+ no pudo completar la consulta');
        }
        return $respuesta;
    }

    public function getRealIncomeStats($plantId)
    {
        $today = new DateTime();
        $fechaHoy = $today->format('Y-m-d');
        $fechaInicioMes = $today->format('Y-m-01');
        $fechaFinMes = $today->format('Y-m-t');

        // Obtener rangos de precios personalizados
        $rangos = $this->precioService->getPreciosPersonalizadosPorPlanta($plantId, "goodwe");

        if (empty($rangos)) {
            return ["planta_id" => $plantId,
            "moneda" => "EUR",
            "status" => "No hay historial de precio en esta planta",
            "total" => array_merge([
                "fecha_inicio" => "0000-00-00",
                "fecha_final" => "0000-00-00",
                "energia_kwh" => 0,
                "ingreso" => 0,
                "ahorro" => 0
            ]),
                "mes_actual" => array_merge([
                "fecha_inicio" => "0000-00-00",
                "fecha_final" => "0000-00-00",
                "energia_kwh" => 0,
                "ingreso" => 0,
                "ahorro" => 0
                ]),
            "hoy" => array_merge([
                "fecha_inicio" => "0000-00-00",
                "fecha_final" => "0000-00-00",
                "energia_kwh" => 0,
                "ingreso" => 0,
                "ahorro" => 0
            ])];
        }

        // Determinar la fecha de inicio más antigua
        $fechaInicioPlanta = null;
        foreach ($rangos as $rango) {
            $fechaInicio = $rango['fecha_inicio'];
            if ($fechaInicioPlanta === null || strtotime($fechaInicio) < strtotime($fechaInicioPlanta)) {
                $fechaInicioPlanta = $fechaInicio;
            }
        }

        // Recorrer hacia atrás en bloques de 30 días
        $fechaLimite = new DateTime($fechaHoy);
        $datosAcumulados = [];

        while (true) {
            $data = [
                'id' => $plantId,
                'date' => $fechaLimite->format('Y-m-d'),
                'range' => '2',
                'chartIndexId' => '3',
                'isDetailFull' => false
            ];

            $energiaData = $this->GetChartByPlant($data);
            $datosAcumulados[] = $energiaData;

            $fechaLimite->modify('-30 days');

            if ($fechaLimite < new DateTime($fechaInicioPlanta)) {
                break;
            }
        }

        // Inicializar totales
        $totalEnergia = $totalIngreso = $totalAhorro = 0;
        $mesEnergia = $mesIngreso = $mesAhorro = 0;
        $hoyEnergia = $hoyIngreso = $hoyAhorro = 0;

        // Procesar los datos acumulados
        $fechaInicioPlantaObj = new DateTime($fechaInicioPlanta);

        foreach ($datosAcumulados as $respuesta) {
            if (!isset($respuesta['data']['lines'])) continue;

            foreach ($respuesta['data']['lines'] as $linea) {
                if (!isset($linea['xy'])) continue;

                foreach ($linea['xy'] as $punto) {
                    $fechaPunto = $punto['x'];
                    $valor = $punto['y'];

                    if ($valor === null) continue;

                    $fechaPuntoObj = new DateTime($fechaPunto);
                    if ($fechaPuntoObj < $fechaInicioPlantaObj) continue;

                    $rangoPrecio = $this->obtenerPrecioPorFecha($fechaPunto, $rangos, $fechaInicioPlanta);

                    if ($linea['name'] === 'PVGeneration') {
                        $totalEnergia += $valor;
                        $totalIngreso += $valor * $rangoPrecio['precio'];
                        $totalAhorro += $valor * $rangoPrecio['precio_ahorro'];

                        if ($fechaPunto >= $fechaInicioMes && $fechaPunto <= $fechaFinMes) {
                            $mesEnergia += $valor;
                            $mesIngreso += $valor * $rangoPrecio['precio'];
                            $mesAhorro += $valor * $rangoPrecio['precio_ahorro'];
                        }

                        if ($fechaPunto === $fechaHoy) {
                            $hoyEnergia += $valor;
                            $hoyIngreso += $valor * $rangoPrecio['precio'];
                            $hoyAhorro += $valor * $rangoPrecio['precio_ahorro'];
                        }
                    }
                }
            }
        }


        // Devolver resultado final
        return [
            'planta_id' => (int) $plantId,
            'moneda' => 'EUR', // puedes cambiarlo si algún rango lo especifica
            'total' => [
                'fecha_inicio' => $fechaInicioPlanta,
                'fecha_final' => $fechaHoy,
                'energia_kwh' => round($totalEnergia, 2),
                'ingreso' => round($totalIngreso, 2),
                'ahorro' => round($totalAhorro, 2)
            ],
            'mes_actual' => [
                'fecha_inicio' => $fechaInicioMes,
                'fecha_final' => $fechaFinMes,
                'energia_kwh' => round($mesEnergia, 2),
                'ingreso' => round($mesIngreso, 2),
                'ahorro' => round($mesAhorro, 2)
            ],
            'hoy' => [
                'fecha_inicio' => $fechaHoy,
                'fecha_final' => $fechaHoy,
                'energia_kwh' => round($hoyEnergia, 2),
                'ingreso' => round($hoyIngreso, 2),
                'ahorro' => round($hoyAhorro, 2)
            ]
        ];
    }



    private function obtenerPrecioPorFecha($fechaPunto, $rangos, $fechaInicioPlanta)
    {
        if ($fechaPunto < $fechaInicioPlanta) return 0;

        foreach ($rangos as $rango) {
            $inicio = $rango['fecha_inicio'];
            $fin = $rango['fecha_final'] ?? date('Y-m-d');
            if ($fechaPunto >= $inicio && $fechaPunto <= $fin) {
                return $rango;
            }
        }

        return 0;
    }

    /**
     * Todas las plantas de la cuenta, desde SEMS+ y con la forma de QueryPowerStationMonitor.
     *
     * SEMS+ devuelve como mucho 100 por pagina: se van pidiendo paginas hasta tener
     * `total` (o hasta $pageSize). Con la pagina 1 se devuelve la lista completa.
     */
    public function GetAllPlants($page = 1, $pageSize = 200)
    {
        try {
            $porPagina = min(GoodWeSemsPlus::POR_PAGINA_LISTADO, max(1, (int) $pageSize));
            $primera = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_LISTADO, ['current' => max(1, (int) $page), 'size' => $porPagina]);
            $total = (int) ($primera['data']['total'] ?? 0);
            $filas = $primera['data']['dataList'] ?? [];
            $tope = min($total, (int) $pageSize);
            if ((int) $page === 1) {
                for ($pagina = 2; count($filas) < $tope && $pagina <= 100; $pagina++) {
                    $mas = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_LISTADO, ['current' => $pagina, 'size' => $porPagina])['data']['dataList'] ?? [];
                    if (!$mas) {
                        break;
                    }
                    $filas = array_merge($filas, $mas);
                }
            }
            $respuesta = [
                'hasError' => false, 'code' => 0, 'msg' => 'success',
                'data' => ['record' => $total, 'list' => array_map([GoodWeSemsPlus::class, 'plantaComoListado'], array_slice($filas, 0, (int) $pageSize))],
            ];
            if (isset($primera['_cache'])) {
                $respuesta['_cache'] = $primera['_cache'];
            }
            if ((int) $page === 1 && count($filas) < $tope) {
                // Alguna pagina fallo: que no parezca un listado completo y fresco.
                error_log('GoodWe: listado incompleto, ' . count($filas) . ' de ' . $tope . ' plantas');
                $respuesta['_cache'] = array_merge(is_array($respuesta['_cache'] ?? null) ? $respuesta['_cache'] : [], ['obsoleto' => true, 'incompleto' => true]);
            }
            return $respuesta;
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Alarmas de todo el parque del ultimo mes, desde SEMS+ y con la forma antigua.
     *
     * `$status`: 0 activas, 1 recuperadas; cualquier otro valor (3), todas, como
     * hacia el portal antiguo. SEMS+ devuelve 20 por pagina: se encadenan paginas
     * hasta reunir `$pageSize` filas a partir de la pagina `$pageIndex` antigua.
     */
    public function GetPowerStationWariningInfoByMultiCondition($pageIndex = 1, $pageSize = 200, $status = 3)
    {
        $hoy = new DateTimeImmutable('now', new DateTimeZone('Atlantic/Canary'));
        $cuerpo = [
            'startTime' => $hoy->modify('-1 month +1 day')->format('Y-m-d') . ' 00:00:00',
            'endTime' => $hoy->format('Y-m-d') . ' 23:59:59',
        ];
        if (in_array((int) $status, [0, 1], true)) {
            $cuerpo['status'] = (int) $status;
        }

        try {
            $porPagina = GoodWeSemsPlus::POR_PAGINA_ALARMAS;
            $quiero = max(1, (int) $pageSize);
            $desde = (max(1, (int) $pageIndex) - 1) * $quiero;
            $pagina = intdiv($desde, $porPagina) + 1;
            $saltar = $desde % $porPagina;
            $filas = [];
            $total = 0;
            $meta = null;
            for ($vueltas = 0; count($filas) < $saltar + $quiero && $vueltas < 50; $vueltas++, $pagina++) {
                $r = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_ALARMAS, $cuerpo + ['current' => $pagina, 'size' => $porPagina], 'sems-alarm');
                $meta = $meta ?? ($r['_cache'] ?? null);
                $total = (int) ($r['data']['total'] ?? 0);
                $mas = $r['data']['dataList'] ?? [];
                $filas = array_merge($filas, $mas);
                if (count($mas) < $porPagina) {
                    break;
                }
            }
            $respuesta = [
                'hasError' => false, 'code' => 0, 'msg' => 'success',
                'data' => ['record' => $total, 'list' => array_map([GoodWeSemsPlus::class, 'alarmaComoAntigua'], array_slice($filas, $saltar, $quiero))],
            ];
            if ($meta !== null) {
                $respuesta['_cache'] = $meta;
            }
            return $respuesta;
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Detalle de la planta (JSON), desde SEMS+ y con la forma de GetPlantDetailByPowerstationId.
     *
     * El `kpi` se completa con la fila del listado (cacheado) y la produccion del mes.
     */
    public function GetPlantDetailByPowerstationId($powerStationId)
    {
        $planta = (string) $powerStationId;
        try {
            $fila = null;
            foreach (($this->GetAllPlants()['data']['list'] ?? []) as $p) {
                if ($p['powerstation_id'] === $planta) {
                    $fila = $p;
                    break;
                }
            }
            $detalle = $this->detalleSemsPlus($planta, $fila['location'] ?? null);

            $mes = null;
            try {
                $hoy = new DateTimeImmutable('now', new DateTimeZone('Atlantic/Canary'));
                $estadisticas = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_ESTADISTICAS, [
                    'stationId' => $planta,
                    'isReport' => false,
                    'items' => GoodWeSemsPlus::ITEMS_ESTADISTICAS,
                    'dimension' => 'month',
                    'startTime' => $hoy->format('Y-m-01') . ' 00:00:00',
                    'endTime' => $hoy->format('Y-m-t') . ' 23:59:59',
                ]);
                if (is_numeric($estadisticas['data']['production'] ?? null)) {
                    $mes = round((float) $estadisticas['data']['production'], 2);
                }
            } catch (Exception $e) {
                error_log('GoodWe: produccion del mes no disponible para ' . $planta . ': ' . $e->getMessage());
            }

            $respuesta = [
                'hasError' => false, 'code' => 0, 'msg' => 'success',
                'data' => GoodWeSemsPlus::detalleComoAntiguo($planta, $detalle['data'] ?? [], $fila, $mes),
            ];
            if (isset($detalle['_cache'])) {
                $respuesta['_cache'] = $detalle['_cache'];
            }
            // El controlador espera el JSON, no el array.
            return json_encode($respuesta, JSON_THROW_ON_ERROR);
        } catch (Exception $e) {
            return json_encode(['error' => $e->getMessage()]);
        }
    }

    /**
     * Detalle de SEMS+ (cacheado). De paso guarda la posicion exacta de la planta
     * para el mapa: SEMS+ solo da coordenadas aqui, y adivinarlas por la calle ponia
     * alguna fuera de Canarias. Se guarda bajo la direccion del detalle Y la del
     * listado (`$direccionListado`): en 12 de 91 plantas SEMS+ no las escribe igual,
     * y el mapa busca por la del listado.
     */
    public function detalleSemsPlus(string $planta, ?string $direccionListado = null): array
    {
        $detalle = $this->peticionSemsPlus('GET', 'stations/' . rawurlencode($planta));
        $dir = $detalle['data']['addressInfo'] ?? [];
        if (is_numeric($dir['latitude'] ?? null) && is_numeric($dir['longitude'] ?? null)) {
            $direcciones = array_unique(array_filter([(string) ($dir['googleAddress'] ?? ''), (string) $direccionListado], fn($d) => trim($d) !== ''));
            try {
                $geo = new GeocodificadorService();
                foreach ($direcciones as $direccion) {
                    $geo->fijar($direccion, (float) $dir['latitude'], (float) $dir['longitude']);
                }
            } catch (Throwable $e) {
                error_log('GoodWe: no se pudo guardar la posicion de ' . $planta . ': ' . $e->getMessage());
            }
        }
        return $detalle;
    }

    /** Equipos de la planta, desde SEMS+, en `data.inverterPoints` como GetInverterAllPoint. */
    public function GetInverterAllPoint($powerStationId)
    {
        try {
            $r = $this->peticionSemsPlus('POST', GoodWeSemsPlus::RUTA_EQUIPOS, ['stationId' => (string) $powerStationId, 'current' => 1, 'size' => 99]);
            $equipos = array_map([GoodWeSemsPlus::class, 'equipoConEstado'], $r['data']['dataList'] ?? []);
            $respuesta = ['hasError' => false, 'code' => 0, 'msg' => 'success', 'data' => ['inverterPoints' => $equipos]];
            if (isset($r['_cache'])) {
                $respuesta['_cache'] = $r['_cache'];
            }
            return $respuesta;
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    //LoginUser en postman corresponde con la llamada POST LoginUser
    public function crossLogin()
    {
        try {
            $datos = $this->sesion->obtener();
            return $datos + ['token_renovation' => '', 'expires_at' => $datos['timestamp']];
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
