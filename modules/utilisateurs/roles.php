<?php
require_once '_init.php';

// ── AJAX get matrice de droits d'un rôle ────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get_permissions') {
    $role_id = (int)($_GET['role_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT module, peut_voir, peut_ajouter, peut_modifier, peut_supprimer FROM permissions WHERE role_id=?");
    $stmt->execute([$role_id]);
    $rows = $stmt->fetchAll();
    $perms = [];
    foreach ($rows as $r) { $perms[$r['module']] = $r; }
    jsonOk('OK', ['permissions' => $perms]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // ── Créer / Modifier un rôle ────────────────────────────────
    if (in_array($action, ['ajouter', 'modifier'])) {
        $nom  = trim($_POST['nom'] ?? '');
        $desc = trim($_POST['description'] ?? '');

        if (empty($nom)) { flashErr('Le nom du rôle est obligatoire.'); header('Location: roles.php'); exit; }
        // Le nom de rôle sert d'identifiant technique (utilisé dans les $_SESSION['role'] et roles_ok)
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '_', $nom), '_'));

        if ($action === 'ajouter') {
            $exists = $pdo->prepare("SELECT COUNT(*) FROM roles WHERE nom=?");
            $exists->execute([$slug]);
            if ($exists->fetchColumn() > 0) { flashErr("Le rôle « $slug » existe déjà."); header('Location: roles.php'); exit; }

            $pdo->prepare("INSERT INTO roles (nom, description) VALUES (?,?)")->execute([$slug, $desc]);
            $new_id = (int)$pdo->lastInsertId();

            // Initialiser la matrice à zéro pour tous les modules
            $stmtP = $pdo->prepare("INSERT INTO permissions (role_id,module,peut_voir,peut_ajouter,peut_modifier,peut_supprimer) VALUES (?,?,0,0,0,0)");
            foreach (array_keys(modulesERP()) as $mod) { $stmtP->execute([$new_id, $mod]); }

            flashOk("Rôle « $slug » créé. Configurez ses droits dans la matrice.");
        } else {
            $pdo->prepare("UPDATE roles SET description=? WHERE id=?")->execute([$desc, $id]);
            flashOk('Rôle mis à jour.');
        }
        header('Location: roles.php'); exit;
    }

    // ── Enregistrer la matrice de droits ────────────────────────
    if ($action === 'enregistrer_permissions') {
        $role_id = (int)($_POST['role_id'] ?? 0);
        $perms   = $_POST['perm'] ?? []; // perm[module][voir|ajouter|modifier|supprimer] = 1

        if ($role_id === 0) { flashErr('Rôle invalide.'); header('Location: roles.php'); exit; }

        // Protection : ne pas permettre de retirer l'accès total du super_admin
        $roleNom = $pdo->prepare("SELECT nom FROM roles WHERE id=?");
        $roleNom->execute([$role_id]);
        if ($roleNom->fetchColumn() === 'super_admin') {
            flashErr('Les droits du Super Administrateur ne peuvent pas être modifiés (accès total permanent).');
            header('Location: roles.php'); exit;
        }

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                INSERT INTO permissions (role_id,module,peut_voir,peut_ajouter,peut_modifier,peut_supprimer)
                VALUES (?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE peut_voir=VALUES(peut_voir),peut_ajouter=VALUES(peut_ajouter),peut_modifier=VALUES(peut_modifier),peut_supprimer=VALUES(peut_supprimer)
            ");
            foreach (array_keys(modulesERP()) as $mod) {
                $p = $perms[$mod] ?? [];
                $stmt->execute([
                    $role_id, $mod,
                    !empty($p['voir'])      ? 1 : 0,
                    !empty($p['ajouter'])   ? 1 : 0,
                    !empty($p['modifier'])  ? 1 : 0,
                    !empty($p['supprimer']) ? 1 : 0,
                ]);
            }
            $pdo->commit();
            flashOk('Droits mis à jour avec succès.');
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: roles.php?role_id=' . $role_id); exit;
    }

    // ── Supprimer un rôle ────────────────────────────────────────
    if ($action === 'supprimer') {
        $roleNom = $pdo->prepare("SELECT nom FROM roles WHERE id=?");
        $roleNom->execute([$id]);
        $nom = $roleNom->fetchColumn();

        if (in_array($nom, ['super_admin','admin'])) {
            flashErr('Les rôles système (super_admin, admin) ne peuvent pas être supprimés.');
            header('Location: roles.php'); exit;
        }

        $nbUsers = (int)$pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id=?")->execute([$id])
            ? $pdo->query("SELECT COUNT(*) FROM users WHERE role_id=$id")->fetchColumn() : 0;
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id=?");
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) {
            flashErr('Impossible : des utilisateurs ont encore ce rôle.');
        } else {
            $pdo->prepare("DELETE FROM permissions WHERE role_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM roles WHERE id=?")->execute([$id]);
            flashOk('Rôle supprimé.');
        }
        header('Location: roles.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$roles = $pdo->query("
    SELECT r.*, COUNT(u.id) AS nb_users
    FROM roles r
    LEFT JOIN users u ON u.role_id = r.id
    GROUP BY r.id ORDER BY r.id
")->fetchAll();

$role_id_sel = (int)($_GET['role_id'] ?? ($roles[0]['id'] ?? 0));

pageOpen('Rôles & droits', 'Gestion des rôles et de la matrice de permissions', 'roles');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🛡️ Rôles & droits</div>
    <div class="page-sub"><?= count($roles) ?> rôle(s) définis</div>
  </div>
  <button class="btn-usr" data-bs-toggle="modal" data-bs-target="#modalRole">
    <i class="bi bi-plus-lg"></i> Nouveau rôle
  </button>
</div>

<div class="row g-3">

  <!-- ── Liste des rôles ── -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-list-ul me-2"></i>Rôles existants</span></div>
      <div class="card-bd p-0">
        <?php foreach ($roles as $r): ?>
        <a href="roles.php?role_id=<?= $r['id'] ?>"
           style="display:block;padding:.75rem 1rem;border-bottom:1px solid #F5F0EB;text-decoration:none;color:inherit;<?= $r['id']===$role_id_sel?'background:var(--usr-light)':'' ?>">
          <div style="display:flex;justify-content:space-between;align-items:center">
            <strong style="font-size:.86rem"><?= e($r['nom']) ?></strong>
            <span class="bfn"><?= $r['nb_users'] ?> util.</span>
          </div>
          <?php if ($r['description']): ?>
          <div style="font-size:.76rem;color:var(--muted);margin-top:2px"><?= e($r['description']) ?></div>
          <?php endif; ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- ── Matrice de droits du rôle sélectionné ── -->
  <div class="col-lg-8">
    <?php if ($role_id_sel):
        $roleActuel = current(array_filter($roles, fn($r) => $r['id'] === $role_id_sel));
        $estSuperAdmin = $roleActuel['nom'] === 'super_admin';

        $stmt = $pdo->prepare("SELECT module, peut_voir, peut_ajouter, peut_modifier, peut_supprimer FROM permissions WHERE role_id=?");
        $stmt->execute([$role_id_sel]);
        $permsExistantes = [];
        foreach ($stmt->fetchAll() as $p) { $permsExistantes[$p['module']] = $p; }
    ?>
    <div class="card-n">
      <div class="card-hd">
        <span><i class="bi bi-shield-lock me-2"></i>Droits — <?= e($roleActuel['nom']) ?></span>
        <?php if (!in_array($roleActuel['nom'], ['super_admin','admin'])): ?>
        <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer ce rôle ?')">
          <input type="hidden" name="action" value="supprimer">
          <input type="hidden" name="id" value="<?= $role_id_sel ?>">
          <button class="btn btn-sm btn-outline-danger py-0"><i class="bi bi-trash"></i></button>
        </form>
        <?php endif; ?>
      </div>
      <div class="card-bd">
        <?php if ($estSuperAdmin): ?>
        <div class="flash-ok"><i class="bi bi-shield-check"></i> Le Super Administrateur a un accès total et permanent à tous les modules — non modifiable.</div>
        <?php else: ?>
        <form method="POST">
          <input type="hidden" name="action" value="enregistrer_permissions">
          <input type="hidden" name="role_id" value="<?= $role_id_sel ?>">

          <div class="perm-grid" style="margin-bottom:.4rem;border-bottom:2px solid var(--border);padding-bottom:.5rem">
            <div style="font-weight:600;font-size:.8rem">Module</div>
            <div class="perm-hd">Voir</div>
            <div class="perm-hd">Ajouter</div>
            <div class="perm-hd">Modifier</div>
            <div class="perm-hd">Supprimer</div>
          </div>

          <?php foreach (modulesERP() as $key => $label):
              $p = $permsExistantes[$key] ?? ['peut_voir'=>0,'peut_ajouter'=>0,'peut_modifier'=>0,'peut_supprimer'=>0];
          ?>
          <div class="perm-grid" style="border-bottom:1px solid #F5F0EB">
            <div style="font-weight:500"><?= e($label) ?></div>
            <div style="text-align:center">
              <input type="checkbox" name="perm[<?= $key ?>][voir]" value="1" <?= $p['peut_voir']?'checked':'' ?>
                     onchange="syncDependants(this,'<?= $key ?>')" style="width:16px;height:16px">
            </div>
            <div style="text-align:center">
              <input type="checkbox" name="perm[<?= $key ?>][ajouter]" value="1" <?= $p['peut_ajouter']?'checked':'' ?> style="width:16px;height:16px">
            </div>
            <div style="text-align:center">
              <input type="checkbox" name="perm[<?= $key ?>][modifier]" value="1" <?= $p['peut_modifier']?'checked':'' ?> style="width:16px;height:16px">
            </div>
            <div style="text-align:center">
              <input type="checkbox" name="perm[<?= $key ?>][supprimer]" value="1" <?= $p['peut_supprimer']?'checked':'' ?> style="width:16px;height:16px">
            </div>
          </div>
          <?php endforeach; ?>

          <div class="mt-3 d-flex justify-content-end">
            <button type="submit" class="btn-usr"><i class="bi bi-check-lg me-1"></i> Enregistrer les droits</button>
          </div>
        </form>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

</div>

<!-- ══ MODAL RÔLE ══ -->
<div class="modal fade" id="modalRole" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="ajouter">
        <div class="modal-header" style="background:var(--usr-light)">
          <h5 class="modal-title"><i class="bi bi-plus-lg me-2" style="color:var(--usr)"></i>Nouveau rôle</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="mb-3">
            <label class="fl-label">Nom du rôle *</label>
            <input type="text" name="nom" class="form-control" required placeholder="Ex: Superviseur qualité">
            <div style="font-size:.74rem;color:var(--muted);margin-top:3px">Sera converti en identifiant technique (ex: superviseur_qualite)</div>
          </div>
          <div class="mb-3">
            <label class="fl-label">Description</label>
            <textarea name="description" class="form-control" rows="2" placeholder="À quoi sert ce rôle ?"></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-usr">Créer le rôle</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
// Cocher automatiquement "Voir" si Ajouter/Modifier/Supprimer est décoché n'a pas de sens sans Voir — UX seulement
function syncDependants(cbVoir, mod) {
    if (!cbVoir.checked) {
        document.querySelectorAll(`[name="perm[${mod}][ajouter]"], [name="perm[${mod}][modifier]"], [name="perm[${mod}][supprimer]"]`)
            .forEach(cb => cb.checked = false);
    }
}
</script>

<?php pageClose(); ?>