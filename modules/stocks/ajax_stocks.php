<?php
// ============================================================
//  NZIP INDUSTRY GC — AJAX Handler Module Stocks
//  Fichier : modules/stocks/ajax_stocks.php
//  Toutes les requêtes AJAX du module stocks passent ici
// ============================================================

require_once '_init.php';

// Vérifier que c'est bien une requête AJAX
if (empty($_SERVER['HTTP_X_REQUESTED_WITH']) ||
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) !== 'xmlhttprequest') {
    jsonErr('Accès direct interdit.', 403);
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// ============================================================
//  ROUTER DES ACTIONS
// ============================================================
switch ($action) {

    // ── GET : Récupérer un produit ──────────────────────────
    case 'get_produit':
        $id   = (int)($_GET['id'] ?? 0);
        $prod = $pdo->prepare("
            SELECT p.*, c.nom AS cat_nom
            FROM produits p
            LEFT JOIN categories c ON p.categorie_id = c.id
            WHERE p.id = ?
        ");
        $prod->execute([$id]);
        $row = $prod->fetch();
        if (!$row) jsonErr('Produit introuvable.', 404);
        jsonOk('OK', ['produit' => $row]);
        break;

    // ── GET : Récupérer stock par dépôt ────────────────────
    case 'get_stock':
        $pid   = (int)($_GET['produit_id'] ?? 0);
        $depot = trim($_GET['depot'] ?? '');
        if ($pid === 0) jsonErr('produit_id requis.');
        $stmt  = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
        $stmt->execute([$pid, $depot ?: 'Principal']);
        $row   = $stmt->fetch();
        jsonOk('OK', ['quantite' => $row ? (float)$row['quantite'] : 0]);
        break;

    // ── GET : Stocks de tous les dépôts pour un produit ────
    case 'get_stocks_depots':
        $pid   = (int)($_GET['produit_id'] ?? 0);
        if ($pid === 0) jsonErr('produit_id requis.');
        $stmt  = $pdo->prepare("SELECT depot, quantite FROM stocks WHERE produit_id=? ORDER BY depot");
        $stmt->execute([$pid]);
        $rows  = $stmt->fetchAll();
        $depots = [];
        foreach ($rows as $r) $depots[$r['depot']] = (float)$r['quantite'];
        jsonOk('OK', ['stocks' => $depots]);
        break;

    // ── GET : Recherche produits (autocomplete) ─────────────
    case 'search_produits':
        $q     = trim($_GET['q'] ?? '');
        $depot = trim($_GET['depot'] ?? '');
        if (strlen($q) < 2) jsonOk('OK', ['produits' => []]);
        $sql   = "
            SELECT p.id, p.code, p.nom, p.unite, p.prix_unitaire,
                   c.nom AS categorie,
                   COALESCE(SUM(s.quantite),0) AS stock_total
            FROM produits p
            LEFT JOIN categories c ON p.categorie_id = c.id
            LEFT JOIN stocks s ON s.produit_id = p.id
            WHERE p.actif = 1
            AND (p.nom LIKE ? OR p.code LIKE ?)
            GROUP BY p.id
            ORDER BY p.nom
            LIMIT 10
        ";
        $like  = '%' . $q . '%';
        $stmt  = $pdo->prepare($sql);
        $stmt->execute([$like, $like]);
        jsonOk('OK', ['produits' => $stmt->fetchAll()]);
        break;

    // ── GET : Liste produits (avec stock) ──────────────────
    case 'list_produits':
        $cat   = (int)($_GET['categorie_id'] ?? 0);
        $sql   = "
            SELECT p.id, p.code, p.nom, p.unite, p.seuil_alerte, p.prix_unitaire,
                   c.nom AS categorie,
                   COALESCE(SUM(s.quantite),0) AS stock_total
            FROM produits p
            LEFT JOIN categories c ON p.categorie_id = c.id
            LEFT JOIN stocks s ON s.produit_id = p.id
            WHERE p.actif = 1
        ";
        $params = [];
        if ($cat) { $sql .= " AND p.categorie_id=?"; $params[] = $cat; }
        $sql .= " GROUP BY p.id ORDER BY p.nom";
        $stmt  = $pdo->prepare($sql);
        $stmt->execute($params);
        jsonOk('OK', ['produits' => $stmt->fetchAll()]);
        break;

    // ── GET : Liste catégories ──────────────────────────────
    case 'list_categories':
        $rows = $pdo->query("SELECT id, nom, type FROM categories ORDER BY nom")->fetchAll();
        jsonOk('OK', ['categories' => $rows]);
        break;

    // ── GET : Statistiques dashboard stocks ────────────────
    case 'stats':
        $stats = [
            'total_produits'   => (int)$pdo->query("SELECT COUNT(*) FROM produits WHERE actif=1")->fetchColumn(),
            'total_categories' => (int)$pdo->query("SELECT COUNT(*) FROM categories")->fetchColumn(),
            'nb_alertes'       => (int)$pdo->query("SELECT COUNT(*) FROM stocks s JOIN produits p ON s.produit_id=p.id WHERE s.quantite<=p.seuil_alerte AND p.actif=1")->fetchColumn(),
            'nb_ruptures'      => (int)$pdo->query("SELECT COUNT(*) FROM stocks WHERE quantite<=0")->fetchColumn(),
            'valeur_totale'    => (float)$pdo->query("SELECT COALESCE(SUM(s.quantite*p.prix_unitaire),0) FROM stocks s JOIN produits p ON s.produit_id=p.id")->fetchColumn(),
            'mouvements_today' => (int)$pdo->query("SELECT COUNT(*) FROM mouvements_stock WHERE DATE(date_mouv)=CURDATE()")->fetchColumn(),
        ];
        jsonOk('OK', ['stats' => $stats]);
        break;

    // ── GET : Historique mouvements d'un produit ───────────
    case 'mouvements_produit':
        $pid   = (int)($_GET['produit_id'] ?? 0);
        $limit = (int)($_GET['limit'] ?? 10);
        if ($pid === 0) jsonErr('produit_id requis.');
        $stmt  = $pdo->prepare("
            SELECT ms.type, ms.quantite, ms.depot_source, ms.depot_dest,
                   ms.motif, ms.date_mouv,
                   CONCAT(u.nom,' ',u.prenom) AS operateur
            FROM mouvements_stock ms
            LEFT JOIN users u ON ms.user_id = u.id
            WHERE ms.produit_id = ?
            ORDER BY ms.date_mouv DESC
            LIMIT ?
        ");
        $stmt->execute([$pid, $limit]);
        jsonOk('OK', ['mouvements' => $stmt->fetchAll()]);
        break;

    // ── POST : Supprimer un produit ────────────────────────
    case 'supprimer_produit':
        $id = (int)($_POST['id'] ?? 0);
        if ($id === 0) jsonErr('ID manquant.');

        // Vérifier si des mouvements existent
        $nb = (int)$pdo->prepare("SELECT COUNT(*) FROM mouvements_stock WHERE produit_id=?")
                ->execute([$id]) ? $pdo->prepare("SELECT COUNT(*) FROM mouvements_stock WHERE produit_id=?")->execute([$id]) && $pdo->query("SELECT COUNT(*) FROM mouvements_stock WHERE produit_id=$id")->fetchColumn() : 0;

        // Soft delete (désactivation) si mouvements existants
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM mouvements_stock WHERE produit_id=?");
        $stmt->execute([$id]);
        $nb_mvt = (int)$stmt->fetchColumn();

        if ($nb_mvt > 0) {
            $pdo->prepare("UPDATE produits SET actif=0 WHERE id=?")->execute([$id]);
            jsonOk('Produit désactivé (historique conservé).');
        } else {
            $pdo->prepare("DELETE FROM stocks WHERE produit_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM produits WHERE id=?")->execute([$id]);
            jsonOk('Produit supprimé définitivement.');
        }
        break;

    // ── POST : Supprimer une catégorie ─────────────────────
    case 'supprimer_categorie':
        $id = (int)($_POST['id'] ?? 0);
        if ($id === 0) jsonErr('ID manquant.');
        $nb = (int)$pdo->prepare("SELECT COUNT(*) FROM produits WHERE categorie_id=?")
                ->execute([$id]) ? $pdo->query("SELECT COUNT(*) FROM produits WHERE categorie_id=$id")->fetchColumn() : 0;

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM produits WHERE categorie_id=?");
        $stmt->execute([$id]);
        if ((int)$stmt->fetchColumn() > 0) {
            jsonErr('Impossible : des produits utilisent cette catégorie.');
        }
        $pdo->prepare("DELETE FROM categories WHERE id=?")->execute([$id]);
        jsonOk('Catégorie supprimée.');
        break;

    // ── POST : Ajout rapide mouvement (entrée/sortie) ──────
    case 'mouvement_rapide':
        $pid      = (int)($_POST['produit_id']  ?? 0);
        $type     = $_POST['type']              ?? '';
        $quantite = (float)($_POST['quantite']  ?? 0);
        $depot    = trim($_POST['depot']        ?? 'Principal');
        $motif    = trim($_POST['motif']        ?? '');

        if ($pid === 0 || $quantite <= 0) jsonErr('Données invalides.');
        if (!in_array($type, ['entree','sortie','ajustement'])) jsonErr('Type invalide.');

        if ($type === 'sortie') {
            $s = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
            $s->execute([$pid, $depot]);
            $row = $s->fetch();
            if (!$row || (float)$row['quantite'] < $quantite) {
                jsonErr('Stock insuffisant. Disponible : ' . ($row ? fmt($row['quantite'],3) : '0'));
            }
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO mouvements_stock (produit_id,type,quantite,depot_dest,depot_source,motif,user_id,date_mouv) VALUES (?,?,?,?,?,?,?,NOW())")
                ->execute([
                    $pid, $type, $quantite,
                    $type==='entree' ? $depot : null,
                    $type==='sortie' ? $depot : null,
                    $motif, $S_ID
                ]);

            $d = $pdo->prepare("SELECT id FROM stocks WHERE produit_id=? AND depot=?");
            $d->execute([$pid, $depot]);
            if ($d->fetch()) {
                $op = $type === 'sortie' ? '-' : '+';
                $pdo->prepare("UPDATE stocks SET quantite=quantite{$op}? WHERE produit_id=? AND depot=?")
                    ->execute([$quantite, $pid, $depot]);
            } else {
                $pdo->prepare("INSERT INTO stocks (produit_id,quantite,depot) VALUES (?,?,?)")
                    ->execute([$pid, $type==='sortie' ? -$quantite : $quantite, $depot]);
            }
            $pdo->commit();

            // Retourner le nouveau stock
            $ns = $pdo->prepare("SELECT quantite FROM stocks WHERE produit_id=? AND depot=?");
            $ns->execute([$pid, $depot]);
            $nouveau = (float)($ns->fetch()['quantite'] ?? 0);
            jsonOk('Mouvement enregistré.', ['nouveau_stock' => $nouveau]);
        } catch (Exception $e) {
            $pdo->rollBack();
            jsonErr('Erreur : ' . $e->getMessage());
        }
        break;

    // ── GET : Export CSV mouvements ────────────────────────
    case 'export_csv':
        $date_d = $_GET['date_d'] ?? date('Y-m-01');
        $date_f = $_GET['date_f'] ?? date('Y-m-d');

        $stmt = $pdo->prepare("
            SELECT DATE(ms.date_mouv) AS date, ms.type, p.code, p.nom AS produit,
                   ms.quantite, p.unite, ms.depot_source, ms.depot_dest,
                   ms.reference, ms.motif,
                   CONCAT(u.nom,' ',u.prenom) AS operateur
            FROM mouvements_stock ms
            JOIN produits p ON ms.produit_id = p.id
            LEFT JOIN users u ON ms.user_id = u.id
            WHERE DATE(ms.date_mouv) BETWEEN ? AND ?
            ORDER BY ms.date_mouv DESC
        ");
        $stmt->execute([$date_d, $date_f]);
        $rows = $stmt->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="mouvements_' . date('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8
        fputcsv($out, ['Date','Type','Code','Produit','Quantité','Unité','Dépôt Source','Dépôt Dest','Référence','Motif','Opérateur'], ';');
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['date'], $r['type'], $r['code'], $r['produit'],
                $r['quantite'], $r['unite'], $r['depot_source']??'',
                $r['depot_dest']??'', $r['reference']??'',
                $r['motif']??'', $r['operateur']??'Système'
            ], ';');
        }
        fclose($out);
        exit;

    // ── Action inconnue ────────────────────────────────────
    default:
        jsonErr("Action « $action » inconnue.", 400);
        break;
}
