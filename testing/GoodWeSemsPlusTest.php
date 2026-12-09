<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/services/GoodWeSemsPlus.php';

/**
 * Traduccion de SEMS+ a la forma del portal SEMS antiguo.
 *
 * Lo que se protege es el contrato con el frontend y con precioRealDelCliente():
 * `data.lines[]` con `name`, `label`, `unit` y `xy[{x, y}]`, `components.para`
 * con el id de la planta, y las ventanas de 31 dias / 12 meses / 10 años que
 * el frontend ya recorta. Las formas de SEMS+ estan copiadas de respuestas
 * reales (2026-10-15), reducidas a lo que se lee.
 */
class GoodWeSemsPlusTest extends TestCase
{
    const PLANTA = 'daf8d3b8-5b93-458a-9850-9db9f9d8f947';

    private function curva(array $puntosPorItem): array
    {
        $lista = [];
        foreach ($puntosPorItem as $item => $puntos) {
            $powerData = [];
            foreach ($puntos as $tp => $power) {
                $powerData[] = ['tp' => '2026-10-14 ' . $tp, 'power' => $power];
            }
            $lista[] = ['item' => $item, 'powerData' => $powerData];
        }
        return ['code' => '00000', 'data' => ['dataList' => $lista]];
    }

    public function testElCuerpoDeLaCurvaPideElDiaCompleto(): void
    {
        $c = GoodWeSemsPlus::cuerpoCurva(self::PLANTA, '2026-10-14');

        $this->assertSame(self::PLANTA, $c['stationId']);
        $this->assertSame(['pSystem', 'pConsum', 'pGrid'], $c['items']);
        $this->assertSame('2026-10-14 00:00:00', $c['startTime']);
        $this->assertSame('2026-10-14 23:59:59', $c['endTime']);
    }

    public function testLaCurvaSeAgrupaEnTramosDe15MinutosYEnVatios(): void
    {
        $plus = $this->curva([
            'pSystem' => ['12:00:00' => 10.0, '12:07:00' => 12.0, '12:14:00' => 14.0, '12:15:00' => 9.0],
            'pConsum' => ['12:00:00' => 4.0, '12:15:00' => 5.0],
        ]);

        $r = GoodWeSemsPlus::respuestaCurva(self::PLANTA, $plus);
        $pv = $r['data']['lines'][0];

        $this->assertSame('Producción', $pv['label']);
        $this->assertSame('W', $pv['unit']);
        $this->assertSame([['x' => '12:00', 'y' => 12000.0, 'z' => null], ['x' => '12:15', 'y' => 9000.0, 'z' => null]], $pv['xy']);
        $this->assertSame(4000.0, $r['data']['lines'][1]['xy'][0]['y']);
    }

    public function testLasHorasSinDatoNoSeEnvian(): void
    {
        // SEMS+ rellena el dia entero con null, tambien las horas que aun no han pasado.
        $plus = $this->curva(['pSystem' => ['11:00:00' => 3.0, '18:00:00' => null, '23:59:00' => null]]);

        $xs = array_column(GoodWeSemsPlus::respuestaCurva(self::PLANTA, $plus)['data']['lines'][0]['xy'], 'x');

        $this->assertSame(['11:00'], $xs);
    }

    public function testUnaSerieSinDatoEnUnTramoVaComoNullNoComoCero(): void
    {
        $plus = $this->curva(['pSystem' => ['07:00:00' => null, '08:00:00' => 1.0], 'pConsum' => ['07:00:00' => 2.0, '08:00:00' => 2.0]]);

        $pv = GoodWeSemsPlus::respuestaCurva(self::PLANTA, $plus)['data']['lines'][0];

        $this->assertNull($pv['xy'][0]['y']);
    }

    #[DataProvider('ventanas')]
    public function testLaVentanaEsLaQueDabaElPortalAntiguo($rango, string $dimension, string $desde, string $hasta): void
    {
        $c = GoodWeSemsPlus::cuerpoEstadisticas(self::PLANTA, $rango, '2026-10-15');

        $this->assertSame($dimension, $c['dimension']);
        $this->assertSame($desde, $c['startTime']);
        $this->assertSame($hasta, $c['endTime']);
    }

    public static function ventanas(): array
    {
        return [
            '31 dias' => [2, 'day', '2026-09-15 00:00:00', '2026-10-15 23:59:59'],
            '12 meses' => ['3', 'month', '2025-11-01 00:00:00', '2026-10-31 23:59:59'],
            '10 años' => ['4', 'year', '2017-01-01 00:00:00', '2026-12-31 23:59:59'],
            'palabra mes' => ['mes', 'month', '2025-11-01 00:00:00', '2026-10-31 23:59:59'],
        ];
    }

    private function estadisticas(): array
    {
        $serie = function ($valores) {
            return array_map(fn($d, $v) => ['date' => $d, 'val' => $v], array_keys($valores), $valores);
        };
        return ['code' => '00000', 'data' => [
            'production' => 473.4, 'proGrid' => 244.59, 'proGridRate' => 51.67,
            'proPurchase' => 89.26, 'proPurchaseRate' => 28.06, 'proSelfConsum' => 228.81,
            'proSelfConsumRate' => 48.33, 'proConsum' => 318.07, 'contributionRate' => 71.94,
            'dataList' => [
                ['item' => 'proSystemTotalStats', 'unit' => 'kWh', 'statisticsList' => $serie(['2026-10-12' => 136.5, '2026-10-13' => 150.123])],
                ['item' => 'proSelfConsumStats', 'unit' => 'kWh', 'statisticsList' => $serie(['2026-10-12' => 60.0, '2026-10-13' => 70.0])],
                ['item' => 'proGridStats', 'unit' => 'kWh', 'statisticsList' => $serie(['2026-10-12' => 76.5, '2026-10-13' => 80.0])],
            ],
        ]];
    }

    public function testLaGeneracionSaleComoPVGenerationParaElCalculoDeIngresos(): void
    {
        $r = GoodWeSemsPlus::respuestaEstadisticas(self::PLANTA, '3', $this->estadisticas());

        $linea = $r['data']['lines'][0];
        $this->assertSame('PVGeneration', $linea['name']);
        $this->assertSame('kWh', $linea['unit']);
        $this->assertSame([['x' => '2026-10-12', 'y' => 136.5, 'z' => null], ['x' => '2026-10-13', 'y' => 150.12, 'z' => null]], $linea['xy']);
        // precioRealDelCliente() saca de aqui el id de la planta.
        $this->assertSame(self::PLANTA, json_decode($r['components']['para'], true)['model']['Id']);
    }

    public function testUsoPersonalLlevaAutoconsumoYVertido(): void
    {
        $nombres = array_column(GoodWeSemsPlus::respuestaEstadisticas(self::PLANTA, '5', $this->estadisticas())['data']['lines'], 'name');

        $this->assertSame(['SelfUse', 'Sell'], $nombres);
    }

    public function testEstadisticasDevuelveTotalesConLaContribucionEnFraccion(): void
    {
        $m = GoodWeSemsPlus::respuestaEstadisticas(self::PLANTA, '7', $this->estadisticas())['data']['modelData'];

        $this->assertSame(473.4, $m['sum']);
        $this->assertSame(244.59, $m['sell']);
        $this->assertSame(0.7194, $m['contributionRatio']);
    }

    public function testElFlujoSeTraduceAPowerflowEnVatios(): void
    {
        $f = GoodWeSemsPlus::flujoComoPowerflow(['data' => ['pSystem' => 12.915, 'pGrid' => 6.64, 'pConsum' => 6.275]]);

        $this->assertSame('12915W', $f['pv']);
        $this->assertSame('6640W', $f['grid']);
        $this->assertSame('6275W', $f['load']);
        $this->assertArrayNotHasKey('bettery', $f, 'una planta sin bateria no debe pintar una bateria vacia');
    }

    public function testSinMedidaNoHayFlujo(): void
    {
        // Planta desconectada: SEMS+ contesta solo con pAc = 0.
        $this->assertNull(GoodWeSemsPlus::flujoComoPowerflow(['data' => ['status' => '0', 'pAc' => 0, 'flows' => []]]));
    }

    /* ── Listado, alarmas y detalle (portal antiguo cerrado el 22/10/2026) ── */

    #[DataProvider('estados')]
    public function testElEstadoDeSemsPlusSeTraduceAlCodigoAntiguo(int $semsPlus, int $antiguo): void
    {
        $this->assertSame($antiguo, GoodWeSemsPlus::estadoAntiguo($semsPlus));
    }

    public static function estados(): array
    {
        return [
            'desconectada' => [0, -1],
            'normal' => [1, 1],
            'averia' => [2, 2],
            'en espera' => [3, 0],
            'en construccion' => [11, 0],
            'desconocido' => [99, -1],
        ];
    }

    public function testLaFilaDelListadoTieneLaFormaAntiguaYLaPotenciaEnVatios(): void
    {
        $fila = GoodWeSemsPlus::plantaComoListado([
            'id' => self::PLANTA, 'name' => 'Planta', 'status' => 0, 'googleAddress' => 'Calle 1, Telde',
            'installedPower' => 9.9, 'pSystem' => 2.707, 'productionToday' => 12.5, 'productionTotal' => 4321.0,
            'powerStationTypeWeb' => 2,
        ]);
        $this->assertSame(self::PLANTA, $fila['powerstation_id']);
        $this->assertSame('Planta', $fila['stationname']);
        $this->assertSame('Calle 1, Telde', $fila['location']);
        $this->assertSame(9.9, $fila['capacity']);
        // Desconectada pero generando: -1 con pac > 0, lo que GoodWeEstado marca como parcial.
        $this->assertSame(-1, $fila['status']);
        $this->assertSame(2707.0, $fila['pac']);
        $this->assertSame(12.5, $fila['eday']);
        $this->assertSame(4321.0, $fila['etotal']);
        $this->assertNull($fila['emonth']);
        $this->assertSame('', $fila['latitude'], 'sin coordenadas: se geocodifica la direccion');
    }

    public function testLaAlarmaLlevaFechasDeTextoEnHoraDeCanariasYLaGravedadEstandar(): void
    {
        $alarma = GoodWeSemsPlus::alarmaComoAntigua([
            'warningid' => 'w1', 'stationId' => self::PLANTA, 'status' => 1,
            'happentime' => '1792677950000', 'recoverytime' => '1792678022804',
            'alarmLevel' => 'Total_FaultLevel_alarm', 'warning_code' => 'E-G3-0-12',
        ]);
        // 14:05:50 UTC = 15:05:50 en Canarias (horario de verano), el texto que leia el frontend.
        $this->assertSame('10/22/2026 15:05:50', $alarma['happentime']);
        $this->assertSame('10/22/2026 15:07:02', $alarma['recoverytime']);
        $this->assertSame('Total_FaultLevel_alarm', $alarma['standard_level']);
        $this->assertSame(self::PLANTA, $alarma['stationid']);
        $this->assertSame('E-G3-0-12', $alarma['warning_code'], 'el resto de campos se conserva');
        $this->assertSame('', GoodWeSemsPlus::alarmaComoAntigua(['recoverytime' => ''])['recoverytime']);
    }

    public function testElEstadoDelEquipoVaEnPalabrasQueEntiendeElFrontend(): void
    {
        $this->assertSame('working', GoodWeSemsPlus::equipoConEstado(['deviceType' => 'INVERTER', 'status' => 5])['status']);
        $this->assertSame('online', GoodWeSemsPlus::equipoConEstado(['deviceType' => 'SMART_METER', 'status' => 1])['status']);
        $this->assertSame('offline', GoodWeSemsPlus::equipoConEstado(['status' => 0])['status']);
        $desconocido = GoodWeSemsPlus::equipoConEstado(['status' => 42]);
        $this->assertSame(42, $desconocido['status'], 'un codigo nuevo no se inventa');
        $this->assertSame(42, $desconocido['statusSemsPlus']);
    }

    public function testElDetalleRellenaElKpiQueLeeElFrontend(): void
    {
        $datos = GoodWeSemsPlus::detalleComoAntiguo(self::PLANTA, [
            'baseInfo' => ['name' => 'Planta', 'installedPower' => 9.9],
            'addressInfo' => ['address' => 'Calle 1', 'latitude' => 28.1, 'longitude' => -15.4],
        ], ['status' => 1, 'pac' => 1500.0, 'eday' => 12.5, 'etotal' => 4321.0], 310.4);
        $this->assertSame(310.4, $datos['kpi']['month_generation']);
        $this->assertSame(1500.0, $datos['kpi']['pac']);
        $this->assertSame('EUR', $datos['kpi']['currency']);
        $this->assertNull($datos['kpi']['total_income'], 'los ingresos los calcula el backend con sus tarifas');
        $this->assertSame(28.1, $datos['info']['latitude']);
        $this->assertSame('Calle 1', $datos['info']['address']);
    }
}
