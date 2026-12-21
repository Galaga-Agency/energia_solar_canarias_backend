<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/services/GoodWeEstado.php';
require_once __DIR__ . '/../app/services/VictronLogica.php';
require_once __DIR__ . '/../app/services/PlantasSinConexion.php';

/**
 * Aviso "planta sin conexion" (pedido por ESC, diciembre 2026): solo de dia,
 * tras dos horas seguidas, una vez por caida, y nunca por una caida del
 * proveedor entero. Sin red ni BD: listados de ejemplo con la forma real.
 */
class PlantasSinConexionTest extends TestCase
{
    /** Timestamp de una hora canaria concreta (diciembre: UTC+0). */
    private static function a(string $fechaHora): int
    {
        return (new DateTimeImmutable($fechaHora, new DateTimeZone('Atlantic/Canary')))->getTimestamp();
    }

    private static function caida(string $id, string $proveedor = 'goodwe'): array
    {
        return ['proveedor' => $proveedor, 'planta_id' => $id, 'nombre' => "Planta $id", 'conectada' => false];
    }

    private static function viva(string $id, string $proveedor = 'goodwe'): array
    {
        return ['proveedor' => $proveedor, 'planta_id' => $id, 'nombre' => "Planta $id", 'conectada' => true];
    }

    // --- Cuando se mira ---------------------------------------------------

    public function testSoloDeDiaEnHoraCanaria(): void
    {
        $this->assertFalse(PlantasSinConexion::esDeDia(self::a('2026-12-18 09:59')));
        $this->assertTrue(PlantasSinConexion::esDeDia(self::a('2026-12-18 10:00')));
        $this->assertTrue(PlantasSinConexion::esDeDia(self::a('2026-12-18 17:59')));
        $this->assertFalse(PlantasSinConexion::esDeDia(self::a('2026-12-18 18:00')));
        // En verano Canarias va a UTC+1: las 10:00 canarias son las 09:00 UTC.
        $this->assertTrue(PlantasSinConexion::esDeDia(self::a('2026-07-01 10:30')));
        $this->assertFalse(PlantasSinConexion::esDeDia(self::a('2026-07-01 09:30')));
    }

    // --- Lectura de cada proveedor ----------------------------------------

    public function testGoodWeSoloCaidaTotalEsSinConexion(): void
    {
        $filas = PlantasSinConexion::estadosGoodWe(['data' => ['list' => [
            ['powerstation_id' => 'a', 'stationname' => 'Caida', 'status' => -1, 'pac' => 0],
            ['powerstation_id' => 'b', 'stationname' => 'Parcial', 'status' => -1, 'pac' => 1212],
            ['powerstation_id' => 'c', 'stationname' => 'Averia', 'status' => 2, 'pac' => 0],
            ['powerstation_id' => 'd', 'stationname' => 'Rara', 'status' => 9, 'pac' => 0],
        ]]]);

        $this->assertSame(['a' => false, 'b' => true, 'c' => true], array_column($filas, 'conectada', 'planta_id'));
    }

    public function testVictronSinDatosDesdeHaceMasDeUnaHora(): void
    {
        $ahora = self::a('2026-12-18 12:00');
        $filas = PlantasSinConexion::estadosVictron(['records' => [
            ['idSite' => 1, 'name' => 'Viva', 'last_timestamp' => $ahora - 600],
            ['idSite' => 2, 'name' => 'Muerta', 'last_timestamp' => $ahora - 7200],
        ]], $ahora);

        $this->assertSame([1 => true, 2 => false], array_column($filas, 'conectada', 'planta_id'));
    }

    public function testSungrowYSigenergy(): void
    {
        $sungrow = PlantasSinConexion::estadosSungrow(['result_data' => ['pageList' => [
            ['ps_id' => 10, 'ps_name' => 'S1', 'ps_status' => 1],
            ['ps_id' => 11, 'ps_name' => 'S2', 'ps_status' => 0],
            ['ps_id' => 12, 'ps_name' => 'S3', 'ps_status' => 7],
        ]]]);
        $this->assertSame([10 => true, 11 => false], array_column($sungrow, 'conectada', 'planta_id'));

        $sigen = PlantasSinConexion::estadosSigenergy(['data' => [
            ['systemId' => 'x', 'systemName' => 'X', 'status' => 'Normal'],
            ['systemId' => 'y', 'systemName' => 'Y', 'status' => 'Disconnection'],
            ['systemId' => 'z', 'systemName' => 'Z', 'status' => 'Faulty'],
            ['systemId' => 'w', 'systemName' => 'W', 'status' => ''],
        ]]);
        $this->assertSame(['x' => true, 'y' => false, 'z' => true], array_column($sigen, 'conectada', 'planta_id'));
    }

    public function testSolarEdgePorUltimoDato(): void
    {
        $ahora = self::a('2026-12-18 12:00');
        $filas = PlantasSinConexion::estadosSolarEdge(['sites' => ['site' => [
            ['id' => 1, 'name' => 'Hoy', 'status' => 'Active', 'lastUpdateTime' => '2026-12-18'],
            ['id' => 2, 'name' => 'Ayer', 'status' => 'Active', 'lastUpdateTime' => '2026-12-17'],
            ['id' => 3, 'name' => 'Con hora, reciente', 'status' => 'Active', 'lastUpdateTime' => '2026-12-18 11:40:00'],
            ['id' => 4, 'name' => 'Con hora, vieja', 'status' => 'Active', 'lastUpdateTime' => '2026-12-18 09:00:00'],
            ['id' => 5, 'name' => 'Sin poner en marcha', 'status' => 'PendingCommunication', 'lastUpdateTime' => '2026-01-01'],
        ]]], $ahora);

        $this->assertSame([1 => true, 2 => false, 3 => true, 4 => false], array_column($filas, 'conectada', 'planta_id'));
    }

    public function testNombreVacioUsaElId(): void
    {
        $filas = PlantasSinConexion::estadosSungrow(['result_data' => ['pageList' => [
            ['ps_id' => 99, 'ps_name' => '  ', 'ps_status' => 0],
        ]]]);
        $this->assertSame('99', $filas[0]['nombre']);
    }

    // --- Caida del proveedor ----------------------------------------------

    public function testMasDeLaMitadCaidasEsElProveedor(): void
    {
        $estados = [];
        for ($i = 0; $i < 6; $i++) { $estados[] = self::caida("g$i"); }
        for ($i = 0; $i < 4; $i++) { $estados[] = self::viva("v$i"); }
        $estados[] = self::caida('s1', 'sungrow');

        [$quedan, $descartados] = PlantasSinConexion::sinCaidasDeProveedor($estados);

        $this->assertSame(['goodwe'], $descartados);
        // Las vivas de GoodWe y la caida de Sungrow se quedan.
        $this->assertCount(5, $quedan);
        $this->assertSame(['v0', 'v1', 'v2', 'v3', 's1'], array_column($quedan, 'planta_id'));
    }

    public function testPocasPlantasNoCuentanComoCaidaDelProveedor(): void
    {
        // 2 de 3 caidas: es mas de la mitad, pero muy pocas para culpar al proveedor.
        [$quedan, $descartados] = PlantasSinConexion::sinCaidasDeProveedor([
            self::caida('a'), self::caida('b'), self::viva('c'),
        ]);
        $this->assertSame([], $descartados);
        $this->assertCount(3, $quedan);
    }

    // --- Decision ---------------------------------------------------------

    public function testCaidaNuevaEmpiezaSinAvisar(): void
    {
        $d = PlantasSinConexion::decidir([self::caida('a')], [], self::a('2026-12-18 11:00'));
        $this->assertSame(['a'], array_column($d['empezar'], 'planta_id'));
        $this->assertSame([], $d['avisar']);
    }

    public function testAvisaTrasDosHorasDeDia(): void
    {
        $guardadas = ['goodwe|a' => ['desde' => self::a('2026-12-18 10:00'), 'avisada' => false, 'nombre' => 'Planta a']];

        $antes = PlantasSinConexion::decidir([self::caida('a')], $guardadas, self::a('2026-12-18 11:59'));
        $this->assertSame([], $antes['avisar']);

        $justo = PlantasSinConexion::decidir([self::caida('a')], $guardadas, self::a('2026-12-18 12:00'));
        $this->assertSame(['a'], array_column($justo['avisar'], 'planta_id'));
        $this->assertSame(self::a('2026-12-18 10:00'), $justo['avisar'][0]['desde']);
    }

    public function testSeAvisaUnaSolaVez(): void
    {
        $guardadas = ['goodwe|a' => ['desde' => self::a('2026-12-18 10:00'), 'avisada' => true, 'nombre' => 'Planta a']];
        $d = PlantasSinConexion::decidir([self::caida('a')], $guardadas, self::a('2026-12-18 15:00'));
        $this->assertSame([], $d['avisar']);
        $this->assertSame([], $d['empezar']);
    }

    public function testLaNocheNoCuenta(): void
    {
        // Cayo ayer a las 17:00 y no llego a las dos horas antes de las 18:00.
        // Esta manana sigue sin conexion: el reloj vuelve a empezar, no se
        // avisa con las horas de la noche (el inversor estaba apagado).
        $guardadas = ['goodwe|a' => ['desde' => self::a('2026-12-17 17:00'), 'avisada' => false, 'nombre' => 'Planta a']];
        $d = PlantasSinConexion::decidir([self::caida('a')], $guardadas, self::a('2026-12-18 10:00'));
        $this->assertSame([], $d['avisar']);
        $this->assertSame(['a'], array_column($d['reiniciar'], 'planta_id'));
    }

    public function testVuelveTrasElAvisoSeAvisaDeQueHaVuelto(): void
    {
        $guardadas = ['goodwe|a' => ['desde' => self::a('2026-12-18 10:00'), 'avisada' => true, 'nombre' => 'Planta a']];
        $d = PlantasSinConexion::decidir([self::viva('a')], $guardadas, self::a('2026-12-18 16:00'));
        $this->assertSame(['a'], array_column($d['reconectadas'], 'planta_id'));
        $this->assertSame([], $d['olvidar']);
    }

    public function testVuelveAntesDelAvisoSeOlvidaSinDecirNada(): void
    {
        $guardadas = ['goodwe|a' => ['desde' => self::a('2026-12-18 10:00'), 'avisada' => false, 'nombre' => 'Planta a']];
        $d = PlantasSinConexion::decidir([self::viva('a')], $guardadas, self::a('2026-12-18 11:00'));
        $this->assertSame(['a'], array_column($d['olvidar'], 'planta_id'));
        $this->assertSame([], $d['reconectadas']);
    }

    public function testPlantaQueNoApareceNoSeToca(): void
    {
        // Su proveedor no respondio en esta pasada: ni se avisa ni se da por vuelta.
        $guardadas = ['sungrow|s' => ['desde' => self::a('2026-12-18 10:00'), 'avisada' => false, 'nombre' => 'S']];
        $d = PlantasSinConexion::decidir([], $guardadas, self::a('2026-12-18 14:00'));
        foreach ($d as $lista) { $this->assertSame([], $lista); }
    }

    public function testMismoIdEnDosProveedoresSonPlantasDistintas(): void
    {
        $guardadas = ['goodwe|1' => ['desde' => self::a('2026-12-18 10:00'), 'avisada' => false, 'nombre' => 'G']];
        $d = PlantasSinConexion::decidir([self::caida('1', 'sungrow')], $guardadas, self::a('2026-12-18 13:00'));
        $this->assertSame(['1'], array_column($d['empezar'], 'planta_id'));
        $this->assertSame([], $d['avisar']);
    }
}
