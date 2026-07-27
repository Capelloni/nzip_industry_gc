<?php
require_once '_init.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $produit_id     = (int)$_POST['produit_id'];
  $quantite       = (float)$_POST['quantite'];
  $depot          = trim($_POST['depot']     ?? 'Principal');
  $reference      = trim($_POST['reference'] ?? '');
  $motif          = trim($_POST['motif']     ?? '');
  $date_mouv      = $_POST['date_mouv']      ?? date('Y-m-d');
  $fournisseur_id = (int)($_POST['fournisseur_id'] ?? 0) ?: null;
  $numero_lot     = trim($_POST['numero_lot'] ?? '') ?: null;
  $taux_humidite  = ($_POST['taux_humidite'] ?? '') !== '' ? (float)str_replace(',', '.', $_POST['taux_humidite']) : null;
  $taille         = $_POST['taille']   ?: null;
  $couleur        = $_POST['couleur']  ?: null;
  $proprete       = $_POST['proprete'] ?: null;

  if ($produit_id === 0 || $quantite <= 0) {
    flashErr('Produit et quantité obligatoires.');
    header('Location: entree.php');
    exit;
  }

  // ── Vérification serveur : champs qualité obligatoires si "poivre" ──
  $pnom = $pdo->prepare("SELECT nom FROM produits WHERE id=?");
  $pnom->execute([$produit_id]);
  $nomProduit = (string)$pnom->fetchColumn();

  if (stripos($nomProduit, 'poivre') !== false) {
    if ($taille === null || $couleur === null || $proprete === null || $taux_humidite === null) {
      flashErr('Pour le poivre, la taille, la couleur, la propreté et le taux d\'humidité sont obligatoires.');
      header('Location: entree.php');
      exit;
    }
  }

  try {
    $pdo->beginTransaction();
    // Mouvement
    $pdo->prepare("
            INSERT INTO mouvements_stock
                (produit_id,type,quantite,depot_dest,fournisseur_id,reference,numero_lot,motif,taux_humidite,taille,couleur,proprete,user_id,date_mouv)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ")->execute([
      $produit_id,
      'entree',
      $quantite,
      $depot,
      $fournisseur_id,
      $reference,
      $numero_lot,
      $motif,
      $taux_humidite,
      $taille,
      $couleur,
      $proprete,
      $S_ID,
      $date_mouv
    ]);
    // MAJ stock
    $exists = $pdo->prepare("SELECT id FROM stocks WHERE produit_id=? AND depot=?");
    $exists->execute([$produit_id, $depot]);
    if ($exists->fetch()) {
      $pdo->prepare("UPDATE stocks SET quantite=quantite+? WHERE produit_id=? AND depot=?")->execute([$quantite, $produit_id, $depot]);
    } else {
      $pdo->prepare("INSERT INTO stocks (produit_id,quantite,depot) VALUES (?,?,?)")->execute([$produit_id, $quantite, $depot]);
    }
    $pdo->commit();
    flashOk("Entrée de " . fmt($quantite, 2) . " enregistrée avec succès.");
  } catch (Exception $e) {
    $pdo->rollBack();
    flashErr('Erreur : ' . $e->getMessage());
  }
  header('Location: entree.php');
  exit;
}

$produit_id_pre = (int)($_GET['produit_id'] ?? 0);
$produits = $pdo->query("SELECT p.id,p.nom,p.code,p.unite,COALESCE(SUM(s.quantite),0) AS stock FROM produits p LEFT JOIN stocks s ON s.produit_id=p.id WHERE p.actif=1 GROUP BY p.id ORDER BY p.nom")->fetchAll();
$fournisseurs = $pdo->query("SELECT id, code, nom FROM fournisseurs WHERE actif=1 ORDER BY nom")->fetchAll();
$derniers = $pdo->query("
    SELECT ms.*, p.nom AS produit, p.unite, f.nom AS fournisseur
    FROM mouvements_stock ms
    JOIN produits p ON ms.produit_id=p.id
    LEFT JOIN fournisseurs f ON ms.fournisseur_id = f.id
    WHERE ms.type='entree' ORDER BY ms.date_mouv DESC LIMIT 10
")->fetchAll();

pageOpen('Entrée de stock', 'Enregistrer une réception', 'entree');
?>
<div class="page-hd">
  <div>
    <div class="page-title">📥 Entrée de stock</div>
    <div class="page-sub">Enregistrer une réception de marchandises</div>
  </div>
  <a href="index.php" class="btn-out"><i class="bi bi-arrow-left"></i> Retour</a>
</div>

<div class="row g-3">
  <div class="col-lg-7">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-box-arrow-in-down me-2 text-success"></i>Formulaire de réception</span></div>
      <div class="card-bd">
        <form method="POST" id="formEntree">
          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Produit *</label>
              <select name="produit_id" id="selProd" class="form-select" required onchange="updateStock(this)">
                <option value="">-- Sélectionner un produit --</option>
                <?php foreach ($produits as $p): ?>
                  <option value="<?= $p['id'] ?>" data-stock="<?= fmt($p['stock'], 2) ?>" data-unite="<?= e($p['unite']) ?>" data-nom="<?= e(mb_strtolower($p['nom'])) ?>"
                    <?= $p['id'] === $produit_id_pre ? 'selected' : '' ?>>
                    [<?= e($p['code']) ?>] <?= e($p['nom']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <div id="stockInfo" style="font-size:.78rem;color:var(--muted);margin-top:4px"></div>
            </div>

            <div class="col-md-6">
              <label class="fl-label">Fournisseur</label>
              <select name="fournisseur_id" class="form-select">
                <option value="">-- Aucun / non précisé --</option>
                <?php foreach ($fournisseurs as $f): ?>
                  <option value="<?= $f['id'] ?>">[<?= e($f['code']) ?>] <?= e($f['nom']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Numéro de lot</label>
              <input type="text" name="numero_lot" class="form-control" placeholder="Ex: LOT-2026-0012">
            </div>

            <div class="col-md-6">
              <label class="fl-label">Quantité reçue *</label>
              <div class="input-group">
                <input type="number" name="quantite" id="qte" class="form-control" min="0.001" step="0.001" required placeholder="0.000">
                <span class="input-group-text" id="uniteLabel" style="font-size:.82rem">unité</span>
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date de réception</label>
              <input type="date" name="date_mouv" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>

            <!-- ══ BLOC QUALITÉ — visible/obligatoire si produit = poivre ══ -->
            <div class="col-12" id="blocQualite" style="display:none">
              <div style="background:#FFF7ED;border:1px solid #FED7AA;border-radius:10px;padding:.9rem 1rem;margin-top:.3rem">
                <div style="font-size:.75rem;font-weight:600;color:#C2410C;text-transform:uppercase;letter-spacing:.06em;margin-bottom:.7rem">
                  <i class="bi bi-clipboard-check me-1"></i>Caractéristiques qualité (obligatoire pour le poivre)
                </div>
                <div class="row g-3">
                  <div class="col-md-3">
                    <label class="fl-label">Taille</label>
                    <select name="taille" id="fTaille" class="form-select">
                      <option value="">-- Sélectionner --</option>
                      <option>Gros grains</option>
                      <option>Petit grains</option>
                      <option>Mélange</option>
                    </select>
                  </div>
                  <div class="col-md-3">
                    <label class="fl-label">Couleur</label>
                    <select name="couleur" id="fCouleur" class="form-select">
                      <option value="">-- Sélectionner --</option>
                      <option>Gris</option>
                      <option>Marron</option>
                      <option>Beige</option>
                    </select>
                  </div>
                  <div class="col-md-3">
                    <label class="fl-label">Propreté</label>
                    <select name="proprete" id="fProprete" class="form-select">
                      <option value="">-- Sélectionner --</option>
                      <option>Propre</option>
                      <option>Sale</option>
                    </select>
                  </div>
                  <div class="col-md-3">
                    <label class="fl-label">Taux d'humidité (%)</label>
                    <input type="number" name="taux_humidite" id="fHumidite" class="form-control" min="0" max="100" step="0.01" placeholder="Ex: 12.5">
                  </div>
                </div>
              </div>
            </div>

            <div class="col-md-6">
              <label class="fl-label">Dépôt de destination</label>
              <select name="depot" class="form-select">
                <option value="Principal">Dépôt Principal</option>
                <option value="Secondaire">Dépôt Secondaire</option>
                <option value="Production">Zone Production</option>
              </select>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Référence (bon commande…)</label>
              <input type="text" name="reference" class="form-control" placeholder="Ex: BC-2025-001">
            </div>
            <div class="col-12">
              <label class="fl-label">Motif / Observation</label>
              <textarea name="motif" class="form-control" rows="2" placeholder="Ex: Achat fournisseur, retour production…"></textarea>
            </div>
            <div class="col-12">
              <button type="submit" class="btn-sp w-100" style="justify-content:center;padding:.7rem">
                <i class="bi bi-check-lg"></i> Enregistrer l'entrée
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Dernières entrées</span></div>
      <div class="card-bd p-0">
        <?php if (empty($derniers)): ?>
          <div style="padding:1rem;text-align:center;color:var(--muted);font-size:.84rem">Aucune entrée enregistrée</div>
          <?php else: foreach ($derniers as $d): ?>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:.55rem 1rem;border-bottom:1px solid #F5F0EB;font-size:.82rem">
              <div>
                <div style="font-weight:500"><?= e($d['produit']) ?></div>
                <div style="color:var(--muted);font-size:.73rem">
                  <?= fdatetime($d['date_mouv']) ?> · <?= e($d['depot_dest']) ?>
                  <?php if ($d['fournisseur']): ?> · <?= e($d['fournisseur']) ?><?php endif; ?>
                    <?php if (!empty($d['numero_lot'])): ?> · Lot <?= e($d['numero_lot']) ?><?php endif; ?>
                </div>
              </div>
              <span class="bk">+<?= fmt($d['quantite'], 2) ?> <?= e($d['unite']) ?></span>
            </div>
        <?php endforeach;
        endif; ?>
      </div>
    </div>
  </div>
</div>

<script>
  function updateStock(sel) {
    const opt = sel.options[sel.selectedIndex];
    const stock = opt.dataset.stock || '0';
    const unite = opt.dataset.unite || 'unité';
    const nom = opt.dataset.nom || '';
    document.getElementById('stockInfo').textContent = stock ? 'Stock actuel : ' + stock + ' ' + unite : '';
    document.getElementById('uniteLabel').textContent = unite;

    const estPoivre = nom.includes('poivre');
    const bloc = document.getElementById('blocQualite');
    const champs = ['fTaille', 'fCouleur', 'fProprete', 'fHumidite'];

    bloc.style.display = estPoivre ? 'block' : 'none';
    champs.forEach(id => {
      document.getElementById(id).required = estPoivre;
      if (!estPoivre) document.getElementById(id).value = '';
    });
  }

  // Pré-remplir si produit_id en GET
  document.addEventListener('DOMContentLoaded', () => {
    const s = document.getElementById('selProd');
    if (s.value) updateStock(s);
  });
</script>
<?php pageClose(); ?>