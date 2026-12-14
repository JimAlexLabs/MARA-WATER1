import { SEED } from './seed.js';
import {
  ACCOUNTS, EXPENSE_CHOICES, PAID_FROM, accountName, balances, cashFlow, classify, financialPosition,
  journal, ledgerFor, openingJournals, payslip, profitOrLoss, reversal, trialBalance,
} from './books.js';

const KEY = 'payhub-v4.7';
const WHO = 'Director';
const $ = (sel) => document.querySelector(sel);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const kes = (n) => `KES ${Math.round(n).toLocaleString('en-KE')}`;
const num = (n) => Math.round(n).toLocaleString('en-KE');
const signed = (n) => (n < 0 ? `(${num(-n)})` : num(n));
const todayIso = () => new Date().toISOString().slice(0, 10);

function fresh() {
  return {
    journals: openingJournals(),
    stock: Object.fromEntries(SEED.products.map((p) => [p.code, { produced: p.produced, sold: p.sold, counted: null }])),
    sales: [],
    pos: { paybill: 0, cash: 0, debt: 0, debtPaid: 0 },
    refs: [],
    audit: [{ at: new Date().toISOString(), who: 'System', action: 'Opened the books', detail: `${SEED.records.toLocaleString()} live records summarised into opening journals as at ${SEED.asOf}` }],
  };
}

let state = (() => {
  try { return JSON.parse(localStorage.getItem(KEY)) || fresh(); } catch { return fresh(); }
})();
const ui = { books: 'expense', ledger: '1001', cart: {}, method: 'paybill', receipt: null };

const save = () => localStorage.setItem(KEY, JSON.stringify(state));
const log = (action, detail) => state.audit.unshift({ at: new Date().toISOString(), who: WHO, action, detail });
function toast(msg) {
  const t = $('#toast');
  t.textContent = msg;
  t.hidden = false;
  clearTimeout(toast.timer);
  toast.timer = setTimeout(() => { t.hidden = true; }, 4200);
}
function post(j, action, detail) {
  state.journals.push(j);
  log(action, detail);
  save();
}

// ---------- derived figures ----------
function controls() {
  const b = balances(state.journals);
  const produced = Object.values(state.stock).reduce((s, x) => s + x.produced, 0);
  const sold = Object.values(state.stock).reduce((s, x) => s + x.sold, 0);
  const salesValue = -b['4000'];
  const paybillIn = SEED.customerReceipts + state.pos.paybill + state.pos.debtPaid;
  const debts = SEED.openDebts + state.pos.debt - state.pos.debtPaid;
  const cash = state.pos.cash;
  const accounted = paybillIn + debts + cash;
  const statement = SEED.statementClosing + state.pos.paybill + state.pos.debtPaid;
  return {
    b, produced, sold, inStore: produced - sold, salesValue, paybillIn, debts, cash, accounted,
    moneyGap: salesValue - accounted, receivables: b['1100'], debtorGap: debts - b['1100'],
    paybillBook: b['1001'], statement, bankGap: statement - b['1001'], suspense: -b['2400'],
    directorOwed: -b['2300'],
  };
}

const status = (gap) => (Math.abs(gap) < 1 ? 'ok' : 'bad');
const badge = (gap, okText = 'Matches') => (Math.abs(gap) < 1
  ? `<span class="badge ok">${okText}</span>`
  : `<span class="badge bad">Off by ${kes(Math.abs(gap))}</span>`);

// ---------- screens ----------
function today() {
  const c = controls();
  const pl = profitOrLoss(state.journals);
  const counted = Object.values(state.stock).every((x) => x.counted !== null);
  return `
  <h1>Today</h1>
  <p class="lead">Three checks that must always agree. Anything off shows here first.</p>
  <div class="grid g3">
    <div class="card check ${counted ? status(Object.values(state.stock).reduce((s, x) => s + (x.counted ?? 0), 0) - c.inStore) : 'warn'}">
      <div class="flex"><h3>Bales</h3>${counted ? badge(Object.values(state.stock).reduce((s, x) => s + x.counted, 0) - c.inStore) : '<span class="badge warn">Count the store</span>'}</div>
      <div class="eq">
        <span>Produced</span><span class="r">${num(c.produced)}</span>
        <span>Sold</span><span class="r">− ${num(c.sold)}</span>
        <span class="total">Should be in the store</span><span class="r total">${num(c.inStore)}</span>
      </div>
      <p class="note">Every bale produced is either sold or still in the store.</p>
    </div>
    <div class="card check ${status(c.moneyGap)}">
      <div class="flex"><h3>Money from sales</h3>${badge(c.moneyGap)}</div>
      <div class="eq">
        <span>Bales sold × price</span><span class="r">${num(c.salesValue)}</span>
        <span>Reached the Paybill</span><span class="r">${num(c.paybillIn)}</span>
        <span>Customers still owe</span><span class="r">${num(c.debts)}</span>
        <span>Cash not yet banked</span><span class="r">${num(c.cash)}</span>
        <span class="total">Difference</span><span class="r total">${signed(c.moneyGap)}</span>
      </div>
      <p class="note">${c.moneyGap < 0 ? 'More was collected or listed as owed than was sold. Check the debts list against sales.' : c.moneyGap > 0 ? 'Some sales have no payment and no debt. Find the missing money.' : 'Every shilling sold is in the Paybill, owed, or in cash.'}</p>
    </div>
    <div class="card check ${status(c.bankGap)}">
      <div class="flex"><h3>Paybill</h3>${badge(c.bankGap)}</div>
      <div class="eq">
        <span>Statement balance</span><span class="r">${num(c.statement)}</span>
        <span>Our books</span><span class="r">${num(c.paybillBook)}</span>
        <span class="total">Difference</span><span class="r total">${signed(c.bankGap)}</span>
      </div>
      <p class="note">${kes(c.suspense)} came in on the statement and is not yet matched to a sale.</p>
    </div>
  </div>

  <h2>Position</h2>
  <div class="grid g4">
    <div class="card"><div class="label">Owed to the director</div><div class="big">${kes(c.directorOwed)}</div><p class="note">Company costs the director paid beyond Paybill withdrawals</p></div>
    <div class="card"><div class="label">Customers owe</div><div class="big">${kes(c.debts)}</div><p class="note">Open debts list</p></div>
    <div class="card"><div class="label">Sales to date</div><div class="big">${kes(pl.revenue)}</div><p class="note">${num(c.sold)} bales</p></div>
    <div class="card"><div class="label">${pl.net < 0 ? 'Loss to date' : 'Profit to date'}</div><div class="big">${kes(Math.abs(pl.net))}</div><p class="note">Before the stock count is valued</p></div>
  </div>

  <h2>Needs action</h2>
  <div class="card"><table>
    <tr><th>What</th><th>Where</th><th class="n">Amount</th></tr>
    ${Math.abs(c.moneyGap) >= 1 ? `<tr><td>Sales do not equal Paybill + debts + cash</td><td><a href="#books" data-books="paybill">Books › Paybill check</a></td><td class="n">${kes(Math.abs(c.moneyGap))}</td></tr>` : ''}
    ${c.suspense >= 1 ? `<tr><td>Paybill money not matched to a sale</td><td><a href="#sell">Sell › Customer paid a debt</a></td><td class="n">${kes(c.suspense)}</td></tr>` : ''}
    ${Math.abs(c.bankGap) >= 1 ? `<tr><td>Books and Paybill statement differ</td><td><a href="#books" data-books="paybill">Books › Paybill check</a></td><td class="n">${kes(Math.abs(c.bankGap))}</td></tr>` : ''}
    ${!counted ? `<tr><td>Store not counted against ${num(c.inStore)} bales</td><td><a href="#stock">Stock › Count</a></td><td class="n">${num(c.inStore)} bales</td></tr>` : ''}
    <tr><td>Pay back the director</td><td><a href="#plan">Plan</a></td><td class="n">${kes(c.directorOwed)}</td></tr>
  </table></div>`;
}

function sell() {
  const lines = Object.entries(ui.cart).filter(([, q]) => q > 0);
  const total = lines.reduce((s, [code, q]) => s + q * SEED.products.find((p) => p.code === code).price, 0);
  const tiles = SEED.products.map((p) => {
    const left = state.stock[p.code].produced - state.stock[p.code].sold;
    return `<button class="tile" data-add="${p.code}"><b>${esc(p.name)}</b><div class="price">${num(p.price)}</div><span class="muted">per bale · ${num(left)} in store</span></button>`;
  }).join('');
  return `
  <h1>Sell</h1>
  <p class="lead">Tap a product, choose how the customer pays, done. Stock and books update together.</p>
  <div class="grid" style="grid-template-columns: 1.4fr 1fr">
    <div><div class="tiles">${tiles}</div>
      <h2>Customer paid a debt</h2>
      <form class="card row" id="debt-form">
        <div class="grid g3">
          <label class="f">Customer<input name="customer" required placeholder="Name"></label>
          <label class="f">Amount<input name="amount" type="number" min="1" required></label>
          <label class="f">M-Pesa receipt<input name="ref" required placeholder="e.g. ULF..."></label>
        </div>
        <div><button class="secondary">Record payment</button></div>
      </form>
    </div>
    <div class="card">
      <h3>This sale</h3>
      ${lines.length ? lines.map(([code, q]) => {
        const p = SEED.products.find((x) => x.code === code);
        return `<div class="cart-line"><span>${esc(p.name)}<br><small class="muted">${num(p.price)} × ${q}</small></span>
          <span class="qty"><button data-dec="${code}">−</button><b>${q}</b><button data-add="${code}">+</button></span>
          <b>${num(p.price * q)}</b></div>`;
      }).join('') : '<p class="muted">No bales yet. Tap a product.</p>'}
      <div class="flex" style="margin:14px 0"><span>Total</span><span class="big">${kes(total)}</span></div>
      <div class="pay">
        ${['paybill', 'cash', 'debt'].map((m) => `<button type="button" class="secondary ${ui.method === m ? 'on' : ''}" data-method="${m}">${m === 'paybill' ? 'Paybill' : m === 'cash' ? 'Cash' : 'On debt'}</button>`).join('')}
      </div>
      <form id="sale-form" class="row" style="margin-top:12px">
        <label class="f">Customer<input name="customer" required placeholder="Name or shop"></label>
        ${ui.method === 'paybill' ? '<label class="f">M-Pesa receipt<input name="ref" required placeholder="Must be unique"></label>' : ''}
        ${ui.method === 'debt' ? '<label class="f">Pay by<input name="due" type="date" required></label>' : ''}
        <button class="primary" ${total ? '' : 'disabled'}>Complete sale</button>
      </form>
      ${ui.receipt ? `<h2>Receipt</h2><div class="receipt">${esc(ui.receipt)}</div>` : ''}
    </div>
  </div>`;
}

function stock() {
  const rows = SEED.products.map((p) => {
    const s = state.stock[p.code];
    const inStore = s.produced - s.sold;
    const diff = s.counted === null ? null : s.counted - inStore;
    return `<tr><td>${esc(p.name)}</td><td class="n">${num(s.produced)}</td><td class="n">${num(s.sold)}</td><td class="n"><b>${num(inStore)}</b></td>
      <td class="n">${s.counted === null ? '<span class="muted">not counted</span>' : num(s.counted)}</td>
      <td class="n">${diff === null ? '' : diff === 0 ? '<span class="badge ok">OK</span>' : `<span class="badge bad">${diff > 0 ? '+' : ''}${diff}</span>`}</td></tr>`;
  }).join('');
  const t = Object.values(state.stock).reduce((a, s) => ({ p: a.p + s.produced, s: a.s + s.sold }), { p: 0, s: 0 });
  const opts = SEED.products.map((p) => `<option value="${p.code}">${esc(p.name)}</option>`).join('');
  return `
  <h1>Stock</h1>
  <p class="lead">Bales only. Produced in, sold out, the rest must be in the store.</p>
  <div class="card"><table>
    <tr><th>Product</th><th class="n">Produced</th><th class="n">Sold</th><th class="n">Should be in store</th><th class="n">Counted</th><th class="n">Difference</th></tr>
    ${rows}
    <tr class="grand"><td>Total</td><td class="n">${num(t.p)}</td><td class="n">${num(t.s)}</td><td class="n">${num(t.p - t.s)}</td><td></td><td></td></tr>
  </table></div>
  <div class="grid g2" style="margin-top:14px">
    <form class="card row" id="prod-form"><h3>Record production</h3>
      <label class="f">Product<select name="code">${opts}</select></label>
      <label class="f">Good bales made<input name="qty" type="number" min="1" required></label>
      <div><button class="primary">Add to store</button></div></form>
    <form class="card row" id="count-form"><h3>Count the store</h3>
      <label class="f">Product<select name="code">${opts}</select></label>
      <label class="f">Bales counted<input name="qty" type="number" min="0" required></label>
      <div><button class="secondary">Save count</button></div></form>
  </div>
  <p class="note">Raw materials (preforms, caps, labels, baling paper) follow the same rule in the full build: received, used in production, left in store.</p>`;
}

function statementHead(title) {
  return `<div class="head"><b>${SEED.company}</b><span>${title}</span><br><span>For the period 10 October 2026 to ${new Date(SEED.asOf).toLocaleDateString('en-GB', { day: 'numeric', month: 'long', year: 'numeric' })} · Kenya shillings</span></div>`;
}

function booksTab() {
  const tabs = [
    ['expense', 'Add expense'], ['pl', 'Profit or loss'], ['fp', 'Financial position'], ['cf', 'Cash flow'],
    ['tb', 'Trial balance'], ['ledger', 'Ledgers'], ['journal', 'All entries'], ['paybill', 'Paybill check'],
  ];
  const body = {
    expense: expenseView, pl: plView, fp: fpView, cf: cfView, tb: tbView, ledger: ledgerView, journal: journalView, paybill: paybillView,
  }[ui.books]();
  return `<h1>Books</h1>
  <p class="lead">Double entry. Each expense, sale and payment posts once, and every statement below updates at once.</p>
  <div class="tabs">${tabs.map(([k, l]) => `<button data-books="${k}" class="${ui.books === k ? 'on' : ''}">${l}</button>`).join('')}</div>${body}`;
}

function expenseView() {
  const opts = EXPENSE_CHOICES.map((a) => `<option value="${a.code}">${esc(a.name)}</option>`).join('');
  const recent = [...state.journals].reverse().filter((j) => j.source === 'expense').slice(0, 8);
  return `<div class="grid g2">
    <form class="card row" id="exp-form"><h3>Add an expense</h3>
      <label class="f">Date<input name="date" type="date" value="${todayIso()}" required></label>
      <label class="f">What was it for<input name="title" id="exp-title" required placeholder="e.g. Fuel, tokens, bottles"></label>
      <label class="f">Amount (KES)<input name="amount" type="number" min="1" required></label>
      <label class="f">Type<select name="acct" id="exp-acct">${opts}</select></label>
      <label class="f">Paid from<select name="from">${PAID_FROM.map((p) => `<option value="${p.code}">${p.label}</option>`).join('')}</select></label>
      <div><button class="primary">Save expense</button></div>
      <p class="note">The type is suggested from the words you type. You can change it.</p>
    </form>
    <div class="card"><h3>Latest expenses</h3><table>
      ${recent.map((j) => `<tr><td>${j.date}<br><small class="muted">${esc(accountName(j.lines[0].acct))}</small></td><td>${esc(j.memo)}</td><td class="n">${num(j.lines[0].dr)}</td></tr>`).join('')}
    </table></div></div>`;
}

function plView() {
  const pl = profitOrLoss(state.journals);
  const groups = Object.entries(pl.expenseGroups).map(([g, items]) => {
    const t = items.reduce((s, x) => s + x.amount, 0);
    return `<tr class="sub"><td>${g}</td><td></td><td class="n">${num(t)}</td></tr>${items.map((x) => `<tr><td style="padding-left:22px">${esc(x.name)}</td><td class="n">${num(x.amount)}</td><td></td></tr>`).join('')}`;
  }).join('');
  return `<div class="card statement">${statementHead('Statement of profit or loss')}<table>
    <tr><th></th><th class="n">KES</th><th class="n">KES</th></tr>
    <tr class="sub"><td>Revenue</td><td></td><td class="n">${num(pl.revenue)}</td></tr>
    <tr class="sub"><td>Cost of sales</td><td></td><td class="n">(${num(pl.costOfSales)})</td></tr>
    ${pl.cosLines.map((x) => `<tr><td style="padding-left:22px">${esc(x.name)}</td><td class="n">${num(x.amount)}</td><td></td></tr>`).join('')}
    <tr class="grand"><td>Gross profit</td><td></td><td class="n">${signed(pl.gross)}</td></tr>
    <tr><td colspan="3" class="muted">Operating expenses</td></tr>
    ${groups}
    <tr class="sub"><td>Total operating expenses</td><td></td><td class="n">(${num(pl.expenses)})</td></tr>
    <tr class="grand"><td>${pl.net < 0 ? 'Loss' : 'Profit'} for the period</td><td></td><td class="n">${signed(pl.net)}</td></tr>
  </table><p class="note">The first bottles, caps and labels (KES 361,956) are held as inventory. Later material purchases are charged to cost of sales when bought. The store count of ${num(controls().inStore)} bales and the materials left set closing stock at the lower of cost and selling price, under IFRS for SMEs section 13.</p></div>`;
}

function fpView() {
  const fp = financialPosition(state.journals);
  const section = (groups) => Object.entries(groups).map(([g, items]) => {
    const t = items.reduce((s, x) => s + x.amount, 0);
    return `<tr><td>${g}</td><td class="n">${signed(t)}</td></tr>`;
  }).join('');
  const nca = Object.fromEntries(Object.entries(fp.assets).filter(([g]) => g.startsWith('Property')));
  const ca = Object.fromEntries(Object.entries(fp.assets).filter(([g]) => !g.startsWith('Property')));
  const ncaT = Object.values(nca).flat().reduce((s, x) => s + x.amount, 0);
  const balanced = Math.round(fp.totalAssets) === Math.round(fp.totalLiabilities + fp.equity);
  return `<div class="card statement">${statementHead(`Statement of financial position as at ${SEED.asOf}`)}<table>
    <tr><th></th><th class="n">KES</th></tr>
    <tr class="sub"><td>Non-current assets</td><td class="n">${num(ncaT)}</td></tr>${section(nca)}
    <tr class="sub"><td>Current assets</td><td class="n">${num(fp.totalAssets - ncaT)}</td></tr>${section(ca)}
    <tr class="grand"><td>Total assets</td><td class="n">${num(fp.totalAssets)}</td></tr>
    <tr class="sub"><td>Equity</td><td class="n">${signed(fp.equity)}</td></tr>
    <tr><td>Owners' capital</td><td class="n">${num(fp.capital)}</td></tr>
    <tr><td>${fp.profit < 0 ? 'Loss' : 'Profit'} for the period</td><td class="n">${signed(fp.profit)}</td></tr>
    <tr class="sub"><td>Current liabilities</td><td class="n">${num(fp.totalLiabilities)}</td></tr>${section(fp.liabilities)}
    <tr class="grand"><td>Total equity and liabilities</td><td class="n">${num(fp.totalLiabilities + fp.equity)}</td></tr>
  </table><p class="note">${balanced ? '<span class="badge ok">Balances</span> Assets equal equity plus liabilities.' : '<span class="badge bad">Does not balance</span>'} The amount due to the director is a current liability until it is repaid or converted to capital.</p></div>`;
}

function cfView() {
  const cf = cashFlow(state.journals);
  return `<div class="card statement">${statementHead('Statement of cash flows (direct method)')}<table>
    <tr><th></th><th class="n">KES</th></tr>
    ${Object.entries(cf.flows).map(([k, v]) => `<tr><td>${k}</td><td class="n">${signed(v)}</td></tr>`).join('')}
    <tr class="grand"><td>Cash and bank at the end of the period</td><td class="n">${num(cf.closing)}</td></tr>
  </table><p class="note">Cash and bank is the Paybill, the I&M COGS float and cash on hand. Opening cash on 10 October 2026 was nil.</p></div>`;
}

function tbView() {
  const tb = trialBalance(state.journals);
  return `<div class="card statement">${statementHead(`Trial balance as at ${SEED.asOf}`)}<table>
    <tr><th>Code</th><th>Account</th><th class="n">Debit</th><th class="n">Credit</th></tr>
    ${tb.rows.map((r) => `<tr><td>${r.code}</td><td><button class="link" data-ledger="${r.code}">${esc(r.name)}</button></td><td class="n">${r.dr ? num(r.dr) : ''}</td><td class="n">${r.cr ? num(r.cr) : ''}</td></tr>`).join('')}
    <tr class="grand"><td></td><td>Total</td><td class="n">${num(tb.dr)}</td><td class="n">${num(tb.cr)}</td></tr>
  </table><p class="note">${Math.round(tb.dr) === Math.round(tb.cr) ? '<span class="badge ok">Debits equal credits</span>' : '<span class="badge bad">Out of balance</span>'}</p></div>`;
}

function ledgerView() {
  const { rows, normalCredit } = ledgerFor(state.journals, ui.ledger);
  const show = (v) => signed(normalCredit ? -v : v);
  return `<div class="card"><div class="flex"><h3>${esc(accountName(ui.ledger))}</h3>
    <select id="ledger-pick">${ACCOUNTS.map((a) => `<option value="${a.code}" ${a.code === ui.ledger ? 'selected' : ''}>${a.code} · ${esc(a.name)}</option>`).join('')}</select></div>
    <table><tr><th>Date</th><th>Detail</th><th class="n">Debit</th><th class="n">Credit</th><th class="n">Balance</th></tr>
    ${rows.map((r) => `<tr><td>${r.date}</td><td>${esc(r.memo)}</td><td class="n">${r.dr ? num(r.dr) : ''}</td><td class="n">${r.cr ? num(r.cr) : ''}</td><td class="n">${show(r.balance)}</td></tr>`).join('') || '<tr><td colspan="5" class="muted">No entries on this account.</td></tr>'}
    </table></div>`;
}

function journalView() {
  const list = [...state.journals].reverse();
  return `<div class="card"><p class="note" style="margin:0 0 10px">${list.length} entries. Entries are never deleted. A wrong entry is cancelled by a reversal, and both stay on record.</p><table>
    <tr><th>Date</th><th>Entry</th><th>Accounts</th><th class="n">Amount</th><th></th></tr>
    ${list.slice(0, 120).map((j) => {
      const amt = j.lines.reduce((s, l) => s + (l.dr || 0), 0);
      const reversed = state.journals.some((x) => x.source === 'reversal' && x.reverses === j.id);
      return `<tr><td>${j.date}</td><td>${esc(j.memo)}</td><td><small>${j.lines.map((l) => `${l.dr ? 'Dr' : 'Cr'} ${esc(accountName(l.acct))}`).join('<br>')}</small></td><td class="n">${num(amt)}</td>
        <td>${j.source === 'reversal' ? '<span class="badge warn">Reversal</span>' : reversed ? '<span class="badge warn">Reversed</span>' : `<button class="link" data-reverse="${j.id}">Reverse</button>`}</td></tr>`;
    }).join('')}
  </table></div>`;
}

function paybillView() {
  const c = controls();
  return `<div class="grid g2">
    <div class="card"><h3>Paybill reconciliation</h3><table>
      <tr><td>Balance on the AfriGig statement</td><td class="n">${num(c.statement)}</td></tr>
      <tr><td>Balance in our books</td><td class="n">${num(c.paybillBook)}</td></tr>
      <tr class="grand"><td>Difference to explain</td><td class="n">${signed(c.bankGap)}</td></tr>
    </table><p class="note">Statement ${SEED.paybill}, 10 Oct to 14 Dec 2026. Book side includes the four withdrawals recorded today and ${kes(SEED.laterCollections)} of later collections.</p></div>
    <div class="card"><h3>Sales against money</h3><table>
      <tr><td>Bales sold × price</td><td class="n">${num(c.salesValue)}</td></tr>
      <tr><td>Customer money on the Paybill</td><td class="n">${num(c.paybillIn)}</td></tr>
      <tr><td>Open debts list</td><td class="n">${num(c.debts)}</td></tr>
      <tr><td>Cash not yet banked</td><td class="n">${num(c.cash)}</td></tr>
      <tr class="grand"><td>Difference</td><td class="n">${signed(c.moneyGap)}</td></tr>
      <tr><td>Customers owe, per the books</td><td class="n">${num(c.receivables)}</td></tr>
      <tr><td>Customers owe, per the debts list</td><td class="n">${num(c.debts)}</td></tr>
      <tr class="grand"><td>Debts list over the books</td><td class="n">${signed(c.debtorGap)}</td></tr>
    </table></div></div>`;
}

const STAFF = [
  { name: 'Odhiambo Ishmael Ochieng', role: 'Driver', basic: 18600, housing: 2790, from: '10 Nov 2026', to: '10 Dec 2026' },
  { name: 'Dan Omondi', role: 'Sales agent', basic: 15000, housing: 2250, from: '10 Nov 2026', to: '10 Dec 2026' },
];

function people() {
  const rows = STAFF.map((s) => ({ ...s, p: payslip(s.basic, s.housing) }));
  const tot = rows.reduce((a, r) => ({ g: a.g + r.p.gross, n: a.n + r.p.net }), { g: 0, n: 0 });
  return `<h1>People</h1>
  <p class="lead">Staff, contracts and pay. Payroll posts to the books in one step.</p>
  <div class="card"><table>
    <tr><th>Name</th><th>Role</th><th>Contract</th><th class="n">Gross</th><th class="n">NSSF</th><th class="n">SHIF</th><th class="n">Housing levy</th><th class="n">PAYE</th><th class="n">Net pay</th></tr>
    ${rows.map((r) => `<tr><td>${esc(r.name)}</td><td>${r.role}</td><td><small>${r.from} to ${r.to}</small></td><td class="n">${num(r.p.gross)}</td><td class="n">${num(r.p.nssf)}</td><td class="n">${num(r.p.shif)}</td><td class="n">${num(r.p.ahl)}</td><td class="n">${num(r.p.paye)}</td><td class="n"><b>${num(r.p.net)}</b></td></tr>`).join('')}
    <tr class="grand"><td colspan="3">Total</td><td class="n">${num(tot.g)}</td><td colspan="4"></td><td class="n">${num(tot.n)}</td></tr>
  </table>
  <div class="flex" style="margin-top:12px"><p class="note">Rates used: NSSF 6% each side, SHIF 2.75% (minimum 300), housing levy 1.5% each side, PAYE bands with KES 2,400 relief. Confirm against KRA each budget.</p>
  <button class="primary" id="run-payroll">Post this payroll</button></div></div>
  <h2>Also kept here in the full build</h2>
  <div class="grid g3">
    <div class="card"><h3>Attendance</h3><p class="note">Check in and out, kept with the payroll month.</p></div>
    <div class="card"><h3>Contracts</h3><p class="note">Electronic agreements and written originals, downloadable.</p></div>
    <div class="card"><h3>Advances and loans</h3><p class="note">Deducted on the next payslip and shown on the ledger.</p></div>
  </div>`;
}

function plan() {
  const c = controls();
  const pl = profitOrLoss(state.journals);
  const fp = financialPosition(state.journals);
  const months = 2.15;
  const monthlyCosts = pl.expenses / months;
  const avgPrice = c.salesValue / c.sold;
  const costPerBale = pl.costOfSales / c.sold;
  const margin = avgPrice - costPerBale;
  const breakEven = margin > 0 ? monthlyCosts / margin : Infinity;
  const owed = [
    ['Director, costs paid beyond withdrawals', fp.directorOwed],
    ['Salaries and other accrued costs', -c.b['2100']],
    ['Suppliers not yet paid', -c.b['2000']],
    ['Payroll deductions due to KRA, NSSF and SHA', -c.b['2150']],
  ].filter(([, v]) => v >= 1);
  return `<h1>Plan</h1>
  <p class="lead">Our books turned into decisions: what we owe, what each bale earns, and how many bales cover the month.</p>
  <div class="grid g2">
    <div class="card"><h3>What the company owes</h3><table>
      ${owed.map(([k, v]) => `<tr><td>${k}</td><td class="n">${num(v)}</td></tr>`).join('')}
      <tr class="grand"><td>Total</td><td class="n">${num(owed.reduce((s, [, v]) => s + v, 0))}</td></tr>
    </table><p class="note">Owners' capital of ${kes(fp.capital)} is equity, not a debt, unless the owners agree it is a loan.</p></div>
    <div class="card"><h3>What a bale earns</h3><table>
      <tr><td>Average price per bale</td><td class="n">${num(avgPrice)}</td></tr>
      <tr><td>Materials and production per bale</td><td class="n">${num(costPerBale)}</td></tr>
      <tr class="sub"><td>Left per bale</td><td class="n">${num(margin)}</td></tr>
      <tr><td>Running costs per month</td><td class="n">${num(monthlyCosts)}</td></tr>
      <tr class="grand"><td>Bales a month to cover running costs</td><td class="n">${Number.isFinite(breakEven) ? num(breakEven) : 'n/a'}</td></tr>
    </table><p class="note">${num(c.sold)} bales sold in about ${months} months, about ${num(c.sold / months)} a month.</p></div>
  </div>`;
}

function logView() {
  return `<h1>Log</h1>
  <p class="lead">Who changed what, and when. The log only grows.</p>
  <div class="card"><table><tr><th>When</th><th>Who</th><th>What</th><th>Detail</th></tr>
  ${state.audit.slice(0, 200).map((a) => `<tr><td><small>${new Date(a.at).toLocaleString('en-GB')}</small></td><td>${esc(a.who)}</td><td>${esc(a.action)}</td><td>${esc(a.detail)}</td></tr>`).join('')}
  </table></div>
  <p class="note"><button class="link" id="reset-demo">Reset this demo copy</button>. This only clears the prototype saved in this browser. Live records are never touched.</p>`;
}

const SCREENS = { today, sell, stock, books: booksTab, people, plan, log: logView };

function render() {
  const [tab, sub] = (location.hash || '#today').slice(1).split('/');
  const screen = SCREENS[tab] ? tab : 'today';
  if (screen === 'books' && sub) ui.books = sub;
  document.querySelectorAll('#nav a').forEach((a) => a.classList.toggle('active', a.dataset.tab === screen));
  $('#main').innerHTML = SCREENS[screen]();
}

// ---------- actions ----------
document.addEventListener('click', (e) => {
  const t = e.target.closest('[data-add],[data-dec],[data-method],[data-books],[data-ledger],[data-reverse],#run-payroll,#reset-demo');
  if (!t) return;
  if (t.dataset.add) { ui.cart[t.dataset.add] = (ui.cart[t.dataset.add] || 0) + 1; ui.receipt = null; }
  else if (t.dataset.dec) { ui.cart[t.dataset.dec] = Math.max((ui.cart[t.dataset.dec] || 0) - 1, 0); }
  else if (t.dataset.method) { ui.method = t.dataset.method; }
  else if (t.dataset.books) { ui.books = t.dataset.books; if (location.hash !== '#books') { location.hash = '#books'; return; } }
  else if (t.dataset.ledger) { ui.ledger = t.dataset.ledger; ui.books = 'ledger'; }
  else if (t.dataset.reverse) {
    const original = state.journals.find((j) => j.id === t.dataset.reverse);
    const reason = prompt(`Why reverse "${original.memo}"?`);
    if (!reason) return;
    const r = reversal(original, reason);
    r.reverses = original.id;
    post(r, 'Reversed an entry', `${original.memo}: ${reason}`);
    toast('Reversed. Both entries stay on record.');
  } else if (t.id === 'run-payroll') {
    const p = STAFF.map((s) => payslip(s.basic, s.housing));
    const gross = p.reduce((s, x) => s + x.gross, 0);
    const employer = p.reduce((s, x) => s + x.employerNssf + x.employerAhl, 0);
    const statutory = p.reduce((s, x) => s + x.nssf * 2 + x.shif + x.ahl * 2 + x.paye, 0);
    const net = p.reduce((s, x) => s + x.net, 0);
    post(journal(todayIso(), 'Payroll, driver and sales agent', 'payroll', [
      { acct: '5000', dr: gross }, { acct: '5010', dr: employer },
      { acct: '2150', cr: statutory }, { acct: '2100', cr: net },
    ]), 'Posted payroll', `Gross ${kes(gross)}, net pay ${kes(net)}`);
    toast(`Payroll posted. Net pay ${kes(net)} is now owed to staff.`);
  } else if (t.id === 'reset-demo') {
    if (!confirm('Clear the prototype copy saved in this browser?')) return;
    state = fresh(); save();
  }
  render();
});

document.addEventListener('input', (e) => {
  if (e.target.id === 'exp-title') $('#exp-acct').value = classify(e.target.value);
});
document.addEventListener('change', (e) => {
  if (e.target.id === 'ledger-pick') { ui.ledger = e.target.value; render(); }
});

document.addEventListener('submit', (e) => {
  e.preventDefault();
  const f = Object.fromEntries(new FormData(e.target));
  try {
    if (e.target.id === 'exp-form') {
      const amount = Number(f.amount);
      post(journal(f.date, f.title, 'expense', [{ acct: f.acct, dr: amount }, { acct: f.from, cr: amount }]),
        'Added an expense', `${f.title}, ${kes(amount)}, ${accountName(f.acct)}, paid from ${PAID_FROM.find((p) => p.code === f.from).label}`);
      const pl = profitOrLoss(state.journals);
      toast(`Saved. ${pl.net < 0 ? 'Loss' : 'Profit'} is now ${kes(Math.abs(pl.net))}; owed to the director ${kes(controls().directorOwed)}.`);
    } else if (e.target.id === 'sale-form') {
      const ref = (f.ref || '').trim().toUpperCase();
      if (ref && state.refs.includes(ref)) throw new Error(`Receipt ${ref} is already used on another sale.`);
      const items = Object.entries(ui.cart).filter(([, q]) => q > 0).map(([code, q]) => ({ code, q, price: SEED.products.find((p) => p.code === code).price }));
      for (const it of items) {
        const left = state.stock[it.code].produced - state.stock[it.code].sold;
        if (it.q > left) throw new Error(`Only ${left} bales of ${it.code} in the store.`);
      }
      const total = items.reduce((s, it) => s + it.q * it.price, 0);
      const acct = { paybill: '1001', cash: '1010', debt: '1100' }[ui.method];
      const no = `S-${String(state.sales.length + 1).padStart(4, '0')}`;
      post(journal(todayIso(), `Sale ${no} to ${f.customer}`, 'sale', [{ acct, dr: total }, { acct: '4000', cr: total }]),
        'Made a sale', `${no}, ${f.customer}, ${items.map((it) => `${it.q} × ${it.code}`).join(', ')}, ${kes(total)} by ${ui.method}`);
      items.forEach((it) => { state.stock[it.code].sold += it.q; });
      state.pos[ui.method] += total;
      if (ref) state.refs.push(ref);
      state.sales.push({ no, date: todayIso(), customer: f.customer, items, total, method: ui.method, ref, due: f.due || null });
      save();
      ui.receipt = [
        `${SEED.company}`, `Paybill ${SEED.paybill}`, `Receipt ${no}   ${todayIso()}`, `Customer: ${f.customer}`, '',
        ...items.map((it) => `${String(it.q).padStart(3)} × ${it.code.padEnd(11)} ${String(it.q * it.price).padStart(8)}`),
        '', `TOTAL KES ${String(total).padStart(18)}`,
        `Paid by: ${ui.method === 'paybill' ? `Paybill ${ref}` : ui.method === 'cash' ? 'Cash' : `Debt, due ${f.due}`}`,
      ].join('\n');
      ui.cart = {};
      toast(`Sale ${no} saved. Stock, books and the money check updated together.`);
    } else if (e.target.id === 'debt-form') {
      const ref = f.ref.trim().toUpperCase();
      if (state.refs.includes(ref)) throw new Error(`Receipt ${ref} is already used.`);
      const amount = Number(f.amount);
      post(journal(todayIso(), `Debt paid by ${f.customer}, ${ref}`, 'debt-paid', [{ acct: '1001', dr: amount }, { acct: '1100', cr: amount }]),
        'Recorded a debt payment', `${f.customer}, ${kes(amount)}, ${ref}`);
      state.pos.debtPaid += amount;
      state.refs.push(ref);
      save();
      toast(`Payment saved. Customers now owe ${kes(controls().debts)}.`);
    } else if (e.target.id === 'prod-form') {
      state.stock[f.code].produced += Number(f.qty);
      log('Recorded production', `${f.qty} bales of ${f.code}`);
      save();
      toast(`${f.qty} bales added. Store should now hold ${num(controls().inStore)}.`);
    } else if (e.target.id === 'count-form') {
      state.stock[f.code].counted = Number(f.qty);
      const s = state.stock[f.code];
      const diff = s.counted - (s.produced - s.sold);
      log('Counted the store', `${f.code}: counted ${f.qty}, difference ${diff}`);
      save();
      toast(diff === 0 ? 'Count matches the books.' : `Count differs by ${diff} bales. It stays flagged on Today.`);
    }
  } catch (err) {
    toast(err.message);
    return;
  }
  render();
});

window.addEventListener('hashchange', render);
$('#today-date').textContent = new Date().toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
render();
