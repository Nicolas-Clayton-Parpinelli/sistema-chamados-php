/*
 * Comportamentos progressivos: o sistema funciona sem JavaScript; aqui só melhoramos a experiência.
 */
(function () {
    'use strict';

    // Menu lateral no celular.
    const app = document.querySelector('.app');
    const toggle = document.querySelector('[data-menu-toggle]');
    if (app && toggle) {
        toggle.addEventListener('click', function () {
            const open = app.classList.toggle('nav-open');
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        app.addEventListener('click', function (event) {
            if (app.classList.contains('nav-open') && !event.target.closest('.sidebar') && !event.target.closest('[data-menu-toggle]')) {
                app.classList.remove('nav-open');
                toggle.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && app.classList.contains('nav-open')) {
                app.classList.remove('nav-open');
                toggle.setAttribute('aria-expanded', 'false');
                toggle.focus();
            }
        });
    }

    // Confirmação antes de ações sensíveis: <form data-confirm="Mensagem">.
    document.addEventListener('submit', function (event) {
        const form = event.target;
        const message = form.getAttribute('data-confirm');
        if (message && !window.confirm(message)) {
            event.preventDefault();
            return;
        }
        // Evita envio duplo (ex.: dois cliques em "Aceitar OS").
        const button = form.querySelector('button[type="submit"]');
        if (button && !form.hasAttribute('data-allow-resubmit')) {
            window.setTimeout(function () { button.disabled = true; }, 0);
        }
    });

    // Contas de demonstração: preenche o formulário de login.
    document.querySelectorAll('[data-demo-email]').forEach(function (button) {
        button.addEventListener('click', function () {
            const form = document.querySelector('[data-login-form]');
            if (!form) { return; }
            form.querySelector('[name="email"]').value = button.getAttribute('data-demo-email');
            form.querySelector('[name="password"]').value = button.getAttribute('data-demo-password');
            form.requestSubmit ? form.requestSubmit() : form.submit();
        });
    });

    // Lista os arquivos escolhidos antes do envio.
    document.querySelectorAll('[data-file-input]').forEach(function (input) {
        const list = document.getElementById(input.getAttribute('data-file-input'));
        input.addEventListener('change', function () {
            if (!list) { return; }
            list.textContent = '';
            Array.from(input.files).forEach(function (file) {
                const item = document.createElement('li');
                const size = file.size > 1048576 ? (file.size / 1048576).toFixed(1) + ' MB' : Math.ceil(file.size / 1024) + ' KB';
                item.textContent = file.name + ' (' + size + ')';
                list.appendChild(item);
            });
        });
    });

    // Contador de notificações atualizado a cada 60 s (sem recarregar a página).
    const badge = document.querySelector('[data-notification-count]');
    if (badge) {
        const refresh = function () {
            if (document.hidden) { return; }
            fetch('/notifications/summary', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (response) { return response.ok ? response.json() : null; })
                .then(function (data) {
                    if (!data) { return; }
                    badge.textContent = data.unread > 99 ? '99+' : String(data.unread);
                    badge.hidden = data.unread === 0;
                    const label = document.querySelector('[data-notification-label]');
                    if (label) { label.textContent = data.unread + ' notificações não lidas'; }
                })
                .catch(function () { /* rede instável: tenta de novo no próximo ciclo */ });
        };
        window.setInterval(refresh, 60000);
        document.addEventListener('visibilitychange', function () { if (!document.hidden) { refresh(); } });
    }
})();
