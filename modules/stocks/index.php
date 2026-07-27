<?php
require_once '_init.php';

// KPIs
$total_produits  = (int)$pdo->query("SELECT COUNT(*) FROM produits WHERE actif=1")->fetchColumn();
$total_categories= (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn();
$mouvements_today= (int)$pdo->query("SELECT COUNT(*) FROM mouvements_stock WHERE DATE(date_mouv)=CURDATE()")->fetchColumn();
$valeur_stock    = (float)$pdo->query("SELECT COALESCE(SUM(s.quantite*p.prix_unitaire),0) FROM stocks s JOIN produits p ON s.produit_id=p.id")->fetchColumn();

// Produits avec stocks
$produits = $pdo->query("
    SELECT p.id, p.code, p.nom, p.unite, p.prix_unitaire, p.seuil_alerte,
           c.nom AS categorie, c.type AS cat_type,
           COALESCE(SUM(s.quantite),0) AS stock_total
    FROM produits p
    LEFT JOIN categories c ON p.categorie_id=c.id
    LEFT JOIN stocks s ON s.produit_id=p.id
    WHERE p.actif=1
    GROUP BY p.id
    ORDER BY p.nom
")->fetchAll();

pageOpen('Vue d\'ensemble', 'Tableau de bord Stocks', 'index');
?>

<div class="page-hd">
  <div><div class="page-title">📦 Gestion des Stocks</div><div class="page-sub">Vue d'ensemble de tous les articles</div></div>
  <div class="d-flex gap-2">
    <a href="entree.php" class="btn-sp"><i class="bi bi-box-arrow-in-down"></i> Entrée</a>
    <a href="sortie.php" class="btn-out"><i class="bi bi-box-arrow-up"></i> Sortie</a>
    <a href="produits.php" class="btn-sp"><i class="bi bi-plus-lg"></i> Nouveau produit</a>
  </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-box-seam" style="color:var(--sp)"></i>
      <div class="kpi-val"><?=fmt($total_produits)?></div><div class="kpi-lbl">Produits actifs</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-tags" style="color:#7C3AED"></i>
      <div class="kpi-val"><?=fmt($total_categories)?></div><div class="kpi-lbl">Catégories</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-exclamation-triangle" style="color:#DC2626"></i>
      <div class="kpi-val" style="color:<?=$NB_ALERTES>0?'#DC2626':'#16A34A'?>"><?=fmt($NB_ALERTES)?></div>
      <div class="kpi-lbl">Alertes rupture</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-clock-history" style="color:#0284C7"></i>
      <div class="kpi-val"><?=fmt($mouvements_today)?></div><div class="kpi-lbl">Mouvements aujourd'hui</div></div>
  </div>
</div>

<!-- Tableau produits -->
<div class="card-n">
  <div class="card-hd">
    <span><i class="bi bi-table me-2"></i>Tous les produits</span>
    <a href="produits.php" class="btn-sp" style="font-size:.78rem;padding:.3rem .75rem">Gérer les produits</a>
  </div>
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblProduits" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Code</th><th>Produit</th><th>Catégorie</th>
            <th>Stock actuel</th><th>Seuil alerte</th><th>Unité</th>
            <th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach($produits as $p):
            $pct   = $p['seuil_alerte']>0 ? min(100,round($p['stock_total']/$p['seuil_alerte']*100)) : 100;
            $color = $p['stock_total']<=0 ? '#DC2626' : ($p['stock_total']<=$p['seuil_alerte'] ? '#D97706' : '#16A34A');
            $badge = $p['stock_total']<=0 ? 'bd' : ($p['stock_total']<=$p['seuil_alerte'] ? 'bw' : 'bk');
            $label = $p['stock_total']<=0 ? 'Rupture' : ($p['stock_total']<=$p['seuil_alerte'] ? 'Faible' : 'Normal');
        ?>
          <tr>
            <td><code style="font-size:.78rem"><?=e($p['code'])?></code></td>
            <td><span style="font-weight:500"><?=e($p['nom'])?></span></td>
            <td><span class="bi2"><?=e($p['categorie'])?></span></td>
            <td>
              <span style="font-weight:600;color:<?=$color?>"><?=fmt($p['stock_total'],2)?></span>
              <span style="font-size:.72rem;color:var(--muted)"> <?=e($p['unite'])?></span>
              <div class="stock-bar"><div class="stock-fill" style="width:<?=$pct?>%;background:<?=$color?>"></div></div>
            </td>
            <td><?=fmt($p['seuil_alerte'],2)?> <?=e($p['unite'])?></td>
            <td><?=e($p['unite'])?></td>
            <td><span class="<?=$badge?>"><?=$label?></span></td>
            <td>
              <a href="entree.php?produit_id=<?=$p['id']?>" class="btn btn-sm btn-outline-success py-0" title="Entrée"><i class="bi bi-box-arrow-in-down"></i></a>
              <a href="sortie.php?produit_id=<?=$p['id']?>" class="btn btn-sm btn-outline-danger py-0" title="Sortie"><i class="bi bi-box-arrow-up"></i></a>
              <a href="mouvements.php?produit_id=<?=$p['id']?>" class="btn btn-sm btn-outline-secondary py-0" title="Historique"><i class="bi bi-clock-history"></i></a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
$(document).ready(function(){
  $('#tblProduits').DataTable({order:[[3,'asc']]});
});
</script>
<?php pageClose(); ?>
