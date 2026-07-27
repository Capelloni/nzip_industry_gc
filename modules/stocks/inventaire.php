<?php
require_once '_init.php';

// ── Traitement validation inventaire ─────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='valider_inventaire') {
    $produit_ids  = $_POST['produit_id']    ?? [];
    $qtés_reel    = $_POST['qte_reelle']    ?? [];
    $depot        = $_POST['depot']         ?? 'Principal';
    $note         = trim($_POST['note']     ?? '');
    $nb_maj       = 0;

    try {
        $pdo->beginTransaction();
        foreach ($produit_ids as $i => $pid) {
            $pid       = (int)$pid;
            $qte_reel  = (float)str_replace(',','.',$qtés_reel[$i] ?? 0);
            if ($qte_reel < 0) continue;

            // Stock système actuel
            $s = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
            $s->execute([$pid, $depot]);
            $row = $s->fetch();
            $qte_sys = $row ? (float)$row['quantite'] : 0;

            $ecart = $qte_reel - $qte_sys;
            if (abs($ecart) < 0.001) continue; // pas de changement

            // Enregistrer ajustement
            $pdo->prepare("INSERT INTO mouvements_stock
                (produit_id,type,quantite,depot_dest,depot_source,motif,user_id,date_mouv)
                VALUES (?,?,?,?,?,?,?,NOW())")
                ->execute([
                    $pid,
                    'ajustement',
                    abs($ecart),
                    $ecart > 0 ? $depot : null,
                    $ecart < 0 ? $depot : null,
                    'Inventaire physique' . ($note ? " — $note" : ''),
                    $S_ID
                ]);

            // MAJ stock
            if ($row) {
                $pdo->prepare("UPDATE stocks SET quantite=? WHERE produit_id=? AND depot=?")
                    ->execute([$qte_reel, $pid, $depot]);
            } else {
                $pdo->prepare("INSERT INTO stocks (produit_id,quantite,depot) VALUES (?,?,?)")
                    ->execute([$pid, $qte_reel, $depot]);
            }
            $nb_maj++;
        }
        $pdo->commit();
        flashOk("Inventaire validé — $nb_maj ajustement(s) enregistré(s).");
    } catch (Exception $e) {
        $pdo->rollBack();
        flashErr('Erreur lors de la validation : '.$e->getMessage());
    }
    header('Location: inventaire.php?depot='.urlencode($depot));
    exit;
}

// ── Paramètres ────────────────────────────────────────────────
$depot     = $_GET['depot'] ?? 'Principal';
$categorie = (int)($_GET['categorie'] ?? 0);

// ── Produits avec stock système ───────────────────────────────
$sql = "
    SELECT p.id, p.code, p.nom, p.unite, p.seuil_alerte, p.prix_unitaire,
           c.nom AS categorie, c.id AS cat_id,
           COALESCE(s.quantite, 0) AS qte_systeme
    FROM produits p
    LEFT JOIN categories c ON p.categorie_id = c.id
    LEFT JOIN stocks s ON s.produit_id = p.id AND s.depot = ?
    WHERE p.actif = 1
";
$params = [$depot];
if ($categorie) { $sql .= " AND p.categorie_id=?"; $params[] = $categorie; }
$sql .= " ORDER BY c.nom, p.nom";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$produits = $stmt->fetchAll();

$categories  = $pdo->query("SELECT id,nom FROM categories ORDER BY nom")->fetchAll();
$total_valeur = array_sum(array_map(fn($p)=>$p['qte_systeme']*$p['prix_unitaire'], $produits));

pageOpen('Inventaire', 'Inventaire physique du stock', 'inventaire');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📋 Inventaire physique</div>
    <div class="page-sub">
      Dépôt : <strong><?=e($depot)?></strong> &nbsp;·&nbsp;
      <?=count($produits)?> produit(s) &nbsp;·&nbsp;
      Valeur système : <strong><?=fmt($total_valeur,0)?> FCFA</strong>
    </div>
  </div>
  <div class="d-flex gap-2">
    <button class="btn-out" onclick="toutCocher()">
      <i class="bi bi-check2-all"></i> Tout confirmer
    </button>
    <button class="btn-sp" onclick="document.getElementById('formInv').submit()">
      <i class="bi bi-check-lg"></i> Valider l'inventaire
    </button>
  </div>
</div>

<!-- Filtres dépôt + catégorie -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-4">
        <label class="fl-label">Dépôt</label>
        <select name="depot" class="form-select" onchange="this.form.submit()">
          <?php foreach(['Principal','Secondaire','Production'] as $d): ?>
          <option value="<?=$d?>" <?=$depot===$d?'selected':''?>><?=$d?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="fl-label">Catégorie</label>
        <select name="categorie" class="form-select" onchange="this.form.submit()">
          <option value="0">Toutes les catégories</option>
          <?php foreach($categories as $c): ?>
          <option value="<?=$c['id']?>" <?=$categorie===$c['id']?'selected':''?>><?=e($c['nom'])?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4 d-flex align-items-end">
        <span style="font-size:.8rem;color:var(--muted);padding:.4rem 0">
          <i class="bi bi-info-circle me-1"></i>
          Saisir les quantités physiques comptées. Les écarts seront enregistrés automatiquement.
        </span>
      </div>
    </form>
  </div>
</div>

<!-- Résumé écarts en temps réel -->
<div class="row g-3 mb-3" id="recapRow">
  <div class="col-md-3">
    <div class="kpi">
      <i class="bi bi-clipboard-check" style="color:var(--sp)"></i>
      <div class="kpi-val" id="recapTotal"><?=count($produits)?></div>
      <div class="kpi-lbl">Produits à inventorier</div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-up-circle" style="color:#16A34A"></i>
      <div class="kpi-val" id="recapPlus" style="color:#16A34A">0</div>
      <div class="kpi-lbl">Excédents détectés</div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-down-circle" style="color:#DC2626"></i>
      <div class="kpi-val" id="recapMoins" style="color:#DC2626">0</div>
      <div class="kpi-lbl">Manquants détectés</div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="kpi">
      <i class="bi bi-check-circle" style="color:#0284C7"></i>
      <div class="kpi-val" id="recapOk" style="color:#0284C7">0</div>
      <div class="kpi-lbl">Conformes</div>
    </div>
  </div>
</div>

<!-- Formulaire inventaire -->
<form method="POST" id="formInv">
  <input type="hidden" name="action" value="valider_inventaire">
  <input type="hidden" name="depot"  value="<?=e($depot)?>">

  <div class="card-n">
    <div class="card-hd">
      <span><i class="bi bi-table me-2"></i>Fiche de comptage — Dépôt <?=e($depot)?></span>
      <div class="d-flex align-items-center gap-2">
        <label class="fl-label mb-0">Note globale :</label>
        <input type="text" name="note" class="form-control form-control-sm" style="width:200px" placeholder="Ex: Inventaire mensuel juin 2025">
      </div>
    </div>
    <div class="card-bd p-0">
      <div class="table-responsive">
        <table class="table table-hover mb-0" id="tblInv">
          <thead class="table-light">
            <tr>
              <th>#</th>
              <th>Code</th>
              <th>Produit</th>
              <th>Catégorie</th>
              <th>Stock système</th>
              <th>Qté réelle comptée *</th>
              <th>Écart</th>
              <th>Valeur écart</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach($produits as $i => $p): ?>
            <tr id="row_<?=$p['id']?>">
              <td><?=$i+1?></td>
              <td><code style="font-size:.75rem"><?=e($p['code'])?></code></td>
              <td>
                <strong><?=e($p['nom'])?></strong>
                <input type="hidden" name="produit_id[]" value="<?=$p['id']?>">
              </td>
              <td><span class="bi2" style="font-size:.72rem"><?=e($p['categorie'])?></span></td>
              <td>
                <span class="qte-sys" style="font-weight:600"><?=fmt($p['qte_systeme'],3)?></span>
                <span style="font-size:.72rem;color:var(--muted)"> <?=e($p['unite'])?></span>
              </td>
              <td>
                <div class="input-group input-group-sm" style="width:160px">
                  <input type="number"
                    name="qte_reelle[]"
                    class="form-control qte-reel"
                    data-sys="<?=$p['qte_systeme']?>"
                    data-id="<?=$p['id']?>"
                    data-prix="<?=$p['prix_unitaire']?>"
                    data-unite="<?=e($p['unite'])?>"
                    min="0" step="0.001"
                    placeholder="<?=fmt($p['qte_systeme'],3)?>"
                    oninput="calcEcart(this)">
                  <span class="input-group-text" style="font-size:.75rem"><?=e($p['unite'])?></span>
                </div>
              </td>
              <td id="ecart_<?=$p['id']?>" style="font-weight:600;font-size:.85rem">—</td>
              <td id="val_<?=$p['id']?>" style="font-size:.82rem;color:var(--muted)">—</td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <div class="d-flex justify-content-end gap-2 mt-3">
    <a href="index.php" class="btn-out">Annuler</a>
    <button type="submit" class="btn-sp" style="padding:.6rem 1.5rem">
      <i class="bi bi-check-lg me-1"></i> Valider et enregistrer les écarts
    </button>
  </div>
</form>

<script>
function calcEcart(input) {
  const id    = input.dataset.id;
  const sys   = parseFloat(input.dataset.sys)  || 0;
  const prix  = parseFloat(input.dataset.prix) || 0;
  const unite = input.dataset.unite;
  const reel  = parseFloat(input.value) || null;

  const ecartEl = document.getElementById('ecart_' + id);
  const valEl   = document.getElementById('val_'   + id);
  const row     = document.getElementById('row_'   + id);

  if (reel === null || input.value === '') {
    ecartEl.textContent = '—';
    valEl.textContent   = '—';
    row.style.background = '';
    updateRecap();
    return;
  }

  const ecart    = reel - sys;
  const valEcart = Math.abs(ecart) * prix;

  if (Math.abs(ecart) < 0.001) {
    ecartEl.innerHTML     = '<span class="bk">✓ Conforme</span>';
    valEl.textContent     = '0 FCFA';
    row.style.background  = 'rgba(22,163,74,.04)';
  } else if (ecart > 0) {
    ecartEl.innerHTML     = '<span style="color:#16A34A;font-weight:700">+' + ecart.toFixed(3) + ' ' + unite + '</span>';
    valEl.innerHTML       = '<span style="color:#16A34A">+' + Math.round(valEcart).toLocaleString('fr-FR') + ' FCFA</span>';
    row.style.background  = 'rgba(22,163,74,.06)';
  } else {
    ecartEl.innerHTML     = '<span style="color:#DC2626;font-weight:700">' + ecart.toFixed(3) + ' ' + unite + '</span>';
    valEl.innerHTML       = '<span style="color:#DC2626">-' + Math.round(valEcart).toLocaleString('fr-FR') + ' FCFA</span>';
    row.style.background  = 'rgba(220,38,38,.06)';
  }
  updateRecap();
}

function updateRecap() {
  let plus=0, moins=0, ok=0;
  document.querySelectorAll('.qte-reel').forEach(inp => {
    if (inp.value === '') return;
    const sys  = parseFloat(inp.dataset.sys) || 0;
    const reel = parseFloat(inp.value) || 0;
    const e    = reel - sys;
    if (Math.abs(e) < 0.001) ok++;
    else if (e > 0) plus++;
    else moins++;
  });
  document.getElementById('recapPlus').textContent  = plus;
  document.getElementById('recapMoins').textContent = moins;
  document.getElementById('recapOk').textContent    = ok;
}

function toutCocher() {
  document.querySelectorAll('.qte-reel').forEach(inp => {
    inp.value = inp.dataset.sys;
    calcEcart(inp);
  });
}

// Confirmation avant validation
document.getElementById('formInv').addEventListener('submit', async function(e) {
  e.preventDefault();
  let ecarts = 0;
  document.querySelectorAll('.qte-reel').forEach(inp => {
    if (inp.value !== '') {
      const diff = Math.abs(parseFloat(inp.value) - parseFloat(inp.dataset.sys));
      if (diff >= 0.001) ecarts++;
    }
  });
  const msg = ecarts > 0
    ? `Vous avez ${ecarts} écart(s) à enregistrer. Confirmer la validation ?`
    : 'Aucun écart détecté. Valider quand même ?';
  const ok = await Swal.fire({
    title: 'Valider l\'inventaire ?',
    text: msg,
    icon: 'question',
    showCancelButton: true,
    confirmButtonColor: '#C8571B',
    cancelButtonText: 'Annuler',
    confirmButtonText: 'Oui, valider'
  });
  if (ok.isConfirmed) this.submit();
});
</script>

<?php pageClose(); ?>
