<?php
require_once '_init.php';

$today = date('Y-m-d');
$mois  = (int)date('n');
$annee = (int)date('Y');

// ── KPIs principaux ────────────────────────────────────────────
$nb_employes_actifs = (int)$pdo->query("SELECT COUNT(*) FROM employes WHERE statut='actif'")->fetchColumn();
$nb_employes_total  = (int)$pdo->query("SELECT COUNT(*) FROM employes")->fetchColumn();

// Présents aujourd'hui
$stmt = $pdo->prepare("SELECT COUNT(*) FROM presences WHERE jour=? AND statut='présent'");
$stmt->execute([$today]);
$nb_presents = (int)$stmt->fetchColumn();

// Absents aujourd'hui
$stmt = $pdo->prepare("SELECT COUNT(*) FROM presences WHERE jour=? AND statut='absent'");
$stmt->execute([$today]);
$nb_absents = (int)$stmt->fetchColumn();

// Congés en cours aujourd'hui
$stmt = $pdo->prepare("SELECT COUNT(*) FROM conges WHERE statut='approuvé' AND ? BETWEEN date_debut AND date_fin");
$stmt->execute([$today]);
$nb_en_conge = (int)$stmt->fetchColumn();

// Masse salariale du mois
$stmt = $pdo->prepare("SELECT COALESCE(SUM(salaire_net),0) FROM salaires WHERE mois=? AND annee=?");
$stmt->execute([$mois, $annee]);
$masse_salariale = (float)$stmt->fetchColumn();

// Salaires payés vs en attente ce mois
$stmt = $pdo->prepare("SELECT COUNT(*) FROM salaires WHERE mois=? AND annee=? AND statut='payé'");
$stmt->execute([$mois, $annee]);
$nb_salaires_payes = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM salaires WHERE mois=? AND annee=? AND statut='en attente'");
$stmt->execute([$mois, $annee]);
$nb_salaires_attente = (int)$stmt->fetchColumn();

// Contrats expirant dans 30 jours
$contrats_expirants = $pdo->query("
    SELECT c.*, e.nom, e.prenom, e.matricule
    FROM contrats c
    JOIN employes e ON c.employe_id = e.id
    WHERE c.statut='actif' AND c.date_fin IS NOT NULL
    AND c.date_fin <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
    AND c.date_fin >= CURDATE()
    ORDER BY c.date_fin ASC
    LIMIT 5
")->fetchAll();

// Congés en attente de validation
$conges_attente = $pdo->query("
    SELECT cg.*, e.nom, e.prenom, e.matricule
    FROM conges cg
    JOIN employes e ON cg.employe_id = e.id
    WHERE cg.statut='en attente'
    ORDER BY cg.created_at ASC
    LIMIT 5
")->fetchAll();

// ── Répartition par département ────────────────────────────────
$par_departement = $pdo->query("
    SELECT COALESCE(departement,'Non défini') AS departement, COUNT(*) AS nb
    FROM employes WHERE statut='actif'
    GROUP BY departement ORDER BY nb DESC
")->fetchAll();

// ── Évolution effectif 6 mois ─────────────────────────────────
$evolution = [];
for ($i = 5; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i months"));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM employes WHERE date_embauche <= ? AND (statut='actif' OR date_embauche <= ?)");
    $stmt->execute([$d, $d]);
    $evolution[] = ['mois' => date('M y', strtotime($d)), 'nb' => (int)$stmt->fetchColumn()];
}

// ── Présences de la semaine ────────────────────────────────────
$presences_semaine = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $stmt = $pdo->prepare("SELECT
        SUM(statut='présent') AS presents,
        SUM(statut='absent')  AS absents,
        SUM(statut='retard')  AS retards
        FROM presences WHERE jour=?");
    $stmt->execute([$d]);
    $r = $stmt->fetch();
    $presences_semaine[] = [
        'jour'     => date('D d', strtotime($d)),
        'presents' => (int)($r['presents'] ?? 0),
        'absents'  => (int)($r['absents']  ?? 0),
        'retards'  => (int)($r['retards']  ?? 0),
    ];
}

// ── Sanctions récentes ──────────────────────────────────────────
$sanctions_recentes = $pdo->query("
    SELECT s.*, e.nom, e.prenom
    FROM sanctions s
    JOIN employes e ON s.employe_id = e.id
    ORDER BY s.date_sanction DESC
    LIMIT 5
")->fetchAll();

// ── Nouveaux employés ce mois ──────────────────────────────────
$nouveaux = $pdo->query("
    SELECT * FROM employes
    WHERE DATE_FORMAT(date_embauche,'%Y-%m') = '" . date('Y-m') . "'
    ORDER BY date_embauche DESC
")->fetchAll();

pageOpen('Tableau de bord', 'Vue d\'ensemble des ressources humaines', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">👥 Ressources Humaines</div>
    <div class="page-sub">
      <?= date('l d F Y') ?> &nbsp;·&nbsp;
      <?= $nb_employes_actifs ?> employé(s) actif(s)
    </div>
  </div>
  <div class="d-flex gap-2">
    <a href="employes.php?action=nouveau" class="btn-rh">
      <i class="bi bi-person-plus"></i> Nouvel employé
    </a>
    <a href="presences.php" class="btn-out">
      <i class="bi bi-calendar-check"></i> Pointage
    </a>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-people" style="color:var(--rh)"></i>
      <div class="kpi-val"><?= $nb_employes_actifs ?> / <?= $nb_employes_total ?></div>
      <div class="kpi-lbl">Employés actifs</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-check-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= $nb_presents ?></div>
      <div class="kpi-lbl">Présents aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-x-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:<?= $nb_absents>0?'#EF4444':'#10B981' ?>"><?= $nb_absents ?></div>
      <div class="kpi-lbl">Absents aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-airplane" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?= $nb_en_conge ?></div>
      <div class="kpi-lbl">En congé aujourd'hui</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-cash-stack" style="color:var(--rh)"></i>
      <div class="kpi-val"><?= fmtMontant($masse_salariale) ?></div>
      <div class="kpi-lbl">Masse salariale (mois)</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-check2-circle" style="color:#10B981"></i>
      <div class="kpi-val"><?= $nb_salaires_payes ?></div>
      <div class="kpi-lbl">Salaires payés</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-hourglass-split" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:<?= $nb_salaires_attente>0?'#F59E0B':'#10B981' ?>"><?= $nb_salaires_attente ?></div>
      <div class="kpi-lbl">Salaires en attente</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-person-plus" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= count($nouveaux) ?></div>
      <div class="kpi-lbl">Nouveaux ce mois</div>
    </div>
  </div>

</div>

<!-- ── Alertes ── -->
<?php if (!empty($contrats_expirants)): ?>
<div class="flash-err mb-3">
  <i class="bi bi-exclamation-triangle-fill"></i>
  <strong><?= count($contrats_expirants) ?> contrat(s) expire(nt) bientôt :</strong>
  <?php foreach ($contrats_expirants as $c): ?>
    &nbsp;·&nbsp; <?= e($c['nom'].' '.$c['prenom']) ?> (<?= fdate($c['date_fin']) ?>)
  <?php endforeach; ?>
  &nbsp;·&nbsp; <a href="contrats.php" style="color:inherit;font-weight:600;text-decoration:underline">Voir →</a>
</div>
<?php endif; ?>

<?php if (!empty($conges_attente)): ?>
<div style="background:#FEF3C7;border:1px solid #FCD34D;border-radius:8px;padding:.65rem 1rem;font-size:.84rem;color:#92400E;margin-bottom:.9rem;display:flex;align-items:center;gap:9px">
  <i class="bi bi-hourglass-split"></i>
  <strong><?= count($conges_attente) ?> demande(s) de congé en attente de validation</strong>
  &nbsp;·&nbsp; <a href="conges.php" style="color:inherit;font-weight:600;text-decoration:underline">Traiter →</a>
</div>
<?php endif; ?>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

  <!-- Présences semaine -->
  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-bar-chart me-2" style="color:var(--rh)"></i>Présences — 7 derniers jours</span>
        <div class="d-flex gap-1">
          <span class="bk">Présents</span>
          <span class="bd">Absents</span>
          <span class="bw">Retards</span>
        </div>
      </div>
      <div class="card-bd">
        <canvas id="chartPresences" height="120"></canvas>
      </div>
    </div>
  </div>

  <!-- Répartition département -->
  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-diagram-3 me-2" style="color:var(--rh)"></i>Par département</span></div>
      <div class="card-bd">
        <?php if (empty($par_departement)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucun employé</div>
        <?php else: ?>
          <canvas id="chartDept" width="180" height="180" style="display:block;margin:0 auto"></canvas>
          <div class="mt-3">
            <?php
            $colors = ['#0F766E','#C8571B','#7C3AED','#0284C7','#D97706','#DC2626'];
            foreach ($par_departement as $i => $d):
                $col = $colors[$i % count($colors)];
            ?>
            <div style="display:flex;justify-content:space-between;font-size:.78rem;padding:.2rem 0">
              <span>
                <span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?=$col?>;margin-right:5px"></span>
                <?= e($d['departement']) ?>
              </span>
              <strong><?= $d['nb'] ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- ── Listes : Congés + Contrats + Sanctions ── -->
<div class="row g-3">

  <!-- Congés en attente -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-calendar-x me-2 text-warning"></i>Congés à valider</span>
        <a href="conges.php" class="btn-out" style="font-size:.74rem;padding:.2rem .6rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($conges_attente)): ?>
          <div style="padding:1.2rem;text-align:center;color:#10B981;font-size:.84rem">
            <i class="bi bi-check-circle-fill me-1"></i>Aucune demande en attente
          </div>
        <?php else: foreach ($conges_attente as $c): ?>
          <div style="padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="font-size:.83rem;font-weight:500"><?= e($c['nom'].' '.$c['prenom']) ?></div>
            <div style="font-size:.74rem;color:var(--muted)">
              <?= ucfirst(e($c['type'])) ?> · <?= fdate($c['date_debut']) ?> → <?= fdate($c['date_fin']) ?>
              (<?= $c['nb_jours'] ?> j)
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

  <!-- Contrats expirants -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-file-earmark-x me-2 text-danger"></i>Contrats expirants</span>
        <a href="contrats.php" class="btn-out" style="font-size:.74rem;padding:.2rem .6rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($contrats_expirants)): ?>
          <div style="padding:1.2rem;text-align:center;color:#10B981;font-size:.84rem">
            <i class="bi bi-check-circle-fill me-1"></i>Aucun contrat expirant
          </div>
        <?php else: foreach ($contrats_expirants as $c):
            $jours_restants = (int)floor((strtotime($c['date_fin'])-time())/86400);
        ?>
          <div style="padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <span style="font-size:.83rem;font-weight:500"><?= e($c['nom'].' '.$c['prenom']) ?></span>
              <span class="bd" style="font-size:.7rem"><?= $jours_restants ?> j</span>
            </div>
            <div style="font-size:.74rem;color:var(--muted)">
              <?= e($c['type']) ?> · Fin : <?= fdate($c['date_fin']) ?>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

  <!-- Sanctions récentes -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-exclamation-circle me-2" style="color:#DC2626"></i>Sanctions récentes</span>
        <a href="sanctions.php" class="btn-out" style="font-size:.74rem;padding:.2rem .6rem">Voir tout</a>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($sanctions_recentes)): ?>
          <div style="padding:1.2rem;text-align:center;color:#10B981;font-size:.84rem">
            <i class="bi bi-check-circle-fill me-1"></i>Aucune sanction récente
          </div>
        <?php else: foreach ($sanctions_recentes as $s): ?>
          <div style="padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <span style="font-size:.83rem;font-weight:500"><?= e($s['nom'].' '.$s['prenom']) ?></span>
              <span class="bd" style="font-size:.7rem"><?= ucfirst(e($s['type'])) ?></span>
            </div>
            <div style="font-size:.74rem;color:var(--muted)"><?= fdate($s['date_sanction']) ?></div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {

    // Graphique présences semaine
    new Chart(document.getElementById('chartPresences').getContext('2d'), {
        type: 'bar',
        data: {
            labels: <?= json_encode(array_column($presences_semaine,'jour')) ?>,
            datasets: [
                { label:'Présents', data:<?= json_encode(array_column($presences_semaine,'presents')) ?>, backgroundColor:'#10B981', borderRadius:4 },
                { label:'Absents',  data:<?= json_encode(array_column($presences_semaine,'absents'))  ?>, backgroundColor:'#EF4444', borderRadius:4 },
                { label:'Retards',  data:<?= json_encode(array_column($presences_semaine,'retards'))  ?>, backgroundColor:'#F59E0B', borderRadius:4 },
            ]
        },
        options: {
            responsive:true,
            plugins:{ legend:{display:false} },
            scales:{
                y:{ beginAtZero:true, ticks:{font:{size:11},stepSize:1}, grid:{color:'rgba(0,0,0,.04)'} },
                x:{ grid:{display:false}, ticks:{font:{size:11}} }
            }
        }
    });

    <?php if (!empty($par_departement)): ?>
    // Donut département
    new Chart(document.getElementById('chartDept').getContext('2d'), {
        type:'doughnut',
        data:{
            labels: <?= json_encode(array_column($par_departement,'departement')) ?>,
            datasets:[{
                data: <?= json_encode(array_map('intval',array_column($par_departement,'nb'))) ?>,
                backgroundColor: <?= json_encode(array_slice($colors ?? ['#0F766E','#C8571B','#7C3AED','#0284C7','#D97706','#DC2626'], 0, count($par_departement))) ?>,
                borderWidth:2, borderColor:'#fff', hoverOffset:5
            }]
        },
        options:{ responsive:false, cutout:'65%', plugins:{ legend:{display:false} } }
    });
    <?php endif; ?>
});
</script>

<?php pageClose(); ?>
