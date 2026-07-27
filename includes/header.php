<?php
// ============================================================
//  NZIP INDUSTRY GC — Header HTML (balises <head>)
//  Fichier : includes/header.php
//  Variables attendues avant inclusion :
//    $pageTitle  (string) — titre de la page courante
//    $pageModule (string) — nom du module pour CSS actif (optionnel)
// ============================================================
$pageTitle  = $pageTitle  ?? APP_NAME;
$pageModule = $pageModule ?? '';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <meta name="author" content="NZIP INDUSTRY">
  <title><?= htmlspecialchars($pageTitle) ?> — <?= APP_NAME ?></title>

  <!-- ── Favicon ── -->
  <link rel="icon" type="image/png" href="<?= ASSETS_URL ?>/img/favicon.png">

  <!-- ── Bootstrap 5 ── -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

  <!-- ── Bootstrap Icons ── -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css" rel="stylesheet">

  <!-- ── DataTables (Bootstrap 5) ── -->
  <link href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap5.min.css" rel="stylesheet">
  <link href="https://cdn.datatables.net/buttons/2.4.1/css/buttons.bootstrap5.min.css" rel="stylesheet">

  <!-- ── Google Fonts ── -->
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@300;400;500;600&family=Playfair+Display:wght@600;700&display=swap" rel="stylesheet">

  <!-- ── CSS global NZIP ── -->
  <link href="<?= ASSETS_URL ?>/css/style.css" rel="stylesheet">

  <!-- ── Variables CSS NZIP ── -->
  <style>
    :root {
      --nzip-primary:      #C8571B;
      --nzip-primary-dark: #8B3A12;
      --nzip-primary-rgb:  200, 87, 27;
      --nzip-gold:         #D4A847;
      --nzip-earth:        #2C1A0E;
      --nzip-cream:        #FDF6EC;
      --nzip-sidebar-w:    260px;
      --nzip-sidebar-bg:   #1E1209;
      --nzip-topbar-h:     60px;
      --nzip-border:       #E8E0D6;
      --nzip-text:         #2C1A0E;
      --nzip-text-muted:   #9A7B6A;
      --nzip-radius:       10px;
      --nzip-shadow:       0 2px 12px rgba(44,26,14,.08);
    }
    * { box-sizing: border-box; }
    body {
      font-family: 'DM Sans', sans-serif;
      background: #F5F0EB;
      color: var(--nzip-text);
      min-height: 100vh;
    }
    /* Empêche le flash de contenu non stylé */
    body { opacity: 0; animation: bodyReveal .2s ease .05s forwards; }
    @keyframes bodyReveal { to { opacity: 1; } }
  </style>
</head>
<body class="module-<?= htmlspecialchars($pageModule) ?>">
