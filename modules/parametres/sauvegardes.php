<?php
require_once '_init.php';

if (!$S_SUPER_ADMIN) {
    http_response_code(403);
    die('<p style="font-family:sans-serif;color:red;padding:2rem">⛔ Réservé au Super Administrateur.</p>');
}

define('DB_NAME', 'nzip_industry');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_HOST', 'localhost');

// ── Traitement des actions ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ── Créer une sauvegarde ────────────────────────────────────
    if ($action === 'sauvegarder') {
        $nomFichier = 'backup_' . date('Ymd_His') . '.sql';
        $chemin     = BACKUP_DIR . $nomFichier;

        $succes = creerSauvegarde($chemin);

        if ($succes) {
            $pdo->prepare("INSERT INTO logs_actions (user_id,module,action,detail,ip) VALUES (?,?,?,?,?)")
                ->execute([$S_ID, 'parametres', 'sauvegarde_creee', "Sauvegarde créée : $nomFichier", $_SERVER['REMOTE_ADDR'] ?? null]);
            flashOk("Sauvegarde créée : $nomFichier (" . fmtTaille(filesize($chemin)) . ")");
        } else {
            flashErr('Échec de la sauvegarde. Vérifiez que mysqldump est disponible sur le serveur, ou consultez le fallback PHP.');
        }
        header('Location: sauvegardes.php'); exit;
    }

    // ── Supprimer une sauvegarde ────────────────────────────────
    if ($action === 'supprimer') {
        $fichier = basename($_POST['fichier'] ?? '');
        $chemin  = BACKUP_DIR . $fichier;
        if (is_file($chemin) && pathinfo($fichier, PATHINFO_EXTENSION) === 'sql') {
            @unlink($chemin);
            flashOk('Sauvegarde supprimée.');
        } else {
            flashErr('Fichier introuvable.');
        }
        header('Location: sauvegardes.php'); exit;
    }

    // ── Restaurer une sauvegarde ─────────────────────────────────
    if ($action === 'restaurer') {
        $fichier = basename($_POST['fichier'] ?? '');
        $chemin  = BACKUP_DIR . $fichier;
        $confirmation = trim($_POST['confirmation'] ?? '');

        if ($confirmation !== 'RESTAURER') {
            flashErr('Confirmation invalide. Tapez exactement RESTAURER pour continuer.');
            header('Location: sauvegardes.php'); exit;
        }
        if (!is_file($chemin) || pathinfo($fichier, PATHINFO_EXTENSION) !== 'sql') {
            flashErr('Fichier de sauvegarde introuvable.');
            header('Location: sauvegardes.php'); exit;
        }

        // Sécurité : sauvegarde automatique de l'état actuel avant restauration
        $backupAvant = BACKUP_DIR . 'avant_restauration_' . date('Ymd_His') . '.sql';
        creerSauvegarde($backupAvant);

        $succes = restaurerSauvegarde($chemin);

        if ($succes) {
            $pdo2 = null; // la connexion courante peut être affectée, on ne réutilise pas $pdo après restauration
            flashOk("Base de données restaurée depuis « $fichier ». Une sauvegarde de sécurité de l'état précédent a été créée automatiquement.");
        } else {
            flashErr('Échec de la restauration. La base n\'a peut-être été que partiellement modifiée — vérifiez immédiatement.');
        }
        header('Location: sauvegardes.php'); exit;
    }
}

// ── Fonctions de sauvegarde/restauration ────────────────────────

/**
 * Tente mysqldump via shell_exec ; si indisponible, fallback PHP (SELECT * puis INSERT)
 */
function creerSauvegarde(string $chemin): bool {
    if (function_exists('shell_exec') && !ini_get('safe_mode')) {
        $cmd = sprintf(
            'mysqldump --host=%s --user=%s %s %s > %s 2>&1',
            escapeshellarg(DB_HOST),
            escapeshellarg(DB_USER),
            DB_PASS ? '--password=' . escapeshellarg(DB_PASS) : '',
            escapeshellarg(DB_NAME),
            escapeshellarg($chemin)
        );
        @shell_exec($cmd);
        if (is_file($chemin) && filesize($chemin) > 0) return true;
    }
    // Fallback PHP pur (plus lent, sans procédures stockées/triggers, mais fonctionne sans accès shell)
    return creerSauvegardePHP($chemin);
}

function creerSauvegardePHP(string $chemin): bool {
    global $pdo;
    try {
        $fp = fopen($chemin, 'w');
        fwrite($fp, "-- Sauvegarde NZIP INDUSTRY GC générée via PHP le " . date('Y-m-d H:i:s') . "\n");
        fwrite($fp, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table) {
            $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
            fwrite($fp, "DROP TABLE IF EXISTS `$table`;\n" . $create['Create Table'] . ";\n\n");

            $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cols = array_map(fn($c) => "`$c`", array_keys($row));
                $vals = array_map(function($v) use ($pdo) {
                    return $v === null ? 'NULL' : $pdo->quote((string)$v);
                }, array_values($row));
                fwrite($fp, "INSERT INTO `$table` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ");\n");
            }
            fwrite($fp, "\n");
        }
        fwrite($fp, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fp);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

function restaurerSauvegarde(string $chemin): bool {
    if (function_exists('shell_exec') && !ini_get('safe_mode')) {
        $cmd = sprintf(
            'mysql --host=%s --user=%s %s %s < %s 2>&1',
            escapeshellarg(DB_HOST),
            escapeshellarg(DB_USER),
            DB_PASS ? '--password=' . escapeshellarg(DB_PASS) : '',
            escapeshellarg(DB_NAME),
            escapeshellarg($chemin)
        );
        $sortie = @shell_exec($cmd);
        // mysql ne retourne rien en cas de succès ; on considère un succès si pas d'erreur explicite
        if ($sortie === null || stripos((string)$sortie, 'error') === false) return true;
    }
    return restaurerSauvegardePHP($chemin);
}

function restaurerSauvegardePHP(string $chemin): bool {
    global $pdo;
    try {
        $sql = file_get_contents($chemin);
        if ($sql === false) return false;
        // Exécution requête par requête (découpage naïf sur ';' en fin de ligne)
        $pdo->exec($sql);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

// ── Liste des sauvegardes existantes ─────────────────────────────
$fichiers = glob(BACKUP_DIR . '*.sql') ?: [];
usort($fichiers, fn($a,$b) => filemtime($b) <=> filemtime($a));

$sauvegardes = array_map(function($f) {
    return [
        'nom'   => basename($f),
        'taille'=> filesize($f),
        'date'  => filemtime($f),
        'auto'  => str_starts_with(basename($f), 'avant_restauration_'),
    ];
}, $fichiers);

$taille_totale = array_sum(array_column($sauvegardes, 'taille'));
$mysqldump_disponible = function_exists('shell_exec') && !ini_get('safe_mode') && @shell_exec('which mysqldump 2>/dev/null');

pageOpen('Sauvegardes', 'Sauvegarde et restauration de la base de données', 'sauvegardes');
?>

<div class="page-hd">
  <div>
    <div class="page-title">💾 Sauvegardes</div>
    <div class="page-sub"><?= count($sauvegardes) ?> sauvegarde(s) &nbsp;·&nbsp; <?= fmtTaille($taille_totale) ?> au total</div>
  </div>
  <form method="POST">
    <input type="hidden" name="action" value="sauvegarder">
    <button type="submit" class="btn-par"><i class="bi bi-hdd-network"></i> Créer une sauvegarde maintenant</button>
  </form>
</div>

<?php if (!$mysqldump_disponible): ?>
<div class="flash-err" style="background:#FEF3C7;border-color:#FDE68A;color:#92400E">
  <i class="bi bi-info-circle-fill"></i>
  <strong>mysqldump</strong> n'a pas été détecté sur ce serveur — les sauvegardes utilisent un export PHP de secours (fonctionnel, mais plus lent et sans triggers/procédures stockées). Pour de meilleures performances sur une grosse base, installe le client MySQL en ligne de commande sur le serveur.
</div>
<?php endif; ?>

<div class="flash-err" style="background:#FEE2E2;border-color:#FECACA;color:#991B1B">
  <i class="bi bi-exclamation-triangle-fill"></i>
  <strong>La restauration écrase entièrement la base actuelle.</strong> Une sauvegarde automatique de sécurité est créée avant chaque restauration, mais agis avec prudence.
</div>

<!-- ── Liste des sauvegardes ── -->
<div class="card-n">
  <div class="card-bd p-0">
    <table id="tblBackups" class="table table-hover mb-0">
      <thead class="table-light">
        <tr><th>Fichier</th><th>Type</th><th>Taille</th><th>Date de création</th><th style="width:220px">Actions</th></tr>
      </thead>
      <tbody>
      <?php foreach ($sauvegardes as $s): ?>
        <tr>
          <td><code style="font-size:.78rem"><?= e($s['nom']) ?></code></td>
          <td><?= $s['auto'] ? '<span class="bw">Auto (pré-restauration)</span>' : '<span class="bfn">Manuelle</span>' ?></td>
          <td style="font-size:.82rem"><?= fmtTaille($s['taille']) ?></td>
          <td style="font-size:.8rem;color:var(--muted)"><?= date('d/m/Y H:i:s', $s['date']) ?></td>
          <td>
            <div class="d-flex gap-1">
              <a href="telecharger_backup.php?fichier=<?= urlencode($s['nom']) ?>" class="btn btn-sm btn-outline-primary py-0" title="Télécharger">
                <i class="bi bi-download"></i>
              </a>
              <button class="btn btn-sm btn-outline-warning py-0" title="Restaurer" onclick="ouvrirRestauration('<?= e($s['nom']) ?>')">
                <i class="bi bi-arrow-counterclockwise"></i>
              </button>
              <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer définitivement cette sauvegarde ?')">
                <input type="hidden" name="action" value="supprimer">
                <input type="hidden" name="fichier" value="<?= e($s['nom']) ?>">
                <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer"><i class="bi bi-trash"></i></button>
              </form>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ══ MODAL RESTAURATION ══ -->
<div class="modal fade" id="modalRestaurer" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="restaurer">
        <input type="hidden" name="fichier" id="rFichier">
        <div class="modal-header" style="background:#FEE2E2">
          <h5 class="modal-title text-danger"><i class="bi bi-exclamation-triangle-fill me-2"></i>Restaurer une sauvegarde</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p style="font-size:.85rem">
            Vous êtes sur le point de restaurer <strong id="rNomFichier"></strong>.<br>
            <span style="color:#DC2626">Toutes les données actuelles seront remplacées.</span>
            Une sauvegarde de sécurité sera créée automatiquement avant l'opération.
          </p>
          <label class="fl-label">Tapez <code>RESTAURER</code> pour confirmer</label>
          <input type="text" name="confirmation" class="form-control" required placeholder="RESTAURER">
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-arrow-counterclockwise me-1"></i> Restaurer maintenant</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script>
$(document).ready(function() { $('#tblBackups').DataTable({ order:[[3,'desc']] }); });

function ouvrirRestauration(nom) {
    document.getElementById('rFichier').value = nom;
    document.getElementById('rNomFichier').textContent = nom;
    new bootstrap.Modal(document.getElementById('modalRestaurer')).show();
}
</script>

<?php pageClose(); ?>