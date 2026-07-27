<?php
require_once '_init.php';

// Traitement POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';
  $nom    = trim($_POST['nom'] ?? '');
  $type   = $_POST['type']   ?? '';
  $desc   = trim($_POST['description'] ?? '');
  $id     = (int)($_POST['id'] ?? 0);

  $types_ok = ['matiere_premiere', 'emballage', 'consommable', 'produit_fini', 'conditionnement'];

  if ($action === 'ajouter' || $action === 'modifier') {
    if (empty($nom) || !in_array($type, $types_ok)) {
      flashErr('Nom et type obligatoires.');
      header('Location: categories.php');
      exit;
    }
    if ($action === 'ajouter') {
      $pdo->prepare("INSERT INTO categories (nom,type,description) VALUES (?,?,?)")->execute([$nom, $type, $desc]);
      flashOk("Catégorie « $nom » ajoutée.");
    } else {
      $pdo->prepare("UPDATE categories SET nom=?,type=?,description=? WHERE id=?")->execute([$nom, $type, $desc, $id]);
      flashOk("Catégorie mise à jour.");
    }
  } elseif ($action === 'supprimer') {
    $nb = (int)$pdo->prepare("SELECT COUNT(*) FROM produits WHERE categorie_id=?")->execute([$id]) ? $pdo->query("SELECT COUNT(*) FROM produits WHERE categorie_id=$id")->fetchColumn() : 0;
    if ($nb > 0) {
      flashErr("Impossible : $nb produit(s) utilisent cette catégorie.");
    } else {
      $pdo->prepare("DELETE FROM categories WHERE id=?")->execute([$id]);
      flashOk('Catégorie supprimée.');
    }
  }
  header('Location: categories.php');
  exit;
}

$categories = $pdo->query("
    SELECT c.*, COUNT(p.id) AS nb_produits
    FROM categories c
    LEFT JOIN produits p ON p.categorie_id=c.id AND p.actif=1
    GROUP BY c.id ORDER BY c.nom
")->fetchAll();

$types_labels = [
  'matiere_premiere' => 'Matière première',
  'emballage' => 'Emballage',
  'consommable' => 'Consommable',
  'produit_fini' => 'Produit fini',
  'conditionnement' => 'Conditionnement',
];
$types_colors = [
  'matiere_premiere' => 'bi2',
  'emballage' => 'bw',
  'consommable' => 'bd',
  'produit_fini' => 'bk',
  'conditionnement' => '',
];

pageOpen('Catégories de stock', 'Gérer les catégories', 'categories');
?>
<div class="page-hd">
  <div>
    <div class="page-title">🏷️ Catégories</div>
    <div class="page-sub"><?= count($categories) ?> catégorie(s) enregistrée(s)</div>
  </div>
  <button class="btn-sp" data-bs-toggle="modal" data-bs-target="#modalCat">
    <i class="bi bi-plus-lg"></i> Nouvelle catégorie
  </button>
</div>

<div class="card-n">
  <div class="card-bd p-0">
    <table id="tblCat" class="table table-hover mb-0">
      <thead class="table-light">
        <tr>
          <th>#</th>
          <th>Nom</th>
          <th>Type</th>
          <th>Produits</th>
          <th>Description</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($categories as $c): $tl = $types_labels[$c['type']] ?? $c['type'];
          $tc = $types_colors[$c['type']] ?? ''; ?>
          <tr>
            <td><?= $c['id'] ?></td>
            <td><strong><?= e($c['nom']) ?></strong></td>
            <td><span class="<?= $tc ?>"><?= $tl ?></span></td>
            <td><span class="bk"><?= $c['nb_produits'] ?> produit(s)</span></td>
            <td style="color:var(--muted);font-size:.8rem"><?= e($c['description']) ?></td>
            <td>
              <button class="btn btn-sm btn-outline-primary py-0 btn-edit-cat"
                data-id="<?= $c['id'] ?>"
                data-nom="<?= e($c['nom']) ?>"
                data-type="<?= e($c['type']) ?>"
                data-desc="<?= e($c['description']) ?>"
                title="Modifier"><i class="bi bi-pencil"></i></button>
              <form method="POST" style="display:inline" onsubmit="return confirm('Supprimer cette catégorie ?')">
                <input type="hidden" name="action" value="supprimer">
                <input type="hidden" name="id" value="<?= $c['id'] ?>">
                <button class="btn btn-sm btn-outline-danger py-0" title="Supprimer"><i class="bi bi-trash"></i></button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="modal fade" id="modalCat" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <div class="modal-header">
          <h5 class="modal-title" id="modalCatTitle">Nouvelle catégorie</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <input type="hidden" name="action" id="catAction" value="ajouter">
          <input type="hidden" name="id" id="catId" value="0">
          <div class="mb-3">
            <label class="fl-label">Nom *</label>
            <input type="text" name="nom" id="catNom" class="form-control" required placeholder="Ex: Épices & Aromates">
          </div>
          <div class="mb-3">
            <label class="fl-label">Type *</label>
            <select name="type" id="catType" class="form-select" required>
              <option value="">-- Sélectionner --</option>
              <?php foreach ($types_labels as $k => $v): ?>
                <option value="<?= $k ?>"><?= $v ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="mb-3">
            <label class="fl-label">Description</label>
            <textarea name="description" id="catDesc" class="form-control" rows="2" placeholder="Description optionnelle"></textarea>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-sp">Enregistrer</button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php
// CORRECTION : On ferme la page d'abord pour injecter jQuery, Bootstrap et DataTables...
pageClose();
?>

<script>
  $(document).ready(function() {
    // Initialisation stable de DataTable
    $('#tblCat').DataTable();

    // Initialisation de la modale (une seule fois pour éviter les doublons)
    const modalEl = document.getElementById('modalCat');
    const bootstrapModal = new bootstrap.Modal(modalEl);

    // Capture du clic sur le bouton modifier
    $('.btn-edit-cat').on('click', function() {
      const id = $(this).data('id');
      const nom = $(this).data('nom');
      const type = $(this).data('type');
      const desc = $(this).data('desc');

      // Injection des valeurs dans la modale
      document.getElementById('catAction').value = 'modifier';
      document.getElementById('catId').value = id;
      document.getElementById('catNom').value = nom;
      document.getElementById('catType').value = type;
      document.getElementById('catDesc').value = desc;
      document.getElementById('modalCatTitle').textContent = 'Modifier la catégorie';

      // Ouverture propre de la modale
      bootstrapModal.show();
    });

    // Reset de la modale à sa fermeture
    modalEl.addEventListener('hidden.bs.modal', function() {
      document.getElementById('catAction').value = 'ajouter';
      document.getElementById('catId').value = '0';
      document.getElementById('modalCatTitle').textContent = 'Nouvelle catégorie';
      document.querySelector('#modalCat form').reset();
    });
  });
</script>