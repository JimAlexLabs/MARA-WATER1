import React, { useCallback, useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import { Button, Card, Empty, Field, Loading, Pill, Stat, Table, Td, day, errorText, inputClass, kes } from './ui';

type Line = {
  id: string; receipt: string; at: string; kind: string; payer: string | null; account_text: string | null;
  paid_in: number; withdrawn: number; balance: number | null; matched_type: string | null; matched_label: string | null;
  match_note: string | null; splits: { id: string; use: string; account: string; account_name: string; amount: number; note: string | null }[];
};

const when = (d: string) => new Date(d.replace(' ', 'T')).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

const LinkPanel: React.FC<{ line: Line; onDone: () => void }> = ({ line, onDone }) => {
  const [data, setData] = useState<any>(null);
  const [note, setNote] = useState('');
  useEffect(() => { api.get(`/books/paybill/lines/${line.id}/candidates`).then((r) => setData(r.data)).catch((e) => toast.error(errorText(e))); }, [line.id]);

  const link = async (type: string | null, id: string | null, bales?: string) => {
    try {
      const text = type === 'unrecorded_sale' && bales ? `${bales} bales. ${note}`.trim() : note;
      await api.post(`/books/paybill/lines/${line.id}/link`, { type, matched_id: id, note: text || undefined });
      toast.success(type ? 'Linked. The books follow.' : 'Link removed');
      onDone();
    } catch (e) { toast.error(errorText(e)); }
  };
  const markLoan = async () => {
    try {
      await api.post(`/books/paybill/lines/${line.id}/link`, { kind: 'loan' });
      toast.success('Marked as a loan. It now sits on the lender loan account.');
      onDone();
    } catch (e) { toast.error(errorText(e)); }
  };

  if (!data) return <Loading />;
  const group = (title: string, rows: any[]) => (
    <div>
      <p className="text-xs font-medium text-gray-600 mb-1">{title}</p>
      {rows.length === 0 ? <p className="text-xs text-gray-400">None near this day.</p> : (
        <ul className="space-y-1">
          {rows.map((r) => (
            <li key={r.id} className="flex items-center justify-between gap-2 text-sm">
              <span>{r.label} <span className="text-xs text-gray-500">{day(r.date)} · KES {kes(r.amount)}{r.exact ? ' · same amount' : ''}{r.taken ? ' · already linked to another payment' : ''}</span></span>
              <Button disabled={r.taken} onClick={() => link(r.type, r.id)}>Link</Button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
  return (
    <div className="space-y-3 rounded-lg bg-gray-50 dark:bg-gray-900 p-3">
      <p className="text-sm">Payment <b>{line.receipt}</b> · KES {kes(line.paid_in)} from {line.payer || 'unknown payer'}{line.account_text ? ` (typed "${line.account_text}")` : ''}</p>
      {group('Sales recorded on the app', [...data.orders, ...data.trip_sales].sort((a, b) => Number(b.exact) - Number(a.exact)))}
      {group('Open customer debts', data.debts)}
      <Field label="Note (for a sale never keyed, write the bales and product)">
        <input className={inputClass} value={note} onChange={(e) => setNote(e.target.value)} placeholder="e.g. 10 × 1.5L to Riat shop" />
      </Field>
      <div className="flex flex-wrap gap-2">
        <Button kind="primary" onClick={() => { const b = window.prompt('How many bales did this payment buy?'); if (b) link('unrecorded_sale', null, b); }}>Sale never keyed: record it</Button>
        <Button onClick={() => link('other_income', null)}>Not a sale (test or other income)</Button>
        <Button onClick={markLoan}>This is a loan, not a sale</Button>
        {line.matched_type && <Button kind="danger" onClick={() => link(null, null)}>Remove link</Button>}
      </div>
    </div>
  );
};

const SplitPanel: React.FC<{ line: Line; uses: Record<string, { account: string | null; label: string }>; accounts: any[]; onDone: () => void }> = ({ line, uses, accounts, onDone }) => {
  const [rows, setRows] = useState(line.splits.length ? line.splits.map((s) => ({ use: s.use, amount: String(s.amount), account: s.account, note: s.note || '' })) : [{ use: 'director', amount: String(line.withdrawn), account: '', note: '' }]);
  const total = rows.reduce((s, r) => s + (Number(r.amount) || 0), 0);
  const left = Math.round((line.withdrawn - total) * 100) / 100;
  const set = (i: number, k: string, v: string) => setRows((rs) => rs.map((r, j) => (j === i ? { ...r, [k]: v } : r)));
  const save = async () => {
    try {
      await api.post(`/books/paybill/lines/${line.id}/splits`, { splits: rows.map((r) => ({ use: r.use, amount: Number(r.amount) || 0, account: r.account || undefined, note: r.note || undefined })) });
      toast.success(left === 0 ? 'Saved. Every shilling of this withdrawal is explained.' : `Saved. KES ${kes(left)} stays with the director until it is explained.`);
      onDone();
    } catch (e) { toast.error(errorText(e)); }
  };
  return (
    <div className="space-y-2 rounded-lg bg-gray-50 dark:bg-gray-900 p-3">
      <p className="text-sm">Withdrawal <b>{line.receipt}</b> · KES {kes(line.withdrawn)}. Say what each part was used for.</p>
      {rows.map((r, i) => (
        <div key={i} className="grid md:grid-cols-12 gap-2 items-end">
          <div className="md:col-span-4">
            <select className={inputClass} value={r.use} onChange={(e) => set(i, 'use', e.target.value)}>
              {Object.entries(uses).map(([k, u]) => <option key={k} value={k}>{u.label}</option>)}
            </select>
          </div>
          {r.use === 'expense' && (
            <div className="md:col-span-3">
              <select className={inputClass} value={r.account} onChange={(e) => set(i, 'account', e.target.value)}>
                <option value="">Pick the account…</option>
                {accounts.map((a) => <option key={a.code} value={a.code}>{a.code} · {a.name}</option>)}
              </select>
            </div>
          )}
          <div className="md:col-span-2"><input type="number" className={inputClass} value={r.amount} onChange={(e) => set(i, 'amount', e.target.value)} /></div>
          <div className={r.use === 'expense' ? 'md:col-span-2' : 'md:col-span-5'}><input className={inputClass} placeholder="What exactly" value={r.note} onChange={(e) => set(i, 'note', e.target.value)} /></div>
          <div className="md:col-span-1"><Button kind="danger" onClick={() => setRows(rows.filter((_, j) => j !== i))}>×</Button></div>
        </div>
      ))}
      <div className="flex flex-wrap items-center gap-2">
        <Button onClick={() => setRows([...rows, { use: 'expense', amount: left > 0 ? String(left) : '', account: '', note: '' }])}>Add a part</Button>
        <Button kind="primary" onClick={save}>Save</Button>
        <span className={`text-sm ${left === 0 ? 'text-emerald-700' : left < 0 ? 'text-red-700' : 'text-amber-700'}`}>
          {left === 0 ? 'Fully explained' : left > 0 ? `KES ${kes(left)} not yet explained` : `KES ${kes(-left)} over the withdrawal`}
        </span>
      </div>
    </div>
  );
};

const PaybillTab: React.FC = () => {
  const [summary, setSummary] = useState<any>(null);
  const [lines, setLines] = useState<Line[]>([]);
  const [days, setDays] = useState<any[]>([]);
  const [accounts, setAccounts] = useState<any[]>([]);
  const [filter, setFilter] = useState({ kind: '', state: 'open', q: '' });
  const [open, setOpen] = useState<string | null>(null);
  const [file, setFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);

  const load = useCallback(() => {
    api.get('/books/paybill', { params: { kind: filter.kind || undefined, state: filter.state || undefined, q: filter.q || undefined } })
      .then((r) => { setSummary(r.data.summary); setLines(r.data.lines); })
      .catch((e) => toast.error(errorText(e)));
    api.get('/books/paybill/daily').then((r) => setDays(r.data.days)).catch(() => {});
  }, [filter]);
  useEffect(() => { const t = setTimeout(load, 200); return () => clearTimeout(t); }, [load]);
  useEffect(() => { api.get('/books/accounts').then((r) => setAccounts(r.data.spendable)).catch(() => {}); }, []);

  const upload = async () => {
    if (!file) return;
    setUploading(true);
    try {
      const body = new FormData();
      body.append('file', file);
      const r = await api.post('/books/paybill/import', body, { headers: { 'Content-Type': 'multipart/form-data' } });
      const d = r.data;
      toast.success(`${d.new} new lines, ${d.already_imported} already on file. Closing KES ${kes(d.closing)}. ${d.balance_breaks.length ? `${d.balance_breaks.length} balance breaks!` : 'Every balance follows.'} ${d.auto_matched} matched on receipt.`);
      setFile(null);
      load();
    } catch (e) { toast.error(errorText(e)); } finally { setUploading(false); }
  };

  if (!summary) return <Loading />;
  const done = () => { setOpen(null); load(); };

  return (
    <div className="space-y-4">
      <Card title="Upload the Paybill statement">
        <div className="flex flex-wrap items-end gap-3">
          <Field label="AfriGig statement, CSV or Excel" hint="Export it from the AfriGig portal. The same file can be uploaded again safely.">
            <input type="file" accept=".csv,.txt,.xlsx,.xls" onChange={(e) => setFile(e.target.files?.[0] || null)} />
          </Field>
          <Button kind="primary" disabled={!file || uploading} onClick={upload}>{uploading ? 'Reading…' : 'Import'}</Button>
        </div>
        {summary.imports.length > 0 && (
          <p className="mt-3 text-xs text-gray-500">Last import: {summary.imports[0].file_name} on {day(summary.imports[0].created_at)}, {summary.imports[0].rows_new} new lines, closing KES {kes(Number(summary.imports[0].closing_balance))}.</p>
        )}
      </Card>

      <div className="grid grid-cols-2 md:grid-cols-4 gap-2">
        <Stat label="Statement balance" value={summary.statement_balance === null ? '—' : `KES ${kes(summary.statement_balance)}`} hint={summary.statement_to ? `to ${day(summary.statement_to)}` : 'No statement yet'} />
        <Stat label="Customer money in" value={`KES ${kes(summary.customers_in)}`} hint={`${summary.open_payments} not linked · KES ${kes(summary.open_payments_amount)}`} tone={summary.open_payments ? 'bad' : 'good'} />
        <Stat label="Loans paid in" value={`KES ${kes(summary.loans_in)}`} hint="Derrick and Diana" />
        <Stat label="Withdrawn" value={`KES ${kes(summary.withdrawn)}`} hint={`${summary.unexplained_withdrawals} not yet explained`} tone={summary.unexplained_withdrawals ? 'bad' : 'good'} />
      </div>
      {summary.breaks.length > 0 && (
        <Card title="Statement balances that do not follow">
          <Table head={['Receipt', 'Should be', 'Statement says']} right={[1, 2]}>
            {summary.breaks.map((b: any) => <tr key={b.receipt}><Td>{b.receipt}</Td><Td num>{kes(b.expected)}</Td><Td num>{kes(b.statement)}</Td></tr>)}
          </Table>
        </Card>
      )}

      <Card title="Statement lines" actions={
        <div className="flex flex-wrap gap-2">
          <select className={inputClass + ' w-36'} value={filter.state} onChange={(e) => setFilter({ ...filter, state: e.target.value })}>
            <option value="open">Needs attention</option>
            <option value="">All lines</option>
          </select>
          <select className={inputClass + ' w-36'} value={filter.kind} onChange={(e) => setFilter({ ...filter, kind: e.target.value })}>
            <option value="">Money in and out</option>
            <option value="customer">Customer payments</option>
            <option value="loan">Loans</option>
            <option value="withdrawal">Withdrawals</option>
            <option value="failed">Failed</option>
          </select>
          <input className={inputClass + ' w-48'} placeholder="Receipt, payer or account" value={filter.q} onChange={(e) => setFilter({ ...filter, q: e.target.value })} />
        </div>
      }>
        {lines.length === 0 ? <Empty>Nothing to show. {summary.lines === 0 ? 'Upload a statement first.' : 'Every line here is dealt with.'}</Empty> : (
          <Table head={['When', 'Receipt', 'Payer or reason', 'In', 'Out', 'Balance', 'Status', '']} right={[3, 4, 5]}>
            {lines.map((l) => {
              const explained = l.splits.reduce((s, x) => s + x.amount, 0);
              return (
                <React.Fragment key={l.id}>
                  <tr>
                    <Td className="whitespace-nowrap">{when(l.at)}</Td>
                    <Td>{l.receipt}</Td>
                    <Td>{l.kind === 'withdrawal' ? 'Withdrawal' : l.payer || '—'}{l.account_text && <span className="text-xs text-gray-500"> · {l.account_text}</span>}</Td>
                    <Td num>{l.paid_in ? kes(l.paid_in) : ''}</Td>
                    <Td num>{l.withdrawn ? kes(l.withdrawn) : ''}</Td>
                    <Td num>{l.balance === null ? '' : kes(l.balance)}</Td>
                    <Td>
                      {l.kind === 'loan' && <Pill>Loan</Pill>}
                      {l.kind === 'failed' && <Pill tone="warn">Not completed</Pill>}
                      {l.kind === 'customer' && (l.matched_type ? <Pill tone="good">{l.matched_label}</Pill> : <Pill tone="bad">Not linked</Pill>)}
                      {l.kind === 'withdrawal' && (explained >= l.withdrawn ? <Pill tone="good">Explained</Pill> : <Pill tone="bad">{explained ? `KES ${kes(l.withdrawn - explained)} left` : 'Not explained'}</Pill>)}
                      {l.match_note && <p className="text-xs text-gray-500">{l.match_note}</p>}
                      {l.splits.map((s) => <p key={s.id} className="text-xs text-gray-500">{kes(s.amount)} · {s.account_name}{s.note ? ` · ${s.note}` : ''}</p>)}
                    </Td>
                    <Td>{(l.kind === 'customer' || l.kind === 'withdrawal' || l.kind === 'loan') && <Button onClick={() => setOpen(open === l.id ? null : l.id)}>{l.kind === 'withdrawal' ? 'Explain' : 'Link'}</Button>}</Td>
                  </tr>
                  {open === l.id && (
                    <tr><td colSpan={8} className="py-2">
                      {l.kind === 'withdrawal'
                        ? <SplitPanel line={l} uses={summary.split_uses} accounts={accounts} onDone={done} />
                        : <LinkPanel line={l} onDone={done} />}
                    </td></tr>
                  )}
                </React.Fragment>
              );
            })}
          </Table>
        )}
      </Card>

      <Card title="Each day: money in against bales sold, last 30 days">
        <Table head={['Day', 'Bales', 'Sales value', 'Should reach Paybill', 'Reached Paybill', 'Difference']} right={[1, 2, 3, 4, 5]}>
          {days.map((d) => (
            <tr key={d.date}>
              <Td>{day(d.date)}</Td><Td num>{d.bales_sold || '—'}</Td><Td num>{kes(d.sales_value)}</Td><Td num>{kes(d.expected_on_paybill)}</Td>
              <Td num>{kes(d.paybill_in)}{d.payments_unlinked ? <span className="text-amber-700"> ({d.payments_unlinked})</span> : ''}</Td>
              <Td num className={Math.abs(d.difference) < 1 ? 'text-emerald-700' : 'text-red-700'}>{kes(d.difference, { sign: true })}</Td>
            </tr>
          ))}
        </Table>
      </Card>
    </div>
  );
};

export default PaybillTab;
