<?php
require_once '_init.php';

// ── AJAX get achat détaillé ─────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT a.*, f.nom AS fournisseur_nom, f.telephone, f.ville,
               CONCAT(u.nom,' ',u.prenom) AS operateur
        FROM achats a
        JOIN fournisseurs f ON a.fournisseur_id = f.id
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.id = ?
    ");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) jsonErr('Achat introuvable.', 404);

    $det = $pdo->prepare("
        SELECT da.*, p.nom, p.code, p.unite
        FROM details_achat da JOIN produits p ON da.produit_id = p.id
        WHERE da.achat_id = ? ORDER BY da.id
    ");
    $det->execute([$id]);
    $row['lignes'] = $det->fetchAll();
    jsonOk('OK', ['achat' => $row]);
}

// ── Traitement POST ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // ── Valider (en attente → validé) ──────────────────────────
    if ($action === 'valider') {
        $stmt = $pdo->prepare("SELECT statut, numero FROM achats WHERE id=?");
        $stmt->execute([$id]);
        $ach = $stmt->fetch();
        if (!$ach || $ach['statut'] !== 'en attente') {
            flashErr('Seul un achat "en attente" peut être validé.');
        } else {
            $pdo->prepare("UPDATE achats SET statut='validé' WHERE id=?")->execute([$id]);
            flashOk("Achat {$ach['numero']} validé ✅ — en attente de réception.");
        }
        header('Location: reception.php');
        exit;
    }

    // ── Réceptionner (validé → réceptionné) : MAJ stock + prix ─
    if ($action === 'receptionner') {
        $stmt = $pdo->prepare("SELECT * FROM achats WHERE id=?");
        $stmt->execute([$id]);
        $ach = $stmt->fetch();

        if (!$ach || $ach['statut'] !== 'validé') {
            flashErr('Seul un achat "validé" peut être réceptionné.');
            header('Location: reception.php');
            exit;
        }

        $det = $pdo->prepare("SELECT * FROM details_achat WHERE achat_id=?");
        $det->execute([$id]);
        $lignes = $det->fetchAll();

        try {
            $pdo->beginTransaction();

            foreach ($lignes as $l) {
                $pdo->prepare("
                    INSERT INTO stocks (produit_id, quantite, depot)
                    VALUES (?, ?, 'Principal')
                    ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)
                ")->execute([$l['produit_id'], $l['quantite']]);

                $pdo->prepare("
                    INSERT INTO mouvements_stock (produit_id, type, quantite, depot_dest, reference, motif, user_id)
                    VALUES (?, 'entree', ?, 'Principal', ?, ?, ?)
                ")->execute([$l['produit_id'], $l['quantite'], $ach['numero'], 'Réception achat', $S_ID]);

                $pdo->prepare("
                    INSERT INTO historique_prix (produit_id, fournisseur_id, prix, date_prix)
                    VALUES (?, ?, ?, CURDATE())
                ")->execute([$l['produit_id'], $ach['fournisseur_id'], $l['prix_unitaire']]);
            }

            $pdo->prepare("UPDATE achats SET statut='réceptionné' WHERE id=?")->execute([$id]);
            $pdo->commit();
            flashOk("Achat {$ach['numero']} réceptionné ✅ — stock mis à jour, prix archivés.");
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur réception : ' . $e->getMessage());
        }
        header('Location: reception.php');
        exit;
    }

    // ── Renvoyer en attente (annuler une validation par erreur) ─
    if ($action === 'devaliderr') {
        $stmt = $pdo->prepare("SELECT statut FROM achats WHERE id=?");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== 'validé') {
            flashErr('Seul un achat "validé" (non réceptionné) peut repasser en attente.');
        } else {
            $pdo->prepare("UPDATE achats SET statut='en attente' WHERE id=?")->execute([$id]);
            flashOk('Achat repassé en attente de validation.');
        }
        header('Location: reception.php');
        exit;
    }
}

// ── Données : files d'attente ────────────────────────────────────
$a_valider = $pdo->query("
    SELECT a.*, f.nom AS fournisseur, COUNT(da.id) AS nb_lignes
    FROM achats a
    JOIN fournisseurs f ON a.fournisseur_id = f.id
    LEFT JOIN details_achat da ON da.achat_id = a.id
    WHERE a.statut = 'en attente'
    GROUP BY a.id ORDER BY a.date_achat ASC
")->fetchAll();

$a_receptionner = $pdo->query("
    SELECT a.*, f.nom AS fournisseur, COUNT(da.id) AS nb_lignes
    FROM achats a
    JOIN fournisseurs f ON a.fournisseur_id = f.id
    LEFT JOIN details_achat da ON da.achat_id = a.id
    WHERE a.statut = 'validé'
    GROUP BY a.id ORDER BY a.date_achat ASC
")->fetchAll();

// Réceptions récentes (historique rapide)
$recues_recemment = $pdo->query("
    SELECT a.*, f.nom AS fournisseur
    FROM achats a JOIN fournisseurs f ON a.fournisseur_id = f.id
    WHERE a.statut = 'réceptionné'
    ORDER BY a.date_achat DESC LIMIT 8
")->fetchAll();

pageOpen('Validation & réception', 'Traiter les achats en attente et réceptionner la marchandise', 'reception');
?>

<div class="page-hd">
    <div>
        <div class="page-title">📦 Validation & réception</div>
        <div class="page-sub">
            <strong style="color:#D97706"><?= count($a_valider) ?></strong> à valider &nbsp;·&nbsp;
            <strong style="color:#0284C7"><?= count($a_receptionner) ?></strong> à réceptionner
        </div>
    </div>
    <a href="achats.php" class="btn-out"><i class="bi bi-cart-check"></i> Tous les achats</a>
</div>

<div class="row g-3">

    <!-- ── COLONNE 1 : À VALIDER ── -->
    <div class="col-lg-6">
        <div class="card-n h-100">
            <div class="card-hd" style="background:#FEF3C7">
                <span><i class="bi bi-hourglass-split me-2" style="color:#D97706"></i>À valider</span>
                <span class="bw"><?= count($a_valider) ?></span>
            </div>
            <div class="card-bd p-0">
                <?php if (empty($a_valider)): ?>
                    <div style="text-align:center;padding:2.5rem;color:var(--muted);font-size:.85rem">
                        <i class="bi bi-check-circle" style="font-size:1.8rem;display:block;margin-bottom:.5rem"></i>
                        Aucun achat en attente de validation
                    </div>
                    <?php else: foreach ($a_valider as $a): ?>
                        <div style="padding:.8rem 1rem;border-bottom:1px solid #F5F0EB">
                            <div style="display:flex;justify-content:space-between;align-items:flex-start">
                                <div>
                                    <code style="font-size:.75rem"><?= e($a['numero']) ?></code>
                                    <div style="font-weight:500;font-size:.86rem;margin-top:2px"><?= e($a['fournisseur']) ?></div>
                                    <div style="font-size:.74rem;color:var(--muted)">
                                        <?= fdate($a['date_achat']) ?> · <?= $a['nb_lignes'] ?> article(s) ·
                                        <strong style="color:var(--ach)"><?= fmtMontant($a['montant_ttc']) ?></strong>
                                    </div>
                                </div>
                                <div class="d-flex gap-1">
                                    <button class="btn btn-sm btn-outline-secondary py-0" title="Voir détail" onclick="voirDetail(<?= $a['id'] ?>)">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Valider l\'achat <?= e($a['numero']) ?> ?')">
                                        <input type="hidden" name="action" value="valider">
                                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                        <button class="btn btn-sm btn-success py-0" title="Valider"><i class="bi bi-check-lg"></i> Valider</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                <?php endforeach;
                endif; ?>
            </div>
        </div>
    </div>

    <!-- ── COLONNE 2 : À RÉCEPTIONNER ── -->
    <div class="col-lg-6">
        <div class="card-n h-100">
            <div class="card-hd" style="background:#EFF6FF">
                <span><i class="bi bi-box-seam me-2" style="color:#0284C7"></i>À réceptionner</span>
                <span class="bi2"><?= count($a_receptionner) ?></span>
            </div>
            <div class="card-bd p-0">
                <?php if (empty($a_receptionner)): ?>
                    <div style="text-align:center;padding:2.5rem;color:var(--muted);font-size:.85rem">
                        <i class="bi bi-inbox" style="font-size:1.8rem;display:block;margin-bottom:.5rem"></i>
                        Aucun achat validé en attente de réception
                    </div>
                    <?php else: foreach ($a_receptionner as $a): ?>
                        <div style="padding:.8rem 1rem;border-bottom:1px solid #F5F0EB">
                            <div style="display:flex;justify-content:space-between;align-items:flex-start">
                                <div>
                                    <code style="font-size:.75rem"><?= e($a['numero']) ?></code>
                                    <div style="font-weight:500;font-size:.86rem;margin-top:2px"><?= e($a['fournisseur']) ?></div>
                                    <div style="font-size:.74rem;color:var(--muted)">
                                        <?= fdate($a['date_achat']) ?> · <?= $a['nb_lignes'] ?> article(s) ·
                                        <strong style="color:var(--ach)"><?= fmtMontant($a['montant_ttc']) ?></strong>
                                    </div>
                                </div>
                                <div class="d-flex gap-1">
                                    <button class="btn btn-sm btn-outline-secondary py-0" title="Voir / imprimer bon" onclick="voirDetail(<?= $a['id'] ?>, true)">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Confirmer la réception de <?= e($a['numero']) ?> ? Le stock sera mis à jour.')">
                                        <input type="hidden" name="action" value="receptionner">
                                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                        <button class="btn btn-sm btn-primary py-0" title="Réceptionner"><i class="bi bi-box-arrow-in-down"></i> Réceptionner</button>
                                    </form>
                                    <form method="POST" style="display:inline" onsubmit="return confirm('Renvoyer cet achat en attente de validation ?')">
                                        <input type="hidden" name="action" value="devaliderr">
                                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                        <button class="btn btn-sm btn-outline-secondary py-0" title="Renvoyer en attente"><i class="bi bi-arrow-counterclockwise"></i></button>
                                    </form>
                                </div>
                            </div>
                        </div>
                <?php endforeach;
                endif; ?>
            </div>
        </div>
    </div>

</div>

<!-- ── Réceptions récentes ── -->
<div class="card-n mt-3">
    <div class="card-hd"><span><i class="bi bi-clock-history me-2"></i>Réceptions récentes</span></div>
    <div class="card-bd p-0">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>N°</th>
                    <th>Fournisseur</th>
                    <th>Date</th>
                    <th>Montant TTC</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recues_recemment as $r): ?>
                    <tr>
                        <td><code style="font-size:.75rem"><?= e($r['numero']) ?></code></td>
                        <td style="font-size:.84rem"><?= e($r['fournisseur']) ?></td>
                        <td style="font-size:.78rem"><?= fdate($r['date_achat']) ?></td>
                        <td><strong style="color:var(--ach)"><?= fmtMontant($r['montant_ttc']) ?></strong></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ══ MODAL DÉTAIL / BON DE RÉCEPTION ══ -->
<div class="modal fade" id="modalDetail" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ach-light)">
                <h5 class="modal-title" id="detailTitre">Détail de l'achat</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0" id="detailBody">
                <div class="text-center py-4">
                    <div class="spinner-border spinner-border-sm text-secondary"></div>
                </div>
            </div>
            <div class="modal-footer" id="detailFooter"></div>
        </div>
    </div>
</div>

<script>
    function voirDetail(id, permettreImpression = false) {
        document.getElementById('detailTitre').textContent = 'Chargement…';
        document.getElementById('detailBody').innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
        document.getElementById('detailFooter').innerHTML = '';
        new bootstrap.Modal(document.getElementById('modalDetail')).show();

        fetch('reception.php?ajax=get&id=' + id, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(r => r.json()).then(d => {
                if (!d.success) {
                    toastErr(d.message);
                    return;
                }
                const a = d.achat;
                document.getElementById('detailTitre').textContent = '📦 ' + a.numero + ' — ' + a.fournisseur_nom;

                let lignesHtml = '';
                a.lignes.forEach(l => {
                    lignesHtml += `<tr>
                <td>${l.code}</td>
                <td>${l.nom}</td>
                <td style="text-align:center">${parseFloat(l.quantite)} ${l.unite}</td>
                <td style="text-align:right">${fmtFCFA(l.prix_unitaire)}</td>
                <td style="text-align:right;font-weight:600">${fmtFCFA(l.montant)}</td>
            </tr>`;
                });

                document.getElementById('detailBody').innerHTML = `
            <div id="bonReception" style="padding:1.2rem">
                <div style="display:flex;justify-content:space-between;font-size:.83rem;margin-bottom:1rem">
                    <div>
                        <strong>Fournisseur :</strong> ${a.fournisseur_nom}<br>
                        ${a.ville ? '<span style="color:#9A7B6A">' + a.ville + '</span><br>' : ''}
                        ${a.telephone ? '<span style="color:#9A7B6A">' + a.telephone + '</span>' : ''}
                    </div>
                    <div style="text-align:right">
                        <strong>Date :</strong> ${a.date_achat}<br>
                        <strong>Statut :</strong> ${a.statut}<br>
                        <strong>Saisi par :</strong> ${a.operateur || '—'}
                    </div>
                </div>
                <table class="table table-sm mb-0">
                    <thead class="table-light">
                        <tr><th>Code</th><th>Produit</th><th>Qté</th><th>Prix unit.</th><th>Montant</th></tr>
                    </thead>
                    <tbody>${lignesHtml}</tbody>
                    <tfoot>
                        <tr><td colspan="4" style="text-align:right;font-weight:600">Total HT</td><td style="text-align:right">${fmtFCFA(a.montant_ht)}</td></tr>
                        <tr><td colspan="4" style="text-align:right;font-weight:600">TVA (${a.tva}%)</td><td style="text-align:right">${fmtFCFA(a.montant_ttc - a.montant_ht)}</td></tr>
                        <tr style="background:#CCFBF1"><td colspan="4" style="text-align:right;font-weight:700">TOTAL TTC</td><td style="text-align:right;font-weight:700">${fmtFCFA(a.montant_ttc)}</td></tr>
                    </tfoot>
                </table>
            </div>
        `;

                document.getElementById('detailFooter').innerHTML = permettreImpression ?
                    '<button type="button" class="btn-ach" onclick="imprimerBon()"><i class="bi bi-printer me-1"></i> Imprimer le bon de réception</button>' :
                    '';
            });
    }

    function imprimerBon() {
        const contenu = document.getElementById('bonReception').innerHTML;
        const w = window.open('', '_blank');
        w.document.write('<html><head><title>Bon de réception</title><style>body{font-family:sans-serif;margin:2rem}table{width:100%;border-collapse:collapse}th,td{padding:.4rem .6rem;border-bottom:1px solid #eee}</style></head><body>');
        w.document.write('<h3>Bon de réception — NZIP INDUSTRY GC</h3>');
        w.document.write(contenu);
        w.document.write('<br><button onclick="window.print()" style="background:#0F766E;color:#fff;border:none;padding:.5rem 1.5rem;border-radius:6px;cursor:pointer">🖨️ Imprimer</button>');
        w.document.write('</body></html>');
        w.document.close();
    }
</script>

<?php pageClose(); ?>