<?php
// ============================================================
//  NZIP INDUSTRY GC — Init partagé module Documents
//  Fichier : modules/documents/_init.php
// ============================================================

session_name('NZIP_SESS');
if (session_status() === PHP_SESSION_NONE) session_start();

define('BASE_URL',  'http://nzip:8080');
define('BASE_PATH', dirname(__DIR__, 2));
define('UPLOAD_DIR', BASE_PATH . '/uploads/documents/');
define('UPLOAD_URL', BASE_URL . '/uploads/documents/');
define('MAX_UPLOAD_SIZE', 10 * 1024 * 1024); // 10 Mo

// ── Auth ──────────────────────────────────────────────────────
if (empty($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/modules/auth/login.php'); exit;
}
// Upload/suppression réservés à super_admin/admin ; consultation ouverte à tous les rôles connectés
$roles_upload = ['super_admin', 'admin'];
$S_PEUT_GERER = in_array($_SESSION['role'] ?? '', $roles_upload);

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

// ── Migration défensive : colonne module_lie ──────────────────
try {
    $pdo->exec("ALTER TABLE documents ADD COLUMN module_lie VARCHAR(30) DEFAULT NULL AFTER reference_id");
} catch (Exception $e) {} // colonne déjà existante

// Créer le dossier d'upload si besoin
if (!is_dir(UPLOAD_DIR)) { @mkdir(UPLOAD_DIR, 0775, true); }

// ── Helpers généraux ──────────────────────────────────────────
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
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
function fmtTaille(int $octets): string {
    if ($octets < 1024) return $octets . ' o';
    if ($octets < 1048576) return round($octets / 1024, 1) . ' Ko';
    return round($octets / 1048576, 1) . ' Mo';
}

// ── Helpers métier Documents ────────────────────────────────────

/**
 * Extensions et types MIME autorisés
 */
function extensionsAutorisees(): array {
    return ['pdf','jpg','jpeg','png','doc','docx','xls','xlsx'];
}

/**
 * Modules liables + libellé humain
 */
function modulesLiables(): array {
    return [
        ''            => 'Aucun',
        'achats'      => 'Achat (fournisseur)',
        'ventes'      => 'Vente',
        'employes'    => 'Employé',
        'contrats'    => 'Contrat RH',
        'fournisseurs'=> 'Fournisseur',
        'clients'     => 'Client',
    ];
}

/**
 * Résout un libellé lisible pour un document lié (module_lie + reference_id)
 */
function labelReference(PDO $pdo, ?string $module, ?int $refId): ?string {
    if (!$module || !$refId) return null;
    $map = [
        'achats'       => "SELECT numero AS lbl FROM achats WHERE id=?",
        'ventes'       => "SELECT numero AS lbl FROM ventes WHERE id=?",
        'employes'     => "SELECT CONCAT(nom,' ',prenom) AS lbl FROM employes WHERE id=?",
        'contrats'     => "SELECT CONCAT('Contrat #',id) AS lbl FROM contrats WHERE id=?",
        'fournisseurs' => "SELECT nom AS lbl FROM fournisseurs WHERE id=?",
        'clients'      => "SELECT nom AS lbl FROM clients WHERE id=?",
    ];
    if (!isset($map[$module])) return null;
    $stmt = $pdo->prepare($map[$module]);
    $stmt->execute([$refId]);
    $lbl = $stmt->fetchColumn();
    return $lbl ?: null;
}

/**
 * Traite un upload de fichier, retourne le nom de fichier stocké
 * Lève une Exception en cas d'erreur
 */
function traiterUpload(array $file): string {
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('Erreur lors de l\'envoi du fichier.');
    }
    if ($file['size'] > MAX_UPLOAD_SIZE) {
        throw new Exception('Fichier trop volumineux (max 10 Mo).');
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, extensionsAutorisees())) {
        throw new Exception('Type de fichier non autorisé (' . $ext . ').');
    }
    $nomFichier = 'doc_' . uniqid() . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], UPLOAD_DIR . $nomFichier)) {
        throw new Exception('Impossible d\'enregistrer le fichier sur le serveur.');
    }
    return $nomFichier;
}

// ── Session vars ──────────────────────────────────────────────
$S_NOM  = e($_SESSION['user_nom']  ?? 'Admin');
$S_ROLE = e($_SESSION['role']      ?? '');
$S_ID   = (int)($_SESSION['user_id'] ?? 0);

// Badges sidebar
try {
    $NB_DOCUMENTS = (int)$pdo->query("SELECT COUNT(*) FROM documents")->fetchColumn();
} catch (Exception $e) {
    $NB_DOCUMENTS = 0;
}

// ── Layout ────────────────────────────────────────────────────
function pageOpen(string $title, string $subtitle = '', string $active = ''): void {
    global $S_NOM, $S_ROLE, $NB_DOCUMENTS;
    $b = BASE_URL;

    $menus = [
        ['key'=>'index',      'url'=>"$b/modules/documents/",             'ico'=>'bi-grid',            'lbl'=>'Tableau de bord'],
        ['key'=>'documents',  'url'=>"$b/modules/documents/documents.php",'ico'=>'bi-file-earmark-text','lbl'=>'Tous les documents'],
    ];
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?> — NZIP Documents</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">
<link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&display=swap" rel="stylesheet">
<script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>
<style>
:root{
    --doc:#4338CA;--doc-d:#3730A3;--doc-light:#E0E7FF;
    --gold:#D4A847;--earth:#2C1A0E;--cream:#FDF6EC;
    --muted:#9A7B6A;--border:#E2D0C0;
    --sw:245px;--th:58px;
}
*,*::before,*::after{box-sizing:border-box}
body{font-family:"DM Sans",sans-serif;background:#F5F0EB;color:var(--earth);margin:0}

.sidebar{position:fixed;top:0;left:0;bottom:0;width:var(--sw);background:#12102A;display:flex;flex-direction:column;z-index:100}
.sb-logo{display:flex;align-items:center;gap:9px;padding:.9rem 1rem;border-bottom:1px solid rgba(255,255,255,.07)}
.sb-ico{width:34px;height:34px;min-width:34px;background:linear-gradient(135deg,var(--doc),var(--gold));border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:16px}
.sb-nt{font-size:.8rem;font-weight:600;color:#fff}.sb-nt em{color:#FCD34D;font-style:normal}
.sb-ns{font-size:.63rem;color:rgba(255,255,255,.35)}
.sb-mod{padding:.5rem 1rem .2rem;font-size:.63rem;letter-spacing:.1em;color:rgba(255,255,255,.3);text-transform:uppercase}
.sb-nav{flex:1;overflow-y:auto;padding:.2rem 0}
.sb-item{display:flex;align-items:center;gap:9px;padding:.48rem 1rem;color:rgba(255,255,255,.55);font-size:.81rem;text-decoration:none;transition:all .2s;border-right:3px solid transparent}
.sb-item:hover{color:#fff;background:rgba(255,255,255,.06)}
.sb-item.active{color:#fff;background:rgba(67,56,202,.35);border-right-color:var(--doc)}
.sb-item.active i{color:#FCD34D}
.sb-item i{font-size:13px;min-width:15px}
.sb-badge{background:#DC2626;color:#fff;border-radius:10px;padding:0 6px;font-size:10px;margin-left:auto;min-width:18px;text-align:center}
.sb-sep{height:1px;background:rgba(255,255,255,.07);margin:.3rem .8rem}
.sb-back{display:flex;align-items:center;gap:8px;padding:.45rem 1rem;color:rgba(255,255,255,.3);font-size:.77rem;text-decoration:none}
.sb-back:hover{color:rgba(255,255,255,.6)}
.sb-foot{padding:.65rem 1rem;border-top:1px solid rgba(255,255,255,.07);display:flex;justify-content:space-between;align-items:center}
.sb-user{font-size:.72rem;color:rgba(255,255,255,.4);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:180px}
.sb-lo{color:rgba(255,255,255,.3);text-decoration:none;font-size:15px}.sb-lo:hover{color:#f87171}

.topbar{position:fixed;top:0;left:var(--sw);right:0;height:var(--th);background:#fff;border-bottom:1px solid var(--border);display:flex;align-items:center;padding:0 1.25rem;z-index:99;box-shadow:0 1px 6px rgba(44,26,14,.05)}
.tb-title{font-size:.78rem;color:var(--muted)}.tb-title strong{color:var(--earth);font-size:.9rem;display:block;line-height:1.2}

.main{margin-left:var(--sw);margin-top:var(--th);padding:1.3rem;min-height:calc(100vh - var(--th))}

.card-n{background:#fff;border-radius:12px;border:1px solid var(--border);overflow:hidden;margin-bottom:1rem}
.card-hd{display:flex;justify-content:space-between;align-items:center;padding:.75rem 1rem;border-bottom:1px solid #F5F0EB;font-size:.86rem;font-weight:500}
.card-bd{padding:1rem}

.kpi{background:#fff;border-radius:12px;padding:1rem 1.1rem;border:1px solid var(--border);display:flex;flex-direction:column;gap:2px}
.kpi i{font-size:1.35rem;margin-bottom:3px}.kpi-val{font-size:1.15rem;font-weight:700}.kpi-lbl{font-size:.68rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}

.btn-doc{background:var(--doc);color:#fff;border:none;border-radius:8px;padding:.42rem .85rem;font-size:.82rem;cursor:pointer;display:inline-flex;align-items:center;gap:5px;text-decoration:none;transition:background .2s}
.btn-doc:hover{background:var(--doc-d);color:#fff}
.btn-out{background:none;border:1px solid var(--border);color:var(--earth);border-radius:8px;padding:.42rem .85rem;font-size:.82rem;cursor:pointer;display:inline-flex;align-items:center;gap:5px;text-decoration:none;transition:all .2s}
.btn-out:hover{border-color:var(--doc);color:var(--doc)}

.fl-label{font-size:.76rem;font-weight:500;color:#4A2C17;text-transform:uppercase;letter-spacing:.04em;margin-bottom:.3rem;display:block}
.form-control,.form-select{border:1.5px solid var(--border);border-radius:8px;font-size:.86rem;color:var(--earth)}
.form-control:focus,.form-select:focus{border-color:var(--doc);box-shadow:0 0 0 3px rgba(67,56,202,.1);outline:none}

.table th{font-size:.72rem;text-transform:uppercase;letter-spacing:.04em;font-weight:500;color:var(--muted);border-bottom:1px solid var(--border)!important}
.table td{font-size:.83rem;vertical-align:middle;border-color:#F5F0EB}

.bk {background:#D1FAE5;color:#065F46;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bw {background:#FEF3C7;color:#92400E;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bd {background:#FEE2E2;color:#991B1B;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bi2{background:#EFF6FF;color:#1D4ED8;padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}
.bfn{background:var(--doc-light);color:var(--doc-d);padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500}

.page-hd{display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:1.2rem}
.page-title{font-size:1.35rem;font-weight:700;margin:0}.page-sub{font-size:.8rem;color:var(--muted);margin:.1rem 0 0}

.flash-ok {display:flex;align-items:center;gap:9px;padding:.65rem 1rem;border-radius:8px;background:#D1FAE5;border:1px solid #A7F3D0;color:#065F46;font-size:.84rem;margin-bottom:.9rem}
.flash-err{display:flex;align-items:center;gap:9px;padding:.65rem 1rem;border-radius:8px;background:#FEE2E2;border:1px solid #FECACA;color:#991B1B;font-size:.84rem;margin-bottom:.9rem}

.doc-card{background:#fff;border-radius:12px;border:1px solid var(--border);padding:1rem;transition:transform .2s,box-shadow .2s;display:flex;flex-direction:column;gap:.5rem}
.doc-card:hover{transform:translateY(-2px);box-shadow:0 6px 20px rgba(44,26,14,.08)}
.doc-ico{width:42px;height:42px;border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:1.3rem;background:var(--doc-light);color:var(--doc)}

@media(max-width:991px){.sidebar{transform:translateX(-100%)}.topbar,.main{left:0;margin-left:0}}
</style>
</head>
<body>

<aside class="sidebar">
  <div class="sb-logo">
    <div class="sb-ico">🗂️</div>
    <div>
      <div class="sb-nt">NZIP <em>INDUSTRY</em></div>
      <div class="sb-ns">Module Documents</div>
    </div>
  </div>
  <div class="sb-mod">🗂️ Documents & Archives</div>
  <nav class="sb-nav">
    <?php foreach ($menus as $m):
        $cls   = $m['key'] === $active ? 'sb-item active' : 'sb-item';
        $badge = ($m['key']==='documents' && $NB_DOCUMENTS>0) ? "<span class=\"sb-badge\">{$NB_DOCUMENTS}</span>" : '';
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
    <span>🗂️ Documents</span>
    <strong><?= e($title) ?></strong>
  </div>
  <?php if (!empty($subtitle)): ?>
  <div class="ms-2" style="font-size:.78rem;color:var(--muted)"> — <?= e($subtitle) ?></div>
  <?php endif; ?>
  <div class="ms-auto" style="font-size:.78rem;color:var(--muted)">
    <i class="bi bi-person-circle me-1"></i><?= $S_NOM ?>
    · <span style="color:var(--doc)"><?= $S_ROLE ?></span>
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
async function confirmDel(msg="Confirmer ?") {
    const r = await Swal.fire({
        title:msg, icon:"warning", showCancelButton:true,
        confirmButtonColor:"#4338CA",
        cancelButtonText:"Annuler",
        confirmButtonText:"Oui, confirmer"
    });
    return r.isConfirmed;
}
</script>
</body></html>';
}