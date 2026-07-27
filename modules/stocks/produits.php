<?php
require_once '_init.php';

// POST handler
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    if ($action==='ajouter' || $action==='modifier') {
        $code    = trim($_POST['code']         ?? '');
        $nom     = trim($_POST['nom']          ?? '');
        $cat_id  = (int)($_POST['categorie_id'] ?? 0);
        $unite   = trim($_POST['unite']         ?? 'kg');
        $prix    = (float)($_POST['prix_unitaire'] ?? 0);
        $seuil   = (float)($_POST['seuil_alerte']  ?? 0);
        $desc    = trim($_POST['description']  ?? '');

        if (empty($nom) || $cat_id===0) { flashErr('Nom et catégorie obligatoires.'); header('Location: produits.php'); exit; }

        if ($action==='ajouter') {
            // Vérif code unique
            if (!empty($code)) {
                $exists = $pdo->prepare("SELECT COUNT(*) FROM produits WHERE code=?"); $exists->execute([$code]);
                if ($exists->fetchColumn()>0) { flashErr("Le code « $code » existe déjà."); header('Location: produits.php'); exit; }
            } else {
                $count = (int)$pdo->query("SELECT COUNT(*) FROM produits")->fetchColumn()+1;
                $code  = 'PRD-'.str_pad($count,4,'0',STR_PAD_LEFT);
            }
            $stmt = $pdo->prepare("INSERT INTO produits (code,nom,categorie_id,unite,prix_unitaire,seuil_alerte,description) VALUES (?,?,?,?,?,?,?)");
            $stmt->execute([$code,$nom,$cat_id,$unite,$prix,$seuil,$desc]);
            $new_id = $pdo->lastInsertId();
            // Init stock à 0
            $pdo->prepare("INSERT IGNORE INTO stocks (produit_id,quantite,depot) VALUES (?,0,'Principal')")->execute([$new_id]);
            flashOk("Produit « $nom » ajouté avec succès.");
        } else {
            $pdo->prepare("UPDATE produits SET nom=?,categorie_id=?,unite=?,prix_unitaire=?,seuil_alerte=?,description=? WHERE id=?")
                ->execute([$nom,$cat_id,$unite,$prix,$seuil,$desc,$id]);
            flashOk("Produit mis à jour.");
        }
    } elseif ($action==='toggle_actif') {
        $pdo->prepare("UPDATE produits SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut modifié.');
    }
    header('Location: produits.php'); exit;
}

// AJAX get produit
if (isset($_GET['ajax']) && $_GET['ajax']==='get') {
    $p = $pdo->prepare("SELECT * FROM produits WHERE id=?");
    $p->execute([(int)$_GET['id']]);
    header('Content-Type: application/json');
    echo json_encode($p->fetch()); exit;
}

$produits = $pdo->query("
    SELECT p.*,c.nom AS cat_nom,COALESCE(SUM(s.quantite),0) AS stock_total
    FROM produits p
    LEFT JOIN categories c ON p.categorie_id=c.id
    LEFT JOIN stocks s ON s.produit_id=p.id
    GROUP BY p.id ORDER BY p.nom
")->fetchAll();

$categories = $pdo->query("SELECT id,nom,type FROM categories ORDER BY nom")->fetchAll();

pageOpen('Produits','Gérer les produits du stock','produits');
?>
<div class="page-hd">
  <div><div class="page-title">📦 Produits</div><div class="page-sub"><?=count($produits)?> produit(s) enregistré(s)</div></div>
  <button class="btn-sp" data-bs-toggle="modal" data-bs-target="#modalProd">
    <i class="bi bi-plus-lg"></i> Nouveau produit
  </button>
</div>

<div class="card-n">
  <div class="card-bd p-0">
    <table id="tblProd" class="table table-hover mb-0">
      <thead class="table-light">
        <tr><th>Code</th><th>Nom</th><th>Catégorie</th><th>Unité</th><th>Prix unit.</th><th>Stock actuel</th><th>Seuil alerte</th><th>Statut</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php foreach($produits as $p):
        $st = $p['stock_total']<=0?'bd':($p['stock_total']<=$p['seuil_alerte']?'bw':'bk');
        $sl = $p['stock_total']<=0?'Rupture':($p['stock_total']<=$p['seuil_alerte']?'Faible':'OK');
      ?>
        <tr>
          <td><code><?=e($p['code'])?></code></td>
          <td><strong><?=e($p['nom'])?></strong><?php if($p['description']): ?><br><small style="color:var(--muted)"><?=e(mb_substr($p['description'],0,50))?></small><?php endif; ?></td>
          <td><span class="bi2"><?=e($p['cat_nom'])?></span></td>
          <td><?=e($p['unite'])?></td>
          <td><?=fmt($p['prix_unitaire'],0)?> FCFA</td>
          <td><strong><?=fmt($p['stock_total'],2)?></strong> <?=e($p['unite'])?></td>
          <td><?=fmt($p['seuil_alerte'],2)?> <?=e($p['unite'])?></td>
          <td>
            <span class="<?=$st?>"><?=$sl?></span>
            <?php if(!$p['actif']): ?><span class="bd">Inactif</span><?php endif; ?>
          </td>
          <td>
            <button class="btn btn-sm btn-outline-primary py-0" title="Modifier"
              onclick="editProd(<?=$p['id']?>)"><i class="bi bi-pencil"></i></button>
            <form method="POST" style="display:inline">
              <input type="hidden" name="action" value="toggle_actif">
              <input type="hidden" name="id" value="<?=$p['id']?>">
              <button class="btn btn-sm <?=$p['actif']?'btn-outline-warning':'btn-outline-success'?> py-0" title="<?=$p['actif']?'Désactiver':'Activer'?>">
                <i class="bi <?=$p['actif']?'bi-eye-slash':'bi-eye'?>"></i>
              </button>
            </form>
            <a href="entree.php?produit_id=<?=$p['id']?>" class="btn btn-sm btn-outline-success py-0" title="Entrée"><i class="bi bi-box-arrow-in-down"></i></a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal produit -->
<div class="modal fade" id="modalProd" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="POST">
        <div class="modal-header">
          <h5 class="modal-title" id="modalProdTitle">Nouveau produit</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <input type="hidden" name="action" id="pAction" value="ajouter">
          <input type="hidden" name="id"     id="pId"     value="0">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="fl-label">Code article</label>
              <input type="text" name="code" id="pCode" class="form-control" placeholder="Auto si vide">
            </div>
            <div class="col-md-8">
              <label class="fl-label">Nom du produit *</label>
              <input type="text" name="nom" id="pNom" class="form-control" required placeholder="Ex: Poivre noir moulu">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Catégorie *</label>
              <select name="categorie_id" id="pCat" class="form-select" required>
                <option value="">-- Sélectionner --</option>
                <?php foreach($categories as $c): ?>
                <option value="<?=$c['id']?>"><?=e($c['nom'])?> (<?=e($c['type'])?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="fl-label">Unité</label>
              <select name="unite" id="pUnite" class="form-select">
                <option value="kg">kg</option><option value="g">g</option>
                <option value="L">L</option><option value="ml">ml</option>
                <option value="pce">pce</option><option value="sac">sac</option>
                <option value="carton">carton</option><option value="boîte">boîte</option>
              </select>
            </div>
            <div class="col-md-3">
              <label class="fl-label">Prix unitaire (FCFA)</label>
              <input type="number" name="prix_unitaire" id="pPrix" class="form-control" value="0" min="0" step="0.01">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Seuil d'alerte</label>
              <input type="number" name="seuil_alerte" id="pSeuil" class="form-control" value="0" min="0" step="0.001">
            </div>
            <div class="col-12">
              <label class="fl-label">Description</label>
              <textarea name="description" id="pDesc" class="form-control" rows="2"></textarea>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-sp">Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function(){ $('#tblProd').DataTable({order:[[1,'asc']]}); });
function editProd(id){
  fetch('produits.php?ajax=get&id='+id)
    .then(r=>r.json()).then(p=>{
      document.getElementById('pAction').value='modifier';
      document.getElementById('pId').value=p.id;
      document.getElementById('pCode').value=p.code;
      document.getElementById('pNom').value=p.nom;
      document.getElementById('pCat').value=p.categorie_id;
      document.getElementById('pUnite').value=p.unite;
      document.getElementById('pPrix').value=p.prix_unitaire;
      document.getElementById('pSeuil').value=p.seuil_alerte;
      document.getElementById('pDesc').value=p.description||'';
      document.getElementById('modalProdTitle').textContent='Modifier le produit';
      new bootstrap.Modal(document.getElementById('modalProd')).show();
    });
}
document.getElementById('modalProd').addEventListener('hidden.bs.modal',function(){
  document.getElementById('pAction').value='ajouter';
  document.getElementById('pId').value='0';
  document.getElementById('modalProdTitle').textContent='Nouveau produit';
  document.querySelector('#modalProd form').reset();
});
</script>
<?php pageClose(); ?>
