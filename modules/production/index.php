<?php
require_once '_init.php';

// ── KPIs ─────────────────────────────────────────────────────
$today = date('Y-m-d');
$mois  = date('Y-m');

$nb_planifies   = (int)$pdo->query("SELECT COUNT(*) FROM productions WHERE statut='planifié'")->fetchColumn();
$nb_en_cours    = (int)$pdo->query("SELECT COUNT(*) FROM productions WHERE statut='en cours'")->fetchColumn();
$nb_termines_mois = (int)$pdo->prepare("SELECT COUNT(*) FROM productions WHERE statut='terminé' AND DATE_FORMAT(date_fin,'%Y-%m')=?")->execute([$mois])
    ? $pdo->query("SELECT COUNT(*) FROM productions WHERE statut='terminé' AND DATE_FORMAT(date_fin,'%Y-%m')='$mois'")->fetchColumn() : 0;
$nb_recettes    = (int)$pdo->query("SELECT COUNT(*) FROM recettes WHERE actif=1")->fetchColumn();

// Rendement moyen ce mois
$rdt = $pdo->prepare("SELECT AVG(qte_produite/NULLIF(qte_prevue,0)*100) FROM productions WHERE statut='terminé' AND DATE_FORMAT(date_debut,'%Y-%m')=?");
$rdt->execute([$mois]);
$rendement_mois = round((float)$rdt->fetchColumn(), 1);

// Quantité produite ce mois
$qte_prod = $pdo->prepare("SELECT COALESCE(SUM(qte_produite),0) FROM productions WHERE statut='terminé' AND DATE_FORMAT(date_debut,'%Y-%m')=?");
$qte_prod->execute([$mois]);
$total_produit_mois = (float)$qte_prod->fetchColumn();

// ── Ordres récents ────────────────────────────────────────────
$ordres_recents = $pdo->query("
    SELECT p.id, p.ordre_fabrication, r.nom AS recette,
           p.qte_prevue, p.qte_produite, p.statut,
           p.date_debut, p.date_fin,
           prod_fini.nom AS produit_fini, prod_fini.unite
    FROM productions p
    JOIN recettes r ON p.recette_id = r.id
    JOIN produits prod_fini ON r.produit_fini_id = prod_fini.id
    ORDER BY p.created_at DESC
    LIMIT 8
")->fetchAll();

// ── Graphique : productions 7 derniers jours ──────────────────
$prod_7j = $pdo->query("
    SELECT DATE(date_debut) AS jour,
           COUNT(*) AS nb,
           COALESCE(SUM(qte_produite),0) AS qte
    FROM productions
    WHERE date_debut >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(date_debut)
    ORDER BY jour ASC
")->fetchAll();

$labels_7j = []; $data_nb = []; $data_qte = [];
for ($i = 6; $i >= 0; $i--) {
    $j = date('Y-m-d', strtotime("-{$i} days"));
    $labels_7j[] = date('d/m', strtotime($j));
    $found = array_filter($prod_7j, fn($r) => $r['jour'] === $j);
    $found = array_values($found);
    $data_nb[]  = $found ? (int)$found[0]['nb']  : 0;
    $data_qte[] = $found ? (float)$found[0]['qte'] : 0;
}

// ── Graphique : répartition statuts ──────────────────────────
$statuts = $pdo->query("
    SELECT statut, COUNT(*) AS nb
    FROM productions
    GROUP BY statut
")->fetchAll();
$statut_labels = array_column($statuts, 'statut');
$statut_data   = array_map('intval', array_column($statuts, 'nb'));
$statut_colors = array_map(function($s) {
    return match($s) {
        'planifié'  => '#F59E0B',
        'en cours'  => '#3B82F6',
        'terminé'   => '#10B981',
        'annulé'    => '#EF4444',
        default     => '#9CA3AF',
    };
}, $statut_labels);

// ── Top recettes utilisées ────────────────────────────────────
$top_recettes = $pdo->query("
    SELECT r.nom, COUNT(p.id) AS nb_prod,
           COALESCE(SUM(p.qte_produite),0) AS total_produit,
           pf.unite
    FROM productions p
    JOIN recettes r ON p.recette_id = r.id
    JOIN produits pf ON r.produit_fini_id = pf.id
    WHERE p.statut = 'terminé'
    GROUP BY p.recette_id
    ORDER BY nb_prod DESC
    LIMIT 5
")->fetchAll();

// ── Alertes : ordres en retard ────────────────────────────────
$retards = $pdo->query("
    SELECT p.ordre_fabrication, r.nom AS recette,
           p.date_fin, p.statut,
           DATEDIFF(CURDATE(), p.date_fin) AS jours_retard
    FROM productions p
    JOIN recettes r ON p.recette_id = r.id
    WHERE p.statut IN ('planifié','en cours')
    AND p.date_fin < CURDATE()
    ORDER BY jours_retard DESC
    LIMIT 5
")->fetchAll();

pageOpen('Tableau de bord', 'Vue d\'ensemble de la production', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">⚙️ Production</div>
    <div class="page-sub">Tableau de bord — <?= date('F Y') ?></div>
  </div>
  <div class="d-flex gap-2">
    <a href="ordres.php?action=nouveau" class="btn-prod">
      <i class="bi bi-plus-lg"></i> Nouvel ordre
    </a>
    <a href="suivi.php" class="btn-out">
      <i class="bi bi-graph-up"></i> Suivi
    </a>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-4 col-xl-2">
    <div class="kpi">
      <i class="bi bi-clock" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?= $nb_planifies ?></div>
      <div class="kpi-lbl">Planifiés</div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="kpi">
      <i class="bi bi-gear-wide-connected" style="color:#3B82F6"></i>
      <div class="kpi-val" style="color:#3B82F6"><?= $nb_en_cours ?></div>
      <div class="kpi-lbl">En cours</div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="kpi">
      <i class="bi bi-check-circle-fill" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= $nb_termines_mois ?></div>
      <div class="kpi-lbl">Terminés (mois)</div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="kpi">
      <i class="bi bi-speedometer2" style="color:var(--prod)"></i>
      <div class="kpi-val" style="color:<?= $rendement_mois >= 90 ? '#10B981' : ($rendement_mois >= 70 ? '#F59E0B' : '#EF4444') ?>">
        <?= $rendement_mois ?>%
      </div>
      <div class="kpi-lbl">Rendement moyen</div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="kpi">
      <i class="bi bi-box-seam" style="color:var(--sp)"></i>
      <div class="kpi-val"><?= fmt($total_produit_mois, 1) ?></div>
      <div class="kpi-lbl">Qté produite (mois)</div>
    </div>
  </div>
  <div class="col-6 col-md-4 col-xl-2">
    <div class="kpi">
      <i class="bi bi-journal-text" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= $nb_recettes ?></div>
      <div class="kpi-lbl">Recettes actives</div>
    </div>
  </div>
</div>

<!-- ── Alertes retards ── -->
<?php if (!empty($retards)): ?>
<div class="flash-err mb-3">
  <i class="bi bi-exclamation-triangle-fill"></i>
  <strong><?= count($retards) ?> ordre(s) en retard !</strong>
  <?php foreach ($retards as $r): ?>
    &nbsp;·&nbsp; <a href="ordres.php" style="color:inherit;font-weight:600"><?= e($r['ordre_fabrication']) ?></a>
    (<?= $r['jours_retard'] ?> j de retard)
  <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

  <!-- Productions 7 jours -->
  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-bar-chart me-2" style="color:var(--prod)"></i>Activité — 7 derniers jours</span>
        <div class="d-flex gap-2">
          <span class="bpr">Ordres</span>
          <span class="bi2">Quantités</span>
        </div>
      </div>
      <div class="card-bd">
        <canvas id="chartActivite" height="120"></canvas>
      </div>
    </div>
  </div>

  <!-- Répartition statuts -->
  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-pie-chart me-2" style="color:var(--prod)"></i>Répartition statuts</span></div>
      <div class="card-bd d-flex flex-column align-items-center justify-content-center">
        <?php if (empty($statuts)): ?>
          <div style="color:var(--muted);font-size:.84rem;text-align:center">Aucune production enregistrée</div>
        <?php else: ?>
          <canvas id="chartStatuts" width="180" height="180"></canvas>
          <div class="mt-3 w-100">
            <?php foreach ($statuts as $i => $s): ?>
            <div style="display:flex;justify-content:space-between;font-size:.78rem;padding:.2rem 0">
              <span>
                <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:<?= $statut_colors[$i] ?>;margin-right:5px"></span>
                <?= ucfirst(e($s['statut'])) ?>
              </span>
              <strong><?= $s['nb'] ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- ── Ordres récents + Top recettes ── -->
<div class="row g-3">

  <!-- Ordres récents -->
  <div class="col-lg-8">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-list-check me-2"></i>Ordres récents</span>
        <a href="ordres.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <div class="table-responsive">
          <table class="table table-hover mb-0">
            <thead class="table-light">
              <tr>
                <th>N° OF</th><th>Recette</th><th>Produit</th>
                <th>Prévu</th><th>Produit</th><th>Rendement</th>
                <th>Statut</th><th></th>
              </tr>
            </thead>
            <tbody>
            <?php if (empty($ordres_recents)): ?>
              <tr><td colspan="8" class="text-center text-muted py-3">Aucun ordre enregistré</td></tr>
            <?php else: foreach ($ordres_recents as $o):
                $rdt = rendement($o['qte_produite'], $o['qte_prevue']);
                $rdt_color = $rdt >= 90 ? '#10B981' : ($rdt >= 70 ? '#F59E0B' : '#EF4444');
            ?>
              <tr>
                <td><code style="font-size:.75rem"><?= e($o['ordre_fabrication']) ?></code></td>
                <td style="max-width:120px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                  <?= e($o['recette']) ?>
                </td>
                <td><span class="bpr" style="font-size:.72rem"><?= e($o['produit_fini']) ?></span></td>
                <td><?= fmt($o['qte_prevue'], 1) ?> <?= e($o['unite']) ?></td>
                <td>
                  <?php if ($o['statut'] === 'terminé'): ?>
                    <strong style="color:#10B981"><?= fmt($o['qte_produite'], 1) ?></strong>
                  <?php elseif ($o['statut'] === 'en cours'): ?>
                    <span style="color:#3B82F6"><?= fmt($o['qte_produite'], 1) ?>…</span>
                  <?php else: ?>
                    <span style="color:var(--muted)">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ($o['statut'] === 'terminé'): ?>
                    <div style="display:flex;align-items:center;gap:5px">
                      <div class="prog-bar" style="width:60px">
                        <div class="prog-fill" style="width:<?= min(100,$rdt) ?>%;background:<?= $rdt_color ?>"></div>
                      </div>
                      <span style="font-size:.75rem;color:<?= $rdt_color ?>;font-weight:600"><?= $rdt ?>%</span>
                    </div>
                  <?php else: ?>
                    <span style="color:var(--muted);font-size:.75rem">—</span>
                  <?php endif; ?>
                </td>
                <td><?= badgeStatut($o['statut']) ?></td>
                <td>
                  <a href="suivi.php?id=<?= $o['id'] ?>" class="btn btn-sm btn-outline-secondary py-0" title="Voir détail">
                    <i class="bi bi-eye"></i>
                  </a>
                </td>
              </tr>
            <?php endforeach; endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <!-- Top recettes -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-trophy me-2 text-warning"></i>Top recettes</span></div>
      <div class="card-bd p-0">
        <?php if (empty($top_recettes)): ?>
          <div style="padding:1.2rem;text-align:center;color:var(--muted);font-size:.84rem">
            Aucune production terminée
          </div>
        <?php else: foreach ($top_recettes as $i => $r): ?>
          <div style="display:flex;align-items:center;gap:10px;padding:.65rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="width:24px;height:24px;min-width:24px;background:var(--prod-light);color:var(--prod);border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:.75rem;font-weight:700">
              <?= $i + 1 ?>
            </div>
            <div style="flex:1;min-width:0">
              <div style="font-size:.82rem;font-weight:500;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($r['nom']) ?></div>
              <div style="font-size:.72rem;color:var(--muted)"><?= $r['nb_prod'] ?> production(s)</div>
            </div>
            <div style="text-align:right;white-space:nowrap">
              <div style="font-size:.82rem;font-weight:600;color:var(--prod)"><?= fmt($r['total_produit'], 1) ?></div>
              <div style="font-size:.7rem;color:var(--muted)"><?= e($r['unite']) ?></div>
            </div>
          </div>
        <?php endforeach; endif; ?>
        <div style="padding:.6rem 1rem;text-align:center">
          <a href="recettes.php" style="font-size:.78rem;color:var(--prod);text-decoration:none">
            Gérer les recettes <i class="bi bi-arrow-right"></i>
          </a>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ── Scripts Chart.js ── -->
<script>
document.addEventListener('DOMContentLoaded', () => {

    // Graphique activité 7 jours
    const ctx1 = document.getElementById('chartActivite').getContext('2d');
    new Chart(ctx1, {
        data: {
            labels: <?= json_encode($labels_7j) ?>,
            datasets: [
                {
                    type: 'bar',
                    label: 'Ordres',
                    data: <?= json_encode($data_nb) ?>,
                    backgroundColor: 'rgba(124,58,237,.2)',
                    borderColor: '#7C3AED',
                    borderWidth: 2,
                    borderRadius: 6,
                    yAxisID: 'y',
                },
                {
                    type: 'line',
                    label: 'Quantité produite',
                    data: <?= json_encode($data_qte) ?>,
                    borderColor: '#C8571B',
                    backgroundColor: 'rgba(200,87,27,.08)',
                    borderWidth: 2,
                    pointRadius: 4,
                    pointBackgroundColor: '#C8571B',
                    fill: true,
                    tension: 0.4,
                    yAxisID: 'y1',
                }
            ]
        },
        options: {
            responsive: true,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { position: 'top', labels: { font: { size: 11 } } } },
            scales: {
                y:  { beginAtZero:true, position:'left',  ticks:{ font:{size:11}, stepSize:1 }, grid:{ color:'rgba(0,0,0,.04)' } },
                y1: { beginAtZero:true, position:'right', ticks:{ font:{size:11} }, grid:{ drawOnChartArea:false } },
                x:  { grid:{ display:false }, ticks:{ font:{size:11} } }
            }
        }
    });

    <?php if (!empty($statuts)): ?>
    // Graphique répartition statuts
    const ctx2 = document.getElementById('chartStatuts').getContext('2d');
    new Chart(ctx2, {
        type: 'doughnut',
        data: {
            labels: <?= json_encode($statut_labels) ?>,
            datasets: [{
                data: <?= json_encode($statut_data) ?>,
                backgroundColor: <?= json_encode($statut_colors) ?>,
                borderWidth: 2,
                borderColor: '#fff',
                hoverOffset: 6,
            }]
        },
        options: {
            responsive: false,
            cutout: '65%',
            plugins: {
                legend: { display: false },
                tooltip: { callbacks: { label: ctx => ' ' + ctx.label + ' : ' + ctx.parsed } }
            }
        }
    });
    <?php endif; ?>
});
</script>

<?php pageClose(); ?>
