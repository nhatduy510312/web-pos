(() => {
  const content = document.querySelector('.page-content');
  if (!content) return;

  const cardTable = 'table[data-pos-cards]';

  function labelRows(table) {
    const headings = table.dataset.posColumns?.split('|')
      ?? Array.from(table.tHead?.rows[0]?.cells ?? [], cell => cell.textContent.trim());
    if (headings.length === 0) return;

    table.setAttribute('role', 'table');
    table.tHead?.setAttribute('role', 'rowgroup');
    Array.from(table.tHead?.rows ?? []).forEach(row => {
      row.setAttribute('role', 'row');
      Array.from(row.cells).forEach(cell => cell.setAttribute('role', 'columnheader'));
    });

    const groups = [...table.tBodies];
    if (table.tFoot) groups.push(table.tFoot);
    groups.forEach(group => {
      group.setAttribute('role', 'rowgroup');
      Array.from(group.rows).forEach(row => {
        row.setAttribute('role', 'row');
        row.dataset.posRecord = '';
        let column = 0;
        Array.from(row.cells).forEach(cell => {
          cell.setAttribute('role', cell.tagName === 'TH' ? 'rowheader' : 'cell');
          const wide = cell.colSpan > 1 || cell.classList.contains('detail');
          cell.toggleAttribute('data-pos-wide', wide);
          const label = cell.colSpan > 1 ? '' : headings[column] ?? '';
          cell.dataset.posLabel = label;
          if (label) {
            cell.querySelectorAll('input:not([type="hidden"]), select, textarea').forEach(control => {
              if (!control.labels?.length && !control.hasAttribute('aria-label')) {
                control.setAttribute('aria-label', label);
              }
            });
          }
          column += cell.colSpan;
        });
      });
    });

    table.dataset.posReady = '';
  }

  content.querySelectorAll(cardTable).forEach(labelRows);

  // Report details and ingredient rows can be inserted after the first render.
  new MutationObserver(changes => {
    const tables = new Set();
    for (const change of changes) {
      const parentTable = change.target.closest(cardTable);
      for (const node of change.addedNodes) {
        if (node.nodeType !== Node.ELEMENT_NODE) continue;
        if (node.matches(cardTable)) tables.add(node);
        node.querySelectorAll(cardTable).forEach(table => tables.add(table));
        if (parentTable && node.matches('tr, td, th, tbody, tfoot')) tables.add(parentTable);
      }
    }
    tables.forEach(labelRows);
  }).observe(content, { childList: true, subtree: true });

  const moneyValues = Array.from(content.querySelectorAll('.stat-value.money, .sum-val.money'));
  if (moneyValues.length === 0) return;

  const fittedSize = '--pos-fitted-money-size';
  const range = document.createRange();
  let pendingFit = 0;

  function fitMoneyValues() {
    pendingFit = 0;
    moneyValues.forEach(value => value.style.removeProperty(fittedSize));

    const sizes = moneyValues.map(value => {
      const availableWidth = value.getBoundingClientRect().width - 1;
      if (availableWidth <= 0) return null;

      range.selectNodeContents(value);
      const textWidth = range.getBoundingClientRect().width;
      if (textWidth <= availableWidth) return null;

      const fontSize = parseFloat(getComputedStyle(value).fontSize);
      return `${fontSize * availableWidth / textWidth}px`;
    });

    moneyValues.forEach((value, index) => {
      if (sizes[index] !== null) value.style.setProperty(fittedSize, sizes[index]);
    });
  }

  function scheduleMoneyFit() {
    if (!pendingFit) pendingFit = requestAnimationFrame(fitMoneyValues);
  }

  fitMoneyValues();
  const moneyObserver = new ResizeObserver(scheduleMoneyFit);
  moneyValues.forEach(value => moneyObserver.observe(value));
  document.fonts.ready.then(scheduleMoneyFit);
})();
