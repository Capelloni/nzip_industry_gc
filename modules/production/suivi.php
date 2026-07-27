<?php
require_once '_init.php';

// ── AJAX : mise à jour progression ───────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'update_progression') {
    $id           = (int)($_POST['id']            ?? 0);
    $qte_produite = (float)str_replace(',','.', $_POST['qte_produite'] ?? 0);
    $observations = trim($_POST['observations']   ?? '');
    if ($id === 0) jsonErr('ID manquant.');
    $pdo->prepare("UPDATE productions SET qte_produite=?, observations=? WHERE id=? AND statut='en cours'")
        ->execute([$qte_produite, $observations, $id]);
    jsonOk('Progression mise à jour.');
}

// ── Détail d'un ordre spécifique ──────────────────────────────
$id_detail = (int)($_GET['id'] ?? 0);
$detail    = null;

if ($id_detail > 0) {
    $stmt = $pdo->prepare("
        SELECT p.*, r.nom AS recette_nom, r.qte_produite AS recette_batch,
               pf.nom AS produit_fini, pf.unite, pf.prix_unitaire,
               CONCAT(u.nom,' ',u.prenom) AS operateur
        FROM productions p
        JOIN recettes r   ON p.recette_id       = r.id
        JOIN produits pf  ON r.produit_fini_id   = pf.id
        LEFT JOIN users u ON p.user_id           = u.id
        WHERE p.id = ?
    ");
    $stmt->execute([$id_detail]);
    $detail = $stmt->fetch();

    if ($detail) {
        // Consommations détaillées
        $cons = $pdo->prepare("
            SELECT dp.*, p.nom, p.code, p.unite, p.prix_unitaire,
                   COALESCE(s.quantite,0) AS stock_actuel
            FROM details_production dp
            JOIN produits p ON dp.produit_id = p.id
            LEFT JOIN stocks s ON s.produit_id = p.id AND s.depot='Principal'
            WHERE dp.production_id = ?
            ORDER BY p.nom
        ");
        $cons->execute([$id_detail]);
        $detail['consommations'] = $cons->fetchAll();

        // Mouvements liés à cet OF
        $mvts = $pdo->prepare("
            SELECT ms.*, p.nom AS produit, p.unite
            FROM mouvements_stock ms
            JOIN produits p ON ms.produit_id = p.id
            WHERE ms.motif LIKE '%production%' OR ms.reference = ?
            ORDER BY ms.date_mouv DESC
            LIMIT 20
        ");
        $mvts->execute([$detail['ordre_fabrication']]);
        $detail['mouvements'] = $mvts->fetchAll();
    }
}

// ── Filtres liste ─────────────────────────────────────────────
$filtre_statut = $_GET['statut']  ?? 'en cours';
$filtre_mois   = $_GET['mois']    ?? date('Y-m');

$sql = "
    SELECT p.id, p.ordre_fabrication, p.statut, p.qte_prevue, p.qte_produite,
           p.qte_pertes, p.date_debut, p.date_fin, p.observations, p.created_at,
           r.nom AS recette_nom,
           pf.nom AS produit_fini, pf.unite,
           CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM productions p
    JOIN recettes r   ON p.recette_id     = r.id
    JOIN produits pf  ON r.produit_fini_id = pf.id
    LEFT JOIN users u ON p.user_id         = u.id
    WHERE 1=1
";
$params = [];
if ($filtre_statut !== 'tous') { $sql .= " AND p.statut=?"; $params[] = $filtre_statut; }
if ($filtre_mois)  { $sql .= " AND DATE_FORMAT(p.date_debut,'%Y-%m')=?"; $params[] = $filtre_mois; }
$sql .= " ORDER BY p.created_at DESC LIMIT 300";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$productions = $stmt->fetchAll();

// ── Stats globales période ────────────────────────────────────
$stats = $pdo->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(statut='planifié')  AS planifies,
        SUM(statut='en cours')  AS en_cours,
        SUM(statut='terminé')   AS termines,
        SUM(statut='annulé')    AS annules,
        COALESCE(AVG(CASE WHEN statut='terminé' AND qte_prevue>0 THEN qte_produite/qte_prevue*100 END),0) AS rdt_moyen,
        COALESCE(SUM(CASE WHEN statut='terminé' THEN qte_produite END),0) AS total_produit,
        COALESCE(SUM(CASE WHEN statut='terminé' THEN qte_pertes   END),0) AS total_pertes
    FROM productions
    WHERE DATE_FORMAT(date_debut,'%Y-%m')=?
");
$stats->execute([$filtre_mois]);
$stats = $stats->fetch();

// ── Tendance rendement par semaine (4 dernières) ──────────────
$tendance = $pdo->query("
    SELECT YEARWEEK(date_debut,1) AS semaine,
           ROUND(AVG(qte_produite/NULLIF(qte_prevue,0)*100),1) AS rdt,
           COUNT(*) AS nb
    FROM productions
    WHERE statut='terminé' AND date_debut >= DATE_SUB(CURDATE(), INTERVAL 28 DAY)
    GROUP BY YEARWEEK(date_debut,1)
    ORDER BY semaine ASC
")->fetchAll();

$labels_t = array_map(fn($t) => 'S'.$t['semaine'], $tendance);
$data_rdt  = array_map(fn($t) => (float)$t['rdt'], $tendance);

pageOpen('Suivi de production', 'Tableau de suivi en temps réel', 'suivi');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📊 Suivi de production</div>
    <div class="page-sub">Période : <?= date('F Y', strtotime($filtre_mois.'-01')) ?></div>
  </div>
  <div class="d-flex gap-2">
    <a href="ordres.php?action=nouveau" class="btn-prod">
      <i class="bi bi-plus-lg"></i> Nouvel ordre
    </a>
  </div>
</div>

<?php if ($detail): // ── VUE DÉTAIL D'UN ORDRE ─────────────────
    $rdt = rendement($detail['qte_produite'], $detail['qte_prevue']);
    $rdt_color = $rdt >= 90 ? '#10B981' : ($rdt >= 70 ? '#F59E0B' : '#EF4444');
?>

<!-- Fil d'Ariane -->
<div style="margin-bottom:1rem;font-size:.82rem;color:var(--muted)">
  <a href="suivi.php" style="color:var(--prod);text-decoration:none">← Retour au suivi</a>
  &nbsp;/&nbsp; <?= e($detail['ordre_fabrication']) ?>
</div>

<!-- En-tête détail -->
<div class="card-n mb-3">
  <div class="card-bd">
    <div class="row g-3 align-items-center">
      <div class="col-md-5">
        <div style="font-size:1.1rem;font-weight:700"><?= e($detail['ordre_fabrication']) ?></div>
        <div style="font-size:.84rem;color:var(--muted);margin-top:2px">
          <?= e($detail['recette_nom']) ?> → <span class="bpr"><?= e($detail['produit_fini']) ?></span>
        </div>
        <div style="font-size:.78rem;color:var(--muted);margin-top:4px">
          <i class="bi bi-person-circle me-1"></i><?= e($detail['operateur'] ?? 'Système') ?>
          &nbsp;·&nbsp; Créé le <?= fdatetime($detail['created_at']) ?>
        </div>
      </div>
      <div class="col-md-4">
        <div style="margin-bottom:.4rem;font-size:.75rem;font-weight:500;color:var(--muted);text-transform:uppercase">Avancement</div>
        <?php
            $pct_av = $detail['qte_prevue']>0 ? min(100,round($detail['qte_produite']/$detail['qte_prevue']*100)) : 0;
            $col_av = $detail['statut']==='terminé' ? '#10B981' : '#3B82F6';
        ?>
        <div class="prog-bar" style="height:12px;margin-bottom:4px">
          <div class="prog-fill" style="width:<?=$pct_av?>%;background:<?=$col_av?>"></div>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:.78rem">
          <span><?= fmt($detail['qte_produite'],2) ?> / <?= fmt($detail['qte_prevue'],2) ?> <?= e($detail['unite']) ?></span>
          <strong style="color:<?=$col_av?>"><?= $pct_av ?>%</strong>
        </div>
      </div>
      <div class="col-md-3 text-end">
        <?= badgeStatut($detail['statut']) ?>
        <div style="margin-top:.5rem;font-size:.78rem;color:var(--muted)">
          <?= fdate($detail['date_debut']) ?> → <?= $detail['date_fin'] ? fdate($detail['date_fin']) : 'En cours' ?>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="row g-3 mb-3">

  <!-- Mise à jour progression (si en cours) -->
  <?php if ($detail['statut'] === 'en cours'): ?>
  <div class="col-md-4">
    <div class="card-n h-100">
      <div class="card-hd"><span><i class="bi bi-pencil-square me-2" style="color:var(--prod)"></i>Mettre à jour</span></div>
      <div class="card-bd">
        <form method="POST" action="ordres.php">
          <input type="hidden" name="action" value="terminer">
          <input type="hidden" name="id"     value="<?= $detail['id'] ?>">
          <div class="mb-3">
            <label class="fl-label">Quantité produite à ce stade</label>
            <div class="input-group">
              <input type="number" name="qte_produite" class="form-control"
                     value="<?= $detail['qte_produite'] ?>" min="0" step="0.001">
              <span class="input-group-text" style="font-size:.82rem"><?= e($detail['unite']) ?></span>
            </div>
          </div>
          <div class="mb-3">
            <label class="fl-label">Pertes constatées</label>
            <div class="input-group">
              <input type="number" name="qte_pertes" class="form-control" value="<?= $detail['qte_pertes'] ?>" min="0" step="0.001">
              <span class="input-group-text" style="font-size:.82rem"><?= e($detail['unite']) ?></span>
            </div>
          </div>
          <div class="mb-3">
            <label class="fl-label">Dépôt destination</label>
            <select name="depot_dest" class="form-select">
              <option value="Principal">Principal</option>
              <option value="Secondaire">Secondaire</option>
              <option value="Production">Production</option>
            </select>
          </div>
          <button type="submit" class="btn-prod w-100" style="justify-content:center">
            <i class="bi bi-check-lg me-1"></i> Clôturer la production
          </button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Consommations -->
  <div class="col-md-<?= $detail['statut']==='en cours' ? '8' : '12' ?>">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-flask me-2" style="color:var(--prod)"></i>Consommations de matières premières</span>
        <?php if ($detail['statut']==='terminé'): ?>
          <span style="font-size:.78rem;color:#10B981"><i class="bi bi-check-circle-fill me-1"></i>Production clôturée</span>
        <?php endif; ?>
      </div>
      <div class="card-bd p-0">
        <?php if (empty($detail['consommations'])): ?>
          <div style="padding:1.2rem;text-align:center;color:var(--muted);font-size:.84rem">Aucun détail disponible</div>
        <?php else: ?>
        <table class="table table-sm mb-0">
          <thead class="table-light">
            <tr><th>Ingrédient</th><th>Code</th><th>Prévu</th><th>Consommé</th><th>Écart</th><th>Stock restant</th></tr>
          </thead>
          <tbody>
          <?php foreach ($detail['consommations'] as $c):
            $ecart    = $c['qte_consommee'] - $c['qte_prevue'];
            $ecart_cl = abs($ecart) < 0.001 ? 'var(--muted)' : ($ecart > 0 ? '#EF4444' : '#10B981');
            $ecart_lbl= abs($ecart) < 0.001 ? 'Conforme' : (($ecart > 0 ? '+' : '') . fmt($ecart,3));
          ?>
            <tr>
              <td><strong><?= e($c['nom']) ?></strong></td>
              <td><code style="font-size:.73rem"><?= e($c['code']) ?></code></td>
              <td><?= fmt($c['qte_prevue'],3) ?> <?= e($c['unite']) ?></td>
              <td>
                <?php if ($c['qte_consommee'] > 0): ?>
                  <strong><?= fmt($c['qte_consommee'],3) ?></strong> <?= e($c['unite']) ?>
                <?php else: ?>
                  <span style="color:var(--muted)">—</span>
                <?php endif; ?>
              </td>
              <td style="color:<?= $ecart_cl ?>;font-weight:500"><?= $ecart_lbl ?></td>
              <td style="font-size:.78rem">
                <span style="color:<?= $c['stock_actuel']<=0?'#EF4444':'#10B981' ?>">
                  <?= fmt($c['stock_actuel'],3) ?> <?= e($c['unite']) ?>
                </span>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- Observations -->
<?php if (!empty($detail['observations'])): ?>
<div class="card-n mb-3">
  <div class="card-hd"><span><i class="bi bi-chat-text me-2"></i>Observations</span></div>
  <div class="card-bd" style="font-size:.85rem"><?= e($detail['observations']) ?></div>
</div>
<?php endif; ?>

<?php else: // ── VUE LISTE SUIVI ─────────────────────────────── ?>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-3">
        <label class="fl-label">Statut</label>
        <select name="statut" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="tous"     <?= $filtre_statut==='tous'      ?'selected':'' ?>>Tous</option>
          <option value="planifié" <?= $filtre_statut==='planifié'  ?'selected':'' ?>>Planifiés</option>
          <option value="en cours" <?= $filtre_statut==='en cours'  ?'selected':'' ?>>En cours</option>
          <option value="terminé"  <?= $filtre_statut==='terminé'   ?'selected':'' ?>>Terminés</option>
          <option value="annulé"   <?= $filtre_statut==='annulé'    ?'selected':'' ?>>Annulés</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="fl-label">Mois</label>
        <input type="month" name="mois" class="form-control form-control-sm"
               value="<?= e($filtre_mois) ?>" onchange="this.form.submit()">
      </div>
      <div class="col-md-6">
        <div class="row g-2">
          <?php foreach ([
            ['Productions','#','#3B82F6',(int)$stats['total']],
            ['Rendement moy.','%','#10B981',round($stats['rdt_moyen'],1)],
            ['Qté produite','kg','var(--sp)',round($stats['total_produit'],1)],
            ['Pertes','kg','#EF4444',round($stats['total_pertes'],1)],
          ] as [$lbl,$unit,$col,$val]): ?>
          <div class="col-3">
            <div style="background:#F5F0EB;border-radius:8px;padding:.5rem;text-align:center">
              <div style="font-size:.95rem;font-weight:700;color:<?=$col?>"><?=$val?><?=$unit?></div>
              <div style="font-size:.65rem;color:var(--muted);text-transform:uppercase"><?=$lbl?></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </form>
  </div>
</div>

<!-- Tendance rendement -->
<?php if (!empty($tendance)): ?>
<div class="card-n mb-3">
  <div class="card-hd"><span><i class="bi bi-graph-up me-2" style="color:var(--prod)"></i>Tendance rendement — 4 dernières semaines</span></div>
  <div class="card-bd" style="padding:.8rem 1rem">
    <canvas id="chartTendance" height="70"></canvas>
  </div>
</div>
<?php endif; ?>

<!-- Tableau suivi -->
<div class="card-n">
  <div class="card-hd">
    <span><i class="bi bi-table me-2"></i><?= count($productions) ?> production(s)</span>
  </div>
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblSuivi" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>N° OF</th><th>Recette</th><th>Produit</th>
            <th>Avancement</th><th>Pertes</th><th>Rendement</th>
            <th>Début</th><th>Fin</th><th>Statut</th><th></th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($productions)): ?>
          <tr><td colspan="10" class="text-center text-muted py-4">Aucune production pour cette période</td></tr>
        <?php else: foreach ($productions as $p):
            $pct = $p['qte_prevue']>0 ? min(100,round($p['qte_produite']/$p['qte_prevue']*100)) : 0;
            $rdt = rendement($p['qte_produite'], $p['qte_prevue']);
            $rdt_c = $rdt>=90?'#10B981':($rdt>=70?'#F59E0B':'#EF4444');
            $bar_c = $p['statut']==='terminé'?$rdt_c:'#3B82F6';
            $retard = in_array($p['statut'],['planifié','en cours']) && !empty($p['date_fin']) && $p['date_fin']<date('Y-m-d');
        ?>
          <tr <?= $retard?'style="background:rgba(239,68,68,.04)"':'' ?>>
            <td>
              <a href="suivi.php?id=<?=$p['id']?>" style="color:var(--prod);text-decoration:none;font-weight:500">
                <code><?= e($p['ordre_fabrication']) ?></code>
              </a>
              <?= $retard?'<span class="bd" style="font-size:.67rem;margin-left:2px">Retard</span>':'' ?>
            </td>
            <td style="font-size:.8rem;max-width:120px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e($p['recette_nom']) ?></td>
            <td><span class="bpr" style="font-size:.72rem"><?= e($p['produit_fini']) ?></span></td>
            <td style="min-width:140px">
              <div style="display:flex;align-items:center;gap:6px">
                <div class="prog-bar" style="flex:1;height:6px">
                  <div class="prog-fill" style="width:<?=$pct?>%;background:<?=$bar_c?>"></div>
                </div>
                <span style="font-size:.73rem;white-space:nowrap;color:<?=$bar_c?>;font-weight:500">
                  <?= fmt($p['qte_produite'],1) ?>/<?= fmt($p['qte_prevue'],1) ?> <?= e($p['unite']) ?>
                </span>
              </div>
            </td>
            <td style="font-size:.78rem;color:#EF4444">
              <?= $p['qte_pertes']>0 ? fmt($p['qte_pertes'],2).' '.e($p['unite']) : '—' ?>
            </td>
            <td>
              <?php if ($p['statut']==='terminé'): ?>
                <span style="font-weight:600;color:<?=$rdt_c?>;font-size:.82rem"><?=$rdt?>%</span>
              <?php else: ?>
                <span style="color:var(--muted)">—</span>
              <?php endif; ?>
            </td>
            <td style="font-size:.78rem"><?= fdate($p['date_debut']) ?></td>
            <td style="font-size:.78rem"><?= $p['date_fin']?fdate($p['date_fin']):'—' ?></td>
            <td><?= badgeStatut($p['statut']) ?></td>
            <td>
              <a href="suivi.php?id=<?=$p['id']?>" class="btn btn-sm btn-outline-secondary py-0" title="Détails">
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

<?php if (!empty($tendance)): ?>
<script>
document.addEventListener('DOMContentLoaded', () => {
  new Chart(document.getElementById('chartTendance').getContext('2d'), {
    type: 'line',
    data: {
      labels: <?= json_encode($labels_t) ?>,
      datasets: [{
        label: 'Rendement moyen (%)',
        data: <?= json_encode($data_rdt) ?>,
        borderColor: '#7C3AED',
        backgroundColor: 'rgba(124,58,237,.08)',
        borderWidth: 2.5,
        pointRadius: 5,
        pointBackgroundColor: '#7C3AED',
        fill: true,
        tension: 0.4,
      }]
    },
    options: {
      responsive: true,
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: { label: ctx => ' Rendement : ' + ctx.parsed.y + '%' } }
      },
      scales: {
        y: {
          beginAtZero: false, min: 0, max: 100,
          ticks: { font:{size:11}, callback: v => v + '%' },
          grid: { color:'rgba(0,0,0,.04)' }
        },
        x: { grid:{ display:false }, ticks:{ font:{size:11} } }
      }
    }
  });
});
</script>
<?php endif; ?>

<?php endif; // fin vue liste ?>

<script>
$(document).ready(function(){
  if($('#tblSuivi').length){
    $('#tblSuivi').DataTable({ order:[[6,'desc']] });
  }
});
</script>

<?php pageClose(); ?>
