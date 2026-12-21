<?php
/**
 * Aviso "planta sin conexion": paso del cron de avisos.
 *
 * NO es un cron aparte: lo llama cron_avisos_alertas.php al final de cada
 * pasada (cada 10 minutos en produccion), para no tener que tocar el crontab
 * del VPS. Aqui solo se define la funcion.
 *
 * Las reglas (de dia, dos horas seguidas, una vez por caida, caida del
 * proveedor) estan en app/services/PlantasSinConexion.php, con sus pruebas.
 * Aqui va lo que toca red, base de datos y correo:
 *
 *   1. Solo de dia y solo cada media hora: cada vuelta pide el listado entero
 *      a los cinco proveedores, y SolarEdge limita a 300 peticiones al dia.
 *   2. Un listado por proveedor. Si un proveedor falla, sus plantas no se
 *      tocan en esta pasada (ni se avisan ni se dan por vueltas).
 *   3. Destinatarios: los ADMINISTRADORES con los avisos por correo activados
 *      en Ajustes. Nunca los clientes: asi lo pidio ESC.
 *   4. Se marca como avisado solo si el correo salio al menos a uno.
 */

require_once __DIR__ . '/../services/PlantasSinConexion.php';
require_once __DIR__ . '/../services/GoodWeEstado.php';
require_once __DIR__ . '/../services/VictronLogica.php';

/** $ahora solo se pasa en pruebas, para simular una hora concreta. */
function revisarPlantasSinConexion(mysqli $db, RegistroProveedores $registro, Correo $correo, bool $dry, ?int $ahora = null): void
{
    $ahora = $ahora ?? time();

    if (!PlantasSinConexion::esDeDia($ahora)) {
        return;
    }
    // Cada media hora (minutos :00-:09 y :30-:39), no en cada pasada de diez.
    if (((int) PlantasSinConexion::fecha($ahora)->format('i')) % 30 >= 10) {
        return;
    }

    logmsg('sin conexion: revisando plantas');

    // --- 1. Estado de todas las plantas, un listado por proveedor ---------
    $estados = [];
    $lectores = [
        'goodwe'        => fn($r) => PlantasSinConexion::estadosGoodWe($r),
        'solaredge'     => fn($r) => PlantasSinConexion::estadosSolarEdge($r, $ahora),
        'victronenergy' => fn($r) => PlantasSinConexion::estadosVictron($r, $ahora),
        'sungrow'       => fn($r) => PlantasSinConexion::estadosSungrow($r),
        'sigenergy'     => fn($r) => PlantasSinConexion::estadosSigenergy($r),
    ];
    foreach ($lectores as $clave => $leer) {
        try {
            $filas = $leer($registro->obtener($clave)->plantas());
            logmsg("  $clave: " . count($filas) . ' planta(s), '
                . count(array_filter($filas, fn($f) => !$f['conectada'])) . ' sin conexion');
            $estados = array_merge($estados, $filas);
        } catch (Throwable $e) {
            logmsg("  $clave: no responde, se salta (" . $e->getMessage() . ')');
        }
    }

    [$estados, $proveedoresCaidos] = PlantasSinConexion::sinCaidasDeProveedor($estados);
    foreach ($proveedoresCaidos as $p) {
        logmsg("  $p: mas de la mitad de sus plantas sin conexion a la vez; parece el proveedor, no se avisa");
    }

    // --- 2. Lo que ya estaba guardado ------------------------------------
    $zona = new DateTimeZone(PlantasSinConexion::ZONA);
    $guardadas = [];
    $res = $db->query("SELECT proveedor, planta_id, nombre, desde, avisada_en FROM plantas_sin_conexion");
    while ($res && ($f = $res->fetch_assoc())) {
        $guardadas[PlantasSinConexion::clave($f['proveedor'], $f['planta_id'])] = [
            'desde'   => (new DateTimeImmutable($f['desde'], $zona))->getTimestamp(),
            'avisada' => $f['avisada_en'] !== null,
            'nombre'  => $f['nombre'],
        ];
    }

    $d = PlantasSinConexion::decidir($estados, $guardadas, $ahora);
    $ahoraBd = PlantasSinConexion::fecha($ahora)->format('Y-m-d H:i:s');

    if ($dry) {
        logmsg('  DRY-RUN: ' . count($d['empezar']) . ' nueva(s), ' . count($d['avisar']) . ' a avisar, '
            . count($d['reconectadas']) . ' reconectada(s)');
        return;
    }

    // --- 3. Caidas nuevas y caidas de otro dia: el reloj empieza ahora ----
    $guardar = $db->prepare(
        "INSERT INTO plantas_sin_conexion (proveedor, planta_id, nombre, desde)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), desde = VALUES(desde)"
    );
    foreach (array_merge($d['empezar'], $d['reiniciar']) as $p) {
        $guardar->bind_param('ssss', $p['proveedor'], $p['planta_id'], $p['nombre'], $ahoraBd);
        $guardar->execute();
    }
    $guardar->close();

    // Vuelven sin haber llegado a avisarse: se borran sin decir nada.
    $borrar = $db->prepare("DELETE FROM plantas_sin_conexion WHERE proveedor = ? AND planta_id = ?");
    foreach ($d['olvidar'] as $p) {
        $borrar->bind_param('ss', $p['proveedor'], $p['planta_id']);
        $borrar->execute();
    }

    if (empty($d['avisar']) && empty($d['reconectadas'])) {
        $borrar->close();
        return;
    }

    // --- 4. Correo a los administradores ---------------------------------
    $admins = [];
    $res = $db->query(
        "SELECT u.email, u.nombre
           FROM usuarios u
     INNER JOIN preferencias_notificaciones p ON p.usuario_id = u.usuario_id
     INNER JOIN clases c ON c.clase_id = u.clase_id
          WHERE u.eliminado = 0 AND u.activo = 1
            AND p.activas = 1 AND p.email = 1
            AND LOWER(c.nombre) = 'admin'"
    );
    while ($res && ($f = $res->fetch_assoc())) { $admins[] = $f; }

    if (empty($admins)) {
        // Sin destinatarios no se marca nada: en cuanto un admin active los
        // avisos, le llegan las caidas que sigan abiertas.
        logmsg('  ' . count($d['avisar']) . ' planta(s) para avisar, pero ningun admin tiene los avisos por correo activos');
        $borrar->close();
        return;
    }

    $nombreProveedor = fn($p) => PlantasSinConexion::NOMBRES_PROVEEDOR[$p['proveedor']] ?? $p['proveedor'];
    $hoy = PlantasSinConexion::dia($ahora);
    $sinConexion = array_map(fn($p) => [
        'nombre'    => $p['nombre'],
        'proveedor' => $nombreProveedor($p),
        // "las 10:30" si es de hoy; si no, con la fecha.
        'desde'     => PlantasSinConexion::dia($p['desde']) === $hoy
            ? 'las ' . PlantasSinConexion::fecha($p['desde'])->format('H:i')
            : 'el ' . PlantasSinConexion::fecha($p['desde'])->format('d/m \a \l\a\s H:i'),
    ], $d['avisar']);
    $reconectadas = array_map(fn($p) => [
        'nombre'    => $p['nombre'],
        'proveedor' => $nombreProveedor($p),
    ], $d['reconectadas']);

    $alguno = false;
    foreach ($admins as $admin) {
        if ($correo->avisoPlantasSinConexion($admin, $sinConexion, $reconectadas)) {
            $alguno = true;
        } else {
            logmsg('  ERROR enviando el aviso de plantas sin conexion a un admin');
        }
    }

    // Solo DESPUES de un envio correcto: al reves, un fallo de SMTP
    // silenciaria la caida para siempre.
    if ($alguno) {
        $marcar = $db->prepare("UPDATE plantas_sin_conexion SET avisada_en = ? WHERE proveedor = ? AND planta_id = ?");
        foreach ($d['avisar'] as $p) {
            $marcar->bind_param('sss', $ahoraBd, $p['proveedor'], $p['planta_id']);
            $marcar->execute();
        }
        $marcar->close();

        foreach ($d['reconectadas'] as $p) {
            $borrar->bind_param('ss', $p['proveedor'], $p['planta_id']);
            $borrar->execute();
        }
        logmsg('  aviso enviado: ' . count($d['avisar']) . ' sin conexion, ' . count($d['reconectadas']) . ' reconectada(s)');
    }
    $borrar->close();
}
