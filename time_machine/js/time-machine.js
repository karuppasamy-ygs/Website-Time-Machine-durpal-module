(function (Drupal, once) {
  'use strict';

  Drupal.behaviors.timeMachineStatusPoller = {
    attach: function (context) {
      const overlays = once('tm-poller', '.tm-fullscreen-overlay[data-preview-status="starting"]', context);
      overlays.forEach(function (overlay) {
        const statusUrl = overlay.getAttribute('data-status-url');
        const label = overlay.getAttribute('data-snapshot-label') || 'Historical';
        if (!statusUrl) {
          return;
        }

        const titleEl = overlay.querySelector('.tm-modal-title');
        const msgEl = overlay.querySelector('.tm-preview-message');
        const barEl = overlay.querySelector('.progress__bar');
        const pctEl = overlay.querySelector('.progress__percentage');
        const openBtn = overlay.querySelector('.tm-open-preview-btn');
        const reloadBtn = overlay.querySelector('.tm-reload-btn');

        const timer = window.setInterval(function () {
          fetch(statusUrl, {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
          })
            .then(function (resp) { return resp.json(); })
            .then(function (data) {
              if (!data || !data.ok) {
                return;
              }
              if (msgEl && data.status_message) {
                msgEl.textContent = data.status_message;
              }
              if (typeof data.progress === 'number') {
                if (barEl) {
                  barEl.style.width = data.progress + '%';
                }
                if (pctEl) {
                  pctEl.textContent = data.progress + '%';
                }
              }

              if (data.status === 'ready') {
                window.clearInterval(timer);
                overlay.setAttribute('data-preview-status', 'ready');
                if (barEl) {
                  barEl.style.width = '100%';
                  barEl.style.backgroundColor = '#0d7a5f';
                }
                if (pctEl) {
                  pctEl.textContent = '100%';
                }
                if (titleEl) {
                  titleEl.textContent = label + ' Preview Ready';
                }
                if (openBtn && data.preview_url) {
                  openBtn.href = data.preview_url;
                  openBtn.removeAttribute('hidden');
                }
                if (reloadBtn) {
                  reloadBtn.removeAttribute('hidden');
                }
              } else if (data.status && data.status !== 'starting') {
                window.clearInterval(timer);
                overlay.setAttribute('data-preview-status', data.status);
                if (titleEl) {
                  titleEl.textContent = 'Preview Provisioning Failed';
                }
                if (barEl) {
                  barEl.style.backgroundColor = '#b42318';
                }
                if (reloadBtn) {
                  reloadBtn.removeAttribute('hidden');
                }
              }
            })
            .catch(function () {
              // Keep polling silently on transient errors.
            });
        }, 2000);
      });
    }
  };
})(Drupal, once);
