// Kennzahlenleiste der Abrechnungsübersicht (Phase 5.8.1): gleiche Optik wie die Leiste im Auftrag
// (.order-ledger/.order-kpi). Wiederverwendbar (5.8.2): Kacheln mit Wert, Hinweis, Erläuterung (title) und
// optionalem Direktfilter. Werte kommen ausschließlich vom Server; hier wird nichts gerechnet.
(() => {
  "use strict";

  const { esc } = Calight;

  /**
   * @param {HTMLElement} host
   * @param {Array<{key:string,label:string,value:string,hint?:string,title?:string,filter?:string,total?:boolean}>} tiles
   * @param {{active?:string,onSelect?:(filter:string)=>void}} options
   */
  function render(host, tiles, options = {}) {
    if (!host) return;
    if (!tiles.length) {
      host.innerHTML = "";
      return;
    }
    host.innerHTML = `<div class="order-ledger kpis-${tiles.length} billing-kpis billing-overview-kpis">${tiles.map((tile) => {
      const active = tile.filter !== undefined && options.active === tile.filter;
      const tag = tile.filter !== undefined && options.onSelect ? "button" : "div";
      const attributes = tag === "button"
        ? ` type="button" data-kpi-filter="${esc(tile.filter)}" aria-pressed="${active}"`
        : "";
      return `<${tag} class="order-kpi${tile.total ? " is-total" : ""}${active ? " is-active" : ""}"${attributes}${tile.title ? ` title="${esc(tile.title)}"` : ""}>
        <span class="order-kpi-label">${esc(tile.label)}</span>
        <strong class="order-kpi-value">${esc(tile.value)}</strong>
        <span class="order-kpi-hint">${esc(tile.hint || "")}</span>
      </${tag}>`;
    }).join("")}</div>`;
    if (options.onSelect) {
      host.querySelectorAll("[data-kpi-filter]").forEach((button) => button.addEventListener("click", () => {
        const filter = button.dataset.kpiFilter;
        options.onSelect(options.active === filter ? "" : filter);
      }));
    }
  }

  globalThis.CalightBillingKpis = Object.freeze({ render });
})();
