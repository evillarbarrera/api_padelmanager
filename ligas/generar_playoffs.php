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
require_once "posiciones_helper.php";

$input = json_decode(file_get_contents("php://input"), true);
$categoria_id = !empty($input['categoria_id']) ? (int)$input['categoria_id'] : null;
$num_clasificados = !empty($input['num_clasificados']) ? (int)$input['num_clasificados'] : 8;
$directos_cuartos = isset($input['directos_cuartos']) ? (int)$input['directos_cuartos'] : -1;
$partidos_personalizados = isset($input['partidos_personalizados']) && is_array($input['partidos_personalizados'])
    ? $input['partidos_personalizados']
    : null;

if (!$categoria_id) {
    echo json_encode(["success" => false, "error" => "ID de categoría requerido"]);
    exit;
}

try {
    $conn->begin_transaction();

    // Asegurar que las columnas acepten NULL en llaves pendientes
    @$conn->query("ALTER TABLE liga_partidos MODIFY `pareja1_id` INT NULL DEFAULT NULL");
    @$conn->query("ALTER TABLE liga_partidos MODIFY `pareja2_id` INT NULL DEFAULT NULL");

    // 0. Recalcular posiciones de la categoría para garantizar datos 100% frescos
    recalcularPosicionesCategoria($conn, $categoria_id);

    // 1. Obtener la tabla de posiciones consolidada de la categoría
    $posList = obtenerPosicionesArray($conn, $categoria_id);
    $clasificados = [];
    foreach ($posList as $row) {
        $clasificados[] = [
            'id' => (int)$row['id'],
            'nombre' => $row['nombre_pareja'],
            'puntos' => (int)$row['puntos'],
            'dif_sets' => (int)$row['dif_sets'],
            'dif_games' => (int)$row['dif_games']
        ];
    }

    $total = count($clasificados);
    if ($total < 2) {
        throw new Exception("Se necesitan al menos 2 parejas confirmadas en la categoría para generar Playoffs.");
    }

    // Ajustar total clasificados si se pidieron más de los existentes o "todos"
    if ($num_clasificados >= 999 || $num_clasificados > $total) {
        $num_clasificados = $total;
    }

    // Validar y ajustar pases directos a la siguiente fase:
    // - Si directos_cuartos == -164: Formato "Especial Cliente 5ta" (16 parejas: 9°-16° 1ra Ronda, 5°-8° 2da Ronda, 1°-4° a Cuartos)
    // - Si directos_cuartos == -144: Formato "Especial Cliente 4ta" (14 parejas: 11°-14° Previa 1, 5°-10° Previa 2, 1°-4° a Cuartos)
    // - Si N > 16: Pases directos son a Octavos (32 - N por FIP). Los 8 partidos de Octavos se juegan hacia Cuartos.
    // - Si 9 <= N <= 16: Pases directos son a Cuartos (16 - N por FIP).
    // - Si 5 <= N <= 8: Pases directos son a Semifinales (8 - N por FIP).
    // - Si N <= 4: Semifinales / Final.
    if ($directos_cuartos === -164) {
        $num_clasificados = min(16, $total);
    } elseif ($directos_cuartos === -144) {
        $num_clasificados = min(14, $total);
    } elseif ($num_clasificados <= 8) {
        $directos_cuartos = 0;
    }

    // Limitar clasificados exactos
    $clasificados = array_slice($clasificados, 0, $num_clasificados);
    $n = count($clasificados);

    // Limpiar partidos de playoff anteriores de esta categoría
    $conn->query("DELETE FROM liga_partidos WHERE categoria_id = $categoria_id AND es_playoff = 1");

    // Asegurar columna playoffs_publicado en liga_categorias (default 1 para cuadros existentes)
    $chkPoPub = @$conn->query("SHOW COLUMNS FROM liga_categorias LIKE 'playoffs_publicado'");
    if ($chkPoPub && $chkPoPub->num_rows == 0) {
        @$conn->query("ALTER TABLE liga_categorias ADD `playoffs_publicado` TINYINT(1) NOT NULL DEFAULT 1");
    }
    $publicar_inmediato = !empty($input['publicar']) ? 1 : 0;

    // Guardar configuración en la categoría (en borrador hasta publicar)
    @$conn->query("UPDATE liga_categorias SET parejas_clasifican_playoff = $n, playoffs_publicado = $publicar_inmediato WHERE id = $categoria_id");

    $crucesDetalle = [];

    // Helper para insertar partido
    $insertMatch = function($p1_id, $p2_id, $ronda, $obs) use ($conn, $categoria_id) {
        $obsJson = is_array($obs) ? json_encode($obs, JSON_UNESCAPED_UNICODE) : $obs;
        $stmt = $conn->prepare("INSERT INTO liga_partidos (categoria_id, pareja1_id, pareja2_id, estado, es_playoff, ronda_playoff, observaciones) VALUES (?, ?, ?, 'Programado', 1, ?, ?)");
        $p1 = $p1_id ?: null;
        $p2 = $p2_id ?: null;
        $stmt->bind_param("iiiss", $categoria_id, $p1, $p2, $ronda, $obsJson);
        $stmt->execute();
        return $conn->insert_id;
    };

    if (!empty($partidos_personalizados)) {
        // ==========================================
        // MODO PERSONALIZADO: CRUCES DEFINIDOS POR EL USUARIO
        // ==========================================
        $validParejas = [];
        $resValid = $conn->query("SELECT id FROM liga_parejas WHERE categoria_id = $categoria_id");
        if ($resValid) {
            while ($vr = $resValid->fetch_assoc()) {
                $validParejas[(int)$vr['id']] = true;
            }
        }

        // Mapa de ranking para nombres consistentes
        $rankingMap = [];
        foreach ($posList as $idx => $row) {
            $pid = (int)$row['id'];
            $rankingMap[$pid] = ($idx + 1) . "º " . $row['nombre_pareja'];
        }

        $ronda_inicial = $partidos_personalizados[0]['ronda_playoff'] ?? 'Playoffs';
        $rondasPermitidas = [
            'Dieciseisavos de Final',
            'Repechaje (Play-In)',
            'Octavos de Final',
            'Cuartos de Final',
            'Semifinales',
            'Final',
            'Consolación - Semifinales',
            'Consolación - Final'
        ];

        foreach ($partidos_personalizados as $pm) {
            $p1_id = !empty($pm['pareja1_id']) ? (int)$pm['pareja1_id'] : null;
            $p2_id = !empty($pm['pareja2_id']) ? (int)$pm['pareja2_id'] : null;

            if ($p1_id !== null && !isset($validParejas[$p1_id])) {
                throw new Exception("La pareja seleccionada (ID $p1_id) no pertenece a esta categoría.");
            }
            if ($p2_id !== null && !isset($validParejas[$p2_id])) {
                throw new Exception("La pareja seleccionada (ID $p2_id) no pertenece a esta categoría.");
            }
            if ($p1_id !== null && $p2_id !== null && $p1_id === $p2_id) {
                throw new Exception("Un partido no puede enfrentar a la misma pareja contra sí misma.");
            }

            $ronda = trim((string)($pm['ronda_playoff'] ?? ''));
            if (!in_array($ronda, $rondasPermitidas, true)) {
                $ronda = 'Cuartos de Final';
            }

            $meta = isset($pm['meta_playoff']) && is_array($pm['meta_playoff']) ? $pm['meta_playoff'] : [];
            $obs = [];
            if (!empty($meta['bracket_code'])) $obs['bracket_code'] = (string)$meta['bracket_code'];
            if (!empty($meta['next_bracket'])) $obs['next_bracket'] = (string)$meta['next_bracket'];
            if (!empty($meta['next_slot'])) $obs['next_slot'] = (int)$meta['next_slot'];
            if (!empty($meta['cuadro'])) $obs['cuadro'] = (string)$meta['cuadro'];

            $s1Label = !empty($meta['seed1_label']) ? (string)$meta['seed1_label'] : ($p1_id && isset($rankingMap[$p1_id]) ? $rankingMap[$p1_id] : 'Por definir');
            $s2Label = !empty($meta['seed2_label']) ? (string)$meta['seed2_label'] : ($p2_id && isset($rankingMap[$p2_id]) ? $rankingMap[$p2_id] : 'Por definir');
            $obs['seed1_label'] = $s1Label;
            $obs['seed2_label'] = $s2Label;
            if (!empty($meta['seed1_is_bye'])) $obs['seed1_is_bye'] = true;
            if (!empty($meta['seed2_is_bye'])) $obs['seed2_is_bye'] = true;
            if (!empty($meta['fmt'])) $obs['fmt'] = (string)$meta['fmt'];

            $insertMatch($p1_id, $p2_id, $ronda, $obs);
            $crucesDetalle[] = [
                "ronda" => $ronda,
                "pareja1" => $s1Label,
                "pareja2" => $s2Label
            ];
        }

    } elseif ($directos_cuartos === -164) {
        // ==========================================
        // FORMATO ESPECIAL CLIENTE (16 parejas escalonado)
        // 1ra Ronda (9° al 16°): P1(9v16), P2(10v15), P3(11v14), P4(12v13)
        // 2da Ronda (5° al 8° vs ganadores 1ra ronda): P5(5vG4), P6(6vG3), P7(7vG2), P8(8vG1)
        // Cuartos (1° al 4° vs ganadores 2da ronda): Q1(1vG8), Q2(4vG5), Q3(3vG6), Q4(2vG7)
        // Semifinales y Final
        // ==========================================
        $ronda_inicial = "Dieciseisavos de Final";
        $getSeed = function($seedNum) use ($clasificados) {
            if (isset($clasificados[$seedNum - 1])) {
                $t = $clasificados[$seedNum - 1];
                return ['id' => $t['id'], 'nombre' => "{$seedNum}º {$t['nombre']}"];
            }
            return ['id' => null, 'nombre' => "{$seedNum}º Por definir"];
        };

        $r1Config = [
            ['code' => 'PI1', 'pNum' => 1, 'sA' => 9,  'sB' => 16, 'next' => 'PREV4'],
            ['code' => 'PI2', 'pNum' => 2, 'sA' => 10, 'sB' => 15, 'next' => 'PREV3'],
            ['code' => 'PI3', 'pNum' => 3, 'sA' => 11, 'sB' => 14, 'next' => 'PREV2'],
            ['code' => 'PI4', 'pNum' => 4, 'sA' => 12, 'sB' => 13, 'next' => 'PREV1'],
        ];
        foreach ($r1Config as $cfg) {
            $tA = $getSeed($cfg['sA']);
            $tB = $getSeed($cfg['sB']);
            $insertMatch($tA['id'], $tB['id'], 'Dieciseisavos de Final', [
                'bracket_code' => $cfg['code'],
                'next_bracket' => $cfg['next'],
                'next_slot' => 2,
                'seed1_label' => $tA['nombre'],
                'seed2_label' => $tB['nombre'],
                'fmt' => 'ec'
            ]);
            $crucesDetalle[] = [
                "ronda" => "Primera Ronda (P{$cfg['pNum']})",
                "pareja1" => $tA['nombre'],
                "pareja2" => $tB['nombre'],
                "destino" => "Avanza a 2da Ronda ({$cfg['next']})"
            ];
        }

        $r2Config = [
            ['code' => 'PREV1', 'pNum' => 5, 'seed' => 5, 'fromP' => 4, 'fromMatchup' => '12º vs 13º', 'nextQ' => 'Q2'],
            ['code' => 'PREV2', 'pNum' => 6, 'seed' => 6, 'fromP' => 3, 'fromMatchup' => '11º vs 14º', 'nextQ' => 'Q3'],
            ['code' => 'PREV3', 'pNum' => 7, 'seed' => 7, 'fromP' => 2, 'fromMatchup' => '10º vs 15º', 'nextQ' => 'Q4'],
            ['code' => 'PREV4', 'pNum' => 8, 'seed' => 8, 'fromP' => 1, 'fromMatchup' => '9º vs 16º',  'nextQ' => 'Q1'],
        ];
        foreach ($r2Config as $cfg) {
            $t = $getSeed($cfg['seed']);
            $rivalLabel = "Ganador P{$cfg['fromP']} ({$cfg['fromMatchup']})";
            $insertMatch($t['id'], null, 'Octavos de Final', [
                'bracket_code' => $cfg['code'],
                'next_bracket' => $cfg['nextQ'],
                'next_slot' => 2,
                'seed1_label' => $t['nombre'],
                'seed2_label' => $rivalLabel,
                'seed1_is_bye' => true,
                'fmt' => 'ec'
            ]);
            $crucesDetalle[] = [
                "ronda" => "Segunda Ronda (P{$cfg['pNum']})",
                "pareja1" => $t['nombre'],
                "pareja2" => $rivalLabel,
                "destino" => "Avanza a Cuartos ({$cfg['nextQ']})"
            ];
        }

        $qConfig = [
            ['code' => 'Q1', 'seed' => 1, 'fromP' => 8, 'fromSeed' => 8, 'nextS' => 'S1', 'nextSlot' => 1],
            ['code' => 'Q2', 'seed' => 4, 'fromP' => 5, 'fromSeed' => 5, 'nextS' => 'S1', 'nextSlot' => 2],
            ['code' => 'Q3', 'seed' => 3, 'fromP' => 6, 'fromSeed' => 6, 'nextS' => 'S2', 'nextSlot' => 1],
            ['code' => 'Q4', 'seed' => 2, 'fromP' => 7, 'fromSeed' => 7, 'nextS' => 'S2', 'nextSlot' => 2],
        ];
        foreach ($qConfig as $cfg) {
            $t = $getSeed($cfg['seed']);
            $gp = 9 - $cfg['fromP'];
            $rivalLabel = "Ganador P{$cfg['fromP']} ({$cfg['fromSeed']}º vs G.P{$gp})";
            $insertMatch($t['id'], null, 'Cuartos de Final', [
                'bracket_code' => $cfg['code'],
                'next_bracket' => $cfg['nextS'],
                'next_slot' => $cfg['nextSlot'],
                'seed1_label' => $t['nombre'],
                'seed2_label' => $rivalLabel,
                'seed1_is_bye' => true,
                'fmt' => 'ec'
            ]);
            $crucesDetalle[] = [
                "ronda" => "Cuartos de Final ({$cfg['code']})",
                "pareja1" => $t['nombre'],
                "pareja2" => $rivalLabel
            ];
        }

        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S1', 'next_bracket' => 'F1', 'next_slot' => 1,
            'seed1_label' => 'Ganador Cuartos 1 (Q1)', 'seed2_label' => 'Ganador Cuartos 2 (Q2)', 'fmt' => 'ec'
        ]);
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S2', 'next_bracket' => 'F1', 'next_slot' => 2,
            'seed1_label' => 'Ganador Cuartos 3 (Q3)', 'seed2_label' => 'Ganador Cuartos 4 (Q4)', 'fmt' => 'ec'
        ]);
        $insertMatch(null, null, 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => 'Ganador Semifinal 1', 'seed2_label' => 'Ganador Semifinal 2', 'fmt' => 'ec'
        ]);

    } elseif ($directos_cuartos === -144) {
        // ==========================================
        // FORMATO ESPECIAL CLIENTE 4TA (14 parejas escalonado)
        // Previa 1 (11° al 14°): Partido B (12° vs 13°), Partido A (11° vs 14°)
        // Previa 2 (5° al 10°): F (8° vs 9°), C (5° vs G.B), E (7° vs 10°), D (6° vs G.A)
        // Cuartos (1° al 4°): CF1 (1° vs G.F), CF2 (4° vs G.C), CF3 (2° vs G.E), CF4 (3° vs G.D)
        // Semifinales (CF1 vs CF2, CF3 vs CF4) y Gran Final
        // ==========================================
        $ronda_inicial = "Dieciseisavos de Final";
        $getSeed = function($seedNum) use ($clasificados) {
            if (isset($clasificados[$seedNum - 1])) {
                $t = $clasificados[$seedNum - 1];
                return ['id' => $t['id'], 'nombre' => "{$seedNum}º {$t['nombre']}"];
            }
            return ['id' => null, 'nombre' => "{$seedNum}º Por definir"];
        };

        // Previa 1 (Partido B y Partido A)
        $r1Config = [
            ['code' => 'PI2', 'label' => 'B', 'sA' => 12, 'sB' => 13, 'next' => 'PREV1'],
            ['code' => 'PI1', 'label' => 'A', 'sA' => 11, 'sB' => 14, 'next' => 'PREV2'],
        ];
        foreach ($r1Config as $cfg) {
            $tA = $getSeed($cfg['sA']);
            $tB = $getSeed($cfg['sB']);
            $insertMatch($tA['id'], $tB['id'], 'Dieciseisavos de Final', [
                'bracket_code' => $cfg['code'],
                'next_bracket' => $cfg['next'],
                'next_slot' => 2,
                'seed1_label' => $tA['nombre'],
                'seed2_label' => $tB['nombre'],
                'fmt' => 'ec14'
            ]);
            $crucesDetalle[] = [
                "ronda" => "Previa 1 (Partido {$cfg['label']})",
                "pareja1" => $tA['nombre'],
                "pareja2" => $tB['nombre'],
                "destino" => "Avanza a Previa 2 ({$cfg['next']})"
            ];
        }

        // Previa 2 (Partidos F, C, E, D alineados con CF1, CF2, CF3, CF4)
        $r2Config = [
            ['code' => 'PREV4', 'label' => 'F', 's1' => 8, 's2' => 9,    'rival' => null,                  'bye1' => false, 'nextQ' => 'Q1'],
            ['code' => 'PREV1', 'label' => 'C', 's1' => 5, 's2' => null, 'rival' => 'Ganador B (12º vs 13º)', 'bye1' => true,  'nextQ' => 'Q2'],
            ['code' => 'PREV3', 'label' => 'E', 's1' => 7, 's2' => 10,   'rival' => null,                  'bye1' => false, 'nextQ' => 'Q3'],
            ['code' => 'PREV2', 'label' => 'D', 's1' => 6, 's2' => null, 'rival' => 'Ganador A (11º vs 14º)', 'bye1' => true,  'nextQ' => 'Q4'],
        ];
        foreach ($r2Config as $cfg) {
            $t1 = $getSeed($cfg['s1']);
            $t2 = $cfg['s2'] ? $getSeed($cfg['s2']) : ['id' => null, 'nombre' => $cfg['rival']];
            $obs = [
                'bracket_code' => $cfg['code'],
                'next_bracket' => $cfg['nextQ'],
                'next_slot' => 2,
                'seed1_label' => $t1['nombre'],
                'seed2_label' => $t2['nombre'],
                'fmt' => 'ec14'
            ];
            if ($cfg['bye1']) $obs['seed1_is_bye'] = true;
            $insertMatch($t1['id'], $t2['id'], 'Octavos de Final', $obs);
            $crucesDetalle[] = [
                "ronda" => "Previa 2 (Partido {$cfg['label']})",
                "pareja1" => $t1['nombre'],
                "pareja2" => $t2['nombre'],
                "destino" => "Avanza a Cuartos ({$cfg['nextQ']})"
            ];
        }

        // Cuartos de Final (CF1, CF2, CF3, CF4)
        $qConfig = [
            ['code' => 'Q1', 'cf' => 'CF1', 'seed' => 1, 'rival' => 'Ganador F (8º vs 9º)',  'nextS' => 'S1', 'nextSlot' => 1],
            ['code' => 'Q2', 'cf' => 'CF2', 'seed' => 4, 'rival' => 'Ganador C (5º vs G.B)', 'nextS' => 'S1', 'nextSlot' => 2],
            ['code' => 'Q3', 'cf' => 'CF3', 'seed' => 2, 'rival' => 'Ganador E (7º vs 10º)', 'nextS' => 'S2', 'nextSlot' => 1],
            ['code' => 'Q4', 'cf' => 'CF4', 'seed' => 3, 'rival' => 'Ganador D (6º vs G.A)', 'nextS' => 'S2', 'nextSlot' => 2],
        ];
        foreach ($qConfig as $cfg) {
            $t = $getSeed($cfg['seed']);
            $insertMatch($t['id'], null, 'Cuartos de Final', [
                'bracket_code' => $cfg['code'],
                'next_bracket' => $cfg['nextS'],
                'next_slot' => $cfg['nextSlot'],
                'seed1_label' => $t['nombre'],
                'seed2_label' => $cfg['rival'],
                'seed1_is_bye' => true,
                'fmt' => 'ec14'
            ]);
            $crucesDetalle[] = [
                "ronda" => "Cuartos de Final ({$cfg['cf']})",
                "pareja1" => $t['nombre'],
                "pareja2" => $cfg['rival']
            ];
        }

        // Semifinales y Gran Final
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S1', 'next_bracket' => 'F1', 'next_slot' => 1,
            'seed1_label' => 'Ganador CF1', 'seed2_label' => 'Ganador CF2', 'fmt' => 'ec14'
        ]);
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S2', 'next_bracket' => 'F1', 'next_slot' => 2,
            'seed1_label' => 'Ganador CF3', 'seed2_label' => 'Ganador CF4', 'fmt' => 'ec14'
        ]);
        $insertMatch(null, null, 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => 'Ganador Semifinal 1', 'seed2_label' => 'Ganador Semifinal 2', 'fmt' => 'ec14'
        ]);

    } elseif ($n > 16) {
        // ==========================================
        // CASO 1: DIECISEISAVOS DE FINAL (17 a 32 parejas)
        // Los BYEs van DIRECTOS A OCTAVOS (nadie pasa directo a Cuartos desde 16avos)
        // ==========================================
        $ronda_inicial = "Dieciseisavos de Final";
        $fipOptimo = max(0, 32 - $n);
        $directos_octavos = ($directos_cuartos < 0) ? $fipOptimo : max((int)$directos_cuartos, $fipOptimo);
        $directos_octavos = min(15, $directos_octavos);

        $num16avos = 16 - $directos_octavos;
        $directToOctavosCount = $directos_octavos;

        $octavosEntries = [];
        for ($i = 0; $i < $directToOctavosCount; $i++) {
            $t = $clasificados[$i];
            $seedNum = $i + 1;
            $octavosEntries[] = [
                'id' => $t['id'],
                'seed' => $seedNum,
                'nombre' => "{$seedNum}º {$t['nombre']}",
                'is_playin' => false,
                'is_bye' => false // En Octavos juegan su partido regular, no llevan badge de BYE
            ];
        }

        $playInTeams = array_slice($clasificados, $directToOctavosCount, 2 * $num16avos);
        $playInMatchesCreated = [];

        for ($pIdx = 0; $pIdx < $num16avos; $pIdx++) {
            $tA = $playInTeams[$pIdx];
            $tB = $playInTeams[count($playInTeams) - 1 - $pIdx];
            $sA = $directToOctavosCount + $pIdx + 1;
            $sB = $n - $pIdx;
            $piCode = 'PI' . ($pIdx + 1);
            $octavosEntries[] = [
                'id' => null,
                'seed' => $sA,
                'nombre' => "Ganador 16avos " . ($pIdx + 1) . " ({$sA}º vs {$sB}º)",
                'is_playin' => true,
                'pi_code' => $piCode,
                'pi_label' => "{$sA}º/{$sB}º"
            ];
            $playInMatchesCreated[] = [
                'code' => $piCode,
                'p1_id' => $tA['id'],
                'p2_id' => $tB['id'],
                's1_label' => "{$sA}º {$tA['nombre']}",
                's2_label' => "{$sB}º {$tB['nombre']}",
                'next_code' => 'PREV1',
                'next_slot' => 2
            ];
        }

        $directOct = array_values(array_filter($octavosEntries, function($e) { return empty($e['is_playin']); }));
        $playInOct = array_reverse(array_values(array_filter($octavosEntries, function($e) { return !empty($e['is_playin']); })));
        $orderedOctavosSlots = array_merge($directOct, $playInOct);

        $octavosConfig = [
            ['code' => 'PREV1', 'q' => 'Q1', 'slot' => 1],
            ['code' => 'PREV2', 'q' => 'Q1', 'slot' => 2],
            ['code' => 'PREV3', 'q' => 'Q2', 'slot' => 1],
            ['code' => 'PREV4', 'q' => 'Q2', 'slot' => 2],
            ['code' => 'PREV5', 'q' => 'Q3', 'slot' => 1],
            ['code' => 'PREV6', 'q' => 'Q3', 'slot' => 2],
            ['code' => 'PREV7', 'q' => 'Q4', 'slot' => 1],
            ['code' => 'PREV8', 'q' => 'Q4', 'slot' => 2],
        ];

        $quartersMap = [
            'Q1' => ['p1_id' => null, 's1' => 'Ganador Octavos 1', 'p2_id' => null, 's2' => 'Ganador Octavos 2', 'next' => 'S1', 'slot' => 1],
            'Q2' => ['p1_id' => null, 's1' => 'Ganador Octavos 3', 'p2_id' => null, 's2' => 'Ganador Octavos 4', 'next' => 'S1', 'slot' => 2],
            'Q3' => ['p1_id' => null, 's1' => 'Ganador Octavos 5', 'p2_id' => null, 's2' => 'Ganador Octavos 6', 'next' => 'S2', 'slot' => 1],
            'Q4' => ['p1_id' => null, 's1' => 'Ganador Octavos 7', 'p2_id' => null, 's2' => 'Ganador Octavos 8', 'next' => 'S2', 'slot' => 2],
        ];

        $octavosToInsert = [];
        for ($k = 0; $k < 8; $k++) {
            $cfg = $octavosConfig[$k];
            $entry1 = $orderedOctavosSlots[$k];
            $entry2 = $orderedOctavosSlots[15 - $k];

            if (!empty($entry1['is_playin'])) {
                foreach ($playInMatchesCreated as &$pim) {
                    if ($pim['code'] === $entry1['pi_code']) { $pim['next_code'] = $cfg['code']; $pim['next_slot'] = 1; }
                }
                unset($pim);
            }
            if (!empty($entry2['is_playin'])) {
                foreach ($playInMatchesCreated as &$pim) {
                    if ($pim['code'] === $entry2['pi_code']) { $pim['next_code'] = $cfg['code']; $pim['next_slot'] = 2; }
                }
                unset($pim);
            }

            $s1Short = !empty($entry1['is_playin']) ? "16avos ({$entry1['pi_label']})" : "{$entry1['seed']}º";
            $s2Short = !empty($entry2['is_playin']) ? "16avos ({$entry2['pi_label']})" : "{$entry2['seed']}º";
            $winnerLabel = "Ganador Octavos " . ($k + 1) . " ({$s1Short} vs {$s2Short})";

            if ($cfg['slot'] === 1) {
                $quartersMap[$cfg['q']]['s1'] = $winnerLabel;
            } else {
                $quartersMap[$cfg['q']]['s2'] = $winnerLabel;
            }

            $octavosToInsert[] = [
                'p1_id' => $entry1['id'],
                'p2_id' => $entry2['id'],
                'target_q' => $cfg['q'],
                'obs' => [
                    'bracket_code' => $cfg['code'],
                    'next_bracket' => $cfg['q'],
                    'next_slot' => $cfg['slot'],
                    'seed1_label' => $entry1['nombre'],
                    'seed2_label' => $entry2['nombre'],
                    'seed1_is_bye' => !empty($entry1['is_bye']),
                    'seed2_is_bye' => !empty($entry2['is_bye'])
                ]
            ];
        }

        // Insertar partidos de Dieciseisavos
        foreach ($playInMatchesCreated as $pim) {
            $insertMatch($pim['p1_id'], $pim['p2_id'], 'Dieciseisavos de Final', [
                'bracket_code' => $pim['code'],
                'next_bracket' => $pim['next_code'],
                'next_slot' => $pim['next_slot'],
                'seed1_label' => $pim['s1_label'],
                'seed2_label' => $pim['s2_label']
            ]);
            $crucesDetalle[] = [
                "ronda" => "Dieciseisavos de Final",
                "pareja1" => $pim['s1_label'],
                "pareja2" => $pim['s2_label'],
                "destino" => "Avanza a Octavos ({$pim['next_code']})"
            ];
        }

        // Insertar partidos de Octavos
        foreach ($octavosToInsert as $oct) {
            $insertMatch($oct['p1_id'], $oct['p2_id'], 'Octavos de Final', $oct['obs']);
            $crucesDetalle[] = [
                "ronda" => "Octavos de Final",
                "pareja1" => $oct['obs']['seed1_label'],
                "pareja2" => $oct['obs']['seed2_label'],
                "destino" => "Avanza a Cuartos ({$oct['target_q']})"
            ];
        }

        // Insertar los 4 Cuartos de Final (Q1, Q2, Q3, Q4)
        foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $qCode) {
            $qm = $quartersMap[$qCode];
            $insertMatch(null, null, 'Cuartos de Final', [
                'bracket_code' => $qCode,
                'next_bracket' => $qm['next'],
                'next_slot' => $qm['slot'],
                'seed1_label' => $qm['s1'],
                'seed2_label' => $qm['s2']
            ]);
            $crucesDetalle[] = [
                "ronda" => "Cuartos de Final ($qCode)",
                "pareja1" => $qm['s1'],
                "pareja2" => $qm['s2']
            ];
        }

        // Semifinales y Final
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S1', 'next_bracket' => 'F1', 'next_slot' => 1,
            'seed1_label' => 'Ganador Cuartos 1', 'seed2_label' => 'Ganador Cuartos 2'
        ]);
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S2', 'next_bracket' => 'F1', 'next_slot' => 2,
            'seed1_label' => 'Ganador Cuartos 3', 'seed2_label' => 'Ganador Cuartos 4'
        ]);
        $insertMatch(null, null, 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => 'Ganador Semifinal 1', 'seed2_label' => 'Ganador Semifinal 2'
        ]);

    } elseif ($n > 8) {
        // ==========================================
        // CASO 2: OCTAVOS DE FINAL (9 a 16 parejas)
        // Los BYEs van DIRECTOS A CUARTOS (4tos)
        // ==========================================
        $ronda_inicial = "Octavos de Final";
        $fipOptimo = 16 - $n;
        $directos_cuartos = ($directos_cuartos < 0) ? $fipOptimo : max((int)$directos_cuartos, $fipOptimo);
        $directos_cuartos = min(7, $directos_cuartos);

        $qOpenSlots = 8 - $directos_cuartos;
        $octavosCapacity = $qOpenSlots * 2;
        $remainingCount = $n - $directos_cuartos;

        if ($remainingCount < $octavosCapacity) {
            $directos_cuartos = max(0, 16 - $n);
            $qOpenSlots = 8 - $directos_cuartos;
            $octavosCapacity = $qOpenSlots * 2;
            $remainingCount = $n - $directos_cuartos;
        }

        $numPlayIn = max(0, $remainingCount - $octavosCapacity);
        $ronda_inicial = ($numPlayIn > 0) ? "Dieciseisavos de Final" : "Octavos de Final";

        $directToOctavosCount = $octavosCapacity - $numPlayIn;
        $octavosEntries = [];
        for ($i = 0; $i < $directToOctavosCount; $i++) {
            $t = $clasificados[$directos_cuartos + $i];
            $seedNum = $directos_cuartos + $i + 1;
            $octavosEntries[] = [
                'id' => $t['id'],
                'seed' => $seedNum,
                'nombre' => "{$seedNum}º {$t['nombre']}",
                'is_playin' => false
            ];
        }

        $playInStartIdx = $directos_cuartos + $directToOctavosCount;
        $playInTeams = array_slice($clasificados, $playInStartIdx);
        $playInMatchesCreated = [];

        for ($pIdx = 0; $pIdx < $numPlayIn; $pIdx++) {
            $tA = $playInTeams[$pIdx];
            $tB = $playInTeams[count($playInTeams) - 1 - $pIdx];
            $sA = $playInStartIdx + $pIdx + 1;
            $sB = $n - $pIdx;
            $piCode = 'PI' . ($pIdx + 1);
            $octavosEntries[] = [
                'id' => null,
                'seed' => $sA,
                'nombre' => "Ganador 16avos " . ($pIdx + 1) . " ({$sA}º vs {$sB}º)",
                'is_playin' => true,
                'pi_code' => $piCode,
                'pi_label' => "{$sA}º/{$sB}º"
            ];
            $playInMatchesCreated[] = [
                'code' => $piCode,
                'p1_id' => $tA['id'],
                'p2_id' => $tB['id'],
                's1_label' => "{$sA}º {$tA['nombre']}",
                's2_label' => "{$sB}º {$tB['nombre']}",
                'next_code' => 'PREV1',
                'next_slot' => 2
            ];
        }

        $directOct = array_values(array_filter($octavosEntries, function($e) { return !$e['is_playin']; }));
        $playInOct = array_reverse(array_values(array_filter($octavosEntries, function($e) { return $e['is_playin']; })));
        $orderedOctavosSlots = array_merge($directOct, $playInOct);

        // Mapa de posiciones de Cuartos para los seeds 1 al 8:
        $quarterSlotForTop8 = [
            1 => ['q' => 'Q1', 'slot' => 1],
            2 => ['q' => 'Q4', 'slot' => 1],
            3 => ['q' => 'Q3', 'slot' => 1],
            4 => ['q' => 'Q2', 'slot' => 1],
            5 => ['q' => 'Q2', 'slot' => 2],
            6 => ['q' => 'Q3', 'slot' => 2],
            7 => ['q' => 'Q4', 'slot' => 2],
            8 => ['q' => 'Q1', 'slot' => 2],
        ];

        $quartersMap = [
            'Q1' => ['p1_id' => null, 's1' => 'Por definir', 'p2_id' => null, 's2' => 'Por definir', 'next' => 'S1', 'slot' => 1],
            'Q2' => ['p1_id' => null, 's1' => 'Por definir', 'p2_id' => null, 's2' => 'Por definir', 'next' => 'S1', 'slot' => 2],
            'Q3' => ['p1_id' => null, 's1' => 'Por definir', 'p2_id' => null, 's2' => 'Por definir', 'next' => 'S2', 'slot' => 1],
            'Q4' => ['p1_id' => null, 's1' => 'Por definir', 'p2_id' => null, 's2' => 'Por definir', 'next' => 'S2', 'slot' => 2],
        ];

        // 1. Asignar BYEs directos a Cuartos (seeds 1..directos_cuartos)
        for ($s = 1; $s <= $directos_cuartos; $s++) {
            $team = $clasificados[$s - 1];
            $target = $quarterSlotForTop8[$s];
            if ($target['slot'] === 1) {
                $quartersMap[$target['q']]['p1_id'] = $team['id'];
                $quartersMap[$target['q']]['s1'] = "{$s}º {$team['nombre']}";
            } else {
                $quartersMap[$target['q']]['p2_id'] = $team['id'];
                $quartersMap[$target['q']]['s2'] = "{$s}º {$team['nombre']}";
            }
        }

        // 2. Preparar Partidos de Octavos / Previa
        $octavosToInsert = [];
        for ($k = 0; $k < $qOpenSlots; $k++) {
            $top8SlotNum = $directos_cuartos + 1 + $k;
            $entry1 = $orderedOctavosSlots[$k];
            $entry2 = $orderedOctavosSlots[count($orderedOctavosSlots) - 1 - $k];
            $target = $quarterSlotForTop8[$top8SlotNum] ?? ['q' => 'Q1', 'slot' => 2];
            $prevNum = $k + 1;
            $code = 'PREV' . $prevNum;

            if (!empty($entry1['is_playin'])) {
                foreach ($playInMatchesCreated as &$pim) {
                    if ($pim['code'] === $entry1['pi_code']) { $pim['next_code'] = $code; $pim['next_slot'] = 1; }
                }
                unset($pim);
            }
            if (!empty($entry2['is_playin'])) {
                foreach ($playInMatchesCreated as &$pim) {
                    if ($pim['code'] === $entry2['pi_code']) { $pim['next_code'] = $code; $pim['next_slot'] = 2; }
                }
                unset($pim);
            }

            $octavosToInsert[] = [
                'p1_id' => $entry1['id'],
                'p2_id' => $entry2['id'],
                'obs' => [
                    'bracket_code' => $code,
                    'next_bracket' => $target['q'],
                    'next_slot' => $target['slot'],
                    'seed1_label' => $entry1['nombre'],
                    'seed2_label' => $entry2['nombre']
                ],
                'target_q' => $target['q']
            ];

            $s1Short = !empty($entry1['is_playin']) ? "16avos ({$entry1['pi_label']})" : "{$entry1['seed']}º";
            $s2Short = !empty($entry2['is_playin']) ? "16avos ({$entry2['pi_label']})" : "{$entry2['seed']}º";
            $winnerLabel = "Ganador Octavos $prevNum ($s1Short vs $s2Short)";
            if ($target['slot'] === 1) {
                $quartersMap[$target['q']]['s1'] = $winnerLabel;
            } else {
                $quartersMap[$target['q']]['s2'] = $winnerLabel;
            }
        }

        // Insertar primero los partidos de Dieciseisavos de Final
        foreach ($playInMatchesCreated as $pim) {
            $insertMatch($pim['p1_id'], $pim['p2_id'], 'Dieciseisavos de Final', [
                'bracket_code' => $pim['code'],
                'next_bracket' => $pim['next_code'],
                'next_slot' => $pim['next_slot'],
                'seed1_label' => $pim['s1_label'],
                'seed2_label' => $pim['s2_label']
            ]);
            $crucesDetalle[] = [
                "ronda" => "Dieciseisavos de Final",
                "pareja1" => $pim['s1_label'],
                "pareja2" => $pim['s2_label'],
                "destino" => "Avanza a Octavos ({$pim['next_code']})"
            ];
        }

        // Insertar partidos de Octavos
        foreach ($octavosToInsert as $oct) {
            $insertMatch($oct['p1_id'], $oct['p2_id'], 'Octavos de Final', $oct['obs']);
            $crucesDetalle[] = [
                "ronda" => "Octavos de Final (Previa)",
                "pareja1" => $oct['obs']['seed1_label'],
                "pareja2" => $oct['obs']['seed2_label'],
                "destino" => "Avanza a Cuartos ({$oct['target_q']})"
            ];
        }

        // 3. Insertar los 4 Cuartos de Final (Q1, Q2, Q3, Q4)
        foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $qCode) {
            $qm = $quartersMap[$qCode];
            $insertMatch($qm['p1_id'], $qm['p2_id'], 'Cuartos de Final', [
                'bracket_code' => $qCode,
                'next_bracket' => $qm['next'],
                'next_slot' => $qm['slot'],
                'seed1_label' => $qm['s1'],
                'seed2_label' => $qm['s2']
            ]);
            $crucesDetalle[] = [
                "ronda" => "Cuartos de Final ($qCode)",
                "pareja1" => $qm['s1'],
                "pareja2" => $qm['s2']
            ];
        }

        // 4. Semifinales (S1, S2) y Final (F1)
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S1', 'next_bracket' => 'F1', 'next_slot' => 1,
            'seed1_label' => 'Ganador Cuartos 1', 'seed2_label' => 'Ganador Cuartos 2'
        ]);
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S2', 'next_bracket' => 'F1', 'next_slot' => 2,
            'seed1_label' => 'Ganador Cuartos 3', 'seed2_label' => 'Ganador Cuartos 4'
        ]);
        $insertMatch(null, null, 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => 'Ganador Semifinal 1', 'seed2_label' => 'Ganador Semifinal 2'
        ]);

    } elseif ($n >= 8) {
        // ==========================================
        // CASO 2: TOP 8 DIRECTO A CUARTOS (Sin BYE)
        // ==========================================
        $ronda_inicial = "Cuartos de Final";
        $insertMatch($clasificados[0]['id'], $clasificados[7]['id'], 'Cuartos de Final', [
            'bracket_code' => 'Q1', 'next_bracket' => 'S1', 'next_slot' => 1,
            'seed1_label' => "1º {$clasificados[0]['nombre']}", 'seed2_label' => "8º {$clasificados[7]['nombre']}"
        ]);
        $insertMatch($clasificados[3]['id'], $clasificados[4]['id'], 'Cuartos de Final', [
            'bracket_code' => 'Q2', 'next_bracket' => 'S1', 'next_slot' => 2,
            'seed1_label' => "4º {$clasificados[3]['nombre']}", 'seed2_label' => "5º {$clasificados[4]['nombre']}"
        ]);
        $insertMatch($clasificados[2]['id'], $clasificados[5]['id'], 'Cuartos de Final', [
            'bracket_code' => 'Q3', 'next_bracket' => 'S2', 'next_slot' => 1,
            'seed1_label' => "3º {$clasificados[2]['nombre']}", 'seed2_label' => "6º {$clasificados[5]['nombre']}"
        ]);
        $insertMatch($clasificados[1]['id'], $clasificados[6]['id'], 'Cuartos de Final', [
            'bracket_code' => 'Q4', 'next_bracket' => 'S2', 'next_slot' => 2,
            'seed1_label' => "2º {$clasificados[1]['nombre']}", 'seed2_label' => "7º {$clasificados[6]['nombre']}"
        ]);

        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S1', 'next_bracket' => 'F1', 'next_slot' => 1,
            'seed1_label' => 'Ganador Cuartos 1', 'seed2_label' => 'Ganador Cuartos 2'
        ]);
        $insertMatch(null, null, 'Semifinales', [
            'bracket_code' => 'S2', 'next_bracket' => 'F1', 'next_slot' => 2,
            'seed1_label' => 'Ganador Cuartos 3', 'seed2_label' => 'Ganador Cuartos 4'
        ]);
        $insertMatch(null, null, 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => 'Ganador Semifinal 1', 'seed2_label' => 'Ganador Semifinal 2'
        ]);

        $crucesDetalle = [
            ["ronda" => "Cuartos", "pareja1" => "1º {$clasificados[0]['nombre']}", "pareja2" => "8º {$clasificados[7]['nombre']}"],
            ["ronda" => "Cuartos", "pareja1" => "4º {$clasificados[3]['nombre']}", "pareja2" => "5º {$clasificados[4]['nombre']}"],
            ["ronda" => "Cuartos", "pareja1" => "3º {$clasificados[2]['nombre']}", "pareja2" => "6º {$clasificados[5]['nombre']}"],
            ["ronda" => "Cuartos", "pareja1" => "2º {$clasificados[1]['nombre']}", "pareja2" => "7º {$clasificados[6]['nombre']}"]
        ];

    } elseif ($n >= 4) {
        // ==========================================
        // CASO 3: TOP 4 DIRECTO A SEMIFINALES
        // ==========================================
        $ronda_inicial = "Semifinales";
        $insertMatch($clasificados[0]['id'], $clasificados[3]['id'], 'Semifinales', [
            'bracket_code' => 'S1', 'next_bracket' => 'F1', 'next_slot' => 1,
            'seed1_label' => "1º {$clasificados[0]['nombre']}", 'seed2_label' => "4º {$clasificados[3]['nombre']}"
        ]);
        $insertMatch($clasificados[1]['id'], $clasificados[2]['id'], 'Semifinales', [
            'bracket_code' => 'S2', 'next_bracket' => 'F1', 'next_slot' => 2,
            'seed1_label' => "2º {$clasificados[1]['nombre']}", 'seed2_label' => "3º {$clasificados[2]['nombre']}"
        ]);
        $insertMatch(null, null, 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => 'Ganador Semifinal 1', 'seed2_label' => 'Ganador Semifinal 2'
        ]);
        $crucesDetalle = [
            ["ronda" => "Semifinal", "pareja1" => "1º {$clasificados[0]['nombre']}", "pareja2" => "4º {$clasificados[3]['nombre']}"],
            ["ronda" => "Semifinal", "pareja1" => "2º {$clasificados[1]['nombre']}", "pareja2" => "3º {$clasificados[2]['nombre']}"]
        ];
    } else {
        // ==========================================
        // CASO 4: 2 PAREJAS DIRECTAS A FINAL
        // ==========================================
        $ronda_inicial = "Final";
        $insertMatch($clasificados[0]['id'], $clasificados[1]['id'], 'Final', [
            'bracket_code' => 'F1',
            'seed1_label' => "1º {$clasificados[0]['nombre']}", 'seed2_label' => "2º {$clasificados[1]['nombre']}"
        ]);
        $crucesDetalle = [
            ["ronda" => "Final", "pareja1" => "1º {$clasificados[0]['nombre']}", "pareja2" => "2º {$clasificados[1]['nombre']}"]
        ];
    }

    // ==========================================
    // CUADRO OPCIONAL DE CONSOLACIÓN (COPA DE PLATA)
    // ==========================================
    $generar_consolacion = !empty($input['generar_consolacion']) ? (bool)$input['generar_consolacion'] : false;
    $consolacionGenerada = false;

    if ($generar_consolacion && ($total - $n) >= 2) {
        $consolacionPairs = array_slice($posList, $n);
        $nc = count($consolacionPairs);
        if ($nc >= 4) {
            $insertMatch($consolacionPairs[0]['id'], $consolacionPairs[3]['id'], 'Consolación - Semifinales', [
                'bracket_code' => 'CS1', 'next_bracket' => 'CF1', 'next_slot' => 1, 'cuadro' => 'plata',
                'seed1_label' => "5º {$consolacionPairs[0]['nombre_pareja']}", 'seed2_label' => "8º {$consolacionPairs[3]['nombre_pareja']}"
            ]);
            $insertMatch($consolacionPairs[1]['id'], $consolacionPairs[2]['id'], 'Consolación - Semifinales', [
                'bracket_code' => 'CS2', 'next_bracket' => 'CF1', 'next_slot' => 2, 'cuadro' => 'plata',
                'seed1_label' => "6º {$consolacionPairs[1]['nombre_pareja']}", 'seed2_label' => "7º {$consolacionPairs[2]['nombre_pareja']}"
            ]);
            $insertMatch(null, null, 'Consolación - Final', [
                'bracket_code' => 'CF1', 'cuadro' => 'plata',
                'seed1_label' => 'Ganador Semifinal Plata 1', 'seed2_label' => 'Ganador Semifinal Plata 2'
            ]);
            $consolacionGenerada = true;
        } elseif ($nc >= 2) {
            $insertMatch($consolacionPairs[0]['id'], $consolacionPairs[1]['id'], 'Consolación - Final', [
                'bracket_code' => 'CF1', 'cuadro' => 'plata',
                'seed1_label' => "5º {$consolacionPairs[0]['nombre_pareja']}", 'seed2_label' => "6º {$consolacionPairs[1]['nombre_pareja']}"
            ]);
            $consolacionGenerada = true;
        }
    }

    // Actualizar estado de la liga a 'Playoffs' solo si se publica inmediatamente
    if ($publicar_inmediato) {
        $conn->query("UPDATE ligas l 
                      JOIN liga_categorias c ON c.liga_id = l.id 
                      SET l.estado = 'Playoffs' 
                      WHERE c.id = $categoria_id");
    }

    $conn->commit();

    $sufijoBorrador = $publicar_inmediato ? '' : ' (en borrador — revisa y publica cuando esté listo)';
    if (!empty($partidos_personalizados)) {
        $mensajeFinal = "Cuadro de Playoffs generado con $n parejas (" . count($crucesDetalle) . " partidos configurados)$sufijoBorrador.";
    } elseif ($directos_cuartos === -164) {
        $mensajeFinal = "Cuadro de Playoffs (Especial Cliente 5ta) generado con $n parejas (1°-4° a 4tos, 5°-8° a 2da Ronda, 9°-16° 1ra Ronda)$sufijoBorrador.";
    } elseif ($directos_cuartos === -144) {
        $mensajeFinal = "Cuadro de Playoffs (Especial Cliente 4ta) generado con $n parejas (1°-4° a 4tos, 5°-10° a Previa 2, 11°-14° Previa 1)$sufijoBorrador.";
    } else {
        $mensajeFinal = "Cuadro de Playoffs generado con $n parejas ($directos_cuartos clasificados directamente a la siguiente fase)$sufijoBorrador.";
    }

    echo json_encode([
        "success" => true,
        "playoffs_publicado" => (bool)$publicar_inmediato,
        "mensaje" => $mensajeFinal,
        "ronda_inicial" => $ronda_inicial,
        "parejas_clasificadas" => $n,
        "directos_cuartos" => $directos_cuartos,
        "cruces" => $crucesDetalle
    ]);

} catch (Throwable $e) {
    if (isset($conn) && $conn) {
        @$conn->rollback();
    }
    http_response_code(200);
    echo json_encode(["success" => false, "error" => $e->getMessage()]);
}
?>
