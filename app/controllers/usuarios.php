<?php

require_once __DIR__ . "/../models/usuarios.php";
require_once __DIR__ . "/../utils/respuesta.php";
require_once __DIR__ . "/../middlewares/autenticacion.php";
require_once __DIR__ . "/../controllers/LogsController.php";
require_once __DIR__ . "/../services/ZohoService.php";


class UsuariosController
{
    private $usuarios;

    function __construct()
    {
        $this->usuarios = new Usuarios;
    }
    //Relaciona un id de una planta de un proveedor al id de la planta del usuario
    public function relacionarUsers($idUsuario, $idPlanta, $idProveedor)
    {
        // Crear una instancia del controlador de logs
        $logsController = new LogsController();
        // Instanciar el objeto de acceso a la base de datos
        $usuariosDB = new UsuariosDB();
        $user = $usuariosDB->getAdmin($idUsuario);
        if ($user == true) {
            $logsController->registrarLog(Logs::WARNING, "no se a podido relacionar un usuario");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "No puedes asociar una planta a un usuario admin el usuario admin tiene acceso a todas las plantas";
            http_response_code(400);
            echo json_encode($respuesta);
            return;
        }
        if (!$usuariosDB->verificarEstadoUsuario($idUsuario)) {
            $logsController->registrarLog(Logs::WARNING, "El usuario que se intenta relacionar no existe en la base de datos o a sido eliminado");
            $respuesta = new Respuesta();
            $respuesta->_404();
            $respuesta->message = "El usuario que se intenta relacionar no existe en la base de datos o a sido eliminado";
            http_response_code(404);
            echo json_encode($respuesta);
            return;
        }
        if ($usuariosDB->comprobarUsuarioAsociadoPlanta($idUsuario, $idPlanta, $idProveedor)) {
            $logsController->registrarLog(Logs::WARNING, "El usuario que se intenta relacionar ya esta relacionado con esa misma planta");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "El usuario que se intenta relacionar ya esta relacionado con esa misma planta";
            http_response_code(400);
            echo json_encode($respuesta);
            return;
        }
        $usuario = $usuariosDB->relacionarUsers($idPlanta, $idUsuario, $idProveedor);

        if ($usuario != false) {
            $logsController->registrarLog(Logs::POST, "El usuario se a relacionado con la planta correctamente");
            $respuesta = new Respuesta();
            $respuesta->success($usuario);
            http_response_code($respuesta->code);
            echo json_encode($respuesta);
        } else {
            $logsController->registrarLog(Logs::WARNING, "Error al realizar la operación");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "Error al realizar la operación";
            http_response_code(400);
            echo json_encode($respuesta);
        }
    }

    // $idUsuario admite null (desrelaciona la planta de todos los usuarios), pero no
    // puede llevar valor por defecto: va delante de parametros obligatorios.
    public function desrelacionarUsers($idUsuario, $idPlanta, $idProveedor)
    {
        // Crear una instancia del controlador de logs
        $logsController = new LogsController();
        // Instanciar el objeto de acceso a la base de datos
        $usuariosDB = new UsuariosDB();
        $user = $usuariosDB->getAdmin($idUsuario);
        if ($user == true) {
            $logsController->registrarLog(Logs::WARNING, "no se a podido desrelacionar un usuario");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "No puedes desrelacionar una planta a un usuario admin el usuario admin tiene acceso a todas las plantas";
            http_response_code(400);
            echo json_encode($respuesta);
            return;
        }
        /*
        Comprobar que el usuario existe en la base de datos, en caso de zoho no es necesario y tampoco con el nuevo flujo solo 1 planta tiene 1 usuario
        if (!$usuariosDB->verificarEstadoUsuario($idUsuario)) {
            $logsController->registrarLog(Logs::WARNING, "El usuario que se intenta desrelacionar no existe en la base de datos o a sido eliminado");
            $respuesta = new Respuesta();
            $respuesta->_404();
            $respuesta->message = "El usuario que se intenta desrelacionar no existe en la base de datos o a sido eliminado";
            http_response_code(404);
            echo json_encode($respuesta);
            return;
        }
        */
        if ($usuariosDB->comprobarUsuarioAsociadoPlanta($idUsuario, $idPlanta, $idProveedor)) {

            $usuario = $usuariosDB->desrelacionarUsers($idPlanta, $idUsuario, $idProveedor);

            if ($usuario != false) {
                $logsController->registrarLog(Logs::DELETE, "El usuario se a desrelacionado con la planta correctamente");
                $respuesta = new Respuesta();
                $respuesta->success($usuario);
                http_response_code($respuesta->code);
                echo json_encode($respuesta);
                return;
            } else {
                $logsController->registrarLog(Logs::WARNING, "Error al realizar la operación");
                $respuesta = new Respuesta();
                $respuesta->_400();
                $respuesta->message = "Error al realizar la operación";
                http_response_code(400);
                echo json_encode($respuesta);
                return;
            }
        } else {
            $logsController->registrarLog(Logs::WARNING, "El usuario que se intenta desrelacionar no esta relacionado con esa misma planta");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "El usuario que se intenta desrelacionar no esta relacionado con esa misma planta";
            http_response_code(400);
            echo json_encode($respuesta);
            return;
        }
    }

    public function getAllUsers()
    {
        // Crear una instancia del controlador de logs
        $logsController = new LogsController();
        // Definir los valores predeterminados de paginación
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 200;

        // Instanciar el objeto de acceso a la base de datos
        $usuariosDB = new UsuariosDB();

        // Obtener usuarios con paginación
        $usuarios = $usuariosDB->getUsers($page, $limit);

        // Verificar si se obtuvo un resultado
        if ($usuarios !== false) {
            $usuarios = $this->pasarUrl($usuarios);
            $logsController->registrarLog(Logs::GET, "Se solicitan todos los usuarios");
            $paginacion = new Paginacion();
            $paginacion->success($usuarios);
            $paginacion->page = $page;
            $paginacion->limit = $limit;
            echo json_encode($paginacion);
        } else {
            $logsController->registrarLog(Logs::ERROR, "Error al obtener los usuarios");
            // Si hubo un error al obtener los usuarios
            $respuesta = new Respuesta();
            $respuesta->_500();
            $respuesta->message = "Error al obtener usuarios.";
            echo json_encode($respuesta);
        }
    }


    public function getUser($id)
    {
        // Crear una instancia del controlador de logs
        $logsController = new LogsController();
        // Instanciar el objeto de acceso a la base de datos
        $usuariosDB = new UsuariosDB();
        $usuario = $usuariosDB->getUser($id);
        if ($usuario != false) {
            $usuario = $this->pasarUrl($usuario);
            $logsController->registrarLog(Logs::GET, "Se solicita su mismo usuario");
            //quitamos la contraseña hasheada para enviar los datos
            if (isset($usuario[0]['password_hash'])) {
                unset($usuario[0]['password_hash']);
            }
            $respuesta = new Respuesta();
            $respuesta->success($usuario);
            http_response_code($respuesta->code);
            echo json_encode($respuesta);
        } else {
            $logsController->registrarLog(Logs::WARNING, "Error al realizar la operación obtener su usuario");
            $respuesta = new Respuesta();
            $respuesta->_404();
            $respuesta->message = "Error al obtener el usuario.";
            echo json_encode($respuesta);
        }
    }

    public function crearUser()
    {
        // Crear una instancia del servicio de Zoho
        $zohoService = new ZohoService();

        // Crear una instancia del controlador de logs
        $logsController = new LogsController();

        // Obtener el JSON desde el cuerpo de la solicitud
        $postBody = file_get_contents("php://input");

        $data = json_decode($postBody, true); // Decodificar el JSON en un array asociativo

        // Log: Solicitud recibida
        $logsController->registrarLog(Logs::INFO, "Solicitud recibida para crear un usuario. Datos: ");

        // Validar que los datos requeridos existan en el JSON
        if (!isset($data['email'], $data['clase'])) {
            $logsController->registrarLog(Logs::WARNING, "Datos incompletos en el JSON de la solicitud.");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "Datos incompletos en la solicitud, Se requiere un email y una clase.";
            echo json_encode($respuesta);
            return;
        }

        // El acceso es por enlace magico: nadie escribe ni usa esta contraseña.
        // La columna sigue siendo NOT NULL, asi que se rellena con algo aleatorio
        // y no adivinable en vez de pedirle al administrador que se invente una
        // (que acabaria siendo la misma para todos los usuarios que cree).
        //
        // 32 bytes de un CSPRNG: no hay contraseña equivalente, asi que la fila
        // no se puede usar para entrar aunque alguna ruta antigua lo intentase.
        if (!isset($data['password']) || $data['password'] === '') {
            $data['password'] = bin2hex(random_bytes(32));
            $logsController->registrarLog(Logs::INFO, "Alta sin contraseña: se genera una aleatoria (acceso por enlace magico).");
        }

        if (!isset($data['origen'])) {
            $data['origen'] = 'app';
            $data['Usuario_en_la_app'] = 'Activo';
            $logsController->registrarLog(Logs::INFO, "Origen no especificado, se asigna 'app' como valor por defecto.");
        }

        // Instancia de la base de datos
        $usuariosDB = new UsuariosDB();

        // Verificar si la clase existe
        if (!$usuariosDB->comprobarClaseExiste($data['clase'])) {
            $logsController->registrarLog(Logs::WARNING, "Clase inválida: El administrador intentó registrar un usuario con una clase inexistente.");
            $respuesta = new Respuesta();
            $respuesta->_400();
            $respuesta->message = "El nombre de la clase no existe.";
            echo json_encode($respuesta);
            return;
        }

        // Log: Clase verificada
        $logsController->registrarLog(Logs::INFO, "Clase verificada: {$data['clase']}.");

        // Verificar si el email ya está registrado
        if ($usuariosDB->comprobarUsuario($data['email'])) {
            $logsController->registrarLog(Logs::WARNING, "Intento de creación con email existente: {$data['email']}");
            $respuesta = new Respuesta();
            $respuesta->_409(['motivo' => 'email_registrado']);
            $respuesta->message = "El email ya está registrado.";
            echo json_encode($respuesta);
            return;
        }

        // Función para obtener el ID del usuario activo
        $authMiddleware = new Autenticacion();
        $idUser = $authMiddleware->obtenerIdUsuarioActivo();

        // Log: Usuario autenticado
        $logsController->registrarLog(Logs::INFO, "Usuario autenticado. ID del usuario activo: {$idUser}");

        // A partir de aqui se escribe: o se crea todo, o no se crea nada.
        //
        // Antes el usuario se guardaba aqui y Zoho se llamaba despues. Si Zoho fallaba
        // se devolvia un 500, pero el usuario YA estaba en la base: la API decia que no
        // y al recargar aparecia. Y al reintentarlo daba "el email ya esta registrado",
        // que es la unica pista que quedaba de que se habia creado a medias.
        //
        // Con la transaccion, el insert solo queda firme si Zoho tambien acepta. Las
        // tablas son InnoDB y Conexion es un singleton, asi que esto envuelve de verdad
        // lo que hace UsuariosDB: comparten la misma conexion mysqli.
        //
        // Si el script muere por lo que sea sin llegar al commit, MySQL deshace la
        // transaccion al cerrarse la conexion. El fallo es hacia "no se creo", que es
        // el lado seguro: es preferible reintentar a tener un usuario fantasma.
        $conn = Conexion::getInstance()->getConexion();
        $conn->begin_transaction();

        // Si el cliente ya existia pero estaba dado de baja, se le quita el borrado
        // logico en vez de crear una fila nueva: es el mismo cliente volviendo. Su JWT
        // lleva dentro el id y el email y vive 180 dias, asi que darle un usuario_id
        // nuevo le tiraria los tokens y le soltaria las plantas asociadas.
        //
        // Se le pasa el usuario_id, no la fila. Antes se le pasaba el array entero que
        // devuelve getIdUserPorEmail() y PHP lo convertia a 1, asi que esto preguntaba
        // SIEMPRE por el usuario 1 en vez de por el cliente que tocaba. Salia bien de
        // chiripa, porque ese usuario no esta dado de baja y la respuesta coincidia con
        // la buena; el dia que lo estuviera, ningun cliente se podria recuperar.
        $idUsuarioPorEmail = $usuariosDB->getIdUserPorEmail($data['email']);
        if ($idUsuarioPorEmail && $usuariosDB->usuarioEliminado($idUsuarioPorEmail['usuario_id'])) {
            // Restaurar usuario eliminado
            $result = $usuariosDB->updateUser($idUsuarioPorEmail['usuario_id'], $data);
            $logsController->registrarLog(Logs::INFO, "Usuario eliminado encontrado, restaurado: {$data['email']}");
        } else {
            // Crear un nuevo usuario
            $result = $usuariosDB->insertUser($data);
            $logsController->registrarLog(Logs::INFO, "Nuevo usuario creado: {$data['email']}");
        }

        // Responder según el resultado.
        //
        // Antes ponia isset($result), que es SIEMPRE cierto: $result se asigna en las
        // dos ramas de arriba y, aunque insertUser() devuelva false porque el alta
        // reviento, isset(false) sigue siendo true. Asi que un alta fallida seguia por
        // aqui y acababa contestando "Usuario creado". Lo que importa es si salio bien,
        // y las dos devuelven el bool de $stmt->execute() (o false si saltan).
        //
        // Leer el id y dar el alta por buena tambien va dentro: si el INSERT fallo, el
        // usuario no esta, getIdUserPorEmail() devuelve false, y lo de fuera dejaba un
        // aviso de PHP y un log diciendo "se ha creado correctamente" de algo que no
        // existia. Si $result es false se cae al final, que deshace y contesta 500.
        if ($result) {
            // Recogemos el id del usuario nuevo
            $IdusuarioCreado = $usuariosDB->getIdUserPorEmail($data['email']);

            // Añadir el usuario_id al array de datos
            $data['usuario_id'] = $IdusuarioCreado['usuario_id'];

            // Log: Usuario creado localmente
            $logsController->registrarLog(Logs::INFO, "El usuario se ha creado correctamente en la App. ID del usuario creado: {$data['usuario_id']}");

            // Prevenir bucles infinitos si el usuario fue creado desde Zoho
            // Si el origen es 'crm' y ya existe un idApp, no intentamos re-crearlo
            if (isset($data['origen']) && $data['origen'] == 'crm') {
                if (empty($data['idApp'])) {
                    // Si no tiene idApp, actualizamos en Zoho
                    $clienteId = isset($data['id']) ? $data['id'] : null;
                    $idApp = $IdusuarioCreado['usuario_id'];
                    $resultCRM = $zohoService->actualizarId($clienteId, $idApp);

                    // Con Zoho desactivado no se escribe el idApp en el CRM, pero el alta local vale.
                    if (isset($resultCRM['error']) && $resultCRM['error'] === true && !ZohoService::desactivado()) {
                        // Error al actualizar en Zoho: se deshace el alta local.
                        $conn->rollback();
                        $logsController->registrarLog(Logs::ERROR, "Error al actualizar el cliente en Zoho: " . $resultCRM['message']);
                        $respuesta = new Respuesta();
                        $respuesta->_500();
                        $respuesta->message = "Error al actualizar el cliente en Zoho.";
                        echo json_encode($respuesta);
                        return;
                    }

                    $logsController->registrarLog(Logs::INFO, "Usuario {$data['email']} creado desde CRM, idApp actualizado en Zoho.");
                } else {
                    // Si ya tiene idApp, no hacemos nada
                    $logsController->registrarLog(Logs::INFO, "Usuario {$data['email']} creado desde CRM. No se realiza sincronización hacia Zoho.");
                }

                $conn->commit();
                $respuesta = new Respuesta();
                // Sin la contraseña: es un secreto del servidor y no tiene por
                // que salir de aqui, menos aun quedar en el log del navegador.
                $datosRespuesta = $data;
                unset($datosRespuesta['password']);
                $respuesta->success($datosRespuesta);
                $respuesta->code = 201;
                $respuesta->message = "Usuario creado localmente desde Zoho (sin sincronización hacia CRM).";
                echo json_encode($respuesta);
                return;
            }

            // Con Zoho desactivado (local y pruebas, ZOHO_DESACTIVADO=1) el alta se
            // queda en local: es la forma de crear usuarios sin tocar el CRM real.
            // En produccion esa variable no existe y se sigue por la rama normal,
            // donde un fallo de Zoho deshace el alta.
            if (ZohoService::desactivado()) {
                $conn->commit();
                $logsController->registrarLog(Logs::INFO, "Usuario {$data['email']} creado solo en local: Zoho desactivado (ZOHO_DESACTIVADO).");
                $respuesta = new Respuesta();
                $datosRespuesta = $data;
                unset($datosRespuesta['password']);
                $respuesta->success($datosRespuesta);
                $respuesta->code = 201;
                $respuesta->message = "Usuario creado. Zoho está desactivado en este entorno: no se ha creado en el CRM.";
                http_response_code(201);
                echo json_encode($respuesta);
                return;
            }

            // Crear el usuario en Zoho si no fue creado desde CRM
            $resultCRM = $zohoService->crearCliente($data);
            if (isset($resultCRM['error']) && $resultCRM['error'] === true) {
                // Zoho dijo que no: se deshace el alta local para no dejar un usuario
                // que la API acaba de dar por fallido. Sin esto, el admin veia el error,
                // reintentaba, y se topaba con "el email ya esta registrado".
                $conn->rollback();
                $logsController->registrarLog(Logs::ERROR, "Error al crear el usuario en Zoho: " . $resultCRM['message'] . " por el administrador {$idUser}");

                // Respuesta de error si la creación en Zoho falla
                $respuesta = new Respuesta();
                // El motivo viaja en data para que el frontend diga que ha pasado. Si el
                // cliente ya esta en el CRM es un conflicto (409), no un servidor caido.
                $motivo = $resultCRM['motivo'] ?? ZohoAltaCliente::NO_DISPONIBLE;
                $datosError = ['motivo' => $motivo, 'campo' => $resultCRM['campo'] ?? null];
                if ($motivo === ZohoAltaCliente::NO_DISPONIBLE) {
                    $respuesta->_500($datosError);
                    $respuesta->message = "No se ha podido guardar el cliente en Zoho. No se ha creado el usuario.";
                } else {
                    $respuesta->_409($datosError);
                    $respuesta->message = "El cliente ya existe en Zoho. No se ha creado el usuario.";
                }
                echo json_encode($respuesta);
                return;
            }

            // Los dos lados han aceptado: ahora si queda firme el alta local.
            $conn->commit();

            // Log: Usuario creado exitosamente en Zoho
            $logsController->registrarLog(Logs::INFO, empty($resultCRM['vinculado'])
                ? "Usuario creado exitosamente en Zoho: {$data['email']}"
                : "Usuario creado y enlazado a su ficha existente de Zoho: {$data['email']}");

            // Respuesta de éxito
            $respuesta = new Respuesta();
            // Sin la contraseña, por lo mismo de arriba.
            $datosRespuesta = $data;
            unset($datosRespuesta['password']);
            $respuesta->success($datosRespuesta);
            $respuesta->code = 201;
            $respuesta->message = "Usuario creado exitosamente y sincronizado con Zoho.";
            echo json_encode($respuesta);
            return;
        }

        // Ni siquiera se pudo guardar en local.
        $conn->rollback();

        // Log: Error general si no se pudo crear el usuario
        $logsController->registrarLog(Logs::ERROR, "Error al intentar crear el usuario: {$data['email']}");
        $respuesta = new Respuesta();
        $respuesta->_500();
        $respuesta->message = "Error al crear el usuario.";
        echo json_encode($respuesta);
    }


    public function actualizarUser($id)
    {
        // Crear una instancia del servicio de Zoho
        $zohoService = new ZohoService();
        // Crear una instancia del controlador de logs
        $logsController = new LogsController();
        // Obtener el JSON desde el cuerpo de la solicitud
        $postBody = file_get_contents("php://input");
        $data = json_decode($postBody, true); // Decodificar el JSON en un array asociativo
        $usuariosDB = new UsuariosDB();

        // Validar que los datos requeridos existan en el JSON
        if (isset($data)) {
            // Instancia de la base de datos
            if (isset($data['clase'])) {
                if (!$usuariosDB->comprobarClaseExiste($data['clase'])) {
                    $logsController->registrarLog(Logs::WARNING, "Error al realizar la operación actualizar los usuarios el nombre de la clase no existe");
                    $respuesta = new Respuesta();
                    $respuesta->_400();
                    $respuesta->message = "El nombre de la clase no existe";
                    http_response_code($respuesta->code);
                    echo json_encode($respuesta);
                    return;
                }
            }

            if ($usuariosDB->verificarEstadoUsuario($id)) {
                // El id viene en la URL, no en el cuerpo. actualizarCliente() busca el
                // cliente en Zoho por (idApp:equals:usuario_id), asi que sin esto la
                // sincronizacion con el CRM se quedaba sin a quien apuntar y devolvia
                // "Datos incompletos". Se fija desde la ruta, que es la fuente fiable.
                $data['usuario_id'] = $id;

                if (!isset($data['origen'])) {
                    $data['origen'] = 'app'; // Si no se especifica, establecemos el origen como 'app' por defecto
                }

                // Si el origen es 'crm', significa que proviene de Zoho
                if (isset($data['origen']) && $data['origen'] === 'crm') {
                    // Compara los datos con CRM (Zoho)
                    $resultCRM = $zohoService->obtenerCliente($id); // Método para obtener los datos del cliente en Zoho CRM
                    if (is_array($resultCRM) && isset($resultCRM['error']) && $resultCRM['error'] == true) {
                        $logsController->registrarLog(Logs::ERROR, "Error al obtener el usuario de Zoho: " . $resultCRM['message']);
                        $respuesta = new Respuesta();
                        $respuesta->_500($resultCRM);
                        $respuesta->message = "Error al obtener el usuario de Zoho.";
                        echo json_encode($respuesta);
                        return;
                    }

                    // Comparar los datos del CRM con los datos en Zoho y la base de datos
                    if ($this->compararDatosCRMConBaseDatos($resultCRM['data'], $data)) {
                        $logsController->registrarLog(Logs::INFO, "No hay cambios en Zoho, los datos ya están actualizados.");
                        $respuesta = new Respuesta();
                        $respuesta->success(true);
                        $respuesta->message = "No hay cambios en Zoho.";
                        http_response_code($respuesta->code);
                        echo json_encode($respuesta);
                        return;
                    } else {
                        // Si hay cambios, actualizar Zoho
                        // Aquí modificamos el origen a 'app' antes de enviar a Zoho para evitar bucles
                        $data['origen'] = 'app';  // Marcar explícitamente que la actualización proviene de la app


                        // Zoho es un ESPEJO, no la fuente de la verdad.
                        //
                        // Antes, si el CRM fallaba se abortaba aqui y la base de
                        // datos no se tocaba: cualquier usuario que no exista en
                        // Zoho ("No se encontro ningun cliente con el idApp") era
                        // IMPOSIBLE de editar desde la app, y el admin veia
                        // "El servidor del proveedor no responde ahora mismo".
                        // Afecta a toda cuenta creada antes de la integracion o
                        // dada de alta directamente en base de datos.
                        //
                        // Ahora el fallo se registra y se sigue: el dato del
                        // usuario se guarda, y la desincronizacion con el CRM
                        // queda en el log para resolverla aparte.
                        $resultUpdateCRM = $zohoService->actualizarCliente($data);
                        $zohoFallo = isset($resultUpdateCRM['error']) && $resultUpdateCRM['error'] == true;
                        if ($zohoFallo) {
                            $motivo = is_string($resultUpdateCRM['error'])
                                ? $resultUpdateCRM['error']
                                : ($resultUpdateCRM['message'] ?? 'sin detalle');
                            $logsController->registrarLog(Logs::ERROR, "Zoho no se pudo actualizar (se continua): " . $motivo);
                        }

                        // Si se actualiza Zoho, entonces actualizar también la base de datos
                        $result = $usuariosDB->updateUser($id, $data);
                        if ($result) {
                            $logsController->registrarLog(Logs::PUT, "Se actualizó el usuario en Zoho y en la base de datos " . $id);
                            $respuesta = new Respuesta();
                            $respuesta->success(true);
                            $respuesta->message = $zohoFallo
                                ? "Usuario actualizado. El CRM no se pudo sincronizar."
                                : "Usuario actualizado correctamente en Zoho y en la base de datos.";
                            http_response_code($respuesta->code);
                            echo json_encode($respuesta);
                        } else {
                            $logsController->registrarLog(Logs::ERROR, "Error al actualizar el usuario en la base de datos.");
                            $respuesta = new Respuesta();
                            $respuesta->_409();
                            $respuesta->message = "Error al actualizar el usuario en la base de datos.";
                            http_response_code($respuesta->code);
                            echo json_encode($respuesta);
                        }
                    }
                } else {
                    // Si el origen es "app" o no está especificado
                    $resultDB = $usuariosDB->getUser($id); // Obtener los datos actuales del usuario en la base de datos

                    if ($this->compararDatosBaseConCRM($resultDB, $data)) {
                        // Si los datos en la base de datos son iguales a los de Zoho, no hacer nada
                        $logsController->registrarLog(Logs::INFO, "No hay cambios en la base de datos, los datos ya están actualizados.");
                        $respuesta = new Respuesta();
                        $respuesta->success(true);
                        $respuesta->message = "No hay cambios en la base de datos.";
                        http_response_code($respuesta->code);
                        echo json_encode($respuesta);
                        return;
                    } else {
                        // Si los datos en la base de datos no coinciden con Zoho, actualizar Zoho
                        // Aquí modificamos el origen a 'app' antes de enviar a Zoho para evitar bucles
                        $data['origen'] = 'app'; // Aseguramos que el origen sea 'app' al actualizar Zoho

                        // Zoho es un ESPEJO, no la fuente de la verdad.
                        //
                        // Antes, si el CRM fallaba se abortaba aqui y la base de
                        // datos no se tocaba: cualquier usuario que no exista en
                        // Zoho ("No se encontro ningun cliente con el idApp") era
                        // IMPOSIBLE de editar desde la app, y el admin veia
                        // "El servidor del proveedor no responde ahora mismo".
                        // Afecta a toda cuenta creada antes de la integracion o
                        // dada de alta directamente en base de datos.
                        //
                        // Ahora el fallo se registra y se sigue: el dato del
                        // usuario se guarda, y la desincronizacion con el CRM
                        // queda en el log para resolverla aparte.
                        $resultUpdateCRM = $zohoService->actualizarCliente($data);
                        $zohoFallo = isset($resultUpdateCRM['error']) && $resultUpdateCRM['error'] == true;
                        if ($zohoFallo) {
                            $motivo = is_string($resultUpdateCRM['error'])
                                ? $resultUpdateCRM['error']
                                : ($resultUpdateCRM['message'] ?? 'sin detalle');
                            $logsController->registrarLog(Logs::ERROR, "Zoho no se pudo actualizar (se continua): " . $motivo);
                        }

                        // Ahora actualizar la base de datos
                        $result = $usuariosDB->updateUser($id, $data);
                        if ($result) {
                            $logsController->registrarLog(Logs::PUT, "Se actualizó el usuario en la base de datos y en Zoho " . $id);
                            $respuesta = new Respuesta();
                            $respuesta->success(true);
                            $respuesta->message = $zohoFallo
                                ? "Usuario actualizado. El CRM no se pudo sincronizar."
                                : "Usuario actualizado correctamente en la base de datos y Zoho.";
                            http_response_code($respuesta->code);
                            echo json_encode($respuesta);
                        } else {
                            $logsController->registrarLog(Logs::ERROR, "Error al actualizar el usuario en la base de datos.");
                            $respuesta = new Respuesta();
                            $respuesta->_409();
                            $respuesta->message = "Error al actualizar el usuario en la base de datos.";
                            http_response_code($respuesta->code);
                            echo json_encode($respuesta);
                        }
                    }
                }
            } else {
                $logsController->registrarLog(Logs::WARNING, "Datos incompletos en la solicitud en actualizar user.");
                // Respuesta si faltan datos en el JSON
                $respuesta = new Respuesta();
                $respuesta->_400(); // Error de solicitud
                $respuesta->message = "Datos incompletos en la solicitud.";
                http_response_code($respuesta->code);
                echo json_encode($respuesta);
            }
        } else {
            $logsController->registrarLog(Logs::WARNING, "El usuario no ha mandado cuerpo en la peticion");
            $respuesta = new Respuesta();
            $respuesta->_404(); // Error de solicitud
            $respuesta->message = "No se han mandado datos en el body";
            http_response_code($respuesta->code);
            echo json_encode($respuesta);
        }
    }

    // Método para comparar datos entre CRM y la base de datos
    private function compararDatosCRMConBaseDatos($crmData, $dbData)
    {
        // Compara los datos del CRM con los datos de la base de datos
        return $crmData == $dbData; // Lógica de comparación según el formato de los datos
    }

    // Método para comparar los datos de la base de datos con los del CRM
    private function compararDatosBaseConCRM($dbData, $crmData)
    {
        // Compara los datos de la base de datos con los del CRM
        return $dbData == $crmData; // Lógica de comparación según el formato de los datos
    }


    public function eliminarUser($id)
    {
        // Crear una instancia del servicio de Zoho
        $zohoService = new ZohoService();
        // Crear una instancia del controlador de logs
        $logsController = new LogsController();
        // Instancia de la base de datos
        $usuariosDB = new UsuariosDB();
        if ($usuariosDB->verificarEstadoUsuario($id)) {
            $logsController->registrarLog(Logs::WARNING, "El usuario " . $id . " se ha eliminado");
            // O se da de baja en los dos lados, o en ninguno.
            //
            // El borrado aqui es logico (eliminado=1) y en Zoho baja la marca de "esta
            // en la app": son las dos caras de lo mismo. Sin transaccion, el UPDATE
            // local quedaba firme antes de llamar a Zoho, asi que un fallo alli dejaba
            // al cliente de baja aqui y activo en el CRM, sin que nadie se enterara.
            $conn = Conexion::getInstance()->getConexion();
            $conn->begin_transaction();
            // Llamar a la función para realizar el borrado lógico
            $result = $usuariosDB->borrarUser($id);
        } else {
            $logsController->registrarLog(Logs::WARNING, "El usuario no se a encontrado en borrar user.");
            $respuesta = new Respuesta();
            $respuesta->_404(); // Error de solicitud
            $respuesta->message = "El usuario no se a encontrado";
            http_response_code($respuesta->code);
            echo json_encode($respuesta);
        }
        if (isset($result)) {
            if ($result) {
                /* 
                //A PETICION DEL CLIENTE SI EL USUARIO SE ELIMINA DEL LADO DE LA APLICACIÓN SEGUIRA EN CRM

                $resultCRM = $zohoService->eliminarCliente($id);
                if (isset($resultCRM['error']) && $resultCRM['error'] == true) {
                    $logsController->registrarLog(Logs::ERROR, "Error al eliminar el usuario en Zoho: " . $resultCRM['message']);
                    $respuesta = new Respuesta();
                    $respuesta->_500($resultCRM);
                    $respuesta->message = "Error al eliminar el usuario en Zoho.";
                    echo json_encode($respuesta);
                    return;
                }
                $logsController->registrarLog(Logs::DELETE, "a eliminado al usuario" . $id);
                $respuesta = new Respuesta();
                $respuesta->success($result);
                $respuesta->message = "Usuario eliminado.";
                http_response_code($respuesta->code);
                echo json_encode($respuesta);

                //VAMOS A CAMBIAR EL CAMPO DEL CRM APP CREAR CLIENTE ESTARA EN FALSE
                */

                // La baja local queda firme SIEMPRE. Zoho es un destino externo,
                // no una condicion para poder borrar en nuestra propia base.
                //
                // Antes un fallo del CRM hacia rollback y devolvia un 500, asi
                // que el usuario no se podia eliminar. Y no hacia falta que Zoho
                // estuviera caido: `appCrearClienteFalse` busca en el CRM por
                // `idApp`, y devuelve error si no encuentra nada — de modo que
                // cualquier usuario creado en la aplicacion y nunca sincronizado
                // era IMPOSIBLE de borrar. El administrador veia un 500 sin
                // ninguna forma de resolverlo.
                //
                // Es el mismo criterio que ya sigue la actualizacion de usuario
                // unas lineas mas arriba: se guarda, y se avisa de que el CRM no
                // se pudo sincronizar.
                $conn->commit();

                $resultCRM = $zohoService->appCrearClienteFalse($id);
                $crmFallo = isset($resultCRM['error']) && $resultCRM['error'];
                if ($crmFallo) {
                    // Queda en el registro para poder reconciliarlo despues: el
                    // cliente sigue marcado como activo en el CRM.
                    $logsController->registrarLog(
                        Logs::ERROR,
                        "Usuario " . $id . " eliminado en la app, pero el CRM no se pudo sincronizar: "
                            . (is_string($resultCRM['error']) ? $resultCRM['error'] : json_encode($resultCRM))
                    );
                }

                $logsController->registrarLog(Logs::DELETE, "a eliminado al usuario" . $id);
                $respuesta = new Respuesta();
                $respuesta->success($result);
                $respuesta->message = $crmFallo
                    ? "Usuario eliminado. El CRM no se pudo sincronizar."
                    : "Usuario eliminado.";
                http_response_code($respuesta->code);
                echo json_encode($respuesta);
            } else {
                $conn->rollback();
                $logsController->registrarLog(Logs::ERROR, "Error al eliminar el usuario." . $id);
                $respuesta = new Respuesta();
                $respuesta->_500();
                $respuesta->message = "Error al eliminar el usuario.";
                http_response_code($respuesta->code);
                echo json_encode($respuesta);
            }
        }
    }
    //llama a todos los usuarios relacionados con una planta
    public function getUsuariosAsociadosAPlantas($idPlanta, $nombreProveedor)
    {
        try {
            // Crear una instancia del controlador de logs
            $logsController = new LogsController();
            // Instancia de la base de datos
            $usuariosDB = new UsuariosDB();

            $result = $usuariosDB->getUsuariosAsociadosAPlantas($idPlanta, $nombreProveedor);

            if ($result != false) {
                //Verificamos que el administrador necesita las imagenes y se las pasamos codificadas
                $result = $this->pasarUrl($result);

                return $result;
            } else {
                $logsController->registrarLog(Logs::WARNING, "No se encontraron usuarios asociados a esta planta o a habido un error");
                return false;
            }
        } catch (Exception $e) {
            $logsController->registrarLog(Logs::ERROR, "Error al obtener usuarios asociados a esta planta " . $e->getMessage());
            return false;
        }
    }
    //================ Esta funcion crea una url temporal que deja visualizar las imagenes del backend ==================//
    public function pasarUrl($data)
    {
        // Verificamos si $data es un solo usuario o una lista de usuarios
        $usuarios = is_array($data) && isset($data[0]) ? $data : [$data];

        foreach ($usuarios as &$usuario) {
            if (!empty($usuario['imagen'])) {
                // Aquí recogemos solo el nombre de la imagen
                $usuario['imagen'] = explode('/', $usuario['imagen']);
                $usuario['imagen'] = end($usuario['imagen']);

                // Verificamos si la imagen existe en el sistema
                $path = __DIR__ . '/../utils/img/' . $usuario['imagen'];

                if (file_exists($path)) {
                    // Aquí usamos el método generarUrlProtegida para generar la URL de acceso
                    $imagenesController = new Imagenes();
                    // Suponemos que el ID del usuario está almacenado en $usuario['usuario_id']
                    $usuario['imagen'] = $imagenesController->generarUrlProtegida($usuario['usuario_id']);
                } else {
                    // Si la imagen no existe, podemos asignar un valor por defecto o mensaje de error
                    $usuario['imagen'] = null;
                }
            } else {
                // Si el usuario no tiene imagen, podemos asignar un valor por defecto o null
                $usuario['imagen'] = null;
            }
        }

        // Si $data era un solo usuario, devolvemos el primer elemento del array
        return is_array($data) && isset($data[0]) ? $usuarios : $usuarios[0];
    }
}

/*
//PRUEBAS
$users = new UsuariosController;
$users->getAllUsers();
*/
