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
    die('Acceso denegado: no dispones del rol sanitario acreditado (1576216043091927161).');
}

// Datos del facultativo para firmar registros
$medico_perfil = $_SESSION['medico_perfil'] ?? null;
$nombre_medico = $medico_perfil
    ? trim(($medico_perfil['nombre'] ?? '') . ' ' . ($medico_perfil['apellido1'] ?? '') . ' ' . ($medico_perfil['apellido2'] ?? ''))
    : ($usuario['nick'] ?: $usuario['username']);

$categorias_historial = [
    'Antecedentes Patológicos',
    'Alergias e Intolerancias',
    'Medicación Crónica',
    'Intervención Quirúrgica',
    'Evolución / Seguimiento Clínico'
];

$flash_msg   = null;
$flash_error = null;

$paciente_seleccionado = null;
$resultados_busqueda   = [];
$busqueda_realizada    = false;
$termino_busqueda      = trim($_GET['q'] ?? '');
$paciente_id_get       = trim($_GET['paciente_id'] ?? '');

// ==========================================
// 2. ACCIONES POST: CREAR PACIENTE O ADJUNTAR HISTORIAL CLÍNICO
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'crear_paciente') {
        $nuevo_discord_id   = trim($_POST['discord_id'] ?? '');
        $nuevo_discord_user = trim($_POST['discord_user'] ?? '');
        $nombre             = trim($_POST['nombre'] ?? '');
        $apellidos          = trim($_POST['apellidos'] ?? '');
        $dni_nie            = strtoupper(trim($_POST['dni_nie'] ?? ''));
        $f_nacimiento       = trim($_POST['f_nacimiento'] ?? '');
        $sexo               = trim($_POST['sexo'] ?? '');
        $alta_ss            = ($_POST['alta_ss'] ?? '') === 'Si' ? 'Si' : 'No';
        $imagen_dni_uri     = trim($_POST['imagen_dni_uri'] ?? '');

        if (!preg_match('/^\d{15,22}$/', $nuevo_discord_id)) {
            $flash_error = 'El ID de Discord debe ser numérico válido (entre 15 y 22 dígitos).';
        } elseif ($nuevo_discord_user === '' || preg_match('/\s/', $nuevo_discord_user)) {
            $flash_error = 'El usuario de Discord es obligatorio y NO puede contener espacios en blanco.';
        } elseif ($nombre === '' || $apellidos === '' || $dni_nie === '' || $f_nacimiento === '' || $sexo === '') {
            $flash_error = 'Todos los datos personales del paciente (Nombre, Apellidos, DNI/NIE, Fecha de Nacimiento y Sexo) son obligatorios.';
        } elseif ($imagen_dni_uri === '' || !str_starts_with($imagen_dni_uri, 'data:image/')) {
            $flash_error = 'Debes adjuntar la imagen del DNI del paciente en formato válido.';
        } elseif (strlen($imagen_dni_uri) > 950000) {
            $flash_error = 'La imagen del DNI es demasiado pesada. Intenta con una captura más ligera.';
        } else {
            $doc_path = '/Ciudadanos/' . rawurlencode($nuevo_discord_id);
            $check = firestore_request('GET', $doc_path);

            if ($check['status'] === 200 && !empty($check['data']['fields'])) {
                $flash_error = 'Ya existe una ficha registrada con ese ID de Discord (' . $nuevo_discord_id . ').';
                $paciente_id_get = $nuevo_discord_id;
            } else {
                $payload = [
                    'fields' => [
                        'altaSegSocial' => ['stringValue' => $alta_ss],
                        'apellidos'     => ['stringValue' => $apellidos],
                        'discordId'     => ['stringValue' => $nuevo_discord_id],
                        'discordUser'   => ['stringValue' => $nuevo_discord_user],
                        'dniNie'        => ['stringValue' => $dni_nie],
                        'fNacimiento'   => ['stringValue' => $f_nacimiento],
                        'fechaAlta'     => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                        'fotoPerfil'    => ['stringValue' => ''],
                        'imagenDni'     => ['stringValue' => $imagen_dni_uri],
                        'nombre'        => ['stringValue' => $nombre],
                        'sexo'          => ['stringValue' => $sexo],
                    ]
                ];

                $create_res = firestore_request('PATCH', $doc_path, $payload);

                if ($create_res['status'] === 200) {
                    $flash_msg = 'Ficha de paciente creada correctamente. Ya puedes adjuntar registros a su Historial Clínico.';
                    $paciente_id_get = $nuevo_discord_id;
                } else {
                    $api_err = $create_res['data']['error']['message'] ?? 'Error al guardar en Firestore.';
                    $flash_error = 'No se pudo crear la ficha del paciente: ' . $api_err;
                }
            }
        }
    } elseif ($action === 'adjuntar_historial') {
        $target_discord_id = trim($_POST['target_discord_id'] ?? '');
        $categoria         = trim($_POST['categoria'] ?? '');
        $grupo_sanguineo   = trim($_POST['grupo_sanguineo'] ?? 'No especificado');
        $titulo            = trim($_POST['titulo'] ?? '');
        $descripcion       = trim($_POST['descripcion'] ?? '');
        $tratamiento       = trim($_POST['tratamiento'] ?? '');
        $adjunto_uri       = trim($_POST['adjunto_uri'] ?? '');

        $paciente_id_get = $target_discord_id;

        if (!preg_match('/^\d{15,22}$/', $target_discord_id)) {
            $flash_error = 'Paciente no válido.';
        } elseif (!in_array($categoria, $categorias_historial, true)) {
            $flash_error = 'Selecciona una categoría clínica válida.';
        } elseif ($titulo === '' || $descripcion === '') {
            $flash_error = 'El título del registro y la descripción clínica son obligatorios.';
        } elseif ($adjunto_uri !== '' && (!str_starts_with($adjunto_uri, 'data:image/') || strlen($adjunto_uri) > 900000)) {
            $flash_error = 'La imagen adjunta no es válida o supera el tamaño permitido.';
        } else {
            $pac_res = firestore_request('GET', '/Ciudadanos/' . rawurlencode($target_discord_id));
            if ($pac_res['status'] !== 200 || empty($pac_res['data']['fields'])) {
                $flash_error = 'No se encontró la ficha del paciente en Ciudadanos.';
            } else {
                $pac_data = parse_firestore_fields($pac_res['data']['fields']);
                $pac_nombre_completo = trim(($pac_data['nombre'] ?? '') . ' ' . ($pac_data['apellidos'] ?? ''));

                $payload = [
                    'fields' => [
                        'discordId'            => ['stringValue' => $target_discord_id],
                        'pacienteNombre'       => ['stringValue' => $pac_nombre_completo],
                        'pacienteDni'          => ['stringValue' => ($pac_data['dniNie'] ?? '')],
                        'tipoInforme'          => ['stringValue' => 'Historial Clínico'],
                        'categoriaHistorial'   => ['stringValue' => $categoria],
                        'grupoSanguineo'       => ['stringValue' => $grupo_sanguineo],
                        'titulo'               => ['stringValue' => $titulo],
                        'diagnostico'          => ['stringValue' => $descripcion],
                        'tratamiento'          => ['stringValue' => $tratamiento],
                        'adjuntoUri'           => ['stringValue' => $adjunto_uri],
                        'facultativoNombre'    => ['stringValue' => $nombre_medico],
                        'facultativoDiscordId' => ['stringValue' => $discord_id],
                        'fechaCreacion'        => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
                        'fechaLegible'         => ['stringValue' => date('d/m/Y H:i')],
                    ]
                ];

                $save_hist = firestore_request('POST', '/Informes', $payload);
                if ($save_hist['status'] === 200) {
                    $flash_msg = 'Entrada añadida correctamente al Historial Clínico de ' . $pac_nombre_completo . '.';
                } else {
                    $api_err = $save_hist['data']['error']['message'] ?? 'Error al guardar en Firestore.';
                    $flash_error = 'No se pudo guardar el registro clínico: ' . $api_err;
                }
            }
        }
    }
}

// ==========================================
// 3. CARGAR PACIENTE SELECCIONADO O BUSCAR EN "Ciudadanos"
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
// 4. CARGAR HISTORIAL CLÍNICO EXISTENTE DEL PACIENTE
// ==========================================
$historial_paciente = [];
if ($paciente_seleccionado && !empty($paciente_seleccionado['discordId'])) {
    $hist_query = [
        'structuredQuery' => [
            'from' => [
                ['collectionId' => 'Informes']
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

    $hist_res = firestore_request('POST', ':runQuery', $hist_query);
    if ($hist_res['status'] === 200 && is_array($hist_res['data'])) {
        foreach ($hist_res['data'] as $row) {
            if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
                $parsed = parse_firestore_fields($row['document']['fields']);
                if (($parsed['tipoInforme'] ?? '') === 'Historial Clínico') {
                    $parts = explode('/', $row['document']['name']);
                    $parsed['id'] = end($parts);
                    $historial_paciente[] = $parsed;
                }
            }
        }
    }

    usort($historial_paciente, fn($a, $b) => strcmp(($b['fechaCreacion'] ?? ''), ($a['fechaCreacion'] ?? '')));
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Historial Clínico - Panel Médico CSOnline</title>
  <style>
    :root {
      --primary: #00665e;
      --medical: #0b5ed7;
      --medical-dark: #084298;
      --medical-soft: #e7f1ff;
      --success: #059669;
      --danger: #dc2626;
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

    .not-found-banner {
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
      padding: 14px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.92rem;
    }

    .grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 16px;
    }

    @media (max-width: 660px) {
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

    .hint {
      font-size: 0.8rem;
      color: var(--muted);
      margin-top: 4px;
    }

    .file-box {
      border: 1.5px dashed #9fb3c8;
      border-radius: 8px;
      padding: 14px;
      background: #f8fafc;
    }

    .preview-img {
      max-width: 240px;
      max-height: 150px;
      border-radius: 6px;
      border: 1px solid var(--border);
      margin-top: 10px;
      display: none;
    }

    .patient-summary {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      flex-wrap: wrap;
      gap: 20px;
    }

    .patient-main {
      display: flex;
      align-items: center;
      gap: 18px;
      flex-wrap: wrap;
    }

    .patient-avatar {
      width: 76px;
      height: 76px;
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
      width: 46px;
      height: 46px;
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

    .dni-thumb-box {
      text-align: right;
    }

    .dni-thumb-box img {
      max-width: 190px;
      max-height: 115px;
      border-radius: 8px;
      border: 1px solid var(--border);
      cursor: pointer;
    }

    .workspace-grid {
      display: grid;
      grid-template-columns: 1.15fr 0.85fr;
      gap: 24px;
      align-items: start;
    }

    @media (max-width: 900px) {
      .workspace-grid {
        grid-template-columns: 1fr;
      }
    }

    .report-item {
      border: 1px solid var(--border);
      border-left: 4px solid var(--primary);
      border-radius: 10px;
      padding: 16px;
      background: #f8fafc;
      margin-bottom: 14px;
    }

    .report-item-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 6px;
      margin-bottom: 8px;
    }

    .report-type-pill {
      background: var(--primary);
      color: #fff;
      font-size: 0.74rem;
      font-weight: 800;
      padding: 3px 9px;
      border-radius: 999px;
      text-transform: uppercase;
    }

    .blood-pill {
      background: #fee2e2;
      color: #991b1b;
      font-size: 0.74rem;
      font-weight: 800;
      padding: 2px 8px;
      border-radius: 999px;
    }

    .report-date {
      font-size: 0.8rem;
      color: var(--muted);
    }

    .report-item h4 {
      font-size: 1.05rem;
      margin-bottom: 6px;
      color: var(--text);
    }

    .report-item p {
      font-size: 0.88rem;
      color: var(--muted);
      line-height: 1.45;
      margin-bottom: 6px;
      white-space: pre-line;
    }

    .report-attachment {
      max-width: 100%;
      max-height: 180px;
      border-radius: 6px;
      border: 1px solid var(--border);
      margin-top: 8px;
      display: block;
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
        <h1>Historial Clínico (Adjuntar)</h1>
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

    <!-- 1. BUSCADOR DE PACIENTE -->
    <section class="card">
      <h2>Buscar Paciente para Historial Clínico</h2>
      <p class="sub">Introduce el <strong>ID de Discord</strong>, <strong>DNI/NIE</strong> o <strong>Nombre y Apellidos</strong> del ciudadano en RP.</p>

      <form method="GET" class="search-form">
        <input
          type="text"
          name="q"
          placeholder="Ej. 1383368704993005638, 93005638 o Juan Antonio..."
          value="<?= htmlspecialchars($termino_busqueda) ?>"
          required
        />
        <button type="submit" class="btn-primary">Buscar paciente</button>
        <?php if ($paciente_seleccionado || $busqueda_realizada): ?>
          <a href="adjuntar_historial.php" class="btn-outline">Limpiar</a>
        <?php endif; ?>
      </form>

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

    <!-- 2. SI NO SE ENCUENTRA EL PACIENTE -> FORMULARIO DE ALTA -->
    <?php if ($busqueda_realizada && !$paciente_seleccionado && empty($resultados_busqueda)): ?>
      <section class="card" style="border-top-color: var(--accent);">
        <h2>Registrar Nuevo Paciente en CSOnline</h2>
        <div class="not-found-banner">
          No se ha encontrado ningún paciente con <strong>"<?= htmlspecialchars($termino_busqueda) ?>"</strong>. Puedes crear su ficha ahora mismo con los datos ficticios de su personaje en <strong>Cataluña ROLEPLAY</strong> para adjuntar su Historial Clínico.
        </div>

        <form method="POST" id="crearPacienteForm">
          <input type="hidden" name="action" value="crear_paciente" />

          <div class="grid-2">
            <div class="form-group">
              <label for="discord_id">ID de Discord del paciente:</label>
              <input
                type="text"
                id="discord_id"
                name="discord_id"
                pattern="\d{15,22}"
                placeholder="Ej. 1383368704993005638"
                value="<?= preg_match('/^\d+$/', $termino_busqueda) ? htmlspecialchars($termino_busqueda) : '' ?>"
                required
              />
              <div class="hint">Solo números (ID único de Discord).</div>
            </div>

            <div class="form-group">
              <label for="discord_user">Usuario de Discord (sin espacios):</label>
              <input
                type="text"
                id="discord_user"
                name="discord_user"
                pattern="^\S+$"
                placeholder="Ej. juanantonio_rp"
                oninput="this.value = this.value.replace(/\s+/g, '')"
                required
              />
              <div class="hint">Sin espacios en blanco ni caracteres vacíos.</div>
            </div>
          </div>

          <div class="grid-2">
            <div class="form-group">
              <label for="nombre">Nombre (RP):</label>
              <input type="text" id="nombre" name="nombre" placeholder="Ej. Juan Antonio" required />
            </div>

            <div class="form-group">
              <label for="apellidos">Apellidos (RP):</label>
              <input type="text" id="apellidos" name="apellidos" placeholder="Ej. Moras Vaquerizo" required />
            </div>
          </div>

          <div class="grid-2">
            <div class="form-group">
              <label for="dni_nie">DNI / NIE (RP):</label>
              <input type="text" id="dni_nie" name="dni_nie" placeholder="Ej. 93005638" required />
            </div>

            <div class="form-group">
              <label for="f_nacimiento">Fecha de Nacimiento (RP):</label>
              <input type="date" id="f_nacimiento" name="f_nacimiento" required />
            </div>
          </div>

          <div class="grid-2">
            <div class="form-group">
              <label for="sexo">Sexo:</label>
              <select id="sexo" name="sexo" required>
                <option value="">Selecciona...</option>
                <option value="Hombre">Hombre</option>
                <option value="Mujer">Mujer</option>
                <option value="No binario">No binario</option>
              </select>
            </div>

            <div class="form-group">
              <label for="alta_ss">¿Alta en Seguridad Social?</label>
              <select id="alta_ss" name="alta_ss" required>
                <option value="Si">Sí</option>
                <option value="No">No</option>
              </select>
            </div>
          </div>

          <div class="form-group">
            <label for="dniFile">Imagen del DNI (RP):</label>
            <div class="file-box">
              <input type="file" id="dniFile" accept="image/*" required />
              <div class="hint">Se convertirá automáticamente a Data URI para su ficha sanitaria.</div>
              <img id="dniPreview" class="preview-img" alt="Vista previa DNI" />
            </div>
            <input type="hidden" name="imagen_dni_uri" id="imagen_dni_uri" />
          </div>

          <button type="submit" class="btn-primary">Crear ficha de paciente y continuar</button>
        </form>
      </section>
    <?php endif; ?>

    <!-- 3. PACIENTE ENCONTRADO -> FICHA + NUEVA ENTRADA HISTORIAL CLÍNICO + HISTORIAL PREVIO -->
    <?php if ($paciente_seleccionado):
      $pac_nombre  = trim(($paciente_seleccionado['nombre'] ?? '') . ' ' . ($paciente_seleccionado['apellidos'] ?? ''));
      $pac_foto    = $paciente_seleccionado['fotoPerfil'] ?? '';
      $pac_dni_img = $paciente_seleccionado['imagenDni'] ?? '';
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
              <span class="badge-info">Ficha Sanitaria Verificada</span>
              <h2 style="margin-top: 6px;"><?= htmlspecialchars($pac_nombre) ?></h2>
              <div class="patient-meta-grid">
                <span><strong>DNI/NIE:</strong> <?= htmlspecialchars($paciente_seleccionado['dniNie'] ?? 'N/D') ?></span>
                <span>&bull;</span>
                <span><strong>F. Nac.:</strong> <?= htmlspecialchars($paciente_seleccionado['fNacimiento'] ?? 'N/D') ?></span>
                <span>&bull;</span>
                <span><strong>Sexo:</strong> <?= htmlspecialchars($paciente_seleccionado['sexo'] ?? 'N/D') ?></span>
                <span>&bull;</span>
                <span><strong>S. Social:</strong> <?= htmlspecialchars($paciente_seleccionado['altaSegSocial'] ?? 'No') ?></span>
                <span>&bull;</span>
                <span><strong>ID Discord:</strong> <code><?= htmlspecialchars($paciente_seleccionado['discordId'] ?? '') ?></code></span>
              </div>
            </div>
          </div>

          <?php if (!empty($pac_dni_img) && str_starts_with($pac_dni_img, 'data:image/')): ?>
            <div class="dni-thumb-box">
              <div class="hint" style="margin-bottom:4px;">Documento de identidad (RP):</div>
              <a href="<?= htmlspecialchars($pac_dni_img) ?>" target="_blank" title="Abrir imagen del DNI">
                <img src="<?= htmlspecialchars($pac_dni_img) ?>" alt="DNI del paciente" />
              </a>
            </div>
          <?php endif; ?>
        </div>
      </section>

      <div class="workspace-grid">
        <!-- Formulario para adjuntar entrada de Historial Clínico -->
        <section class="card">
          <h2>Añadir Entrada al Historial Clínico</h2>
          <p class="sub">Quedará visible en el apartado <strong>Historiales Clínicos</strong> del paciente.</p>

          <form method="POST">
            <input type="hidden" name="action" value="adjuntar_historial" />
            <input type="hidden" name="target_discord_id" value="<?= htmlspecialchars($paciente_seleccionado['discordId']) ?>" />

            <div class="grid-2">
              <div class="form-group">
                <label for="categoria">Sección del Historial Clínico:</label>
                <select id="categoria" name="categoria" required>
                  <?php foreach ($categorias_historial as $cat): ?>
                    <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="form-group">
                <label for="grupo_sanguineo">Grupo Sanguíneo (opcional):</label>
                <select id="grupo_sanguineo" name="grupo_sanguineo">
                  <option value="No especificado">No especificado</option>
                  <option value="O+">O+</option>
                  <option value="O-">O-</option>
                  <option value="A+">A+</option>
                  <option value="A-">A-</option>
                  <option value="B+">B+</option>
                  <option value="B-">B-</option>
                  <option value="AB+">AB+</option>
                  <option value="AB-">AB-</option>
                </select>
              </div>
            </div>

            <div class="form-group">
              <label for="titulo">Título / Patología o Antecedente:</label>
              <input type="text" id="titulo" name="titulo" placeholder="Ej. Alergia a penicilina / Asma bronquial leve" required />
            </div>

            <div class="form-group">
              <label for="descripcion">Descripción clínica detallada:</label>
              <textarea id="descripcion" name="descripcion" rows="4" placeholder="Detalla antecedentes relevantes, evolución clínica, alergias o hallazgos en RP..." required></textarea>
            </div>

            <div class="form-group">
              <label for="tratamiento">Medicación habitual / Pautas de seguimiento:</label>
              <textarea id="tratamiento" name="tratamiento" rows="3" placeholder="Tratamiento crónico, contraindicaciones o revisiones periódicas..."></textarea>
            </div>

            <div class="form-group">
              <label for="adjuntoFile">Adjuntar documento o prueba diagnóstica (opcional):</label>
              <div class="file-box">
                <input type="file" id="adjuntoFile" accept="image/*" />
                <div class="hint">Puedes adjuntar una captura de analítica, informe previo o prueba en Data URI.</div>
                <img id="adjuntoPreview" class="preview-img" alt="Vista previa adjunto" />
              </div>
              <input type="hidden" name="adjunto_uri" id="adjunto_uri" />
            </div>

            <button type="submit" class="btn-primary" style="width: 100%;">Guardar en Historial Clínico</button>
          </form>
        </section>

        <!-- Historial Clínico existente del paciente -->
        <section class="card">
          <h2>Historial Clínico Registrado (<?= count($historial_paciente) ?>)</h2>
          <p class="sub">Entradas clínicas previas de este paciente.</p>

          <?php if (empty($historial_paciente)): ?>
            <p class="hint">Este paciente todavía no tiene registros en su Historial Clínico.</p>
          <?php else: ?>
            <?php foreach ($historial_paciente as $h): ?>
              <article class="report-item">
                <div class="report-item-header">
                  <div>
                    <span class="report-type-pill"><?= htmlspecialchars($h['categoriaHistorial'] ?? 'Historial Clínico') ?></span>
                    <?php if (!empty($h['grupoSanguineo']) && $h['grupoSanguineo'] !== 'No especificado'): ?>
                      <span class="blood-pill">Grupo: <?= htmlspecialchars($h['grupoSanguineo']) ?></span>
                    <?php endif; ?>
                  </div>
                  <span class="report-date"><?= htmlspecialchars($h['fechaLegible'] ?? '') ?></span>
                </div>

                <h4><?= htmlspecialchars($h['titulo'] ?? 'Sin título') ?></h4>
                <p><strong>Descripción:</strong> <?= htmlspecialchars($h['diagnostico'] ?? '') ?></p>

                <?php if (!empty($h['tratamiento'])): ?>
                  <p><strong>Pauta / Medicación:</strong> <?= htmlspecialchars($h['tratamiento']) ?></p>
                <?php endif; ?>

                <?php if (!empty($h['adjuntoUri']) && str_starts_with($h['adjuntoUri'], 'data:image/')): ?>
                  <a href="<?= htmlspecialchars($h['adjuntoUri']) ?>" target="_blank">
                    <img src="<?= htmlspecialchars($h['adjuntoUri']) ?>" class="report-attachment" alt="Documento clínico adjunto" />
                  </a>
                <?php endif; ?>

                <div class="hint" style="margin-top: 8px;">
                  Registrado por: <strong><?= htmlspecialchars($h['facultativoNombre'] ?? 'Facultativo SEM') ?></strong>
                </div>
              </article>
            <?php endforeach; ?>
          <?php endif; ?>
        </section>
      </div>
    <?php endif; ?>
  </main>

  <footer>
    <strong>CSOnline — Panel Médico</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    function bindImageToDataUri(fileInputId, hiddenInputId, previewImgId, maxWidth) {
      const fileInput = document.getElementById(fileInputId);
      const hiddenInput = document.getElementById(hiddenInputId);
      const previewImg = document.getElementById(previewImgId);

      if (!fileInput || !hiddenInput) return;

      fileInput.addEventListener('change', function (e) {
        const file = e.target.files[0];
        if (!file) return;

        const reader = new FileReader();
        reader.onload = function (event) {
          const img = new Image();
          img.onload = function () {
            let width = img.width;
            let height = img.height;

            if (width > maxWidth) {
              height = Math.round((height * maxWidth) / width);
              width = maxWidth;
            }

            const canvas = document.createElement('canvas');
            canvas.width = width;
            canvas.height = height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0, width, height);

            const dataUri = canvas.toDataURL('image/jpeg', 0.78);
            hiddenInput.value = dataUri;
            if (previewImg) {
              previewImg.src = dataUri;
              previewImg.style.display = 'block';
            }
          };
          img.src = event.target.result;
        };
        reader.readAsDataURL(file);
      });
    }

    bindImageToDataUri('dniFile', 'imagen_dni_uri', 'dniPreview', 800);
    bindImageToDataUri('adjuntoFile', 'adjunto_uri', 'adjuntoPreview', 900);
  </script>
</body>
</html>
