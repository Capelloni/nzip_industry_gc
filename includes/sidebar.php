<?php
// ============================================================
//  NZIP INDUSTRY GC — Sidebar menu latéral dynamique
//  Fichier : includes/sidebar.php
// ============================================================

$role        = userRole();
$currentUrl  = $_SERVER['REQUEST_URI'] ?? '';

// ── Définition des menus par module ──────────────────────────
$menus = [
    'dashboard' => [
        'label' => 'Tableau de bord',
        'icon'  => 'bi-speedometer2',
        'url'   => url('modules/dashboard/'),
        'roles' => ALL_ROLES,
    ],
    'stocks' => [
        'label'   => 'Stocks',
        'icon'    => 'bi-boxes',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_STOCK, ROLE_PRODUCTION],
        'submenu' => [
            ['label' => 'Vue d\'ensemble',   'url' => url('modules/stocks/'),             'icon' => 'bi-grid'],
            ['label' => 'Entrées stock',     'url' => url('modules/stocks/entree.php'),   'icon' => 'bi-box-arrow-in-down'],
            ['label' => 'Sorties stock',     'url' => url('modules/stocks/sortie.php'),   'icon' => 'bi-box-arrow-up'],
            ['label' => 'Transferts',        'url' => url('modules/stocks/transfert.php'),'icon' => 'bi-arrow-left-right'],
            ['label' => 'Inventaire',        'url' => url('modules/stocks/inventaire.php'),'icon'=> 'bi-clipboard-check'],
            ['label' => 'Alertes rupture',   'url' => url('modules/stocks/alertes.php'),  'icon' => 'bi-exclamation-triangle'],
            ['label' => 'Mouvements',        'url' => url('modules/stocks/mouvements.php'),'icon'=> 'bi-clock-history'],
        ],
    ],
    'production' => [
        'label'   => 'Production',
        'icon'    => 'bi-gear-wide-connected',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_PRODUCTION],
        'submenu' => [
            ['label' => 'Tableau de bord',   'url' => url('modules/production/'),              'icon' => 'bi-grid'],
            ['label' => 'Ordres de fab.',     'url' => url('modules/production/ordres.php'),    'icon' => 'bi-file-earmark-plus'],
            ['label' => 'Recettes',          'url' => url('modules/production/recettes.php'),  'icon' => 'bi-journal-text'],
            ['label' => 'Suivi production',  'url' => url('modules/production/suivi.php'),     'icon' => 'bi-graph-up'],
            ['label' => 'Pertes & Rendement','url' => url('modules/production/rendement.php'), 'icon' => 'bi-pie-chart'],
        ],
    ],
    'commercial' => [
        'label'   => 'Commercial',
        'icon'    => 'bi-cart3',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_COMMERCIAL],
        'submenu' => [
            ['label' => 'Tableau de bord',   'url' => url('modules/commercial/'),                  'icon' => 'bi-grid'],
            ['label' => 'Clients',           'url' => url('modules/commercial/clients.php'),       'icon' => 'bi-people'],
            ['label' => 'Devis',             'url' => url('modules/commercial/devis.php'),         'icon' => 'bi-file-text'],
            ['label' => 'Ventes',            'url' => url('modules/commercial/ventes.php'),        'icon' => 'bi-bag-check'],
            ['label' => 'Factures',          'url' => url('modules/commercial/factures.php'),      'icon' => 'bi-receipt'],
            ['label' => 'Bons de livraison', 'url' => url('modules/commercial/livraisons.php'),    'icon' => 'bi-truck'],
            ['label' => 'Suivi paiements',   'url' => url('modules/commercial/paiements.php'),     'icon' => 'bi-credit-card'],
        ],
    ],
    'achats' => [
        'label'   => 'Achats',
        'icon'    => 'bi-bag',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_COMMERCIAL, ROLE_STOCK],
        'submenu' => [
            ['label' => 'Fournisseurs',      'url' => url('modules/achats/fournisseurs.php'),     'icon' => 'bi-building'],
            ['label' => 'Commandes',         'url' => url('modules/achats/commandes.php'),        'icon' => 'bi-list-check'],
            ['label' => 'Approvisionnements','url' => url('modules/achats/approvisionnements.php'),'icon'=> 'bi-inbox-fill'],
            ['label' => 'Historique prix',   'url' => url('modules/achats/historique_prix.php'),  'icon' => 'bi-clock-history'],
        ],
    ],
    'rh' => [
        'label'   => 'Ressources humaines',
        'icon'    => 'bi-people-fill',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_RH],
        'submenu' => [
            ['label' => 'Tableau de bord',   'url' => url('modules/rh/'),                    'icon' => 'bi-grid'],
            ['label' => 'Employés',          'url' => url('modules/rh/employes.php'),        'icon' => 'bi-person-badge'],
            ['label' => 'Contrats',          'url' => url('modules/rh/contrats.php'),        'icon' => 'bi-file-earmark-check'],
            ['label' => 'Présences',         'url' => url('modules/rh/presences.php'),       'icon' => 'bi-calendar-check'],
            ['label' => 'Congés',            'url' => url('modules/rh/conges.php'),          'icon' => 'bi-calendar-x'],
            ['label' => 'Salaires & Paie',   'url' => url('modules/rh/salaires.php'),        'icon' => 'bi-cash-coin'],
            ['label' => 'Sanctions',         'url' => url('modules/rh/sanctions.php'),       'icon' => 'bi-exclamation-circle'],
        ],
    ],
    'finance' => [
        'label'   => 'Finance & Comptabilité',
        'icon'    => 'bi-bar-chart-line',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN],
        'submenu' => [
            ['label' => 'Tableau de bord',   'url' => url('modules/finance/'),                      'icon' => 'bi-grid'],
            ['label' => 'Caisses',           'url' => url('modules/finance/caisses.php'),           'icon' => 'bi-safe'],
            ['label' => 'Banques',           'url' => url('modules/finance/banques.php'),           'icon' => 'bi-bank'],
            ['label' => 'Recettes',          'url' => url('modules/finance/recettes.php'),          'icon' => 'bi-plus-circle'],
            ['label' => 'Dépenses',          'url' => url('modules/finance/depenses.php'),          'icon' => 'bi-dash-circle'],
            ['label' => 'Journal comptable', 'url' => url('modules/finance/journal.php'),           'icon' => 'bi-journal-bookmark'],
            ['label' => 'Bilan',             'url' => url('modules/finance/bilan.php'),             'icon' => 'bi-clipboard-data'],
            ['label' => 'Compte de résultat','url' => url('modules/finance/compte_resultat.php'),   'icon' => 'bi-graph-up-arrow'],
            ['label' => 'Rapprochement',     'url' => url('modules/finance/rapprochement.php'),     'icon' => 'bi-intersect'],
        ],
    ],
    'documents' => [
        'label'   => 'Documents',
        'icon'    => 'bi-folder2-open',
        'roles'   => [ROLE_SUPER_ADMIN, ROLE_ADMIN, ROLE_RH],
        'submenu' => [
            ['label' => 'Tous les documents','url' => url('modules/documents/'),            'icon' => 'bi-files'],
            ['label' => 'Contrats',          'url' => url('modules/documents/?type=contrat'),'icon'=> 'bi-file-earmark-text'],
            ['label' => 'Factures PDF',      'url' => url('modules/documents/?type=facture'),'icon'=> 'bi-receipt'],
            ['label' => 'Documents RH',      'url' => url('modules/documents/?type=rh'),    'icon' => 'bi-person-lines-fill'],
        ],
    ],
    'users' => [
        'label'   => 'Utilisateurs',
        'icon'    => 'bi-person-gear',
        'roles'   => [ROLE_SUPER_ADMIN],
        'submenu' => [
            ['label' => 'Gestion utilisateurs','url' => url('modules/auth/users.php'),     'icon' => 'bi-people'],
            ['label' => 'Rôles & Permissions', 'url' => url('modules/auth/roles.php'),     'icon' => 'bi-shield-lock'],
            ['label' => 'Logs activité',       'url' => url('modules/auth/logs.php'),      'icon' => 'bi-list-ul'],
        ],
    ],
    'config' => [
        'label'   => 'Paramètres',
        'icon'    => 'bi-gear',
        'roles'   => [ROLE_SUPER_ADMIN],
        'submenu' => [
            ['label' => 'Configuration app', 'url' => url('modules/config/app.php'),       'icon' => 'bi-sliders'],
            ['label' => 'Sauvegarde BDD',    'url' => url('modules/config/backup.php'),    'icon' => 'bi-database-down'],
            ['label' => 'Entreprise',        'url' => url('modules/config/entreprise.php'),'icon' => 'bi-building-gear'],
        ],
    ],
];

// ── Détection menu actif ──────────────────────────────────────
function isMenuActif(array $menu): bool {
    global $currentUrl;
    if (isset($menu['url']) && strpos($currentUrl, parse_url($menu['url'], PHP_URL_PATH)) !== false) {
        return true;
    }
    if (isset($menu['submenu'])) {
        foreach ($menu['submenu'] as $sub) {
            if (strpos($currentUrl, parse_url($sub['url'], PHP_URL_PATH)) !== false) return true;
        }
    }
    return false;
}
?>

<!-- ══════════════════ SIDEBAR ══════════════════ -->
<aside class="nzip-sidebar" id="sidebar">

  <!-- ── Logo ── -->
  <div class="sidebar-logo">
    <div class="sidebar-logo-icon">N</div>
    <div class="sidebar-logo-text">
      <span class="sidebar-logo-name">NZIP <em>INDUSTRY</em></span>
      <span class="sidebar-logo-sub">GC v<?= APP_VERSION ?></span>
    </div>
  </div>

  <!-- ── Profil utilisateur condensé ── -->
  <div class="sidebar-profile">
    <img src="<?= userPhoto() ?>" alt="Avatar"
         onerror="this.src='<?= ASSETS_URL ?>/img/default.png'">
    <div class="sidebar-profile-info">
      <div class="sidebar-profile-name"><?= htmlspecialchars(userName()) ?></div>
      <div class="sidebar-profile-role"><?= htmlspecialchars($role) ?></div>
    </div>
  </div>

  <!-- ── Navigation ── -->
  <nav class="sidebar-nav">
    <?php foreach ($menus as $key => $menu): ?>
      <?php if (!in_array($role, $menu['roles'])) continue; ?>
      <?php $actif = isMenuActif($menu); ?>

      <?php if (isset($menu['submenu'])): ?>
        <!-- Entrée avec sous-menu -->
        <div class="nav-group <?= $actif ? 'open' : '' ?>">
          <button class="nav-item nav-parent <?= $actif ? 'active' : '' ?>"
                  onclick="toggleNavGroup(this)" type="button">
            <i class="bi <?= $menu['icon'] ?> nav-icon"></i>
            <span class="nav-label"><?= $menu['label'] ?></span>
            <i class="bi bi-chevron-right nav-arrow"></i>
          </button>
          <div class="nav-submenu">
            <?php foreach ($menu['submenu'] as $sub):
              $subActif = strpos($currentUrl, parse_url($sub['url'], PHP_URL_PATH)) !== false;
            ?>
              <a href="<?= htmlspecialchars($sub['url']) ?>"
                 class="nav-subitem <?= $subActif ? 'active' : '' ?>">
                <i class="bi <?= $sub['icon'] ?>"></i>
                <?= $sub['label'] ?>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
      <?php else: ?>
        <!-- Entrée simple sans sous-menu -->
        <a href="<?= htmlspecialchars($menu['url']) ?>"
           class="nav-item <?= $actif ? 'active' : '' ?>">
          <i class="bi <?= $menu['icon'] ?> nav-icon"></i>
          <span class="nav-label"><?= $menu['label'] ?></span>
        </a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>

  <!-- ── Pied sidebar : heure + déconnexion ── -->
  <div class="sidebar-footer">
    <div class="sidebar-clock" id="sidebarClock">--:--</div>
    <a href="<?= url('modules/auth/logout.php') ?>" class="sidebar-logout" title="Déconnexion">
      <i class="bi bi-box-arrow-left"></i>
    </a>
  </div>
</aside>

<!-- Overlay mobile -->
<div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

<style>
/* ══════════════════ SIDEBAR STYLES ══════════════════ */
.nzip-sidebar {
  position: fixed; top: 0; left: 0; bottom: 0;
  width: var(--nzip-sidebar-w);
  background: var(--nzip-sidebar-bg);
  display: flex; flex-direction: column;
  z-index: 200;
  transition: transform .3s cubic-bezier(.4,0,.2,1);
  overflow: hidden;
}
.sidebar-overlay {
  display: none; position: fixed; inset: 0;
  background: rgba(0,0,0,.5); z-index: 199;
}

/* Logo */
.sidebar-logo {
  display: flex; align-items: center; gap: 10px;
  padding: 1.1rem 1.1rem .8rem;
  border-bottom: 1px solid rgba(255,255,255,.06);
}
.sidebar-logo-icon {
  width: 36px; height: 36px; min-width: 36px;
  background: linear-gradient(135deg, var(--nzip-primary), var(--nzip-gold));
  border-radius: 9px; font-family: 'Playfair Display', serif;
  font-size: 18px; color: #fff; font-weight: 700;
  display: flex; align-items: center; justify-content: center;
}
.sidebar-logo-name {
  display: block; font-size: .87rem; font-weight: 600;
  color: #fff; letter-spacing: .02em;
}
.sidebar-logo-name em { color: var(--nzip-gold); font-style: normal; }
.sidebar-logo-sub { display: block; font-size: .68rem; color: rgba(255,255,255,.35); }

/* Profil condensé */
.sidebar-profile {
  display: flex; align-items: center; gap: 9px;
  padding: .7rem 1.1rem .8rem;
  border-bottom: 1px solid rgba(255,255,255,.06);
}
.sidebar-profile img {
  width: 34px; height: 34px; border-radius: 50%;
  object-fit: cover; border: 2px solid var(--nzip-primary);
}
.sidebar-profile-name { font-size: .8rem; font-weight: 500; color: #fff; line-height: 1.2; }
.sidebar-profile-role {
  font-size: .67rem; color: var(--nzip-gold);
  text-transform: capitalize; opacity: .85;
}

/* Navigation */
.sidebar-nav {
  flex: 1; overflow-y: auto; padding: .6rem 0;
  scrollbar-width: thin; scrollbar-color: rgba(255,255,255,.1) transparent;
}
.sidebar-nav::-webkit-scrollbar { width: 4px; }
.sidebar-nav::-webkit-scrollbar-thumb { background: rgba(255,255,255,.1); border-radius: 2px; }

.nav-item {
  display: flex; align-items: center; gap: 10px;
  padding: .55rem 1.1rem;
  color: rgba(255,255,255,.6); font-size: .84rem;
  text-decoration: none; border: none; background: none;
  width: 100%; cursor: pointer;
  border-radius: 0; transition: all .2s;
  position: relative;
}
.nav-item:hover { color: #fff; background: rgba(255,255,255,.06); }
.nav-item.active {
  color: #fff; background: rgba(200,87,27,.25);
  border-right: 3px solid var(--nzip-primary);
}
.nav-item.active .nav-icon { color: var(--nzip-primary); }
.nav-icon { font-size: 15px; min-width: 16px; }
.nav-label { flex: 1; text-align: left; }
.nav-arrow { font-size: 10px; transition: transform .25s; opacity: .5; }
.nav-group.open .nav-arrow { transform: rotate(90deg); }
.nav-group.open > .nav-parent { color: #fff; }

/* Sous-menus */
.nav-submenu {
  max-height: 0; overflow: hidden;
  transition: max-height .3s ease;
  background: rgba(0,0,0,.2);
}
.nav-group.open .nav-submenu { max-height: 500px; }
.nav-subitem {
  display: flex; align-items: center; gap: 9px;
  padding: .45rem 1.1rem .45rem 2.4rem;
  color: rgba(255,255,255,.5); font-size: .8rem;
  text-decoration: none; transition: all .2s;
}
.nav-subitem i { font-size: 12px; }
.nav-subitem:hover { color: #fff; background: rgba(255,255,255,.05); }
.nav-subitem.active { color: var(--nzip-gold); }

/* Pied sidebar */
.sidebar-footer {
  display: flex; align-items: center; justify-content: space-between;
  padding: .7rem 1.1rem;
  border-top: 1px solid rgba(255,255,255,.06);
}
.sidebar-clock { font-size: .78rem; color: rgba(255,255,255,.4); font-variant-numeric: tabular-nums; }
.sidebar-logout {
  color: rgba(255,255,255,.4); text-decoration: none; font-size: 16px;
  transition: color .2s;
}
.sidebar-logout:hover { color: #f87171; }

/* Mobile */
@media (max-width: 991px) {
  .nzip-sidebar { transform: translateX(-100%); }
  .nzip-sidebar.open { transform: translateX(0); }
  .sidebar-overlay.show { display: block; }
}
</style>

<script>
// Toggle groupe de sous-menu
function toggleNavGroup(btn) {
  const group = btn.closest('.nav-group');
  group.classList.toggle('open');
}

// Toggle sidebar mobile
function toggleSidebar() {
  document.getElementById('sidebar').classList.toggle('open');
  document.getElementById('sidebarOverlay').classList.toggle('show');
}

// Horloge sidebar
(function updateClock() {
  const el = document.getElementById('sidebarClock');
  if (el) {
    const now = new Date();
    el.textContent = now.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  }
  setTimeout(updateClock, 1000);
})();
</script>
