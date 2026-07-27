<?php
require_once '_init.php';

$today = date('Y-m-d');
$mois  = date('Y-m');
$annee = date('Y');

// ── KPIs principaux ────────────────────────────────────────────
$nb_fournisseurs = (int)$pdo->query("SELECT COUNT(*) FROM fournisseurs WHERE actif=1")->fetchColumn();

$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM achats WHERE DATE_FORMAT(date_achat,'%Y-%m')=? AND statut!='annulé'");
$stmt->execute([$mois]);
$montant_achats_mois = (float)$stmt->fetchColumn();

$nb_en_attente   = (int)$pdo->query("SELECT COUNT(*) FROM achats WHERE statut='en attente'")->fetchColumn();
$nb_valides      = (int)$pdo->query("SELECT COUNT(*) FROM achats WHERE statut='validé'")->fetchColumn();
$nb_receptionnes_mois = (int)$pdo->prepare("SELECT COUNT(*) FROM achats WHERE statut='réceptionné' AND DATE_FORMAT(date_achat,'%Y-%m')=?")
    ->execute([$mois]) ? $pdo->query("SELECT COUNT(*) FROM achats WHERE statut='réceptionné' AND DATE_FORMAT(date_achat,'%Y-%m')='$mois'")->fetchColumn() : 0;

// Comparaison mois précédent (montant)
$mois_prec = date('Y-m', strtotime('-1 month'));
$stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) FROM achats WHERE DATE_FORMAT(date_achat,'%Y-%m')=? AND statut!='annulé'");
$stmt->execute([$mois_prec]);
$montant_mois_prec = (float)$stmt->fetchColumn();
$evolution = $montant_mois_prec > 0 ? round(($montant_achats_mois - $montant_mois_prec) / $montant_mois_prec * 100, 1) : 0;

// ── Évolution des achats sur 6 mois ────────────────────────────
$evol_6m = [];
for ($i = 5; $i >= 0; $i--) {
    $m = date('Y-m', strtotime("-$i months"));
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(montant_ttc),0) AS total FROM achats WHERE DATE_FORMAT(date_achat,'%Y-%m')=? AND statut!='annulé'");
    $stmt->execute([$m]);
    $evol_6m[] = ['mois' => date('M y', strtotime($m . '-01')), 'total' => (float)$stmt->fetchColumn()];
}

// ── Répartition des achats par statut ──────────────────────────
$par_statut = $pdo->query("
    SELECT statut, COUNT(*) AS nb, COALESCE(SUM(montant_ttc),0) AS total
    FROM achats GROUP BY statut
")->fetchAll();

// ── Top fournisseurs (par montant, exercice en cours) ──────────
$top_fournisseurs = $pdo->query("
    SELECT f.nom, COUNT(a.id) AS nb_achats, COALESCE(SUM(a.montant_ttc),0) AS total
    FROM fournisseurs f
    JOIN achats a ON a.fournisseur_id = f.id
    WHERE a.statut != 'annulé' AND YEAR(a.date_achat) = " . (int)$annee . "
    GROUP BY f.id
    ORDER BY total DESC
    LIMIT 5
")->fetchAll();

// ── Alertes : fournisseurs sans achat récent (> 90 jours) ──────
$fournisseurs_inactifs = $pdo->query("
    SELECT f.nom, MAX(a.date_achat) AS derniere_commande
    FROM fournisseurs f
    LEFT JOIN achats a ON a.fournisseur_id = f.id
    WHERE f.actif = 1
    GROUP BY f.id
    HAVING derniere_commande IS NULL OR derniere_commande < DATE_SUB(CURDATE(), INTERVAL 90 DAY)
    LIMIT 5
")->fetchAll();

// ── Derniers achats ──────────────────────────────────────────
$derniers_achats = $pdo->query("
    SELECT a.*, f.nom AS fournisseur_nom, CONCAT(u.nom,' ',u.prenom) AS operateur
    FROM achats a
    LEFT JOIN fournisseurs f ON a.fournisseur_id = f.id
    LEFT JOIN users u ON a.user_id = u.id
    ORDER BY a.created_at DESC LIMIT 10
")->fetchAll();

$badges_statut = [
    'en attente'   => '<span class="bw">⏳ En attente</span>',
    'validé'       => '<span class="bi2">✅ Validé</span>',
    'réceptionné'  => '<span class="bk">📦 Réceptionné</span>',
    'annulé'       => '<span class="bd">❌ Annulé</span>',
];

pageOpen('Tableau de bord', 'Vue d\'ensemble des achats', 'index');
?>

<div class="page-hd">
    <div>
        <div class="page-title">🛒 Gestion des Achats</div>
        <div class="page-sub">
            <?= date('F Y') ?> &nbsp;·&nbsp;
            Montant achats vs mois dernier :
            <strong style="color:<?= $evolution >= 0 ? '#EF4444' : '#10B981' ?>">
                <?= $evolution >= 0 ? '+' : '' ?><?= $evolution ?>%
            </strong>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a href="fournisseurs.php" class="btn-out">
            <i class="bi bi-truck"></i> Fournisseurs
        </a>
        <a href="achats.php?action=nouveau" class="btn-ach">
            <i class="bi bi-plus-circle"></i> Nouvel achat
        </a>
    </div>
</div>

<!-- ── KPIs ── -->
<div class="row g-3 mb-4">

    <div class="col-6 col-md-3">
        <div class="kpi">
            <i class="bi bi-truck" style="color:var(--ach)"></i>
            <div class="kpi-val" style="color:var(--ach)"><?= $nb_fournisseurs ?></div>
            <div class="kpi-lbl">Fournisseurs actifs</div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="kpi">
            <i class="bi bi-cash-stack" style="color:#7C3AED"></i>
            <div class="kpi-val"><?= fmtMontant($montant_achats_mois) ?></div>
            <div class="kpi-lbl">Achats du mois</div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="kpi">
            <i class="bi bi-hourglass-split" style="color:#D97706"></i>
            <div class="kpi-val" style="color:<?= $nb_en_attente > 0 ? '#D97706' : 'inherit' ?>"><?= $nb_en_attente ?></div>
            <div class="kpi-lbl">En attente de validation</div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="kpi">
            <i class="bi bi-check2-circle" style="color:#0284C7"></i>
            <div class="kpi-val"><?= $nb_valides ?></div>
            <div class="kpi-lbl">Validés — à réceptionner</div>
        </div>
    </div>

</div>

<!-- ── Alerte achats en attente ── -->
<?php if ($nb_en_attente > 0): ?>
    <div class="flash-err mb-3" style="background:#FEF3C7;border-color:#FDE68A;color:#92400E">
        <i class="bi bi-exclamation-triangle-fill"></i>
        <strong><?= $nb_en_attente ?> achat(s)</strong> en attente de validation.
        <a href="achats.php?statut=en+attente" style="color:#92400E;text-decoration:underline;margin-left:.3rem">Voir la liste</a>
    </div>
<?php endif; ?>

<!-- ── Graphiques ── -->
<div class="row g-3 mb-4">

    <div class="col-lg-8">
        <div class="card-n h-100">
            <div class="card-hd">
                <span><i class="bi bi-bar-chart me-2" style="color:var(--ach)"></i>Évolution des achats — 6 mois</span>
            </div>
            <div class="card-bd">
                <canvas id="chartEvol" height="120"></canvas>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card-n h-100">
            <div class="card-hd"><span><i class="bi bi-pie-chart me-2" style="color:var(--ach)"></i>Répartition par statut</span></div>
            <div class="card-bd">
                <?php if (empty($par_statut)): ?>
                    <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucun achat enregistré</div>
                <?php else: ?>
                    <canvas id="chartStatut" width="180" height="180" style="display:block;margin:0 auto"></canvas>
                    <div class="mt-3">
                        <?php
                        $colors_statut = ['en attente' => '#D97706', 'validé' => '#0284C7', 'réceptionné' => '#10B981', 'annulé' => '#DC2626'];
                        foreach ($par_statut as $s): $col = $colors_statut[$s['statut']] ?? '#9A7B6A'; ?>
                            <div style="display:flex;justify-content:space-between;font-size:.76rem;padding:.18rem 0">
                                <span><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?= $col ?>;margin-right:5px"></span><?= e(ucfirst($s['statut'])) ?> (<?= $s['nb'] ?>)</span>
                                <strong><?= fmtMontant($s['total'], false) ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<div class="row g-3 mb-4">

    <!-- Top fournisseurs -->
    <div class="col-lg-6">
        <div class="card-n h-100">
            <div class="card-hd"><span><i class="bi bi-trophy me-2" style="color:var(--ach)"></i>Top fournisseurs — <?= $annee ?></span></div>
            <div class="card-bd p-0">
                <?php if (empty($top_fournisseurs)): ?>
                    <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Aucun achat cette année</div>
                <?php else: ?>
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Fournisseur</th>
                                <th>Achats</th>
                                <th>Montant total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($top_fournisseurs as $f): ?>
                                <tr>
                                    <td><?= e($f['nom']) ?></td>
                                    <td><span class="bfn"><?= $f['nb_achats'] ?></span></td>
                                    <td><strong style="color:var(--ach)"><?= fmtMontant($f['total']) ?></strong></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Fournisseurs inactifs -->
    <div class="col-lg-6">
        <div class="card-n h-100">
            <div class="card-hd"><span><i class="bi bi-exclamation-circle me-2" style="color:#D97706"></i>Fournisseurs sans commande récente</span></div>
            <div class="card-bd p-0">
                <?php if (empty($fournisseurs_inactifs)): ?>
                    <div style="text-align:center;padding:2rem;color:var(--muted);font-size:.84rem">Tous les fournisseurs actifs ont commandé récemment ✅</div>
                <?php else: ?>
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Fournisseur</th>
                                <th>Dernière commande</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($fournisseurs_inactifs as $f): ?>
                                <tr>
                                    <td><?= e($f['nom']) ?></td>
                                    <td style="font-size:.8rem;color:var(--muted)"><?= $f['derniere_commande'] ? fdate($f['derniere_commande']) : 'Jamais' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>

</div>

<!-- ── Derniers achats ── -->
<div class="card-n">
    <div class="card-hd">
        <span><i class="bi bi-list-ul me-2"></i>Derniers achats</span>
        <a href="achats.php" class="btn-out" style="font-size:.76rem;padding:.25rem .7rem">Voir tout</a>
    </div>
    <div class="card-bd p-0">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>Numéro</th>
                    <th>Fournisseur</th>
                    <th>Date</th>
                    <th>Montant TTC</th>
                    <th>Statut</th>
                    <th>Par</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($derniers_achats)): ?>
                    <tr>
                        <td colspan="6" class="text-center text-muted py-3">Aucun achat enregistré</td>
                    </tr>
                    <?php else: foreach ($derniers_achats as $a): ?>
                        <tr>
                            <td><code style="font-size:.73rem"><?= e($a['numero']) ?></code></td>
                            <td style="font-size:.82rem"><?= e($a['fournisseur_nom'] ?: '—') ?></td>
                            <td style="font-size:.78rem"><?= fdate($a['date_achat']) ?></td>
                            <td><strong style="color:var(--ach)"><?= fmtMontant($a['montant_ttc']) ?></strong></td>
                            <td><?= $badges_statut[$a['statut']] ?? e($a['statut']) ?></td>
                            <td style="font-size:.75rem;color:var(--muted)"><?= e($a['operateur'] ?: '—') ?></td>
                        </tr>
                <?php endforeach;
                endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', () => {

        new Chart(document.getElementById('chartEvol').getContext('2d'), {
            type: 'bar',
            data: {
                labels: <?= json_encode(array_column($evol_6m, 'mois')) ?>,
                datasets: [{
                    label: 'Montant achats',
                    data: <?= json_encode(array_column($evol_6m, 'total')) ?>,
                    backgroundColor: '#0F766E',
                    borderRadius: 4
                }, ]
            },
            options: {
                responsive: true,
                plugins: {
                    legend: {
                        display: false
                    },
                    tooltip: {
                        callbacks: {
                            label: ctx => ' ' + new Intl.NumberFormat('fr-FR').format(ctx.parsed.y) + ' FCFA'
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            font: {
                                size: 11
                            },
                            callback: v => v >= 1000 ? Math.round(v / 1000) + 'k' : v
                        },
                        grid: {
                            color: 'rgba(0,0,0,.04)'
                        }
                    },
                    x: {
                        grid: {
                            display: false
                        },
                        ticks: {
                            font: {
                                size: 11
                            }
                        }
                    }
                }
            }
        });

        <?php if (!empty($par_statut)): ?>
            new Chart(document.getElementById('chartStatut').getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: <?= json_encode(array_map('ucfirst', array_column($par_statut, 'statut'))) ?>,
                    datasets: [{
                        data: <?= json_encode(array_map('floatval', array_column($par_statut, 'total'))) ?>,
                        backgroundColor: <?= json_encode(array_map(fn($s) => $colors_statut[$s['statut']] ?? '#9A7B6A', $par_statut)) ?>,
                        borderWidth: 2,
                        borderColor: '#fff',
                        hoverOffset: 5
                    }]
                },
                options: {
                    responsive: false,
                    cutout: '65%',
                    plugins: {
                        legend: {
                            display: false
                        }
                    }
                }
            });
        <?php endif; ?>
    });
</script>

<?php pageClose(); ?>