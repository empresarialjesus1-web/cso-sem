<?php
session_start();

// Verificar sesión activa de Discord
if (empty($_SESSION['csonline_user']['id'])) {
    header('Location: ../index.php');
    exit;
}

$usuario    = $_SESSION['csonline_user'];
$discord_id = $usuario['id'];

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
$dni_nie         = $perfil['dniNie'] ?? '';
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

$error_msg   = null;
$success_msg = null;
$cita_creada = null;

// ==========================================
// PROCESAR SOLICITUD DE CITA (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $servicio  = trim($_POST['servicio'] ?? '');
    $modalidad = trim($_POST['modalidad'] ?? '');
    $fecha     = trim($_POST['fecha'] ?? '');
    $hora      = trim($_POST['hora'] ?? '');
    $motivo    = trim($_POST['motivo'] ?? '');

    if (!in_array($servicio, $servicios_validos, true)) {
        $error_msg = 'Debes seleccionar una especialidad o tipo de cita válido.';
    } elseif (!in_array($modalidad, $modalidades_validas, true)) {
        $error_msg = 'Debes seleccionar la modalidad de la cita (Telefónica o Asistencial).';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha)) {
        $error_msg = 'Selecciona una fecha válida.';
    } elseif (!in_array($hora, $horas_validas, true)) {
        $error_msg = 'La hora debe estar comprendida entre las 16:00 y las 20:00.';
    } else {
        $dt = DateTime::createFromFormat('Y-m-d', $fecha);
        $hoy = new DateTime('today');

        if (!$dt || $dt->format('Y-m-d') !== $fecha) {
            $error_msg = 'La fecha indicada no es válida.';
        } elseif ($dt < $hoy) {
            $error_msg = 'No puedes solicitar una cita en una fecha pasada.';
        } else {
            // 1 = Lunes ... 5 = Viernes, 6 = Sábado, 7 = Domingo
            $dia_semana = (int) $dt->format('N');
            if ($dia_semana < 5) {
                $error_msg = 'Las citas solo pueden solicitarse en fin de semana (Viernes, Sábado o Domingo).';
            } else {
                $dias_es = [5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
                $dia_nombre = $dias_es[$dia_semana];

                $payload = [
                    'fields' => [
                        'discordId'      => ['stringValue' => (string) $discord_id],
                        'pacienteNombre' => ['stringValue' => $nombre_completo],
                        'pacienteDni'    => ['stringValue' => $dni_nie],
                        'servicio'       => ['stringValue' => $servicio],
                        'tipoCita'       => ['stringValue' => $modalidad],
                        'fecha'          => ['stringValue' => $fecha],
                        'diaSemana'      => ['stringValue' => $dia_nombre],
                        'hora'           => ['stringValue' => $hora],
                        'motivo'         => ['stringValue' => $motivo],
                        'estado'         => ['stringValue' => 'pendiente'],
                        'fechaCreacion'  => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                    ]
                ];

                $create_res = firestore_request('POST', '/Citas', $payload);

                if ($create_res['status'] === 200) {
                    $success_msg = 'Tu cita ha sido registrada correctamente y se encuentra en estado PENDIENTE hasta que un facultativo la apruebe.';
                    $cita_creada = [
                        'servicio'  => $servicio,
                        'modalidad' => $modalidad,
                        'fecha'     => $dia_nombre . ', ' . $dt->format('d/m/Y'),
                        'hora'      => $hora,
                        'estado'    => 'pendiente'
                    ];
                } else {
                    $api_err = $create_res['data']['error']['message'] ?? 'Error al guardar en Firestore.';
                    $error_msg = 'No se pudo registrar la cita: ' . $api_err;
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Solicitar Cita - CSOnline | SEM Cataluña Roleplay</title>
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
      max-width: 820px;
      width: 100%;
      margin: 30px auto 44px;
      padding: 0 20px;
    }

    .top-breadcrumb {
      margin-bottom: 16px;
      display: flex;
      justify-content: space-between;
      align-items: center;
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

    .card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--primary);
      border-radius: 12px;
      padding: 30px;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
    }

    .card h1 {
      font-size: 1.5rem;
      color: var(--primary-dark);
      margin-bottom: 6px;
    }

    .card .lead {
      color: var(--muted);
      font-size: 0.94rem;
      margin-bottom: 24px;
    }

    .step-section {
      margin-bottom: 26px;
      padding-bottom: 22px;
      border-bottom: 1px solid #eef2f6;
    }

    .step-section:last-of-type {
      border-bottom: none;
      padding-bottom: 0;
    }

    .step-title {
      font-size: 1.08rem;
      font-weight: 700;
      color: var(--text);
      margin-bottom: 14px;
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .step-num {
      background: var(--primary);
      color: #fff;
      width: 26px;
      height: 26px;
      border-radius: 50%;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 0.82rem;
      font-weight: 800;
    }

    /* Tarjetas seleccionables (Radio cards) */
    .options-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
      gap: 12px;
    }

    .options-grid.two-cols {
      grid-template-columns: repeat(2, 1fr);
    }

    @media (max-width: 560px) {
      .options-grid.two-cols {
        grid-template-columns: 1fr;
      }
    }

    .radio-card {
      position: relative;
      display: block;
      cursor: pointer;
    }

    .radio-card input[type="radio"] {
      position: absolute;
      opacity: 0;
      pointer-events: none;
    }

    .radio-card-box {
      border: 2px solid var(--border);
      border-radius: 10px;
      padding: 15px 16px;
      background: #ffffff;
      transition: all 0.16s ease;
      height: 100%;
    }

    .radio-card-box strong {
      display: block;
      font-size: 0.98rem;
      color: var(--text);
      margin-bottom: 3px;
    }

    .radio-card-box small {
      font-size: 0.8rem;
      color: var(--muted);
    }

    .radio-card input[type="radio"]:checked + .radio-card-box {
      border-color: var(--primary);
      background-color: var(--primary-soft);
      box-shadow: 0 2px 8px rgba(0, 102, 94, 0.12);
    }

    .radio-card input[type="radio"]:checked + .radio-card-box strong {
      color: var(--primary-dark);
    }

    /* Fecha y hora */
    .datetime-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 18px;
    }

    @media (max-width: 600px) {
      .datetime-grid {
        grid-template-columns: 1fr;
      }
    }

    .field-group label {
      display: block;
      font-weight: 600;
      font-size: 0.9rem;
      margin-bottom: 6px;
      color: var(--text);
    }

    input[type="date"],
    select,
    textarea {
      width: 100%;
      padding: 11px 13px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.95rem;
      background: #ffffff;
      color: var(--text);
    }

    input:focus,
    select:focus,
    textarea:focus {
      outline: none;
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(0, 102, 94, 0.12);
    }

    .schedule-hint {
      margin-top: 8px;
      font-size: 0.82rem;
      color: var(--primary-dark);
      background: var(--primary-soft);
      padding: 8px 12px;
      border-radius: 6px;
    }

    .day-feedback {
      margin-top: 6px;
      font-size: 0.84rem;
      font-weight: 600;
    }

    .day-feedback.valid {
      color: #065f46;
    }

    .day-feedback.invalid {
      color: #b91c1c;
    }

    .btn-confirm {
      width: 100%;
      padding: 14px 20px;
      background-color: var(--primary);
      color: #ffffff;
      border: none;
      border-radius: 8px;
      font-size: 1.05rem;
      font-weight: 700;
      cursor: pointer;
      margin-top: 10px;
      transition: background-color 0.2s ease;
    }

    .btn-confirm:hover {
      background-color: var(--primary-dark);
    }

    /* Alertas y Resumen de Cita Confirmada */
    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 14px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.92rem;
    }

    .success-box {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      border-radius: 10px;
      padding: 22px;
      margin-bottom: 18px;
    }

    .success-box h2 {
      color: #065f46;
      font-size: 1.25rem;
      margin-bottom: 8px;
    }

    .success-box p {
      color: #047857;
      font-size: 0.94rem;
      margin-bottom: 16px;
    }

    .summary-table {
      width: 100%;
      border-collapse: collapse;
      background: #ffffff;
      border-radius: 8px;
      overflow: hidden;
      border: 1px solid #d1fae5;
    }

    .summary-table td {
      padding: 10px 14px;
      border-bottom: 1px solid #ecfdf5;
      font-size: 0.92rem;
    }

    .summary-table td:first-child {
      font-weight: 700;
      color: var(--muted);
      width: 40%;
    }

    .badge-pendiente {
      display: inline-block;
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #fde68a;
      font-weight: 800;
      font-size: 0.8rem;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .post-actions {
      display: flex;
      gap: 12px;
      margin-top: 18px;
      flex-wrap: wrap;
    }

    .btn-secondary {
      text-decoration: none;
      background: var(--primary);
      color: #fff;
      padding: 11px 18px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.92rem;
    }

    .btn-outline {
      text-decoration: none;
      background: #fff;
      color: var(--primary-dark);
      border: 1px solid var(--primary);
      padding: 11px 18px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.92rem;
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
    <div class="top-breadcrumb">
      <a href="inicioMain.php" class="btn-back">&larr; Volver al inicio</a>
    </div>

    <div class="card">
      <h1>Nueva Cita Médica</h1>
      <p class="lead">Programa una consulta asistencial o telefónica dentro de <strong>Cataluña ROLEPLAY</strong>.</p>

      <?php if ($error_msg): ?>
        <div class="alert-error"><?= htmlspecialchars($error_msg) ?></div>
      <?php endif; ?>

      <?php if ($cita_creada): ?>
        <div class="success-box">
          <h2>Cita solicitada correctamente</h2>
          <p><?= htmlspecialchars($success_msg) ?></p>

          <table class="summary-table">
            <tr>
              <td>Paciente</td>
              <td><?= htmlspecialchars($nombre_completo) ?> (<?= htmlspecialchars($dni_nie) ?>)</td>
            </tr>
            <tr>
              <td>Servicio</td>
              <td><?= htmlspecialchars($cita_creada['servicio']) ?></td>
            </tr>
            <tr>
              <td>Tipo de cita</td>
              <td><?= htmlspecialchars($cita_creada['modalidad']) ?></td>
            </tr>
            <tr>
              <td>Fecha y hora</td>
              <td><?= htmlspecialchars($cita_creada['fecha']) ?> a las <?= htmlspecialchars($cita_creada['hora']) ?>h</td>
            </tr>
            <tr>
              <td>Estado</td>
              <td><span class="badge-pendiente"><?= htmlspecialchars($cita_creada['estado']) ?></span></td>
            </tr>
          </table>

          <div class="post-actions">
            <a href="mis_citas.php" class="btn-secondary">Ver Mis Citas</a>
            <a href="inicioMain.php" class="btn-outline">Volver al panel</a>
          </div>
        </div>
      <?php else: ?>
        <form method="POST" id="citaForm">
          <!-- 1. Seleccione tipo de cita (Especialidad) -->
          <div class="step-section">
            <div class="step-title">
              <span class="step-num">1</span>
              <span>Seleccione tipo de cita</span>
            </div>

            <div class="options-grid">
              <?php
              $servicios_info = [
                  'Medicina de familia' => 'Seguimiento médico y consultas generales',
                  'Medicina General'    => 'Valoración clínica y diagnósticos',
                  'Enfermería'          => 'Curas, analíticas y control sanitario',
                  'At. Paciente'        => 'Gestión administrativa y trámites'
              ];
              $sel_servicio = $_POST['servicio'] ?? 'Medicina de familia';
              foreach ($servicios_info as $srv_nombre => $srv_desc):
              ?>
                <label class="radio-card">
                  <input type="radio" name="servicio" value="<?= htmlspecialchars($srv_nombre) ?>" <?= $sel_servicio === $srv_nombre ? 'checked' : '' ?> required />
                  <div class="radio-card-box">
                    <strong><?= htmlspecialchars($srv_nombre) ?></strong>
                    <small><?= htmlspecialchars($srv_desc) ?></small>
                  </div>
                </label>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- 2. Tipo de cita (Modalidad) -->
          <div class="step-section">
            <div class="step-title">
              <span class="step-num">2</span>
              <span>Tipo de cita</span>
            </div>

            <div class="options-grid two-cols">
              <?php $sel_modalidad = $_POST['modalidad'] ?? 'Asistencial'; ?>
              <label class="radio-card">
                <input type="radio" name="modalidad" value="Telefónica" <?= $sel_modalidad === 'Telefónica' ? 'checked' : '' ?> required />
                <div class="radio-card-box">
                  <strong>Telefónica</strong>
                  <small>Atención remota mediante llamada con el facultativo</small>
                </div>
              </label>

              <label class="radio-card">
                <input type="radio" name="modalidad" value="Asistencial" <?= $sel_modalidad === 'Asistencial' ? 'checked' : '' ?> required />
                <div class="radio-card-box">
                  <strong>Asistencial</strong>
                  <small>Consulta presencial en el centro sanitario</small>
                </div>
              </label>
            </div>
          </div>

          <!-- 3. Fecha y hora -->
          <div class="step-section">
            <div class="step-title">
              <span class="step-num">3</span>
              <span>Fecha y hora</span>
            </div>

            <div class="datetime-grid">
              <div class="field-group">
                <label for="fecha">Fecha (Viernes, Sábado o Domingo):</label>
                <input
                  type="date"
                  id="fecha"
                  name="fecha"
                  min="<?= date('Y-m-d') ?>"
                  value="<?= htmlspecialchars($_POST['fecha'] ?? '') ?>"
                  required
                />
                <div id="dayFeedback" class="day-feedback"></div>
              </div>

              <div class="field-group">
                <label for="hora">Hora (16:00 a 20:00):</label>
                <select id="hora" name="hora" required>
                  <option value="">Selecciona una hora...</option>
                  <?php foreach ($horas_validas as $h): ?>
                    <option value="<?= $h ?>" <?= (($_POST['hora'] ?? '') === $h) ? 'selected' : '' ?>>
                      <?= $h ?> h
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <p class="schedule-hint">
              Horario disponible: únicamente fines de semana (<strong>Viernes, Sábado y Domingo</strong>) en turno de tarde de <strong>16:00 a 20:00 h</strong>.
            </p>
          </div>

          <!-- Observaciones opcionales -->
          <div class="step-section">
            <div class="field-group">
              <label for="motivo">Motivo de la consulta (opcional):</label>
              <textarea id="motivo" name="motivo" rows="2" placeholder="Describe brevemente el motivo de tu cita en RP..."><?= htmlspecialchars($_POST['motivo'] ?? '') ?></textarea>
            </div>
          </div>

          <button type="submit" class="btn-confirm">Confirmar cita</button>
        </form>
      <?php endif; ?>
    </div>
  </main>

  <footer>
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const fechaInput = document.getElementById('fecha');
    const dayFeedback = document.getElementById('dayFeedback');
    const diasSemana = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

    function validarFinDeSemana() {
      if (!fechaInput || !fechaInput.value) {
        if (dayFeedback) dayFeedback.textContent = '';
        return true;
      }

      const [year, month, day] = fechaInput.value.split('-').map(Number);
      const dateObj = new Date(year, month - 1, day);
      const dayOfWeek = dateObj.getDay(); // 0 = Domingo, 5 = Viernes, 6 = Sábado

      if (dayOfWeek === 5 || dayOfWeek === 6 || dayOfWeek === 0) {
        dayFeedback.textContent = 'Día válido: ' + diasSemana[dayOfWeek];
        dayFeedback.className = 'day-feedback valid';
        fechaInput.setCustomValidity('');
        return true;
      } else {
        dayFeedback.textContent = diasSemana[dayOfWeek] + ' no disponible. Selecciona Viernes, Sábado o Domingo.';
        dayFeedback.className = 'day-feedback invalid';
        fechaInput.setCustomValidity('Solo se permiten citas en Viernes, Sábado o Domingo.');
        return false;
      }
    }

    if (fechaInput) {
      fechaInput.addEventListener('change', validarFinDeSemana);
      if (fechaInput.value) validarFinDeSemana();
    }
  </script>
</body>
</html>
