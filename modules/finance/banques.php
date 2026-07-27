<?php
require_once '_init.php';

// ── AJAX get banque ───────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM banques WHERE id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Banque introuvable.', 404);
    jsonOk('OK', ['banque' => $row]);
}

// ── AJAX historique mouvements banque ────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'historique') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT t.*, CONCAT(u.nom,' ',u.prenom) AS operateur
        FROM transactions t
        LEFT JOIN users u ON t.user_id = u.id
        WHERE t.banque_id = ?
        ORDER BY t.date_trans DESC, t.id DESC
        LIMIT 30
    ");
    $stmt->execute([$id]);
    jsonOk('OK', ['transactions' => $stmt->fetchAll()]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer / Modifier
    if (in_array($action, ['ajouter', 'modifier'])) {
        $nom           = trim($_POST['nom']           ?? '');
        $numero_compte = trim($_POST['numero_compte'] ?? '');
        $iban          = trim($_POST['iban']          ?? '');
        $solde_initial = (float)str_replace(',','.', $_POST['solde_initial'] ?? 0);

        if (empty($nom)) { flashErr('Le nom de la banque est obligatoire.'); header('Location: banques.php'); exit; }

        if ($action === 'ajouter') {
            $pdo->prepare("INSERT INTO banques (nom,numero_compte,iban,solde_initial,solde_actuel,actif) VALUES (?,?,?,?,?,1)")
                ->execute([$nom,$numero_compte,$iban,$solde_initial,$solde_initial]);
            flashOk("Banque « $nom » ajoutée avec un solde initial de ".fmtMontant($solde_initial));
        } else {
            $pdo->prepare("UPDATE banques SET nom=?,numero_compte=?,iban=? WHERE id=?")
                ->execute([$nom,$numero_compte,$iban,$id]);
            flashOk('Banque mise à jour.');
        }
        header('Location: banques.php'); exit;
    }

    // Virement caisse → banque ou banque → caisse
    if ($action === 'virement') {
        $source_type = $_POST['source_type'] ?? ''; // caisse | banque
        $source_id   = (int)($_POST['source_id'] ?? 0);
        $dest_type   = $_POST['dest_type']   ?? '';
        $dest_id     = (int)($_POST['dest_id'] ?? 0);
        $montant     = (float)str_replace(',','.', $_POST['montant'] ?? 0);
        $motif       = trim($_POST['motif'] ?? 'Virement interne');

        if ($montant <= 0) { flashErr('Montant invalide.'); header('Location: banques.php'); exit; }

        try {
            $pdo->beginTransaction();

            // Débit source
            $caisse_col = $source_type === 'caisse' ? 'caisse_id' : 'banque_id';
            $pdo->prepare("INSERT INTO transactions (type,montant,categorie,description,$caisse_col,date_trans,user_id) VALUES ('depense',?,'Virement interne',?,?,CURDATE(),?)")
                ->execute([$montant,$motif,$source_id,$S_ID]);
            $table_src = $source_type === 'caisse' ? 'caisses' : 'banques';
            $pdo->prepare("UPDATE $table_src SET solde_actuel=solde_actuel-? WHERE id=?")->execute([$montant,$source_id]);

            // Crédit destination
            $caisse_col_dest = $dest_type === 'caisse' ? 'caisse_id' : 'banque_id';
            $pdo->prepare("INSERT INTO transactions (type,montant,categorie,description,$caisse_col_dest,date_trans,user_id) VALUES ('recette',?,'Virement interne',?,?,CURDATE(),?)")
                ->execute([$montant,$motif,$dest_id,$S_ID]);
            $table_dest = $dest_type === 'caisse' ? 'caisses' : 'banques';
            $pdo->prepare("UPDATE $table_dest SET solde_actuel=solde_actuel+? WHERE id=?")->execute([$montant,$dest_id]);

            $pdo->commit();
            flashOk("Virement de ".fmtMontant($montant)." effectué avec succès.");
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur virement : '.$e->getMessage());
        }
        header('Location: banques.php'); exit;
    }

    // Toggle actif
    if ($action === 'toggle_actif') {
        $pdo->prepare("UPDATE banques SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut modifié.');
        header('Location: banques.php'); exit;
    }

    // Supprimer
    if ($action === 'supprimer') {
        $nb = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE banque_id=$id")->fetchColumn();
        if ($nb > 0) { flashErr("Impossible : $nb transaction(s) liée(s)."); }
        else { $pdo->prepare("DELETE FROM banques WHERE id=?")->execute([$id]); flashOk('Banque supprimée.'); }
        header('Location: banques.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$banques = $pdo->query("
    SELECT b.*,
           (SELECT COUNT(*) FROM transactions WHERE banque_id=b.id) AS nb_trans,
           (SELECT COALESCE(SUM(montant),0) FROM transactions WHERE banque_id=b.id AND type='recette' AND DATE_FORMAT(date_trans,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')) AS rec_mois,
           (SELECT COALESCE(SUM(montant),0) FROM transactions WHERE banque_id=b.id AND type='depense' AND DATE_FORMAT(date_trans,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')) AS dep_mois
    FROM banques b ORDER BY b.nom
")->fetchAll();

$caisses = $pdo->query("SELECT id, nom, solde_actuel FROM caisses WHERE actif=1 ORDER BY nom")->fetchAll();
$total_solde = array_sum(array_column(array_filter($banques, fn($b)=>$b['actif']), 'solde_actuel'));

pageOpen('Banques', 'Gestion des comptes bancaires', 'banques');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🏦 Comptes bancaires</div>
    <div class="page-sub">
      <?= count($banques) ?> compte(s) &nbsp;·&nbsp;
      Solde total : <strong style="color:var(--fin)"><?= fmtMontant($total_solde) ?></strong>
    </div>
  </div>
  <div class="d-flex gap-2">
    <button class="btn-fin" onclick="ouvrirModal()">
      <i class="bi bi-plus-lg"></i> Nouveau compte
    </button>
    <button class="btn-out" data-bs-toggle="modal" data-bs-target="#modalVirement">
      <i class="bi bi-arrow-left-right"></i> Virement interne
    </button>
  </div>
</div>

<!-- Cartes banques -->
<div class="row g-3">
<?php if (empty($banques)): ?>
  <div class="col-12">
    <div style="text-align:center;padding:3rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
      <div style="font-size:2.5rem;margin-bottom:.8rem">🏦</div>
      <div style="font-weight:600">Aucun compte bancaire configuré</div>
      <button class="btn-fin mt-2" onclick="ouvrirModal()"><i class="bi bi-plus-lg"></i> Ajouter un compte</button>
    </div>
  </div>
<?php else: foreach ($banques as $b): ?>
  <div class="col-md-6 col-xl-4">
    <div class="compte-card" style="<?= !$b['actif']?'opacity:.6':'' ?>">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:.6rem">
        <div>
          <div style="font-weight:600;font-size:.95rem"><?= e($b['nom']) ?></div>
          <?php if ($b['numero_compte']): ?>
          <div style="font-size:.74rem;color:var(--muted)">N° <?= e($b['numero_compte']) ?></div>
          <?php endif; ?>
          <?php if ($b['iban']): ?>
          <div style="font-size:.7rem;color:var(--muted);font-family:monospace"><?= e($b['iban']) ?></div>
          <?php endif; ?>
        </div>
        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:3px">
          <?= $b['actif'] ? '<span class="bk">Active</span>' : '<span class="bd">Inactive</span>' ?>
          <i class="bi bi-bank" style="color:var(--fin);font-size:1.3rem"></i>
        </div>
      </div>

      <div class="compte-solde" style="margin-bottom:.6rem">
        <?= fmtMontant($b['solde_actuel'],false) ?> <small style="font-size:.9rem;color:var(--muted)">FCFA</small>
      </div>

      <div style="display:flex;gap:.5rem;margin-bottom:.8rem">
        <div style="flex:1;background:#D1FAE5;border-radius:8px;padding:.45rem;text-align:center">
          <div style="font-size:.82rem;font-weight:700;color:#065F46">+<?= fmtMontant($b['rec_mois'],false) ?></div>
          <div style="font-size:.64rem;color:#065F46;text-transform:uppercase">Crédits (mois)</div>
        </div>
        <div style="flex:1;background:#FEE2E2;border-radius:8px;padding:.45rem;text-align:center">
          <div style="font-size:.82rem;font-weight:700;color:#991B1B">-<?= fmtMontant($b['dep_mois'],false) ?></div>
          <div style="font-size:.64rem;color:#991B1B;text-transform:uppercase">Débits (mois)</div>
        </div>
      </div>

      <div style="display:flex;gap:.4rem;flex-wrap:wrap">
        <button class="btn-fin" style="font-size:.74rem;padding:.28rem .65rem"
          onclick="voirHistorique(<?= $b['id'] ?>,'<?= e($b['nom']) ?>')">
          <i class="bi bi-clock-history"></i> Relevé
        </button>
        <a href="rapprochement.php?banque_id=<?= $b['id'] ?>" class="btn-out" style="font-size:.74rem;padding:.28rem .65rem">
          <i class="bi bi-intersect"></i> Rapprocher
        </a>
        <button class="btn-out" style="font-size:.74rem;padding:.28rem .6rem"
          onclick="chargerBanque(<?= $b['id'] ?>)">
          <i class="bi bi-pencil"></i>
        </button>
        <form method="POST" style="display:inline">
          <input type="hidden" name="action" value="toggle_actif">
          <input type="hidden" name="id"     value="<?= $b['id'] ?>">
          <button class="btn-out" style="font-size:.74rem;padding:.28rem .6rem"
            title="<?= $b['actif']?'Désactiver':'Activer' ?>">
            <i class="bi <?= $b['actif']?'bi-eye-slash':'bi-eye' ?>"></i>
          </button>
        </form>
      </div>
    </div>
  </div>
<?php endforeach; endif; ?>
</div>

<!-- ══ MODAL BANQUE ══ -->
<div class="modal fade" id="modalBanque" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" id="bAction" value="ajouter">
        <input type="hidden" name="id"     id="bId"     value="0">
        <div class="modal-header" style="background:var(--fin-light)">
          <h5 class="modal-title" id="modalBanqueTitre">
            <i class="bi bi-bank me-2" style="color:var(--fin)"></i>Nouveau compte bancaire
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Nom de la banque *</label>
              <input type="text" name="nom" id="bNom" class="form-control" required
                     placeholder="Ex: Afriland First Bank, UBA, SGBC…">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Numéro de compte</label>
              <input type="text" name="numero_compte" id="bNumero" class="form-control"
                     placeholder="Ex: 00001-23456-789">
            </div>
            <div class="col-md-6">
              <label class="fl-label">IBAN (si applicable)</label>
              <input type="text" name="iban" id="bIBAN" class="form-control"
                     placeholder="CM21 XXXX XXXX XXXX">
            </div>
            <div class="col-12" id="zoneSoldeInit">
              <label class="fl-label">Solde initial (FCFA)</label>
              <input type="number" name="solde_initial" class="form-control" min="0" step="1" value="0">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-fin"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL VIREMENT ══ -->
<div class="modal fade" id="modalVirement" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="virement">
        <div class="modal-header" style="background:#EFF6FF">
          <h5 class="modal-title"><i class="bi bi-arrow-left-right me-2 text-primary"></i>Virement interne</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Compte source</label>
              <select name="source_id" class="form-select" required>
                <?php if (!empty($caisses)): ?>
                <optgroup label="Caisses">
                  <?php foreach ($caisses as $c): ?>
                  <option value="<?= $c['id'] ?>" data-type="caisse"><?= e($c['nom']) ?> (<?= fmtMontant($c['solde_actuel']) ?>)</option>
                  <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
                <?php if (!empty($banques)): ?>
                <optgroup label="Banques">
                  <?php foreach ($banques as $b): if(!$b['actif']) continue; ?>
                  <option value="<?= $b['id'] ?>" data-type="banque"><?= e($b['nom']) ?> (<?= fmtMontant($b['solde_actuel']) ?>)</option>
                  <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
              </select>
              <input type="hidden" name="source_type" id="srcType" value="caisse">
            </div>
            <div class="col-12" style="text-align:center;font-size:1.5rem;color:var(--fin)">↓</div>
            <div class="col-12">
              <label class="fl-label">Compte destination</label>
              <select name="dest_id" class="form-select" required>
                <?php if (!empty($caisses)): ?>
                <optgroup label="Caisses">
                  <?php foreach ($caisses as $c): ?>
                  <option value="<?= $c['id'] ?>" data-type="caisse"><?= e($c['nom']) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
                <?php if (!empty($banques)): ?>
                <optgroup label="Banques">
                  <?php foreach ($banques as $b): if(!$b['actif']) continue; ?>
                  <option value="<?= $b['id'] ?>" data-type="banque"><?= e($b['nom']) ?></option>
                  <?php endforeach; ?>
                </optgroup>
                <?php endif; ?>
              </select>
              <input type="hidden" name="dest_type" id="destType" value="caisse">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Montant *</label>
              <div class="input-group">
                <input type="number" name="montant" class="form-control" min="1" step="1" required>
                <span class="input-group-text" style="font-size:.82rem">FCFA</span>
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Motif</label>
              <input type="text" name="motif" class="form-control" placeholder="Objet du virement…">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check-lg me-1"></i> Effectuer le virement</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL HISTORIQUE ══ -->
<div class="modal fade" id="modalHist" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--fin-light)">
        <h5 class="modal-title" id="histTitre">Relevé de compte</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0" id="histBody">
        <div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>
      </div>
    </div>
  </div>
</div>

<script>
function ouvrirModal() {
    document.getElementById('bAction').value = 'ajouter';
    document.getElementById('bId').value      = '0';
    document.getElementById('zoneSoldeInit').style.display = 'block';
    document.getElementById('modalBanqueTitre').innerHTML = '<i class="bi bi-bank me-2" style="color:var(--fin)"></i>Nouveau compte bancaire';
    document.querySelector('#modalBanque form').reset();
    new bootstrap.Modal(document.getElementById('modalBanque')).show();
}

function chargerBanque(id) {
    fetch('banques.php?ajax=get&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success) { toastErr(d.message); return; }
        const b = d.banque;
        document.getElementById('bAction').value  = 'modifier';
        document.getElementById('bId').value       = b.id;
        document.getElementById('bNom').value      = b.nom;
        document.getElementById('bNumero').value   = b.numero_compte || '';
        document.getElementById('bIBAN').value     = b.iban          || '';
        document.getElementById('zoneSoldeInit').style.display = 'none';
        document.getElementById('modalBanqueTitre').innerHTML = '<i class="bi bi-pencil me-2" style="color:var(--fin)"></i>Modifier le compte';
        new bootstrap.Modal(document.getElementById('modalBanque')).show();
    });
}

function voirHistorique(id, nom) {
    document.getElementById('histTitre').textContent = '📋 Relevé — ' + nom;
    document.getElementById('histBody').innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
    new bootstrap.Modal(document.getElementById('modalHist')).show();

    fetch('banques.php?ajax=historique&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success || d.transactions.length === 0) {
            document.getElementById('histBody').innerHTML = '<p class="text-muted text-center p-4">Aucune transaction.</p>';
            return;
        }
        let html = '<table class="table table-sm mb-0"><thead class="table-light"><tr><th>Date</th><th>Type</th><th>Catégorie</th><th>Description</th><th>Montant</th></tr></thead><tbody>';
        d.transactions.forEach(t => {
            const col  = t.type==='recette' ? '#10B981' : '#EF4444';
            const sign = t.type==='recette' ? '+' : '-';
            html += `<tr>
                <td style="font-size:.8rem">${t.date_trans}</td>
                <td>${t.type==='recette'?'📈 Crédit':'📉 Débit'}</td>
                <td style="font-size:.8rem">${t.categorie||'—'}</td>
                <td style="font-size:.8rem">${t.description||'—'}</td>
                <td style="font-weight:600;color:${col}">${sign}${fmtFCFA(t.montant)}</td>
            </tr>`;
        });
        html += '</tbody></table>';
        document.getElementById('histBody').innerHTML = html;
    });
}

// Sync type source/dest pour le virement
document.querySelector('[name="source_id"]')?.addEventListener('change', function() {
    const opt = this.options[this.selectedIndex];
    document.getElementById('srcType').value = opt.dataset.type || 'caisse';
});
document.querySelector('[name="dest_id"]')?.addEventListener('change', function() {
    const opt = this.options[this.selectedIndex];
    document.getElementById('destType').value = opt.dataset.type || 'caisse';
});
</script>

<?php pageClose(); ?>
