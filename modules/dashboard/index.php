<?php
// ============================================================
//  DASHBOARD AUTONOME — Aucune dépendance externe
//  Fichier : modules/dashboard/index.php
// ============================================================

session_name('NZIP_SESS');
session_start();

$BASE = 'http://nzip:8080';

// Protection : pas de session → login
if (empty($_SESSION['user_id'])) {
  header('Location: ' . $BASE . '/modules/auth/login.php');
  exit;
}

$nom  = htmlspecialchars($_SESSION['user_nom']   ?? 'Admin');
$role = htmlspecialchars($_SESSION['role']        ?? '');
$email = htmlspecialchars($_SESSION['user_email']  ?? '');
?>
<!DOCTYPE html>
<html lang="fr">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Tableau de bord — NZIP INDUSTRY GC</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
  <style>
    :root {
      --spice: #C8571B;
      --earth: #2C1A0E;
      --gold: #D4A847
    }

    body {
      background: #F5F0EB;
      font-family: 'Segoe UI', sans-serif
    }

    .topbar {
      background: #fff;
      border-bottom: 1px solid #E2D0C0;
      padding: .75rem 1.5rem;
      display: flex;
      align-items: center;
      justify-content: space-between;
      position: sticky;
      top: 0;
      z-index: 10
    }

    .brand {
      font-weight: 700;
      color: var(--earth);
      font-size: 1.1rem
    }

    .brand span {
      color: var(--spice)
    }

    .main {
      max-width: 1100px;
      margin: 2rem auto;
      padding: 0 1rem
    }

    .welcome {
      background: linear-gradient(135deg, var(--spice), #8B3A12);
      color: #fff;
      border-radius: 14px;
      padding: 2rem;
      margin-bottom: 1.5rem
    }

    .welcome h1 {
      font-size: 1.6rem;
      margin: 0 0 .3rem
    }

    .welcome p {
      margin: 0;
      opacity: .85;
      font-size: .9rem
    }

    .kpi-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      gap: 1rem;
      margin-bottom: 1.5rem
    }

    .kpi {
      background: #fff;
      border-radius: 12px;
      padding: 1.2rem;
      border: 1px solid #E2D0C0;
      text-align: center
    }

    .kpi i {
      font-size: 1.8rem;
      display: block;
      margin-bottom: .4rem
    }

    .kpi-val {
      font-size: 1.4rem;
      font-weight: 700;
      color: var(--earth)
    }

    .kpi-lbl {
      font-size: .72rem;
      color: #9A7B6A;
      text-transform: uppercase;
      letter-spacing: .05em
    }

    .card-n {
      background: #fff;
      border-radius: 12px;
      border: 1px solid #E2D0C0
    }

    .card-hd {
      padding: .85rem 1rem;
      border-bottom: 1px solid #F5F0EB;
      font-weight: 500;
      font-size: .9rem;
      display: flex;
      align-items: center;
      gap: 8px
    }

    .card-bd {
      padding: 1rem
    }

    .logout-btn {
      background: none;
      border: 1px solid #E2D0C0;
      border-radius: 8px;
      padding: .35rem .9rem;
      font-size: .82rem;
      color: #666;
      cursor: pointer;
      text-decoration: none
    }

    .logout-btn:hover {
      background: #fef2f2;
      color: #DC2626;
      border-color: #fca5a5
    }

    .module-link {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      background: #FDF6EC;
      border: 1px solid #E2D0C0;
      border-radius: 8px;
      padding: .4rem .9rem;
      font-size: .82rem;
      color: #2C1A0E;
      text-decoration: none;
      margin: .2rem;
      transition: all .2s
    }

    .module-link:hover {
      background: rgba(200, 87, 27, .1);
      border-color: var(--spice);
      color: var(--spice)
    }
  </style>
</head>

<body>

  <div class="topbar">
    <div class="brand">NZIP <span>INDUSTRY</span> GC</div>
    <div class="d-flex align-items-center gap-3">
      <div style="font-size:.85rem;color:#666">
        <i class="bi bi-person-circle me-1"></i>
        <strong><?= $nom ?></strong> &nbsp;·&nbsp;
        <span style="color:var(--spice)"><?= $role ?></span>
      </div>
      <a href="<?= $BASE ?>/modules/auth/logout.php" class="logout-btn">
        <i class="bi bi-box-arrow-left me-1"></i>Déconnexion
      </a>
    </div>
  </div>

  <div class="main">
    <div class="welcome">
      <h1>👋 Bienvenue, <?= explode(' ', $nom)[0] ?> !</h1>
      <p><?= date('l d F Y') ?> &nbsp;·&nbsp; Connecté en tant que <strong><?= $role ?></strong></p>
    </div>

    <!-- KPIs -->
    <div class="kpi-grid">
      <div class="kpi"><i class="bi bi-graph-up" style="color:var(--spice)"></i>
        <div class="kpi-val">—</div>
        <div class="kpi-lbl">CA aujourd'hui</div>
      </div>
      <div class="kpi"><i class="bi bi-bag-check" style="color:#16A34A"></i>
        <div class="kpi-val">—</div>
        <div class="kpi-lbl">Ventes du jour</div>
      </div>
      <div class="kpi"><i class="bi bi-boxes" style="color:#D97706"></i>
        <div class="kpi-val">—</div>
        <div class="kpi-lbl">Alertes stock</div>
      </div>
      <div class="kpi"><i class="bi bi-people" style="color:#0284C7"></i>
        <div class="kpi-val">—</div>
        <div class="kpi-lbl">Présences</div>
      </div>
      <div class="kpi"><i class="bi bi-gear-wide-connected" style="color:#7C3AED"></i>
        <div class="kpi-val">—</div>
        <div class="kpi-lbl">Productions</div>
      </div>
      <div class="kpi"><i class="bi bi-safe2" style="color:var(--gold)"></i>
        <div class="kpi-val">—</div>
        <div class="kpi-lbl">Solde caisse</div>
      </div>
    </div>

    <!-- État système + Modules -->
    <div class="row g-3">
      <div class="col-md-5">
        <div class="card-n">
          <div class="card-hd"><i class="bi bi-check-circle-fill text-success"></i> Système</div>
          <div class="card-bd">
            <table class="table table-sm mb-0" style="font-size:.83rem">
              <tr>
                <td>Session</td>
                <td><span class="badge bg-success">Active</span></td>
              </tr>
              <tr>
                <td>Utilisateur</td>
                <td><?= $nom ?></td>
              </tr>
              <tr>
                <td>Email</td>
                <td><?= $email ?></td>
              </tr>
              <tr>
                <td>Rôle</td>
                <td><span class="badge" style="background:rgba(200,87,27,.15);color:var(--spice)"><?= $role ?></span></td>
              </tr>
              <tr>
                <td>PHP</td>
                <td><?= PHP_VERSION ?></td>
              </tr>
              <tr>
                <td>Connexion</td>
                <td><?= date('H:i:s', $_SESSION['login_time'] ?? time()) ?></td>
              </tr>
            </table>
          </div>
        </div>
      </div>
      <div class="col-md-7">
        <div class="card-n">
          <div class="card-hd"><i class="bi bi-grid text-primary"></i> Navigation rapide</div>
          <div class="card-bd">
            <?php
            $modules = [
              'stocks'     => ['bi-boxes', 'Stocks'],
              'production' => ['bi-gear-wide-connected', 'Production'],
              'commercial' => ['bi-cart3', 'Commercial'],
              'achats'     => ['bi-bag', 'Achats'],
              'rh'         => ['bi-people-fill', 'Ressources Humaines'],
              'finance'    => ['bi-bar-chart-line', 'Finance'],
              'documents'  => ['bi-folder2-open', 'Documents'],
              'utilisateurs' => ['bi-person-badge', 'Utilisateurs'],
              'parametres' => ['bi-gear', 'Paramètres'],
            ];
            foreach ($modules as $key => [$ico, $lbl]):
            ?>
              <a href="<?= $BASE ?>/modules/<?= $key ?>/" class="module-link">
                <i class="bi <?= $ico ?>" style="color:var(--spice)"></i><?= $lbl ?>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
      </div>
    </div>

    <p style="text-align:center;color:#9A7B6A;font-size:.74rem;margin-top:2rem">
      NZIP INDUSTRY GC v1.0.0 · © <?= date('Y') ?> — Tous droits réservés
    </p>
  </div>
</body>

</html>