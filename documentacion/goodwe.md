# GoodWe

## Situación (22 de octubre de 2026)

GoodWe ha **cerrado** su portal antiguo, **SEMS** (`www.semsportal.com`). Al entrar sale un
aviso de *"Platform Service Discontinuation"*: *"This platform is no longer in service and no
longer supports login"*, y remite a **SEMS+** (`semsplus.goodwe.com`). El aviso está escrito
en el HTML de la página: **no hay ningún endpoint de "mantenimiento"** que consultar.

La API del portal antiguo (sin documentar, la de su app móvil) ha ido muriendo por partes:

| Qué | Endpoint del portal antiguo | Estado |
|---|---|---|
| Curva y energía | `v2/Charts/GetPlantPowerChart`, `GetChartByPlant` | `lines: null` desde el 15/10/2026 |
| **Login** | `v1/Common/CrossLogin` | **"Email or password error"** con la contraseña buena, desde el 22/10/2026 |
| Listado, detalle, equipos, alarmas | `QueryPowerStationMonitor`, `GetPlantDetailByPowerstationId`, `GetInverterAllPoint`, `GetPowerStationWariningInfoByMultiCondition` | Responden "success" pero **vacíos** |
| Flujo | `v2/PowerStation/GetPowerflow` | "system error" |

Producción no lo notó hasta el deploy del 22/10: el código anterior reutilizaba un token ya
guardado. El nuevo guarda la sesión en otra tabla, necesitó hacer login y GoodWe quedó sin
datos.

## Cómo está resuelto

**Todo va ya a SEMS+**, por su gateway `https://eu-gateway.semsportal.com/web/sems/`. Los
endpoints se sacaron del código de la web de SEMS+ y se probaron con la cuenta real:

| Qué | Endpoint SEMS+ | Notas |
|---|---|---|
| Login | `POST sems-user/api/v1/auth/cross-login` | `pwd` = Base64(MD5(contraseña)); cabecera `token` vacía firmada en `X-Signature`. Si la cuenta tuviera doble factor respondería `mfaRequired` (se registra en el log) |
| Listado | `POST sems-plant/api/portal/stations/page` | Máx. 100 por página. `status`: 0 desconectada, 1 normal, 2 avería, 3 en espera, 11 en construcción. `pSystem` en kW |
| Detalle | `GET sems-plant/api/stations/{id}` | Dirección, potencia instalada y **coordenadas** |
| Equipos | `POST sems-plant/api/web/device/station/page` | `status`: 0 offline, 5 generando, 1 conectado (contador, datalogger) |
| Alarmas | `POST sems-alarm/api/v2/alarm/page` | Máx. 20 por página. `status` 0 activas / 1 recuperadas; `startTime`/`endTime` |
| Curva de potencia | `POST sems-plant/api/v1/hems/power/statisticsAndPreV2` | Por minuto, en kW |
| Energía | `POST sems-plant/api/stations/statistics` | `dimension` day / month / year, con totales |
| Flujo | `GET sems-plant/api/stations/flow?stationId=` | kW ahora (sin batería) |

La sesión del login de SEMS+ (`client: semsPlusWeb`) vale para todos. Curiosamente, también
la aceptan los endpoints del portal antiguo, pero ya no devuelven datos.

`app/services/GoodWeSemsPlus.php` **traduce SEMS+ a la forma de respuesta del portal
antiguo**, así ni `ApiControladorService`, ni el cron de avisos, ni el frontend han cambiado:

- **Listado:** `powerstation_id`, `stationname`, `location`, `capacity`, `status` (con el
  código antiguo, que interpreta `GoodWeEstado`), `pac` en **W**, `eday`, `etotal`. No hay
  `emonth` ni coordenadas en el listado.
- **Detalle:** `info` + `kpi` (`month_generation` desde `stations/statistics`, potencia y
  producción desde el listado). Los ingresos de GoodWe no se rellenan: los de la app los
  calcula el backend con la tarifa de cada cliente.
- **Equipos:** en `data.inverterPoints`, con el `status` en palabras (`working`, `online`,
  `offline`, `fault`, `standby`) y el código original en `statusSemsPlus`.
- **Alarmas:** los campos ya tienen los nombres antiguos; se convierten las fechas de
  milisegundos a `MM/DD/YYYY HH:mm:ss` en hora de Canarias y `alarmLevel` → `standard_level`.
- **Curva, energía, estadísticas y flujo:** como antes (tramos de 15 min en W, ventanas de
  31 días / 12 meses / 10 años, `modelData`, `powerflow`).

### Coordenadas para el mapa

El listado de SEMS+ no trae coordenadas; el detalle de cada planta sí. Cada vez que se pide el
detalle, `GoodWeService::detalleSemsPlus()` guarda la posición exacta en
`geocodificacion_cache` (origen `proveedor`, no caduca) bajo la dirección del detalle **y** la
del listado (en 12 de 91 plantas SEMS+ no las escribe igual). Para rellenarlas todas de una vez:

```bash
docker exec esc_backend php app/cron/goodwe_coordenadas.php
```

Tarda ~3 minutos: SEMS+ rechaza peticiones muy seguidas, así que va a 1,5 s por planta con un
reintento. Sin esto, el mapa geocodifica la dirección (Nominatim): las primeras cargas del
listado tardan ~60 s y alguna planta caía fuera de Canarias.

## Cosas que conviene saber

- **Sesion persistida y renovacion:** `GoodWeSesionService` obtiene la sesion de
  `goodwe_sesiones`, separada por una huella de cuenta y portal. Se guarda la cabecera
  completa del login (`token`, `uid`, `timestamp`, `client`, `version`, `language`),
  sin guardar la contraseña en esa tabla. El token tambien se actualiza en
  `bearertoken` dentro de la misma transaccion para conservar la compatibilidad.
- **Caducidad:** `timestamp` es la fecha de emision de GoodWe, no una fecha de
  vencimiento. Se reutiliza la sesion hasta que SEMS+ responde `C0602` (o el portal
  antiguo `100002`). Entonces se hace login en SEMS+ con `GOODWE_ACCOUNT` y
  `GOODWE_PASSWORD`, se sustituye la sesion y se repite la consulta una sola vez.
  Si el login falla, queda en el log `GoodWe rechazo el inicio de sesion: code=...`.
- **Concurrencia:** un bloqueo MySQL por cuenta serializa las renovaciones. Tras
  obtenerlo se relee la base: si otra peticion ya sustituyo el token rechazado,
  se utiliza el nuevo sin volver a hacer login. El bloqueo se libera tambien
  cuando falla el login o la persistencia. Si falla el guardado, no se devuelve
  el token nuevo como si estuviera persistido.
- **Enfriamiento:** si GoodWe rechaza un token guardado hace menos de 60 s
  (`GoodWeSesionService::ENFRIAMIENTO_SEG`), otra instancia acaba de entrar con la misma
  cuenta. No se vuelve a hacer login (empezaría un ping-pong de logins entre entornos): se
  lanza `GoodWeSesionEnConflicto` y la caché sirve la última lectura buena.
- **Despliegue:** aplicar `2026_10_20_goodwe_sesion.sql` con el migrador habitual.
  La primera consulta crea una sesion completa si aun no existe en la tabla nueva;
  los registros antiguos de `bearertoken` no tienen el `uid` necesario para
  reconstruirla. Ese primer login puede invalidar otra instancia con la misma cuenta.

- **Una sola sesión por cuenta.** Cada login invalida el token anterior de la misma
  cuenta (`100002` en el portal antiguo, `C0602` en SEMS+). Producción, cualquier entorno
  local, Bruno o una persona en la app de GoodWe se van echando entre sí. El backend lo
  recupera solo: hace login y reintenta **una vez**. Antes reintentaba sin límite, y dos
  instancias podían quedarse en un bucle de logins.
- **Paginación:** SEMS+ devuelve como mucho 100 plantas y 20 alarmas por página aunque se
  pidan más. `GetAllPlants` y las alarmas encadenan páginas (91 plantas en octubre de 2026).
- **`GOODWE_API_KEY`** está en el `.env` pero **el código no la usa**. Es la clave de la
  OpenAPI oficial de GoodWe, que es de acceso restringido: los endpoints y la forma de
  autenticarse vienen en la documentación privada que GoodWe da con el acceso
  ([documento técnico público](https://community.goodwe.com/static/images/2024-08-20597794.pdf)).
  Con esa documentación se podría dejar de depender de APIs sin documentar.

## Cache de datos

`GoodWeService` cachea las respuestas brutas del portal en `api_cache`, antes de
traducirlas o aplicar precios y filtros de usuario. No requiere otra migracion.
La identidad incluye cuenta GoodWe (como hash), URL, metodo y todos los parametros:
planta, fechas, series, pagina, estado de alarmas, etc. No contiene contraseñas,
tokens de sesion ni JWT. Dos pestañas que necesitan las mismas estadisticas
comparten la consulta al portal aunque representen graficas diferentes.

| Datos | Validez |
|---|---|
| Potencia y flujo actual | 60 segundos |
| Alarmas | 120 segundos |
| Detalle de planta (datos fijos de SEMS+) | 3.600 segundos |
| Curvas y estadisticas con periodos abiertos | 300 segundos |
| Listado de plantas | 600 segundos |
| Inventario de equipos | 1.800 segundos |
| Curvas y estadisticas con fecha final anterior a **ayer** en Canarias | 86.400 segundos |

Ayer todavía cuenta como periodo abierto (300 s): los inversores suben datos con retraso y
GoodWe consolida durante el día siguiente.

Si falla alguna página del listado, la respuesta se marca `_cache.obsoleto` e `incompleto`
en vez de parecer completa. Si GoodWe devuelve un error en las alarmas, se responde **503**
("no disponible") y no una lista vacía, que el cliente leería como "todo correcto".

Los tiempos son una politica de la aplicacion, no cuotas oficiales de GoodWe.
Se definen en `GoodWeCachePolitica`. Los logins no se cachean como datos.

**Aislamiento:** se comparten datos brutos de la misma planta, nunca respuestas
personalizadas. El router autentica cada peticion y comprueba su permiso antes de
servir datos. Detalle, tiempo real, inventario y graficas de una planta ajena se
deniegan incluso con cache caliente. Los listados y alarmas del cliente se filtran
con sus asociaciones actuales; retirar una planta se refleja inmediatamente. Las
alarmas se limitan a asociaciones del proveedor GoodWe y sus recuentos se calculan
despues del filtro, sin exponer instalaciones ni totales de otros clientes.

**Concurrencia y fallos:** solo quien obtiene el bloqueo MySQL puede consultar al
proveedor. Los demas reutilizan el resultado o esperan al siguiente intento; un
timeout del bloqueo no dispara otra llamada. Antes del fetch se registra una pausa
de seguridad. Un fallo deja 60 segundos de pausa compartida por la misma peticion,
sin guardar errores de autenticacion o de limite como si fueran datos correctos.
El TTL empieza al completar una consulta correcta.

Si el proveedor falla, se puede usar la ultima lectura buena marcada en `_cache`
con `obsoleto`, `edad_seg` y `esperar_seg`. La edad maxima es el mayor de 15 minutos
y tres TTL para datos abiertos, o siete dias para historicos cerrados. Superada esa
edad, se devuelve indisponibilidad. La metadata tambien se conserva al traducir SEMS+.

Las lecturas durante el TTL evitan llamadas repetidas. Muchas consultas distintas
todavia pueden consumir cuota; esta cache no sustituye un limite global de la cuenta.

Para probar sin acceder a GoodWe, con el stack local arriba:

```bash
docker compose exec -T \
  -e GOODWE_URL=http://127.0.0.1:9/ \
  -e GOODWE_PLUS_URL=http://127.0.0.1:9/sems \
  -e GOODWE_LOGIN_URL=http://127.0.0.1:9/login \
  -e GOODWE_ACCOUNT=goodwe-cache-test@example.invalid \
  -e GOODWE_PASSWORD=solo-pruebas \
  app php testing/integracion/goodwe_cache.php
```

La prueba usa MySQL y HTTP locales, dos procesos y dos usuarios temporales. Comprueba
TTL, concurrencia, cache caliente ajena, retirada de acceso y filtrado de alarmas,
y elimina sus datos al terminar. Las URLs y credenciales ficticias impiden consultar
la cuenta real. Las pruebas unitarias estan en `testing/GoodWeCacheTest.php`.

## Variables

| Variable | Qué es |
|---|---|
| `GOODWE_URL` | Portal antiguo, `https://www.semsportal.com/`. Ya solo identifica la cuenta en `goodwe_sesiones` (no cambiarla: obligaría a un login nuevo) |
| `GOODWE_ACCOUNT`, `GOODWE_PASSWORD` | Cuenta de SEMS+ (la misma que tenía SEMS) |
| `GOODWE_PLUS_URL` | Opcional. Gateway de SEMS+; por defecto `https://eu-gateway.semsportal.com/web/sems/sems-plant/api` (las alarmas van al mismo gateway, servicio `sems-alarm`) |
| `GOODWE_LOGIN_URL` | Opcional. Login de SEMS+; por defecto `https://eu-gateway.semsportal.com/web/sems/sems-user/api/v1/auth/cross-login` |
| `GOODWE_API_KEY` | OpenAPI oficial. No se usa todavía. |

En producción las tres primeras están en el `docker-compose.yml` compartido del servidor
(servicio `esc_backend`), no en `backend-config/.env`.

## Probar

- **Unitarias:** `testing/GoodWeSemsPlusTest.php` (traducciones, ventanas y unidades)
  y `testing/GoodWeSesionTest.php` (persistencia entre instancias, sesion completa,
  renovacion concurrente, fallos de login y de guardado, reintentos de SEMS/SEMS+).
- **Persistencia y concurrencia con MySQL local:**
  `docker compose exec -T app php testing/integracion/goodwe_sesion.php`.
  Simula el login sin conectar con GoodWe; verifica dos procesos simultaneos,
  sustitucion, rollback (tambien con errores SQL silenciados) y primera asociacion.
  Restaura el token local y elimina los datos y restricciones de la prueba al terminar.
- **Bruno:** carpeta `bruno/GoodWe SEMS+` (login y listado de SEMS+, curva, energía, flujo y equipos).
  Recuerda que cada login de Bruno invalida el token de producción.
- **A mano:** con el admin de pruebas local, abre una planta GoodWe que esté produciendo
  y comprueba "Hoy", "Producción y consumo" (las cinco pestañas) y el flujo.
