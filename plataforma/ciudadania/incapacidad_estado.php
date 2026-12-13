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

// Convierte una imagen remota a Data URI para evitar problemas de CORS al generar el PDF
function fetch_image_as_data_uri(string $url): string {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 CSOnline-RP');
    $bin  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $mime = curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'image/png';
    curl_close($ch);

    if ($code === 200 && !empty($bin) && str_starts_with($mime, 'image/')) {
        return 'data:' . explode(';', $mime)[0] . ';base64,' . base64_encode($bin);
    }
    return $url;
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
$dni_nie         = $perfil['dniNie'] ?? 'N/D';
$f_nacimiento    = $perfil['fNacimiento'] ?? 'N/D';
$sexo            = $perfil['sexo'] ?? 'N/D';
$alta_ss         = $perfil['altaSegSocial'] ?? 'No';
$foto_perfil     = $perfil['fotoPerfil'] ?? '';

$dt_nac = DateTime::createFromFormat('Y-m-d', $f_nacimiento);
$f_nac_fmt = $dt_nac ? $dt_nac->format('d/m/Y') : $f_nacimiento;

// Logos solicitados para el PDF (pre-cargados como Data URI para descarga PDF limpia)
$logo_izq_url = 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcSZmTuTTqs93-aupvTCPZ5k3JhnW97LOf6tkiToTqtbqw&s=10';
$logo_cen_url = 'https://upload.wikimedia.org/wikipedia/commons/4/4c/Generalitat_de_Catalunya_-_Departament_de_Salud.png?utm_source=es.wikipedia.org&utm_campaign=index&utm_content=original';

$logo_izq_src = fetch_image_as_data_uri($logo_izq_url);
$logo_cen_src = fetch_image_as_data_uri($logo_cen_url);

// ==========================================
// CONSULTAR INCAPACIDADES TEMPORALES DEL CIUDADANO
// ==========================================
$it_query = [
    'structuredQuery' => [
        'from' => [
            ['collectionId' => 'IncapacidadesTemporales']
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

$it_res = firestore_request('POST', ':runQuery', $it_query);
$mis_bajas = [];
$bajas_activas = [];

if ($it_res['status'] === 200 && is_array($it_res['data'])) {
    foreach ($it_res['data'] as $row) {
        if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
            $parsed = parse_firestore_fields($row['document']['fields']);
            $parts  = explode('/', $row['document']['name']);
            $parsed['id'] = end($parts);

            $est = strtolower(trim($parsed['estado'] ?? 'activa'));
            $parsed['estadoNorm'] = $est;

            $dt_ini = DateTime::createFromFormat('Y-m-d', $parsed['fechaInicio'] ?? '');
            $parsed['fechaInicioFmt'] = $dt_ini ? $dt_ini->format('d/m/Y') : ($parsed['fechaInicio'] ?? 'N/D');

            if (!empty($parsed['fechaFin'])) {
                $dt_fin = DateTime::createFromFormat('Y-m-d', $parsed['fechaFin']);
                $parsed['fechaFinFmt'] = $dt_fin ? $dt_fin->format('d/m/Y') : $parsed['fechaFin'];
            } else {
                $parsed['fechaFinFmt'] = 'En curso (Activa)';
            }

            if ($est === 'activa') {
                $bajas_activas[] = $parsed;
            }
            $mis_bajas[] = $parsed;
        }
    }
}

// Ordenar: activas primero y luego por fecha de inicio descendente
usort($mis_bajas, function (array $a, array $b): int {
    $actA = ($a['estadoNorm'] ?? 'activa') === 'activa' ? 0 : 1;
    $actB = ($b['estadoNorm'] ?? 'activa') === 'activa' ? 0 : 1;
    if ($actA !== $actB) {
        return $actA <=> $actB;
    }
    return strcmp(($b['fechaInicio'] ?? ''), ($a['fechaInicio'] ?? ''));
});

$esta_de_baja = count($bajas_activas) > 0;
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Estado de Incapacidad Temporal - CSOnline | SEM Cataluña Roleplay</title>
  <!-- Librería html2pdf.js para generación y descarga directa de PDF -->
  <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
      --primary-soft: #e6f4f1;
      --warning: #d97706;
      --warning-bg: #fffbeb;
      --success: #059669;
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

    /* Cabecera portal */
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
      }
      .header-left, .header-center, .header-right {
        justify-self: center;
      }
    }

    main {
      flex: 1;
      max-width: 980px;
      width: 100%;
      margin: 28px auto 44px;
      padding: 0 20px;
    }

    .top-bar {
      display: flex;
      justify-content: space-between;
      align-items: center;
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

    /* Tarjeta de Estado General de Baja */
    .status-banner {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 26px 28px;
      margin-bottom: 26px;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 18px;
    }

    .status-banner.de-baja {
      border-left: 6px solid var(--warning);
      background: linear-gradient(90deg, #fffbeb 0%, #ffffff 35%);
    }

    .status-banner.sin-baja {
      border-left: 6px solid var(--success);
      background: linear-gradient(90deg, #ecfdf5 0%, #ffffff 35%);
    }

    .status-pill {
      display: inline-block;
      font-size: 0.8rem;
      font-weight: 800;
      padding: 4px 12px;
      border-radius: 999px;
      text-transform: uppercase;
      margin-bottom: 8px;
    }

    .status-banner.de-baja .status-pill {
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #f59e0b;
    }

    .status-banner.sin-baja .status-pill {
      background: #d1fae5;
      color: #065f46;
      border: 1px solid #a7f3d0;
    }

    .status-banner h1 {
      font-size: 1.45rem;
      color: var(--text);
      margin-bottom: 6px;
    }

    .status-banner p {
      color: var(--muted);
      font-size: 0.94rem;
      line-height: 1.45;
    }

    /* Tarjetas de Partes de Baja */
    .section-heading {
      font-size: 1.25rem;
      color: var(--primary-dark);
      margin-bottom: 14px;
    }

    .baja-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--warning);
      border-radius: 12px;
      padding: 22px 24px;
      margin-bottom: 18px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 18px;
    }

    .baja-card.finalizada {
      border-left-color: #94a3b8;
      opacity: 0.92;
    }

    .baja-info {
      flex: 1;
      min-width: 270px;
    }

    .baja-tags {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 8px;
    }

    .tag-estado {
      font-size: 0.76rem;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .tag-estado.activa {
      background: #fef3c7;
      color: #92400e;
      border: 1px solid #f59e0b;
    }

    .tag-estado.finalizada {
      background: #f1f5f9;
      color: #475569;
      border: 1px solid #cbd5e1;
    }

    .tag-cont {
      background: var(--primary-soft);
      color: var(--primary-dark);
      font-size: 0.78rem;
      font-weight: 700;
      padding: 3px 10px;
      border-radius: 999px;
    }

    .baja-info h3 {
      font-size: 1.15rem;
      color: var(--text);
      margin-bottom: 5px;
    }

    .baja-dates {
      font-size: 0.94rem;
      font-weight: 700;
      color: var(--primary-dark);
      margin-bottom: 6px;
    }

    .baja-desc {
      font-size: 0.9rem;
      color: var(--muted);
      line-height: 1.45;
    }

    .baja-actions {
      display: flex;
      flex-direction: column;
      gap: 8px;
      min-width: 195px;
    }

    .btn-pdf {
      background-color: #b91c1c;
      color: #ffffff;
      border: none;
      padding: 11px 16px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.9rem;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      transition: background-color 0.2s ease;
    }

    .btn-pdf:hover {
      background-color: #991b1b;
    }

    .btn-preview {
      background-color: #ffffff;
      color: var(--primary-dark);
      border: 1px solid var(--primary);
      padding: 9px 14px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.86rem;
      cursor: pointer;
      text-align: center;
    }

    .btn-preview:hover {
      background-color: var(--primary-soft);
    }

    /* ==========================================
       MODAL VISTA PREVIA Y PLANTILLA OFICIAL PDF
       ========================================== */
    .modal-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(16, 42, 67, 0.65);
      z-index: 1000;
      align-items: center;
      justify-content: center;
      padding: 20px;
    }

    .modal-backdrop.open {
      display: flex;
    }

    .modal-wrapper {
      background: #e2e8f0;
      max-width: 860px;
      width: 100%;
      max-height: 94vh;
      border-radius: 12px;
      display: flex;
      flex-direction: column;
      overflow: hidden;
      box-shadow: 0 20px 45px rgba(0, 0, 0, 0.3);
    }

    .modal-toolbar {
      background: #102a43;
      color: #ffffff;
      padding: 12px 20px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 12px;
    }

    .modal-toolbar span {
      font-weight: 700;
      font-size: 0.95rem;
    }

    .toolbar-btns {
      display: flex;
      gap: 10px;
    }

    .modal-scroll {
      padding: 22px;
      overflow-y: auto;
      display: flex;
      justify-content: center;
    }

    /* Documento A4 para PDF */
    .pdf-sheet {
      background: #ffffff;
      width: 760px;
      min-height: 980px;
      padding: 36px 40px;
      color: #111827;
      box-shadow: 0 4px 16px rgba(0, 0, 0, 0.12);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
    }

    /* Cabecera del PDF: Izquierda Logo 1 | Centro Logo 2 | Derecha Datos Paciente */
    .pdf-top-header {
      display: grid;
      grid-template-columns: 150px 1fr 245px;
      align-items: center;
      gap: 14px;
      border-bottom: 2.5px solid #00665e;
      padding-bottom: 18px;
      margin-bottom: 22px;
    }

    .pdf-logo-left img {
      max-width: 140px;
      max-height: 76px;
      object-fit: contain;
      display: block;
    }

    .pdf-logo-center {
      text-align: center;
    }

    .pdf-logo-center img {
      max-width: 220px;
      max-height: 78px;
      object-fit: contain;
      display: inline-block;
    }

    .pdf-patient-box {
      border: 1.5px solid #94a3b8;
      background-color: #f8fafc;
      border-radius: 6px;
      padding: 10px 12px;
      font-size: 0.78rem;
      line-height: 1.45;
    }

    .pdf-patient-box .box-title {
      font-weight: 800;
      text-transform: uppercase;
      color: #004c46;
      border-bottom: 1px solid #cbd5e1;
      padding-bottom: 3px;
      margin-bottom: 5px;
      font-size: 0.74rem;
      letter-spacing: 0.4px;
    }

    .pdf-doc-title {
      text-align: center;
      margin-bottom: 20px;
    }

    .pdf-doc-title h2 {
      font-size: 1.25rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: #0f172a;
      margin-bottom: 4px;
    }

    .pdf-doc-title p {
      font-size: 0.82rem;
      color: #475569;
    }

    .pdf-section {
      margin-bottom: 18px;
    }

    .pdf-section-title {
      background-color: #00665e;
      color: #ffffff;
      font-size: 0.82rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      padding: 6px 12px;
      border-radius: 4px 4px 0 0;
    }

    .pdf-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 0.85rem;
    }

    .pdf-table td {
      border: 1px solid #cbd5e1;
      padding: 9px 12px;
      vertical-align: top;
    }

    .pdf-table td.lbl {
      background-color: #f1f5f9;
      font-weight: 700;
      color: #334155;
      width: 30%;
    }

    .pdf-clinical-box {
      border: 1px solid #cbd5e1;
      border-top: none;
      padding: 12px 14px;
      font-size: 0.86rem;
      line-height: 1.55;
      color: #1e293b;
      white-space: pre-line;
      min-height: 85px;
    }

    /* Pie del PDF: Firma del médico y veracidad */
    .pdf-footer-sign {
      margin-top: 28px;
      border-top: 1.5px solid #cbd5e1;
      padding-top: 16px;
    }

    .sign-grid {
      display: grid;
      grid-template-columns: 1.2fr 0.8fr;
      gap: 20px;
      align-items: end;
      margin-bottom: 14px;
    }

    .veracity-text {
      font-size: 0.76rem;
      color: #334155;
      line-height: 1.45;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      padding: 10px 12px;
      border-radius: 6px;
    }

    .signature-box {
      border: 1.5px solid #00665e;
      border-radius: 8px;
      padding: 12px 14px;
      text-align: center;
      background: #f0fdf4;
    }

    .signature-box .sign-label {
      font-size: 0.72rem;
      text-transform: uppercase;
      font-weight: 800;
      color: #00665e;
      letter-spacing: 0.4px;
      margin-bottom: 8px;
    }

    .signature-hand {
      font-family: "Brush Script MT", "Segoe Script", Georgia, cursive;
      font-size: 1.45rem;
      color: #0f172a;
      margin: 6px 0;
    }

    .signature-box .doctor-name {
      font-size: 0.82rem;
      font-weight: 700;
      color: #1e293b;
      border-top: 1px solid #94a3b8;
      padding-top: 5px;
      margin-top: 6px;
    }

    .signature-box .stamp-sub {
      font-size: 0.7rem;
      color: #475569;
      margin-top: 2px;
    }

    .pdf-legal-rp {
      text-align: center;
      font-size: 0.72rem;
      color: #64748b;
      border-top: 1px dashed #cbd5e1;
      padding-top: 8px;
    }

    footer.page-footer {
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

  <!-- Cabecera del portal ciudadano -->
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
    </div>

    <!-- Banner de Estado Actual -->
    <section class="status-banner <?= $esta_de_baja ? 'de-baja' : 'sin-baja' ?>">
      <div>
        <span class="status-pill">
          <?= $esta_de_baja ? 'Situación Actual: Dado de Baja (I.T. Activa)' : 'Situación Actual: Sin Baja Activa' ?>
        </span>
        <h1>
          <?= $esta_de_baja
              ? 'Actualmente tienes ' . count($bajas_activas) . ' baja' . (count($bajas_activas) > 1 ? 's' : '') . ' médica' . (count($bajas_activas) > 1 ? 's' : '') . ' activa' . (count($bajas_activas) > 1 ? 's' : '')
              : 'No estás dado de baja actualmente' ?>
        </h1>
        <p>
          <?= $esta_de_baja
              ? 'Puedes consultar el detalle y descargar en PDF tu parte oficial de Incapacidad Temporal emitido por el personal facultativo.'
              : 'En este momento no consta ningún parte de Incapacidad Temporal activo a tu nombre en CSOnline.' ?>
        </p>
      </div>
    </section>

    <!-- Listado de Partes de Baja (Activas y Anteriores) -->
    <h2 class="section-heading">
      <?= empty($mis_bajas) ? 'Historial de Incapacidades Temporales' : 'Tus Partes de Incapacidad Temporal (' . count($mis_bajas) . ')' ?>
    </h2>

    <?php if (empty($mis_bajas)): ?>
      <div class="baja-card finalizada">
        <div class="baja-info">
          <p class="baja-desc">No tienes ningún parte de Incapacidad Temporal registrado en tu historial sanitario.</p>
        </div>
      </div>
    <?php else: ?>
      <?php foreach ($mis_bajas as $baja):
        $est = $baja['estadoNorm'] ?? 'activa';
        $baja_json = json_encode([
            'id'                => $baja['id'],
            'estado'            => $est,
            'contingencia'      => $baja['contingencia'] ?? 'Enfermedad Común',
            'fechaInicioFmt'    => $baja['fechaInicioFmt'],
            'fechaFinFmt'       => $baja['fechaFinFmt'],
            'diasEstimados'     => $baja['diasEstimados'] ?? '',
            'motivo'            => $baja['motivo'] ?? '',
            'observaciones'     => $baja['observaciones'] ?? '',
            'facultativoInicio' => $baja['facultativoInicio'] ?? 'Facultativo SEM',
            'facultativoFin'    => $baja['facultativoFin'] ?? '',
            'motivoAlta'        => $baja['motivoAlta'] ?? ''
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
      ?>
        <article class="baja-card <?= $est === 'finalizada' ? 'finalizada' : '' ?>">
          <div class="baja-info">
            <div class="baja-tags">
              <span class="tag-estado <?= htmlspecialchars($est) ?>">
                <?= $est === 'activa' ? 'Baja Activa' : 'Baja Finalizada (Alta)' ?>
              </span>
              <span class="tag-cont"><?= htmlspecialchars($baja['contingencia'] ?? 'Enfermedad Común') ?></span>
            </div>

            <h3>Parte de Incapacidad Temporal #<?= htmlspecialchars(strtoupper(substr($baja['id'], 0, 8))) ?></h3>

            <div class="baja-dates">
              Inicio: <?= htmlspecialchars($baja['fechaInicioFmt']) ?>
              &bull; Fin: <?= htmlspecialchars($baja['fechaFinFmt']) ?>
            </div>

            <p class="baja-desc">
              <strong>Motivo:</strong> <?= htmlspecialchars($baja['motivo'] ?? '') ?>
            </p>
          </div>

          <div class="baja-actions">
            <button type="button" class="btn-pdf" onclick='generarPDF(<?= $baja_json ?>, true)'>
              Descargar PDF
            </button>
            <button type="button" class="btn-preview" onclick='generarPDF(<?= $baja_json ?>, false)'>
              Ver documento completo
            </button>
          </div>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </main>

  <!-- MODAL DE VISTA PREVIA Y PLANTILLA DEL PDF -->
  <div class="modal-backdrop" id="modalPdf" onclick="if(event.target===this)cerrarModalPdf()">
    <div class="modal-wrapper">
      <div class="modal-toolbar">
        <span>Parte Médico de Incapacidad Temporal (PDF)</span>
        <div class="toolbar-btns">
          <button type="button" class="btn-pdf" style="padding: 7px 14px; font-size: 0.85rem;" onclick="descargarElementoActual()">
            Descargar PDF
          </button>
          <button type="button" class="btn-preview" style="padding: 7px 14px; font-size: 0.85rem;" onclick="cerrarModalPdf()">
            Cerrar
          </button>
        </div>
      </div>

      <div class="modal-scroll">
        <!-- Hoja A4 que se exporta a PDF -->
        <div class="pdf-sheet" id="pdfDocumentArea">
          <div>
            <!-- CABECERA DEL PDF: Izquierda Logo 1 | Centro Logo 2 | Derecha Datos del Paciente -->
            <div class="pdf-top-header">
              <div class="pdf-logo-left">
                <img src="<?= htmlspecialchars($logo_izq_src) ?>" alt="Logo Izquierda" />
              </div>

              <div class="pdf-logo-center">
                <img src="<?= htmlspecialchars($logo_cen_src) ?>" alt="Departament de Salut - Generalitat de Catalunya" />
              </div>

              <div class="pdf-patient-box">
                <div class="box-title">Datos del Paciente</div>
                <div><strong>Nombre:</strong> <?= htmlspecialchars($nombre) ?></div>
                <div><strong>Apellidos:</strong> <?= htmlspecialchars($apellidos) ?></div>
                <div><strong>DNI/NIE:</strong> <?= htmlspecialchars($dni_nie) ?></div>
                <div><strong>F. Nac.:</strong> <?= htmlspecialchars($f_nac_fmt) ?></div>
                <div><strong>Sexo:</strong> <?= htmlspecialchars($sexo) ?></div>
                <div><strong>Alta S. Social:</strong> <?= htmlspecialchars($alta_ss) ?></div>
              </div>
            </div>

            <div class="pdf-doc-title">
              <h2>Parte Médico de Incapacidad Temporal</h2>
              <p>Sistema d'Emergències Mèdiques (SEM) &bull; CSOnline — Cataluña ROLEPLAY</p>
            </div>

            <!-- BLOQUE 1: DATOS ADMINISTRATIVOS DE LA BAJA -->
            <div class="pdf-section">
              <div class="pdf-section-title">1. Datos de la Incapacidad Temporal</div>
              <table class="pdf-table">
                <tr>
                  <td class="lbl">N.º de Expediente / Parte</td>
                  <td id="pdf_exp_id"></td>
                </tr>
                <tr>
                  <td class="lbl">Estado de la Baja</td>
                  <td id="pdf_estado" style="font-weight: 700;"></td>
                </tr>
                <tr>
                  <td class="lbl">Contingencia</td>
                  <td id="pdf_contingencia"></td>
                </tr>
                <tr>
                  <td class="lbl">Fecha de Inicio de Baja</td>
                  <td id="pdf_fecha_inicio"></td>
                </tr>
                <tr>
                  <td class="lbl">Fecha de Fin / Alta</td>
                  <td id="pdf_fecha_fin"></td>
                </tr>
                <tr>
                  <td class="lbl">Duración Estimada / Revisión</td>
                  <td id="pdf_duracion"></td>
                </tr>
              </table>
            </div>

            <!-- BLOQUE 2: MOTIVO Y DIAGNÓSTICO CLÍNICO -->
            <div class="pdf-section">
              <div class="pdf-section-title">2. Motivo Clínico y Diagnóstico</div>
              <div class="pdf-clinical-box" id="pdf_motivo"></div>
            </div>

            <!-- BLOQUE 3: INDICACIONES Y TRATAMIENTO -->
            <div class="pdf-section" id="pdf_obs_section">
              <div class="pdf-section-title">3. Pautas de Reposo y Observaciones Facultativas</div>
              <div class="pdf-clinical-box" id="pdf_observaciones" style="min-height: 65px;"></div>
            </div>
          </div>

          <!-- PIE DEL PDF: FIRMA DEL MÉDICO Y DECLARACIÓN DE VERACIDAD -->
          <div class="pdf-footer-sign">
            <div class="sign-grid">
              <div class="veracity-text">
                <strong>CERTIFICACIÓN DE VERACIDAD Y VALIDEZ:</strong><br>
                El/La facultativo/a abajo firmante certifica que los datos clínicos y fechas reflejados en el presente parte de Incapacidad Temporal son verídicos y corresponden a la valoración asistencial realizada en el <strong>Centro de Salud Online (CSOnline)</strong> del <strong>SEM de Cataluña</strong>. Documento emitido electrónicamente con plena validez a efectos justificativos dentro de <strong>Cataluña ROLEPLAY</strong>.
              </div>

              <div class="signature-box">
                <div class="sign-label">Firma del Médico Facultativo</div>
                <div class="signature-hand" id="pdf_firma_rubrica"></div>
                <div class="doctor-name" id="pdf_doctor_nombre"></div>
                <div class="stamp-sub" id="pdf_sello_fecha"></div>
              </div>
            </div>

            <div class="pdf-legal-rp">
              CSOnline &bull; Centro de Salud Online &bull; Documento ficticio de simulación exclusivo para <strong>Cataluña ROLEPLAY</strong>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <footer class="page-footer">
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const modalPdf = document.getElementById('modalPdf');
    let archivoPdfActual = 'Parte_Incapacidad_Temporal.pdf';

    function poblarPlantilla(baja) {
      document.getElementById('pdf_exp_id').textContent = 'IT-' + baja.id.toUpperCase();
      document.getElementById('pdf_estado').textContent =
        baja.estado === 'activa' ? 'ACTIVA (Paciente dado de baja médica)' : 'FINALIZADA (Alta médica emitida)';
      document.getElementById('pdf_contingencia').textContent = baja.contingencia;
      document.getElementById('pdf_fecha_inicio').textContent = baja.fechaInicioFmt;

      let textoFin = baja.fechaFinFmt;
      if (baja.estado === 'finalizada' && baja.motivoAlta) {
        textoFin += ' — ' + baja.motivoAlta;
      }
      document.getElementById('pdf_fecha_fin').textContent = textoFin;
      document.getElementById('pdf_duracion').textContent = baja.diasEstimados || 'Según evolución clínica';
      document.getElementById('pdf_motivo').textContent = baja.motivo || 'Sin observaciones adicionales';

      const obsSection = document.getElementById('pdf_obs_section');
      if (baja.observaciones) {
        obsSection.style.display = 'block';
        document.getElementById('pdf_observaciones').textContent = baja.observaciones;
      } else {
        obsSection.style.display = 'none';
      }

      const medicoFirmante = baja.facultativoInicio || 'Facultativo SEM';
      document.getElementById('pdf_firma_rubrica').textContent = medicoFirmante;
      document.getElementById('pdf_doctor_nombre').textContent = 'Dr./Dra. ' + medicoFirmante;

      let sello = 'Colegiado SEM Cataluña • Emitido: ' + baja.fechaInicioFmt;
      if (baja.estado === 'finalizada' && baja.facultativoFin) {
        sello += ' | Alta: ' + baja.facultativoFin;
      }
      document.getElementById('pdf_sello_fecha').textContent = sello;

      archivoPdfActual = 'Parte_IT_' + baja.id.substring(0, 8).toUpperCase() + '.pdf';
    }

    function descargarElementoActual() {
      const element = document.getElementById('pdfDocumentArea');
      const opt = {
        margin:       [6, 6, 6, 6],
        filename:     archivoPdfActual,
        image:        { type: 'jpeg', quality: 0.98 },
        html2canvas:  { scale: 2, useCORS: true, logging: false },
        jsPDF:        { unit: 'mm', format: 'a4', orientation: 'portrait' }
      };

      if (typeof html2pdf !== 'undefined') {
        html2pdf().set(opt).from(element).save();
      } else {
        window.print();
      }
    }

    function generarPDF(baja, descargarDirecto) {
      poblarPlantilla(baja);
      modalPdf.classList.add('open');

      if (descargarDirecto) {
        setTimeout(() => {
          descargarElementoActual();
        }, 250);
      }
    }

    function cerrarModalPdf() {
      modalPdf.classList.remove('open');
    }
  </script>
</body>
</html>
