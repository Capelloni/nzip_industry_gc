<?php
require_once '_init.php';

// ── AJAX get vente ────────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === 'get') {
    $id   = (int)($_GET['id'] ?? 0);
    $stmt = $pdo->prepare("SELECT v.*,c.nom AS client_nom,c.telephone,c.ville FROM ventes v JOIN clients c ON v.client_id=c.id WHERE v.id=?");
    $stmt->execute([$id]);
    $vente = $stmt->fetch();
    if (!$vente) jsonErr('Vente introuvable.',404);
    $det = $pdo->prepare("SELECT dv.*,p.nom,p.code,p.unite FROM details_vente dv JOIN produits p ON dv.produit_id=p.id WHERE dv.vente_id=?");
    $det->execute([$id]);
    $vente['details'] = $det->fetchAll();
    jsonOk('OK',['vente'=>$vente]);
}

// ── POST ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action = $_POST['action'] ?? '';

    // Créer vente
    if ($action==='creer') {
        $client_id  = (int)($_POST['client_id']  ?? 0);
        $date_vente = $_POST['date_vente']        ?? date('Y-m-d');
        $tva        = (float)($_POST['tva']       ?? TVA_TAUX);
        $mode_pmt   = $_POST['mode_paiement']     ?? 'espèces';
        $prod_ids   = $_POST['prod_id']           ?? [];
        $quantites  = $_POST['quantite']          ?? [];
        $prix       = $_POST['prix_unitaire']     ?? [];
        $remises    = $_POST['remise']            ?? [];

        if ($client_id===0||empty($prod_ids)) { flashErr('Client et articles obligatoires.'); header('Location: ventes.php'); exit; }

        $ht = 0; $lignes = [];
        foreach ($prod_ids as $i => $pid) {
            $pid=(int)$pid; $qte=(float)str_replace(',','.',$quantites[$i]??0);
            $pu=(float)str_replace(',','.',$prix[$i]??0); $rem=(float)str_replace(',','.',$remises[$i]??0);
            if ($pid>0&&$qte>0&&$pu>0) { $mt=round($qte*$pu*(1-$rem/100),2); $ht+=$mt; $lignes[]=compact('pid','qte','pu','rem','mt'); }
        }
        if (empty($lignes)) { flashErr('Aucun article valide.'); header('Location: ventes.php'); exit; }

        $tva_mt=calculTVA($ht,$tva); $ttc=$ht+$tva_mt;

        try {
            $pdo->beginTransaction();
            $numero = genererNumero($pdo,'VTE','ventes');
            $pdo->prepare("INSERT INTO ventes (numero,client_id,date_vente,montant_ht,tva,montant_ttc,montant_paye,statut_paiement,mode_paiement,user_id) VALUES (?,?,?,?,?,?,0,'non payé',?,?)")
                ->execute([$numero,$client_id,$date_vente,$ht,$tva,$ttc,$mode_pmt,$S_ID]);
            $vid=(int)$pdo->lastInsertId();
            $stD=$pdo->prepare("INSERT INTO details_vente (vente_id,produit_id,quantite,prix_unitaire,remise) VALUES (?,?,?,?,?)");
            $stM=$pdo->prepare("INSERT INTO mouvements_stock (produit_id,type,quantite,depot_source,motif,user_id,date_mouv) VALUES (?,'sortie',?,'Principal',?,?,NOW())");
            foreach ($lignes as $l) {
                $stD->execute([$vid,$l['pid'],$l['qte'],$l['pu'],$l['rem']]);
                $pdo->prepare("UPDATE stocks SET quantite=quantite-? WHERE produit_id=? AND depot='Principal'")->execute([$l['qte'],$l['pid']]);
                $stM->execute([$l['pid'],$l['qte'],'Vente '.$numero,$S_ID]);
            }
            $pdo->commit();
            flashOk("Vente $numero créée — ".fmtMontant($ttc));
            header('Location: factures.php?vente_id='.$vid); exit;
        } catch(Exception $e) { $pdo->rollBack(); flashErr('Erreur: '.$e->getMessage()); header('Location: ventes.php'); exit; }
    }

    // Enregistrer paiement
    if ($action==='paiement') {
        $id=(int)($_POST['id']??0); $montant=(float)str_replace(',','.',$_POST['montant']??0); $mode=$_POST['mode']??'espèces';
        if ($id===0||$montant<=0) { flashErr('Montant invalide.'); header('Location: ventes.php'); exit; }
        $s=$pdo->prepare("SELECT montant_ttc,montant_paye FROM ventes WHERE id=?"); $s->execute([$id]); $v=$s->fetch();
        if (!$v) { flashErr('Vente introuvable.'); header('Location: ventes.php'); exit; }
        $npaye=min($v['montant_ttc'],$v['montant_paye']+$montant);
        $statut=$npaye>=$v['montant_ttc']?'payé':'partiel';
        $pdo->prepare("UPDATE ventes SET montant_paye=?,statut_paiement=?,mode_paiement=? WHERE id=?")->execute([$npaye,$statut,$mode,$id]);
        flashOk('Paiement de '.fmtMontant($montant).' enregistré. Statut : '.$statut);
        header('Location: ventes.php'); exit;
    }

    // Annuler
    if ($action==='annuler') {
        $id=(int)($_POST['id']??0);
        $pdo->prepare("UPDATE ventes SET statut_paiement='annulé' WHERE id=? AND statut_paiement='non payé'")->execute([$id]);
        flashOk('Vente annulée.'); header('Location: ventes.php'); exit;
    }
}

// ── Données ───────────────────────────────────────────────────
$filtre_statut = $_GET['statut'] ?? '';
$filtre_mois   = $_GET['mois']   ?? date('Y-m');
$client_id_pre = (int)($_GET['client_id'] ?? 0);

$sql="SELECT v.*,c.nom AS client,c.telephone,COUNT(dv.id) AS nb_articles FROM ventes v JOIN clients c ON v.client_id=c.id LEFT JOIN details_vente dv ON dv.vente_id=v.id WHERE DATE_FORMAT(v.date_vente,'%Y-%m')=?";
$params=[$filtre_mois];
if ($filtre_statut) { $sql.=" AND v.statut_paiement=?"; $params[]=$filtre_statut; }
$sql.=" GROUP BY v.id ORDER BY v.date_vente DESC,v.id DESC";
$stmt=$pdo->prepare($sql); $stmt->execute($params); $ventes=$stmt->fetchAll();

$ca_filtre  = array_sum(array_column(array_filter($ventes,fn($v)=>$v['statut_paiement']!=='annulé'),'montant_ttc'));
$total_paye = array_sum(array_column($ventes,'montant_paye'));
$impayes    = max(0,$ca_filtre-$total_paye);

$clients  = $pdo->query("SELECT id,nom,code FROM clients WHERE actif=1 ORDER BY nom")->fetchAll();
$produits = $pdo->query("SELECT p.id,p.code,p.nom,p.unite,p.prix_unitaire,COALESCE(SUM(s.quantite),0) AS stock FROM produits p LEFT JOIN stocks s ON s.produit_id=p.id WHERE p.actif=1 GROUP BY p.id ORDER BY p.nom")->fetchAll();

pageOpen('Ventes','Gestion des ventes','ventes');
?>

<div class="page-hd">
  <div>
    <div class="page-title">🛍️ Ventes</div>
    <div class="page-sub">
      <?= date('F Y',strtotime($filtre_mois.'-01')) ?> &nbsp;·&nbsp;
      CA : <strong><?= fmtMontant($ca_filtre) ?></strong> &nbsp;·&nbsp;
      Impayés : <strong style="color:<?=$impayes>0?'#EF4444':'#10B981'?>"><?= fmtMontant($impayes) ?></strong>
    </div>
  </div>
  <button class="btn-com" id="btnNouvelleVente">
    <i class="bi bi-plus-lg"></i> Nouvelle vente
  </button>
</div>

<!-- Filtres -->
<div class="card-n mb-3">
  <div class="card-bd">
    <form method="GET" class="row g-2 align-items-end">
      <div class="col-md-3">
        <label class="fl-label">Mois</label>
        <input type="month" name="mois" class="form-control form-control-sm" value="<?=e($filtre_mois)?>" onchange="this.form.submit()">
      </div>
      <div class="col-md-3">
        <label class="fl-label">Statut</label>
        <select name="statut" class="form-select form-select-sm" onchange="this.form.submit()">
          <option value="">Tous</option>
          <option value="non payé" <?=$filtre_statut==='non payé'?'selected':''?>>Impayé</option>
          <option value="partiel"  <?=$filtre_statut==='partiel' ?'selected':''?>>Partiel</option>
          <option value="payé"     <?=$filtre_statut==='payé'    ?'selected':''?>>Payé</option>
          <option value="annulé"   <?=$filtre_statut==='annulé'  ?'selected':''?>>Annulé</option>
        </select>
      </div>
    </form>
  </div>
</div>

<!-- Tableau — 9 colonnes -->
<div class="card-n">
  <div class="card-bd p-0">
    <div class="table-responsive">
      <table id="tblVentes" class="table table-hover mb-0">
        <thead class="table-light">
          <tr>
            <th>N° Vente</th>
            <th>Client</th>
            <th>Date</th>
            <th>Total TTC</th>
            <th>Payé</th>
            <th>Reste dû</th>
            <th>Mode</th>
            <th>Statut</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($ventes)): ?>
          <tr><td colspan="9" class="text-center text-muted py-4">Aucune vente ce mois</td></tr>
        <?php else: foreach ($ventes as $v):
            $reste = max(0,$v['montant_ttc']-$v['montant_paye']);
            $pct   = $v['montant_ttc']>0 ? round($v['montant_paye']/$v['montant_ttc']*100) : 0;
        ?>
          <tr>
            <td>
              <code style="font-size:.75rem"><?=e($v['numero'])?></code>
              <div style="font-size:.7rem;color:var(--muted)"><?=$v['nb_articles']?> article(s)</div>
            </td>
            <td>
              <strong style="font-size:.83rem"><?=e($v['client'])?></strong>
              <?php if($v['telephone']): ?><div style="font-size:.71rem;color:var(--muted)"><?=e($v['telephone'])?></div><?php endif; ?>
            </td>
            <td style="font-size:.78rem"><?=fdate($v['date_vente'])?></td>
            <td><strong><?=fmtMontant($v['montant_ttc'])?></strong></td>
            <td>
              <span style="color:#10B981;font-weight:500"><?=fmtMontant($v['montant_paye'])?></span>
              <div class="prog-bar" style="margin-top:2px;width:55px">
                <div class="prog-fill" style="width:<?=$pct?>%;background:#10B981"></div>
              </div>
            </td>
            <td>
              <?php if($reste>0): ?>
                <span style="color:#EF4444;font-weight:600"><?=fmtMontant($reste)?></span>
              <?php else: ?><span class="bk">—</span><?php endif; ?>
            </td>
            <td style="font-size:.78rem"><?=e($v['mode_paiement']??'—')?></td>
            <td><?=badgePaiement($v['statut_paiement'])?></td>
            <td>
              <div style="display:flex;gap:3px">
                <a href="factures.php?vente_id=<?=$v['id']?>" class="btn btn-sm btn-outline-secondary py-0" title="Facture"><i class="bi bi-receipt"></i></a>
                <?php if($v['statut_paiement']!=='payé'&&$v['statut_paiement']!=='annulé'): ?>
                <button class="btn btn-sm btn-outline-success py-0" title="Encaisser"
                  onclick="ouvrirPaiement(<?=$v['id']?>,<?=$reste?>,'<?=e($v['numero'])?>')">
                  <i class="bi bi-cash-coin"></i>
                </button>
                <?php endif; ?>
                <?php if($v['statut_paiement']==='non payé'): ?>
                <form method="POST" style="display:inline" onsubmit="return confirm('Annuler ?')">
                  <input type="hidden" name="action" value="annuler">
                  <input type="hidden" name="id"     value="<?=$v['id']?>">
                  <button class="btn btn-sm btn-outline-danger py-0"><i class="bi bi-x-circle"></i></button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<!-- ══ MODAL VENTE ══ -->
<div class="modal fade" id="modalVente" tabindex="-1" data-bs-backdrop="static">
  <div class="modal-dialog modal-xl">
    <div class="modal-content">
      <form method="POST" id="formVente">
        <input type="hidden" name="action" value="creer">
        <div class="modal-header" style="background:var(--com-light)">
          <h5 class="modal-title"><i class="bi bi-bag-plus me-2" style="color:var(--com)"></i>Nouvelle vente</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-3 mb-3">
            <div class="col-md-4">
              <label class="fl-label">Client *</label>
              <select name="client_id" id="vClient" class="form-select" required>
                <option value="">-- Sélectionner --</option>
                <?php foreach($clients as $c): ?>
                <option value="<?=$c['id']?>" <?=$c['id']===$client_id_pre?'selected':''?>><?=e($c['nom'])?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-3">
              <label class="fl-label">Date</label>
              <input type="date" name="date_vente" class="form-control" value="<?=date('Y-m-d')?>">
            </div>
            <div class="col-md-2">
              <label class="fl-label">TVA %</label>
              <input type="number" name="tva" id="vTVA" class="form-control" value="<?=TVA_TAUX?>" min="0" step="0.01">
            </div>
            <div class="col-md-3">
              <label class="fl-label">Mode paiement</label>
              <select name="mode_paiement" class="form-select">
                <option>espèces</option><option>chèque</option>
                <option>virement</option><option>mobile money</option>
              </select>
            </div>
          </div>

          <!-- En-tête articles -->
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:.5rem">
            <span style="font-size:.75rem;font-weight:600;color:var(--com);text-transform:uppercase">🛒 Articles</span>
            <button type="button" class="btn-com" style="font-size:.76rem;padding:.28rem .75rem" id="btnAjouterArticle">
              <i class="bi bi-plus-lg"></i> Ajouter article
            </button>
          </div>
          <div style="display:grid;grid-template-columns:3fr 90px 120px 80px 120px 30px;gap:6px;font-size:.7rem;color:var(--muted);text-transform:uppercase;padding:0 4px;margin-bottom:4px;font-weight:500">
            <span>Produit</span><span>Qté</span><span>Prix unit. FCFA</span><span>Remise</span><span>Montant</span><span></span>
          </div>
          <div id="zoneArticles"></div>
          <div id="msgVide" style="text-align:center;padding:1rem;color:var(--muted);font-size:.83rem;border:2px dashed var(--border);border-radius:8px;display:block">
            <i class="bi bi-cart me-1"></i>Cliquez sur "+ Ajouter article" pour commencer
          </div>

          <!-- Totaux -->
          <div style="background:var(--com-light);border-radius:10px;padding:1rem;margin-top:.8rem">
            <div style="display:flex;justify-content:flex-end;gap:2.5rem;flex-wrap:wrap;font-size:.85rem;align-items:center">
              <div style="text-align:right">
                <div style="color:var(--muted);font-size:.72rem;text-transform:uppercase">Sous-total HT</div>
                <strong id="spanHT">0 FCFA</strong>
              </div>
              <div style="text-align:right">
                <div style="color:var(--muted);font-size:.72rem;text-transform:uppercase">TVA</div>
                <strong id="spanTVA">0 FCFA</strong>
              </div>
              <div style="background:var(--com);color:#fff;padding:.5rem 1.2rem;border-radius:8px;text-align:right;min-width:150px">
                <div style="font-size:.7rem;opacity:.8;text-transform:uppercase">Total TTC</div>
                <strong id="spanTTC" style="font-size:1.1rem">0 FCFA</strong>
              </div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-com"><i class="bi bi-check-lg me-1"></i> Enregistrer + Facture</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ MODAL PAIEMENT ══ -->
<div class="modal fade" id="modalPmt" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content">
      <form method="POST">
        <input type="hidden" name="action" value="paiement">
        <input type="hidden" name="id"     id="pmtId">
        <div class="modal-header" style="background:#D1FAE5">
          <h5 class="modal-title"><i class="bi bi-cash-coin me-2 text-success"></i>Encaisser</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <p style="font-size:.83rem">Vente : <strong id="pmtNum"></strong></p>
          <div class="mb-3">
            <label class="fl-label">Montant encaissé *</label>
            <div class="input-group">
              <input type="number" name="montant" id="pmtMt" class="form-control" min="1" step="1" required>
              <span class="input-group-text" style="font-size:.82rem">FCFA</span>
            </div>
            <div style="font-size:.75rem;color:var(--muted);margin-top:3px">Reste dû : <strong id="pmtReste"></strong></div>
          </div>
          <div>
            <label class="fl-label">Mode</label>
            <select name="mode" class="form-select">
              <option>espèces</option><option>chèque</option><option>virement</option><option>mobile money</option>
            </select>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn-success-s"><i class="bi bi-check-lg me-1"></i> Valider</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ══ TOUT LE JS EN BAS APRÈS pageClose ══ -->
<?php pageClose(); ?>

<script>
// ── Données produits ──────────────────────────────────────────
var PRODUITS = <?= json_encode(array_values(array_map(fn($p) => [
    'id'   => (int)$p['id'],
    'code' => $p['code'],
    'nom'  => $p['nom'],
    'unite'=> $p['unite'],
    'prix' => (float)$p['prix_unitaire'],
    'stock'=> (float)$p['stock'],
], $produits))) ?>;

var cptArt = 0;

// ── Initialisation DataTable ──────────────────────────────────
$(document).ready(function() {
    if ($('#tblVentes').length) {
        $('#tblVentes').DataTable({
            order:      [[2, 'desc']],
            responsive: false,
            columnDefs: [{ targets: -1, orderable: false }]
        });
    }
});

// ── Ouvrir modal vente ────────────────────────────────────────
document.getElementById('btnNouvelleVente').addEventListener('click', function() {
    new bootstrap.Modal(document.getElementById('modalVente')).show();
});

<?php if ($client_id_pre): ?>
window.addEventListener('load', function() {
    new bootstrap.Modal(document.getElementById('modalVente')).show();
});
<?php endif; ?>

// ── Ajouter article ───────────────────────────────────────────
document.getElementById('btnAjouterArticle').addEventListener('click', function() {
    ajouterArticle();
});

function ajouterArticle(data) {
    cptArt++;
    var id = cptArt;

    // Cacher le message vide
    document.getElementById('msgVide').style.display = 'none';

    // Construire le select produits
    var opts = '<option value="">-- Produit --</option>';
    for (var i = 0; i < PRODUITS.length; i++) {
        var p   = PRODUITS[i];
        var sel = (data && parseInt(data.produit_id) === p.id) ? 'selected' : '';
        opts += '<option value="' + p.id + '" data-prix="' + p.prix + '" data-unite="' + p.unite + '" ' + sel + '>'
             + '[' + p.code + '] ' + p.nom + ' (Stock: ' + p.stock.toFixed(2) + ' ' + p.unite + ')'
             + '</option>';
    }

    // Créer la ligne
    var div = document.createElement('div');
    div.id  = 'art_' + id;
    div.style.cssText = 'display:grid;grid-template-columns:3fr 90px 120px 80px 120px 30px;gap:6px;align-items:center;'
                      + 'background:#FAFAF9;border:1px solid var(--border);border-radius:8px;padding:.5rem .6rem;margin-bottom:.35rem';
    div.innerHTML
        = '<select name="prod_id[]" class="form-select form-select-sm" onchange="nzSyncPrix(this,' + id + ')">' + opts + '</select>'
        + '<input type="number" name="quantite[]"      id="nzQte_'  + id + '" class="form-control form-control-sm" min="0.001" step="0.001" placeholder="0" value="' + (data ? data.quantite : '') + '" oninput="nzCalcLigne(' + id + ')">'
        + '<input type="number" name="prix_unitaire[]" id="nzPrix_' + id + '" class="form-control form-control-sm" min="0"     step="1"     placeholder="0" value="' + (data ? data.prix_unitaire : '') + '" oninput="nzCalcLigne(' + id + ')">'
        + '<div class="input-group input-group-sm"><input type="number" name="remise[]" id="nzRem_' + id + '" class="form-control form-control-sm" min="0" max="100" step="0.1" value="' + (data ? data.remise : '0') + '" oninput="nzCalcLigne(' + id + ')"><span class="input-group-text" style="font-size:.73rem">%</span></div>'
        + '<div id="nzMt_' + id + '" style="font-size:.82rem;font-weight:600;color:var(--com);text-align:right;white-space:nowrap">0 FCFA</div>'
        + '<button type="button" class="btn btn-sm btn-outline-danger py-0 px-1" onclick="nzSuppArt(' + id + ')"><i class="bi bi-x-lg"></i></button>';

    document.getElementById('zoneArticles').appendChild(div);

    // Pré-remplir si données existantes
    if (data) {
        var sel = div.querySelector('select');
        nzSyncPrix(sel, id);
        nzCalcLigne(id);
    }
    nzRecalc();
}

function nzSyncPrix(sel, idx) {
    var opt  = sel.options[sel.selectedIndex];
    var el   = document.getElementById('nzPrix_' + idx);
    if (el && (!el.value || parseFloat(el.value) === 0) && opt.dataset.prix) {
        el.value = opt.dataset.prix;
    }
    nzCalcLigne(idx);
}

function nzCalcLigne(idx) {
    var qte  = parseFloat(document.getElementById('nzQte_'  + idx)?.value) || 0;
    var prix = parseFloat(document.getElementById('nzPrix_' + idx)?.value) || 0;
    var rem  = parseFloat(document.getElementById('nzRem_'  + idx)?.value) || 0;
    var mt   = qte * prix * (1 - rem / 100);
    var el   = document.getElementById('nzMt_' + idx);
    if (el) el.textContent = fmtFCFA(mt);
    nzRecalc();
}

function nzRecalc() {
    var ht = 0;
    document.querySelectorAll('[id^="nzMt_"]').forEach(function(el) {
        var v = el.textContent.replace(/\s/g, '').replace('FCFA', '').replace(',', '.');
        ht += parseFloat(v) || 0;
    });
    var tva    = parseFloat(document.getElementById('vTVA').value) || 0;
    var tva_mt = ht * tva / 100;
    var ttc    = ht + tva_mt;
    document.getElementById('spanHT').textContent  = fmtFCFA(ht);
    document.getElementById('spanTVA').textContent = fmtFCFA(tva_mt);
    document.getElementById('spanTTC').textContent = fmtFCFA(ttc);
}

function nzSuppArt(id) {
    var el = document.getElementById('art_' + id);
    if (el) el.remove();
    if (!document.getElementById('zoneArticles').children.length) {
        document.getElementById('msgVide').style.display = 'block';
    }
    nzRecalc();
}

// Recalcul au changement TVA
document.getElementById('vTVA').addEventListener('input', nzRecalc);

// ── Encaisser ─────────────────────────────────────────────────
function ouvrirPaiement(id, reste, numero) {
    document.getElementById('pmtId').value = id;
    document.getElementById('pmtNum').textContent  = numero;
    document.getElementById('pmtMt').value  = Math.round(reste);
    document.getElementById('pmtMt').max    = Math.round(reste);
    document.getElementById('pmtReste').textContent = fmtFCFA(reste);
    new bootstrap.Modal(document.getElementById('modalPmt')).show();
}

// Reset modal vente
document.getElementById('modalVente').addEventListener('hidden.bs.modal', function() {
    document.getElementById('zoneArticles').innerHTML = '';
    document.getElementById('msgVide').style.display  = 'block';
    document.getElementById('formVente').reset();
    cptArt = 0;
    nzRecalc();
});
</script>
