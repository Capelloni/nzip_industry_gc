<?php
require_once '_init.php';

$today = date('Y-m-d');
$mois  = date('Y-m');
$annee = date('Y');

// ── KPIs du jour ──────────────────────────────────────────────
$ca_jour = (float)$pdo->query("
    SELECT COALESCE(SUM(montant_ttc),0) FROM ventes
    WHERE DATE(date_vente)='$today' AND statut_paiement != 'annulé'
")->fetchColumn();

$nb_ventes_jour = (int)$pdo->query("
    SELECT COUNT(*) FROM ventes WHERE DATE(date_vente)='$today'
")->fetchColumn();

// ── KPIs du mois ──────────────────────────────────────────────
$ca_mois = (float)$pdo->prepare("
    SELECT COALESCE(SUM(montant_ttc),0) FROM ventes
    WHERE DATE_FORMAT(date_vente,'%Y-%m')=? AND statut_paiement != 'annulé'
")->execute([$mois]) ? $pdo->query("
    SELECT COALESCE(SUM(montant_ttc),0) FROM ventes
    WHERE DATE_FORMAT(date_vente,'%Y-%m')='$mois' AND statut_paiement != 'annulé'
")->fetchColumn() : 0;

$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=? AND statut_paiement != 'annulé'");
$stmt->execute([$mois]);
$ca_mois = (float)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=?");
$stmt->execute([$mois]);
$nb_ventes_mois = (int)$stmt->fetchColumn();

// Mois précédent (comparaison)
$mois_prec = date('Y-m', strtotime('-1 month'));
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=? AND statut_paiement != 'annulé'");
$stmt->execute([$mois_prec]);
$ca_mois_prec = (float)$stmt->fetchColumn();
$evol_ca = $ca_mois_prec > 0 ? round(($ca_mois - $ca_mois_prec) / $ca_mois_prec * 100, 1) : 0;

// Impayés
$nb_impayes = (int)$pdo->query("SELECT COUNT(*) FROM ventes WHERE statut_paiement='non payé'")->fetchColumn();
$mt_impayes = (float)$pdo->query("SELECT COALESCE(SUM(montant_ttc-montant_paye),0) FROM ventes WHERE statut_paiement IN ('non payé','partiel')")->fetchColumn();

// Clients actifs ce mois
$stmt = $pdo->prepare("SELECT COUNT(DISTINCT client_id) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=?");
$stmt->execute([$mois]);
$nb_clients_actifs = (int)$stmt->fetchColumn();

// Total clients
$nb_clients = (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE actif=1")->fetchColumn();

// Devis en attente
$nb_devis_attente = (int)$pdo->query("SELECT COUNT(*) FROM devis WHERE statut IN ('brouillon','envoyé')")->fetchColumn();

// ── CA 12 derniers mois ───────────────────────────────────────
$ca_12m = $pdo->query("
    SELECT DATE_FORMAT(date_vente,'%Y-%m') AS mois,
           COALESCE(SUM(montant_ttc),0) AS ca,
           COUNT(*) AS nb
    FROM ventes
    WHERE date_vente >= DATE_SUB(CURDATE(), INTERVAL 11 MONTH)
    AND statut_paiement != 'annulé'
    GROUP BY DATE_FORMAT(date_vente,'%Y-%m')
    ORDER BY mois ASC
")->fetchAll();

$labels_12m=[]; $data_ca=[]; $data_nb=[];
for ($i=11; $i>=0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $labels_12m[] = date('M y', strtotime($m.'-01'));
    $found = array_values(array_filter($ca_12m, fn($r)=>$r['mois']===$m));
    $data_ca[] = $found ? round($found[0]['ca']) : 0;
    $data_nb[] = $found ? (int)$found[0]['nb']   : 0;
}

// ── Répartition statuts paiement ─────────────────────────────
$stmt = $pdo->prepare("
    SELECT statut_paiement, COUNT(*) AS nb, COALESCE(SUM(montant_ttc),0) AS mt
    FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=?
    GROUP BY statut_paiement
");
$stmt->execute([$mois]);
$statuts_pmt = $stmt->fetchAll();

// ── Top 5 clients du mois ─────────────────────────────────────
$stmt = $pdo->prepare("
    SELECT c.nom, c.id, COUNT(v.id) AS nb_achats,
           COALESCE(SUM(v.montant_ttc),0) AS total
    FROM ventes v
    JOIN clients c ON v.client_id=c.id
    WHERE DATE_FORMAT(v.date_vente,'%Y-%m')=?
    AND v.statut_paiement != 'annulé'
    GROUP BY v.client_id
    ORDER BY total DESC LIMIT 5
");
$stmt->execute([$mois]);
$top_clients = $stmt->fetchAll();

// ── Top 5 produits vendus ce mois ────────────────────────────
$stmt = $pdo->prepare("
    SELECT p.nom, p.unite,
           SUM(dv.quantite) AS qte,
           SUM(dv.montant)  AS ca
    FROM details_vente dv
    JOIN produits p ON dv.produit_id=p.id
    JOIN ventes v ON dv.vente_id=v.id
    WHERE DATE_FORMAT(v.date_vente,'%Y-%m')=?
    AND v.statut_paiement != 'annulé'
    GROUP BY dv.produit_id
    ORDER BY ca DESC LIMIT 5
");
$stmt->execute([$mois]);
$top_produits = $stmt->fetchAll();

// ── Dernières ventes ──────────────────────────────────────────
$dernieres = $pdo->query("
    SELECT v.*, c.nom AS client
    FROM ventes v JOIN clients c ON v.client_id=c.id
    ORDER BY v.created_at DESC LIMIT 8
")->fetchAll();

// ── Devis récents ─────────────────────────────────────────────
$devis_recents = $pdo->query("
    SELECT d.*, c.nom AS client
    FROM devis d JOIN clients c ON d.client_id=c.id
    WHERE d.statut IN ('brouillon','envoyé')
    ORDER BY d.created_at DESC LIMIT 5
")->fetchAll();

pageOpen('Tableau de bord', 'Vue d\'ensemble commerciale', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🛒 Commercial</div>
    <div class="page-sub">
      <?= date('F Y') ?> &nbsp;·&nbsp;
      Évolution CA vs mois dernier :
      <strong style="color:<?= $evol_ca >= 0 ? '#10B981' : '#EF4444' ?>">
        <?= $evol_ca >= 0 ? '+' : '' ?><?= $evol_ca ?>%
      </strong>
    </div>
  </div>
  <div class="d-flex gap-2">
    <a href="ventes.php?action=nouveau" class="btn-com">
      <i class="bi bi-plus-lg"></i> Nouvelle vente
    </a>
    <a href="devis.php?action=nouveau" class="btn-out">
      <i class="bi bi-file-text"></i> Nouveau devis
    </a>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-graph-up" style="color:var(--com)"></i>
      <div class="kpi-val" style="color:var(--com)"><?= fmtMontant($ca_jour) ?></div>
      <div class="kpi-lbl">CA aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-bag-check" style="color:#10B981"></i>
      <div class="kpi-val"><?= fmtMontant($ca_mois) ?></div>
      <div class="kpi-lbl">CA ce mois (<?= $nb_ventes_mois ?> ventes)</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-exclamation-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:<?= $nb_impayes > 0 ? '#EF4444' : '#10B981' ?>">
        <?= fmtMontant($mt_impayes) ?>
      </div>
      <div class="kpi-lbl">Impayés (<?= $nb_impayes ?> facture(s))</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-people" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= $nb_clients_actifs ?> / <?= $nb_clients ?></div>
      <div class="kpi-lbl">Clients actifs ce mois</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-bag" style="color:var(--sp)"></i>
      <div class="kpi-val"><?= $nb_ventes_jour ?></div>
      <div class="kpi-lbl">Ventes aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-file-text" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:<?= $nb_devis_attente > 0 ? '#F59E0B' : '#10B981' ?>">
        <?= $nb_devis_attente ?>
      </div>
      <div class="kpi-lbl">Devis en attente</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-truck" style="color:#0284C7"></i>
      <div class="kpi-val"><?= $NB_BL_PREP ?></div>
      <div class="kpi-lbl">BL à expédier</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-calendar-check" style="color:#10B981"></i>
      <div class="kpi-val"><?= $nb_ventes_mois ?></div>
      <div class="kpi-lbl">Ventes ce mois</div>
    </div>
  </div>

</div>

<!-- Alertes impayés -->
<?php if ($nb_impayes > 0): ?>
<div class="flash-err mb-3">
  <i class="bi bi-exclamation-triangle-fill"></i>
  <strong><?= $nb_impayes ?> facture(s) impayée(s)</strong> pour un montant total de
  <strong><?= fmtMontant($mt_impayes) ?></strong>
  &nbsp;·&nbsp;
  <a href="paiements.php" style="color:inherit;font-weight:600;text-decoration:underline">Voir les impayés →</a>
</div>
<?php endif; ?>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

  <!-- CA 12 mois -->
  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-bar-chart me-2" style="color:var(--com)"></i>Chiffre d'affaires — 12 mois</span>
        <span style="font-size:.78rem;color:var(--muted)">Barres = CA · Courbe = Nb ventes</span>
      </div>
      <div class="card-bd">
        <canvas id="chartCA" height="120"></canvas>
      </div>
    </div>
  </div>

  <!-- Répartition paiements -->
  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-pie-chart me-2" style="color:var(--com)"></i>Statuts paiements (mois)</span></div>
      <div class="card-bd">
        <?php if (empty($statuts_pmt)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucune vente ce mois</div>
        <?php else: ?>
          <canvas id="chartPmt" width="180" height="180" style="display:block;margin:0 auto"></canvas>
          <div class="mt-3">
            <?php
            $pmt_colors = ['payé'=>'#10B981','partiel'=>'#F59E0B','non payé'=>'#EF4444','annulé'=>'#9CA3AF'];
            foreach ($statuts_pmt as $s):
                $col = $pmt_colors[$s['statut_paiement']] ?? '#9CA3AF';
            ?>
            <div style="display:flex;justify-content:space-between;font-size:.78rem;padding:.25rem 0;border-bottom:1px solid #F5F0EB">
              <span>
                <span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?=$col?>;margin-right:5px"></span>
                <?= ucfirst(e($s['statut_paiement'])) ?> (<?= $s['nb'] ?>)
              </span>
              <strong><?= fmtMontant($s['mt']) ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- ── Top clients + Top produits ── -->
<div class="row g-3 mb-4">

  <!-- Top clients -->
  <div class="col-md-6">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-trophy me-2 text-warning"></i>Top clients — <?= date('F Y') ?></span>
        <a href="clients.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($top_clients)): ?>
          <div style="padding:1.5rem;text-align:center;color:var(--muted);font-size:.84rem">Aucune vente ce mois</div>
        <?php else:
          $max_ca = max(array_column($top_clients,'total'));
          foreach ($top_clients as $i => $c):
            $pct = $max_ca > 0 ? round($c['total']/$max_ca*100) : 0;
        ?>
          <div style="padding:.65rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:3px">
              <div style="display:flex;align-items:center;gap:8px">
                <div style="width:22px;height:22px;min-width:22px;background:var(--com-light);color:var(--com);border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:700"><?= $i+1 ?></div>
                <span style="font-size:.84rem;font-weight:500"><?= e($c['nom']) ?></span>
                <span class="bcm" style="font-size:.7rem"><?= $c['nb_achats'] ?> achat(s)</span>
              </div>
              <strong style="font-size:.84rem;color:var(--com)"><?= fmtMontant($c['total']) ?></strong>
            </div>
            <div class="prog-bar">
              <div class="prog-fill" style="width:<?=$pct?>%;background:var(--com)"></div>
            </div>
          </div>
        <?php endforeach; endif; ?>
        <div style="padding:.6rem 1rem;text-align:center">
          <a href="clients.php" style="font-size:.78rem;color:var(--com);text-decoration:none">Gérer les clients <i class="bi bi-arrow-right"></i></a>
        </div>
      </div>
    </div>
  </div>

  <!-- Top produits -->
  <div class="col-md-6">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-box-seam me-2" style="color:var(--sp)"></i>Top produits vendus — <?= date('F Y') ?></span>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($top_produits)): ?>
          <div style="padding:1.5rem;text-align:center;color:var(--muted);font-size:.84rem">Aucune vente ce mois</div>
        <?php else:
          $max_p = max(array_column($top_produits,'ca'));
          foreach ($top_produits as $i => $p):
            $pct = $max_p > 0 ? round($p['ca']/$max_p*100) : 0;
        ?>
          <div style="padding:.65rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:3px">
              <div style="display:flex;align-items:center;gap:8px">
                <div style="width:22px;height:22px;min-width:22px;background:rgba(200,87,27,.1);color:var(--sp);border-radius:6px;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:700"><?= $i+1 ?></div>
                <div>
                  <div style="font-size:.83rem;font-weight:500"><?= e($p['nom']) ?></div>
                  <div style="font-size:.72rem;color:var(--muted)"><?= fmt($p['qte'],2) ?> <?= e($p['unite']) ?> vendus</div>
                </div>
              </div>
              <strong style="font-size:.83rem;color:var(--sp)"><?= fmtMontant($p['ca']) ?></strong>
            </div>
            <div class="prog-bar">
              <div class="prog-fill" style="width:<?=$pct?>%;background:var(--sp)"></div>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- ── Dernières ventes + Devis en attente ── -->
<div class="row g-3">

  <!-- Dernières ventes -->
  <div class="col-lg-8">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-receipt me-2"></i>Dernières ventes</span>
        <a href="ventes.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <table class="table table-hover mb-0">
          <thead class="table-light">
            <tr><th>N°</th><th>Client</th><th>Montant TTC</th><th>Paiement</th><th>Date</th><th></th></tr>
          </thead>
          <tbody>
          <?php if (empty($dernieres)): ?>
            <tr><td colspan="6" class="text-center text-muted py-3">Aucune vente enregistrée</td></tr>
          <?php else: foreach ($dernieres as $v): ?>
            <tr>
              <td><code style="font-size:.75rem"><?= e($v['numero']) ?></code></td>
              <td><strong style="font-size:.84rem"><?= e($v['client']) ?></strong></td>
              <td><strong><?= fmtMontant($v['montant_ttc']) ?></strong></td>
              <td><?= badgePaiement($v['statut_paiement']) ?></td>
              <td style="font-size:.78rem;color:var(--muted)"><?= fdate($v['date_vente']) ?></td>
              <td>
                <a href="factures.php?vente_id=<?= $v['id'] ?>"
                   class="btn btn-sm btn-outline-secondary py-0" title="Facture">
                  <i class="bi bi-receipt"></i>
                </a>
              </td>
            </tr>
          <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Devis en attente -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-file-text me-2 text-warning"></i>Devis en attente</span>
        <a href="devis.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($devis_recents)): ?>
          <div style="padding:1.2rem;text-align:center;color:var(--muted);font-size:.84rem">
            <i class="bi bi-check-circle text-success me-1"></i>Aucun devis en attente
          </div>
        <?php else: foreach ($devis_recents as $d): ?>
          <div style="padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <div>
                <code style="font-size:.74rem"><?= e($d['numero']) ?></code>
                <span style="font-size:.8rem;font-weight:500;margin-left:5px"><?= e($d['client']) ?></span>
              </div>
              <?= badgeDevis($d['statut']) ?>
            </div>
            <div style="display:flex;justify-content:space-between;margin-top:2px;font-size:.76rem;color:var(--muted)">
              <span><?= fmtMontant($d['montant_ttc']) ?></span>
              <span>Validité : <?= fdate($d['validite']) ?></span>
            </div>
          </div>
        <?php endforeach; endif; ?>
        <div style="padding:.6rem 1rem;text-align:center">
          <a href="devis.php?action=nouveau" style="font-size:.78rem;color:var(--com);text-decoration:none">
            <i class="bi bi-plus me-1"></i>Nouveau devis
          </a>
        </div>
      </div>
    </div>
  </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {

  // CA 12 mois
  new Chart(document.getElementById('chartCA').getContext('2d'), {
    data: {
      labels: <?= json_encode($labels_12m) ?>,
      datasets: [
        {
          type:'bar', label:'CA (FCFA)',
          data: <?= json_encode($data_ca) ?>,
          backgroundColor:'rgba(2,132,199,.18)',
          borderColor:'#0284C7', borderWidth:1.5,
          borderRadius:5, yAxisID:'y',
        },
        {
          type:'line', label:'Nb ventes',
          data: <?= json_encode($data_nb) ?>,
          borderColor:'#C8571B', backgroundColor:'rgba(200,87,27,.07)',
          borderWidth:2, pointRadius:3, pointBackgroundColor:'#C8571B',
          fill:true, tension:0.4, yAxisID:'y1',
        }
      ]
    },
    options:{
      responsive:true,
      interaction:{mode:'index',intersect:false},
      plugins:{
        legend:{position:'top',labels:{font:{size:11}}},
        tooltip:{callbacks:{
          label:ctx => ctx.dataset.yAxisID==='y'
            ? ' '+new Intl.NumberFormat('fr-FR').format(ctx.parsed.y)+' FCFA'
            : ' '+ctx.parsed.y+' vente(s)'
        }}
      },
      scales:{
        y: {beginAtZero:true,position:'left', ticks:{font:{size:11},callback:v=>v>=1000?Math.round(v/1000)+'k':v},grid:{color:'rgba(0,0,0,.04)'}},
        y1:{beginAtZero:true,position:'right',ticks:{font:{size:11},stepSize:1},grid:{drawOnChartArea:false}},
        x: {grid:{display:false},ticks:{font:{size:11}}}
      }
    }
  });

  <?php if (!empty($statuts_pmt)): ?>
  // Donut paiements
  const pmt_colors = {'payé':'#10B981','partiel':'#F59E0B','non payé':'#EF4444','annulé':'#9CA3AF'};
  const sLabels = <?= json_encode(array_column($statuts_pmt,'statut_paiement')) ?>;
  const sData   = <?= json_encode(array_map(fn($s)=>(float)$s['mt'], $statuts_pmt)) ?>;
  new Chart(document.getElementById('chartPmt').getContext('2d'), {
    type:'doughnut',
    data:{
      labels: sLabels,
      datasets:[{
        data: sData,
        backgroundColor: sLabels.map(s=>pmt_colors[s]||'#9CA3AF'),
        borderWidth:2, borderColor:'#fff', hoverOffset:5
      }]
    },
    options:{
      responsive:false, cutout:'65%',
      plugins:{
        legend:{display:false},
        tooltip:{callbacks:{label:ctx=>' '+ctx.label+' : '+new Intl.NumberFormat('fr-FR').format(Math.round(ctx.parsed))+' FCFA'}}
      }
    }
  });
  <?php endif; ?>
});
</script>

<?php pageClose(); ?>
