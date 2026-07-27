<?php
require_once '_init.php';

// ── AJAX get contrat ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT c.*, e.nom, e.prenom, e.matricule FROM contrats c JOIN employes e ON c.employe_id=e.id WHERE c.id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Contrat introuvable.', 404);
    jsonOk('OK', ['contrat' => $row]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer / Renouveler contrat
    if (in_array($action, ['ajouter', 'renouveler'])) {
        $employe_id = (int)($_POST['employe_id'] ?? 0);
        $type       = $_POST['type']             ?? 'CDI';
        $date_debut = $_POST['date_debut']       ?? date('Y-m-d');
        $date_fin   = $_POST['date_fin']         ?? '';
        $salaire    = (float)str_replace(',','.', $_POST['salaire'] ?? 0);

        if ($employe_id === 0 || $salaire <= 0) {
            flashErr('Employé et salaire obligatoires.');
            header('Location: contrats.php'); exit;
        }

        // Upload fichier contrat
        $fichier = null;
        if (!empty($_FILES['fichier']['name'])) {
            $ext = strtolower(pathinfo($_FILES['fichier']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['pdf','jpg','jpeg','png'])) {
                $dest_dir = BASE_PATH . '/uploads/documents/';
                if (!is_dir($dest_dir)) mkdir($dest_dir, 0755, true);
                $fichier = 'contrat_' . uniqid() . '.' . $ext;
                move_uploaded_file($_FILES['fichier']['tmp_name'], $dest_dir . $fichier);
            }
        }

        try {
            $pdo->beginTransaction();

            // Si renouvellement : clôturer l'ancien contrat actif
            if ($action === 'renouveler') {
                $pdo->prepare("UPDATE contrats SET statut='expiré' WHERE employe_id=? AND statut='actif'")
                    ->execute([$employe_id]);
            }

            $pdo->prepare("INSERT INTO contrats (employe_id,type,date_debut,date_fin,salaire,fichier,statut) VALUES (?,?,?,?,?,?,'actif')")
                ->execute([$employe_id,$type,$date_debut,$date_fin?:null,$salaire,$fichier]);

            // Mettre à jour les infos employé
            $pdo->prepare("UPDATE employes SET type_contrat=?, salaire_base=? WHERE id=?")
                ->execute([$type, $salaire, $employe_id]);

            $pdo->commit();
            flashOk($action === 'renouveler' ? 'Contrat renouvelé avec succès.' : 'Contrat créé avec succès.');
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: contrats.php'); exit;
    }

    // Résilier contrat
    if ($action === 'resilier') {
        $pdo->prepare("UPDATE contrats SET statut='résilié', date_fin=CURDATE() WHERE id=?")->execute([$id]);
        flashOk('Contrat résilié.');
        header('Location: contrats.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre_statut = $_GET['statut']      ?? '';
$employe_id_pre= (int)($_GET['employe_id'] ?? 0);

$sql = "
    SELECT c.*, e.nom, e.prenom, e.matricule, e.poste,
           DATEDIFF(c.date_fin, CURDATE()) AS jours_restants
    FROM contrats c
    JOIN employes e ON c.employe_id = e.id
    WHERE 1=1
";
$params = [];
if ($filtre_statut)  { $sql .= " AND c.statut=?"; $params[] = $filtre_statut; }
if ($employe_id_pre) { $sql .= " AND c.employe_id=?"; $params[] = $employe_id_pre; }
$sql .= " ORDER BY c.date_debut DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$contrats = $stmt->fetchAll();

// Compteurs
$nb_actifs   = (int)$pdo->query("SELECT COUNT(*) FROM contrats WHERE statut='actif'")->fetchColumn();
$nb_expires  = (int)$pdo->query("SELECT COUNT(*) FROM contrats WHERE statut='expiré'")->fetchColumn();
$nb_resilies = (int)$pdo->query("SELECT COUNT(*) FROM contrats WHERE statut='résilié'")->fetchColumn();
$nb_bientot  = (int)$pdo->query("SELECT COUNT(*) FROM contrats WHERE statut='actif' AND date_fin IS NOT NULL AND date_fin BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();

// Employés pour formulaire
$employes = $pdo->query("SELECT id, nom, prenom, matricule, salaire_base, type_contrat FROM employes WHERE statut='actif' ORDER BY nom")->fetchAll();

pageOpen('Contrats', 'Gestion des contrats de travail', 'contrats');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📄 Contrats</div>
    <div class="page-sub">
      <?= $nb_actifs ?> actif(s) &nbsp;·&nbsp;
      <span style="color:<?=$nb_bientot>0?'#EF4444':'inherit'?>"><?= $nb_bientot ?> expire(nt) bientôt</span>
    </div>
  </div>
  <button class="btn-rh" data-bs-toggle="modal" data-bs-target="#modalContrat">
    <i class="bi bi-file-earmark-plus"></i> Nouveau contrat
  </button>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-file-earmark-check" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?=$nb_actifs?></div><div class="kpi-lbl">Actifs</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-exclamation-triangle" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:<?=$nb_bientot>0?'#EF4444':'#10B981'?>"><?=$nb_bientot?></div><div class="kpi-lbl">Expirent (30j)</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-file-earmark-x" style="color:var(--muted)"></i>
      <div class="kpi-val"><?=$nb_expires?></div><div class="kpi-lbl">Expirés</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-file-earmark-minus" style="color:#EF4444"></i>
      <div class="kpi-val"><?=$nb_resilies?></div><div class="kpi-lbl">Résiliés</div></div>
  </div>
</div>

<!-- Filtres statut -->
<div class="d-flex gap-2 mb-3 flex-wrap">
  <a href="contrats.php" class="btn-<?= !$filtre_statut?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">Tous</a>
  <a href="contrats.php?statut=actif"   class="btn-<?= $filtre_statut==='actif'  ?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">✅ Actifs</a>
  <a href="contrats.php?statut=expiré"  class="btn-<?= $filtre_statut==='expiré' ?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">⏰ Expirés</a>
  <a href="contrats.php?statut=résilié" class="btn-<?= $filtre_statut==='résilié'?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">❌ Résiliés</a>
</div>

<!-- Tableau contrats -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblContrats" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Employé</th><th>Type</th><th>Date début</th>
            <th>Date fin</th><th>Salaire</th><th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($contrats as $c):
            $expire_proche = $c['statut']==='actif' && $c['date_fin'] && $c['jours_restants']!==null && $c['jours_restants']<=30 && $c['jours_restants']>=0;
            $smap = ['actif'=>'bk','expiré'=>'bw','résilié'=>'bd'];
        ?>
          <tr <?= $expire_proche?'style="background:rgba(239,68,68,.04)"':'' ?>>
            <td>
              <strong style="font-size:.84rem"><?= e($c['nom'].' '.$c['prenom']) ?></strong>
              <div style="font-size:.71rem;color:var(--muted)"><?= e($c['matricule']) ?> · <?= e($c['poste'] ?: '—') ?></div>
            </td>
            <td><span class="brh"><?= e($c['type']) ?></span></td>
            <td style="font-size:.78rem"><?= fdate($c['date_debut']) ?></td>
            <td style="font-size:.78rem">
              <?php if($c['date_fin']): ?>
                <?= fdate($c['date_fin']) ?>
                <?php if($expire_proche): ?>
                <div style="font-size:.7rem;color:#EF4444;font-weight:600"><?= $c['jours_restants'] ?> jour(s)</div>
                <?php endif; ?>
              <?php else: ?>
                <span style="color:var(--muted)">Indéterminée</span>
              <?php endif; ?>
            </td>
            <td><strong><?= fmtMontant($c['salaire']) ?></strong></td>
            <td><span class="<?= $smap[$c['statut']] ?? '' ?>"><?= ucfirst(e($c['statut'])) ?></span></td>
            <td>
              <div style="display:flex;gap:3px">
                <?php if ($c['fichier']): ?>
                <a href="<?= BASE_URL ?>/uploads/documents/<?= e($c['fichier']) ?>" target="_blank"
                   class="btn btn-sm btn-outline-secondary py-0" title="Voir fichier">
                  <i class="bi bi-file-earmark-pdf"></i>
                </a>
                <?php endif; ?>
                <?php if ($c['statut'] === 'actif'): ?>
                <button class="btn btn-sm btn-outline-primary py-0" title="Renouveler"
                  onclick="ouvrirRenouvellement(<?= $c['employe_id'] ?>,'<?= e($c['nom'].' '.$c['prenom']) ?>',<?= $c['salaire'] ?>,'<?= e($c['type']) ?>')">
                  <i class="bi bi-arrow-repeat"></i>
                </button>
                <form method="POST" style="display:inline" onsubmit="return confirm('Résilier ce contrat ?')">
                  <input type="hidden" name="action" value="resilier">
                  <input type="hidden" name="id"     value="<?= $c['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0" title="Résilier">
                    <i class="bi bi-x-circle"></i>
                  </button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL CONTRAT ══ -->
<div class="modal fade" id="modalContrat" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST" enctype="multipart/form-data" id="formContrat">
        <input type="hidden" name="action" id="cAction" value="ajouter">
        <div class="modal-header" style="background:var(--rh-light)">
          <h5 class="modal-title" id="modalContratTitre">
            <i class="bi bi-file-earmark-plus me-2" style="color:var(--rh)"></i>Nouveau contrat
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="fl-label">Employé *</label>
            <select name="employe_id" id="ctEmploye" class="form-select" required onchange="syncSalaire()">
              <option value="">-- Sélectionner --</option>
              <?php foreach ($employes as $e): ?>
              <option value="<?= $e['id'] ?>" data-salaire="<?= $e['salaire_base'] ?>" data-type="<?= e($e['type_contrat']) ?>"
                <?= $e['id']===$employe_id_pre?'selected':'' ?>>
                <?= e($e['nom'].' '.$e['prenom']) ?> (<?= e($e['matricule']) ?>)
              </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Type de contrat</label>
              <select name="type" id="ctType" class="form-select">
                <option value="CDI">CDI</option>
                <option value="CDD">CDD</option>
                <option value="Stage">Stage</option>
                <option value="Prestataire">Prestataire</option>
              </select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Salaire (FCFA) *</label>
              <input type="number" name="salaire" id="ctSalaire" class="form-control" min="0" step="1" required>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date de début</label>
              <input type="date" name="date_debut" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date de fin (vide si CDI)</label>
              <input type="date" name="date_fin" class="form-control">
            </div>
            <div class="col-12">
              <label class="fl-label">Fichier contrat (PDF/Image)</label>
              <input type="file" name="fichier" class="form-control" accept=".pdf,.jpg,.jpeg,.png">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-rh"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    if ($('#tblContrats').length) $('#tblContrats').DataTable({ order:[[2,'desc']] });
});

function syncSalaire() {
    const sel = document.getElementById('ctEmploye');
    const opt = sel.options[sel.selectedIndex];
    if (opt && opt.dataset.salaire) {
        document.getElementById('ctSalaire').value = opt.dataset.salaire;
        document.getElementById('ctType').value    = opt.dataset.type;
    }
}

function ouvrirRenouvellement(employeId, nom, salaire, type) {
    document.getElementById('cAction').value = 'renouveler';
    document.getElementById('ctEmploye').value = employeId;
    document.getElementById('ctSalaire').value = salaire;
    document.getElementById('ctType').value    = type;
    document.getElementById('modalContratTitre').innerHTML =
        '<i class="bi bi-arrow-repeat me-2" style="color:var(--rh)"></i>Renouveler — ' + nom;
    new bootstrap.Modal(document.getElementById('modalContrat')).show();
}

document.getElementById('modalContrat').addEventListener('hidden.bs.modal', function() {
    document.getElementById('cAction').value = 'ajouter';
    document.getElementById('modalContratTitre').innerHTML =
        '<i class="bi bi-file-earmark-plus me-2" style="color:var(--rh)"></i>Nouveau contrat';
    document.getElementById('formContrat').reset();
});

<?php if ($employe_id_pre): ?>
window.addEventListener('load', function() {
    new bootstrap.Modal(document.getElementById('modalContrat')).show();
});
<?php endif; ?>
</script>

<?php pageClose(); ?>
