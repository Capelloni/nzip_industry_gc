<?php
require_once '_init.php';

$filtre_type    = $_GET['type']       ?? '';
$filtre_prod    = (int)($_GET['produit_id'] ?? 0);
$filtre_date_d  = $_GET['date_d']     ?? date('Y-m-01');
$filtre_date_f  = $_GET['date_f']     ?? date('Y-m-d');
$filtre_lot     = trim($_GET['lot']   ?? '');

$where = "WHERE DATE(ms.date_mouv) BETWEEN ? AND ?";
$params = [$filtre_date_d, $filtre_date_f];
if ($filtre_type) {
  $where .= " AND ms.type=?";
  $params[] = $filtre_type;
}
if ($filtre_prod) {
  $where .= " AND ms.produit_id=?";
  $params[] = $filtre_prod;
}
if ($filtre_lot) {
  $where .= " AND ms.numero_lot LIKE ?";
  $params[] = "%$filtre_lot%";
}

$mouvements = $pdo->prepare("
    SELECT ms.*, p.nom AS produit, p.unite, p.code,
           f.nom AS fournisseur,
           CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM mouvements_stock ms
    JOIN produits p ON ms.produit_id=p.id
    LEFT JOIN fournisseurs f ON ms.fournisseur_id = f.id
    LEFT JOIN users u ON ms.user_id=u.id
    $where
    ORDER BY ms.date_mouv DESC
    LIMIT 500
");
$mouvements->execute($params);
$mouvements = $mouvements->fetchAll();

$produits = $pdo->query("SELECT id,nom,code FROM produits WHERE actif=1 ORDER BY nom")->fetchAll();

// Totaux
$total_entrees = array_sum(array_map(fn($m) => $m['type'] === 'entree' ? (float)$m['quantite'] : 0, $mouvements));
$total_sorties = array_sum(array_map(fn($m) => $m['type'] === 'sortie' ? (float)$m['quantite'] : 0, $mouvements));

$type_labels = ['entree' => 'Entrée', 'sortie' => 'Sortie', 'transfert' => 'Transfert', 'ajustement' => 'Ajustement', 'production' => 'Production'];
$type_badges = ['entree' => 'bk', 'sortie' => 'bd', 'transfert' => 'bi2', 'ajustement' => 'bw', 'production' => ''];

pageOpen('Mouvements de stock', 'Historique des mouvements', 'mouvements');
?>
<div class="page-hd">
  <div>
    <div class="page-title">🕐 Mouvements de stock</div>
    <div class="page-sub"><?= count($mouvements) ?> mouvement(s) trouvé(s)</div>
  </div>
  <div class="d-flex gap-2">
    <a href="entree.php" class="btn-sp"><i class="bi bi-box-arrow-in-down"></i> Entrée</a>
    <a href="sortie.php" class="btn-out"><i class="bi bi-box-arrow-up"></i> Sortie</a>
  </div>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-2">
        <label class="fl-label">Du</label>
        <input type="date" name="date_d" class="form-control" value="<?= e($filtre_date_d) ?>">
      </div>
      <div class="col-md-2">
        <label class="fl-label">Au</label>
        <input type="date" name="date_f" class="form-control" value="<?= e($filtre_date_f) ?>">
      </div>
      <div class="col-md-2">
        <label class="fl-label">Type</label>
        <select name="type" class="form-select">
          <option value="">Tous</option>
          <?php foreach ($type_labels as $k => $v): ?>
            <option value="<?= $k ?>" <?= $filtre_type === $k ? 'selected' : '' ?>><?= $v ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <label class="fl-label">Produit</label>
        <select name="produit_id" class="form-select">
          <option value="0">Tous les produits</option>
          <?php foreach ($produits as $p): ?>
            <option value="<?= $p['id'] ?>" <?= $filtre_prod === $p['id'] ? 'selected' : '' ?>>[<?= e($p['code']) ?>] <?= e($p['nom']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <label class="fl-label">N° de lot</label>
        <input type="text" name="lot" class="form-control" value="<?= e($filtre_lot) ?>" placeholder="Ex: LOT-2026-0012">
      </div>
      <div class="col-md-1">
        <button type="submit" class="btn-sp w-100" style="justify-content:center"><i class="bi bi-search"></i></button>
      </div>
    </form>
  </div>
</div>

<!-- Résumé -->
<div class="row g-3 mb-3">
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-arrow-down-circle" style="color:#16A34A"></i>
      <div class="kpi-val" style="color:#16A34A"><?= fmt($total_entrees, 2) ?></div>
      <div class="kpi-lbl">Total entrées</div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-arrow-up-circle" style="color:#DC2626"></i>
      <div class="kpi-val" style="color:#DC2626"><?= fmt($total_sorties, 2) ?></div>
      <div class="kpi-lbl">Total sorties</div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-balance-scale" style="color:var(--sp)"></i>
      <div class="kpi-val"><?= fmt($total_entrees - $total_sorties, 2) ?></div>
      <div class="kpi-lbl">Balance nette</div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="kpi"><i class="bi bi-list-ol" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= count($mouvements) ?></div>
      <div class="kpi-lbl">Nb opérations</div>
    </div>
  </div>
</div>

<!-- Tableau -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblMvt" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Date</th>
            <th>Produit</th>
            <th>Type</th>
            <th>Quantité</th>
            <th>Dépôt</th>
            <th>Fournisseur</th>
            <th>N° Lot</th>
            <th>Qualité</th>
            <th>Référence</th>
            <th>Motif</th>
            <th>Opérateur</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($mouvements as $m):
            $tl = $type_labels[$m['type']] ?? $m['type'];
            $tb = $type_badges[$m['type']] ?? '';
            $signe = in_array($m['type'], ['entree']) ? '+' : (in_array($m['type'], ['sortie']) ? '-' : '');
            $color = $m['type'] === 'entree' ? '#16A34A' : ($m['type'] === 'sortie' ? '#DC2626' : 'inherit');

            // Résumé qualité compact
            $qualite = [];
            if (!empty($m['taille']))   $qualite[] = e($m['taille']);
            if (!empty($m['couleur']))  $qualite[] = e($m['couleur']);
            if (!empty($m['proprete'])) $qualite[] = e($m['proprete']);
            if ($m['taux_humidite'] !== null) $qualite[] = fmt((float)$m['taux_humidite'], 2) . '% hum.';
            $qualiteStr = !empty($qualite) ? implode(' · ', $qualite) : '';
          ?>
            <tr>
              <td><?= fdatetime($m['date_mouv']) ?></td>
              <td><strong><?= e($m['produit']) ?></strong><br><code style="font-size:.72rem"><?= e($m['code']) ?></code></td>
              <td><span class="<?= $tb ?>"><?= $tl ?></span></td>
              <td><span style="font-weight:600;color:<?= $color ?>"><?= $signe ?><?= fmt($m['quantite'], 3) ?></span> <small><?= e($m['unite']) ?></small></td>
              <td><?= e($m['depot_dest'] ?? $m['depot_source'] ?? '—') ?></td>
              <td style="font-size:.8rem"><?= e($m['fournisseur'] ?? '—') ?></td>
              <td><?php if (!empty($m['numero_lot'])): ?><code style="font-size:.72rem"><?= e($m['numero_lot']) ?></code><?php else: ?>—<?php endif; ?></td>
              <td style="font-size:.74rem;color:var(--muted)"><?= $qualiteStr ?: '—' ?></td>
              <td><?= e($m['reference'] ?? '—') ?></td>
              <td style="max-width:150px;font-size:.78rem"><?= e($m['motif'] ?? '—') ?></td>
              <td style="font-size:.78rem"><?= e($m['operateur'] ?? 'Système') ?></td>
              <td>
                <?php if ($m['type'] === 'entree'):
                  $peutModifier = peutModifierEntree($m, $S_ID, $S_ROLE);
                  $estAuteur    = (int)$m['user_id'] === $S_ID;
                  $estAdmin     = in_array($S_ROLE, ['super_admin', 'admin']);
                ?>
                  <?php if ($peutModifier): ?>
                    <a href="modifier_entree.php?id=<?= $m['id'] ?>" class="btn btn-sm btn-outline-primary py-0" title="Modifier">
                      <i class="bi bi-pencil"></i>
                    </a>
                  <?php elseif ($estAuteur && !$estAdmin): ?>
                    <button class="btn btn-sm btn-outline-warning py-0" title="Signaler une erreur"
                      onclick="ouvrirSignalement(<?= $m['id'] ?>,'<?= e($m['produit']) ?>')">
                      <i class="bi bi-flag"></i>
                    </button>
                  <?php endif; ?>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
  $(document).ready(function() {
    $('#tblMvt').DataTable({
      order: [
        [0, 'desc']
      ],
      pageLength: 25
    });
  });
</script>
<div class="modal fade" id="modalSignal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST" action="signalements.php">
        <input type="hidden" name="action" value="signaler">
        <input type="hidden" name="mouvement_id" id="sigMouvId">
        <div class="modal-header">
          <h5 class="modal-title">🚩 Signaler une erreur — <span id="sigProdNom"></span></h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <label class="fl-label">Décrivez l'erreur *</label>
          <textarea name="motif" class="form-control" rows="3" required placeholder="Ex: mauvaise quantité saisie, devait être 50kg au lieu de 500kg"></textarea>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-warning btn-sm">Envoyer le signalement</button>
        </div>
      </form>
    </div>
  </div>
</div>
<script>
  function ouvrirSignalement(id, nomProduit) {
    document.getElementById('sigMouvId').value = id;
    document.getElementById('sigProdNom').textContent = nomProduit;
    new bootstrap.Modal(document.getElementById('modalSignal')).show();
  }
</script>
<?php pageClose(); ?>