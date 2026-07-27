<?php
// ============================================================
//  NZIP INDUSTRY GC — Protection CSRF
//  Fichier : includes/csrf.php
//  Ce fichier est inclus automatiquement via session.php
//  Il est fourni séparément pour usage explicite si besoin
// ============================================================

/**
 * Génère ou retourne le token CSRF de la session courante
 */
function getCSRFToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Valide le token CSRF d'une requête POST
 * Arrête l'exécution si invalide
 */
function validerCSRF(): void {
    $token_post    = $_POST['csrf_token'] ?? '';
    $token_session = $_SESSION['csrf_token'] ?? '';

    if (empty($token_post) || !hash_equals($token_session, $token_post)) {
        if (
            !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
            strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest'
        ) {
            jsonError('Token CSRF invalide ou expiré.', 403);
        } else {
            http_response_code(403);
            die('<h3 style="font-family:sans-serif;color:#DC2626;padding:2rem;">
                ⚠️ Requête invalide (CSRF). Veuillez <a href="javascript:history.back()">revenir en arrière</a> et réessayer.
            </h3>');
        }
    }

    // Régénérer le token après chaque requête POST valide
    // (Double-submit cookie pattern)
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Génère le champ HTML caché CSRF à insérer dans les formulaires
 * Usage : <?= csrfField() ?>
 */
function csrfField(): string {
    $token = htmlspecialchars(getCSRFToken(), ENT_QUOTES, 'UTF-8');
    return "<input type=\"hidden\" name=\"csrf_token\" value=\"{$token}\">";
}

/**
 * Valide le token CSRF depuis les headers HTTP (pour les requêtes fetch/AJAX)
 * Usage côté JS : headers: { 'X-CSRF-Token': csrfToken }
 */
function validerCSRFHeader(): void {
    $token_header  = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $token_session = $_SESSION['csrf_token'] ?? '';

    if (empty($token_header) || !hash_equals($token_session, $token_header)) {
        jsonError('Token CSRF invalide.', 403);
    }
}
