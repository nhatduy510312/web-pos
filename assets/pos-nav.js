(function () {
  'use strict';

  const nav = document.querySelector('[data-pos-navigation]');
  if (!nav) return;

  const toggle = nav.querySelector('[data-nav-toggle]');
  const menu = nav.querySelector('#posNavigationMenu');
  const csrfToken = nav.dataset.csrfToken || '';

  function closeMenu() {
    nav.classList.remove('nav-open');
    if (toggle) toggle.setAttribute('aria-expanded', 'false');
    nav.querySelectorAll('details[open]').forEach(details => { details.open = false; });
  }

  if (toggle && menu) {
    toggle.addEventListener('click', function () {
      if (nav.classList.contains('nav-open')) {
        closeMenu();
      } else {
        nav.classList.add('nav-open');
        toggle.setAttribute('aria-expanded', 'true');
      }
    });
  }

  nav.querySelectorAll('details').forEach(function (details) {
    details.addEventListener('toggle', function () {
      if (!details.open) return;
      nav.querySelectorAll('details[open]').forEach(function (other) {
        if (other !== details) other.removeAttribute('open');
      });
    });
  });

  document.addEventListener('click', function (event) {
    if (!nav.contains(event.target)) closeMenu();
  });

  nav.addEventListener('keydown', function (event) {
    if (event.key !== 'Escape') return;
    const openGroup = nav.querySelector('details[open]');
    if (openGroup) {
      openGroup.open = false;
      openGroup.querySelector('summary').focus();
    } else if (nav.classList.contains('nav-open')) {
      closeMenu();
      toggle.focus();
    }
  });

  window.matchMedia('(max-width: 1120px)').addEventListener('change', closeMenu);

  document.querySelectorAll('form[method="post"]').forEach(function (form) {
    if (csrfToken && !form.querySelector('input[name="csrf_token"]')) {
      const token = document.createElement('input');
      token.type = 'hidden';
      token.name = 'csrf_token';
      token.value = csrfToken;
      form.appendChild(token);
    }

    form.addEventListener('submit', function () {
      const submitter = form.querySelector('button[type="submit"]:focus, input[type="submit"]:focus');
      if (!submitter || submitter.dataset.allowMultipleSubmit === 'true') return;
      window.setTimeout(function () {
        submitter.disabled = true;
        submitter.setAttribute('aria-disabled', 'true');
      }, 0);
    });
  });

  const clock = nav.querySelector('#navClock');
  if (clock) {
    const tick = function () {
      const date = new Date();
      const pad = function (number) { return String(number).padStart(2, '0'); };
      clock.textContent = pad(date.getHours()) + ':' + pad(date.getMinutes()) + ' · '
        + pad(date.getDate()) + '/' + pad(date.getMonth() + 1);
    };
    tick();
    window.setInterval(tick, 30000);
  }
})();
