<?php
require_once '_init.php';

// ── AJAX : vérifier disponibilité ingrédients ─────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'check_ingredients') {
    $recette_id = (int)($_GET['recette_id'] ?? 0);
    $qte_prevue = (float)str_replace(',', '.', $_GET['qte_prevue'] ?? 0);
    $depot      = $_GET['depot'] ?? 'Principal';

    if ($recette_id === 0 || $qte_prevue <= 0) jsonErr('Paramètres invalides.');

    // Récupérer la recette
    $r = $pdo->prepare("SELECT qte_produite FROM recettes WHERE id=?");
    $r->execute([$recette_id]);
    $recette = $r->fetch();
    if (!$recette) jsonErr('Recette introuvable.');

    $facteur = $qte_prevue / $recette['qte_produite'];

    // Ingrédients nécessaires
    $ings = $pdo->prepare("
        SELECT ri.*, p.nom, p.unite, p.code,
               COALESCE(s.quantite, 0) AS stock_dispo
        FROM recette_ingredients ri
        JOIN produits p ON ri.produit_id = p.id
        LEFT JOIN stocks s ON s.produit_id = ri.produit_id AND s.depot = ?
        WHERE ri.recette_id = ?
    ");
    $ings->execute([$depot, $recette_id]);
    $ingredients = $ings->fetchAll();

    $ok = true;
    $result = [];
    foreach ($ingredients as $ing) {
        $qte_besoin = round($ing['quantite'] * $facteur, 4);
        $suffisant  = $ing['stock_dispo'] >= $qte_besoin;
        if (!$suffisant) $ok = false;
        $result[] = [
            'produit_id'  => $ing['produit_id'],
            'nom'         => $ing['nom'],
            'code'        => $ing['code'],
            'unite'       => $ing['unite'],
            'qte_besoin'  => $qte_besoin,
            'stock_dispo' => (float)$ing['stock_dispo'],
            'suffisant'   => $suffisant,
            'ecart'       => round($ing['stock_dispo'] - $qte_besoin, 4),
        ];
    }
    jsonOk('OK', ['ingredients' => $result, 'tout_ok' => $ok]);
}

// ── AJAX : get ordre ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom AS recette_nom, r.qte_produite AS recette_qte,
               pf.nom AS produit_fini, pf.unite
        FROM productions p
        JOIN recettes r ON p.recette_id = r.id
        JOIN produits pf ON r.produit_fini_id = pf.id
        WHERE p.id = ?
    ");
    $stmt->execute([$id]);
    $ordre = $stmt->fetch();
    if (!$ordre) jsonErr('Ordre introuvable.', 404);

    // Détails consommation
    $det = $pdo->prepare("
        SELECT dp.*, p.nom, p.unite, p.code
        FROM details_production dp
        JOIN produits p ON dp.produit_id = p.id
        WHERE dp.production_id = ?
    ");
    $det->execute([$id]);
    $ordre['details'] = $det->fetchAll();
    jsonOk('OK', ['ordre' => $ordre]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Créer ordre ───────────────────────────────────────────
    if ($action === 'creer') {
        $recette_id = (int)($_POST['recette_id']  ?? 0);
        $qte_prevue = (float)str_replace(',', '.', $_POST['qte_prevue'] ?? 0);
        $date_debut = $_POST['date_debut']        ?? date('Y-m-d');
        $date_fin   = $_POST['date_fin']          ?? '';
        $depot      = trim($_POST['depot']        ?? 'Principal');
        $observations = trim($_POST['observations'] ?? '');

        if ($recette_id === 0 || $qte_prevue <= 0) {
            flashErr('Recette et quantité prévue obligatoires.');
            header('Location: ordres.php'); exit;
        }

        // Récupérer infos recette
        $r = $pdo->prepare("SELECT * FROM recettes WHERE id=? AND actif=1");
        $r->execute([$recette_id]);
        $recette = $r->fetch();
        if (!$recette) { flashErr('Recette introuvable ou inactive.'); header('Location: ordres.php'); exit; }

        $facteur = $qte_prevue / $recette['qte_produite'];

        try {
            $pdo->beginTransaction();
            $of = genererOF($pdo);

            // Créer l'ordre
            $pdo->prepare("
                INSERT INTO productions
                    (ordre_fabrication, recette_id, qte_prevue, qte_produite, date_debut, date_fin, statut, user_id, observations)
                VALUES (?,?,?,0,?,?,?,?,?)
            ")->execute([$of, $recette_id, $qte_prevue, $date_debut, $date_fin ?: null, 'planifié', $S_ID, $observations]);
            $prod_id = (int)$pdo->lastInsertId();

            // Créer les détails (consommations prévues)
            $ings = $pdo->prepare("SELECT * FROM recette_ingredients WHERE recette_id=?");
            $ings->execute([$recette_id]);
            $stmtDet = $pdo->prepare("INSERT INTO details_production (production_id,produit_id,qte_prevue,qte_consommee,cout_unitaire) VALUES (?,?,?,0,0)");
            foreach ($ings->fetchAll() as $ing) {
                $stmtDet->execute([$prod_id, $ing['produit_id'], round($ing['quantite'] * $facteur, 4)]);
            }

            $pdo->commit();
            flashOk("Ordre de fabrication « $of » créé avec succès.");
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: ordres.php'); exit;
    }

    // ── Démarrer OF ───────────────────────────────────────────
    if ($action === 'demarrer') {
        $id    = (int)($_POST['id'] ?? 0);
        $depot = trim($_POST['depot'] ?? 'Principal');

        // Vérifier stock avant démarrage
        $stmt = $pdo->prepare("SELECT dp.produit_id, dp.qte_prevue, p.nom, COALESCE(s.quantite,0) AS dispo
            FROM details_production dp
            JOIN produits p ON dp.produit_id=p.id
            LEFT JOIN stocks s ON s.produit_id=dp.produit_id AND s.depot=?
            WHERE dp.production_id=?");
        $stmt->execute([$depot, $id]);
        $details = $stmt->fetchAll();

        $manque = [];
        foreach ($details as $d) {
            if ($d['dispo'] < $d['qte_prevue']) {
                $manque[] = $d['nom'] . ' (besoin: ' . fmt($d['qte_prevue'],3) . ', dispo: ' . fmt($d['dispo'],3) . ')';
            }
        }

        if (!empty($manque) && empty($_POST['force'])) {
            flashErr('Stock insuffisant : ' . implode(' | ', $manque));
            header('Location: ordres.php'); exit;
        }

        try {
            $pdo->beginTransaction();

            // Déduire les matières premières du stock
            $stmtMaj = $pdo->prepare("UPDATE stocks SET quantite=quantite-? WHERE produit_id=? AND depot=?");
            $stmtMvt = $pdo->prepare("INSERT INTO mouvements_stock (produit_id,type,quantite,depot_source,motif,user_id,date_mouv) VALUES (?,?,?,?,'Consommation production',?,NOW())");
            $stmtDet = $pdo->prepare("UPDATE details_production SET qte_consommee=? WHERE production_id=? AND produit_id=?");

            foreach ($details as $d) {
                if ($d['qte_prevue'] > 0) {
                    // Vérifier existence stock
                    $ex = $pdo->prepare("SELECT id FROM stocks WHERE produit_id=? AND depot=?");
                    $ex->execute([$d['produit_id'], $depot]);
                    if ($ex->fetch()) {
                        $stmtMaj->execute([$d['qte_prevue'], $d['produit_id'], $depot]);
                    }
                    $stmtMvt->execute([$d['produit_id'], 'production', $d['qte_prevue'], $depot, $S_ID]);
                    $stmtDet->execute([$d['qte_prevue'], $id, $d['produit_id']]);
                }
            }

            // Mettre à jour statut
            $pdo->prepare("UPDATE productions SET statut='en cours', date_debut=CURDATE() WHERE id=? AND statut='planifié'")->execute([$id]);
            $pdo->commit();
            flashOk('Production démarrée. Les matières premières ont été déduites du stock.');
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: ordres.php'); exit;
    }

    // ── Terminer OF ───────────────────────────────────────────
    if ($action === 'terminer') {
        $id           = (int)($_POST['id'] ?? 0);
        $qte_produite = (float)str_replace(',', '.', $_POST['qte_produite'] ?? 0);
        $qte_pertes   = (float)str_replace(',', '.', $_POST['qte_pertes']   ?? 0);
        $depot_dest   = trim($_POST['depot_dest'] ?? 'Principal');

        if ($qte_produite <= 0) { flashErr('Quantité produite obligatoire.'); header('Location: ordres.php'); exit; }

        // Récupérer infos OF
        $stmt = $pdo->prepare("SELECT p.*,r.produit_fini_id,pf.nom AS pf_nom FROM productions p JOIN recettes r ON p.recette_id=r.id JOIN produits pf ON r.produit_fini_id=pf.id WHERE p.id=?");
        $stmt->execute([$id]);
        $of = $stmt->fetch();
        if (!$of) { flashErr('Ordre introuvable.'); header('Location: ordres.php'); exit; }

        try {
            $pdo->beginTransaction();

            // Ajouter produit fini au stock
            $ex = $pdo->prepare("SELECT id FROM stocks WHERE produit_id=? AND depot=?");
            $ex->execute([$of['produit_fini_id'], $depot_dest]);
            if ($ex->fetch()) {
                $pdo->prepare("UPDATE stocks SET quantite=quantite+? WHERE produit_id=? AND depot=?")->execute([$qte_produite, $of['produit_fini_id'], $depot_dest]);
            } else {
                $pdo->prepare("INSERT INTO stocks (produit_id,quantite,depot) VALUES (?,?,?)")->execute([$of['produit_fini_id'], $qte_produite, $depot_dest]);
            }

            // Mouvement stock produit fini
            $pdo->prepare("INSERT INTO mouvements_stock (produit_id,type,quantite,depot_dest,motif,user_id,date_mouv) VALUES (?,?,?,?,'Production terminée',?,NOW())")
                ->execute([$of['produit_fini_id'], 'entree', $qte_produite, $depot_dest, $S_ID]);

            // Mettre à jour l'ordre
            $cout = 0; // TODO: calculer coût
            $pdo->prepare("UPDATE productions SET statut='terminé', qte_produite=?, qte_pertes=?, cout_total=?, date_fin=CURDATE() WHERE id=?")
                ->execute([$qte_produite, $qte_pertes, $cout, $id]);

            $pdo->commit();
            $rdt = rendement($qte_produite, $of['qte_prevue']);
            flashOk("Production terminée ✅ — {$qte_produite} {$of['pf_nom']} produit(s). Rendement : {$rdt}%");
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: ordres.php'); exit;
    }

    // ── Annuler OF ────────────────────────────────────────────
    if ($action === 'annuler') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE productions SET statut='annulé' WHERE id=? AND statut='planifié'")->execute([$id]);
        flashOk('Ordre annulé.');
        header('Location: ordres.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre_statut = $_GET['statut'] ?? '';
$recette_id_pre = (int)($_GET['recette_id'] ?? 0);

$sql = "
    SELECT p.*, r.nom AS recette_nom, pf.nom AS produit_fini, pf.unite,
           CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM productions p
    JOIN recettes r ON p.recette_id = r.id
    JOIN produits pf ON r.produit_fini_id = pf.id
    LEFT JOIN users u ON p.user_id = u.id
";
$params = [];
if ($filtre_statut) { $sql .= " WHERE p.statut=?"; $params[] = $filtre_statut; }
$sql .= " ORDER BY p.created_at DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$ordres = $stmt->fetchAll();

$recettes = $pdo->query("SELECT r.id, r.nom, r.qte_produite, r.unite, pf.nom AS produit_fini FROM recettes r JOIN produits pf ON r.produit_fini_id=pf.id WHERE r.actif=1 ORDER BY r.nom")->fetchAll();

// Compteurs statuts
$compteurs = [];
foreach (['planifié','en cours','terminé','annulé'] as $s) {
    $compteurs[$s] = (int)$pdo->query("SELECT COUNT(*) FROM productions WHERE statut='$s'")->fetchColumn();
}

pageOpen('Ordres de fabrication', 'Planifier et suivre la production', 'ordres');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🏭 Ordres de fabrication</div>
    <div class="page-sub"><?= count($ordres) ?> ordre(s) affiché(s)</div>
  </div>
  <button class="btn-prod" data-bs-toggle="modal" data-bs-target="#modalCreer">
    <i class="bi bi-plus-lg"></i> Nouvel ordre
  </button>
</div>

<!-- Filtres statut -->
<div class="d-flex gap-2 mb-3 flex-wrap">
  <a href="ordres.php" class="btn-out <?= !$filtre_statut ? 'active' : '' ?>" style="font-size:.78rem;padding:.3rem .8rem">
    Tous (<?= array_sum($compteurs) ?>)
  </a>
  <?php
  $cfg = [
    'planifié'  => ['bw',  '🕐'],
    'en cours'  => ['bi2', '⚙️'],
    'terminé'   => ['bk',  '✅'],
    'annulé'    => ['bd',  '❌'],
  ];
  foreach ($cfg as $s => [$cls, $ico]): ?>
  <a href="ordres.php?statut=<?= $s ?>"
     class="btn-out <?= $filtre_statut===$s ? 'active' : '' ?>"
     style="font-size:.78rem;padding:.3rem .8rem">
    <?= $ico ?> <?= ucfirst($s) ?> (<?= $compteurs[$s] ?>)
  </a>
  <?php endforeach; ?>
</div>

<!-- Tableau ordres -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblOrdres" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>N° OF</th><th>Recette</th><th>Produit fini</th>
            <th>Prévu</th><th>Produit</th><th>Pertes</th>
            <th>Rendement</th><th>Date début</th><th>Date fin</th>
            <th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($ordres)): ?>
          <tr><td colspan="11" class="text-center text-muted py-4">Aucun ordre de fabrication</td></tr>
        <?php else: foreach ($ordres as $o):
            $rdt       = rendement($o['qte_produite'], $o['qte_prevue']);
            $rdt_color = $rdt >= 90 ? '#10B981' : ($rdt >= 70 ? '#F59E0B' : '#EF4444');
            $retard    = in_array($o['statut'],['planifié','en cours']) && !empty($o['date_fin']) && $o['date_fin'] < date('Y-m-d');
        ?>
          <tr <?= $retard ? 'style="background:rgba(239,68,68,.04)"' : '' ?>>
            <td>
              <code style="font-size:.75rem"><?= e($o['ordre_fabrication']) ?></code>
              <?= $retard ? '<span class="bd" style="font-size:.67rem;margin-left:3px">Retard</span>' : '' ?>
            </td>
            <td style="max-width:130px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($o['recette_nom']) ?></td>
            <td><span class="bpr" style="font-size:.72rem"><?= e($o['produit_fini']) ?></span></td>
            <td><?= fmt($o['qte_prevue'],2) ?> <?= e($o['unite']) ?></td>
            <td>
              <?php if ($o['statut'] === 'terminé'): ?>
                <strong style="color:#10B981"><?= fmt($o['qte_produite'],2) ?></strong>
              <?php elseif ($o['statut'] === 'en cours'): ?>
                <span style="color:#3B82F6">En cours…</span>
              <?php else: ?><span style="color:var(--muted)">—</span>
              <?php endif; ?>
            </td>
            <td>
              <?= $o['statut']==='terminé' && $o['qte_pertes']>0
                ? '<span style="color:#EF4444">'.fmt($o['qte_pertes'],2).' '.$o['unite'].'</span>'
                : '<span style="color:var(--muted)">—</span>' ?>
            </td>
            <td>
              <?php if ($o['statut'] === 'terminé'): ?>
                <div style="display:flex;align-items:center;gap:4px">
                  <div class="prog-bar" style="width:55px">
                    <div class="prog-fill" style="width:<?= min(100,$rdt) ?>%;background:<?= $rdt_color ?>"></div>
                  </div>
                  <span style="font-size:.75rem;font-weight:600;color:<?= $rdt_color ?>"><?= $rdt ?>%</span>
                </div>
              <?php else: ?><span style="color:var(--muted)">—</span>
              <?php endif; ?>
            </td>
            <td style="font-size:.78rem"><?= fdate($o['date_debut']) ?></td>
            <td style="font-size:.78rem"><?= $o['date_fin'] ? fdate($o['date_fin']) : '—' ?></td>
            <td><?= badgeStatut($o['statut']) ?></td>
            <td>
              <div style="display:flex;gap:3px;flex-wrap:nowrap">
                <!-- Voir détails -->
                <button class="btn btn-sm btn-outline-secondary py-0" title="Détails" onclick="voirOrdre(<?= $o['id'] ?>)">
                  <i class="bi bi-eye"></i>
                </button>

                <?php if ($o['statut'] === 'planifié'): ?>
                <!-- Démarrer -->
                <button class="btn btn-sm btn-outline-primary py-0" title="Démarrer"
                  onclick="demarrerOrdre(<?= $o['id'] ?>, '<?= e($o['ordre_fabrication']) ?>')">
                  <i class="bi bi-play-fill"></i>
                </button>
                <!-- Annuler -->
                <form method="POST" style="display:inline" onsubmit="return confirm('Annuler cet ordre ?')">
                  <input type="hidden" name="action" value="annuler">
                  <input type="hidden" name="id" value="<?= $o['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0" title="Annuler">
                    <i class="bi bi-x-lg"></i>
                  </button>
                </form>

                <?php elseif ($o['statut'] === 'en cours'): ?>
                <!-- Terminer -->
                <button class="btn btn-sm btn-success py-0" title="Terminer"
                  onclick="terminerOrdre(<?= $o['id'] ?>, '<?= e($o['ordre_fabrication']) ?>', <?= $o['qte_prevue'] ?>, '<?= e($o['unite']) ?>')">
                  <i class="bi bi-check-lg"></i>
                </button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL CRÉER ORDRE ══ -->
<div class="modal fade" id="modalCreer" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="POST" id="formCreer">
        <input type="hidden" name="action" value="creer">
        <div class="modal-header" style="background:var(--prod-light)">
          <h5 class="modal-title"><i class="bi bi-file-earmark-plus me-2" style="color:var(--prod)"></i>Nouvel ordre de fabrication</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Recette *</label>
              <select name="recette_id" id="crRecette" class="form-select" required onchange="onRecetteChange()">
                <option value="">-- Sélectionner une recette --</option>
                <?php foreach ($recettes as $r): ?>
                <option value="<?= $r['id'] ?>"
                  data-qte="<?= $r['qte_produite'] ?>"
                  data-unite="<?= e($r['unite']) ?>"
                  data-pf="<?= e($r['produit_fini']) ?>"
                  <?= $r['id'] === $recette_id_pre ? 'selected' : '' ?>>
                  <?= e($r['nom']) ?> → <?= e($r['produit_fini']) ?>
                </option>
                <?php endforeach; ?>
              </select>
              <div id="infoRecette" style="font-size:.77rem;color:var(--muted);margin-top:3px"></div>
            </div>
            <div class="col-md-3">
              <label class="fl-label">Quantité prévue *</label>
              <div class="input-group">
                <input type="number" name="qte_prevue" id="crQte" class="form-control"
                       min="0.001" step="0.001" required placeholder="0.000"
                       oninput="verifierIngredients()">
                <span class="input-group-text" id="crUnite" style="font-size:.82rem">unité</span>
              </div>
            </div>
            <div class="col-md-3">
              <label class="fl-label">Dépôt source MP</label>
              <select name="depot" id="crDepot" class="form-select" onchange="verifierIngredients()">
                <option value="Principal">Principal</option>
                <option value="Secondaire">Secondaire</option>
                <option value="Production">Production</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="fl-label">Date de début</label>
              <input type="date" name="date_debut" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Date de fin prévue</label>
              <input type="date" name="date_fin" class="form-control">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Observations</label>
              <input type="text" name="observations" class="form-control" placeholder="Notes optionnelles">
            </div>

            <!-- Vérification ingrédients -->
            <div class="col-12" id="zoneIngredients" style="display:none">
              <label class="fl-label">Disponibilité des ingrédients</label>
              <div id="listeCheck" style="border:1px solid var(--border);border-radius:8px;overflow:hidden"></div>
            </div>

          </div>
        </div>
        <div class="modal-footer">
          <div id="msgCheck" style="font-size:.8rem;flex:1"></div>
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-prod" id="btnCreer">
            <i class="bi bi-check-lg me-1"></i> Créer l'ordre
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL DÉMARRER ══ -->
<div class="modal fade" id="modalDemarrer" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="demarrer">
        <input type="hidden" name="id" id="dId">
        <div class="modal-header" style="background:#EFF6FF">
          <h5 class="modal-title"><i class="bi bi-play-fill me-2 text-primary"></i>Démarrer la production</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p>Démarrer l'ordre <strong id="dOf"></strong> ?</p>
          <p style="font-size:.84rem;color:var(--muted)">
            Les matières premières seront déduites du stock au démarrage.
          </p>
          <div class="mb-2">
            <label class="fl-label">Dépôt source des matières</label>
            <select name="depot" class="form-select">
              <option value="Principal">Principal</option>
              <option value="Secondaire">Secondaire</option>
              <option value="Production">Production</option>
            </select>
          </div>
          <label>
            <input type="checkbox" name="force" value="1"> Forcer même si stock insuffisant
          </label>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-primary btn-sm">
            <i class="bi bi-play-fill me-1"></i> Démarrer
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL TERMINER ══ -->
<div class="modal fade" id="modalTerminer" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="terminer">
        <input type="hidden" name="id" id="tId">
        <div class="modal-header" style="background:#D1FAE5">
          <h5 class="modal-title"><i class="bi bi-check-circle-fill me-2 text-success"></i>Terminer la production</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p>Finaliser l'ordre <strong id="tOf"></strong></p>
          <p style="font-size:.82rem;color:var(--muted)">Quantité prévue : <strong id="tQtePrevue"></strong></p>
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Quantité réellement produite *</label>
              <div class="input-group">
                <input type="number" name="qte_produite" class="form-control"
                       id="tQteProd" min="0.001" step="0.001" required>
                <span class="input-group-text" id="tUnite" style="font-size:.82rem">kg</span>
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Pertes / Déchets</label>
              <div class="input-group">
                <input type="number" name="qte_pertes" class="form-control"
                       value="0" min="0" step="0.001">
                <span class="input-group-text" id="tUnite2" style="font-size:.82rem">kg</span>
              </div>
            </div>
            <div class="col-12">
              <label class="fl-label">Dépôt destination (produit fini)</label>
              <select name="depot_dest" class="form-select">
                <option value="Principal">Principal</option>
                <option value="Secondaire">Secondaire</option>
                <option value="Production">Production</option>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-success btn-sm">
            <i class="bi bi-check-lg me-1"></i> Confirmer et clôturer
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL DÉTAILS ══ -->
<div class="modal fade" id="modalDetails" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--prod-light)">
        <h5 class="modal-title" id="detTitre">Détails de l'ordre</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0" id="detBody">
        <div class="text-center py-4"><div class="spinner-border spinner-border-sm"></div></div>
      </div>
    </div>
  </div>
</div>

<script>
$(document).ready(function(){
  $('#tblOrdres').DataTable({ order:[[7,'desc']] });
  <?php if ($recette_id_pre): ?>
  document.getElementById('crRecette').dispatchEvent(new Event('change'));
  <?php endif; ?>
});

const RECETTES = <?= json_encode(array_column($recettes, null, 'id')) ?>;

function onRecetteChange() {
  const sel  = document.getElementById('crRecette');
  const opt  = sel.options[sel.selectedIndex];
  const qteEl= document.getElementById('crUnite');
  if (!sel.value) { document.getElementById('infoRecette').textContent=''; return; }
  const unite = opt.dataset.unite;
  qteEl.textContent = unite;
  document.getElementById('infoRecette').textContent =
    'Rendement : ' + opt.dataset.qte + ' ' + unite + ' par batch → ' + opt.dataset.pf;
  verifierIngredients();
}

let checkTimeout;
function verifierIngredients() {
  clearTimeout(checkTimeout);
  const rid = document.getElementById('crRecette').value;
  const qte = document.getElementById('crQte').value;
  const dep = document.getElementById('crDepot').value;
  if (!rid || !qte || qte <= 0) {
    document.getElementById('zoneIngredients').style.display='none'; return;
  }
  checkTimeout = setTimeout(() => {
    fetch(`ordres.php?ajax=check_ingredients&recette_id=${rid}&qte_prevue=${qte}&depot=${dep}`,
      { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
      if(!d.success) return;
      const zone = document.getElementById('zoneIngredients');
      const list = document.getElementById('listeCheck');
      const msg  = document.getElementById('msgCheck');
      zone.style.display = 'block';
      let html = '';
      d.ingredients.forEach(i => {
        const ok  = i.suffisant;
        const bg  = ok ? 'rgba(16,185,129,.05)' : 'rgba(239,68,68,.05)';
        const ico = ok ? '✅' : '❌';
        const clr = ok ? '#065F46' : '#991B1B';
        html += `<div style="display:flex;justify-content:space-between;align-items:center;padding:.45rem .9rem;border-bottom:1px solid #F5F0EB;background:${bg};font-size:.82rem">
          <span>${ico} <strong>${i.nom}</strong> <code style="font-size:.72rem">${i.code}</code></span>
          <span>
            Besoin: <strong style="color:${clr}">${parseFloat(i.qte_besoin).toFixed(3)} ${i.unite}</strong>
            &nbsp;|&nbsp; Dispo: <strong>${parseFloat(i.stock_dispo).toFixed(3)}</strong>
            ${!ok ? `<span style="color:#EF4444;font-size:.72rem"> (manque ${Math.abs(i.ecart).toFixed(3)})</span>` : ''}
          </span>
        </div>`;
      });
      list.innerHTML = html;
      msg.innerHTML = d.tout_ok
        ? '<span style="color:#10B981"><i class="bi bi-check-circle-fill me-1"></i>Tous les stocks sont suffisants</span>'
        : '<span style="color:#EF4444"><i class="bi bi-exclamation-triangle-fill me-1"></i>Stocks insuffisants — vérifiez avant de démarrer</span>';
    });
  }, 400);
}

function demarrerOrdre(id, of) {
  document.getElementById('dId').value = id;
  document.getElementById('dOf').textContent = of;
  new bootstrap.Modal(document.getElementById('modalDemarrer')).show();
}

function terminerOrdre(id, of, qtePrevue, unite) {
  document.getElementById('tId').value = id;
  document.getElementById('tOf').textContent   = of;
  document.getElementById('tQtePrevue').textContent = qtePrevue + ' ' + unite;
  document.getElementById('tQteProd').value = qtePrevue;
  document.getElementById('tUnite').textContent  = unite;
  document.getElementById('tUnite2').textContent = unite;
  new bootstrap.Modal(document.getElementById('modalTerminer')).show();
}

function voirOrdre(id) {
  document.getElementById('detBody').innerHTML =
    '<div class="text-center py-4"><div class="spinner-border spinner-border-sm"></div></div>';
  new bootstrap.Modal(document.getElementById('modalDetails')).show();

  fetch(`ordres.php?ajax=get&id=${id}`, { headers:{'X-Requested-With':'XMLHttpRequest'} })
  .then(r=>r.json()).then(d => {
    if(!d.success) { document.getElementById('detBody').innerHTML='<p class="text-danger p-3">'+d.message+'</p>'; return; }
    const o   = d.ordre;
    const rdt = o.qte_prevue > 0 ? Math.round(o.qte_produite/o.qte_prevue*100) : 0;
    document.getElementById('detTitre').textContent = '📋 ' + o.ordre_fabrication;

    let html = `<div style="padding:.8rem 1rem;background:var(--prod-light);border-bottom:1px solid var(--border);font-size:.83rem;display:flex;gap:1.5rem;flex-wrap:wrap">
      <div><div style="color:var(--muted);font-size:.72rem">Recette</div><strong>${o.recette_nom}</strong></div>
      <div><div style="color:var(--muted);font-size:.72rem">Produit fini</div><strong>${o.produit_fini}</strong></div>
      <div><div style="color:var(--muted);font-size:.72rem">Qté prévue</div><strong>${parseFloat(o.qte_prevue).toFixed(2)} ${o.unite}</strong></div>
      <div><div style="color:var(--muted);font-size:.72rem">Qté produite</div><strong>${parseFloat(o.qte_produite).toFixed(2)} ${o.unite}</strong></div>
      <div><div style="color:var(--muted);font-size:.72rem">Rendement</div><strong>${rdt}%</strong></div>
    </div>`;

    if(o.details && o.details.length > 0){
      html += '<table class="table table-sm mb-0"><thead class="table-light"><tr><th>Ingrédient</th><th>Prévu</th><th>Consommé</th><th>Écart</th></tr></thead><tbody>';
      o.details.forEach(d => {
        const ecart = d.qte_consommee - d.qte_prevue;
        const clr   = ecart > 0.001 ? '#EF4444' : (ecart < -0.001 ? '#10B981' : 'inherit');
        html += `<tr>
          <td><strong>${d.nom}</strong> <code style="font-size:.72rem">${d.code}</code></td>
          <td>${parseFloat(d.qte_prevue).toFixed(3)} ${d.unite}</td>
          <td>${parseFloat(d.qte_consommee).toFixed(3)} ${d.unite}</td>
          <td style="color:${clr};font-weight:500">${ecart>=0?'+':''}${ecart.toFixed(3)}</td>
        </tr>`;
      });
      html += '</tbody></table>';
    } else {
      html += '<p class="text-muted text-center p-3">Aucun détail disponible.</p>';
    }
    document.getElementById('detBody').innerHTML = html;
  });
}
</script>

<?php pageClose(); ?>
