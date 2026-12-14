// Double-entry books for the v4.7 prototype. Every money event becomes a balanced
// journal. Nothing is deleted: a mistake is corrected with a reversing journal.
import { SEED } from './seed.js';

export const ACCOUNTS = [
  // Assets
  { code: '1000', name: 'I&M Bank (COGS float)', type: 'asset', group: 'Cash and bank' },
  { code: '1001', name: `M-Pesa Paybill ${SEED.paybill}`, type: 'asset', group: 'Cash and bank' },
  { code: '1010', name: 'Cash on hand', type: 'asset', group: 'Cash and bank' },
  { code: '1100', name: 'Trade receivables (customers owe)', type: 'asset', group: 'Trade receivables' },
  { code: '1200', name: 'Raw materials and packaging', type: 'asset', group: 'Inventories' },
  { code: '1210', name: 'Finished bales', type: 'asset', group: 'Inventories' },
  { code: '1510', name: 'Plant and machinery', type: 'asset', group: 'Property, plant and equipment' },
  { code: '1520', name: 'Office equipment', type: 'asset', group: 'Property, plant and equipment' },
  // Liabilities
  { code: '2000', name: 'Trade payables (we owe suppliers)', type: 'liability', group: 'Trade and other payables' },
  { code: '2100', name: 'Accrued expenses', type: 'liability', group: 'Trade and other payables' },
  { code: '2150', name: 'PAYE, NSSF, SHIF and housing levy due', type: 'liability', group: 'Trade and other payables' },
  { code: '2300', name: 'Director current account', type: 'liability', group: 'Amount due to director' },
  { code: '2400', name: 'Unallocated receipts (suspense)', type: 'liability', group: 'Suspense' },
  // Equity
  { code: '3000', name: "Owners' capital", type: 'equity', group: 'Equity' },
  { code: '3100', name: 'Retained earnings', type: 'equity', group: 'Equity' },
  // Income
  { code: '4000', name: 'Revenue, bottled water', type: 'income', group: 'Revenue' },
  // Cost of sales
  { code: '5100', name: 'Bottles and preforms', type: 'cos', group: 'Cost of sales' },
  { code: '5110', name: 'Labels and baling paper', type: 'cos', group: 'Cost of sales' },
  { code: '5120', name: 'Caps and seals', type: 'cos', group: 'Cost of sales' },
  { code: '5130', name: 'Production wages', type: 'cos', group: 'Cost of sales' },
  { code: '5140', name: 'Inward transport', type: 'cos', group: 'Cost of sales' },
  // Operating expenses
  { code: '5000', name: 'Salaries and wages', type: 'expense', group: 'Staff costs' },
  { code: '5010', name: 'Employer NSSF and housing levy', type: 'expense', group: 'Staff costs' },
  { code: '5200', name: 'Fuel and vehicle running', type: 'expense', group: 'Distribution' },
  { code: '5310', name: 'Electricity (tokens)', type: 'expense', group: 'Utilities' },
  { code: '5330', name: 'Phone, internet and software', type: 'expense', group: 'Administration' },
  { code: '5400', name: 'Advertising and field marketing', type: 'expense', group: 'Distribution' },
  { code: '5410', name: 'Bank and M-Pesa charges', type: 'expense', group: 'Administration' },
  { code: '5420', name: 'Office supplies and printing', type: 'expense', group: 'Administration' },
  { code: '5430', name: 'Repairs and maintenance', type: 'expense', group: 'Administration' },
  { code: '5440', name: 'Licences, inspections and fines', type: 'expense', group: 'Administration' },
  { code: '5900', name: 'Other expenses', type: 'expense', group: 'Administration' },
];

export const accountName = (code) => ACCOUNTS.find((a) => a.code === code)?.name ?? code;
const typeOf = (code) => ACCOUNTS.find((a) => a.code === code)?.type;

export const EXPENSE_CHOICES = ACCOUNTS.filter((a) => a.type === 'expense' || a.type === 'cos');

export const PAID_FROM = [
  { code: '1001', label: 'Paybill' },
  { code: '1000', label: 'I&M Bank' },
  { code: '1010', label: 'Cash on hand' },
  { code: '2300', label: 'Director paid' },
  { code: '2000', label: 'Not paid yet (supplier)' },
];

const RULES = [
  [/transport|parcel/i, '5140'],
  [/fuel|driver trip/i, '5200'],
  [/token/i, '5310'],
  [/pet bottle|bottles/i, '5100'],
  [/bailing|wrapper|label/i, '5110'],
  [/top cap|seal/i, '5120'],
  [/production wage|production ladies/i, '5130'],
  [/salar|advance/i, '5000'],
  [/repair|windscreen|shadey|plumbing|wiring/i, '5430'],
  [/ntsa|inspection|police|fine|parking/i, '5440'],
  [/charges/i, '5410'],
  [/phone|internet|cusor|cursor|railway/i, '5330'],
  [/advert|merch|sticker|survey/i, '5400'],
  [/print|toner|paper|charger/i, '5420'],
];

export const classify = (title) => (RULES.find(([re]) => re.test(title)) || [null, '5900'])[1];

let seq = 0;
const id = (prefix) => `${prefix}-${Date.now().toString(36)}-${(seq++).toString(36)}`;

export function journal(date, memo, source, lines) {
  const dr = lines.reduce((s, l) => s + (l.dr || 0), 0);
  const cr = lines.reduce((s, l) => s + (l.cr || 0), 0);
  if (Math.round(dr * 100) !== Math.round(cr * 100) || dr <= 0) {
    throw new Error(`Journal "${memo}" does not balance: debit ${dr}, credit ${cr}`);
  }
  return { id: id('J'), date, memo, source, lines, postedAt: new Date().toISOString() };
}

export function openingJournals() {
  const j = [];
  for (const c of SEED.capital) {
    j.push(journal(c.date, `Owner's money paid into the Paybill, ${c.who}`, 'capital', [
      { acct: '1001', dr: c.amount }, { acct: '3000', cr: c.amount },
    ]));
  }
  for (const p of SEED.products.filter((x) => x.sold > 0)) {
    j.push(journal(SEED.asOf, `${p.name}: ${p.sold} bales sold at ${p.price}`, 'sales-opening', [
      { acct: '1100', dr: p.sold * p.price }, { acct: '4000', cr: p.sold * p.price },
    ]));
  }
  j.push(journal(SEED.asOf, 'Customer money received on the Paybill', 'receipts-opening', [
    { acct: '1001', dr: SEED.customerReceipts }, { acct: '1100', cr: SEED.customerReceipts },
  ]));
  j.push(journal('2026-12-06', 'Paybill withdrawals to 6 Dec, handed to the director to spend', 'withdrawal', [
    { acct: '2300', dr: SEED.withdrawalsToDec6 }, { acct: '1001', cr: SEED.withdrawalsToDec6 },
  ]));
  for (const w of SEED.withdrawalsRecorded) {
    j.push(journal(w.date, `Paybill withdrawal ${w.receipt}`, 'withdrawal', [
      { acct: '2300', dr: w.amount }, { acct: '1001', cr: w.amount },
    ]));
  }
  j.push(journal(SEED.asOf, 'Collections on the 14 Dec statement not yet matched to a sale', 'unallocated', [
    { acct: '1001', dr: SEED.laterCollections }, { acct: '2400', cr: SEED.laterCollections },
  ]));
  for (const p of SEED.capitalPurchases) {
    j.push(journal(p.date, p.title, 'capital-purchase', [
      { acct: p.account, dr: p.amount }, { acct: '2300', cr: p.amount },
    ]));
  }
  j.push(journal('2026-12-03', 'COGS float still held at I&M', 'transfer', [
    { acct: '1000', dr: SEED.imFloat }, { acct: '2300', cr: SEED.imFloat },
  ]));
  for (const e of SEED.expenses) {
    j.push(journal(e.date, e.title, 'expense', [
      { acct: classify(e.title), dr: e.amount }, { acct: '2300', cr: e.amount },
    ]));
  }
  for (const a of SEED.accrued) {
    j.push(journal(a.date, a.title, 'accrual', [
      { acct: '5000', dr: a.amount }, { acct: '2100', cr: a.amount },
    ]));
  }
  return j;
}

export function reversal(original, reason) {
  return journal(new Date().toISOString().slice(0, 10), `Reversal: ${original.memo} (${reason})`, 'reversal',
    original.lines.map((l) => ({ acct: l.acct, dr: l.cr || 0, cr: l.dr || 0 })));
}

// Debit-positive balance per account.
export function balances(journals) {
  const b = Object.fromEntries(ACCOUNTS.map((a) => [a.code, 0]));
  for (const j of journals) for (const l of j.lines) b[l.acct] = (b[l.acct] || 0) + (l.dr || 0) - (l.cr || 0);
  return b;
}

export function trialBalance(journals) {
  const b = balances(journals);
  const rows = ACCOUNTS.filter((a) => b[a.code]).map((a) => ({
    code: a.code, name: a.name, dr: b[a.code] > 0 ? b[a.code] : 0, cr: b[a.code] < 0 ? -b[a.code] : 0,
  }));
  return { rows, dr: rows.reduce((s, r) => s + r.dr, 0), cr: rows.reduce((s, r) => s + r.cr, 0) };
}

const sumType = (b, type) => ACCOUNTS.filter((a) => a.type === type).reduce((s, a) => s + b[a.code], 0);
const byGroup = (b, type, sign) => {
  const groups = {};
  for (const a of ACCOUNTS.filter((x) => x.type === type)) {
    if (!b[a.code]) continue;
    (groups[a.group] ||= []).push({ code: a.code, name: a.name, amount: sign * b[a.code] });
  }
  return groups;
};

export function profitOrLoss(journals) {
  const b = balances(journals);
  const revenue = -sumType(b, 'income');
  const costOfSales = sumType(b, 'cos');
  const expenses = sumType(b, 'expense');
  return {
    revenue, costOfSales, gross: revenue - costOfSales, expenses, net: revenue - costOfSales - expenses,
    cosLines: byGroup(b, 'cos', 1)['Cost of sales'] || [], expenseGroups: byGroup(b, 'expense', 1),
  };
}

export function financialPosition(journals) {
  const b = balances(journals);
  const pl = profitOrLoss(journals);
  const assets = byGroup(b, 'asset', 1);
  const directorOwed = -b['2300'];
  const liabilities = byGroup(b, 'liability', -1);
  const capital = -b['3000'];
  const retained = -b['3100'];
  const totalAssets = sumType(b, 'asset');
  const totalLiabilities = -sumType(b, 'liability');
  const equity = capital + retained + pl.net;
  return { assets, liabilities, capital, retained, profit: pl.net, equity, totalAssets, totalLiabilities, directorOwed };
}

export function cashFlow(journals) {
  const cash = ['1000', '1001', '1010'];
  const flows = {
    'Receipts from customers': 0, 'Not yet matched to a sale': 0, 'Withdrawn for operations and purchases': 0,
    "Owners' money in": 0, 'COGS float placed at I&M by the director': 0,
  };
  const map = {
    'receipts-opening': 'Receipts from customers', sale: 'Receipts from customers', 'debt-paid': 'Receipts from customers',
    withdrawal: 'Withdrawn for operations and purchases', expense: 'Withdrawn for operations and purchases', payroll: 'Withdrawn for operations and purchases',
    capital: "Owners' money in", transfer: 'COGS float placed at I&M by the director', unallocated: 'Not yet matched to a sale',
  };
  for (const j of journals) {
    const net = j.lines.filter((l) => cash.includes(l.acct)).reduce((s, l) => s + (l.dr || 0) - (l.cr || 0), 0);
    if (!net) continue;
    const key = map[j.source] || 'Withdrawn for operations and purchases';
    flows[key] += net;
  }
  const b = balances(journals);
  return { flows, closing: cash.reduce((s, c) => s + b[c], 0) };
}

export function ledgerFor(journals, code) {
  let running = 0;
  const rows = [];
  for (const j of [...journals].sort((x, y) => x.date.localeCompare(y.date))) {
    for (const l of j.lines.filter((x) => x.acct === code)) {
      running += (l.dr || 0) - (l.cr || 0);
      rows.push({ date: j.date, memo: j.memo, dr: l.dr || 0, cr: l.cr || 0, balance: running });
    }
  }
  const normalCredit = ['liability', 'equity', 'income'].includes(typeOf(code));
  return { rows, normalCredit };
}

// Kenyan payroll for a monthly employee. Rates as set for 2026; confirm each budget.
export function payslip(basic, housing) {
  const gross = basic + housing;
  const nssf = Math.min(Math.max(gross, 0), 108000) * 0.06;
  const shif = Math.max(gross * 0.0275, 300);
  const ahl = gross * 0.015;
  const taxable = gross - nssf - shif - ahl;
  const bands = [[24000, 0.1], [8333, 0.25], [467667, 0.3], [300000, 0.325], [Infinity, 0.35]];
  let left = taxable;
  let tax = 0;
  for (const [width, rate] of bands) {
    const part = Math.min(left, width);
    if (part <= 0) break;
    tax += part * rate;
    left -= part;
  }
  const paye = Math.max(tax - 2400, 0);
  const net = gross - nssf - shif - ahl - paye;
  return { gross, nssf, shif, ahl, taxable, paye, net, employerNssf: nssf, employerAhl: ahl };
}
