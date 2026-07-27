<?php
require_once '_init.php';

// ── AJAX get devis ────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
  $id   = (int)($_GET['id'] ?? 0);
  $stmt = $pdo->prepare("SELECT d.*, c.nom AS client_nom, c.telephone, c.email, c.ville FROM devis d JOIN clients c ON d.client_id=c.id WHERE d.id=?");
  $stmt->execute([$id]);
  $row  = $stmt->fetch();
  if (!$row) jsonErr('Devis introuvable.', 404);
  // Lignes du devis
  $det = $pdo->prepare("SELECT dd.*, p.nom, p.code, p.unite FROM details_devis dd JOIN produits p ON dd.produit_id=p.id WHERE dd.devis_id=? ORDER BY dd.id");
  $det->execute([$id]);
  $row['lignes'] = $det->fetchAll();
  jsonOk('OK', ['devis' => $row]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';
  $id     = (int)($_POST['id'] ?? 0);

  // ── Créer / Modifier devis ────────────────────────────────
  if (in_array($action, ['creer', 'modifier'])) {
    $client_id  = (int)($_POST['client_id']  ?? 0);
    $validite   = $_POST['validite']          ?? '';
    $date_devis = $_POST['date_devis']        ?? date('Y-m-d');
    $tva        = (float)($_POST['tva']       ?? TVA_TAUX);
    $notes      = trim($_POST['notes']        ?? '');
    $prod_ids   = $_POST['prod_id']           ?? [];
    $quantites  = $_POST['quantite']          ?? [];
    $prix       = $_POST['prix_unitaire']     ?? [];
    $remises    = $_POST['remise']            ?? [];

    if ($client_id === 0 || empty($prod_ids)) {
      flashErr('Client et articles obligatoires.');
      header('Location: devis.php');
      exit;
    }

    // Calcul totaux
    $montant_ht = 0;
    $lignes = [];
    foreach ($prod_ids as $i => $pid) {
      $pid = (int)$pid;
      $qte = (float)str_replace(',', '.', $quantites[$i] ?? 0);
      $pu  = (float)str_replace(',', '.', $prix[$i]      ?? 0);
      $rem = (float)str_replace(',', '.', $remises[$i]   ?? 0);
      if ($pid > 0 && $qte > 0 && $pu > 0) {
        $mt = round($qte * $pu * (1 - $rem / 100), 2);
        $montant_ht += $mt;
        $lignes[] = ['pid' => $pid, 'qte' => $qte, 'pu' => $pu, 'rem' => $rem, 'mt' => $mt];
      }
    }
    if (empty($lignes)) {
      flashErr('Aucun article valide.');
      header('Location: devis.php');
      exit;
    }

    $tva_mt = calculTVA($montant_ht, $tva);
    $ttc    = $montant_ht + $tva_mt;

    try {
      $pdo->beginTransaction();

      if ($action === 'creer') {
        $numero = genererNumero($pdo, 'DEV', 'devis');
        $pdo->prepare("INSERT INTO devis (numero,client_id,date_devis,validite,montant_ttc,statut,user_id) VALUES (?,?,?,?,?,'brouillon',?)")
          ->execute([$numero, $client_id, $date_devis, $validite ?: null, $ttc, $S_ID]);
        $id  = (int)$pdo->lastInsertId();
        $msg = "Devis $numero créé.";
      } else {
        $pdo->prepare("UPDATE devis SET client_id=?,date_devis=?,validite=?,montant_ttc=? WHERE id=?")
          ->execute([$client_id, $date_devis, $validite ?: null, $ttc, $id]);
        // Supprimer anciennes lignes
        $pdo->prepare("DELETE FROM details_devis WHERE devis_id=?")->execute([$id]);
        $msg = "Devis mis à jour.";
      }

      // Insérer les lignes
      $stmtL = $pdo->prepare("INSERT INTO details_devis (devis_id,produit_id,quantite,prix_unitaire,remise,montant) VALUES (?,?,?,?,?,?)");
      foreach ($lignes as $l) {
        $stmtL->execute([$id, $l['pid'], $l['qte'], $l['pu'], $l['rem'], $l['mt']]);
      }

      $pdo->commit();
      flashOk($msg);
    } catch (Exception $e) {
      $pdo->rollBack();
      flashErr('Erreur : ' . $e->getMessage());
    }
    header('Location: devis.php');
    exit;
  }

  // ── Changer statut ────────────────────────────────────────
  if ($action === 'statut') {
    $nouveau = $_POST['statut'] ?? '';
    $ok = ['brouillon', 'envoyé', 'accepté', 'refusé', 'expiré'];
    if (!in_array($nouveau, $ok)) {
      flashErr('Statut invalide.');
      header('Location: devis.php');
      exit;
    }
    $pdo->prepare("UPDATE devis SET statut=? WHERE id=?")->execute([$nouveau, $id]);
    flashOk("Statut mis à jour : $nouveau.");
    header('Location: devis.php');
    exit;
  }

  // ── Convertir en vente ────────────────────────────────────
  if ($action === 'convertir') {
    // Récupérer le devis
    $stmt = $pdo->prepare("SELECT * FROM devis WHERE id=? AND statut='accepté'");
    $stmt->execute([$id]);
    $dev = $stmt->fetch();
    if (!$dev) {
      flashErr('Seul un devis accepté peut être converti.');
      header('Location: devis.php');
      exit;
    }

    $det = $pdo->prepare("SELECT * FROM details_devis WHERE devis_id=?");
    $det->execute([$id]);
    $lignes = $det->fetchAll();

    try {
      $pdo->beginTransaction();
      $vnum  = genererNumero($pdo, 'VTE', 'ventes');

      // Calcul HT depuis les lignes
      $ht = array_sum(array_column($lignes, 'montant'));
      $tva_mt = round($dev['montant_ttc'] - $ht, 2);

      $pdo->prepare("INSERT INTO ventes (numero,client_id,date_vente,montant_ht,tva,montant_ttc,montant_paye,statut_paiement,mode_paiement,user_id) VALUES (?,?,CURDATE(),?,?,?,0,'non payé','espèces',?)")
        ->execute([$vnum, $dev['client_id'], $ht, TVA_TAUX, $dev['montant_ttc'], $S_ID]);
      $vente_id = (int)$pdo->lastInsertId();

      $stmtD = $pdo->prepare("INSERT INTO details_vente (vente_id,produit_id,quantite,prix_unitaire,remise) VALUES (?,?,?,?,?)");
      foreach ($lignes as $l) {
        $stmtD->execute([$vente_id, $l['produit_id'], $l['quantite'], $l['prix_unitaire'], $l['remise']]);
        // Déduire stock
        $pdo->prepare("UPDATE stocks SET quantite=quantite-? WHERE produit_id=? AND depot='Principal' AND quantite>=?")->execute([$l['quantite'], $l['produit_id'], $l['quantite']]);
      }

      // Marquer devis comme converti
      $pdo->prepare("UPDATE devis SET statut='accepté' WHERE id=?")->execute([$id]);
      $pdo->commit();

      flashOk("Devis converti en vente $vnum avec succès !");
      header('Location: factures.php?vente_id=' . $vente_id);
      exit;
    } catch (Exception $e) {
      $pdo->rollBack();
      flashErr('Erreur conversion : ' . $e->getMessage());
      header('Location: devis.php');
      exit;
    }
  }

  // ── Supprimer devis ───────────────────────────────────────
  if ($action === 'supprimer') {
    $pdo->prepare("DELETE FROM details_devis WHERE devis_id=?")->execute([$id]);
    $pdo->prepare("DELETE FROM devis WHERE id=? AND statut IN ('brouillon','refusé','expiré')")->execute([$id]);
    flashOk('Devis supprimé.');
    header('Location: devis.php');
    exit;
  }
}

// ── Créer table details_devis si elle n'existe pas ────────────
$pdo->exec("CREATE TABLE IF NOT EXISTS details_devis (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    devis_id      INT UNSIGNED NOT NULL,
    produit_id    INT UNSIGNED NOT NULL,
    quantite      DECIMAL(12,3) NOT NULL,
    prix_unitaire DECIMAL(12,2) NOT NULL,
    remise        DECIMAL(5,2) DEFAULT 0,
    montant       DECIMAL(14,2) NOT NULL,
    FOREIGN KEY (devis_id)   REFERENCES devis(id),
    FOREIGN KEY (produit_id) REFERENCES produits(id)
) ENGINE=InnoDB");

// ── Données liste ─────────────────────────────────────────────
$filtre_statut = $_GET['statut'] ?? '';
$filtre_mois   = $_GET['mois']   ?? date('Y-m');

$sql = "
    SELECT d.*, c.nom AS client, c.telephone,
           COUNT(dd.id) AS nb_lignes
    FROM devis d
    JOIN clients c ON d.client_id=c.id
    LEFT JOIN details_devis dd ON dd.devis_id=d.id
    WHERE DATE_FORMAT(d.date_devis,'%Y-%m')=?
";
$params = [$filtre_mois];
if ($filtre_statut) {
  $sql .= " AND d.statut=?";
  $params[] = $filtre_statut;
}
$sql .= " GROUP BY d.id ORDER BY d.date_devis DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$liste = $stmt->fetchAll();

// Compteurs par statut
$compteurs = [];
foreach (['brouillon', 'envoyé', 'accepté', 'refusé', 'expiré'] as $s) {
  $st = $pdo->prepare("SELECT COUNT(*) FROM devis WHERE statut=? AND DATE_FORMAT(date_devis,'%Y-%m')=?");
  $st->execute([$s, $filtre_mois]);
  $compteurs[$s] = (int)$st->fetchColumn();
}

$clients  = $pdo->query("SELECT id,nom,code FROM clients WHERE actif=1 ORDER BY nom")->fetchAll();
$produits = $pdo->query("
    SELECT p.id,p.code,p.nom,p.unite,p.prix_unitaire,
           COALESCE(SUM(s.quantite),0) AS stock
    FROM produits p LEFT JOIN stocks s ON s.produit_id=p.id
    WHERE p.actif=1 GROUP BY p.id ORDER BY p.nom
")->fetchAll();

// Total CA potentiel (devis envoyés + acceptés)
$ca_potentiel = (float)$pdo->prepare("
    SELECT COALESCE(SUM(montant_ttc),0) FROM devis
    WHERE statut IN ('envoyé','accepté') AND DATE_FORMAT(date_devis,'%Y-%m')=?
")->execute([$filtre_mois]) ? $pdo->query("SELECT COALESCE(SUM(montant_ttc),0) FROM devis WHERE statut IN ('envoyé','accepté') AND DATE_FORMAT(date_devis,'%Y-%m')='$filtre_mois'")->fetchColumn() : 0;

$st2 = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM devis WHERE statut IN ('envoyé','accepté') AND DATE_FORMAT(date_devis,'%Y-%m')=?");
$st2->execute([$filtre_mois]);
$ca_potentiel = (float)$st2->fetchColumn();

pageOpen('Devis', 'Gestion des devis et propositions commerciales', 'devis');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📝 Devis</div>
    <div class="page-sub">
      <?= date('F Y', strtotime($filtre_mois . '-01')) ?> &nbsp;·&nbsp;
      CA potentiel : <strong style="color:var(--com)"><?= fmtMontant($ca_potentiel) ?></strong>
    </div>
  </div>
  <button class="btn-com" data-bs-toggle="modal" data-bs-target="#modalDevis">
    <i class="bi bi-file-plus"></i> Nouveau devis
  </button>
</div>

<!-- Filtres statut -->
<div class="d-flex gap-2 mb-3 flex-wrap align-items-center">
  <input type="month" id="filtresMois" value="<?= e($filtre_mois) ?>"
    class="form-control form-control-sm" style="width:150px"
    onchange="window.location='devis.php?mois='+this.value+'<?= $filtre_statut ? '&statut=' . $filtre_statut : '' ?>'">

  <a href="devis.php?mois=<?= e($filtre_mois) ?>"
    class="btn-out <?= !$filtre_statut ? 'active' : '' ?>"
    style="font-size:.78rem;padding:.3rem .8rem">
    Tous (<?= array_sum($compteurs) ?>)
  </a>
  <?php
  $cfg = [
    'brouillon' => ['bw',  '📝'],
    'envoyé'    => ['bi2', '📤'],
    'accepté'   => ['bk',  '✅'],
    'refusé'    => ['bd',  '❌'],
    'expiré'    => ['',    '⏰'],
  ];
  foreach ($cfg as $s => [$cls, $ico]): ?>
    <a href="devis.php?mois=<?= e($filtre_mois) ?>&statut=<?= urlencode($s) ?>"
      class="btn-out <?= $filtre_statut === $s ? 'active' : '' ?>"
      style="font-size:.78rem;padding:.3rem .8rem">
      <?= $ico ?> <?= ucfirst($s) ?> (<?= $compteurs[$s] ?>)
    </a>
  <?php endforeach; ?>
</div>

<!-- Tableau devis -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblDevis" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>N°</th>
            <th>Client</th>
            <th>Date</th>
            <th>Validité</th>
            <th>Articles</th>
            <th>Montant TTC</th>
            <th>Statut</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($liste as $d):
            $expire = !empty($d['validite']) && $d['validite'] < date('Y-m-d') && !in_array($d['statut'], ['accepté', 'refusé']);
          ?>
            <tr <?= $expire ? 'style="background:rgba(239,68,68,.03)"' : '' ?>>
              <td><code style="font-size:.75rem"><?= e($d['numero']) ?></code></td>
              <td>
                <strong style="font-size:.84rem"><?= e($d['client']) ?></strong>
                <?php if ($d['telephone']): ?>
                  <div style="font-size:.72rem;color:var(--muted)"><?= e($d['telephone']) ?></div>
                <?php endif; ?>
              </td>
              <td style="font-size:.78rem"><?= fdate($d['date_devis']) ?></td>
              <td style="font-size:.78rem">
                <?php if ($d['validite']): ?>
                  <span style="color:<?= $expire ? '#EF4444' : 'inherit' ?>">
                    <?= fdate($d['validite']) ?>
                    <?= $expire ? '<br><span style="font-size:.7rem;color:#EF4444">Expiré</span>' : '' ?>
                  </span>
                <?php else: ?><span style="color:var(--muted)">—</span>
                <?php endif; ?>
              </td>
              <td><span class="bcm"><?= $d['nb_lignes'] ?> art.</span></td>
              <td><strong><?= fmtMontant($d['montant_ttc']) ?></strong></td>
              <td><?= badgeDevis($d['statut']) ?></td>
              <td>
                <div style="display:flex;gap:3px;flex-wrap:nowrap">
                  <!-- Modifier -->
                  <button class="btn btn-sm btn-outline-primary py-0" title="Modifier"
                    onclick="chargerDevis(<?= $d['id'] ?>)">
                    <i class="bi bi-pencil"></i>
                  </button>

                  <!-- Changer statut -->
                  <div class="dropdown">
                    <button class="btn btn-sm btn-outline-secondary py-0 dropdown-toggle" type="button"
                      data-bs-toggle="dropdown" title="Statut">
                      <i class="bi bi-arrow-repeat"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end" style="font-size:.82rem;min-width:140px">
                      <?php foreach (['brouillon', 'envoyé', 'accepté', 'refusé', 'expiré'] as $ns): if ($ns === $d['statut']) continue; ?>
                        <li>
                          <form method="POST" style="display:inline">
                            <input type="hidden" name="action" value="statut">
                            <input type="hidden" name="id" value="<?= $d['id'] ?>">
                            <input type="hidden" name="statut" value="<?= $ns ?>">
                            <button type="submit" class="dropdown-item">
                              <?= $cfg[$ns][1] ?? '' ?> <?= ucfirst($ns) ?>
                            </button>
                          </form>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  </div>

                  <!-- Imprimer -->
                  <a href="devis.php?print=<?= $d['id'] ?>" target="_blank"
                    class="btn btn-sm btn-outline-secondary py-0" title="Imprimer">
                    <i class="bi bi-printer"></i>
                  </a>

                  <!-- Convertir en vente -->
                  <?php if ($d['statut'] === 'accepté'): ?>
                    <form method="POST" style="display:inline"
                      onsubmit="return confirm('Convertir ce devis en vente ?')">
                      <input type="hidden" name="action" value="convertir">
                      <input type="hidden" name="id" value="<?= $d['id'] ?>">
                      <button class="btn btn-sm btn-success py-0" title="Convertir en vente">
                        <i class="bi bi-arrow-right-circle-fill"></i>
                      </button>
                    </form>
                  <?php endif; ?>

                  <!-- Supprimer -->
                  <?php if (in_array($d['statut'], ['brouillon', 'refusé', 'expiré'])): ?>
                    <form method="POST" style="display:inline"
                      onsubmit="return confirm('Supprimer ce devis ?')">
                      <input type="hidden" name="action" value="supprimer">
                      <input type="hidden" name="id" value="<?= $d['id'] ?>">
                      <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer">
                        <i class="bi bi-trash"></i>
                      </button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL DEVIS ══ -->
<div class="modal fade" id="modalDevis" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-xl">
    <div class="modal-content">
      <form method="POST" id="formDevis">
        <input type="hidden" name="action" id="dvAction" value="creer">
        <input type="hidden" name="id" id="dvId" value="0">

        <div class="modal-header" style="background:var(--com-light)">
          <h5 class="modal-title" id="modalDevisTitre">
            <i class="bi bi-file-plus me-2" style="color:var(--com)"></i>Nouveau devis
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>

        <div class="modal-body">
          <div class="row g-3">

            <!-- Infos générales -->
            <div class="col-md-4">
              <label class="fl-label">Client *</label>
              <select name="client_id" id="dvClient" class="form-select" required>
                <option value="">-- Sélectionner --</option>
                <?php foreach ($clients as $c): ?>
                  <option value="<?= $c['id'] ?>"><?= e($c['nom']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-2">
              <label class="fl-label">Date devis</label>
              <input type="date" name="date_devis" id="dvDate" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>
            <div class="col-md-2">
              <label class="fl-label">Validité jusqu'au</label>
              <input type="date" name="validite" id="dvValidite" class="form-control"
                value="<?= date('Y-m-d', strtotime('+30 days')) ?>">
            </div>
            <div class="col-md-2">
              <label class="fl-label">TVA (%)</label>
              <input type="number" name="tva" id="dvTVA" class="form-control"
                value="<?= TVA_TAUX ?>" min="0" step="0.01"
                onchange="recalculerDevis()">
            </div>
            <div class="col-md-2">
              <label class="fl-label">Notes</label>
              <input type="text" name="notes" id="dvNotes" class="form-control" placeholder="Conditions, remarques…">
            </div>

            <!-- Articles -->
            <div class="col-12">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem;border-bottom:1px solid var(--com-light);padding-bottom:.3rem">
                <span style="font-size:.75rem;font-weight:600;color:var(--com);text-transform:uppercase;letter-spacing:.07em">
                  📦 Articles du devis
                </span>
                <button type="button" class="btn-com" style="font-size:.75rem;padding:.25rem .7rem"
                  onclick="ajouterLigne()">
                  <i class="bi bi-plus-lg"></i> Ajouter article
                </button>
              </div>
              <div style="display:grid;grid-template-columns:3fr 1fr 1.2fr 1fr 1.2fr 32px;gap:6px;font-size:.71rem;font-weight:500;color:var(--muted);text-transform:uppercase;padding:0 4px;margin-bottom:4px">
                <span>Produit / Service</span><span>Quantité</span><span>Prix unit. FCFA</span><span>Remise %</span><span>Montant HT</span><span></span>
              </div>
              <div id="lignesDevis"></div>
              <div id="msgVide" style="text-align:center;padding:1rem;color:var(--muted);font-size:.83rem;border:2px dashed var(--border);border-radius:8px">
                <i class="bi bi-file-text me-1"></i>Aucun article. Cliquez sur "+ Ajouter article"
              </div>
            </div>

            <!-- Totaux -->
            <div class="col-12">
              <div style="background:var(--com-light);border-radius:10px;padding:1rem">
                <div style="display:flex;justify-content:flex-end;gap:3rem;flex-wrap:wrap;font-size:.85rem">
                  <div style="text-align:right">
                    <div style="color:var(--muted);font-size:.74rem;text-transform:uppercase">Total HT</div>
                    <strong id="dvTotalHT">0 FCFA</strong>
                  </div>
                  <div style="text-align:right">
                    <div style="color:var(--muted);font-size:.74rem;text-transform:uppercase">TVA</div>
                    <strong id="dvTotalTVA">0 FCFA</strong>
                  </div>
                  <div style="text-align:right;background:var(--com);color:#fff;padding:.5rem 1.2rem;border-radius:8px;min-width:160px">
                    <div style="font-size:.71rem;opacity:.85;text-transform:uppercase">Total TTC</div>
                    <strong id="dvTotalTTC" style="font-size:1.15rem">0 FCFA</strong>
                  </div>
                </div>
              </div>
            </div>

          </div>
        </div>

        <div class="modal-footer">
          <div id="dvRecap" style="font-size:.78rem;color:var(--muted);flex:1"></div>
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-com">
            <i class="bi bi-check-lg me-1"></i> Enregistrer le devis
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ IMPRESSION DEVIS ══ -->
<?php
if (isset($_GET['print'])) {
  $pid  = (int)$_GET['print'];
  $stmt = $pdo->prepare("SELECT d.*,c.nom AS client_nom,c.adresse,c.telephone,c.email,c.ville FROM devis d JOIN clients c ON d.client_id=c.id WHERE d.id=?");
  $stmt->execute([$pid]);
  $dv   = $stmt->fetch();
  $det  = $pdo->prepare("SELECT dd.*,p.nom,p.code,p.unite FROM details_devis dd JOIN produits p ON dd.produit_id=p.id WHERE dd.devis_id=?");
  $det->execute([$pid]);
  $det  = $det->fetchAll();
  if ($dv): ?>
    <div id="printDevis" style="display:none">
      <div class="facture-preview" id="devisImprime">
        <div class="fact-header">
          <div>
            <div style="font-size:1.1rem;font-weight:700;color:var(--earth)"><?= APP_NAME ?? 'NZIP INDUSTRY GC' ?></div>
            <div style="font-size:.8rem;color:var(--muted);margin-top:3px">Cameroun &nbsp;·&nbsp; nzip.cm</div>
          </div>
          <div style="text-align:right">
            <div class="fact-title">DEVIS</div>
            <div class="fact-num">N° <?= e($dv['numero']) ?></div>
            <div style="font-size:.78rem;color:var(--muted);margin-top:3px">
              Date : <?= fdate($dv['date_devis']) ?><br>
              <?= $dv['validite'] ? 'Valable jusqu\'au : ' . fdate($dv['validite']) : '' ?>
            </div>
          </div>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:2rem;margin-bottom:1.5rem;font-size:.83rem">
          <div>
            <div style="font-size:.7rem;font-weight:600;color:var(--com);text-transform:uppercase;margin-bottom:.3rem">De</div>
            <strong>NZIP INDUSTRY GC</strong><br>
            <span style="color:var(--muted)">Cameroun</span>
          </div>
          <div>
            <div style="font-size:.7rem;font-weight:600;color:var(--com);text-transform:uppercase;margin-bottom:.3rem">À l'attention de</div>
            <strong><?= e($dv['client_nom']) ?></strong><br>
            <?php if ($dv['ville']): ?><span style="color:var(--muted)"><?= e($dv['ville']) ?></span><br><?php endif; ?>
            <?php if ($dv['telephone']): ?><span style="color:var(--muted)">+237 <?= e($dv['telephone']) ?></span><?php endif; ?>
          </div>
        </div>

        <table style="width:100%;border-collapse:collapse;font-size:.82rem;margin-bottom:1rem">
          <thead>
            <tr style="background:var(--com);color:#fff">
              <th style="padding:.5rem .7rem;text-align:left">#</th>
              <th style="padding:.5rem .7rem;text-align:left">Désignation</th>
              <th style="padding:.5rem .7rem;text-align:center">Qté</th>
              <th style="padding:.5rem .7rem;text-align:right">Prix unit.</th>
              <th style="padding:.5rem .7rem;text-align:center">Remise</th>
              <th style="padding:.5rem .7rem;text-align:right">Montant HT</th>
            </tr>
          </thead>
          <tbody>
            <?php $total_ht = 0;
            foreach ($det as $i => $l): $total_ht += $l['montant']; ?>
              <tr style="border-bottom:1px solid #F5F0EB;<?= $i % 2 ? 'background:#FAFAF9' : '' ?>">
                <td style="padding:.45rem .7rem"><?= $i + 1 ?></td>
                <td style="padding:.45rem .7rem"><strong><?= e($l['nom']) ?></strong></td>
                <td style="padding:.45rem .7rem;text-align:center"><?= fmt($l['quantite'], 2) ?> <?= e($l['unite']) ?></td>
                <td style="padding:.45rem .7rem;text-align:right"><?= fmtMontant($l['prix_unitaire']) ?></td>
                <td style="padding:.45rem .7rem;text-align:center"><?= $l['remise'] > 0 ? $l['remise'] . '%' : '—' ?></td>
                <td style="padding:.45rem .7rem;text-align:right;font-weight:600"><?= fmtMontant($l['montant']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <div class="fact-total">
          <div style="font-size:.78rem;opacity:.8">Total HT : <?= fmtMontant($total_ht) ?></div>
          <div style="font-size:.78rem;opacity:.8">TVA (<?= TVA_TAUX ?>%) : <?= fmtMontant(calculTVA($total_ht)) ?></div>
          <div style="font-size:1.3rem;font-weight:700;margin-top:.3rem">
            Total TTC : <?= fmtMontant($dv['montant_ttc']) ?>
          </div>
        </div>

        <div style="margin-top:2rem;padding-top:1rem;border-top:1px solid var(--border);font-size:.78rem;color:var(--muted);text-align:center">
          Ce devis est valable jusqu'au <?= fdate($dv['validite']) ?> · NZIP INDUSTRY GC
        </div>
      </div>
    </div>
    <script>
      document.addEventListener('DOMContentLoaded', function() {
        const div = document.getElementById('printDevis');
        if (div) {
          const w = window.open('', '_blank');
          w.document.write('<html><head><title>Devis <?= e($dv['numero']) ?></title><style>body{font-family:sans-serif;margin:2rem}table{width:100%;border-collapse:collapse}@media print{button{display:none}}</style></head><body>');
          w.document.write(div.innerHTML);
          w.document.write('<br><button onclick="window.print()" style="background:#0284C7;color:#fff;border:none;padding:.5rem 1.5rem;border-radius:6px;cursor:pointer;font-size:14px">🖨️ Imprimer</button>');
          w.document.write('</body></html>');
          w.document.close();
        }
      });
    </script>
  <?php endif; ?>
<?php } ?>

<script>
  $(document).ready(function() {
    $('#tblDevis').DataTable({
      order: [
        [2, 'desc']
      ]
    });
  });

  const PRODUITS_DEV = <?= json_encode(array_map(fn($p) => [
                          'id' => $p['id'],
                          'code' => $p['code'],
                          'nom' => $p['nom'],
                          'unite' => $p['unite'],
                          'prix' => (float)$p['prix_unitaire']
                        ], $produits)) ?>;

  let cptLigne = 0;

  function ajouterLigne(data = null) {
    cptLigne++;
    document.getElementById('msgVide').style.display = 'none';
    const div = document.createElement('div');
    div.id = 'ligne_' + cptLigne;
    div.style.cssText = 'display:grid;grid-template-columns:3fr 1fr 1.2fr 1fr 1.2fr 32px;gap:6px;align-items:center;background:#FAFAF9;border:1px solid var(--border);border-radius:8px;padding:.5rem .6rem;margin-bottom:.35rem';

    let opts = '<option value="">-- Produit --</option>';
    PRODUITS_DEV.forEach(p => {
      const sel = data && data.produit_id == p.id ? 'selected' : '';
      opts += `<option value="${p.id}" data-prix="${p.prix}" data-unite="${p.unite}" ${sel}>[${p.code}] ${p.nom}</option>`;
    });

    div.innerHTML = `
    <select name="prod_id[]" class="form-select form-select-sm" required
            onchange="syncPrixDev(this,${cptLigne})">${opts}</select>
    <input type="number" name="quantite[]"     id="dqte_${cptLigne}"  class="form-control form-control-sm"
           min="0.001" step="0.001" placeholder="0" value="${data?data.quantite:''}"
           oninput="calcLigneDev(${cptLigne})">
    <input type="number" name="prix_unitaire[]" id="dprix_${cptLigne}" class="form-control form-control-sm"
           min="0" step="1" placeholder="0" value="${data?data.prix_unitaire:''}"
           oninput="calcLigneDev(${cptLigne})">
    <div class="input-group input-group-sm">
      <input type="number" name="remise[]" id="drem_${cptLigne}" class="form-control form-control-sm"
             min="0" max="100" step="0.1" value="${data?data.remise:'0'}"
             oninput="calcLigneDev(${cptLigne})">
      <span class="input-group-text" style="font-size:.73rem">%</span>
    </div>
    <div id="dmt_${cptLigne}" style="font-size:.81rem;font-weight:600;color:var(--com);text-align:right;white-space:nowrap">0 FCFA</div>
    <button type="button" class="btn btn-sm btn-outline-danger py-0 px-1"
            onclick="suppLigne(${cptLigne})"><i class="bi bi-x-lg"></i></button>
  `;
    document.getElementById('lignesDevis').appendChild(div);
    if (data) {
      syncPrixDev(div.querySelector('select'), cptLigne);
      calcLigneDev(cptLigne);
    }
    recalculerDevis();
  }

  function syncPrixDev(sel, idx) {
    const opt = sel.options[sel.selectedIndex];
    const el = document.getElementById('dprix_' + idx);
    if (el && (!el.value || parseFloat(el.value) === 0) && opt.dataset.prix) {
      el.value = opt.dataset.prix;
    }
    calcLigneDev(idx);
  }

  function calcLigneDev(idx) {
    const qte = parseFloat(document.getElementById('dqte_' + idx)?.value) || 0;
    const prix = parseFloat(document.getElementById('dprix_' + idx)?.value) || 0;
    const rem = parseFloat(document.getElementById('drem_' + idx)?.value) || 0;
    const mt = qte * prix * (1 - rem / 100);
    const el = document.getElementById('dmt_' + idx);
    if (el) el.textContent = fmtFCFA(mt);
    recalculerDevis();
  }

  function recalculerDevis() {
    let ht = 0;
    document.querySelectorAll('[id^="dmt_"]').forEach(el => {
      const v = parseFloat(el.textContent.replace(/[\s]/g, '').replace('FCFA', '').replace(',', '.')) || 0;
      ht += v;
    });
    const tva = parseFloat(document.getElementById('dvTVA')?.value) || 0;
    const tva_mt = ht * tva / 100;
    const ttc = ht + tva_mt;
    document.getElementById('dvTotalHT').textContent = fmtFCFA(ht);
    document.getElementById('dvTotalTVA').textContent = fmtFCFA(tva_mt);
    document.getElementById('dvTotalTTC').textContent = fmtFCFA(ttc);
    const n = document.getElementById('lignesDevis').children.length;
    document.getElementById('dvRecap').textContent = n > 0 ? n + ' article(s) — Total : ' + fmtFCFA(ttc) : '';
  }

  function suppLigne(id) {
    document.getElementById('ligne_' + id)?.remove();
    if (!document.getElementById('lignesDevis').children.length)
      document.getElementById('msgVide').style.display = 'block';
    recalculerDevis();
  }

  function chargerDevis(id) {
    fetch('devis.php?ajax=get&id=' + id, {
        headers: {
          'X-Requested-With': 'XMLHttpRequest'
        }
      })
      .then(r => r.json()).then(d => {
        if (!d.success) {
          toastErr(d.message);
          return;
        }
        const dv = d.devis;
        document.getElementById('dvAction').value = 'modifier';
        document.getElementById('dvId').value = dv.id;
        document.getElementById('dvClient').value = dv.client_id;
        document.getElementById('dvDate').value = dv.date_devis;
        document.getElementById('dvValidite').value = dv.validite || '';
        document.getElementById('dvNotes').value = dv.notes || '';
        document.getElementById('modalDevisTitre').innerHTML =
          '<i class="bi bi-pencil me-2" style="color:var(--com)"></i>Modifier le devis';
        // Effacer et recharger lignes
        document.getElementById('lignesDevis').innerHTML = '';
        document.getElementById('msgVide').style.display = 'block';
        cptLigne = 0;
        dv.lignes.forEach(l => ajouterLigne(l));
        new bootstrap.Modal(document.getElementById('modalDevis')).show();
      });
  }

  // Reset modal à la fermeture
  document.getElementById('modalDevis').addEventListener('hidden.bs.modal', function() {
    document.getElementById('dvAction').value = 'creer';
    document.getElementById('dvId').value = '0';
    document.getElementById('modalDevisTitre').innerHTML =
      '<i class="bi bi-file-plus me-2" style="color:var(--com)"></i>Nouveau devis';
    document.querySelector('#formDevis').reset();
    document.getElementById('lignesDevis').innerHTML = '';
    document.getElementById('msgVide').style.display = 'block';
    cptLigne = 0;
    recalculerDevis();
  });
</script>

<?php pageClose(); ?>