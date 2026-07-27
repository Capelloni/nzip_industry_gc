<?php
require_once '_init.php';

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM mouvements_stock WHERE id=? AND type='entree'");
$stmt->execute([$id]);
$mouv = $stmt->fetch();

if (!$mouv) { flashErr('Mouvement introuvable.'); header('Location: mouvements.php'); exit; }

if (!peutModifierEntree($mouv, $S_ID, $S_ROLE)) {
    flashErr('Vous ne pouvez plus modifier cette opération (délai de 8h dépassé). Signalez l\'erreur à un administrateur.');
    header('Location: mouvements.php'); exit;
}

// ── Traitement POST ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $produit_id     = (int)$_POST['produit_id'];
    $quantite       = (float)str_replace(',','.',$_POST['quantite']);
    $depot          = trim($_POST['depot'] ?? 'Principal');
    $reference      = trim($_POST['reference'] ?? '');
    $motif          = trim($_POST['motif'] ?? '');
    $date_mouv      = $_POST['date_mouv'] ?? date('Y-m-d');
    $fournisseur_id = (int)($_POST['fournisseur_id'] ?? 0) ?: null;
    $numero_lot     = trim($_POST['numero_lot'] ?? '') ?: null;
    $taux_humidite  = ($_POST['taux_humidite'] ?? '') !== '' ? (float)str_replace(',','.',$_POST['taux_humidite']) : null;
    $taille         = $_POST['taille']   ?: null;
    $couleur        = $_POST['couleur']  ?: null;
    $proprete       = $_POST['proprete'] ?: null;

    if ($produit_id===0 || $quantite<=0) { flashErr('Produit et quantité obligatoires.'); header("Location: modifier_entree.php?id=$id"); exit; }

    $pnom = $pdo->prepare("SELECT nom FROM produits WHERE id=?");
    $pnom->execute([$produit_id]);
    $nomProduit = (string)$pnom->fetchColumn();
    if (stripos($nomProduit, 'poivre') !== false) {
        if ($taille===null || $couleur===null || $proprete===null || $taux_humidite===null) {
            flashErr('Pour le poivre, taille, couleur, propreté et taux d\'humidité sont obligatoires.');
            header("Location: modifier_entree.php?id=$id"); exit;
        }
    }

    try {
        $pdo->beginTransaction();

        // 1. Annuler l'effet de l'ancien mouvement sur le stock
        $pdo->prepare("UPDATE stocks SET quantite = quantite - ? WHERE produit_id=? AND depot=?")
            ->execute([$mouv['quantite'], $mouv['produit_id'], $mouv['depot_dest']]);

        // 2. Appliquer le nouveau mouvement
        $exists = $pdo->prepare("SELECT id FROM stocks WHERE produit_id=? AND depot=?");
        $exists->execute([$produit_id, $depot]);
        if ($exists->fetch()) {
            $pdo->prepare("UPDATE stocks SET quantite=quantite+? WHERE produit_id=? AND depot=?")->execute([$quantite,$produit_id,$depot]);
        } else {
            $pdo->prepare("INSERT INTO stocks (produit_id,quantite,depot) VALUES (?,?,?)")->execute([$produit_id,$quantite,$depot]);
        }

        // 3. Mettre à jour le mouvement lui-même
        $pdo->prepare("
            UPDATE mouvements_stock SET
                produit_id=?, quantite=?, depot_dest=?, fournisseur_id=?, reference=?, numero_lot=?,
                motif=?, taux_humidite=?, taille=?, couleur=?, proprete=?, date_mouv=?,
                modifie_par=?, modifie_le=NOW()
            WHERE id=?
        ")->execute([
            $produit_id,$quantite,$depot,$fournisseur_id,$reference,$numero_lot,
            $motif,$taux_humidite,$taille,$couleur,$proprete,$date_mouv,
            $S_ID,$id
        ]);

        // 4. Si un signalement était en attente sur ce mouvement, le marquer traité
        $pdo->prepare("UPDATE signalements_stock SET statut='traité', traite_par=?, date_traitement=NOW() WHERE mouvement_id=? AND statut='en attente'")
            ->execute([$S_ID, $id]);

        $pdo->commit();
        flashOk('Entrée de stock corrigée avec succès.');
    } catch (Exception $e) {
        $pdo->rollBack();
        flashErr('Erreur : '.$e->getMessage());
    }
    header('Location: mouvements.php'); exit;
}

$produits     = $pdo->query("SELECT id,nom,code,unite FROM produits WHERE actif=1 ORDER BY nom")->fetchAll();
$fournisseurs = $pdo->query("SELECT id,code,nom FROM fournisseurs WHERE actif=1 ORDER BY nom")->fetchAll();

pageOpen('Corriger une entrée', 'Modification d\'une opération de stock', 'mouvements');
?>
<div class="page-hd">
  <div><div class="page-title">✏️ Corriger l'entrée #<?=$mouv['id']?></div><div class="page-sub">Saisie initiale du <?=fdatetime($mouv['created_at'])?></div></div>
  <a href="mouvements.php" class="btn-out"><i class="bi bi-arrow-left"></i> Retour</a>
</div>

<div class="card-n">
  <div class="card-bd">
    <form method="POST" id="formModif">
      <input type="hidden" name="id" value="<?=$mouv['id']?>">
      <div class="row g-3">
        <div class="col-12">
          <label class="fl-label">Produit *</label>
          <select name="produit_id" id="selProd" class="form-select" required onchange="updateBloc(this)">
            <?php foreach($produits as $p): ?>
            <option value="<?=$p['id']?>" data-nom="<?=e(mb_strtolower($p['nom']))?>" data-unite="<?=e($p['unite'])?>" <?=$p['id']==$mouv['produit_id']?'selected':''?>>
              [<?=e($p['code'])?>] <?=e($p['nom'])?>
            </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="fl-label">Fournisseur</label>
          <select name="fournisseur_id" class="form-select">
            <option value="">-- Aucun --</option>
            <?php foreach($fournisseurs as $f): ?>
            <option value="<?=$f['id']?>" <?=$f['id']==$mouv['fournisseur_id']?'selected':''?>>[<?=e($f['code'])?>] <?=e($f['nom'])?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="fl-label">Numéro de lot</label>
          <input type="text" name="numero_lot" class="form-control" value="<?=e($mouv['numero_lot'] ?? '')?>">
        </div>
        <div class="col-md-6">
          <label class="fl-label">Quantité *</label>
          <input type="number" name="quantite" class="form-control" min="0.001" step="0.001" required value="<?=$mouv['quantite']?>">
        </div>
        <div class="col-md-6">
          <label class="fl-label">Date de réception</label>
          <input type="date" name="date_mouv" class="form-control" value="<?=date('Y-m-d',strtotime($mouv['date_mouv']))?>">
        </div>

        <div class="col-12" id="blocQualite" style="display:none">
          <div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:.9rem 1rem">
            <div style="font-size:.75rem;font-weight:600;color:#C2410C;text-transform:uppercase;letter-spacing:.06em;margin-bottom:.7rem">
              <i class="bi bi-clipboard-check me-1"></i>Caractéristiques qualité
            </div>
            <div class="row g-3">
              <div class="col-md-3">
                <label class="fl-label">Taille</label>
                <select name="taille" id="fTaille" class="form-select">
                  <option value="">--</option>
                  <?php foreach(['Gros grains','Petit grains','Mélange'] as $o): ?>
                  <option <?=$mouv['taille']===$o?'selected':''?>><?=$o?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-3">
                <label class="fl-label">Couleur</label>
                <select name="couleur" id="fCouleur" class="form-select">
                  <option value="">--</option>
                  <?php foreach(['Gris','Marron','Beige'] as $o): ?>
                  <option <?=$mouv['couleur']===$o?'selected':''?>><?=$o?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-3">
                <label class="fl-label">Propreté</label>
                <select name="proprete" id="fProprete" class="form-select">
                  <option value="">--</option>
                  <?php foreach(['Propre','Sale'] as $o): ?>
                  <option <?=$mouv['proprete']===$o?'selected':''?>><?=$o?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-md-3">
                <label class="fl-label">Taux d'humidité (%)</label>
                <input type="number" name="taux_humidite" id="fHumidite" class="form-control" min="0" max="100" step="0.01" value="<?=$mouv['taux_humidite']?>">
              </div>
            </div>
          </div>
        </div>

        <div class="col-md-6">
          <label class="fl-label">Dépôt</label>
          <select name="depot" class="form-select">
            <?php foreach(['Principal','Secondaire','Production'] as $d): ?>
            <option value="<?=$d?>" <?=$mouv['depot_dest']===$d?'selected':''?>><?=$d?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-md-6">
          <label class="fl-label">Référence</label>
          <input type="text" name="reference" class="form-control" value="<?=e($mouv['reference'] ?? '')?>">
        </div>
        <div class="col-12">
          <label class="fl-label">Motif / Observation</label>
          <textarea name="motif" class="form-control" rows="2"><?=e($mouv['motif'] ?? '')?></textarea>
        </div>
        <div class="col-12">
          <button type="submit" class="btn-sp"><i class="bi bi-check-lg"></i> Enregistrer la correction</button>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
function updateBloc(sel){
  const opt = sel.options[sel.selectedIndex];
  const estPoivre = (opt.dataset.nom||'').includes('poivre');
  document.getElementById('blocQualite').style.display = estPoivre ? 'block' : 'none';
  ['fTaille','fCouleur','fProprete','fHumidite'].forEach(id => document.getElementById(id).required = estPoivre);
}
document.addEventListener('DOMContentLoaded', ()=> updateBloc(document.getElementById('selProd')));
</script>
<?php pageClose(); ?>