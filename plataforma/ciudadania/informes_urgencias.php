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

// Convierte una imagen remota a Data URI para evitar bloqueos CORS en html2pdf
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

$dt_nac    = DateTime::createFromFormat('Y-m-d', $f_nacimiento);
$f_nac_fmt = $dt_nac ? $dt_nac->format('d/m/Y') : $f_nacimiento;

// Logos institucionales para el PDF
$logo_izq_url = 'https://encrypted-tbn0.gstatic.com/images?q=tbn:ANd9GcSZmTuTTqs93-aupvTCPZ5k3JhnW97LOf6tkiToTqtbqw&s=10';
$logo_cen_url = 'https://upload.wikimedia.org/wikipedia/commons/4/4c/Generalitat_de_Catalunya_-_Departament_de_Salud.png?utm_source=es.wikipedia.org&utm_campaign=index&utm_content=original';

$logo_izq_src = fetch_image_as_data_uri($logo_izq_url);
$logo_cen_src = fetch_image_as_data_uri($logo_cen_url);

// ==========================================
// CONSULTAR INFORMES DE URGENCIAS DEL CIUDADANO
// ==========================================
$inf_query = [
    'structuredQuery' => [
        'from' => [
            ['collectionId' => 'Informes']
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

$inf_res = firestore_request('POST', ':runQuery', $inf_query);
$informes_urgencias = [];

if ($inf_res['status'] === 200 && is_array($inf_res['data'])) {
    foreach ($inf_res['data'] as $row) {
        if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
            $parsed = parse_firestore_fields($row['document']['fields']);
            $tipo   = mb_strtolower(trim($parsed['tipoInforme'] ?? 'Informe de Urgencias'));

            // Excluir entradas que sean exclusivamente de Historial Clínico
            if (str_contains($tipo, 'historial')) {
                continue;
            }

            $parts = explode('/', $row['document']['name']);
            $parsed['id'] = end($parts);

            // Formatear fecha legible si no existe
            if (empty($parsed['fechaLegible']) && !empty($parsed['fechaCreacion'])) {
                try {
                    $dt = new DateTime($parsed['fechaCreacion']);
                    $parsed['fechaLegible'] = $dt->format('d/m/Y H:i');
                } catch (Exception $e) {
                    $parsed['fechaLegible'] = $parsed['fechaCreacion'];
                }
            }

            $informes_urgencias[] = $parsed;
        }
    }
}

// Ordenar del más reciente al más antiguo
usort($informes_urgencias, fn($a, $b) => strcmp(($b['fechaCreacion'] ?? ''), ($a['fechaCreacion'] ?? '')));

// Filtro de búsqueda local en sus propios informes
$filtro_q = trim($_GET['q'] ?? '');
$informes_filtrados = $informes_urgencias;

if ($filtro_q !== '') {
    $needle = mb_strtolower($filtro_q);
    $informes_filtrados = array_filter($informes_urgencias, function (array $inf) use ($needle): bool {
        $haystack = mb_strtolower(
            ($inf['titulo'] ?? '') . ' ' .
            ($inf['motivoConsulta'] ?? '') . ' ' .
            ($inf['diagnostico'] ?? '') . ' ' .
            ($inf['tratamiento'] ?? '') . ' ' .
            ($inf['facultativoNombre'] ?? '') . ' ' .
            ($inf['fechaLegible'] ?? '')
        );
        return str_contains($haystack, $needle);
    });
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Mis Informes de Urgencias - CSOnline | SEM Cataluña Roleplay</title>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
      --primary-soft: #e6f4f1;
      --urgent: #b91c1c;
      --urgent-soft: #fef2f2;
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

    /* Cabecera de sección y buscador */
    .intro-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--primary);
      border-radius: 12px;
      padding: 24px 28px;
      margin-bottom: 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .intro-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
      margin-bottom: 14px;
    }

    .intro-header h1 {
      font-size: 1.45rem;
      color: var(--primary-dark);
    }

    .count-pill {
      background: var(--primary-soft);
      color: var(--primary-dark);
      font-weight: 800;
      font-size: 0.85rem;
      padding: 5px 12px;
      border-radius: 999px;
    }

    .intro-card p {
      font-size: 0.93rem;
      color: var(--muted);
      margin-bottom: 16px;
    }

    .search-bar {
      display: flex;
      gap: 10px;
      flex-wrap: wrap;
    }

    .search-bar input {
      flex: 1;
      min-width: 230px;
      padding: 10px 14px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.94rem;
    }

    .btn-search {
      background: var(--primary);
      color: #ffffff;
      border: none;
      padding: 10px 18px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.92rem;
      cursor: pointer;
    }

    .btn-search:hover {
      background: var(--primary-dark);
    }

    /* Tarjetas de Informe de Urgencias */
    .report-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--urgent);
      border-radius: 12px;
      padding: 22px 24px;
      margin-bottom: 18px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      flex-wrap: wrap;
      gap: 18px;
    }

    .report-body {
      flex: 1;
      min-width: 270px;
    }

    .report-meta {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 10px;
      margin-bottom: 8px;
    }

    .pill-urgencias {
      background: var(--urgent-soft);
      color: var(--urgent);
      border: 1px solid #fecaca;
      font-size: 0.75rem;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .pill-fecha {
      font-size: 0.84rem;
      font-weight: 700;
      color: var(--muted);
    }

    .report-body h3 {
      font-size: 1.18rem;
      color: var(--text);
      margin-bottom: 8px;
    }

    .report-snippet {
      font-size: 0.92rem;
      color: var(--text);
      line-height: 1.5;
      margin-bottom: 6px;
    }

    .report-doctor {
      font-size: 0.83rem;
      color: var(--muted);
      margin-top: 8px;
    }

    .report-actions {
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
      text-align: center;
    }

    .btn-pdf:hover {
      background-color: #991b1b;
    }

    .btn-view {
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

    .btn-view:hover {
      background-color: var(--primary-soft);
    }

    .empty-state {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 36px 24px;
      text-align: center;
      color: var(--muted);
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

    /* Hoja A4 para PDF */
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
      margin-bottom: 16px;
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
      padding: 8px 12px;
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
      min-height: 75px;
    }

    .pdf-attachment-box {
      border: 1px solid #cbd5e1;
      border-top: none;
      padding: 12px;
      text-align: center;
    }

    .pdf-attachment-box img {
      max-width: 100%;
      max-height: 230px;
      border-radius: 4px;
      border: 1px solid #e2e8f0;
    }

    /* Pie del PDF: Firma del médico y veracidad */
    .pdf-footer-sign {
      margin-top: 24px;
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

    <section class="intro-card">
      <div class="intro-header">
        <h1>Mis Informes de Urgencias</h1>
        <span class="count-pill"><?= count($informes_urgencias) ?> informe<?= count($informes_urgencias) === 1 ? '' : 's' ?></span>
      </div>
      <p>Consulta los informes asistenciales de atención urgente emitidos a tu nombre por el personal sanitario del <strong>SEM de Cataluña</strong> y descárgalos en formato PDF.</p>

      <form method="GET" class="search-bar">
        <input
          type="text"
          name="q"
          placeholder="Buscar por motivo, diagnóstico, tratamiento o facultativo..."
          value="<?= htmlspecialchars($filtro_q) ?>"
        />
        <button type="submit" class="btn-search">Buscar</button>
        <?php if ($filtro_q !== ''): ?>
          <a href="informes_urgencias.php" class="btn-back">Limpiar</a>
        <?php endif; ?>
      </form>
    </section>

    <?php if (empty($informes_filtrados)): ?>
      <div class="empty-state">
        <p>
          <?= $filtro_q !== ''
              ? 'No se encontraron informes de urgencias que coincidan con "' . htmlspecialchars($filtro_q) . '".'
              : 'Todavía no tienes ningún informe de urgencias registrado en CSOnline.' ?>
        </p>
      </div>
    <?php else: ?>
      <?php foreach ($informes_filtrados as $inf):
        $titulo_inf = $inf['titulo'] ?? ($inf['motivoConsulta'] ?? 'Asistencia en Urgencias');
        $diag_inf   = $inf['diagnostico'] ?? ($inf['exploracion'] ?? '');
        $trat_inf   = $inf['tratamiento'] ?? '';
        $medico_inf = $inf['facultativoNombre'] ?? 'Facultativo SEM';
        $fecha_inf  = $inf['fechaLegible'] ?? '';
        $adj_inf    = $inf['adjuntoUri'] ?? '';

        $inf_json = json_encode([
            'id'                => $inf['id'],
            'tipoInforme'       => $inf['tipoInforme'] ?? 'Informe de Urgencias',
            'titulo'            => $titulo_inf,
            'diagnostico'       => $diag_inf,
            'tratamiento'       => $trat_inf,
            'facultativoNombre' => $medico_inf,
            'fechaLegible'      => $fecha_inf,
            'adjuntoUri'        => $adj_inf
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
      ?>
        <article class="report-card">
          <div class="report-body">
            <div class="report-meta">
              <span class="pill-urgencias"><?= htmlspecialchars($inf['tipoInforme'] ?? 'Informe de Urgencias') ?></span>
              <span class="pill-fecha">Fecha: <?= htmlspecialchars($fecha_inf) ?></span>
            </div>

            <h3><?= htmlspecialchars($titulo_inf) ?></h3>

            <?php if ($diag_inf !== ''): ?>
              <p class="report-snippet">
                <strong>Diagnóstico / Valoración:</strong>
                <?= htmlspecialchars(mb_strimwidth($diag_inf, 0, 210, '...')) ?>
              </p>
            <?php endif; ?>

            <?php if ($trat_inf !== ''): ?>
              <p class="report-snippet" style="color: var(--muted);">
                <strong>Tratamiento:</strong>
                <?= htmlspecialchars(mb_strimwidth($trat_inf, 0, 170, '...')) ?>
              </p>
            <?php endif; ?>

            <div class="report-doctor">
              Atendido por: <strong><?= htmlspecialchars($medico_inf) ?></strong> &bull; Ref: <code><?= htmlspecialchars(strtoupper(substr($inf['id'], 0, 8))) ?></code>
            </div>
          </div>

          <div class="report-actions">
            <button type="button" class="btn-pdf" onclick='abrirInformePDF(<?= $inf_json ?>, true)'>
              Descargar PDF
            </button>
            <button type="button" class="btn-view" onclick='abrirInformePDF(<?= $inf_json ?>, false)'>
              Ver informe completo
            </button>
          </div>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </main>

  <!-- MODAL DE VISTA PREVIA Y PLANTILLA OFICIAL DEL PDF -->
  <div class="modal-backdrop" id="modalPdf" onclick="if(event.target===this)cerrarModalPdf()">
    <div class="modal-wrapper">
      <div class="modal-toolbar">
        <span>Informe Clínico de Urgencias (PDF)</span>
        <div class="toolbar-btns">
          <button type="button" class="btn-pdf" style="padding: 7px 14px; font-size: 0.85rem;" onclick="descargarElementoActual()">
            Descargar PDF
          </button>
          <button type="button" class="btn-view" style="padding: 7px 14px; font-size: 0.85rem;" onclick="cerrarModalPdf()">
            Cerrar
          </button>
        </div>
      </div>

      <div class="modal-scroll">
        <div class="pdf-sheet" id="pdfDocumentArea">
          <div>
            <!-- CABECERA DEL PDF: Izquierda Logo 1 | Centro Logo 2 | Derecha Datos Paciente -->
            <div class="pdf-top-header">
              <div class="pdf-logo-left">
                <img src="<?= htmlspecialchars($logo_izq_src) ?>" alt="Logo SEM" />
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
              <h2>Informe de Asistencia en Urgencias</h2>
              <p>Sistema d'Emergències Mèdiques (SEM) &bull; CSOnline — Cataluña ROLEPLAY</p>
            </div>

            <!-- BLOQUE 1: DATOS ADMINISTRATIVOS -->
            <div class="pdf-section">
              <div class="pdf-section-title">1. Datos del Episodio Asistencial</div>
              <table class="pdf-table">
                <tr>
                  <td class="lbl">N.º de Registro / Informe</td>
                  <td id="pdf_inf_id"></td>
                </tr>
                <tr>
                  <td class="lbl">Tipo de Asistencia</td>
                  <td id="pdf_tipo"></td>
                </tr>
                <tr>
                  <td class="lbl">Fecha y Hora de Atención</td>
                  <td id="pdf_fecha"></td>
                </tr>
                <tr>
                  <td class="lbl">Motivo de Consulta</td>
                  <td id="pdf_motivo" style="font-weight: 700;"></td>
                </tr>
              </table>
            </div>

            <!-- BLOQUE 2: DIAGNÓSTICO Y EXPLORACIÓN -->
            <div class="pdf-section">
              <div class="pdf-section-title">2. Valoración Clínica y Diagnóstico</div>
              <div class="pdf-clinical-box" id="pdf_diagnostico"></div>
            </div>

            <!-- BLOQUE 3: TRATAMIENTO Y RECOMENDACIONES -->
            <div class="pdf-section" id="pdf_trat_section">
              <div class="pdf-section-title">3. Tratamiento Administrado y Recomendaciones al Alta</div>
              <div class="pdf-clinical-box" id="pdf_tratamiento" style="min-height: 65px;"></div>
            </div>

            <!-- BLOQUE 4: PRUEBA DIAGNÓSTICA ADJUNTA (SI EXISTE) -->
            <div class="pdf-section" id="pdf_adj_section" style="display: none;">
              <div class="pdf-section-title">4. Prueba Diagnóstica / Documento Adjunto</div>
              <div class="pdf-attachment-box">
                <img id="pdf_adj_img" src="" alt="Prueba diagnóstica adjunta" />
              </div>
            </div>
          </div>

          <!-- PIE DEL PDF: FIRMA DEL MÉDICO Y VERACIDAD -->
          <div class="pdf-footer-sign">
            <div class="sign-grid">
              <div class="veracity-text">
                <strong>CERTIFICACIÓN DE VERACIDAD Y VALIDEZ:</strong><br>
                El/La facultativo/a abajo firmante certifica que los datos clínicos, diagnósticos y tratamientos reflejados en el presente Informe de Urgencias son verídicos y corresponden a la atención sanitaria prestada a través del <strong>Centro de Salud Online (CSOnline)</strong> del <strong>SEM de Cataluña</strong>. Documento emitido electrónicamente con plena validez dentro de <strong>Cataluña ROLEPLAY</strong>.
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
    let archivoPdfActual = 'Informe_Urgencias.pdf';

    function poblarInforme(inf) {
      document.getElementById('pdf_inf_id').textContent = 'URG-' + inf.id.toUpperCase();
      document.getElementById('pdf_tipo').textContent = inf.tipoInforme || 'Informe de Urgencias';
      document.getElementById('pdf_fecha').textContent = inf.fechaLegible || 'No especificada';
      document.getElementById('pdf_motivo').textContent = inf.titulo || 'Asistencia en Urgencias';
      document.getElementById('pdf_diagnostico').textContent = inf.diagnostico || 'Sin observaciones clínicas adicionales.';

      const tratSection = document.getElementById('pdf_trat_section');
      if (inf.tratamiento) {
        tratSection.style.display = 'block';
        document.getElementById('pdf_tratamiento').textContent = inf.tratamiento;
      } else {
        tratSection.style.display = 'none';
      }

      const adjSection = document.getElementById('pdf_adj_section');
      const adjImg = document.getElementById('pdf_adj_img');
      if (inf.adjuntoUri && inf.adjuntoUri.startsWith('data:image/')) {
        adjImg.src = inf.adjuntoUri;
        adjSection.style.display = 'block';
      } else {
        adjImg.src = '';
        adjSection.style.display = 'none';
      }

      const medicoFirmante = inf.facultativoNombre || 'Facultativo SEM';
      document.getElementById('pdf_firma_rubrica').textContent = medicoFirmante;
      document.getElementById('pdf_doctor_nombre').textContent = 'Dr./Dra. ' + medicoFirmante;
      document.getElementById('pdf_sello_fecha').textContent =
        'Colegiado SEM Cataluña • Fecha: ' + (inf.fechaLegible || '');

      archivoPdfActual = 'Informe_Urgencias_' + inf.id.substring(0, 8).toUpperCase() + '.pdf';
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

    function abrirInformePDF(inf, descargarDirecto) {
      poblarInforme(inf);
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
