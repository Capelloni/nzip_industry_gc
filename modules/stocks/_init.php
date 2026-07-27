<?php
// ============================================================
//  NZIP INDUSTRY GC — Init partagé module Stocks
//  Fichier : modules/stocks/_init.php
// ============================================================
session_name('NZIP_SESS');
if (session_status() === PHP_SESSION_NONE) session_start();

define('BASE_URL',  'http://nzip:8080');
define('BASE_PATH', dirname(__DIR__, 2));

// Auth
if (empty($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/modules/auth/login.php');
    exit;
}
$roles_ok = ['super_admin', 'admin', 'gestionnaire_stock', 'gestionnaire_production'];
if (!in_array($_SESSION['role'] ?? '', $roles_ok)) {
    http_response_code(403);
    die('<p style="font-family:sans-serif;color:red;padding:2rem">⛔ Accès refusé.</p>');
}

// DB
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

// ── Migration défensive : nouveaux champs qualité sur mouvements_stock ──
$colonnes_a_ajouter = [
    "fournisseur_id  INT UNSIGNED DEFAULT NULL AFTER produit_id",
    "numero_lot      VARCHAR(50) DEFAULT NULL AFTER reference",
    "taux_humidite   DECIMAL(5,2) DEFAULT NULL",
    "taille          ENUM('Gros grains','Petit grains','Mélange') DEFAULT NULL",
    "couleur         ENUM('Gris','Marron','Beige') DEFAULT NULL",
    "proprete        ENUM('Propre','Sale') DEFAULT NULL",
];
foreach ($colonnes_a_ajouter as $def) {
    $nomCol = trim(explode(' ', trim($def))[0]);
    try {
        $pdo->exec("ALTER TABLE mouvements_stock ADD COLUMN $def");
    } catch (Exception $e) {
    } // colonne déjà existante, on ignore
}

// ── Migration : traçabilité création/modification + table signalements ──
$colonnes_audit = [
    "created_at   DATETIME DEFAULT CURRENT_TIMESTAMP",
    "modifie_par  INT UNSIGNED DEFAULT NULL",
    "modifie_le   DATETIME DEFAULT NULL",
];
foreach ($colonnes_audit as $def) {
    try {
        $pdo->exec("ALTER TABLE mouvements_stock ADD COLUMN $def");
    } catch (Exception $e) {
    }
}

$pdo->exec("CREATE TABLE IF NOT EXISTS signalements_stock (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    mouvement_id    INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    motif           TEXT NOT NULL,
    statut          ENUM('en attente','traité') DEFAULT 'en attente',
    traite_par      INT UNSIGNED DEFAULT NULL,
    date_traitement DATETIME DEFAULT NULL,
    created_at      DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY (mouvement_id)
) ENGINE=InnoDB");

// ── Helper : peut-on modifier une entrée de stock ? ────────────
function peutModifierEntree(array $mouv, int $userId, string $role): bool
{
    if (in_array($role, ['super_admin', 'admin'])) return true;
    if ((int)$mouv['user_id'] !== $userId) return false;
    if (empty($mouv['created_at'])) return false;
    return (time() - strtotime($mouv['created_at'])) <= 8 * 3600;
}

// Badge signalements en attente
try {
    $NB_SIGNALEMENTS = (int)$pdo->query("SELECT COUNT(*) FROM signalements_stock WHERE statut='en attente'")->fetchColumn();
} catch (Exception $e) {
    $NB_SIGNALEMENTS = 0;
}

// Helpers
function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
function fmt(float $n, int $d = 0): string
{
    return number_format($n, $d, ',', ' ');
}
function fdate(string $d): string
{
    return empty($d) || $d === '0000-00-00' ? '—' : date('d/m/Y', strtotime($d));
}
function fdatetime(string $d): string
{
    return empty($d) ? '—' : date('d/m/Y H:i', strtotime($d));
}
function jsonOk(string $msg, array $data = []): void
{
    header('Content-Type: application/json');
    echo json_encode(array_merge(['success' => true, 'message' => $msg], $data));
    exit;
}
function jsonErr(string $msg): void
{
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $msg]);
    exit;
}
function flashOk(string $m): void
{
    $_SESSION['flash_ok'] = $m;
}
function flashErr(string $m): void
{
    $_SESSION['flash_err'] = $m;
}

$S_NOM  = e($_SESSION['user_nom']  ?? 'Admin');
$S_ROLE = e($_SESSION['role']      ?? '');
$S_ID   = (int)($_SESSION['user_id'] ?? 0);

// Nb alertes pour badge sidebar
try {
    $NB_ALERTES = (int)$pdo->query("SELECT COUNT(*) FROM stocks s JOIN produits p ON s.produit_id=p.id WHERE s.quantite<=p.seuil_alerte AND p.actif=1")->fetchColumn();
} catch (Exception $e) {
    $NB_ALERTES = 0;
}

// ── Layout ───────────────────────────────────────────────────
function pageOpen(string $title, string $subtitle = '', string $active = ''): void
{
    global $S_NOM, $S_ROLE, $NB_ALERTES, $NB_SIGNALEMENTS;
    $b = BASE_URL;
    $menus = [
        ['key' => 'index',         'url' => "$b/modules/stocks/",               'ico' => 'bi-grid',            'lbl' => 'Vue d\'ensemble'],
        ['key' => 'produits',      'url' => "$b/modules/stocks/produits.php",   'ico' => 'bi-box-seam',        'lbl' => 'Produits'],
        ['key' => 'categories',    'url' => "$b/modules/stocks/categories.php", 'ico' => 'bi-tags',            'lbl' => 'Catégories'],
        ['key' => 'entree',        'url' => "$b/modules/stocks/entree.php",     'ico' => 'bi-box-arrow-in-down', 'lbl' => 'Entrée de stock'],
        ['key' => 'sortie',        'url' => "$b/modules/stocks/sortie.php",     'ico' => 'bi-box-arrow-up',    'lbl' => 'Sortie de stock'],
        ['key' => 'transfert',     'url' => "$b/modules/stocks/transfert.php",  'ico' => 'bi-arrow-left-right', 'lbl' => 'Transfert'],
        ['key' => 'mouvements',    'url' => "$b/modules/stocks/mouvements.php", 'ico' => 'bi-clock-history',   'lbl' => 'Mouvements'],
        ['key' => 'signalements',  'url' => "$b/modules/stocks/signalements.php", 'ico' => 'bi-flag',           'lbl' => 'Signalements'],
        ['key' => 'alertes',       'url' => "$b/modules/stocks/alertes.php",    'ico' => 'bi-exclamation-triangle', 'lbl' => 'Alertes rupture'],
    ];
?>
    <!DOCTYPE html>
    <html lang="fr">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title><?= e($title) ?> — NZIP Stocks</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
        <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
        <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
        <style>
            :root {
                --sp: #C8571B;
                --spd: #8B3A12;
                --gold: #D4A847;
                --earth: #2C1A0E;
                --cream: #FDF6EC;
                --muted: #9A7B6A;
                --border: #E2D0C0;
                --sw: 240px;
                --th: 58px
            }

            * {
                box-sizing: border-box
            }

            body {
                font-family: "DM Sans", sans-serif;
                background: #F5F0EB;
                color: var(--earth);
                margin: 0
            }

            .sidebar {
                position: fixed;
                top: 0;
                left: 0;
                bottom: 0;
                width: var(--sw);
                background: #1E1209;
                display: flex;
                flex-direction: column;
                z-index: 100
            }

            .sb-logo {
                display: flex;
                align-items: center;
                gap: 9px;
                padding: .9rem 1rem;
                border-bottom: 1px solid rgba(255, 255, 255, .07)
            }

            .sb-ico {
                width: 34px;
                height: 34px;
                min-width: 34px;
                background: linear-gradient(135deg, var(--sp), var(--gold));
                border-radius: 8px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-weight: 700;
                color: #fff;
                font-size: 16px
            }

            .sb-nt {
                font-size: .8rem;
                font-weight: 600;
                color: #fff
            }

            .sb-nt em {
                color: var(--gold);
                font-style: normal
            }

            .sb-ns {
                font-size: .63rem;
                color: rgba(255, 255, 255, .35)
            }

            .sb-mod {
                padding: .5rem 1rem .2rem;
                font-size: .63rem;
                letter-spacing: .1em;
                color: rgba(255, 255, 255, .3);
                text-transform: uppercase
            }

            .sb-nav {
                flex: 1;
                overflow-y: auto;
                padding: .2rem 0;
                scrollbar-width: thin;
                scrollbar-color: rgba(255, 255, 255, .1) transparent
            }

            .sb-item {
                display: flex;
                align-items: center;
                gap: 9px;
                padding: .48rem 1rem;
                color: rgba(255, 255, 255, .55);
                font-size: .81rem;
                text-decoration: none;
                transition: all .2s;
                border-right: 3px solid transparent
            }

            .sb-item:hover {
                color: #fff;
                background: rgba(255, 255, 255, .06)
            }

            .sb-item.active {
                color: #fff;
                background: rgba(200, 87, 27, .2);
                border-right-color: var(--sp)
            }

            .sb-item.active i {
                color: var(--sp)
            }

            .sb-item i {
                font-size: 13px;
                min-width: 15px
            }

            .sb-sep {
                height: 1px;
                background: rgba(255, 255, 255, .07);
                margin: .3rem .8rem
            }

            .sb-back {
                display: flex;
                align-items: center;
                gap: 8px;
                padding: .45rem 1rem;
                color: rgba(255, 255, 255, .3);
                font-size: .77rem;
                text-decoration: none
            }

            .sb-back:hover {
                color: rgba(255, 255, 255, .6)
            }

            .sb-foot {
                padding: .65rem 1rem;
                border-top: 1px solid rgba(255, 255, 255, .07);
                display: flex;
                justify-content: space-between;
                align-items: center
            }

            .sb-user {
                font-size: .72rem;
                color: rgba(255, 255, 255, .4);
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                max-width: 170px
            }

            .sb-lo {
                color: rgba(255, 255, 255, .3);
                text-decoration: none;
                font-size: 15px
            }

            .sb-lo:hover {
                color: #f87171
            }

            .topbar {
                position: fixed;
                top: 0;
                left: var(--sw);
                right: 0;
                height: var(--th);
                background: #fff;
                border-bottom: 1px solid var(--border);
                display: flex;
                align-items: center;
                padding: 0 1.25rem;
                z-index: 99;
                box-shadow: 0 1px 6px rgba(44, 26, 14, .05)
            }

            .tb-title {
                font-size: .78rem;
                color: var(--muted)
            }

            .tb-title strong {
                color: var(--earth);
                font-size: .9rem;
                display: block;
                line-height: 1.2
            }

            .main {
                margin-left: var(--sw);
                margin-top: var(--th);
                padding: 1.3rem;
                min-height: calc(100vh - var(--th))
            }

            .card-n {
                background: #fff;
                border-radius: 12px;
                border: 1px solid var(--border);
                overflow: hidden;
                margin-bottom: 1rem
            }

            .card-hd {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: .75rem 1rem;
                border-bottom: 1px solid #F5F0EB;
                font-size: .86rem;
                font-weight: 500
            }

            .card-bd {
                padding: 1rem
            }

            .kpi {
                background: #fff;
                border-radius: 12px;
                padding: 1rem 1.1rem;
                border: 1px solid var(--border);
                display: flex;
                flex-direction: column;
                gap: 2px
            }

            .kpi i {
                font-size: 1.35rem;
                margin-bottom: 3px
            }

            .kpi-val {
                font-size: 1.15rem;
                font-weight: 700
            }

            .kpi-lbl {
                font-size: .68rem;
                color: var(--muted);
                text-transform: uppercase;
                letter-spacing: .04em
            }

            .btn-sp {
                background: var(--sp);
                color: #fff;
                border: none;
                border-radius: 8px;
                padding: .42rem .85rem;
                font-size: .82rem;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                gap: 5px;
                text-decoration: none;
                transition: background .2s
            }

            .btn-sp:hover {
                background: var(--spd);
                color: #fff
            }

            .btn-out {
                background: none;
                border: 1px solid var(--sp);
                color: var(--sp);
                border-radius: 8px;
                padding: .42rem .85rem;
                font-size: .82rem;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                gap: 5px;
                text-decoration: none;
                transition: all .2s
            }

            .btn-out:hover {
                background: var(--sp);
                color: #fff
            }

            .fl-label {
                font-size: .76rem;
                font-weight: 500;
                color: #4A2C17;
                text-transform: uppercase;
                letter-spacing: .04em;
                margin-bottom: .3rem;
                display: block
            }

            .form-control,
            .form-select {
                border: 1.5px solid var(--border);
                border-radius: 8px;
                font-size: .86rem;
                color: var(--earth)
            }

            .form-control:focus,
            .form-select:focus {
                border-color: var(--sp);
                box-shadow: 0 0 0 3px rgba(200, 87, 27, .1);
                outline: none
            }

            .table th {
                font-size: .72rem;
                text-transform: uppercase;
                letter-spacing: .04em;
                font-weight: 500;
                color: var(--muted);
                border-bottom: 1px solid var(--border) !important
            }

            .table td {
                font-size: .83rem;
                vertical-align: middle;
                border-color: #F5F0EB
            }

            .bk {
                background: #D1FAE5;
                color: #065F46;
                padding: 1px 8px;
                border-radius: 10px;
                font-size: .73rem;
                font-weight: 500
            }

            .bw {
                background: #FEF3C7;
                color: #92400E;
                padding: 1px 8px;
                border-radius: 10px;
                font-size: .73rem;
                font-weight: 500
            }

            .bd {
                background: #FEE2E2;
                color: #991B1B;
                padding: 1px 8px;
                border-radius: 10px;
                font-size: .73rem;
                font-weight: 500
            }

            .bi2 {
                background: #EFF6FF;
                color: #1D4ED8;
                padding: 1px 8px;
                border-radius: 10px;
                font-size: .73rem;
                font-weight: 500
            }

            .page-hd {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                margin-bottom: 1.2rem
            }

            .page-title {
                font-size: 1.35rem;
                font-weight: 700;
                margin: 0
            }

            .page-sub {
                font-size: .8rem;
                color: var(--muted);
                margin: .1rem 0 0
            }

            .flash-ok {
                display: flex;
                align-items: center;
                gap: 9px;
                padding: .65rem 1rem;
                border-radius: 8px;
                background: #D1FAE5;
                border: 1px solid #A7F3D0;
                color: #065F46;
                font-size: .84rem;
                margin-bottom: .9rem
            }

            .flash-err {
                display: flex;
                align-items: center;
                gap: 9px;
                padding: .65rem 1rem;
                border-radius: 8px;
                background: #FEE2E2;
                border: 1px solid #FECACA;
                color: #991B1B;
                font-size: .84rem;
                margin-bottom: .9rem
            }

            .stock-bar {
                height: 5px;
                background: #F0E6DC;
                border-radius: 3px;
                overflow: hidden;
                margin-top: 3px
            }

            .stock-fill {
                height: 100%;
                border-radius: 3px
            }

            @media(max-width:991px) {
                .sidebar {
                    transform: translateX(-100%)
                }

                .topbar,
                .main {
                    left: 0;
                    margin-left: 0
                }
            }
        </style>
    </head>

    <body>
        <aside class="sidebar">
            <div class="sb-logo">
                <div class="sb-ico">N</div>
                <div>
                    <div class="sb-nt">NZIP <em>INDUSTRY</em></div>
                    <div class="sb-ns">Gestion des Stocks</div>
                </div>
            </div>
            <div class="sb-mod">📦 Stocks</div>
            <nav class="sb-nav">
                <?php foreach ($menus as $m):
                    $cls = $m['key'] === $active ? 'sb-item active' : 'sb-item';
                    $badge = '';
if ($m['key']==='alertes' && $NB_ALERTES>0) $badge = ' <span style="background:#DC2626;color:#fff;border-radius:10px;padding:0 6px;font-size:10px;margin-left:auto">'.$NB_ALERTES.'</span>';
if ($m['key']==='signalements' && $NB_SIGNALEMENTS>0) $badge = ' <span style="background:#D97706;color:#fff;border-radius:10px;padding:0 6px;font-size:10px;margin-left:auto">'.$NB_SIGNALEMENTS.'</span>';
                      
                ?>
                    <a href="<?= e($m['url']) ?>" class="<?= $cls ?>"><i class="bi <?= e($m['ico']) ?>"></i><?= e($m['lbl']) ?><?= $badge ?></a>
                <?php endforeach; ?>
                <div class="sb-sep"></div>
                <a href="<?= $b ?>/modules/dashboard/index.php" class="sb-back"><i class="bi bi-arrow-left-circle"></i> Dashboard</a>
            </nav>
            <div class="sb-foot">
                <div class="sb-user"><i class="bi bi-person-circle me-1"></i><?= $S_NOM ?></div>
                <a href="<?= $b ?>/modules/auth/logout.php" class="sb-lo" title="Déconnexion"><i class="bi bi-box-arrow-left"></i></a>
            </div>
        </aside>
        <nav class="topbar">
            <div class="tb-title"><span>📦 Stocks</span><strong><?= e($title) ?></strong></div>
            <div class="ms-auto" style="font-size:.78rem;color:var(--muted)">
                <i class="bi bi-person-circle me-1"></i><?= $S_NOM ?> · <span style="color:var(--sp)"><?= $S_ROLE ?></span>
            </div>
        </nav>
        <main class="main">
        <?php
        if (!empty($_SESSION['flash_ok'])) {
            echo '<div class="flash-ok"><i class="bi bi-check-circle-fill"></i>' . e($_SESSION['flash_ok']) . '</div>';
            unset($_SESSION['flash_ok']);
        }
        if (!empty($_SESSION['flash_err'])) {
            echo '<div class="flash-err"><i class="bi bi-exclamation-circle-fill"></i>' . e($_SESSION['flash_err']) . '</div>';
            unset($_SESSION['flash_err']);
        }
    }

    function pageClose(): void
    {
        echo '</main>
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
$.extend(true,$.fn.dataTable.defaults,{
  language:{url:"https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json"},
  pageLength:25,responsive:true
});
const Toast=Swal.mixin({toast:true,position:"top-end",showConfirmButton:false,timer:3000,timerProgressBar:true});
function toastOk(m){Toast.fire({icon:"success",title:m})}
function toastErr(m){Toast.fire({icon:"error",title:m})}
async function confirmDel(msg="Supprimer cet élément ?"){
  const r=await Swal.fire({title:msg,icon:"warning",showCancelButton:true,confirmButtonColor:"#C8571B",cancelButtonText:"Annuler",confirmButtonText:"Oui, supprimer"});
  return r.isConfirmed;
}
</script>';
    }
