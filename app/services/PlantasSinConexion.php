<?php

/**
 * Reglas del aviso "planta sin conexion": sin red, sin BD, sin correo.
 *
 * Lo pidio Energia Solar Canarias (diciembre 2026): las plataformas avisan de
 * las averias, pero no de que una planta haya dejado de comunicar, y se
 * enteraban al revisar la monitorizacion a mano. El aviso va SOLO a los
 * administradores (el equipo de ESC), nunca a los clientes.
 *
 * Vive aparte del cron para poder probarlo con PHPUnit sin levantar nada
 * (testing/PlantasSinConexionTest.php). El cron que lo usa es
 * app/cron/revisar_plantas_sin_conexion.php.
 *
 * Como decide, en corto:
 *
 *  1. Cada proveedor da su listado de plantas (UNA peticion por proveedor) y
 *     aqui se traduce a "conectada si / no / no se sabe" (estadosDe*).
 *  2. Solo se mira de dia (HORA_INICIO a HORA_FIN, hora canaria): muchos
 *     inversores se apagan de noche y salen como desconectados. Sin esto
 *     llegaria un correo por planta cada tarde.
 *  3. Una planta tiene que llevar MINUTOS_SIN_CONEXION seguidos sin comunicar,
 *     de dia, para avisar. Las horas de noche no cuentan: si sigue caida a la
 *     manana siguiente, el reloj vuelve a empezar al primer vistazo del dia.
 *  4. Se avisa UNA vez por caida. Cuando vuelve, se avisa de que ha vuelto.
 *  5. Si mas de la mitad de las plantas de un proveedor salen caidas a la vez,
 *     lo que falla es el proveedor, no las plantas: no se avisa de ellas.
 */
class PlantasSinConexion
{
    /** Zona horaria de las plantas: el "de dia" se mide en hora canaria. */
    public const ZONA = 'Atlantic/Canary';

    /**
     * Ventana del dia en la que se mira (hora canaria, [inicio, fin) ).
     * A las 10 todos los inversores llevan rato despiertos, incluso en
     * diciembre; a las 18 aun no se ha puesto el sol en ningun mes.
     */
    public const HORA_INICIO = 10;
    public const HORA_FIN = 18;

    /** Tiempo seguido sin comunicar, de dia, antes de avisar. */
    public const MINUTOS_SIN_CONEXION = 120;

    /** Caida del proveedor: mas de esta fraccion de sus plantas, y al menos MIN_PLANTAS_CAIDA_PROVEEDOR. */
    public const FRACCION_CAIDA_PROVEEDOR = 0.5;
    public const MIN_PLANTAS_CAIDA_PROVEEDOR = 5;

    /** Nombre del proveedor tal como lo conoce la gente de ESC, para el correo. */
    public const NOMBRES_PROVEEDOR = [
        'goodwe'        => 'GoodWe',
        'solaredge'     => 'SolarEdge',
        'victronenergy' => 'Victron Energy',
        'sungrow'       => 'Sungrow',
        'sigenergy'     => 'Sigenergy',
    ];

    // ------------------------------------------------------------------
    // Cuando se mira
    // ------------------------------------------------------------------

    /** Cierto si $ahora (timestamp) cae dentro de la ventana de dia, en hora canaria. */
    public static function esDeDia(int $ahora): bool
    {
        $hora = (int) self::fecha($ahora)->format('G');
        return $hora >= self::HORA_INICIO && $hora < self::HORA_FIN;
    }

    /** Dia (Y-m-d) de un timestamp en hora canaria. */
    public static function dia(int $timestamp): string
    {
        return self::fecha($timestamp)->format('Y-m-d');
    }

    public static function fecha(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(self::ZONA));
    }

    // ------------------------------------------------------------------
    // Del listado de cada proveedor a "conectada si / no / no se sabe"
    //
    // Cada funcion devuelve filas:
    //   ['proveedor' => ..., 'planta_id' => ..., 'nombre' => ..., 'conectada' => bool]
    // Las plantas cuyo estado no se entiende NO se devuelven: ante la duda no
    // se avisa (un correo falso de "planta caida" hace dejar de leerlos).
    // ------------------------------------------------------------------

    /**
     * GoodWe (data.list). El status es el PEOR de sus inversores (GoodWeEstado):
     * solo 'disconnected' es una planta caida; con un inversor vivo es una
     * caida parcial y ya sale en las alertas normales.
     */
    public static function estadosGoodWe(array $respuesta): array
    {
        $filas = [];
        foreach (($respuesta['data']['list'] ?? []) as $p) {
            if (!is_array($p) || empty($p['powerstation_id'])) { continue; }
            $estado = GoodWeEstado::dePlanta($p['status'] ?? null, $p['pac'] ?? 0);
            if ($estado === 'unknown') { continue; }
            $filas[] = self::fila('goodwe', $p['powerstation_id'], $p['stationname'] ?? '', $estado !== 'disconnected');
        }
        return $filas;
    }

    /**
     * Victron (records). VictronLogica ya decide: sin datos desde hace mas de
     * una hora = 'disconnected'. Los equipos Victron no se apagan de noche
     * (van con bateria), asi que aqui el dato es fiable.
     */
    public static function estadosVictron(array $respuesta, int $ahora): array
    {
        $filas = [];
        foreach (($respuesta['records'] ?? []) as $p) {
            if (!is_array($p) || empty($p['idSite'])) { continue; }
            $estado = VictronLogica::datosListado($p, $ahora)['status'];
            $filas[] = self::fila('victronenergy', $p['idSite'], $p['name'] ?? '', $estado !== 'disconnected');
        }
        return $filas;
    }

    /** Sungrow (result_data.pageList). ps_status: 1 = comunica, 0 = sin conexion. */
    public static function estadosSungrow(array $respuesta): array
    {
        $filas = [];
        foreach (($respuesta['result_data']['pageList'] ?? []) as $p) {
            if (!is_array($p) || empty($p['ps_id']) || !isset($p['ps_status'])) { continue; }
            $codigo = (string) $p['ps_status'];
            if ($codigo !== '0' && $codigo !== '1') { continue; }
            $filas[] = self::fila('sungrow', $p['ps_id'], $p['ps_name'] ?? '', $codigo === '1');
        }
        return $filas;
    }

    /**
     * Sigenergy (data[]). status en texto: "Disconnection"/"Offline" es caida;
     * cualquier otro estado conocido (normal, averia, espera) significa que la
     * planta habla con la nube.
     */
    public static function estadosSigenergy(array $respuesta): array
    {
        $caida = ['disconnection', 'disconnected', 'offline'];
        $comunica = ['normal', 'ongrid', 'on_grid', 'running', 'faulty', 'fault', 'error', 'alarm', 'waiting', 'standby'];

        $filas = [];
        foreach (($respuesta['data'] ?? []) as $p) {
            if (!is_array($p) || empty($p['systemId'])) { continue; }
            $s = strtolower(trim((string) ($p['status'] ?? '')));
            if (in_array($s, $caida, true)) {
                $filas[] = self::fila('sigenergy', $p['systemId'], $p['systemName'] ?? '', false);
            } elseif (in_array($s, $comunica, true)) {
                $filas[] = self::fila('sigenergy', $p['systemId'], $p['systemName'] ?? '', true);
            }
        }
        return $filas;
    }

    /**
     * SolarEdge (sites.site[]). Su `status` es administrativo (Active/Pending),
     * no dice si comunica. Lo que sirve es `lastUpdateTime`, el ultimo dato
     * recibido. El listado lo da como fecha sin hora ("2026-12-18"), asi que
     * solo se puede saber "no ha mandado nada HOY"; si viniera con hora, mas
     * de una hora sin datos cuenta como caida (la misma regla que Victron).
     *
     * Para saberlo al minuto haria falta una peticion por planta, y SolarEdge
     * limita a 300 peticiones al dia: no compensa.
     */
    public static function estadosSolarEdge(array $respuesta, int $ahora): array
    {
        $filas = [];
        foreach (($respuesta['sites']['site'] ?? []) as $p) {
            if (!is_array($p) || empty($p['id'])) { continue; }
            // Pendiente de puesta en marcha o dada de baja: no se espera que comunique.
            if (($p['status'] ?? 'Active') !== 'Active') { continue; }

            $ultimo = trim((string) ($p['lastUpdateTime'] ?? ''));
            if ($ultimo === '') { continue; }

            try {
                $zona = new DateTimeZone(self::ZONA);
                if (strlen($ultimo) === 10) {
                    $conectada = $ultimo >= self::dia($ahora);
                } else {
                    $ts = (new DateTimeImmutable($ultimo, $zona))->getTimestamp();
                    $conectada = ($ahora - $ts) <= 3600;
                }
            } catch (Throwable $e) {
                continue;
            }

            $filas[] = self::fila('solaredge', $p['id'], $p['name'] ?? '', $conectada);
        }
        return $filas;
    }

    // ------------------------------------------------------------------
    // Decision
    // ------------------------------------------------------------------

    /**
     * Quita las plantas caidas de los proveedores que parecen caidos ellos.
     *
     * Devuelve [filas que quedan, proveedores descartados]. Las plantas de un
     * proveedor descartado que SI comunican se quedan: que vuelvan sigue
     * siendo una buena noticia.
     */
    public static function sinCaidasDeProveedor(array $estados): array
    {
        $total = [];
        $caidas = [];
        foreach ($estados as $e) {
            $total[$e['proveedor']] = ($total[$e['proveedor']] ?? 0) + 1;
            if (!$e['conectada']) {
                $caidas[$e['proveedor']] = ($caidas[$e['proveedor']] ?? 0) + 1;
            }
        }

        $descartados = [];
        foreach ($caidas as $proveedor => $n) {
            if ($n >= self::MIN_PLANTAS_CAIDA_PROVEEDOR && $n / $total[$proveedor] > self::FRACCION_CAIDA_PROVEEDOR) {
                $descartados[] = $proveedor;
            }
        }

        $quedan = array_values(array_filter(
            $estados,
            fn($e) => $e['conectada'] || !in_array($e['proveedor'], $descartados, true)
        ));
        return [$quedan, $descartados];
    }

    /**
     * Que hacer en esta pasada.
     *
     * @param array $estados   filas de estados*() (ya sin caidas de proveedor)
     * @param array $guardadas lo que hay en la tabla plantas_sin_conexion, por
     *                         clave(): ['desde' => timestamp, 'avisada' => bool, 'nombre' => ...]
     * @param int   $ahora     timestamp de la pasada (se llama solo de dia)
     *
     * Devuelve cinco listas:
     *   empezar       caidas nuevas: guardar con desde = ahora
     *   reiniciar     caidas de otro dia sin avisar: desde = ahora (la noche no cuenta)
     *   avisar        llevan MINUTOS_SIN_CONEXION: avisar y marcar
     *   reconectadas  ya avisadas que vuelven: avisar y borrar
     *   olvidar       vuelven sin haber llegado a avisarse: borrar sin decir nada
     *
     * @return array{empezar: array, reiniciar: array, avisar: array, reconectadas: array, olvidar: array}
     */
    public static function decidir(array $estados, array $guardadas, int $ahora): array
    {
        $r = ['empezar' => [], 'reiniciar' => [], 'avisar' => [], 'reconectadas' => [], 'olvidar' => []];
        $hoy = self::dia($ahora);

        foreach ($estados as $e) {
            $clave = self::clave($e['proveedor'], $e['planta_id']);
            $guardada = $guardadas[$clave] ?? null;

            if ($e['conectada']) {
                if ($guardada === null) { continue; }
                if ($guardada['avisada']) {
                    $r['reconectadas'][] = $e + ['desde' => $guardada['desde']];
                } else {
                    $r['olvidar'][] = $e;
                }
                continue;
            }

            // Sin conexion.
            if ($guardada === null) {
                $r['empezar'][] = $e;
                continue;
            }
            if ($guardada['avisada']) {
                continue; // ya se aviso de esta caida
            }
            if (self::dia($guardada['desde']) !== $hoy) {
                $r['reiniciar'][] = $e;
                continue;
            }
            if ($ahora - $guardada['desde'] >= self::MINUTOS_SIN_CONEXION * 60) {
                $r['avisar'][] = $e + ['desde' => $guardada['desde']];
            }
        }

        return $r;
    }

    public static function clave(string $proveedor, string $plantaId): string
    {
        return $proveedor . '|' . $plantaId;
    }

    private static function fila(string $proveedor, $id, $nombre, bool $conectada): array
    {
        $id = (string) $id;
        $nombre = trim((string) $nombre);
        return [
            'proveedor' => $proveedor,
            'planta_id' => $id,
            'nombre'    => $nombre !== '' ? $nombre : $id,
            'conectada' => $conectada,
        ];
    }
}
