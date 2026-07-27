<?php
require_once '_init.php';

// ── Filtres ───────────────────────────────────────────────────
$filtre_mois  = $_GET['mois']      ?? date('Y-m');
$filtre_annee = $_GET['annee']     ?? date('Y');
$vue          = $_GET['vue']       ?? 'mois'; // mois | annee

$date_d = $vue === 'annee' ? "$filtre_annee-01-01" : "$filtre_mois-01";
$date_f = $vue === 'annee' ? "$filtre_annee-12-31" : date('Y-m-t', strtotime($date_d));

// ── Stats globales période ────────────────────────────────────
$global = $pdo->prepare("
    SELECT
        COUNT(*)                                                         AS total_ofs,
        COALESCE(SUM(qte_prevue),0)                                      AS total_prevu,
        COALESCE(SUM(CASE WHEN statut='terminé' THEN qte_produite END),0)AS total_produit,
        COALESCE(SUM(CASE WHEN statut='terminé' THEN qte_pertes   END),0)AS total_pertes,
        COALESCE(AVG(CASE WHEN statut='terminé' AND qte_prevue>0
                     THEN qte_produite/qte_prevue*100 END),0)            AS rdt_moyen,
        COALESCE(MAX(CASE WHEN statut='terminé' AND qte_prevue>0
                     THEN qte_produite/qte_prevue*100 END),0)            AS rdt_max,
        COALESCE(MIN(CASE WHEN statut='terminé' AND qte_prevue>0
                     THEN qte_produite/qte_prevue*100 END),0)            AS rdt_min,
        SUM(statut='terminé')                                            AS nb_termines,
        SUM(statut='annulé')                                             AS nb_annules
    FROM productions
    WHERE date_debut BETWEEN ? AND ?
");
$global->execute([$date_d, $date_f]);
$g = $global->fetch();

$taux_pertes = $g['total_produit'] > 0
    ? round($g['total_pertes'] / ($g['total_produit'] + $g['total_pertes']) * 100, 2)
    : 0;

// ── Rendement par recette ─────────────────────────────────────
$par_recette = $pdo->prepare("
    SELECT r.nom AS recette, pf.nom AS produit, pf.unite,
           COUNT(p.id)                                          AS nb_ofs,
           COALESCE(SUM(p.qte_prevue),0)                       AS total_prevu,
           COALESCE(SUM(p.qte_produite),0)                     AS total_produit,
           COALESCE(SUM(p.qte_pertes),0)                       AS total_pertes,
           ROUND(AVG(p.qte_produite/NULLIF(p.qte_prevue,0)*100),2) AS rdt_moyen,
           ROUND(MAX(p.qte_produite/NULLIF(p.qte_prevue,0)*100),2) AS rdt_max,
           ROUND(MIN(p.qte_produite/NULLIF(p.qte_prevue,0)*100),2) AS rdt_min
    FROM productions p
    JOIN recettes r ON p.recette_id = r.id
    JOIN produits pf ON r.produit_fini_id = pf.id
    WHERE p.statut='terminé' AND p.date_debut BETWEEN ? AND ?
    GROUP BY p.recette_id
    ORDER BY rdt_moyen DESC
");
$par_recette->execute([$date_d, $date_f]);
$recettes_rdt = $par_recette->fetchAll();

// ── Évolution mensuelle (12 mois) ────────────────────────────
$evolution = $pdo->query("
    SELECT DATE_FORMAT(date_debut,'%Y-%m') AS mois,
           ROUND(AVG(qte_produite/NULLIF(qte_prevue,0)*100),1) AS rdt,
           COALESCE(SUM(qte_produite),0)                        AS produit,
           COALESCE(SUM(qte_pertes),0)                          AS pertes,
           COUNT(*)                                             AS nb
    FROM productions
    WHERE statut='terminé' AND date_debut >= DATE_SUB(CURDATE(), INTERVAL 11 MONTH)
    GROUP BY DATE_FORMAT(date_debut,'%Y-%m')
    ORDER BY mois ASC
")->fetchAll();

$ev_labels = []; $ev_rdt = []; $ev_prod = []; $ev_pertes = [];
foreach ($evolution as $e) {
    $ev_labels[] = date('M y', strtotime($e['mois'].'-01'));
    $ev_rdt[]    = (float)$e['rdt'];
    $ev_prod[]   = (float)$e['produit'];
    $ev_pertes[] = (float)$e['pertes'];
}

// ── Top pertes par recette ────────────────────────────────────
$top_pertes = $pdo->prepare("
    SELECT r.nom AS recette, pf.unite,
           COALESCE(SUM(p.qte_pertes),0)  AS total_pertes,
           COALESCE(SUM(p.qte_produite),0) AS total_produit,
           ROUND(SUM(p.qte_pertes)/NULLIF(SUM(p.qte_produite+p.qte_pertes),0)*100,2) AS taux_perte
    FROM productions p
    JOIN recettes r ON p.recette_id = r.id
    JOIN produits pf ON r.produit_fini_id = pf.id
    WHERE p.statut='terminé' AND p.date_debut BETWEEN ? AND ?
    AND p.qte_pertes > 0
    GROUP BY p.recette_id
    ORDER BY total_pertes DESC
    LIMIT 5
");
$top_pertes->execute([$date_d, $date_f]);
$top_pertes = $top_pertes->fetchAll();

// ── Distribution rendements (tranches) ───────────────────────
$dist = $pdo->prepare("
    SELECT
        SUM(CASE WHEN qte_produite/NULLIF(qte_prevue,0)*100 >= 95 THEN 1 ELSE 0 END) AS excellent,
        SUM(CASE WHEN qte_produite/NULLIF(qte_prevue,0)*100 >= 85
                  AND qte_produite/NULLIF(qte_prevue,0)*100 < 95 THEN 1 ELSE 0 END)  AS bon,
        SUM(CASE WHEN qte_produite/NULLIF(qte_prevue,0)*100 >= 70
                  AND qte_produite/NULLIF(qte_prevue,0)*100 < 85 THEN 1 ELSE 0 END)  AS moyen,
        SUM(CASE WHEN qte_produite/NULLIF(qte_prevue,0)*100 < 70  THEN 1 ELSE 0 END) AS faible
    FROM productions
    WHERE statut='terminé' AND date_debut BETWEEN ? AND ?
");
$dist->execute([$date_d, $date_f]);
$dist = $dist->fetch();

pageOpen('Pertes & Rendement', 'Analyse des performances de production', 'rendement');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📈 Pertes & Rendement</div>
    <div class="page-sub">
      Analyse <?= $vue==='annee' ? "annuelle $filtre_annee" : "mensuelle — ".date('F Y', strtotime($filtre_mois.'-01')) ?>
    </div>
  </div>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="d-flex gap-3 align-items-end flex-wrap">
      <div>
        <label class="fl-label">Vue</label>
        <div class="d-flex gap-1">
          <a href="?vue=mois&mois=<?= e($filtre_mois) ?>"
             class="btn-<?= $vue==='mois'?'prod':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
            Par mois
          </a>
          <a href="?vue=annee&annee=<?= e($filtre_annee) ?>"
             class="btn-<?= $vue==='annee'?'prod':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
            Par année
          </a>
        </div>
      </div>
      <?php if ($vue === 'mois'): ?>
      <div>
        <label class="fl-label">Mois</label>
        <input type="month" name="mois" class="form-control form-control-sm"
               value="<?= e($filtre_mois) ?>" onchange="this.form.submit()">
        <input type="hidden" name="vue" value="mois">
      </div>
      <?php else: ?>
      <div>
        <label class="fl-label">Année</label>
        <select name="annee" class="form-select form-select-sm" onchange="this.form.submit()">
          <?php for ($y = date('Y'); $y >= date('Y')-3; $y--): ?>
          <option value="<?=$y?>" <?=$filtre_annee==$y?'selected':''?>><?=$y?></option>
          <?php endfor; ?>
        </select>
        <input type="hidden" name="vue" value="annee">
      </div>
      <?php endif; ?>
    </form>
  </div>
</div>

<!-- KPIs principaux -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-speedometer2" style="color:var(--prod)"></i>
      <?php $rc = round($g['rdt_moyen'],1); $rcol = $rc>=90?'#10B981':($rc>=70?'#F59E0B':'#EF4444'); ?>
      <div class="kpi-val" style="color:<?=$rcol?>"><?=$rc?>%</div>
      <div class="kpi-lbl">Rendement moyen</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-up-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= round($g['rdt_max'],1) ?>%</div>
      <div class="kpi-lbl">Meilleur rendement</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-down-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:#EF4444"><?= round($g['rdt_min'],1) ?>%</div>
      <div class="kpi-lbl">Pire rendement</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-trash" style="color:#D97706"></i>
      <div class="kpi-val" style="color:#D97706"><?= fmt($g['total_pertes'],2) ?></div>
      <div class="kpi-lbl">Total pertes (kg)</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-box-seam" style="color:var(--sp)"></i>
      <div class="kpi-val"><?= fmt($g['total_produit'],2) ?></div>
      <div class="kpi-lbl">Total produit</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-percent" style="color:#7C3AED"></i>
      <div class="kpi-val" style="color:<?=$taux_pertes>5?'#EF4444':($taux_pertes>2?'#F59E0B':'#10B981')?>">
        <?= $taux_pertes ?>%
      </div>
      <div class="kpi-lbl">Taux de pertes</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-check-circle" style="color:#3B82F6"></i>
      <div class="kpi-val"><?= (int)$g['nb_termines'] ?></div>
      <div class="kpi-lbl">OFs terminés</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-x-circle" style="color:#9CA3AF"></i>
      <div class="kpi-val" style="color:#9CA3AF"><?= (int)$g['nb_annules'] ?></div>
      <div class="kpi-lbl">OFs annulés</div>
    </div>
  </div>

</div>

<!-- Graphiques -->
<div class="row g-3 mb-4">

  <!-- Évolution 12 mois -->
  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-graph-up me-2" style="color:var(--prod)"></i>Évolution sur 12 mois</span>
        <div class="d-flex gap-1">
          <span class="bpr">Rendement</span>
          <span class="bk">Production</span>
          <span class="bd">Pertes</span>
        </div>
      </div>
      <div class="card-bd">
        <?php if (empty($evolution)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted)">Pas encore de données</div>
        <?php else: ?>
          <canvas id="chartEvolution" height="130"></canvas>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Distribution rendements -->
  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-bar-chart-steps me-2" style="color:var(--prod)"></i>Distribution</span></div>
      <div class="card-bd">
        <?php
        $distrib = [
            ['Excellent ≥ 95%',  (int)$dist['excellent'], '#10B981'],
            ['Bon 85–94%',       (int)$dist['bon'],       '#3B82F6'],
            ['Moyen 70–84%',     (int)$dist['moyen'],     '#F59E0B'],
            ['Faible < 70%',     (int)$dist['faible'],    '#EF4444'],
        ];
        $total_d = max(1, array_sum(array_column($distrib, 1)));
        foreach ($distrib as [$label, $nb, $color]):
            $pct = round($nb / $total_d * 100);
        ?>
        <div style="margin-bottom:.75rem">
          <div style="display:flex;justify-content:space-between;font-size:.8rem;margin-bottom:3px">
            <span><?= $label ?></span>
            <span style="font-weight:600;color:<?=$color?>"><?=$nb?> OF (<?=$pct?>%)</span>
          </div>
          <div class="prog-bar">
            <div class="prog-fill" style="width:<?=$pct?>%;background:<?=$color?>"></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

</div>

<!-- Rendement par recette + Top pertes -->
<div class="row g-3 mb-4">

  <!-- Par recette -->
  <div class="col-lg-7">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-journal-text me-2"></i>Rendement par recette</span></div>
      <div class="card-bd p-0">
        <?php if (empty($recettes_rdt)): ?>
          <div style="padding:1.5rem;text-align:center;color:var(--muted);font-size:.84rem">
            Aucune production terminée sur cette période
          </div>
        <?php else: ?>
        <table class="table table-sm mb-0">
          <thead class="table-light">
            <tr>
              <th>Recette</th><th>OFs</th><th>Prévu</th>
              <th>Produit</th><th>Pertes</th>
              <th>Rdt min</th><th>Rdt moy</th><th>Rdt max</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($recettes_rdt as $r):
            $rc  = (float)$r['rdt_moyen'];
            $rcl = $rc>=90?'#10B981':($rc>=70?'#F59E0B':'#EF4444');
          ?>
            <tr>
              <td>
                <strong style="font-size:.82rem"><?= e($r['recette']) ?></strong><br>
                <span class="bpr" style="font-size:.7rem"><?= e($r['produit']) ?></span>
              </td>
              <td><?= $r['nb_ofs'] ?></td>
              <td><?= fmt($r['total_prevu'],1) ?> <?= e($r['unite']) ?></td>
              <td><strong><?= fmt($r['total_produit'],1) ?></strong></td>
              <td style="color:#EF4444"><?= fmt($r['total_pertes'],2) ?></td>
              <td style="font-size:.8rem;color:#EF4444"><?= $r['rdt_min'] ?>%</td>
              <td>
                <div style="display:flex;align-items:center;gap:4px">
                  <div class="prog-bar" style="width:50px">
                    <div class="prog-fill" style="width:<?= min(100,$rc) ?>%;background:<?=$rcl?>"></div>
                  </div>
                  <strong style="color:<?=$rcl?>;font-size:.82rem"><?= $rc ?>%</strong>
                </div>
              </td>
              <td style="font-size:.8rem;color:#10B981"><?= $r['rdt_max'] ?>%</td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Top pertes -->
  <div class="col-lg-5">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-trash me-2 text-danger"></i>Top pertes par recette</span></div>
      <div class="card-bd p-0">
        <?php if (empty($top_pertes)): ?>
          <div style="padding:1.5rem;text-align:center;color:#10B981;font-size:.84rem">
            <i class="bi bi-check-circle-fill me-1"></i>Aucune perte enregistrée 🎉
          </div>
        <?php else: foreach ($top_pertes as $i => $t):
            $tp_col = $t['taux_perte']>10?'#EF4444':($t['taux_perte']>5?'#F59E0B':'#D97706');
        ?>
          <div style="padding:.7rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:3px">
              <span style="font-size:.82rem;font-weight:500"><?= e($t['recette']) ?></span>
              <span style="font-size:.8rem;font-weight:700;color:<?=$tp_col?>"><?= $t['taux_perte'] ?>%</span>
            </div>
            <div style="display:flex;justify-content:space-between;font-size:.75rem;color:var(--muted)">
              <span>Pertes : <strong style="color:#EF4444"><?= fmt($t['total_pertes'],3) ?> <?= e($t['unite']) ?></strong></span>
              <span>Produit : <?= fmt($t['total_produit'],2) ?></span>
            </div>
            <div class="prog-bar" style="margin-top:4px">
              <div class="prog-fill" style="width:<?= min(100,$t['taux_perte']*5) ?>%;background:<?=$tp_col?>"></div>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- Tableau récapitulatif détaillé -->
<div class="card-n">
  <div class="card-hd">
    <span><i class="bi bi-table me-2"></i>Détail des productions terminées — <?= $vue==='annee'?$filtre_annee:date('F Y',strtotime($filtre_mois.'-01')) ?></span>
  </div>
  <div class="card-bd p-0">
    <?php
    $detail_prods = $pdo->prepare("
        SELECT p.ordre_fabrication, r.nom AS recette, pf.nom AS produit, pf.unite,
               p.qte_prevue, p.qte_produite, p.qte_pertes,
               ROUND(p.qte_produite/NULLIF(p.qte_prevue,0)*100,1) AS rdt,
               p.date_debut, p.date_fin,
               DATEDIFF(p.date_fin,p.date_debut) AS duree_jours
        FROM productions p
        JOIN recettes r ON p.recette_id = r.id
        JOIN produits pf ON r.produit_fini_id = pf.id
        WHERE p.statut='terminé' AND p.date_debut BETWEEN ? AND ?
        ORDER BY p.date_debut DESC
        LIMIT 100
    ");
    $detail_prods->execute([$date_d, $date_f]);
    $detail_prods = $detail_prods->fetchAll();
    ?>
    <?php if (empty($detail_prods)): ?>
      <div style="padding:1.5rem;text-align:center;color:var(--muted);font-size:.84rem">
        Aucune production terminée sur cette période
      </div>
    <?php else: ?>
    <table id="tblRdt" class="table table-hover table-sm mb-0">
      <thead class="table-light">
        <tr>
          <th>N° OF</th><th>Recette</th><th>Produit</th>
          <th>Prévu</th><th>Produit</th><th>Pertes</th>
          <th>Rendement</th><th>Durée</th><th>Période</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($detail_prods as $d):
        $rc  = (float)$d['rdt'];
        $rcl = $rc>=90?'#10B981':($rc>=70?'#F59E0B':'#EF4444');
        $rcc = $rc>=90?'bk':($rc>=70?'bw':'bd');
      ?>
        <tr>
          <td><code style="font-size:.73rem"><?= e($d['ordre_fabrication']) ?></code></td>
          <td style="font-size:.8rem"><?= e($d['recette']) ?></td>
          <td><span class="bpr" style="font-size:.7rem"><?= e($d['produit']) ?></span></td>
          <td><?= fmt($d['qte_prevue'],2) ?></td>
          <td><strong><?= fmt($d['qte_produite'],2) ?> <?= e($d['unite']) ?></strong></td>
          <td style="color:<?= $d['qte_pertes']>0?'#EF4444':'var(--muted)' ?>">
            <?= $d['qte_pertes']>0 ? fmt($d['qte_pertes'],3) : '—' ?>
          </td>
          <td>
            <div style="display:flex;align-items:center;gap:4px">
              <div class="prog-bar" style="width:45px;height:5px">
                <div class="prog-fill" style="width:<?= min(100,$rc) ?>%;background:<?=$rcl?>"></div>
              </div>
              <span class="<?=$rcc?>"><?= $rc ?>%</span>
            </div>
          </td>
          <td style="font-size:.78rem;color:var(--muted)">
            <?= $d['duree_jours'] !== null ? $d['duree_jours'].' j' : '—' ?>
          </td>
          <td style="font-size:.78rem"><?= fdate($d['date_debut']) ?> → <?= fdate($d['date_fin']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- Scripts -->
<script>
$(document).ready(function(){
  if($('#tblRdt').length) $('#tblRdt').DataTable({ order:[[8,'desc']] });
});

<?php if (!empty($evolution)): ?>
document.addEventListener('DOMContentLoaded', () => {
  const ctx = document.getElementById('chartEvolution').getContext('2d');
  new Chart(ctx, {
    data: {
      labels: <?= json_encode($ev_labels) ?>,
      datasets: [
        {
          type: 'line',
          label: 'Rendement (%)',
          data: <?= json_encode($ev_rdt) ?>,
          borderColor: '#7C3AED',
          backgroundColor: 'rgba(124,58,237,.08)',
          borderWidth: 2.5,
          pointRadius: 4,
          pointBackgroundColor: '#7C3AED',
          fill: true, tension: 0.4,
          yAxisID: 'y1',
        },
        {
          type: 'bar',
          label: 'Produit',
          data: <?= json_encode($ev_prod) ?>,
          backgroundColor: 'rgba(16,185,129,.2)',
          borderColor: '#10B981',
          borderWidth: 1.5,
          borderRadius: 4,
          yAxisID: 'y',
        },
        {
          type: 'bar',
          label: 'Pertes',
          data: <?= json_encode($ev_pertes) ?>,
          backgroundColor: 'rgba(239,68,68,.2)',
          borderColor: '#EF4444',
          borderWidth: 1.5,
          borderRadius: 4,
          yAxisID: 'y',
        },
      ]
    },
    options: {
      responsive: true,
      interaction: { mode:'index', intersect:false },
      plugins: {
        legend: { position:'top', labels:{ font:{size:11} } },
        tooltip: {
          callbacks: {
            label: ctx => {
              if(ctx.dataset.yAxisID==='y1') return ' Rdt : '+ctx.parsed.y+'%';
              return ' '+ctx.dataset.label+' : '+ctx.parsed.y.toFixed(2)+' kg';
            }
          }
        }
      },
      scales: {
        y:  { beginAtZero:true, position:'left',  ticks:{font:{size:11}}, grid:{color:'rgba(0,0,0,.04)'} },
        y1: {
          beginAtZero:false, min:0, max:100, position:'right',
          ticks:{ font:{size:11}, callback: v => v+'%' },
          grid:{ drawOnChartArea:false }
        },
        x: { grid:{display:false}, ticks:{font:{size:11}} }
      }
    }
  });
});
<?php endif; ?>
</script>

<?php pageClose(); ?>
