<?php
// public_html/api/etl_promover_exercisedb.php
// Pipeline ETL automatizado: promueve ejercicios pendientes de Ejercicio_ExerciseDB (staging)
// hacia Ejercicio (catálogo productivo en español), traduciendo metadatos, descargando GIFs
// en caché local (/gifs-api/) desde RapidAPI y vinculando 1 a 1 en transacción ACID.
//
// Puede usarse de dos formas:
//   1) Incluido automáticamente desde cron_sync_exercisedb.php mediante etl_promover_pendientes().
//   2) Invocado directamente por HTTP protegido con ?token=<CRON_TOKEN>:
//      - ?token=XXX&modo=estado                        -> Solo informa estado actual (no modifica nada).
//      - ?token=XXX&lote=25&res=360                    -> Promueve 1 lote de 25 (texto plano).
//      - ?token=XXX&lote=25&res=360&auto=1             -> Auto-ejecuta lote tras lote en navegador hasta terminar.
//      - ?token=XXX&lote=100&sin_gifs=1&auto=1         -> Promueve traduciendo sin descargar GIFs (gif = NULL).
//      - ?token=XXX&solo_gifs=1&lote=25&res=360&auto=1 -> Descarga GIFs faltantes para ejercicios ya promovidos.

if (!function_exists('etl_normalizar_id')) {

    function etl_normalizar_id(string $idRaw): string {
        return ctype_digit($idRaw) ? str_pad($idRaw, 4, '0', STR_PAD_LEFT) : preg_replace('/[^a-zA-Z0-9_-]/', '', $idRaw);
    }

    function etl_traducir_metadatos(array $row, array $traducciones): array {
        $bpEn = strtolower(trim((string) ($row['body_part'] ?? '')));
        $tmEn = strtolower(trim((string) ($row['target_muscle'] ?? '')));
        $eqEn = strtolower(trim((string) ($row['equipment'] ?? '')));

        $bpEs = $traducciones['body_part'][$bpEn]     ?? ($bpEn !== '' ? ucfirst($bpEn) : 'General');
        $tmEs = $traducciones['target_muscle'][$tmEn] ?? ($tmEn !== '' ? ucfirst($tmEn) : 'General');
        $eqEs = $traducciones['equipment'][$eqEn]     ?? ($eqEn !== '' ? ucfirst($eqEn) : 'Peso corporal');

        // Caso puntual: en ExerciseDB, 'neck' + 'spine' corresponde a zona cervical, no lumbar
        if ($bpEn === 'neck' && $tmEn === 'spine') {
            $tmEs = 'Cervicales';
        }

        return [$bpEs, $tmEs, $eqEs];
    }

    function etl_traducir_con_openai(string $nombreEn, string $bpEs, string $tmEs, string $eqEs): ?array {
        if (!defined('OPENAI_API_KEY') || empty(OPENAI_API_KEY) || OPENAI_API_KEY === 'tu_api_key_de_openai_aqui') {
            return null;
        }

        $prompt = "Traduce al español natural de gimnasio el ejercicio '{$nombreEn}' "
                . "(zona: {$bpEs}, músculo: {$tmEs}, equipo: {$eqEs}). "
                . "Responde SOLO JSON válido con dos claves: "
                . "{\"nombre\": \"Nombre claro en español (máx 80 caracteres)\", "
                . "\"descripcion\": \"Descripción técnica breve de 1 oración (máx 180 caracteres)\"}.";

        $payload = [
            'model'       => 'gpt-4o-mini',
            'temperature' => 0.2,
            'max_tokens'  => 150,
            'messages'    => [
                ['role' => 'system', 'content' => 'Eres traductor técnico de entrenamiento y musculación. Respondes únicamente JSON válido sin markdown.'],
                ['role' => 'user',   'content' => $prompt],
            ],
        ];

        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . trim(OPENAI_API_KEY),
            ],
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code !== 200 || !$resp) {
            return null;
        }
        $json   = json_decode($resp, true);
        $txt    = trim((string) ($json['choices'][0]['message']['content'] ?? ''));
        $txt    = preg_replace('/^```json\s*|\s*```$/i', '', $txt);
        $parsed = json_decode($txt, true);
        if (!is_array($parsed) || empty($parsed['nombre'])) {
            return null;
        }

        return [
            'nombre'      => mb_substr(trim((string) $parsed['nombre']), 0, 100),
            'descripcion' => mb_substr(trim((string) ($parsed['descripcion'] ?? '')), 0, 250),
        ];
    }

    function etl_descargar_gif_rapidapi(string $idPadded, string $res, string $gifsDir, ?string &$quotaRestante): array {
        $fileName = "{$idPadded}.gif";
        $destPath = "{$gifsDir}/{$fileName}";

        // Si ya existe en disco y es un GIF válido, reutilizar sin gastar cuota
        if (is_file($destPath) && filesize($destPath) > 512) {
            $fh  = @fopen($destPath, 'rb');
            $hdr = $fh ? fread($fh, 4) : '';
            if ($fh) fclose($fh);
            if ($hdr === 'GIF8') {
                return ['ok' => true, 'file' => $fileName, 'cached' => true, 'quota_exceeded' => false, 'msg' => 'ya existía en disco'];
            }
        }

        if (!defined('RAPIDAPI_KEY') || empty(RAPIDAPI_KEY) || RAPIDAPI_KEY === 'tu_api_key_de_rapidapi_aqui') {
            return ['ok' => false, 'file' => null, 'cached' => false, 'quota_exceeded' => true, 'msg' => 'RAPIDAPI_KEY no configurada'];
        }

        $host = defined('RAPIDAPI_HOST') ? RAPIDAPI_HOST : 'exercisedb.p.rapidapi.com';
        $url  = "https://{$host}/image?exerciseId=" . rawurlencode($idPadded) . "&resolution=" . rawurlencode($res);

        $headersResp = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER     => [
                'X-RapidAPI-Key: '  . RAPIDAPI_KEY,
                'X-RapidAPI-Host: ' . $host,
            ],
            CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$headersResp) {
                $len   = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $headersResp[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        $bin       = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if (isset($headersResp['x-ratelimit-requests-remaining'])) {
            $quotaRestante = $headersResp['x-ratelimit-requests-remaining'];
        }

        if ($httpCode === 429 || $httpCode === 403) {
            return ['ok' => false, 'file' => null, 'cached' => false, 'quota_exceeded' => true, 'msg' => "HTTP {$httpCode} (cuota/permiso RapidAPI)"];
        }
        if ($curlError || $httpCode !== 200 || !$bin || substr($bin, 0, 4) !== 'GIF8') {
            $detalle = $curlError ?: "HTTP {$httpCode} / respuesta no es GIF válido";
            return ['ok' => false, 'file' => null, 'cached' => false, 'quota_exceeded' => false, 'msg' => $detalle];
        }

        if (@file_put_contents($destPath, $bin) === false) {
            return ['ok' => false, 'file' => null, 'cached' => false, 'quota_exceeded' => false, 'msg' => 'No se pudo escribir en gifs-api/'];
        }
        @chmod($destPath, 0644);

        return ['ok' => true, 'file' => $fileName, 'cached' => false, 'quota_exceeded' => false, 'msg' => round(strlen($bin) / 1024) . ' KB'];
    }

    function etl_estado_actual(PDO $pdo, string $gifsDir): array {
        $totalEj    = (int) $pdo->query("SELECT COUNT(*) FROM Ejercicio")->fetchColumn();
        $totalEedb  = (int) $pdo->query("SELECT COUNT(*) FROM Ejercicio_ExerciseDB")->fetchColumn();
        $vinculados = (int) $pdo->query("SELECT COUNT(*) FROM Ejercicio_ExerciseDB WHERE ID_Ejercicio IS NOT NULL")->fetchColumn();
        $pendientes = (int) $pdo->query("SELECT COUNT(*) FROM Ejercicio_ExerciseDB WHERE ID_Ejercicio IS NULL")->fetchColumn();
        $conGifDb   = (int) $pdo->query("SELECT COUNT(*) FROM Ejercicio WHERE gif IS NOT NULL AND gif <> ''")->fetchColumn();
        $sinGifVinc = (int) $pdo->query("
            SELECT COUNT(*)
            FROM Ejercicio_ExerciseDB edb
            JOIN Ejercicio e ON e.ID_Ejercicio = edb.ID_Ejercicio
            WHERE edb.descargado_en IS NULL AND (e.gif IS NULL OR e.gif = '')
        ")->fetchColumn();
        $archivosGif = is_dir($gifsDir) ? count(glob($gifsDir . '/*.gif') ?: []) : 0;

        return [
            'total_ejercicio'     => $totalEj,
            'total_exercisedb'    => $totalEedb,
            'vinculados'          => $vinculados,
            'pendientes_promover' => $pendientes,
            'ejercicios_con_gif'  => $conGifDb,
            'sin_gif_pendientes'  => $sinGifVinc,
            'archivos_en_disco'   => $archivosGif,
        ];
    }

    /**
     * Ejecuta un lote del pipeline ETL:
     * - Por defecto promueve registros pendientes (Ejercicio_ExerciseDB.ID_Ejercicio IS NULL) hacia Ejercicio.
     * - Si $opts['solo_gifs'] === true, descarga los GIFs faltantes de registros ya promovidos.
     */
    function etl_promover_pendientes(PDO $pdo, array $traducciones, array $opts = []): array {
        $lote     = max(1, min(100, (int) ($opts['lote'] ?? 25)));
        $resAllow = ['180', '360', '720', '1080'];
        $res      = in_array((string) ($opts['res'] ?? '360'), $resAllow, true) ? (string) $opts['res'] : '360';
        $soloGifs = !empty($opts['solo_gifs']);
        $sinGifs  = !empty($opts['sin_gifs']);
        $gifsDir  = (string) ($opts['gifs_dir'] ?? (dirname(__DIR__) . '/gifs-api'));

        if (!is_dir($gifsDir)) {
            @mkdir($gifsDir, 0755, true);
        }

        $promovidos      = 0;
        $gifsBajados     = 0;
        $gifsFallidos    = 0;
        $errores         = 0;
        $rapidApiAgotada = false;
        $quotaRestante   = null;
        $logs            = [];

        if ($soloGifs) {
            $stmt = $pdo->prepare("
                SELECT edb.exercisedb_id, edb.ID_Ejercicio, e.nombre
                FROM Ejercicio_ExerciseDB edb
                JOIN Ejercicio e ON e.ID_Ejercicio = edb.ID_Ejercicio
                WHERE edb.descargado_en IS NULL
                  AND (e.gif IS NULL OR e.gif = '')
                ORDER BY edb.ID_Ejercicio ASC
                LIMIT :lim
            ");
            $stmt->bindValue(':lim', $lote, PDO::PARAM_INT);
            $stmt->execute();
            $filas = $stmt->fetchAll();

            $updEj   = $pdo->prepare("UPDATE Ejercicio SET gif = ? WHERE ID_Ejercicio = ?");
            $updEedb = $pdo->prepare("UPDATE Ejercicio_ExerciseDB SET descargado_en = NOW() WHERE exercisedb_id = ?");

            foreach ($filas as $row) {
                $idPadded = etl_normalizar_id((string) $row['exercisedb_id']);
                if ($rapidApiAgotada) {
                    $logs[] = "[OMITIDO] {$idPadded} ({$row['nombre']}) -> cuota RapidAPI agotada.";
                    break;
                }

                $dl = etl_descargar_gif_rapidapi($idPadded, $res, $gifsDir, $quotaRestante);
                if ($dl['ok']) {
                    $pdo->beginTransaction();
                    $updEj->execute([$dl['file'], $row['ID_Ejercicio']]);
                    $updEedb->execute([$row['exercisedb_id']]);
                    $pdo->commit();
                    $gifsBajados++;
                    $logs[] = "[GIF OK] #{$row['ID_Ejercicio']} {$row['nombre']} -> {$dl['file']} ({$dl['msg']})";
                } else {
                    $gifsFallidos++;
                    $logs[] = "[GIF ERR] #{$row['ID_Ejercicio']} {$row['nombre']} -> {$dl['msg']}";
                    if ($dl['quota_exceeded']) {
                        $rapidApiAgotada = true;
                    }
                }

                if (!$dl['cached']) {
                    usleep(250000);
                }
            }
        } else {
            $stmt = $pdo->prepare("
                SELECT exercisedb_id, nombre_en, body_part, target_muscle, equipment, gif_url_original
                FROM Ejercicio_ExerciseDB
                WHERE ID_Ejercicio IS NULL
                ORDER BY exercisedb_id ASC
                LIMIT :lim
            ");
            $stmt->bindValue(':lim', $lote, PDO::PARAM_INT);
            $stmt->execute();
            $filas = $stmt->fetchAll();

            $stmtBuscarNombre = $pdo->prepare("SELECT ID_Ejercicio FROM Ejercicio WHERE LOWER(nombre) = LOWER(?) LIMIT 1");
            $stmtInsertEj     = $pdo->prepare("
                INSERT INTO Ejercicio (nombre, descripcion, gif, body_part_es, target_muscle_es, equipment_es)
                VALUES (:nombre, :desc, :gif, :bp, :tm, :eq)
            ");
            $stmtLinkEedb     = $pdo->prepare("
                UPDATE Ejercicio_ExerciseDB
                SET ID_Ejercicio = :id_ej, descargado_en = :dl
                WHERE exercisedb_id = :edb_id
            ");

            foreach ($filas as $row) {
                $edbId    = (string) $row['exercisedb_id'];
                $idPadded = etl_normalizar_id($edbId);
                $nombreEn = trim((string) $row['nombre_en']);

                [$bpEs, $tmEs, $eqEs] = etl_traducir_metadatos($row, $traducciones);

                // 1. Traducción de nombre y descripción (diccionario curado -> OpenAI -> fallback)
                $origenTrad = 'diccionario';
                if (isset($traducciones['nombres'][$edbId])) {
                    $nombreEs = $traducciones['nombres'][$edbId];
                    $descEs   = "Ejercicio de " . mb_strtolower($bpEs) . " enfocado en " . mb_strtolower($tmEs) . " utilizando " . mb_strtolower($eqEs) . ".";
                } else {
                    $ai = etl_traducir_con_openai($nombreEn, $bpEs, $tmEs, $eqEs);
                    if ($ai) {
                        $origenTrad = 'openai';
                        $nombreEs   = $ai['nombre'];
                        $descEs     = $ai['descripcion'] ?: ("Ejercicio de " . mb_strtolower($bpEs) . " enfocado en " . mb_strtolower($tmEs) . " utilizando " . mb_strtolower($eqEs) . ".");
                    } else {
                        $origenTrad = 'fallback';
                        $nombreEs   = mb_substr(ucfirst($nombreEn), 0, 100);
                        $descEs     = "Ejercicio de " . mb_strtolower($bpEs) . " enfocado en " . mb_strtolower($tmEs) . " utilizando " . mb_strtolower($eqEs) . ".";
                    }
                }

                // 2. Descarga del GIF local desde RapidAPI (salvo sin_gifs=1 o cuota agotada)
                $gifArchivo   = null;
                $descargadoEn = null;
                $gifNota      = 'sin GIF';

                if (!$sinGifs && !$rapidApiAgotada) {
                    $dl = etl_descargar_gif_rapidapi($idPadded, $res, $gifsDir, $quotaRestante);
                    if ($dl['ok']) {
                        $gifArchivo   = $dl['file'];
                        $descargadoEn = date('Y-m-d H:i:s');
                        $gifsBajados++;
                        $gifNota = "GIF {$dl['file']} ({$dl['msg']})";
                    } else {
                        $gifsFallidos++;
                        $gifNota = "sin GIF ({$dl['msg']})";
                        if ($dl['quota_exceeded']) {
                            $rapidApiAgotada = true;
                        }
                    }
                    if (!$dl['cached']) {
                        usleep(250000);
                    }
                } elseif ($rapidApiAgotada) {
                    $gifNota = 'sin GIF (cuota RapidAPI agotada)';
                }

                // 3. Persistencia ACID (Ejercicio + vínculo en Ejercicio_ExerciseDB)
                try {
                    $pdo->beginTransaction();

                    $stmtBuscarNombre->execute([$nombreEs]);
                    $existenteId = $stmtBuscarNombre->fetchColumn();

                    if ($existenteId) {
                        $idEjercicio = (int) $existenteId;
                    } else {
                        $stmtInsertEj->execute([
                            ':nombre' => $nombreEs,
                            ':desc'   => mb_substr($descEs, 0, 250),
                            ':gif'    => $gifArchivo,
                            ':bp'     => $bpEs,
                            ':tm'     => $tmEs,
                            ':eq'     => $eqEs,
                        ]);
                        $idEjercicio = (int) $pdo->lastInsertId();
                    }

                    $stmtLinkEedb->execute([
                        ':id_ej'  => $idEjercicio,
                        ':dl'     => $descargadoEn,
                        ':edb_id' => $edbId,
                    ]);

                    $pdo->commit();
                    $promovidos++;
                    $logs[] = "[OK] {$edbId} -> #{$idEjercicio} {$nombreEs} [{$bpEs} / {$tmEs} / {$eqEs}] ({$origenTrad}, {$gifNota})";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $errores++;
                    $logs[] = "[ERR] {$edbId} ({$nombreEn}): " . $e->getMessage();
                }
            }
        }

        return [
            'promovidos'       => $promovidos,
            'gifs_bajados'     => $gifsBajados,
            'gifs_fallidos'    => $gifsFallidos,
            'errores'          => $errores,
            'rapidapi_agotada' => $rapidApiAgotada,
            'quota_restante'   => $quotaRestante,
            'logs'             => $logs,
        ];
    }
}

// --- ENTRY POINT HTTP (solo cuando se invoca directamente, no al incluirse desde cron_sync_exercisedb.php) ---
if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    set_time_limit(240);
    ignore_user_abort(true);

    require_once __DIR__ . '/conexion.php';
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/mail_config.php';

    $traducciones = require __DIR__ . '/exercisedb_traducciones.php';

    // Protección por token
    $tokenRecibido = $_GET['token'] ?? '';
    if (empty($tokenRecibido) || !defined('CRON_TOKEN') || !hash_equals((string) CRON_TOKEN, (string) $tokenRecibido)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "Acceso denegado.";
        exit;
    }

    $modo     = $_GET['modo'] ?? 'promover';
    $soloGifs = !empty($_GET['solo_gifs']) && $_GET['solo_gifs'] !== '0';
    $sinGifs  = !empty($_GET['sin_gifs'])  && $_GET['sin_gifs']  !== '0';
    $auto     = !empty($_GET['auto'])      && $_GET['auto']      !== '0';
    $lote     = max(1, min(100, (int) ($_GET['lote'] ?? ($sinGifs ? 100 : 25))));
    $resAllow = ['180', '360', '720', '1080'];
    $res      = in_array((string) ($_GET['res'] ?? '360'), $resAllow, true) ? (string) $_GET['res'] : '360';
    $gifsDir  = dirname(__DIR__) . '/gifs-api';

    if ($modo === 'estado') {
        header('Content-Type: text/plain; charset=UTF-8');
        $st = etl_estado_actual($pdo, $gifsDir);
        echo "=== ETL ExerciseDB — ESTADO ACTUAL === " . date('Y-m-d H:i:s') . "\n\n";
        echo "  Ejercicio (productivo):      {$st['total_ejercicio']}\n";
        echo "  Ejercicio_ExerciseDB:        {$st['total_exercisedb']}\n";
        echo "  Vinculados 1 a 1:            {$st['vinculados']}\n";
        echo "  Pendientes por promover:     {$st['pendientes_promover']}\n";
        echo "  Ejercicios con GIF/MP4:      {$st['ejercicios_con_gif']}\n";
        echo "  Promovidos sin GIF aún:      {$st['sin_gif_pendientes']}\n";
        echo "  Archivos .gif en gifs-api/:  {$st['archivos_en_disco']}\n";
        exit;
    }

    try {
        $logLines = [
            "=== ETL ExerciseDB -> Ejercicio === " . date('Y-m-d H:i:s'),
            "Modo: " . ($soloGifs ? "SOLO GIFs FALTANTES" : "PROMOCIÓN COMPLETA") . " | Lote={$lote} | Res={$res}p | sin_gifs=" . ($sinGifs ? 'SI' : 'NO'),
            "",
        ];

        $r = etl_promover_pendientes($pdo, $traducciones, [
            'lote'      => $lote,
            'res'       => $res,
            'solo_gifs' => $soloGifs,
            'sin_gifs'  => $sinGifs,
            'gifs_dir'  => $gifsDir,
        ]);

        $logLines = array_merge($logLines, $r['logs']);
        $estado   = etl_estado_actual($pdo, $gifsDir);
        $detalle  = "Promovidos={$r['promovidos']} | GIFs={$r['gifs_bajados']} | GIFsFail={$r['gifs_fallidos']} | TotalEj={$estado['total_ejercicio']} | Pendientes={$estado['pendientes_promover']}"
                  . ($r['quota_restante'] !== null ? " | QuotaRapidAPI={$r['quota_restante']}" : "");

        try {
            $pdo->prepare("
                INSERT INTO Automation_Log (tipo, procesados, enviados, errores, detalle)
                VALUES ('etl_promover_exercisedb', ?, ?, ?, ?)
            ")->execute([$r['promovidos'], $r['gifs_bajados'], $r['errores'] + $r['gifs_fallidos'], $detalle]);
        } catch (Throwable $ignore) {}

        $logLines[] = "";
        $logLines[] = str_repeat('-', 50);
        $logLines[] = "RESUMEN DEL LOTE:";
        $logLines[] = "  Promovidos en este lote:  {$r['promovidos']}";
        $logLines[] = "  GIFs descargados:         {$r['gifs_bajados']} (fallidos: {$r['gifs_fallidos']})";
        if ($r['quota_restante'] !== null) {
            $logLines[] = "  Cuota RapidAPI restante:  {$r['quota_restante']}";
        }
        $logLines[] = "  Errores SQL:              {$r['errores']}";
        $logLines[] = "ESTADO GLOBAL:";
        $logLines[] = "  Ejercicio (productivo):   {$estado['total_ejercicio']}";
        $logLines[] = "  Ejercicio_ExerciseDB:     {$estado['total_exercisedb']} (vinculados: {$estado['vinculados']})";
        $logLines[] = "  Pendientes por promover:  {$estado['pendientes_promover']}";
        $logLines[] = "  Promovidos sin GIF aún:   {$estado['sin_gif_pendientes']}";

        $quedan     = $soloGifs ? $estado['sin_gif_pendientes'] : $estado['pendientes_promover'];
        $seguirAuto = $auto && $quedan > 0 && !($soloGifs && $r['rapidapi_agotada']) && ($r['promovidos'] > 0 || $r['gifs_bajados'] > 0);

        if ($auto) {
            header('Content-Type: text/html; charset=UTF-8');
            $totalMeta = max(1, $estado['total_exercisedb']);
            $hechos    = $soloGifs ? ($estado['total_exercisedb'] - $estado['sin_gif_pendientes']) : $estado['vinculados'];
            $pct       = min(100, round(($hechos / $totalMeta) * 100, 1));
            $refresh   = $seguirAuto ? '<meta http-equiv="refresh" content="2">' : '';
            $tituloEst = $quedan === 0 ? '✅ ETL completado al 100%' : ($seguirAuto ? "⏳ Procesando lote automáticamente... ({$pct}%)" : '⚠️ Proceso pausado');
            $logHtml   = htmlspecialchars(implode("\n", $logLines), ENT_QUOTES, 'UTF-8');

            echo "<!doctype html><html lang='es'><head><meta charset='utf-8'>{$refresh}<title>GymTrack ETL ExerciseDB</title>";
            echo "<style>body{background:#0f1117;color:#e5e7eb;font-family:ui-monospace,SFMono-Regular,Menlo,monospace;padding:24px;max-width:960px;margin:auto}";
            echo ".bar{background:#1f2937;border-radius:999px;height:18px;overflow:hidden;margin:14px 0}.fill{background:#3b82f6;height:100%;width:{$pct}%;transition:width .3s}";
            echo "pre{background:#161922;padding:16px;border-radius:10px;border:1px solid #2b3040;overflow:auto;font-size:13px;line-height:1.45}</style></head><body>";
            echo "<h2>{$tituloEst}</h2>";
            echo "<p>Progreso: <strong>{$hechos} / {$totalMeta}</strong> ({$pct}%) &middot; Pendientes: <strong>{$quedan}</strong>"
               . ($r['quota_restante'] !== null ? " &middot; Cuota RapidAPI restante: <strong>" . htmlspecialchars($r['quota_restante']) . "</strong>" : "") . "</p>";
            echo "<div class='bar'><div class='fill'></div></div>";
            echo "<pre>{$logHtml}</pre></body></html>";
        } else {
            header('Content-Type: text/plain; charset=UTF-8');
            echo implode("\n", $logLines) . "\n";
        }
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo "[FATAL] " . $e->getMessage() . "\n";
    }
}
