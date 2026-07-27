<?php
require_once '_init.php';

// ── KPIs principaux ────────────────────────────────────────────
$nb_total = (int)$pdo->query("SELECT COUNT(*) FROM documents")->fetchColumn();

$taille_totale = (int)$pdo->query("SELECT COALESCE(SUM(taille),0) FROM documents")->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM documents WHERE DATE_FORMAT(created_at,'%Y-%m')=?");
$stmt->execute([date('Y-m')]);
$nb_mois = (int)$stmt->fetchColumn();

$nb_lies = (int)$pdo->query("SELECT COUNT(*) FROM documents WHERE module_lie IS NOT NULL")->fetchColumn();

// ── Répartition par type ────────────────────────────────────────
$par_type = $pdo->query("
    SELECT type, COUNT(*) AS nb, COALESCE(SUM(taille),0) AS taille
    FROM documents GROUP BY type ORDER BY nb DESC
")->fetchAll();

// ── Répartition par module lié ──────────────────────────────────
$par_module = $pdo->query("
    SELECT module_lie, COUNT(*) AS nb
    FROM documents WHERE module_lie IS NOT NULL
    GROUP BY module_lie ORDER BY nb DESC
")->fetchAll();

// ── Évolution des dépôts sur 6 mois ─────────────────────────────
$evol_6m = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM documents WHERE DATE_FORMAT(created_at,'%Y-%m')=?");
    $stmt->execute([$m]);
    $evol_6m[] = ['mois' => date('M y', strtotime($m.'-01')), 'nb' => (int)$stmt->fetchColumn()];
}

// ── Derniers documents ajoutés ──────────────────────────────────
$derniers = $pdo->query("
    SELECT d.*, CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM documents d
    LEFT JOIN users u ON d.user_id = u.id
    ORDER BY d.created_at DESC LIMIT 8
")->fetchAll();

$icones_type = [
    'contrat'         => ['bi-file-earmark-text', '#7C3AED'],
    'facture'         => ['bi-receipt',            '#0284C7'],
    'bon_livraison'   => ['bi-truck',               '#10B981'],
    'piece_comptable' => ['bi-calculator',          '#D97706'],
    'rh'              => ['bi-person-badge',        '#DC2626'],
    'autre'           => ['bi-file-earmark',        '#9A7B6A'],
];

pageOpen('Tableau de bord', 'Vue d\'ensemble de l\'archivage documentaire', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🗂️ Documents & Archives</div>
    <div class="page-sub">Espace centralisé de tous les documents de l'entreprise</div>
  </div>
  <?php if ($S_PEUT_GERER): ?>
  <a href="documents.php" class="btn-doc"><i class="bi bi-cloud-upload"></i> Archiver un document</a>
  <?php endif; ?>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-file-earmark-text" style="color:var(--doc)"></i>
      <div class="kpi-val" style="color:var(--doc)"><?= $nb_total ?></div>
      <div class="kpi-lbl">Documents archivés</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-hdd" style="color:#0284C7"></i>
      <div class="kpi-val"><?= fmtTaille($taille_totale) ?></div>
      <div class="kpi-lbl">Espace occupé</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-calendar-plus" style="color:#10B981"></i>
      <div class="kpi-val"><?= $nb_mois ?></div>
      <div class="kpi-lbl">Ajoutés ce mois</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-link-45deg" style="color:#D97706"></i>
      <div class="kpi-val"><?= $nb_lies ?></div>
      <div class="kpi-lbl">Rattachés à un enregistrement</div>
    </div>
  </div>

</div>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-bar-chart me-2" style="color:var(--doc)"></i>Dépôts de documents — 6 mois</span></div>
      <div class="card-bd"><canvas id="chartEvol" height="120"></canvas></div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-pie-chart me-2" style="color:var(--doc)"></i>Répartition par type</span></div>
      <div class="card-bd">
        <?php if (empty($par_type)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucun document</div>
        <?php else: ?>
          <canvas id="chartType" width="180" height="180" style="display:block;margin:0 auto"></canvas>
          <div class="mt-3">
            <?php foreach ($par_type as $t):
                [$ico,$col] = $icones_type[$t['type']] ?? $icones_type['autre'];
                if ($t['nb'] == 0) continue;
            ?>
            <div style="display:flex;justify-content:space-between;font-size:.76rem;padding:.18rem 0">
              <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?=$col?>;margin-right:5px"></span><?= ucfirst(str_replace('_',' ',$t['type'])) ?></span>
              <strong><?= $t['nb'] ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- ── Répartition par module + derniers documents ── -->
<div class="row g-3 mb-4">

  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-diagram-3 me-2" style="color:var(--doc)"></i>Par module rattaché</span></div>
      <div class="card-bd p-0">
        <?php if (empty($par_module)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucun document rattaché</div>
        <?php else: ?>
        <table class="table table-hover mb-0">
          <tbody>
          <?php $labels = modulesLiables(); foreach ($par_module as $m): ?>
            <tr>
              <td style="font-size:.84rem"><?= e($labels[$m['module_lie']] ?? $m['module_lie']) ?></td>
              <td style="text-align:right"><span class="bfn"><?= $m['nb'] ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-clock-history me-2"></i>Derniers documents ajoutés</span>
        <a href="documents.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <table class="table table-hover mb-0">
          <thead class="table-light">
            <tr><th>Document</th><th>Type</th><th>Taille</th><th>Par</th><th>Date</th></tr>
          </thead>
          <tbody>
          <?php foreach ($derniers as $d):
              [$ico,$col] = $icones_type[$d['type']] ?? $icones_type['autre'];
          ?>
            <tr>
              <td style="font-size:.84rem"><i class="bi <?= $ico ?> me-1" style="color:<?= $col ?>"></i><?= e($d['titre']) ?></td>
              <td><span class="bfn"><?= ucfirst(str_replace('_',' ',$d['type'])) ?></span></td>
              <td style="font-size:.78rem;color:var(--muted)"><?= fmtTaille((int)$d['taille']) ?></td>
              <td style="font-size:.75rem;color:var(--muted)"><?= e($d['operateur'] ?: '—') ?></td>
              <td style="font-size:.78rem;color:var(--muted)"><?= fdate($d['created_at']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {

    new Chart(document.getElementById('chartEvol').getContext('2d'), {
        type: 'bar',
        data: {
            labels: <?= json_encode(array_column($evol_6m,'mois')) ?>,
            datasets: [
                { label:'Documents ajoutés', data:<?= json_encode(array_column($evol_6m,'nb')) ?>, backgroundColor:'#4338CA', borderRadius:4 },
            ]
        },
        options:{
            responsive:true,
            plugins:{ legend:{display:false} },
            scales:{
                y:{beginAtZero:true,ticks:{font:{size:11},stepSize:1},grid:{color:'rgba(0,0,0,.04)'}},
                x:{grid:{display:false},ticks:{font:{size:11}}}
            }
        }
    });

    <?php if (!empty($par_type)): ?>
    new Chart(document.getElementById('chartType').getContext('2d'), {
        type:'doughnut',
        data:{
            labels: <?= json_encode(array_map(fn($t) => ucfirst(str_replace('_',' ',$t['type'])), array_filter($par_type, fn($t)=>$t['nb']>0))) ?>,
            datasets:[{
                data: <?= json_encode(array_values(array_map('intval', array_column(array_filter($par_type, fn($t)=>$t['nb']>0), 'nb')))) ?>,
                backgroundColor: <?= json_encode(array_values(array_map(fn($t) => $icones_type[$t['type']][1] ?? '#9A7B6A', array_filter($par_type, fn($t)=>$t['nb']>0)))) ?>,
                borderWidth:2, borderColor:'#fff', hoverOffset:5
            }]
        },
        options:{ responsive:false, cutout:'65%', plugins:{legend:{display:false}} }
    });
    <?php endif; ?>
});
</script>

<?php pageClose(); ?>