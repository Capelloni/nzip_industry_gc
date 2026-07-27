<?php
require_once '_init.php';

// ── AJAX : évolution du prix d'un produit (pour graphique) ──────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'evolution') {
    $produit_id = (int)($_GET['produit_id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT hp.prix, hp.date_prix, f.nom AS fournisseur
        FROM historique_prix hp
        JOIN fournisseurs f ON hp.fournisseur_id = f.id
        WHERE hp.produit_id = ?
        ORDER BY hp.date_prix ASC
    ");
    $stmt->execute([$produit_id]);
    jsonOk('OK', ['historique' => $stmt->fetchAll()]);
}

// ── Filtres ───────────────────────────────────────────────────
$filtre_produit     = (int)($_GET['produit_id'] ?? 0);
$filtre_fournisseur = (int)($_GET['fournisseur_id'] ?? 0);

$sql = "
    SELECT hp.*, p.nom AS produit_nom, p.code AS produit_code, p.unite,
           f.nom AS fournisseur_nom
    FROM historique_prix hp
    JOIN produits p ON hp.produit_id = p.id
    JOIN fournisseurs f ON hp.fournisseur_id = f.id
    WHERE 1=1
";
$params = [];
if ($filtre_produit)     { $sql .= " AND hp.produit_id = ?";     $params[] = $filtre_produit; }
if ($filtre_fournisseur) { $sql .= " AND hp.fournisseur_id = ?"; $params[] = $filtre_fournisseur; }
$sql .= " ORDER BY hp.date_prix DESC, hp.id DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$historique = $stmt->fetchAll();

// ── Synthèse par produit : dernier prix, min, max, moyenne ─────
$synthese = $pdo->query("
    SELECT p.id, p.code, p.nom, p.unite,
           COUNT(hp.id) AS nb_achats,
           MIN(hp.prix) AS prix_min,
           MAX(hp.prix) AS prix_max,
           AVG(hp.prix) AS prix_moyen,
           (SELECT hp2.prix FROM historique_prix hp2 WHERE hp2.produit_id = p.id ORDER BY hp2.date_prix DESC, hp2.id DESC LIMIT 1) AS dernier_prix,
           (SELECT f2.nom FROM historique_prix hp2 JOIN fournisseurs f2 ON hp2.fournisseur_id=f2.id WHERE hp2.produit_id = p.id ORDER BY hp2.date_prix DESC, hp2.id DESC LIMIT 1) AS dernier_fournisseur
    FROM produits p
    JOIN historique_prix hp ON hp.produit_id = p.id
    GROUP BY p.id
    ORDER BY p.nom
")->fetchAll();

$produits     = $pdo->query("SELECT id, code, nom FROM produits WHERE actif=1 ORDER BY nom")->fetchAll();
$fournisseurs = $pdo->query("SELECT id, code, nom FROM fournisseurs WHERE actif=1 ORDER BY nom")->fetchAll();

pageOpen('Historique des prix', 'Suivi et comparaison des prix fournisseurs', 'historique_prix');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📈 Historique des prix</div>
    <div class="page-sub"><?= count($synthese) ?> produit(s) avec historique d'achat</div>
  </div>
</div>

<!-- ── Synthèse par produit ── -->
<div class="card-n mb-3">
  <div class="card-hd"><span><i class="bi bi-graph-up-arrow me-2" style="color:var(--ach)"></i>Synthèse par produit</span></div>
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblSynthese" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Produit</th><th>Dernier prix</th><th>Dernier fournisseur</th>
            <th>Prix min</th><th>Prix max</th><th>Prix moyen</th><th>Nb achats</th><th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($synthese as $s):
            $variation = $s['prix_max'] > 0 ? round((($s['dernier_prix'] - $s['prix_min']) / $s['prix_min']) * 100, 1) : 0;
        ?>
          <tr>
            <td style="font-weight:500"><?= e($s['nom']) ?> <span style="color:var(--muted);font-size:.74rem">(<?= e($s['unite']) ?>)</span></td>
            <td><strong style="color:var(--ach)"><?= fmtMontant($s['dernier_prix']) ?></strong></td>
            <td style="font-size:.82rem"><?= e($s['dernier_fournisseur']) ?></td>
            <td style="font-size:.82rem;color:#10B981"><?= fmtMontant($s['prix_min']) ?></td>
            <td style="font-size:.82rem;color:#EF4444"><?= fmtMontant($s['prix_max']) ?></td>
            <td style="font-size:.82rem"><?= fmtMontant($s['prix_moyen']) ?></td>
            <td><span class="bfn"><?= $s['nb_achats'] ?></span></td>
            <td>
              <button class="btn btn-sm btn-outline-secondary py-0" title="Voir courbe" onclick="voirCourbe(<?= $s['id'] ?>,'<?= e($s['nom']) ?>')">
                <i class="bi bi-graph-up"></i>
              </button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ── Filtres historique détaillé ── -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-4">
        <label class="fl-label">Produit</label>
        <select name="produit_id" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="0">-- Tous les produits --</option>
          <?php foreach ($produits as $p): ?>
          <option value="<?= $p['id'] ?>" <?= $filtre_produit===$p['id']?'selected':'' ?>>[<?= e($p['code']) ?>] <?= e($p['nom']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="fl-label">Fournisseur</label>
        <select name="fournisseur_id" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="0">-- Tous les fournisseurs --</option>
          <?php foreach ($fournisseurs as $f): ?>
          <option value="<?= $f['id'] ?>" <?= $filtre_fournisseur===$f['id']?'selected':'' ?>>[<?= e($f['code']) ?>] <?= e($f['nom']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <?php if ($filtre_produit || $filtre_fournisseur): ?>
        <a href="historique_prix.php" class="btn-out w-100" style="justify-content:center;font-size:.8rem">
          <i class="bi bi-x-circle"></i> Effacer
        </a>
        <?php endif; ?>
      </div>
    </form>
  </div>
</div>

<!-- ── Tableau historique détaillé ── -->
<div class="card-n">
  <div class="card-hd"><span><i class="bi bi-list-ul me-2"></i>Historique détaillé (200 derniers enregistrements)</span></div>
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblHistorique" class="table table-hover mb-0">
        <thead class="table-light">
          <tr><th>Date</th><th>Produit</th><th>Fournisseur</th><th>Prix</th></tr>
        </thead>
        <tbody>
        <?php foreach ($historique as $h): ?>
          <tr>
            <td style="font-size:.78rem"><?= fdate($h['date_prix']) ?></td>
            <td style="font-size:.84rem"><?= e($h['produit_nom']) ?> <span style="color:var(--muted);font-size:.72rem">(<?= e($h['unite']) ?>)</span></td>
            <td style="font-size:.84rem"><?= e($h['fournisseur_nom']) ?></td>
            <td><strong style="color:var(--ach)"><?= fmtMontant($h['prix']) ?></strong></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL COURBE ══ -->
<div class="modal fade" id="modalCourbe" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--ach-light)">
        <h5 class="modal-title" id="courbeTitre">Évolution du prix</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <canvas id="chartCourbe" height="120"></canvas>
        <div id="courbeVide" style="display:none;text-align:center;padding:2rem;color:var(--muted)">Aucune donnée disponible</div>
      </div>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    $('#tblSynthese').DataTable({ order:[[0,'asc']] });
    $('#tblHistorique').DataTable({ order:[[0,'desc']] });
});

let chartCourbeInstance = null;

function voirCourbe(produitId, nomProduit) {
    document.getElementById('courbeTitre').textContent = '📈 Évolution du prix — ' + nomProduit;
    document.getElementById('courbeVide').style.display = 'none';
    new bootstrap.Modal(document.getElementById('modalCourbe')).show();

    fetch('historique_prix.php?ajax=evolution&produit_id=' + produitId, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
    .then(r => r.json()).then(d => {
        if (!d.success || d.historique.length === 0) {
            document.getElementById('courbeVide').style.display = 'block';
            document.getElementById('chartCourbe').style.display = 'none';
            return;
        }
        document.getElementById('chartCourbe').style.display = 'block';

        const labels = d.historique.map(h => h.date_prix);
        const prix   = d.historique.map(h => parseFloat(h.prix));
        const fourns = d.historique.map(h => h.fournisseur);

        if (chartCourbeInstance) chartCourbeInstance.destroy();

        chartCourbeInstance = new Chart(document.getElementById('chartCourbe').getContext('2d'), {
            type: 'line',
            data: {
                labels: labels,
                datasets: [{
                    label: 'Prix (FCFA)',
                    data: prix,
                    borderColor: '#0F766E',
                    backgroundColor: 'rgba(15,118,110,.1)',
                    tension: 0.25,
                    fill: true,
                    pointRadius: 4,
                    pointBackgroundColor: '#0F766E'
                }]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            afterLabel: ctx => 'Fournisseur : ' + fourns[ctx.dataIndex],
                            label: ctx => ' ' + new Intl.NumberFormat('fr-FR').format(ctx.parsed.y) + ' FCFA'
                        }
                    }
                },
                scales: {
                    y: { beginAtZero: false, ticks: { font: { size: 11 } }, grid: { color: 'rgba(0,0,0,.04)' } },
                    x: { grid: { display: false }, ticks: { font: { size: 11 } } }
                }
            }
        });
    });
}
</script>

<?php pageClose(); ?>