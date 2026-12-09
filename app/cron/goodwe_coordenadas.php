<?php
/**
 * Guarda la posicion exacta de TODAS las plantas GoodWe para el mapa.
 *
 * SEMS+ no da coordenadas en el listado, solo en el detalle de cada planta, y el
 * detalle ya las guarda al consultarse (GoodWeService::detalleSemsPlus). Esto lo
 * hace de una vez para las que nadie ha abierto todavia. Se puede repetir sin
 * problema: las que ya estan se sobrescriben con el mismo valor.
 *
 *   docker exec esc_backend php app/cron/goodwe_coordenadas.php      (-v: lista las que fallan)
 */
require_once __DIR__ . '/../services/GoodWeService.php';
date_default_timezone_set('Atlantic/Canary');

$goodwe = new GoodWeService();
$plantas = $goodwe->GetAllPlants()['data']['list'] ?? [];
if (!$plantas) {
    fwrite(STDERR, "GoodWe no devolvio plantas\n");
    exit(1);
}

$ok = 0;
$sinCoordenadas = 0;
$fallos = [];
foreach ($plantas as $planta) {
    // SEMS+ rechaza peticiones seguidas ("no pudo completar la consulta"): ritmo
    // lento y un reintento tras una pausa, que esto se lanza una vez y sin prisa.
    for ($intento = 0; $intento < 2; $intento++) {
        try {
            $dir = $goodwe->detalleSemsPlus($planta['powerstation_id'], $planta['location'])['data']['addressInfo'] ?? [];
            if (is_numeric($dir['latitude'] ?? null) && is_numeric($dir['longitude'] ?? null)) {
                $ok++;
            } else {
                $sinCoordenadas++;
            }
            break;
        } catch (Throwable $e) {
            if ($intento === 1) {
                $fallos[] = $planta['stationname'] . ' (' . $e->getMessage() . ')';
            } else {
                sleep(65); // la cache deja una pausa de 60 s tras un fallo
            }
        }
    }
    usleep(1500000);
}

echo count($plantas) . " plantas: $ok con posicion exacta guardada, $sinCoordenadas sin coordenadas en SEMS+, " . count($fallos) . " fallos.\n";
if (in_array('-v', $_SERVER['argv'] ?? [], true)) {
    foreach ($fallos as $fallo) {
        echo "  $fallo\n";
    }
}
