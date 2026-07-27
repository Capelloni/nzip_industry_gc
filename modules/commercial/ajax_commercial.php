<?php
// ============================================================
//  NZIP INDUSTRY GC — AJAX Handler Module Commercial
//  Fichier : modules/commercial/ajax_commercial.php
// ============================================================
require_once '_init.php';

// Vérifier requête AJAX
if (empty($_SERVER['HTTP_X_REQUESTED_WITH']) ||
    strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) !== 'xmlhttprequest') {
    jsonErr('Accès direct interdit.', 403);
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {

    // ── GET : Récupérer un client ─────────────────────────────
    case 'get_client':
        $id   = (int)($_GET['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE id=?");
        $stmt->execute([$id]);
        $row  = $stmt->fetch();
        if (!$row) jsonErr('Client introuvable.', 404);
        // Statistiques client
        $stats = $pdo->prepare("
            SELECT COUNT(*) AS nb_ventes,
                   COALESCE(SUM(montant_ttc),0)  AS total_achats,
                   COALESCE(SUM(montant_paye),0)  AS total_paye,
                   MAX(date_vente)                AS derniere_vente
            FROM ventes WHERE client_id=? AND statut_paiement!='annulé'
        ");
        $stats->execute([$id]);
        $row['stats'] = $stats->fetch();
        jsonOk('OK', ['client' => $row]);
        break;

    // ── GET : Recherche clients (autocomplete) ────────────────
    case 'search_clients':
        $q = trim($_GET['q'] ?? '');
        if (strlen($q) < 2) jsonOk('OK', ['clients' => []]);
        $like = "%$q%";
        $stmt = $pdo->prepare("
            SELECT id, code, nom, telephone, ville,
                   COALESCE((SELECT SUM(montant_ttc-montant_paye) FROM ventes WHERE client_id=c.id AND statut_paiement!='annulé'),0) AS solde
            FROM clients c
            WHERE actif=1 AND (nom LIKE ? OR code LIKE ? OR telephone LIKE ?)
            ORDER BY nom LIMIT 10
        ");
        $stmt->execute([$like, $like, $like]);
        jsonOk('OK', ['clients' => $stmt->fetchAll()]);
        break;

    // ── GET : Liste clients actifs ────────────────────────────
    case 'list_clients':
        $rows = $pdo->query("SELECT id, code, nom, telephone, ville FROM clients WHERE actif=1 ORDER BY nom")->fetchAll();
        jsonOk('OK', ['clients' => $rows]);
        break;

    // ── GET : Récupérer une vente avec détails ────────────────
    case 'get_vente':
        $id   = (int)($_GET['id'] ?? 0);
        $stmt = $pdo->prepare("
            SELECT v.*, c.nom AS client, c.telephone, c.ville
            FROM ventes v JOIN clients c ON v.client_id=c.id WHERE v.id=?
        ");
        $stmt->execute([$id]);
        $vente = $stmt->fetch();
        if (!$vente) jsonErr('Vente introuvable.', 404);
        $det = $pdo->prepare("SELECT dv.*, p.nom, p.code, p.unite FROM details_vente dv JOIN produits p ON dv.produit_id=p.id WHERE dv.vente_id=?");
        $det->execute([$id]);
        $vente['details'] = $det->fetchAll();
        jsonOk('OK', ['vente' => $vente]);
        break;

    // ── GET : Récupérer un devis avec lignes ──────────────────
    case 'get_devis':
        $id   = (int)($_GET['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT d.*, c.nom AS client FROM devis d JOIN clients c ON d.client_id=c.id WHERE d.id=?");
        $stmt->execute([$id]);
        $dev  = $stmt->fetch();
        if (!$dev) jsonErr('Devis introuvable.', 404);
        $det  = $pdo->prepare("SELECT dd.*, p.nom, p.code, p.unite FROM details_devis dd JOIN produits p ON dd.produit_id=p.id WHERE dd.devis_id=?");
        $det->execute([$id]);
        $dev['lignes'] = $det->fetchAll();
        jsonOk('OK', ['devis' => $dev]);
        break;

    // ── GET : Statistiques dashboard commercial ───────────────
    case 'stats':
        $mois = $_GET['mois'] ?? date('Y-m');
        $stats = [
            'ca_mois'        => (float)$pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=? AND statut_paiement!='annulé'")->execute([$mois]) ? $pdo->query("SELECT COALESCE(SUM(montant_ttc),0) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')='$mois' AND statut_paiement!='annulé'")->fetchColumn() : 0,
            'nb_ventes'      => (int)$pdo->query("SELECT COUNT(*) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')='$mois'")->fetchColumn(),
            'nb_impayes'     => (int)$pdo->query("SELECT COUNT(*) FROM ventes WHERE statut_paiement='non payé'")->fetchColumn(),
            'mt_impayes'     => (float)$pdo->query("SELECT COALESCE(SUM(montant_ttc-montant_paye),0) FROM ventes WHERE statut_paiement IN ('non payé','partiel')")->fetchColumn(),
            'nb_clients'     => (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE actif=1")->fetchColumn(),
            'nb_devis_att'   => (int)$pdo->query("SELECT COUNT(*) FROM devis WHERE statut IN ('brouillon','envoyé')")->fetchColumn(),
            'nb_bl_prep'     => (int)$pdo->query("SELECT COUNT(*) FROM bons_livraison WHERE statut='préparé'")->fetchColumn(),
        ];
        // Fix pour ca_mois
        $s2 = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM ventes WHERE DATE_FORMAT(date_vente,'%Y-%m')=? AND statut_paiement!='annulé'");
        $s2->execute([$mois]);
        $stats['ca_mois'] = (float)$s2->fetchColumn();
        jsonOk('OK', ['stats' => $stats]);
        break;

    // ── GET : Historique ventes d'un client ───────────────────
    case 'historique_client':
        $id    = (int)($_GET['id']    ?? 0);
        $limit = (int)($_GET['limit'] ?? 10);
        if ($id === 0) jsonErr('client_id requis.');
        $stmt  = $pdo->prepare("
            SELECT v.numero, v.date_vente, v.montant_ttc,
                   v.montant_paye, v.statut_paiement,
                   COUNT(dv.id) AS nb_articles
            FROM ventes v
            LEFT JOIN details_vente dv ON dv.vente_id=v.id
            WHERE v.client_id=?
            GROUP BY v.id
            ORDER BY v.date_vente DESC
            LIMIT ?
        ");
        $stmt->execute([$id, $limit]);
        jsonOk('OK', ['ventes' => $stmt->fetchAll()]);
        break;

    // ── GET : Produits disponibles pour vente ─────────────────
    case 'list_produits_vente':
        $rows = $pdo->query("
            SELECT p.id, p.code, p.nom, p.unite, p.prix_unitaire,
                   COALESCE(SUM(s.quantite),0) AS stock
            FROM produits p
            LEFT JOIN stocks s ON s.produit_id=p.id AND s.depot='Principal'
            WHERE p.actif=1
            GROUP BY p.id
            ORDER BY p.nom
        ")->fetchAll();
        jsonOk('OK', ['produits' => $rows]);
        break;

    // ── GET : Ventes sans BL ──────────────────────────────────
    case 'ventes_sans_bl':
        $rows = $pdo->query("
            SELECT v.id, v.numero, v.date_vente, v.montant_ttc, c.nom AS client
            FROM ventes v
            JOIN clients c ON v.client_id=c.id
            LEFT JOIN bons_livraison bl ON bl.vente_id=v.id
            WHERE bl.id IS NULL AND v.statut_paiement!='annulé'
            ORDER BY v.date_vente DESC LIMIT 30
        ")->fetchAll();
        jsonOk('OK', ['ventes' => $rows]);
        break;

    // ── GET : Export CSV ventes ───────────────────────────────
    case 'export_csv':
        $date_d = $_GET['date_d'] ?? date('Y-m-01');
        $date_f = $_GET['date_f'] ?? date('Y-m-d');
        $stmt   = $pdo->prepare("
            SELECT v.numero, v.date_vente, c.nom AS client, c.telephone, c.ville,
                   v.montant_ht, v.tva, v.montant_ttc, v.montant_paye,
                   v.statut_paiement, v.mode_paiement
            FROM ventes v JOIN clients c ON v.client_id=c.id
            WHERE v.date_vente BETWEEN ? AND ?
            ORDER BY v.date_vente DESC
        ");
        $stmt->execute([$date_d, $date_f]);
        $rows = $stmt->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="ventes_'.date('Ymd').'.csv"');
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
        fputcsv($out, ['N° Vente','Date','Client','Téléphone','Ville','HT','TVA','TTC','Payé','Reste','Statut','Mode'], ';');
        foreach ($rows as $r) {
            fputcsv($out, [
                $r['numero'], $r['date_vente'], $r['client'],
                $r['telephone'], $r['ville'],
                $r['montant_ht'], $r['tva'], $r['montant_ttc'],
                $r['montant_paye'],
                max(0, $r['montant_ttc'] - $r['montant_paye']),
                $r['statut_paiement'], $r['mode_paiement']
            ], ';');
        }
        fclose($out);
        exit;

    // ── POST : Supprimer client ───────────────────────────────
    case 'supprimer_client':
        $id = (int)($_POST['id'] ?? 0);
        if ($id === 0) jsonErr('ID manquant.');
        $nb = (int)$pdo->query("SELECT COUNT(*) FROM ventes WHERE client_id=$id")->fetchColumn();
        if ($nb > 0) jsonErr("Impossible : $nb vente(s) liée(s) à ce client.");
        $pdo->prepare("DELETE FROM clients WHERE id=?")->execute([$id]);
        jsonOk('Client supprimé.');
        break;

    // ── POST : Changer statut devis ───────────────────────────
    case 'statut_devis':
        $id     = (int)($_POST['id']     ?? 0);
        $statut = $_POST['statut']       ?? '';
        $ok     = ['brouillon','envoyé','accepté','refusé','expiré'];
        if ($id===0 || !in_array($statut, $ok)) jsonErr('Paramètres invalides.');
        $pdo->prepare("UPDATE devis SET statut=? WHERE id=?")->execute([$statut, $id]);
        jsonOk("Devis mis à jour : $statut.");
        break;

    // ── POST : Changer statut BL ──────────────────────────────
    case 'statut_bl':
        $id     = (int)($_POST['id']  ?? 0);
        $statut = $_POST['statut']    ?? '';
        $ok     = ['préparé','expédié','livré'];
        if ($id===0 || !in_array($statut, $ok)) jsonErr('Paramètres invalides.');
        $pdo->prepare("UPDATE bons_livraison SET statut=? WHERE id=?")->execute([$statut, $id]);
        jsonOk("BL mis à jour : $statut.");
        break;

    // ── POST : Annuler vente ──────────────────────────────────
    case 'annuler_vente':
        $id = (int)($_POST['id'] ?? 0);
        if ($id === 0) jsonErr('ID manquant.');
        $stmt = $pdo->prepare("SELECT statut_paiement FROM ventes WHERE id=?");
        $stmt->execute([$id]);
        $v = $stmt->fetch();
        if (!$v) jsonErr('Vente introuvable.');
        if ($v['statut_paiement'] !== 'non payé') jsonErr('Seule une vente impayée peut être annulée.');
        $pdo->prepare("UPDATE ventes SET statut_paiement='annulé' WHERE id=?")->execute([$id]);
        jsonOk('Vente annulée.');
        break;

    default:
        jsonErr("Action « $action » inconnue.", 400);
        break;
}
