<?php
require_once '_init.php';

// ── AJAX get BL ───────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT bl.*, v.montant_ttc, v.statut_paiement, v.date_vente,
               c.nom AS client, c.adresse, c.telephone, c.ville
        FROM bons_livraison bl
        JOIN ventes v ON bl.vente_id = v.id
        JOIN clients c ON v.client_id = c.id
        WHERE bl.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('BL introuvable.', 404);

    // Détails articles
    $det = $pdo->prepare("
        SELECT dv.quantite, dv.prix_unitaire, dv.remise,
               p.nom, p.code, p.unite
        FROM details_vente dv
        JOIN produits p ON dv.produit_id = p.id
        WHERE dv.vente_id = ?
    ");
    $det->execute([$row['vente_id']]);
    $row['articles'] = $det->fetchAll();
    jsonOk('OK', ['bl' => $row]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer BL depuis une vente
    if ($action === 'creer') {
        $vente_id = (int)($_POST['vente_id'] ?? 0);
        $date_bl  = $_POST['date_bl'] ?? date('Y-m-d');
        if ($vente_id === 0) { flashErr('Vente obligatoire.'); header('Location: livraisons.php'); exit; }

        // Vérifier si BL existe déjà
        $ex = $pdo->prepare("SELECT id FROM bons_livraison WHERE vente_id=?");
        $ex->execute([$vente_id]);
        if ($ex->fetch()) { flashErr('Un BL existe déjà pour cette vente.'); header('Location: livraisons.php'); exit; }

        $numero = genererNumero($pdo, 'BL', 'bons_livraison');
        $pdo->prepare("INSERT INTO bons_livraison (numero, vente_id, date_bl, statut) VALUES (?,?,?,'préparé')")
            ->execute([$numero, $vente_id, $date_bl]);
        flashOk("Bon de livraison $numero créé.");
        header('Location: livraisons.php'); exit;
    }

    // Changer statut
    if ($action === 'statut') {
        $nouveau = $_POST['statut'] ?? '';
        $ok_list = ['préparé', 'expédié', 'livré'];
        if (!in_array($nouveau, $ok_list)) { flashErr('Statut invalide.'); header('Location: livraisons.php'); exit; }
        $pdo->prepare("UPDATE bons_livraison SET statut=? WHERE id=?")->execute([$nouveau, $id]);
        flashOk("BL mis à jour : $nouveau.");
        header('Location: livraisons.php'); exit;
    }

    // Supprimer BL
    if ($action === 'supprimer') {
        $stmt = $pdo->prepare("SELECT statut FROM bons_livraison WHERE id=?");
        $stmt->execute([$id]);
        $bl = $stmt->fetch();
        if ($bl && $bl['statut'] !== 'préparé') {
            flashErr('Seul un BL en statut "Préparé" peut être supprimé.');
        } else {
            $pdo->prepare("DELETE FROM bons_livraison WHERE id=?")->execute([$id]);
            flashOk('Bon de livraison supprimé.');
        }
        header('Location: livraisons.php'); exit;
    }
}

// ── Impression BL ─────────────────────────────────────────────
if (isset($_GET['print'])) {
    $pid  = (int)$_GET['print'];
    $stmt = $pdo->prepare("
        SELECT bl.*, v.date_vente, v.montant_ttc,
               c.nom AS client, c.adresse, c.telephone, c.ville
        FROM bons_livraison bl
        JOIN ventes v ON bl.vente_id = v.id
        JOIN clients c ON v.client_id = c.id
        WHERE bl.id = ?
    ");
    $stmt->execute([$pid]);
    $bl = $stmt->fetch();

    $det = $pdo->prepare("
        SELECT dv.quantite, dv.prix_unitaire, dv.remise,
               (dv.quantite * dv.prix_unitaire * (1 - dv.remise/100)) AS montant,
               p.nom, p.code, p.unite
        FROM details_vente dv
        JOIN produits p ON dv.produit_id = p.id
        WHERE dv.vente_id = (SELECT vente_id FROM bons_livraison WHERE id=?)
    ");
    $det->execute([$pid]);
    $articles = $det->fetchAll();

    if ($bl) {
        // Ouvrir dans un nouvel onglet avec HTML imprimable
        header('Content-Type: text/html; charset=utf-8');
        ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>BL <?= e($bl['numero']) ?></title>
<style>
body{font-family:Arial,sans-serif;max-width:780px;margin:2rem auto;color:#2C1A0E;font-size:13px}
.header{display:flex;justify-content:space-between;border-bottom:3px solid #0284C7;padding-bottom:1rem;margin-bottom:1.5rem}
.logo{font-size:1.4rem;font-weight:700;color:#0284C7}.logo-sub{font-size:.8rem;color:#9A7B6A}
.bl-num{text-align:right}.bl-num h2{font-size:1.4rem;color:#0284C7;margin:0}
.bl-num p{font-size:.82rem;color:#9A7B6A;margin:.2rem 0}
.client-box{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1.5rem;font-size:.87rem}
.client-box div{background:#E0F2FE;border-radius:8px;padding:.8rem 1rem}
.client-box strong{display:block;font-size:1rem;margin-bottom:.3rem;color:#0284C7}
table{width:100%;border-collapse:collapse;margin-bottom:1rem;font-size:.85rem}
th{background:#0284C7;color:#fff;padding:.5rem .7rem;text-align:left}
td{padding:.45rem .7rem;border-bottom:1px solid #E0F2FE}
tr:nth-child(even) td{background:#F5F9FF}
.qte-check{width:80px;border-bottom:1px solid #666;display:inline-block;height:18px}
.signature{display:grid;grid-template-columns:1fr 1fr;gap:2rem;margin-top:2rem;font-size:.85rem}
.sig-box{border:1px solid #E0F2FE;border-radius:8px;padding:.8rem 1rem;min-height:80px}
.sig-box strong{display:block;margin-bottom:.3rem;color:#0284C7;font-size:.82rem;text-transform:uppercase}
.statut-badge{display:inline-block;padding:.3rem .8rem;border-radius:20px;font-size:.82rem;font-weight:600}
.prepare{background:#FEF3C7;color:#92400E}.expedie{background:#EFF6FF;color:#1D4ED8}.livre{background:#D1FAE5;color:#065F46}
.footer{text-align:center;font-size:.76rem;color:#9A7B6A;margin-top:2rem;padding-top:1rem;border-top:1px solid #E0F2FE}
@media print{.no-print{display:none}body{margin:.5cm}}
</style>
</head>
<body>

<div class="header">
  <div>
    <div class="logo">NZIP INDUSTRY GC</div>
    <div class="logo-sub">Cameroun &nbsp;·&nbsp; nzip.cm</div>
  </div>
  <div class="bl-num">
    <h2>BON DE LIVRAISON</h2>
    <p>N° <?= e($bl['numero']) ?></p>
    <p>Date : <?= date('d/m/Y', strtotime($bl['date_bl'])) ?></p>
    <p>Vente du : <?= date('d/m/Y', strtotime($bl['date_vente'])) ?></p>
    <p>
      <?php
      $cls_map = ['préparé'=>'prepare','expédié'=>'expedie','livré'=>'livre'];
      $cls = $cls_map[$bl['statut']] ?? 'prepare';
      ?>
      <span class="statut-badge <?= $cls ?>"><?= strtoupper(e($bl['statut'])) ?></span>
    </p>
  </div>
</div>

<div class="client-box">
  <div>
    <strong>Expéditeur</strong>
    NZIP INDUSTRY GC<br>
    Cameroun
  </div>
  <div>
    <strong>Destinataire</strong>
    <?= e($bl['client']) ?><br>
    <?= $bl['ville'] ? e($bl['ville']).'<br>' : '' ?>
    <?= $bl['telephone'] ? '+237 '.e($bl['telephone']) : '' ?>
    <?= $bl['adresse'] ? '<br>'.e($bl['adresse']) : '' ?>
  </div>
</div>

<table>
  <thead>
    <tr>
      <th>#</th>
      <th>Référence</th>
      <th>Désignation</th>
      <th>Quantité commandée</th>
      <th>Quantité livrée</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($articles as $i => $a): ?>
    <tr>
      <td><?= $i+1 ?></td>
      <td><code style="font-size:.78rem"><?= e($a['code']) ?></code></td>
      <td><strong><?= e($a['nom']) ?></strong></td>
      <td><?= number_format($a['quantite'],2,',',' ') ?> <?= e($a['unite']) ?></td>
      <td><span class="qte-check"></span> <?= e($a['unite']) ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<div class="signature">
  <div class="sig-box">
    <strong>Signature du livreur</strong>
    Nom : ___________________________<br><br>
    Signature :
  </div>
  <div class="sig-box">
    <strong>Signature du destinataire</strong>
    Nom : ___________________________<br><br>
    Signature :
  </div>
</div>

<div class="footer">
  NZIP INDUSTRY GC &nbsp;·&nbsp; Bon de livraison N° <?= e($bl['numero']) ?> &nbsp;·&nbsp; <?= date('Y') ?>
</div>

<br>
<button class="no-print" onclick="window.print()" style="background:#0284C7;color:#fff;border:none;padding:.5rem 1.5rem;border-radius:6px;cursor:pointer;font-size:14px">
  🖨️ Imprimer le bon de livraison
</button>

</body>
</html>
<?php
        exit;
    }
}

// ── Données liste ─────────────────────────────────────────────
$filtre_statut = $_GET['statut'] ?? '';
$filtre_mois   = $_GET['mois']   ?? date('Y-m');

$sql = "
    SELECT bl.id, bl.numero, bl.date_bl, bl.statut, bl.vente_id,
           v.montant_ttc, v.statut_paiement,
           c.nom AS client, c.telephone, c.ville,
           COUNT(dv.id) AS nb_articles
    FROM bons_livraison bl
    JOIN ventes v ON bl.vente_id = v.id
    JOIN clients c ON v.client_id = c.id
    LEFT JOIN details_vente dv ON dv.vente_id = v.id
    WHERE DATE_FORMAT(bl.date_bl,'%Y-%m') = ?
";
$params = [$filtre_mois];
if ($filtre_statut) { $sql .= " AND bl.statut=?"; $params[] = $filtre_statut; }
$sql .= " GROUP BY bl.id ORDER BY bl.date_bl DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bls = $stmt->fetchAll();

// Compteurs
$nb_prepares = count(array_filter($bls, fn($b) => $b['statut'] === 'préparé'));
$nb_expedies = count(array_filter($bls, fn($b) => $b['statut'] === 'expédié'));
$nb_livres   = count(array_filter($bls, fn($b) => $b['statut'] === 'livré'));

// Ventes sans BL (pour créer rapidement)
$ventes_sans_bl = $pdo->prepare("
    SELECT v.id, v.numero, v.date_vente, v.montant_ttc, c.nom AS client
    FROM ventes v
    JOIN clients c ON v.client_id = c.id
    LEFT JOIN bons_livraison bl ON bl.vente_id = v.id
    WHERE bl.id IS NULL
    AND v.statut_paiement != 'annulé'
    AND DATE_FORMAT(v.date_vente,'%Y-%m') = ?
    ORDER BY v.date_vente DESC
    LIMIT 20
");
$ventes_sans_bl->execute([$filtre_mois]);
$ventes_sans_bl = $ventes_sans_bl->fetchAll();

pageOpen('Bons de livraison', 'Gestion des expéditions', 'livraisons');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🚚 Bons de livraison</div>
    <div class="page-sub">
      <?= date('F Y', strtotime($filtre_mois.'-01')) ?> &nbsp;·&nbsp;
      <?= count($bls) ?> BL &nbsp;·&nbsp;
      <?= $nb_prepares ?> à expédier
    </div>
  </div>
  <?php if (!empty($ventes_sans_bl)): ?>
  <button class="btn-com" data-bs-toggle="modal" data-bs-target="#modalCreerBL">
    <i class="bi bi-plus-lg"></i> Créer un BL
  </button>
  <?php endif; ?>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-box-seam" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?= $nb_prepares ?></div>
      <div class="kpi-lbl">📦 Préparés</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-truck" style="color:var(--com)"></i>
      <div class="kpi-val" style="color:var(--com)"><?= $nb_expedies ?></div>
      <div class="kpi-lbl">🚚 Expédiés</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-check-circle-fill" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= $nb_livres ?></div>
      <div class="kpi-lbl">✅ Livrés</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-file-earmark-plus" style="color:#9CA3AF"></i>
      <div class="kpi-val" style="color:#9CA3AF"><?= count($ventes_sans_bl) ?></div>
      <div class="kpi-lbl">Ventes sans BL</div>
    </div>
  </div>
</div>

<!-- Filtres statut -->
<div class="d-flex gap-2 mb-3 align-items-center flex-wrap">
  <input type="month" value="<?= e($filtre_mois) ?>" class="form-control form-control-sm" style="width:145px"
         onchange="window.location='livraisons.php?mois='+this.value+'<?= $filtre_statut?'&statut='.urlencode($filtre_statut):'' ?>'">

  <a href="livraisons.php?mois=<?= e($filtre_mois) ?>"
     class="btn-<?= !$filtre_statut?'com':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
    Tous (<?= count($bls) ?>)
  </a>
  <?php foreach (['préparé'=>['bw','📦'],'expédié'=>['bi2','🚚'],'livré'=>['bk','✅']] as $s=>[$cls,$ico]): ?>
  <a href="livraisons.php?mois=<?= e($filtre_mois) ?>&statut=<?= urlencode($s) ?>"
     class="btn-<?= $filtre_statut===$s?'com':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
    <?= $ico ?> <?= ucfirst($s) ?>
  </a>
  <?php endforeach; ?>
</div>

<!-- Tableau BL — 7 colonnes -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblBL" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>N° BL</th>
            <th>Client</th>
            <th>Date BL</th>
            <th>Articles</th>
            <th>Montant</th>
            <th>Statut</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($bls as $bl): ?>
          <tr>
            <td><code style="font-size:.75rem"><?= e($bl['numero']) ?></code></td>
            <td>
              <strong style="font-size:.83rem"><?= e($bl['client']) ?></strong>
              <?php if ($bl['ville']): ?>
              <div style="font-size:.71rem;color:var(--muted)">
                <i class="bi bi-geo-alt" style="font-size:10px"></i> <?= e($bl['ville']) ?>
              </div>
              <?php endif; ?>
            </td>
            <td style="font-size:.78rem"><?= fdate($bl['date_bl']) ?></td>
            <td><span class="bcm"><?= $bl['nb_articles'] ?> art.</span></td>
            <td><?= fmtMontant($bl['montant_ttc']) ?></td>
            <td><?= badgeBL($bl['statut']) ?></td>
            <td>
              <div style="display:flex;gap:3px">
                <!-- Imprimer -->
                <a href="livraisons.php?print=<?= $bl['id'] ?>" target="_blank"
                   class="btn btn-sm btn-outline-primary py-0" title="Imprimer BL">
                  <i class="bi bi-printer"></i>
                </a>

                <!-- Changer statut -->
                <?php if ($bl['statut'] !== 'livré'): ?>
                <div class="dropdown">
                  <button class="btn btn-sm btn-outline-secondary py-0 dropdown-toggle"
                          data-bs-toggle="dropdown" title="Avancer statut">
                    <i class="bi bi-arrow-right-circle"></i>
                  </button>
                  <ul class="dropdown-menu dropdown-menu-end" style="font-size:.82rem">
                    <?php
                    $workflow = ['préparé' => ['expédié','livré'], 'expédié' => ['livré']];
                    $suivants = $workflow[$bl['statut']] ?? [];
                    foreach ($suivants as $ns):
                    ?>
                    <li>
                      <form method="POST" style="display:inline">
                        <input type="hidden" name="action" value="statut">
                        <input type="hidden" name="id"     value="<?= $bl['id'] ?>">
                        <input type="hidden" name="statut" value="<?= $ns ?>">
                        <button type="submit" class="dropdown-item">
                          <?= $ns==='expédié'?'🚚':'✅' ?> Marquer comme <?= $ns ?>
                        </button>
                      </form>
                    </li>
                    <?php endforeach; ?>
                  </ul>
                </div>
                <?php endif; ?>

                <!-- Supprimer (seulement si préparé) -->
                <?php if ($bl['statut'] === 'préparé'): ?>
                <form method="POST" style="display:inline"
                  onsubmit="return confirm('Supprimer ce BL ?')">
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="id"     value="<?= $bl['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer">
                    <i class="bi bi-trash"></i>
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

<!-- ══ MODAL CRÉER BL ══ -->
<div class="modal fade" id="modalCreerBL" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="creer">
        <div class="modal-header" style="background:var(--com-light)">
          <h5 class="modal-title">
            <i class="bi bi-file-earmark-plus me-2" style="color:var(--com)"></i>
            Nouveau bon de livraison
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="fl-label">Vente associée *</label>
            <select name="vente_id" class="form-select" required>
              <option value="">-- Sélectionner une vente --</option>
              <?php foreach ($ventes_sans_bl as $v): ?>
              <option value="<?= $v['id'] ?>">
                <?= e($v['numero']) ?> — <?= e($v['client']) ?>
                (<?= fmtMontant($v['montant_ttc']) ?> · <?= fdate($v['date_vente']) ?>)
              </option>
              <?php endforeach; ?>
            </select>
            <div style="font-size:.76rem;color:var(--muted);margin-top:4px">
              Seules les ventes sans BL sont listées.
            </div>
          </div>
          <div class="mb-3">
            <label class="fl-label">Date du BL</label>
            <input type="date" name="date_bl" class="form-control" value="<?= date('Y-m-d') ?>">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-com">
            <i class="bi bi-check-lg me-1"></i> Créer le BL
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function(){
    if ($('#tblBL').length) {
        $('#tblBL').DataTable({
            order: [[2,'desc']],
            pageLength: 25,
            language: {
                url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json',
                emptyTable: 'Aucun bon de livraison cette période'
            }
        });
    }
});
</script>

<?php pageClose(); ?>
