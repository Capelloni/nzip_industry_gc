<?php
require_once '_init.php';

// ── Filtres ───────────────────────────────────────────────────
$filtre_user   = (int)($_GET['user_id'] ?? 0);
$filtre_module = $_GET['module'] ?? '';
$filtre_date_d = $_GET['date_d'] ?? date('Y-m-01');
$filtre_date_f = $_GET['date_f'] ?? date('Y-m-d');
$filtre_q      = trim($_GET['q'] ?? '');

$sql = "
    SELECT l.*, CONCAT(u.nom,' ',u.prenom) AS operateur, u.email
    FROM logs_actions l
    LEFT JOIN users u ON l.user_id = u.id
    WHERE DATE(l.created_at) BETWEEN ? AND ?
";
$params = [$filtre_date_d, $filtre_date_f];
if ($filtre_user)   { $sql .= " AND l.user_id = ?"; $params[] = $filtre_user; }
if ($filtre_module) { $sql .= " AND l.module = ?";  $params[] = $filtre_module; }
if ($filtre_q !== '') { $sql .= " AND (l.action LIKE ? OR l.detail LIKE ?)"; $params[] = "%$filtre_q%"; $params[] = "%$filtre_q%"; }
$sql .= " ORDER BY l.created_at DESC LIMIT 500";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// ── Stats rapides ─────────────────────────────────────────────
$total_periode = count($logs);
$connexions    = count(array_filter($logs, fn($l) => $l['action'] === 'login'));
$nb_users_actifs_periode = count(array_unique(array_column($logs, 'user_id')));

$users_list   = $pdo->query("SELECT id, nom, prenom FROM users ORDER BY nom")->fetchAll();
$modules_list = $pdo->query("SELECT DISTINCT module FROM logs_actions WHERE module IS NOT NULL ORDER BY module")->fetchAll(PDO::FETCH_COLUMN);

pageOpen('Journal des actions', 'Traçabilité des connexions et opérations', 'journal');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📋 Journal des actions</div>
    <div class="page-sub"><?= count($logs) ?> événement(s) sur la période</div>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-3">
  <div class="col-md-4">
    <div class="kpi">
      <i class="bi bi-list-check" style="color:var(--usr)"></i>
      <div class="kpi-val" style="color:var(--usr)"><?= $total_periode ?></div>
      <div class="kpi-lbl">Actions enregistrées</div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="kpi">
      <i class="bi bi-box-arrow-in-right" style="color:#0284C7"></i>
      <div class="kpi-val"><?= $connexions ?></div>
      <div class="kpi-lbl">Connexions</div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="kpi">
      <i class="bi bi-people" style="color:#10B981"></i>
      <div class="kpi-val"><?= $nb_users_actifs_periode ?></div>
      <div class="kpi-lbl">Utilisateurs actifs (période)</div>
    </div>
  </div>
</div>

<!-- ── Filtres ── -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-2">
        <label class="fl-label">Du</label>
        <input type="date" name="date_d" class="form-control form-control-sm" value="<?= e($filtre_date_d) ?>">
      </div>
      <div class="col-md-2">
        <label class="fl-label">Au</label>
        <input type="date" name="date_f" class="form-control form-control-sm" value="<?= e($filtre_date_f) ?>">
      </div>
      <div class="col-md-3">
        <label class="fl-label">Utilisateur</label>
        <select name="user_id" class="form-select form-select-sm">
          <option value="0">Tous</option>
          <?php foreach ($users_list as $u): ?>
          <option value="<?= $u['id'] ?>" <?= $filtre_user===$u['id']?'selected':'' ?>><?= e($u['nom'].' '.$u['prenom']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="fl-label">Module</label>
        <select name="module" class="form-select form-select-sm">
          <option value="">Tous</option>
          <?php foreach ($modules_list as $m): ?>
          <option value="<?= e($m) ?>" <?= $filtre_module===$m?'selected':'' ?>><?= e($m) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="fl-label">Recherche</label>
        <input type="text" name="q" class="form-control form-control-sm" value="<?= e($filtre_q) ?>" placeholder="Action, détail…">
      </div>
      <div class="col-md-1">
        <button type="submit" class="btn-usr w-100" style="justify-content:center"><i class="bi bi-search"></i></button>
      </div>
    </form>
  </div>
</div>

<!-- ── Tableau journal ── -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblJournal" class="table table-hover mb-0">
        <thead class="table-light">
          <tr><th>Date/Heure</th><th>Utilisateur</th><th>Module</th><th>Action</th><th>Détail</th><th>IP</th></tr>
        </thead>
        <tbody>
        <?php foreach ($logs as $l): ?>
          <tr>
            <td style="font-size:.78rem"><?= fdatetime($l['created_at']) ?></td>
            <td style="font-size:.83rem">
              <?= e($l['operateur'] ?: 'Système') ?>
              <?php if ($l['email']): ?><div style="font-size:.7rem;color:var(--muted)"><?= e($l['email']) ?></div><?php endif; ?>
            </td>
            <td><span class="bfn"><?= e($l['module'] ?: '—') ?></span></td>
            <td>
              <?php
                $badgeAction = $l['action'] === 'login' ? 'bk' : (str_contains((string)$l['action'],'suppr') ? 'bd' : 'bi2');
              ?>
              <span class="<?= $badgeAction ?>"><?= e($l['action'] ?: '—') ?></span>
            </td>
            <td style="font-size:.8rem;max-width:280px"><?= e($l['detail'] ?: '—') ?></td>
            <td style="font-size:.76rem;color:var(--muted);font-family:monospace"><?= e($l['ip'] ?: '—') ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    $('#tblJournal').DataTable({ order:[[0,'desc']] });
});
</script>

<?php pageClose(); ?>