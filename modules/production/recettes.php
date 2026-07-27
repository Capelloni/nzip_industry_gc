<?php
require_once '_init.php';

// ── AJAX get recette ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT r.*, p.nom AS produit_nom, p.unite FROM recettes r JOIN produits p ON r.produit_fini_id=p.id WHERE r.id=?");
    $stmt->execute([$id]);
    $recette = $stmt->fetch();
    if (!$recette) jsonErr('Recette introuvable.', 404);

    $ing = $pdo->prepare("SELECT ri.*, p.nom AS produit_nom, p.unite FROM recette_ingredients ri JOIN produits p ON ri.produit_id=p.id WHERE ri.recette_id=? ORDER BY p.nom");
    $ing->execute([$id]);
    $recette['ingredients'] = $ing->fetchAll();
    jsonOk('OK', ['recette' => $recette]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Ajouter / Modifier recette ────────────────────────────
    if (in_array($action, ['ajouter', 'modifier'])) {
        $id             = (int)($_POST['id'] ?? 0);
        $nom            = trim($_POST['nom']            ?? '');
        $produit_fini   = (int)($_POST['produit_fini_id'] ?? 0);
        $qte_produite   = (float)str_replace(',', '.', $_POST['qte_produite'] ?? 0);
        $unite          = trim($_POST['unite']          ?? 'kg');
        $instructions   = trim($_POST['instructions']   ?? '');

        // Ingrédients
        $ing_ids   = $_POST['ing_produit_id'] ?? [];
        $ing_qtes  = $_POST['ing_quantite']   ?? [];
        $ing_unites= $_POST['ing_unite']      ?? [];

        if (empty($nom) || $produit_fini === 0 || $qte_produite <= 0) {
            flashErr('Nom, produit fini et quantité produite sont obligatoires.');
            header('Location: recettes.php'); exit;
        }
        if (empty($ing_ids)) {
            flashErr('Ajoutez au moins un ingrédient à la recette.');
            header('Location: recettes.php'); exit;
        }

        try {
            $pdo->beginTransaction();

            if ($action === 'ajouter') {
                $pdo->prepare("INSERT INTO recettes (nom, produit_fini_id, qte_produite, unite, instructions) VALUES (?,?,?,?,?)")
                    ->execute([$nom, $produit_fini, $qte_produite, $unite, $instructions]);
                $id = (int)$pdo->lastInsertId();
                $msg = "Recette « $nom » créée avec succès.";
            } else {
                $pdo->prepare("UPDATE recettes SET nom=?, produit_fini_id=?, qte_produite=?, unite=?, instructions=? WHERE id=?")
                    ->execute([$nom, $produit_fini, $qte_produite, $unite, $instructions, $id]);
                // Supprimer anciens ingrédients
                $pdo->prepare("DELETE FROM recette_ingredients WHERE recette_id=?")->execute([$id]);
                $msg = "Recette mise à jour.";
            }

            // Insérer ingrédients
            $stmtIng = $pdo->prepare("INSERT INTO recette_ingredients (recette_id, produit_id, quantite, unite) VALUES (?,?,?,?)");
            foreach ($ing_ids as $i => $pid) {
                $pid  = (int)$pid;
                $qte  = (float)str_replace(',', '.', $ing_qtes[$i]  ?? 0);
                $unit = trim($ing_unites[$i] ?? 'kg');
                if ($pid > 0 && $qte > 0) {
                    $stmtIng->execute([$id, $pid, $qte, $unit]);
                }
            }

            $pdo->commit();
            flashOk($msg);
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: recettes.php'); exit;
    }

    // ── Toggle actif ──────────────────────────────────────────
    if ($action === 'toggle_actif') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE recettes SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut de la recette modifié.');
        header('Location: recettes.php'); exit;
    }

    // ── Supprimer ─────────────────────────────────────────────
    if ($action === 'supprimer') {
        $id = (int)($_POST['id'] ?? 0);
        $nb = (int)$pdo->prepare("SELECT COUNT(*) FROM productions WHERE recette_id=?")
            ->execute([$id]) ? $pdo->query("SELECT COUNT(*) FROM productions WHERE recette_id=$id")->fetchColumn() : 0;

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM productions WHERE recette_id=?");
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) {
            flashErr('Impossible : cette recette est utilisée dans des ordres de fabrication.');
        } else {
            $pdo->prepare("DELETE FROM recette_ingredients WHERE recette_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM recettes WHERE id=?")->execute([$id]);
            flashOk('Recette supprimée.');
        }
        header('Location: recettes.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$recettes = $pdo->query("
    SELECT r.*, p.nom AS produit_fini, p.unite,
           COUNT(DISTINCT ri.id)  AS nb_ingredients,
           COUNT(DISTINCT pr.id)  AS nb_productions
    FROM recettes r
    JOIN produits p ON r.produit_fini_id = p.id
    LEFT JOIN recette_ingredients ri ON ri.recette_id = r.id
    LEFT JOIN productions pr ON pr.recette_id = r.id
    GROUP BY r.id
    ORDER BY r.nom
")->fetchAll();

// Produits finis disponibles (catégorie produit_fini)
$produits_finis = $pdo->query("
    SELECT p.id, p.nom, p.unite
    FROM produits p
    JOIN categories c ON p.categorie_id = c.id
    WHERE p.actif = 1
    ORDER BY p.nom
")->fetchAll();

// Matières premières (pour ingrédients)
$matieres = $pdo->query("
    SELECT p.id, p.nom, p.unite, p.code,
           COALESCE(SUM(s.quantite),0) AS stock
    FROM produits p
    LEFT JOIN stocks s ON s.produit_id = p.id
    WHERE p.actif = 1
    GROUP BY p.id
    ORDER BY p.nom
")->fetchAll();

pageOpen('Recettes de fabrication', 'Gérer les formules de production', 'recettes');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📋 Recettes</div>
    <div class="page-sub"><?= count($recettes) ?> recette(s) enregistrée(s)</div>
  </div>
  <button class="btn-prod" onclick="ouvrirModalRecette()">
    <i class="bi bi-plus-lg"></i> Nouvelle recette
  </button>
</div>

<!-- Liste recettes -->
<div class="row g-3" id="listeRecettes">
<?php if (empty($recettes)): ?>
  <div class="col-12">
    <div style="text-align:center;padding:3rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
      <div style="font-size:2.5rem;margin-bottom:.8rem">📋</div>
      <div style="font-weight:600;color:var(--earth)">Aucune recette enregistrée</div>
      <div style="color:var(--muted);font-size:.84rem;margin:.4rem 0 1rem">Créez votre première recette de fabrication</div>
      <button class="btn-prod" onclick="ouvrirModalRecette()"><i class="bi bi-plus-lg"></i> Créer une recette</button>
    </div>
  </div>
<?php else: foreach ($recettes as $r): ?>
  <div class="col-md-6 col-xl-4">
    <div class="card-n h-100" style="<?= !$r['actif'] ? 'opacity:.65' : '' ?>">

      <!-- En-tête carte -->
      <div style="background:<?= $r['actif'] ? 'linear-gradient(135deg,var(--prod-light),#F5F0EB)' : '#F9F9F9' ?>;padding:.9rem 1rem;border-bottom:1px solid var(--border)">
        <div style="display:flex;justify-content:space-between;align-items:flex-start">
          <div style="flex:1;min-width:0">
            <div style="font-weight:600;font-size:.92rem;color:var(--earth);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
              <?= e($r['nom']) ?>
            </div>
            <div style="font-size:.74rem;color:var(--muted);margin-top:2px">
              <span class="bpr"><?= e($r['produit_fini']) ?></span>
            </div>
          </div>
          <div style="display:flex;gap:5px;margin-left:8px">
            <?= $r['actif'] ? '<span class="bk">Active</span>' : '<span class="bd">Inactive</span>' ?>
          </div>
        </div>
      </div>

      <!-- Corps carte -->
      <div class="card-bd">
        <!-- Rendement -->
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.8rem">
          <div style="font-size:.78rem;color:var(--muted)">Quantité produite</div>
          <div style="font-size:1rem;font-weight:700;color:var(--prod)">
            <?= fmt($r['qte_produite'], 2) ?> <?= e($r['unite']) ?>
          </div>
        </div>

        <!-- Stats -->
        <div style="display:flex;gap:.5rem;margin-bottom:.9rem">
          <div style="flex:1;background:#F5F0EB;border-radius:8px;padding:.5rem;text-align:center">
            <div style="font-size:1rem;font-weight:700;color:var(--earth)"><?= $r['nb_ingredients'] ?></div>
            <div style="font-size:.68rem;color:var(--muted);text-transform:uppercase">Ingrédients</div>
          </div>
          <div style="flex:1;background:#F5F0EB;border-radius:8px;padding:.5rem;text-align:center">
            <div style="font-size:1rem;font-weight:700;color:var(--earth)"><?= $r['nb_productions'] ?></div>
            <div style="font-size:.68rem;color:var(--muted);text-transform:uppercase">Productions</div>
          </div>
        </div>

        <!-- Instructions (extrait) -->
        <?php if (!empty($r['instructions'])): ?>
        <div style="font-size:.76rem;color:var(--muted);background:#FAFAF9;border-radius:6px;padding:.5rem .7rem;margin-bottom:.9rem;border-left:3px solid var(--prod)">
          <?= e(mb_substr($r['instructions'], 0, 80)) ?><?= mb_strlen($r['instructions']) > 80 ? '…' : '' ?>
        </div>
        <?php endif; ?>

        <!-- Actions -->
        <div style="display:flex;gap:.4rem;flex-wrap:wrap">
          <button class="btn-prod" style="font-size:.76rem;padding:.3rem .7rem"
            onclick="chargerRecette(<?= $r['id'] ?>)">
            <i class="bi bi-pencil"></i> Modifier
          </button>
          <a href="ordres.php?recette_id=<?= $r['id'] ?>" class="btn-sp" style="font-size:.76rem;padding:.3rem .7rem">
            <i class="bi bi-play-circle"></i> Lancer
          </a>
          <button class="btn-out" style="font-size:.76rem;padding:.3rem .7rem"
            onclick="voirIngredients(<?= $r['id'] ?>)">
            <i class="bi bi-list-ul"></i> Ingrédients
          </button>
          <form method="POST" style="display:inline">
            <input type="hidden" name="action" value="toggle_actif">
            <input type="hidden" name="id" value="<?= $r['id'] ?>">
            <button class="btn-out" style="font-size:.76rem;padding:.3rem .6rem" title="<?= $r['actif'] ? 'Désactiver' : 'Activer' ?>">
              <i class="bi <?= $r['actif'] ? 'bi-eye-slash' : 'bi-eye' ?>"></i>
            </button>
          </form>
          <form method="POST" style="display:inline"
            onsubmit="return confirm('Supprimer la recette « <?= e($r['nom']) ?> » ?')">
            <input type="hidden" name="action" value="supprimer">
            <input type="hidden" name="id" value="<?= $r['id'] ?>">
            <button class="btn-out" style="font-size:.76rem;padding:.3rem .6rem;border-color:#fca5a5;color:#DC2626" title="Supprimer">
              <i class="bi bi-trash"></i>
            </button>
          </form>
        </div>
      </div>
    </div>
  </div>
<?php endforeach; endif; ?>
</div>

<!-- ══════════════════ MODAL RECETTE ══════════════════ -->
<div class="modal fade" id="modalRecette" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-xl">
    <div class="modal-content">
      <form method="POST" id="formRecette">
        <input type="hidden" name="action" id="rAction" value="ajouter">
        <input type="hidden" name="id"     id="rId"     value="0">

        <div class="modal-header" style="background:var(--prod-light)">
          <h5 class="modal-title" id="modalRecetteTitre">
            <i class="bi bi-journal-plus me-2" style="color:var(--prod)"></i>Nouvelle recette
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>

        <div class="modal-body">
          <div class="row g-3">

            <!-- Infos générales -->
            <div class="col-12">
              <div style="font-size:.75rem;font-weight:600;color:var(--prod);text-transform:uppercase;letter-spacing:.07em;margin-bottom:.6rem;border-bottom:1px solid var(--prod-light);padding-bottom:.3rem">
                📋 Informations générales
              </div>
            </div>

            <div class="col-md-6">
              <label class="fl-label">Nom de la recette *</label>
              <input type="text" name="nom" id="rNom" class="form-control"
                     required placeholder="Ex: Poivre blanc moulu standard">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Produit fini obtenu *</label>
              <select name="produit_fini_id" id="rProduitFini" class="form-select" required>
                <option value="">-- Sélectionner --</option>
                <?php foreach ($produits_finis as $p): ?>
                <option value="<?= $p['id'] ?>" data-unite="<?= e($p['unite']) ?>">
                  <?= e($p['nom']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label class="fl-label">Quantité produite par batch *</label>
              <input type="number" name="qte_produite" id="rQte" class="form-control"
                     min="0.001" step="0.001" required placeholder="Ex: 50">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Unité</label>
              <select name="unite" id="rUnite" class="form-select">
                <option value="kg">kg</option>
                <option value="g">g</option>
                <option value="L">L</option>
                <option value="pce">pce</option>
                <option value="sac">sac</option>
                <option value="carton">carton</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="fl-label">Instructions / Procédé</label>
              <textarea name="instructions" id="rInstructions" class="form-control"
                        rows="3" placeholder="Étapes de fabrication…"></textarea>
            </div>

            <!-- Ingrédients -->
            <div class="col-12 mt-2">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.6rem;border-bottom:1px solid var(--prod-light);padding-bottom:.3rem">
                <span style="font-size:.75rem;font-weight:600;color:var(--prod);text-transform:uppercase;letter-spacing:.07em">
                  🧪 Ingrédients
                </span>
                <button type="button" class="btn-prod" style="font-size:.75rem;padding:.25rem .7rem"
                        onclick="ajouterIngredient()">
                  <i class="bi bi-plus-lg"></i> Ajouter ingrédient
                </button>
              </div>

              <div id="listeIngredients">
                <!-- Ingrédients ajoutés dynamiquement -->
              </div>

              <div id="msgAucunIng" style="text-align:center;padding:1rem;color:var(--muted);font-size:.83rem;border:2px dashed var(--border);border-radius:8px">
                <i class="bi bi-flask me-1"></i>Aucun ingrédient ajouté. Cliquez sur "+ Ajouter ingrédient"
              </div>
            </div>

          </div>
        </div>

        <div class="modal-footer">
          <div style="font-size:.76rem;color:var(--muted)" id="recapIngredients"></div>
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-prod">
            <i class="bi bi-check-lg me-1"></i> Enregistrer la recette
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══════════════════ MODAL INGRÉDIENTS (lecture) ══════════════════ -->
<div class="modal fade" id="modalIngredients" tabindex="-1">
  <div class="modal-dialog modal-md">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--prod-light)">
        <h5 class="modal-title" id="modalIngTitre">Ingrédients</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0" id="modalIngBody">
        <div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>
      </div>
    </div>
  </div>
</div>

<script>
// ── Données produits pour JS ──────────────────────────────────
const MATIERES = <?= json_encode(array_map(fn($m) => [
    'id'    => $m['id'],
    'nom'   => $m['nom'],
    'unite' => $m['unite'],
    'code'  => $m['code'],
    'stock' => $m['stock'],
], $matieres)) ?>;

let cptIng = 0;

// Ouvrir modal nouvelle recette
function ouvrirModalRecette() {
    document.getElementById('rAction').value = 'ajouter';
    document.getElementById('rId').value     = '0';
    document.getElementById('modalRecetteTitre').innerHTML =
        '<i class="bi bi-journal-plus me-2" style="color:var(--prod)"></i>Nouvelle recette';
    document.getElementById('formRecette').reset();
    document.getElementById('listeIngredients').innerHTML = '';
    document.getElementById('msgAucunIng').style.display  = 'block';
    document.getElementById('recapIngredients').textContent = '';
    cptIng = 0;
    new bootstrap.Modal(document.getElementById('modalRecette')).show();
}

// Ajouter une ligne ingrédient
function ajouterIngredient(data = null) {
    cptIng++;
    document.getElementById('msgAucunIng').style.display = 'none';
    const div = document.createElement('div');
    div.className = 'ingredient-row';
    div.id = 'ing_' + cptIng;

    // Construire select produit
    let opts = '<option value="">-- Sélectionner matière --</option>';
    MATIERES.forEach(m => {
        const sel = data && data.produit_id == m.id ? 'selected' : '';
        opts += `<option value="${m.id}" data-unite="${m.unite}" ${sel}>[${m.code}] ${m.nom} (Stock: ${parseFloat(m.stock).toFixed(2)} ${m.unite})</option>`;
    });

    div.innerHTML = `
        <select name="ing_produit_id[]" class="form-select form-select-sm" style="flex:3" required onchange="syncUnite(this,${cptIng})">
            ${opts}
        </select>
        <input type="number" name="ing_quantite[]" class="form-control form-control-sm" style="flex:1;min-width:90px"
               placeholder="Qté" min="0.001" step="0.001" required value="${data ? data.quantite : ''}"
               oninput="updateRecap()">
        <select name="ing_unite[]" class="form-select form-select-sm" style="flex:1;min-width:70px" id="unite_${cptIng}">
            <option value="kg">kg</option><option value="g">g</option>
            <option value="L">L</option><option value="ml">ml</option>
            <option value="pce">pce</option>
        </select>
        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-2"
                onclick="supprimerIngredient(${cptIng})" title="Supprimer">
            <i class="bi bi-x-lg"></i>
        </button>
    `;
    document.getElementById('listeIngredients').appendChild(div);

    // Sync unité si data
    if (data) {
        const sel = div.querySelector('select');
        syncUnite(sel, cptIng);
        const uniteEl = document.getElementById('unite_' + cptIng);
        if (uniteEl && data.unite) uniteEl.value = data.unite;
    }
    updateRecap();
}

function syncUnite(sel, idx) {
    const opt   = sel.options[sel.selectedIndex];
    const unite = opt?.dataset?.unite;
    const el    = document.getElementById('unite_' + idx);
    if (el && unite) el.value = unite;
}

function supprimerIngredient(id) {
    const el = document.getElementById('ing_' + id);
    if (el) el.remove();
    if (document.getElementById('listeIngredients').children.length === 0) {
        document.getElementById('msgAucunIng').style.display = 'block';
    }
    updateRecap();
}

function updateRecap() {
    const n = document.getElementById('listeIngredients').children.length;
    document.getElementById('recapIngredients').textContent =
        n > 0 ? `${n} ingrédient(s) dans la recette` : '';
}

// Charger une recette pour modification
function chargerRecette(id) {
    fetch(`recettes.php?ajax=get&id=${id}`, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(d => {
        if (!d.success) { toastErr(d.message); return; }
        const r = d.recette;

        document.getElementById('rAction').value   = 'modifier';
        document.getElementById('rId').value        = r.id;
        document.getElementById('rNom').value        = r.nom;
        document.getElementById('rProduitFini').value= r.produit_fini_id;
        document.getElementById('rQte').value        = r.qte_produite;
        document.getElementById('rUnite').value      = r.unite;
        document.getElementById('rInstructions').value = r.instructions || '';
        document.getElementById('modalRecetteTitre').innerHTML =
            '<i class="bi bi-pencil me-2" style="color:var(--prod)"></i>Modifier la recette';

        // Ingrédients
        document.getElementById('listeIngredients').innerHTML = '';
        document.getElementById('msgAucunIng').style.display  = 'block';
        cptIng = 0;
        r.ingredients.forEach(ing => ajouterIngredient(ing));

        new bootstrap.Modal(document.getElementById('modalRecette')).show();
    });
}

// Voir ingrédients (lecture)
function voirIngredients(id) {
    document.getElementById('modalIngBody').innerHTML =
        '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
    new bootstrap.Modal(document.getElementById('modalIngredients')).show();

    fetch(`recettes.php?ajax=get&id=${id}`, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(r => r.json())
    .then(d => {
        if (!d.success) {
            document.getElementById('modalIngBody').innerHTML =
                '<p class="text-danger p-3">' + d.message + '</p>';
            return;
        }
        const r   = d.recette;
        const ing = r.ingredients;
        document.getElementById('modalIngTitre').textContent = '🧪 ' + r.nom;

        let html = `<div style="padding:.7rem 1rem;background:var(--prod-light);font-size:.82rem;border-bottom:1px solid var(--border)">
            Produit : <strong>${r.produit_nom}</strong> &nbsp;·&nbsp;
            Rendement : <strong>${r.qte_produite} ${r.unite}</strong> par batch
        </div>`;

        if (ing.length === 0) {
            html += '<p class="text-muted text-center p-3">Aucun ingrédient défini.</p>';
        } else {
            html += '<table class="table table-sm mb-0">';
            html += '<thead class="table-light"><tr><th>#</th><th>Ingrédient</th><th>Quantité</th><th>Unité</th><th>Stock actuel</th></tr></thead><tbody>';
            ing.forEach((i, idx) => {
                html += `<tr>
                    <td>${idx+1}</td>
                    <td><strong>${i.produit_nom}</strong></td>
                    <td class="text-end">${parseFloat(i.quantite).toFixed(3)}</td>
                    <td>${i.unite}</td>
                    <td>${i.produit_nom}</td>
                </tr>`;
            });
            html += '</tbody></table>';
        }
        document.getElementById('modalIngBody').innerHTML = html;
    });
}

// Sync unité produit fini → unite recette
document.getElementById('rProduitFini').addEventListener('change', function() {
    const opt = this.options[this.selectedIndex];
    if (opt && opt.dataset.unite) {
        document.getElementById('rUnite').value = opt.dataset.unite;
    }
});
</script>

<?php pageClose(); ?>
