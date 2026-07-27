<?php
// ============================================================
//  NZIP INDUSTRY GC — Contrôle des accès & permissions
//  Fichier : config/auth.php
//  À inclure en haut de chaque page protégée
// ============================================================

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/database.php';

// ============================================================
//  FONCTIONS DE PROTECTION DES PAGES
// ============================================================

/**
 * Exige que l'utilisateur soit connecté.
 * Redirige vers login.php si ce n'est pas le cas.
 *
 * Usage : requireLogin();
 */
function requireLogin(): void {
    if (!estConnecte()) {
        // Mémoriser la page demandée pour rediriger après connexion
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'] ?? '';
        redirect(url('modules/auth/login.php'));
    }
}

/**
 * Exige que l'utilisateur possède l'un des rôles autorisés.
 * Redirige vers une page 403 si le rôle est insuffisant.
 *
 * Usage : requireRole([ROLE_SUPER_ADMIN, ROLE_ADMIN]);
 *
 * @param array $roles Liste des rôles autorisés
 */
function requireRole(array $roles): void {
    requireLogin();
    if (!aRole($roles)) {
        _page403();
    }
}

/**
 * Exige que l'utilisateur ait accès au module spécifié.
 * Redirige vers une page 403 si l'accès est refusé.
 *
 * Usage : requireModule('stocks');
 *
 * @param string $module Nom du module (ex: 'stocks', 'rh', 'finance')
 */
function requireModule(string $module): void {
    requireLogin();
    if (!aAccesModule($module)) {
        _page403();
    }
}

/**
 * Valide le token CSRF d'une requête POST.
 * Arrête l'exécution si le token est invalide ou manquant.
 *
 * Usage : verifierCSRF();
 */
function verifierCSRF(): void {
    if (
        !isset($_POST['csrf_token']) ||
        !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])
    ) {
        http_response_code(403);
        die(json_encode(['success' => false, 'message' => 'Token CSRF invalide.']));
    }
    // Régénérer le token après chaque requête POST valide
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Vérifie qu'une requête AJAX (fetch/XMLHttpRequest) est légitime.
 * À utiliser dans les fichiers ajax_*.php
 *
 * Usage : requireAjax();
 */
function requireAjax(): void {
    $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) &&
              strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    if (!$isAjax) {
        http_response_code(400);
        die(json_encode(['success' => false, 'message' => 'Requête non autorisée.']));
    }
}

// ============================================================
//  FONCTIONS DE VÉRIFICATION INLINE (dans les vues)
// ============================================================

/**
 * Retourne true si l'utilisateur est Super Admin
 */
function isSuperAdmin(): bool {
    return userRole() === ROLE_SUPER_ADMIN;
}

/**
 * Retourne true si l'utilisateur est Admin ou Super Admin
 */
function isAdmin(): bool {
    return aRole([ROLE_SUPER_ADMIN, ROLE_ADMIN]);
}

/**
 * Retourne true si l'utilisateur peut effectuer une action sur un module
 * Vérifie dans la table `permissions` de la BDD
 *
 * Usage : peutFaire('stocks', 'supprimer')
 *
 * @param string $module  Nom du module
 * @param string $action  'voir' | 'ajouter' | 'modifier' | 'supprimer'
 */
function peutFaire(string $module, string $action): bool {
    // Le super admin peut tout faire
    if (isSuperAdmin()) return true;

    global $pdo;
    static $cache = [];

    $roleId = $_SESSION['role_id'] ?? 0;
    $cle    = "{$roleId}_{$module}_{$action}";

    if (!isset($cache[$cle])) {
        $colonnes = [
            'voir'      => 'peut_voir',
            'ajouter'   => 'peut_ajouter',
            'modifier'  => 'peut_modifier',
            'supprimer' => 'peut_supprimer',
        ];
        $colonne = $colonnes[$action] ?? 'peut_voir';

        $stmt = $pdo->prepare("
            SELECT {$colonne} FROM permissions
            WHERE role_id = :role_id AND module = :module
            LIMIT 1
        ");
        $stmt->execute([':role_id' => $roleId, ':module' => $module]);
        $result = $stmt->fetch();
        $cache[$cle] = $result ? (bool)$result[$colonne] : false;
    }

    return $cache[$cle];
}

// ============================================================
//  JOURNALISATION DES ACTIONS
// ============================================================

/**
 * Enregistre une action dans la table logs_actions
 *
 * Usage : logAction('stocks', 'ajout', 'Ajout de 50kg de sel');
 *
 * @param string $module  Module concerné
 * @param string $action  Action effectuée
 * @param string $detail  Détail optionnel
 */
function logAction(string $module, string $action, string $detail = ''): void {
    global $pdo;
    try {
        $stmt = $pdo->prepare("
            INSERT INTO logs_actions (user_id, module, action, detail, ip, user_agent)
            VALUES (:user_id, :module, :action, :detail, :ip, :ua)
        ");
        $stmt->execute([
            ':user_id' => userId(),
            ':module'  => $module,
            ':action'  => $action,
            ':detail'  => $detail,
            ':ip'      => $_SERVER['REMOTE_ADDR']   ?? 'N/A',
            ':ua'      => $_SERVER['HTTP_USER_AGENT'] ?? 'N/A',
        ]);
    } catch (PDOException $e) {
        // Ne jamais bloquer l'application à cause d'un log raté
        if (DEBUG) error_log('logAction error: ' . $e->getMessage());
    }
}

// ============================================================
//  PAGES D'ERREUR
// ============================================================

/**
 * Affiche la page 403 — Accès refusé
 */
function _page403(): void {
    http_response_code(403);
    require_once BASE_PATH . '/views/errors/403.php';
    exit;
}

/**
 * Affiche la page 404 — Page introuvable
 */
function _page404(): void {
    http_response_code(404);
    require_once BASE_PATH . '/views/errors/404.php';
    exit;
}

// ============================================================
//  HELPERS POUR LES VUES (affichage conditionnel)
// ============================================================

/**
 * Affiche du contenu HTML uniquement si l'utilisateur peut effectuer l'action
 *
 * Usage :
 * <?php siPeutFaire('stocks', 'ajouter'): ?>
 *   <button>Ajouter un produit</button>
 * <?php finSiPeutFaire(); ?>
 */
function siPeutFaire(string $module, string $action): bool {
    return peutFaire($module, $action);
}
// Alias pour la lisibilité dans les vues
function finSiPeutFaire(): void {} // Marqueur visuel uniquement

/**
 * Génère le champ CSRF caché à insérer dans chaque formulaire POST
 *
 * Usage : <?= champCSRF() ?>
 */
function champCSRF(): string {
    $token = htmlspecialchars($_SESSION['csrf_token'] ?? '');
    return "<input type=\"hidden\" name=\"csrf_token\" value=\"{$token}\">";
}
