<?php
require_once '_init.php';

// ── AJAX get fournisseur ───────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM fournisseurs WHERE id=?");
    $stmt->execute([$id]);
    $row  = $stmt->fetch();
    if (!$row) jsonErr('Fournisseur introuvable.', 404);
    jsonOk('OK', ['fournisseur' => $row]);
}

// ── AJAX historique achats fournisseur ──────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'historique') {
    $id = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("
        SELECT a.*, CONCAT(u.nom,' ',u.prenom) AS operateur
        FROM achats a
        LEFT JOIN users u ON a.user_id = u.id
        WHERE a.fournisseur_id = ?
        ORDER BY a.date_achat DESC, a.id DESC
        LIMIT 30
    ");
    $stmt->execute([$id]);
    jsonOk('OK', ['achats' => $stmt->fetchAll()]);
}

// ── Traitement POST ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $id     = (int)($_POST['id'] ?? 0);

    // Créer / Modifier
    if (in_array($action, ['ajouter', 'modifier'])) {
        $nom       = trim($_POST['nom']       ?? '');
        $telephone = trim($_POST['telephone'] ?? '');
        $email     = trim($_POST['email']     ?? '');
        $adresse   = trim($_POST['adresse']   ?? '');
        $ville     = trim($_POST['ville']     ?? '');

        if (empty($nom)) {
            flashErr('Le nom du fournisseur est obligatoire.');
            header('Location: fournisseurs.php');
            exit;
        }

        if ($action === 'ajouter') {
            $code = getNextCodeFournisseur($pdo);
            $pdo->prepare("INSERT INTO fournisseurs (code,nom,telephone,email,adresse,ville,actif) VALUES (?,?,?,?,?,?,1)")
                ->execute([$code, $nom, $telephone ?: null, $email ?: null, $adresse ?: null, $ville ?: null]);
            flashOk("Fournisseur « $nom » créé ($code)");
        } else {
            $pdo->prepare("UPDATE fournisseurs SET nom=?,telephone=?,email=?,adresse=?,ville=? WHERE id=?")
                ->execute([$nom, $telephone ?: null, $email ?: null, $adresse ?: null, $ville ?: null, $id]);
            flashOk('Fournisseur mis à jour.');
        }
        header('Location: fournisseurs.php');
        exit;
    }

    // Activer/désactiver
    if ($action === 'toggle_actif') {
        $pdo->prepare("UPDATE fournisseurs SET actif = NOT actif WHERE id=?")->execute([$id]);
        flashOk('Statut modifié.');
        header('Location: fournisseurs.php');
        exit;
    }

    // Supprimer
    if ($action === 'supprimer') {
        $nb = (int)$pdo->prepare("SELECT COUNT(*) FROM achats WHERE fournisseur_id=?")->execute([$id])
            ? $pdo->query("SELECT COUNT(*) FROM achats WHERE fournisseur_id=$id")->fetchColumn() : 0;
        if ($nb > 0) {
            flashErr("Impossible : $nb achat(s) lié(s) à ce fournisseur. Désactivez-le plutôt.");
        } else {
            $pdo->prepare("DELETE FROM fournisseurs WHERE id=?")->execute([$id]);
            flashOk('Fournisseur supprimé.');
        }
        header('Location: fournisseurs.php');
        exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$fournisseurs = $pdo->query("
    SELECT f.*,
           (SELECT COUNT(*) FROM achats WHERE fournisseur_id=f.id) AS nb_achats,
           (SELECT COALESCE(SUM(montant_ttc),0) FROM achats WHERE fournisseur_id=f.id AND statut!='annulé') AS total_achats,
           (SELECT MAX(date_achat) FROM achats WHERE fournisseur_id=f.id) AS derniere_commande
    FROM fournisseurs f
    ORDER BY f.nom
")->fetchAll();

$nb_actifs = count(array_filter($fournisseurs, fn($f) => $f['actif']));

pageOpen('Fournisseurs', 'Gestion des fournisseurs', 'fournisseurs');
?>

<div class="page-hd">
    <div>
        <div class="page-title">🚚 Fournisseurs</div>
        <div class="page-sub">
            <?= count($fournisseurs) ?> fournisseur(s) &nbsp;·&nbsp;
            <strong style="color:var(--ach)"><?= $nb_actifs ?> actif(s)</strong>
        </div>
    </div>
    <button class="btn-ach" onclick="ouvrirModal()">
        <i class="bi bi-plus-lg"></i> Nouveau fournisseur
    </button>
</div>

<!-- Tableau fournisseurs -->
<div class="card-n">
    <div class="card-bd p-0">
        <div class="table-responsive">
            <table id="tblFournisseurs" class="table table-hover mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Code</th>
                        <th>Nom</th>
                        <th>Téléphone</th>
                        <th>Ville</th>
                        <th>Achats</th>
                        <th>Total achats</th>
                        <th>Dernière commande</th>
                        <th>Statut</th>
                        <th style="width:150px"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($fournisseurs as $f): ?>
                        <tr>
                            <td><code style="font-size:.73rem"><?= e($f['code']) ?></code></td>
                            <td style="font-weight:500"><?= e($f['nom']) ?></td>
                            <td style="font-size:.82rem"><?= e($f['telephone'] ?: '—') ?></td>
                            <td style="font-size:.82rem"><?= e($f['ville'] ?: '—') ?></td>
                            <td><span class="bfn"><?= $f['nb_achats'] ?></span></td>
                            <td><strong style="color:var(--ach)"><?= fmtMontant($f['total_achats']) ?></strong></td>
                            <td style="font-size:.78rem;color:var(--muted)"><?= $f['derniere_commande'] ? fdate($f['derniere_commande']) : '—' ?></td>
                            <td><?= $f['actif'] ? '<span class="bk">Actif</span>' : '<span class="bd">Inactif</span>' ?></td>
                            <td>
                                <div class="d-flex gap-1">
                                    <button class="btn btn-sm btn-outline-secondary py-0" title="Historique" onclick="voirHistorique(<?= $f['id'] ?>,'<?= e($f['nom']) ?>')">
                                        <i class="bi bi-clock-history"></i>
                                    </button>
                                    <button class="btn btn-sm btn-outline-secondary py-0" title="Modifier" onclick="chargerFournisseur(<?= $f['id'] ?>)">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                    <form method="POST" style="display:inline">
                                        <input type="hidden" name="action" value="toggle_actif">
                                        <input type="hidden" name="id" value="<?= $f['id'] ?>">
                                        <button class="btn btn-sm btn-outline-secondary py-0" title="<?= $f['actif'] ? 'Désactiver' : 'Activer' ?>">
                                            <i class="bi <?= $f['actif'] ? 'bi-eye-slash' : 'bi-eye' ?>"></i>
                                        </button>
                                    </form>
                                    <?php if ($f['nb_achats'] == 0): ?>
                                        <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer ce fournisseur ?')">
                                            <input type="hidden" name="action" value="supprimer">
                                            <input type="hidden" name="id" value="<?= $f['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer">
                                                <i class="bi bi-trash"></i>
                                            </button>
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

<!-- ══ MODAL FOURNISSEUR ══ -->
<div class="modal fade" id="modalFournisseur" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <input type="hidden" name="action" id="fAction" value="ajouter">
                <input type="hidden" name="id" id="fId" value="0">
                <div class="modal-header" style="background:var(--ach-light)">
                    <h5 class="modal-title" id="modalFournisseurTitre">
                        <i class="bi bi-plus-lg me-2" style="color:var(--ach)"></i>Nouveau fournisseur
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="fl-label">Nom du fournisseur *</label>
                            <input type="text" name="nom" id="fNom" class="form-control" required placeholder="Ex: Ets Fotso & Fils">
                        </div>
                        <div class="col-md-6">
                            <label class="fl-label">Téléphone</label>
                            <input type="text" name="telephone" id="fTel" class="form-control" placeholder="Ex: 6XX XX XX XX">
                        </div>
                        <div class="col-md-6">
                            <label class="fl-label">Email</label>
                            <input type="email" name="email" id="fEmail" class="form-control" placeholder="contact@fournisseur.cm">
                        </div>
                        <div class="col-md-6">
                            <label class="fl-label">Ville</label>
                            <input type="text" name="ville" id="fVille" class="form-control" placeholder="Ex: Douala">
                        </div>
                        <div class="col-12">
                            <label class="fl-label">Adresse</label>
                            <textarea name="adresse" id="fAdresse" class="form-control" rows="2" placeholder="Adresse complète"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn-ach"><i class="bi bi-check-lg me-1"></i> Enregistrer</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ══ MODAL HISTORIQUE ══ -->
<div class="modal fade" id="modalHist" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--ach-light)">
                <h5 class="modal-title" id="histTitre">Historique</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0" id="histBody">
                <div class="text-center py-4">
                    <div class="spinner-border spinner-border-sm text-secondary"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    $(document).ready(function() {
        $('#tblFournisseurs').DataTable({
            order: [
                [1, 'asc']
            ]
        });
    });

    function ouvrirModal() {
        document.getElementById('fAction').value = 'ajouter';
        document.getElementById('fId').value = '0';
        document.getElementById('modalFournisseurTitre').innerHTML = '<i class="bi bi-plus-lg me-2" style="color:var(--ach)"></i>Nouveau fournisseur';
        document.querySelector('#modalFournisseur form').reset();
        new bootstrap.Modal(document.getElementById('modalFournisseur')).show();
    }

    function chargerFournisseur(id) {
        fetch('fournisseurs.php?ajax=get&id=' + id, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(r => r.json()).then(d => {
                if (!d.success) {
                    toastErr(d.message);
                    return;
                }
                const f = d.fournisseur;
                document.getElementById('fAction').value = 'modifier';
                document.getElementById('fId').value = f.id;
                document.getElementById('fNom').value = f.nom;
                document.getElementById('fTel').value = f.telephone || '';
                document.getElementById('fEmail').value = f.email || '';
                document.getElementById('fVille').value = f.ville || '';
                document.getElementById('fAdresse').value = f.adresse || '';
                document.getElementById('modalFournisseurTitre').innerHTML = '<i class="bi bi-pencil me-2" style="color:var(--ach)"></i>Modifier le fournisseur';
                new bootstrap.Modal(document.getElementById('modalFournisseur')).show();
            });
    }

    function voirHistorique(id, nom) {
        document.getElementById('histTitre').textContent = '📋 Historique achats — ' + nom;
        document.getElementById('histBody').innerHTML = '<div class="text-center py-4"><div class="spinner-border spinner-border-sm text-secondary"></div></div>';
        new bootstrap.Modal(document.getElementById('modalHist')).show();

        fetch('fournisseurs.php?ajax=historique&id=' + id, {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                }
            })
            .then(r => r.json()).then(d => {
                if (!d.success || d.achats.length === 0) {
                    document.getElementById('histBody').innerHTML = '<p class="text-muted text-center p-4">Aucun achat enregistré.</p>';
                    return;
                }
                const badges = {
                    'en attente': '<span class="bw">⏳ En attente</span>',
                    'validé': '<span class="bi2">✅ Validé</span>',
                    'réceptionné': '<span class="bk">📦 Réceptionné</span>',
                    'annulé': '<span class="bd">❌ Annulé</span>',
                };
                let html = '<table class="table table-sm mb-0"><thead class="table-light"><tr><th>Numéro</th><th>Date</th><th>Montant TTC</th><th>Statut</th><th>Par</th></tr></thead><tbody>';
                d.achats.forEach(a => {
                    html += `<tr>
                <td style="font-size:.8rem"><code>${a.numero}</code></td>
                <td style="font-size:.8rem">${a.date_achat}</td>
                <td style="font-weight:600;color:#0F766E">${fmtFCFA(a.montant_ttc)}</td>
                <td>${badges[a.statut] || a.statut}</td>
                <td style="font-size:.78rem">${a.operateur || '—'}</td>
            </tr>`;
                });
                html += '</tbody></table>';
                document.getElementById('histBody').innerHTML = html;
            });
    }
</script>

<?php pageClose(); ?>