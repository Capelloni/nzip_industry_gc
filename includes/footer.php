
  <!-- ══════════════════ FOOTER SCRIPTS ══════════════════ -->

  <!-- Bootstrap 5 JS -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

  <!-- jQuery (requis par DataTables) -->
  <script src="https://code.jquery.com/jquery-3.7.0.min.js"></script>

  <!-- DataTables + Buttons -->
  <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
  <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
  <script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

  <!-- SweetAlert2 -->
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

  <!-- Chart.js -->
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

  <!-- Script global NZIP -->
  <script src="<?= ASSETS_URL ?>/js/app.js"></script>

  <script>
  // ══════════════════════════════════════════════════════════
  //  NZIP INDUSTRY GC — Scripts globaux
  // ══════════════════════════════════════════════════════════

  // ── Configuration DataTables par défaut ──
  $.extend(true, $.fn.dataTable.defaults, {
    language: {
      url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/fr-FR.json'
    },
    pageLength: <?= ITEMS_PER_PAGE ?>,
    responsive: true,
    dom: "<'row'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6'f>>" +
         "<'row'<'col-sm-12'tr>>" +
         "<'row'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
  });

  // ── Configuration SweetAlert2 par défaut ──
  const Toast = Swal.mixin({
    toast: true,
    position: 'top-end',
    showConfirmButton: false,
    timer: 3500,
    timerProgressBar: true,
  });

  // ── Fonctions globales utilitaires ──

  /**
   * Affiche un toast de succès
   * Usage : toastSuccess('Enregistrement réussi !');
   */
  function toastSuccess(msg) {
    Toast.fire({ icon: 'success', title: msg });
  }

  /**
   * Affiche un toast d'erreur
   */
  function toastError(msg) {
    Toast.fire({ icon: 'error', title: msg });
  }

  /**
   * Affiche un toast d'avertissement
   */
  function toastWarning(msg) {
    Toast.fire({ icon: 'warning', title: msg });
  }

  /**
   * Demande confirmation avant une action destructive
   * Usage : confirmAction('Supprimer cet élément ?').then(ok => { if (ok) ... });
   */
  function confirmAction(msg = 'Êtes-vous sûr ?', confirmText = 'Oui, continuer') {
    return Swal.fire({
      title: msg,
      icon: 'warning',
      showCancelButton: true,
      confirmButtonColor: '#C8571B',
      cancelButtonColor: '#6B7280',
      confirmButtonText: confirmText,
      cancelButtonText: 'Annuler',
      reverseButtons: true,
    }).then(result => result.isConfirmed);
  }

  /**
   * Requête AJAX POST avec token CSRF automatique
   * Usage : ajax('modules/stocks/ajax_stocks.php', {action:'supprimer', id:3}).then(data => ...)
   */
  function ajax(url, data = {}) {
    data.csrf_token = '<?= $_SESSION['csrf_token'] ?? '' ?>';
    return fetch('<?= BASE_URL ?>/' + url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify(data),
    })
    .then(r => r.json())
    .catch(err => {
      console.error('Erreur AJAX :', err);
      toastError('Erreur réseau. Veuillez réessayer.');
      throw err;
    });
  }

  /**
   * Suppression AJAX générique avec confirmation
   * Usage : supprimerElement('modules/stocks/ajax_stocks.php', 5, tableInstance);
   */
  async function supprimerElement(ajaxUrl, id, table = null) {
    const ok = await confirmAction('Supprimer cet élément ?', 'Oui, supprimer');
    if (!ok) return;
    const data = await ajax(ajaxUrl, { action: 'supprimer', id });
    if (data.success) {
      toastSuccess(data.message || 'Suppression réussie.');
      if (table) table.ajax.reload(null, false);
      else location.reload();
    } else {
      toastError(data.message || 'Erreur lors de la suppression.');
    }
  }

  /**
   * Plein écran
   */
  function toggleFullscreen() {
    const icon = document.getElementById('fsIcon');
    if (!document.fullscreenElement) {
      document.documentElement.requestFullscreen();
      if (icon) icon.className = 'bi bi-fullscreen-exit';
    } else {
      document.exitFullscreen();
      if (icon) icon.className = 'bi bi-fullscreen';
    }
  }

  /**
   * Recherche globale (produits, clients, employés)
   */
  let searchTimeout;
  function rechercheGlobale(q) {
    clearTimeout(searchTimeout);
    const box = document.getElementById('searchResults');
    if (q.length < 2) { box.style.display = 'none'; return; }
    searchTimeout = setTimeout(() => {
      ajax('modules/dashboard/ajax_search.php', { q })
        .then(data => {
          if (!data.results || data.results.length === 0) {
            box.innerHTML = '<div style="padding:.75rem 1rem;font-size:.82rem;color:#9A7B6A;">Aucun résultat</div>';
          } else {
            box.innerHTML = data.results.map(r =>
              `<a href="${r.url}" style="display:flex;align-items:center;gap:8px;padding:.55rem 1rem;font-size:.82rem;text-decoration:none;color:#2C1A0E;border-bottom:1px solid #F5F0EB;">
                <i class="bi ${r.icon}" style="color:#C8571B;font-size:13px;"></i>
                <div><div style="font-weight:500;">${r.label}</div><div style="font-size:.72rem;color:#9A7B6A;">${r.type}</div></div>
              </a>`
            ).join('');
          }
          box.style.display = 'block';
        });
    }, 300);
  }

  // Fermer la recherche au clic dehors
  document.addEventListener('click', e => {
    if (!e.target.closest('.topbar-search')) {
      const box = document.getElementById('searchResults');
      if (box) box.style.display = 'none';
    }
  });

  // ── Ajuster le layout selon sidebar ──
  document.addEventListener('DOMContentLoaded', () => {
    // Topbar s'adapte à la sidebar
    const topbar = document.getElementById('topbar');
    const sidebar = document.getElementById('sidebar');
    if (topbar && sidebar) {
      topbar.style.left = getComputedStyle(document.documentElement)
        .getPropertyValue('--nzip-sidebar-w').trim();
    }

    // Messages flash auto-disparition
    document.querySelectorAll('.alert-dismissible').forEach(el => {
      setTimeout(() => {
        const bsAlert = bootstrap.Alert.getOrCreateInstance(el);
        if (bsAlert) bsAlert.close();
      }, 5000);
    });
  });
  </script>

</body>
</html>
