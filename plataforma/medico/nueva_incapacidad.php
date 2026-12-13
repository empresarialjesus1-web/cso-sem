<?php
session_start();

// Verificar sesión activa de Discord
if (empty($_SESSION['csonline_user']['id'])) {
    header('Location: ../index.php');
    exit;
}

$usuario    = $_SESSION['csonline_user'];
$discord_id = (string) $usuario['id'];

// ==========================================
// CONFIGURACIÓN DISCORD Y FIREBASE FIRESTORE
// ==========================================
define('BOT_TOKEN', 'MTUyNjU4MDE4MzQzMDA3NDM5OA.GVhOQy.Gk82_pgx7zspwmMHah4eq3tup4nMtChA2lxeNk');
define('GUILD_ID', '1576216043041329312');
define('ROL_MEDICO_ID', '1576216043091927161');

define('FIREBASE_PROJECT_ID', 'semcat-prod2026q');
define('FIREBASE_API_KEY', 'AIzaSyD3-jmKq4CTIVM9gGS3Ge7oAbBGNLoZapg');
define('FIRESTORE_BASE_URL', 'https://firestore.googleapis.com/v1/projects/' . FIREBASE_PROJECT_ID . '/databases/(default)/documents');

function discord_get_member(string $guild_id, string $user_id): array {
    $url = 'https://discord.com/api/v10/guilds/' . $guild_id . '/members/' . $user_id;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Bot ' . BOT_TOKEN]);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $http_code,
        'data'   => json_decode($response, true) ?? []
    ];
}

function firestore_request(string $method, string $path, ?array $payload = null): array {
    $separator = str_contains($path, '?') ? '&' : '?';
    $url = FIRESTORE_BASE_URL . $path . $separator . 'key=' . FIREBASE_API_KEY;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_TIMEOUT, 12);

    $headers = ['Accept: application/json'];
    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        $headers[] = 'Content-Type: application/json';
    }

    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $http_code,
        'data'   => json_decode($response, true) ?? []
    ];
}

function parse_firestore_fields(array $fields): array {
    $out = [];
    foreach ($fields as $key => $val) {
        if (isset($val['stringValue'])) {
            $out[$key] = $val['stringValue'];
        } elseif (isset($val['booleanValue'])) {
            $out[$key] = (bool) $val['booleanValue'];
        } elseif (isset($val['integerValue'])) {
            $out[$key] = (int) $val['integerValue'];
        } elseif (isset($val['doubleValue'])) {
            $out[$key] = (float) $val['doubleValue'];
        }
    }
    return $out;
}

// ==========================================
// 1. VALIDAR ROL MÉDICO (1576216043091927161)
// ==========================================
$member_res = discord_get_member(GUILD_ID, $discord_id);
$tiene_rol_medico = false;

if ($member_res['status'] === 200) {
    $roles_discord = $member_res['data']['roles'] ?? [];
    $tiene_rol_medico = in_array(ROL_MEDICO_ID, $roles_discord, true);
    $_SESSION['csonline_user']['es_medico'] = $tiene_rol_medico;
}

if (!$tiene_rol_medico) {
    http_response_code(403);
    ?>
    <!DOCTYPE html>
    <html lang="es">
    <head>
      <meta charset="UTF-8" />
      <title>Acceso Denegado - Incapacidad Temporal CSOnline</title>
      <style>
        body { font-family: "Segoe UI", sans-serif; background: #f4f7f8; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
        .box { background: #fff; border: 1px solid #fecaca; border-top: 4px solid #dc2626; padding: 32px; border-radius: 12px; max-width: 460px; text-align: center; box-shadow: 0 4px 14px rgba(0,0,0,0.06); }
        h1 { color: #991b1b; font-size: 1.4rem; margin-bottom: 10px; }
        p { color: #52606d; font-size: 0.95rem; margin-bottom: 20px; }
        a { display: inline-block; background: #00665e; color: #fff; text-decoration: none; padding: 10px 18px; border-radius: 8px; font-weight: 700; }
      </style>
    </head>
    <body>
      <div class="box">
        <h1>Acceso Restringido</h1>
        <p>No dispones del rol acreditado de personal sanitario en Discord (<code>1576216043091927161</code>) para gestionar Incapacidades Temporales.</p>
        <a href="../index.php">Volver al selector de portal</a>
      </div>
    </body>
    </html>
    <?php
    exit;
}

// Datos del facultativo para firmar las bajas y altas
$medico_perfil = $_SESSION['medico_perfil'] ?? null;
$nombre_medico = $medico_perfil
    ? trim(($medico_perfil['nombre'] ?? '') . ' ' . ($medico_perfil['apellido1'] ?? '') . ' ' . ($medico_perfil['apellido2'] ?? ''))
    : ($usuario['nick'] ?: $usuario['username']);

$contingencias_validas = [
    'Enfermedad Común',
    'Accidente Laboral',
    'Accidente No Laboral',
    'Enfermedad Profesional'
];

$flash_msg   = null;
$flash_error = null;

$paciente_seleccionado = null;
$resultados_busqueda   = [];
$busqueda_realizada    = false;
$termino_busqueda      = trim($_GET['q'] ?? '');
$paciente_id_get       = trim($_GET['paciente_id'] ?? '');

// ==========================================
// 2. ACCIONES POST: CREAR I.T. O FINALIZAR I.T.
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action            = $_POST['action'] ?? '';
    $target_discord_id = trim($_POST['target_discord_id'] ?? '');
    $paciente_id_get   = $target_discord_id;

    if (!preg_match('/^\d{15,22}$/', $target_discord_id)) {
        $flash_error = 'Identificador de paciente no válido.';
    } else {
        // Verificar obligatoriamente que el usuario ya tenga cuenta en "Ciudadanos"
        $pac_res = firestore_request('GET', '/Ciudadanos/' . rawurlencode($target_discord_id));
        if ($pac_res['status'] !== 200 || empty($pac_res['data']['fields'])) {
            $flash_error = 'El usuario indicado no tiene cuenta creada en CSOnline. Debe darse de alta primero en el portal ciudadano.';
        } else {
            $pac_data = parse_firestore_fields($pac_res['data']['fields']);
            $pac_nombre_completo = trim(($pac_data['nombre'] ?? '') . ' ' . ($pac_data['apellidos'] ?? ''));

            if ($action === 'crear_it') {
                $fecha_inicio  = trim($_POST['fecha_inicio'] ?? '');
                $contingencia  = trim($_POST['contingencia'] ?? 'Enfermedad Común');
                $motivo        = trim($_POST['motivo'] ?? '');
                $observaciones = trim($_POST['observaciones'] ?? '');
                $dias_estimados = trim($_POST['dias_estimados'] ?? '');

                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_inicio)) {
                    $flash_error = 'Debes indicar una fecha de inicio válida.';
                } elseif (!in_array($contingencia, $contingencias_validas, true)) {
                    $flash_error = 'Selecciona una contingencia válida.';
                } elseif ($motivo === '') {
                    $flash_error = 'Debes especificar el motivo clínico de la Incapacidad Temporal.';
                } else {
                    $payload = [
                        'fields' => [
                            'discordId'            => ['stringValue' => $target_discord_id],
                            'pacienteNombre'       => ['stringValue' => $pac_nombre_completo],
                            'pacienteDni'          => ['stringValue' => ($pac_data['dniNie'] ?? '')],
                            'fechaInicio'          => ['stringValue' => $fecha_inicio],
                            'fechaFin'             => ['stringValue' => ''],
                            'contingencia'         => ['stringValue' => $contingencia],
                            'motivo'               => ['stringValue' => $motivo],
                            'observaciones'        => ['stringValue' => $observaciones],
                            'diasEstimados'        => ['stringValue' => $dias_estimados],
                            'estado'               => ['stringValue' => 'activa'],
                            'facultativoInicio'    => ['stringValue' => $nombre_medico],
                            'facultativoInicioId'  => ['stringValue' => $discord_id],
                            'facultativoFin'       => ['stringValue' => ''],
                            'motivoAlta'           => ['stringValue' => ''],
                            'fechaCreacion'        => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                        ]
                    ];

                    $create_it = firestore_request('POST', '/IncapacidadesTemporales', $payload);
                    if ($create_it['status'] === 200) {
                        $flash_msg = 'Nueva Incapacidad Temporal emitida correctamente para ' . $pac_nombre_completo . '.';
                    } else {
                        $api_err = $create_it['data']['error']['message'] ?? 'Error al guardar en Firestore.';
                        $flash_error = 'No se pudo registrar la Incapacidad Temporal: ' . $api_err;
                    }
                }

            } elseif ($action === 'finalizar_it') {
                $it_id       = basename(trim($_POST['it_id'] ?? ''));
                $fecha_fin   = trim($_POST['fecha_fin'] ?? '');
                $motivo_alta = trim($_POST['motivo_alta'] ?? 'Alta médica por curación / mejoría');

                if ($it_id === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $it_id)) {
                    $flash_error = 'Identificador de Incapacidad Temporal no válido.';
                } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_fin)) {
                    $flash_error = 'Debes indicar una fecha de finalización (alta) válida.';
                } else {
                    $it_doc_path = '/IncapacidadesTemporales/' . rawurlencode($it_id);
                    $check_it    = firestore_request('GET', $it_doc_path);

                    if ($check_it['status'] !== 200 || empty($check_it['data']['fields'])) {
                        $flash_error = 'No se encontró el parte de Incapacidad Temporal seleccionado.';
                    } else {
                        $it_actual = parse_firestore_fields($check_it['data']['fields']);

                        if (($it_actual['discordId'] ?? '') !== $target_discord_id) {
                            $flash_error = 'El parte seleccionado no pertenece a este paciente.';
                        } elseif (($it_actual['estado'] ?? '') === 'finalizada') {
                            $flash_error = 'Esta Incapacidad Temporal ya estaba finalizada.';
                        } elseif ($fecha_fin < ($it_actual['fechaInicio'] ?? '')) {
                            $flash_error = 'La fecha de finalización no puede ser anterior a la fecha de inicio (' . ($it_actual['fechaInicio'] ?? '') . ').';
                        } else {
                            $mask = ['estado', 'fechaFin', 'motivoAlta', 'facultativoFin', 'fechaCierreRegistro'];
                            $query_mask = implode('&', array_map(fn($f) => 'updateMask.fieldPaths=' . $f, $mask));

                            $payload = [
                                'fields' => [
                                    'estado'              => ['stringValue' => 'finalizada'],
                                    'fechaFin'            => ['stringValue' => $fecha_fin],
                                    'motivoAlta'          => ['stringValue' => $motivo_alta !== '' ? $motivo_alta : 'Alta médica'],
                                    'facultativoFin'      => ['stringValue' => $nombre_medico],
                                    'fechaCierreRegistro' => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                                ]
                            ];

                            $upd_it = firestore_request('PATCH', $it_doc_path . '?' . $query_mask, $payload);
                            if ($upd_it['status'] === 200) {
                                $flash_msg = 'Incapacidad Temporal finalizada (Alta médica registrada correctamente).';
                            } else {
                                $flash_error = 'No se pudo finalizar la Incapacidad Temporal en Firestore.';
                            }
                        }
                    }
                }
            }
        }
    }
}

// ==========================================
// 3. BUSCAR PACIENTE YA EXISTENTE EN "Ciudadanos"
// ==========================================
if ($paciente_id_get !== '' && preg_match('/^\d{15,22}$/', $paciente_id_get)) {
    $res_pac = firestore_request('GET', '/Ciudadanos/' . rawurlencode($paciente_id_get));
    if ($res_pac['status'] === 200 && !empty($res_pac['data']['fields'])) {
        $paciente_seleccionado = parse_firestore_fields($res_pac['data']['fields']);
        if (empty($paciente_seleccionado['discordId'])) {
            $paciente_seleccionado['discordId'] = $paciente_id_get;
        }
    }
}

if ($termino_busqueda !== '' && !$paciente_seleccionado) {
    $busqueda_realizada = true;

    if (preg_match('/^\d{15,22}$/', $termino_busqueda)) {
        $direct = firestore_request('GET', '/Ciudadanos/' . rawurlencode($termino_busqueda));
        if ($direct['status'] === 200 && !empty($direct['data']['fields'])) {
            $p = parse_firestore_fields($direct['data']['fields']);
            $p['discordId'] = $p['discordId'] ?? $termino_busqueda;
            $paciente_seleccionado = $p;
        }
    }

    if (!$paciente_seleccionado) {
        $all_res = firestore_request('GET', '/Ciudadanos?pageSize=200');
        if ($all_res['status'] === 200 && !empty($all_res['data']['documents'])) {
            $needle = mb_strtolower($termino_busqueda);
            foreach ($all_res['data']['documents'] as $doc) {
                if (empty($doc['fields']) || empty($doc['name'])) {
                    continue;
                }
                $item = parse_firestore_fields($doc['fields']);
                $parts = explode('/', $doc['name']);
                $doc_id = end($parts);
                $item['discordId'] = $item['discordId'] ?? $doc_id;

                $haystack = mb_strtolower(
                    ($item['discordId'] ?? '') . ' ' .
                    ($item['discordUser'] ?? '') . ' ' .
                    ($item['dniNie'] ?? '') . ' ' .
                    ($item['nombre'] ?? '') . ' ' .
                    ($item['apellidos'] ?? '')
                );

                if (str_contains($haystack, $needle)) {
                    $resultados_busqueda[] = $item;
                }
            }

            if (count($resultados_busqueda) === 1) {
                $paciente_seleccionado = $resultados_busqueda[0];
            }
        }
    }
}

// ==========================================
// 4. CARGAR TODAS LAS INCAPACIDADES TEMPORALES DEL PACIENTE
// ==========================================
$incapacidades_paciente = [];
$activas_count = 0;

if ($paciente_seleccionado && !empty($paciente_seleccionado['discordId'])) {
    $it_query = [
        'structuredQuery' => [
            'from' => [
                ['collectionId' => 'IncapacidadesTemporales']
            ],
            'where' => [
                'fieldFilter' => [
                    'field' => ['fieldPath' => 'discordId'],
                    'op'    => 'EQUAL',
                    'value' => ['stringValue' => (string) $paciente_seleccionado['discordId']]
                ]
            ]
        ]
    ];

    $it_res = firestore_request('POST', ':runQuery', $it_query);
    if ($it_res['status'] === 200 && is_array($it_res['data'])) {
        foreach ($it_res['data'] as $row) {
            if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
                $parsed = parse_firestore_fields($row['document']['fields']);
                $parts  = explode('/', $row['document']['name']);
                $parsed['id'] = end($parts);
                if (($parsed['estado'] ?? 'activa') === 'activa') {
                    $activas_count++;
                }
                $incapacidades_paciente[] = $parsed;
            }
        }
    }

    // Ordenar: activas primero y luego por fechaCreacion descendente
    usort($incapacidades_paciente, function (array $a, array $b): int {
        $actA = ($a['estado'] ?? 'activa') === 'activa' ? 0 : 1;
        $actB = ($b['estado'] ?? 'activa') === 'activa' ? 0 : 1;
        if ($actA !== $actB) {
            return $actA <=> $actB;
        }
        return strcmp(($b['fechaCreacion'] ?? ''), ($a['fechaCreacion'] ?? ''));
    });
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Incapacidad Temporal - Panel Médico CSOnline</title>
  <style>
    :root {
      --primary: #00665e;
      --medical: #0b5ed7;
      --medical-dark: #084298;
      --medical-soft: #e7f1ff;
      --success: #059669;
      --danger: #dc2626;
      --warning: #d97706;
      --accent: #e67e22;
      --bg: #f4f7f8;
      --card-bg: #ffffff;
      --text: #1f2933;
      --muted: #52606d;
      --border: #d9e2ec;
    }

    * {
      box-sizing: border-box;
      margin: 0;
      padding: 0;
      font-family: "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
    }

    body {
      background-color: var(--bg);
      color: var(--text);
      min-height: 100vh;
      display: flex;
      flex-direction: column;
    }

    .rp-banner {
      background-color: #102a43;
      color: #ffffff;
      text-align: center;
      padding: 7px 16px;
      font-size: 0.82rem;
      font-weight: 600;
    }

    .rp-banner span {
      background-color: var(--accent);
      color: #fff;
      padding: 2px 8px;
      border-radius: 4px;
      margin-left: 6px;
      font-size: 0.72rem;
      text-transform: uppercase;
    }

    header.top-nav {
      background-color: var(--card-bg);
      border-bottom: 3px solid var(--medical);
      padding: 14px 32px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
    }

    .brand {
      display: flex;
      align-items: center;
      gap: 14px;
    }

    .brand-badge {
      background-color: var(--medical);
      color: #ffffff;
      font-weight: 800;
      font-size: 1.15rem;
      padding: 9px 13px;
      border-radius: 8px;
    }

    .brand-titles h1 {
      font-size: 1.25rem;
      color: var(--medical-dark);
    }

    .brand-titles p {
      font-size: 0.85rem;
      color: var(--muted);
    }

    .btn-back {
      text-decoration: none;
      color: var(--medical-dark);
      font-weight: 600;
      font-size: 0.9rem;
      background: var(--medical-soft);
      border: 1px solid #b6d4fe;
      padding: 8px 14px;
      border-radius: 8px;
    }

    main {
      flex: 1;
      max-width: 1120px;
      width: 100%;
      margin: 28px auto 44px;
      padding: 0 20px;
    }

    .alert-ok {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      color: #065f46;
      padding: 13px 16px;
      border-radius: 8px;
      margin-bottom: 18px;
      font-size: 0.92rem;
    }

    .alert-err {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 13px 16px;
      border-radius: 8px;
      margin-bottom: 18px;
      font-size: 0.92rem;
    }

    .card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--medical);
      border-radius: 12px;
      padding: 24px 28px;
      margin-bottom: 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .card h2 {
      font-size: 1.3rem;
      color: var(--medical-dark);
      margin-bottom: 6px;
    }

    .card p.sub {
      font-size: 0.92rem;
      color: var(--muted);
      margin-bottom: 18px;
    }

    .search-form {
      display: flex;
      gap: 12px;
      flex-wrap: wrap;
    }

    .search-form input[type="text"] {
      flex: 1;
      min-width: 240px;
      padding: 12px 14px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.96rem;
    }

    .btn-primary {
      background: var(--medical);
      color: #ffffff;
      border: none;
      padding: 12px 20px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.95rem;
      cursor: pointer;
      text-decoration: none;
      display: inline-block;
    }

    .btn-primary:hover {
      background: var(--medical-dark);
    }

    .btn-outline {
      background: #ffffff;
      color: var(--medical-dark);
      border: 1px solid var(--medical);
      padding: 10px 16px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.88rem;
      cursor: pointer;
      text-decoration: none;
      display: inline-block;
    }

    .not-registered-box {
      background: #fef2f2;
      border: 1px solid #fecaca;
      border-left: 5px solid var(--danger);
      color: #991b1b;
      padding: 18px 20px;
      border-radius: 10px;
      margin-top: 16px;
      font-size: 0.93rem;
      line-height: 1.5;
    }

    .results-list {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 16px;
    }

    .result-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
      padding: 14px 16px;
      border: 1px solid var(--border);
      border-radius: 8px;
      background: #f8fafc;
    }

    .hint {
      font-size: 0.8rem;
      color: var(--muted);
      margin-top: 4px;
    }

    /* Ficha del Paciente */
    .patient-summary {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 18px;
    }

    .patient-main {
      display: flex;
      align-items: center;
      gap: 18px;
      flex-wrap: wrap;
    }

    .patient-avatar {
      width: 74px;
      height: 74px;
      border-radius: 50%;
      overflow: hidden;
      background: #d9e2ec;
      border: 3px solid var(--medical-soft);
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .patient-avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    .patient-avatar svg {
      width: 44px;
      height: 44px;
      fill: #829ab1;
    }

    .patient-meta-grid {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      font-size: 0.88rem;
      color: var(--muted);
      margin-top: 6px;
    }

    .badge-info {
      background: var(--medical-soft);
      color: var(--medical-dark);
      font-weight: 700;
      padding: 3px 10px;
      border-radius: 999px;
      font-size: 0.8rem;
    }

    .badge-active-count {
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #fde68a;
      font-weight: 800;
      padding: 6px 14px;
      border-radius: 999px;
      font-size: 0.85rem;
    }

    /* Espacio de trabajo en 2 columnas */
    .workspace-grid {
      display: grid;
      grid-template-columns: 1.05fr 0.95fr;
      gap: 24px;
      align-items: start;
    }

    @media (max-width: 920px) {
      .workspace-grid {
        grid-template-columns: 1fr;
      }
    }

    .grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 14px;
    }

    @media (max-width: 560px) {
      .grid-2 {
        grid-template-columns: 1fr;
      }
    }

    .form-group {
      margin-bottom: 16px;
    }

    .form-group label {
      display: block;
      font-weight: 600;
      font-size: 0.9rem;
      margin-bottom: 6px;
    }

    input[type="text"],
    input[type="date"],
    select,
    textarea {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.94rem;
      background: #fff;
    }

    input:focus,
    select:focus,
    textarea:focus {
      outline: none;
      border-color: var(--medical);
      box-shadow: 0 0 0 3px rgba(11, 94, 215, 0.12);
    }

    /* Tarjetas de Incapacidad Temporal */
    .it-card {
      border: 1px solid var(--border);
      border-left: 5px solid var(--warning);
      border-radius: 10px;
      padding: 16px 18px;
      background: #fffbeb;
      margin-bottom: 14px;
    }

    .it-card.finalizada {
      border-left-color: var(--success);
      background: #f8fafc;
    }

    .it-top {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 8px;
    }

    .pill-estado {
      font-size: 0.75rem;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .pill-estado.activa {
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #f59e0b;
    }

    .pill-estado.finalizada {
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #a7f3d0;
    }

    .pill-cont {
      font-size: 0.78rem;
      font-weight: 700;
      color: var(--medical-dark);
      background: var(--medical-soft);
      padding: 3px 10px;
      border-radius: 999px;
    }

    .it-dates {
      font-size: 0.92rem;
      font-weight: 700;
      color: var(--text);
      margin-bottom: 6px;
    }

    .it-body {
      font-size: 0.89rem;
      color: var(--text);
      line-height: 1.45;
      margin-bottom: 8px;
      white-space: pre-line;
    }

    .btn-finish {
      background: var(--success);
      color: #ffffff;
      border: none;
      padding: 8px 14px;
      border-radius: 7px;
      font-weight: 700;
      font-size: 0.85rem;
      cursor: pointer;
      margin-top: 6px;
    }

    .btn-finish:hover {
      background: #047857;
    }

    /* Modal Finalizar I.T. */
    .modal-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(16, 42, 67, 0.58);
      z-index: 1000;
      align-items: center;
      justify-content: center;
      padding: 20px;
    }

    .modal-backdrop.open {
      display: flex;
    }

    .modal-box {
      background: #ffffff;
      max-width: 470px;
      width: 100%;
      border-radius: 12px;
      border-top: 4px solid var(--success);
      padding: 24px;
      box-shadow: 0 14px 34px rgba(0, 0, 0, 0.22);
    }

    .modal-box h3 {
      font-size: 1.25rem;
      color: #065f46;
      margin-bottom: 8px;
    }

    .modal-box p.sub {
      font-size: 0.88rem;
      color: var(--muted);
      margin-bottom: 16px;
    }

    .modal-footer {
      display: flex;
      justify-content: flex-end;
      gap: 10px;
      margin-top: 16px;
    }

    .btn-close {
      background: #f1f5f9;
      color: var(--text);
      border: 1px solid var(--border);
      padding: 9px 15px;
      border-radius: 8px;
      font-weight: 600;
      cursor: pointer;
    }

    footer {
      background-color: #ffffff;
      border-top: 1px solid var(--border);
      text-align: center;
      padding: 16px;
      font-size: 0.82rem;
      color: var(--muted);
    }
  </style>
</head>
<body>

  <div class="rp-banner">
    PLATAFORMA DE SIMULACIÓN — <strong>Cataluña ROLEPLAY</strong> <span>Servidor RP</span>
  </div>

  <header class="top-nav">
    <div class="brand">
      <div class="brand-badge">CSOnline</div>
      <div class="brand-titles">
        <h1>Incapacidad Temporal (I.T.)</h1>
        <p>Panel Médico &bull; SEM de Cataluña (Cataluña ROLEPLAY)</p>
      </div>
    </div>

    <a href="index.php" class="btn-back">&larr; Volver al Panel Médico</a>
  </header>

  <main>
    <?php if ($flash_msg): ?>
      <div class="alert-ok"><?= htmlspecialchars($flash_msg) ?></div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
      <div class="alert-err"><?= htmlspecialchars($flash_error) ?></div>
    <?php endif; ?>

    <!-- 1. BUSCADOR DE USUARIO CON CUENTA YA CREADA -->
    <section class="card">
      <h2>Buscar Paciente Registrado</h2>
      <p class="sub">Busca al ciudadano por <strong>ID de Discord</strong>, <strong>DNI/NIE</strong> o <strong>Nombre y Apellidos</strong>. El paciente debe tener su cuenta creada previamente en CSOnline.</p>

      <form method="GET" class="search-form">
        <input
          type="text"
          name="q"
          placeholder="Ej. 1383368704993005638, 93005638 o Juan Antonio..."
          value="<?= htmlspecialchars($termino_busqueda) ?>"
          required
        />
        <button type="submit" class="btn-primary">Buscar usuario</button>
        <?php if ($paciente_seleccionado || $busqueda_realizada): ?>
          <a href="nueva_incapacidad.php" class="btn-outline">Limpiar</a>
        <?php endif; ?>
      </form>

      <?php if ($busqueda_realizada && !$paciente_seleccionado && empty($resultados_busqueda)): ?>
        <div class="not-registered-box">
          <strong>Paciente no encontrado:</strong> No existe ninguna cuenta registrada en CSOnline para <strong>"<?= htmlspecialchars($termino_busqueda) ?>"</strong>.<br>
          En este módulo no es posible crear cuentas manualmente; el ciudadano debe iniciar sesión primero en <strong>CSOnline &rarr; Acceso Ciudadanía</strong> para dar de alta su perfil.
        </div>
      <?php endif; ?>

      <?php if (count($resultados_busqueda) > 1 && !$paciente_seleccionado): ?>
        <div class="results-list">
          <?php foreach ($resultados_busqueda as $r): ?>
            <div class="result-row">
              <div>
                <strong><?= htmlspecialchars(($r['nombre'] ?? '') . ' ' . ($r['apellidos'] ?? '')) ?></strong>
                <div class="hint">
                  DNI/NIE: <?= htmlspecialchars($r['dniNie'] ?? 'N/D') ?> &bull;
                  ID Discord: <code><?= htmlspecialchars($r['discordId'] ?? '') ?></code>
                </div>
              </div>
              <a href="?paciente_id=<?= urlencode($r['discordId']) ?>" class="btn-primary">Seleccionar paciente</a>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <!-- 2. PACIENTE LOCALIZADO -> CREAR NUEVA INCAPACIDAD TEMPORAL + HISTORIAL DE I.T. -->
    <?php if ($paciente_seleccionado):
      $pac_nombre = trim(($paciente_seleccionado['nombre'] ?? '') . ' ' . ($paciente_seleccionado['apellidos'] ?? ''));
      $pac_foto   = $paciente_seleccionado['fotoPerfil'] ?? '';
    ?>
      <section class="card">
        <div class="patient-summary">
          <div class="patient-main">
            <div class="patient-avatar">
              <?php if (!empty($pac_foto) && str_starts_with($pac_foto, 'data:image/')): ?>
                <img src="<?= htmlspecialchars($pac_foto) ?>" alt="Foto paciente" />
              <?php else: ?>
                <svg viewBox="0 0 24 24" aria-hidden="true">
                  <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/>
                </svg>
              <?php endif; ?>
            </div>

            <div>
              <span class="badge-info">Ciudadano Verificado</span>
              <h2 style="margin-top: 6px;"><?= htmlspecialchars($pac_nombre) ?></h2>
              <div class="patient-meta-grid">
                <span><strong>DNI/NIE:</strong> <?= htmlspecialchars($paciente_seleccionado['dniNie'] ?? 'N/D') ?></span>
                <span>&bull;</span>
                <span><strong>F. Nac.:</strong> <?= htmlspecialchars($paciente_seleccionado['fNacimiento'] ?? 'N/D') ?></span>
                <span>&bull;</span>
                <span><strong>Alta S. Social:</strong> <?= htmlspecialchars($paciente_seleccionado['altaSegSocial'] ?? 'No') ?></span>
                <span>&bull;</span>
                <span><strong>ID Discord:</strong> <code><?= htmlspecialchars($paciente_seleccionado['discordId'] ?? '') ?></code></span>
              </div>
            </div>
          </div>

          <div>
            <span class="badge-active-count">
              I.T. Activas: <?= $activas_count ?> &bull; Total: <?= count($incapacidades_paciente) ?>
            </span>
          </div>
        </div>
      </section>

      <div class="workspace-grid">
        <!-- Formulario: Crear nueva incapacidad Temporal -->
        <section class="card">
          <h2>Crear nueva incapacidad Temporal</h2>
          <p class="sub">Puedes emitir tantas bajas médicas como sean necesarias por distintos motivos para este paciente.</p>

          <form method="POST">
            <input type="hidden" name="action" value="crear_it" />
            <input type="hidden" name="target_discord_id" value="<?= htmlspecialchars($paciente_seleccionado['discordId']) ?>" />

            <div class="grid-2">
              <div class="form-group">
                <label for="fecha_inicio">Fecha de inicio:</label>
                <input
                  type="date"
                  id="fecha_inicio"
                  name="fecha_inicio"
                  value="<?= date('Y-m-d') ?>"
                  required
                />
              </div>

              <div class="form-group">
                <label for="contingencia">Contingencia:</label>
                <select id="contingencia" name="contingencia" required>
                  <?php foreach ($contingencias_validas as $cont): ?>
                    <option value="<?= htmlspecialchars($cont) ?>"><?= htmlspecialchars($cont) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <div class="form-group">
              <label for="dias_estimados">Duración estimada / Revisión (opcional):</label>
              <input
                type="text"
                id="dias_estimados"
                name="dias_estimados"
                placeholder="Ej. 7 días / Revisión el próximo viernes"
              />
            </div>

            <div class="form-group">
              <label for="motivo">Motivo de lo que le pasa (Diagnóstico / Causa):</label>
              <textarea
                id="motivo"
                name="motivo"
                rows="4"
                placeholder="Describe la lesión, patología, limitación funcional y causa de la incapacidad temporal en RP..."
                required
              ></textarea>
            </div>

            <div class="form-group">
              <label for="observaciones">Pautas de reposo y tratamiento (opcional):</label>
              <textarea
                id="observaciones"
                name="observaciones"
                rows="3"
                placeholder="Reposo relativo, evitar esfuerzos físicos, medicación prescrita..."
              ></textarea>
            </div>

            <button type="submit" class="btn-primary" style="width: 100%;">
              Emitir Incapacidad Temporal
            </button>
          </form>
        </section>

        <!-- Listado de Incapacidades Temporales del paciente (con opción de finalizar) -->
        <section class="card">
          <h2>Incapacidades Temporales del Paciente (<?= count($incapacidades_paciente) ?>)</h2>
          <p class="sub">Gestiona las bajas vigentes o finalízalas cuando el paciente reciba el alta médica.</p>

          <?php if (empty($incapacidades_paciente)): ?>
            <p class="hint">Este usuario no tiene ninguna Incapacidad Temporal registrada todavía.</p>
          <?php else: ?>
            <?php foreach ($incapacidades_paciente as $it):
              $estado_it = strtolower(trim($it['estado'] ?? 'activa'));
              $dt_ini = DateTime::createFromFormat('Y-m-d', $it['fechaInicio'] ?? '');
              $ini_fmt = $dt_ini ? $dt_ini->format('d/m/Y') : ($it['fechaInicio'] ?? '');

              $fin_fmt = '';
              if (!empty($it['fechaFin'])) {
                  $dt_fin = DateTime::createFromFormat('Y-m-d', $it['fechaFin']);
                  $fin_fmt = $dt_fin ? $dt_fin->format('d/m/Y') : $it['fechaFin'];
              }
            ?>
              <article class="it-card <?= $estado_it === 'finalizada' ? 'finalizada' : '' ?>">
                <div class="it-top">
                  <span class="pill-estado <?= htmlspecialchars($estado_it) ?>">
                    <?= $estado_it === 'activa' ? 'Activa (De baja)' : 'Finalizada (Alta)' ?>
                  </span>
                  <span class="pill-cont"><?= htmlspecialchars($it['contingencia'] ?? 'Enfermedad Común') ?></span>
                </div>

                <div class="it-dates">
                  Inicio: <?= htmlspecialchars($ini_fmt) ?>
                  <?php if ($fin_fmt !== ''): ?>
                    &rarr; Finalizada: <?= htmlspecialchars($fin_fmt) ?>
                  <?php endif; ?>
                </div>

                <?php if (!empty($it['diasEstimados'])): ?>
                  <div class="hint" style="margin-bottom: 6px;">
                    <strong>Estimación:</strong> <?= htmlspecialchars($it['diasEstimados']) ?>
                  </div>
                <?php endif; ?>

                <div class="it-body">
                  <strong>Motivo:</strong> <?= htmlspecialchars($it['motivo'] ?? '') ?>
                </div>

                <?php if (!empty($it['observaciones'])): ?>
                  <div class="it-body" style="color: var(--muted);">
                    <strong>Indicaciones:</strong> <?= htmlspecialchars($it['observaciones']) ?>
                  </div>
                <?php endif; ?>

                <div class="hint">
                  Emitida por: <strong><?= htmlspecialchars($it['facultativoInicio'] ?? 'Facultativo SEM') ?></strong>
                  <?php if ($estado_it === 'finalizada'): ?>
                    <br>Alta firmada por: <strong><?= htmlspecialchars($it['facultativoFin'] ?? 'Facultativo SEM') ?></strong>
                    <?php if (!empty($it['motivoAlta'])): ?>
                      (<?= htmlspecialchars($it['motivoAlta']) ?>)
                    <?php endif; ?>
                  <?php endif; ?>
                </div>

                <?php if ($estado_it === 'activa'): ?>
                  <button
                    type="button"
                    class="btn-finish"
                    onclick='abrirModalFinalizar(<?= json_encode([
                        "id"          => $it["id"],
                        "fechaInicio" => $it["fechaInicio"] ?? "",
                        "iniFmt"      => $ini_fmt,
                        "motivo"      => $it["motivo"] ?? ""
                    ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                  >
                    Finalizar Incapacidad Temporal (Dar de Alta)
                  </button>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          <?php endif; ?>
        </section>
      </div>
    <?php endif; ?>
  </main>

  <!-- MODAL PARA FINALIZAR INCAPACIDAD TEMPORAL -->
  <div class="modal-backdrop" id="modalFinalizar" onclick="if(event.target===this)cerrarModalFinalizar()">
    <div class="modal-box">
      <h3>Finalizar Incapacidad Temporal</h3>
      <p class="sub" id="finalizarResumen"></p>

      <form method="POST">
        <input type="hidden" name="action" value="finalizar_it" />
        <input type="hidden" name="target_discord_id" value="<?= htmlspecialchars($paciente_seleccionado['discordId'] ?? '') ?>" />
        <input type="hidden" name="it_id" id="fin_it_id" />

        <div class="form-group">
          <label for="fecha_fin">Fecha de finalización (Alta médica):</label>
          <input type="date" id="fecha_fin" name="fecha_fin" value="<?= date('Y-m-d') ?>" required />
        </div>

        <div class="form-group">
          <label for="motivo_alta">Motivo del alta:</label>
          <input
            type="text"
            id="motivo_alta"
            name="motivo_alta"
            value="Alta médica por curación / mejoría"
            placeholder="Ej. Curación completa, mejoría clínica..."
            required
          />
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-close" onclick="cerrarModalFinalizar()">Cancelar</button>
          <button type="submit" class="btn-finish" style="margin-top:0; padding: 10px 16px;">Confirmar Alta</button>
        </div>
      </form>
    </div>
  </div>

  <footer>
    <strong>CSOnline — Panel Médico</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const modalFinalizar = document.getElementById('modalFinalizar');

    function abrirModalFinalizar(it) {
      document.getElementById('fin_it_id').value = it.id;
      const fechaFinInput = document.getElementById('fecha_fin');
      if (it.fechaInicio) {
        fechaFinInput.min = it.fechaInicio;
      }
      document.getElementById('finalizarResumen').textContent =
        'Vas a finalizar la Incapacidad Temporal iniciada el ' + it.iniFmt + ' (' + it.motivo.substring(0, 80) + ').';
      modalFinalizar.classList.add('open');
    }

    function cerrarModalFinalizar() {
      modalFinalizar.classList.remove('open');
    }
  </script>
</body>
</html>
