<?php
// ============================================================
//  NZIP INDUSTRY GC — Gestion sécurisée des sessions
//  Fichier : config/session.php
//  À inclure juste après config.php, avant tout output HTML
// ============================================================

require_once __DIR__ . '/config.php';

// ── Configuration de la session ──────────────────────────────

// Cookie de session : httpOnly + secure en production
ini_set('session.cookie_httponly', 1);
ini_set('session.use_only_cookies', 1);
ini_set('session.cookie_samesite', 'Strict');

// En production, forcer HTTPS pour le cookie
if (ENV === 'production') {
    ini_set('session.cookie_secure', 1);
}

// Durée de vie du cookie de session (0 = jusqu'à fermeture du navigateur)
ini_set('session.cookie_lifetime', 0);

// Nommer le cookie de façon non-standard (évite la détection facile)
session_name('NZIP_SESS');

// Démarrer la session si elle n'est pas encore active
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── Protection contre la fixation de session ─────────────────
// Régénérer l'ID si la session vient d'être créée
if (!isset($_SESSION['_initiated'])) {
    session_regenerate_id(true);
    $_SESSION['_initiated'] = true;
}

// ── Expiration automatique par inactivité ────────────────────
if (isset($_SESSION['_last_activity'])) {
    $inactif = time() - $_SESSION['_last_activity'];
    if ($inactif > SESSION_TIMEOUT) {
        // Session expirée : on détruit tout
        _detruireSession();
        // Rediriger vers login avec message
        header('Location: ' . url('modules/auth/login.php') . '?timeout=1');
        exit;
    }
}
$_SESSION['_last_activity'] = time();

// ── Protection hijacking : vérifier le User-Agent ────────────
if (isset($_SESSION['_user_agent'])) {
    if ($_SESSION['_user_agent'] !== md5($_SERVER['HTTP_USER_AGENT'] ?? '')) {
        _detruireSession();
        header('Location: ' . url('modules/auth/login.php') . '?hijack=1');
        exit;
    }
} else {
    $_SESSION['_user_agent'] = md5($_SERVER['HTTP_USER_AGENT'] ?? '');
}

// ── Génération automatique du token CSRF ─────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── Fonctions de session ─────────────────────────────────────

/**
 * Vérifie si un utilisateur est connecté
 */
function estConnecte(): bool {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

/**
 * Retourne l'ID de l'utilisateur connecté
 */
function userId(): ?int {
    return $_SESSION['user_id'] ?? null;
}

/**
 * Retourne le rôle de l'utilisateur connecté
 */
function userRole(): string {
    return $_SESSION['role'] ?? '';
}

/**
 * Retourne le nom complet de l'utilisateur connecté
 */
function userName(): string {
    return $_SESSION['user_nom'] ?? 'Utilisateur';
}

/**
 * Retourne la photo de profil de l'utilisateur connecté
 */
function userPhoto(): string {
    $photo = $_SESSION['photo'] ?? 'default.png';
    return UPLOADS_URL . '/photos-user/' . $photo;
}

/**
 * Vérifie si l'utilisateur a accès à un module donné
 */
function aAccesModule(string $module): bool {
    $role   = userRole();
    $acces  = MODULES_PAR_ROLE[$role] ?? [];
    return in_array($module, $acces, true);
}

/**
 * Vérifie si l'utilisateur possède l'un des rôles donnés
 */
function aRole(array $roles): bool {
    return in_array(userRole(), $roles, true);
}

/**
 * Détruit proprement la session courante
 */
function _detruireSession(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']
        );
    }
    session_destroy();
}

/**
 * Ajoute un message flash (success | danger | warning | info)
 * Utilisation : flashMessage('success', 'Enregistrement réussi !');
 */
function flashMessage(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

/**
 * Affiche et vide les messages flash
 * À appeler dans le header.php ou en haut du contenu
 */
function afficherFlash(): void {
    if (!isset($_SESSION['flash'])) return;
    foreach ($_SESSION['flash'] as $flash) {
        $type = htmlspecialchars($flash['type']);
        $msg  = htmlspecialchars($flash['message']);
        echo "<div class=\"alert alert-{$type} alert-dismissible fade show d-flex align-items-center gap-2\" role=\"alert\">
                <i class=\"bi bi-info-circle-fill\"></i>
                {$msg}
                <button type=\"button\" class=\"btn-close ms-auto\" data-bs-dismiss=\"alert\"></button>
              </div>";
    }
    unset($_SESSION['flash']);
}
