<?php
require_once '_init.php';

$alertes = $pdo->query("
    SELECT p.id, p.code, p.nom, p.unite, p.seuil_alerte, p.prix_unitaire,
           c.nom AS categorie, c.type AS cat_type,
           COALESCE(SUM(s.quantite),0) AS stock_total,
           MAX(ms.date_mouv) AS dernier_mouvement
    FROM produits p
    LEFT JOIN categories c ON p.categorie_id=c.id
    LEFT JOIN stocks s ON s.produit_id=p.id
    LEFT JOIN mouvements_stock ms ON ms.produit_id=p.id
    WHERE p.actif=1
    GROUP BY p.id
    HAVING stock_total <= p.seuil_alerte
    ORDER BY (stock_total/NULLIF(p.seuil_alerte,0)) ASC
")->fetchAll();

$ruptures  = array_filter($alertes, fn($a)=>$a['stock_total']<=0);
$critiques = array_filter($alertes, fn($a)=>$a['stock_total']>0 && $a['stock_total']<=$a['seuil_alerte']/2);
$faibles   = array_filter($alertes, fn($a)=>$a['stock_total']>$a['seuil_alerte']/2 && $a['stock_total']<=$a['seuil_alerte']);

pageOpen('Alertes de rupture','Produits sous le seuil d\'alerte','alertes');
?>
<div class="page-hd">
  <div>
    <div class="page-title">🚨 Alertes de rupture</div>
    <div class="page-sub"><?=count($alertes)?> produit(s) nécessitent un réapprovisionnement</div>
  </div>
  <a href="entree.php" class="btn-sp"><i class="bi bi-box-arrow-in-down"></i> Enregistrer une entrée</a>
</div>

<!-- Résumé compteurs -->
<div class="row g-3 mb-4">
  <div class="col-md-4">
    <div class="kpi">
      <i class="bi bi-x-circle-fill" style="color:#DC2626"></i>
      <div class="kpi-val" style="color:#DC2626"><?=count($ruptures)?></div>
      <div class="kpi-lbl">Rupture totale (stock = 0)</div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="kpi">
      <i class="bi bi-exclamation-circle-fill" style="color:#D97706"></i>
      <div class="kpi-val" style="color:#D97706"><?=count($critiques)?></div>
      <div class="kpi-lbl">Stock critique (< 50% seuil)</div>
    </div>
  </div>
  <div class="col-md-4">
    <div class="kpi">
      <i class="bi bi-exclamation-triangle-fill" style="color:#CA8A04"></i>
      <div class="kpi-val" style="color:#CA8A04"><?=count($faibles)?></div>
      <div class="kpi-lbl">Stock faible (< seuil)</div>
    </div>
  </div>
</div>

<?php if(empty($alertes)): ?>
<div style="text-align:center;padding:3rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
  <div style="font-size:3rem;margin-bottom:1rem">✅</div>
  <div style="font-size:1.1rem;font-weight:600;color:#16A34A">Tous les stocks sont normaux !</div>
  <div style="color:var(--muted);font-size:.85rem;margin-top:.4rem">Aucun produit n'est en dessous du seuil d'alerte.</div>
</div>
<?php else: ?>

<!-- Tableau alertes -->
<div class="card-n">
  <div class="card-hd">
    <span><i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>Produits à réapprovisionner</span>
    <span style="font-size:.78rem;color:var(--muted)">Trié par niveau de criticité</span>
  </div>
  <div class="card-bd p-0">
    <table id="tblAlertes" class="table table-hover mb-0">
      <thead class="table-light">
        <tr>
          <th>Criticité</th><th>Code</th><th>Produit</th><th>Catégorie</th>
          <th>Stock actuel</th><th>Seuil alerte</th><th>Manquant</th>
          <th>Dernier mouvement</th><th>Actions</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach($alertes as $a):
        $pct      = $a['seuil_alerte']>0 ? round($a['stock_total']/$a['seuil_alerte']*100) : 0;
        $manquant = max(0, $a['seuil_alerte'] - $a['stock_total']);

        if ($a['stock_total'] <= 0) {
            $niv = 'bd'; $label_niv = '🔴 Rupture';
        } elseif ($a['stock_total'] <= $a['seuil_alerte']/2) {
            $niv = 'bd'; $label_niv = '🟠 Critique';
        } else {
            $niv = 'bw'; $label_niv = '🟡 Faible';
        }
      ?>
        <tr>
          <td><span class="<?=$niv?>"><?=$label_niv?></span></td>
          <td><code><?=e($a['code'])?></code></td>
          <td>
            <strong><?=e($a['nom'])?></strong>
            <div class="stock-bar" style="margin-top:4px;width:100px">
              <div class="stock-fill" style="width:<?=$pct?>%;background:<?=$a['stock_total']<=0?'#DC2626':($pct<50?'#D97706':'#CA8A04')?>"></div>
            </div>
            <small style="color:var(--muted);font-size:.7rem"><?=$pct?>% du seuil</small>
          </td>
          <td><span class="bi2"><?=e($a['categorie'])?></span></td>
          <td>
            <strong style="color:<?=$a['stock_total']<=0?'#DC2626':'#D97706'?>"><?=fmt($a['stock_total'],3)?></strong>
            <span style="font-size:.72rem;color:var(--muted)"> <?=e($a['unite'])?></span>
          </td>
          <td><?=fmt($a['seuil_alerte'],3)?> <?=e($a['unite'])?></td>
          <td><span style="color:#DC2626;font-weight:600"><?=fmt($manquant,3)?> <?=e($a['unite'])?></span></td>
          <td style="font-size:.78rem;color:var(--muted)"><?=$a['dernier_mouvement']?fdatetime($a['dernier_mouvement']):'Jamais'?></td>
          <td>
            <a href="entree.php?produit_id=<?=$a['id']?>" class="btn-sp" style="font-size:.75rem;padding:.25rem .65rem">
              <i class="bi bi-box-arrow-in-down"></i> Approvisionner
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
$(document).ready(function(){
  $('#tblAlertes').DataTable({order:[[0,'desc']],pageLength:25});
});
</script>
<?php pageClose(); ?>
