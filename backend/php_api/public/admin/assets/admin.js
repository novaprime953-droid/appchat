// Reuse the desktop sidebar without duplicating its permission-filtered links.
(() => {
  const drawer = document.getElementById('admin-navigation');
  const toggle = document.getElementById('navigation-toggle');
  const close = document.getElementById('navigation-close');
  const backdrop = document.getElementById('navigation-backdrop');
  const header = document.getElementById('mobile-header');
  const main = document.querySelector('.main');
  if (!drawer || !toggle || !close || !backdrop || !header || !main) return;

  const mobile = window.matchMedia('(max-width: 760px)');
  let isOpen = false;
  let scrollY = 0;
  let lastFocused = document.activeElement;
  const focusableItems = () => Array.from(drawer.querySelectorAll(
    'a[href], button, input, select, textarea, summary, [tabindex]'
  )).filter((item) => item.tabIndex >= 0 && !item.disabled &&
    !item.closest('[inert]') && item.getClientRects().length &&
    getComputedStyle(item).visibility !== 'hidden');

  function closeDrawer(restoreFocus = true) {
    const wasOpen = isOpen;
    isOpen = false;
    main.inert = false;
    header.inert = false;
    toggle.setAttribute('aria-expanded', 'false');
    drawer.classList.remove('is-open');
    drawer.removeAttribute('role');
    drawer.removeAttribute('aria-modal');
    backdrop.hidden = true;
    document.documentElement.classList.remove('navigation-open');
    document.body.style.removeProperty('--navigation-scroll-top');
    if (wasOpen) window.scrollTo(0, scrollY);
    if (wasOpen && restoreFocus && mobile.matches) toggle.focus({ preventScroll: true });
    drawer.inert = mobile.matches;
  }

  function openDrawer() {
    if (!mobile.matches || isOpen) return;
    isOpen = true;
    scrollY = window.scrollY;
    document.body.style.setProperty('--navigation-scroll-top', `-${scrollY}px`);
    document.documentElement.classList.add('navigation-open');
    drawer.inert = false;
    drawer.classList.add('is-open');
    drawer.setAttribute('role', 'dialog');
    drawer.setAttribute('aria-modal', 'true');
    backdrop.hidden = false;
    toggle.setAttribute('aria-expanded', 'true');
    close.focus({ preventScroll: true });
    drawer.scrollTop = 0;
    main.inert = true;
    header.inert = true;
  }

  toggle.addEventListener('click', openDrawer);
  close.addEventListener('click', () => closeDrawer());
  backdrop.addEventListener('click', () => closeDrawer());
  drawer.addEventListener('click', (event) => {
    const link = event.target.closest('a[href]');
    // Disclosure controls must remain open for their existing submenu handler.
    if (isOpen && link && !link.hasAttribute('aria-expanded') && link.getAttribute('role') !== 'button') {
      closeDrawer();
    }
  });
  document.addEventListener('keydown', (event) => {
    if (!isOpen) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      closeDrawer();
    } else if (event.key === 'Tab') {
      const items = focusableItems();
      const first = items[0] || drawer;
      const last = items[items.length - 1] || drawer;
      if (event.shiftKey && (document.activeElement === first || document.activeElement === drawer)) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }
  });
  document.addEventListener('focusin', (event) => {
    lastFocused = event.target;
    if (isOpen && !drawer.contains(event.target)) close.focus({ preventScroll: true });
  });
  function syncViewport() {
    // CSS can hide and blur a control before the media-query event is delivered.
    const focused = document.activeElement === document.body ? lastFocused : document.activeElement;
    const focusWasInDrawer = drawer.contains(focused);
    closeDrawer(false);
    if (mobile.matches && focusWasInDrawer) {
      toggle.focus({ preventScroll: true });
    } else if (!mobile.matches && (focused === toggle || focused === close)) {
      const target = drawer.querySelector('a.active') || focusableItems()[0] || drawer;
      target.focus({ preventScroll: true });
    }
  }
  mobile.addEventListener('change', syncViewport);
  window.addEventListener('pagehide', () => closeDrawer(false));
  window.addEventListener('pageshow', syncViewport);
  syncViewport();
})();

document.addEventListener('change', (event) => {
  const input = event.target;
  if (!(input instanceof HTMLInputElement) || !input.classList.contains('custom-file-input')) {
    return;
  }

  const wrapper = input.closest('.admin-file-upload');
  const filename = wrapper ? wrapper.querySelector('.admin-file-name') : null;
  if (!filename) {
    return;
  }

  filename.textContent = input.files && input.files.length
    ? input.files[0].name
    : filename.dataset.empty || 'No file selected';
});
