<?php
// ============================================================
//  NZIP INDUSTRY GC — Fonctions utilitaires globales
//  Fichier : includes/functions.php
// ============================================================

// ── SÉCURITÉ & NETTOYAGE ─────────────────────────────────────

/**
 * Nettoie et sécurise une chaîne pour affichage HTML
 */
function clean(string $val): string {
    return htmlspecialchars(trim($val), ENT_QUOTES, 'UTF-8');
}

/**
 * Nettoie un tableau de données POST/GET
 * Usage : $data = cleanArray($_POST, ['nom','email','telephone']);
 */
function cleanArray(array $source, array $champs): array {
    $result = [];
    foreach ($champs as $champ) {
        $result[$champ] = trim($source[$champ] ?? '');
    }
    return $result;
}

/**
 * Retourne une valeur POST nettoyée
 */
function post(string $key, mixed $default = ''): mixed {
    return isset($_POST[$key]) ? trim($_POST[$key]) : $default;
}

/**
 * Retourne une valeur GET nettoyée
 */
function get(string $key, mixed $default = ''): mixed {
    return isset($_GET[$key]) ? trim($_GET[$key]) : $default;
}

/**
 * Valide un numéro de téléphone camerounais (6xx xxx xxx)
 */
function validerTelephone(string $tel): bool {
    return preg_match('/^[62][0-9]{8}$/', preg_replace('/\s+/', '', $tel)) === 1;
}

/**
 * Valide une adresse email
 */
function validerEmail(string $email): bool {
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

// ── FORMATAGE ────────────────────────────────────────────────

/**
 * Formate un nombre avec séparateurs (ex: 1 250 000)
 */
function formatNombre(float $n, int $decimales = 0): string {
    return number_format($n, $decimales, ',', ' ');
}

/**
 * Formate un montant en FCFA
 * Usage : formatMontant(15000) → "15 000 FCFA"
 */
function formatMontant(float $montant, bool $symbole = true): string {
    $f = number_format($montant, 0, ',', ' ');
    return $symbole ? $f . ' ' . CURRENCY : $f;
}

/**
 * Formate une date en français
 * Usage : formatDate('2025-06-15') → "15/06/2025"
 *         formatDate('2025-06-15', 'd F Y') → "15 juin 2025"
 */
function formatDate(string $date, string $format = 'd/m/Y'): string {
    if (empty($date) || $date === '0000-00-00') return '—';
    return date($format, strtotime($date));
}

/**
 * Formate une datetime en français
 * Usage : formatDatetime('2025-06-15 14:30:00') → "15/06/2025 à 14:30"
 */
function formatDatetime(string $dt): string {
    if (empty($dt)) return '—';
    return date('d/m/Y à H:i', strtotime($dt));
}

/**
 * Retourne "il y a X minutes/heures/jours"
 */
function tempsEcoule(string $datetime): string {
    $diff = time() - strtotime($datetime);
    if ($diff < 60)     return 'à l\'instant';
    if ($diff < 3600)   return 'il y a ' . floor($diff/60) . ' min';
    if ($diff < 86400)  return 'il y a ' . floor($diff/3600) . ' h';
    if ($diff < 604800) return 'il y a ' . floor($diff/86400) . ' j';
    return formatDate($datetime);
}

/**
 * Tronque un texte à N caractères
 */
function tronquer(string $texte, int $max = 60, string $suite = '…'): string {
    return mb_strlen($texte) > $max ? mb_substr($texte, 0, $max) . $suite : $texte;
}

// ── UPLOAD FICHIERS ──────────────────────────────────────────

/**
 * Téléverse une image de profil utilisateur
 * Retourne le nom du fichier ou null en cas d'erreur
 */
function uploadPhoto(array $file, string $prefix = 'user'): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) return null;
    if ($file['size'] > MAX_FILE_SIZE) return null;
    if (!in_array($file['type'], ALLOWED_IMAGES)) return null;

    $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = $prefix . '_' . uniqid() . '.' . strtolower($ext);
    $dest     = PHOTOS_PATH . $filename;

    if (!is_dir(PHOTOS_PATH)) mkdir(PHOTOS_PATH, 0755, true);
    return move_uploaded_file($file['tmp_name'], $dest) ? $filename : null;
}

/**
 * Téléverse un document (PDF, image)
 * Retourne le nom du fichier ou null en cas d'erreur
 */
function uploadDocument(array $file, string $prefix = 'doc'): ?string {
    if ($file['error'] !== UPLOAD_ERR_OK) return null;
    if ($file['size'] > MAX_FILE_SIZE) return null;
    if (!in_array($file['type'], ALLOWED_DOCUMENTS)) return null;

    $ext      = pathinfo($file['name'], PATHINFO_EXTENSION);
    $filename = $prefix . '_' . uniqid() . '.' . strtolower($ext);
    $dest     = DOCUMENTS_PATH . $filename;

    if (!is_dir(DOCUMENTS_PATH)) mkdir(DOCUMENTS_PATH, 0755, true);
    return move_uploaded_file($file['tmp_name'], $dest) ? $filename : null;
}

// ── GÉNÉRATION DE CODES ──────────────────────────────────────

/**
 * Génère un numéro de document unique
 * Usage : genererNumero('FAC') → "FAC-2025-001234"
 */
function genererNumero(string $prefix): string {
    return strtoupper($prefix) . '-' . date('Y') . '-' . str_pad(rand(1, 999999), 6, '0', STR_PAD_LEFT);
}

/**
 * Génère un matricule employé
 * Usage : genererMatricule() → "EMP-2025-0042"
 */
function genererMatricule(): string {
    global $pdo;
    $count = DB::scalar("SELECT COUNT(*) FROM employes") + 1;
    return 'EMP-' . date('Y') . '-' . str_pad($count, 4, '0', STR_PAD_LEFT);
}

/**
 * Génère un code client/fournisseur
 */
function genererCode(string $prefix, string $table): string {
    $count = DB::scalar("SELECT COUNT(*) FROM {$table}") + 1;
    return strtoupper($prefix) . str_pad($count, 4, '0', STR_PAD_LEFT);
}

// ── RÉPONSES JSON (pour les fichiers AJAX) ───────────────────

/**
 * Retourne une réponse JSON de succès et arrête l'exécution
 */
function jsonSuccess(string $message, array $data = []): void {
    header('Content-Type: application/json');
    echo json_encode(array_merge(['success' => true, 'message' => $message], $data));
    exit;
}

/**
 * Retourne une réponse JSON d'erreur et arrête l'exécution
 */
function jsonError(string $message, int $code = 400): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

// ── BADGES HTML ──────────────────────────────────────────────

/**
 * Génère un badge Bootstrap coloré
 * Usage : badge('payé', 'success') → <span class="badge bg-success">payé</span>
 */
function badge(string $texte, string $couleur = 'secondary'): string {
    return '<span class="badge bg-' . clean($couleur) . '">' . clean($texte) . '</span>';
}

/**
 * Badge coloré selon le statut de paiement
 */
function badgePaiement(string $statut): string {
    $map = [
        'payé'      => 'success',
        'partiel'   => 'warning',
        'non payé'  => 'danger',
    ];
    return badge($statut, $map[$statut] ?? 'secondary');
}

/**
 * Badge coloré selon le statut de stock
 */
function badgeStock(float $qte, float $seuil): string {
    if ($qte <= 0)        return badge('Rupture', 'danger');
    if ($qte <= $seuil)   return badge('Faible', 'warning');
    return badge('Normal', 'success');
}

// ── CALCULS MÉTIER ───────────────────────────────────────────

/**
 * Calcule la TVA
 */
function calculTVA(float $montantHT, float $taux = 19.25): float {
    return round($montantHT * $taux / 100, 2);
}

/**
 * Calcule le montant TTC
 */
function calculTTC(float $montantHT, float $taux = 19.25): float {
    return round($montantHT + calculTVA($montantHT, $taux), 2);
}

/**
 * Calcule le rendement de production en %
 */
function calculRendement(float $qteProduite, float $qtePrevue): float {
    if ($qtePrevue <= 0) return 0;
    return round(($qteProduite / $qtePrevue) * 100, 2);
}

// ── SÉCURITÉ COMPLÉMENTAIRE ──────────────────────────────────

/**
 * Hache un mot de passe avec bcrypt
 */
function hacherMotDePasse(string $motDePasse): string {
    return password_hash($motDePasse, PASSWORD_BCRYPT, ['cost' => 12]);
}

/**
 * Vérifie un mot de passe contre son hash
 */
function verifierMotDePasse(string $motDePasse, string $hash): bool {
    return password_verify($motDePasse, $hash);
}

/**
 * Vérifie la force d'un mot de passe
 * Retourne true si min 8 car, 1 majuscule, 1 chiffre, 1 spécial
 */
function motDePasseValide(string $mdp): bool {
    return strlen($mdp) >= 8
        && preg_match('/[A-Z]/', $mdp)
        && preg_match('/[0-9]/', $mdp)
        && preg_match('/[^A-Za-z0-9]/', $mdp);
}
