<?php
// ============================================================
//  LOGIN AUTONOME — Aucune dépendance externe
//  Fichier : modules/auth/login.php
// ============================================================

session_name('NZIP_SESS');
session_start();

// ── Config BDD inline ────────────────────────────────────────
$DB_HOST = 'localhost';
$DB_NAME = 'nzip_industry';
$DB_USER = 'root';
$DB_PASS = '';
$BASE    = 'http://nzip:8080';

// ── Si déjà connecté → dashboard ────────────────────────────
if (!empty($_SESSION['user_id'])) {
    header('Location: ' . $BASE . '/modules/dashboard/index.php');
    exit;
}

$error = '';

// ── Traitement POST ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email']    ?? '');
    $password = trim($_POST['password'] ?? '');

    if (empty($email) || empty($password)) {
        $error = 'Veuillez remplir tous les champs.';
    } else {
        try {
            $pdo = new PDO(
                "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4",
                $DB_USER, $DB_PASS,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                 PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
            );

            $stmt = $pdo->prepare("
                SELECT u.*, r.nom AS role_nom
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE u.email = ? LIMIT 1
            ");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = 'Identifiants incorrects.';
            } elseif (!$user['actif']) {
                $error = 'Compte désactivé.';
            } elseif (!empty($user['verrouille_jusqu']) && new DateTime() < new DateTime($user['verrouille_jusqu'])) {
                $error = 'Compte temporairement verrouillé. Réessayez plus tard.';
            } elseif (!password_verify($password, $user['password'])) {
                $tentatives = (int)$user['tentatives'] + 1;
                $pdo->prepare("UPDATE users SET tentatives=? WHERE id=?")
                    ->execute([$tentatives, $user['id']]);
                $error = 'Identifiants incorrects. (' . $tentatives . '/5)';
            } else {
                // ✅ Connexion réussie
                $pdo->prepare("UPDATE users SET tentatives=0, verrouille_jusqu=NULL, dernier_login=NOW() WHERE id=?")
                    ->execute([$user['id']]);

                session_regenerate_id(true);
                $_SESSION['user_id']    = $user['id'];
                $_SESSION['user_nom']   = $user['nom'] . ' ' . $user['prenom'];
                $_SESSION['user_email'] = $user['email'];
                $_SESSION['role']       = $user['role_nom'];
                $_SESSION['role_id']    = $user['role_id'];
                $_SESSION['photo']      = $user['photo'] ?? 'default.png';
                $_SESSION['login_time'] = time();
                $_SESSION['_initiated'] = true;
                $_SESSION['_last_activity'] = time();

                header('Location: ' . $BASE . '/modules/dashboard/index.php');
                exit;
            }
        } catch (PDOException $e) {
            $error = 'Erreur BDD : ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Connexion — NZIP INDUSTRY GC</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">
<style>
:root{--spice:#C8571B;--earth:#2C1A0E;--gold:#D4A847;--cream:#FDF6EC;--muted:#9A7B6A;--border:#E2D0C0}
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'DM Sans',sans-serif;min-height:100vh;display:flex;background:var(--earth)}
.left{
  width:42%;background:linear-gradient(160deg,#8B3A12 0%,var(--earth) 100%);
  display:flex;flex-direction:column;justify-content:center;align-items:center;
  padding:3rem;position:relative;overflow:hidden;
}
.left::before{content:'';position:absolute;inset:0;
  background:radial-gradient(circle at 25% 30%,rgba(200,87,27,.35) 0%,transparent 50%)}
.logo-box{
  width:72px;height:72px;background:linear-gradient(135deg,var(--spice),var(--gold));
  border-radius:18px;display:flex;align-items:center;justify-content:center;
  font-family:'Playfair Display',serif;font-size:30px;color:#fff;font-weight:700;
  margin:0 auto 1.2rem;box-shadow:0 12px 40px rgba(200,87,27,.5);position:relative;
}
.brand-name{font-family:'Playfair Display',serif;font-size:1.9rem;color:#fff;text-align:center}
.brand-name span{color:var(--gold)}
.brand-sub{color:rgba(255,255,255,.45);font-size:.8rem;letter-spacing:.1em;text-transform:uppercase;text-align:center;margin-top:.3rem}
.features{margin-top:2.5rem;width:100%;max-width:280px}
.feat{display:flex;align-items:center;gap:12px;padding:.65rem 0;border-bottom:1px solid rgba(255,255,255,.07)}
.feat:last-child{border:none}
.feat-ico{width:34px;height:34px;min-width:34px;background:rgba(255,255,255,.09);border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:15px}
.feat-txt{color:rgba(255,255,255,.7);font-size:.8rem;line-height:1.4}
.feat-txt strong{color:#fff;display:block}
.right{flex:1;background:var(--cream);display:flex;align-items:center;justify-content:center;padding:2.5rem;position:relative}
.right::before{content:'';position:absolute;top:0;left:0;width:4px;height:100%;background:linear-gradient(to bottom,var(--spice),var(--gold))}
.form-box{width:100%;max-width:380px}
.form-title{font-family:'Playfair Display',serif;font-size:1.85rem;color:var(--earth);margin-bottom:.3rem}
.form-title span{color:var(--spice)}
.form-sub{color:var(--muted);font-size:.86rem;margin-bottom:2rem;font-weight:300}
.field{margin-bottom:1.2rem}
.field label{display:block;font-size:.76rem;font-weight:500;color:#4A2C17;margin-bottom:.45rem;letter-spacing:.05em;text-transform:uppercase}
.inp-wrap{position:relative}
.inp-wrap input{
  width:100%;padding:.82rem 1rem .82rem 2.7rem;border:1.5px solid var(--border);
  border-radius:10px;font-family:'DM Sans',sans-serif;font-size:.92rem;color:var(--earth);
  background:#fff;outline:none;transition:border-color .2s,box-shadow .2s
}
.inp-wrap input:focus{border-color:var(--spice);box-shadow:0 0 0 3px rgba(200,87,27,.1)}
.inp-ico{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:var(--muted);font-size:14px;pointer-events:none}
.eye-btn{position:absolute;right:12px;top:50%;transform:translateY(-50%);background:none;border:none;cursor:pointer;color:var(--muted);font-size:15px;padding:0}
.eye-btn:hover{color:var(--spice)}
.row-opts{display:flex;align-items:center;justify-content:space-between;margin-bottom:1.6rem;font-size:.82rem}
.check-lbl{display:flex;align-items:center;gap:7px;color:var(--muted);cursor:pointer}
.check-lbl input{accent-color:var(--spice);width:14px;height:14px}
.btn-login{
  width:100%;padding:.88rem;background:linear-gradient(135deg,var(--spice),#8B3A12);
  color:#fff;border:none;border-radius:10px;font-family:'DM Sans',sans-serif;
  font-size:.95rem;font-weight:500;cursor:pointer;letter-spacing:.02em;
  box-shadow:0 6px 24px rgba(200,87,27,.35);transition:transform .15s,box-shadow .15s
}
.btn-login:hover{transform:translateY(-1px);box-shadow:0 10px 30px rgba(200,87,27,.45)}
.btn-login:disabled{opacity:.7;cursor:not-allowed;transform:none}
.footer-note{margin-top:2rem;text-align:center;font-size:.74rem;color:var(--muted)}
@media(max-width:768px){.left{display:none}.right::before{display:none}}
</style>
</head>
<body>

<!-- Gauche -->
<div class="left">
  <div style="position:relative">
    <div class="logo-box">N</div>
    <div class="brand-name">NZIP <span>INDUSTRY</span></div>
    <div class="brand-sub">Système de Gestion Intégrée</div>
  </div>
  <div class="features">
    <div class="feat"><div class="feat-ico">📦</div><div class="feat-txt"><strong>Stocks & Production</strong>Gestion en temps réel</div></div>
    <div class="feat"><div class="feat-ico">💼</div><div class="feat-txt"><strong>RH & Paie</strong>Personnel centralisé</div></div>
    <div class="feat"><div class="feat-ico">📊</div><div class="feat-txt"><strong>Finance & Comptabilité</strong>États financiers auto</div></div>
    <div class="feat"><div class="feat-ico">🔒</div><div class="feat-txt"><strong>Accès sécurisé</strong>Rôles et permissions</div></div>
  </div>
</div>

<!-- Droite -->
<div class="right">
  <div class="form-box">
    <div class="form-title">Bon <span>retour</span> 👋</div>
    <div class="form-sub">Connectez-vous pour accéder à votre espace</div>

    <?php if (!empty($error)): ?>
    <div class="alert alert-danger d-flex align-items-center gap-2 py-2 px-3 mb-3 rounded-3" style="font-size:.84rem;border:1.5px solid #f5c2c7">
      ⚠️ <?= htmlspecialchars($error) ?>
    </div>
    <?php endif; ?>

    <form method="POST">
      <div class="field">
        <label>Adresse e-mail</label>
        <div class="inp-wrap">
          <input type="email" name="email" placeholder="votre@email.com"
                 value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
          <span class="inp-ico">✉️</span>
        </div>
      </div>
      <div class="field">
        <label>Mot de passe</label>
        <div class="inp-wrap">
          <input type="password" id="pw" name="password" placeholder="••••••••" required>
          <span class="inp-ico">🔑</span>
          <button type="button" class="eye-btn" onclick="togglePw()" id="eyeBtn">👁️</button>
        </div>
      </div>
      <div class="row-opts">
        <label class="check-lbl"><input type="checkbox" name="remember"> Se souvenir de moi</label>
      </div>
      <button type="submit" class="btn-login" id="btnLogin">
        Se connecter →
      </button>
    </form>

    <div class="footer-note">
      <strong>NZIP INDUSTRY GC</strong> v1.0.0 · © <?= date('Y') ?>
    </div>
  </div>
</div>

<script>
function togglePw(){
  const p=document.getElementById('pw'),b=document.getElementById('eyeBtn');
  p.type=p.type==='password'?'text':'password';
  b.textContent=p.type==='password'?'👁️':'🙈';
}
document.querySelector('form').addEventListener('submit',function(){
  const b=document.getElementById('btnLogin');
  b.disabled=true;b.textContent='Connexion en cours...';
});
</script>
</body>
</html>
