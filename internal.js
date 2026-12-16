(() => {
  'use strict';

  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

  if (!document.querySelector('link[href*="nav-flat.css"]')) {
    const navStyles = document.createElement('link');
    navStyles.rel = 'stylesheet';
    navStyles.href = '/nav-flat.css?v=20261126-1';
    document.head.appendChild(navStyles);
  }

  const normalizePath = path => path.replace(/\.html$/, '').replace(/\/index$/, '/').replace(/\/$/, '') || '/';
  const current = normalizePath(location.pathname);
  const menu = $('[data-menu]');
  const menuToggle = $('[data-menu-toggle]');

  if (menu) {
    menu.setAttribute('aria-label', (window.weloraT || (s => s))('Navigazione principale'));

    $$('a', menu).forEach(link => {
      const href = link.getAttribute('href') || '';
      const target = normalizePath(new URL(href, location.href).pathname);
      const editorial = target === '/risorse' && (/^\/(academy|guide)(\/|$)/.test(current));
      if (target === current || editorial) link.setAttribute('aria-current', 'page');
      else link.removeAttribute('aria-current');
      link.addEventListener('click', () => {
        menu.classList.remove('open');
        menuToggle?.setAttribute('aria-expanded', 'false');
      });
    });
  }

  const headerCta = $('.header-cta');
  if (headerCta && !$('.header-actions')) {
    const actions = document.createElement('div');
    actions.className = 'header-actions';
    const login = document.createElement('a');
    login.className = 'header-login';
    login.href = 'https://portal.welora.it/';
    login.textContent = (window.weloraT || (s => s))('Accedi');
    login.setAttribute('aria-label', (window.weloraT || (s => s))('Accedi al portale Welora'));
    headerCta.before(actions);
    actions.append(login, headerCta);
    const langSwitch = $('.lang-switch');
    if (langSwitch) actions.prepend(langSwitch);
  }

  const header = $('[data-header]');
  const updateHeader = () => header?.classList.toggle('scrolled', window.scrollY > 18);
  updateHeader();
  window.addEventListener('scroll', updateHeader, { passive: true });

  menuToggle?.addEventListener('click', () => {
    const open = menu?.classList.toggle('open') ?? false;
    menuToggle.setAttribute('aria-expanded', String(open));
  });

  $$('[data-year]').forEach(el => { el.textContent = String(new Date().getFullYear()); });

  const contactForm = $('[data-contact-form]');
  if (contactForm) {
    const status = $('[data-contact-status]', contactForm);
    const submitButton = $('button[type="submit"]', contactForm);
    const query = new URLSearchParams(location.search);
    const requestedReason = query.get('reason');
    const reasonSelect = $('select[name="reason"]', contactForm);
    if (requestedReason && reasonSelect && [...reasonSelect.options].some(option => option.value === requestedReason)) {
      reasonSelect.value = requestedReason;
    }
    const formResult = query.get('form');

    if (formResult === 'success' && status) {
      status.textContent = (window.weloraT || (s => s))('Richiesta inviata. Controlla la tua email per la conferma.');
      status.classList.add('success');
    } else if (formResult === 'error' && status) {
      status.textContent = (window.weloraT || (s => s))('Invio non riuscito. Usa uno dei contatti diretti indicati nella pagina.');
      status.classList.add('error');
    }

    contactForm.addEventListener('submit', async event => {
      event.preventDefault();

      if (!contactForm.checkValidity()) {
        contactForm.reportValidity();
        return;
      }

      if (submitButton) {
        submitButton.disabled = true;
        submitButton.dataset.originalText = submitButton.textContent || (window.weloraT || (s => s))('Invia richiesta');
        submitButton.textContent = (window.weloraT || (s => s))('Invio in corso…');
      }
      if (status) {
        status.textContent = '';
        status.classList.remove('success', 'error');
      }

      try {
        const response = await fetch(contactForm.action, {
          method: 'POST',
          body: new FormData(contactForm),
          headers: {
            'X-Requested-With': 'XMLHttpRequest',
            'Accept': 'application/json'
          }
        });

        let payload = null;
        try {
          payload = await response.json();
        } catch (_) {
          throw new Error((window.weloraT || (s => s))('Il server non ha restituito una risposta valida.'));
        }

        if (!response.ok || !payload?.ok) {
          throw new Error((window.weloraLang ? '' : payload?.message) || (window.weloraT || (s => s))('Invio non riuscito.'));
        }

        contactForm.reset();
        if (status) {
          status.textContent = (window.weloraLang ? '' : payload.message) || (window.weloraT || (s => s))('Richiesta inviata.');
          status.classList.add('success');
        }
      } catch (error) {
        if (status) {
          status.textContent = `${error.message || (window.weloraT || (s => s))('Invio non riuscito.')} ${(window.weloraT || (s => s))('In alternativa usa uno dei contatti diretti indicati nella pagina.')}`;
          status.classList.add('error');
        }
      } finally {
        if (submitButton) {
          submitButton.disabled = false;
          submitButton.textContent = submitButton.dataset.originalText || (window.weloraT || (s => s))('Invia richiesta');
        }
      }
    });
  }
})();

// Chiude la tendina «Per chi» quando si clicca fuori.
document.addEventListener('click', event => {
  document.querySelectorAll('.nav-group[open]').forEach(group => { if (!group.contains(event.target)) group.removeAttribute('open'); });
});
