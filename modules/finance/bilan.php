<?php
require_once '_init.php';

// ── Sélecteur d'exercice ───────────────────────────────────────
$annee = (int)($_GET['annee'] ?? date('Y'));

// ════════════════════════════════════════════════════════════════
//  ACTIF
// ════════════════════════════════════════════════════════════════

// ── ACTIF IMMOBILISÉ (estimation via achats immobilisations) ───
// Simplifié : on prend les stocks de produits finis + MP comme actif circulant
$valeur_stocks = (float)$pdo->query("
    SELECT COALESCE(SUM(s.quantite * p.prix_unitaire), 0)
    FROM stocks s JOIN produits p ON s.produit_id = p.id
")->fetchColumn();

// ── ACTIF CIRCULANT ────────────────────────────────────────────
// Créances clients (ventes non payées)
$creances_clients = (float)$pdo->query("
    SELECT COALESCE(SUM(montant_ttc - montant_paye), 0)
    FROM ventes WHERE statut_paiement IN ('non payé','partiel')
")->fetchColumn();

// Trésorerie caisses
$tresorerie_caisses = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM caisses WHERE actif=1")->fetchColumn();

// Trésorerie banques
$tresorerie_banques = (float)$pdo->query("SELECT COALESCE(SUM(solde_actuel),0) FROM banques WHERE actif=1")->fetchColumn();

$total_tresorerie    = $tresorerie_caisses + $tresorerie_banques;
$total_actif_circ    = $valeur_stocks + $creances_clients + $total_tresorerie;

// Total actif
$total_actif = $total_actif_circ; // simplifié sans immobilisations

// ════════════════════════════════════════════════════════════════
//  PASSIF
// ════════════════════════════════════════════════════════════════

// ── CAPITAUX PROPRES ────────────────────────────────────────────
// Résultat de l'exercice = recettes - dépenses de l'année
$stmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN type='recette' THEN montant ELSE 0 END),0) AS rec,
        COALESCE(SUM(CASE WHEN type='depense' THEN montant ELSE 0 END),0) AS dep
    FROM transactions WHERE YEAR(date_trans)=?
");
$stmt->execute([$annee]);
$r = $stmt->fetch();
$ca_annee    = (float)$r['rec'];
$charges_annee=(float)$r['dep'];
$resultat    = $ca_annee - $charges_annee;

// Résultats exercices précédents (années antérieures)
$stmt2 = $pdo->prepare("
    SELECT COALESCE(SUM(CASE WHEN type='recette' THEN montant ELSE -montant END),0)
    FROM transactions WHERE YEAR(date_trans) < ?
");
$stmt2->execute([$annee]);
$reports_anterieurs = (float)$stmt2->fetchColumn();

$total_capitaux = $reports_anterieurs + $resultat;

// ── DETTES ─────────────────────────────────────────────────────
// Dettes fournisseurs (achats non payés)
$dettes_fournisseurs = 0; // si module Achats non encore fait
try {
    $dettes_fournisseurs = (float)$pdo->query("
        SELECT COALESCE(SUM(montant_ttc - montant_paye),0) FROM achats WHERE statut_paiement IN ('non payé','partiel')
    ")->fetchColumn();
} catch(Exception $e) {}

// Dettes sociales (salaires en attente)
$stmt_sal = $pdo->prepare("SELECT COALESCE(SUM(salaire_net),0) FROM salaires WHERE statut='en attente' AND annee=?");
$stmt_sal->execute([$annee]);
$dettes_sociales = (float)$stmt_sal->fetchColumn();

$total_dettes  = $dettes_fournisseurs + $dettes_sociales;
$total_passif  = $total_capitaux + $total_dettes;

pageOpen('Bilan', 'Bilan comptable de l\'exercice '.$annee, 'bilan');
?>

<div class="page-hd">
  <div>
    <div class="page-title">⚖️ Bilan comptable</div>
    <div class="page-sub">Exercice <?= $annee ?></div>
  </div>
  <div class="d-flex gap-2 align-items-center">
    <form method="GET" class="d-flex gap-2">
      <select name="annee" class="form-select form-select-sm" onchange="this.form.submit()" style="width:110px">
        <?php for ($y=date('Y'); $y>=date('Y')-4; $y--): ?>
        <option value="<?=$y?>" <?=$annee===$y?'selected':''?>><?=$y?></option>
        <?php endfor; ?>
      </select>
    </form>
    <button class="btn-out" onclick="window.print()" style="font-size:.8rem">
      <i class="bi bi-printer"></i> Imprimer
    </button>
  </div>
</div>

<!-- ── Alerte équilibre ── -->
<?php
$ecart = abs($total_actif - $total_passif);
if ($ecart > 1):
?>
<div class="flash-err mb-3">
  <i class="bi bi-exclamation-triangle-fill"></i>
  Le bilan n'est pas équilibré. Écart : <?= fmtMontant($ecart) ?>. Vérifiez les données ou complétez le module Achats.
</div>
<?php else: ?>
<div class="flash-ok mb-3">
  <i class="bi bi-check-circle-fill"></i>
  Bilan équilibré ✅ — Actif = Passif = <?= fmtMontant($total_actif) ?>
</div>
<?php endif; ?>

<!-- ── KPIs rapides ── -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-boxes" style="color:var(--fin)"></i>
      <div class="kpi-val"><?= fmtMontant($valeur_stocks) ?></div>
      <div class="kpi-lbl">Valeur des stocks</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-people" style="color:#0284C7"></i>
      <div class="kpi-val"><?= fmtMontant($creances_clients) ?></div>
      <div class="kpi-lbl">Créances clients</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-wallet2" style="color:#10B981"></i>
      <div class="kpi-val"><?= fmtMontant($total_tresorerie) ?></div>
      <div class="kpi-lbl">Trésorerie</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-graph-up" style="color:<?= $resultat>=0?'#10B981':'#EF4444' ?>"></i>
      <div class="kpi-val" style="color:<?= $resultat>=0?'#10B981':'#EF4444' ?>"><?= fmtMontant(abs($resultat)) ?></div>
      <div class="kpi-lbl">Résultat <?= $annee ?></div></div>
  </div>
</div>

<!-- ══ DOCUMENT BILAN ══ -->
<div class="doc-fin" id="bilanDoc">

  <!-- En-tête document -->
  <div style="text-align:center;margin-bottom:1.5rem;padding-bottom:1rem;border-bottom:3px solid var(--fin)">
    <div style="font-size:1.2rem;font-weight:700;color:var(--fin)">NZIP INDUSTRY GC</div>
    <div style="font-size:1rem;font-weight:600;margin:.3rem 0">BILAN AU 31 DÉCEMBRE <?= $annee ?></div>
    <div style="font-size:.82rem;color:var(--muted)">(Montants en FCFA)</div>
  </div>

  <div class="row g-4">

    <!-- ── ACTIF ── -->
    <div class="col-md-6">
      <table>
        <thead>
          <tr>
            <th colspan="2" style="text-align:center;letter-spacing:.08em">ACTIF</th>
          </tr>
          <tr style="background:#FFFBEB">
            <th style="background:none;color:var(--fin)">Poste</th>
            <th style="background:none;color:var(--fin);text-align:right">Montant (FCFA)</th>
          </tr>
        </thead>
        <tbody>

          <!-- Actif circulant -->
          <tr style="background:#FFFBEB">
            <td colspan="2" style="font-weight:600;font-size:.85rem;padding:.6rem .7rem">
              <i class="bi bi-arrow-right me-1" style="color:var(--fin)"></i>ACTIF CIRCULANT
            </td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Stocks de produits</td>
            <td style="text-align:right;font-weight:500"><?= fmtMontant($valeur_stocks) ?></td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Créances clients</td>
            <td style="text-align:right;font-weight:500"><?= fmtMontant($creances_clients) ?></td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Caisse(s)</td>
            <td style="text-align:right;font-weight:500"><?= fmtMontant($tresorerie_caisses) ?></td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Banque(s)</td>
            <td style="text-align:right;font-weight:500"><?= fmtMontant($tresorerie_banques) ?></td>
          </tr>
          <tr class="total-row">
            <td>Total actif circulant</td>
            <td style="text-align:right"><?= fmtMontant($total_actif_circ) ?></td>
          </tr>

          <!-- Total général actif -->
          <tr style="background:var(--fin);color:#fff">
            <td style="font-weight:700;font-size:1rem;padding:.7rem">TOTAL ACTIF</td>
            <td style="text-align:right;font-weight:700;font-size:1rem;padding:.7rem"><?= fmtMontant($total_actif) ?></td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- ── PASSIF ── -->
    <div class="col-md-6">
      <table>
        <thead>
          <tr>
            <th colspan="2" style="text-align:center;letter-spacing:.08em">PASSIF</th>
          </tr>
          <tr style="background:#FFFBEB">
            <th style="background:none;color:var(--fin)">Poste</th>
            <th style="background:none;color:var(--fin);text-align:right">Montant (FCFA)</th>
          </tr>
        </thead>
        <tbody>

          <!-- Capitaux propres -->
          <tr style="background:#FFFBEB">
            <td colspan="2" style="font-weight:600;font-size:.85rem;padding:.6rem .7rem">
              <i class="bi bi-arrow-right me-1" style="color:var(--fin)"></i>CAPITAUX PROPRES
            </td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Report à nouveau</td>
            <td style="text-align:right;font-weight:500;color:<?= $reports_anterieurs>=0?'inherit':'#EF4444' ?>">
              <?= fmtMontant($reports_anterieurs) ?>
            </td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Résultat de l'exercice <?= $annee ?></td>
            <td style="text-align:right;font-weight:600;color:<?= $resultat>=0?'#10B981':'#EF4444' ?>">
              <?= $resultat>=0?'+':'' ?><?= fmtMontant($resultat) ?>
            </td>
          </tr>
          <tr class="total-row">
            <td>Total capitaux propres</td>
            <td style="text-align:right;color:<?= $total_capitaux>=0?'inherit':'#EF4444' ?>"><?= fmtMontant($total_capitaux) ?></td>
          </tr>

          <!-- Dettes -->
          <tr style="background:#FFFBEB">
            <td colspan="2" style="font-weight:600;font-size:.85rem;padding:.6rem .7rem">
              <i class="bi bi-arrow-right me-1" style="color:var(--fin)"></i>DETTES
            </td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Dettes fournisseurs</td>
            <td style="text-align:right;font-weight:500"><?= fmtMontant($dettes_fournisseurs) ?></td>
          </tr>
          <tr>
            <td style="padding-left:1.5rem">Dettes sociales (salaires)</td>
            <td style="text-align:right;font-weight:500"><?= fmtMontant($dettes_sociales) ?></td>
          </tr>
          <tr class="total-row">
            <td>Total dettes</td>
            <td style="text-align:right"><?= fmtMontant($total_dettes) ?></td>
          </tr>

          <!-- Total général passif -->
          <tr style="background:var(--fin);color:#fff">
            <td style="font-weight:700;font-size:1rem;padding:.7rem">TOTAL PASSIF</td>
            <td style="text-align:right;font-weight:700;font-size:1rem;padding:.7rem"><?= fmtMontant($total_passif) ?></td>
          </tr>
        </tbody>
      </table>
    </div>

  </div>

  <!-- Note de bas de page -->
  <div style="margin-top:2rem;padding-top:1rem;border-top:1px solid var(--border);font-size:.75rem;color:var(--muted);text-align:center">
    Bilan généré automatiquement depuis NZIP INDUSTRY GC &nbsp;·&nbsp; Exercice <?= $annee ?> &nbsp;·&nbsp; Édité le <?= date('d/m/Y') ?>
    <br><em>Document non contractuel — à faire valider par un expert-comptable agréé</em>
  </div>

</div>

<style>
@media print {
  .sidebar, .topbar, .page-hd, .row.g-3.mb-4, .flash-ok, .flash-err, .no-print { display:none !important; }
  .main { margin:0 !important; padding:0 !important; }
  .doc-fin { max-width:100%; }
}
</style>

<?php pageClose(); ?>
