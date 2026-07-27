<?php
require_once '_init.php';

// ── AJAX get achat (avec ses lignes) ───────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT a.*, f.nom AS fournisseur_nom FROM achats a JOIN fournisseurs f ON a.fournisseur_id=f.id WHERE a.id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Achat introuvable.', 404);
    $det = $pdo->prepare("SELECT da.*, p.nom, p.code, p.unite FROM details_achat da JOIN produits p ON da.produit_id=p.id WHERE da.achat_id=? ORDER BY da.id");
    $det->execute([$id]);
    $row['lignes'] = $det->fetchAll();
    jsonOk('OK', ['achat' => $row]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // ── Créer / Modifier un achat ─────────────────────────────
    if (in_array($action, ['creer', 'modifier'])) {
        $fournisseur_id = (int)($_POST['fournisseur_id'] ?? 0);
        $date_achat     = $_POST['date_achat']           ?? date('Y-m-d');
        $tva_taux       = (float)($_POST['tva']          ?? 19.25);
        $prod_ids       = $_POST['prod_id']              ?? [];
        $quantites      = $_POST['quantite']             ?? [];
        $prix           = $_POST['prix_unitaire']        ?? [];

        if ($fournisseur_id === 0 || empty($prod_ids)) {
            flashErr('Fournisseur et articles obligatoires.');
            header('Location: achats.php');
            exit;
        }

        // On ne peut modifier un achat que s'il est encore "en attente"
        if ($action === 'modifier') {
            $stmt = $pdo->prepare("SELECT statut FROM achats WHERE id=?");
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() !== 'en attente') {
                flashErr('Seul un achat "en attente" peut être modifié.');
                header('Location: achats.php');
                exit;
            }
        }

        // Calcul des lignes
        $montant_ht = 0;
        $lignes = [];
        foreach ($prod_ids as $i => $pid) {
            $pid = (int)$pid;
            $qte = (float)str_replace(',', '.', $quantites[$i] ?? 0);
            $pu  = (float)str_replace(',', '.', $prix[$i]      ?? 0);
            if ($pid > 0 && $qte > 0 && $pu > 0) {
                $mt = round($qte * $pu, 2);
                $montant_ht += $mt;
                $lignes[] = ['pid' => $pid, 'qte' => $qte, 'pu' => $pu];
            }
        }
        if (empty($lignes)) {
            flashErr('Aucun article valide.');
            header('Location: achats.php');
            exit;
        }

        $tva_mt = round($montant_ht * $tva_taux / 100, 2);
        $ttc    = $montant_ht + $tva_mt;

        try {
            $pdo->beginTransaction();

            if ($action === 'creer') {
                $numero = getNextNumeroAchat($pdo);
                $pdo->prepare("INSERT INTO achats (numero,fournisseur_id,date_achat,montant_ht,tva,montant_ttc,statut,user_id) VALUES (?,?,?,?,?,?,'en attente',?)")
                    ->execute([$numero, $fournisseur_id, $date_achat, $montant_ht, $tva_taux, $ttc, $S_ID]);
                $id  = (int)$pdo->lastInsertId();
                $msg = "Achat $numero créé (en attente de validation).";
            } else {
                $pdo->prepare("UPDATE achats SET fournisseur_id=?,date_achat=?,montant_ht=?,tva=?,montant_ttc=? WHERE id=?")
                    ->execute([$fournisseur_id, $date_achat, $montant_ht, $tva_taux, $ttc, $id]);
                $pdo->prepare("DELETE FROM details_achat WHERE achat_id=?")->execute([$id]);
                $msg = "Achat mis à jour.";
            }

            $stmtL = $pdo->prepare("INSERT INTO details_achat (achat_id,produit_id,quantite,prix_unitaire) VALUES (?,?,?,?)");
            foreach ($lignes as $l) {
                $stmtL->execute([$id, $l['pid'], $l['qte'], $l['pu']]);
            }

            $pdo->commit();
            flashOk($msg);
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur : ' . $e->getMessage());
        }
        header('Location: achats.php');
        exit;
    }

    // ── Valider un achat (en attente → validé) ────────────────
    if ($action === 'valider') {
        $stmt = $pdo->prepare("SELECT statut FROM achats WHERE id=?");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== 'en attente') {
            flashErr('Seul un achat "en attente" peut être validé.');
        } else {
            $pdo->prepare("UPDATE achats SET statut='validé' WHERE id=?")->execute([$id]);
            flashOk('Achat validé ✅ — prêt pour réception.');
        }
        header('Location: achats.php');
        exit;
    }

    // ── Réceptionner un achat (validé → réceptionné) ──────────
    // Met à jour le stock, l'historique des prix, et le statut
    if ($action === 'receptionner') {
        $stmt = $pdo->prepare("SELECT * FROM achats WHERE id=?");
        $stmt->execute([$id]);
        $ach = $stmt->fetch();

        if (!$ach || $ach['statut'] !== 'validé') {
            flashErr('Seul un achat "validé" peut être réceptionné.');
            header('Location: achats.php');
            exit;
        }

        $det = $pdo->prepare("SELECT * FROM details_achat WHERE achat_id=?");
        $det->execute([$id]);
        $lignes = $det->fetchAll();

        try {
            $pdo->beginTransaction();

            foreach ($lignes as $l) {
                // Entrée en stock (dépôt Principal)
                $pdo->prepare("
                    INSERT INTO stocks (produit_id, quantite, depot)
                    VALUES (?, ?, 'Principal')
                    ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)
                ")->execute([$l['produit_id'], $l['quantite']]);

                // Mouvement de stock
                $pdo->prepare("
                    INSERT INTO mouvements_stock (produit_id, type, quantite, depot_dest, reference, motif, user_id)
                    VALUES (?, 'entree', ?, 'Principal', ?, ?, ?)
                ")->execute([$l['produit_id'], $l['quantite'], $ach['numero'], 'Réception achat', $S_ID]);

                // Historique des prix
                $pdo->prepare("
                    INSERT INTO historique_prix (produit_id, fournisseur_id, prix, date_prix)
                    VALUES (?, ?, ?, CURDATE())
                ")->execute([$l['produit_id'], $ach['fournisseur_id'], $l['prix_unitaire']]);
            }

            $pdo->prepare("UPDATE achats SET statut='réceptionné' WHERE id=?")->execute([$id]);

            $pdo->commit();
            flashOk("Achat {$ach['numero']} réceptionné ✅ — stock mis à jour.");
        } catch (Exception $e) {
            $pdo->rollBack();
            flashErr('Erreur réception : ' . $e->getMessage());
        }
        header('Location: achats.php');
        exit;
    }

    // ── Annuler un achat ───────────────────────────────────────
    if ($action === 'annuler') {
        $stmt = $pdo->prepare("SELECT statut FROM achats WHERE id=?");
        $stmt->execute([$id]);
        $statut = $stmt->fetchColumn();
        if ($statut === 'réceptionné') {
            flashErr('Un achat déjà réceptionné ne peut plus être annulé.');
        } else {
            $pdo->prepare("UPDATE achats SET statut='annulé' WHERE id=?")->execute([$id]);
            flashOk('Achat annulé.');
        }
        header('Location: achats.php');
        exit;
    }

    // ── Supprimer un achat ─────────────────────────────────────
    if ($action === 'supprimer') {
        $stmt = $pdo->prepare("SELECT statut FROM achats WHERE id=?");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() !== 'en attente') {
            flashErr('Seul un achat "en attente" peut être supprimé.');
        } else {
            $pdo->prepare("DELETE FROM details_achat WHERE achat_id=?")->execute([$id]);
            $pdo->prepare("DELETE FROM achats WHERE id=?")->execute([$id]);
            flashOk('Achat supprimé.');
        }
        header('Location: achats.php');
        exit;
    }
}

// ── Filtres ───────────────────────────────────────────────────
$filtre_statut = $_GET['statut'] ?? '';
$filtre_mois   = $_GET['mois']   ?? date('Y-m');

$sql = "
    SELECT a.*, f.nom AS fournisseur, COUNT(da.id) AS nb_lignes
    FROM achats a
    JOIN fournisseurs f ON a.fournisseur_id = f.id
    LEFT JOIN details_achat da ON da.achat_id = a.id
    WHERE DATE_FORMAT(a.date_achat,'%Y-%m') = ?
";
$params = [$filtre_mois];
if ($filtre_statut) {
    $sql .= " AND a.statut = ?";
    $params[] = $filtre_statut;
}
$sql .= " GROUP BY a.id ORDER BY a.date_achat DESC, a.id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$liste = $stmt->fetchAll();

// Compteurs par statut (mois filtré)
$compteurs = [];
foreach (['en attente', 'validé', 'réceptionné', 'annulé'] as $s) {
    $st = $pdo->prepare("SELECT COUNT(*) FROM achats WHERE statut=? AND DATE_FORMAT(date_achat,'%Y-%m')=?");
    $st->execute([$s, $filtre_mois]);
    $compteurs[$s] = (int)$st->fetchColumn();
}

$fournisseurs = $pdo->query("SELECT id, code, nom FROM fournisseurs WHERE actif=1 ORDER BY nom")->fetchAll();
$produits     = $pdo->query("
    SELECT p.id, p.code, p.nom, p.unite, p.prix_unitaire
    FROM produits p WHERE p.actif=1 ORDER BY p.nom
")->fetchAll();

$badges_statut = [
    'en attente'  => '<span class="bw">⏳ En attente</span>',
    'validé'      => '<span class="bi2">✅ Validé</span>',
    'réceptionné' => '<span class="bk">📦 Réceptionné</span>',
    'annulé'      => '<span class="bd">❌ Annulé</span>',
];

pageOpen('Achats', 'Création et suivi des commandes fournisseurs', 'achats');
?>

<div class="page-hd">
    <div>
        <div class="page-title">🛒 Achats</div>
        <div class="page-sub"><?= date('F Y', strtotime($filtre_mois . '-01')) ?> &nbsp;·&nbsp; <?= count($liste) ?> achat(s)</div>
    </div>
    <button class="btn-ach" data-bs-toggle="modal" data-bs-target="#modalAchat">
        <i class="bi bi-plus-lg"></i> Nouvel achat
    </button>
</div>

<!-- Filtres statut -->
<div class="d-flex gap-2 mb-3 flex-wrap align-items-center">
    <input type="month" value="<?= e($filtre_mois) ?>"
        class="form-control form-control-sm" style="width:150px"
        onchange="window.location='achats.php?mois='+this.value+'<?= $filtre_statut ? '&statut=' . $filtre_statut : '' ?>'">

    <a href="achats.php?mois=<?= e($filtre_mois) ?>"
        class="btn-out <?= !$filtre_statut ? 'active' : '' ?>" style="font-size:.78rem;padding:.3rem .8rem">
        Tous (<?= array_sum($compteurs) ?>)
    </a>
    <?php $ico = ['en attente' => '⏳', 'validé' => '✅', 'réceptionné' => '📦', 'annulé' => '❌'];
    foreach ($compteurs as $s => $n): ?>
        <a href="achats.php?mois=<?= e($filtre_mois) ?>&statut=<?= urlencode($s) ?>"
            class="btn-out <?= $filtre_statut === $s ? 'active' : '' ?>" style="font-size:.78rem;padding:.3rem .8rem">
            <?= $ico[$s] ?> <?= ucfirst($s) ?> (<?= $n ?>)
        </a>
    <?php endforeach; ?>
</div>

<!-- Tableau achats -->
<div class="card-n">
    <div class="card-bd p-0">
        <div class="table-responsive">
            <table id="tblAchats" class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>N°</th>
                        <th>Fournisseur</th>
                        <th>Date</th>
                        <th>Articles</th>
                        <th>Montant TTC</th>
                        <th>Statut</th>
                        <th style="width:170px">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($liste as $a): ?>
                        <tr>
                            <td><code style="font-size:.75rem"><?= e($a['numero']) ?></code></td>
                            <td style="font-size:.84rem"><?= e($a['fournisseur']) ?></td>
                            <td style="font-size:.78rem"><?= fdate($a['date_achat']) ?></td>
                            <td><span class="bfn"><?= $a['nb_lignes'] ?> art.</span></td>
                            <td><strong style="color:var(--ach)"><?= fmtMontant($a['montant_ttc']) ?></strong></td>
                            <td><?= $badges_statut[$a['statut']] ?? e($a['statut']) ?></td>
                            <td>
                                <div style="display:flex;gap:3px;flex-wrap:nowrap">
                                    <?php if ($a['statut'] === 'en attente'): ?>
                                        <button class="btn btn-sm btn-outline-primary py-0" title="Modifier" onclick="chargerAchat(<?= $a['id'] ?>)">
                                            <i class="bi bi-pencil"></i>
                                        </button>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('Valider cet achat ?')">
                                            <input type="hidden" name="action" value="valider">
                                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                            <button class="btn btn-sm btn-outline-success py-0" title="Valider"><i class="bi bi-check-lg"></i></button>
                                        </form>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer cet achat ?')">
                                            <input type="hidden" name="action" value="supprimer">
                                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer"><i class="bi bi-trash"></i></button>
                                        </form>
                                    <?php elseif ($a['statut'] === 'validé'): ?>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('Réceptionner cet achat ? Le stock sera mis à jour.')">
                                            <input type="hidden" name="action" value="receptionner">
                                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                            <button class="btn btn-sm btn-success py-0" title="Réceptionner"><i class="bi bi-box-arrow-in-down"></i> Réceptionner</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (!in_array($a['statut'], ['réceptionné', 'annulé'])): ?>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('Annuler cet achat ?')">
                                            <input type="hidden" name="action" value="annuler">
                                            <input type="hidden" name="id" value="<?= $a['id'] ?>">
                                            <button class="btn btn-sm btn-outline-secondary py-0" title="Annuler"><i class="bi bi-x-lg"></i></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- ══ MODAL ACHAT ══ -->
<div class="modal fade" id="modalAchat" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <form method="POST" id="formAchat">
                <input type="hidden" name="action" id="acAction" value="creer">
                <input type="hidden" name="id" id="acId" value="0">

                <div class="modal-header" style="background:var(--ach-light)">
                    <h5 class="modal-title" id="modalAchatTitre">
                        <i class="bi bi-plus-lg me-2" style="color:var(--ach)"></i>Nouvel achat
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <div class="modal-body">
                    <div class="row g-3">

                        <div class="col-md-5">
                            <label class="fl-label">Fournisseur *</label>
                            <select name="fournisseur_id" id="acFournisseur" class="form-select" required>
                                <option value="">-- Sélectionner --</option>
                                <?php foreach ($fournisseurs as $f): ?>
                                    <option value="<?= $f['id'] ?>">[<?= e($f['code']) ?>] <?= e($f['nom']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="fl-label">Date d'achat</label>
                            <input type="date" name="date_achat" id="acDate" class="form-control" value="<?= date('Y-m-d') ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="fl-label">TVA (%)</label>
                            <input type="number" name="tva" id="acTVA" class="form-control" value="19.25" min="0" step="0.01" onchange="recalculerAchat()">
                        </div>

                        <div class="col-12">
                            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem;border-bottom:1px solid var(--ach-light);padding-bottom:.3rem">
                                <span style="font-size:.75rem;font-weight:600;color:var(--ach);text-transform:uppercase;letter-spacing:.07em">📦 Articles commandés</span>
                                <button type="button" class="btn-ach" style="font-size:.75rem;padding:.25rem .7rem" onclick="ajouterLigneAchat()">
                                    <i class="bi bi-plus-lg"></i> Ajouter article
                                </button>
                            </div>
                            <div style="display:grid;grid-template-columns:3fr 1fr 1.3fr 1.2fr 32px;gap:6px;font-size:.71rem;font-weight:500;color:var(--muted);text-transform:uppercase;padding:0 4px;margin-bottom:4px">
                                <span>Produit</span><span>Quantité</span><span>Prix unit. FCFA</span><span>Montant</span><span></span>
                            </div>
                            <div id="lignesAchat"></div>
                            <div id="acMsgVide" style="text-align:center;padding:1rem;color:var(--muted);font-size:.83rem;border:2px dashed var(--border);border-radius:8px">
                                <i class="bi bi-box-seam me-1"></i>Aucun article. Cliquez sur "+ Ajouter article"
                            </div>
                        </div>

                        <div class="col-12">
                            <div style="background:var(--ach-light);border-radius:10px;padding:1rem">
                                <div style="display:flex;justify-content:flex-end;gap:3rem;flex-wrap:wrap;font-size:.85rem">
                                    <div style="text-align:right">
                                        <div style="color:var(--muted);font-size:.74rem;text-transform:uppercase">Total HT</div>
                                        <strong id="acTotalHT">0 FCFA</strong>
                                    </div>
                                    <div style="text-align:right">
                                        <div style="color:var(--muted);font-size:.74rem;text-transform:uppercase">TVA</div>
                                        <strong id="acTotalTVA">0 FCFA</strong>
                                    </div>
                                    <div style="text-align:right;background:var(--ach);color:#fff;padding:.5rem 1.2rem;border-radius:8px;min-width:160px">
                                        <div style="font-size:.71rem;opacity:.85;text-transform:uppercase">Total TTC</div>
                                        <strong id="acTotalTTC" style="font-size:1.15rem">0 FCFA</strong>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn-ach"><i class="bi bi-check-lg me-1"></i> Enregistrer l'achat</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    $(document).ready(function() {
        $('#tblAchats').DataTable({
            order: [
                [2, 'desc']
            ]
        });
    });

    const PRODUITS_ACH = <?= json_encode(array_map(fn($p) => [
                                'id' => $p['id'],
                                'code' => $p['code'],
                                'nom' => $p['nom'],
                                'unite' => $p['unite'],
                                'prix' => (float)$p['prix_unitaire']
                            ], $produits)) ?>;

    let cptLigneAch = 0;

    function ajouterLigneAchat(data = null) {
        cptLigneAch++;
        document.getElementById('acMsgVide').style.display = 'none';
        const div = document.createElement('div');
        div.id = 'lignea_' + cptLigneAch;
        div.style.cssText = 'display:grid;grid-template-columns:3fr 1fr 1.3fr 1.2fr 32px;gap:6px;align-items:center;background:#FAFAF9;border:1px solid var(--border);border-radius:8px;padding:.5rem .6rem;margin-bottom:.35rem';

        let opts = '<option value="">-- Produit --</option>';
        PRODUITS_ACH.forEach(p => {
            const sel = data && data.produit_id == p.id ? 'selected' : '';
            opts += `<option value="${p.id}" data-prix="${p.prix}" ${sel}>[${p.code}] ${p.nom}</option>`;
        });

        div.innerHTML = `
        <select name="prod_id[]" class="form-select form-select-sm" required onchange="syncPrixAchat(this,${cptLigneAch})">${opts}</select>
        <input type="number" name="quantite[]" id="aqte_${cptLigneAch}" class="form-control form-control-sm"
               min="0.001" step="0.001" placeholder="0" value="${data?data.quantite:''}" oninput="calcLigneAchat(${cptLigneAch})">
        <input type="number" name="prix_unitaire[]" id="aprix_${cptLigneAch}" class="form-control form-control-sm"
               min="0" step="1" placeholder="0" value="${data?data.prix_unitaire:''}" oninput="calcLigneAchat(${cptLigneAch})">
        <div id="amt_${cptLigneAch}" style="font-size:.81rem;font-weight:600;color:var(--ach);text-align:right;white-space:nowrap">0 FCFA</div>
        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="suppLigneAchat(${cptLigneAch})"><i class="bi bi-x-lg"></i></button>
    `;
        document.getElementById('lignesAchat').appendChild(div);
        if (data) {
            syncPrixAchat(div.querySelector('select'), cptLigneAch);
            calcLigneAchat(cptLigneAch);
        }
        recalculerAchat();
    }

    function syncPrixAchat(sel, idx) {
        const opt = sel.options[sel.selectedIndex];
        const el = document.getElementById('aprix_' + idx);
        if (el && (!el.value || parseFloat(el.value) === 0) && opt.dataset.prix) el.value = opt.dataset.prix;
        calcLigneAchat(idx);
    }

    function calcLigneAchat(idx) {
        const qte = parseFloat(document.getElementById('aqte_' + idx)?.value) || 0;
        const prix = parseFloat(document.getElementById('aprix_' + idx)?.value) || 0;
        const mt = qte * prix;
        const el = document.getElementById('amt_' + idx);
        if (el) el.textContent = fmtFCFA(mt);
        recalculerAchat();
    }

    function recalculerAchat() {
        let ht = 0;
        document.querySelectorAll('[id^="amt_"]').forEach(el => {
            ht += parseFloat(el.textContent.replace(/[\s]/g, '').replace('FCFA', '').replace(',', '.')) || 0;
        });
        const tva = parseFloat(document.getElementById('acTVA')?.value) || 0;
        const tva_mt = ht * tva / 100;
        const ttc = ht + tva_mt;
        document.getElementById('acTotalHT').textContent = fmtFCFA(ht);
        document.getElementById('acTotalTVA').textContent = fmtFCFA(tva_mt);
        document.getElementById('acTotalTTC').textContent = fmtFCFA(ttc);
    }

    function suppLigneAchat(id) {
        document.getElementById('lignea_' + id)?.remove();
        if (!document.getElementById('lignesAchat').children.length)
            document.getElementById('acMsgVide').style.display = 'block';
        recalculerAchat();
    }

    function chargerAchat(id) {
        fetch('achats.php?ajax=get&id=' + id, {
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
                document.getElementById('acAction').value = 'modifier';
                document.getElementById('acId').value = a.id;
                document.getElementById('acFournisseur').value = a.fournisseur_id;
                document.getElementById('acDate').value = a.date_achat;
                document.getElementById('acTVA').value = a.tva;
                document.getElementById('modalAchatTitre').innerHTML = '<i class="bi bi-pencil me-2" style="color:var(--ach)"></i>Modifier l\'achat';

                document.getElementById('lignesAchat').innerHTML = '';
                document.getElementById('acMsgVide').style.display = 'block';
                cptLigneAch = 0;
                a.lignes.forEach(l => ajouterLigneAchat(l));

                new bootstrap.Modal(document.getElementById('modalAchat')).show();
            });
    }

    document.getElementById('modalAchat').addEventListener('hidden.bs.modal', function() {
        document.getElementById('acAction').value = 'creer';
        document.getElementById('acId').value = '0';
        document.getElementById('modalAchatTitre').innerHTML = '<i class="bi bi-plus-lg me-2" style="color:var(--ach)"></i>Nouvel achat';
        document.querySelector('#formAchat').reset();
        document.getElementById('lignesAchat').innerHTML = '';
        document.getElementById('acMsgVide').style.display = 'block';
        cptLigneAch = 0;
        recalculerAchat();
    });
</script>

<?php pageClose(); ?>