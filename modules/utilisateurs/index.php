<?php
require_once '_init.php';

// ── KPIs principaux ────────────────────────────────────────────
$total_users   = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
$nb_actifs     = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE actif=1")->fetchColumn();
$nb_inactifs   = $total_users - $nb_actifs;
$nb_roles      = (int)$pdo->query("SELECT COUNT(*) FROM roles")->fetchColumn();
$nb_verrouilles = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE verrouille_jusqu IS NOT NULL AND verrouille_jusqu > NOW()")->fetchColumn();

// ── Répartition par rôle ─────────────────────────────────────────
$par_role = $pdo->query("
    SELECT r.nom AS role, COUNT(u.id) AS nb
    FROM roles r
    LEFT JOIN users u ON u.role_id = r.id
    GROUP BY r.id
    ORDER BY nb DESC
")->fetchAll();

// ── Connexions récentes ──────────────────────────────────────────
$connexions_recentes = $pdo->query("
    SELECT l.*, CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM logs_actions l
    LEFT JOIN users u ON l.user_id = u.id
    WHERE l.action = 'login'
    ORDER BY l.created_at DESC LIMIT 8
")->fetchAll();

// ── Évolution des connexions sur 7 jours ─────────────────────────
$evol_7j = [];
for ($i = 6; $i >= 0; $i--) {
    $j = date('Y-m-d', strtotime("-$i days"));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM logs_actions WHERE action='login' AND DATE(created_at)=?");
    $stmt->execute([$j]);
    $evol_7j[] = ['jour' => date('D d/m', strtotime($j)), 'nb' => (int)$stmt->fetchColumn()];
}

// ── Comptes jamais connectés ──────────────────────────────────────
$jamais_connectes = $pdo->query("
    SELECT u.nom, u.prenom, u.email, u.created_at, r.nom AS role
    FROM users u
    LEFT JOIN roles r ON u.role_id = r.id
    WHERE u.dernier_login IS NULL AND u.actif = 1
    ORDER BY u.created_at DESC
")->fetchAll();

// ── Comptes verrouillés (détail) ────────────────────────────────
$comptes_verrouilles = $pdo->query("
    SELECT u.nom, u.prenom, u.email, u.tentatives, u.verrouille_jusqu, u.id
    FROM users u
    WHERE u.verrouille_jusqu IS NOT NULL AND u.verrouille_jusqu > NOW()
")->fetchAll();

pageOpen('Tableau de bord', 'Vue d\'ensemble des comptes et de la sécurité', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🔐 Utilisateurs & Sécurité</div>
    <div class="page-sub">Administration des comptes, rôles et accès</div>
  </div>
  <div class="d-flex gap-2">
    <a href="roles.php" class="btn-out"><i class="bi bi-shield-lock"></i> Rôles & droits</a>
    <a href="utilisateurs.php" class="btn-usr"><i class="bi bi-person-plus"></i> Nouvel utilisateur</a>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-people" style="color:var(--usr)"></i>
      <div class="kpi-val" style="color:var(--usr)"><?= $total_users ?></div>
      <div class="kpi-lbl">Comptes au total</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-person-check" style="color:#10B981"></i>
      <div class="kpi-val"><?= $nb_actifs ?></div>
      <div class="kpi-lbl">Comptes actifs</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-shield" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= $nb_roles ?></div>
      <div class="kpi-lbl">Rôles définis</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-lock" style="color:<?= $nb_verrouilles>0?'#DC2626':'#10B981' ?>"></i>
      <div class="kpi-val" style="color:<?= $nb_verrouilles>0?'#DC2626':'inherit' ?>"><?= $nb_verrouilles ?></div>
      <div class="kpi-lbl">Comptes verrouillés</div>
    </div>
  </div>

</div>

<!-- ── Alerte comptes verrouillés ── -->
<?php if ($nb_verrouilles > 0): ?>
<div class="flash-err mb-3">
  <i class="bi bi-exclamation-triangle-fill"></i>
  <strong><?= $nb_verrouilles ?> compte(s)</strong> actuellement verrouillé(s) après plusieurs échecs de connexion.
  <a href="utilisateurs.php" style="color:#991B1B;text-decoration:underline;margin-left:.3rem">Voir et déverrouiller</a>
</div>
<?php endif; ?>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

  <div class="col-lg-8">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-bar-chart me-2" style="color:var(--usr)"></i>Connexions — 7 derniers jours</span></div>
      <div class="card-bd"><canvas id="chartEvol" height="110"></canvas></div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-pie-chart me-2" style="color:var(--usr)"></i>Répartition par rôle</span></div>
      <div class="card-bd">
        <?php if (empty($par_role)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucun rôle</div>
        <?php else: ?>
          <canvas id="chartRoles" width="180" height="180" style="display:block;margin:0 auto"></canvas>
          <div class="mt-3">
            <?php
            $colors = ['#BE123C','#0F766E','#7C3AED','#0284C7','#D97706','#10B981','#DC2626','#4338CA'];
            foreach ($par_role as $i => $r): $col = $colors[$i % count($colors)]; ?>
            <div style="display:flex;justify-content:space-between;font-size:.76rem;padding:.18rem 0">
              <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?=$col?>;margin-right:5px"></span><?= e($r['role']) ?></span>
              <strong><?= $r['nb'] ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

</div>

<div class="row g-3 mb-4">

  <!-- Connexions récentes -->
  <div class="col-lg-7">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-box-arrow-in-right me-2"></i>Connexions récentes</span>
        <a href="journal.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Journal complet</a>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($connexions_recentes)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucune connexion enregistrée</div>
        <?php else: ?>
        <table class="table table-hover mb-0">
          <thead class="table-light"><tr><th>Utilisateur</th><th>Date/Heure</th><th>IP</th></tr></thead>
          <tbody>
          <?php foreach ($connexions_recentes as $c): ?>
            <tr>
              <td style="font-size:.84rem"><?= e($c['operateur'] ?: '—') ?></td>
              <td style="font-size:.78rem;color:var(--muted)"><?= fdatetime($c['created_at']) ?></td>
              <td style="font-size:.76rem;color:var(--muted);font-family:monospace"><?= e($c['ip'] ?: '—') ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Comptes jamais connectés -->
  <div class="col-lg-5">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-person-dash me-2" style="color:#D97706"></i>Jamais connectés</span></div>
      <div class="card-bd p-0">
        <?php if (empty($jamais_connectes)): ?>
          <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Tous les comptes actifs se sont déjà connectés ✅</div>
        <?php else: foreach ($jamais_connectes as $j): ?>
          <div style="padding:.6rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <strong style="font-size:.84rem"><?= e($j['nom'].' '.$j['prenom']) ?></strong>
              <span class="bfn" style="font-size:.68rem"><?= e($j['role']) ?></span>
            </div>
            <div style="font-size:.74rem;color:var(--muted)"><?= e($j['email']) ?> · créé le <?= fdate($j['created_at']) ?></div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>

</div>

<!-- ── Comptes verrouillés (détail) ── -->
<?php if (!empty($comptes_verrouilles)): ?>
<div class="card-n">
  <div class="card-hd"><span><i class="bi bi-lock-fill me-2" style="color:#DC2626"></i>Comptes verrouillés</span></div>
  <div class="card-bd p-0">
    <table class="table table-hover mb-0">
      <thead class="table-light"><tr><th>Utilisateur</th><th>Email</th><th>Tentatives</th><th>Verrouillé jusqu'à</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($comptes_verrouilles as $v): ?>
        <tr>
          <td style="font-weight:500"><?= e($v['nom'].' '.$v['prenom']) ?></td>
          <td style="font-size:.82rem"><?= e($v['email']) ?></td>
          <td><span class="bd"><?= $v['tentatives'] ?></span></td>
          <td style="font-size:.8rem"><?= fdatetime($v['verrouille_jusqu']) ?></td>
          <td>
            <form method="POST" action="utilisateurs.php" style="display:inline">
              <input type="hidden" name="action" value="deverrouiller">
              <input type="hidden" name="id" value="<?= $v['id'] ?>">
              <button class="btn btn-sm btn-outline-warning py-0"><i class="bi bi-unlock"></i> Déverrouiller</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {

    new Chart(document.getElementById('chartEvol').getContext('2d'), {
        type: 'line',
        data: {
            labels: <?= json_encode(array_column($evol_7j,'jour')) ?>,
            datasets: [{
                label: 'Connexions',
                data: <?= json_encode(array_column($evol_7j,'nb')) ?>,
                borderColor: '#BE123C',
                backgroundColor: 'rgba(190,18,60,.1)',
                tension: 0.25, fill: true,
                pointRadius: 4, pointBackgroundColor: '#BE123C'
            }]
        },
        options: {
            responsive: true,
            plugins: { legend: { display: false } },
            scales: {
                y: { beginAtZero: true, ticks: { font:{size:11}, stepSize:1 }, grid: { color:'rgba(0,0,0,.04)' } },
                x: { grid: { display:false }, ticks: { font:{size:11} } }
            }
        }
    });

    <?php if (!empty($par_role)): ?>
    new Chart(document.getElementById('chartRoles').getContext('2d'), {
        type: 'doughnut',
        data: {
            labels: <?= json_encode(array_column($par_role,'role')) ?>,
            datasets: [{
                data: <?= json_encode(array_map('intval', array_column($par_role,'nb'))) ?>,
                backgroundColor: <?= json_encode(array_slice(['#BE123C','#0F766E','#7C3AED','#0284C7','#D97706','#10B981','#DC2626','#4338CA'], 0, count($par_role))) ?>,
                borderWidth: 2, borderColor: '#fff', hoverOffset: 5
            }]
        },
        options: { responsive: false, cutout: '65%', plugins: { legend: { display:false } } }
    });
    <?php endif; ?>
});
</script>

<?php pageClose(); ?>