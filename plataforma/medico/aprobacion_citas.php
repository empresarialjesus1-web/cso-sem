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

function discord_api_json(string $method, string $endpoint, ?array $payload = null): array {
    $url = 'https://discord.com/api/v10' . $endpoint;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    $headers = [
        'Authorization: Bot ' . BOT_TOKEN,
        'Accept: application/json'
    ];

    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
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

function discord_send_dm(string $recipient_id, string $message): array {
    // 1. Abrir o recuperar canal DM con el usuario
    $dm_res = discord_api_json('POST', '/users/@me/channels', [
        'recipient_id' => $recipient_id
    ]);

    if (($dm_res['status'] !== 200 && $dm_res['status'] !== 201) || empty($dm_res['data']['id'])) {
        return [
            'ok'    => false,
            'error' => 'No se pudo abrir canal MD con el usuario (puede tener los MD cerrados).'
        ];
    }

    $channel_id = $dm_res['data']['id'];

    // 2. Enviar mensaje al canal DM
    $msg_res = discord_api_json('POST', '/channels/' . $channel_id . '/messages', [
        'content' => $message
    ]);

    if ($msg_res['status'] === 200 || $msg_res['status'] === 201) {
        return ['ok' => true, 'error' => null];
    }

    return [
        'ok'    => false,
        'error' => 'Discord rechazó el envío del MD (HTTP ' . $msg_res['status'] . ').'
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
$member_res = discord_api_json('GET', '/guilds/' . GUILD_ID . '/members/' . $discord_id);
$tiene_rol_medico = false;

if ($member_res['status'] === 200) {
    $roles_discord = $member_res['data']['roles'] ?? [];
    $tiene_rol_medico = in_array(ROL_MEDICO_ID, $roles_discord, true);
    $_SESSION['csonline_user']['es_medico'] = $tiene_rol_medico;
}

if (!$tiene_rol_medico) {
    http_response_code(403);
    die('Acceso denegado: no dispones del rol sanitario acreditado.');
}

// Nombre del facultativo para firmar la gestión
$medico_perfil = $_SESSION['medico_perfil'] ?? null;
$nombre_medico = $medico_perfil
    ? trim(($medico_perfil['nombre'] ?? '') . ' ' . ($medico_perfil['apellido1'] ?? '') . ' ' . ($medico_perfil['apellido2'] ?? ''))
    : ($usuario['nick'] ?: $usuario['username']);

$horas_validas = [
    '16:00', '16:30',
    '17:00', '17:30',
    '18:00', '18:30',
    '19:00', '19:30',
    '20:00'
];

$flash_msg   = null;
$flash_warn  = null;
$flash_error = null;

// ==========================================
// 2. PROCESAR RESOLUCIÓN DE CITA (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion  = trim($_POST['accion'] ?? '');
    $cita_id = basename(trim($_POST['cita_id'] ?? ''));

    if ($cita_id === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $cita_id)) {
        $flash_error = 'Identificador de cita no válido.';
    } else {
        $doc_path  = '/Citas/' . rawurlencode($cita_id);
        $check_res = firestore_request('GET', $doc_path);

        if ($check_res['status'] !== 200 || empty($check_res['data']['fields'])) {
            $flash_error = 'No se ha encontrado la cita seleccionada.';
        } else {
            $cita = parse_firestore_fields($check_res['data']['fields']);
            $paciente_discord_id = $cita['discordId'] ?? '';

            if ($accion === 'aprobar') {
                // --- APROBAR CITA ---
                $observaciones = trim($_POST['observaciones'] ?? '');
                $nota_final = $observaciones !== ''
                    ? $observaciones
                    : 'Guarde y apunte esta cita, gracias';

                $mask = ['estado', 'observacionesMedico', 'facultativoNombre', 'facultativoDiscordId', 'fechaResolucion'];
                $query_mask = implode('&', array_map(fn($f) => 'updateMask.fieldPaths=' . $f, $mask));

                $payload = [
                    'fields' => [
                        'estado'               => ['stringValue' => 'aprobada'],
                        'observacionesMedico'  => ['stringValue' => $nota_final],
                        'facultativoNombre'    => ['stringValue' => $nombre_medico],
                        'facultativoDiscordId' => ['stringValue' => $discord_id],
                        'fechaResolucion'      => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                    ]
                ];

                $upd = firestore_request('PATCH', $doc_path . '?' . $query_mask, $payload);

                if ($upd['status'] === 200) {
                    $dt = DateTime::createFromFormat('Y-m-d', $cita['fecha'] ?? '');
                    $fecha_dm = $dt ? $dt->format('d/m/Y') : ($cita['fecha'] ?? '');
                    $hora_dm  = $cita['hora'] ?? '';

                    $texto_dm = "TU cita para el día {$fecha_dm} a las {$hora_dm} ha quedado en estado de aprobada.\n"
                              . "Guarde y apunte esta cita, gracias 🌸 😊";

                    if ($observaciones !== '') {
                        $texto_dm .= "\nIndicaciones del facultativo: {$observaciones}";
                    }

                    $dm_result = $paciente_discord_id !== ''
                        ? discord_send_dm($paciente_discord_id, $texto_dm)
                        : ['ok' => false, 'error' => 'La cita no tiene ID de Discord asociado.'];

                    $flash_msg = 'Cita aprobada correctamente.';
                    if (!$dm_result['ok']) {
                        $flash_warn = 'La cita se actualizó en el sistema, pero no se pudo enviar el MD: ' . $dm_result['error'];
                    }
                } else {
                    $flash_error = 'Error al actualizar la cita en Firestore.';
                }

            } elseif ($accion === 'rechazar') {
                // --- RECHAZAR CITA ---
                $motivo_rechazo = trim($_POST['motivo_rechazo'] ?? '');

                if ($motivo_rechazo === '') {
                    $flash_error = 'Debes indicar el motivo del rechazo para notificar al paciente.';
                } else {
                    $mask = ['estado', 'observacionesMedico', 'facultativoNombre', 'facultativoDiscordId', 'fechaResolucion'];
                    $query_mask = implode('&', array_map(fn($f) => 'updateMask.fieldPaths=' . $f, $mask));

                    $payload = [
                        'fields' => [
                            'estado'               => ['stringValue' => 'rechazada'],
                            'observacionesMedico'  => ['stringValue' => $motivo_rechazo],
                            'facultativoNombre'    => ['stringValue' => $nombre_medico],
                            'facultativoDiscordId' => ['stringValue' => $discord_id],
                            'fechaResolucion'      => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                        ]
                    ];

                    $upd = firestore_request('PATCH', $doc_path . '?' . $query_mask, $payload);

                    if ($upd['status'] === 200) {
                        $dt = DateTime::createFromFormat('Y-m-d', $cita['fecha'] ?? '');
                        $fecha_dm = $dt ? $dt->format('d/m/Y') : ($cita['fecha'] ?? '');
                        $hora_dm  = $cita['hora'] ?? '';

                        $texto_dm = "TU cita para el día {$fecha_dm} a las {$hora_dm} ha quedado en estado de rechazada.\n"
                                  . "Motivo: {$motivo_rechazo} 🌸 😊";

                        $dm_result = $paciente_discord_id !== ''
                            ? discord_send_dm($paciente_discord_id, $texto_dm)
                            : ['ok' => false, 'error' => 'La cita no tiene ID de Discord asociado.'];

                        $flash_msg = 'Cita rechazada y notificada.';
                        if (!$dm_result['ok']) {
                            $flash_warn = 'La cita se marcó como rechazada, pero no se pudo enviar el MD: ' . $dm_result['error'];
                        }
                    } else {
                        $flash_error = 'Error al rechazar la cita en Firestore.';
                    }
                }

            } elseif ($accion === 'modificar') {
                // --- MODIFICAR Y ACEPTAR CITA ---
                $nueva_fecha = trim($_POST['nueva_fecha'] ?? '');
                $nueva_hora  = trim($_POST['nueva_hora'] ?? '');
                $nota_mod    = trim($_POST['nota_modificacion'] ?? '');

                $dt = DateTime::createFromFormat('Y-m-d', $nueva_fecha);
                if (!$dt || $dt->format('Y-m-d') !== $nueva_fecha) {
                    $flash_error = 'La nueva fecha seleccionada no es válida.';
                } elseif (!in_array($nueva_hora, $horas_validas, true)) {
                    $flash_error = 'La nueva hora debe estar entre las 16:00 y las 20:00.';
                } else {
                    $dias_es = [
                        1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles',
                        4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'
                    ];
                    $nuevo_dia = $dias_es[(int) $dt->format('N')];

                    $obs_final = 'Se ha modificado y aceptado tu cita para otra fecha'
                               . ($nota_mod !== '' ? ' (' . $nota_mod . ')' : '');

                    $mask = [
                        'fecha',
                        'diaSemana',
                        'hora',
                        'estado',
                        'observacionesMedico',
                        'facultativoNombre',
                        'facultativoDiscordId',
                        'fechaResolucion'
                    ];
                    $query_mask = implode('&', array_map(fn($f) => 'updateMask.fieldPaths=' . $f, $mask));

                    $payload = [
                        'fields' => [
                            'fecha'                => ['stringValue' => $nueva_fecha],
                            'diaSemana'            => ['stringValue' => $nuevo_dia],
                            'hora'                 => ['stringValue' => $nueva_hora],
                            'estado'               => ['stringValue' => 'modificada'],
                            'observacionesMedico'  => ['stringValue' => $obs_final],
                            'facultativoNombre'    => ['stringValue' => $nombre_medico],
                            'facultativoDiscordId' => ['stringValue' => $discord_id],
                            'fechaResolucion'      => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                        ]
                    ];

                    $upd = firestore_request('PATCH', $doc_path . '?' . $query_mask, $payload);

                    if ($upd['status'] === 200) {
                        $fecha_dm = $dt->format('d/m/Y');

                        $texto_dm = "TU cita para el día {$fecha_dm} a las {$nueva_hora} ha quedado en estado de modificada.\n"
                                  . "Se ha modificado y aceptado tu cita para otra fecha 🌸 😊";

                        if ($nota_mod !== '') {
                            $texto_dm .= "\nObservaciones: {$nota_mod}";
                        }

                        $dm_result = $paciente_discord_id !== ''
                            ? discord_send_dm($paciente_discord_id, $texto_dm)
                            : ['ok' => false, 'error' => 'La cita no tiene ID de Discord asociado.'];

                        $flash_msg = 'Cita modificada y aceptada correctamente.';
                        if (!$dm_result['ok']) {
                            $flash_warn = 'La cita se actualizó, pero no se pudo enviar el MD: ' . $dm_result['error'];
                        }
                    } else {
                        $flash_error = 'Error al modificar la cita en Firestore.';
                    }
                }
            }
        }
    }
}

// ==========================================
// 3. OBTENER TODAS LAS CITAS DE FIRESTORE
// ==========================================
$citas_res = firestore_request('GET', '/Citas?pageSize=100');
$pendientes = [];
$historial  = [];

if ($citas_res['status'] === 200 && !empty($citas_res['data']['documents'])) {
    foreach ($citas_res['data']['documents'] as $doc) {
        if (empty($doc['fields']) || empty($doc['name'])) {
            continue;
        }
        $item = parse_firestore_fields($doc['fields']);
        $parts = explode('/', $doc['name']);
        $item['id'] = end($parts);

        $est = strtolower(trim($item['estado'] ?? 'pendiente'));
        if ($est === 'pendiente') {
            $pendientes[] = $item;
        } else {
            $historial[] = $item;
        }
    }
}

// Ordenar pendientes por fecha ascendente (más próximas primero)
usort($pendientes, function (array $a, array $b): int {
    $cmp = strcmp(($a['fecha'] ?? ''), ($b['fecha'] ?? ''));
    return $cmp !== 0 ? $cmp : strcmp(($a['hora'] ?? ''), ($b['hora'] ?? ''));
});

// Ordenar historial por fecha descendente
usort($historial, function (array $a, array $b): int {
    $cmp = strcmp(($b['fecha'] ?? ''), ($a['fecha'] ?? ''));
    return $cmp !== 0 ? $cmp : strcmp(($b['hora'] ?? ''), ($a['hora'] ?? ''));
});
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Aprobación de Citas - Panel Médico CSOnline</title>
  <style>
    :root {
      --primary: #00665e;
      --medical: #0b5ed7;
      --medical-dark: #084298;
      --medical-soft: #e7f1ff;
      --success: #059669;
      --success-dark: #047857;
      --danger: #dc2626;
      --danger-dark: #991b1b;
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
      max-width: 1080px;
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

    .alert-warn {
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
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

    .section-title-row {
      display: flex;
      align-items: center;
      gap: 12px;
      margin-bottom: 16px;
    }

    .section-title-row h2 {
      font-size: 1.4rem;
      color: var(--text);
    }

    .count-pill {
      background: var(--danger);
      color: #fff;
      font-size: 0.82rem;
      font-weight: 800;
      padding: 3px 11px;
      border-radius: 999px;
    }

    .count-pill.zero {
      background: #64748b;
    }

    .citas-grid {
      display: flex;
      flex-direction: column;
      gap: 16px;
      margin-bottom: 36px;
    }

    .cita-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--danger);
      border-radius: 12px;
      padding: 20px 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 18px;
    }

    .cita-card.hist-aprobada { border-left-color: var(--success); }
    .cita-card.hist-modificada { border-left-color: var(--medical); }
    .cita-card.hist-rechazada,
    .cita-card.hist-anulada { border-left-color: #94a3b8; opacity: 0.85; }

    .cita-info {
      flex: 1;
      min-width: 280px;
    }

    .tags-row {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 8px;
    }

    .tag {
      font-size: 0.76rem;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .tag.pendiente { background: #fee2e2; color: #991b1b; }
    .tag.aprobada { background: #d1fae5; color: #065f46; }
    .tag.modificada { background: #dbeafe; color: #1e40af; }
    .tag.rechazada, .tag.anulada { background: #f1f5f9; color: #475569; }

    .tag.servicio { background: var(--medical-soft); color: var(--medical-dark); }
    .tag.modalidad { background: #f1f5f9; color: #334155; }

    .cita-info h3 {
      font-size: 1.2rem;
      margin-bottom: 4px;
    }

    .cita-meta {
      font-size: 0.92rem;
      color: var(--muted);
      margin-bottom: 6px;
    }

    .cita-fecha {
      font-size: 0.96rem;
      font-weight: 700;
      color: var(--medical-dark);
      margin-bottom: 6px;
    }

    .cita-motivo {
      font-size: 0.88rem;
      color: var(--text);
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      padding: 8px 12px;
      border-radius: 6px;
      margin-top: 6px;
    }

    .actions-col {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
    }

    .btn-action {
      border: none;
      padding: 10px 15px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.88rem;
      cursor: pointer;
      color: #ffffff;
      transition: opacity 0.15s ease;
    }

    .btn-action:hover {
      opacity: 0.9;
    }

    .btn-approve { background-color: var(--success); }
    .btn-modify  { background-color: var(--medical); }
    .btn-reject  { background-color: var(--danger); }

    .empty-box {
      background: #ffffff;
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 32px;
      text-align: center;
      color: var(--muted);
      margin-bottom: 32px;
    }

    /* Modales */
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
      max-width: 490px;
      width: 100%;
      border-radius: 12px;
      padding: 24px;
      box-shadow: 0 14px 34px rgba(0, 0, 0, 0.22);
    }

    .modal-box h3 {
      font-size: 1.25rem;
      margin-bottom: 8px;
    }

    .modal-box p.sub {
      font-size: 0.88rem;
      color: var(--muted);
      margin-bottom: 16px;
      line-height: 1.45;
    }

    .form-group {
      margin-bottom: 14px;
    }

    .form-group label {
      display: block;
      font-weight: 600;
      font-size: 0.88rem;
      margin-bottom: 5px;
    }

    input[type="date"],
    select,
    textarea {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.93rem;
    }

    .row-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }

    .modal-footer {
      display: flex;
      justify-content: flex-end;
      gap: 10px;
      margin-top: 18px;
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
        <h1>Aprobación de Citas Médicas</h1>
        <p>Panel Médico &bull; SEM de Cataluña (Cataluña ROLEPLAY)</p>
      </div>
    </div>

    <a href="index.php" class="btn-back">&larr; Volver al Panel Médico</a>
  </header>

  <main>
    <?php if ($flash_msg): ?>
      <div class="alert-ok"><?= htmlspecialchars($flash_msg) ?></div>
    <?php endif; ?>

    <?php if ($flash_warn): ?>
      <div class="alert-warn"><?= htmlspecialchars($flash_warn) ?></div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
      <div class="alert-err"><?= htmlspecialchars($flash_error) ?></div>
    <?php endif; ?>

    <!-- CITAS PENDIENTES -->
    <div class="section-title-row">
      <h2>Solicitudes Pendientes de Revisión</h2>
      <span class="count-pill <?= count($pendientes) === 0 ? 'zero' : '' ?>">
        <?= count($pendientes) ?>
      </span>
    </div>

    <?php if (empty($pendientes)): ?>
      <div class="empty-box">
        No hay citas pendientes de aprobación en este momento.
      </div>
    <?php else: ?>
      <div class="citas-grid">
        <?php foreach ($pendientes as $c):
          $dt = DateTime::createFromFormat('Y-m-d', $c['fecha'] ?? '');
          $fecha_fmt = $dt ? $dt->format('d/m/Y') : ($c['fecha'] ?? '');
          $data_json = json_encode([
              'id'       => $c['id'],
              'paciente' => $c['pacienteNombre'] ?? 'Paciente',
              'fecha'    => $c['fecha'] ?? '',
              'fechaFmt' => $fecha_fmt,
              'hora'     => $c['hora'] ?? '16:00'
          ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        ?>
          <article class="cita-card">
            <div class="cita-info">
              <div class="tags-row">
                <span class="tag pendiente">Pendiente</span>
                <span class="tag servicio"><?= htmlspecialchars($c['servicio'] ?? 'Consulta') ?></span>
                <span class="tag modalidad"><?= htmlspecialchars($c['tipoCita'] ?? 'Asistencial') ?></span>
              </div>

              <h3><?= htmlspecialchars($c['pacienteNombre'] ?? 'Paciente sin nombre') ?></h3>
              <div class="cita-meta">
                <strong>DNI/NIE:</strong> <?= htmlspecialchars($c['pacienteDni'] ?? 'N/D') ?>
                &bull; <strong>ID Discord:</strong> <code><?= htmlspecialchars($c['discordId'] ?? '') ?></code>
              </div>

              <div class="cita-fecha">
                <?= htmlspecialchars(($c['diaSemana'] ? $c['diaSemana'] . ', ' : '') . $fecha_fmt) ?>
                a las <?= htmlspecialchars($c['hora'] ?? '') ?> h
              </div>

              <?php if (!empty($c['motivo'])): ?>
                <div class="cita-motivo">
                  <strong>Motivo del paciente:</strong> <?= htmlspecialchars($c['motivo']) ?>
                </div>
              <?php endif; ?>
            </div>

            <div class="actions-col">
              <button type="button" class="btn-action btn-approve" onclick='abrirModalAprobar(<?= $data_json ?>)'>
                Aprobar
              </button>
              <button type="button" class="btn-action btn-modify" onclick='abrirModalModificar(<?= $data_json ?>)'>
                Modificar fecha
              </button>
              <button type="button" class="btn-action btn-reject" onclick='abrirModalRechazar(<?= $data_json ?>)'>
                Rechazar
              </button>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <!-- HISTORIAL DE CITAS YA GESTIONADAS -->
    <div class="section-title-row">
      <h2>Historial Reciente de Citas Gestionadas</h2>
    </div>

    <?php if (empty($historial)): ?>
      <div class="empty-box">
        Aún no hay citas resueltas en el historial.
      </div>
    <?php else: ?>
      <div class="citas-grid">
        <?php foreach (array_slice($historial, 0, 20) as $h):
          $est = strtolower(trim($h['estado'] ?? ''));
          $dt  = DateTime::createFromFormat('Y-m-d', $h['fecha'] ?? '');
          $fecha_fmt = $dt ? $dt->format('d/m/Y') : ($h['fecha'] ?? '');
        ?>
          <article class="cita-card hist-<?= htmlspecialchars($est) ?>">
            <div class="cita-info">
              <div class="tags-row">
                <span class="tag <?= htmlspecialchars($est) ?>"><?= htmlspecialchars(ucfirst($est)) ?></span>
                <span class="tag servicio"><?= htmlspecialchars($h['servicio'] ?? '') ?></span>
                <span class="tag modalidad"><?= htmlspecialchars($h['tipoCita'] ?? '') ?></span>
              </div>
              <h3><?= htmlspecialchars($h['pacienteNombre'] ?? '') ?></h3>
              <div class="cita-fecha">
                <?= htmlspecialchars($fecha_fmt) ?> a las <?= htmlspecialchars($h['hora'] ?? '') ?> h
              </div>
              <?php if (!empty($h['observacionesMedico'])): ?>
                <div class="cita-motivo">
                  <strong>Resolución:</strong> <?= htmlspecialchars($h['observacionesMedico']) ?>
                  <?php if (!empty($h['facultativoNombre'])): ?>
                    <br><small>Gestionado por: <?= htmlspecialchars($h['facultativoNombre']) ?></small>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </main>

  <!-- MODAL 1: APROBAR CITA -->
  <div class="modal-backdrop" id="modalAprobar" onclick="if(event.target===this)cerrarModales()">
    <div class="modal-box" style="border-top: 4px solid var(--success);">
      <h3 style="color: var(--success-dark);">Aprobar Cita</h3>
      <p class="sub" id="aprobarResumen"></p>

      <form method="POST">
        <input type="hidden" name="accion" value="aprobar" />
        <input type="hidden" name="cita_id" id="aprobar_cita_id" />

        <div class="form-group">
          <label for="observaciones">Indicaciones adicionales (opcional):</label>
          <textarea id="observaciones" name="observaciones" rows="2" placeholder="Ej. Acudir 5 minutos antes a recepción..."></textarea>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-close" onclick="cerrarModales()">Cancelar</button>
          <button type="submit" class="btn-action btn-approve">Confirmar Aprobación y Enviar MD</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL 2: MODIFICAR Y ACEPTAR CITA -->
  <div class="modal-backdrop" id="modalModificar" onclick="if(event.target===this)cerrarModales()">
    <div class="modal-box" style="border-top: 4px solid var(--medical);">
      <h3 style="color: var(--medical-dark);">Modificar y Aceptar Cita</h3>
      <p class="sub" id="modificarResumen"></p>

      <form method="POST">
        <input type="hidden" name="accion" value="modificar" />
        <input type="hidden" name="cita_id" id="modificar_cita_id" />

        <div class="row-2">
          <div class="form-group">
            <label for="nueva_fecha">Nueva fecha:</label>
            <input type="date" id="nueva_fecha" name="nueva_fecha" min="<?= date('Y-m-d') ?>" required />
          </div>

          <div class="form-group">
            <label for="nueva_hora">Nueva hora (16:00 - 20:00):</label>
            <select id="nueva_hora" name="nueva_hora" required>
              <?php foreach ($horas_validas as $hv): ?>
                <option value="<?= $hv ?>"><?= $hv ?> h</option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="form-group">
          <label for="nota_modificacion">Observaciones (opcional):</label>
          <textarea id="nota_modificacion" name="nota_modificacion" rows="2" placeholder="Ej. Reprogramada por disponibilidad de consulta"></textarea>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-close" onclick="cerrarModales()">Cancelar</button>
          <button type="submit" class="btn-action btn-modify">Guardar Cambio y Enviar MD</button>
        </div>
      </form>
    </div>
  </div>

  <!-- MODAL 3: RECHAZAR CITA -->
  <div class="modal-backdrop" id="modalRechazar" onclick="if(event.target===this)cerrarModales()">
    <div class="modal-box" style="border-top: 4px solid var(--danger);">
      <h3 style="color: var(--danger-dark);">Rechazar Cita</h3>
      <p class="sub" id="rechazarResumen"></p>

      <form method="POST">
        <input type="hidden" name="accion" value="rechazar" />
        <input type="hidden" name="cita_id" id="rechazar_cita_id" />

        <div class="form-group">
          <label for="motivo_rechazo">Motivo del rechazo (se enviará al MD del usuario):</label>
          <textarea id="motivo_rechazo" name="motivo_rechazo" rows="3" placeholder="Indica el motivo por el cual se rechaza la cita..." required></textarea>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-close" onclick="cerrarModales()">Cancelar</button>
          <button type="submit" class="btn-action btn-reject">Rechazar y Enviar MD</button>
        </div>
      </form>
    </div>
  </div>

  <footer>
    <strong>CSOnline — Panel Médico</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    function cerrarModales() {
      document.getElementById('modalAprobar').classList.remove('open');
      document.getElementById('modalModificar').classList.remove('open');
      document.getElementById('modalRechazar').classList.remove('open');
    }

    function abrirModalAprobar(cita) {
      cerrarModales();
      document.getElementById('aprobar_cita_id').value = cita.id;
      document.getElementById('aprobarResumen').textContent =
        'Se aprobará la cita de ' + cita.paciente + ' para el ' + cita.fechaFmt + ' a las ' + cita.hora + 'h y se le notificará por MD en Discord.';
      document.getElementById('modalAprobar').classList.add('open');
    }

    function abrirModalModificar(cita) {
      cerrarModales();
      document.getElementById('modificar_cita_id').value = cita.id;
      document.getElementById('nueva_fecha').value = cita.fecha;
      document.getElementById('nueva_hora').value = cita.hora;
      document.getElementById('modificarResumen').textContent =
        'Reprogramar cita de ' + cita.paciente + ' (actualmente el ' + cita.fechaFmt + ' a las ' + cita.hora + 'h).';
      document.getElementById('modalModificar').classList.add('open');
    }

    function abrirModalRechazar(cita) {
      cerrarModales();
      document.getElementById('rechazar_cita_id').value = cita.id;
      document.getElementById('rechazarResumen').textContent =
        'Rechazar la solicitud de ' + cita.paciente + ' (' + cita.fechaFmt + ' a las ' + cita.hora + 'h).';
      document.getElementById('modalRechazar').classList.add('open');
    }
  </script>
</body>
</html>
