-- Plantas que han dejado de comunicar (aviso "planta sin conexion").
--
-- Una fila por planta caida, mientras siga caida. Hace falta para dos cosas:
--   · contar el tiempo sin conexion: solo se avisa tras dos horas seguidas de
--     dia (ver app/services/PlantasSinConexion.php);
--   · avisar UNA vez por caida y, cuando vuelva, avisar de que ha vuelto.
-- Cuando la planta vuelve a comunicar, su fila se borra.
--
-- Las fechas van en hora canaria (Atlantic/Canary), como el resto del aviso.
CREATE TABLE IF NOT EXISTS plantas_sin_conexion (
  proveedor    VARCHAR(32)  NOT NULL,
  planta_id    VARCHAR(64)  NOT NULL,
  nombre       VARCHAR(255) NOT NULL DEFAULT '',
  desde        DATETIME     NOT NULL,
  avisada_en   DATETIME     NULL,

  PRIMARY KEY (proveedor, planta_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
