<?php
require_once '_init.php';

// ── AJAX get employé ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM employes WHERE id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Employé introuvable.', 404);
    jsonOk('OK', ['employe' => $row]);
}

// ── AJAX fiche complète (contrats, présences, congés) ─────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'fiche') {
    $id = (int)($_GET['id'] ?? 0);
    $emp = $pdo->prepare("SELECT * FROM employes WHERE id=?");
    $emp->execute([$id]);
    $employe = $emp->fetch();
    if (!$employe) jsonErr('Employé introuvable.', 404);

    $contrats = $pdo->prepare("SELECT * FROM contrats WHERE employe_id=? ORDER BY date_debut DESC");
    $contrats->execute([$id]);
    $employe['contrats'] = $contrats->fetchAll();

    $presences = $pdo->prepare("SELECT * FROM presences WHERE employe_id=? ORDER BY jour DESC LIMIT 10");
    $presences->execute([$id]);
    $employe['presences'] = $presences->fetchAll();

    $conges = $pdo->prepare("SELECT * FROM conges WHERE employe_id=? ORDER BY date_debut DESC LIMIT 10");
    $conges->execute([$id]);
    $employe['conges'] = $conges->fetchAll();

    $sanctions = $pdo->prepare("SELECT * FROM sanctions WHERE employe_id=? ORDER BY date_sanction DESC");
    $sanctions->execute([$id]);
    $employe['sanctions'] = $sanctions->fetchAll();

    jsonOk('OK', ['employe' => $employe]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Ajouter / Modifier
    if (in_array($action, ['ajouter', 'modifier'])) {
        $nom            = trim($_POST['nom']            ?? '');
        $prenom         = trim($_POST['prenom']         ?? '');
        $sexe           = $_POST['sexe']                ?? 'M';
        $date_naissance = $_POST['date_naissance']      ?? null;
        $telephone      = trim($_POST['telephone']      ?? '');
        $email          = trim($_POST['email']          ?? '');
        $adresse        = trim($_POST['adresse']        ?? '');
        $poste          = trim($_POST['poste']          ?? '');
        $departement    = trim($_POST['departement']    ?? '');
        $salaire_base   = (float)str_replace(',','.',$_POST['salaire_base'] ?? 0);
        $type_contrat   = $_POST['type_contrat']        ?? 'CDI';
        $date_embauche  = $_POST['date_embauche']       ?? date('Y-m-d');

        if (empty($nom) || empty($prenom)) {
            flashErr('Nom et prénom sont obligatoires.');
            header('Location: employes.php'); exit;
        }

        // Photo
        $photo = null;
        if (!empty($_FILES['photo']['name'])) {
            $ext = strtolower(pathinfo($_FILES['photo']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['jpg','jpeg','png','webp'])) {
                $dest_dir = BASE_PATH . '/uploads/photos-user/';
                if (!is_dir($dest_dir)) mkdir($dest_dir, 0755, true);
                $photo = 'emp_' . uniqid() . '.' . $ext;
                move_uploaded_file($_FILES['photo']['tmp_name'], $dest_dir . $photo);
            }
        }

        if ($action === 'ajouter') {
            $matricule = genererMatricule($pdo);
            $sql = "INSERT INTO employes (matricule,nom,prenom,sexe,date_naissance,telephone,email,adresse,poste,departement,salaire_base,type_contrat,date_embauche,statut,photo) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'actif',?)";
            $pdo->prepare($sql)->execute([
                $matricule,$nom,$prenom,$sexe,$date_naissance ?: null,
                $telephone,$email,$adresse,$poste,$departement,
                $salaire_base,$type_contrat,$date_embauche,$photo ?: 'default.png'
            ]);
            $new_id = (int)$pdo->lastInsertId();

            // Créer automatiquement le premier contrat
            $pdo->prepare("INSERT INTO contrats (employe_id,type,date_debut,salaire,statut) VALUES (?,?,?,?,'actif')")
                ->execute([$new_id, $type_contrat, $date_embauche, $salaire_base]);

            flashOk("Employé « $nom $prenom » ajouté — Matricule : $matricule");
        } else {
            $sql_set = "nom=?,prenom=?,sexe=?,date_naissance=?,telephone=?,email=?,adresse=?,poste=?,departement=?,salaire_base=?,type_contrat=?";
            $params  = [$nom,$prenom,$sexe,$date_naissance ?: null,$telephone,$email,$adresse,$poste,$departement,$salaire_base,$type_contrat];
            if ($photo) { $sql_set .= ",photo=?"; $params[] = $photo; }
            $params[] = $id;
            $pdo->prepare("UPDATE employes SET $sql_set WHERE id=?")->execute($params);
            flashOk("Employé mis à jour.");
        }
        header('Location: employes.php'); exit;
    }

    // Changer statut
    if ($action === 'statut') {
        $nouveau = $_POST['statut'] ?? '';
        if (!in_array($nouveau, ['actif','suspendu','licencié'])) { flashErr('Statut invalide.'); header('Location: employes.php'); exit; }
        $pdo->prepare("UPDATE employes SET statut=? WHERE id=?")->execute([$nouveau, $id]);
        flashOk("Statut mis à jour : $nouveau.");
        header('Location: employes.php'); exit;
    }

    // Supprimer
    if ($action === 'supprimer') {
        $nb_c = (int)$pdo->query("SELECT COUNT(*) FROM contrats WHERE employe_id=$id")->fetchColumn();
        $nb_s = (int)$pdo->query("SELECT COUNT(*) FROM salaires WHERE employe_id=$id")->fetchColumn();
        if ($nb_c > 0 || $nb_s > 0) {
            $pdo->prepare("UPDATE employes SET statut='licencié' WHERE id=?")->execute([$id]);
            flashOk('Employé marqué comme licencié (historique conservé).');
        } else {
            $pdo->prepare("DELETE FROM employes WHERE id=?")->execute([$id]);
            flashOk('Employé supprimé.');
        }
        header('Location: employes.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre_statut = $_GET['statut']      ?? '';
$filtre_dept   = $_GET['departement'] ?? '';
$recherche     = trim($_GET['q']      ?? '');
$vue           = $_GET['vue']         ?? 'cartes'; // cartes | tableau

$sql = "SELECT * FROM employes WHERE 1=1";
$params = [];
if ($filtre_statut) { $sql .= " AND statut=?"; $params[] = $filtre_statut; }
if ($filtre_dept)   { $sql .= " AND departement=?"; $params[] = $filtre_dept; }
if ($recherche)     { $sql .= " AND (nom LIKE ? OR prenom LIKE ? OR matricule LIKE ?)"; $like="%$recherche%"; $params=array_merge($params,[$like,$like,$like]); }
$sql .= " ORDER BY nom, prenom";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$employes = $stmt->fetchAll();

// Stats
$nb_actifs    = (int)$pdo->query("SELECT COUNT(*) FROM employes WHERE statut='actif'")->fetchColumn();
$nb_suspendus = (int)$pdo->query("SELECT COUNT(*) FROM employes WHERE statut='suspendu'")->fetchColumn();
$nb_licencies = (int)$pdo->query("SELECT COUNT(*) FROM employes WHERE statut='licencié'")->fetchColumn();

// Départements pour filtre
$departements = $pdo->query("SELECT DISTINCT departement FROM employes WHERE departement!='' ORDER BY departement")->fetchAll(PDO::FETCH_COLUMN);

pageOpen('Employés', 'Gestion du personnel', 'employes');
?>

<div class="page-hd">
  <div>
    <div class="page-title">👤 Employés</div>
    <div class="page-sub">
      <?= count($employes) ?> résultat(s) &nbsp;·&nbsp;
      <?= $nb_actifs ?> actif(s) &nbsp;·&nbsp;
      <?= $nb_suspendus ?> suspendu(s) &nbsp;·&nbsp;
      <?= $nb_licencies ?> licencié(s)
    </div>
  </div>
  <div class="d-flex gap-2">
    <div class="btn-group">
      <a href="?vue=cartes<?= $filtre_statut?'&statut='.$filtre_statut:'' ?>"
         class="btn btn-sm <?= $vue==='cartes'?'btn-rh':'btn-outline-secondary' ?>" style="<?= $vue==='cartes'?'background:var(--rh);color:#fff;border:none':'' ?>">
        <i class="bi bi-grid-3x3-gap"></i>
      </a>
      <a href="?vue=tableau<?= $filtre_statut?'&statut='.$filtre_statut:'' ?>"
         class="btn btn-sm <?= $vue==='tableau'?'btn-rh':'btn-outline-secondary' ?>" style="<?= $vue==='tableau'?'background:var(--rh);color:#fff;border:none':'' ?>">
        <i class="bi bi-list-ul"></i>
      </a>
    </div>
    <button class="btn-rh" onclick="ouvrirModal()">
      <i class="bi bi-person-plus"></i> Nouvel employé
    </button>
  </div>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <input type="hidden" name="vue" value="<?= e($vue) ?>">
      <div class="col-md-4">
        <label class="fl-label">Rechercher</label>
        <input type="text" name="q" class="form-control" placeholder="Nom, prénom, matricule…" value="<?= e($recherche) ?>">
      </div>
      <div class="col-md-3">
        <label class="fl-label">Statut</label>
        <select name="statut" class="form-select" onchange="this.form.submit()">
          <option value="">Tous</option>
          <option value="actif"    <?= $filtre_statut==='actif'   ?'selected':'' ?>>Actif</option>
          <option value="suspendu" <?= $filtre_statut==='suspendu'?'selected':'' ?>>Suspendu</option>
          <option value="licencié" <?= $filtre_statut==='licencié'?'selected':'' ?>>Licencié</option>
        </select>
      </div>
      <div class="col-md-3">
        <label class="fl-label">Département</label>
        <select name="departement" class="form-select" onchange="this.form.submit()">
          <option value="">Tous</option>
          <?php foreach ($departements as $d): ?>
          <option value="<?= e($d) ?>" <?= $filtre_dept===$d?'selected':'' ?>><?= e($d) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <button type="submit" class="btn-rh w-100" style="justify-content:center"><i class="bi bi-search"></i> Filtrer</button>
      </div>
    </form>
  </div>
</div>

<?php if ($vue === 'cartes'): ?>
<!-- ══ VUE CARTES ══ -->
<div class="row g-3">
<?php if (empty($employes)): ?>
  <div class="col-12">
    <div style="text-align:center;padding:3rem;background:#fff;border-radius:12px;border:1px solid var(--border)">
      <div style="font-size:2.5rem;margin-bottom:.8rem">👤</div>
      <div style="font-weight:600">Aucun employé trouvé</div>
    </div>
  </div>
<?php else: foreach ($employes as $emp):
    $initiales = mb_strtoupper(mb_substr($emp['prenom'],0,1).mb_substr($emp['nom'],0,1));
    $photo_url = ($emp['photo'] && $emp['photo']!=='default.png') ? BASE_URL.'/uploads/photos-user/'.$emp['photo'] : null;
?>
  <div class="col-md-6 col-xl-4">
    <div class="emp-card">
      <div style="display:flex;gap:12px;align-items:center">
        <?php if ($photo_url): ?>
          <img src="<?= e($photo_url) ?>" class="emp-avatar" alt="">
        <?php else: ?>
          <div class="emp-avatar-placeholder"><?= e($initiales) ?></div>
        <?php endif; ?>
        <div style="flex:1;min-width:0">
          <div style="font-weight:600;font-size:.95rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
            <?= e($emp['nom'].' '.$emp['prenom']) ?>
          </div>
          <div style="font-size:.78rem;color:var(--muted)"><?= e($emp['poste'] ?: 'Poste non défini') ?></div>
          <code style="font-size:.7rem;color:var(--rh)"><?= e($emp['matricule']) ?></code>
        </div>
        <?= badgeEmploye($emp['statut']) ?>
      </div>

      <div style="display:flex;gap:.5rem;margin-top:.4rem">
        <div style="flex:1;background:#F5F0EB;border-radius:8px;padding:.45rem;text-align:center">
          <div style="font-size:.85rem;font-weight:700"><?= e($emp['departement'] ?: '—') ?></div>
          <div style="font-size:.65rem;color:var(--muted);text-transform:uppercase">Département</div>
        </div>
        <div style="flex:1;background:#F5F0EB;border-radius:8px;padding:.45rem;text-align:center">
          <div style="font-size:.85rem;font-weight:700"><?= fmtMontant($emp['salaire_base'],false) ?></div>
          <div style="font-size:.65rem;color:var(--muted);text-transform:uppercase">Salaire base</div>
        </div>
      </div>

      <div style="font-size:.76rem;color:var(--muted);display:flex;justify-content:space-between">
        <span><i class="bi bi-calendar3 me-1"></i><?= calculAnciennete($emp['date_embauche']) ?></span>
        <span><?= e($emp['type_contrat']) ?></span>
      </div>

      <div style="display:flex;gap:.4rem;flex-wrap:wrap;margin-top:.3rem">
        <button class="btn-rh" style="font-size:.74rem;padding:.28rem .65rem" onclick="voirFiche(<?= $emp['id'] ?>)">
          <i class="bi bi-eye"></i> Fiche
        </button>
        <button class="btn-out" style="font-size:.74rem;padding:.28rem .65rem" onclick="chargerEmploye(<?= $emp['id'] ?>)">
          <i class="bi bi-pencil"></i> Modifier
        </button>
        <a href="contrats.php?employe_id=<?= $emp['id'] ?>" class="btn-out" style="font-size:.74rem;padding:.28rem .6rem">
          <i class="bi bi-file-earmark-check"></i>
        </a>
      </div>
    </div>
  </div>
<?php endforeach; endif; ?>
</div>

<?php else: ?>
<!-- ══ VUE TABLEAU ══ -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblEmp" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Matricule</th><th>Nom complet</th><th>Poste</th>
            <th>Département</th><th>Salaire base</th>
            <th>Embauche</th><th>Statut</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($employes as $emp): ?>
          <tr>
            <td><code style="font-size:.74rem"><?= e($emp['matricule']) ?></code></td>
            <td><strong style="font-size:.84rem"><?= e($emp['nom'].' '.$emp['prenom']) ?></strong></td>
            <td style="font-size:.82rem"><?= e($emp['poste'] ?: '—') ?></td>
            <td><span class="brh" style="font-size:.72rem"><?= e($emp['departement'] ?: '—') ?></span></td>
            <td><?= fmtMontant($emp['salaire_base']) ?></td>
            <td style="font-size:.78rem"><?= fdate($emp['date_embauche']) ?></td>
            <td><?= badgeEmploye($emp['statut']) ?></td>
            <td>
              <div style="display:flex;gap:3px">
                <button class="btn btn-sm btn-outline-info py-0" onclick="voirFiche(<?= $emp['id'] ?>)" title="Fiche">
                  <i class="bi bi-eye"></i>
                </button>
                <button class="btn btn-sm btn-outline-primary py-0" onclick="chargerEmploye(<?= $emp['id'] ?>)" title="Modifier">
                  <i class="bi bi-pencil"></i>
                </button>
                <a href="contrats.php?employe_id=<?= $emp['id'] ?>" class="btn btn-sm btn-outline-secondary py-0" title="Contrats">
                  <i class="bi bi-file-earmark-check"></i>
                </a>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ══ MODAL EMPLOYÉ ══ -->
<div class="modal fade" id="modalEmp" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="POST" enctype="multipart/form-data">
        <input type="hidden" name="action" id="eAction" value="ajouter">
        <input type="hidden" name="id"     id="eId"     value="0">
        <div class="modal-header" style="background:var(--rh-light)">
          <h5 class="modal-title" id="modalEmpTitre">
            <i class="bi bi-person-plus me-2" style="color:var(--rh)"></i>Nouvel employé
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">

            <div class="col-md-3 text-center">
              <label class="fl-label">Photo</label>
              <input type="file" name="photo" class="form-control form-control-sm" accept="image/*">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Nom *</label>
              <input type="text" name="nom" id="eNom" class="form-control" required>
            </div>
            <div class="col-md-5">
              <label class="fl-label">Prénom *</label>
              <input type="text" name="prenom" id="ePrenom" class="form-control" required>
            </div>

            <div class="col-md-3">
              <label class="fl-label">Sexe</label>
              <select name="sexe" id="eSexe" class="form-select">
                <option value="M">Masculin</option>
                <option value="F">Féminin</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="fl-label">Date de naissance</label>
              <input type="date" name="date_naissance" id="eNaiss" class="form-control">
            </div>
            <div class="col-md-5">
              <label class="fl-label">Téléphone</label>
              <input type="text" name="telephone" id="eTel" class="form-control" placeholder="6XX XXX XXX">
            </div>

            <div class="col-md-6">
              <label class="fl-label">Email</label>
              <input type="email" name="email" id="eEmail" class="form-control">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Adresse</label>
              <input type="text" name="adresse" id="eAdresse" class="form-control">
            </div>

            <div class="col-md-6">
              <label class="fl-label">Poste *</label>
              <input type="text" name="poste" id="ePoste" class="form-control" placeholder="Ex: Opérateur production">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Département</label>
              <input type="text" name="departement" id="eDept" class="form-control" list="listDept" placeholder="Ex: Production, Commercial…">
              <datalist id="listDept">
                <?php foreach ($departements as $d): ?>
                <option value="<?= e($d) ?>">
                <?php endforeach; ?>
              </datalist>
            </div>

            <div class="col-md-4">
              <label class="fl-label">Type contrat</label>
              <select name="type_contrat" id="eTypeContrat" class="form-select">
                <option value="CDI">CDI</option>
                <option value="CDD">CDD</option>
                <option value="Stage">Stage</option>
                <option value="Prestataire">Prestataire</option>
              </select>
            </div>
            <div class="col-md-4">
              <label class="fl-label">Salaire de base (FCFA)</label>
              <input type="number" name="salaire_base" id="eSalaire" class="form-control" min="0" step="1">
            </div>
            <div class="col-md-4">
              <label class="fl-label">Date d'embauche</label>
              <input type="date" name="date_embauche" id="eEmbauche" class="form-control" value="<?= date('Y-m-d') ?>">
            </div>

          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-rh"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL FICHE EMPLOYÉ ══ -->
<div class="modal fade" id="modalFiche" tabindex="-1">
  <div class="modal-dialog modal-xl">
    <div class="modal-content">
      <div class="modal-header" style="background:var(--rh-light)">
        <h5 class="modal-title" id="ficheTitre">Fiche employé</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body p-0" id="ficheBody">
        <div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>
      </div>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    if ($('#tblEmp').length) {
        $('#tblEmp').DataTable({ order:[[1,'asc']] });
    }
});

function ouvrirModal() {
    document.getElementById('eAction').value = 'ajouter';
    document.getElementById('eId').value      = '0';
    document.getElementById('modalEmpTitre').innerHTML = '<i class="bi bi-person-plus me-2" style="color:var(--rh)"></i>Nouvel employé';
    document.querySelector('#modalEmp form').reset();
    new bootstrap.Modal(document.getElementById('modalEmp')).show();
}

function chargerEmploye(id) {
    fetch('employes.php?ajax=get&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success) { toastErr(d.message); return; }
        const e = d.employe;
        document.getElementById('eAction').value     = 'modifier';
        document.getElementById('eId').value          = e.id;
        document.getElementById('eNom').value         = e.nom;
        document.getElementById('ePrenom').value      = e.prenom;
        document.getElementById('eSexe').value        = e.sexe;
        document.getElementById('eNaiss').value       = e.date_naissance || '';
        document.getElementById('eTel').value         = e.telephone || '';
        document.getElementById('eEmail').value       = e.email || '';
        document.getElementById('eAdresse').value     = e.adresse || '';
        document.getElementById('ePoste').value       = e.poste || '';
        document.getElementById('eDept').value        = e.departement || '';
        document.getElementById('eTypeContrat').value = e.type_contrat;
        document.getElementById('eSalaire').value     = e.salaire_base;
        document.getElementById('eEmbauche').value    = e.date_embauche;
        document.getElementById('modalEmpTitre').innerHTML = '<i class="bi bi-pencil me-2" style="color:var(--rh)"></i>Modifier l\'employé';
        new bootstrap.Modal(document.getElementById('modalEmp')).show();
    });
}

function voirFiche(id) {
    document.getElementById('ficheBody').innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
    new bootstrap.Modal(document.getElementById('modalFiche')).show();

    fetch('employes.php?ajax=fiche&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success) { document.getElementById('ficheBody').innerHTML = '<p class="text-danger p-3">'+d.message+'</p>'; return; }
        const e = d.employe;
        document.getElementById('ficheTitre').textContent = '👤 ' + e.nom + ' ' + e.prenom + ' — ' + e.matricule;

        let html = `<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:1px;background:var(--border)">
            <div style="background:#fff;padding:.8rem;text-align:center">
                <div style="font-size:.7rem;color:var(--muted);text-transform:uppercase">Poste</div>
                <strong style="font-size:.85rem">${e.poste||'—'}</strong>
            </div>
            <div style="background:#fff;padding:.8rem;text-align:center">
                <div style="font-size:.7rem;color:var(--muted);text-transform:uppercase">Département</div>
                <strong style="font-size:.85rem">${e.departement||'—'}</strong>
            </div>
            <div style="background:#fff;padding:.8rem;text-align:center">
                <div style="font-size:.7rem;color:var(--muted);text-transform:uppercase">Salaire base</div>
                <strong style="font-size:.85rem">${fmtFCFA(e.salaire_base)}</strong>
            </div>
            <div style="background:#fff;padding:.8rem;text-align:center">
                <div style="font-size:.7rem;color:var(--muted);text-transform:uppercase">Type contrat</div>
                <strong style="font-size:.85rem">${e.type_contrat}</strong>
            </div>
        </div>`;

        // Contrats
        html += '<div style="padding:.8rem 1rem .4rem;font-weight:600;font-size:.82rem;color:var(--rh)"><i class="bi bi-file-earmark-check me-1"></i>Historique des contrats</div>';
        if (e.contrats.length === 0) {
            html += '<p class="text-muted px-3" style="font-size:.82rem">Aucun contrat enregistré.</p>';
        } else {
            html += '<table class="table table-sm mb-2"><thead class="table-light"><tr><th>Type</th><th>Début</th><th>Fin</th><th>Salaire</th><th>Statut</th></tr></thead><tbody>';
            e.contrats.forEach(c => {
                html += `<tr><td>${c.type}</td><td>${c.date_debut}</td><td>${c.date_fin||'—'}</td><td>${fmtFCFA(c.salaire)}</td><td>${c.statut}</td></tr>`;
            });
            html += '</tbody></table>';
        }

        // Sanctions
        if (e.sanctions.length > 0) {
            html += '<div style="padding:.8rem 1rem .4rem;font-weight:600;font-size:.82rem;color:#DC2626"><i class="bi bi-exclamation-circle me-1"></i>Sanctions</div>';
            html += '<table class="table table-sm mb-2"><thead class="table-light"><tr><th>Type</th><th>Date</th><th>Motif</th></tr></thead><tbody>';
            e.sanctions.forEach(s => {
                html += `<tr><td>${s.type}</td><td>${s.date_sanction}</td><td>${s.motif}</td></tr>`;
            });
            html += '</tbody></table>';
        }

        document.getElementById('ficheBody').innerHTML = html;
    });
}
</script>

<?php pageClose(); ?>
