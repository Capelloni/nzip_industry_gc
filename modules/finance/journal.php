<?php
require_once '_init.php';

// ── AJAX get transaction ──────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT t.*, c.nom AS caisse_nom, b.nom AS banque_nom
        FROM transactions t
        LEFT JOIN caisses c ON t.caisse_id = c.id
        LEFT JOIN banques b ON t.banque_id = b.id
        WHERE t.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('Transaction introuvable.', 404);
    jsonOk('OK', ['transaction' => $row]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer transaction (recette ou dépense)
    if (in_array($action, ['recette', 'depense'])) {
        $montant     = (float)str_replace(',', '.', $_POST['montant']     ?? 0);
        $categorie   = trim($_POST['categorie']   ?? '');
        $description = trim($_POST['description'] ?? '');
        $date_trans  = $_POST['date_trans']        ?? date('Y-m-d');
        $compte_type = $_POST['compte_type']       ?? 'caisse'; // caisse | banque
        $compte_id   = (int)($_POST['compte_id']  ?? 0);
        $reference   = trim($_POST['reference']   ?? '');

        if ($montant <= 0) { flashErr('Montant invalide.'); header('Location: journal.php'); exit; }
        if ($compte_id === 0) { flashErr('Veuillez sélectionner un compte.'); header('Location: journal.php'); exit; }

        try {
            $pdo->beginTransaction();

            $caisse_id = $compte_type === 'caisse' ? $compte_id : null;
            $banque_id = $compte_type === 'banque' ? $compte_id : null;

            $ref = $reference ?: genererRefTransaction($pdo, $action);

            $pdo->prepare("INSERT INTO transactions (type,montant,categorie,description,reference,caisse_id,banque_id,date_trans,user_id) VALUES (?,?,?,?,?,?,?,?,?)")
                ->execute([$action,$montant,$categorie,$description,$ref,$caisse_id,$banque_id,$date_trans,$S_ID]);

            // Mise à jour du solde du compte
            $op = $action === 'recette' ? '+' : '-';
            if ($compte_type === 'caisse') {
                $pdo->prepare("UPDATE caisses SET solde_actuel=solde_actuel{$op}? WHERE id=?")->execute([$montant,$compte_id]);
            } else {
                $pdo->prepare("UPDATE banques SET solde_actuel=solde_actuel{$op}? WHERE id=?")->execute([$montant,$compte_id]);
            }

            $pdo->commit();
            $label = $action === 'recette' ? 'Recette' : 'Dépense';
            flashOk("$label de ".fmtMontant($montant)." enregistrée — Réf : $ref");
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : '.$e->getMessage());
        }
        header('Location: journal.php'); exit;
    }

    // Supprimer transaction
    if ($action === 'supprimer') {
        // Récupérer pour annuler le mouvement de solde
        $stmt = $pdo->prepare("SELECT * FROM transactions WHERE id=?");
        $stmt->execute([$id]);
        $t = $stmt->fetch();
        if (!$t) { flashErr('Transaction introuvable.'); header('Location: journal.php'); exit; }

        try {
            $pdo->beginTransaction();
            // Annuler le mouvement
            $op = $t['type'] === 'recette' ? '-' : '+';
            if ($t['caisse_id']) {
                $pdo->prepare("UPDATE caisses SET solde_actuel=solde_actuel{$op}? WHERE id=?")->execute([$t['montant'],$t['caisse_id']]);
            } elseif ($t['banque_id']) {
                $pdo->prepare("UPDATE banques SET solde_actuel=solde_actuel{$op}? WHERE id=?")->execute([$t['montant'],$t['banque_id']]);
            }
            $pdo->prepare("DELETE FROM transactions WHERE id=?")->execute([$id]);
            $pdo->commit();
            flashOk('Transaction supprimée et solde corrigé.');
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : '.$e->getMessage());
        }
        header('Location: journal.php'); exit;
    }
}

// ── Pré-action GET (ouvrir directement sur recette ou dépense) ─
$pre_action = $_GET['action'] ?? '';

// ── Filtres ───────────────────────────────────────────────────
$filtre_type   = $_GET['type']    ?? '';
$filtre_mois   = $_GET['mois']    ?? date('Y-m');
$filtre_compte = $_GET['compte']  ?? '';
$filtre_cat    = $_GET['cat']     ?? '';

$sql = "
    SELECT t.*, c.nom AS caisse_nom, b.nom AS banque_nom,
           CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM transactions t
    LEFT JOIN caisses c ON t.caisse_id = c.id
    LEFT JOIN banques b ON t.banque_id = b.id
    LEFT JOIN users u ON t.user_id = u.id
    WHERE DATE_FORMAT(t.date_trans,'%Y-%m') = ?
";
$params = [$filtre_mois];
if ($filtre_type)   { $sql .= " AND t.type=?";      $params[] = $filtre_type; }
if ($filtre_cat)    { $sql .= " AND t.categorie=?";  $params[] = $filtre_cat; }
$sql .= " ORDER BY t.date_trans DESC, t.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transactions = $stmt->fetchAll();

// Totaux
$total_rec = array_sum(array_column(array_filter($transactions, fn($t)=>$t['type']==='recette'), 'montant'));
$total_dep = array_sum(array_column(array_filter($transactions, fn($t)=>$t['type']==='depense'), 'montant'));
$solde     = $total_rec - $total_dep;

// Données formulaire
$caisses  = $pdo->query("SELECT id, nom, solde_actuel FROM caisses WHERE actif=1 ORDER BY nom")->fetchAll();
$banques  = $pdo->query("SELECT id, nom, solde_actuel FROM banques WHERE actif=1 ORDER BY nom")->fetchAll();
$cats     = categoriesTransactions();

// Catégories présentes dans le mois (pour filtre)
$stmt2 = $pdo->prepare("SELECT DISTINCT categorie FROM transactions WHERE DATE_FORMAT(date_trans,'%Y-%m')=? AND categorie!='' ORDER BY categorie");
$stmt2->execute([$filtre_mois]);
$cats_du_mois = $stmt2->fetchAll(PDO::FETCH_COLUMN);

pageOpen('Journal comptable', 'Saisie et historique des opérations', 'journal');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📒 Journal comptable</div>
    <div class="page-sub">
      <?= date('F Y', strtotime($filtre_mois.'-01')) ?> &nbsp;·&nbsp;
      <?= count($transactions) ?> écriture(s) &nbsp;·&nbsp;
      Solde : <strong style="color:<?= $solde>=0?'#10B981':'#EF4444' ?>"><?= $solde>=0?'+':'' ?><?= fmtMontant($solde) ?></strong>
    </div>
  </div>
  <div class="d-flex gap-2">
    <button class="btn-success-s" onclick="ouvrirSaisie('recette')">
      <i class="bi bi-plus-circle"></i> Recette
    </button>
    <button class="btn-danger-s" onclick="ouvrirSaisie('depense')">
      <i class="bi bi-dash-circle"></i> Dépense
    </button>
  </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-arrow-up-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= fmtMontant($total_rec) ?></div>
      <div class="kpi-lbl">Total recettes</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-arrow-down-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:#EF4444"><?= fmtMontant($total_dep) ?></div>
      <div class="kpi-lbl">Total dépenses</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-balance-scale" style="color:var(--fin)"></i>
      <div class="kpi-val" style="color:<?= $solde>=0?'#10B981':'#EF4444' ?>"><?= fmtMontant(abs($solde)) ?></div>
      <div class="kpi-lbl"><?= $solde>=0?'Excédent':'Déficit' ?> du mois</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-receipt" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= count($transactions) ?></div>
      <div class="kpi-lbl">Écritures</div></div>
  </div>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-2">
        <label class="fl-label">Mois</label>
        <input type="month" name="mois" class="form-control form-control-sm"
               value="<?= e($filtre_mois) ?>" onchange="this.form.submit()">
      </div>
      <div class="col-md-2">
        <label class="fl-label">Type</label>
        <select name="type" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">Tous</option>
          <option value="recette" <?= $filtre_type==='recette'?'selected':'' ?>>Recettes</option>
          <option value="depense" <?= $filtre_type==='depense'?'selected':'' ?>>Dépenses</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="fl-label">Catégorie</label>
        <select name="cat" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">Toutes</option>
          <?php foreach ($cats_du_mois as $cat): ?>
          <option value="<?= e($cat) ?>" <?= $filtre_cat===$cat?'selected':'' ?>><?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <?php if ($filtre_type || $filtre_cat): ?>
        <a href="journal.php?mois=<?= e($filtre_mois) ?>" class="btn-out w-100" style="justify-content:center;font-size:.8rem">
          <i class="bi bi-x-circle"></i> Effacer
        </a>
        <?php endif; ?>
      </div>
      <!-- Export CSV -->
      <div class="col-md-3 text-end">
        <a href="journal.php?export=csv&mois=<?= e($filtre_mois) ?><?= $filtre_type?'&type='.$filtre_type:'' ?>" class="btn-out" style="font-size:.78rem;padding:.3rem .7rem">
          <i class="bi bi-download"></i> Export CSV
        </a>
      </div>
    </form>
  </div>
</div>

<!-- Tableau journal -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblJournal" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Référence</th><th>Date</th><th>Type</th><th>Catégorie</th>
            <th>Description</th><th>Compte</th><th>Montant</th><th>Par</th><th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($transactions as $t): ?>
          <tr>
            <td><code style="font-size:.73rem"><?= e($t['reference'] ?: '—') ?></code></td>
            <td style="font-size:.78rem"><?= fdate($t['date_trans']) ?></td>
            <td><?= badgeTransaction($t['type']) ?></td>
            <td><span class="bfn" style="font-size:.72rem"><?= e($t['categorie'] ?: '—') ?></span></td>
            <td style="font-size:.82rem;max-width:200px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
              <?= e($t['description'] ?: '—') ?>
            </td>
            <td style="font-size:.78rem"><?= e($t['caisse_nom'] ?: $t['banque_nom'] ?: '—') ?></td>
            <td>
              <strong style="color:<?= $t['type']==='recette'?'#10B981':'#EF4444' ?>;font-size:.9rem">
                <?= $t['type']==='recette'?'+':'-' ?><?= fmtMontant($t['montant']) ?>
              </strong>
            </td>
            <td style="font-size:.75rem;color:var(--muted)"><?= e($t['operateur'] ?: '—') ?></td>
            <td>
              <form method="POST" style="display:inline"
                onsubmit="return confirm('Supprimer cette écriture ? Le solde du compte sera corrigé automatiquement.')">
                <input type="hidden" name="action" value="supprimer">
                <input type="hidden" name="id"     value="<?= $t['id'] ?>">
                <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer">
                  <i class="bi bi-trash"></i>
                </button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL SAISIE ══ -->
<div class="modal fade" id="modalSaisie" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST" id="formSaisie">
        <input type="hidden" name="action" id="sAction" value="recette">
        <div class="modal-header" id="sHeader" style="background:#D1FAE5">
          <h5 class="modal-title" id="sTitre">
            <i class="bi bi-plus-circle me-2 text-success"></i>Nouvelle recette
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Montant (FCFA) *</label>
              <input type="number" name="montant" class="form-control" min="1" step="1" required>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date *</label>
              <input type="date" name="date_trans" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-12">
              <label class="fl-label">Catégorie *</label>
              <select name="categorie" id="sCat" class="form-select" required>
                <option value="">-- Sélectionner --</option>
              </select>
            </div>
            <div class="col-12">
              <label class="fl-label">Description</label>
              <input type="text" name="description" class="form-control" placeholder="Détail de l'opération…">
            </div>
            <div class="col-md-5">
              <label class="fl-label">Compte *</label>
              <select name="compte_type" id="sCompteType" class="form-select" onchange="syncComptes()" required>
                <option value="caisse">Caisse</option>
                <option value="banque">Banque</option>
              </select>
            </div>
            <div class="col-md-7">
              <label class="fl-label">&nbsp;</label>
              <select name="compte_id" id="sCompteId" class="form-select" required></select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Référence</label>
              <input type="text" name="reference" class="form-control" placeholder="Facultatif — auto si vide">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" id="sBtnSave" class="btn btn-success btn-sm">
            <i class="bi bi-check-lg me-1"></i> Enregistrer
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php
// ── Export CSV ─────────────────────────────────────────────────
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="journal_'.date('Ymd').'.csv"');
    $out = fopen('php://output','w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['Référence','Date','Type','Catégorie','Description','Compte','Montant'], ';');
    foreach ($transactions as $t) {
        fputcsv($out, [
            $t['reference']??'',
            $t['date_trans'],
            $t['type'],
            $t['categorie']??'',
            $t['description']??'',
            $t['caisse_nom']??$t['banque_nom']??'',
            ($t['type']==='recette'?'+':'-').$t['montant'],
        ], ';');
    }
    fclose($out);
    exit;
}
?>

<script>
$(document).ready(function() {
    if ($('#tblJournal').length) {
        $('#tblJournal').DataTable({ order:[[1,'desc']] });
    }
});

const CAISSES = <?= json_encode(array_map(fn($c)=>['id'=>$c['id'],'nom'=>$c['nom'],'solde'=>$c['solde_actuel']], $caisses)) ?>;
const BANQUES = <?= json_encode(array_map(fn($b)=>['id'=>$b['id'],'nom'=>$b['nom'],'solde'=>$b['solde_actuel']], $banques)) ?>;
const CATS    = <?= json_encode($cats) ?>;

function syncComptes() {
    const type = document.getElementById('sCompteType').value;
    const sel  = document.getElementById('sCompteId');
    const list = type === 'caisse' ? CAISSES : BANQUES;
    sel.innerHTML = '<option value="">-- Sélectionner --</option>';
    list.forEach(c => {
        sel.innerHTML += `<option value="${c.id}">${c.nom} (${fmtFCFA(c.solde)})</option>`;
    });
}

function ouvrirSaisie(type) {
    const isRec = type === 'recette';
    document.getElementById('sAction').value = type;
    document.getElementById('sHeader').style.background = isRec ? '#D1FAE5' : '#FEE2E2';
    document.getElementById('sTitre').innerHTML = isRec
        ? '<i class="bi bi-plus-circle me-2 text-success"></i>Nouvelle recette'
        : '<i class="bi bi-dash-circle me-2 text-danger"></i>Nouvelle dépense';
    document.getElementById('sBtnSave').className = isRec
        ? 'btn btn-success btn-sm' : 'btn btn-danger btn-sm';
    document.getElementById('formSaisie').reset();

    // Charger catégories selon le type
    const catSel = document.getElementById('sCat');
    catSel.innerHTML = '<option value="">-- Sélectionner --</option>';
    (CATS[type] || []).forEach(c => {
        catSel.innerHTML += `<option value="${c}">${c}</option>`;
    });

    syncComptes();
    new bootstrap.Modal(document.getElementById('modalSaisie')).show();
}

// Ouvrir directement selon action GET
<?php if ($pre_action === 'recette' || $pre_action === 'depense'): ?>
window.addEventListener('load', () => ouvrirSaisie('<?= $pre_action ?>'));
<?php endif; ?>
</script>

<?php pageClose(); ?>
