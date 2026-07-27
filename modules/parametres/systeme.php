<?php
require_once '_init.php';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $paires = [
        'systeme_devise'          => trim($_POST['devise'] ?? 'FCFA'),
        'systeme_tva_defaut'      => (string)(float)str_replace(',','.', $_POST['tva_defaut'] ?? '19.25'),
        'num_prefix_achats'       => strtoupper(trim($_POST['num_prefix_achats']       ?? 'ACH')),
        'num_prefix_ventes'       => strtoupper(trim($_POST['num_prefix_ventes']       ?? 'VTE')),
        'num_prefix_devis'        => strtoupper(trim($_POST['num_prefix_devis']        ?? 'DEV')),
        'num_prefix_factures'     => strtoupper(trim($_POST['num_prefix_factures']     ?? 'FAC')),
        'num_prefix_fournisseurs' => strtoupper(trim($_POST['num_prefix_fournisseurs'] ?? 'FRN')),
        'num_prefix_clients'      => strtoupper(trim($_POST['num_prefix_clients']      ?? 'CLT')),
        'num_prefix_employes'     => strtoupper(trim($_POST['num_prefix_employes']     ?? 'EMP')),
        'num_prefix_bl'           => strtoupper(trim($_POST['num_prefix_bl']           ?? 'BL')),
    ];

    // Validation basique : préfixes non vides, alphanumériques
    foreach ($paires as $cle => $val) {
        if (str_starts_with($cle, 'num_prefix_') && (empty($val) || !preg_match('/^[A-Z0-9]{1,10}$/', $val))) {
            flashErr("Préfixe invalide pour « $cle » (1 à 10 caractères alphanumériques).");
            header('Location: systeme.php'); exit;
        }
    }

    setParams($pdo, $paires);
    flashOk('Paramètres système mis à jour.');
    header('Location: systeme.php'); exit;
}

// ── Données actuelles ──────────────────────────────────────────
$defauts = parametresParDefaut();
$champs = [];
foreach ($defauts as $cle => $val) {
    if (str_starts_with($cle, 'systeme_') || str_starts_with($cle, 'num_prefix_')) {
        $champs[$cle] = getParam($pdo, $cle, $val);
    }
}

$labels_numerotation = [
    'num_prefix_achats'       => ['Achats',       'achats.php',       'AchatModel::getNextNumeroAchat()'],
    'num_prefix_ventes'       => ['Ventes',       'ventes.php',       'genererNumero(..., \'VTE\', \'ventes\')'],
    'num_prefix_devis'        => ['Devis',        'devis.php',        'genererNumero(..., \'DEV\', \'devis\')'],
    'num_prefix_factures'     => ['Factures',     'factures.php',     '—'],
    'num_prefix_fournisseurs' => ['Fournisseurs', 'fournisseurs.php', 'getNextCodeFournisseur()'],
    'num_prefix_clients'      => ['Clients',      'clients.php',      '—'],
    'num_prefix_employes'     => ['Employés',     'employes.php',     '—'],
    'num_prefix_bl'           => ['Bons de livraison', 'bons_livraison.php', '—'],
];

pageOpen('Système & numérotation', 'Devise, TVA et formats de numérotation', 'systeme');
?>

<div class="page-hd">
  <div>
    <div class="page-title">⚙️ Système & numérotation</div>
    <div class="page-sub">Paramètres globaux utilisés dans tous les modules</div>
  </div>
</div>

<div class="flash-err" style="background:#FEF3C7;border-color:#FDE68A;color:#92400E">
  <i class="bi bi-info-circle-fill"></i>
  Les préfixes de numérotation définis ici <strong>ne sont pas encore branchés</strong> aux générateurs de numéros de chaque module (ils utilisent encore des préfixes codés en dur). Une mise à jour de chaque module sera nécessaire pour qu'ils lisent ces paramètres — je peux m'en charger si tu veux, module par module.
</div>

<div class="row g-3">

  <!-- ── Devise & TVA ── -->
  <div class="col-lg-5">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-cash-coin me-2" style="color:var(--par)"></i>Devise & fiscalité</span></div>
      <div class="card-bd">
        <form method="POST" id="formSysteme">
          <input type="hidden" name="num_prefix_achats" id="hidAchats" value="<?= e($champs['num_prefix_achats']) ?>">
          <input type="hidden" name="num_prefix_ventes" id="hidVentes" value="<?= e($champs['num_prefix_ventes']) ?>">
          <input type="hidden" name="num_prefix_devis" id="hidDevis" value="<?= e($champs['num_prefix_devis']) ?>">
          <input type="hidden" name="num_prefix_factures" id="hidFactures" value="<?= e($champs['num_prefix_factures']) ?>">
          <input type="hidden" name="num_prefix_fournisseurs" id="hidFournisseurs" value="<?= e($champs['num_prefix_fournisseurs']) ?>">
          <input type="hidden" name="num_prefix_clients" id="hidClients" value="<?= e($champs['num_prefix_clients']) ?>">
          <input type="hidden" name="num_prefix_employes" id="hidEmployes" value="<?= e($champs['num_prefix_employes']) ?>">
          <input type="hidden" name="num_prefix_bl" id="hidBl" value="<?= e($champs['num_prefix_bl']) ?>">

          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Devise</label>
              <select name="devise" class="form-select">
                <?php foreach (['FCFA','EUR','USD'] as $d): ?>
                <option value="<?= $d ?>" <?= $champs['systeme_devise']===$d?'selected':'' ?>><?= $d ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12">
              <label class="fl-label">TVA par défaut (%)</label>
              <input type="number" name="tva_defaut" class="form-control" min="0" max="100" step="0.01" value="<?= e($champs['systeme_tva_defaut']) ?>">
            </div>
            <div class="col-12">
              <button type="submit" class="btn-par"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- ── Numérotation ── -->
  <div class="col-lg-7">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-hash me-2" style="color:var(--par)"></i>Préfixes de numérotation</span></div>
      <div class="card-bd p-0">
        <table class="table table-hover mb-0">
          <thead class="table-light">
            <tr><th>Type de document</th><th>Préfixe</th><th>Exemple généré</th></tr>
          </thead>
          <tbody>
          <?php foreach ($labels_numerotation as $cle => [$label, $fichier, $fonction]): ?>
            <tr>
              <td style="font-weight:500"><?= e($label) ?><div style="font-size:.7rem;color:var(--muted)"><?= e($fichier) ?></div></td>
              <td>
                <input type="text" class="form-control form-control-sm num-input" data-target="<?= substr($cle, strrpos($cle,'_')+1) ?>"
                       value="<?= e($champs[$cle]) ?>" maxlength="10" style="width:110px;text-transform:uppercase">
              </td>
              <td style="font-size:.8rem;color:var(--muted)" id="exemple_<?= $cle ?>"><?= e($champs[$cle]) ?>-<?= date('Y') ?>-000001</td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <div class="p-3">
          <button type="submit" form="formSysteme" class="btn-par"><i class="bi bi-check-lg me-1"></i> Enregistrer la numérotation</button>
        </div>
      </div>
    </div>
  </div>

</div>

<script>
// Synchronise les inputs de la table de numérotation vers les champs cachés du formulaire principal
const mapCibles = {
    'achats':'hidAchats', 'ventes':'hidVentes', 'devis':'hidDevis', 'factures':'hidFactures',
    'fournisseurs':'hidFournisseurs', 'clients':'hidClients', 'employes':'hidEmployes', 'bl':'hidBl'
};
document.querySelectorAll('.num-input').forEach(input => {
    input.addEventListener('input', function() {
        this.value = this.value.toUpperCase();
        const hidId = mapCibles[this.dataset.target];
        if (hidId) document.getElementById(hidId).value = this.value;
        const row = this.closest('tr');
        const exempleCell = row.querySelector('[id^="exemple_"]');
        if (exempleCell) exempleCell.textContent = (this.value || '???') + '-<?= date("Y") ?>-000001';
    });
});
</script>

<?php pageClose(); ?>