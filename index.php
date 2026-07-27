<?php
// ============================================================
//  NZIP INDUSTRY GC — Point d'entrée principal
//  Fichier : index.php (racine du projet)
// ============================================================

require_once 'config/session.php';

// Si connecté → dashboard, sinon → login
if (estConnecte()) {
    header('Location: modules/dashboard/index.php');
} else {
    header('Location: modules/auth/login.php');
}
exit;
