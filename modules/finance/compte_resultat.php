<?php
require_once '_init.php';

// ── Sélecteur de période ───────────────────────────────────────
$annee = (int)($_GET['annee'] ?? date('Y'));
$mois  = (int)($_GET['mois']  ?? 0); // 0 = exercice complet

$date_d = $mois > 0 ? "$annee-".str_pad($mois,2,'0',STR_PAD_LEFT)."-01" : "$annee-01-01";
$date_f = $mois > 0 ? date('Y-m-t', strtotime($date_d)) : "$annee-12-31";

$label_periode = $mois > 0
    ? date('F Y', strtotime($date_d))
    : "Exercice $annee";

// ════════════════════════════════════════════════════════════════
//  PRODUITS (Classe 7 OHADA)
// ════════════════════════════════════════════════════════════════

// Chiffre d'affaires (ventes)
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM ventes WHERE date_vente BETWEEN ? AND ? AND statut_paiement != 'annulé'");
$stmt->execute([$date_d, $date_f]);
$ca_ventes = (float)$stmt->fetchColumn();

// HT des ventes
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ht),0) FROM ventes WHERE date_vente BETWEEN ? AND ? AND statut_paiement != 'annulé'");
$stmt->execute([$date_d, $date_f]);
$ca_ht = (float)$stmt->fetchColumn();

$tva_collectee = $ca_ventes - $ca_ht;

// Autres produits (recettes hors ventes dans le journal)
$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(montant),0) FROM transactions
    WHERE type='recette'
    AND categorie NOT IN ('Vente','Encaissement client')
    AND date_trans BETWEEN ? AND ?
");
$stmt->execute([$date_d, $date_f]);
$autres_produits = (float)$stmt->fetchColumn();

$total_produits = $ca_ht + $autres_produits;

// ════════════════════════════════════════════════════════════════
//  CHARGES (Classe 6 OHADA)
// ════════════════════════════════════════════════════════════════

// Achats matières premières
$stmt = $pdo->prepare("
    SELECT COALESCE(SUM(montant),0) FROM transactions
    WHERE type='depense' AND categorie='Achat matières premières'
    AND date_trans BETWEEN ? AND ?
");
$stmt->execute([$date_d, $date_f]);
$achats_mp = (float)$stmt->fetchColumn();

// Charges de personnel (salaires nets payés)
$stmt = $pdo->prepare("SELECT COALESCE(SUM(salaire_net),0) FROM salaires WHERE statut='payé' AND date_paiement BETWEEN ? AND ?");
$stmt->execute([$date_d, $date_f]);
$charges_personnel = (float)$stmt->fetchColumn();

// Autres charges d'exploitation
$stmt = $pdo->prepare("
    SELECT categorie, COALESCE(SUM(montant),0) AS total
    FROM transactions
    WHERE type='depense'
    AND categorie NOT IN ('Achat matières premières','Virement interne','Ajustement')
    AND date_trans BETWEEN ? AND ?
    GROUP BY categorie
    ORDER BY total DESC
");
$stmt->execute([$date_d, $date_f]);
$autres_charges_detail = $stmt->fetchAll();
$autres_charges = array_sum(array_column($autres_charges_detail,'total'));

// Déduire salaires déjà comptés depuis la table transactions
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='depense' AND categorie='Salaires' AND date_trans BETWEEN ? AND ?");
$stmt->execute([$date_d, $date_f]);
$salaires_trans = (float)$stmt->fetchColumn();
$autres_charges -= $salaires_trans; // éviter double comptage
$autres_charges = max(0, $autres_charges);

$total_charges = $achats_mp + $charges_personnel + $autres_charges;

// ════════════════════════════════════════════════════════════════
//  RÉSULTATS
// ════════════════════════════════════════════════════════════════
$resultat_exploitation = $total_produits - $total_charges;

// Charges financières (intérêts, agios)
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='depense' AND categorie='Charges financières' AND date_trans BETWEEN ? AND ?");
$stmt->execute([$date_d, $date_f]);
$charges_financieres = (float)$stmt->fetchColumn();

// Produits financiers
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='recette' AND categorie='Produits financiers' AND date_trans BETWEEN ? AND ?");
$stmt->execute([$date_d, $date_f]);
$produits_financiers = (float)$stmt->fetchColumn();

$resultat_financier = $produits_financiers - $charges_financieres;
$resultat_net       = $resultat_exploitation + $resultat_financier;

// ── Évolution mensuelle pour graphique ────────────────────────
$evol = [];
for ($m = 1; $m <= 12; $m++) {
    $dd = "$annee-".str_pad($m,2,'0',STR_PAD_LEFT)."-01";
    $df = date('Y-m-t', strtotime($dd));
    $s1 = $pdo->prepare("SELECT COALESCE(SUM(montant_ht),0) FROM ventes WHERE date_vente BETWEEN ? AND ? AND statut_paiement!='annulé'");
    $s1->execute([$dd,$df]);
    $s2 = $pdo->prepare("SELECT COALESCE(SUM(montant),0) FROM transactions WHERE type='depense' AND date_trans BETWEEN ? AND ?");
    $s2->execute([$dd,$df]);
    $evol[] = [
        'mois' => date('M',strtotime($dd)),
        'ca'   => (float)$s1->fetchColumn(),
        'ch'   => (float)$s2->fetchColumn(),
    ];
}

$mois_noms = [0=>'Exercice complet',1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];

pageOpen('Compte de résultat', $label_periode, 'compte_resultat');
?>

<div class="page-hd">
  <div>
    <div class="page-title">📊 Compte de résultat</div>
    <div class="page-sub"><?= $label_periode ?></div>
  </div>
  <div class="d-flex gap-2 align-items-center">
    <form method="GET" class="d-flex gap-2">
      <select name="annee" class="form-select form-select-sm" onchange="this.form.submit()" style="width:100px">
        <?php for ($y=date('Y'); $y>=date('Y')-4; $y--): ?>
        <option value="<?=$y?>" <?=$annee===$y?'selected':''?>><?=$y?></option>
        <?php endfor; ?>
      </select>
      <select name="mois" class="form-select form-select-sm" onchange="this.form.submit()" style="width:145px">
        <?php foreach ($mois_noms as $k=>$v): ?>
        <option value="<?=$k?>" <?=$mois===$k?'selected':''?>><?=$v?></option>
        <?php endforeach; ?>
      </select>
    </form>
    <button class="btn-out" onclick="window.print()" style="font-size:.8rem">
      <i class="bi bi-printer"></i> Imprimer
    </button>
  </div>
</div>

<!-- KPIs synthétiques -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-bag-check" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= fmtMontant($ca_ventes) ?></div>
      <div class="kpi-lbl">CA TTC</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-cash-coin" style="color:#0284C7"></i>
      <div class="kpi-val"><?= fmtMontant($total_produits) ?></div>
      <div class="kpi-lbl">Total produits HT</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-arrow-down-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:#EF4444"><?= fmtMontant($total_charges) ?></div>
      <div class="kpi-lbl">Total charges</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-graph-up-arrow" style="color:<?= $resultat_net>=0?'#10B981':'#EF4444' ?>"></i>
      <div class="kpi-val" style="color:<?= $resultat_net>=0?'#10B981':'#EF4444' ?>">
        <?= $resultat_net>=0?'+':'' ?><?= fmtMontant($resultat_net) ?>
      </div>
      <div class="kpi-lbl">Résultat net</div></div>
  </div>
</div>

<!-- Graphique mensuel -->
<div class="card-n mb-4">
  <div class="card-hd"><span><i class="bi bi-bar-chart me-2" style="color:var(--fin)"></i>Évolution CA vs Charges — <?= $annee ?></span></div>
  <div class="card-bd"><canvas id="chartCR" height="100"></canvas></div>
</div>

<!-- ══ DOCUMENT COMPTE DE RÉSULTAT ══ -->
<div class="doc-fin" id="crDoc">

  <div style="text-align:center;margin-bottom:1.5rem;padding-bottom:1rem;border-bottom:3px solid var(--fin)">
    <div style="font-size:1.2rem;font-weight:700;color:var(--fin)">NZIP INDUSTRY GC</div>
    <div style="font-size:1rem;font-weight:600;margin:.3rem 0">COMPTE DE RÉSULTAT — <?= strtoupper($label_periode) ?></div>
    <div style="font-size:.82rem;color:var(--muted)">(Montants en FCFA)</div>
  </div>

  <!-- PRODUITS -->
  <table style="margin-bottom:1.5rem">
    <thead>
      <tr><th colspan="2">PRODUITS (Classe 7)</th></tr>
      <tr style="background:#FFFBEB">
        <th style="background:none;color:var(--fin)">Intitulé</th>
        <th style="background:none;color:var(--fin);text-align:right">Montant (FCFA)</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>Chiffre d'affaires HT (701 — Ventes produits finis)</td>
        <td style="text-align:right;font-weight:500"><?= fmtMontant($ca_ht) ?></td>
      </tr>
      <?php if ($autres_produits > 0): ?>
      <tr>
        <td>Autres produits (758 — Produits divers)</td>
        <td style="text-align:right;font-weight:500"><?= fmtMontant($autres_produits) ?></td>
      </tr>
      <?php endif; ?>
      <?php if ($produits_financiers > 0): ?>
      <tr>
        <td>Produits financiers</td>
        <td style="text-align:right;font-weight:500"><?= fmtMontant($produits_financiers) ?></td>
      </tr>
      <?php endif; ?>
      <tr class="total-row">
        <td>TOTAL PRODUITS</td>
        <td style="text-align:right"><?= fmtMontant($total_produits + $produits_financiers) ?></td>
      </tr>
    </tbody>
  </table>

  <!-- CHARGES -->
  <table style="margin-bottom:1.5rem">
    <thead>
      <tr><th colspan="2">CHARGES (Classe 6)</th></tr>
      <tr style="background:#FFFBEB">
        <th style="background:none;color:var(--fin)">Intitulé</th>
        <th style="background:none;color:var(--fin);text-align:right">Montant (FCFA)</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>Achats matières premières (601)</td>
        <td style="text-align:right;font-weight:500"><?= fmtMontant($achats_mp) ?></td>
      </tr>
      <tr>
        <td>Charges de personnel (641 — Salaires)</td>
        <td style="text-align:right;font-weight:500"><?= fmtMontant($charges_personnel) ?></td>
      </tr>
      <?php foreach ($autres_charges_detail as $cd):
        if (in_array($cd['categorie'],['Achat matières premières','Salaires','Virement interne','Ajustement','Charges financières'])) continue;
        if ($cd['total'] <= 0) continue;
      ?>
      <tr>
        <td style="padding-left:1rem"><?= e($cd['categorie']) ?></td>
        <td style="text-align:right"><?= fmtMontant($cd['total']) ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if ($charges_financieres > 0): ?>
      <tr>
        <td>Charges financières (661)</td>
        <td style="text-align:right;font-weight:500"><?= fmtMontant($charges_financieres) ?></td>
      </tr>
      <?php endif; ?>
      <tr class="total-row">
        <td>TOTAL CHARGES</td>
        <td style="text-align:right"><?= fmtMontant($total_charges + $charges_financieres) ?></td>
      </tr>
    </tbody>
  </table>

  <!-- RÉSULTATS -->
  <table>
    <thead>
      <tr><th colspan="2">RÉSULTATS</th></tr>
    </thead>
    <tbody>
      <tr>
        <td>Résultat d'exploitation</td>
        <td style="text-align:right;font-weight:600;color:<?= $resultat_exploitation>=0?'#10B981':'#EF4444' ?>">
          <?= $resultat_exploitation>=0?'+':'' ?><?= fmtMontant($resultat_exploitation) ?>
        </td>
      </tr>
      <?php if ($resultat_financier != 0): ?>
      <tr>
        <td>Résultat financier</td>
        <td style="text-align:right;font-weight:500;color:<?= $resultat_financier>=0?'#10B981':'#EF4444' ?>">
          <?= $resultat_financier>=0?'+':'' ?><?= fmtMontant($resultat_financier) ?>
        </td>
      </tr>
      <?php endif; ?>
      <tr style="background:<?= $resultat_net>=0?'#0F766E':'#DC2626' ?>;color:#fff">
        <td style="font-weight:700;font-size:1rem;padding:.8rem .7rem">RÉSULTAT NET DE L'EXERCICE</td>
        <td style="text-align:right;font-weight:700;font-size:1rem;padding:.8rem .7rem">
          <?= $resultat_net>=0?'+':'' ?><?= fmtMontant($resultat_net) ?>
        </td>
      </tr>
    </tbody>
  </table>

  <div style="margin-top:2rem;padding-top:1rem;border-top:1px solid var(--border);font-size:.75rem;color:var(--muted);text-align:center">
    Compte de résultat généré depuis NZIP INDUSTRY GC &nbsp;·&nbsp; <?= $label_periode ?> &nbsp;·&nbsp; Édité le <?= date('d/m/Y') ?>
    <br><em>Document non contractuel — à faire valider par un expert-comptable agréé</em>
  </div>
</div>

<style>
@media print {
  .sidebar,.topbar,.page-hd,.row.g-3.mb-4,.card-n { display:none !important; }
  .main { margin:0 !important; padding:0 !important; }
  .doc-fin { max-width:100%; }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', () => {
    new Chart(document.getElementById('chartCR').getContext('2d'), {
        type: 'bar',
        data: {
            labels: <?= json_encode(array_column($evol,'mois')) ?>,
            datasets: [
                { label:'CA HT', data:<?= json_encode(array_column($evol,'ca')) ?>, backgroundColor:'#10B981', borderRadius:4 },
                { label:'Charges', data:<?= json_encode(array_column($evol,'ch')) ?>, backgroundColor:'#EF4444', borderRadius:4 },
            ]
        },
        options:{
            responsive:true,
            plugins:{
                legend:{position:'top',labels:{font:{size:11}}},
                tooltip:{callbacks:{label:ctx=>' '+ctx.dataset.label+' : '+new Intl.NumberFormat('fr-FR').format(ctx.parsed.y)+' FCFA'}}
            },
            scales:{
                y:{beginAtZero:true,ticks:{font:{size:11},callback:v=>v>=1000?Math.round(v/1000)+'k':v},grid:{color:'rgba(0,0,0,.04)'}},
                x:{grid:{display:false},ticks:{font:{size:11}}}
            }
        }
    });
});
</script>

<?php pageClose(); ?>
