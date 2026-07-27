<?php
require_once '_init.php';

// ── AJAX get congé ────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT cg.*, e.nom, e.prenom, e.matricule FROM conges cg JOIN employes e ON cg.employe_id=e.id WHERE cg.id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Congé introuvable.', 404);
    jsonOk('OK', ['conge' => $row]);
}

// ── AJAX solde congés employé ─────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'solde') {
    $employe_id = (int)($_GET['employe_id'] ?? 0);
    $annee      = (int)($_GET['annee'] ?? date('Y'));

    // 30 jours de droit annuel (standard Cameroun: 1.5j/mois = 18j min, on prend 30j usuel)
    $droit_annuel = 30;

    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(nb_jours),0) AS jours_pris
        FROM conges
        WHERE employe_id=? AND type='annuel' AND statut='approuvé'
        AND YEAR(date_debut)=?
    ");
    $stmt->execute([$employe_id, $annee]);
    $pris = (int)$stmt->fetchColumn();

    jsonOk('OK', ['droit' => $droit_annuel, 'pris' => $pris, 'restant' => max(0, $droit_annuel - $pris)]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer demande
    if ($action === 'creer') {
        $employe_id = (int)($_POST['employe_id'] ?? 0);
        $type       = $_POST['type']             ?? 'annuel';
        $date_debut = $_POST['date_debut']       ?? '';
        $date_fin   = $_POST['date_fin']         ?? '';
        $motif      = trim($_POST['motif']       ?? '');

        if ($employe_id === 0 || empty($date_debut) || empty($date_fin)) {
            flashErr('Employé et dates obligatoires.');
            header('Location: conges.php'); exit;
        }

        $nb_jours = nbJours($date_debut, $date_fin);
        if ($nb_jours <= 0) { flashErr('Dates invalides.'); header('Location: conges.php'); exit; }

        $pdo->prepare("INSERT INTO conges (employe_id,type,date_debut,date_fin,nb_jours,motif,statut) VALUES (?,?,?,?,?,?,'en attente')")
            ->execute([$employe_id,$type,$date_debut,$date_fin,$nb_jours,$motif]);

        flashOk("Demande de congé créée ($nb_jours jour(s)) — en attente de validation.");
        header('Location: conges.php'); exit;
    }

    // Valider / Refuser
    if ($action === 'traiter') {
        $statut = $_POST['statut'] ?? '';
        if (!in_array($statut, ['approuvé','refusé'])) { flashErr('Statut invalide.'); header('Location: conges.php'); exit; }

        try {
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE conges SET statut=?, valideur_id=?, date_validation=NOW() WHERE id=?")
                ->execute([$statut, $S_ID, $id]);

            // Si approuvé, marquer les présences correspondantes comme "congé"
            if ($statut === 'approuvé') {
                $stmt = $pdo->prepare("SELECT employe_id, date_debut, date_fin FROM conges WHERE id=?");
                $stmt->execute([$id]);
                $cg = $stmt->fetch();
                if ($cg) {
                    $period = new DatePeriod(new DateTime($cg['date_debut']), new DateInterval('P1D'), (new DateTime($cg['date_fin']))->modify('+1 day'));
                    foreach ($period as $d) {
                        $jour = $d->format('Y-m-d');
                        $ex = $pdo->prepare("SELECT id FROM presences WHERE employe_id=? AND jour=?");
                        $ex->execute([$cg['employe_id'], $jour]);
                        if ($ex->fetch()) {
                            $pdo->prepare("UPDATE presences SET statut='congé' WHERE employe_id=? AND jour=?")->execute([$cg['employe_id'], $jour]);
                        } else {
                            $pdo->prepare("INSERT INTO presences (employe_id,jour,statut) VALUES (?,?,'congé')")->execute([$cg['employe_id'], $jour]);
                        }
                    }
                }
            }
            $pdo->commit();
            flashOk('Demande ' . ($statut==='approuvé'?'approuvée ✅':'refusée ❌') . '.');
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : '.$e->getMessage());
        }
        header('Location: conges.php'); exit;
    }

    // Supprimer
    if ($action === 'supprimer') {
        $pdo->prepare("DELETE FROM conges WHERE id=? AND statut='en attente'")->execute([$id]);
        flashOk('Demande supprimée.');
        header('Location: conges.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre_statut = $_GET['statut'] ?? '';
$filtre_type   = $_GET['type']   ?? '';

$sql = "
    SELECT cg.*, e.nom, e.prenom, e.matricule, e.poste,
           CONCAT(v.nom,' ',v.prenom) AS valideur
    FROM conges cg
    JOIN employes e ON cg.employe_id = e.id
    LEFT JOIN users v ON cg.valideur_id = v.id
    WHERE 1=1
";
$params = [];
if ($filtre_statut) { $sql .= " AND cg.statut=?"; $params[] = $filtre_statut; }
if ($filtre_type)   { $sql .= " AND cg.type=?";   $params[] = $filtre_type; }
$sql .= " ORDER BY cg.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$conges = $stmt->fetchAll();

// Compteurs
$nb_attente  = (int)$pdo->query("SELECT COUNT(*) FROM conges WHERE statut='en attente'")->fetchColumn();
$nb_approuve = (int)$pdo->query("SELECT COUNT(*) FROM conges WHERE statut='approuvé'")->fetchColumn();
$nb_refuse   = (int)$pdo->query("SELECT COUNT(*) FROM conges WHERE statut='refusé'")->fetchColumn();
$total_jours = (int)$pdo->query("SELECT COALESCE(SUM(nb_jours),0) FROM conges WHERE statut='approuvé' AND YEAR(date_debut)=".date('Y'))->fetchColumn();

// Employés en congé aujourd'hui
$en_conge_today = $pdo->query("
    SELECT e.nom, e.prenom, cg.date_fin
    FROM conges cg JOIN employes e ON cg.employe_id=e.id
    WHERE cg.statut='approuvé' AND CURDATE() BETWEEN cg.date_debut AND cg.date_fin
")->fetchAll();

$employes = $pdo->query("SELECT id, nom, prenom, matricule FROM employes WHERE statut='actif' ORDER BY nom")->fetchAll();

pageOpen('Congés', 'Gestion des demandes de congé', 'conges');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🏖️ Congés</div>
    <div class="page-sub">
      <?= $total_jours ?> jour(s) de congé pris en <?= date('Y') ?> &nbsp;·&nbsp;
      <span style="color:<?=$nb_attente>0?'#F59E0B':'inherit'?>"><?= $nb_attente ?> en attente</span>
    </div>
  </div>
  <button class="btn-rh" data-bs-toggle="modal" data-bs-target="#modalConge">
    <i class="bi bi-calendar-plus"></i> Nouvelle demande
  </button>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-hourglass-split" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?=$nb_attente?></div><div class="kpi-lbl">En attente</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-check-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?=$nb_approuve?></div><div class="kpi-lbl">Approuvés</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-x-circle" style="color:#EF4444"></i>
      <div class="kpi-val"><?=$nb_refuse?></div><div class="kpi-lbl">Refusés</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-airplane" style="color:var(--rh)"></i>
      <div class="kpi-val"><?= count($en_conge_today) ?></div><div class="kpi-lbl">En congé aujourd'hui</div></div>
  </div>
</div>

<?php if (!empty($en_conge_today)): ?>
<div style="background:var(--rh-light);border-radius:8px;padding:.6rem 1rem;font-size:.84rem;margin-bottom:1rem">
  <i class="bi bi-info-circle me-1" style="color:var(--rh)"></i>
  <strong>Aujourd'hui en congé :</strong>
  <?php foreach ($en_conge_today as $c): ?>
    <?= e($c['nom'].' '.$c['prenom']) ?> (retour <?= fdate($c['date_fin']) ?>) &nbsp;
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- Filtres -->
<div class="d-flex gap-2 mb-3 flex-wrap">
  <a href="conges.php" class="btn-<?= !$filtre_statut?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">Tous</a>
  <a href="conges.php?statut=en+attente" class="btn-<?= $filtre_statut==='en attente'?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">⏳ En attente (<?=$nb_attente?>)</a>
  <a href="conges.php?statut=approuvé"   class="btn-<?= $filtre_statut==='approuvé' ?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">✅ Approuvés</a>
  <a href="conges.php?statut=refusé"     class="btn-<?= $filtre_statut==='refusé'   ?'rh':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">❌ Refusés</a>
</div>

<!-- Tableau congés -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblConges" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Employé</th><th>Type</th><th>Période</th>
            <th>Durée</th><th>Motif</th><th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($conges as $c):
            $type_labels = ['annuel'=>'🏖️ Annuel','maladie'=>'🤒 Maladie','maternité'=>'🤰 Maternité','paternité'=>'👨‍👧 Paternité','exceptionnel'=>'⭐ Exceptionnel'];
        ?>
          <tr>
            <td>
              <strong style="font-size:.84rem"><?= e($c['nom'].' '.$c['prenom']) ?></strong>
              <div style="font-size:.71rem;color:var(--muted)"><?= e($c['matricule']) ?> · <?= e($c['poste']?:'—') ?></div>
            </td>
            <td><span class="brh" style="font-size:.74rem"><?= $type_labels[$c['type']] ?? $c['type'] ?></span></td>
            <td style="font-size:.8rem"><?= fdate($c['date_debut']) ?> → <?= fdate($c['date_fin']) ?></td>
            <td><strong><?= $c['nb_jours'] ?> j</strong></td>
            <td style="font-size:.79rem;max-width:150px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($c['motif'] ?: '—') ?></td>
            <td>
              <?= badgeConge($c['statut']) ?>
              <?php if ($c['statut']!=='en attente' && $c['valideur']): ?>
              <div style="font-size:.68rem;color:var(--muted)">par <?= e($c['valideur']) ?></div>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($c['statut'] === 'en attente'): ?>
              <div style="display:flex;gap:3px">
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="traiter">
                  <input type="hidden" name="id"     value="<?= $c['id'] ?>">
                  <input type="hidden" name="statut" value="approuvé">
                  <button class="btn btn-sm btn-success py-0" title="Approuver"><i class="bi bi-check-lg"></i></button>
                </form>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="traiter">
                  <input type="hidden" name="id"     value="<?= $c['id'] ?>">
                  <input type="hidden" name="statut" value="refusé">
                  <button class="btn btn-sm btn-outline-danger py-0" title="Refuser"><i class="bi bi-x-lg"></i></button>
                </form>
                <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer ?')">
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="id"     value="<?= $c['id'] ?>">
                  <button class="btn btn-sm btn-outline-secondary py-0" title="Supprimer"><i class="bi bi-trash"></i></button>
                </form>
              </div>
              <?php else: ?>
              <span style="font-size:.74rem;color:var(--muted)"><?= $c['date_validation']?fdatetime($c['date_validation']):'—' ?></span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL CONGÉ ══ -->
<div class="modal fade" id="modalConge" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="creer">
        <div class="modal-header" style="background:var(--rh-light)">
          <h5 class="modal-title"><i class="bi bi-calendar-plus me-2" style="color:var(--rh)"></i>Nouvelle demande de congé</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="fl-label">Employé *</label>
            <select name="employe_id" id="cgEmploye" class="form-select" required onchange="chargerSolde()">
              <option value="">-- Sélectionner --</option>
              <?php foreach ($employes as $e): ?>
              <option value="<?= $e['id'] ?>"><?= e($e['nom'].' '.$e['prenom']) ?></option>
              <?php endforeach; ?>
            </select>
            <div id="soldeInfo" style="font-size:.78rem;color:var(--muted);margin-top:4px"></div>
          </div>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Type de congé</label>
              <select name="type" class="form-select">
                <option value="annuel">Annuel</option>
                <option value="maladie">Maladie</option>
                <option value="maternité">Maternité</option>
                <option value="paternité">Paternité</option>
                <option value="exceptionnel">Exceptionnel</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="fl-label">Du *</label>
              <input type="date" name="date_debut" id="cgDebut" class="form-control" required onchange="calcDuree()">
            </div>
            <div class="col-md-3">
              <label class="fl-label">Au *</label>
              <input type="date" name="date_fin" id="cgFin" class="form-control" required onchange="calcDuree()">
            </div>
            <div class="col-12" id="dureeInfo" style="font-size:.82rem;color:var(--rh);font-weight:500"></div>
            <div class="col-12">
              <label class="fl-label">Motif</label>
              <textarea name="motif" class="form-control" rows="2" placeholder="Raison de la demande…"></textarea>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-rh"><i class="bi bi-check-lg me-1"></i> Soumettre la demande</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    if ($('#tblConges').length) $('#tblConges').DataTable({ order:[[2,'desc']] });
});

function calcDuree() {
    const d1 = document.getElementById('cgDebut').value;
    const d2 = document.getElementById('cgFin').value;
    if (!d1 || !d2) return;
    const diff = (new Date(d2) - new Date(d1)) / 86400000 + 1;
    document.getElementById('dureeInfo').textContent = diff > 0 ? 'Durée : ' + diff + ' jour(s)' : '⚠️ Dates invalides';
}

function chargerSolde() {
    const id = document.getElementById('cgEmploye').value;
    if (!id) { document.getElementById('soldeInfo').textContent=''; return; }
    fetch('conges.php?ajax=solde&employe_id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (d.success) {
            document.getElementById('soldeInfo').innerHTML =
                `Solde congé annuel : <strong style="color:${d.restant>5?'#10B981':'#EF4444'}">${d.restant} j</strong> restant(s) sur ${d.droit} j (${d.pris} j pris cette année)`;
        }
    });
}
</script>

<?php pageClose(); ?>
