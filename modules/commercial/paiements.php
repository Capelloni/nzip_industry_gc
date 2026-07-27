<?php
require_once '_init.php';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Enregistrer paiement
    if ($action === 'paiement') {
        $vente_id = (int)($_POST['vente_id'] ?? 0);
        $montant  = (float)str_replace(',','.',$_POST['montant'] ?? 0);
        $mode     = $_POST['mode'] ?? 'espèces';
        $note     = trim($_POST['note'] ?? '');

        if ($vente_id === 0 || $montant <= 0) {
            flashErr('Montant invalide.'); header('Location: paiements.php'); exit;
        }

        $stmt = $pdo->prepare("SELECT montant_ttc, montant_paye FROM ventes WHERE id=?");
        $stmt->execute([$vente_id]);
        $v = $stmt->fetch();
        if (!$v) { flashErr('Vente introuvable.'); header('Location: paiements.php'); exit; }

        $nouveau  = min($v['montant_ttc'], $v['montant_paye'] + $montant);
        $statut   = $nouveau >= $v['montant_ttc'] ? 'payé' : 'partiel';
        $pdo->prepare("UPDATE ventes SET montant_paye=?, statut_paiement=?, mode_paiement=? WHERE id=?")
            ->execute([$nouveau, $statut, $mode, $vente_id]);

        // Enregistrer dans transactions si caisse active
        try {
            $caisse = $pdo->query("SELECT id FROM caisses WHERE actif=1 LIMIT 1")->fetch();
            if ($caisse) {
                $pdo->prepare("INSERT INTO transactions (type,montant,categorie,description,reference,caisse_id,date_trans,user_id) VALUES ('recette',?,?,?,?,?,CURDATE(),?)")
                    ->execute([$montant,'Vente','Encaissement vente',$note,$caisse['id'],$S_ID]);
                $pdo->prepare("UPDATE caisses SET solde_actuel=solde_actuel+? WHERE id=?")->execute([$montant,$caisse['id']]);
            }
        } catch(Exception $e) { /* caisse optionnelle */ }

        flashOk("Paiement de ".fmtMontant($montant)." enregistré. Statut : $statut.");
        header('Location: paiements.php'); exit;
    }
}

// ── Filtres ───────────────────────────────────────────────────
$filtre = $_GET['filtre'] ?? 'impayes'; // impayes | partiels | tous
$filtre_mois = $_GET['mois'] ?? date('Y-m');

// ── Ventes impayées / partielles ─────────────────────────────
$where = match($filtre) {
    'impayes'  => "v.statut_paiement = 'non payé'",
    'partiels' => "v.statut_paiement = 'partiel'",
    default    => "v.statut_paiement IN ('non payé','partiel')",
};

$ventes = $pdo->query("
    SELECT v.id, v.numero, v.date_vente, v.montant_ttc,
           v.montant_paye, v.statut_paiement, v.mode_paiement,
           (v.montant_ttc - v.montant_paye) AS reste_du,
           c.nom AS client, c.telephone, c.id AS client_id
    FROM ventes v
    JOIN clients c ON v.client_id = c.id
    WHERE $where
    ORDER BY v.date_vente ASC
")->fetchAll();

// ── Stats ─────────────────────────────────────────────────────
$total_impayes  = array_sum(array_column($ventes, 'reste_du'));
$nb_impayes     = count(array_filter($ventes, fn($v) => $v['statut_paiement'] === 'non payé'));
$nb_partiels    = count(array_filter($ventes, fn($v) => $v['statut_paiement'] === 'partiel'));
$mt_partiels    = array_sum(array_column(array_filter($ventes, fn($v) => $v['statut_paiement'] === 'partiel'), 'reste_du'));

// ── Historique paiements du mois ─────────────────────────────
$historique = $pdo->prepare("
    SELECT v.numero, v.montant_paye, v.mode_paiement,
           v.date_vente, c.nom AS client, v.montant_ttc
    FROM ventes v
    JOIN clients c ON v.client_id = c.id
    WHERE v.statut_paiement IN ('payé','partiel')
    AND DATE_FORMAT(v.date_vente,'%Y-%m') = ?
    ORDER BY v.date_vente DESC
    LIMIT 15
");
$historique->execute([$filtre_mois]);
$historique = $historique->fetchAll();

// ── Top créanciers (clients avec le plus gros impayé) ────────
$top_creanciers = $pdo->query("
    SELECT c.nom, c.id,
           COUNT(v.id) AS nb_ventes,
           SUM(v.montant_ttc - v.montant_paye) AS total_du
    FROM ventes v
    JOIN clients c ON v.client_id = c.id
    WHERE v.statut_paiement IN ('non payé','partiel')
    GROUP BY v.client_id
    ORDER BY total_du DESC
    LIMIT 5
")->fetchAll();

pageOpen('Suivi des paiements', 'Créances et encaissements', 'paiements');
?>

<div class="page-hd">
  <div>
    <div class="page-title">💳 Suivi des paiements</div>
    <div class="page-sub">
      Total créances : <strong style="color:#EF4444"><?= fmtMontant($total_impayes) ?></strong>
      &nbsp;·&nbsp; <?= count($ventes) ?> vente(s) en attente
    </div>
  </div>
</div>

<!-- KPIs -->
<div class="row g-3 mb-4">
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-x-circle-fill" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:#EF4444"><?= $nb_impayes ?></div>
      <div class="kpi-lbl">Totalement impayées</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-dash-circle-fill" style="color:#F59E0B"></i>
      <div class="kpi-val" style="color:#F59E0B"><?= $nb_partiels ?></div>
      <div class="kpi-lbl">Partiellement payées</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-cash-stack" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:#EF4444"><?= fmtMontant($total_impayes) ?></div>
      <div class="kpi-lbl">Total créances</div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi">
      <i class="bi bi-people" style="color:#7C3AED"></i>
      <div class="kpi-val"><?= count($top_creanciers) ?></div>
      <div class="kpi-lbl">Clients débiteurs</div>
    </div>
  </div>
</div>

<div class="row g-3">

  <!-- Liste impayés -->
  <div class="col-lg-8">

    <!-- Filtres -->
    <div class="d-flex gap-2 mb-3">
      <a href="paiements.php?filtre=tous"
         class="btn-<?= $filtre==='tous'?'com':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
        Tous (<?= $nb_impayes+$nb_partiels ?>)
      </a>
      <a href="paiements.php?filtre=impayes"
         class="btn-<?= $filtre==='impayes'?'com':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
        ❌ Impayés (<?= $nb_impayes ?>)
      </a>
      <a href="paiements.php?filtre=partiels"
         class="btn-<?= $filtre==='partiels'?'com':'out' ?>" style="font-size:.78rem;padding:.3rem .8rem">
        🔶 Partiels (<?= $nb_partiels ?>)
      </a>
    </div>

    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-exclamation-circle me-2 text-danger"></i>Ventes en attente de paiement</span>
      </div>
      <div class="card-bd p-0">
        <table id="tblPmt" class="table table-hover mb-0">
          <thead class="table-light">
            <tr>
              <th>N° Vente</th>
              <th>Client</th>
              <th>Date</th>
              <th>Total TTC</th>
              <th>Payé</th>
              <th>Reste dû</th>
              <th>Action</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach ($ventes as $v):
            $pct  = $v['montant_ttc']>0 ? round($v['montant_paye']/$v['montant_ttc']*100) : 0;
            $anciennete = (int)floor((time()-strtotime($v['date_vente']))/86400);
            $age_color  = $anciennete > 60 ? '#EF4444' : ($anciennete > 30 ? '#F59E0B' : '#10B981');
          ?>
            <tr>
              <td>
                <code style="font-size:.74rem"><?= e($v['numero']) ?></code>
                <div style="font-size:.68rem;color:<?=$age_color?>;font-weight:500"><?=$anciennete?> j</div>
              </td>
              <td>
                <strong style="font-size:.83rem"><?= e($v['client']) ?></strong>
                <?php if($v['telephone']): ?>
                <div style="font-size:.71rem;color:var(--muted)"><?= e($v['telephone']) ?></div>
                <?php endif; ?>
              </td>
              <td style="font-size:.78rem"><?= fdate($v['date_vente']) ?></td>
              <td><?= fmtMontant($v['montant_ttc']) ?></td>
              <td>
                <span style="color:#10B981;font-size:.83rem"><?= fmtMontant($v['montant_paye']) ?></span>
                <div class="prog-bar" style="margin-top:2px;width:55px">
                  <div class="prog-fill" style="width:<?=$pct?>%;background:#10B981"></div>
                </div>
              </td>
              <td>
                <strong style="color:#EF4444"><?= fmtMontant($v['reste_du']) ?></strong>
              </td>
              <td>
                <button class="btn-com" style="font-size:.76rem;padding:.28rem .7rem"
                  onclick="ouvrirEncaissement(<?=$v['id']?>, <?=$v['reste_du']?>, '<?=e($v['numero'])?>', '<?=e($v['client'])?>')">
                  <i class="bi bi-cash-coin me-1"></i>Encaisser
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- Panneau droit -->
  <div class="col-lg-4">

    <!-- Top créanciers -->
    <div class="card-n mb-3">
      <div class="card-hd"><span><i class="bi bi-person-exclamation me-2 text-danger"></i>Top débiteurs</span></div>
      <div class="card-bd p-0">
        <?php if (empty($top_creanciers)): ?>
          <div style="padding:1.2rem;text-align:center;color:#10B981;font-size:.84rem">
            <i class="bi bi-check-circle-fill me-1"></i>Aucune créance en cours 🎉
          </div>
        <?php else: foreach ($top_creanciers as $i => $cr):
            $max = max(array_column($top_creanciers,'total_du'));
            $pct = $max > 0 ? round($cr['total_du']/$max*100) : 0;
        ?>
          <div style="padding:.65rem 1rem;border-bottom:1px solid #F5F0EB">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:3px">
              <div style="display:flex;align-items:center;gap:7px">
                <div style="width:20px;height:20px;min-width:20px;background:#FEE2E2;color:#EF4444;border-radius:5px;display:flex;align-items:center;justify-content:center;font-size:.72rem;font-weight:700"><?=$i+1?></div>
                <span style="font-size:.83rem;font-weight:500"><?= e($cr['nom']) ?></span>
              </div>
              <strong style="font-size:.82rem;color:#EF4444"><?= fmtMontant($cr['total_du']) ?></strong>
            </div>
            <div class="prog-bar">
              <div class="prog-fill" style="width:<?=$pct?>%;background:#EF4444"></div>
            </div>
            <div style="font-size:.7rem;color:var(--muted);margin-top:2px"><?=$cr['nb_ventes']?> vente(s) non soldée(s)</div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>

    <!-- Historique encaissements du mois -->
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-clock-history me-2"></i>Encaissements récents</span>
        <input type="month" value="<?=e($filtre_mois)?>"
               onchange="window.location='paiements.php?mois='+this.value+'&filtre=<?=e($filtre)?>'"
               class="form-control form-control-sm" style="width:130px">
      </div>
      <div class="card-bd p-0">
        <?php if (empty($historique)): ?>
          <div style="padding:1.2rem;text-align:center;color:var(--muted);font-size:.84rem">
            Aucun encaissement ce mois
          </div>
        <?php else: foreach ($historique as $h): ?>
          <div style="padding:.55rem 1rem;border-bottom:1px solid #F5F0EB;font-size:.82rem">
            <div style="display:flex;justify-content:space-between;align-items:center">
              <div>
                <code style="font-size:.73rem"><?= e($h['numero']) ?></code>
                <span style="font-size:.8rem;font-weight:500;margin-left:5px"><?= e($h['client']) ?></span>
              </div>
              <span style="color:#10B981;font-weight:600"><?= fmtMontant($h['montant_paye']) ?></span>
            </div>
            <div style="color:var(--muted);font-size:.72rem;margin-top:1px">
              <?= fdate($h['date_vente']) ?> · <?= e($h['mode_paiement']) ?>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- ══ MODAL ENCAISSEMENT ══ -->
<div class="modal fade" id="modalEnc" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action"   value="paiement">
        <input type="hidden" name="vente_id" id="encId">
        <div class="modal-header" style="background:#D1FAE5">
          <h5 class="modal-title"><i class="bi bi-cash-coin me-2 text-success"></i>Encaisser</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div style="background:#F5F9FF;border-radius:8px;padding:.65rem .8rem;margin-bottom:1rem;font-size:.83rem">
            <div id="encNum" style="font-weight:600"></div>
            <div id="encClient" style="color:var(--muted);font-size:.78rem"></div>
            <div style="margin-top:.3rem">
              Reste dû : <strong id="encReste" style="color:#EF4444"></strong>
            </div>
          </div>
          <div class="mb-3">
            <label class="fl-label">Montant encaissé *</label>
            <div class="input-group">
              <input type="number" name="montant" id="encMt" class="form-control"
                     min="1" step="1" required>
              <span class="input-group-text" style="font-size:.82rem">FCFA</span>
            </div>
          </div>
          <div class="mb-3">
            <label class="fl-label">Mode de paiement</label>
            <select name="mode" class="form-select">
              <option value="espèces">Espèces</option>
              <option value="chèque">Chèque</option>
              <option value="virement">Virement bancaire</option>
              <option value="mobile money">Mobile Money</option>
            </select>
          </div>
          <div>
            <label class="fl-label">Note (optionnel)</label>
            <input type="text" name="note" class="form-control"
                   placeholder="Référence chèque, numéro reçu…">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-success-s">
            <i class="bi bi-check-lg me-1"></i> Valider l'encaissement
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function(){
    if ($('#tblPmt').length) {
        $('#tblPmt').DataTable({
            order:[[2,'asc']],
            pageLength:25,
            language:{ url:'https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json', emptyTable:'Aucune créance en cours ✅' }
        });
    }
});

function ouvrirEncaissement(id, reste, numero, client) {
    document.getElementById('encId').value      = id;
    document.getElementById('encMt').value      = Math.round(reste);
    document.getElementById('encMt').max        = Math.round(reste);
    document.getElementById('encNum').textContent    = numero;
    document.getElementById('encClient').textContent = client;
    document.getElementById('encReste').textContent  = fmtFCFA(reste);
    new bootstrap.Modal(document.getElementById('modalEnc')).show();
}
</script>

<?php pageClose(); ?>
