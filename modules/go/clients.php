<?php
require_once '_init.php';

// ── AJAX get client ───────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM clients WHERE id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Client introuvable.', 404);
    jsonOk('OK', ['client' => $row]);
}

// ── AJAX historique client ────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'historique') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT v.numero, v.date_vente, v.montant_ttc,
               v.montant_paye, v.statut_paiement,
               COUNT(dv.id) AS nb_articles
        FROM ventes v
        LEFT JOIN details_vente dv ON dv.vente_id = v.id
        WHERE v.client_id = ?
        GROUP BY v.id
        ORDER BY v.date_vente DESC
        LIMIT 20
    ");
    $stmt->execute([$id]);
    $ventes = $stmt->fetchAll();

    $stats = $pdo->prepare("
        SELECT COUNT(*) AS nb_ventes,
               COALESCE(SUM(montant_ttc),0)    AS total_achats,
               COALESCE(SUM(montant_paye),0)   AS total_paye,
               COALESCE(MAX(date_vente),NULL)   AS derniere_vente
        FROM ventes WHERE client_id=? AND statut_paiement != 'annulé'
    ");
    $stats->execute([$id]);
    $stats = $stats->fetch();
    jsonOk('OK', ['ventes' => $ventes, 'stats' => $stats]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    if (in_array($action, ['ajouter', 'modifier'])) {
        $code      = trim($_POST['code']      ?? '');
        $nom       = trim($_POST['nom']       ?? '');
        $telephone = trim($_POST['telephone'] ?? '');
        $email     = trim($_POST['email']     ?? '');
        $adresse   = trim($_POST['adresse']   ?? '');
        $ville     = trim($_POST['ville']     ?? '');

        if (empty($nom)) { flashErr('Le nom du client est obligatoire.'); header('Location: clients.php'); exit; }

        if (empty($code)) {
            $count = (int)$pdo->query("SELECT COUNT(*) FROM clients")->fetchColumn() + 1;
            $code  = 'CLT-' . str_pad($count, 4, '0', STR_PAD_LEFT);
        }

        if ($action === 'ajouter') {
            // Vérif unicité code
            $ex = $pdo->prepare("SELECT COUNT(*) FROM clients WHERE code=?");
            $ex->execute([$code]);
            if ($ex->fetchColumn() > 0) {
                $code = 'CLT-' . str_pad(rand(1000,9999), 4, '0', STR_PAD_LEFT);
            }
            $pdo->prepare("INSERT INTO clients (code,nom,telephone,email,adresse,ville,actif) VALUES (?,?,?,?,?,?,1)")
                ->execute([$code,$nom,$telephone,$email,$adresse,$ville]);
            flashOk("Client « $nom » ajouté avec succès.");
        } else {
            $pdo->prepare("UPDATE clients SET nom=?,telephone=?,email=?,adresse=?,ville=? WHERE id=?")
                ->execute([$nom,$telephone,$email,$adresse,$ville,$id]);
            flashOk("Client mis à jour.");
        }
        header('Location: clients.php'); exit;
    }

    if ($action === 'toggle_actif') {
        $pdo->prepare("UPDATE clients SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut modifié.');
        header('Location: clients.php'); exit;
    }

    if ($action === 'supprimer') {
        $nb = (int)$pdo->query("SELECT COUNT(*) FROM ventes WHERE client_id=$id")->fetchColumn();
        if ($nb > 0) {
            flashErr("Impossible : ce client a $nb vente(s) enregistrée(s).");
        } else {
            $pdo->prepare("DELETE FROM clients WHERE id=?")->execute([$id]);
            flashOk('Client supprimé.');
        }
        header('Location: clients.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre = trim($_GET['q'] ?? '');
$ville  = trim($_GET['ville'] ?? '');

$sql = "
    SELECT c.*,
           COUNT(v.id)                          AS nb_ventes,
           COALESCE(SUM(v.montant_ttc),0)       AS total_achats,
           COALESCE(SUM(v.montant_ttc - v.montant_paye),0) AS solde_du,
           MAX(v.date_vente)                    AS derniere_vente
    FROM clients c
    LEFT JOIN ventes v ON v.client_id = c.id AND v.statut_paiement != 'annulé'
    WHERE 1=1
";
$params = [];
if ($filtre) { $sql .= " AND (c.nom LIKE ? OR c.code LIKE ? OR c.telephone LIKE ?)"; $like = "%$filtre%"; $params = array_merge($params,[$like,$like,$like]); }
if ($ville)  { $sql .= " AND c.ville = ?"; $params[] = $ville; }
$sql .= " GROUP BY c.id ORDER BY c.nom";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$clients = $stmt->fetchAll();

// Stats globales
$total_clients  = count($clients);
$total_ca       = array_sum(array_column($clients, 'total_achats'));
$total_impayes  = array_sum(array_column($clients, 'solde_du'));
$clients_actifs = count(array_filter($clients, fn($c) => $c['actif']));

// Villes pour filtre
$villes = $pdo->query("SELECT DISTINCT ville FROM clients WHERE ville!='' ORDER BY ville")->fetchAll(PDO::FETCH_COLUMN);

pageOpen('Clients', 'Gestion du portefeuille clients', 'clients');
?>

<div class="page-hd">
  <div>
    <div class="page-title">👥 Clients</div>
    <div class="page-sub">
      <?= $total_clients ?> client(s) &nbsp;·&nbsp;
      CA total : <strong><?= fmtMontant($total_ca) ?></strong> &nbsp;·&nbsp;
      Impayés : <strong style="color:<?=$total_impayes>0?'#EF4444':'#10B981'?>"><?= fmtMontant($total_impayes) ?></strong>
    </div>
  </div>
  <button class="btn-com" onclick="ouvrirModal()">
    <i class="bi bi-person-plus"></i> Nouveau client
  </button>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-5">
        <label class="fl-label">Rechercher</label>
        <div class="input-group">
          <span class="input-group-text" style="background:#F5F0EB;border-color:var(--border)">
            <i class="bi bi-search" style="font-size:13px;color:var(--muted)"></i>
          </span>
          <input type="text" name="q" class="form-control" placeholder="Nom, code, téléphone…"
                 value="<?= e($filtre) ?>">
        </div>
      </div>
      <div class="col-md-3">
        <label class="fl-label">Ville</label>
        <select name="ville" class="form-select" onchange="this.form.submit()">
          <option value="">Toutes les villes</option>
          <?php foreach ($villes as $v): ?>
          <option value="<?= e($v) ?>" <?= $ville===$v?'selected':'' ?>><?= e($v) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn-com w-100" style="justify-content:center">
          <i class="bi bi-search"></i> Filtrer
        </button>
      </div>
      <?php if ($filtre || $ville): ?>
      <div class="col-md-2">
        <a href="clients.php" class="btn-out w-100" style="justify-content:center">
          <i class="bi bi-x-circle"></i> Effacer
        </a>
      </div>
      <?php endif; ?>
    </form>
  </div>
</div>

<!-- KPIs rapides -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-people" style="color:var(--com)"></i>
      <div class="kpi-val"><?= $total_clients ?></div><div class="kpi-lbl">Total clients</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-person-check" style="color:#10B981"></i>
      <div class="kpi-val" style="color:#10B981"><?= $clients_actifs ?></div><div class="kpi-lbl">Actifs</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-cash-stack" style="color:var(--sp)"></i>
      <div class="kpi-val"><?= fmtMontant($total_ca) ?></div><div class="kpi-lbl">CA total</div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="kpi"><i class="bi bi-exclamation-circle" style="color:#EF4444"></i>
      <div class="kpi-val" style="color:<?=$total_impayes>0?'#EF4444':'#10B981'?>"><?= fmtMontant($total_impayes) ?></div>
      <div class="kpi-lbl">Solde impayé global</div></div>
  </div>
</div>

<!-- Tableau clients -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblClients" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Code</th><th>Client</th><th>Contact</th><th>Ville</th>
            <th>Nb ventes</th><th>CA total</th><th>Solde dû</th>
            <th>Dernière vente</th><th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($clients)): ?>
          <tr><td colspan="10" class="text-center text-muted py-4">Aucun client trouvé</td></tr>
        <?php else: foreach ($clients as $c): ?>
          <tr>
            <td><code style="font-size:.75rem"><?= e($c['code']) ?></code></td>
            <td>
              <div style="font-weight:500"><?= e($c['nom']) ?></div>
              <?php if ($c['email']): ?>
              <div style="font-size:.74rem;color:var(--muted)"><?= e($c['email']) ?></div>
              <?php endif; ?>
            </td>
            <td style="font-size:.82rem">
              <?php if ($c['telephone']): ?>
              <i class="bi bi-telephone me-1" style="color:var(--com)"></i><?= e($c['telephone']) ?>
              <?php else: ?><span style="color:var(--muted)">—</span><?php endif; ?>
            </td>
            <td style="font-size:.82rem"><?= e($c['ville'] ?: '—') ?></td>
            <td>
              <span class="bcm"><?= $c['nb_ventes'] ?> vente(s)</span>
            </td>
            <td><strong><?= fmtMontant($c['total_achats']) ?></strong></td>
            <td>
              <?php if ($c['solde_du'] > 0): ?>
                <span style="color:#EF4444;font-weight:600"><?= fmtMontant($c['solde_du']) ?></span>
              <?php else: ?>
                <span class="bk">Soldé</span>
              <?php endif; ?>
            </td>
            <td style="font-size:.78rem;color:var(--muted)">
              <?= $c['derniere_vente'] ? fdate($c['derniere_vente']) : '—' ?>
            </td>
            <td>
              <?= $c['actif'] ? '<span class="bk">Actif</span>' : '<span class="bd">Inactif</span>' ?>
            </td>
            <td>
              <div style="display:flex;gap:3px">
                <!-- Historique -->
                <button class="btn btn-sm btn-outline-info py-0" title="Historique"
                  onclick="voirHistorique(<?= $c['id'] ?>, '<?= e($c['nom']) ?>')">
                  <i class="bi bi-clock-history"></i>
                </button>
                <!-- Nouvelle vente -->
                <a href="ventes.php?client_id=<?= $c['id'] ?>"
                   class="btn btn-sm btn-outline-success py-0" title="Nouvelle vente">
                  <i class="bi bi-plus-circle"></i>
                </a>
                <!-- Modifier -->
                <button class="btn btn-sm btn-outline-primary py-0" title="Modifier"
                  onclick="chargerClient(<?= $c['id'] ?>)">
                  <i class="bi bi-pencil"></i>
                </button>
                <!-- Activer/Désactiver -->
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="toggle_actif">
                  <input type="hidden" name="id" value="<?= $c['id'] ?>">
                  <button class="btn btn-sm <?= $c['actif']?'btn-outline-warning':'btn-outline-secondary' ?> py-0"
                    title="<?= $c['actif']?'Désactiver':'Activer' ?>">
                    <i class="bi <?= $c['actif']?'bi-eye-slash':'bi-eye' ?>"></i>
                  </button>
                </form>
                <!-- Supprimer -->
                <?php if ($c['nb_ventes'] == 0): ?>
                <form method="POST" style="display:inline"
                  onsubmit="return confirm('Supprimer « <?= e($c['nom']) ?> » ?')">
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="id" value="<?= $c['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer">
                    <i class="bi bi-trash"></i>
                  </button>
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

<!-- ══ MODAL CLIENT ══ -->
<div class="modal fade" id="modalClient" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" id="cAction" value="ajouter">
        <input type="hidden" name="id"     id="cId"     value="0">
        <div class="modal-header" style="background:var(--com-light)">
          <h5 class="modal-title" id="modalClientTitre">
            <i class="bi bi-person-plus me-2" style="color:var(--com)"></i>Nouveau client
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-4">
              <label class="fl-label">Code client</label>
              <input type="text" name="code" id="cCode" class="form-control"
                     placeholder="Auto si vide (CLT-0001)">
            </div>
            <div class="col-md-8">
              <label class="fl-label">Nom / Raison sociale *</label>
              <input type="text" name="nom" id="cNom" class="form-control"
                     required placeholder="Ex: SARL DUPONT, M. Jean MBIDA…">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Téléphone</label>
              <div class="input-group">
                <span class="input-group-text" style="font-size:.82rem;background:#F5F0EB;border-color:var(--border)">+237</span>
                <input type="text" name="telephone" id="cTel" class="form-control"
                       placeholder="6XX XXX XXX">
              </div>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Email</label>
              <input type="email" name="email" id="cEmail" class="form-control"
                     placeholder="contact@email.com">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Ville</label>
              <input type="text" name="ville" id="cVille" class="form-control"
                     placeholder="Ex: Douala, Yaoundé, Bafoussam…"
                     list="listVilles">
              <datalist id="listVilles">
                <?php foreach ($villes as $v): ?>
                <option value="<?= e($v) ?>">
                <?php endforeach; ?>
              </datalist>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Adresse</label>
              <input type="text" name="adresse" id="cAdresse" class="form-control"
                     placeholder="Quartier, rue, BP…">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-com">
            <i class="bi bi-check-lg me-1"></i> Enregistrer
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL HISTORIQUE ══ -->
<div class="modal fade" id="modalHistorique" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--com-light)">
        <h5 class="modal-title" id="histTitre">Historique client</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0" id="histBody">
        <div class="text-center py-4">
          <div class="spinner-border spinner-border-sm text-secondary"></div>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
$(document).ready(function(){
  $('#tblClients').DataTable({ order:[[5,'desc']] });
});

function ouvrirModal() {
  document.getElementById('cAction').value = 'ajouter';
  document.getElementById('cId').value     = '0';
  document.getElementById('modalClientTitre').innerHTML =
    '<i class="bi bi-person-plus me-2" style="color:var(--com)"></i>Nouveau client';
  document.querySelector('#modalClient form').reset();
  new bootstrap.Modal(document.getElementById('modalClient')).show();
}

function chargerClient(id) {
  fetch('clients.php?ajax=get&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
  .then(r=>r.json()).then(d => {
    if (!d.success) { toastErr(d.message); return; }
    const c = d.client;
    document.getElementById('cAction').value  = 'modifier';
    document.getElementById('cId').value       = c.id;
    document.getElementById('cCode').value     = c.code;
    document.getElementById('cNom').value      = c.nom;
    document.getElementById('cTel').value      = c.telephone || '';
    document.getElementById('cEmail').value    = c.email     || '';
    document.getElementById('cVille').value    = c.ville     || '';
    document.getElementById('cAdresse').value  = c.adresse   || '';
    document.getElementById('modalClientTitre').innerHTML =
      '<i class="bi bi-pencil me-2" style="color:var(--com)"></i>Modifier le client';
    new bootstrap.Modal(document.getElementById('modalClient')).show();
  });
}

function voirHistorique(id, nom) {
  document.getElementById('histTitre').textContent = '📊 Historique — ' + nom;
  document.getElementById('histBody').innerHTML =
    '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
  new bootstrap.Modal(document.getElementById('modalHistorique')).show();

  fetch('clients.php?ajax=historique&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
  .then(r=>r.json()).then(d => {
    if (!d.success) {
      document.getElementById('histBody').innerHTML = '<p class="text-danger p-3">'+d.message+'</p>';
      return;
    }
    const s = d.stats;
    const solde = parseFloat(s.total_achats||0) - parseFloat(s.total_paye||0);

    let html = `<div style="display:flex;gap:1rem;flex-wrap:wrap;padding:.8rem 1rem;background:var(--com-light);border-bottom:1px solid var(--border);font-size:.82rem">
      <div><div style="color:var(--muted);font-size:.7rem">Achats</div><strong>${s.nb_ventes}</strong></div>
      <div><div style="color:var(--muted);font-size:.7rem">Total TTC</div><strong>${fmtFCFA(s.total_achats)}</strong></div>
      <div><div style="color:var(--muted);font-size:.7rem">Payé</div><strong style="color:#10B981">${fmtFCFA(s.total_paye)}</strong></div>
      <div><div style="color:var(--muted);font-size:.7rem">Solde dû</div><strong style="color:${solde>0?'#EF4444':'#10B981'}">${fmtFCFA(solde)}</strong></div>
      <div><div style="color:var(--muted);font-size:.7rem">Dernière vente</div><strong>${s.derniere_vente||'—'}</strong></div>
    </div>`;

    if (!d.ventes || d.ventes.length === 0) {
      html += '<p class="text-muted text-center p-3">Aucune vente enregistrée pour ce client.</p>';
    } else {
      html += '<div class="table-responsive"><table class="table table-sm mb-0">';
      html += '<thead class="table-light"><tr><th>N°</th><th>Date</th><th>Articles</th><th>Montant TTC</th><th>Payé</th><th>Statut</th></tr></thead><tbody>';
      const colors = {'payé':'#10B981','partiel':'#F59E0B','non payé':'#EF4444','annulé':'#9CA3AF'};
      const labels = {'payé':'✅ Payé','partiel':'🔶 Partiel','non payé':'❌ Impayé','annulé':'🚫 Annulé'};
      d.ventes.forEach(v => {
        const col = colors[v.statut_paiement] || '#9CA3AF';
        html += `<tr>
          <td><code style="font-size:.73rem">${v.numero}</code></td>
          <td style="font-size:.78rem">${v.date_vente}</td>
          <td style="font-size:.78rem">${v.nb_articles} art.</td>
          <td><strong>${fmtFCFA(v.montant_ttc)}</strong></td>
          <td style="font-size:.82rem;color:#10B981">${fmtFCFA(v.montant_paye)}</td>
          <td><span style="background:${col}20;color:${col};padding:1px 8px;border-radius:10px;font-size:.73rem;font-weight:500">${labels[v.statut_paiement]||v.statut_paiement}</span></td>
        </tr>`;
      });
      html += '</tbody></table></div>';
    }
    document.getElementById('histBody').innerHTML = html;
  });
}
</script>

<?php pageClose(); ?>
