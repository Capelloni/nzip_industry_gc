<?php
require_once '_init.php';

if ($_SERVER['REQUEST_METHOD']==='POST') {
    $produit_id = (int)$_POST['produit_id'];
    $quantite   = (float)$_POST['quantite'];
    $depot      = trim($_POST['depot']     ?? 'Principal');
    $reference  = trim($_POST['reference'] ?? '');
    $motif      = trim($_POST['motif']     ?? '');
    $date_mouv  = $_POST['date_mouv']      ?? date('Y-m-d');

    if ($produit_id===0 || $quantite<=0) { flashErr('Produit et quantité obligatoires.'); header('Location: sortie.php'); exit; }

    // Vérifier stock suffisant
    $s = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
    $s->execute([$produit_id,$depot]);
    $stk = $s->fetch();
    if (!$stk || $stk['quantite'] < $quantite) {
        flashErr("Stock insuffisant dans ce dépôt. Disponible : ".fmt($stk['quantite']??0,2));
        header('Location: sortie.php'); exit;
    }

    try {
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO mouvements_stock (produit_id,type,quantite,depot_source,reference,motif,user_id,date_mouv) VALUES (?,?,?,?,?,?,?,?)")
            ->execute([$produit_id,'sortie',$quantite,$depot,$reference,$motif,$S_ID,$date_mouv]);
        $pdo->prepare("UPDATE stocks SET quantite=quantite-? WHERE produit_id=? AND depot=?")->execute([$quantite,$produit_id,$depot]);
        $pdo->commit();
        flashOk("Sortie de ".fmt($quantite,2)." enregistrée avec succès.");
    } catch(Exception $e) {
        $pdo->rollBack(); flashErr('Erreur : '.$e->getMessage());
    }
    header('Location: sortie.php'); exit;
}

// AJAX stock dispo
if (isset($_GET['ajax']) && $_GET['ajax']==='stock') {
    $s = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
    $s->execute([(int)$_GET['produit_id'], $_GET['depot']??'Principal']);
    $row = $s->fetch();
    header('Content-Type: application/json');
    echo json_encode(['quantite'=>$row?$row['quantite']:0]); exit;
}

$produit_id_pre = (int)($_GET['produit_id'] ?? 0);
$produits = $pdo->query("SELECT p.id,p.nom,p.code,p.unite,COALESCE(SUM(s.quantite),0) AS stock FROM produits p LEFT JOIN stocks s ON s.produit_id=p.id WHERE p.actif=1 GROUP BY p.id HAVING stock>0 ORDER BY p.nom")->fetchAll();
$derniers = $pdo->query("SELECT ms.*,p.nom AS produit,p.unite FROM mouvements_stock ms JOIN produits p ON ms.produit_id=p.id WHERE ms.type='sortie' ORDER BY ms.date_mouv DESC LIMIT 10")->fetchAll();

pageOpen('Sortie de stock','Enregistrer une sortie','sortie');
?>
<div class="page-hd">
  <div><div class="page-title">📤 Sortie de stock</div><div class="page-sub">Enregistrer une sortie de marchandises</div></div>
  <a href="index.php" class="btn-out"><i class="bi bi-arrow-left"></i> Retour</a>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-box-arrow-up me-2 text-danger"></i>Formulaire de sortie</span></div>
      <div class="card-bd">
        <form method="POST" onsubmit="return verifierStock()">
          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Produit *</label>
              <select name="produit_id" id="selProd" class="form-select" required onchange="chargerStock()">
                <option value="">-- Sélectionner un produit --</option>
                <?php foreach($produits as $p): ?>
                <option value="<?=$p['id']?>" data-unite="<?=e($p['unite'])?>" <?=$p['id']===$produit_id_pre?'selected':''?>>
                  [<?=e($p['code'])?>] <?=e($p['nom'])?> — Stock: <?=fmt($p['stock'],2)?> <?=e($p['unite'])?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Dépôt source</label>
              <select name="depot" id="selDepot" class="form-select" onchange="chargerStock()">
                <option value="Principal">Dépôt Principal</option>
                <option value="Secondaire">Dépôt Secondaire</option>
                <option value="Production">Zone Production</option>
              </select>
            </div>
            <div class="col-md-6">
              <div id="stockDispo" style="background:#F5F0EB;border-radius:8px;padding:.7rem;font-size:.83rem;margin-top:1.5rem">
                <i class="bi bi-info-circle me-1"></i>Stock disponible : <strong id="stockVal">—</strong>
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Quantité à sortir *</label>
              <div class="input-group">
                <input type="number" name="quantite" id="qte" class="form-control" min="0.001" step="0.001" required placeholder="0.000">
                <span class="input-group-text" id="uniteLabel" style="font-size:.82rem">unité</span>
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date de sortie</label>
              <input type="date" name="date_mouv" class="form-control" value="<?=date('Y-m-d')?>">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Référence</label>
              <input type="text" name="reference" class="form-control" placeholder="Ex: OF-2025-010">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Motif *</label>
              <select name="motif" class="form-select">
                <option>Consommation production</option>
                <option>Vente directe</option>
                <option>Perte / Casse</option>
                <option>Retour fournisseur</option>
                <option>Autre</option>
              </select>
            </div>
            <div class="col-12">
              <button type="submit" class="btn btn-danger w-100" style="border-radius:8px;padding:.7rem">
                <i class="bi bi-check-lg me-1"></i> Enregistrer la sortie
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Dernières sorties</span></div>
      <div class="card-bd p-0">
        <?php if(empty($derniers)): ?>
          <div style="padding:1rem;text-align:center;color:var(--muted);font-size:.84rem">Aucune sortie enregistrée</div>
        <?php else: foreach($derniers as $d): ?>
          <div style="display:flex;justify-content:space-between;align-items:center;padding:.55rem 1rem;border-bottom:1px solid #F5F0EB;font-size:.82rem">
            <div>
              <div style="font-weight:500"><?=e($d['produit'])?></div>
              <div style="color:var(--muted);font-size:.73rem"><?=fdatetime($d['date_mouv'])?> · <?=e($d['depot_source'])?></div>
            </div>
            <span class="bd">-<?=fmt($d['quantite'],2)?> <?=e($d['unite'])?></span>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
</div>

<script>
let stockMax = 0;
function chargerStock(){
  const pid = document.getElementById('selProd').value;
  const dep = document.getElementById('selDepot').value;
  const opt = document.getElementById('selProd').options[document.getElementById('selProd').selectedIndex];
  document.getElementById('uniteLabel').textContent = opt.dataset.unite || 'unité';
  if(!pid) return;
  fetch('sortie.php?ajax=stock&produit_id='+pid+'&depot='+dep)
    .then(r=>r.json()).then(d=>{
      stockMax = parseFloat(d.quantite)||0;
      const el = document.getElementById('stockVal');
      el.textContent = stockMax.toFixed(2)+' '+(opt.dataset.unite||'');
      el.style.color = stockMax<=0?'#DC2626':'#16A34A';
      document.getElementById('qte').max = stockMax;
    });
}
function verifierStock(){
  const qte = parseFloat(document.getElementById('qte').value)||0;
  if(qte>stockMax){
    Swal.fire({icon:'error',title:'Stock insuffisant',text:'Quantité demandée ('+qte+') > stock disponible ('+stockMax+')'});
    return false;
  }
  return true;
}
document.addEventListener('DOMContentLoaded',()=>{ if(document.getElementById('selProd').value) chargerStock(); });
</script>
<?php pageClose(); ?>
