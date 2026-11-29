import React, { useEffect, useState } from 'react';
import { api } from '../services/api';
import toast from 'react-hot-toast';

type TicketItem = {
  id?: string;
  sku_id?: string;
  sku?: { name: string; code: string };
  qty_bales: number;
  unit_price: number;
  line_amount: number;
  below_min_price?: boolean;
};

type Payment = {
  id: string;
  paid_at: string;
  amount: number;
  notes?: string;
  recorder?: { name?: string };
};

type Ticket = {
  id: string;
  ticket_no: string;
  customer_name?: string;
  customer?: { name: string };
  taken_at: string;
  expected_pay_at?: string;
  agreed_amount: number;
  balance: number;
  status: string;
  notes?: string;
  items_pending?: boolean;
  items: TicketItem[];
  payments: Payment[];
};

const DebtSalesPage: React.FC = () => {
  const [tickets, setTickets] = useState<Ticket[]>([]);
  const [summary, setSummary] = useState<{ open_count: number; open_balance: number; min_bale_price: number } | null>(null);
  const [loading, setLoading] = useState(true);
  const [skus, setSkus] = useState<{ id: string; name: string; code: string }[]>([]);
  const [showForm, setShowForm] = useState(false);
  const [payTicket, setPayTicket] = useState<Ticket | null>(null);
  const [payAmount, setPayAmount] = useState('');
  const [payDate, setPayDate] = useState(new Date().toISOString().slice(0, 10));
  const [form, setForm] = useState({
    customer_name: '',
    taken_at: new Date().toISOString().slice(0, 10),
    expected_pay_at: '',
    agreed_amount: '',
    notes: '',
    sku_id: '',
    qty_bales: '',
    unit_price: '',
    items: [] as TicketItem[],
  });

  const load = () => {
    setLoading(true);
    api.get('/finance/debt-tickets')
      .then((res) => {
        setTickets(res.data.data.tickets || []);
        setSummary(res.data.data.summary || null);
      })
      .catch(() => toast.error('Failed to load debt tickets'))
      .finally(() => setLoading(false));
  };

  useEffect(() => {
    load();
    api.get('/production/skus').then((res) => {
      const list = res.data.data || res.data || [];
      setSkus(Array.isArray(list) ? list : []);
    }).catch(() => {
      api.get('/operations/skus').then((res) => setSkus(res.data.data || [])).catch(() => {});
    });
  }, []);

  const addLine = () => {
    if (!form.sku_id || !form.qty_bales || !form.unit_price) {
      toast.error('SKU, bales and price required');
      return;
    }
    const qty = Number(form.qty_bales);
    const price = Number(form.unit_price);
    setForm((f) => ({
      ...f,
      items: [...f.items, { sku_id: f.sku_id, qty_bales: qty, unit_price: price, line_amount: qty * price }],
      sku_id: '',
      qty_bales: '',
      unit_price: '',
    }));
  };

  const submitTicket = async () => {
    try {
      await api.post('/finance/debt-tickets', {
        customer_name: form.customer_name,
        taken_at: form.taken_at,
        expected_pay_at: form.expected_pay_at || null,
        agreed_amount: Number(form.agreed_amount),
        notes: form.notes || null,
        items_pending: form.items.length === 0,
        items: form.items,
      });
      toast.success('Debt ticket created');
      setShowForm(false);
      setForm({
        customer_name: '',
        taken_at: new Date().toISOString().slice(0, 10),
        expected_pay_at: '',
        agreed_amount: '',
        notes: '',
        sku_id: '',
        qty_bales: '',
        unit_price: '',
        items: [],
      });
      load();
    } catch (e: any) {
      toast.error(e?.response?.data?.message || 'Could not create ticket');
    }
  };

  const submitPayment = async () => {
    if (!payTicket) return;
    try {
      await api.post(`/finance/debt-tickets/${payTicket.id}/pay`, {
        paid_at: payDate,
        amount: Number(payAmount),
      });
      toast.success('Payment recorded');
      setPayTicket(null);
      setPayAmount('');
      load();
    } catch (e: any) {
      toast.error(e?.response?.data?.message || 'Payment failed');
    }
  };

  const statusColor = (s: string) => {
    if (s === 'cleared') return 'bg-green-100 text-green-800';
    if (s === 'partial') return 'bg-amber-100 text-amber-800';
    if (s === 'open') return 'bg-red-100 text-red-800';
    return 'bg-gray-100 text-gray-700';
  };

  return (
    <div className="p-4 sm:p-6 space-y-4">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold text-gray-900 dark:text-gray-100">Debt Sales</h1>
          <p className="text-sm text-gray-500">Separate from the Sales Report. Partial payments keep history; full repayment creates a sale dated that day.</p>
        </div>
        <button type="button" onClick={() => setShowForm(true)} className="px-3 py-2 rounded-lg bg-blue-700 text-white text-sm">
          New debt ticket
        </button>
      </div>

      {summary && (
        <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
          <div className="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
            <p className="text-xs text-gray-500">Open tickets</p>
            <p className="text-xl font-bold">{summary.open_count}</p>
          </div>
          <div className="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
            <p className="text-xs text-gray-500">Open balance</p>
            <p className="text-xl font-bold">KES {Number(summary.open_balance).toLocaleString()}</p>
          </div>
          <div className="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
            <p className="text-xs text-gray-500">Min bale price</p>
            <p className="text-xl font-bold">KES {summary.min_bale_price}</p>
          </div>
        </div>
      )}

      {showForm && (
        <div className="rounded-lg border border-blue-200 bg-blue-50/50 dark:bg-blue-950/20 p-4 space-y-3">
          <h2 className="font-medium">New debt ticket</h2>
          <div className="grid sm:grid-cols-2 gap-2">
            <input className="border rounded px-2 py-1.5 text-sm" placeholder="Customer name" value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} />
            <input type="number" className="border rounded px-2 py-1.5 text-sm" placeholder="Agreed amount" value={form.agreed_amount} onChange={(e) => setForm({ ...form, agreed_amount: e.target.value })} />
            <label className="text-xs text-gray-600">Taken
              <input type="date" className="border rounded px-2 py-1.5 text-sm w-full" value={form.taken_at} onChange={(e) => setForm({ ...form, taken_at: e.target.value })} />
            </label>
            <label className="text-xs text-gray-600">Expected pay
              <input type="date" className="border rounded px-2 py-1.5 text-sm w-full" value={form.expected_pay_at} onChange={(e) => setForm({ ...form, expected_pay_at: e.target.value })} />
            </label>
          </div>
          <textarea className="border rounded px-2 py-1.5 text-sm w-full" placeholder="Notes" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
          <div className="flex flex-wrap gap-2 items-end">
            <select className="border rounded px-2 py-1.5 text-sm" value={form.sku_id} onChange={(e) => setForm({ ...form, sku_id: e.target.value })}>
              <option value="">SKU</option>
              {skus.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
            <input type="number" className="border rounded px-2 py-1.5 text-sm w-24" placeholder="Bales" value={form.qty_bales} onChange={(e) => setForm({ ...form, qty_bales: e.target.value })} />
            <input type="number" className="border rounded px-2 py-1.5 text-sm w-28" placeholder="Price/bale" value={form.unit_price} onChange={(e) => setForm({ ...form, unit_price: e.target.value })} />
            <button type="button" onClick={addLine} className="px-2 py-1.5 text-sm border rounded">Add line</button>
          </div>
          {form.items.length > 0 && (
            <ul className="text-sm space-y-1">
              {form.items.map((it, i) => (
                <li key={i}>{skus.find((s) => s.id === it.sku_id)?.name || it.sku_id}: {it.qty_bales} × {it.unit_price} = {it.line_amount}
                  {summary && it.unit_price < summary.min_bale_price ? <span className="text-red-600 ml-1">below min</span> : null}
                </li>
              ))}
            </ul>
          )}
          <div className="flex gap-2">
            <button type="button" onClick={submitTicket} className="px-3 py-1.5 bg-blue-700 text-white rounded text-sm">Save ticket</button>
            <button type="button" onClick={() => setShowForm(false)} className="px-3 py-1.5 border rounded text-sm">Cancel</button>
          </div>
        </div>
      )}

      {loading ? (
        <p className="text-sm text-gray-500">Loading…</p>
      ) : (
        <div className="space-y-3">
          {tickets.map((t) => (
            <div key={t.id} className="rounded-lg border border-gray-200 dark:border-gray-700 p-4">
              <div className="flex flex-wrap justify-between gap-2 mb-2">
                <div>
                  <p className="font-medium">{t.customer?.name || t.customer_name} <span className="text-xs text-gray-500">{t.ticket_no}</span></p>
                  <p className="text-xs text-gray-500">Taken {String(t.taken_at).slice(0, 10)}{t.expected_pay_at ? ` · due ${String(t.expected_pay_at).slice(0, 10)}` : ''}</p>
                </div>
                <div className="text-right">
                  <span className={`text-xs px-2 py-0.5 rounded-full ${statusColor(t.status)}`}>{t.status}</span>
                  <p className="text-sm mt-1">Agreed {Number(t.agreed_amount).toLocaleString()} · Balance <strong>{Number(t.balance).toLocaleString()}</strong></p>
                </div>
              </div>
              {t.items_pending && <p className="text-xs text-amber-700 mb-1">SKU lines pending confirmation</p>}
              <div className="flex flex-wrap gap-2 text-xs mb-2">
                {(t.items || []).map((it) => (
                  <span key={it.id || `${it.sku_id}-${it.qty_bales}`} className={`px-2 py-1 rounded border ${it.below_min_price ? 'border-red-300 text-red-700' : 'border-gray-200'}`}>
                    {it.sku?.name || 'SKU'}: {Number(it.qty_bales)} @ {Number(it.unit_price)}
                  </span>
                ))}
              </div>
              {(t.payments || []).length > 0 && (
                <div className="text-xs text-gray-600 mb-2">
                  Payments: {(t.payments || []).map((p) => `${String(p.paid_at).slice(0, 10)} ${Number(p.amount).toLocaleString()}`).join(' · ')}
                </div>
              )}
              {['open', 'partial'].includes(t.status) && (
                <button type="button" className="text-sm text-blue-700 underline" onClick={() => { setPayTicket(t); setPayAmount(String(t.balance)); }}>
                  Record payment
                </button>
              )}
            </div>
          ))}
          {tickets.length === 0 && <p className="text-sm text-gray-500">No debt tickets yet.</p>}
        </div>
      )}

      {payTicket && (
        <div className="fixed inset-0 bg-black/40 flex items-center justify-center z-50 p-4">
          <div className="bg-white dark:bg-gray-900 rounded-lg p-4 w-full max-w-sm space-y-3">
            <h3 className="font-medium">Payment — {payTicket.customer_name || payTicket.customer?.name}</h3>
            <p className="text-xs text-gray-500">Balance {Number(payTicket.balance).toLocaleString()}. Full payment clears the ticket and posts a sale dated that day.</p>
            <input type="date" className="border rounded px-2 py-1.5 text-sm w-full" value={payDate} onChange={(e) => setPayDate(e.target.value)} />
            <input type="number" className="border rounded px-2 py-1.5 text-sm w-full" value={payAmount} onChange={(e) => setPayAmount(e.target.value)} />
            <div className="flex gap-2">
              <button type="button" onClick={submitPayment} className="px-3 py-1.5 bg-blue-700 text-white rounded text-sm">Save</button>
              <button type="button" onClick={() => setPayTicket(null)} className="px-3 py-1.5 border rounded text-sm">Cancel</button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
};

export default DebtSalesPage;
