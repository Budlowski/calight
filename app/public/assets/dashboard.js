// Übersicht: Reiter „Offene Vorgänge“ (Tastatur: Pfeile, Pos1, Ende) und Wochenwechsel in
// „Meine Woche“. Der Wochenwechsel lädt dieselbe Seite (/dashboard?week=…) und tauscht nur den
// Bereich aus; ohne JavaScript funktionieren die Links als normale Seitenaufrufe.
(() => {
  for (const root of document.querySelectorAll('[data-dash-tabs]')) {
    const tabs = [...root.querySelectorAll('[role="tab"]')];
    const select = (tab) => {
      for (const other of tabs) {
        const active = other === tab;
        other.setAttribute('aria-selected', active ? 'true' : 'false');
        other.tabIndex = active ? 0 : -1;
        const pane = document.getElementById(other.getAttribute('aria-controls'));
        if (pane) pane.hidden = !active;
      }
    };
    root.addEventListener('click', (event) => {
      const tab = event.target.closest('[role="tab"]');
      if (tab && tabs.includes(tab)) select(tab);
    });
    root.addEventListener('keydown', (event) => {
      const index = tabs.indexOf(document.activeElement);
      if (index < 0) return;
      const next = { ArrowRight: index + 1, ArrowLeft: index - 1, Home: 0, End: tabs.length - 1 }[event.key];
      if (next === undefined) return;
      event.preventDefault();
      const tab = tabs[(next + tabs.length) % tabs.length];
      select(tab);
      tab.focus();
    });
  }

  // RC-001: Einrichtungs-Checkliste. Sichtbar, bis sie ausgeblendet wird (browserlokal); nach vollständiger
  // Einrichtung liefert der Server sie gar nicht mehr. Ohne JavaScript bleibt sie verborgen.
  const setup = document.querySelector('[data-dash-setup]');
  if (setup) {
    const key = 'calight.dashboard.setupHidden';
    let hiddenByUser = false;
    try { hiddenByUser = localStorage.getItem(key) === '1'; } catch { hiddenByUser = false; }
    setup.hidden = hiddenByUser;
    setup.querySelector('[data-dash-setup-dismiss]')?.addEventListener('click', () => {
      try { localStorage.setItem(key, '1'); } catch { /* ohne Speicher nur für diese Seite */ }
      setup.hidden = true;
    });
  }

  // „Weitere“ Schnellaktionen: schließt bei Klick außerhalb und mit Escape (Fokus zurück auf den Knopf).
  const more = document.querySelector('.dash-actions-more');
  if (more) {
    document.addEventListener('click', (event) => { if (more.open && !more.contains(event.target)) more.open = false; });
    more.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' || !more.open) return;
      more.open = false;
      more.querySelector('summary')?.focus();
    });
  }

  let loading = null;
  document.addEventListener('click', async (event) => {
    const link = event.target.closest('[data-week-nav]');
    const section = link?.closest('[data-dash-week]');
    if (!section || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    loading?.abort();
    const controller = new AbortController();
    loading = controller;
    section.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(link.href, { signal: controller.signal, credentials: 'same-origin', headers: { Accept: 'text/html' } });
      if (!response.ok || response.redirected) throw new Error(String(response.status));
      const next = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-dash-week]');
      if (!next) throw new Error('missing');
      section.replaceWith(next);
      history.replaceState(null, '', link.href.replace(/#.*$/, ''));
      const focus = next.querySelector(`[data-week-nav][aria-label="${link.getAttribute('aria-label')}"]`) || next.querySelector('h2');
      focus?.focus({ preventScroll: true });
    } catch (error) {
      if (error.name !== 'AbortError') location.href = link.href;
    } finally {
      if (loading === controller) loading = null;
      section.removeAttribute('aria-busy');
    }
  });
})();
