// Works out a calculator's total as the visitor ticks and picks: the formula read as Formula.php reads it,
// with each name worth the sum of its ticked boxes, its picked choice, or its number.
(() => {
  const evaluate = (formula, values) => {
    const tokens = formula.match(/\d+(?:[.,]\d+)?|[a-z][a-z0-9_]*|[-+*/()]/g) || [];
    let at = 0;
    const factor = () => {
      const token = tokens[at++];
      if (token === '-') return -factor();
      if (token === '(') { const value = sum(); at++; return value; }
      if (/^\d/.test(token || '')) return Number(token.replace(',', '.'));
      return values[token] || 0;
    };
    const product = () => {
      let value = factor();
      while (tokens[at] === '*' || tokens[at] === '/') {
        if (tokens[at++] === '*') value *= factor();
        else { const divisor = factor(); value = divisor === 0 ? 0 : value / divisor; }
      }
      return value;
    };
    const sum = () => {
      let value = product();
      while (tokens[at] === '+' || tokens[at] === '-') value = tokens[at++] === '+' ? value + product() : value - product();
      return value;
    };
    return sum();
  };
  const money = (value, format) => {
    const [whole, part] = Math.abs(value).toFixed(format.decimals).split('.');
    const number = (value < 0 ? '-' : '') + whole.replace(/\B(?=(\d{3})+(?!\d))/g, format.thousands) + (part ? format.point + part : '');
    if (!format.currency) return number;
    return format.after ? `${number} ${format.currency}` : `${format.currency} ${number}`;
  };
  for (const form of document.querySelectorAll('[data-calc]:not([data-calc-ready])')) {
    form.dataset.calcReady = '';
    const format = JSON.parse(form.dataset.format);
    const total = form.querySelector('.calc__sum');
    const update = () => {
      const values = {};
      for (const input of form.querySelectorAll('[data-name]')) {
        const name = input.dataset.name;
        values[name] = values[name] || 0;
        if (input.type === 'number' || input.checked) values[name] += Number(input.value) || 0;
      }
      total.textContent = money(evaluate(form.dataset.formula, values), format);
    };
    form.addEventListener('input', update);
    form.addEventListener('submit', (event) => event.preventDefault());
    update();
  }
})();
