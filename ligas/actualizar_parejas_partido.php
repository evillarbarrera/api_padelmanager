<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Authorization, x-authorization, X-Authorization, Content-Type");
header("Content-Type: application/json; charset=utf-8");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { exit(0); }
mysqli_report(MYSQLI_REPORT_OFF);
require_once "../db.php";

$input = json_decode(file_get_contents("php://input"), true);
$partido_id = !empty($input['partido_id']) ? (int)$input['partido_id'] : null;
$pareja1_id = array_key_exists('pareja1_id', $input) && !empty($input['pareja1_id']) ? (int)$input['pareja1_id'] : null;
$pareja2_id = array_key_exists('pareja2_id', $input) && !empty($input['pareja2_id']) ? (int)$input['pareja2_id'] : null;

if (!$partido_id) {
    echo json_encode(["success" => false, "error" => "ID de partido requerido"]);
    exit;
}

if ($pareja1_id !== null && $pareja2_id !== null && $pareja1_id === $pareja2_id) {
    echo json_encode(["success" => false, "error" => "Un partido no puede enfrentar a la misma pareja contra sí misma."]);
    exit;
}

try {
    $conn->begin_transaction();

    $stmt = $conn->prepare("SELECT id, categoria_id, es_playoff, estado, observaciones FROM liga_partidos WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $partido_id);
    $stmt->execute();
    $res = $stmt->get_result();
    $match = $res ? $res->fetch_assoc() : null;

    if (!$match) {
        throw new Exception("Partido no encontrado.");
    }

    if ($match['estado'] === 'Jugado' || $match['estado'] === 'Walkover') {
        throw new Exception("No se pueden modificar los contrincantes de un partido que ya tiene resultado cargado.");
    }

    $categoria_id = (int)$match['categoria_id'];

    // Validar que las parejas existan y pertenezcan a la misma categoría
    $getNombrePareja = function($pid) use ($conn, $categoria_id) {
        if ($pid === null) return null;
        $st = $conn->prepare("
            SELECT par.id, par.categoria_id, par.nombre_pareja,
                   u1.nombre as u1_nombre, u2.nombre as u2_nombre,
                   par.nombre_externo1, par.nombre_externo2
            FROM liga_parejas par
            LEFT JOIN usuarios u1 ON par.jugador1_id = u1.id
            LEFT JOIN usuarios u2 ON par.jugador2_id = u2.id
            WHERE par.id = ? LIMIT 1
        ");
        $st->bind_param("i", $pid);
        $st->execute();
        $r = $st->get_result();
        $row = $r ? $r->fetch_assoc() : null;
        if (!$row) {
            throw new Exception("La pareja seleccionada (ID $pid) no existe.");
        }
        if ($categoria_id > 0 && (int)$row['categoria_id'] !== $categoria_id) {
            throw new Exception("La pareja seleccionada no pertenece a esta categoría.");
        }
        if (!empty($row['nombre_pareja'])) {
            return $row['nombre_pareja'];
        }
        $n1 = $row['u1_nombre'] ?: ($row['nombre_externo1'] ?: 'Jugador 1');
        $n2 = $row['u2_nombre'] ?: ($row['nombre_externo2'] ?: 'Jugador 2');
        return "$n1 / $n2";
    };

    $nombre1 = $getNombrePareja($pareja1_id);
    $nombre2 = $getNombrePareja($pareja2_id);

    $obs = !empty($match['observaciones']) ? json_decode($match['observaciones'], true) : [];
    if (!is_array($obs)) $obs = [];

    if ($pareja1_id !== null && $nombre1 !== null) {
        $obs['seed1_label'] = $nombre1;
    } elseif ($pareja1_id === null && empty($obs['seed1_label'])) {
        $obs['seed1_label'] = 'Por definir';
    }

    if ($pareja2_id !== null && $nombre2 !== null) {
        $obs['seed2_label'] = $nombre2;
    } elseif ($pareja2_id === null && empty($obs['seed2_label'])) {
        $obs['seed2_label'] = 'Por definir';
    }

    $obsJson = json_encode($obs, JSON_UNESCAPED_UNICODE);

    $upd = $conn->prepare("UPDATE liga_partidos SET pareja1_id = ?, pareja2_id = ?, observaciones = ? WHERE id = ?");
    $upd->bind_param("iisi", $pareja1_id, $pareja2_id, $obsJson, $partido_id);
    $upd->execute();

    $conn->commit();

    echo json_encode([
        "success" => true,
        "mensaje" => "Contrincantes actualizados correctamente."
    ]);
} catch (Throwable $e) {
    if (isset($conn) && $conn) {
        @$conn->rollback();
    }
    http_response_code(200);
    echo json_encode(["success" => false, "error" => $e->getMessage()]);
}
?>
