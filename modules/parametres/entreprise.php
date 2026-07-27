<?php
require_once '_init.php';

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $paires = [
        'entreprise_nom'       => trim($_POST['nom']       ?? ''),
        'entreprise_adresse'   => trim($_POST['adresse']   ?? ''),
        'entreprise_ville'     => trim($_POST['ville']     ?? ''),
        'entreprise_pays'      => trim($_POST['pays']      ?? ''),
        'entreprise_telephone' => trim($_POST['telephone'] ?? ''),
        'entreprise_email'     => trim($_POST['email']     ?? ''),
        'entreprise_site_web'  => trim($_POST['site_web']  ?? ''),
        'entreprise_rccm'      => trim($_POST['rccm']      ?? ''),
        'entreprise_niu'       => trim($_POST['niu']       ?? ''),
    ];

    if (empty($paires['entreprise_nom'])) {
        flashErr('Le nom de l\'entreprise est obligatoire.');
        header('Location: entreprise.php'); exit;
    }

    // ── Upload du logo (optionnel) ────────────────────────────
    if (!empty($_FILES['logo']['name'])) {
        $extensionsOk = ['png','jpg','jpeg','svg','webp'];
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));

        if ($_FILES['logo']['error'] !== UPLOAD_ERR_OK) {
            flashErr('Erreur lors de l\'envoi du logo.');
            header('Location: entreprise.php'); exit;
        }
        if (!in_array($ext, $extensionsOk)) {
            flashErr('Format de logo non autorisé (PNG, JPG, SVG, WEBP uniquement).');
            header('Location: entreprise.php'); exit;
        }
        if ($_FILES['logo']['size'] > 2 * 1024 * 1024) {
            flashErr('Le logo ne doit pas dépasser 2 Mo.');
            header('Location: entreprise.php'); exit;
        }

        $nomFichier = 'logo_' . uniqid() . '.' . $ext;
        if (move_uploaded_file($_FILES['logo']['tmp_name'], UPLOAD_DIR . $nomFichier)) {
            // Supprimer l'ancien logo s'il existe
            $ancien = getParam($pdo, 'entreprise_logo', '');
            if ($ancien && is_file(UPLOAD_DIR . $ancien)) { @unlink(UPLOAD_DIR . $ancien); }
            $paires['entreprise_logo'] = $nomFichier;
        } else {
            flashErr('Impossible d\'enregistrer le logo sur le serveur.');
            header('Location: entreprise.php'); exit;
        }
    }

    // ── Suppression du logo actuel ────────────────────────────
    if (!empty($_POST['supprimer_logo'])) {
        $ancien = getParam($pdo, 'entreprise_logo', '');
        if ($ancien && is_file(UPLOAD_DIR . $ancien)) { @unlink(UPLOAD_DIR . $ancien); }
        $paires['entreprise_logo'] = '';
    }

    setParams($pdo, $paires);
    flashOk('Informations de l\'entreprise mises à jour.');
    header('Location: entreprise.php'); exit;
}

// ── Données actuelles ──────────────────────────────────────────
$defauts = parametresParDefaut();
$champs = [];
foreach ($defauts as $cle => $val) {
    if (str_starts_with($cle, 'entreprise_')) { $champs[$cle] = getParam($pdo, $cle, $val); }
}

pageOpen('Entreprise', 'Informations légales et coordonnées', 'entreprise');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🏢 Informations entreprise</div>
    <div class="page-sub">Utilisées sur les factures, devis, bons de livraison et rapports imprimés</div>
  </div>
</div>

<div class="row g-3">

  <!-- ── Logo ── -->
  <div class="col-lg-4">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-image me-2" style="color:var(--par)"></i>Logo de l'entreprise</span></div>
      <div class="card-bd text-center">
        <?php if (!empty($champs['entreprise_logo']) && is_file(UPLOAD_DIR . $champs['entreprise_logo'])): ?>
          <img src="<?= BASE_URL ?>/uploads/parametres/<?= e($champs['entreprise_logo']) ?>"
               alt="Logo" style="max-width:100%;max-height:160px;border-radius:8px;border:1px solid var(--border);padding:.5rem;background:#fff">
          <form method="POST" enctype="multipart/form-data" class="mt-3">
            <input type="hidden" name="nom" value="<?= e($champs['entreprise_nom']) ?>">
            <input type="hidden" name="adresse" value="<?= e($champs['entreprise_adresse']) ?>">
            <input type="hidden" name="ville" value="<?= e($champs['entreprise_ville']) ?>">
            <input type="hidden" name="pays" value="<?= e($champs['entreprise_pays']) ?>">
            <input type="hidden" name="telephone" value="<?= e($champs['entreprise_telephone']) ?>">
            <input type="hidden" name="email" value="<?= e($champs['entreprise_email']) ?>">
            <input type="hidden" name="site_web" value="<?= e($champs['entreprise_site_web']) ?>">
            <input type="hidden" name="rccm" value="<?= e($champs['entreprise_rccm']) ?>">
            <input type="hidden" name="niu" value="<?= e($champs['entreprise_niu']) ?>">
            <input type="hidden" name="supprimer_logo" value="1">
            <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Supprimer le logo actuel ?')">
              <i class="bi bi-trash"></i> Supprimer le logo
            </button>
          </form>
        <?php else: ?>
          <div style="padding:2.5rem 1rem;background:#F5F0EB;border-radius:8px;border:2px dashed var(--border)">
            <i class="bi bi-image" style="font-size:2.5rem;color:var(--muted)"></i>
            <div style="color:var(--muted);font-size:.84rem;margin-top:.5rem">Aucun logo défini</div>
          </div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data" class="mt-3">
          <input type="hidden" name="nom" value="<?= e($champs['entreprise_nom']) ?>">
          <input type="hidden" name="adresse" value="<?= e($champs['entreprise_adresse']) ?>">
          <input type="hidden" name="ville" value="<?= e($champs['entreprise_ville']) ?>">
          <input type="hidden" name="pays" value="<?= e($champs['entreprise_pays']) ?>">
          <input type="hidden" name="telephone" value="<?= e($champs['entreprise_telephone']) ?>">
          <input type="hidden" name="email" value="<?= e($champs['entreprise_email']) ?>">
          <input type="hidden" name="site_web" value="<?= e($champs['entreprise_site_web']) ?>">
          <input type="hidden" name="rccm" value="<?= e($champs['entreprise_rccm']) ?>">
          <input type="hidden" name="niu" value="<?= e($champs['entreprise_niu']) ?>">
          <label class="fl-label text-start d-block mt-3">Changer le logo (PNG/JPG/SVG, max 2 Mo)</label>
          <input type="file" name="logo" class="form-control form-control-sm" accept=".png,.jpg,.jpeg,.svg,.webp">
          <button type="submit" class="btn-par w-100 mt-2" style="justify-content:center">
            <i class="bi bi-upload"></i> Téléverser
          </button>
        </form>
      </div>
    </div>
  </div>

  <!-- ── Formulaire principal ── -->
  <div class="col-lg-8">
    <div class="card-n">
      <div class="card-hd"><span><i class="bi bi-building me-2" style="color:var(--par)"></i>Coordonnées</span></div>
      <div class="card-bd">
        <form method="POST" enctype="multipart/form-data">
          <div class="row g-3">
            <div class="col-12">
              <label class="fl-label">Nom de l'entreprise *</label>
              <input type="text" name="nom" class="form-control" required value="<?= e($champs['entreprise_nom']) ?>">
            </div>
            <div class="col-12">
              <label class="fl-label">Adresse</label>
              <input type="text" name="adresse" class="form-control" value="<?= e($champs['entreprise_adresse']) ?>" placeholder="Ex: Ndogbassi, rue des Palmiers">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Ville</label>
              <input type="text" name="ville" class="form-control" value="<?= e($champs['entreprise_ville']) ?>" placeholder="Ex: Douala">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Pays</label>
              <input type="text" name="pays" class="form-control" value="<?= e($champs['entreprise_pays']) ?>">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Téléphone</label>
              <input type="text" name="telephone" class="form-control" value="<?= e($champs['entreprise_telephone']) ?>" placeholder="Ex: 6XX XX XX XX">
            </div>
            <div class="col-md-6">
              <label class="fl-label">Email</label>
              <input type="email" name="email" class="form-control" value="<?= e($champs['entreprise_email']) ?>">
            </div>
            <div class="col-12">
              <label class="fl-label">Site web</label>
              <input type="text" name="site_web" class="form-control" value="<?= e($champs['entreprise_site_web']) ?>" placeholder="Ex: www.nzip.cm">
            </div>
            <div class="col-md-6">
              <label class="fl-label">RCCM</label>
              <input type="text" name="rccm" class="form-control" value="<?= e($champs['entreprise_rccm']) ?>" placeholder="Registre du commerce">
            </div>
            <div class="col-md-6">
              <label class="fl-label">NIU</label>
              <input type="text" name="niu" class="form-control" value="<?= e($champs['entreprise_niu']) ?>" placeholder="Numéro d'identifiant unique">
            </div>
            <div class="col-12">
              <button type="submit" class="btn-par"><i class="bi bi-check-lg me-1"></i> Enregistrer les informations</button>
            </div>
          </div>
        </form>
      </div>
    </div>
  </div>

</div>

<?php pageClose(); ?>