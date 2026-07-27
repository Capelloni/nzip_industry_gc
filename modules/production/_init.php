<?php
// ============================================================
//  NZIP INDUSTRY GC — Init partagé module Production
//  Fichier : modules/production/_init.php
// ============================================================

session_name('NZIP_SESS');
if (session_status() === PHP_SESSION_NONE) session_start();

define('BASE_URL',  'http://nzip:8080');
define('BASE_PATH', dirname(__DIR__, 2));

// ── Auth ─────────────────────────────────────────────────────
if (empty($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/modules/auth/login.php'); exit;
}
$roles_ok = ['super_admin', 'admin', 'gestionnaire_production'];
if (!in_array($_SESSION['role'] ?? '', $roles_ok)) {
    http_response_code(403);
    die('<p style="font-family:sans-serif;color:red;padding:2rem">⛔ Accès refusé au module Production.</p>');
}

// ── Connexion BDD ─────────────────────────────────────────────
try {
    $pdo = new PDO('mysql:host=localhost;dbname=nzip_industry;charset=utf8mb4', 'root', '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
        header('Content-Type: application/json');
        die(json_encode(['success' => false, 'message' => 'Erreur BDD']));
    }
    die('<p style="color:red;padding:2rem;font-family:sans-serif">Erreur BDD : ' . htmlspecialchars($e->getMessage()) . '</p>');
}

// ── Helpers ───────────────────────────────────────────────────
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function fmt(float $n, int $d = 0): string { return number_format($n, $d, ',', ' '); }
function fdate(string $d): string { return empty($d) || $d === '0000-00-00' ? '—' : date('d/m/Y', strtotime($d)); }
function fdatetime(string $d): string { return empty($d) ? '—' : date('d/m/Y H:i', strtotime($d)); }
function jsonOk(string $msg, array $data = []): void {
    header('Content-Type: application/json');
    echo json_encode(array_merge(['success' => true, 'message' => $msg], $data)); exit;
}
function jsonErr(string $msg, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $msg]); exit;
}
function flashOk(string $m): void { $_SESSION['flash_ok']  = $m; }
function flashErr(string $m): void { $_SESSION['flash_err'] = $m; }

// Calcul rendement %
function rendement(float $produit, float $prevu): float {
    return $prevu > 0 ? round($produit / $prevu * 100, 2) : 0;
}

// Statut production → badge CSS
function badgeStatut(string $statut): string {
    $map = [
        'planifié'   => ['bw',  '🕐 Planifié'],
        'en cours'   => ['bi2', '⚙️ En cours'],
        'terminé'    => ['bk',  '✅ Terminé'],
        'annulé'     => ['bd',  '❌ Annulé'],
    ];
    [$cls, $label] = $map[$statut] ?? ['', $statut];
    return "<span class=\"$cls\">$label</span>";
}

// Générer numéro ordre de fabrication
function genererOF(PDO $pdo): string {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM productions")->fetchColumn() + 1;
    return 'OF-' . date('Y') . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
}

// ── Session vars ──────────────────────────────────────────────
$S_NOM  = e($_SESSION['user_nom']  ?? 'Admin');
$S_ROLE = e($_SESSION['role']      ?? '');
$S_ID   = (int)($_SESSION['user_id'] ?? 0);

// Compteurs pour badges sidebar
try {
    $NB_EN_COURS  = (int)$pdo->query("SELECT COUNT(*) FROM productions WHERE statut='en cours'")->fetchColumn();
    $NB_PLANIFIES = (int)$pdo->query("SELECT COUNT(*) FROM productions WHERE statut='planifié'")->fetchColumn();
} catch (Exception $e) {
    $NB_EN_COURS = $NB_PLANIFIES = 0;
}

// ── Layout ────────────────────────────────────────────────────
function pageOpen(string $title, string $subtitle = '', string $active = ''): void {
    global $S_NOM, $S_ROLE, $NB_EN_COURS, $NB_PLANIFIES;
    $b = BASE_URL;

    $menus = [
        ['key' => 'index',    'url' => "$b/modules/production/",              'ico' => 'bi-grid',                  'lbl' => 'Tableau de bord'],
        ['key' => 'recettes', 'url' => "$b/modules/production/recettes.php",  'ico' => 'bi-journal-text',          'lbl' => 'Recettes'],
        ['key' => 'ordres',   'url' => "$b/modules/production/ordres.php",    'ico' => 'bi-file-earmark-plus',     'lbl' => 'Ordres de fabrication'],
        ['key' => 'suivi',    'url' => "$b/modules/production/suivi.php",     'ico' => 'bi-graph-up',              'lbl' => 'Suivi production'],
        ['key' => 'rendement','url' => "$b/modules/production/rendement.php", 'ico' => 'bi-pie-chart',             'lbl' => 'Pertes & Rendement'],
    ];
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?> — NZIP Production</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<style>
:root {
    --sp:#C8571B; --spd:#8B3A12; --gold:#D4A847; --earth:#2C1A0E;
    --cream:#FDF6EC; --muted:#9A7B6A; --border:#E2D0C0;
    --prod:#7C3AED; --prod-light:#EDE9FE;
    --sw:240px; --th:58px;
}
*, *::before, *::after { box-sizing: border-box; }
body { font-family: "DM Sans", sans-serif; background: #F5F0EB; color: var(--earth); margin: 0; }

/* ── Sidebar ── */
.sidebar { position:fixed; top:0; left:0; bottom:0; width:var(--sw); background:#1A1025; display:flex; flex-direction:column; z-index:100; }
.sb-logo { display:flex; align-items:center; gap:9px; padding:.9rem 1rem; border-bottom:1px solid rgba(255,255,255,.07); }
.sb-ico  { width:34px; height:34px; min-width:34px; background:linear-gradient(135deg,var(--prod),var(--sp)); border-radius:8px; display:flex; align-items:center; justify-content:center; font-size:16px; }
.sb-nt   { font-size:.8rem; font-weight:600; color:#fff; }
.sb-nt em{ color:#C4B5FD; font-style:normal; }
.sb-ns   { font-size:.63rem; color:rgba(255,255,255,.35); }
.sb-mod  { padding:.5rem 1rem .2rem; font-size:.63rem; letter-spacing:.1em; color:rgba(255,255,255,.3); text-transform:uppercase; }
.sb-nav  { flex:1; overflow-y:auto; padding:.2rem 0; scrollbar-width:thin; scrollbar-color:rgba(255,255,255,.1) transparent; }
.sb-item { display:flex; align-items:center; gap:9px; padding:.48rem 1rem; color:rgba(255,255,255,.55); font-size:.81rem; text-decoration:none; transition:all .2s; border-right:3px solid transparent; }
.sb-item:hover  { color:#fff; background:rgba(255,255,255,.06); }
.sb-item.active { color:#fff; background:rgba(124,58,237,.25); border-right-color:var(--prod); }
.sb-item.active i { color:#C4B5FD; }
.sb-item i { font-size:13px; min-width:15px; }
.sb-sep  { height:1px; background:rgba(255,255,255,.07); margin:.3rem .8rem; }
.sb-back { display:flex; align-items:center; gap:8px; padding:.45rem 1rem; color:rgba(255,255,255,.3); font-size:.77rem; text-decoration:none; }
.sb-back:hover { color:rgba(255,255,255,.6); }
.sb-foot { padding:.65rem 1rem; border-top:1px solid rgba(255,255,255,.07); display:flex; justify-content:space-between; align-items:center; }
.sb-user { font-size:.72rem; color:rgba(255,255,255,.4); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; max-width:170px; }
.sb-lo   { color:rgba(255,255,255,.3); text-decoration:none; font-size:15px; }
.sb-lo:hover { color:#f87171; }

/* ── Topbar ── */
.topbar { position:fixed; top:0; left:var(--sw); right:0; height:var(--th); background:#fff; border-bottom:1px solid var(--border); display:flex; align-items:center; padding:0 1.25rem; z-index:99; box-shadow:0 1px 6px rgba(44,26,14,.05); }
.tb-title { font-size:.78rem; color:var(--muted); }
.tb-title strong { color:var(--earth); font-size:.9rem; display:block; line-height:1.2; }

/* ── Main ── */
.main { margin-left:var(--sw); margin-top:var(--th); padding:1.3rem; min-height:calc(100vh - var(--th)); }

/* ── Cards ── */
.card-n  { background:#fff; border-radius:12px; border:1px solid var(--border); overflow:hidden; margin-bottom:1rem; }
.card-hd { display:flex; justify-content:space-between; align-items:center; padding:.75rem 1rem; border-bottom:1px solid #F5F0EB; font-size:.86rem; font-weight:500; }
.card-bd { padding:1rem; }

/* ── KPI ── */
.kpi     { background:#fff; border-radius:12px; padding:1rem 1.1rem; border:1px solid var(--border); display:flex; flex-direction:column; gap:2px; }
.kpi i   { font-size:1.35rem; margin-bottom:3px; }
.kpi-val { font-size:1.15rem; font-weight:700; }
.kpi-lbl { font-size:.68rem; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; }

/* ── Boutons ── */
.btn-prod { background:var(--prod); color:#fff; border:none; border-radius:8px; padding:.42rem .85rem; font-size:.82rem; cursor:pointer; display:inline-flex; align-items:center; gap:5px; text-decoration:none; transition:background .2s; }
.btn-prod:hover { background:#6D28D9; color:#fff; }
.btn-sp   { background:var(--sp); color:#fff; border:none; border-radius:8px; padding:.42rem .85rem; font-size:.82rem; cursor:pointer; display:inline-flex; align-items:center; gap:5px; text-decoration:none; transition:background .2s; }
.btn-sp:hover { background:var(--spd); color:#fff; }
.btn-out  { background:none; border:1px solid var(--border); color:var(--earth); border-radius:8px; padding:.42rem .85rem; font-size:.82rem; cursor:pointer; display:inline-flex; align-items:center; gap:5px; text-decoration:none; transition:all .2s; }
.btn-out:hover { border-color:var(--sp); color:var(--sp); }

/* ── Formulaires ── */
.fl-label   { font-size:.76rem; font-weight:500; color:#4A2C17; text-transform:uppercase; letter-spacing:.04em; margin-bottom:.3rem; display:block; }
.form-control, .form-select { border:1.5px solid var(--border); border-radius:8px; font-size:.86rem; color:var(--earth); }
.form-control:focus, .form-select:focus { border-color:var(--prod); box-shadow:0 0 0 3px rgba(124,58,237,.1); outline:none; }

/* ── Tableaux ── */
.table th { font-size:.72rem; text-transform:uppercase; letter-spacing:.04em; font-weight:500; color:var(--muted); border-bottom:1px solid var(--border) !important; }
.table td { font-size:.83rem; vertical-align:middle; border-color:#F5F0EB; }

/* ── Badges ── */
.bk  { background:#D1FAE5; color:#065F46; padding:1px 8px; border-radius:10px; font-size:.73rem; font-weight:500; }
.bw  { background:#FEF3C7; color:#92400E; padding:1px 8px; border-radius:10px; font-size:.73rem; font-weight:500; }
.bd  { background:#FEE2E2; color:#991B1B; padding:1px 8px; border-radius:10px; font-size:.73rem; font-weight:500; }
.bi2 { background:#EFF6FF; color:#1D4ED8; padding:1px 8px; border-radius:10px; font-size:.73rem; font-weight:500; }
.bpr { background:var(--prod-light); color:var(--prod); padding:1px 8px; border-radius:10px; font-size:.73rem; font-weight:500; }

/* ── Progress ── */
.prog-bar  { height:8px; background:#F0E6DC; border-radius:4px; overflow:hidden; }
.prog-fill { height:100%; border-radius:4px; transition:width .4s; }

/* ── Page header ── */
.page-hd    { display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:1.2rem; }
.page-title { font-size:1.35rem; font-weight:700; margin:0; }
.page-sub   { font-size:.8rem; color:var(--muted); margin:.1rem 0 0; }

/* ── Flash ── */
.flash-ok  { display:flex; align-items:center; gap:9px; padding:.65rem 1rem; border-radius:8px; background:#D1FAE5; border:1px solid #A7F3D0; color:#065F46; font-size:.84rem; margin-bottom:.9rem; }
.flash-err { display:flex; align-items:center; gap:9px; padding:.65rem 1rem; border-radius:8px; background:#FEE2E2; border:1px solid #FECACA; color:#991B1B; font-size:.84rem; margin-bottom:.9rem; }

/* ── Recette ingrédients ── */
.ingredient-row { background:#FAFAF9; border:1px solid var(--border); border-radius:8px; padding:.6rem .8rem; margin-bottom:.4rem; display:flex; align-items:center; gap:.5rem; }

/* ── Timeline ── */
.timeline { list-style:none; padding:0; margin:0; }
.tl-item  { display:flex; gap:12px; padding:.6rem 0; border-bottom:1px solid #F5F0EB; }
.tl-item:last-child { border:none; }
.tl-dot   { width:28px; height:28px; min-width:28px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-size:12px; margin-top:1px; }

@media(max-width:991px) {
    .sidebar { transform:translateX(-100%); }
    .topbar, .main { left:0; margin-left:0; }
}
</style>
</head>
<body>

<!-- ── Sidebar ── -->
<aside class="sidebar">
  <div class="sb-logo">
    <div class="sb-ico">⚙️</div>
    <div>
      <div class="sb-nt">NZIP <em>INDUSTRY</em></div>
      <div class="sb-ns">Module Production</div>
    </div>
  </div>
  <div class="sb-mod">⚙️ Production</div>
  <nav class="sb-nav">
    <?php foreach ($menus as $m):
        $cls = $m['key'] === $active ? 'sb-item active' : 'sb-item';
        // Badge pour ordres en cours
        $badge = '';
        if ($m['key'] === 'ordres' && $GLOBALS['NB_EN_COURS'] > 0) {
            $badge = ' <span style="background:#7C3AED;color:#fff;border-radius:10px;padding:0 6px;font-size:10px;margin-left:auto">' . $GLOBALS['NB_EN_COURS'] . '</span>';
        }
        if ($m['key'] === 'suivi' && $GLOBALS['NB_PLANIFIES'] > 0) {
            $badge = ' <span style="background:#D97706;color:#fff;border-radius:10px;padding:0 6px;font-size:10px;margin-left:auto">' . $GLOBALS['NB_PLANIFIES'] . '</span>';
        }
    ?>
    <a href="<?= e($m['url']) ?>" class="<?= $cls ?>">
      <i class="bi <?= e($m['ico']) ?>"></i>
      <?= e($m['lbl']) ?>
      <?= $badge ?>
    </a>
    <?php endforeach; ?>
    <div class="sb-sep"></div>
    <a href="<?= BASE_URL ?>/modules/stocks/" class="sb-back">
      <i class="bi bi-boxes"></i> Aller aux Stocks
    </a>
    <a href="<?= BASE_URL ?>/modules/dashboard/index.php" class="sb-back">
      <i class="bi bi-arrow-left-circle"></i> Dashboard
    </a>
  </nav>
  <div class="sb-foot">
    <div class="sb-user"><i class="bi bi-person-circle me-1"></i><?= $S_NOM ?></div>
    <a href="<?= BASE_URL ?>/modules/auth/logout.php" class="sb-lo" title="Déconnexion">
      <i class="bi bi-box-arrow-left"></i>
    </a>
  </div>
</aside>

<!-- ── Topbar ── -->
<nav class="topbar">
  <div class="tb-title">
    <span>⚙️ Production</span>
    <strong><?= e($title) ?></strong>
  </div>
  <?php if (!empty($subtitle)): ?>
  <div class="ms-2" style="font-size:.78rem;color:var(--muted)"> — <?= e($subtitle) ?></div>
  <?php endif; ?>
  <div class="ms-auto" style="font-size:.78rem;color:var(--muted)">
    <i class="bi bi-person-circle me-1"></i><?= $S_NOM ?> · <span style="color:var(--prod)"><?= $S_ROLE ?></span>
  </div>
</nav>

<!-- ── Main ── -->
<main class="main">
<?php
    // Flash messages
    if (!empty($_SESSION['flash_ok'])) {
        echo '<div class="flash-ok"><i class="bi bi-check-circle-fill"></i>' . e($_SESSION['flash_ok']) . '</div>';
        unset($_SESSION['flash_ok']);
    }
    if (!empty($_SESSION['flash_err'])) {
        echo '<div class="flash-err"><i class="bi bi-exclamation-circle-fill"></i>' . e($_SESSION['flash_err']) . '</div>';
        unset($_SESSION['flash_err']);
    }
}

// ── pageClose ────────────────────────────────────────────────
function pageClose(): void {
    echo '</main>
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
$.extend(true, $.fn.dataTable.defaults, {
    language: { url: "https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json" },
    pageLength: 25, responsive: true
});
const Toast = Swal.mixin({
    toast:true, position:"top-end",
    showConfirmButton:false, timer:3200, timerProgressBar:true
});
function toastOk(m)  { Toast.fire({ icon:"success", title:m }); }
function toastErr(m) { Toast.fire({ icon:"error",   title:m }); }
async function confirmDel(msg = "Supprimer cet élément ?") {
    const r = await Swal.fire({
        title: msg, icon:"warning", showCancelButton:true,
        confirmButtonColor:"#7C3AED", cancelButtonText:"Annuler",
        confirmButtonText:"Oui, supprimer"
    });
    return r.isConfirmed;
}
function ajaxPost(url, data) {
    return fetch(url, {
        method: "POST",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded",
            "X-Requested-With": "XMLHttpRequest"
        },
        body: new URLSearchParams(data)
    }).then(r => r.json());
}
</script>
</body></html>';
}
