<?php
// ============================================================
//  NZIP INDUSTRY GC — Configuration globale
//  Fichier : config/config.php
// ============================================================

define('ENV',   'development');
define('DEBUG',  true);

if (DEBUG) {
    ini_set('display_errors', 1);
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', 0);
    error_reporting(0);
}

// ── URL & Chemins ────────────────────────────────────────────
define('BASE_URL',   'http://nzip:8080');        // ← URL exacte du navigateur
define('BASE_PATH',  dirname(__DIR__));

define('ASSETS_URL',     BASE_URL  . '/assets');
define('UPLOADS_URL',    BASE_URL  . '/uploads');
define('UPLOADS_PATH',   BASE_PATH . '/uploads');
define('PHOTOS_PATH',    BASE_PATH . '/uploads/photos-user/');
define('DOCUMENTS_PATH', BASE_PATH . '/uploads/documents/');

// ── Application ──────────────────────────────────────────────
define('APP_NAME',    'NZIP INDUSTRY GC');
define('APP_VERSION', '1.0.0');
define('APP_YEAR',    date('Y'));
define('CURRENCY',    'FCFA');

// ── Fuseau horaire ───────────────────────────────────────────
date_default_timezone_set('Africa/Douala');

// ── Sécurité ─────────────────────────────────────────────────
define('MAX_TENTATIVES_LOGIN', 5);
define('VERROUILLAGE_MINUTES',  15);
define('SESSION_TIMEOUT',      3600);
define('REMEMBER_ME_DAYS',      30);
define('MAX_FILE_SIZE',     5 * 1024 * 1024);
define('ALLOWED_IMAGES',    ['image/jpeg', 'image/png', 'image/webp']);
define('ALLOWED_DOCUMENTS', ['application/pdf', 'image/jpeg', 'image/png']);
define('ITEMS_PER_PAGE',    25);

// ── Rôles ────────────────────────────────────────────────────
define('ROLE_SUPER_ADMIN',  'super_admin');
define('ROLE_ADMIN',        'admin');
define('ROLE_RH',           'gestionnaire_rh');
define('ROLE_STOCK',        'gestionnaire_stock');
define('ROLE_PRODUCTION',   'gestionnaire_production');
define('ROLE_COMMERCIAL',   'gestionnaire_commercial');

define('ALL_ROLES', [
    ROLE_SUPER_ADMIN,
    ROLE_ADMIN,
    ROLE_RH,
    ROLE_STOCK,
    ROLE_PRODUCTION,
    ROLE_COMMERCIAL,
]);

define('MODULES_PAR_ROLE', [
    ROLE_SUPER_ADMIN => ['dashboard', 'stocks', 'production', 'commercial', 'achats', 'rh', 'finance', 'documents', 'users', 'config'],
    ROLE_ADMIN       => ['dashboard', 'stocks', 'production', 'commercial', 'achats', 'rh', 'finance', 'documents'],
    ROLE_RH          => ['dashboard', 'rh'],
    ROLE_STOCK       => ['dashboard', 'stocks'],
    ROLE_PRODUCTION  => ['dashboard', 'production', 'stocks'],
    ROLE_COMMERCIAL  => ['dashboard', 'commercial', 'achats'],
]);

// ── Fonctions utilitaires ────────────────────────────────────
function url(string $path = ''): string
{
    return BASE_URL . '/' . ltrim($path, '/');
}
function redirect(string $url): void
{
    header('Location: ' . $url);
    exit;
}
// function formatMontant(float $montant, bool $symbole = true): string
// {
//     $f = number_format($montant, 0, ',', ' ');
//     return $symbole ? $f . ' ' . CURRENCY : $f;
// }
// function formatDate(string $date, string $format = 'd/m/Y'): string
// {
//     if (empty($date) || $date === '0000-00-00') return '---';
//     return date($format, strtotime($date));
// }
// function formatNombre(float $n, int $dec = 0): string
// {
//     return number_format($n, $dec, ',', ' ');
// }
