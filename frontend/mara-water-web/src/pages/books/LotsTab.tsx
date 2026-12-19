import React, { useCallback, useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import { Button, Card, Empty, Field, Loading, Pill, Table, Td, day, errorText, inputClass, kes } from './ui';

const KINDS = ['bottle', 'cap', 'label', 'baling', 'seal', 'transport', 'other'];
const SIZES = ['0.5', '1', '1.5', '5', '10', '20'];

const blank = { kind: 'bottle', size: '1.5', description: '', qty: '', amount: '', units_per_bale: '' };

const ItemForm: React.FC<{ lotId: string; item?: any; onDone: () => void; onCancel: () => void }> = ({ lotId, item, onDone, onCancel }) => {
  const [f, setF] = useState(item ? { kind: item.kind, size: item.size || '', description: item.description, qty: item.qty ?? '', amount: String(item.amount ?? ''), units_per_bale: item.units_per_bale ?? '' } : blank);
  const set = (k: string, v: string) => setF({ ...f, [k]: v });
  const save = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      const body = { ...f, qty: f.qty === '' ? null : Number(f.qty), amount: Number(f.amount) || 0, units_per_bale: f.units_per_bale === '' ? null : Number(f.units_per_bale), size: f.size || null };
      if (item) await api.put(`/books/lots/${lotId}/items/${item.id}`, body);
      else await api.post(`/books/lots/${lotId}/items`, body);
      toast.success('Saved. Bales, revenue and cost per bale are worked out again.');
      onDone();
    } catch (err) { toast.error(errorText(err)); }
  };
  return (
    <form onSubmit={save} className="grid md:grid-cols-6 gap-2 items-end rounded-lg bg-gray-50 dark:bg-gray-900 p-3">
      <Field label="What"><select className={inputClass} value={f.kind} onChange={(e) => set('kind', e.target.value)}>{KINDS.map((k) => <option key={k}>{k}</option>)}</select></Field>
      <Field label="Size (L)"><select className={inputClass} value={f.size} onChange={(e) => set('size', e.target.value)}><option value="">—</option>{SIZES.map((s) => <option key={s}>{s}</option>)}</select></Field>
      <Field label="Description"><input required className={inputClass} value={f.description} onChange={(e) => set('description', e.target.value)} /></Field>
      <Field label="Quantity"><input type="number" className={inputClass} value={f.qty as any} onChange={(e) => set('qty', e.target.value)} /></Field>
      <Field label="Amount (KES)"><input type="number" className={inputClass} value={f.amount} onChange={(e) => set('amount', e.target.value)} /></Field>
      <div className="flex gap-2"><Button kind="primary" type="submit">Save</Button><Button type="button" onClick={onCancel}>Cancel</Button></div>
    </form>
  );
};

const LotsTab: React.FC = () => {
  const [data, setData] = useState<any>(null);
  const [editing, setEditing] = useState<string | null>(null);
  const [adding, setAdding] = useState<string | null>(null);
  const [newLot, setNewLot] = useState({ received_on: new Date().toISOString().slice(0, 10), supplier: '', note: '' });
  const load = useCallback(() => { api.get('/books/lots').then((r) => setData(r.data)).catch((e) => toast.error(errorText(e))); }, []);
  useEffect(load, [load]);

  const createLot = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await api.post('/books/lots', newLot);
      toast.success('Delivery added. Now add what came in.');
      load();
    } catch (err) { toast.error(errorText(err)); }
  };

  if (!data) return <Loading />;
  const reload = () => { setEditing(null); setAdding(null); load(); };

  return (
    <div className="space-y-4">
      <Card title="Cost and price of one bale">
        <Table head={['Size', 'Bottle', 'Cap', 'Label', 'Baling paper', 'Cost per bale', 'Floor price', 'Left per bale', 'Basis']} right={[1, 2, 3, 4, 5, 6, 7]}>
          {Object.entries(data.cost_per_bale).map(([size, c]: any) => (
            <tr key={size}>
              <Td>{size}L</Td><Td num>{c.bottle}</Td><Td num>{c.cap}</Td><Td num>{c.label}</Td><Td num>{c.sheet}</Td>
              <Td num>{kes(c.per_bale)}</Td><Td num>{data.prices[size]}</Td>
              <Td num className={data.prices[size] - c.per_bale > 0 ? 'text-emerald-700' : 'text-red-700'}>{kes(data.prices[size] - c.per_bale)}</Td>
              <Td className="text-xs text-gray-500">{c.basis}</Td>
            </tr>
          ))}
        </Table>
        <p className="mt-2 text-xs text-gray-500">Produced {Object.entries(data.produced).map(([s, q]) => `${q} × ${s}L`).join(', ')}. Sold {Object.entries(data.sold).map(([s, q]) => `${q} × ${s}L`).join(', ')}.
          {Object.keys(data.not_covered_by_lots).length > 0 && ` Production beyond the bottles recorded in lots: ${Object.entries(data.not_covered_by_lots).map(([s, q]) => `${q} × ${s}L`).join(', ')}. Enter the missing counts.`}</p>
      </Card>

      {data.lots.map((lot: any) => {
        const t = lot.totals;
        return (
          <Card key={lot.id} title={`Delivery ${lot.lot_no} · ${day(lot.received_on)}`} actions={
            <>
              {lot.needs.length > 0 && <Pill tone="warn">Needs: {lot.needs.join(', ')}</Pill>}
              <Button onClick={() => setAdding(adding === lot.id ? null : lot.id)}>Add an item</Button>
            </>
          }>
            <p className="text-sm text-gray-600 dark:text-gray-400 mb-2">{lot.supplier}{lot.note ? ` · ${lot.note}` : ''}</p>
            <div className="grid grid-cols-2 md:grid-cols-5 gap-2 mb-3 text-sm">
              <div><p className="text-xs text-gray-500">Cost</p><b>KES {kes(t.cost)}</b></div>
              <div><p className="text-xs text-gray-500">Bales it can make</p><b>{t.bales_possible || '—'}</b></div>
              <div><p className="text-xs text-gray-500">Should earn</p><b>{t.revenue_expected ? `KES ${kes(t.revenue_expected)}` : '—'}</b></div>
              <div><p className="text-xs text-gray-500">Produced / sold from it</p><b>{t.bales_produced} / {t.bales_sold}</b></div>
              <div><p className="text-xs text-gray-500">Earned so far / still to come</p><b>KES {kes(t.revenue_from_sold)} / {kes(Math.max(0, t.revenue_expected - t.revenue_from_sold))}</b></div>
            </div>
            <Table head={['Item', 'Quantity', 'Amount', 'Bales', 'Expected revenue', 'Produced', 'Sold', 'Left', '']} right={[1, 2, 3, 4, 5, 6, 7]}>
              {lot.items.map((it: any) => (
                <React.Fragment key={it.id}>
                  <tr>
                    <Td>{it.description}<span className="text-xs text-gray-500"> · {it.kind}{it.size ? ` ${it.size}L` : ''}</span></Td>
                    <Td num>{it.qty === null ? <Pill tone="warn">count needed</Pill> : it.qty.toLocaleString('en-KE')}</Td>
                    <Td num>{kes(it.amount)}</Td>
                    <Td num>{it.bales_possible ?? ''}</Td>
                    <Td num>{it.revenue_expected ? kes(it.revenue_expected) : ''}</Td>
                    <Td num>{it.bales_produced ?? ''}</Td>
                    <Td num>{it.bales_sold ?? ''}</Td>
                    <Td num>{it.bottles_left !== undefined ? `${it.bottles_left.toLocaleString('en-KE')} bottles` : ''}</Td>
                    <Td><Button onClick={() => setEditing(editing === it.id ? null : it.id)}>Edit</Button></Td>
                  </tr>
                  {editing === it.id && <tr><td colSpan={9}><ItemForm lotId={lot.id} item={it} onDone={reload} onCancel={() => setEditing(null)} /></td></tr>}
                </React.Fragment>
              ))}
            </Table>
            <p className="mt-2 text-xs text-gray-500">Used in production from this delivery: {lot.materials_used.caps.toLocaleString('en-KE')} caps, {lot.materials_used.labels.toLocaleString('en-KE')} labels, {lot.materials_used.sheets.toLocaleString('en-KE')} sheets of baling paper, {lot.materials_used.seals.toLocaleString('en-KE')} seals.</p>
            {adding === lot.id && <div className="mt-3"><ItemForm lotId={lot.id} onDone={reload} onCancel={() => setAdding(null)} /></div>}
          </Card>
        );
      })}

      <Card title="Add a new delivery">
        <form onSubmit={createLot} className="grid md:grid-cols-4 gap-2 items-end">
          <Field label="Received on"><input type="date" className={inputClass} value={newLot.received_on} onChange={(e) => setNewLot({ ...newLot, received_on: e.target.value })} /></Field>
          <Field label="Supplier"><input className={inputClass} value={newLot.supplier} onChange={(e) => setNewLot({ ...newLot, supplier: e.target.value })} /></Field>
          <Field label="Note"><input className={inputClass} value={newLot.note} onChange={(e) => setNewLot({ ...newLot, note: e.target.value })} /></Field>
          <Button kind="primary" type="submit">Add delivery</Button>
        </form>
      </Card>
      {data.lots.length === 0 && <Empty>No deliveries recorded yet.</Empty>}
    </div>
  );
};

export default LotsTab;
