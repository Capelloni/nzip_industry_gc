<?php
require_once '_init.php';

// ── AJAX get sanction ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT s.*, e.nom, e.prenom, e.matricule FROM sanctions s JOIN employes e ON s.employe_id=e.id WHERE s.id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Sanction introuvable.', 404);
    jsonOk('OK', ['sanction' => $row]);
}

// ── AJAX historique sanctions employé ─────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'historique') {
    $employe_id = (int)($_GET['employe_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM sanctions WHERE employe_id=? ORDER BY date_sanction DESC");
    $stmt->execute([$employe_id]);
    jsonOk('OK', ['sanctions' => $stmt->fetchAll()]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer sanction
    if ($action === 'creer') {
        $employe_id   = (int)($_POST['employe_id']   ?? 0);
        $type         = $_POST['type']               ?? 'avertissement';
        $motif        = trim($_POST['motif']         ?? '');
        $date_sanction= $_POST['date_sanction']       ?? date('Y-m-d');

        if ($employe_id === 0 || empty($motif)) {
            flashErr('Employé et motif obligatoires.');
            header('Location: sanctions.php'); exit;
        }

        $pdo->prepare("INSERT INTO sanctions (employe_id,type,motif,date_sanction,valideur_id) VALUES (?,?,?,?,?)")
            ->execute([$employe_id,$type,$motif,$date_sanction,$S_ID]);

        // Si licenciement, mettre à jour le statut employé
        if ($type === 'licenciement') {
            $pdo->prepare("UPDATE employes SET statut='licencié' WHERE id=?")->execute([$employe_id]);
        } elseif ($type === 'mise à pied') {
            $pdo->prepare("UPDATE employes SET statut='suspendu' WHERE id=?")->execute([$employe_id]);
        }

        flashOk("Sanction enregistrée : $type.");
        header('Location: sanctions.php'); exit;
    }

    // Supprimer
    if ($action === 'supprimer') {
        $pdo->prepare("DELETE FROM sanctions WHERE id=?")->execute([$id]);
        flashOk('Sanction supprimée.');
        header('Location: sanctions.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre_type = $_GET['type'] ?? '';
$employe_id_pre = (int)($_GET['employe_id'] ?? 0);

$sql = "
    SELECT s.*, e.nom, e.prenom, e.matricule, e.poste, e.departement,
           CONCAT(v.nom,' ',v.prenom) AS valideur
    FROM sanctions s
    JOIN employes e ON s.employe_id = e.id
    LEFT JOIN users v ON s.valideur_id = v.id
    WHERE 1=1
";
$params = [];
if ($filtre_type)     { $sql .= " AND s.type=?";        $params[] = $filtre_type; }
if ($employe_id_pre)  { $sql .= " AND s.employe_id=?";  $params[] = $employe_id_pre; }
$sql .= " ORDER BY s.date_sanction DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$sanctions = $stmt->fetchAll();

// Compteurs par type
$compteurs = [];
foreach (['avertissement','blâme','mise à pied','licenciement'] as $t) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM sanctions WHERE type=?");
    $st->execute([$t]);
    $compteurs[$t] = (int)$st->fetchColumn();
}

// Employés les plus sanctionnés
$top_sanctions = $pdo->query("
    SELECT e.nom, e.prenom, e.matricule, COUNT(s.id) AS nb
    FROM sanctions s JOIN employes e ON s.employe_id=e.id
    GROUP BY s.employe_id
    ORDER BY nb DESC LIMIT 5
")->fetchAll();

$employes = $pdo->query("SELECT id, nom, prenom, matricule FROM employes WHERE statut!='licencié' ORDER BY nom")->fetchAll();

pageOpen('Sanctions', 'Gestion disciplinaire', 'sanctions');
?>

<div class="page-hd">
  <div>
    <div class="page-title">⚠️ Sanctions disciplinaires</div>
    <div class="page-sub"><?= count($sanctions) ?> sanction(s) enregistrée(s)</div>
  </div>
  <button class="btn-rh" data-bs-toggle="modal" data-bs-target="#modalSanction">
    <i class="bi bi-exclamation-triangle"></i> Nouvelle sanction
  </button>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-info-circle" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?=$compteurs['avertissement']?></div><div class="kpi-lbl">Avertissements</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-exclamation-circle" style="color:#EA580C"></i>
      <div class="kpi-val" style="color:#EA580C"><?=$compteurs['blâme']?></div><div class="kpi-lbl">Blâmes</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-pause-circle" style="color:#DC2626"></i>
      <div class="kpi-val" style="color:#DC2626"><?=$compteurs['mise à pied']?></div><div class="kpi-lbl">Mises à pied</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-x-octagon" style="color:#991B1B"></i>
      <div class="kpi-val" style="color:#991B1B"><?=$compteurs['licenciement']?></div><div class="kpi-lbl">Licenciements</div></div>
  </div>
</div>

<div class="row g-3">

  <!-- Liste sanctions -->
  <div class="col-lg-8">

    <!-- Filtres -->
    <div class="d-flex gap-2 mb-3 flex-wrap">
      <a href="sanctions.php" class="btn-<?= !$filtre_type?'rh':'out' ?>" style="font-size:.77rem;padding:.28rem .7rem">Tous</a>
      <a href="sanctions.php?type=avertissement" class="btn-<?= $filtre_type==='avertissement'?'rh':'out' ?>" style="font-size:.77rem;padding:.28rem .7rem">Avertissement</a>
      <a href="sanctions.php?type=blâme" class="btn-<?= $filtre_type==='blâme'?'rh':'out' ?>" style="font-size:.77rem;padding:.28rem .7rem">Blâme</a>
      <a href="sanctions.php?type=mise+à+pied" class="btn-<?= $filtre_type==='mise à pied'?'rh':'out' ?>" style="font-size:.77rem;padding:.28rem .7rem">Mise à pied</a>
      <a href="sanctions.php?type=licenciement" class="btn-<?= $filtre_type==='licenciement'?'rh':'out' ?>" style="font-size:.77rem;padding:.28rem .7rem">Licenciement</a>
    </div>

    <div class="card-n">
      <div class="card-bd p-0">
        <table id="tblSanctions" class="table table-hover mb-0">
          <thead class="table-light">
            <tr><th>Employé</th><th>Type</th><th>Motif</th><th>Date</th><th>Par</th><th>Actions</th></tr>
          </thead>
          <tbody>
          <?php foreach ($sanctions as $s):
            $type_cfg = [
                'avertissement' => ['bw','⚠️'],
                'blâme'         => ['bw','📋'],
                'mise à pied'   => ['bd','⏸️'],
                'licenciement'  => ['bd','🚫'],
            ];
            [$cls, $ico] = $type_cfg[$s['type']] ?? ['',''];
          ?>
            <tr>
              <td>
                <strong style="font-size:.83rem"><?= e($s['nom'].' '.$s['prenom']) ?></strong>
                <div style="font-size:.71rem;color:var(--muted)"><?= e($s['matricule']) ?> · <?= e($s['poste']?:'—') ?></div>
              </td>
              <td><span class="<?=$cls?>"><?= $ico ?> <?= ucfirst(e($s['type'])) ?></span></td>
              <td style="font-size:.8rem;max-width:200px"><?= e($s['motif']) ?></td>
              <td style="font-size:.78rem"><?= fdate($s['date_sanction']) ?></td>
              <td style="font-size:.78rem;color:var(--muted)"><?= e($s['valideur'] ?: '—') ?></td>
              <td>
                <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer cette sanction ?')">
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="id" value="<?= $s['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0"><i class="bi bi-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Top sanctionnés -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-person-exclamation me-2" style="color:#DC2626"></i>Employés les plus sanctionnés</span></div>
      <div class="card-bd p-0">
        <?php if (empty($top_sanctions)): ?>
          <div style="padding:1.2rem;text-align:center;color:#10B981;font-size:.84rem">
            <i class="bi bi-check-circle-fill me-1"></i>Aucune sanction enregistrée 🎉
          </div>
        <?php else: foreach ($top_sanctions as $i => $t): ?>
          <div style="display:flex;justify-content:space-between;align-items:center;padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;align-items:center;gap:8px">
              <div style="width:22px;height:22px;min-width:22px;background:#FEE2E2;color:#DC2626;border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:700"><?=$i+1?></div>
              <div>
                <div style="font-size:.82rem;font-weight:500"><?= e($t['nom'].' '.$t['prenom']) ?></div>
                <div style="font-size:.7rem;color:var(--muted)"><?= e($t['matricule']) ?></div>
              </div>
            </div>
            <span class="bd" style="font-size:.74rem"><?= $t['nb'] ?> sanction(s)</span>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- ══ MODAL SANCTION ══ -->
<div class="modal fade" id="modalSanction" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="creer">
        <div class="modal-header" style="background:#FEE2E2">
          <h5 class="modal-title"><i class="bi bi-exclamation-triangle me-2 text-danger"></i>Nouvelle sanction</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="fl-label">Employé *</label>
            <select name="employe_id" class="form-select" required>
              <option value="">-- Sélectionner --</option>
              <?php foreach ($employes as $e): ?>
              <option value="<?= $e['id'] ?>" <?= $e['id']===$employe_id_pre?'selected':'' ?>>
                <?= e($e['nom'].' '.$e['prenom']) ?> (<?= e($e['matricule']) ?>)
              </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Type de sanction *</label>
              <select name="type" class="form-select" required>
                <option value="avertissement">Avertissement</option>
                <option value="blâme">Blâme</option>
                <option value="mise à pied">Mise à pied</option>
                <option value="licenciement">Licenciement</option>
              </select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date</label>
              <input type="date" name="date_sanction" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-12">
              <label class="fl-label">Motif détaillé *</label>
              <textarea name="motif" class="form-control" rows="3" required
                        placeholder="Décrire les faits reprochés…"></textarea>
            </div>
          </div>
          <div style="background:#FEF3C7;border-radius:8px;padding:.6rem .8rem;margin-top:.8rem;font-size:.78rem;color:#92400E">
            <i class="bi bi-info-circle me-1"></i>
            Une "Mise à pied" suspend automatiquement l'employé. Un "Licenciement" change son statut en licencié.
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-check-lg me-1"></i> Enregistrer la sanction</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    if ($('#tblSanctions').length) $('#tblSanctions').DataTable({ order:[[3,'desc']] });
});

<?php if ($employe_id_pre): ?>
window.addEventListener('load', function() {
    new bootstrap.Modal(document.getElementById('modalSanction')).show();
});
<?php endif; ?>
</script>

<?php pageClose(); ?>
