<?php
require_once '_init.php';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $produit_id  = (int)$_POST['produit_id'];
    $quantite    = (float)str_replace(',', '.', $_POST['quantite'] ?? 0);
    $depot_src   = trim($_POST['depot_source']      ?? '');
    $depot_dest  = trim($_POST['depot_destination'] ?? '');
    $reference   = trim($_POST['reference']         ?? '');
    $motif       = trim($_POST['motif']             ?? '');
    $date_mouv   = $_POST['date_mouv']              ?? date('Y-m-d');

    // Validations
    if ($produit_id === 0 || $quantite <= 0) {
        flashErr('Produit et quantité obligatoires.'); header('Location: transfert.php'); exit;
    }
    if (empty($depot_src) || empty($depot_dest)) {
        flashErr('Veuillez sélectionner les deux dépôts.'); header('Location: transfert.php'); exit;
    }
    if ($depot_src === $depot_dest) {
        flashErr('Le dépôt source et destination doivent être différents.'); header('Location: transfert.php'); exit;
    }

    // Vérifier stock suffisant dans la source
    $s = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
    $s->execute([$produit_id, $depot_src]);
    $stk = $s->fetch();

    if (!$stk || (float)$stk['quantite'] < $quantite) {
        $dispo = $stk ? fmt($stk['quantite'], 3) : '0';
        flashErr("Stock insuffisant dans « $depot_src ». Disponible : $dispo");
        header('Location: transfert.php'); exit;
    }

    try {
        $pdo->beginTransaction();

        // 1. Enregistrer le mouvement
        $pdo->prepare("
            INSERT INTO mouvements_stock
                (produit_id, type, quantite, depot_source, depot_dest, reference, motif, user_id, date_mouv)
            VALUES (?, 'transfert', ?, ?, ?, ?, ?, ?, ?)
        ")->execute([$produit_id, $quantite, $depot_src, $depot_dest, $reference, $motif, $S_ID, $date_mouv]);

        // 2. Déduire du stock source
        $pdo->prepare("UPDATE stocks SET quantite = quantite - ? WHERE produit_id=? AND depot=?")
            ->execute([$quantite, $produit_id, $depot_src]);

        // 3. Ajouter au stock destination (créer si inexistant)
        $d = $pdo->prepare("SELECT id FROM stocks WHERE produit_id=? AND depot=?");
        $d->execute([$produit_id, $depot_dest]);
        if ($d->fetch()) {
            $pdo->prepare("UPDATE stocks SET quantite = quantite + ? WHERE produit_id=? AND depot=?")
                ->execute([$quantite, $produit_id, $depot_dest]);
        } else {
            $pdo->prepare("INSERT INTO stocks (produit_id, quantite, depot) VALUES (?, ?, ?)")
                ->execute([$produit_id, $quantite, $depot_dest]);
        }

        $pdo->commit();

        // Récupérer le nom du produit pour le message
        $np = $pdo->prepare("SELECT nom,unite FROM produits WHERE id=?");
        $np->execute([$produit_id]);
        $prod = $np->fetch();

        flashOk("Transfert de " . fmt($quantite,3) . " " . ($prod['unite']??'') . " de « $depot_src » vers « $depot_dest » enregistré.");
    } catch (Exception $e) {
        $pdo->rollBack();
        flashErr('Erreur lors du transfert : ' . $e->getMessage());
    }
    header('Location: transfert.php'); exit;
}

// ── AJAX : stock par dépôt ────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'stock') {
    $pid  = (int)($_GET['produit_id'] ?? 0);
    $dep  = trim($_GET['depot'] ?? '');
    $stmt = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
    $stmt->execute([$pid, $dep]);
    $row  = $stmt->fetch();
    header('Content-Type: application/json');
    echo json_encode(['quantite' => $row ? (float)$row['quantite'] : 0]);
    exit;
}

// ── Données ───────────────────────────────────────────────────
$produits = $pdo->query("
    SELECT p.id, p.code, p.nom, p.unite,
           COALESCE(SUM(s.quantite),0) AS stock_total
    FROM produits p
    LEFT JOIN stocks s ON s.produit_id = p.id
    WHERE p.actif = 1
    GROUP BY p.id
    HAVING stock_total > 0
    ORDER BY p.nom
")->fetchAll();

// Stock par dépôt pour chaque produit (pour affichage JS)
$stocks_par_depot = [];
$rows = $pdo->query("SELECT produit_id, depot, quantite FROM stocks WHERE quantite > 0")->fetchAll();
foreach ($rows as $r) {
    $stocks_par_depot[$r['produit_id']][$r['depot']] = (float)$r['quantite'];
}

// Derniers transferts
$derniers = $pdo->query("
    SELECT ms.*, p.nom AS produit, p.unite
    FROM mouvements_stock ms
    JOIN produits p ON ms.produit_id = p.id
    WHERE ms.type = 'transfert'
    ORDER BY ms.date_mouv DESC
    LIMIT 8
")->fetchAll();

$depots = ['Principal', 'Secondaire', 'Production'];

pageOpen('Transfert de stock', 'Déplacer des articles entre dépôts', 'transfert');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🔄 Transfert de stock</div>
    <div class="page-sub">Déplacer des articles d'un dépôt à un autre</div>
  </div>
  <a href="index.php" class="btn-out"><i class="bi bi-arrow-left"></i> Retour</a>
</div>

<div class="row g-3">

  <!-- Formulaire transfert -->
  <div class="col-lg-7">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-arrow-left-right me-2" style="color:var(--sp)"></i>Formulaire de transfert</span>
      </div>
      <div class="card-bd">
        <form method="POST" id="formTransfert">

          <!-- Produit -->
          <div class="mb-3">
            <label class="fl-label">Produit à transférer *</label>
            <select name="produit_id" id="selProd" class="form-select" required onchange="onProduitChange()">
              <option value="">-- Sélectionner un produit --</option>
              <?php foreach ($produits as $p): ?>
              <option value="<?=$p['id']?>"
                data-unite="<?=e($p['unite'])?>"
                data-stocks="<?=e(json_encode($stocks_par_depot[$p['id']] ?? []))?>">
                [<?=e($p['code'])?>] <?=e($p['nom'])?> — Total : <?=fmt($p['stock_total'],3)?> <?=e($p['unite'])?>
              </option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- Dépôts source / destination -->
          <div class="row g-3 mb-3">
            <div class="col-md-5">
              <label class="fl-label">Dépôt source *</label>
              <select name="depot_source" id="selSrc" class="form-select" required onchange="onSrcChange()">
                <option value="">-- Sélectionner --</option>
                <?php foreach ($depots as $d): ?>
                <option value="<?=$d?>"><?=$d?></option>
                <?php endforeach; ?>
              </select>
              <!-- Stock disponible dans source -->
              <div id="stockSrc" style="margin-top:5px;font-size:.78rem;color:var(--muted);min-height:18px"></div>
            </div>

            <!-- Flèche animée -->
            <div class="col-md-2 d-flex align-items-center justify-content-center">
              <div id="fleche" style="font-size:1.6rem;color:var(--sp);transition:transform .3s">➜</div>
            </div>

            <div class="col-md-5">
              <label class="fl-label">Dépôt destination *</label>
              <select name="depot_destination" id="selDest" class="form-select" required onchange="checkDepots()">
                <option value="">-- Sélectionner --</option>
                <?php foreach ($depots as $d): ?>
                <option value="<?=$d?>"><?=$d?></option>
                <?php endforeach; ?>
              </select>
              <!-- Stock actuel dans destination -->
              <div id="stockDest" style="margin-top:5px;font-size:.78rem;color:var(--muted);min-height:18px"></div>
            </div>
          </div>

          <!-- Alerte dépôts identiques -->
          <div id="alerteDepots" style="display:none" class="flash-err mb-3">
            <i class="bi bi-exclamation-circle-fill"></i>
            Le dépôt source et la destination ne peuvent pas être identiques.
          </div>

          <!-- Quantité + Date -->
          <div class="row g-3 mb-3">
            <div class="col-md-6">
              <label class="fl-label">Quantité à transférer *</label>
              <div class="input-group">
                <input type="number" name="quantite" id="qte"
                  class="form-control" min="0.001" step="0.001"
                  required placeholder="0.000"
                  oninput="verifierQte(this)">
                <span class="input-group-text" id="uniteLabel" style="font-size:.82rem">unité</span>
              </div>
              <div id="alerteQte" style="font-size:.76rem;color:#DC2626;margin-top:3px;display:none">
                Quantité supérieure au stock disponible.
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Date du transfert</label>
              <input type="date" name="date_mouv" class="form-control" value="<?=date('Y-m-d')?>">
            </div>
          </div>

          <!-- Référence + Motif -->
          <div class="row g-3 mb-4">
            <div class="col-md-6">
              <label class="fl-label">Référence</label>
              <input type="text" name="reference" class="form-control" placeholder="Ex: TRF-2025-001">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Motif</label>
              <select name="motif" class="form-select">
                <option>Réorganisation dépôt</option>
                <option>Approvisionnement production</option>
                <option>Retour dépôt principal</option>
                <option>Optimisation espace</option>
                <option>Autre</option>
              </select>
            </div>
          </div>

          <button type="submit" class="btn-sp w-100" id="btnSubmit"
            style="justify-content:center;padding:.75rem;font-size:.95rem">
            <i class="bi bi-arrow-left-right me-2"></i> Effectuer le transfert
          </button>

        </form>
      </div>
    </div>
  </div>

  <!-- Panneau droit -->
  <div class="col-lg-5">

    <!-- Vue stocks par dépôt du produit sélectionné -->
    <div class="card-n mb-3" id="cardStocksDepots" style="display:none">
      <div class="card-hd"><span><i class="bi bi-diagram-3 me-2"></i>Stocks par dépôt — <span id="prodNom">—</span></span></div>
      <div class="card-bd p-0" id="listeStocksDepots"></div>
    </div>

    <!-- Derniers transferts -->
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Derniers transferts</span></div>
      <div class="card-bd p-0">
        <?php if (empty($derniers)): ?>
          <div style="padding:1.2rem;text-align:center;color:var(--muted);font-size:.84rem">
            <i class="bi bi-inbox me-1"></i>Aucun transfert enregistré
          </div>
        <?php else: foreach ($derniers as $d): ?>
          <div style="padding:.6rem 1rem;border-bottom:1px solid #F5F0EB;font-size:.82rem">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <strong><?=e($d['produit'])?></strong>
              <span class="bi2"><?=fmt($d['quantite'],3)?> <?=e($d['unite'])?></span>
            </div>
            <div style="color:var(--muted);font-size:.73rem;margin-top:2px">
              <i class="bi bi-arrow-right me-1" style="color:var(--sp)"></i>
              <?=e($d['depot_source']??'?')?> → <?=e($d['depot_dest']??'?')?>
              &nbsp;·&nbsp; <?=fdatetime($d['date_mouv'])?>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

</div>

<script>
let stockMax = 0;
let stocksData = {};

function onProduitChange() {
  const sel  = document.getElementById('selProd');
  const opt  = sel.options[sel.selectedIndex];
  if (!sel.value) {
    document.getElementById('cardStocksDepots').style.display = 'none';
    document.getElementById('uniteLabel').textContent = 'unité';
    stocksData = {};
    return;
  }
  const unite = opt.dataset.unite || 'unité';
  document.getElementById('uniteLabel').textContent = unite;
  document.getElementById('prodNom').textContent    = opt.text.split(']')[1]?.trim().split('—')[0]?.trim() || opt.text;

  // Parse stocks par dépôt
  try { stocksData = JSON.parse(opt.dataset.stocks || '{}'); } catch(e) { stocksData = {}; }

  // Afficher la vue stocks par dépôt
  const card = document.getElementById('cardStocksDepots');
  const list = document.getElementById('listeStocksDepots');
  const depots = ['Principal','Secondaire','Production'];
  let html = '';
  depots.forEach(dep => {
    const qte = stocksData[dep] || 0;
    const pct = Math.min(100, qte > 0 ? 100 : 0);
    const col = qte > 0 ? '#16A34A' : '#9A7B6A';
    html += `<div style="display:flex;align-items:center;justify-content:space-between;padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
      <div>
        <div style="font-size:.83rem;font-weight:500">${dep}</div>
        <div class="stock-bar" style="width:100px;margin-top:3px">
          <div class="stock-fill" style="width:${qte>0?'60':'0'}%;background:${col}"></div>
        </div>
      </div>
      <span style="font-size:.85rem;font-weight:600;color:${col}">${qte.toFixed(3)} ${unite}</span>
    </div>`;
  });
  list.innerHTML = html;
  card.style.display = 'block';

  onSrcChange();
}

function onSrcChange() {
  const pid   = document.getElementById('selProd').value;
  const dep   = document.getElementById('selSrc').value;
  const unite = document.getElementById('selProd').options[document.getElementById('selProd').selectedIndex]?.dataset?.unite || '';
  const el    = document.getElementById('stockSrc');

  if (!pid || !dep) { el.textContent = ''; stockMax = 0; return; }

  const qte = stocksData[dep] || 0;
  stockMax  = qte;
  el.innerHTML = `Disponible : <strong style="color:${qte>0?'#16A34A':'#DC2626'}">${qte.toFixed(3)} ${unite}</strong>`;

  if (document.getElementById('qte').value) verifierQte(document.getElementById('qte'));
  updateDestStock();
  checkDepots();
}

function updateDestStock() {
  const dep   = document.getElementById('selDest').value;
  const unite = document.getElementById('selProd').options[document.getElementById('selProd').selectedIndex]?.dataset?.unite || '';
  const el    = document.getElementById('stockDest');
  if (!dep) { el.textContent = ''; return; }
  const qte = stocksData[dep] || 0;
  el.innerHTML = `Stock actuel : <strong>${qte.toFixed(3)} ${unite}</strong>`;
}

function checkDepots() {
  const src  = document.getElementById('selSrc').value;
  const dest = document.getElementById('selDest').value;
  const al   = document.getElementById('alerteDepots');
  const btn  = document.getElementById('btnSubmit');
  updateDestStock();
  if (src && dest && src === dest) {
    al.style.display  = 'flex';
    btn.disabled      = true;
    btn.style.opacity = '.6';
    // Animer la flèche en rouge
    document.getElementById('fleche').style.color = '#DC2626';
  } else {
    al.style.display  = 'none';
    btn.disabled      = false;
    btn.style.opacity = '1';
    document.getElementById('fleche').style.color = 'var(--sp)';
  }
}

function verifierQte(input) {
  const qte = parseFloat(input.value) || 0;
  const al  = document.getElementById('alerteQte');
  const btn = document.getElementById('btnSubmit');
  if (qte > stockMax && stockMax > 0) {
    al.style.display  = 'block';
    btn.disabled      = true;
    btn.style.opacity = '.6';
  } else {
    al.style.display  = 'none';
    btn.disabled      = false;
    btn.style.opacity = '1';
  }
}

// Confirmation avant soumission
document.getElementById('formTransfert').addEventListener('submit', async function(e) {
  e.preventDefault();
  const prod = document.getElementById('selProd').options[document.getElementById('selProd').selectedIndex]?.text || '';
  const qte  = document.getElementById('qte').value;
  const src  = document.getElementById('selSrc').value;
  const dest = document.getElementById('selDest').value;
  const res  = await Swal.fire({
    title: 'Confirmer le transfert ?',
    html: `<b>${qte}</b> unité(s) de<br><em>${prod.split(']')[1]?.split('—')[0]?.trim()}</em><br>
           de <b>${src}</b> → <b>${dest}</b>`,
    icon: 'question',
    showCancelButton: true,
    confirmButtonColor: '#C8571B',
    cancelButtonText: 'Annuler',
    confirmButtonText: 'Confirmer'
  });
  if (res.isConfirmed) this.submit();
});
</script>

<?php pageClose(); ?>
