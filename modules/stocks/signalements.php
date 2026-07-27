<?php
require_once '_init.php';

// ── POST : créer un signalement ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'signaler') {
    $mouvement_id = (int)($_POST['mouvement_id'] ?? 0);
    $motif        = trim($_POST['motif'] ?? '');
    if ($mouvement_id === 0 || empty($motif)) {
        flashErr('Motif du signalement requis.');
    } else {
        $pdo->prepare("INSERT INTO signalements_stock (mouvement_id,user_id,motif) VALUES (?,?,?)")
            ->execute([$mouvement_id, $S_ID, $motif]);
        flashOk('Erreur signalée à l\'administrateur.');
    }
    header('Location: mouvements.php'); exit;
}

// Liste réservée à l'admin pour le traitement, mais un magasinier peut voir ses propres signalements
$estAdmin = in_array($S_ROLE, ['super_admin','admin']);

$sql = "
    SELECT s.*, ms.produit_id, ms.quantite, ms.depot_dest, ms.date_mouv,
           p.nom AS produit, p.unite,
           CONCAT(u.nom,' ',u.prenom) AS signaleur,
           CONCAT(t.nom,' ',t.prenom) AS traiteur
    FROM signalements_stock s
    JOIN mouvements_stock ms ON s.mouvement_id = ms.id
    JOIN produits p ON ms.produit_id = p.id
    LEFT JOIN users u ON s.user_id = u.id
    LEFT JOIN users t ON s.traite_par = t.id
";
$params = [];
if (!$estAdmin) { $sql .= " WHERE s.user_id = ?"; $params[] = $S_ID; }
$sql .= " ORDER BY s.statut ASC, s.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$signalements = $stmt->fetchAll();

pageOpen('Signalements', 'Erreurs de saisie signalées', 'signalements');
?>
<div class="page-hd">
  <div><div class="page-title">🚩 Signalements</div><div class="page-sub"><?=count($signalements)?> signalement(s)</div></div>
</div>

<div class="card-n">
  <div class="card-bd p-0">
    <table id="tblSig" class="table table-hover mb-0">
      <thead class="table-light">
        <tr><th>Produit</th><th>Quantité</th><th>Signalé par</th><th>Motif</th><th>Statut</th><th>Traité par</th><th>Date</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php foreach ($signalements as $s): ?>
        <tr>
          <td><strong><?=e($s['produit'])?></strong></td>
          <td><?=fmt($s['quantite'],3)?> <?=e($s['unite'])?></td>
          <td style="font-size:.82rem"><?=e($s['signaleur'] ?: '—')?></td>
          <td style="font-size:.82rem;max-width:250px"><?=e($s['motif'])?></td>
          <td><?= $s['statut']==='traité' ? '<span class="bk">✅ Traité</span>' : '<span class="bw">⏳ En attente</span>' ?></td>
          <td style="font-size:.8rem"><?=e($s['traiteur'] ?: '—')?></td>
          <td style="font-size:.78rem"><?=fdatetime($s['created_at'])?></td>
          <td>
            <?php if ($estAdmin): ?>
            <a href="modifier_entree.php?id=<?=$s['mouvement_id']?>" class="btn btn-sm btn-outline-primary py-0" title="Corriger l'opération">
              <i class="bi bi-pencil"></i> Corriger
            </a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<script>$(document).ready(()=> $('#tblSig').DataTable({order:[[4,'asc']]}));</script>
<?php pageClose(); ?>