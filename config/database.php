<?php
// ============================================================
//  NZIP INDUSTRY GC — Connexion base de données (PDO)
//  Fichier : config/database.php
// ============================================================

require_once __DIR__ . '/config.php';

// ── Paramètres de connexion ──────────────────────────────────
define('DB_HOST',    'localhost');
define('DB_NAME',    'nzip_industry');
define('DB_USER',    'root');
define('DB_PASS',    '');
define('DB_CHARSET', 'utf8mb4');
define('DB_PORT',    '3306');

// ── Connexion PDO ────────────────────────────────────────────
try {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST, DB_PORT, DB_NAME, DB_CHARSET
    );

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        // Lever des exceptions sur les erreurs SQL
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        // Retourner des tableaux associatifs par défaut
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // Désactiver l'émulation des requêtes préparées (plus sécurisé)
        PDO::ATTR_EMULATE_PREPARES   => false,
        // Retourner les entiers en tant qu'entiers PHP (pas des strings)
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        // Timeout de connexion : 5 secondes
        PDO::ATTR_TIMEOUT            => 5,
    ]);

} catch (PDOException $e) {
    // En développement : afficher l'erreur
    // En production : afficher un message générique et loguer
    if (DEBUG) {
        die('<pre style="background:#fee;padding:1rem;border-radius:8px;">
            <strong>Erreur de connexion BDD :</strong><br>' .
            htmlspecialchars($e->getMessage()) . '
        </pre>');
    } else {
        error_log('[NZIP BDD] Connexion échouée : ' . $e->getMessage());
        die(json_encode([
            'success' => false,
            'message' => 'Service temporairement indisponible. Veuillez réessayer.'
        ]));
    }
}

// ============================================================
//  CLASSE Helper — Requêtes PDO simplifiées
// ============================================================

class DB
{
    private static ?PDO $instance = null;

    /** Retourne l'instance PDO globale */
    public static function getInstance(): PDO
    {
        global $pdo;
        if (self::$instance === null) {
            self::$instance = $pdo;
        }
        return self::$instance;
    }

    /**
     * SELECT — retourne tous les résultats
     * Usage : DB::select("SELECT * FROM users WHERE actif = ?", [1]);
     */
    public static function select(string $sql, array $params = []): array
    {
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * SELECT — retourne une seule ligne
     * Usage : DB::selectOne("SELECT * FROM users WHERE id = ?", [$id]);
     */
    public static function selectOne(string $sql, array $params = []): ?array
    {
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetch();
        return $result ?: null;
    }

    /**
     * SELECT — retourne une seule valeur scalaire
     * Usage : DB::scalar("SELECT COUNT(*) FROM users");
     */
    public static function scalar(string $sql, array $params = []): mixed
    {
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * INSERT — retourne l'ID inséré
     * Usage : DB::insert("INSERT INTO users (nom, email) VALUES (?, ?)", ['Ali', 'ali@nzip.cm']);
     */
    public static function insert(string $sql, array $params = []): int
    {
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
        return (int) self::getInstance()->lastInsertId();
    }

    /**
     * UPDATE / DELETE — retourne le nombre de lignes affectées
     * Usage : DB::execute("UPDATE users SET actif = ? WHERE id = ?", [0, $id]);
     */
    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::getInstance()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * INSERT simplifié depuis un tableau associatif
     * Usage : DB::insertArray('users', ['nom'=>'Ali', 'email'=>'ali@nzip.cm']);
     */
    public static function insertArray(string $table, array $data): int
    {
        $colonnes   = implode(', ', array_keys($data));
        $marqueurs  = implode(', ', array_fill(0, count($data), '?'));
        $sql = "INSERT INTO {$table} ({$colonnes}) VALUES ({$marqueurs})";
        return self::insert($sql, array_values($data));
    }

    /**
     * UPDATE simplifié depuis un tableau associatif
     * Usage : DB::updateArray('users', ['nom'=>'Ali'], 'id = ?', [3]);
     */
    public static function updateArray(string $table, array $data, string $where, array $whereParams = []): int
    {
        $set = implode(', ', array_map(fn($col) => "{$col} = ?", array_keys($data)));
        $sql = "UPDATE {$table} SET {$set} WHERE {$where}";
        return self::execute($sql, array_merge(array_values($data), $whereParams));
    }

    /**
     * Compte les lignes d'une table avec condition optionnelle
     * Usage : DB::count('users', 'actif = ?', [1]);
     */
    public static function count(string $table, string $where = '1', array $params = []): int
    {
        return (int) self::scalar("SELECT COUNT(*) FROM {$table} WHERE {$where}", $params);
    }

    /**
     * Vérifie si une valeur existe dans une table
     * Usage : DB::exists('users', 'email = ?', ['ali@nzip.cm']);
     */
    public static function exists(string $table, string $where, array $params = []): bool
    {
        return self::count($table, $where, $params) > 0;
    }

    /** Démarre une transaction */
    public static function beginTransaction(): void
    {
        self::getInstance()->beginTransaction();
    }

    /** Valide une transaction */
    public static function commit(): void
    {
        self::getInstance()->commit();
    }

    /** Annule une transaction */
    public static function rollback(): void
    {
        self::getInstance()->rollBack();
    }
}

// ============================================================
//  FONCTIONS PAGINATION
// ============================================================

/**
 * Retourne offset + total pour la pagination
 * Usage : [$offset, $total] = paginer("SELECT COUNT(*) FROM produits WHERE actif=1", [], $page);
 */
function paginer(string $countSql, array $params, int $page = 1, int $perPage = ITEMS_PER_PAGE): array
{
    $total  = (int) DB::scalar($countSql, $params);
    $page   = max(1, $page);
    $offset = ($page - 1) * $perPage;
    $pages  = (int) ceil($total / $perPage);
    return [
        'offset'   => $offset,
        'total'    => $total,
        'pages'    => $pages,
        'page'     => $page,
        'perPage'  => $perPage,
    ];
}

/**
 * Génère le HTML de la pagination Bootstrap
 * Usage : echo htmlPagination($pagination, 'index.php?page=');
 */
function htmlPagination(array $p, string $baseUrl): string
{
    if ($p['pages'] <= 1) return '';
    $html = '<nav><ul class="pagination pagination-sm mb-0">';
    // Précédent
    $disabled = $p['page'] <= 1 ? 'disabled' : '';
    $html .= "<li class=\"page-item {$disabled}\">
        <a class=\"page-link\" href=\"{$baseUrl}" . ($p['page'] - 1) . "\">
            <i class=\"bi bi-chevron-left\"></i>
        </a></li>";
    // Pages numérotées
    for ($i = 1; $i <= $p['pages']; $i++) {
        $active = $i === $p['page'] ? 'active' : '';
        $html .= "<li class=\"page-item {$active}\">
            <a class=\"page-link\" href=\"{$baseUrl}{$i}\">{$i}</a></li>";
    }
    // Suivant
    $disabled = $p['page'] >= $p['pages'] ? 'disabled' : '';
    $html .= "<li class=\"page-item {$disabled}\">
        <a class=\"page-link\" href=\"{$baseUrl}" . ($p['page'] + 1) . "\">
            <i class=\"bi bi-chevron-right\"></i>
        </a></li>";
    $html .= '</ul></nav>';
    return $html;
}
