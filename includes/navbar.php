<?php
// ============================================================
//  NZIP INDUSTRY GC — Barre de navigation supérieure
//  Fichier : includes/navbar.php
// ============================================================

// Récupérer les alertes stock faible pour la cloche
$alertes_stock = DB::select("
    SELECT p.nom, s.quantite, p.seuil_alerte
    FROM stocks s
    JOIN produits p ON s.produit_id = p.id
    WHERE s.quantite <= p.seuil_alerte AND p.actif = 1
    ORDER BY s.quantite ASC
    LIMIT 5
");
$nb_alertes = count($alertes_stock);
?>

<nav class="nzip-topbar" id="topbar">
  <!-- ── Bouton toggle sidebar (mobile) ── -->
  <button class="sidebar-toggle d-lg-none" onclick="toggleSidebar()" aria-label="Menu">
    <i class="bi bi-list"></i>
  </button>

  <!-- ── Titre page courante ── -->
  <div class="topbar-title d-none d-md-flex align-items-center gap-2">
    <i class="bi bi-house-door text-muted" style="font-size:13px;"></i>
    <span style="font-size:12px;color:var(--nzip-text-muted);">/</span>
    <span style="font-size:13px;font-weight:500;" id="currentPageTitle">
      <?= htmlspecialchars($pageTitle ?? APP_NAME) ?>
    </span>
  </div>

  <div class="ms-auto d-flex align-items-center gap-2">

    <!-- ── Recherche globale ── -->
    <div class="topbar-search d-none d-md-flex align-items-center">
      <i class="bi bi-search"></i>
      <input type="text" placeholder="Rechercher…" id="globalSearch"
             autocomplete="off" onkeyup="rechercheGlobale(this.value)">
      <div class="search-results" id="searchResults" style="display:none;"></div>
    </div>

    <!-- ── Cloche notifications stock ── -->
    <div class="dropdown">
      <button class="topbar-icon-btn position-relative" data-bs-toggle="dropdown" aria-label="Alertes stock">
        <i class="bi bi-bell"></i>
        <?php if ($nb_alertes > 0): ?>
          <span class="badge-notif"><?= $nb_alertes ?></span>
        <?php endif; ?>
      </button>
      <div class="dropdown-menu dropdown-menu-end notif-dropdown p-0">
        <div class="notif-header">
          <span>Alertes de stock</span>
          <span class="badge bg-danger"><?= $nb_alertes ?></span>
        </div>
        <?php if (empty($alertes_stock)): ?>
          <div class="notif-empty">
            <i class="bi bi-check-circle text-success"></i>
            <span>Aucune rupture détectée</span>
          </div>
        <?php else: ?>
          <?php foreach ($alertes_stock as $al): ?>
            <div class="notif-item">
              <div class="notif-icon bg-danger-subtle">
                <i class="bi bi-exclamation-triangle text-danger"></i>
              </div>
              <div>
                <div class="notif-name"><?= htmlspecialchars($al['nom']) ?></div>
                <div class="notif-qty">
                  Stock : <strong><?= number_format($al['quantite'],2) ?></strong>
                  / Seuil : <?= number_format($al['seuil_alerte'],2) ?>
                </div>
              </div>
            </div>
          <?php endforeach; ?>
          <div class="notif-footer">
            <a href="<?= url('modules/stocks/alertes.php') ?>">Voir toutes les alertes</a>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── Bouton plein écran ── -->
    <button class="topbar-icon-btn d-none d-md-flex" onclick="toggleFullscreen()" title="Plein écran">
      <i class="bi bi-fullscreen" id="fsIcon"></i>
    </button>

    <!-- ── Profil utilisateur ── -->
    <div class="dropdown">
      <button class="user-btn" data-bs-toggle="dropdown" aria-label="Mon profil">
        <img src="<?= userPhoto() ?>" alt="Photo profil" class="user-avatar"
             onerror="this.src='<?= ASSETS_URL ?>/img/default.png'">
        <div class="user-info d-none d-md-block">
          <div class="user-name"><?= htmlspecialchars(userName()) ?></div>
          <div class="user-role"><?= htmlspecialchars(userRole()) ?></div>
        </div>
        <i class="bi bi-chevron-down user-chevron"></i>
      </button>
      <ul class="dropdown-menu dropdown-menu-end user-dropdown">
        <li class="user-dropdown-header">
          <img src="<?= userPhoto() ?>" alt=""
               onerror="this.src='<?= ASSETS_URL ?>/img/default.png'">
          <div>
            <div class="fw-500"><?= htmlspecialchars(userName()) ?></div>
            <div class="text-muted" style="font-size:11px;"><?= htmlspecialchars($_SESSION['user_email'] ?? '') ?></div>
            <span class="role-badge"><?= htmlspecialchars(userRole()) ?></span>
          </div>
        </li>
        <li><hr class="dropdown-divider my-1"></li>
        <li>
          <a class="dropdown-item" href="<?= url('modules/auth/profil.php') ?>">
            <i class="bi bi-person-circle"></i> Mon profil
          </a>
        </li>
        <li>
          <a class="dropdown-item" href="<?= url('modules/auth/change_password.php') ?>">
            <i class="bi bi-key"></i> Changer le mot de passe
          </a>
        </li>
        <?php if (isSuperAdmin()): ?>
        <li>
          <a class="dropdown-item" href="<?= url('modules/config/') ?>">
            <i class="bi bi-gear"></i> Paramètres système
          </a>
        </li>
        <?php endif; ?>
        <li><hr class="dropdown-divider my-1"></li>
        <li>
          <a class="dropdown-item text-danger" href="<?= url('modules/auth/logout.php') ?>">
            <i class="bi bi-box-arrow-left"></i> Déconnexion
          </a>
        </li>
      </ul>
    </div>

  </div>
</nav>

<style>
/* ── Topbar ── */
.nzip-topbar {
  position: fixed; top: 0; left: var(--nzip-sidebar-w); right: 0;
  height: var(--nzip-topbar-h);
  background: #fff;
  border-bottom: 1px solid var(--nzip-border);
  display: flex; align-items: center;
  padding: 0 1.25rem;
  z-index: 100;
  box-shadow: 0 1px 8px rgba(44,26,14,.06);
  transition: left .3s;
}
.topbar-search {
  position: relative;
  background: #F5F0EB; border-radius: 8px;
  padding: .4rem .75rem; gap: 8px;
  min-width: 220px;
}
.topbar-search i { color: var(--nzip-text-muted); font-size: 13px; }
.topbar-search input {
  border: none; background: transparent; outline: none;
  font-size: .85rem; color: var(--nzip-text);
  width: 100%;
}
.search-results {
  position: absolute; top: 110%; left: 0; right: 0;
  background: #fff; border-radius: 10px;
  box-shadow: 0 8px 30px rgba(44,26,14,.12);
  border: 1px solid var(--nzip-border);
  max-height: 300px; overflow-y: auto; z-index: 999;
}
.topbar-icon-btn {
  width: 36px; height: 36px; border-radius: 8px;
  background: none; border: 1px solid var(--nzip-border);
  display: flex; align-items: center; justify-content: center;
  color: var(--nzip-text-muted); cursor: pointer; font-size: 15px;
  transition: all .2s;
}
.topbar-icon-btn:hover { background: #F5F0EB; color: var(--nzip-primary); border-color: var(--nzip-primary); }
.badge-notif {
  position: absolute; top: -4px; right: -4px;
  background: #DC2626; color: #fff;
  font-size: 9px; min-width: 16px; height: 16px;
  border-radius: 8px; display: flex; align-items: center; justify-content: center;
  font-weight: 600; padding: 0 3px;
}
/* Dropdown notifications */
.notif-dropdown { width: 300px; border-radius: 12px; box-shadow: 0 8px 30px rgba(44,26,14,.15); border: 1px solid var(--nzip-border); }
.notif-header { display:flex; justify-content:space-between; align-items:center; padding:.75rem 1rem; font-weight:500; font-size:.87rem; border-bottom:1px solid var(--nzip-border); }
.notif-item { display:flex; align-items:center; gap:10px; padding:.65rem 1rem; border-bottom:1px solid #f5f0eb; }
.notif-item:hover { background:#fdf6ec; }
.notif-icon { width:32px; height:32px; border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:14px; }
.notif-name { font-size:.82rem; font-weight:500; }
.notif-qty { font-size:.75rem; color:var(--nzip-text-muted); }
.notif-empty { display:flex; align-items:center; gap:8px; padding:1rem; font-size:.83rem; color:var(--nzip-text-muted); }
.notif-footer { padding:.6rem 1rem; text-align:center; }
.notif-footer a { font-size:.8rem; color:var(--nzip-primary); text-decoration:none; }
/* User button */
.user-btn { display:flex; align-items:center; gap:8px; background:none; border:1px solid var(--nzip-border); border-radius:10px; padding:.3rem .6rem; cursor:pointer; transition:all .2s; }
.user-btn:hover { background:#F5F0EB; border-color:var(--nzip-primary); }
.user-avatar { width:30px; height:30px; border-radius:50%; object-fit:cover; border:2px solid var(--nzip-primary); }
.user-name { font-size:.82rem; font-weight:500; color:var(--nzip-text); line-height:1.2; }
.user-role { font-size:.7rem; color:var(--nzip-text-muted); text-transform:capitalize; }
.user-chevron { font-size:11px; color:var(--nzip-text-muted); }
.user-dropdown { width:240px; border-radius:12px; box-shadow:0 8px 30px rgba(44,26,14,.15); border:1px solid var(--nzip-border); }
.user-dropdown-header { display:flex; align-items:center; gap:10px; padding:.8rem 1rem; }
.user-dropdown-header img { width:40px; height:40px; border-radius:50%; object-fit:cover; border:2px solid var(--nzip-primary); }
.role-badge { font-size:.68rem; background:rgba(200,87,27,.1); color:var(--nzip-primary); padding:2px 8px; border-radius:4px; font-weight:500; }
.user-dropdown .dropdown-item { font-size:.84rem; padding:.45rem 1rem; display:flex; align-items:center; gap:8px; border-radius:6px; margin:1px 4px; }
.user-dropdown .dropdown-item:hover { background:#F5F0EB; }
.sidebar-toggle { background:none; border:none; font-size:22px; color:var(--nzip-text); cursor:pointer; }
</style>
