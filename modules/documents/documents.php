<?php
require_once '_init.php';

// ── AJAX get document ───────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM documents WHERE id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Document introuvable.', 404);
    jsonOk('OK', ['document' => $row]);
}

// ── AJAX recherche avancée (autocomplete des références liables) ─
if (isset($_GET['ajax']) && $_GET['ajax'] === 'references') {
    $module = $_GET['module'] ?? '';
    $q      = trim($_GET['q'] ?? '');
    $map = [
        'achats'       => "SELECT id, CONCAT(numero,' — ',(SELECT nom FROM fournisseurs WHERE id=achats.fournisseur_id)) AS lbl FROM achats WHERE numero LIKE ? LIMIT 15",
        'ventes'       => "SELECT id, numero AS lbl FROM ventes WHERE numero LIKE ? LIMIT 15",
        'employes'     => "SELECT id, CONCAT(nom,' ',prenom) AS lbl FROM employes WHERE CONCAT(nom,' ',prenom) LIKE ? LIMIT 15",
        'contrats'     => "SELECT id, CONCAT('Contrat #',id) AS lbl FROM contrats WHERE id LIKE ? LIMIT 15",
        'fournisseurs' => "SELECT id, nom AS lbl FROM fournisseurs WHERE nom LIKE ? LIMIT 15",
        'clients'      => "SELECT id, nom AS lbl FROM clients WHERE nom LIKE ? LIMIT 15",
    ];
    if (!isset($map[$module])) jsonOk('OK', ['resultats' => []]);
    $stmt = $pdo->prepare($map[$module]);
    $stmt->execute(['%'.$q.'%']);
    jsonOk('OK', ['resultats' => $stmt->fetchAll()]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    if (!$S_PEUT_GERER) { flashErr('Action réservée aux administrateurs.'); header('Location: documents.php'); exit; }

    // ── Uploader un document ────────────────────────────────────
    if ($action === 'uploader') {
        $titre      = trim($_POST['titre']      ?? '');
        $type       = $_POST['type']            ?? 'autre';
        $module_lie = $_POST['module_lie']      ?? '';
        $reference_id = (int)($_POST['reference_id'] ?? 0) ?: null;

        $types_ok = ['contrat','facture','bon_livraison','piece_comptable','rh','autre'];
        if (empty($titre)) { flashErr('Le titre est obligatoire.'); header('Location: documents.php'); exit; }
        if (!in_array($type, $types_ok)) { $type = 'autre'; }
        if (empty($_FILES['fichier']['name'])) { flashErr('Veuillez sélectionner un fichier.'); header('Location: documents.php'); exit; }

        try {
            $nomFichier = traiterUpload($_FILES['fichier']);
            $taille     = $_FILES['fichier']['size'];

            $pdo->prepare("
                INSERT INTO documents (titre, type, fichier, taille, reference_id, module_lie, user_id)
                VALUES (?,?,?,?,?,?,?)
            ")->execute([$titre, $type, $nomFichier, $taille, $reference_id, $module_lie ?: null, $S_ID]);

            flashOk("Document « $titre » archivé avec succès.");
        } catch (Exception $e) {
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: documents.php'); exit;
    }

    // ── Supprimer un document ───────────────────────────────────
    if ($action === 'supprimer') {
        $stmt = $pdo->prepare("SELECT fichier FROM documents WHERE id=?");
        $stmt->execute([$id]);
        $fichier = $stmt->fetchColumn();
        if ($fichier) {
            $chemin = UPLOAD_DIR . $fichier;
            if (is_file($chemin)) @unlink($chemin);
            $pdo->prepare("DELETE FROM documents WHERE id=?")->execute([$id]);
            flashOk('Document supprimé.');
        } else {
            flashErr('Document introuvable.');
        }
        header('Location: documents.php'); exit;
    }
}

// ── Filtres / recherche avancée ─────────────────────────────────
$q               = trim($_GET['q'] ?? '');
$filtre_type     = $_GET['type'] ?? '';
$filtre_module   = $_GET['module'] ?? '';
$filtre_date_deb = $_GET['date_deb'] ?? '';
$filtre_date_fin = $_GET['date_fin'] ?? '';

$sql = "
    SELECT d.*, CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM documents d
    LEFT JOIN users u ON d.user_id = u.id
    WHERE 1=1
";
$params = [];
if ($q !== '')             { $sql .= " AND d.titre LIKE ?"; $params[] = "%$q%"; }
if ($filtre_type)          { $sql .= " AND d.type = ?"; $params[] = $filtre_type; }
if ($filtre_module)        { $sql .= " AND d.module_lie = ?"; $params[] = $filtre_module; }
if ($filtre_date_deb)      { $sql .= " AND DATE(d.created_at) >= ?"; $params[] = $filtre_date_deb; }
if ($filtre_date_fin)      { $sql .= " AND DATE(d.created_at) <= ?"; $params[] = $filtre_date_fin; }
$sql .= " ORDER BY d.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$documents = $stmt->fetchAll();

// Compteurs par type
$compteurs = [];
foreach (['contrat','facture','bon_livraison','piece_comptable','rh','autre'] as $t) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM documents WHERE type=?");
    $st->execute([$t]);
    $compteurs[$t] = (int)$st->fetchColumn();
}

$icones_type = [
    'contrat'         => ['bi-file-earmark-text', '#7C3AED'],
    'facture'         => ['bi-receipt',            '#0284C7'],
    'bon_livraison'   => ['bi-truck',               '#10B981'],
    'piece_comptable' => ['bi-calculator',          '#D97706'],
    'rh'              => ['bi-person-badge',        '#DC2626'],
    'autre'           => ['bi-file-earmark',        '#9A7B6A'],
];

pageOpen('Tous les documents', 'Archivage et recherche documentaire', 'documents');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🗂️ Documents</div>
    <div class="page-sub"><?= count($documents) ?> document(s) trouvé(s)</div>
  </div>
  <?php if ($S_PEUT_GERER): ?>
  <button class="btn-doc" data-bs-toggle="modal" data-bs-target="#modalUpload">
    <i class="bi bi-cloud-upload"></i> Nouveau document
  </button>
  <?php endif; ?>
</div>

<!-- ── Filtres par type ── -->
<div class="d-flex gap-2 mb-3 flex-wrap align-items-center">
  <a href="documents.php" class="btn-out <?= !$filtre_type?'active':'' ?>" style="font-size:.78rem;padding:.3rem .8rem">
    Tous (<?= array_sum($compteurs) ?>)
  </a>
  <?php foreach ($compteurs as $t => $n): [$ico,$col] = $icones_type[$t]; ?>
  <a href="documents.php?type=<?= urlencode($t) ?>" class="btn-out <?= $filtre_type===$t?'active':'' ?>" style="font-size:.78rem;padding:.3rem .8rem">
    <i class="bi <?= $ico ?>" style="color:<?= $col ?>"></i> <?= ucfirst(str_replace('_',' ',$t)) ?> (<?= $n ?>)
  </a>
  <?php endforeach; ?>
</div>

<!-- ── Recherche avancée ── -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <?php if ($filtre_type): ?><input type="hidden" name="type" value="<?= e($filtre_type) ?>"><?php endif; ?>
      <div class="col-md-3">
        <label class="fl-label">Recherche (titre)</label>
        <input type="text" name="q" class="form-control form-control-sm" value="<?= e($q) ?>" placeholder="Nom du document…">
      </div>
      <div class="col-md-3">
        <label class="fl-label">Rattaché à</label>
        <select name="module" class="form-select form-select-sm">
          <?php foreach (modulesLiables() as $k => $lbl): ?>
          <option value="<?= e($k) ?>" <?= $filtre_module===$k?'selected':'' ?>><?= e($lbl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="fl-label">Du</label>
        <input type="date" name="date_deb" class="form-control form-control-sm" value="<?= e($filtre_date_deb) ?>">
      </div>
      <div class="col-md-2">
        <label class="fl-label">Au</label>
        <input type="date" name="date_fin" class="form-control form-control-sm" value="<?= e($filtre_date_fin) ?>">
      </div>
      <div class="col-md-2 d-flex gap-2">
        <button type="submit" class="btn-doc" style="font-size:.8rem"><i class="bi bi-search"></i> Filtrer</button>
        <?php if ($q || $filtre_module || $filtre_date_deb || $filtre_date_fin): ?>
        <a href="documents.php<?= $filtre_type?'?type='.$filtre_type:'' ?>" class="btn-out" style="font-size:.8rem"><i class="bi bi-x-circle"></i></a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>

<!-- ── Grille de documents ── -->
<div class="row g-3">
<?php foreach ($documents as $d):
    [$ico, $col] = $icones_type[$d['type']] ?? $icones_type['autre'];
    $ext = strtoupper(pathinfo($d['fichier'], PATHINFO_EXTENSION));
?>
  <div class="col-md-6 col-xl-4">
    <div class="doc-card">
      <div style="display:flex;justify-content:space-between;align-items:flex-start">
        <div class="doc-ico" style="background:<?= $col ?>22;color:<?= $col ?>"><i class="bi <?= $ico ?>"></i></div>
        <span class="bfn"><?= e($ext) ?></span>
      </div>
      <div style="font-weight:600;font-size:.9rem;line-height:1.3"><?= e($d['titre']) ?></div>
      <div style="font-size:.75rem;color:var(--muted)">
        <?= ucfirst(str_replace('_',' ',$d['type'])) ?> · <?= fmtTaille((int)$d['taille']) ?>
      </div>
      <?php if ($d['module_lie']): ?>
      <div style="font-size:.73rem"><span class="bi2"><i class="bi bi-link-45deg"></i> <?= e(modulesLiables()[$d['module_lie']] ?? $d['module_lie']) ?></span></div>
      <?php endif; ?>
      <div style="font-size:.72rem;color:var(--muted);border-top:1px solid #F5F0EB;padding-top:.5rem;margin-top:.2rem">
        <?= e($d['operateur'] ?: '—') ?> · <?= fdatetime($d['created_at']) ?>
      </div>
      <div style="display:flex;gap:.4rem">
        <a href="download.php?id=<?= $d['id'] ?>" class="btn-out" style="font-size:.74rem;padding:.28rem .65rem;flex:1;justify-content:center">
          <i class="bi bi-download"></i> Télécharger
        </a>
        <?php if ($S_PEUT_GERER): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer « <?= e($d['titre']) ?> » ? Cette action est irréversible.')">
          <input type="hidden" name="action" value="supprimer">
          <input type="hidden" name="id" value="<?= $d['id'] ?>">
          <button class="btn btn-sm btn-outline-danger py-1" style="font-size:.74rem" title="Supprimer">
            <i class="bi bi-trash"></i>
          </button>
        </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php endforeach; ?>

<?php if (empty($documents)): ?>
  <div class="col-12">
    <div style="text-align:center;padding:3rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
      <div style="font-size:2.5rem;margin-bottom:.8rem">🗂️</div>
      <div style="font-weight:600">Aucun document trouvé</div>
      <?php if ($S_PEUT_GERER): ?>
      <button class="btn-doc mt-2" data-bs-toggle="modal" data-bs-target="#modalUpload"><i class="bi bi-cloud-upload"></i> Archiver un document</button>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
</div>

<?php if ($S_PEUT_GERER): ?>
<!-- ══ MODAL UPLOAD ══ -->
<div class="modal fade" id="modalUpload" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" value="uploader">
        <div class="modal-header" style="background:var(--doc-light)">
          <h5 class="modal-title"><i class="bi bi-cloud-upload me-2" style="color:var(--doc)"></i>Nouveau document</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Titre *</label>
              <input type="text" name="titre" class="form-control" required placeholder="Ex: Contrat CDI - Njueya Aldo">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Type de document *</label>
              <select name="type" class="form-select" required>
                <option value="contrat">Contrat</option>
                <option value="facture">Facture</option>
                <option value="bon_livraison">Bon de livraison</option>
                <option value="piece_comptable">Pièce comptable</option>
                <option value="rh">Document RH</option>
                <option value="autre" selected>Autre</option>
              </select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Fichier * (PDF, image, Word, Excel — max 10 Mo)</label>
              <input type="file" name="fichier" class="form-control" required accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx">
            </div>
            <div class="col-md-5">
              <label class="fl-label">Rattacher à (optionnel)</label>
              <select name="module_lie" id="upModule" class="form-select" onchange="chargerReferences()">
                <?php foreach (modulesLiables() as $k => $lbl): ?>
                <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-7">
              <label class="fl-label">Enregistrement concerné</label>
              <select name="reference_id" id="upReference" class="form-select" disabled>
                <option value="">-- Sélectionnez d'abord un module --</option>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-doc"><i class="bi bi-check-lg me-1"></i> Archiver</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php endif; ?>

<script>
function chargerReferences() {
    const module = document.getElementById('upModule').value;
    const sel     = document.getElementById('upReference');

    if (!module) {
        sel.innerHTML = '<option value="">-- Sélectionnez d\'abord un module --</option>';
        sel.disabled  = true;
        return;
    }

    sel.disabled = false;
    sel.innerHTML = '<option value="">Chargement…</option>';

    fetch('documents.php?ajax=references&module=' + module + '&q=', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(r => r.json()).then(d => {
        sel.innerHTML = '<option value="">-- Sélectionner --</option>';
        (d.resultats || []).forEach(r => {
            sel.innerHTML += `<option value="${r.id}">${r.lbl}</option>`;
        });
        if ((d.resultats || []).length === 0) {
            sel.innerHTML += '<option value="" disabled>Aucun résultat</option>';
        }
    });
}
</script>

<?php pageClose(); ?>