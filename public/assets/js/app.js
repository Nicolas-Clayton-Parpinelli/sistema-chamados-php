/*
 * Comportamentos progressivos: o sistema funciona sem JavaScript; aqui só melhoramos a experiência.
 * Carregado como módulo (escopo próprio, modo estrito e execução depois do HTML).
 */

const POLL_INTERVAL_MS = 60_000;

/** Menu lateral no celular: abre/fecha pelo botão, fecha ao clicar fora ou com Esc. */
function initMobileMenu() {
    const app = document.querySelector('.app');
    const toggle = document.querySelector('[data-menu-toggle]');
    if (!app || !toggle) {
        return;
    }
    const setOpen = (open) => {
        app.classList.toggle('nav-open', open);
        toggle.setAttribute('aria-expanded', String(open));
    };
    toggle.addEventListener('click', () => setOpen(!app.classList.contains('nav-open')));
    app.addEventListener('click', (event) => {
        if (app.classList.contains('nav-open') && !event.target.closest('.sidebar, [data-menu-toggle]')) {
            setOpen(false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && app.classList.contains('nav-open')) {
            setOpen(false);
            toggle.focus();
        }
    });
}

/** <form data-confirm="Mensagem">: confirma ações sensíveis e evita envio duplo (dois cliques em "Aceitar OS"). */
function initFormGuards() {
    document.addEventListener('submit', (event) => {
        const form = event.target;
        const message = form.getAttribute('data-confirm');
        if (message && !window.confirm(message)) {
            event.preventDefault();
            return;
        }
        const button = form.querySelector('button[type="submit"]');
        if (button) {
            window.setTimeout(() => { button.disabled = true; }, 0);
        }
    });
    // Voltar pelo navegador restaura a página do cache: reabilita os botões.
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('button[type="submit"]:disabled').forEach((button) => { button.disabled = false; });
    });
}

/** Contas de demonstração: um clique preenche e envia o login. */
function initDemoLogin() {
    const form = document.querySelector('[data-login-form]');
    if (!form) {
        return;
    }
    document.querySelectorAll('[data-demo-email]').forEach((button) => {
        button.addEventListener('click', () => {
            form.elements.email.value = button.dataset.demoEmail;
            form.elements.password.value = button.dataset.demoPassword;
            form.requestSubmit();
        });
    });
}

/** Mostra os arquivos escolhidos (nome e tamanho) antes do envio. */
function initFileLists() {
    const formatSize = (bytes) => (bytes > 1_048_576 ? `${(bytes / 1_048_576).toFixed(1)} MB` : `${Math.ceil(bytes / 1024)} KB`);
    document.querySelectorAll('[data-file-input]').forEach((input) => {
        const list = document.getElementById(input.dataset.fileInput);
        if (!list) {
            return;
        }
        input.addEventListener('change', () => {
            list.replaceChildren(...Array.from(input.files, (file) => {
                const item = document.createElement('li');
                item.textContent = `${file.name} (${formatSize(file.size)})`;
                return item;
            }));
        });
    });
}

/** Contador de notificações atualizado periodicamente, só com a aba visível. */
function initNotificationPolling() {
    const badge = document.querySelector('[data-notification-count]');
    if (!badge) {
        return;
    }
    const label = document.querySelector('[data-notification-label]');
    const refresh = async () => {
        if (document.hidden) {
            return;
        }
        try {
            const response = await fetch('/notifications/summary', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!response.ok) {
                return;
            }
            const { unread } = await response.json();
            badge.textContent = unread > 99 ? '99+' : String(unread);
            badge.hidden = unread === 0;
            if (label) {
                label.textContent = `${unread} notificações não lidas`;
            }
        } catch {
            // Rede instável: tenta de novo no próximo ciclo.
        }
    };
    window.setInterval(refresh, POLL_INTERVAL_MS);
    document.addEventListener('visibilitychange', refresh);
}

initMobileMenu();
initFormGuards();
initDemoLogin();
initFileLists();
initNotificationPolling();
