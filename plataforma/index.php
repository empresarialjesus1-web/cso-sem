<?php
session_start();

// ==========================================
// CONFIGURACIÓN DISCORD OAUTH2 Y BOT
// ==========================================
define('CLIENT_ID', '1526580183430074398');
define('CLIENT_SECRET', 'MTUyNjU4MDE4MzQzMDA3NDM5OA.GVhOQy.Gk82_pgx7zspwmMHah4eq3tup4nMtChA2lxeNk'); // Obtener en Developer Portal -> OAuth2 -> General
define('BOT_TOKEN', 'MTUyNjU4MDE4MzQzMDA3NDM5OA.GVhOQy.Gk82_pgx7zspwmMHah4eq3tup4nMtChA2lxeNk');
define('GUILD_ID', '1576216043041329312');
define('ROL_MEDICO_ID', '1576216043091927161');
define('REDIRECT_URI', 'https://cso-sem.onrender.com/plataforma/index.php');

$oauth_url = 'https://discord.com/oauth2/authorize?client_id=' . CLIENT_ID
    . '&response_type=code&redirect_uri=' . urlencode(REDIRECT_URI)
    . '&scope=identify+guilds';

// Cerrar sesión
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: ../index.html');
    exit;
}

// Función auxiliar para peticiones cURL a la API de Discord
function discord_api_request(string $url, array $headers = [], ?array $post_fields = null): array {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);

    if ($post_fields !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post_fields));
    }

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $http_code,
        'data'   => json_decode($response, true) ?? []
    ];
}

$error_msg = null;

// ==========================================
// PROCESAR CALLBACK DE DISCORD (?code=...)
// ==========================================
if (isset($_GET['code'])) {
    // 1. Intercambiar code por access_token
    $token_res = discord_api_request(
        'https://discord.com/api/v10/oauth2/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        [
            'client_id'     => CLIENT_ID,
            'client_secret' => CLIENT_SECRET,
            'grant_type'    => 'authorization_code',
            'code'          => $_GET['code'],
            'redirect_uri'  => REDIRECT_URI,
        ]
    );

    if ($token_res['status'] === 200 && !empty($token_res['data']['access_token'])) {
        $access_token = $token_res['data']['access_token'];

        // 2. Obtener datos básicos del usuario (/users/@me)
        $user_res = discord_api_request(
            'https://discord.com/api/v10/users/@me',
            ['Authorization: Bearer ' . $access_token]
        );

        if ($user_res['status'] === 200 && !empty($user_res['data']['id'])) {
            $user_data = $user_res['data'];
            $user_id   = $user_data['id'];

            // 3. Consultar miembro y roles en el servidor usando el Bot Token
            $member_res = discord_api_request(
                'https://discord.com/api/v10/guilds/' . GUILD_ID . '/members/' . $user_id,
                ['Authorization: Bot ' . BOT_TOKEN]
            );

            $roles = [];
            $in_guild = false;
            $nickname = null;

            if ($member_res['status'] === 200) {
                $in_guild = true;
                $roles    = $member_res['data']['roles'] ?? [];
                $nickname = $member_res['data']['nick'] ?? null;
            }

            $es_medico = in_array(ROL_MEDICO_ID, $roles, true);

            // Guardar en sesión y limpiar el ?code= de la URL
            $_SESSION['csonline_user'] = [
                'id'        => $user_id,
                'username'  => $user_data['global_name'] ?? $user_data['username'],
                'nick'      => $nickname,
                'avatar'    => $user_data['avatar'] ?? null,
                'in_guild'  => $in_guild,
                'es_medico' => $es_medico,
            ];

            header('Location: index.php');
            exit;
        } else {
            $error_msg = 'No se pudo obtener el perfil de usuario de Discord.';
        }
    } else {
        $error_msg = 'Error al validar el código de autorización con Discord. Revisa el CLIENT_SECRET o vuelve a iniciar sesión.';
    }
}

$usuario = $_SESSION['csonline_user'] ?? null;
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Plataforma CSOnline - Centro de Salud Online | SEM Cataluña Roleplay</title>
  <style>
    :root {
      --primary: #00665e;
      --primary-dark: #004c46;
      --medical: #0b5ed7;
      --medical-dark: #084298;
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

    .btn-logout {
      text-decoration: none;
      font-size: 0.85rem;
      color: #b91c1c;
      border: 1px solid #fecaca;
      background: #fef2f2;
      padding: 6px 12px;
      border-radius: 6px;
      font-weight: 600;
    }

    .btn-logout:hover {
      background: #fee2e2;
    }

    main {
      flex: 1;
      max-width: 960px;
      width: 100%;
      margin: 40px auto;
      padding: 0 20px;
    }

    .welcome-box {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 28px;
      margin-bottom: 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
    }

    .welcome-box h2 {
      font-size: 1.45rem;
      color: var(--primary-dark);
      margin-bottom: 6px;
    }

    .welcome-box p {
      color: var(--muted);
      font-size: 0.95rem;
    }

    .access-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
      gap: 24px;
    }

    .portal-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 28px 24px;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
      display: flex;
      flex-direction: column;
      justify-content: space-between;
    }

    .portal-card.medico {
      border-top: 4px solid var(--medical);
    }

    .portal-card.ciudadania {
      border-top: 4px solid var(--primary);
    }

    .portal-card .tag {
      display: inline-block;
      width: fit-content;
      font-size: 0.78rem;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 999px;
      margin-bottom: 12px;
      text-transform: uppercase;
    }

    .portal-card.medico .tag {
      background: #e7f1ff;
      color: var(--medical-dark);
    }

    .portal-card.ciudadania .tag {
      background: #e6f4f1;
      color: var(--primary-dark);
    }

    .portal-card h3 {
      font-size: 1.35rem;
      margin-bottom: 10px;
    }

    .portal-card p {
      font-size: 0.93rem;
      color: var(--muted);
      line-height: 1.5;
      margin-bottom: 22px;
    }

    .btn-enter {
      display: block;
      text-align: center;
      padding: 13px 18px;
      border-radius: 8px;
      color: #ffffff;
      text-decoration: none;
      font-weight: 700;
      font-size: 1rem;
      transition: background-color 0.2s ease;
    }

    .btn-enter.medico {
      background-color: var(--medical);
    }

    .btn-enter.medico:hover {
      background-color: var(--medical-dark);
    }

    .btn-enter.ciudadania {
      background-color: var(--primary);
    }

    .btn-enter.ciudadania:hover {
      background-color: var(--primary-dark);
    }

    .alert {
      background: #fef2f2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 18px 22px;
      border-radius: 10px;
      margin-bottom: 20px;
    }

    .alert a {
      display: inline-block;
      margin-top: 12px;
      background: var(--primary);
      color: #fff;
      padding: 10px 16px;
      border-radius: 6px;
      text-decoration: none;
      font-weight: 600;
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

    <?php if ($usuario): ?>
      <div class="user-bar">
        <div class="user-chip">
          <?php if (!empty($usuario['avatar'])): ?>
            <img src="https://cdn.discordapp.com/avatars/<?= htmlspecialchars($usuario['id']) ?>/<?= htmlspecialchars($usuario['avatar']) ?>.png" alt="Avatar" />
          <?php endif; ?>
          <span><?= htmlspecialchars($usuario['nick'] ?: $usuario['username']) ?></span>
        </div>
        <a class="btn-logout" href="?logout=1">Salir</a>
      </div>
    <?php endif; ?>
  </header>

  <main>
    <?php if ($error_msg): ?>
      <div class="alert">
        <strong>Error de autenticación:</strong> <?= htmlspecialchars($error_msg) ?><br>
        <a href="<?= htmlspecialchars($oauth_url) ?>">Reintentar identificación con Discord</a>
      </div>
    <?php elseif (!$usuario): ?>
      <div class="welcome-box">
        <h2>Sesión no iniciada</h2>
        <p style="margin-bottom: 16px;">Debes identificarte mediante Discord para acceder a <strong>Centro de Salud Online (CSOnline)</strong>.</p>
        <a class="btn-enter ciudadania" style="max-width: 300px;" href="<?= htmlspecialchars($oauth_url) ?>">Identificarse con Discord</a>
      </div>
    <?php else: ?>
      <div class="welcome-box">
        <h2>Bienvenido/a, <?= htmlspecialchars($usuario['nick'] ?: $usuario['username']) ?></h2>
        <p>Selecciona el portal al que deseas acceder dentro de <strong>CSOnline — SEM de Cataluña (Cataluña ROLEPLAY)</strong>.</p>
      </div>

      <div class="access-grid">
        <?php if ($usuario['es_medico']): ?>
          <div class="portal-card medico">
            <div>
              <span class="tag">Personal Autorizado SEM</span>
              <h3>Panel Médico</h3>
              <p>Acceso restringido a personal sanitario acreditado para gestión de historiales clínicos, partes de asistencia, triaje y unidades SEM.</p>
            </div>
            <a href="medico/index.php" class="btn-enter medico">Entrar al Panel Médico</a>
          </div>
        <?php endif; ?>

        <div class="portal-card ciudadania">
          <div>
            <span class="tag">Portal General</span>
            <h3>Acceso Ciudadanía</h3>
            <p>Consulta tu tarjeta sanitaria virtual, informes médicos, citas previas y avisos asistenciales en Cataluña ROLEPLAY.</p>
          </div>
          <a href="ciudadania/index.php" class="btn-enter ciudadania">Entrar a Acceso Ciudadanía</a>
        </div>
      </div>
    <?php endif; ?>
  </main>

  <footer>
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

</body>
</html>
