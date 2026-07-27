<?php
require_once '_init.php';

// ── AJAX get caisse ───────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT c.*, CONCAT(u.nom,' ',u.prenom) AS responsable FROM caisses c LEFT JOIN users u ON c.responsable_id=u.id WHERE c.id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Caisse introuvable.', 404);
    jsonOk('OK', ['caisse' => $row]);
}

// ── AJAX historique mouvements caisse ─────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'historique') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT t.*, CONCAT(u.nom,' ',u.prenom) AS operateur
        FROM transactions t
        LEFT JOIN users u ON t.user_id = u.id
        WHERE t.caisse_id = ?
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
        $nom            = trim($_POST['nom'] ?? '');
        $solde_initial  = (float)str_replace(',','.', $_POST['solde_initial'] ?? 0);
        $responsable_id = (int)($_POST['responsable_id'] ?? 0) ?: null;

        if (empty($nom)) { flashErr('Le nom de la caisse est obligatoire.'); header('Location: caisses.php'); exit; }

        if ($action === 'ajouter') {
            $pdo->prepare("INSERT INTO caisses (nom,solde_initial,solde_actuel,responsable_id,actif) VALUES (?,?,?,?,1)")
                ->execute([$nom,$solde_initial,$solde_initial,$responsable_id]);
            flashOk("Caisse « $nom » créée avec un solde initial de ".fmtMontant($solde_initial));
        } else {
            $pdo->prepare("UPDATE caisses SET nom=?,responsable_id=? WHERE id=?")
                ->execute([$nom,$responsable_id,$id]);
            flashOk('Caisse mise à jour.');
        }
        header('Location: caisses.php'); exit;
    }

    // Ajustement manuel du solde
    if ($action === 'ajuster') {
        $nouveau_solde = (float)str_replace(',','.', $_POST['nouveau_solde'] ?? 0);
        $motif = trim($_POST['motif'] ?? 'Ajustement manuel');

        $stmt = $pdo->prepare("SELECT solde_actuel FROM caisses WHERE id=?");
        $stmt->execute([$id]);
        $ancien = (float)$stmt->fetchColumn();
        $diff   = $nouveau_solde - $ancien;

        if (abs($diff) > 0.01) {
            $type = $diff > 0 ? 'recette' : 'depense';
            $pdo->prepare("INSERT INTO transactions (type,montant,categorie,description,caisse_id,date_trans,user_id) VALUES (?,?,'Ajustement',?,?,CURDATE(),?)")
                ->execute([$type, abs($diff), $motif, $id, $S_ID]);
            $pdo->prepare("UPDATE caisses SET solde_actuel=? WHERE id=?")->execute([$nouveau_solde, $id]);
            flashOk("Solde ajusté de ".fmtMontant($ancien)." à ".fmtMontant($nouveau_solde));
        } else {
            flashOk('Aucun changement détecté.');
        }
        header('Location: caisses.php'); exit;
    }

    // Activer/désactiver
    if ($action === 'toggle_actif') {
        $pdo->prepare("UPDATE caisses SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut modifié.');
        header('Location: caisses.php'); exit;
    }

    // Supprimer
    if ($action === 'supprimer') {
        $nb = (int)$pdo->query("SELECT COUNT(*) FROM transactions WHERE caisse_id=$id")->fetchColumn();
        if ($nb > 0) {
            flashErr("Impossible : $nb transaction(s) liée(s) à cette caisse.");
        } else {
            $pdo->prepare("DELETE FROM caisses WHERE id=?")->execute([$id]);
            flashOk('Caisse supprimée.');
        }
        header('Location: caisses.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$caisses = $pdo->query("
    SELECT c.*, CONCAT(u.nom,' ',u.prenom) AS responsable,
           (SELECT COUNT(*) FROM transactions WHERE caisse_id=c.id) AS nb_trans,
           (SELECT COALESCE(SUM(montant),0) FROM transactions WHERE caisse_id=c.id AND type='recette' AND DATE_FORMAT(date_trans,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')) AS rec_mois,
           (SELECT COALESCE(SUM(montant),0) FROM transactions WHERE caisse_id=c.id AND type='depense' AND DATE_FORMAT(date_trans,'%Y-%m')=DATE_FORMAT(CURDATE(),'%Y-%m')) AS dep_mois
    FROM caisses c
    LEFT JOIN users u ON c.responsable_id = u.id
    ORDER BY c.nom
")->fetchAll();

$total_solde = array_sum(array_column(array_filter($caisses, fn($c)=>$c['actif']), 'solde_actuel'));
$users = $pdo->query("SELECT id, nom, prenom FROM users ORDER BY nom")->fetchAll();

pageOpen('Caisses', 'Gestion des caisses physiques', 'caisses');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🗄️ Caisses</div>
    <div class="page-sub">
      <?= count($caisses) ?> caisse(s) &nbsp;·&nbsp;
      Solde total : <strong style="color:var(--fin)"><?= fmtMontant($total_solde) ?></strong>
    </div>
  </div>
  <button class="btn-fin" onclick="ouvrirModal()">
    <i class="bi bi-plus-lg"></i> Nouvelle caisse
  </button>
</div>

<!-- Cartes caisses -->
<div class="row g-3">
<?php if (empty($caisses)): ?>
  <div class="col-12">
    <div style="text-align:center;padding:3rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
      <div style="font-size:2.5rem;margin-bottom:.8rem">🗄️</div>
      <div style="font-weight:600">Aucune caisse configurée</div>
      <button class="btn-fin mt-2" onclick="ouvrirModal()"><i class="bi bi-plus-lg"></i> Créer la première caisse</button>
    </div>
  </div>
<?php else: foreach ($caisses as $c): ?>
  <div class="col-md-6 col-xl-4">
    <div class="compte-card" style="<?= !$c['actif']?'opacity:.6':'' ?>">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:.6rem">
        <div>
          <div style="font-weight:600;font-size:.95rem"><?= e($c['nom']) ?></div>
          <div style="font-size:.74rem;color:var(--muted)">
            <?= $c['responsable'] ? '👤 '.e($c['responsable']) : 'Pas de responsable' ?>
          </div>
        </div>
        <?= $c['actif'] ? '<span class="bk">Active</span>' : '<span class="bd">Inactive</span>' ?>
      </div>

      <div class="compte-solde" style="margin-bottom:.6rem"><?= fmtMontant($c['solde_actuel'],false) ?> <small style="font-size:.9rem;color:var(--muted)">FCFA</small></div>

      <div style="display:flex;gap:.5rem;margin-bottom:.8rem">
        <div style="flex:1;background:#D1FAE5;border-radius:8px;padding:.45rem;text-align:center">
          <div style="font-size:.82rem;font-weight:700;color:#065F46">+<?= fmtMontant($c['rec_mois'],false) ?></div>
          <div style="font-size:.64rem;color:#065F46;text-transform:uppercase">Recettes (mois)</div>
        </div>
        <div style="flex:1;background:#FEE2E2;border-radius:8px;padding:.45rem;text-align:center">
          <div style="font-size:.82rem;font-weight:700;color:#991B1B">-<?= fmtMontant($c['dep_mois'],false) ?></div>
          <div style="font-size:.64rem;color:#991B1B;text-transform:uppercase">Dépenses (mois)</div>
        </div>
      </div>

      <div style="display:flex;gap:.4rem;flex-wrap:wrap">
        <button class="btn-fin" style="font-size:.74rem;padding:.28rem .65rem" onclick="voirHistorique(<?= $c['id'] ?>,'<?= e($c['nom']) ?>')">
          <i class="bi bi-clock-history"></i> Historique
        </button>
        <button class="btn-out" style="font-size:.74rem;padding:.28rem .65rem" onclick="ouvrirAjustement(<?= $c['id'] ?>,'<?= e($c['nom']) ?>',<?= $c['solde_actuel'] ?>)">
          <i class="bi bi-sliders"></i> Ajuster
        </button>
        <button class="btn-out" style="font-size:.74rem;padding:.28rem .6rem" onclick="chargerCaisse(<?= $c['id'] ?>)">
          <i class="bi bi-pencil"></i>
        </button>
        <form method="POST" style="display:inline">
          <input type="hidden" name="action" value="toggle_actif">
          <input type="hidden" name="id" value="<?= $c['id'] ?>">
          <button class="btn-out" style="font-size:.74rem;padding:.28rem .6rem" title="<?= $c['actif']?'Désactiver':'Activer' ?>">
            <i class="bi <?= $c['actif']?'bi-eye-slash':'bi-eye' ?>"></i>
          </button>
        </form>
      </div>
    </div>
  </div>
<?php endforeach; endif; ?>
</div>

<!-- ══ MODAL CAISSE ══ -->
<div class="modal fade" id="modalCaisse" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" id="cAction" value="ajouter">
        <input type="hidden" name="id"     id="cId"     value="0">
        <div class="modal-header" style="background:var(--fin-light)">
          <h5 class="modal-title" id="modalCaisseTitre"><i class="bi bi-plus-lg me-2" style="color:var(--fin)"></i>Nouvelle caisse</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="fl-label">Nom de la caisse *</label>
            <input type="text" name="nom" id="cNom" class="form-control" required placeholder="Ex: Caisse principale, Caisse production…">
          </div>
          <div class="mb-3" id="zoneSoldeInitial">
            <label class="fl-label">Solde initial (FCFA)</label>
            <input type="number" name="solde_initial" id="cSolde" class="form-control" min="0" step="1" value="0">
          </div>
          <div class="mb-3">
            <label class="fl-label">Responsable</label>
            <select name="responsable_id" id="cResp" class="form-select">
              <option value="0">-- Aucun --</option>
              <?php foreach ($users as $u): ?>
              <option value="<?= $u['id'] ?>"><?= e($u['nom'].' '.$u['prenom']) ?></option>
              <?php endforeach; ?>
            </select>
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

<!-- ══ MODAL AJUSTEMENT ══ -->
<div class="modal fade" id="modalAjust" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="ajuster">
        <input type="hidden" name="id" id="aId">
        <div class="modal-header" style="background:#FEF3C7">
          <h5 class="modal-title"><i class="bi bi-sliders me-2 text-warning"></i>Ajuster le solde</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p style="font-size:.83rem">Caisse : <strong id="aNom"></strong></p>
          <div class="mb-3">
            <label class="fl-label">Solde actuel système</label>
            <input type="text" id="aAncien" class="form-control" disabled>
          </div>
          <div class="mb-3">
            <label class="fl-label">Solde réel constaté *</label>
            <input type="number" name="nouveau_solde" id="aNouveau" class="form-control" min="0" step="1" required>
          </div>
          <div>
            <label class="fl-label">Motif de l'ajustement</label>
            <input type="text" name="motif" class="form-control" placeholder="Ex: Comptage physique, erreur de saisie…">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-warning btn-sm"><i class="bi bi-check-lg me-1"></i> Ajuster</button>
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
        <h5 class="modal-title" id="histTitre">Historique</h5>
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
    document.getElementById('cAction').value = 'ajouter';
    document.getElementById('cId').value      = '0';
    document.getElementById('zoneSoldeInitial').style.display = 'block';
    document.getElementById('modalCaisseTitre').innerHTML = '<i class="bi bi-plus-lg me-2" style="color:var(--fin)"></i>Nouvelle caisse';
    document.querySelector('#modalCaisse form').reset();
    new bootstrap.Modal(document.getElementById('modalCaisse')).show();
}

function chargerCaisse(id) {
    fetch('caisses.php?ajax=get&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success) { toastErr(d.message); return; }
        const c = d.caisse;
        document.getElementById('cAction').value = 'modifier';
        document.getElementById('cId').value      = c.id;
        document.getElementById('cNom').value     = c.nom;
        document.getElementById('cResp').value    = c.responsable_id || '0';
        document.getElementById('zoneSoldeInitial').style.display = 'none';
        document.getElementById('modalCaisseTitre').innerHTML = '<i class="bi bi-pencil me-2" style="color:var(--fin)"></i>Modifier la caisse';
        new bootstrap.Modal(document.getElementById('modalCaisse')).show();
    });
}

function ouvrirAjustement(id, nom, solde) {
    document.getElementById('aId').value      = id;
    document.getElementById('aNom').textContent = nom;
    document.getElementById('aAncien').value  = fmtFCFA(solde);
    document.getElementById('aNouveau').value = Math.round(solde);
    new bootstrap.Modal(document.getElementById('modalAjust')).show();
}

function voirHistorique(id, nom) {
    document.getElementById('histTitre').textContent = '📋 ' + nom;
    document.getElementById('histBody').innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
    new bootstrap.Modal(document.getElementById('modalHist')).show();

    fetch('caisses.php?ajax=historique&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success || d.transactions.length === 0) {
            document.getElementById('histBody').innerHTML = '<p class="text-muted text-center p-4">Aucune transaction.</p>';
            return;
        }
        let html = '<table class="table table-sm mb-0"><thead class="table-light"><tr><th>Date</th><th>Type</th><th>Catégorie</th><th>Description</th><th>Montant</th></tr></thead><tbody>';
        d.transactions.forEach(t => {
            const col = t.type === 'recette' ? '#10B981' : '#EF4444';
            const sign = t.type === 'recette' ? '+' : '-';
            html += `<tr>
                <td style="font-size:.8rem">${t.date_trans}</td>
                <td>${t.type === 'recette' ? '📈 Recette' : '📉 Dépense'}</td>
                <td style="font-size:.8rem">${t.categorie||'—'}</td>
                <td style="font-size:.8rem">${t.description||'—'}</td>
                <td style="font-weight:600;color:${col}">${sign}${fmtFCFA(t.montant)}</td>
            </tr>`;
        });
        html += '</tbody></table>';
        document.getElementById('histBody').innerHTML = html;
    });
}
</script>

<?php pageClose(); ?>
