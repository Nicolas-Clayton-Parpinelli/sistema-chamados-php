/*
 * Comportamentos progressivos: o sistema funciona sem JavaScript; aqui só melhoramos a experiência.
 * Carregado como módulo (escopo próprio, modo estrito e execução depois do HTML).
 */

const POLL_INTERVAL_MS = 60_000;

/** Plural simples em português: plural(1, 'arquivo', 'arquivos') → "1 arquivo". */
const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;

/**
 * Menu lateral no celular, que se comporta como um diálogo. Fechado, ele fica fora do Tab
 * (visibility no CSS). Aberto, o resto da página fica inert (nem Tab nem o cursor do leitor de
 * tela chegam lá), o Tab circula dentro do menu e o botão "Fechar", o Esc ou um toque fora fecham
 * devolvendo o foco ao botão que abriu.
 */
function initMobileMenu() {
    const app = document.querySelector('.app');
    const toggle = document.querySelector('[data-menu-toggle]');
    const sidebar = document.getElementById('menu-principal');
    if (!app || !toggle || !sidebar) {
        return;
    }
    const outside = [document.querySelector('.main'), document.querySelector('.skip-link')].filter(Boolean);
    const isOpen = () => app.classList.contains('nav-open');
    const focusables = () => Array.from(sidebar.querySelectorAll('a[href], button:not([disabled])'))
        .filter((element) => element.offsetParent !== null);
    const setOpen = (open, returnFocus = true) => {
        app.classList.toggle('nav-open', open);
        outside.forEach((element) => { element.inert = open; });
        toggle.setAttribute('aria-expanded', String(open));
        if (open) {
            focusables()[0]?.focus();
        } else if (returnFocus) {
            toggle.focus();
        }
    };
    toggle.addEventListener('click', () => setOpen(!isOpen()));
    sidebar.querySelector('[data-menu-close]')?.addEventListener('click', () => setOpen(false));
    app.addEventListener('click', (event) => {
        if (isOpen() && !event.target.closest('.sidebar, [data-menu-toggle]')) {
            setOpen(false, false);
        }
    });
    document.addEventListener('keydown', (event) => {
        if (!isOpen()) {
            return;
        }
        if (event.key === 'Escape') {
            setOpen(false);
            return;
        }
        if (event.key === 'Tab') {
            const items = focusables();
            const first = items[0];
            const last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
    // Voltando para a tela larga com o menu aberto: fecha sem roubar o foco. O ponto de quebra
    // fica só no CSS; aqui basta ver se o botão do menu sumiu (display: none no desktop).
    window.addEventListener('resize', () => {
        if (isOpen() && toggle.offsetParent === null) {
            setOpen(false, false);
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

/**
 * Formulário que voltou com erro: o foco vai ao primeiro campo marcado como inválido. O leitor de
 * tela anuncia o rótulo e a mensagem de erro (aria-describedby), e quem digita já corrige ali.
 */
function focusFirstInvalidField() {
    const field = document.querySelector('[aria-invalid="true"]:not([disabled])');
    if (field && !document.querySelector('[autofocus]')) {
        field.focus();
    }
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
        const status = input.closest('.file-drop')?.querySelector('[data-file-status]');
        input.addEventListener('change', () => {
            list.replaceChildren(...Array.from(input.files, (file) => {
                const item = document.createElement('li');
                item.textContent = `${file.name} (${formatSize(file.size)})`;
                return item;
            }));
            if (status) {
                status.textContent = input.files.length === 0
                    ? 'Nenhum arquivo escolhido'
                    : plural(input.files.length, 'arquivo escolhido', 'arquivos escolhidos');
            }
        });
    });
}

/** Contador de notificações atualizado periodicamente, só com a aba visível. */
function initNotificationPolling() {
    const badge = document.querySelector('[data-notification-count]');
    if (!badge) {
        return;
    }
    const link = document.querySelector('[data-notification-link]');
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
            if (link) {
                link.setAttribute('aria-label', unread === 0 ? 'Notificações' : `Notificações: ${plural(unread, 'não lida', 'não lidas')}`);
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
focusFirstInvalidField();
initDemoLogin();
initFileLists();
initNotificationPolling();
