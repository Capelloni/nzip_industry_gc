<?php
require_once '_init.php';

$today = date('Y-m-d');
$mois  = date('Y-m');
$annee = date('Y');

// ── KPIs principaux ────────────────────────────────────────────
// Solde total caisses
$solde_caisses = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM caisses WHERE actif=1")->fetchColumn();
// Solde total banques
$solde_banques = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM banques WHERE actif=1")->fetchColumn();
$tresorerie    = $solde_caisses + $solde_banques;

// Recettes / dépenses du jour
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='recette' AND date_trans=?");
$stmt->execute([$today]);
$recettes_jour = (float)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='depense' AND date_trans=?");
$stmt->execute([$today]);
$depenses_jour = (float)$stmt->fetchColumn();

// Recettes / dépenses du mois
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='recette' AND DATE_FORMAT(date_trans,'%Y-%m')=?");
$stmt->execute([$mois]);
$recettes_mois = (float)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='depense' AND DATE_FORMAT(date_trans,'%Y-%m')=?");
$stmt->execute([$mois]);
$depenses_mois = (float)$stmt->fetchColumn();

$resultat_mois = $recettes_mois - $depenses_mois;

// Comparaison mois précédent
$mois_prec = date('Y-m', strtotime('-1 month'));
$stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN type='recette' THEN montant ELSE -montant END),0) FROM transactions WHERE DATE_FORMAT(date_trans,'%Y-%m')=?");
$stmt->execute([$mois_prec]);
$resultat_prec = (float)$stmt->fetchColumn();
$evolution = $resultat_prec != 0 ? round(($resultat_mois - $resultat_prec) / abs($resultat_prec) * 100, 1) : 0;

// Nombre de transactions du jour
$nb_trans_jour = (int)$pdo->prepare("SELECT COUNT(*) FROM transactions WHERE date_trans=?")->execute([$today]) ?
    $pdo->query("SELECT COUNT(*) FROM transactions WHERE date_trans='$today'")->fetchColumn() : 0;

// ── Évolution recettes/dépenses 6 mois ────────────────────────
$evol_6m = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $stmt = $pdo->prepare("SELECT
        COALESCE(SUM(CASE WHEN type='recette' THEN montant END),0) AS rec,
        COALESCE(SUM(CASE WHEN type='depense' THEN montant END),0) AS dep
        FROM transactions WHERE DATE_FORMAT(date_trans,'%Y-%m')=?");
    $stmt->execute([$m]);
    $r = $stmt->fetch();
    $evol_6m[] = ['mois'=>date('M y',strtotime($m.'-01')), 'rec'=>(float)$r['rec'], 'dep'=>(float)$r['dep']];
}

// ── Répartition dépenses par catégorie (mois) ─────────────────
$stmt = $pdo->prepare("
    SELECT categorie, COALESCE(SUM(montant),0) AS total
    FROM transactions
    WHERE type='depense' AND DATE_FORMAT(date_trans,'%Y-%m')=?
    GROUP BY categorie ORDER BY total DESC LIMIT 6
");
$stmt->execute([$mois]);
$depenses_categorie = $stmt->fetchAll();

// ── Comptes (caisses + banques) ───────────────────────────────
$caisses = $pdo->query("SELECT *, 'caisse' AS type_compte FROM caisses WHERE actif=1 ORDER BY nom")->fetchAll();
$banques = $pdo->query("SELECT *, 'banque' AS type_compte FROM banques WHERE actif=1 ORDER BY nom")->fetchAll();

// ── Dernières transactions ─────────────────────────────────────
$dernieres = $pdo->query("
    SELECT t.*, c.nom AS caisse_nom, b.nom AS banque_nom
    FROM transactions t
    LEFT JOIN caisses c ON t.caisse_id = c.id
    LEFT JOIN banques b ON t.banque_id = b.id
    ORDER BY t.created_at DESC LIMIT 10
")->fetchAll();

pageOpen('Tableau de bord', 'Vue d\'ensemble financière', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">💰 Finance & Comptabilité</div>
    <div class="page-sub">
      <?= date('F Y') ?> &nbsp;·&nbsp;
      Résultat vs mois dernier :
      <strong style="color:<?= $evolution>=0?'#10B981':'#EF4444' ?>">
        <?= $evolution>=0?'+':'' ?><?= $evolution ?>%
      </strong>
    </div>
  </div>
  <div class="d-flex gap-2">
    <a href="journal.php?action=recette" class="btn-success-s">
      <i class="bi bi-plus-circle"></i> Recette
    </a>
    <a href="journal.php?action=depense" class="btn-danger-s">
      <i class="bi bi-dash-circle"></i> Dépense
    </a>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-wallet2" style="color:var(--fin)"></i>
      <div class="kpi-val" style="color:var(--fin)"><?= fmtMontant($tresorerie) ?></div>
      <div class="kpi-lbl">Trésorerie totale</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-safe2" style="color:#0284C7"></i>
      <div class="kpi-val"><?= fmtMontant($solde_caisses) ?></div>
      <div class="kpi-lbl">Solde caisses</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-bank" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= fmtMontant($solde_banques) ?></div>
      <div class="kpi-lbl">Solde banques</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-graph-up-arrow" style="color:<?= $resultat_mois>=0?'#10B981':'#EF4444' ?>"></i>
      <div class="kpi-val" style="color:<?= $resultat_mois>=0?'#10B981':'#EF4444' ?>"><?= fmtMontant($resultat_mois) ?></div>
      <div class="kpi-lbl">Résultat du mois</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-up-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= fmtMontant($recettes_jour) ?></div>
      <div class="kpi-lbl">Recettes aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-down-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:#EF4444"><?= fmtMontant($depenses_jour) ?></div>
      <div class="kpi-lbl">Dépenses aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-up" style="color:#10B981"></i>
      <div class="kpi-val"><?= fmtMontant($recettes_mois) ?></div>
      <div class="kpi-lbl">Total recettes (mois)</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-arrow-down" style="color:#EF4444"></i>
      <div class="kpi-val"><?= fmtMontant($depenses_mois) ?></div>
      <div class="kpi-lbl">Total dépenses (mois)</div>
    </div>
  </div>

</div>

<!-- ── Comptes (caisses + banques) ── -->
<div class="row g-3 mb-4">
  <?php foreach (array_merge($caisses, $banques) as $compte):
      $ico = $compte['type_compte']==='caisse' ? 'bi-safe2' : 'bi-bank';
      $col = $compte['type_compte']==='caisse' ? '#0284C7' : '#7C3AED';
  ?>
  <div class="col-md-4 col-lg-3">
    <div class="compte-card">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">
        <span style="font-size:.82rem;font-weight:500"><?= e($compte['nom']) ?></span>
        <i class="bi <?= $ico ?>" style="color:<?= $col ?>;font-size:1.2rem"></i>
      </div>
      <div class="compte-solde"><?= fmtMontant($compte['solde_actuel'],false) ?></div>
      <div style="font-size:.72rem;color:var(--muted)">FCFA · <?= ucfirst($compte['type_compte']) ?></div>
    </div>
  </div>
  <?php endforeach; ?>

  <?php if (empty($caisses) && empty($banques)): ?>
  <div class="col-12">
    <div style="text-align:center;padding:2rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
      <span style="color:var(--muted)">Aucun compte configuré. </span>
      <a href="caisses.php" style="color:var(--fin)">Créer une caisse</a> ou
      <a href="banques.php" style="color:var(--fin)">ajouter une banque</a>.
    </div>
  </div>
  <?php endif; ?>
</div>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

  <!-- Évolution recettes/dépenses -->
  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-bar-chart me-2" style="color:var(--fin)"></i>Recettes vs Dépenses — 6 mois</span>
      </div>
      <div class="card-bd">
        <canvas id="chartEvol" height="120"></canvas>
      </div>
    </div>
  </div>

  <!-- Répartition dépenses -->
  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-pie-chart me-2" style="color:var(--fin)"></i>Dépenses par catégorie</span></div>
      <div class="card-bd">
        <?php if (empty($depenses_categorie)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucune dépense ce mois</div>
        <?php else: ?>
          <canvas id="chartCat" width="180" height="180" style="display:block;margin:0 auto"></canvas>
          <div class="mt-3">
            <?php
            $colors = ['#92400E','#C8571B','#7C3AED','#0284C7','#DC2626','#0F766E'];
            foreach ($depenses_categorie as $i => $d): $col=$colors[$i%count($colors)]; ?>
            <div style="display:flex;justify-content:space-between;font-size:.76rem;padding:.18rem 0">
              <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?=$col?>;margin-right:5px"></span><?= e($d['categorie'] ?: 'Non classé') ?></span>
              <strong><?= fmtMontant($d['total'],false) ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- ── Dernières transactions ── -->
<div class="card-n">
  <div class="card-hd">
    <span><i class="bi bi-list-ul me-2"></i>Dernières transactions</span>
    <a href="journal.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
  </div>
  <div class="card-bd p-0">
    <table class="table table-hover mb-0">
      <thead class="table-light">
        <tr><th>Type</th><th>Catégorie</th><th>Description</th><th>Compte</th><th>Montant</th><th>Date</th></tr>
      </thead>
      <tbody>
      <?php if (empty($dernieres)): ?>
        <tr><td colspan="6" class="text-center text-muted py-3">Aucune transaction enregistrée</td></tr>
      <?php else: foreach ($dernieres as $t): ?>
        <tr>
          <td><?= badgeTransaction($t['type']) ?></td>
          <td><span class="bfn" style="font-size:.72rem"><?= e($t['categorie'] ?: '—') ?></span></td>
          <td style="font-size:.82rem"><?= e($t['description'] ?: '—') ?></td>
          <td style="font-size:.78rem"><?= e($t['caisse_nom'] ?: $t['banque_nom'] ?: '—') ?></td>
          <td>
            <strong style="color:<?= $t['type']==='recette'?'#10B981':'#EF4444' ?>">
              <?= $t['type']==='recette'?'+':'-' ?><?= fmtMontant($t['montant']) ?>
            </strong>
          </td>
          <td style="font-size:.78rem;color:var(--muted)"><?= fdate($t['date_trans']) ?></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {

    new Chart(document.getElementById('chartEvol').getContext('2d'), {
        type:'bar',
        data:{
            labels: <?= json_encode(array_column($evol_6m,'mois')) ?>,
            datasets:[
                { label:'Recettes', data:<?= json_encode(array_column($evol_6m,'rec')) ?>, backgroundColor:'#10B981', borderRadius:4 },
                { label:'Dépenses', data:<?= json_encode(array_column($evol_6m,'dep')) ?>, backgroundColor:'#EF4444', borderRadius:4 },
            ]
        },
        options:{
            responsive:true,
            plugins:{ legend:{position:'top',labels:{font:{size:11}}},
                tooltip:{callbacks:{label:ctx=>' '+ctx.dataset.label+' : '+new Intl.NumberFormat('fr-FR').format(ctx.parsed.y)+' FCFA'}} },
            scales:{
                y:{beginAtZero:true,ticks:{font:{size:11},callback:v=>v>=1000?Math.round(v/1000)+'k':v},grid:{color:'rgba(0,0,0,.04)'}},
                x:{grid:{display:false},ticks:{font:{size:11}}}
            }
        }
    });

    <?php if (!empty($depenses_categorie)): ?>
    new Chart(document.getElementById('chartCat').getContext('2d'), {
        type:'doughnut',
        data:{
            labels: <?= json_encode(array_column($depenses_categorie,'categorie')) ?>,
            datasets:[{
                data: <?= json_encode(array_map('floatval',array_column($depenses_categorie,'total'))) ?>,
                backgroundColor: <?= json_encode(array_slice(['#92400E','#C8571B','#7C3AED','#0284C7','#DC2626','#0F766E'], 0, count($depenses_categorie))) ?>,
                borderWidth:2, borderColor:'#fff', hoverOffset:5
            }]
        },
        options:{ responsive:false, cutout:'65%', plugins:{legend:{display:false}} }
    });
    <?php endif; ?>
});
</script>

<?php pageClose(); ?>
