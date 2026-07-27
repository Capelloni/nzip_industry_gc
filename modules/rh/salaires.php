<?php
require_once '_init.php';

// ── AJAX calcul salaire ───────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'calculer') {
    $base    = (float)($_GET['base']    ?? 0);
    $primes  = (float)($_GET['primes']  ?? 0);
    $avances = (float)($_GET['avances'] ?? 0);
    $deduct  = (float)($_GET['deduct']  ?? 0);
    $calc = calculSalaireNet($base, $primes, $avances, $deduct);
    jsonOk('OK', ['calcul' => $calc]);
}

// ── Génération fiche de paie HTML ─────────────────────────────
if (isset($_GET['fiche'])) {
    $id = (int)$_GET['fiche'];
    $stmt = $pdo->prepare("
        SELECT s.*, e.nom, e.prenom, e.matricule, e.poste, e.departement, e.date_embauche
        FROM salaires s JOIN employes e ON s.employe_id=e.id WHERE s.id=?
    ");
    $stmt->execute([$id]);
    $sal = $stmt->fetch();
    if (!$sal) { flashErr('Fiche introuvable.'); header('Location: salaires.php'); exit; }

    $calc = calculSalaireNet($sal['salaire_base'], $sal['primes'], $sal['avances'], $sal['deductions']);
    $mois_noms = [1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Fiche de paie — <?= e($sal['nom'].' '.$sal['prenom']) ?></title>
<style>
body{font-family:Arial,sans-serif;max-width:700px;margin:2rem auto;color:#2C1A0E;font-size:13px}
.header{display:flex;justify-content:space-between;border-bottom:3px solid #0F766E;padding-bottom:1rem;margin-bottom:1.5rem}
.logo{font-size:1.3rem;font-weight:700;color:#0F766E}.logo-sub{font-size:.78rem;color:#9A7B6A}
.titre{text-align:right}.titre h2{font-size:1.3rem;color:#0F766E;margin:0}
.titre p{font-size:.8rem;color:#9A7B6A;margin:.2rem 0}
.info-box{display:grid;grid-template-columns:1fr 1fr;gap:1rem;margin-bottom:1.5rem;font-size:.85rem}
.info-box div{background:#CCFBF1;border-radius:8px;padding:.8rem 1rem}
.info-box strong{display:block;font-size:.95rem;margin-bottom:.3rem;color:#0F766E}
table{width:100%;border-collapse:collapse;margin-bottom:.6rem;font-size:.86rem}
th{background:#0F766E;color:#fff;padding:.5rem .7rem;text-align:left;font-size:.8rem}
td{padding:.4rem .7rem;border-bottom:1px solid #CCFBF1}
.total-row td{font-weight:700;background:#F0FDF4}
.net-row td{background:#0F766E;color:#fff;font-weight:700;font-size:1.05rem}
.footer{text-align:center;font-size:.74rem;color:#9A7B6A;margin-top:2rem;padding-top:1rem;border-top:1px solid #CCFBF1}
@media print{.no-print{display:none}body{margin:.5cm}}
</style>
</head>
<body>

<div class="header">
  <div>
    <div class="logo">NZIP INDUSTRY GC</div>
    <div class="logo-sub">Cameroun · nzip.cm</div>
  </div>
  <div class="titre">
    <h2>BULLETIN DE PAIE</h2>
    <p><?= $mois_noms[$sal['mois']] ?> <?= $sal['annee'] ?></p>
  </div>
</div>

<div class="info-box">
  <div>
    <strong>Employé</strong>
    <?= e($sal['nom'].' '.$sal['prenom']) ?><br>
    Matricule : <?= e($sal['matricule']) ?><br>
    Poste : <?= e($sal['poste'] ?: '—') ?>
  </div>
  <div>
    <strong>Période</strong>
    <?= $mois_noms[$sal['mois']] ?> <?= $sal['annee'] ?><br>
    Département : <?= e($sal['departement'] ?: '—') ?><br>
    Embauché le : <?= fdate($sal['date_embauche']) ?>
  </div>
</div>

<table>
  <thead><tr><th>Désignation</th><th style="text-align:right">Montant (FCFA)</th></tr></thead>
  <tbody>
    <tr><td>Salaire de base</td><td style="text-align:right"><?= number_format($sal['salaire_base'],0,',',' ') ?></td></tr>
    <?php if ($sal['primes']>0): ?>
    <tr><td>Primes</td><td style="text-align:right;color:#10B981">+ <?= number_format($sal['primes'],0,',',' ') ?></td></tr>
    <?php endif; ?>
    <tr class="total-row"><td>Salaire brut</td><td style="text-align:right"><?= number_format($calc['brut'],0,',',' ') ?></td></tr>
    <tr><td>CNPS (2,8%)</td><td style="text-align:right;color:#EF4444">- <?= number_format($calc['cnps'],0,',',' ') ?></td></tr>
    <tr><td>IRPP</td><td style="text-align:right;color:#EF4444">- <?= number_format($calc['irpp'],0,',',' ') ?></td></tr>
    <?php if ($sal['avances']>0): ?>
    <tr><td>Avances sur salaire</td><td style="text-align:right;color:#EF4444">- <?= number_format($sal['avances'],0,',',' ') ?></td></tr>
    <?php endif; ?>
    <?php if ($sal['deductions']>0): ?>
    <tr><td>Autres déductions</td><td style="text-align:right;color:#EF4444">- <?= number_format($sal['deductions'],0,',',' ') ?></td></tr>
    <?php endif; ?>
    <tr class="net-row"><td>NET À PAYER</td><td style="text-align:right"><?= number_format($calc['net'],0,',',' ') ?></td></tr>
  </tbody>
</table>

<div style="font-size:.78rem;color:#9A7B6A;margin-top:1rem">
  Statut : <strong style="color:<?= $sal['statut']==='payé'?'#10B981':'#D97706' ?>"><?= strtoupper($sal['statut']) ?></strong>
  <?= $sal['date_paiement'] ? ' · Payé le '.fdate($sal['date_paiement']) : '' ?>
</div>

<div class="footer">NZIP INDUSTRY GC · Bulletin généré le <?= date('d/m/Y') ?></div>
<br>
<button class="no-print" onclick="window.print()" style="background:#0F766E;color:#fff;border:none;padding:.5rem 1.5rem;border-radius:6px;cursor:pointer">🖨️ Imprimer</button>
</body>
</html>
<?php
    exit;
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Générer la paie du mois pour tous les employés actifs
    if ($action === 'generer_mois') {
        $mois  = (int)($_POST['mois']  ?? date('n'));
        $annee = (int)($_POST['annee'] ?? date('Y'));
        $employes = $pdo->query("SELECT id, salaire_base FROM employes WHERE statut='actif'")->fetchAll();
        $n = 0;
        foreach ($employes as $e) {
            $ex = $pdo->prepare("SELECT id FROM salaires WHERE employe_id=? AND mois=? AND annee=?");
            $ex->execute([$e['id'], $mois, $annee]);
            if (!$ex->fetch()) {
                $pdo->prepare("INSERT INTO salaires (employe_id,mois,annee,salaire_base,statut) VALUES (?,?,?,?,'en attente')")
                    ->execute([$e['id'], $mois, $annee, $e['salaire_base']]);
                $n++;
            }
        }
        flashOk("$n fiche(s) de paie générée(s) pour " . date('F', mktime(0,0,0,$mois,1)) . " $annee.");
        header('Location: salaires.php?mois='.$mois.'&annee='.$annee); exit;
    }

    // Modifier une fiche (primes, avances, déductions)
    if ($action === 'modifier') {
        $id      = (int)($_POST['id'] ?? 0);
        $primes  = (float)str_replace(',','.', $_POST['primes']  ?? 0);
        $avances = (float)str_replace(',','.', $_POST['avances'] ?? 0);
        $deduct  = (float)str_replace(',','.', $_POST['deductions'] ?? 0);

        $stmt = $pdo->prepare("SELECT salaire_base FROM salaires WHERE id=?");
        $stmt->execute([$id]);
        $base = (float)$stmt->fetchColumn();
        $calc = calculSalaireNet($base, $primes, $avances, $deduct);

        $pdo->prepare("UPDATE salaires SET primes=?,avances=?,deductions=? WHERE id=?")
            ->execute([$primes, $avances, $deduct, $id]);
        flashOk('Fiche mise à jour — Net : ' . fmtMontant($calc['net']));
        header('Location: salaires.php'); exit;
    }

    // Marquer comme payé
    if ($action === 'payer') {
        $id = (int)($_POST['id'] ?? 0);
        $pdo->prepare("UPDATE salaires SET statut='payé', date_paiement=CURDATE() WHERE id=?")->execute([$id]);
        flashOk('Salaire marqué comme payé.');
        header('Location: salaires.php'); exit;
    }

    // Payer tout en masse
    if ($action === 'payer_tout') {
        $mois  = (int)($_POST['mois']  ?? date('n'));
        $annee = (int)($_POST['annee'] ?? date('Y'));
        $stmt  = $pdo->prepare("UPDATE salaires SET statut='payé', date_paiement=CURDATE() WHERE mois=? AND annee=? AND statut='en attente'");
        $stmt->execute([$mois, $annee]);
        flashOk($stmt->rowCount() . ' salaire(s) marqué(s) comme payé(s).');
        header('Location: salaires.php?mois='.$mois.'&annee='.$annee); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$mois_select  = (int)($_GET['mois']  ?? date('n'));
$annee_select = (int)($_GET['annee'] ?? date('Y'));

$stmt = $pdo->prepare("
    SELECT s.*, e.nom, e.prenom, e.matricule, e.poste, e.departement
    FROM salaires s JOIN employes e ON s.employe_id=e.id
    WHERE s.mois=? AND s.annee=?
    ORDER BY e.nom
");
$stmt->execute([$mois_select, $annee_select]);
$salaires = $stmt->fetchAll();

// Calculer le net pour chaque fiche
foreach ($salaires as &$s) {
    $s['calc'] = calculSalaireNet($s['salaire_base'], $s['primes'], $s['avances'], $s['deductions']);
}
unset($s);

// Stats
$total_brut   = array_sum(array_map(fn($s)=>$s['calc']['brut'], $salaires));
$total_net    = array_sum(array_map(fn($s)=>$s['calc']['net'],  $salaires));
$total_cnps   = array_sum(array_map(fn($s)=>$s['calc']['cnps'], $salaires));
$total_irpp   = array_sum(array_map(fn($s)=>$s['calc']['irpp'], $salaires));
$nb_payes     = count(array_filter($salaires, fn($s)=>$s['statut']==='payé'));
$nb_attente   = count(array_filter($salaires, fn($s)=>$s['statut']==='en attente'));

$mois_noms = [1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];

pageOpen('Salaires', 'Gestion de la paie', 'salaires');
?>

<div class="page-hd">
  <div>
    <div class="page-title">💰 Salaires & Paie</div>
    <div class="page-sub"><?= $mois_noms[$mois_select] ?> <?= $annee_select ?> &nbsp;·&nbsp; <?= count($salaires) ?> fiche(s)</div>
  </div>
  <div class="d-flex gap-2">
    <?php if (empty($salaires)): ?>
    <form method="POST">
      <input type="hidden" name="action" value="generer_mois">
      <input type="hidden" name="mois"   value="<?= $mois_select ?>">
      <input type="hidden" name="annee"  value="<?= $annee_select ?>">
      <button type="submit" class="btn-rh"><i class="bi bi-magic"></i> Générer la paie du mois</button>
    </form>
    <?php elseif ($nb_attente > 0): ?>
    <form method="POST" onsubmit="return confirm('Marquer tous les salaires en attente comme payés ?')">
      <input type="hidden" name="action" value="payer_tout">
      <input type="hidden" name="mois"   value="<?= $mois_select ?>">
      <input type="hidden" name="annee"  value="<?= $annee_select ?>">
      <button type="submit" class="btn-rh"><i class="bi bi-cash-stack"></i> Payer tout (<?= $nb_attente ?>)</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<!-- Sélecteur période -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="d-flex gap-3 align-items-end flex-wrap">
      <div>
        <label class="fl-label">Mois</label>
        <select name="mois" class="form-select form-select-sm" onchange="this.form.submit()">
          <?php foreach ($mois_noms as $k=>$v): ?>
          <option value="<?=$k?>" <?=$mois_select===$k?'selected':''?>><?=$v?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="fl-label">Année</label>
        <select name="annee" class="form-select form-select-sm" onchange="this.form.submit()">
          <?php for ($y=date('Y'); $y>=date('Y')-2; $y--): ?>
          <option value="<?=$y?>" <?=$annee_select===$y?'selected':''?>><?=$y?></option>
          <?php endfor; ?>
        </select>
      </div>
    </form>
  </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-cash-stack" style="color:var(--rh)"></i>
      <div class="kpi-val"><?= fmtMontant($total_net) ?></div><div class="kpi-lbl">Masse salariale nette</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-bank" style="color:#EF4444"></i>
      <div class="kpi-val"><?= fmtMontant($total_cnps+$total_irpp) ?></div><div class="kpi-lbl">Charges (CNPS+IRPP)</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-check-circle" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?=$nb_payes?></div><div class="kpi-lbl">Payés</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-hourglass-split" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:<?=$nb_attente>0?'#F59E0B':'#10B981'?>"><?=$nb_attente?></div><div class="kpi-lbl">En attente</div></div>
  </div>
</div>

<!-- Tableau salaires -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblSalaires" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Employé</th><th>Brut</th><th>Primes</th>
            <th>CNPS</th><th>IRPP</th><th>Avances</th><th>Net à payer</th><th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($salaires)): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">
            Aucune fiche de paie pour cette période. Cliquez sur "Générer la paie du mois".
          </td></tr>
        <?php else: foreach ($salaires as $s): ?>
          <tr>
            <td>
              <strong style="font-size:.83rem"><?= e($s['nom'].' '.$s['prenom']) ?></strong>
              <div style="font-size:.71rem;color:var(--muted)"><?= e($s['matricule']) ?></div>
            </td>
            <td><?= fmtMontant($s['salaire_base']) ?></td>
            <td><?= $s['primes']>0 ? '<span style="color:#10B981">+'.fmtMontant($s['primes']).'</span>' : '—' ?></td>
            <td style="font-size:.78rem;color:#EF4444"><?= fmtMontant($s['calc']['cnps']) ?></td>
            <td style="font-size:.78rem;color:#EF4444"><?= fmtMontant($s['calc']['irpp']) ?></td>
            <td style="font-size:.78rem"><?= $s['avances']>0 ? fmtMontant($s['avances']) : '—' ?></td>
            <td><strong style="color:var(--rh);font-size:.92rem"><?= fmtMontant($s['calc']['net']) ?></strong></td>
            <td><?= badgeSalaire($s['statut']) ?></td>
            <td>
              <div style="display:flex;gap:3px">
                <button class="btn btn-sm btn-outline-primary py-0" title="Modifier (primes/avances)"
                  onclick="modifierFiche(<?=$s['id']?>,<?=$s['primes']?>,<?=$s['avances']?>,<?=$s['deductions']?>,'<?= e($s['nom'].' '.$s['prenom']) ?>')">
                  <i class="bi bi-pencil"></i>
                </button>
                <a href="salaires.php?fiche=<?=$s['id']?>" target="_blank" class="btn btn-sm btn-outline-secondary py-0" title="Fiche de paie">
                  <i class="bi bi-file-earmark-text"></i>
                </a>
                <?php if ($s['statut']==='en attente'): ?>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="payer">
                  <input type="hidden" name="id" value="<?=$s['id']?>">
                  <button class="btn btn-sm btn-outline-success py-0" title="Marquer payé"><i class="bi bi-check-lg"></i></button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL MODIFIER FICHE ══ -->
<div class="modal fade" id="modalFiche" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="modifier">
        <input type="hidden" name="id" id="fId">
        <div class="modal-header" style="background:var(--rh-light)">
          <h5 class="modal-title" id="fTitre">Modifier la fiche</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="fl-label">Primes</label>
              <input type="number" name="primes" id="fPrimes" class="form-control" min="0" step="1" oninput="recalcFiche()">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Avances</label>
              <input type="number" name="avances" id="fAvances" class="form-control" min="0" step="1" oninput="recalcFiche()">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Déductions</label>
              <input type="number" name="deductions" id="fDeduct" class="form-control" min="0" step="1" oninput="recalcFiche()">
            </div>
          </div>
          <div id="apercu" style="background:var(--rh-light);border-radius:8px;padding:.8rem 1rem;margin-top:1rem;font-size:.85rem"></div>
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
    if ($('#tblSalaires').length) $('#tblSalaires').DataTable({ order:[[0,'asc']] });
});

let baseSalaire = 0;

function modifierFiche(id, primes, avances, deduct, nom) {
    document.getElementById('fId').value      = id;
    document.getElementById('fPrimes').value  = primes;
    document.getElementById('fAvances').value = avances;
    document.getElementById('fDeduct').value  = deduct;
    document.getElementById('fTitre').textContent = '💰 ' + nom;
    new bootstrap.Modal(document.getElementById('modalFiche')).show();
    recalcFiche();
}

let recalcTimeout;
function recalcFiche() {
    clearTimeout(recalcTimeout);
    recalcTimeout = setTimeout(() => {
        const id = document.getElementById('fId').value;
        const primes  = document.getElementById('fPrimes').value  || 0;
        const avances = document.getElementById('fAvances').value || 0;
        const deduct  = document.getElementById('fDeduct').value  || 0;
        // Récupérer le salaire de base depuis le tableau (approximation simple via fetch)
        fetch(`salaires.php?ajax=calculer&base=300000&primes=${primes}&avances=${avances}&deduct=${deduct}`,
            { headers:{'X-Requested-With':'XMLHttpRequest'} })
        .then(r=>r.json()).then(d => {
            if (d.success) {
                const c = d.calcul;
                document.getElementById('apercu').innerHTML =
                    `<div style="display:flex;justify-content:space-between"><span>Brut</span><strong>${fmtFCFA(c.brut)}</strong></div>
                     <div style="display:flex;justify-content:space-between;color:#EF4444"><span>CNPS+IRPP</span><strong>-${fmtFCFA(c.cnps+c.irpp)}</strong></div>
                     <div style="display:flex;justify-content:space-between;border-top:1px solid var(--rh);margin-top:4px;padding-top:4px"><span>Net estimé</span><strong style="color:var(--rh)">${fmtFCFA(c.net)}</strong></div>`;
            }
        });
    }, 300);
}
</script>

<?php pageClose(); ?>
