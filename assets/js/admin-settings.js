/**
 * Pestañas y ayudas de WooCommerce → YoLogistico.
 * Los paneles viven en el mismo formulario: al guardar se envía todo.
 */
(function () {
  function activate(tabId, tabs, panels) {
    tabs.forEach(function (tab) {
      var active = tab.getAttribute('data-yl-tab') === tabId;
      tab.classList.toggle('nav-tab-active', active);
      tab.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    panels.forEach(function (panel) {
      var show = panel.getAttribute('data-yl-panel') === tabId;
      panel.hidden = !show;
      panel.classList.toggle('is-active', show);
    });
    try {
      var url = new URL(window.location.href);
      url.searchParams.set('yl_tab', tabId);
      window.history.replaceState(null, '', url.toString());
      // Tras Guardar, options.php vuelve al referer: debe incluir la pestaña activa.
      document.querySelectorAll('input[name="_wp_http_referer"]').forEach(function (input) {
        input.value = url.pathname + url.search;
      });
    } catch (e) {
      // Navegadores viejos: la pestaña igual cambia en pantalla.
    }
  }

  function bindSecretToggle(root) {
    var btn = root.querySelector('[data-yl-toggle-secret]');
    var input = root.querySelector('#yl-secret');
    if (!btn || !input) {
      return;
    }
    var showLabel = (window.ylSettingsL10n && window.ylSettingsL10n.show) || 'Mostrar';
    var hideLabel = (window.ylSettingsL10n && window.ylSettingsL10n.hide) || 'Ocultar';

    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.textContent = show ? hideLabel : showLabel;
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    });
  }

  function init() {
    var root = document.getElementById('yl-yologistico-settings');
    if (!root) {
      return;
    }
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-yl-tab]'));
    var panels = Array.prototype.slice.call(root.querySelectorAll('[data-yl-panel]'));
    if (!tabs.length || !panels.length) {
      return;
    }

    var initial = root.getAttribute('data-yl-active-tab') || 'connection';
    activate(initial, tabs, panels);

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function (event) {
        event.preventDefault();
        activate(tab.getAttribute('data-yl-tab'), tabs, panels);
      });
    });

    bindSecretToggle(root);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
