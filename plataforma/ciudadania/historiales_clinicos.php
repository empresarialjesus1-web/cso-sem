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

// Convierte una imagen remota a Data URI para evitar bloqueos CORS al generar PDF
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
// CONSULTAR HISTORIAL CLÍNICO DEL CIUDADANO
// ==========================================
$hist_query = [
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

$hist_res = firestore_request('POST', ':runQuery', $hist_query);
$entradas_historial = [];
$grupo_sanguineo_detectado = 'No especificado';

if ($hist_res['status'] === 200 && is_array($hist_res['data'])) {
    foreach ($hist_res['data'] as $row) {
        if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
            $parsed = parse_firestore_fields($row['document']['fields']);
            $tipo   = mb_strtolower(trim($parsed['tipoInforme'] ?? ''));

            // Filtrar solo registros pertenecientes al Historial Clínico
            if (!str_contains($tipo, 'historial')) {
                continue;
            }

            $parts = explode('/', $row['document']['name']);
            $parsed['id'] = end($parts);

            if (empty($parsed['fechaLegible']) && !empty($parsed['fechaCreacion'])) {
                try {
                    $dt = new DateTime($parsed['fechaCreacion']);
                    $parsed['fechaLegible'] = $dt->format('d/m/Y H:i');
                } catch (Exception $e) {
                    $parsed['fechaLegible'] = $parsed['fechaCreacion'];
                }
            }

            if (
                $grupo_sanguineo_detectado === 'No especificado' &&
                !empty($parsed['grupoSanguineo']) &&
                $parsed['grupoSanguineo'] !== 'No especificado'
            ) {
                $grupo_sanguineo_detectado = $parsed['grupoSanguineo'];
            }

            $entradas_historial[] = $parsed;
        }
    }
}

// Ordenar del más reciente al más antiguo
usort($entradas_historial, fn($a, $b) => strcmp(($b['fechaCreacion'] ?? ''), ($a['fechaCreacion'] ?? '')));

$categorias_historial = [
    'Antecedentes Patológicos',
    'Alergias e Intolerancias',
    'Medicación Crónica',
    'Intervención Quirúrgica',
    'Evolución / Seguimiento Clínico'
];

// Filtros por categoría y búsqueda libre
$filtro_cat = trim($_GET['categoria'] ?? '');
$filtro_q   = trim($_GET['q'] ?? '');

$entradas_filtradas = array_filter($entradas_historial, function (array $item) use ($filtro_cat, $filtro_q): bool {
    if ($filtro_cat !== '' && ($item['categoriaHistorial'] ?? '') !== $filtro_cat) {
        return false;
    }

    if ($filtro_q !== '') {
        $needle = mb_strtolower($filtro_q);
        $haystack = mb_strtolower(
            ($item['categoriaHistorial'] ?? '') . ' ' .
            ($item['titulo'] ?? '') . ' ' .
            ($item['diagnostico'] ?? '') . ' ' .
            ($item['tratamiento'] ?? '') . ' ' .
            ($item['facultativoNombre'] ?? '') . ' ' .
            ($item['fechaLegible'] ?? '')
        );
        if (!str_contains($haystack, $needle)) {
            return false;
        }
    }

    return true;
});
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Mi Historial Clínico - CSOnline | SEM Cataluña Roleplay</title>
  <script src="https://cdn.jsdelivr.net/npm/html2pdf.js@0.14.0/dist/html2pdf.bundle.min.js"></script>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
      --primary-soft: #e6f4f1;
      --medical: #0b5ed7;
      --medical-soft: #e7f1ff;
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
      max-width: 1000px;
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

    .btn-full-pdf {
      background-color: var(--primary);
      color: #ffffff;
      border: none;
      padding: 10px 18px;
      border-radius: 8px;
      font-weight: 700;
      font-size: 0.9rem;
      cursor: pointer;
    }

    .btn-full-pdf:hover {
      background-color: var(--primary-dark);
    }

    /* Cabecera de sección y filtros */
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
      margin-bottom: 12px;
    }

    .intro-header h1 {
      font-size: 1.45rem;
      color: var(--primary-dark);
    }

    .badges-row {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
    }

    .count-pill {
      background: var(--primary-soft);
      color: var(--primary-dark);
      font-weight: 800;
      font-size: 0.84rem;
      padding: 5px 12px;
      border-radius: 999px;
    }

    .blood-badge {
      background: #fee2e2;
      color: #991b1b;
      border: 1px solid #fecaca;
      font-weight: 800;
      font-size: 0.84rem;
      padding: 5px 12px;
      border-radius: 999px;
    }

    .intro-card p {
      font-size: 0.93rem;
      color: var(--muted);
      margin-bottom: 16px;
    }

    .filter-bar {
      display: grid;
      grid-template-columns: 1.4fr 1fr auto;
      gap: 10px;
      align-items: center;
    }

    @media (max-width: 720px) {
      .filter-bar {
        grid-template-columns: 1fr;
      }
    }

    .filter-bar input,
    .filter-bar select {
      width: 100%;
      padding: 10px 13px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.93rem;
      background: #ffffff;
    }

    .filter-btns {
      display: flex;
      gap: 8px;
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

    /* Tarjetas del Historial Clínico */
    .hist-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--primary);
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

    .hist-body {
      flex: 1;
      min-width: 270px;
    }

    .hist-meta {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 8px;
      margin-bottom: 8px;
    }

    .pill-cat {
      background: var(--primary);
      color: #ffffff;
      font-size: 0.75rem;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .pill-blood-sm {
      background: #fee2e2;
      color: #991b1b;
      font-size: 0.74rem;
      font-weight: 800;
      padding: 3px 9px;
      border-radius: 999px;
    }

    .pill-fecha {
      font-size: 0.84rem;
      font-weight: 700;
      color: var(--muted);
    }

    .hist-body h3 {
      font-size: 1.18rem;
      color: var(--text);
      margin-bottom: 8px;
    }

    .hist-snippet {
      font-size: 0.92rem;
      color: var(--text);
      line-height: 1.5;
      margin-bottom: 6px;
    }

    .hist-doctor {
      font-size: 0.83rem;
      color: var(--muted);
      margin-top: 8px;
    }

    .hist-actions {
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
      width: 32%;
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

    .pdf-entry-block {
      border: 1px solid #cbd5e1;
      border-radius: 6px;
      padding: 12px 14px;
      margin-bottom: 12px;
      background: #ffffff;
    }

    .pdf-entry-head {
      display: flex;
      justify-content: space-between;
      border-bottom: 1px solid #e2e8f0;
      padding-bottom: 5px;
      margin-bottom: 7px;
      font-size: 0.8rem;
      color: #004c46;
      font-weight: 700;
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

      <?php if (!empty($entradas_historial)): ?>
        <button type="button" class="btn-full-pdf" onclick="abrirHistorialCompletoPDF(true)">
          Descargar Historial Clínico Completo (PDF)
        </button>
      <?php endif; ?>
    </div>

    <section class="intro-card">
      <div class="intro-header">
        <h1>Mi Historial Clínico</h1>
        <div class="badges-row">
          <span class="count-pill"><?= count($entradas_historial) ?> registro<?= count($entradas_historial) === 1 ? '' : 's' ?></span>
          <?php if ($grupo_sanguineo_detectado !== 'No especificado'): ?>
            <span class="blood-badge">Grupo Sanguíneo: <?= htmlspecialchars($grupo_sanguineo_detectado) ?></span>
          <?php endif; ?>
        </div>
      </div>
      <p>Consulta tus antecedentes patológicos, alergias, medicación habitual, intervenciones quirúrgicas y notas evolutivas registradas en <strong>CSOnline</strong>.</p>

      <form method="GET" class="filter-bar">
        <input
          type="text"
          name="q"
          placeholder="Buscar por patología, alergia, medicación o facultativo..."
          value="<?= htmlspecialchars($filtro_q) ?>"
        />

        <select name="categoria">
          <option value="">Todas las secciones clínicas</option>
          <?php foreach ($categorias_historial as $cat): ?>
            <option value="<?= htmlspecialchars($cat) ?>" <?= $filtro_cat === $cat ? 'selected' : '' ?>>
              <?= htmlspecialchars($cat) ?>
            </option>
          <?php endforeach; ?>
        </select>

        <div class="filter-btns">
          <button type="submit" class="btn-search">Filtrar</button>
          <?php if ($filtro_q !== '' || $filtro_cat !== ''): ?>
            <a href="historial_clinico.php" class="btn-back">Limpiar</a>
          <?php endif; ?>
        </div>
      </form>
    </section>

    <?php if (empty($entradas_filtradas)): ?>
      <div class="empty-state">
        <p>
          <?= ($filtro_q !== '' || $filtro_cat !== '')
              ? 'No se encontraron entradas en tu Historial Clínico con los filtros seleccionados.'
              : 'Todavía no tienes ningún registro añadido en tu Historial Clínico.' ?>
        </p>
      </div>
    <?php else: ?>
      <?php foreach ($entradas_filtradas as $item):
        $cat_item   = $item['categoriaHistorial'] ?? 'Historial Clínico';
        $tit_item   = $item['titulo'] ?? 'Registro Clínico';
        $desc_item  = $item['diagnostico'] ?? '';
        $trat_item  = $item['tratamiento'] ?? '';
        $med_item   = $item['facultativoNombre'] ?? 'Facultativo SEM';
        $fecha_item = $item['fechaLegible'] ?? '';
        $gs_item    = $item['grupoSanguineo'] ?? 'No especificado';
        $adj_item   = $item['adjuntoUri'] ?? '';

        $item_json = json_encode([
            'id'                 => $item['id'],
            'categoriaHistorial' => $cat_item,
            'grupoSanguineo'     => $gs_item,
            'titulo'             => $tit_item,
            'diagnostico'        => $desc_item,
            'tratamiento'        => $trat_item,
            'facultativoNombre'  => $med_item,
            'fechaLegible'       => $fecha_item,
            'adjuntoUri'         => $adj_item
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
      ?>
        <article class="hist-card">
          <div class="hist-body">
            <div class="hist-meta">
              <span class="pill-cat"><?= htmlspecialchars($cat_item) ?></span>
              <?php if ($gs_item !== '' && $gs_item !== 'No especificado'): ?>
                <span class="pill-blood-sm">Grupo: <?= htmlspecialchars($gs_item) ?></span>
              <?php endif; ?>
              <span class="pill-fecha">Fecha: <?= htmlspecialchars($fecha_item) ?></span>
            </div>

            <h3><?= htmlspecialchars($tit_item) ?></h3>

            <?php if ($desc_item !== ''): ?>
              <p class="hist-snippet">
                <strong>Descripción clínica:</strong>
                <?= htmlspecialchars(mb_strimwidth($desc_item, 0, 220, '...')) ?>
              </p>
            <?php endif; ?>

            <?php if ($trat_item !== ''): ?>
              <p class="hist-snippet" style="color: var(--muted);">
                <strong>Medicación / Seguimiento:</strong>
                <?= htmlspecialchars(mb_strimwidth($trat_item, 0, 180, '...')) ?>
              </p>
            <?php endif; ?>

            <div class="hist-doctor">
              Registrado por: <strong><?= htmlspecialchars($med_item) ?></strong> &bull; Ref: <code><?= htmlspecialchars(strtoupper(substr($item['id'], 0, 8))) ?></code>
            </div>
          </div>

          <div class="hist-actions">
            <button type="button" class="btn-pdf" onclick='abrirRegistroPDF(<?= $item_json ?>, true)'>
              Descargar PDF
            </button>
            <button type="button" class="btn-view" onclick='abrirRegistroPDF(<?= $item_json ?>, false)'>
              Ver documento completo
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
        <span id="modalToolbarTitle">Documento de Historial Clínico (PDF)</span>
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
              <h2 id="pdf_main_heading">Informe de Historial Clínico</h2>
              <p>Sistema d'Emergències Mèdiques (SEM) &bull; CSOnline — Cataluña ROLEPLAY</p>
            </div>

            <!-- VISTA INDIVIDUAL DE UN REGISTRO DEL HISTORIAL -->
            <div id="vistaIndividualContainer">
              <div class="pdf-section">
                <div class="pdf-section-title">1. Datos del Registro Clínico</div>
                <table class="pdf-table">
                  <tr>
                    <td class="lbl">N.º de Registro</td>
                    <td id="pdf_reg_id"></td>
                  </tr>
                  <tr>
                    <td class="lbl">Sección del Historial</td>
                    <td id="pdf_categoria" style="font-weight: 700;"></td>
                  </tr>
                  <tr>
                    <td class="lbl">Grupo Sanguíneo</td>
                    <td id="pdf_grupo_sanguineo"></td>
                  </tr>
                  <tr>
                    <td class="lbl">Fecha de Registro</td>
                    <td id="pdf_fecha"></td>
                  </tr>
                  <tr>
                    <td class="lbl">Patología / Antecedente</td>
                    <td id="pdf_titulo" style="font-weight: 700;"></td>
                  </tr>
                </table>
              </div>

              <div class="pdf-section">
                <div class="pdf-section-title">2. Descripción Clínica Detallada</div>
                <div class="pdf-clinical-box" id="pdf_descripcion"></div>
              </div>

              <div class="pdf-section" id="pdf_trat_section">
                <div class="pdf-section-title">3. Medicación Habitual / Pautas de Seguimiento</div>
                <div class="pdf-clinical-box" id="pdf_tratamiento" style="min-height: 65px;"></div>
              </div>

              <div class="pdf-section" id="pdf_adj_section" style="display: none;">
                <div class="pdf-section-title">4. Prueba Diagnóstica / Documento Adjunto</div>
                <div class="pdf-attachment-box">
                  <img id="pdf_adj_img" src="" alt="Documento clínico adjunto" />
                </div>
              </div>
            </div>

            <!-- VISTA CONSOLIDADA DE TODO EL HISTORIAL CLÍNICO -->
            <div id="vistaCompletaContainer" style="display: none;">
              <div class="pdf-section">
                <div class="pdf-section-title">Resumen General del Paciente</div>
                <table class="pdf-table">
                  <tr>
                    <td class="lbl">Total de Registros Clínicos</td>
                    <td><?= count($entradas_historial) ?> anotaciones registradas</td>
                  </tr>
                  <tr>
                    <td class="lbl">Grupo Sanguíneo Constante</td>
                    <td><?= htmlspecialchars($grupo_sanguineo_detectado) ?></td>
                  </tr>
                  <tr>
                    <td class="lbl">Fecha de Emisión del Extracto</td>
                    <td><?= date('d/m/Y H:i') ?></td>
                  </tr>
                </table>
              </div>

              <div class="pdf-section">
                <div class="pdf-section-title">Cronología Completa de Antecedentes y Seguimiento</div>
                <div style="border: 1px solid #cbd5e1; border-top: none; padding: 12px;">
                  <?php foreach ($entradas_historial as $e): ?>
                    <div class="pdf-entry-block">
                      <div class="pdf-entry-head">
                        <span><?= htmlspecialchars($e['categoriaHistorial'] ?? 'Historial Clínico') ?> — <?= htmlspecialchars($e['titulo'] ?? '') ?></span>
                        <span><?= htmlspecialchars($e['fechaLegible'] ?? '') ?></span>
                      </div>
                      <p style="font-size: 0.84rem; line-height: 1.45; margin-bottom: 5px; white-space: pre-line;">
                        <strong>Descripción:</strong> <?= htmlspecialchars($e['diagnostico'] ?? '') ?>
                      </p>
                      <?php if (!empty($e['tratamiento'])): ?>
                        <p style="font-size: 0.83rem; color: #334155; line-height: 1.45; margin-bottom: 5px; white-space: pre-line;">
                          <strong>Pauta / Medicación:</strong> <?= htmlspecialchars($e['tratamiento']) ?>
                        </p>
                      <?php endif; ?>
                      <div style="font-size: 0.75rem; color: #64748b;">
                        Facultativo: <?= htmlspecialchars($e['facultativoNombre'] ?? 'Facultativo SEM') ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              </div>
            </div>
          </div>

          <!-- PIE DEL PDF: FIRMA DEL MÉDICO Y VERACIDAD -->
          <div class="pdf-footer-sign">
            <div class="sign-grid">
              <div class="veracity-text">
                <strong>CERTIFICACIÓN DE VERACIDAD Y VALIDEZ:</strong><br>
                El/La facultativo/a abajo firmante certifica que los antecedentes, anotaciones diagnósticas y pautas reflejadas en el presente Historial Clínico son verídicos y obran en los archivos asistenciales del <strong>Centro de Salud Online (CSOnline)</strong> del <strong>SEM de Cataluña</strong>. Documento emitido electrónicamente con plena validez dentro de <strong>Cataluña ROLEPLAY</strong>.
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
    let archivoPdfActual = 'Historial_Clinico.pdf';

    function abrirRegistroPDF(item, descargarDirecto) {
      document.getElementById('vistaIndividualContainer').style.display = 'block';
      document.getElementById('vistaCompletaContainer').style.display = 'none';
      document.getElementById('pdf_main_heading').textContent = 'Informe de Historial Clínico';
      document.getElementById('modalToolbarTitle').textContent = 'Registro de Historial Clínico (PDF)';

      document.getElementById('pdf_reg_id').textContent = 'HC-' + item.id.toUpperCase();
      document.getElementById('pdf_categoria').textContent = item.categoriaHistorial || 'Historial Clínico';
      document.getElementById('pdf_grupo_sanguineo').textContent = item.grupoSanguineo || 'No especificado';
      document.getElementById('pdf_fecha').textContent = item.fechaLegible || 'No especificada';
      document.getElementById('pdf_titulo').textContent = item.titulo || 'Registro Clínico';
      document.getElementById('pdf_descripcion').textContent = item.diagnostico || 'Sin descripción adicional.';

      const tratSection = document.getElementById('pdf_trat_section');
      if (item.tratamiento) {
        tratSection.style.display = 'block';
        document.getElementById('pdf_tratamiento').textContent = item.tratamiento;
      } else {
        tratSection.style.display = 'none';
      }

      const adjSection = document.getElementById('pdf_adj_section');
      const adjImg = document.getElementById('pdf_adj_img');
      if (item.adjuntoUri && item.adjuntoUri.startsWith('data:image/')) {
        adjImg.src = item.adjuntoUri;
        adjSection.style.display = 'block';
      } else {
        adjImg.src = '';
        adjSection.style.display = 'none';
      }

      const medicoFirmante = item.facultativoNombre || 'Facultativo SEM';
      document.getElementById('pdf_firma_rubrica').textContent = medicoFirmante;
      document.getElementById('pdf_doctor_nombre').textContent = 'Dr./Dra. ' + medicoFirmante;
      document.getElementById('pdf_sello_fecha').textContent =
        'Colegiado SEM Cataluña • Fecha: ' + (item.fechaLegible || '');

      archivoPdfActual = 'Historial_Clinico_' + item.id.substring(0, 8).toUpperCase() + '.pdf';

      modalPdf.classList.add('open');
      if (descargarDirecto) {
        setTimeout(() => descargarElementoActual(), 250);
      }
    }

    function abrirHistorialCompletoPDF(descargarDirecto) {
      document.getElementById('vistaIndividualContainer').style.display = 'none';
      document.getElementById('vistaCompletaContainer').style.display = 'block';
      document.getElementById('pdf_main_heading').textContent = 'Extracto Completo de Historial Clínico';
      document.getElementById('modalToolbarTitle').textContent = 'Historial Clínico Completo (PDF)';

      const ultimoMedico = <?= json_encode($entradas_historial[0]['facultativoNombre'] ?? 'Facultativo SEM') ?>;
      document.getElementById('pdf_firma_rubrica').textContent = ultimoMedico;
      document.getElementById('pdf_doctor_nombre').textContent = 'Validado por: ' + ultimoMedico;
      document.getElementById('pdf_sello_fecha').textContent = 'SEM Cataluña • Extracto emitido el <?= date('d/m/Y') ?>';

      archivoPdfActual = 'Historial_Clinico_Completo_<?= preg_replace('/[^A-Za-z0-9]/', '', $dni_nie) ?>.pdf';

      modalPdf.classList.add('open');
      if (descargarDirecto) {
        setTimeout(() => descargarElementoActual(), 250);
      }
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

    function cerrarModalPdf() {
      modalPdf.classList.remove('open');
    }
  </script>
</body>
</html>
