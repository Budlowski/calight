// Übersicht: Reiter der Vorschau „Offene Vorgänge“ (Tastatur: Pfeile, Pos1, Ende).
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
})();
