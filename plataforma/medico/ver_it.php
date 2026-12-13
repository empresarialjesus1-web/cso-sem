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
      <title>Acceso Denegado - Ver I.T. CSOnline</title>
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
        <p>No dispones del rol acreditado de personal sanitario en Discord (<code>1576216043091927161</code>) para consultar las Incapacidades Temporales.</p>
        <a href="../index.php">Volver al selector de portal</a>
      </div>
    </body>
    </html>
    <?php
    exit;
}

$medico_perfil = $_SESSION['medico_perfil'] ?? null;
$nombre_medico = $medico_perfil
    ? trim(($medico_perfil['nombre'] ?? '') . ' ' . ($medico_perfil['apellido1'] ?? '') . ' ' . ($medico_perfil['apellido2'] ?? ''))
    : ($usuario['nick'] ?: $usuario['username']);

$flash_msg   = null;
$flash_error = null;

// ==========================================
// 2. FINALIZAR I.T. DIRECTAMENTE DESDE LA VISTA
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'finalizar_it') {
    $it_id       = basename(trim($_POST['it_id'] ?? ''));
    $fecha_fin   = trim($_POST['fecha_fin'] ?? '');
    $motivo_alta = trim($_POST['motivo_alta'] ?? 'Alta médica por curación / mejoría');

    if ($it_id === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $it_id)) {
        $flash_error = 'Identificador de Incapacidad Temporal no válido.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_fin)) {
        $flash_error = 'Debes indicar una fecha de finalización válida.';
    } else {
        $it_doc_path = '/IncapacidadesTemporales/' . rawurlencode($it_id);
        $check_it    = firestore_request('GET', $it_doc_path);

        if ($check_it['status'] !== 200 || empty($check_it['data']['fields'])) {
            $flash_error = 'No se encontró el parte de Incapacidad Temporal.';
        } else {
            $it_actual = parse_firestore_fields($check_it['data']['fields']);

            if (($it_actual['estado'] ?? '') === 'finalizada') {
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
                    $flash_msg = 'Incapacidad Temporal finalizada correctamente.';
                } else {
                    $flash_error = 'No se pudo actualizar el parte en Firestore.';
                }
            }
        }
    }
}

// ==========================================
// 3. OBTENER TODAS LAS INCAPACIDADES TEMPORALES
// ==========================================
$res_all = firestore_request('GET', '/IncapacidadesTemporales?pageSize=300');
$todas_it = [];
$total_activas = 0;
$total_finalizadas = 0;

if ($res_all['status'] === 200 && !empty($res_all['data']['documents'])) {
    foreach ($res_all['data']['documents'] as $doc) {
        if (empty($doc['fields']) || empty($doc['name'])) {
            continue;
        }
        $item = parse_firestore_fields($doc['fields']);
        $parts = explode('/', $doc['name']);
        $item['id'] = end($parts);

        $est = strtolower(trim($item['estado'] ?? 'activa'));
        $item['estadoNorm'] = $est;

        if ($est === 'activa') {
            $total_activas++;
        } else {
            $total_finalizadas++;
        }

        $todas_it[] = $item;
    }
}

// ==========================================
// 4. APLICAR FILTROS (ESTADO, FECHAS, CONTINGENCIA, TEXTO)
// ==========================================
// Por defecto muestra las activas ("activa"), pudiendo cambiar a "todas" o "finalizada"
$filtro_estado       = $_GET['estado'] ?? 'activa';
$filtro_desde        = trim($_GET['desde'] ?? '');
$filtro_hasta        = trim($_GET['hasta'] ?? '');
$filtro_contingencia = trim($_GET['contingencia'] ?? '');
$filtro_texto        = trim($_GET['q'] ?? '');

$filtradas_it = array_filter($todas_it, function (array $it) use (
    $filtro_estado,
    $filtro_desde,
    $filtro_hasta,
    $filtro_contingencia,
    $filtro_texto
): bool {
    // 1. Filtro por estado
    if ($filtro_estado !== 'todas' && ($it['estadoNorm'] ?? 'activa') !== $filtro_estado) {
        return false;
    }

    // 2. Filtro por fecha de inicio (desde / hasta)
    $f_ini = $it['fechaInicio'] ?? '';
    if ($filtro_desde !== '' && $f_ini !== '' && $f_ini < $filtro_desde) {
        return false;
    }
    if ($filtro_hasta !== '' && $f_ini !== '' && $f_ini > $filtro_hasta) {
        return false;
    }

    // 3. Filtro por contingencia
    if ($filtro_contingencia !== '' && ($it['contingencia'] ?? '') !== $filtro_contingencia) {
        return false;
    }

    // 4. Filtro por búsqueda libre (paciente, DNI, ID Discord, motivo, médico)
    if ($filtro_texto !== '') {
        $needle = mb_strtolower($filtro_texto);
        $haystack = mb_strtolower(
            ($it['pacienteNombre'] ?? '') . ' ' .
            ($it['pacienteDni'] ?? '') . ' ' .
            ($it['discordId'] ?? '') . ' ' .
            ($it['motivo'] ?? '') . ' ' .
            ($it['facultativoInicio'] ?? '')
        );
        if (!str_contains($haystack, $needle)) {
            return false;
        }
    }

    return true;
});

// Ordenar: activas primero, luego por fechaInicio descendente
usort($filtradas_it, function (array $a, array $b): int {
    $actA = ($a['estadoNorm'] ?? 'activa') === 'activa' ? 0 : 1;
    $actB = ($b['estadoNorm'] ?? 'activa') === 'activa' ? 0 : 1;
    if ($actA !== $actB) {
        return $actA <=> $actB;
    }
    return strcmp(($b['fechaInicio'] ?? ''), ($a['fechaInicio'] ?? ''));
});

$contingencias_lista = [
    'Enfermedad Común',
    'Accidente Laboral',
    'Accidente No Laboral',
    'Enfermedad Profesional'
];
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Ver Incapacidades Temporales - Panel Médico CSOnline</title>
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

    .top-buttons {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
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

    .btn-new {
      text-decoration: none;
      color: #ffffff;
      font-weight: 700;
      font-size: 0.9rem;
      background: var(--medical);
      padding: 8px 15px;
      border-radius: 8px;
    }

    .btn-new:hover {
      background: var(--medical-dark);
    }

    main {
      flex: 1;
      max-width: 1220px;
      width: 100%;
      margin: 26px auto 44px;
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

    /* Resumen numérico superior */
    .stats-row {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
      gap: 16px;
      margin-bottom: 22px;
    }

    .stat-box {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 4px solid var(--medical);
      border-radius: 10px;
      padding: 16px 20px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.03);
    }

    .stat-box.activas { border-left-color: var(--warning); }
    .stat-box.finalizadas { border-left-color: var(--success); }

    .stat-box span {
      display: block;
      font-size: 0.8rem;
      text-transform: uppercase;
      font-weight: 700;
      color: var(--muted);
      margin-bottom: 4px;
    }

    .stat-box strong {
      font-size: 1.65rem;
      color: var(--text);
    }

    /* Panel de Filtros */
    .filter-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--medical);
      border-radius: 12px;
      padding: 20px 24px;
      margin-bottom: 22px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .filter-grid {
      display: grid;
      grid-template-columns: 1.5fr 1fr 1fr 1fr 1.1fr;
      gap: 14px;
      align-items: end;
    }

    @media (max-width: 980px) {
      .filter-grid {
        grid-template-columns: 1fr 1fr;
      }
    }

    @media (max-width: 560px) {
      .filter-grid {
        grid-template-columns: 1fr;
      }
    }

    .filter-group label {
      display: block;
      font-size: 0.82rem;
      font-weight: 700;
      color: var(--muted);
      margin-bottom: 5px;
    }

    .filter-group input,
    .filter-group select {
      width: 100%;
      padding: 9px 11px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.9rem;
      background: #ffffff;
    }

    .filter-actions {
      display: flex;
      gap: 10px;
      margin-top: 14px;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
    }

    .btn-filter {
      background: var(--medical);
      color: #fff;
      border: none;
      padding: 9px 18px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.9rem;
      cursor: pointer;
    }

    .btn-filter:hover {
      background: var(--medical-dark);
    }

    .btn-reset {
      text-decoration: none;
      background: #f1f5f9;
      color: var(--text);
      border: 1px solid var(--border);
      padding: 8px 15px;
      border-radius: 8px;
      font-weight: 600;
      font-size: 0.88rem;
    }

    /* Tabla de Incapacidades Temporales */
    .table-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      overflow: hidden;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .table-responsive {
      width: 100%;
      overflow-x: auto;
    }

    table.it-table {
      width: 100%;
      border-collapse: collapse;
      min-width: 860px;
    }

    table.it-table thead {
      background-color: #f0f4f8;
      border-bottom: 2px solid var(--border);
    }

    table.it-table th {
      text-align: left;
      padding: 13px 16px;
      font-size: 0.8rem;
      text-transform: uppercase;
      letter-spacing: 0.4px;
      color: var(--muted);
      font-weight: 800;
    }

    table.it-table td {
      padding: 14px 16px;
      border-bottom: 1px solid #eef2f6;
      font-size: 0.91rem;
      vertical-align: middle;
    }

    table.it-table tbody tr:hover {
      background-color: #f8fafc;
    }

    .patient-cell strong {
      display: block;
      color: var(--text);
      font-size: 0.96rem;
    }

    .patient-cell small {
      color: var(--muted);
      font-size: 0.8rem;
    }

    .badge-estado {
      display: inline-block;
      font-size: 0.75rem;
      font-weight: 800;
      padding: 4px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .badge-estado.activa {
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #f59e0b;
    }

    .badge-estado.finalizada {
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #a7f3d0;
    }

    .badge-cont {
      display: inline-block;
      background: var(--medical-soft);
      color: var(--medical-dark);
      font-size: 0.78rem;
      font-weight: 700;
      padding: 3px 9px;
      border-radius: 6px;
    }

    .motivo-preview {
      max-width: 260px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
      color: var(--muted);
    }

    .row-actions {
      display: flex;
      gap: 8px;
      flex-wrap: nowrap;
    }

    .btn-detail {
      background: var(--medical-soft);
      color: var(--medical-dark);
      border: 1px solid #b6d4fe;
      padding: 7px 12px;
      border-radius: 7px;
      font-weight: 700;
      font-size: 0.82rem;
      cursor: pointer;
    }

    .btn-detail:hover {
      background: #cfe2ff;
    }

    .btn-alta-sm {
      background: var(--success);
      color: #ffffff;
      border: none;
      padding: 7px 11px;
      border-radius: 7px;
      font-weight: 700;
      font-size: 0.82rem;
      cursor: pointer;
    }

    .btn-alta-sm:hover {
      background: #047857;
    }

    .empty-row {
      text-align: center;
      padding: 36px 20px !important;
      color: var(--muted);
    }

    /* ==========================================
       MODAL DETALLE DE INCAPACIDAD TEMPORAL
       ========================================== */
    .modal-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(16, 42, 67, 0.6);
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
      max-width: 620px;
      width: 100%;
      border-radius: 12px;
      border-top: 5px solid var(--medical);
      padding: 26px;
      box-shadow: 0 16px 36px rgba(0, 0, 0, 0.24);
      max-height: 92vh;
      overflow-y: auto;
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 16px;
      padding-bottom: 12px;
      border-bottom: 1px solid #eef2f6;
    }

    .modal-header h3 {
      font-size: 1.3rem;
      color: var(--medical-dark);
    }

    .modal-x {
      background: none;
      border: none;
      font-size: 1.5rem;
      color: var(--muted);
      cursor: pointer;
      line-height: 1;
    }

    .detail-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
      margin-bottom: 16px;
    }

    @media (max-width: 520px) {
      .detail-grid {
        grid-template-columns: 1fr;
      }
    }

    .detail-field {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      padding: 10px 12px;
    }

    .detail-field.full {
      grid-column: 1 / -1;
    }

    .detail-field span {
      display: block;
      font-size: 0.74rem;
      text-transform: uppercase;
      font-weight: 700;
      color: var(--muted);
      margin-bottom: 4px;
    }

    .detail-field p {
      font-size: 0.93rem;
      color: var(--text);
      line-height: 1.45;
      white-space: pre-line;
    }

    .alta-subform {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      border-radius: 10px;
      padding: 16px;
      margin-top: 16px;
    }

    .alta-subform h4 {
      color: #065f46;
      font-size: 1rem;
      margin-bottom: 10px;
    }

    .alta-row {
      display: grid;
      grid-template-columns: 1fr 1.5fr;
      gap: 10px;
      margin-bottom: 12px;
    }

    @media (max-width: 520px) {
      .alta-row {
        grid-template-columns: 1fr;
      }
    }

    .alta-subform label {
      display: block;
      font-size: 0.82rem;
      font-weight: 700;
      color: #065f46;
      margin-bottom: 4px;
    }

    .alta-subform input {
      width: 100%;
      padding: 8px 10px;
      border: 1px solid #6ee7b7;
      border-radius: 7px;
      font-size: 0.9rem;
    }

    .modal-footer {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-top: 18px;
      gap: 10px;
      flex-wrap: wrap;
    }

    .btn-close {
      background: #f1f5f9;
      color: var(--text);
      border: 1px solid var(--border);
      padding: 9px 16px;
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
        <h1>Registro General de Incapacidades Temporales</h1>
        <p>Panel Médico &bull; SEM de Cataluña (Cataluña ROLEPLAY)</p>
      </div>
    </div>

    <div class="top-buttons">
      <a href="nueva_incapacidad.php" class="btn-new">+ Nueva Incapacidad Temporal</a>
      <a href="index.php" class="btn-back">&larr; Volver al Panel Médico</a>
    </div>
  </header>

  <main>
    <?php if ($flash_msg): ?>
      <div class="alert-ok"><?= htmlspecialchars($flash_msg) ?></div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
      <div class="alert-err"><?= htmlspecialchars($flash_error) ?></div>
    <?php endif; ?>

    <!-- Estadísticas rápidas -->
    <section class="stats-row">
      <div class="stat-box activas">
        <span>Incapacidades Activas</span>
        <strong><?= $total_activas ?></strong>
      </div>
      <div class="stat-box finalizadas">
        <span>Incapacidades Finalizadas</span>
        <strong><?= $total_finalizadas ?></strong>
      </div>
      <div class="stat-box">
        <span>Mostrando en Tabla</span>
        <strong><?= count($filtradas_it) ?></strong>
      </div>
    </section>

    <!-- Filtros -->
    <section class="filter-card">
      <form method="GET">
        <div class="filter-grid">
          <div class="filter-group">
            <label for="q">Buscar paciente / DNI / Motivo:</label>
            <input
              type="text"
              id="q"
              name="q"
              placeholder="Nombre, DNI, ID Discord o diagnóstico..."
              value="<?= htmlspecialchars($filtro_texto) ?>"
            />
          </div>

          <div class="filter-group">
            <label for="estado">Estado:</label>
            <select id="estado" name="estado">
              <option value="activa" <?= $filtro_estado === 'activa' ? 'selected' : '' ?>>Activas (De baja)</option>
              <option value="finalizada" <?= $filtro_estado === 'finalizada' ? 'selected' : '' ?>>Finalizadas (Alta)</option>
              <option value="todas" <?= $filtro_estado === 'todas' ? 'selected' : '' ?>>Todas</option>
            </select>
          </div>

          <div class="filter-group">
            <label for="contingencia">Contingencia:</label>
            <select id="contingencia" name="contingencia">
              <option value="">Todas las contingencias</option>
              <?php foreach ($contingencias_lista as $c): ?>
                <option value="<?= htmlspecialchars($c) ?>" <?= $filtro_contingencia === $c ? 'selected' : '' ?>>
                  <?= htmlspecialchars($c) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="filter-group">
            <label for="desde">Fecha inicio desde:</label>
            <input type="date" id="desde" name="desde" value="<?= htmlspecialchars($filtro_desde) ?>" />
          </div>

          <div class="filter-group">
            <label for="hasta">Fecha inicio hasta:</label>
            <input type="date" id="hasta" name="hasta" value="<?= htmlspecialchars($filtro_hasta) ?>" />
          </div>
        </div>

        <div class="filter-actions">
          <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <button type="submit" class="btn-filter">Aplicar filtros</button>
            <a href="ver_it.php" class="btn-reset">Limpiar filtros (Solo activas)</a>
            <a href="ver_it.php?estado=todas" class="btn-reset">Ver histórico completo</a>
          </div>
        </div>
      </form>
    </section>

    <!-- Tabla de resultados -->
    <section class="table-card">
      <div class="table-responsive">
        <table class="it-table">
          <thead>
            <tr>
              <th>Paciente</th>
              <th>Estado</th>
              <th>Contingencia</th>
              <th>Fecha Inicio</th>
              <th>Fecha Fin</th>
              <th>Motivo / Diagnóstico</th>
              <th>Facultativo</th>
              <th>Acciones</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($filtradas_it)): ?>
              <tr>
                <td colspan="8" class="empty-row">
                  No se han encontrado Incapacidades Temporales con los filtros seleccionados.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($filtradas_it as $it):
                $est     = $it['estadoNorm'] ?? 'activa';
                $dt_ini  = DateTime::createFromFormat('Y-m-d', $it['fechaInicio'] ?? '');
                $ini_fmt = $dt_ini ? $dt_ini->format('d/m/Y') : ($it['fechaInicio'] ?? 'N/D');

                $fin_fmt = 'En curso';
                if (!empty($it['fechaFin'])) {
                    $dt_fin  = DateTime::createFromFormat('Y-m-d', $it['fechaFin']);
                    $fin_fmt = $dt_fin ? $dt_fin->format('d/m/Y') : $it['fechaFin'];
                }

                $detail_payload = json_encode([
                    'id'                => $it['id'],
                    'pacienteNombre'    => $it['pacienteNombre'] ?? 'Paciente',
                    'pacienteDni'       => $it['pacienteDni'] ?? 'N/D',
                    'discordId'         => $it['discordId'] ?? '',
                    'estado'            => $est,
                    'contingencia'      => $it['contingencia'] ?? 'Enfermedad Común',
                    'fechaInicio'       => $it['fechaInicio'] ?? '',
                    'fechaInicioFmt'    => $ini_fmt,
                    'fechaFinFmt'       => $fin_fmt,
                    'diasEstimados'     => $it['diasEstimados'] ?? '',
                    'motivo'            => $it['motivo'] ?? '',
                    'observaciones'     => $it['observaciones'] ?? '',
                    'facultativoInicio' => $it['facultativoInicio'] ?? 'Facultativo SEM',
                    'facultativoFin'    => $it['facultativoFin'] ?? '',
                    'motivoAlta'        => $it['motivoAlta'] ?? ''
                ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
              ?>
                <tr>
                  <td class="patient-cell">
                    <strong><?= htmlspecialchars($it['pacienteNombre'] ?? 'Sin nombre') ?></strong>
                    <small>DNI: <?= htmlspecialchars($it['pacienteDni'] ?? 'N/D') ?></small>
                  </td>
                  <td>
                    <span class="badge-estado <?= htmlspecialchars($est) ?>">
                      <?= $est === 'activa' ? 'Activa' : 'Finalizada' ?>
                    </span>
                  </td>
                  <td>
                    <span class="badge-cont"><?= htmlspecialchars($it['contingencia'] ?? 'Enfermedad Común') ?></span>
                  </td>
                  <td><strong><?= htmlspecialchars($ini_fmt) ?></strong></td>
                  <td><?= htmlspecialchars($fin_fmt) ?></td>
                  <td>
                    <div class="motivo-preview" title="<?= htmlspecialchars($it['motivo'] ?? '') ?>">
                      <?= htmlspecialchars($it['motivo'] ?? '') ?>
                    </div>
                  </td>
                  <td><?= htmlspecialchars($it['facultativoInicio'] ?? 'Facultativo SEM') ?></td>
                  <td>
                    <div class="row-actions">
                      <button type="button" class="btn-detail" onclick='abrirDetalleIT(<?= $detail_payload ?>, false)'>
                        Ver detalle
                      </button>
                      <?php if ($est === 'activa'): ?>
                        <button type="button" class="btn-alta-sm" onclick='abrirDetalleIT(<?= $detail_payload ?>, true)'>
                          Finalizar
                        </button>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </section>
  </main>

  <!-- MODAL DETALLE Y FINALIZACIÓN DE INCAPACIDAD TEMPORAL -->
  <div class="modal-backdrop" id="modalDetalleIT" onclick="if(event.target===this)cerrarDetalleIT()">
    <div class="modal-box">
      <div class="modal-header">
        <h3>Detalle de Incapacidad Temporal</h3>
        <button type="button" class="modal-x" onclick="cerrarDetalleIT()">&times;</button>
      </div>

      <div class="detail-grid">
        <div class="detail-field">
          <span>Paciente</span>
          <p id="det_paciente"></p>
        </div>
        <div class="detail-field">
          <span>DNI/NIE &bull; ID Discord</span>
          <p id="det_dni_discord"></p>
        </div>
        <div class="detail-field">
          <span>Estado</span>
          <p id="det_estado"></p>
        </div>
        <div class="detail-field">
          <span>Contingencia</span>
          <p id="det_contingencia"></p>
        </div>
        <div class="detail-field">
          <span>Fecha de Inicio</span>
          <p id="det_inicio"></p>
        </div>
        <div class="detail-field">
          <span>Fecha de Fin / Duración</span>
          <p id="det_fin"></p>
        </div>
        <div class="detail-field full">
          <span>Motivo / Diagnóstico Clínico</span>
          <p id="det_motivo"></p>
        </div>
        <div class="detail-field full" id="det_obs_wrap">
          <span>Pautas de Reposo y Observaciones</span>
          <p id="det_observaciones"></p>
        </div>
        <div class="detail-field full">
          <span>Registro Facultativo</span>
          <p id="det_facultativos"></p>
        </div>
      </div>

      <!-- Formulario de finalización si la I.T. sigue activa -->
      <div class="alta-subform" id="altaSubform" style="display: none;">
        <h4>Finalizar Incapacidad Temporal (Emitir Alta Médica)</h4>
        <form method="POST">
          <input type="hidden" name="action" value="finalizar_it" />
          <input type="hidden" name="it_id" id="det_it_id" />

          <div class="alta-row">
            <div>
              <label for="det_fecha_fin">Fecha de finalización:</label>
              <input type="date" id="det_fecha_fin" name="fecha_fin" value="<?= date('Y-m-d') ?>" required />
            </div>
            <div>
              <label for="det_motivo_alta">Motivo del alta:</label>
              <input type="text" id="det_motivo_alta" name="motivo_alta" value="Alta médica por curación / mejoría" required />
            </div>
          </div>

          <button type="submit" class="btn-alta-sm" style="padding: 9px 16px;">Confirmar Alta y Finalizar I.T.</button>
        </form>
      </div>

      <div class="modal-footer">
        <a id="det_gestionar_paciente" href="#" class="btn-reset">Ver historial completo del paciente</a>
        <button type="button" class="btn-close" onclick="cerrarDetalleIT()">Cerrar</button>
      </div>
    </div>
  </div>

  <footer>
    <strong>CSOnline — Panel Médico</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const modalDetalle = document.getElementById('modalDetalleIT');

    function abrirDetalleIT(it, focusAlta) {
      document.getElementById('det_paciente').textContent = it.pacienteNombre;
      document.getElementById('det_dni_discord').textContent = it.pacienteDni + ' • ' + it.discordId;
      document.getElementById('det_estado').textContent = it.estado === 'activa' ? 'ACTIVA (De baja)' : 'FINALIZADA (Alta médica)';
      document.getElementById('det_contingencia').textContent = it.contingencia;
      document.getElementById('det_inicio').textContent = it.fechaInicioFmt;

      let finTexto = it.fechaFinFmt;
      if (it.diasEstimados) {
        finTexto += ' (Estimación: ' + it.diasEstimados + ')';
      }
      document.getElementById('det_fin').textContent = finTexto;
      document.getElementById('det_motivo').textContent = it.motivo || 'Sin especificar';

      const obsWrap = document.getElementById('det_obs_wrap');
      if (it.observaciones) {
        obsWrap.style.display = 'block';
        document.getElementById('det_observaciones').textContent = it.observaciones;
      } else {
        obsWrap.style.display = 'none';
      }

      let firma = 'Baja emitida por: ' + it.facultativoInicio;
      if (it.estado === 'finalizada') {
        firma += '\nAlta firmada por: ' + (it.facultativoFin || 'Facultativo SEM');
        if (it.motivoAlta) {
          firma += ' (' + it.motivoAlta + ')';
        }
      }
      document.getElementById('det_facultativos').textContent = firma;

      document.getElementById('det_gestionar_paciente').href =
        'nueva_incapacidad.php?paciente_id=' + encodeURIComponent(it.discordId);

      const altaSubform = document.getElementById('altaSubform');
      if (it.estado === 'activa') {
        altaSubform.style.display = 'block';
        document.getElementById('det_it_id').value = it.id;
        const fFinInput = document.getElementById('det_fecha_fin');
        if (it.fechaInicio) {
          fFinInput.min = it.fechaInicio;
        }
        if (focusAlta) {
          setTimeout(() => fFinInput.focus(), 80);
        }
      } else {
        altaSubform.style.display = 'none';
      }

      modalDetalle.classList.add('open');
    }

    function cerrarDetalleIT() {
      modalDetalle.classList.remove('open');
    }
  </script>
</body>
</html>
