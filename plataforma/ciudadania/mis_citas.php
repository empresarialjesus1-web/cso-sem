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
// CONFIGURACIÓN FIREBASE FIRESTORE (REST API)
// ==========================================
define('FIREBASE_PROJECT_ID', 'semcat-prod2026q');
define('FIREBASE_API_KEY', 'AIzaSyD3-jmKq4CTIVM9gGS3Ge7oAbBGNLoZapg');
define('FIRESTORE_BASE_URL', 'https://firestore.googleapis.com/v1/projects/' . FIREBASE_PROJECT_ID . '/databases/(default)/documents');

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

// Cargar perfil del ciudadano si no está en sesión
if (empty($_SESSION['ciudadano_perfil'])) {
    $res = firestore_request('GET', '/Ciudadanos/' . rawurlencode($discord_id));
    if ($res['status'] === 200 && !empty($res['data']['fields'])) {
        $_SESSION['ciudadano_perfil'] = parse_firestore_fields($res['data']['fields']);
    } else {
        header('Location: index.php');
        exit;
    }
}

$perfil          = $_SESSION['ciudadano_perfil'];
$nombre          = $perfil['nombre'] ?? 'Paciente';
$apellidos       = $perfil['apellidos'] ?? '';
$nombre_completo = trim($nombre . ' ' . $apellidos);
$foto_perfil     = $perfil['fotoPerfil'] ?? '';

$servicios_validos = [
    'Medicina de familia',
    'Medicina General',
    'Enfermería',
    'At. Paciente'
];

$modalidades_validas = [
    'Telefónica',
    'Asistencial'
];

$horas_validas = [
    '16:00', '16:30',
    '17:00', '17:30',
    '18:00', '18:30',
    '19:00', '19:30',
    '20:00'
];

$flash_msg   = null;
$flash_error = null;

// ==========================================
// PROCESAR ACCIONES: ANULAR O MODIFICAR CITA
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action  = $_POST['action'] ?? '';
    $cita_id = basename(trim($_POST['cita_id'] ?? ''));

    if ($cita_id === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $cita_id)) {
        $flash_error = 'Identificador de cita no válido.';
    } else {
        // Verificar que la cita exista y pertenezca al usuario actual
        $doc_path  = '/Citas/' . rawurlencode($cita_id);
        $check_res = firestore_request('GET', $doc_path);

        if ($check_res['status'] !== 200 || empty($check_res['data']['fields'])) {
            $flash_error = 'No se ha encontrado la cita seleccionada.';
        } else {
            $cita_actual = parse_firestore_fields($check_res['data']['fields']);

            if (($cita_actual['discordId'] ?? '') !== $discord_id) {
                $flash_error = 'No tienes permiso para gestionar esta cita.';
            } elseif (($cita_actual['estado'] ?? '') === 'anulada') {
                $flash_error = 'Esta cita ya se encuentra anulada y no admite cambios.';
            } elseif ($action === 'anular') {
                // ANULAR CITA
                $patch_path = $doc_path . '?updateMask.fieldPaths=estado&updateMask.fieldPaths=fechaActualizacion';
                $payload = [
                    'fields' => [
                        'estado'             => ['stringValue' => 'anulada'],
                        'fechaActualizacion' => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                    ]
                ];

                $upd_res = firestore_request('PATCH', $patch_path, $payload);
                if ($upd_res['status'] === 200) {
                    $flash_msg = 'La cita ha sido anulada correctamente.';
                } else {
                    $flash_error = 'No se pudo anular la cita en este momento.';
                }
            } elseif ($action === 'modificar') {
                // MODIFICAR CITA
                $servicio  = trim($_POST['servicio'] ?? '');
                $modalidad = trim($_POST['modalidad'] ?? '');
                $fecha     = trim($_POST['fecha'] ?? '');
                $hora      = trim($_POST['hora'] ?? '');
                $motivo    = trim($_POST['motivo'] ?? '');

                if (!in_array($servicio, $servicios_validos, true)) {
                    $flash_error = 'Debes seleccionar una especialidad válida.';
                } elseif (!in_array($modalidad, $modalidades_validas, true)) {
                    $flash_error = 'Debes seleccionar una modalidad válida (Telefónica o Asistencial).';
                } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
                    $flash_error = 'Debes indicar una fecha válida.';
                } elseif (!in_array($hora, $horas_validas, true)) {
                    $flash_error = 'La hora debe estar entre las 16:00 y las 20:00.';
                } else {
                    $dt  = DateTime::createFromFormat('Y-m-d', $fecha);
                    $hoy = new DateTime('today');

                    if (!$dt || $dt->format('Y-m-d') !== $fecha) {
                        $flash_error = 'La fecha indicada no es válida.';
                    } elseif ($dt < $hoy) {
                        $flash_error = 'No puedes reprogramar una cita a una fecha pasada.';
                    } else {
                        $dia_semana = (int) $dt->format('N');
                        if ($dia_semana < 5) {
                            $flash_error = 'Las citas solo pueden programarse en Viernes, Sábado o Domingo.';
                        } else {
                            $dias_es    = [5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
                            $dia_nombre = $dias_es[$dia_semana];

                            $mask = [
                                'servicio',
                                'tipoCita',
                                'fecha',
                                'diaSemana',
                                'hora',
                                'motivo',
                                'estado',
                                'fechaActualizacion'
                            ];
                            $query_mask = implode('&', array_map(fn($f) => 'updateMask.fieldPaths=' . $f, $mask));

                            $payload = [
                                'fields' => [
                                    'servicio'           => ['stringValue' => $servicio],
                                    'tipoCita'           => ['stringValue' => $modalidad],
                                    'fecha'              => ['stringValue' => $fecha],
                                    'diaSemana'          => ['stringValue' => $dia_nombre],
                                    'hora'               => ['stringValue' => $hora],
                                    'motivo'             => ['stringValue' => $motivo],
                                    'estado'             => ['stringValue' => 'pendiente'],
                                    'fechaActualizacion' => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                                ]
                            ];

                            $upd_res = firestore_request('PATCH', $doc_path . '?' . $query_mask, $payload);
                            if ($upd_res['status'] === 200) {
                                $flash_msg = 'Cita modificada correctamente. Ha vuelto a estado PENDIENTE para validación médica.';
                            } else {
                                $flash_error = 'No se pudo modificar la cita en Firestore.';
                            }
                        }
                    }
                }
            }
        }
    }
}

// ==========================================
// OBTENER TODAS LAS CITAS DEL PACIENTE
// ==========================================
$query_payload = [
    'structuredQuery' => [
        'from' => [
            ['collectionId' => 'Citas']
        ],
        'where' => [
            'fieldFilter' => [
                'field' => ['fieldPath' => 'discordId'],
                'op'    => 'EQUAL',
                'value' => ['stringValue' => $discord_id]
            ]
        ]
    ]
];

$list_res = firestore_request('POST', ':runQuery', $query_payload);
$mis_citas = [];

if ($list_res['status'] === 200 && is_array($list_res['data'])) {
    foreach ($list_res['data'] as $row) {
        if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
            $parsed = parse_firestore_fields($row['document']['fields']);
            $parts  = explode('/', $row['document']['name']);
            $parsed['id'] = end($parts);
            $mis_citas[] = $parsed;
        }
    }
}

// Ordenar por fecha y hora descendente
usort($mis_citas, function (array $a, array $b): int {
    $cmp = strcmp(($b['fecha'] ?? ''), ($a['fecha'] ?? ''));
    if ($cmp !== 0) {
        return $cmp;
    }
    return strcmp(($b['hora'] ?? ''), ($a['hora'] ?? ''));
});
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Mis Citas - CSOnline | SEM Cataluña Roleplay</title>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
      --primary-soft: #e6f4f1;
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

    /* ==========================================
       CABECERA: LOGO CSO | NOMBRE PACIENTE | FOTO
       ========================================== */
    header.cso-header {
      background-color: var(--card-bg);
      border-bottom: 3px solid var(--primary);
      padding: 14px 32px;
      display: grid;
      grid-template-columns: 1fr auto 1fr;
      align-items: center;
      gap: 16px;
    }

    .header-left {
      display: flex;
      align-items: center;
      gap: 12px;
      justify-self: start;
    }

    .cso-logo {
      display: flex;
      align-items: center;
      gap: 10px;
      text-decoration: none;
    }

    .cso-logo-mark {
      background-color: var(--primary);
      color: #ffffff;
      font-weight: 800;
      font-size: 1.15rem;
      padding: 9px 13px;
      border-radius: 8px;
      letter-spacing: 0.4px;
    }

    .cso-logo-text {
      display: flex;
      flex-direction: column;
    }

    .cso-logo-text strong {
      font-size: 1.15rem;
      color: var(--primary-dark);
      line-height: 1.15;
    }

    .cso-logo-text span {
      font-size: 0.78rem;
      color: var(--muted);
    }

    .header-center {
      justify-self: center;
      text-align: center;
    }

    .header-center .patient-label {
      display: block;
      font-size: 0.75rem;
      text-transform: uppercase;
      letter-spacing: 0.6px;
      color: var(--muted);
      font-weight: 700;
    }

    .header-center .patient-name {
      font-size: 1.15rem;
      font-weight: 700;
      color: var(--text);
    }

    .header-right {
      justify-self: end;
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .header-avatar {
      width: 48px;
      height: 48px;
      border-radius: 50%;
      overflow: hidden;
      border: 2.5px solid var(--primary-soft);
      background-color: #d9e2ec;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }

    .header-avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    .header-avatar svg {
      width: 30px;
      height: 30px;
      fill: #829ab1;
    }

    @media (max-width: 760px) {
      header.cso-header {
        grid-template-columns: 1fr;
        text-align: center;
        padding: 14px 18px;
      }
      .header-left, .header-center, .header-right {
        justify-self: center;
      }
    }

    /* Contenedor Principal */
    main {
      flex: 1;
      max-width: 980px;
      width: 100%;
      margin: 30px auto 44px;
      padding: 0 20px;
    }

    .top-bar {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
      margin-bottom: 20px;
    }

    .btn-back {
      text-decoration: none;
      color: var(--primary-dark);
      font-weight: 600;
      font-size: 0.9rem;
      background: #ffffff;
      border: 1px solid var(--border);
      padding: 8px 14px;
      border-radius: 8px;
    }

    .btn-back:hover {
      background: var(--primary-soft);
    }

    .btn-new-cita {
      text-decoration: none;
      background-color: var(--primary);
      color: #ffffff;
      font-weight: 700;
      font-size: 0.92rem;
      padding: 10px 18px;
      border-radius: 8px;
      transition: background-color 0.2s ease;
    }

    .btn-new-cita:hover {
      background-color: var(--primary-dark);
    }

    .page-header {
      margin-bottom: 22px;
    }

    .page-header h1 {
      font-size: 1.55rem;
      color: var(--primary-dark);
      margin-bottom: 4px;
    }

    .page-header p {
      color: var(--muted);
      font-size: 0.94rem;
    }

    .alert-ok {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      color: #065f46;
      padding: 13px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.92rem;
    }

    .alert-err {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 13px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.92rem;
    }

    /* Estado vacío */
    .empty-state {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 44px 24px;
      text-align: center;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .empty-state h2 {
      font-size: 1.25rem;
      color: var(--text);
      margin-bottom: 8px;
    }

    .empty-state p {
      color: var(--muted);
      font-size: 0.94rem;
      margin-bottom: 20px;
    }

    /* Lista de Tarjetas de Citas */
    .citas-list {
      display: flex;
      flex-direction: column;
      gap: 16px;
    }

    .cita-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--primary);
      border-radius: 12px;
      padding: 20px 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 18px;
    }

    .cita-card.estado-pendiente {
      border-left-color: #d97706;
    }

    .cita-card.estado-aprobada,
    .cita-card.estado-confirmada {
      border-left-color: #059669;
    }

    .cita-card.estado-anulada,
    .cita-card.estado-rechazada {
      border-left-color: #9ca3af;
      background-color: #fafafa;
      opacity: 0.88;
    }

    .cita-info {
      flex: 1;
      min-width: 260px;
    }

    .cita-top-tags {
      display: flex;
      align-items: center;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 8px;
    }

    .badge-estado {
      font-size: 0.76rem;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
      letter-spacing: 0.4px;
    }

    .badge-estado.pendiente {
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #fde68a;
    }

    .badge-estado.aprobada,
    .badge-estado.confirmada {
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #a7f3d0;
    }

    .badge-estado.anulada,
    .badge-estado.rechazada {
      background: #f3f4f6;
      color: #4b5563;
      border: 1px solid #d1d5db;
    }

    .badge-modalidad {
      font-size: 0.78rem;
      font-weight: 700;
      background: var(--primary-soft);
      color: var(--primary-dark);
      padding: 3px 10px;
      border-radius: 999px;
    }

    .cita-info h3 {
      font-size: 1.2rem;
      color: var(--text);
      margin-bottom: 6px;
    }

    .cita-datetime {
      font-size: 0.95rem;
      font-weight: 600;
      color: var(--primary-dark);
      margin-bottom: 6px;
    }

    .cita-motivo {
      font-size: 0.88rem;
      color: var(--muted);
      line-height: 1.4;
    }

    .cita-medico-nota {
      margin-top: 8px;
      background: #f0f9ff;
      border: 1px solid #bae6fd;
      color: #075985;
      font-size: 0.85rem;
      padding: 8px 12px;
      border-radius: 6px;
    }

    .cita-actions {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
    }

    .btn-edit {
      background: #ffffff;
      color: var(--primary-dark);
      border: 1.5px solid var(--primary);
      padding: 9px 15px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.88rem;
      cursor: pointer;
      transition: background-color 0.15s ease;
    }

    .btn-edit:hover {
      background: var(--primary-soft);
    }

    .btn-cancel {
      background: #fef2f2;
      color: #b91c1c;
      border: 1.5px solid #fecaca;
      padding: 9px 15px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.88rem;
      cursor: pointer;
      transition: background-color 0.15s ease;
    }

    .btn-cancel:hover {
      background: #fee2e2;
    }

    /* ==========================================
       MODAL MODIFICAR CITA
       ========================================== */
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
      max-width: 540px;
      width: 100%;
      border-radius: 12px;
      border-top: 4px solid var(--primary);
      padding: 26px;
      box-shadow: 0 14px 34px rgba(0, 0, 0, 0.2);
      max-height: 92vh;
      overflow-y: auto;
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 16px;
    }

    .modal-header h2 {
      font-size: 1.3rem;
      color: var(--primary-dark);
    }

    .modal-close-x {
      background: none;
      border: none;
      font-size: 1.5rem;
      color: var(--muted);
      cursor: pointer;
      line-height: 1;
    }

    .modal-note {
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
      font-size: 0.84rem;
      padding: 10px 12px;
      border-radius: 8px;
      margin-bottom: 16px;
    }

    .form-group {
      margin-bottom: 14px;
    }

    .form-group label {
      display: block;
      font-weight: 600;
      font-size: 0.88rem;
      margin-bottom: 5px;
      color: var(--text);
    }

    .form-row-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }

    @media (max-width: 500px) {
      .form-row-2 {
        grid-template-columns: 1fr;
      }
    }

    select,
    input[type="date"],
    textarea {
      width: 100%;
      padding: 10px 12px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.93rem;
      background: #ffffff;
      color: var(--text);
    }

    select:focus,
    input[type="date"]:focus,
    textarea:focus {
      outline: none;
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(0, 102, 94, 0.12);
    }

    .day-feedback {
      margin-top: 5px;
      font-size: 0.8rem;
      font-weight: 600;
    }

    .day-feedback.valid {
      color: #065f46;
    }

    .day-feedback.invalid {
      color: #b91c1c;
    }

    .modal-footer {
      display: flex;
      justify-content: flex-end;
      gap: 10px;
      margin-top: 18px;
    }

    .btn-modal-cancel {
      background: #f1f5f9;
      color: var(--text);
      border: 1px solid var(--border);
      padding: 10px 16px;
      border-radius: 8px;
      font-weight: 600;
      cursor: pointer;
    }

    .btn-modal-save {
      background: var(--primary);
      color: #ffffff;
      border: none;
      padding: 10px 18px;
      border-radius: 8px;
      font-weight: 700;
      cursor: pointer;
    }

    .btn-modal-save:hover {
      background: var(--primary-dark);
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

  <!-- Cabecera: Logo CSO izquierda | Nombre paciente centro | Foto derecha -->
  <header class="cso-header">
    <div class="header-left">
      <a href="inicioMain.php" class="cso-logo">
        <div class="cso-logo-mark">CSOnline</div>
        <div class="cso-logo-text">
          <strong>Centro de Salud Online</strong>
          <span>SEM de Cataluña</span>
        </div>
      </a>
    </div>

    <div class="header-center">
      <span class="patient-label">Paciente</span>
      <span class="patient-name"><?= htmlspecialchars($nombre_completo) ?></span>
    </div>

    <div class="header-right">
      <div class="header-avatar" title="<?= htmlspecialchars($nombre_completo) ?>">
        <?php if (!empty($foto_perfil) && str_starts_with($foto_perfil, 'data:image/')): ?>
          <img src="<?= htmlspecialchars($foto_perfil) ?>" alt="Foto de perfil" />
        <?php else: ?>
          <svg viewBox="0 0 24 24" aria-hidden="true">
            <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/>
          </svg>
        <?php endif; ?>
      </div>
    </div>
  </header>

  <main>
    <div class="top-bar">
      <a href="inicioMain.php" class="btn-back">&larr; Volver al inicio</a>
      <a href="solicitar_cita.php" class="btn-new-cita">+ Solicitar Nueva Cita</a>
    </div>

    <div class="page-header">
      <h1>Mis Citas</h1>
      <p>Consulta el estado de tus solicitudes, modifica fecha u hora o anula citas programadas.</p>
    </div>

    <?php if ($flash_msg): ?>
      <div class="alert-ok"><?= htmlspecialchars($flash_msg) ?></div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
      <div class="alert-err"><?= htmlspecialchars($flash_error) ?></div>
    <?php endif; ?>

    <?php if (empty($mis_citas)): ?>
      <div class="empty-state">
        <h2>No tienes citas registradas</h2>
        <p>Aún no has solicitado ninguna consulta médica o de enfermería en CSOnline.</p>
        <a href="solicitar_cita.php" class="btn-new-cita">Solicitar mi primera cita</a>
      </div>
    <?php else: ?>
      <div class="citas-list">
        <?php foreach ($mis_citas as $cita):
          $estado_raw   = strtolower(trim($cita['estado'] ?? 'pendiente'));
          $fecha_raw    = $cita['fecha'] ?? '';
          $dt_fmt       = DateTime::createFromFormat('Y-m-d', $fecha_raw);
          $fecha_bonita = $dt_fmt ? $dt_fmt->format('d/m/Y') : $fecha_raw;
          $dia_semana   = $cita['diaSemana'] ?? '';
          $es_anulable  = !in_array($estado_raw, ['anulada', 'rechazada'], true);
        ?>
          <article class="cita-card estado-<?= htmlspecialchars($estado_raw) ?>">
            <div class="cita-info">
              <div class="cita-top-tags">
                <span class="badge-estado <?= htmlspecialchars($estado_raw) ?>">
                  <?= htmlspecialchars(ucfirst($estado_raw)) ?>
                </span>
                <span class="badge-modalidad">
                  <?= htmlspecialchars($cita['tipoCita'] ?? 'Asistencial') ?>
                </span>
              </div>

              <h3><?= htmlspecialchars($cita['servicio'] ?? 'Consulta') ?></h3>

              <div class="cita-datetime">
                <?= htmlspecialchars(($dia_semana !== '' ? $dia_semana . ', ' : '') . $fecha_bonita) ?>
                &bull; <?= htmlspecialchars($cita['hora'] ?? '') ?> h
              </div>

              <?php if (!empty($cita['motivo'])): ?>
                <p class="cita-motivo">
                  <strong>Motivo:</strong> <?= htmlspecialchars($cita['motivo']) ?>
                </p>
              <?php endif; ?>

              <?php if (!empty($cita['observacionesMedico'])): ?>
                <div class="cita-medico-nota">
                  <strong>Nota del facultativo:</strong> <?= htmlspecialchars($cita['observacionesMedico']) ?>
                </div>
              <?php endif; ?>
            </div>

            <?php if ($es_anulable): ?>
              <div class="cita-actions">
                <button
                  type="button"
                  class="btn-edit"
                  onclick='abrirModalModificar(<?= json_encode([
                      "id"        => $cita["id"],
                      "servicio"  => $cita["servicio"] ?? "Medicina de familia",
                      "tipoCita"  => $cita["tipoCita"] ?? "Asistencial",
                      "fecha"     => $cita["fecha"] ?? "",
                      "hora"      => $cita["hora"] ?? "16:00",
                      "motivo"    => $cita["motivo"] ?? ""
                  ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                >
                  Modificar
                </button>

                <form method="POST" onsubmit="return confirm('¿Seguro que deseas anular esta cita? Esta acción no se puede deshacer.');" style="display:inline;">
                  <input type="hidden" name="action" value="anular" />
                  <input type="hidden" name="cita_id" value="<?= htmlspecialchars($cita['id']) ?>" />
                  <button type="submit" class="btn-cancel">Anular cita</button>
                </form>
              </div>
            <?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </main>

  <!-- Modal para Modificar Cita -->
  <div class="modal-backdrop" id="modalModificar" onclick="if(event.target===this)cerrarModalModificar()">
    <div class="modal-box">
      <div class="modal-header">
        <h2>Modificar Cita</h2>
        <button type="button" class="modal-close-x" onclick="cerrarModalModificar()">&times;</button>
      </div>

      <div class="modal-note">
        Al modificar los datos de tu cita, su estado volverá a <strong>Pendiente</strong> hasta que un médico vuelva a aprobarla.
      </div>

      <form method="POST" id="formModificar">
        <input type="hidden" name="action" value="modificar" />
        <input type="hidden" name="cita_id" id="edit_cita_id" />

        <div class="form-group">
          <label for="edit_servicio">Seleccione tipo de cita:</label>
          <select id="edit_servicio" name="servicio" required>
            <?php foreach ($servicios_validos as $srv): ?>
              <option value="<?= htmlspecialchars($srv) ?>"><?= htmlspecialchars($srv) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group">
          <label for="edit_modalidad">Tipo de cita:</label>
          <select id="edit_modalidad" name="modalidad" required>
            <?php foreach ($modalidades_validas as $mod): ?>
              <option value="<?= htmlspecialchars($mod) ?>"><?= htmlspecialchars($mod) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-row-2">
          <div class="form-group">
            <label for="edit_fecha">Fecha (Viernes - Domingo):</label>
            <input type="date" id="edit_fecha" name="fecha" min="<?= date('Y-m-d') ?>" required />
            <div id="editDayFeedback" class="day-feedback"></div>
          </div>

          <div class="form-group">
            <label for="edit_hora">Hora (16:00 a 20:00):</label>
            <select id="edit_hora" name="hora" required>
              <?php foreach ($horas_validas as $h): ?>
                <option value="<?= $h ?>"><?= $h ?> h</option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="form-group">
          <label for="edit_motivo">Motivo de la consulta (opcional):</label>
          <textarea id="edit_motivo" name="motivo" rows="2"></textarea>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn-modal-cancel" onclick="cerrarModalModificar()">Cancelar</button>
          <button type="submit" class="btn-modal-save">Guardar cambios</button>
        </div>
      </form>
    </div>
  </div>

  <footer>
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const modalModificar  = document.getElementById('modalModificar');
    const editFechaInput  = document.getElementById('edit_fecha');
    const editDayFeedback = document.getElementById('editDayFeedback');
    const diasSemana      = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

    function validarDiaModal() {
      if (!editFechaInput.value) {
        editDayFeedback.textContent = '';
        return true;
      }

      const [year, month, day] = editFechaInput.value.split('-').map(Number);
      const dateObj = new Date(year, month - 1, day);
      const dayOfWeek = dateObj.getDay();

      if (dayOfWeek === 5 || dayOfWeek === 6 || dayOfWeek === 0) {
        editDayFeedback.textContent = 'Día válido: ' + diasSemana[dayOfWeek];
        editDayFeedback.className = 'day-feedback valid';
        editFechaInput.setCustomValidity('');
        return true;
      } else {
        editDayFeedback.textContent = diasSemana[dayOfWeek] + ' no disponible (solo Viernes, Sábado o Domingo).';
        editDayFeedback.className = 'day-feedback invalid';
        editFechaInput.setCustomValidity('Solo se permiten citas en Viernes, Sábado o Domingo.');
        return false;
      }
    }

    editFechaInput.addEventListener('change', validarDiaModal);

    function abrirModalModificar(cita) {
      document.getElementById('edit_cita_id').value  = cita.id;
      document.getElementById('edit_servicio').value = cita.servicio;
      document.getElementById('edit_modalidad').value = cita.tipoCita;
      document.getElementById('edit_fecha').value    = cita.fecha;
      document.getElementById('edit_hora').value     = cita.hora;
      document.getElementById('edit_motivo').value   = cita.motivo;

      validarDiaModal();
      modalModificar.classList.add('open');
    }

    function cerrarModalModificar() {
      modalModificar.classList.remove('open');
    }
  </script>
</body>
</html>
