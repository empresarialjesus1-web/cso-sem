<?php
session_start();

// Verificar que el usuario haya iniciado sesión con Discord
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

// ==========================================
// 1. COMPROBAR SI YA EXISTE EN "Ciudadanos"
// ==========================================
$doc_path = '/Ciudadanos/' . rawurlencode($discord_id);
$check_res = firestore_request('GET', $doc_path);

if ($check_res['status'] === 200 && !empty($check_res['data']['fields'])) {
    $_SESSION['ciudadano_perfil'] = parse_firestore_fields($check_res['data']['fields']);
    header('Location: inicioMain.php');
    exit;
}

$error_msg = null;

// ==========================================
// 2. PROCESAR FORMULARIO DE ALTA (POST)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nombre         = trim($_POST['nombre'] ?? '');
    $apellidos      = trim($_POST['apellidos'] ?? '');
    $dni_nie        = strtoupper(trim($_POST['dni_nie'] ?? ''));
    $f_nacimiento   = trim($_POST['f_nacimiento'] ?? '');
    $sexo           = trim($_POST['sexo'] ?? '');
    $imagen_dni_uri = trim($_POST['imagen_dni_uri'] ?? '');
    $alta_ss        = ($_POST['alta_ss'] ?? '') === 'Si' ? 'Si' : 'No';

    if ($nombre === '' || $apellidos === '' || $dni_nie === '' || $f_nacimiento === '' || $sexo === '') {
        $error_msg = 'Por favor, rellena todos los campos obligatorios de tu ficha de personaje.';
    } elseif ($imagen_dni_uri === '' || !str_starts_with($imagen_dni_uri, 'data:image/')) {
        $error_msg = 'Debes adjuntar una imagen válida del DNI de tu personaje.';
    } elseif (strlen($imagen_dni_uri) > 950000) {
        $error_msg = 'La imagen del DNI es demasiado pesada incluso tras comprimirla. Prueba con otra captura más ligera.';
    } else {
        $payload = [
            'fields' => [
                'discordId'     => ['stringValue' => (string) $discord_id],
                'discordUser'   => ['stringValue' => (string) ($usuario['nick'] ?: $usuario['username'])],
                'nombre'        => ['stringValue' => $nombre],
                'apellidos'     => ['stringValue' => $apellidos],
                'dniNie'        => ['stringValue' => $dni_nie],
                'fNacimiento'   => ['stringValue' => $f_nacimiento],
                'sexo'          => ['stringValue' => $sexo],
                'imagenDni'     => ['stringValue' => $imagen_dni_uri],
                'altaSegSocial' => ['stringValue' => $alta_ss],
                'fechaAlta'     => ['stringValue' => gmdate('Y-m-d\TH:i:s\Z')],
            ]
        ];

        $save_res = firestore_request('PATCH', $doc_path, $payload);

        if ($save_res['status'] === 200) {
            $_SESSION['ciudadano_perfil'] = parse_firestore_fields($payload['fields']);
            header('Location: inicioMain.php');
            exit;
        } else {
            $api_err = $save_res['data']['error']['message'] ?? 'Error desconocido al guardar en Firestore.';
            $error_msg = 'No se pudo completar el alta en CSOnline: ' . $api_err;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Alta Ciudadanía - CSOnline | SEM Cataluña Roleplay</title>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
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
      padding: 8px 16px;
      font-size: 0.85rem;
      font-weight: 600;
    }

    .rp-banner span {
      background-color: var(--accent);
      color: #fff;
      padding: 2px 8px;
      border-radius: 4px;
      margin-left: 6px;
      font-size: 0.75rem;
      text-transform: uppercase;
    }

    header {
      background-color: var(--card-bg);
      border-bottom: 3px solid var(--primary);
      padding: 16px 32px;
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
      font-size: 1.2rem;
      padding: 10px 14px;
      border-radius: 8px;
    }

    .brand-titles h1 {
      font-size: 1.3rem;
      color: var(--primary-dark);
    }

    .brand-titles p {
      font-size: 0.88rem;
      color: var(--muted);
    }

    .user-bar {
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .user-chip {
      display: flex;
      align-items: center;
      gap: 10px;
      background: #e6f4f1;
      border: 1px solid #bce3db;
      padding: 6px 14px;
      border-radius: 999px;
      font-size: 0.9rem;
      font-weight: 600;
      color: var(--primary-dark);
    }

    .user-chip img {
      width: 28px;
      height: 28px;
      border-radius: 50%;
    }

    .btn-back {
      text-decoration: none;
      font-size: 0.85rem;
      color: var(--primary-dark);
      border: 1px solid var(--border);
      background: #ffffff;
      padding: 6px 12px;
      border-radius: 6px;
      font-weight: 600;
    }

    main {
      flex: 1;
      max-width: 760px;
      width: 100%;
      margin: 34px auto;
      padding: 0 20px;
    }

    .form-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-top: 4px solid var(--primary);
      border-radius: 12px;
      padding: 32px;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
    }

    .form-card h2 {
      font-size: 1.5rem;
      color: var(--primary-dark);
      margin-bottom: 8px;
    }

    .rp-notice {
      background: #fffbeb;
      border: 1px solid #fde68a;
      color: #92400e;
      padding: 12px 16px;
      border-radius: 8px;
      font-size: 0.9rem;
      line-height: 1.45;
      margin-bottom: 24px;
    }

    .alert-error {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 12px 16px;
      border-radius: 8px;
      font-size: 0.9rem;
      margin-bottom: 20px;
    }

    .grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 18px;
    }

    @media (max-width: 620px) {
      .grid-2 {
        grid-template-columns: 1fr;
      }
    }

    .form-group {
      margin-bottom: 18px;
    }

    label {
      display: block;
      font-weight: 600;
      font-size: 0.92rem;
      margin-bottom: 6px;
      color: var(--text);
    }

    input[type="text"],
    input[type="date"],
    select {
      width: 100%;
      padding: 11px 13px;
      border: 1px solid var(--border);
      border-radius: 8px;
      font-size: 0.95rem;
      background: #ffffff;
      color: var(--text);
    }

    input:focus,
    select:focus {
      outline: none;
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(0, 102, 94, 0.12);
    }

    .radio-group {
      display: flex;
      gap: 20px;
      padding-top: 6px;
    }

    .radio-option {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-weight: 500;
      cursor: pointer;
    }

    .file-box {
      border: 1.5px dashed #9fb3c8;
      border-radius: 8px;
      padding: 16px;
      background: #f8fafc;
    }

    .preview-wrap {
      margin-top: 12px;
      display: none;
    }

    .preview-wrap img {
      max-width: 260px;
      max-height: 160px;
      border-radius: 6px;
      border: 1px solid var(--border);
      display: block;
    }

    .hint {
      font-size: 0.8rem;
      color: var(--muted);
      margin-top: 4px;
    }

    .btn-submit {
      width: 100%;
      padding: 14px;
      background-color: var(--primary);
      color: #ffffff;
      border: none;
      border-radius: 8px;
      font-size: 1.05rem;
      font-weight: 700;
      cursor: pointer;
      margin-top: 8px;
      transition: background-color 0.2s ease;
    }

    .btn-submit:hover {
      background-color: var(--primary-dark);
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

  <header>
    <div class="brand">
      <div class="brand-badge">CSOnline</div>
      <div class="brand-titles">
        <h1>Centro de Salud Online</h1>
        <p>SEM de Cataluña &bull; Cataluña ROLEPLAY</p>
      </div>
    </div>

    <div class="user-bar">
      <div class="user-chip">
        <?php if (!empty($usuario['avatar'])): ?>
          <img src="https://cdn.discordapp.com/avatars/<?= htmlspecialchars($usuario['id']) ?>/<?= htmlspecialchars($usuario['avatar']) ?>.png" alt="Avatar" />
        <?php endif; ?>
        <span><?= htmlspecialchars($usuario['nick'] ?: $usuario['username']) ?></span>
      </div>
      <a class="btn-back" href="../index.php">Volver</a>
    </div>
  </header>

  <main>
    <div class="form-card">
      <h2>Alta de Perfil en CSOnline</h2>
      <div class="rp-notice">
        <strong>Aviso importante (Cataluña ROLEPLAY):</strong> No se ha encontrado ninguna ficha sanitaria vinculada a tu cuenta. Completa tu registro usando <strong>únicamente los datos ficticios de tu personaje en Roleplay</strong> (nunca datos reales).
      </div>

      <?php if ($error_msg): ?>
        <div class="alert-error"><?= htmlspecialchars($error_msg) ?></div>
      <?php endif; ?>

      <form method="POST" id="altaForm">
        <div class="grid-2">
          <div class="form-group">
            <label for="nombre">Nombre (RP):</label>
            <input type="text" id="nombre" name="nombre" placeholder="Ej. Marc" value="<?= htmlspecialchars($_POST['nombre'] ?? '') ?>" required />
          </div>

          <div class="form-group">
            <label for="apellidos">Apellidos (RP):</label>
            <input type="text" id="apellidos" name="apellidos" placeholder="Ej. Puig i Ferrer" value="<?= htmlspecialchars($_POST['apellidos'] ?? '') ?>" required />
          </div>
        </div>

        <div class="grid-2">
          <div class="form-group">
            <label for="dni_nie">DNI / NIE (RP):</label>
            <input type="text" id="dni_nie" name="dni_nie" placeholder="Ej. 47891234X" value="<?= htmlspecialchars($_POST['dni_nie'] ?? '') ?>" required />
          </div>

          <div class="form-group">
            <label for="f_nacimiento">F. Nacimiento (RP):</label>
            <input type="date" id="f_nacimiento" name="f_nacimiento" value="<?= htmlspecialchars($_POST['f_nacimiento'] ?? '') ?>" required />
          </div>
        </div>

        <div class="grid-2">
          <div class="form-group">
            <label for="sexo">Sexo:</label>
            <select id="sexo" name="sexo" required>
              <option value="">Selecciona una opción...</option>
              <option value="Hombre" <?= (($_POST['sexo'] ?? '') === 'Hombre') ? 'selected' : '' ?>>Hombre</option>
              <option value="Mujer" <?= (($_POST['sexo'] ?? '') === 'Mujer') ? 'selected' : '' ?>>Mujer</option>
              <option value="No binario" <?= (($_POST['sexo'] ?? '') === 'No binario') ? 'selected' : '' ?>>No binario</option>
            </select>
          </div>

          <div class="form-group">
            <label>¿Alta en S. Social?</label>
            <div class="radio-group">
              <label class="radio-option">
                <input type="radio" name="alta_ss" value="Si" <?= (($_POST['alta_ss'] ?? 'Si') === 'Si') ? 'checked' : '' ?> required />
                Sí
              </label>
              <label class="radio-option">
                <input type="radio" name="alta_ss" value="No" <?= (($_POST['alta_ss'] ?? '') === 'No') ? 'checked' : '' ?> required />
                No
              </label>
            </div>
          </div>
        </div>

        <div class="form-group">
          <label for="dni_file">Imagen del DNI (RP):</label>
          <div class="file-box">
            <input type="file" id="dni_file" accept="image/*" required />
            <p class="hint">Sube una captura del documento de identidad de tu personaje en el servidor. Se guardará como Data URI.</p>
            <div class="preview-wrap" id="previewWrap">
              <img id="dniPreview" alt="Vista previa DNI RP" />
            </div>
          </div>
          <input type="hidden" name="imagen_dni_uri" id="imagen_dni_uri" value="<?= htmlspecialchars($_POST['imagen_dni_uri'] ?? '') ?>" />
        </div>

        <button type="submit" class="btn-submit" id="submitBtn">Completar alta y acceder a CSOnline</button>
      </form>
    </div>
  </main>

  <footer>
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

  <script>
    const fileInput = document.getElementById('dni_file');
    const hiddenUri = document.getElementById('imagen_dni_uri');
    const previewWrap = document.getElementById('previewWrap');
    const previewImg = document.getElementById('dniPreview');

    // Si ya había un Data URI tras un error de validación, restaurar vista previa
    if (hiddenUri.value.startsWith('data:image/')) {
      previewImg.src = hiddenUri.value;
      previewWrap.style.display = 'block';
      fileInput.removeAttribute('required');
    }

    fileInput.addEventListener('change', function (e) {
      const file = e.target.files[0];
      if (!file) return;

      const reader = new FileReader();
      reader.onload = function (event) {
        const img = new Image();
        img.onload = function () {
          // Redimensionar y comprimir a JPEG para mantener el Data URI ligero en Firestore
          const maxWidth = 800;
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
          hiddenUri.value = dataUri;
          previewImg.src = dataUri;
          previewWrap.style.display = 'block';
        };
        img.src = event.target.result;
      };
      reader.readAsDataURL(file);
    });
  </script>
</body>
</html>
