<?php
require_once '_init.php';

// ── AJAX : pointage rapide ────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'pointer') {
    $employe_id = (int)($_POST['employe_id'] ?? 0);
    $type       = $_POST['type'] ?? 'arrivee'; // arrivee | depart
    $jour       = date('Y-m-d');
    $heure      = date('H:i:s');

    if ($employe_id === 0) jsonErr('Employé requis.');

    $ex = $pdo->prepare("SELECT id, heure_arrivee, heure_depart FROM presences WHERE employe_id=? AND jour=?");
    $ex->execute([$employe_id, $jour]);
    $row = $ex->fetch();

    // Déterminer si retard (après 8h00)
    $statut = 'présent';
    if ($type === 'arrivee' && $heure > '08:15:00') $statut = 'retard';

    if ($row) {
        if ($type === 'arrivee' && !$row['heure_arrivee']) {
            $pdo->prepare("UPDATE presences SET heure_arrivee=?, statut=? WHERE id=?")->execute([$heure, $statut, $row['id']]);
        } elseif ($type === 'depart') {
            $pdo->prepare("UPDATE presences SET heure_depart=? WHERE id=?")->execute([$heure, $row['id']]);
        }
    } else {
        if ($type === 'arrivee') {
            $pdo->prepare("INSERT INTO presences (employe_id,jour,heure_arrivee,statut) VALUES (?,?,?,?)")
                ->execute([$employe_id, $jour, $heure, $statut]);
        }
    }
    jsonOk('Pointage enregistré : ' . ($type==='arrivee'?'Arrivée':'Départ') . ' à ' . $heure);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Pointage manuel / correction
    if ($action === 'enregistrer') {
        $employe_id = (int)($_POST['employe_id'] ?? 0);
        $jour       = $_POST['jour'] ?? date('Y-m-d');
        $h_arrivee  = $_POST['heure_arrivee'] ?? null;
        $h_depart   = $_POST['heure_depart']  ?? null;
        $statut     = $_POST['statut']        ?? 'présent';
        $note       = trim($_POST['note']     ?? '');

        if ($employe_id === 0) { flashErr('Employé obligatoire.'); header('Location: presences.php'); exit; }

        $ex = $pdo->prepare("SELECT id FROM presences WHERE employe_id=? AND jour=?");
        $ex->execute([$employe_id, $jour]);
        if ($ex->fetch()) {
            $pdo->prepare("UPDATE presences SET heure_arrivee=?,heure_depart=?,statut=?,note=? WHERE employe_id=? AND jour=?")
                ->execute([$h_arrivee?:null, $h_depart?:null, $statut, $note, $employe_id, $jour]);
            flashOk('Présence mise à jour.');
        } else {
            $pdo->prepare("INSERT INTO presences (employe_id,jour,heure_arrivee,heure_depart,statut,note) VALUES (?,?,?,?,?,?)")
                ->execute([$employe_id, $jour, $h_arrivee?:null, $h_depart?:null, $statut, $note]);
            flashOk('Présence enregistrée.');
        }
        header('Location: presences.php?jour='.$jour); exit;
    }

    // Marquer tous présents (pointage groupé)
    if ($action === 'tous_presents') {
        $jour = $_POST['jour'] ?? date('Y-m-d');
        $employes = $pdo->query("SELECT id FROM employes WHERE statut='actif'")->fetchAll();
        $n = 0;
        foreach ($employes as $e) {
            $ex = $pdo->prepare("SELECT id FROM presences WHERE employe_id=? AND jour=?");
            $ex->execute([$e['id'], $jour]);
            if (!$ex->fetch()) {
                $pdo->prepare("INSERT INTO presences (employe_id,jour,heure_arrivee,statut) VALUES (?,?,?,'présent')")
                    ->execute([$e['id'], $jour, '08:00:00']);
                $n++;
            }
        }
        flashOk("$n employé(s) marqué(s) présent(s).");
        header('Location: presences.php?jour='.$jour); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$jour_select = $_GET['jour'] ?? date('Y-m-d');

// Présences du jour pour tous les employés actifs
$presences = $pdo->prepare("
    SELECT e.id AS employe_id, e.matricule, e.nom, e.prenom, e.poste, e.departement,
           p.id AS presence_id, p.heure_arrivee, p.heure_depart, p.statut, p.note
    FROM employes e
    LEFT JOIN presences p ON p.employe_id = e.id AND p.jour = ?
    WHERE e.statut = 'actif'
    ORDER BY e.nom, e.prenom
");
$presences->execute([$jour_select]);
$presences = $presences->fetchAll();

// Stats du jour
$nb_total    = count($presences);
$nb_presents = count(array_filter($presences, fn($p) => in_array($p['statut'], ['présent','retard'])));
$nb_absents  = count(array_filter($presences, fn($p) => $p['statut'] === 'absent' || $p['statut'] === null));
$nb_retards  = count(array_filter($presences, fn($p) => $p['statut'] === 'retard'));
$nb_conges   = count(array_filter($presences, fn($p) => $p['statut'] === 'congé'));

// Historique 7 derniers jours (pour graphique)
$historique_7j = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $stmt = $pdo->prepare("SELECT SUM(statut IN ('présent','retard')) AS p, SUM(statut='absent') AS a FROM presences WHERE jour=?");
    $stmt->execute([$d]);
    $r = $stmt->fetch();
    $historique_7j[] = ['jour'=>date('d/m',strtotime($d)),'p'=>(int)($r['p']??0),'a'=>(int)($r['a']??0)];
}

$employes_liste = $pdo->query("SELECT id, nom, prenom, matricule FROM employes WHERE statut='actif' ORDER BY nom")->fetchAll();

pageOpen('Présences', 'Pointage et suivi quotidien', 'presences');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📅 Présences</div>
    <div class="page-sub"><?= date('l d F Y', strtotime($jour_select)) ?></div>
  </div>
  <div class="d-flex gap-2">
    <input type="date" value="<?= e($jour_select) ?>" class="form-control form-control-sm" style="width:150px"
           onchange="window.location='presences.php?jour='+this.value">
    <form method="POST" style="display:inline">
      <input type="hidden" name="action" value="tous_presents">
      <input type="hidden" name="jour" value="<?= e($jour_select) ?>">
      <button type="submit" class="btn-rh" onclick="return confirm('Marquer tous les employés non pointés comme présents ?')">
        <i class="bi bi-check2-all"></i> Tous présents
      </button>
    </form>
  </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-2">
    <div class="kpi"><i class="bi bi-people" style="color:var(--rh)"></i>
      <div class="kpi-val"><?=$nb_total?></div><div class="kpi-lbl">Total actifs</div></div>
  </div>
  <div class="col-6 col-md-2">
    <div class="kpi"><i class="bi bi-check-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?=$nb_presents?></div><div class="kpi-lbl">Présents</div></div>
  </div>
  <div class="col-6 col-md-2">
    <div class="kpi"><i class="bi bi-x-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:<?=$nb_absents>0?'#EF4444':'#10B981'?>"><?=$nb_absents?></div><div class="kpi-lbl">Absents</div></div>
  </div>
  <div class="col-6 col-md-2">
    <div class="kpi"><i class="bi bi-clock" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?=$nb_retards?></div><div class="kpi-lbl">Retards</div></div>
  </div>
  <div class="col-6 col-md-2">
    <div class="kpi"><i class="bi bi-airplane" style="color:#7C3AED"></i>
      <div class="kpi-val"><?=$nb_conges?></div><div class="kpi-lbl">En congé</div></div>
  </div>
  <div class="col-6 col-md-2">
    <div class="kpi"><i class="bi bi-percent" style="color:var(--rh)"></i>
      <div class="kpi-val"><?= $nb_total>0?round($nb_presents/$nb_total*100):0 ?>%</div><div class="kpi-lbl">Taux présence</div></div>
  </div>
</div>

<div class="row g-3">

  <!-- Liste pointage -->
  <div class="col-lg-8">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-list-check me-2"></i>Pointage du jour</span></div>
      <div class="card-bd p-0">
        <div class="table-responsive">
          <table id="tblPresences" class="table table-hover mb-0">
            <thead class="table-light">
              <tr>
                <th>Employé</th><th>Poste</th>
                <th>Arrivée</th><th>Départ</th><th>Statut</th><th>Action</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach ($presences as $p): ?>
              <tr>
                <td>
                  <strong style="font-size:.83rem"><?= e($p['nom'].' '.$p['prenom']) ?></strong>
                  <div style="font-size:.71rem;color:var(--muted)"><?= e($p['matricule']) ?></div>
                </td>
                <td style="font-size:.8rem"><?= e($p['poste'] ?: '—') ?></td>
                <td style="font-size:.82rem">
                  <?= $p['heure_arrivee'] ? substr($p['heure_arrivee'],0,5) : '<span style="color:var(--muted)">—</span>' ?>
                </td>
                <td style="font-size:.82rem">
                  <?= $p['heure_depart'] ? substr($p['heure_depart'],0,5) : '<span style="color:var(--muted)">—</span>' ?>
                </td>
                <td><?= badgePresence($p['statut'] ?? 'absent') ?></td>
                <td>
                  <button class="btn btn-sm btn-outline-primary py-0" title="Modifier"
                    onclick="ouvrirPointage(<?= $p['employe_id'] ?>,'<?= e($p['nom'].' '.$p['prenom']) ?>','<?= $p['heure_arrivee']?:'' ?>','<?= $p['heure_depart']?:'' ?>','<?= $p['statut']?:'présent' ?>','<?= e($p['note']??'') ?>')">
                    <i class="bi bi-pencil"></i>
                  </button>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>

  <!-- Panneau droit -->
  <div class="col-lg-4">

    <!-- Pointage rapide -->
    <div class="card-n mb-3">
      <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Pointage rapide</span></div>
      <div class="card-bd">
        <div class="mb-3">
          <label class="fl-label">Employé</label>
          <select id="rapideEmploye" class="form-select">
            <option value="">-- Sélectionner --</option>
            <?php foreach ($employes_liste as $e): ?>
            <option value="<?= $e['id'] ?>"><?= e($e['nom'].' '.$e['prenom']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="d-flex gap-2">
          <button class="btn-rh flex-fill" style="justify-content:center" onclick="pointageRapide('arrivee')">
            <i class="bi bi-box-arrow-in-right"></i> Arrivée
          </button>
          <button class="btn-out flex-fill" style="justify-content:center" onclick="pointageRapide('depart')">
            <i class="bi bi-box-arrow-right"></i> Départ
          </button>
        </div>
        <div id="heureActuelle" style="text-align:center;margin-top:.8rem;font-size:1.3rem;font-weight:700;color:var(--rh)"></div>
      </div>
    </div>

    <!-- Tendance 7 jours -->
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-graph-up me-2"></i>Tendance — 7 jours</span></div>
      <div class="card-bd">
        <canvas id="chartTendance" height="140"></canvas>
      </div>
    </div>
  </div>

</div>

<!-- ══ MODAL POINTAGE MANUEL ══ -->
<div class="modal fade" id="modalPointage" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="enregistrer">
        <input type="hidden" name="employe_id" id="pEmployeId">
        <input type="hidden" name="jour" value="<?= e($jour_select) ?>">
        <div class="modal-header" style="background:var(--rh-light)">
          <h5 class="modal-title" id="pTitre">Modifier le pointage</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Heure arrivée</label>
              <input type="time" name="heure_arrivee" id="pArrivee" class="form-control">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Heure départ</label>
              <input type="time" name="heure_depart" id="pDepart" class="form-control">
            </div>
            <div class="col-12">
              <label class="fl-label">Statut</label>
              <select name="statut" id="pStatut" class="form-select">
                <option value="présent">Présent</option>
                <option value="absent">Absent</option>
                <option value="retard">Retard</option>
                <option value="mission">Mission</option>
                <option value="congé">Congé</option>
              </select>
            </div>
            <div class="col-12">
              <label class="fl-label">Note</label>
              <input type="text" name="note" id="pNote" class="form-control" placeholder="Justification, observation…">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-rh"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    if ($('#tblPresences').length) $('#tblPresences').DataTable({ order:[[0,'asc']], pageLength: 50 });
});

function ouvrirPointage(id, nom, arrivee, depart, statut, note) {
    document.getElementById('pEmployeId').value = id;
    document.getElementById('pTitre').textContent = '📝 ' + nom;
    document.getElementById('pArrivee').value = arrivee;
    document.getElementById('pDepart').value  = depart;
    document.getElementById('pStatut').value  = statut;
    document.getElementById('pNote').value    = note;
    new bootstrap.Modal(document.getElementById('modalPointage')).show();
}

function pointageRapide(type) {
    const id = document.getElementById('rapideEmploye').value;
    if (!id) { toastErr('Sélectionnez un employé.'); return; }
    fetch('presences.php?ajax=pointer', {
        method:'POST',
        headers:{'Content-Type':'application/x-www-form-urlencoded','X-Requested-With':'XMLHttpRequest'},
        body: new URLSearchParams({employe_id:id, type})
    }).then(r=>r.json()).then(d => {
        if (d.success) { toastOk(d.message); setTimeout(()=>location.reload(), 1000); }
        else toastErr(d.message);
    });
}

// Horloge en temps réel
function updateHorloge() {
    const el = document.getElementById('heureActuelle');
    if (el) el.textContent = new Date().toLocaleTimeString('fr-FR');
}
setInterval(updateHorloge, 1000);
updateHorloge();

// Graphique tendance
new Chart(document.getElementById('chartTendance').getContext('2d'), {
    type:'line',
    data:{
        labels: <?= json_encode(array_column($historique_7j,'jour')) ?>,
        datasets:[
            { label:'Présents', data:<?= json_encode(array_column($historique_7j,'p')) ?>, borderColor:'#10B981', backgroundColor:'rgba(16,185,129,.08)', fill:true, tension:.4 },
            { label:'Absents',  data:<?= json_encode(array_column($historique_7j,'a')) ?>, borderColor:'#EF4444', backgroundColor:'rgba(239,68,68,.08)', fill:true, tension:.4 },
        ]
    },
    options:{
        responsive:true,
        plugins:{legend:{position:'bottom',labels:{font:{size:10}}}},
        scales:{ y:{beginAtZero:true,ticks:{font:{size:10}}}, x:{grid:{display:false},ticks:{font:{size:10}}} }
    }
});
</script>

<?php pageClose(); ?>
