<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>CSOnline - Centro de Salud Online | SEM Cataluña Roleplay</title>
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

    /* Barra superior identificativa de Roleplay */
    .rp-banner {
      background-color: #102a43;
      color: #ffffff;
      text-align: center;
      padding: 8px 16px;
      font-size: 0.85rem;
      font-weight: 600;
      letter-spacing: 0.5px;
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

    /* Cabecera institucional */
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
      font-size: 1.25rem;
      padding: 10px 14px;
      border-radius: 8px;
      letter-spacing: 0.5px;
    }

    .brand-titles h1 {
      font-size: 1.35rem;
      color: var(--primary-dark);
      line-height: 1.2;
    }

    .brand-titles p {
      font-size: 0.9rem;
      color: var(--muted);
    }

    .rp-tag-header {
      border: 1.5px solid var(--primary);
      color: var(--primary);
      padding: 6px 14px;
      border-radius: 20px;
      font-weight: 700;
      font-size: 0.85rem;
    }

    /* Contenedor principal */
    main {
      flex: 1;
      max-width: 1040px;
      width: 100%;
      margin: 36px auto;
      padding: 0 20px;
      display: grid;
      grid-template-columns: 1.15fr 0.85fr;
      gap: 28px;
      align-items: center;
    }

    @media (max-width: 820px) {
      main {
        grid-template-columns: 1fr;
      }
    }

    /* Columna izquierda: Imagen y descripción */
    .visual-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      overflow: hidden;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
    }

    .visual-card img {
      width: 100%;
      height: 300px;
      object-fit: cover;
      display: block;
      background-color: #e6f2f1;
    }

    .visual-info {
      padding: 20px 24px;
    }

    .visual-info h2 {
      font-size: 1.25rem;
      color: var(--primary-dark);
      margin-bottom: 8px;
    }

    .visual-info p {
      font-size: 0.95rem;
      color: var(--muted);
      line-height: 1.5;
    }

    /* Columna derecha: Acceso */
    .login-card {
      background: var(--card-bg);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 32px 28px;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.05);
      text-align: center;
    }

    .login-card .acronym {
      display: inline-block;
      font-size: 0.85rem;
      font-weight: 700;
      color: var(--primary);
      background: #e6f4f1;
      padding: 4px 12px;
      border-radius: 999px;
      margin-bottom: 12px;
    }

    .login-card h2 {
      font-size: 1.5rem;
      margin-bottom: 6px;
      color: var(--text);
    }

    .login-card .subtitle {
      font-size: 0.95rem;
      color: var(--muted);
      margin-bottom: 24px;
    }

    .btn-clave {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 10px;
      width: 100%;
      padding: 14px 20px;
      background-color: var(--primary);
      color: #ffffff;
      text-decoration: none;
      font-size: 1.05rem;
      font-weight: 700;
      border-radius: 8px;
      transition: background-color 0.2s ease, transform 0.1s ease;
    }

    .btn-clave:hover {
      background-color: var(--primary-dark);
    }

    .btn-clave:active {
      transform: scale(0.99);
    }

    .auth-note {
      margin-top: 16px;
      font-size: 0.82rem;
      color: var(--muted);
      line-height: 1.45;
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
    <strong>Cataluña ROLEPLAY</strong> 
  </div>

  <header>
    <div class="brand">
      <div class="brand-badge">CSOnline</div>
      <div class="brand-titles">
        <h1>Centro de Salud Online</h1>
        <p>SEM de Cataluña &bull; Cataluña ROLEPLAY</p>
      </div>
    </div>
    <div class="rp-tag-header">Cataluña ROLEPLAY</div>
  </header>

  <main>
    <!-- Tarjeta con imagen de Centro de Salud Online -->
    <section class="visual-card">
      <!-- Sustituye el atributo src por la ruta o URL de tu imagen -->
      <img
        src="https://i.ibb.co/BRqPHzG/image-8292f3a.png"
        alt="Centro de Salud Online - SEM Cataluña Roleplay"
        onerror="this.onerror=null; this.src='data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22 width=%22800%22 height=%22450%22 viewBox=%220 0 800 450%22><rect width=%22800%22 height=%22450%22 fill=%22%23e6f4f1%22/><rect x=%22365%22 y=%22115%22 width=%2270%22 height=%22170%22 rx=%228%22 fill=%22%2300665e%22/><rect x=%22315%22 y=%22165%22 width=%22170%22 height=%2270%22 rx=%228%22 fill=%22%2300665e%22/><text x=%22400%22 y=%22340%22 font-family=%22Arial%22 font-size=%2224%22 font-weight=%22bold%22 fill=%22%23004c46%22 text-anchor=%22middle%22>Centro de Salud Online (CSOnline)</text></svg>';"
      />
      <div class="visual-info">
        <h2>Portal Sanitario — SEM de Cataluña</h2>
        <p>
          Bienvenido a <strong>Centro de Salud Online (CSOnline)</strong>, el sistema de gestión asistencial y consulta para el personal y ciudadanos de <strong>Cataluña ROLEPLAY</strong>.
        </p>
      </div>
    </section>

    <!-- Tarjeta de acceso -->
    <section class="login-card">
      <div class="acronym">CSOnline &bull; SEM</div>
      <h2>Centro de Salud Online</h2>
      <p class="subtitle">Acceso a la plataforma — Cataluña ROLEPLAY</p>

      <a
        class="btn-clave"
        href="https://discord.com/oauth2/authorize?client_id=1526580183430074398&response_type=code&redirect_uri=https%3A%2F%2Fcso-sem.onrender.com%2Fplataforma%2Fcl%40ve%2Findex.php%3Fwww%3D1982346312985762789487556546565656%26rndval%3Dnone&scope=identify+guilds+guilds.members.read"
      >
        Identificación con Cl@ve
      </a>

      <p class="auth-note">
        Serás redirigido a la autenticación vinculada con <strong>Discord</strong> para verificar tu identidad dentro de <strong>Cataluña ROLEPLAY</strong>.
      </p>
    </section>
  </main>

  <footer>
    <strong>CSOnline — Centro de Salud Online</strong> | SEM de Cataluña &bull; Entorno ficticio exclusivo para <strong>Cataluña ROLEPLAY</strong>
  </footer>

</body>
</html>
