<?php
require_once '_init.php';

// ── AJAX get utilisateur ────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT id,nom,prenom,email,role_id,actif,tentatives,verrouille_jusqu,dernier_login,created_at FROM users WHERE id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Utilisateur introuvable.', 404);
    jsonOk('OK', ['utilisateur' => $row]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // ── Créer un utilisateur ────────────────────────────────────
    if ($action === 'ajouter') {
        $nom      = trim($_POST['nom']      ?? '');
        $prenom   = trim($_POST['prenom']   ?? '');
        $email    = trim($_POST['email']    ?? '');
        $password = $_POST['password']      ?? '';
        $role_id  = (int)($_POST['role_id'] ?? 0);

        if (empty($nom) || empty($email) || empty($password) || $role_id === 0) {
            flashErr('Nom, email, mot de passe et rôle sont obligatoires.');
            header('Location: utilisateurs.php'); exit;
        }
        if (strlen($password) < 6) {
            flashErr('Le mot de passe doit contenir au moins 6 caractères.');
            header('Location: utilisateurs.php'); exit;
        }
        $exists = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email=?");
        $exists->execute([$email]);
        if ($exists->fetchColumn() > 0) {
            flashErr("Cet email est déjà utilisé.");
            header('Location: utilisateurs.php'); exit;
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO users (nom,prenom,email,password,role_id,actif) VALUES (?,?,?,?,?,1)")
            ->execute([$nom, $prenom, $email, $hash, $role_id]);

        $pdo->prepare("INSERT INTO logs_actions (user_id,module,action,detail,ip) VALUES (?,?,?,?,?)")
            ->execute([$S_ID, 'utilisateurs', 'creation_compte', "Compte créé pour $prenom $nom ($email)", $_SERVER['REMOTE_ADDR'] ?? null]);

        flashOk("Utilisateur « $prenom $nom » créé avec succès.");
        header('Location: utilisateurs.php'); exit;
    }

    // ── Modifier un utilisateur (sans mot de passe) ─────────────
    if ($action === 'modifier') {
        $nom     = trim($_POST['nom']    ?? '');
        $prenom  = trim($_POST['prenom'] ?? '');
        $email   = trim($_POST['email']  ?? '');
        $role_id = (int)($_POST['role_id'] ?? 0);

        if (empty($nom) || empty($email) || $role_id === 0) {
            flashErr('Nom, email et rôle sont obligatoires.');
            header('Location: utilisateurs.php'); exit;
        }
        if ($id === $S_ID && $role_id !== (int)$pdo->query("SELECT role_id FROM users WHERE id=$id")->fetchColumn()) {
            flashErr('Vous ne pouvez pas modifier votre propre rôle.');
            header('Location: utilisateurs.php'); exit;
        }

        $exists = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email=? AND id!=?");
        $exists->execute([$email, $id]);
        if ($exists->fetchColumn() > 0) {
            flashErr("Cet email est déjà utilisé par un autre compte.");
            header('Location: utilisateurs.php'); exit;
        }

        $pdo->prepare("UPDATE users SET nom=?,prenom=?,email=?,role_id=? WHERE id=?")
            ->execute([$nom, $prenom, $email, $role_id, $id]);
        flashOk('Utilisateur mis à jour.');
        header('Location: utilisateurs.php'); exit;
    }

    // ── Réinitialiser le mot de passe ────────────────────────────
    if ($action === 'reset_password') {
        $password = $_POST['password'] ?? '';
        if (strlen($password) < 6) {
            flashErr('Le mot de passe doit contenir au moins 6 caractères.');
            header('Location: utilisateurs.php'); exit;
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password=?, tentatives=0, verrouille_jusqu=NULL WHERE id=?")->execute([$hash, $id]);

        $pdo->prepare("INSERT INTO logs_actions (user_id,module,action,detail,ip) VALUES (?,?,?,?,?)")
            ->execute([$S_ID, 'utilisateurs', 'reset_password', "Mot de passe réinitialisé pour l'utilisateur #$id", $_SERVER['REMOTE_ADDR'] ?? null]);

        flashOk('Mot de passe réinitialisé.');
        header('Location: utilisateurs.php'); exit;
    }

    // ── Activer/désactiver ───────────────────────────────────────
    if ($action === 'toggle_actif') {
        if ($id === $S_ID) { flashErr('Vous ne pouvez pas désactiver votre propre compte.'); header('Location: utilisateurs.php'); exit; }
        $pdo->prepare("UPDATE users SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut modifié.');
        header('Location: utilisateurs.php'); exit;
    }

    // ── Déverrouiller un compte ───────────────────────────────────
    if ($action === 'deverrouiller') {
        $pdo->prepare("UPDATE users SET tentatives=0, verrouille_jusqu=NULL WHERE id=?")->execute([$id]);
        flashOk('Compte déverrouillé.');
        header('Location: utilisateurs.php'); exit;
    }

    // ── Supprimer un utilisateur ──────────────────────────────────
    if ($action === 'supprimer') {
        if ($id === $S_ID) { flashErr('Vous ne pouvez pas supprimer votre propre compte.'); header('Location: utilisateurs.php'); exit; }

        // Vérifier s'il a des actions historiques (mouvements, ventes, etc.) — on ne bloque pas mais on prévient via soft delete si des logs existent
        $nbLogs = (int)$pdo->prepare("SELECT COUNT(*) FROM logs_actions WHERE user_id=?")->execute([$id])
            ? $pdo->query("SELECT COUNT(*) FROM logs_actions WHERE user_id=$id")->fetchColumn() : 0;

        if ($nbLogs > 0) {
            $pdo->prepare("UPDATE users SET actif=0 WHERE id=?")->execute([$id]);
            flashOk('Utilisateur désactivé (historique d\'actions conservé — suppression définitive impossible).');
        } else {
            $pdo->prepare("DELETE FROM users WHERE id=?")->execute([$id]);
            flashOk('Utilisateur supprimé.');
        }
        header('Location: utilisateurs.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$users = $pdo->query("
    SELECT u.*, r.nom AS role_nom
    FROM users u
    LEFT JOIN roles r ON u.role_id = r.id
    ORDER BY u.nom, u.prenom
")->fetchAll();

$roles = $pdo->query("SELECT id, nom FROM roles ORDER BY nom")->fetchAll();
$nb_actifs = count(array_filter($users, fn($u) => $u['actif']));

pageOpen('Utilisateurs', 'Gestion des comptes utilisateurs', 'utilisateurs');
?>

<div class="page-hd">
  <div>
    <div class="page-title">👥 Utilisateurs</div>
    <div class="page-sub">
      <?= count($users) ?> compte(s) &nbsp;·&nbsp;
      <strong style="color:var(--usr)"><?= $nb_actifs ?> actif(s)</strong>
    </div>
  </div>
  <button class="btn-usr" onclick="ouvrirModal()">
    <i class="bi bi-person-plus"></i> Nouvel utilisateur
  </button>
</div>

<!-- Tableau utilisateurs -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblUsers" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>Nom</th><th>Email</th><th>Rôle</th><th>Statut</th>
            <th>Dernière connexion</th><th>Sécurité</th><th style="width:190px">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u):
            $estVerrouille = !empty($u['verrouille_jusqu']) && strtotime($u['verrouille_jusqu']) > time();
        ?>
          <tr>
            <td style="font-weight:500"><?= e($u['nom'].' '.$u['prenom']) ?><?php if ($u['id']===$S_ID): ?> <span class="bi2" style="font-size:.68rem">Vous</span><?php endif; ?></td>
            <td style="font-size:.83rem"><?= e($u['email']) ?></td>
            <td><span class="bfn"><?= e($u['role_nom'] ?? '—') ?></span></td>
            <td><?= $u['actif'] ? '<span class="bk">Actif</span>' : '<span class="bd">Inactif</span>' ?></td>
            <td style="font-size:.78rem;color:var(--muted)"><?= fdatetime($u['dernier_login']) ?></td>
            <td>
              <?php if ($estVerrouille): ?>
                <span class="bd" title="Verrouillé jusqu'à <?= fdatetime($u['verrouille_jusqu']) ?>">🔒 Verrouillé</span>
              <?php elseif ($u['tentatives'] > 0): ?>
                <span class="bw"><?= $u['tentatives'] ?> tentative(s)</span>
              <?php else: ?>
                <span style="color:var(--muted);font-size:.78rem">—</span>
              <?php endif; ?>
            </td>
            <td>
              <div class="d-flex gap-1">
                <button class="btn btn-sm btn-outline-primary py-0" title="Modifier" onclick="chargerUser(<?= $u['id'] ?>)">
                  <i class="bi bi-pencil"></i>
                </button>
                <button class="btn btn-sm btn-outline-secondary py-0" title="Réinitialiser mot de passe" onclick="ouvrirReset(<?= $u['id'] ?>,'<?= e($u['prenom'].' '.$u['nom']) ?>')">
                  <i class="bi bi-key"></i>
                </button>
                <?php if ($estVerrouille): ?>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="deverrouiller">
                  <input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <button class="btn btn-sm btn-outline-warning py-0" title="Déverrouiller"><i class="bi bi-unlock"></i></button>
                </form>
                <?php endif; ?>
                <?php if ($u['id'] !== $S_ID): ?>
                <form method="POST" style="display:inline">
                  <input type="hidden" name="action" value="toggle_actif">
                  <input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <button class="btn btn-sm btn-outline-secondary py-0" title="<?= $u['actif']?'Désactiver':'Activer' ?>">
                    <i class="bi <?= $u['actif']?'bi-eye-slash':'bi-eye' ?>"></i>
                  </button>
                </form>
                <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer cet utilisateur ?')">
                  <input type="hidden" name="action" value="supprimer">
                  <input type="hidden" name="id" value="<?= $u['id'] ?>">
                  <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer"><i class="bi bi-trash"></i></button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL UTILISATEUR ══ -->
<div class="modal fade" id="modalUser" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" id="uAction" value="ajouter">
        <input type="hidden" name="id"     id="uId"     value="0">
        <div class="modal-header" style="background:var(--usr-light)">
          <h5 class="modal-title" id="modalUserTitre">
            <i class="bi bi-person-plus me-2" style="color:var(--usr)"></i>Nouvel utilisateur
          </h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3">
            <div class="col-md-6">
              <label class="fl-label">Nom *</label>
              <input type="text" name="nom" id="uNom" class="form-control" required>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Prénom</label>
              <input type="text" name="prenom" id="uPrenom" class="form-control">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Email *</label>
              <input type="email" name="email" id="uEmail" class="form-control" required>
            </div>
            <div class="col-md-6">
              <label class="fl-label">Rôle *</label>
              <select name="role_id" id="uRole" class="form-select" required>
                <?php foreach ($roles as $r): ?>
                <option value="<?= $r['id'] ?>"><?= e($r['nom']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-12" id="zonePassword">
              <label class="fl-label">Mot de passe * (min. 6 caractères)</label>
              <input type="password" name="password" id="uPassword" class="form-control" minlength="6">
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-usr"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL RESET PASSWORD ══ -->
<div class="modal fade" id="modalReset" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="reset_password">
        <input type="hidden" name="id" id="rId">
        <div class="modal-header" style="background:#FEF3C7">
          <h5 class="modal-title"><i class="bi bi-key me-2 text-warning"></i>Réinitialiser</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p style="font-size:.83rem">Nouveau mot de passe pour <strong id="rNom"></strong></p>
          <input type="password" name="password" class="form-control" required minlength="6" placeholder="Min. 6 caractères">
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-warning btn-sm"><i class="bi bi-check-lg me-1"></i> Réinitialiser</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function() {
    $('#tblUsers').DataTable({ order:[[0,'asc']] });
});

function ouvrirModal() {
    document.getElementById('uAction').value = 'ajouter';
    document.getElementById('uId').value      = '0';
    document.getElementById('zonePassword').style.display = 'block';
    document.getElementById('uPassword').required = true;
    document.getElementById('modalUserTitre').innerHTML = '<i class="bi bi-person-plus me-2" style="color:var(--usr)"></i>Nouvel utilisateur';
    document.querySelector('#modalUser form').reset();
    new bootstrap.Modal(document.getElementById('modalUser')).show();
}

function chargerUser(id) {
    fetch('utilisateurs.php?ajax=get&id='+id, { headers:{'X-Requested-With':'XMLHttpRequest'} })
    .then(r=>r.json()).then(d => {
        if (!d.success) { toastErr(d.message); return; }
        const u = d.utilisateur;
        document.getElementById('uAction').value  = 'modifier';
        document.getElementById('uId').value       = u.id;
        document.getElementById('uNom').value      = u.nom;
        document.getElementById('uPrenom').value   = u.prenom;
        document.getElementById('uEmail').value    = u.email;
        document.getElementById('uRole').value     = u.role_id;
        document.getElementById('zonePassword').style.display = 'none';
        document.getElementById('uPassword').required = false;
        document.getElementById('modalUserTitre').innerHTML = '<i class="bi bi-pencil me-2" style="color:var(--usr)"></i>Modifier l\'utilisateur';
        new bootstrap.Modal(document.getElementById('modalUser')).show();
    });
}

function ouvrirReset(id, nom) {
    document.getElementById('rId').value = id;
    document.getElementById('rNom').textContent = nom;
    new bootstrap.Modal(document.getElementById('modalReset')).show();
}
</script>

<?php pageClose(); ?>