<?php
// ============================================================
//  NZIP INDUSTRY GC — Init partagé module RH
//  Fichier : modules/rh/_init.php
// ============================================================

session_name('NZIP_SESS');
if (session_status() === PHP_SESSION_NONE) session_start();

define('BASE_URL',  'http://nzip:8080');
define('BASE_PATH', dirname(__DIR__, 2));
define('CURRENCY',  'FCFA');

// ── Auth ──────────────────────────────────────────────────────
if (empty($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/modules/auth/login.php'); exit;
}
$roles_ok = ['super_admin', 'admin', 'gestionnaire_rh'];
if (!in_array($_SESSION['role'] ?? '', $roles_ok)) {
    http_response_code(403);
    die('<p style="font-family:sans-serif;color:red;padding:2rem">⛔ Accès refusé au module RH.</p>');
}

// ── BDD ───────────────────────────────────────────────────────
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

// ── Helpers généraux ──────────────────────────────────────────
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function fmt(float $n, int $d = 0): string { return number_format($n, $d, ',', ' '); }
function fdate(string $d): string { return empty($d)||$d==='0000-00-00' ? '—' : date('d/m/Y', strtotime($d)); }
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

// ── Helpers métier RH ─────────────────────────────────────────

/**
 * Calcule l'âge en années à partir d'une date de naissance
 */
function calculAge(string $date_naissance): int {
    if (empty($date_naissance) || $date_naissance === '0000-00-00') return 0;
    return (int)(new DateTime())->diff(new DateTime($date_naissance))->y;
}

/**
 * Calcule l'ancienneté en années et mois
 */
function calculAnciennete(string $date_embauche): string {
    if (empty($date_embauche)) return '—';
    $diff = (new DateTime())->diff(new DateTime($date_embauche));
    $annees = $diff->y;
    $mois   = $diff->m;
    if ($annees === 0) return "$mois mois";
    return "$annees an(s) $mois mois";
}

/**
 * Calcule le nombre de jours entre deux dates
 */
function nbJours(string $debut, string $fin): int {
    if (empty($debut) || empty($fin)) return 0;
    $d = new DateTime($debut);
    $f = new DateTime($fin);
    return max(0, (int)$f->diff($d)->days + 1);
}

/**
 * Génère un matricule employé unique
 */
function genererMatricule(PDO $pdo): string {
    $count = (int)$pdo->query("SELECT COUNT(*) FROM employes")->fetchColumn() + 1;
    return 'EMP-' . date('Y') . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
}

/**
 * Badge statut employé
 */
function badgeEmploye(string $statut): string {
    $map = [
        'actif'    => ['bk',  '✅ Actif'],
        'suspendu' => ['bw',  '⏸️ Suspendu'],
        'licencié' => ['bd',  '❌ Licencié'],
    ];
    [$cls, $label] = $map[$statut] ?? ['', $statut];
    return "<span class=\"$cls\">$label</span>";
}

/**
 * Badge statut congé
 */
function badgeConge(string $statut): string {
    $map = [
        'en attente' => ['bw',  '⏳ En attente'],
        'approuvé'   => ['bk',  '✅ Approuvé'],
        'refusé'     => ['bd',  '❌ Refusé'],
    ];
    [$cls, $label] = $map[$statut] ?? ['', $statut];
    return "<span class=\"$cls\">$label</span>";
}

/**
 * Badge statut présence
 */
function badgePresence(string $statut): string {
    $map = [
        'présent'  => ['bk',  '✅ Présent'],
        'absent'   => ['bd',  '❌ Absent'],
        'retard'   => ['bw',  '⚠️ Retard'],
        'mission'  => ['bi2', '🚀 Mission'],
        'congé'    => ['',    '🏖️ Congé'],
    ];
    [$cls, $label] = $map[$statut] ?? ['', $statut];
    return "<span class=\"$cls\">$label</span>";
}

/**
 * Badge statut salaire
 */
function badgeSalaire(string $statut): string {
    return $statut === 'payé'
        ? '<span class="bk">✅ Payé</span>'
        : '<span class="bw">⏳ En attente</span>';
}

/**
 * Formate un montant en FCFA
 */
function fmtMontant(float $n, bool $symbole = true): string {
    $f = number_format($n, 0, ',', ' ');
    return $symbole ? $f . ' FCFA' : $f;
}

/**
 * Calcule le salaire net à partir du brut
 * Cotisations Cameroun (simplifiées) :
 *   - CNPS part salariale : 2,8%
 *   - IRPP : calculé par tranche
 */
function calculSalaireNet(float $brut, float $primes = 0, float $avances = 0, float $deductions = 0): array {
    $brut_total = $brut + $primes;

    // CNPS salarié (2.8%)
    $cnps       = round($brut_total * 0.028, 0);

    // Base imposable IRPP = brut - CNPS - abattement 30%
    $base_irpp  = max(0, $brut_total - $cnps);
    $abattement = round($base_irpp * 0.30, 0);
    $base_nette = $base_irpp - $abattement;

    // IRPP par tranches annuelles (converti en mensuel)
    $irpp_annuel = 0;
    $base_annuelle = $base_nette * 12;
    $tranches = [
        [500000,  0.10],
        [500000,  0.155],
        [500000,  0.20],
        [500000,  0.245],
        [PHP_INT_MAX, 0.35],
    ];
    $restant = $base_annuelle;
    foreach ($tranches as [$limite, $taux]) {
        if ($restant <= 0) break;
        $imposable    = min($restant, $limite);
        $irpp_annuel += $imposable * $taux;
        $restant     -= $imposable;
    }
    $irpp_mensuel = round($irpp_annuel / 12, 0);

    $total_retenues = $cnps + $irpp_mensuel + $avances + $deductions;
    $net            = max(0, $brut_total - $total_retenues);

    return [
        'brut'          => $brut_total,
        'cnps'          => $cnps,
        'irpp'          => $irpp_mensuel,
        'avances'       => $avances,
        'deductions'    => $deductions,
        'total_retenues'=> $total_retenues,
        'net'           => $net,
    ];
}

// ── Session vars ──────────────────────────────────────────────
$S_NOM  = e($_SESSION['user_nom']  ?? 'Admin');
$S_ROLE = e($_SESSION['role']      ?? '');
$S_ID   = (int)($_SESSION['user_id'] ?? 0);

// Badges sidebar
try {
    $today = date('Y-m-d');
    $NB_CONGES_ATT  = (int)$pdo->query("SELECT COUNT(*) FROM conges WHERE statut='en attente'")->fetchColumn();
    $NB_CONTRATS_EXP= (int)$pdo->prepare("SELECT COUNT(*) FROM contrats WHERE statut='actif' AND date_fin IS NOT NULL AND date_fin <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)")->execute() ?
        $pdo->query("SELECT COUNT(*) FROM contrats WHERE statut='actif' AND date_fin IS NOT NULL AND date_fin <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)")->fetchColumn() : 0;
    $NB_SALAIRES_ATT= (int)$pdo->prepare("SELECT COUNT(*) FROM salaires WHERE statut='en attente' AND mois=? AND annee=?")->execute([date('n'), date('Y')]) ?
        $pdo->query("SELECT COUNT(*) FROM salaires WHERE statut='en attente' AND mois=".date('n')." AND annee=".date('Y'))->fetchColumn() : 0;
} catch (Exception $e) {
    $NB_CONGES_ATT = $NB_CONTRATS_EXP = $NB_SALAIRES_ATT = 0;
}

// ── Layout ────────────────────────────────────────────────────
function pageOpen(string $title, string $subtitle = '', string $active = ''): void {
    global $S_NOM, $S_ROLE, $NB_CONGES_ATT, $NB_CONTRATS_EXP, $NB_SALAIRES_ATT;
    $b = BASE_URL;

    $menus = [
        ['key'=>'index',     'url'=>"$b/modules/rh/",                'ico'=>'bi-grid',             'lbl'=>'Tableau de bord'],
        ['key'=>'employes',  'url'=>"$b/modules/rh/employes.php",    'ico'=>'bi-person-badge',     'lbl'=>'Employés'],
        ['key'=>'contrats',  'url'=>"$b/modules/rh/contrats.php",    'ico'=>'bi-file-earmark-check','lbl'=>'Contrats',     'badge'=>$GLOBALS['NB_CONTRATS_EXP']],
        ['key'=>'presences', 'url'=>"$b/modules/rh/presences.php",   'ico'=>'bi-calendar-check',   'lbl'=>'Présences'],
        ['key'=>'conges',    'url'=>"$b/modules/rh/conges.php",      'ico'=>'bi-calendar-x',       'lbl'=>'Congés',       'badge'=>$GLOBALS['NB_CONGES_ATT']],
        ['key'=>'salaires',  'url'=>"$b/modules/rh/salaires.php",    'ico'=>'bi-cash-coin',        'lbl'=>'Salaires',     'badge'=>$GLOBALS['NB_SALAIRES_ATT']],
        ['key'=>'sanctions', 'url'=>"$b/modules/rh/sanctions.php",   'ico'=>'bi-exclamation-circle','lbl'=>'Sanctions'],
    ];
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?> — NZIP RH</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<!-- jQuery en head pour scripts inline -->
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<script>
function fmtFCFA(n) { return new Intl.NumberFormat('fr-FR').format(Math.round(n)) + ' FCFA'; }
</script>
<style>
:root{
    --rh:#0F766E;--rh-d:#0D5E56;--rh-light:#CCFBF1;
    --gold:#D4A847;--earth:#2C1A0E;--cream:#FDF6EC;
    --muted:#9A7B6A;--border:#E2D0C0;
    --sw:245px;--th:58px;
}
*,*::before,*::after{box-sizing:border-box}
body{font-family:"DM Sans",sans-serif;background:#F5F0EB;color:var(--earth);margin:0}

/* ── Sidebar ── */
.sidebar{position:fixed;top:0;left:0;bottom:0;width:var(--sw);background:#082820;display:flex;flex-direction:column;z-index:100}
.sb-logo{display:flex;align-items:center;gap:9px;padding:.9rem 1rem;border-bottom:1px solid rgba(255,255,255,.07)}
.sb-ico{width:34px;height:34px;min-width:34px;background:linear-gradient(135deg,var(--rh),var(--gold));border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:16px}
.sb-nt{font-size:.8rem;font-weight:600;color:#fff}.sb-nt em{color:#99F6E4;font-style:normal}
.sb-ns{font-size:.63rem;color:rgba(255,255,255,.35)}
.sb-mod{padding:.5rem 1rem .2rem;font-size:.63rem;letter-spacing:.1em;color:rgba(255,255,255,.3);text-transform:uppercase}
.sb-nav{flex:1;overflow-y:auto;padding:.2rem 0;scrollbar-width:thin;scrollbar-color:rgba(255,255,255,.1) transparent}
.sb-item{display:flex;align-items:center;gap:9px;padding:.48rem 1rem;color:rgba(255,255,255,.55);font-size:.81rem;text-decoration:none;transition:all .2s;border-right:3px solid transparent}
.sb-item:hover{color:#fff;background:rgba(255,255,255,.06)}
.sb-item.active{color:#fff;background:rgba(15,118,110,.3);border-right-color:var(--rh)}
.sb-item.active i{color:#99F6E4}
.sb-item i{font-size:13px;min-width:15px}
.sb-badge{background:#DC2626;color:#fff;border-radius:10px;padding:0 6px;font-size:10px;margin-left:auto;min-width:18px;text-align:center}
.sb-sep{height:1px;background:rgba(255,255,255,.07);margin:.3rem .8rem}
.sb-back{display:flex;align-items:center;gap:8px;padding:.45rem 1rem;color:rgba(255,255,255,.3);font-size:.77rem;text-decoration:none}
.sb-back:hover{color:rgba(255,255,255,.6)}
.sb-foot{padding:.65rem 1rem;border-top:1px solid rgba(255,255,255,.07);display:flex;justify-content:space-between;align-items:center}
.sb-user{font-size:.72rem;color:rgba(255,255,255,.4);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:180px}
.sb-lo{color:rgba(255,255,255,.3);text-decoration:none;font-size:15px}.sb-lo:hover{color:#f87171}

/* ── Topbar ── */
.topbar{position:fixed;top:0;left:var(--sw);right:0;height:var(--th);background:#fff;border-bottom:1px solid var(--border);display:flex;align-items:center;padding:0 1.25rem;z-index:99;box-shadow:0 1px 6px rgba(44,26,14,.05)}
.tb-title{font-size:.78rem;color:var(--muted)}.tb-title strong{color:var(--earth);font-size:.9rem;display:block;line-height:1.2}

/* ── Main ── */
.main{margin-left:var(--sw);margin-top:var(--th);padding:1.3rem;min-height:calc(100vh - var(--th))}

/* ── Cards ── */
.card-n{background:#fff;border-radius:12px;border:1px solid var(--border);overflow:hidden;margin-bottom:1rem}
.card-hd{display:flex;justify-content:space-between;align-items:center;padding:.75rem 1rem;border-bottom:1px solid #F5F0EB;font-size:.86rem;font-weight:500}
.card-bd{padding:1rem}

/* ── KPI ── */
.kpi{background:#fff;border-radius:12px;padding:1rem 1.1rem;border:1px solid var(--border);display:flex;flex-direction:column;gap:2px}
.kpi i{font-size:1.35rem;margin-bottom:3px}.kpi-val{font-size:1.15rem;font-weight:700}.kpi-lbl{font-size:.68rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}

/* ── Boutons ── */
.btn-rh{background:var(--rh);color:#fff;border:none;border-radius:8px;padding:.42rem .85rem;font-size:.82rem;cursor:pointer;display:inline-flex;align-items:center;gap:5px;text-decoration:none;transition:background .2s}
.btn-rh:hover{background:var(--rh-d);color:#fff}
.btn-sp{background:#C8571B;color:#fff;border:none;border-radius:8px;padding:.42rem .85rem;font-size:.82rem;cursor:pointer;display:inline-flex;align-items:center;gap:5px;text-decoration:none}
.btn-sp:hover{background:#8B3A12;color:#fff}
.btn-out{background:none;border:1px solid var(--border);color:var(--earth);border-radius:8px;padding:.42rem .85rem;font-size:.82rem;cursor:pointer;display:inline-flex;align-items:center;gap:5px;text-decoration:none;transition:all .2s}
.btn-out:hover{border-color:var(--rh);color:var(--rh)}

/* ── Formulaires ── */
.fl-label{font-size:.76rem;font-weight:500;color:#4A2C17;text-transform:uppercase;letter-spacing:.04em;margin-bottom:.3rem;display:block}
.form-control,.form-select{border:1.5px solid var(--border);border-radius:8px;font-size:.86rem;color:var(--earth)}
.form-control:focus,.form-select:focus{border-color:var(--rh);box-shadow:0 0 0 3px rgba(15,118,110,.1);outline:none}

/* ── Tables ── */
.table th{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;font-weight:500;color:var(--muted);border-bottom:1px solid var(--border)!important}
.table td{font-size:.83rem;vertical-align:middle;border-color:#F5F0EB}

/* ── Badges ── */
.bk {background:#D1FAE5;color:#065F46;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bw {background:#FEF3C7;color:#92400E;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bd {background:#FEE2E2;color:#991B1B;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bi2{background:#EFF6FF;color:#1D4ED8;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.brh{background:var(--rh-light);color:var(--rh-d);padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}

/* ── Carte employé ── */
.emp-card{background:#fff;border-radius:12px;border:1px solid var(--border);padding:1.1rem;display:flex;flex-direction:column;gap:8px;transition:transform .2s,box-shadow .2s}
.emp-card:hover{transform:translateY(-2px);box-shadow:0 6px 20px rgba(44,26,14,.08)}
.emp-avatar{width:52px;height:52px;border-radius:50%;object-fit:cover;border:3px solid var(--rh-light)}
.emp-avatar-placeholder{width:52px;height:52px;border-radius:50%;background:var(--rh-light);display:flex;align-items:center;justify-content:center;font-size:1.3rem;color:var(--rh);font-weight:700;border:3px solid var(--rh-light)}

/* ── Progress ── */
.prog-bar{height:5px;background:#F0E6DC;border-radius:3px;overflow:hidden}
.prog-fill{height:100%;border-radius:3px;transition:width .3s}

/* ── Page header ── */
.page-hd{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:1.2rem}
.page-title{font-size:1.35rem;font-weight:700;margin:0}.page-sub{font-size:.8rem;color:var(--muted);margin:.1rem 0 0}

/* ── Flash ── */
.flash-ok {display:flex;align-items:center;gap:9px;padding:.65rem 1rem;border-radius:8px;background:#D1FAE5;border:1px solid #A7F3D0;color:#065F46;font-size:.84rem;margin-bottom:.9rem}
.flash-err{display:flex;align-items:center;gap:9px;padding:.65rem 1rem;border-radius:8px;background:#FEE2E2;border:1px solid #FECACA;color:#991B1B;font-size:.84rem;margin-bottom:.9rem}

/* ── Fiche de paie ── */
.fiche-paie{font-family:Arial,sans-serif;max-width:680px;margin:0 auto;font-size:12px}
.fiche-paie table{width:100%;border-collapse:collapse;margin-bottom:.8rem}
.fiche-paie th{background:#0F766E;color:#fff;padding:.4rem .6rem;text-align:left;font-size:11px}
.fiche-paie td{padding:.35rem .6rem;border-bottom:1px solid #CCFBF1}
.fiche-paie .total-row td{font-weight:700;background:#F0FDF4}
.fiche-paie .net-row td{background:#0F766E;color:#fff;font-weight:700;font-size:14px}

@media(max-width:991px){.sidebar{transform:translateX(-100%)}.topbar,.main{left:0;margin-left:0}}
</style>
</head>
<body>

<aside class="sidebar">
  <div class="sb-logo">
    <div class="sb-ico">👥</div>
    <div>
      <div class="sb-nt">NZIP <em>INDUSTRY</em></div>
      <div class="sb-ns">Module RH</div>
    </div>
  </div>
  <div class="sb-mod">👥 Ressources Humaines</div>
  <nav class="sb-nav">
    <?php foreach ($menus as $m):
        $cls   = $m['key'] === $active ? 'sb-item active' : 'sb-item';
        $badge = !empty($m['badge']) && $m['badge'] > 0
            ? "<span class=\"sb-badge\">{$m['badge']}</span>" : '';
    ?>
    <a href="<?= e($m['url']) ?>" class="<?= $cls ?>">
      <i class="bi <?= e($m['ico']) ?>"></i>
      <?= e($m['lbl']) ?>
      <?= $badge ?>
    </a>
    <?php endforeach; ?>
    <div class="sb-sep"></div>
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

<nav class="topbar">
  <div class="tb-title">
    <span>👥 RH</span>
    <strong><?= e($title) ?></strong>
  </div>
  <?php if (!empty($subtitle)): ?>
  <div class="ms-2" style="font-size:.78rem;color:var(--muted)"> — <?= e($subtitle) ?></div>
  <?php endif; ?>
  <div class="ms-auto" style="font-size:.78rem;color:var(--muted)">
    <i class="bi bi-person-circle me-1"></i><?= $S_NOM ?>
    · <span style="color:var(--rh)"><?= $S_ROLE ?></span>
  </div>
</nav>

<main class="main">
<?php
    if (!empty($_SESSION['flash_ok'])) {
        echo '<div class="flash-ok"><i class="bi bi-check-circle-fill"></i>'.e($_SESSION['flash_ok']).'</div>';
        unset($_SESSION['flash_ok']);
    }
    if (!empty($_SESSION['flash_err'])) {
        echo '<div class="flash-err"><i class="bi bi-exclamation-circle-fill"></i>'.e($_SESSION['flash_err']).'</div>';
        unset($_SESSION['flash_err']);
    }
}

// ── pageClose ─────────────────────────────────────────────────
function pageClose(): void {
    echo '</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
$.extend(true, $.fn.dataTable.defaults, {
    language:{
        url:"https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json",
        emptyTable:"Aucune donnée disponible"
    },
    pageLength:25
});
const Toast = Swal.mixin({
    toast:true, position:"top-end",
    showConfirmButton:false, timer:3200, timerProgressBar:true
});
function toastOk(m)  { Toast.fire({icon:"success",title:m}); }
function toastErr(m) { Toast.fire({icon:"error",  title:m}); }
async function confirmDel(msg="Supprimer ?") {
    const r = await Swal.fire({
        title:msg, icon:"warning", showCancelButton:true,
        confirmButtonColor:"#0F766E",
        cancelButtonText:"Annuler",
        confirmButtonText:"Oui, confirmer"
    });
    return r.isConfirmed;
}
function ajaxPost(url, data) {
    return fetch(url, {
        method:"POST",
        headers:{
            "Content-Type":"application/x-www-form-urlencoded",
            "X-Requested-With":"XMLHttpRequest"
        },
        body: new URLSearchParams(data)
    }).then(r => r.json());
}
</script>
</body></html>';
}
