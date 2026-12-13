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
        } elseif (isset($val['arrayValue']['values'])) {
            $arr = [];
            foreach ($val['arrayValue']['values'] as $item) {
                if (isset($item['stringValue'])) {
                    $arr[] = $item['stringValue'];
                }
            }
            $out[$key] = $arr;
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
      <title>Acceso Denegado - Panel Médico CSOnline</title>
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
        <p>No dispones del rol acreditado de personal sanitario en Discord para acceder al <strong>Panel Médico</strong> de CSOnline.</p>
        <a href="../index.php">Volver al selector de portal</a>
      </div>
    </body>
    </html>
    <?php
    exit;
}

// ==========================================
// 2. BUSCAR FACULTATIVO EN COLECCIÓN "usuarios"
// ==========================================
$user_query = [
    'structuredQuery' => [
        'from' => [
            ['collectionId' => 'usuarios']
        ],
        'where' => [
            'fieldFilter' => [
                'field' => ['fieldPath' => 'idDiscord'],
                'op'    => 'EQUAL',
                'value' => ['stringValue' => $discord_id]
            ]
        ],
        'limit' => 1
    ]
];

$facultativo_res = firestore_request('POST', ':runQuery', $user_query);
$facultativo     = null;
$facultativo_doc_id = null;

if ($facultativo_res['status'] === 200 && is_array($facultativo_res['data'])) {
    foreach ($facultativo_res['data'] as $row) {
        if (!empty($row['document']['fields']) && !empty($row['document']['name'])) {
            $facultativo = parse_firestore_fields($row['document']['fields']);
            $parts = explode('/', $row['document']['name']);
            $facultativo_doc_id = end($parts);
            break;
        }
    }
}

$flash_msg   = null;
$flash_error = null;

// ==========================================
// 3. ACTUALIZAR FOTO DE PERFIL EN "usuarios"
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_avatar') {
    $foto_uri = trim($_POST['foto_perfil_uri'] ?? '');

    if ($facultativo_doc_id === null) {
        $flash_error = 'Tu usuario de Discord aún no está dado de alta en la colección "usuarios".';
    } elseif ($foto_uri === '' || !str_starts_with($foto_uri, 'data:image/')) {
        $flash_error = 'La imagen seleccionada no es válida.';
    } elseif (strlen($foto_uri) > 450000) {
        $flash_error = 'La imagen es demasiado pesada. Intenta con otra fotografía.';
    } else {
        $patch_path = '/usuarios/' . rawurlencode($facultativo_doc_id) . '?updateMask.fieldPaths=fotoPerfil';
        $payload = [
            'fields' => [
                'fotoPerfil' => ['stringValue' => $foto_uri]
            ]
        ];

        $save_res = firestore_request('PATCH', $patch_path, $payload);

        if ($save_res['status'] === 200) {
            $facultativo['fotoPerfil'] = $foto_uri;
            $flash_msg = 'Foto de perfil del facultativo actualizada correctamente.';
        } else {
            $flash_error = 'No se pudo actualizar la foto de perfil en Firestore.';
        }
    }
}

// Datos a mostrar del facultativo
if ($facultativo) {
    $nombre_facultativo = trim(
        ($facultativo['nombre'] ?? '') . ' ' .
        ($facultativo['apellido1'] ?? '') . ' ' .
        ($facultativo['apellido2'] ?? '')
    );
    $dni_facultativo   = $facultativo['dni'] ?? '';
    $roles_internos    = $facultativo['roles'] ?? [];
    $foto_facultativo  = $facultativo['fotoPerfil'] ?? '';
    $_SESSION['medico_perfil'] = $facultativo;
    $_SESSION['medico_doc_id'] = $facultativo_doc_id;
} else {
    $nombre_facultativo = $usuario['nick'] ?: $usuario['username'];
    $dni_facultativo    = '';
    $roles_internos     = [];
    $foto_facultativo   = '';
}

// ==========================================
// 4. CONTAR CITAS EN ESTADO "pendiente"
// ==========================================
$citas_query = [
    'structuredQuery' => [
        'from' => [
            ['collectionId' => 'Citas']
        ],
        'where' => [
            'fieldFilter' => [
                'field' => ['fieldPath' => 'estado'],
                'op'    => 'EQUAL',
                'value' => ['stringValue' => 'pendiente']
            ]
        ]
    ]
];

$citas_res = firestore_request('POST', ':runQuery', $citas_query);
$citas_pendientes_count = 0;

if ($citas_res['status'] === 200 && is_array($citas_res['data'])) {
    foreach ($citas_res['data'] as $row) {
        if (!empty($row['document']['name'])) {
            $citas_pendientes_count++;
        }
    }
}

$hay_citas_pendientes = $citas_pendientes_count > 0;
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Panel Médico - CSOnline | SEM Cataluña Roleplay</title>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
      --medical: #0b5ed7;
      --medical-dark: #084298;
      --medical-soft: #e7f1ff;
      --danger: #dc2626;
      --danger-dark: #991b1b;
      --danger-soft: #fef2f2;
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

    /* Barra superior */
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

    .nav-actions {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .btn-nav {
      text-decoration: none;
      font-size: 0.85rem;
      padding: 7px 13px;
      border-radius: 6px;
      font-weight: 600;
      border: 1px solid var(--border);
      color: var(--text);
      background: #fff;
    }

    .btn-nav:hover {
      background: #f0f4f8;
    }

    .btn-nav.logout {
      color: #b91c1c;
      border-color: #fecaca;
      background: #fef2f2;
    }

    /* Contenedor Principal */
    main {
      flex: 1;
      max-width: 1120px;
      width: 100%;
      margin: 30px auto 44px;
      padding: 0 20px;
    }

    .alert-ok {
      background: #ecfdf5;
      border: 1px solid #a7f3d0;
      color: #065f46;
      padding: 12px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.92rem;
    }

    .alert-err {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 12px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.92rem;
    }

    .alert-warn {
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
      padding: 12px 16px;
      border-radius: 8px;
      margin-bottom: 20px;
      font-size: 0.9rem;
    }

    /* Tarjeta del Facultativo */
    .doctor-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--medical);
      border-radius: 12px;
      padding: 22px 26px;
      margin-bottom: 28px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 20px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .doctor-left {
      display: flex;
      align-items: center;
      gap: 20px;
      flex-wrap: wrap;
    }

    .avatar-container {
      position: relative;
      width: 84px;
      height: 84px;
      border-radius: 50%;
      overflow: hidden;
      border: 3px solid var(--medical-soft);
      background-color: #d9e2ec;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      flex-shrink: 0;
    }

    .avatar-container img {
      width: 100%;
      height: 100%;
      object-fit: cover;
      display: block;
    }

    .avatar-placeholder {
      width: 52px;
      height: 52px;
      fill: #829ab1;
    }

    .avatar-hover-badge {
      position: absolute;
      bottom: 0;
      left: 0;
      right: 0;
      background: rgba(16, 42, 67, 0.8);
      color: #ffffff;
      font-size: 0.68rem;
      font-weight: 700;
      text-align: center;
      padding: 3px 0;
      opacity: 0;
      transition: opacity 0.2s ease;
    }

    .avatar-container:hover .avatar-hover-badge {
      opacity: 1;
    }

    .doctor-details .role-eyebrow {
      display: inline-block;
      font-size: 0.75rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: var(--medical-dark);
      background: var(--medical-soft);
      padding: 3px 10px;
      border-radius: 999px;
      margin-bottom: 6px;
    }

    .doctor-details h2 {
      font-size: 1.45rem;
      color: var(--text);
      margin-bottom: 5px;
    }

    .doctor-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      align-items: center;
      font-size: 0.86rem;
      color: var(--muted);
    }

    .tag-unit {
      background: #f1f5f9;
      border: 1px solid #cbd5e1;
      color: #334155;
      font-weight: 700;
      padding: 2px 9px;
      border-radius: 6px;
      font-size: 0.78rem;
      text-transform: uppercase;
    }

    .btn-photo {
      background: var(--medical-soft);
      color: var(--medical-dark);
      border: 1px solid #b6d4fe;
      padding: 9px 15px;
      border-radius: 8px;
      font-size: 0.88rem;
      font-weight: 700;
      cursor: pointer;
      transition: background-color 0.2s ease;
    }

    .btn-photo:hover {
      background: #cfe2ff;
    }

    .btn-photo:disabled {
      opacity: 0.5;
      cursor: not-allowed;
    }

    /* Cuadrícula de Secciones Médicas */
    .modules-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
      gap: 24px;
    }

    .module-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--medical);
      border-radius: 12px;
      padding: 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      flex-direction: column;
    }

    /* Resaltado en ROJO cuando hay citas pendientes */
    .module-card.has-pending {
      border-color: #fca5a5;
      border-top: 4px solid var(--danger);
      background: linear-gradient(180deg, #fff5f5 0%, #ffffff 35%);
      box-shadow: 0 4px 16px rgba(220, 38, 38, 0.12);
    }

    .card-header-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 10px;
      margin-bottom: 14px;
      padding-bottom: 10px;
      border-bottom: 1px solid #eef2f6;
    }

    .module-card.has-pending .card-header-row {
      border-bottom-color: #fecaca;
    }

    .module-card h3 {
      font-size: 1.22rem;
      color: var(--medical-dark);
    }

    .module-card.has-pending h3 {
      color: var(--danger-dark);
    }

    .badge-pending-alert {
      background-color: var(--danger);
      color: #ffffff;
      font-size: 0.76rem;
      font-weight: 800;
      padding: 4px 10px;
      border-radius: 999px;
      text-transform: uppercase;
      letter-spacing: 0.3px;
      animation: pulseRed 2s infinite;
    }

    @keyframes pulseRed {
      0% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.5); }
      70% { box-shadow: 0 0 0 7px rgba(220, 38, 38, 0); }
      100% { box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); }
    }

    .module-links {
      list-style: none;
      display: flex;
      flex-direction: column;
      gap: 11px;
    }

    .module-links a {
      display: flex;
      justify-content: space-between;
      align-items: center;
      text-decoration: none;
      color: var(--text);
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      padding: 12px 15px;
      border-radius: 8px;
      font-weight: 600;
      font-size: 0.95rem;
      transition: all 0.15s ease;
    }

    .module-links a:hover {
      background: var(--medical-soft);
      border-color: var(--medical);
      color: var(--medical-dark);
    }

    .module-links a span.arrow {
      color: var(--medical);
      font-weight: 800;
    }

    /* Enlace resaltado en rojo para Aprobación de Citas */
    .module-links a.link-pending-red {
      background: var(--danger-soft);
      border-color: #f87171;
      color: var(--danger-dark);
      font-weight: 700;
    }

    .module-links a.link-pending-red:hover {
      background: #fee2e2;
      border-color: var(--danger);
    }

    .module-links a.link-pending-red span.arrow {
      color: var(--danger);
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
        <h1>Panel Médico — Centro de Salud Online</h1>
        <p>SEM de Cataluña &bull; Cataluña ROLEPLAY</p>
      </div>
    </div>

    <div class="nav-actions">
      <a href="../index.php" class="btn-nav">Cambiar portal</a>
      <a href="../index.php?logout=1" class="btn-nav logout">Cerrar sesión</a>
    </div>
  </header>

  <main>
    <?php if ($flash_msg): ?>
      <div class="alert-ok"><?= htmlspecialchars($flash_msg) ?></div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
      <div class="alert-err"><?= htmlspecialchars($flash_error) ?></div>
    <?php endif; ?>

    <?php if (!$facultativo): ?>
      <div class="alert-warn">
        <strong>Aviso:</strong> No se ha encontrado un documento vinculado a tu ID de Discord (<code><?= htmlspecialchars($discord_id) ?></code>) en la colección <code>usuarios</code>.
      </div>
    <?php endif; ?>

    <!-- Ficha del Facultativo -->
    <section class="doctor-card">
      <div class="doctor-left">
        <div
          class="avatar-container"
          <?php if ($facultativo): ?>
            onclick="document.getElementById('avatarInput').click()"
            title="Pulsa para cambiar tu foto de perfil"
          <?php endif; ?>
        >
          <?php if (!empty($foto_facultativo) && str_starts_with($foto_facultativo, 'data:image/')): ?>
            <img src="<?= htmlspecialchars($foto_facultativo) ?>" alt="Foto del facultativo" />
          <?php else: ?>
            <svg class="avatar-placeholder" viewBox="0 0 24 24" aria-hidden="true">
              <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/>
            </svg>
          <?php endif; ?>
          <?php if ($facultativo): ?>
            <span class="avatar-hover-badge">Cambiar</span>
          <?php endif; ?>
        </div>

        <div class="doctor-details">
          <span class="role-eyebrow">Personal Facultativo SEM</span>
          <h2><?= htmlspecialchars($nombre_facultativo) ?></h2>
          <div class="doctor-meta">
            <?php if ($dni_facultativo !== ''): ?>
              <span><strong>DNI / Colegiado:</strong> <?= htmlspecialchars($dni_facultativo) ?></span>
            <?php endif; ?>
            <?php if (!empty($roles_internos)): ?>
              <span>&bull;</span>
              <?php foreach ($roles_internos as $r): ?>
                <span class="tag-unit"><?= htmlspecialchars($r) ?></span>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div>
        <button
          type="button"
          class="btn-photo"
          onclick="document.getElementById('avatarInput').click()"
          <?= !$facultativo ? 'disabled' : '' ?>
        >
          <?= !empty($foto_facultativo) ? 'Cambiar foto de perfil' : 'Subir foto de perfil' ?>
        </button>
      </div>

      <form method="POST" id="avatarForm" style="display: none;">
        <input type="hidden" name="action" value="update_avatar" />
        <input type="hidden" name="foto_perfil_uri" id="foto_perfil_uri" />
        <input type="file" id="avatarInput" accept="image/*" />
      </form>
    </section>

    <!-- Secciones del Panel Médico -->
    <section class="modules-grid">
      <!-- 1. Información -->
      <article class="module-card">
        <div class="card-header-row">
          <h3>Información</h3>
        </div>
        <ul class="module-links">
          <li>
            <a href="adjuntar_urgencias.php">
              <span>Historial de Urgencias (Adjuntar)</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
          <li>
            <a href="adjuntar_historial.php">
              <span>Historial Clínico (Adjuntar)</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
        </ul>
      </article>

      <!-- 2. Incapacidad Temporal -->
      <article class="module-card">
        <div class="card-header-row">
          <h3>Incapacidad Temporal</h3>
        </div>
        <ul class="module-links">
          <li>
            <a href="nueva_incapacidad.php">
              <span>Crear una nueva incapacidad temporal</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
          <li>
            <a href="ver_it.php">
              <span>Ver I.T</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
        </ul>
      </article>

      <!-- 3. Citas Médicas (Resaltado en rojo si hay pendientes) -->
      <article class="module-card <?= $hay_citas_pendientes ? 'has-pending' : '' ?>">
        <div class="card-header-row">
          <h3>Citas Médicas</h3>
          <?php if ($hay_citas_pendientes): ?>
            <span class="badge-pending-alert">
              <?= $citas_pendientes_count ?> pendiente<?= $citas_pendientes_count > 1 ? 's' : '' ?>
            </span>
          <?php endif; ?>
        </div>
        <ul class="module-links">
          <li>
            <a href="aprobacion_citas.php" class="<?= $hay_citas_pendientes ? 'link-pending-red' : '' ?>">
              <span>
                Aprobación
                <?= $hay_citas_pendientes ? '(' . $citas_pendientes_count . ' nueva' . ($citas_pendientes_count > 1 ? 's' : '') . ')' : '' ?>
              </span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
        </ul>
      </article>
    </section>
  </main>

  <footer>
    <strong>CSOnline — Panel Médico</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const avatarInput = document.getElementById('avatarInput');
    const avatarUriInput = document.getElementById('foto_perfil_uri');
    const avatarForm = document.getElementById('avatarForm');

    if (avatarInput) {
      avatarInput.addEventListener('change', function (e) {
        const file = e.target.files[0];
        if (!file) return;

        const reader = new FileReader();
        reader.onload = function (event) {
          const img = new Image();
          img.onload = function () {
            const size = 256;
            const canvas = document.createElement('canvas');
            canvas.width = size;
            canvas.height = size;
            const ctx = canvas.getContext('2d');

            const minSide = Math.min(img.width, img.height);
            const sx = (img.width - minSide) / 2;
            const sy = (img.height - minSide) / 2;

            ctx.drawImage(img, sx, sy, minSide, minSide, 0, 0, size, size);

            avatarUriInput.value = canvas.toDataURL('image/jpeg', 0.82);
            avatarForm.submit();
          };
          img.src = event.target.result;
        };
        reader.readAsDataURL(file);
      });
    }
  </script>
</body>
</html>
