import React, { useCallback, useEffect, useState } from 'react';
import { NavLink, Navigate, Route, Routes, useNavigate, useParams } from 'react-router-dom';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import PaybillTab from './PaybillTab';
import { Button, Card, Empty, Field, Loading, Pill, Table, Td, day, errorText, inputClass, kes } from './ui';

const SUB = [
  { to: 'expense', label: 'Add expense' },
  { to: 'pl', label: 'Profit or loss' },
  { to: 'fp', label: 'Financial position' },
  { to: 'cf', label: 'Cash flow' },
  { to: 'tb', label: 'Trial balance' },
  { to: 'ledger', label: 'Ledgers' },
  { to: 'entries', label: 'All entries' },
  { to: 'paybill', label: 'Paybill check' },
];

const useStatements = (from: string, to: string) => {
  const [data, setData] = useState<any>(null);
  useEffect(() => {
    setData(null);
    api.get('/books/statements', { params: { from: from || undefined, to: to || undefined } })
      .then((r) => setData(r.data)).catch((e) => toast.error(errorText(e)));
  }, [from, to]);
  return data;
};

const Period: React.FC<{ from: string; to: string; setFrom: (v: string) => void; setTo: (v: string) => void; noFrom?: boolean }> = ({ from, to, setFrom, setTo, noFrom }) => (
  <div className="flex flex-wrap gap-2 items-center text-sm">
    {!noFrom && <><span className="text-gray-500">From</span><input type="date" className={inputClass + ' w-40'} value={from} onChange={(e) => setFrom(e.target.value)} /></>}
    <span className="text-gray-500">{noFrom ? 'As at' : 'to'}</span>
    <input type="date" className={inputClass + ' w-40'} value={to} onChange={(e) => setTo(e.target.value)} />
    {(from || to) && <Button onClick={() => { setFrom(''); setTo(''); }}>Since the start</Button>}
  </div>
);

const Row: React.FC<{ label: React.ReactNode; value: number; bold?: boolean; indent?: boolean; onClick?: () => void }> = ({ label, value, bold, indent, onClick }) => (
  <tr className={onClick ? 'cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700' : ''} onClick={onClick}>
    <Td className={`${indent ? 'pl-4' : ''} ${bold ? 'font-semibold' : ''}`}>{label}</Td>
    <Td num className={bold ? 'font-semibold' : ''}>{kes(value)}</Td>
  </tr>
);

const ProfitOrLoss: React.FC = () => {
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const data = useStatements(from, to);
  const nav = useNavigate();
  if (!data) return <Loading />;
  const pl = data.profit_or_loss;
  const open = (code: string) => nav(`/books/books/ledger/${code}`);
  return (
    <div className="statement">
      <div className="head"><b>AFRIGIG PAYHUB</b><span>Statement of profit or loss</span><br /><span>Mara Water · Kenya shillings</span></div>
      <Period from={from} to={to} setFrom={setFrom} setTo={setTo} />
      <Table head={['', 'KES']} right={[1]}>
        {pl.revenue_lines.flatMap((g: any) => g.lines).map((l: any) => <Row key={l.code} label={l.name} value={l.amount} indent onClick={() => open(l.code)} />)}
        <Row label="Revenue" value={pl.revenue} bold />
        {pl.cost_lines.flatMap((g: any) => g.lines).map((l: any) => <Row key={l.code} label={l.name} value={-l.amount} indent onClick={() => open(l.code)} />)}
        <Row label="Gross profit" value={pl.gross} bold />
        {pl.expense_groups.map((g: any) => (
          <React.Fragment key={g.group}>
            <tr><Td className="pt-3 text-xs uppercase text-gray-500">{g.group}</Td><Td /></tr>
            {g.lines.map((l: any) => <Row key={l.code} label={l.name} value={-l.amount} indent onClick={() => open(l.code)} />)}
          </React.Fragment>
        ))}
        <Row label="Operating expenses" value={-pl.expenses} bold />
        <Row label={pl.net >= 0 ? 'Profit for the period' : 'Loss for the period'} value={pl.net} bold />
      </Table>
      <p className="note">Sales are bales × the floor price. Cost of bales sold uses the standard cost per bale. Click a line to see its ledger.</p>
    </div>
  );
};

const FinancialPosition: React.FC = () => {
  const [to, setTo] = useState('');
  const data = useStatements('', to);
  const nav = useNavigate();
  if (!data) return <Loading />;
  const fp = data.financial_position;
  const open = (code: string) => nav(`/books/books/ledger/${code}`);
  return (
    <Card title="Statement of financial position" actions={<Period from="" to={to} setFrom={() => {}} setTo={setTo} noFrom />}>
      <Table head={['', 'KES']} right={[1]}>
        <tr><Td className="text-xs uppercase text-gray-500">Assets</Td><Td /></tr>
        {fp.assets.map((g: any) => (
          <React.Fragment key={g.group}>
            {g.lines.map((l: any) => <Row key={l.code} label={l.name} value={l.amount} indent onClick={() => open(l.code)} />)}
          </React.Fragment>
        ))}
        <Row label="Total assets" value={fp.total_assets} bold />
        <tr><Td className="pt-3 text-xs uppercase text-gray-500">Liabilities</Td><Td /></tr>
        {fp.liabilities.map((g: any) => (
          <React.Fragment key={g.group}>
            {g.lines.map((l: any) => <Row key={l.code} label={l.name} value={l.amount} indent onClick={() => open(l.code)} />)}
          </React.Fragment>
        ))}
        <Row label="Total liabilities" value={fp.total_liabilities} bold />
        <tr><Td className="pt-3 text-xs uppercase text-gray-500">Equity</Td><Td /></tr>
        {fp.capital !== 0 && <Row label="Owners' capital" value={fp.capital} indent />}
        {fp.retained !== 0 && <Row label="Retained earnings" value={fp.retained} indent />}
        <Row label="Result to date" value={fp.profit} indent />
        <Row label="Total equity" value={fp.equity} bold />
        <Row label="Liabilities and equity" value={fp.total_liabilities + fp.equity} bold />
      </Table>
      <p className={`mt-3 text-xs ${fp.balanced ? 'text-emerald-700' : 'text-red-700'}`}>{fp.balanced ? 'Assets equal liabilities plus equity.' : 'Does not balance. Check the trial balance.'}</p>
    </Card>
  );
};

const CashFlow: React.FC = () => {
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const data = useStatements(from, to);
  if (!data) return <Loading />;
  const cf = data.cash_flow;
  return (
    <Card title="Statement of cash flows (direct method)" actions={<Period from={from} to={to} setFrom={setFrom} setTo={setTo} />}>
      <Table head={['', 'KES']} right={[1]}>
        <Row label="Cash at the start" value={cf.opening} bold />
        {cf.sections.map((s: any) => (
          <React.Fragment key={s.section}>
            <tr><Td className="pt-3 text-xs uppercase text-gray-500">{s.section} activities</Td><Td /></tr>
            {s.lines.length === 0 ? <tr><Td className="pl-4 text-gray-400">None</Td><Td /></tr> : s.lines.map((l: any) => <Row key={l.label} label={l.label} value={l.amount} indent />)}
            <Row label={`Net cash from ${s.section.toLowerCase()} activities`} value={s.total} bold />
          </React.Fragment>
        ))}
        <Row label="Cash at the end" value={cf.closing} bold />
        {cf.by_account.map((a: any) => <Row key={a.code} label={a.name} value={a.balance} indent />)}
      </Table>
    </Card>
  );
};

const TrialBalance: React.FC = () => {
  const [to, setTo] = useState('');
  const data = useStatements('', to);
  const nav = useNavigate();
  if (!data) return <Loading />;
  const tb = data.trial_balance;
  return (
    <Card title="Trial balance" actions={<Period from="" to={to} setFrom={() => {}} setTo={setTo} noFrom />}>
      <Table head={['Code', 'Account', 'Debit', 'Credit']} right={[2, 3]}>
        {tb.rows.map((r: any) => (
          <tr key={r.code} className="cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-700" onClick={() => nav(`/books/books/ledger/${r.code}`)}>
            <Td>{r.code}</Td><Td>{r.name}</Td><Td num>{r.debit ? kes(r.debit) : ''}</Td><Td num>{r.credit ? kes(r.credit) : ''}</Td>
          </tr>
        ))}
        <tr className="font-semibold"><Td /><Td>Totals</Td><Td num>{kes(tb.debit)}</Td><Td num>{kes(tb.credit)}</Td></tr>
      </Table>
    </Card>
  );
};

const Ledgers: React.FC = () => {
  const { code } = useParams();
  const nav = useNavigate();
  const [accounts, setAccounts] = useState<any[]>([]);
  const [data, setData] = useState<any>(null);
  useEffect(() => { api.get('/books/accounts').then((r) => setAccounts(r.data.accounts)).catch(() => {}); }, []);
  useEffect(() => {
    if (!code) return;
    setData(null);
    api.get(`/books/ledger/${code}`).then((r) => setData(r.data)).catch((e) => toast.error(errorText(e)));
  }, [code]);
  return (
    <Card title="Ledgers" actions={
      <select className={inputClass + ' w-80'} value={code || ''} onChange={(e) => nav(`/books/books/ledger/${e.target.value}`)}>
        <option value="">Pick an account…</option>
        {accounts.map((a) => <option key={a.code} value={a.code}>{a.code} · {a.name} ({kes(a.balance)})</option>)}
      </select>
    }>
      {!code ? <Empty>Pick an account to see every entry on it with the running balance.</Empty> : !data ? <Loading /> : (
        <>
          <Table head={['Date', 'What', 'Debit', 'Credit', 'Balance']} right={[2, 3, 4]}>
            {data.rows.map((r: any, i: number) => (
              <tr key={i} className={r.reversed || r.is_reversal ? 'text-gray-400' : ''}>
                <Td className="whitespace-nowrap">{day(r.date)}</Td>
                <Td>{r.memo}{r.reversed && <Pill>reversed</Pill>}</Td>
                <Td num>{r.debit ? kes(r.debit) : ''}</Td>
                <Td num>{r.credit ? kes(r.credit) : ''}</Td>
                <Td num>{kes(data.normal_credit ? -r.balance : r.balance)}</Td>
              </tr>
            ))}
          </Table>
          <p className="mt-2 text-sm font-medium">Closing balance: KES {kes(data.normal_credit ? -data.closing : data.closing)} {data.normal_credit ? '(owed)' : ''}</p>
        </>
      )}
    </Card>
  );
};

const Entries: React.FC = () => {
  const [q, setQ] = useState('');
  const [source, setSource] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<any>(null);
  const load = useCallback(() => {
    api.get('/books/journals', { params: { q: q || undefined, source: source || undefined, page } })
      .then((r) => setData(r.data)).catch((e) => toast.error(errorText(e)));
  }, [q, source, page]);
  useEffect(() => { const t = setTimeout(load, 250); return () => clearTimeout(t); }, [load]);

  const reverse = async (id: string) => {
    const reason = window.prompt('Why is this entry being reversed? The entry stays on record with its reversal.');
    if (!reason) return;
    try {
      await api.post(`/books/journals/${id}/reverse`, { reason });
      toast.success('Reversed');
      load();
    } catch (e) {
      toast.error(errorText(e));
    }
  };

  return (
    <Card title="Every entry" actions={
      <div className="flex gap-2">
        <input className={inputClass + ' w-56'} placeholder="Search" value={q} onChange={(e) => { setQ(e.target.value); setPage(1); }} />
        <select className={inputClass + ' w-48'} value={source} onChange={(e) => { setSource(e.target.value); setPage(1); }}>
          <option value="">All kinds</option>
          {['sale', 'cost-of-sales', 'cash-sales', 'production', 'expense', 'accrual', 'paybill-customer', 'paybill-loan', 'paybill-withdrawal', 'withdrawal-split', 'payroll', 'manual', 'reversal'].map((s) => <option key={s} value={s}>{s}</option>)}
        </select>
      </div>
    }>
      {!data ? <Loading /> : (
        <>
          <Table head={['Date', 'Entry', 'Lines', '']}>
            {data.rows.map((j: any) => (
              <tr key={j.id} className={j.reversed || j.is_reversal ? 'text-gray-400' : ''}>
                <Td className="whitespace-nowrap">{day(j.date)}</Td>
                <Td>
                  <p>{j.memo}</p>
                  <p className="text-xs text-gray-500">{j.source}{j.source_table && j.source_table !== 'reversal' ? ` · from ${j.source_table}` : ''}{j.reason ? ` · ${j.reason}` : ''}</p>
                </Td>
                <Td>
                  {j.lines.map((l: any, i: number) => (
                    <p key={i} className="text-xs tabular-nums whitespace-nowrap">{l.debit ? 'Dr' : 'Cr'} {l.account} {l.name.slice(0, 32)} · {kes(l.debit || l.credit)}</p>
                  ))}
                </Td>
                <Td>{!j.reversed && !j.is_reversal && (!j.source_table) && <Button kind="danger" onClick={() => reverse(j.id)}>Reverse</Button>}</Td>
              </tr>
            ))}
          </Table>
          <div className="mt-3 flex items-center gap-2 text-sm">
            <Button disabled={page <= 1} onClick={() => setPage(page - 1)}>Newer</Button>
            <span>Page {data.page} of {Math.max(1, Math.ceil(data.total / data.per_page))} · {data.total} entries</span>
            <Button disabled={page * data.per_page >= data.total} onClick={() => setPage(page + 1)}>Older</Button>
          </div>
          <p className="mt-2 text-xs text-gray-500">Entries that come from a record (petty cash, fuel, sales, the statement) follow that record: correct the record and the books restate on their own. Entries typed here can be reversed.</p>
        </>
      )}
    </Card>
  );
};

const AddExpense: React.FC = () => {
  const today = new Date().toISOString().slice(0, 10);
  const [form, setForm] = useState({ date: today, description: '', amount: '', mpesa_reference: '', account: '', paid_from: 'director' });
  const [suggested, setSuggested] = useState<{ account: string; name: string } | null>(null);
  const [accounts, setAccounts] = useState<any[]>([]);
  const [saving, setSaving] = useState(false);
  useEffect(() => { api.get('/books/accounts').then((r) => setAccounts(r.data.spendable)).catch(() => {}); }, []);
  useEffect(() => {
    if (form.description.length < 3) { setSuggested(null); return; }
    const t = setTimeout(() => api.get('/books/classify', { params: { text: form.description } }).then((r) => setSuggested(r.data)).catch(() => {}), 250);
    return () => clearTimeout(t);
  }, [form.description]);
  const set = (k: string, v: string) => setForm((f) => ({ ...f, [k]: v }));

  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      const r = await api.post('/books/expenses', { ...form, amount: Number(form.amount), account: form.account || undefined });
      toast.success(`Recorded under ${r.data.account_name}. The statements are updated.`);
      setForm({ ...form, description: '', amount: '', mpesa_reference: '', account: '' });
    } catch (err) {
      toast.error(errorText(err));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Card title="Add an expense">
      <form onSubmit={save} className="grid md:grid-cols-2 gap-3 max-w-3xl">
        <Field label="Date"><input type="date" required className={inputClass} value={form.date} onChange={(e) => set('date', e.target.value)} /></Field>
        <Field label="Amount (KES)"><input type="number" min="1" step="1" required className={inputClass} value={form.amount} onChange={(e) => set('amount', e.target.value)} /></Field>
        <Field label="What was it for?" hint={suggested ? `Will go to ${suggested.account} · ${suggested.name}` : undefined}>
          <input required className={inputClass} value={form.description} onChange={(e) => set('description', e.target.value)} placeholder="e.g. Tokens, 1.5L bottles transport, NTSA" />
        </Field>
        <Field label="Account (leave as suggested unless it is wrong)">
          <select className={inputClass} value={form.account} onChange={(e) => set('account', e.target.value)}>
            <option value="">Use the suggestion</option>
            {accounts.map((a) => <option key={a.code} value={a.code}>{a.code} · {a.name}</option>)}
          </select>
        </Field>
        <Field label="Paid from">
          <select className={inputClass} value={form.paid_from} onChange={(e) => set('paid_from', e.target.value)}>
            <option value="director">Director (from withdrawals or own money) — goes into petty cash too</option>
            <option value="im_bank">I&M Bank float</option>
            <option value="paybill">Straight from the Paybill</option>
            <option value="cash">Cash on hand</option>
            <option value="supplier">Not paid yet (owed to the supplier)</option>
          </select>
        </Field>
        <Field label="M-Pesa reference (optional)"><input className={inputClass} value={form.mpesa_reference} onChange={(e) => set('mpesa_reference', e.target.value)} /></Field>
        <div className="md:col-span-2"><Button kind="primary" type="submit" disabled={saving}>{saving ? 'Saving…' : 'Record expense'}</Button></div>
      </form>
      <p className="mt-3 text-xs text-gray-500">An expense paid by the director is saved in petty cash, so the old pages and the books keep one record. Bottles, caps, labels, wrappers and their transport go to stock, not to expenses; they reach profit or loss as bales are sold.</p>
    </Card>
  );
};

const BooksTab: React.FC = () => (
  <>
    <h1>Books</h1>
    <p className="lead">Double entry. Each expense, sale and payment posts once, and every statement below updates at once.</p>
    <div className="tabs">
      {SUB.map((s) => (
        <NavLink key={s.to} to={`/books/books/${s.to}`} className={({ isActive }) => (isActive ? 'on' : '')}>{s.label}</NavLink>
      ))}
    </div>
    <Routes>
      <Route index element={<Navigate to="pl" replace />} />
      <Route path="expense" element={<AddExpense />} />
      <Route path="pl" element={<ProfitOrLoss />} />
      <Route path="fp" element={<FinancialPosition />} />
      <Route path="cf" element={<CashFlow />} />
      <Route path="tb" element={<TrialBalance />} />
      <Route path="ledger" element={<Ledgers />} />
      <Route path="ledger/:code" element={<Ledgers />} />
      <Route path="entries" element={<Entries />} />
      <Route path="paybill" element={<PaybillTab />} />
    </Routes>
  </>
);

export default BooksTab;
