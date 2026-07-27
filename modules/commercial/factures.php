<?php
require_once '_init.php';

// ── AJAX get facture ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT f.*,v.montant_ht,v.tva,v.montant_ttc,v.montant_paye,v.statut_paiement,v.mode_paiement,v.date_vente,c.nom AS client,c.adresse,c.telephone,c.email,c.ville FROM factures f JOIN ventes v ON f.vente_id=v.id JOIN clients c ON v.client_id=c.id WHERE f.id=?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('Facture introuvable.',404);
    jsonOk('OK',['facture'=>$row]);
}

// ── Génération PDF TCPDF ──────────────────────────────────────
if (isset($_GET['pdf'])) {
    $fid  = (int)$_GET['pdf'];
    $stmt = $pdo->prepare("
        SELECT f.numero, f.date_fact, f.statut,
               v.montant_ht, v.tva, v.montant_ttc, v.montant_paye,
               v.statut_paiement, v.mode_paiement, v.date_vente,
               c.nom AS client, c.adresse, c.telephone, c.email, c.ville
        FROM factures f
        JOIN ventes v ON f.vente_id = v.id
        JOIN clients c ON v.client_id = c.id
        WHERE f.id = ?
    ");
    $stmt->execute([$fid]);
    $fact = $stmt->fetch();

    $det = $pdo->prepare("
        SELECT dv.quantite, dv.prix_unitaire, dv.remise,
               (dv.quantite * dv.prix_unitaire * (1 - dv.remise/100)) AS montant,
               p.nom, p.code, p.unite
        FROM details_vente dv
        JOIN produits p ON dv.produit_id = p.id
        WHERE dv.vente_id = (SELECT vente_id FROM factures WHERE id=?)
        ORDER BY dv.id
    ");
    $det->execute([$fid]);
    $lignes = $det->fetchAll();

    if (!$fact) { flashErr('Facture introuvable.'); header('Location: factures.php'); exit; }

    // Vérifier si TCPDF est disponible
    $tcpdf_paths = [
        BASE_PATH . '/vendor/tecnickcom/tcpdf/tcpdf.php',
        BASE_PATH . '/tcpdf/tcpdf.php',
        'C:/wamp64/www/tcpdf/tcpdf.php',
    ];
    $tcpdf_found = false;
    foreach ($tcpdf_paths as $path) {
        if (file_exists($path)) { require_once $path; $tcpdf_found = true; break; }
    }

    if (!$tcpdf_found) {
        // Fallback HTML si TCPDF non installé
        header('Content-Type: text/html; charset=utf-8');
        echo genererHTMLFacture($fact, $lignes);
        exit;
    }

    // ── Génération TCPDF ──────────────────────────────────────
    $pdf = new TCPDF('P','mm','A4',true,'UTF-8',false);
    $pdf->SetCreator('NZIP INDUSTRY GC');
    $pdf->SetAuthor('NZIP INDUSTRY GC');
    $pdf->SetTitle('Facture '.$fact['numero']);
    $pdf->SetMargins(15,15,15);
    $pdf->SetAutoPageBreak(true,15);
    $pdf->AddPage();

    // En-tête
    $pdf->SetFont('helvetica','B',18);
    $pdf->SetTextColor(2,132,199);
    $pdf->Cell(0,10,'NZIP INDUSTRY GC',0,1,'L');
    $pdf->SetFont('helvetica','',9);
    $pdf->SetTextColor(100,100,100);
    $pdf->Cell(0,5,'Cameroun · nzip.cm',0,1,'L');
    $pdf->Ln(3);

    // Ligne séparatrice
    $pdf->SetDrawColor(2,132,199);
    $pdf->SetLineWidth(0.5);
    $pdf->Line(15,$pdf->GetY(),195,$pdf->GetY());
    $pdf->Ln(4);

    // FACTURE + N°
    $pdf->SetFont('helvetica','B',22);
    $pdf->SetTextColor(44,26,14);
    $pdf->Cell(100,10,'FACTURE',0,0,'L');
    $pdf->SetFont('helvetica','',10);
    $pdf->SetTextColor(100,100,100);
    $y = $pdf->GetY();
    $pdf->SetXY(110,$y);
    $pdf->MultiCell(85,5,"N° : ".$fact['numero']."\nDate : ".date('d/m/Y',strtotime($fact['date_fact']))."\nVente du : ".date('d/m/Y',strtotime($fact['date_vente'])),0,'R');
    $pdf->Ln(6);

    // Client
    $pdf->SetFont('helvetica','B',9);
    $pdf->SetTextColor(2,132,199);
    $pdf->Cell(0,5,'FACTURER À :',0,1,'L');
    $pdf->SetFont('helvetica','B',11);
    $pdf->SetTextColor(44,26,14);
    $pdf->Cell(0,6,$fact['client'],0,1,'L');
    $pdf->SetFont('helvetica','',9);
    $pdf->SetTextColor(100,100,100);
    if ($fact['ville'])     $pdf->Cell(0,5,$fact['ville'],0,1,'L');
    if ($fact['telephone']) $pdf->Cell(0,5,'+237 '.$fact['telephone'],0,1,'L');
    if ($fact['email'])     $pdf->Cell(0,5,$fact['email'],0,1,'L');
    $pdf->Ln(5);

    // Tableau articles
    $pdf->SetFillColor(2,132,199);
    $pdf->SetTextColor(255,255,255);
    $pdf->SetFont('helvetica','B',9);
    $pdf->Cell(8, 8,'#',   1,0,'C',true);
    $pdf->Cell(70,8,'Désignation',1,0,'L',true);
    $pdf->Cell(22,8,'Qté',1,0,'C',true);
    $pdf->Cell(30,8,'Prix unit.',1,0,'R',true);
    $pdf->Cell(15,8,'Rem.',1,0,'C',true);
    $pdf->Cell(35,8,'Montant HT',1,1,'R',true);

    $pdf->SetTextColor(44,26,14);
    $pdf->SetFont('helvetica','',9);
    $fill = false;
    foreach ($lignes as $i => $l) {
        $pdf->SetFillColor($fill ? 245:255, $fill ? 240:255, $fill ? 235:255);
        $pdf->Cell(8, 7,$i+1,1,0,'C',$fill);
        $pdf->Cell(70,7,$l['nom'],1,0,'L',$fill);
        $pdf->Cell(22,7,number_format($l['quantite'],2,',',' ').' '.$l['unite'],1,0,'C',$fill);
        $pdf->Cell(30,7,number_format($l['prix_unitaire'],0,',',' ').' FCFA',1,0,'R',$fill);
        $pdf->Cell(15,7,($l['remise']>0?$l['remise'].'%':'—'),1,0,'C',$fill);
        $pdf->Cell(35,7,number_format($l['montant'],0,',',' ').' FCFA',1,1,'R',$fill);
        $fill = !$fill;
    }
    $pdf->Ln(4);

    // Totaux
    $tva_mt = $fact['montant_ttc'] - $fact['montant_ht'];
    $pdf->SetFont('helvetica','',10);
    $pdf->SetX(120);
    $pdf->Cell(45,7,'Total HT :',0,0,'R');
    $pdf->Cell(35,7,number_format($fact['montant_ht'],0,',',' ').' FCFA',0,1,'R');
    $pdf->SetX(120);
    $pdf->Cell(45,7,'TVA ('.$fact['tva'].'%) :',0,0,'R');
    $pdf->Cell(35,7,number_format($tva_mt,0,',',' ').' FCFA',0,1,'R');

    // Total TTC (fond bleu)
    $pdf->SetFillColor(2,132,199);
    $pdf->SetTextColor(255,255,255);
    $pdf->SetFont('helvetica','B',12);
    $pdf->SetX(120);
    $pdf->Cell(80,10,'TOTAL TTC : '.number_format($fact['montant_ttc'],0,',',' ').' FCFA',1,1,'C',true);

    // Statut paiement
    $pdf->Ln(4);
    $pdf->SetTextColor(44,26,14);
    $pdf->SetFont('helvetica','',9);
    $statut_colors = ['payé'=>[16,185,129],'partiel'=>[217,119,6],'non payé'=>[220,38,38]];
    [$r,$g,$b] = $statut_colors[$fact['statut_paiement']] ?? [100,100,100];
    $pdf->SetTextColor($r,$g,$b);
    $pdf->SetFont('helvetica','B',10);
    $pdf->Cell(0,8,'Statut paiement : '.strtoupper($fact['statut_paiement']),0,1,'L');
    if ($fact['montant_paye'] > 0) {
        $pdf->SetFont('helvetica','',9);
        $pdf->SetTextColor(100,100,100);
        $pdf->Cell(0,6,'Montant payé : '.number_format($fact['montant_paye'],0,',',' ').' FCFA',0,1,'L');
    }

    // Pied de page
    $pdf->SetY(-30);
    $pdf->SetDrawColor(2,132,199);
    $pdf->Line(15,$pdf->GetY(),195,$pdf->GetY());
    $pdf->Ln(3);
    $pdf->SetFont('helvetica','I',8);
    $pdf->SetTextColor(150,150,150);
    $pdf->Cell(0,5,'NZIP INDUSTRY GC · Merci de votre confiance · '.date('Y'),0,0,'C');

    $pdf->Output('Facture_'.$fact['numero'].'.pdf','D');
    exit;
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Créer facture depuis vente
    if ($action === 'creer') {
        $vente_id = (int)($_POST['vente_id'] ?? 0);
        if ($vente_id === 0) { flashErr('ID vente manquant.'); header('Location: factures.php'); exit; }
        // Vérifier si facture existe déjà
        $ex = $pdo->prepare("SELECT id FROM factures WHERE vente_id=?");
        $ex->execute([$vente_id]);
        if ($ex->fetch()) { flashErr('Une facture existe déjà pour cette vente.'); header('Location: factures.php'); exit; }
        $numero = genererNumero($pdo,'FAC','factures');
        $stmt   = $pdo->prepare("SELECT montant_ttc FROM ventes WHERE id=?");
        $stmt->execute([$vente_id]);
        $v = $stmt->fetch();
        $pdo->prepare("INSERT INTO factures (numero,vente_id,date_fact,montant_ttc,statut) VALUES (?,?,CURDATE(),?,'émise')")
            ->execute([$numero,$vente_id,$v['montant_ttc']]);
        flashOk("Facture $numero créée.");
        header('Location: factures.php?vente_id='.$vente_id); exit;
    }

    // Changer statut
    if ($action === 'statut') {
        $id     = (int)($_POST['id']     ?? 0);
        $statut = $_POST['statut']       ?? '';
        $ok     = ['émise','envoyée','payée','annulée'];
        if (!in_array($statut,$ok)) { flashErr('Statut invalide.'); header('Location: factures.php'); exit; }
        $pdo->prepare("UPDATE factures SET statut=? WHERE id=?")->execute([$statut,$id]);
        flashOk("Statut mis à jour : $statut.");
        header('Location: factures.php'); exit;
    }
}

// ── Vente_id passé en GET → créer ou afficher facture ─────────
$vente_id_get = (int)($_GET['vente_id'] ?? 0);
if ($vente_id_get > 0) {
    $ex = $pdo->prepare("SELECT id FROM factures WHERE vente_id=?");
    $ex->execute([$vente_id_get]);
    $fexist = $ex->fetch();
    if (!$fexist) {
        // Créer automatiquement
        $numero = genererNumero($pdo,'FAC','factures');
        $stmt   = $pdo->prepare("SELECT montant_ttc FROM ventes WHERE id=?");
        $stmt->execute([$vente_id_get]);
        $v = $stmt->fetch();
        if ($v) {
            $pdo->prepare("INSERT INTO factures (numero,vente_id,date_fact,montant_ttc,statut) VALUES (?,?,CURDATE(),?,'émise')")
                ->execute([$numero,$vente_id_get,$v['montant_ttc']]);
            flashOk("Facture $numero générée automatiquement.");
        }
    }
}

// ── Données liste ─────────────────────────────────────────────
$filtre_mois   = $_GET['mois']   ?? date('Y-m');
$filtre_statut = $_GET['statut'] ?? '';

$sql = "
    SELECT f.id, f.numero, f.date_fact, f.montant_ttc, f.statut,
           v.montant_paye, v.statut_paiement, v.date_vente,
           c.nom AS client, c.telephone
    FROM factures f
    JOIN ventes v ON f.vente_id = v.id
    JOIN clients c ON v.client_id = c.id
    WHERE DATE_FORMAT(f.date_fact,'%Y-%m') = ?
";
$params = [$filtre_mois];
if ($filtre_statut) { $sql .= " AND f.statut=?"; $params[] = $filtre_statut; }
$sql .= " ORDER BY f.date_fact DESC, f.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$factures = $stmt->fetchAll();

// Stats
$total_fact   = count($factures);
$ca_facture   = array_sum(array_column($factures,'montant_ttc'));
$ca_paye      = array_sum(array_column($factures,'montant_paye'));
$ca_impayes   = max(0, $ca_facture - $ca_paye);

// Fonction HTML facture (fallback si pas TCPDF)
function genererHTMLFacture(array $fact, array $lignes): string {
    ob_start(); ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Facture <?= e($fact['numero']) ?></title>
<style>
body{font-family:Arial,sans-serif;max-width:780px;margin:2rem auto;color:#2C1A0E;font-size:13px}
.header{display:flex;justify-content:space-between;border-bottom:3px solid #0284C7;padding-bottom:1rem;margin-bottom:1.5rem}
.logo{font-size:1.4rem;font-weight:700;color:#0284C7}.logo-sub{font-size:.8rem;color:#9A7B6A;margin-top:2px}
.fact-num{text-align:right}.fact-num h2{font-size:1.5rem;color:#0284C7;margin:0}
.fact-num p{font-size:.82rem;color:#9A7B6A;margin:.2rem 0}
.client{background:#E0F2FE;border-radius:8px;padding:.8rem 1rem;margin-bottom:1.5rem;font-size:.87rem}
.client strong{display:block;font-size:1rem;margin-bottom:.3rem}
table{width:100%;border-collapse:collapse;margin-bottom:1rem;font-size:.85rem}
th{background:#0284C7;color:#fff;padding:.5rem .7rem;text-align:left}
td{padding:.45rem .7rem;border-bottom:1px solid #E0F2FE}
tr:nth-child(even) td{background:#F5F9FF}
.totaux{float:right;width:280px;font-size:.87rem}
.totaux tr td{border:none;padding:.3rem .5rem}
.totaux .ttc{background:#0284C7;color:#fff;font-weight:700;font-size:1rem}
.statut{display:inline-block;padding:.3rem .8rem;border-radius:20px;font-size:.82rem;font-weight:600;margin-top:.5rem}
.paye{background:#D1FAE5;color:#065F46}.impaye{background:#FEE2E2;color:#991B1B}.partiel{background:#FEF3C7;color:#92400E}
.footer{text-align:center;font-size:.76rem;color:#9A7B6A;margin-top:2rem;padding-top:1rem;border-top:1px solid #E0F2FE}
@media print{.no-print{display:none}body{margin:.5cm}}
</style>
</head>
<body>
<div class="header">
  <div>
    <div class="logo">NZIP INDUSTRY GC</div>
    <div class="logo-sub">Cameroun &nbsp;·&nbsp; nzip.cm</div>
  </div>
  <div class="fact-num">
    <h2>FACTURE</h2>
    <p>N° <?= e($fact['numero']) ?></p>
    <p>Date : <?= date('d/m/Y',strtotime($fact['date_fact'])) ?></p>
    <p>Vente du : <?= date('d/m/Y',strtotime($fact['date_vente'])) ?></p>
  </div>
</div>

<div class="client">
  <strong><?= e($fact['client']) ?></strong>
  <?= $fact['ville'] ? e($fact['ville']).'<br>' : '' ?>
  <?= $fact['telephone'] ? '+237 '.e($fact['telephone']).'<br>' : '' ?>
  <?= $fact['email'] ? e($fact['email']) : '' ?>
</div>

<table>
  <thead>
    <tr><th>#</th><th>Désignation</th><th>Qté</th><th>Prix unit.</th><th>Remise</th><th>Montant HT</th></tr>
  </thead>
  <tbody>
  <?php $ht=0; foreach ($lignes as $i=>$l): $ht+=$l['montant']; ?>
    <tr>
      <td><?= $i+1 ?></td>
      <td><strong><?= e($l['nom']) ?></strong><br><small style="color:#9A7B6A"><?= e($l['code']) ?></small></td>
      <td><?= number_format($l['quantite'],2,',',' ') ?> <?= e($l['unite']) ?></td>
      <td><?= number_format($l['prix_unitaire'],0,',',' ') ?> FCFA</td>
      <td><?= $l['remise']>0?$l['remise'].'%':'—' ?></td>
      <td><strong><?= number_format($l['montant'],0,',',' ') ?> FCFA</strong></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<table class="totaux">
  <tr><td>Total HT :</td><td><?= number_format($fact['montant_ht'],0,',',' ') ?> FCFA</td></tr>
  <tr><td>TVA (<?= TVA_TAUX ?>%) :</td><td><?= number_format($fact['montant_ttc']-$fact['montant_ht'],0,',',' ') ?> FCFA</td></tr>
  <tr class="ttc"><td>TOTAL TTC :</td><td><?= number_format($fact['montant_ttc'],0,',',' ') ?> FCFA</td></tr>
</table>
<div style="clear:both;margin-top:1rem">
  <?php
    $cls = match($fact['statut_paiement']) { 'payé'=>'paye','partiel'=>'partiel',default=>'impaye' };
    $lbl = match($fact['statut_paiement']) { 'payé'=>'✅ PAYÉ','partiel'=>'🔶 PARTIELLEMENT PAYÉ',default=>'❌ IMPAYÉ' };
  ?>
  <span class="statut <?= $cls ?>"><?= $lbl ?></span>
  <?php if ($fact['montant_paye']>0): ?>
  <span style="font-size:.83rem;color:#9A7B6A;margin-left:.5rem">Payé : <?= number_format($fact['montant_paye'],0,',',' ') ?> FCFA</span>
  <?php endif; ?>
</div>
<div class="footer">NZIP INDUSTRY GC &nbsp;·&nbsp; Merci de votre confiance &nbsp;·&nbsp; <?= date('Y') ?></div>
<br>
<button class="no-print" onclick="window.print()" style="background:#0284C7;color:#fff;border:none;padding:.5rem 1.5rem;border-radius:6px;cursor:pointer;font-size:14px">🖨️ Imprimer</button>
</body>
</html>
<?php return ob_get_clean();
}

pageOpen('Factures','Gestion des factures','factures');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🧾 Factures</div>
    <div class="page-sub">
      <?= date('F Y',strtotime($filtre_mois.'-01')) ?> &nbsp;·&nbsp;
      <?= $total_fact ?> facture(s) &nbsp;·&nbsp;
      CA facturé : <strong><?= fmtMontant($ca_facture) ?></strong> &nbsp;·&nbsp;
      Impayés : <strong style="color:<?=$ca_impayes>0?'#EF4444':'#10B981'?>"><?= fmtMontant($ca_impayes) ?></strong>
    </div>
  </div>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="d-flex gap-3 align-items-end flex-wrap">
      <div>
        <label class="fl-label">Mois</label>
        <input type="month" name="mois" class="form-control form-control-sm"
               value="<?=e($filtre_mois)?>" onchange="this.form.submit()">
      </div>
      <div>
        <label class="fl-label">Statut</label>
        <select name="statut" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">Tous</option>
          <option value="émise"   <?=$filtre_statut==='émise'  ?'selected':''?>>Émise</option>
          <option value="envoyée" <?=$filtre_statut==='envoyée'?'selected':''?>>Envoyée</option>
          <option value="payée"   <?=$filtre_statut==='payée'  ?'selected':''?>>Payée</option>
          <option value="annulée" <?=$filtre_statut==='annulée'?'selected':''?>>Annulée</option>
        </select>
      </div>
    </form>
  </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-receipt" style="color:var(--com)"></i>
      <div class="kpi-val"><?=$total_fact?></div><div class="kpi-lbl">Factures</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-cash-stack" style="color:#10B981"></i>
      <div class="kpi-val"><?=fmtMontant($ca_facture)?></div><div class="kpi-lbl">CA facturé</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-check-circle" style="color:#10B981"></i>
      <div class="kpi-val"><?=fmtMontant($ca_paye)?></div><div class="kpi-lbl">Encaissé</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-exclamation-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:<?=$ca_impayes>0?'#EF4444':'#10B981'?>"><?=fmtMontant($ca_impayes)?></div>
      <div class="kpi-lbl">Impayés</div></div>
  </div>
</div>

<!-- Tableau factures — 7 colonnes -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblFact" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>N° Facture</th>
            <th>Client</th>
            <th>Date</th>
            <th>Montant TTC</th>
            <th>Paiement</th>
            <th>Statut facture</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($factures as $f):
            $reste = max(0,$f['montant_ttc']-$f['montant_paye']);
        ?>
          <tr>
            <td><code style="font-size:.75rem"><?=e($f['numero'])?></code></td>
            <td>
              <strong style="font-size:.83rem"><?=e($f['client'])?></strong>
              <?php if($f['telephone']): ?>
              <div style="font-size:.71rem;color:var(--muted)"><?=e($f['telephone'])?></div>
              <?php endif; ?>
            </td>
            <td style="font-size:.78rem"><?=fdate($f['date_fact'])?></td>
            <td><strong><?=fmtMontant($f['montant_ttc'])?></strong></td>
            <td>
              <?= badgePaiement($f['statut_paiement']) ?>
              <?php if($reste>0): ?>
              <div style="font-size:.72rem;color:#EF4444">Reste : <?=fmtMontant($reste)?></div>
              <?php endif; ?>
            </td>
            <td>
              <?php
              $smap=['émise'=>'bcm','envoyée'=>'bi2','payée'=>'bk','annulée'=>'bd'];
              $icm =['émise'=>'📄','envoyée'=>'📤','payée'=>'✅','annulée'=>'🚫'];
              $cls = $smap[$f['statut']] ?? '';
              ?>
              <span class="<?=$cls?>"><?=($icm[$f['statut']]??'').' '.ucfirst(e($f['statut']))?></span>
            </td>
            <td>
              <div style="display:flex;gap:3px">
                <!-- Télécharger PDF -->
                <a href="factures.php?pdf=<?=$f['id']?>"
                   class="btn btn-sm btn-outline-primary py-0" title="Télécharger PDF">
                  <i class="bi bi-file-earmark-pdf"></i>
                </a>
                <!-- Imprimer HTML -->
                <a href="factures.php?print=<?=$f['id']?>" target="_blank"
                   class="btn btn-sm btn-outline-secondary py-0" title="Imprimer">
                  <i class="bi bi-printer"></i>
                </a>
                <!-- Changer statut -->
                <div class="dropdown">
                  <button class="btn btn-sm btn-outline-secondary py-0 dropdown-toggle"
                          data-bs-toggle="dropdown" title="Changer statut">
                    <i class="bi bi-arrow-repeat"></i>
                  </button>
                  <ul class="dropdown-menu dropdown-menu-end" style="font-size:.82rem">
                    <?php foreach(['émise','envoyée','payée','annulée'] as $ns): if($ns===$f['statut']) continue; ?>
                    <li>
                      <form method="POST" style="display:inline">
                        <input type="hidden" name="action" value="statut">
                        <input type="hidden" name="id"     value="<?=$f['id']?>">
                        <input type="hidden" name="statut" value="<?=$ns?>">
                        <button type="submit" class="dropdown-item"><?=ucfirst($ns)?></button>
                      </form>
                    </li>
                    <?php endforeach; ?>
                  </ul>
                </div>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ VUE IMPRESSION HTML (fallback) ══ -->
<?php if (isset($_GET['print'])): ?>
<script>
window.addEventListener('load', function() {
  fetch('factures.php?pdf=<?=(int)$_GET['print']?>', { method:'HEAD' })
    .catch(() => {});
  window.open('factures.php?pdf=<?=(int)$_GET['print']?>','_blank');
});
</script>
<?php endif; ?>

<script>
$(document).ready(function() {
    if ($('#tblFact').length) {
        $('#tblFact').DataTable({
            order: [[2,'desc']],
            pageLength: 25,
            language: { url:'https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json', emptyTable:'Aucune facture cette période' }
        });
    }
});
</script>

<?php pageClose(); ?>
