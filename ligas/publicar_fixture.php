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
$liga_id = !empty($input['liga_id']) ? (int)$input['liga_id'] : null;
$categoria_id = !empty($input['categoria_id']) ? (int)$input['categoria_id'] : null;
$tipo = isset($input['tipo']) ? strtolower(trim((string)$input['tipo'])) : 'fixture'; // 'fixture' | 'playoffs' | 'ambos'
$publicar = array_key_exists('publicar', $input) ? ((bool)$input['publicar'] ? 1 : 0) : 1;
$notificar = array_key_exists('notificar', $input) ? (bool)$input['notificar'] : ($publicar === 1);

if (!$liga_id && !$categoria_id) {
    echo json_encode(["success" => false, "error" => "ID de liga o categoría requerido"]);
    exit;
}

if (!in_array($tipo, ['fixture', 'playoffs', 'ambos'], true)) {
    $tipo = 'fixture';
}

try {
    // Asegurar columnas de publicación en liga_categorias
    $chk1 = @$conn->query("SHOW COLUMNS FROM liga_categorias LIKE 'fixture_publicado'");
    if ($chk1 && $chk1->num_rows == 0) {
        @$conn->query("ALTER TABLE liga_categorias ADD `fixture_publicado` TINYINT(1) NOT NULL DEFAULT 1");
    }
    $chk2 = @$conn->query("SHOW COLUMNS FROM liga_categorias LIKE 'playoffs_publicado'");
    if ($chk2 && $chk2->num_rows == 0) {
        @$conn->query("ALTER TABLE liga_categorias ADD `playoffs_publicado` TINYINT(1) NOT NULL DEFAULT 1");
    }

    $catIds = [];
    if ($categoria_id) {
        $catIds[] = $categoria_id;
    } else if ($liga_id) {
        $resCats = $conn->query("SELECT id FROM liga_categorias WHERE liga_id = $liga_id");
        if ($resCats) {
            while ($rc = $resCats->fetch_assoc()) {
                $catIds[] = (int)$rc['id'];
            }
        }
    }

    if (empty($catIds)) {
        echo json_encode(["success" => false, "error" => "No se encontraron categorías para actualizar."]);
        exit;
    }

    $catIdsStr = implode(',', $catIds);
    $updates = [];
    if ($tipo === 'fixture' || $tipo === 'ambos') {
        $updates[] = "fixture_publicado = $publicar";
    }
    if ($tipo === 'playoffs' || $tipo === 'ambos') {
        $updates[] = "playoffs_publicado = $publicar";
    }

    $conn->query("UPDATE liga_categorias SET " . implode(', ', $updates) . " WHERE id IN ($catIdsStr)");

    // Si se publican playoffs, marcar estado de la liga en 'Playoffs'
    if ($publicar === 1 && ($tipo === 'playoffs' || $tipo === 'ambos')) {
        $conn->query("UPDATE ligas l
                      JOIN liga_categorias c ON c.liga_id = l.id
                      SET l.estado = 'Playoffs'
                      WHERE c.id IN ($catIdsStr)");
    } elseif ($publicar === 1 && $tipo === 'fixture') {
        // Si estaba en Inscripción y se publica el fixture regular, pasar a 'En Curso'
        $conn->query("UPDATE ligas l
                      JOIN liga_categorias c ON c.liga_id = l.id
                      SET l.estado = 'En Curso'
                      WHERE c.id IN ($catIdsStr) AND l.estado = 'Inscripción'");
    }

    // Enviar notificaciones a jugadores con partidos programados si se publica y notificar=true
    $notificados = 0;
    if ($publicar === 1 && $notificar) {
        $playoffFilter = '';
        if ($tipo === 'fixture') {
            $playoffFilter = "AND COALESCE(p.es_playoff, 0) = 0";
        } elseif ($tipo === 'playoffs') {
            $playoffFilter = "AND p.es_playoff = 1";
        }

        $sqlPartidos = "SELECT DISTINCT p.id
                        FROM liga_partidos p
                        LEFT JOIN liga_parejas par1 ON p.pareja1_id = par1.id
                        WHERE (p.categoria_id IN ($catIdsStr) OR par1.categoria_id IN ($catIdsStr))
                          $playoffFilter
                          AND p.cancha_id IS NOT NULL
                          AND p.fecha_hora IS NOT NULL
                          AND p.fecha_hora > '2000-01-01 00:00:00'
                          AND p.estado = 'Programado'
                          AND p.pareja1_id IS NOT NULL
                          AND p.pareja2_id IS NOT NULL";
        $resPart = $conn->query($sqlPartidos);
        if ($resPart && $resPart->num_rows > 0) {
            try {
                require_once __DIR__ . '/notificaciones_liga.php';
                while ($rowP = $resPart->fetch_assoc()) {
                    notificarPartidoLiga($conn, (int)$rowP['id'], 'programado');
                    $notificados++;
                }
            } catch (Throwable $eNotif) {
                error_log("Error notificando al publicar fixture: " . $eNotif->getMessage());
            }
        }
    }

    $etiqueta = $tipo === 'playoffs' ? 'Fase Final (Playoffs)' : ($tipo === 'ambos' ? 'Fixture y Fase Final' : 'Fixture');
    if ($publicar === 1) {
        $msg = "¡$etiqueta publicado! Ya es visible para todos los jugadores.";
        if ($notificar && $notificados > 0) {
            $msg .= " Se notificó a los jugadores de $notificados partido(s) programado(s).";
        }
    } else {
        $msg = "$etiqueta pasado a modo Borrador (privado). Los jugadores dejarán de verlo hasta que vuelvas a publicarlo.";
    }

    echo json_encode([
        "success" => true,
        "publicado" => ($publicar === 1),
        "tipo" => $tipo,
        "categorias_actualizadas" => count($catIds),
        "notificados" => $notificados,
        "mensaje" => $msg
    ]);
} catch (Throwable $e) {
    http_response_code(200);
    echo json_encode(["success" => false, "error" => $e->getMessage()]);
}
?>
