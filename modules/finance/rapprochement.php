<?php
require_once '_init.php';

// ── AJAX : marquer ligne comme rapprochée ─────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'rapprocher') {
    $id     = (int)($_POST['id']     ?? 0);
    $statut = $_POST['statut']       ?? 'rapproché';
    if ($id === 0) jsonErr('ID manquant.');
    $pdo->prepare("UPDATE transactions SET rapprochee=? WHERE id=?")->execute([$statut==='rapproché'?1:0, $id]);
    jsonOk('Transaction mise à jour.');
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Créer/Modifier une session de rapprochement
    if ($action === 'ouvrir_session') {
        $banque_id    = (int)($_POST['banque_id']    ?? 0);
        $mois         = $_POST['mois']               ?? date('Y-m');
        $solde_releve = (float)str_replace(',','.',$_POST['solde_releve'] ?? 0);

        if ($banque_id === 0) { flashErr('Sélectionnez une banque.'); header('Location: rapprochement.php'); exit; }

        // Vérifier si une session existe déjà pour ce mois/banque
        $ex = $pdo->prepare("SELECT id FROM rapprochements WHERE banque_id=? AND mois=?");
        $ex->execute([$banque_id, $mois]);
        if ($ex->fetch()) {
            // Mettre à jour le solde du relevé
            $pdo->prepare("UPDATE rapprochements SET solde_releve=?,statut='en cours' WHERE banque_id=? AND mois=?")
                ->execute([$solde_releve,$banque_id,$mois]);
            flashOk('Session de rapprochement mise à jour.');
        } else {
            $pdo->prepare("INSERT INTO rapprochements (banque_id,mois,solde_releve,statut,user_id) VALUES (?,?,?,'en cours',?)")
                ->execute([$banque_id,$mois,$solde_releve,$S_ID]);
            flashOk('Session de rapprochement ouverte.');
        }
        header("Location: rapprochement.php?banque_id=$banque_id&mois=$mois"); exit;
    }

    // Clôturer une session
    if ($action === 'cloturer') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE rapprochements SET statut='clôturé', date_cloture=NOW() WHERE id=?")->execute([$id]);
        flashOk('Rapprochement clôturé ✅');
        header('Location: rapprochement.php'); exit;
    }
}

// ── Initialiser tables si besoin ──────────────────────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS rapprochements (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    banque_id     INT UNSIGNED NOT NULL,
    mois          VARCHAR(7) NOT NULL,
    solde_releve  DECIMAL(15,2) NOT NULL DEFAULT 0,
    statut        ENUM('en cours','clôturé') DEFAULT 'en cours',
    date_cloture  DATETIME NULL,
    user_id       INT UNSIGNED,
    created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_banque_mois (banque_id, mois)
) ENGINE=InnoDB");

// Ajouter colonne rapprochee si absente
try {
    $pdo->exec("ALTER TABLE transactions ADD COLUMN rapprochee TINYINT(1) DEFAULT 0");
} catch(Exception $e) {} // La colonne existe déjà

// ── Données ───────────────────────────────────────────────────
$banque_id_sel = (int)($_GET['banque_id'] ?? 0);
$mois_sel      = $_GET['mois'] ?? date('Y-m');

$banques = $pdo->query("SELECT id, nom, solde_actuel FROM banques WHERE actif=1 ORDER BY nom")->fetchAll();

// Session de rapprochement en cours
$session = null;
if ($banque_id_sel > 0) {
    $stmt = $pdo->prepare("SELECT r.*, b.nom AS banque_nom FROM rapprochements r JOIN banques b ON r.banque_id=b.id WHERE r.banque_id=? AND r.mois=?");
    $stmt->execute([$banque_id_sel, $mois_sel]);
    $session = $stmt->fetch();
}

// Transactions du mois pour la banque sélectionnée
$transactions = [];
if ($banque_id_sel > 0) {
    $stmt = $pdo->prepare("
        SELECT t.*, CONCAT(u.nom,' ',u.prenom) AS operateur
        FROM transactions t
        LEFT JOIN users u ON t.user_id = u.id
        WHERE t.banque_id = ?
        AND DATE_FORMAT(t.date_trans,'%Y-%m') = ?
        ORDER BY t.date_trans ASC, t.id ASC
    ");
    $stmt->execute([$banque_id_sel, $mois_sel]);
    $transactions = $stmt->fetchAll();
}

// Calculs rapprochement
$total_debits    = array_sum(array_column(array_filter($transactions, fn($t)=>$t['type']==='depense'), 'montant'));
$total_credits   = array_sum(array_column(array_filter($transactions, fn($t)=>$t['type']==='recette'), 'montant'));
$nb_rapprochees  = count(array_filter($transactions, fn($t)=>$t['rapprochee']));
$nb_non_rappr    = count($transactions) - $nb_rapprochees;

// Solde interne (depuis BDD)
$banque_data = null;
if ($banque_id_sel > 0) {
    $stmt = $pdo->prepare("SELECT solde_actuel FROM banques WHERE id=?");
    $stmt->execute([$banque_id_sel]);
    $banque_data = $stmt->fetch();
}
$solde_interne = $banque_data ? (float)$banque_data['solde_actuel'] : 0;
$solde_releve  = $session ? (float)$session['solde_releve'] : 0;
$ecart         = $solde_releve - $solde_interne;

// Historique des sessions
$sessions_hist = $pdo->query("
    SELECT r.*, b.nom AS banque_nom
    FROM rapprochements r JOIN banques b ON r.banque_id=b.id
    ORDER BY r.mois DESC LIMIT 10
")->fetchAll();

pageOpen('Rapprochement bancaire', 'Comparer solde interne vs relevé officiel', 'rapprochement');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🔄 Rapprochement bancaire</div>
    <div class="page-sub">Vérification des écarts entre système et relevé bancaire</div>
  </div>
</div>

<!-- Sélecteur banque/mois -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="POST" class="row g-3 align-items-end">
      <input type="hidden" name="action" value="ouvrir_session">
      <div class="col-md-4">
        <label class="fl-label">Banque *</label>
        <select name="banque_id" class="form-select" required>
          <option value="">-- Sélectionner une banque --</option>
          <?php foreach ($banques as $b): ?>
          <option value="<?=$b['id']?>" <?=$b['id']===$banque_id_sel?'selected':''?>>
            <?= e($b['nom']) ?> — Solde système : <?= fmtMontant($b['solde_actuel']) ?>
          </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="fl-label">Mois du relevé</label>
        <input type="month" name="mois" class="form-control" value="<?= e($mois_sel) ?>">
      </div>
      <div class="col-md-3">
        <label class="fl-label">Solde du relevé bancaire (FCFA)</label>
        <input type="number" name="solde_releve" class="form-control"
               value="<?= $session ? $session['solde_releve'] : '' ?>"
               step="1" placeholder="Solde du relevé officiel">
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn-fin w-100" style="justify-content:center">
          <i class="bi bi-play-circle"></i> Lancer
        </button>
      </div>
    </form>
  </div>
</div>

<?php if ($banque_id_sel > 0 && $session): ?>

<!-- ── Tableau de bord rapprochement ── -->
<div class="row g-3 mb-3">
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-bank" style="color:var(--fin)"></i>
      <div class="kpi-val"><?= fmtMontant($solde_interne) ?></div>
      <div class="kpi-lbl">Solde système</div></div>
  </div>
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-file-earmark-text" style="color:#0284C7"></i>
      <div class="kpi-val"><?= fmtMontant($solde_releve) ?></div>
      <div class="kpi-lbl">Solde relevé bancaire</div></div>
  </div>
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-plus-slash-minus" style="color:<?= abs($ecart)<1?'#10B981':'#EF4444' ?>"></i>
      <div class="kpi-val" style="color:<?= abs($ecart)<1?'#10B981':'#EF4444' ?>">
        <?= $ecart>=0?'+':'' ?><?= fmtMontant($ecart) ?>
      </div>
      <div class="kpi-lbl">Écart (relevé − système)</div></div>
  </div>
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-check2-all" style="color:#10B981"></i>
      <div class="kpi-val"><?= $nb_rapprochees ?> / <?= count($transactions) ?></div>
      <div class="kpi-lbl">Opérations rapprochées</div></div>
  </div>
</div>

<!-- Alerte écart -->
<?php if (abs($ecart) > 1): ?>
<div class="flash-err mb-3">
  <i class="bi bi-exclamation-triangle-fill"></i>
  <strong>Écart de <?= fmtMontant(abs($ecart)) ?> détecté</strong> entre le solde système et le relevé officiel.
  Cochez les transactions présentes dans le relevé pour identifier les opérations manquantes.
</div>
<?php else: ?>
<div class="flash-ok mb-3">
  <i class="bi bi-check-circle-fill"></i>
  <strong>Soldes concordants ✅</strong> — Aucun écart significatif.
  <?php if ($session['statut'] === 'en cours'): ?>
  <form method="POST" style="display:inline;margin-left:1rem">
    <input type="hidden" name="action" value="cloturer">
    <input type="hidden" name="id" value="<?= $session['id'] ?>">
    <button type="submit" class="btn btn-success btn-sm">Clôturer le rapprochement</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<!-- Barre de progression -->
<div class="card-n mb-3">
  <div class="card-bd" style="padding:.75rem 1rem">
    <div style="display:flex;justify-content:space-between;font-size:.78rem;margin-bottom:.4rem">
      <span>Avancement : <?= $nb_rapprochees ?> opération(s) vérifiée(s) sur <?= count($transactions) ?></span>
      <strong><?= count($transactions)>0?round($nb_rapprochees/count($transactions)*100):0 ?>%</strong>
    </div>
    <div class="prog-bar" style="height:10px">
      <div class="prog-fill" style="width:<?= count($transactions)>0?round($nb_rapprochees/count($transactions)*100):0 ?>%;background:var(--fin)"></div>
    </div>
  </div>
</div>

<!-- Tableau des transactions -->
<div class="card-n">
  <div class="card-hd">
    <span><i class="bi bi-list-check me-2"></i>Opérations du mois — cocher celles présentes dans le relevé</span>
    <div class="d-flex gap-2">
      <span class="bk"><?= $nb_rapprochees ?> rapprochées</span>
      <?php if ($nb_non_rappr > 0): ?>
      <span class="bd"><?= $nb_non_rappr ?> non rapprochées</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="card-bd p-0">
    <table class="table table-hover mb-0">
      <thead class="table-light">
        <tr>
          <th style="width:40px">✓</th>
          <th>Date</th><th>Type</th><th>Catégorie</th>
          <th>Description</th><th>Montant</th><th>Réf.</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($transactions as $t): ?>
        <tr style="<?= $t['rapprochee']?'background:#F0FDF4':'' ?>">
          <td>
            <div class="form-check">
              <input type="checkbox" class="form-check-input"
                     <?= $t['rapprochee']?'checked':'' ?>
                     onchange="toggleRapprochement(<?= $t['id'] ?>, this.checked)"
                     style="cursor:pointer;width:18px;height:18px;accent-color:var(--fin)">
            </div>
          </td>
          <td style="font-size:.78rem"><?= fdate($t['date_trans']) ?></td>
          <td><?= badgeTransaction($t['type']) ?></td>
          <td><span class="bfn" style="font-size:.72rem"><?= e($t['categorie']?:'—') ?></span></td>
          <td style="font-size:.82rem"><?= e($t['description']?:'—') ?></td>
          <td>
            <strong style="color:<?= $t['type']==='recette'?'#10B981':'#EF4444' ?>">
              <?= $t['type']==='recette'?'+':'-' ?><?= fmtMontant($t['montant']) ?>
            </strong>
          </td>
          <td style="font-size:.74rem;color:var(--muted)"><?= e($t['reference']?:'—') ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (empty($transactions)): ?>
        <tr><td colspan="7" class="text-center text-muted py-4">Aucune transaction pour cette banque ce mois</td></tr>
      <?php endif; ?>
      </tbody>
      <?php if (!empty($transactions)): ?>
      <tfoot class="table-light">
        <tr>
          <td colspan="5" style="text-align:right;font-weight:600">TOTAUX DU MOIS :</td>
          <td>
            <span style="color:#10B981">+<?= fmtMontant($total_credits) ?></span><br>
            <span style="color:#EF4444">-<?= fmtMontant($total_debits) ?></span>
          </td>
          <td></td>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
</div>

<?php elseif ($banque_id_sel > 0 && !$session): ?>
<div class="flash-err">
  <i class="bi bi-info-circle-fill"></i>
  Saisissez le solde du relevé bancaire officiel et cliquez sur "Lancer" pour démarrer le rapprochement.
</div>
<?php endif; ?>

<!-- ── Historique des sessions ── -->
<?php if (!empty($sessions_hist)): ?>
<div class="card-n mt-3">
  <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Historique des rapprochements</span></div>
  <div class="card-bd p-0">
    <table class="table table-sm mb-0">
      <thead class="table-light">
        <tr><th>Banque</th><th>Mois</th><th>Solde relevé</th><th>Statut</th><th>Clôturé le</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($sessions_hist as $s): ?>
        <tr>
          <td><?= e($s['banque_nom']) ?></td>
          <td><?= date('F Y',strtotime($s['mois'].'-01')) ?></td>
          <td><?= fmtMontant($s['solde_releve']) ?></td>
          <td>
            <?= $s['statut']==='clôturé'
                ? '<span class="bk">✅ Clôturé</span>'
                : '<span class="bw">⏳ En cours</span>' ?>
          </td>
          <td style="font-size:.78rem"><?= $s['date_cloture']?fdatetime($s['date_cloture']):'—' ?></td>
          <td>
            <a href="rapprochement.php?banque_id=<?=$s['banque_id']?>&mois=<?=$s['mois']?>"
               class="btn btn-sm btn-outline-secondary py-0">
              <i class="bi bi-eye"></i>
            </a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<script>
function toggleRapprochement(id, checked) {
    const statut = checked ? 'rapproché' : 'non rapproché';
    fetch('rapprochement.php?ajax=rapprocher', {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body: new URLSearchParams({id, statut})
    })
    .then(r=>r.json()).then(d => {
        if (d.success) {
            // Mettre à jour visuellement la ligne
            const row = document.querySelector(`input[onchange*="${id}"]`).closest('tr');
            row.style.background = checked ? '#F0FDF4' : '';
            toastOk(checked ? '✅ Rapprochée' : 'Non rapprochée');
            // Recharger les compteurs après un délai
            setTimeout(() => location.reload(), 1500);
        } else toastErr(d.message);
    });
}
</script>

<?php pageClose(); ?>
