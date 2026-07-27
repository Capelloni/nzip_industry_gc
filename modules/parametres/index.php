<?php
require_once '_init.php';

$defauts = parametresParDefaut();
$champs = [];
foreach ($defauts as $cle => $val) { $champs[$cle] = getParam($pdo, $cle, $val); }

// ── Complétude des infos entreprise ──────────────────────────────
$champsEntreprise = ['entreprise_nom','entreprise_adresse','entreprise_ville','entreprise_telephone','entreprise_email','entreprise_rccm','entreprise_niu'];
$nbRemplis = 0;
foreach ($champsEntreprise as $c) { if (!empty($champs[$c])) $nbRemplis++; }
$pctCompletude = round($nbRemplis / count($champsEntreprise) * 100);

// ── Sauvegardes ──────────────────────────────────────────────────
$fichiersBackup = glob(BACKUP_DIR . '*.sql') ?: [];
$nbBackups      = count($fichiersBackup);
$derniereBackup = null;
if ($fichiersBackup) {
    usort($fichiersBackup, fn($a,$b) => filemtime($b) <=> filemtime($a));
    $derniereBackup = $fichiersBackup[0];
}
$tailleBackups  = array_sum(array_map('filesize', $fichiersBackup));

// ── Dernières actions sur ce module ──────────────────────────────
$dernieres_actions = $pdo->query("
    SELECT l.*, CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM logs_actions l
    LEFT JOIN users u ON l.user_id = u.id
    WHERE l.module = 'parametres'
    ORDER BY l.created_at DESC LIMIT 6
")->fetchAll();

pageOpen('Tableau de bord', 'Vue d\'ensemble de la configuration système', 'index');
?>

<div class="page-hd">
  <div>
    <div class="page-title">⚙️ Paramètres</div>
    <div class="page-sub">Configuration de l'entreprise, du système et des sauvegardes</div>
  </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-building" style="color:var(--par)"></i>
      <div class="kpi-val" style="color:<?= $pctCompletude<100?'#D97706':'#10B981' ?>"><?= $pctCompletude ?>%</div>
      <div class="kpi-lbl">Profil entreprise complété</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-cash-coin" style="color:#0284C7"></i>
      <div class="kpi-val"><?= e($champs['systeme_devise']) ?></div>
      <div class="kpi-lbl">Devise active</div>
    </div>
  </div>

  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-percent" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= e($champs['systeme_tva_defaut']) ?>%</div>
      <div class="kpi-lbl">TVA par défaut</div>
    </div>
  </div>

  <?php if ($S_SUPER_ADMIN): ?>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-hdd-network" style="color:<?= $nbBackups>0?'#10B981':'#DC2626' ?>"></i>
      <div class="kpi-val" style="color:<?= $nbBackups>0?'inherit':'#DC2626' ?>"><?= $nbBackups ?></div>
      <div class="kpi-lbl">Sauvegardes disponibles</div>
    </div>
  </div>
  <?php endif; ?>

</div>

<?php if ($pctCompletude < 100): ?>
<div class="flash-err" style="background:#FEF3C7;border-color:#FDE68A;color:#92400E">
  <i class="bi bi-info-circle-fill"></i>
  Le profil entreprise est incomplet (<?= $pctCompletude ?>%) — certaines informations manquantes apparaîtront vides sur les documents imprimés (factures, devis).
  <a href="entreprise.php" style="color:#92400E;text-decoration:underline;margin-left:.3rem">Compléter maintenant</a>
</div>
<?php endif; ?>

<?php if ($S_SUPER_ADMIN && $nbBackups === 0): ?>
<div class="flash-err">
  <i class="bi bi-exclamation-triangle-fill"></i>
  Aucune sauvegarde n'a encore été créée. <a href="sauvegardes.php" style="color:#991B1B;text-decoration:underline;margin-left:.3rem">Créer la première sauvegarde</a>
</div>
<?php endif; ?>

<div class="row g-3">

  <!-- ── Résumé entreprise ── -->
  <div class="col-lg-6">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-building me-2" style="color:var(--par)"></i>Entreprise</span>
        <a href="entreprise.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Modifier</a>
      </div>
      <div class="card-bd">
        <div style="display:flex;gap:1rem;align-items:center">
          <?php if (!empty($champs['entreprise_logo']) && is_file(UPLOAD_DIR . $champs['entreprise_logo'])): ?>
            <img src="<?= BASE_URL ?>/uploads/parametres/<?= e($champs['entreprise_logo']) ?>" style="width:56px;height:56px;object-fit:contain;border:1px solid var(--border);border-radius:8px;padding:.3rem;background:#fff">
          <?php else: ?>
            <div style="width:56px;height:56px;background:#F5F0EB;border-radius:8px;display:flex;align-items:center;justify-content:center;color:var(--muted)">
              <i class="bi bi-building" style="font-size:1.5rem"></i>
            </div>
          <?php endif; ?>
          <div>
            <div style="font-weight:600"><?= e($champs['entreprise_nom']) ?></div>
            <div style="font-size:.8rem;color:var(--muted)">
              <?= e($champs['entreprise_ville'] ?: 'Ville non renseignée') ?><?= $champs['entreprise_pays'] ? ', '.e($champs['entreprise_pays']) : '' ?>
            </div>
          </div>
        </div>
        <div class="row g-2 mt-3" style="font-size:.82rem">
          <div class="col-6"><i class="bi bi-telephone me-1" style="color:var(--muted)"></i><?= e($champs['entreprise_telephone'] ?: '—') ?></div>
          <div class="col-6"><i class="bi bi-envelope me-1" style="color:var(--muted)"></i><?= e($champs['entreprise_email'] ?: '—') ?></div>
          <div class="col-6"><i class="bi bi-file-earmark-text me-1" style="color:var(--muted)"></i>RCCM: <?= e($champs['entreprise_rccm'] ?: '—') ?></div>
          <div class="col-6"><i class="bi bi-file-earmark-text me-1" style="color:var(--muted)"></i>NIU: <?= e($champs['entreprise_niu'] ?: '—') ?></div>
        </div>
      </div>
    </div>
  </div>

  <!-- ── Numérotation active ── -->
  <div class="col-lg-6">
    <div class="card-n h-100">
      <div class="card-hd">
        <span><i class="bi bi-hash me-2" style="color:var(--par)"></i>Numérotation</span>
        <a href="systeme.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Modifier</a>
      </div>
      <div class="card-bd p-0">
        <table class="table table-sm mb-0">
          <tbody>
            <tr><td>Achats</td><td style="text-align:right"><span class="bfn"><?= e($champs['num_prefix_achats']) ?></span></td></tr>
            <tr><td>Ventes</td><td style="text-align:right"><span class="bfn"><?= e($champs['num_prefix_ventes']) ?></span></td></tr>
            <tr><td>Devis</td><td style="text-align:right"><span class="bfn"><?= e($champs['num_prefix_devis']) ?></span></td></tr>
            <tr><td>Factures</td><td style="text-align:right"><span class="bfn"><?= e($champs['num_prefix_factures']) ?></span></td></tr>
            <tr><td>Fournisseurs</td><td style="text-align:right"><span class="bfn"><?= e($champs['num_prefix_fournisseurs']) ?></span></td></tr>
            <tr><td>Employés</td><td style="text-align:right"><span class="bfn"><?= e($champs['num_prefix_employes']) ?></span></td></tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>

</div>

<?php if ($S_SUPER_ADMIN): ?>
<!-- ── Sauvegardes ── -->
<div class="card-n mt-3">
  <div class="card-hd">
    <span><i class="bi bi-hdd-network me-2" style="color:var(--par)"></i>Sauvegardes</span>
    <a href="sauvegardes.php" class="btn-par" style="font-size:.76rem;padding:.25rem .7rem">Gérer les sauvegardes</a>
  </div>
  <div class="card-bd">
    <div class="row g-3" style="font-size:.85rem">
      <div class="col-md-4">
        <div style="color:var(--muted);font-size:.72rem;text-transform:uppercase">Dernière sauvegarde</div>
        <strong><?= $derniereBackup ? date('d/m/Y H:i', filemtime($derniereBackup)) : 'Aucune' ?></strong>
      </div>
      <div class="col-md-4">
        <div style="color:var(--muted);font-size:.72rem;text-transform:uppercase">Nombre total</div>
        <strong><?= $nbBackups ?></strong>
      </div>
      <div class="col-md-4">
        <div style="color:var(--muted);font-size:.72rem;text-transform:uppercase">Espace utilisé</div>
        <strong><?= fmtTaille($tailleBackups) ?></strong>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ── Dernières actions ── -->
<?php if (!empty($dernieres_actions)): ?>
<div class="card-n mt-3">
  <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Dernières modifications de configuration</span></div>
  <div class="card-bd p-0">
    <table class="table table-hover mb-0">
      <thead class="table-light"><tr><th>Action</th><th>Détail</th><th>Par</th><th>Date</th></tr></thead>
      <tbody>
      <?php foreach ($dernieres_actions as $a): ?>
        <tr>
          <td><span class="bfn"><?= e($a['action']) ?></span></td>
          <td style="font-size:.82rem"><?= e($a['detail'] ?: '—') ?></td>
          <td style="font-size:.8rem"><?= e($a['operateur'] ?: '—') ?></td>
          <td style="font-size:.78rem;color:var(--muted)"><?= fdatetime($a['created_at']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
<?php endif; ?>

<?php pageClose(); ?>