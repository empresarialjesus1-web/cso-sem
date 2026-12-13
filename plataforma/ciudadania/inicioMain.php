<?php
session_start();

// Verificar sesión activa de Discord y perfil ciudadano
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

$doc_path = '/Ciudadanos/' . rawurlencode($discord_id);

// Cargar perfil desde Firestore si no está en sesión o refrescar datos
if (empty($_SESSION['ciudadano_perfil'])) {
    $res = firestore_request('GET', $doc_path);
    if ($res['status'] === 200 && !empty($res['data']['fields'])) {
        $_SESSION['ciudadano_perfil'] = parse_firestore_fields($res['data']['fields']);
    } else {
        // Si no tiene ficha creada, redirigir al formulario de alta
        header('Location: index.php');
        exit;
    }
}

$flash_msg   = null;
$flash_error = null;

// ==========================================
// ACTUALIZAR FOTO DE PERFIL (DATA URI)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_avatar') {
    $foto_uri = trim($_POST['foto_perfil_uri'] ?? '');

    if ($foto_uri === '' || !str_starts_with($foto_uri, 'data:image/')) {
        $flash_error = 'La imagen seleccionada no es válida.';
    } elseif (strlen($foto_uri) > 450000) {
        $flash_error = 'La imagen es demasiado pesada. Intenta con otra fotografía.';
    } else {
        // PATCH parcial actualizando únicamente el campo fotoPerfil
        $patch_path = $doc_path . '?updateMask.fieldPaths=fotoPerfil';
        $payload = [
            'fields' => [
                'fotoPerfil' => ['stringValue' => $foto_uri]
            ]
        ];

        $save_res = firestore_request('PATCH', $patch_path, $payload);

        if ($save_res['status'] === 200) {
            $_SESSION['ciudadano_perfil']['fotoPerfil'] = $foto_uri;
            $flash_msg = 'Foto de perfil actualizada correctamente en tu ficha sanitaria.';
        } else {
            $flash_error = 'No se pudo guardar la foto de perfil en Firestore.';
        }
    }
}

$perfil      = $_SESSION['ciudadano_perfil'];
$nombre      = $perfil['nombre'] ?? 'Ciudadano/a';
$apellidos   = $perfil['apellidos'] ?? '';
$dni_nie     = $perfil['dniNie'] ?? '';
$alta_ss     = $perfil['altaSegSocial'] ?? 'No';
$foto_perfil = $perfil['fotoPerfil'] ?? '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Mi Espacio Ciudadano - CSOnline | SEM Cataluña Roleplay</title>
  <!-- Tipografía Outfit para el banner -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;600;700&display=swap" rel="stylesheet" />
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

    /* Franja superior Roleplay */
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

    /* Barra institucional */
    header.top-nav {
      background-color: var(--card-bg);
      border-bottom: 3px solid var(--primary);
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
      background-color: var(--primary);
      color: #ffffff;
      font-weight: 800;
      font-size: 1.15rem;
      padding: 9px 13px;
      border-radius: 8px;
    }

    .brand-titles h1 {
      font-size: 1.25rem;
      color: var(--primary-dark);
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

    /* ==========================================
       BANNER EN CABECERA (/imagenes/cso_incapacidad.png)
       ========================================== */
    .hero-banner-wrapper {
      background-color: #ffffff;
      border-bottom: 1px solid var(--border);
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.03);
    }

    .hero-banner {
      max-width: 1140px;
      margin: 0 auto;
      position: relative;
      background-color: #ffffff;
      overflow: hidden;
      min-height: 210px;
      display: flex;
      align-items: center;
    }

    .hero-banner img {
      width: 100%;
      height: auto;
      max-height: 280px;
      object-fit: cover;
      object-position: left center;
      display: block;
    }

    /* Texto superpuesto en el espacio en blanco de la derecha en Outfit */
    .hero-banner-overlay {
      position: absolute;
      top: 0;
      right: 0;
      bottom: 0;
      width: 44%;
      display: flex;
      flex-direction: column;
      justify-content: center;
      align-items: flex-start;
      padding: 20px 36px 20px 16px;
      background: linear-gradient(90deg, rgba(255,255,255,0) 0%, rgba(255,255,255,0.94) 18%, rgba(255,255,255,1) 35%);
    }

    .hero-banner-overlay h2 {
      font-family: 'Outfit', sans-serif;
      font-weight: 700;
      font-size: 1.55rem;
      line-height: 1.25;
      color: #004c46;
      margin-bottom: 12px;
    }

    .hero-banner-btn {
      font-family: 'Outfit', sans-serif;
      font-weight: 600;
      font-size: 0.92rem;
      background-color: var(--primary);
      color: #ffffff;
      border: none;
      padding: 9px 18px;
      border-radius: 999px;
      cursor: pointer;
      transition: background-color 0.2s ease;
    }

    .hero-banner-btn:hover {
      background-color: var(--primary-dark);
    }

    @media (max-width: 860px) {
      .hero-banner {
        flex-direction: column;
      }
      .hero-banner img {
        max-height: 180px;
      }
      .hero-banner-overlay {
        position: static;
        width: 100%;
        padding: 18px 24px;
        background: #ffffff;
        border-top: 1px solid var(--border);
      }
      .hero-banner-overlay h2 {
        font-size: 1.3rem;
      }
    }

    /* Contenedor Principal */
    main {
      flex: 1;
      max-width: 1140px;
      width: 100%;
      margin: 28px auto 40px;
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

    /* Tarjeta de Perfil Ciudadano */
    .profile-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-left: 5px solid var(--primary);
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

    .profile-left {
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
      border: 3px solid var(--primary-soft);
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

    /* Monigote gris por defecto */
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
      background: rgba(16, 42, 67, 0.78);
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

    .profile-details h2 {
      font-size: 1.45rem;
      color: var(--text);
      margin-bottom: 4px;
    }

    .profile-meta {
      display: flex;
      flex-wrap: wrap;
      gap: 10px;
      align-items: center;
      font-size: 0.88rem;
      color: var(--muted);
    }

    .badge-ss {
      background: var(--primary-soft);
      color: var(--primary-dark);
      font-weight: 700;
      padding: 3px 10px;
      border-radius: 999px;
      font-size: 0.8rem;
    }

    .btn-photo {
      background: var(--primary-soft);
      color: var(--primary-dark);
      border: 1px solid #bce3db;
      padding: 9px 15px;
      border-radius: 8px;
      font-size: 0.88rem;
      font-weight: 700;
      cursor: pointer;
      transition: background-color 0.2s ease;
    }

    .btn-photo:hover {
      background: #d0ebe5;
    }

    /* Cuadrícula de Módulos CSOnline */
    .modules-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
      gap: 22px;
    }

    .module-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--primary);
      border-radius: 12px;
      padding: 22px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      flex-direction: column;
    }

    .module-card.disabled-card {
      border-top-color: #9fb3c8;
      background: #f8fafc;
    }

    .module-card h3 {
      font-size: 1.2rem;
      color: var(--primary-dark);
      margin-bottom: 14px;
      padding-bottom: 10px;
      border-bottom: 1px solid #eef2f6;
    }

    .module-card.disabled-card h3 {
      color: #627d98;
    }

    .module-links {
      list-style: none;
      display: flex;
      flex-direction: column;
      gap: 10px;
    }

    .module-links a {
      display: flex;
      justify-content: space-between;
      align-items: center;
      text-decoration: none;
      color: var(--text);
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      padding: 11px 14px;
      border-radius: 8px;
      font-weight: 600;
      font-size: 0.94rem;
      transition: all 0.15s ease;
    }

    .module-links a:hover {
      background: var(--primary-soft);
      border-color: var(--primary);
      color: var(--primary-dark);
    }

    .module-links a span.arrow {
      color: var(--primary);
      font-weight: 800;
    }

    .unavailable-box {
      background: #eef2f6;
      border: 1px dashed #bcccdc;
      color: #627d98;
      padding: 14px;
      border-radius: 8px;
      font-size: 0.9rem;
      font-style: italic;
    }

    /* Modal informativo de Incapacidad Temporal */
    .modal-backdrop {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(16, 42, 67, 0.55);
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
      padding: 26px;
      box-shadow: 0 12px 30px rgba(0, 0, 0, 0.18);
    }

    .modal-box h3 {
      font-family: 'Outfit', sans-serif;
      color: var(--primary-dark);
      font-size: 1.35rem;
      margin-bottom: 12px;
    }

    .modal-box p, .modal-box li {
      font-size: 0.93rem;
      color: var(--muted);
      line-height: 1.5;
    }

    .modal-box ul {
      margin: 10px 0 18px 20px;
    }

    .modal-close {
      background: var(--primary);
      color: #fff;
      border: none;
      padding: 10px 18px;
      border-radius: 8px;
      font-weight: 700;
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

  <!-- Barra de navegación -->
  <header class="top-nav">
    <div class="brand">
      <div class="brand-badge">CSOnline</div>
      <div class="brand-titles">
        <h1>Centro de Salud Online</h1>
        <p>SEM de Cataluña &bull; Cataluña ROLEPLAY</p>
      </div>
    </div>

    <div class="nav-actions">
      <a href="../index.php" class="btn-nav">Cambiar portal</a>
      <a href="../index.php?logout=1" class="btn-nav logout">Cerrar sesión</a>
    </div>
  </header>

  <!-- Banner superior con texto en Outfit sobre el espacio blanco de la derecha -->
  <section class="hero-banner-wrapper">
    <div class="hero-banner">
      <img src="/imagenes/cso_incapacidad.png" alt="Consulta médica CSOnline" />
      <div class="hero-banner-overlay">
        <h2>¿Sabes que debes hacer ante una incapacidad temporal?</h2>
        <button type="button" class="hero-banner-btn" onclick="document.getElementById('modalIncapacidad').classList.add('open')">
          Consultar información
        </button>
      </div>
    </div>
  </section>

  <main>
    <?php if ($flash_msg): ?>
      <div class="alert-ok"><?= htmlspecialchars($flash_msg) ?></div>
    <?php endif; ?>

    <?php if ($flash_error): ?>
      <div class="alert-err"><?= htmlspecialchars($flash_error) ?></div>
    <?php endif; ?>

    <!-- Ficha superior del Ciudadano -->
    <section class="profile-card">
      <div class="profile-left">
        <div class="avatar-container" onclick="document.getElementById('avatarInput').click()" title="Pulsa para cambiar tu foto de perfil">
          <?php if (!empty($foto_perfil) && str_starts_with($foto_perfil, 'data:image/')): ?>
            <img src="<?= htmlspecialchars($foto_perfil) ?>" alt="Foto de perfil" />
          <?php else: ?>
            <!-- Monigote gris por defecto -->
            <svg class="avatar-placeholder" viewBox="0 0 24 24" aria-hidden="true">
              <path d="M12 12c2.76 0 5-2.24 5-5s-2.24-5-5-5-5 2.24-5 5 2.24 5 5 5zm0 2c-3.33 0-10 1.67-10 5v3h20v-3c0-3.33-6.67-5-10-5z"/>
            </svg>
          <?php endif; ?>
          <span class="avatar-hover-badge">Cambiar</span>
        </div>

        <div class="profile-details">
          <h2><?= htmlspecialchars($nombre . ' ' . $apellidos) ?></h2>
          <div class="profile-meta">
            <span><strong>DNI/NIE:</strong> <?= htmlspecialchars($dni_nie) ?></span>
            <span>&bull;</span>
            <span class="badge-ss">Alta S. Social: <?= htmlspecialchars($alta_ss) ?></span>
          </div>
        </div>
      </div>

      <div>
        <button type="button" class="btn-photo" onclick="document.getElementById('avatarInput').click()">
          <?= !empty($foto_perfil) ? 'Cambiar foto de perfil' : 'Subir foto de perfil' ?>
        </button>
      </div>

      <!-- Formulario oculto para subir foto en Data URI -->
      <form method="POST" id="avatarForm" style="display: none;">
        <input type="hidden" name="action" value="update_avatar" />
        <input type="hidden" name="foto_perfil_uri" id="foto_perfil_uri" />
        <input type="file" id="avatarInput" accept="image/*" />
      </form>
    </section>

    <!-- Secciones del Portal Ciudadano -->
    <section class="modules-grid">
      <!-- 1. Incapacidad Temporal -->
      <article class="module-card">
        <h3>Incapacidad Temporal</h3>
        <ul class="module-links">
          <li>
            <a href="incapacidad_estado.php">
              <span>Estado</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
        </ul>
      </article>

      <!-- 2. Citas -->
      <article class="module-card">
        <h3>Citas</h3>
        <ul class="module-links">
          <li>
            <a href="mis_citas.php">
              <span>Mis Citas</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
          <li>
            <a href="solicitar_cita.php">
              <span>Solicitar Cita</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
        </ul>
      </article>

      <!-- 3. Informes -->
      <article class="module-card">
        <h3>Informes</h3>
        <ul class="module-links">
          <li>
            <a href="informes_urgencias.php">
              <span>Informes de Urgencias</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
          <li>
            <a href="informes_salud.php">
              <span>Informes de Salud</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
          <li>
            <a href="historiales_clinicos.php">
              <span>Historiales Clínicos</span>
              <span class="arrow">&rarr;</span>
            </a>
          </li>
        </ul>
      </article>

      <!-- 4. Laboratorio -->
      <article class="module-card disabled-card">
        <h3>Laboratorio</h3>
        <div class="unavailable-box">
          Esta opción todavía no está disponible
        </div>
      </article>
    </section>
  </main>

  <!-- Modal guía Incapacidad Temporal -->
  <div class="modal-backdrop" id="modalIncapacidad" onclick="if(event.target===this)this.classList.remove('open')">
    <div class="modal-box">
      <h3>¿Qué debes hacer ante una incapacidad temporal?</h3>
      <p>En <strong>Cataluña ROLEPLAY</strong>, si tu personaje sufre una lesión o enfermedad que le impide desempeñar su actividad laboral:</p>
      <ul>
        <li>Acude a un centro sanitario o solicita valoración por personal facultativo del <strong>SEM / Salud</strong>.</li>
        <li>El médico emitirá el parte de baja correspondiente en tu historial.</li>
        <li>Podrás consultar el estado vigente y la fecha de revisión desde el apartado <strong>Incapacidad Temporal &rarr; Estado</strong>.</li>
      </ul>
      <button type="button" class="modal-close" onclick="document.getElementById('modalIncapacidad').classList.remove('open')">Entendido</button>
    </div>
  </div>

  <footer>
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const avatarInput = document.getElementById('avatarInput');
    const avatarUriInput = document.getElementById('foto_perfil_uri');
    const avatarForm = document.getElementById('avatarForm');

    avatarInput.addEventListener('change', function (e) {
      const file = e.target.files[0];
      if (!file) return;

      const reader = new FileReader();
      reader.onload = function (event) {
        const img = new Image();
        img.onload = function () {
          // Recorte cuadrado centrado y compresión a 256x256 JPEG para Data URI ligero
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
  </script>
</body>
</html>
