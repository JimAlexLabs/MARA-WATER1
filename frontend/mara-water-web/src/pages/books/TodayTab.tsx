import React, { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import { Loading, errorText } from './ui';

const n = (v: number) => Math.round(v || 0).toLocaleString('en-KE');
const kes = (v: number) => `KES ${n(Math.abs(v || 0))}`;
const signed = (v: number) => (v < 0 ? `(${n(-v)})` : n(v));
const badge = (gap: number | null, ok = 'Matches') => {
  if (gap === null) return <span className="badge warn">No statement</span>;
  if (Math.abs(gap) < 1) return <span className="badge ok">{ok}</span>;
  return <span className="badge bad">Off by {kes(gap)}</span>;
};

const TodayTab: React.FC = () => {
  const [data, setData] = useState<any>(null);
  const [failed, setFailed] = useState(false);
  const load = useCallback(() => {
    setFailed(false);
    api.get('/books/today').then((r) => setData(r.data)).catch((e) => {
      setFailed(true);
      toast.error(errorText(e));
    });
  }, []);
  useEffect(load, [load]);
  if (failed && !data?.three) {
    return (
      <>
        <h1>Today</h1>
        <p className="lead">POS dashboard is up. Books API for this preview is still being connected — shell and navigation below are the v4.7 layout.</p>
        <button type="button" className="btn" onClick={load}>Retry checks</button>
      </>
    );
  }
  if (!data?.three) return <Loading />;

  const t = data.three;
  const p = data.position;
  const moneyClass = Math.abs(t.money_gap) < 1 ? 'ok' : 'bad';
  const bankClass = t.bank_gap === null ? 'warn' : Math.abs(t.bank_gap) < 1 ? 'ok' : 'bad';

  return (
    <>
      <h1>Today</h1>
      <p className="lead">Three checks that must always agree. Anything off shows here first.</p>
      <div className="grid g3">
        <div className="card check warn">
          <div className="flex"><h3>Bales</h3><span className="badge warn">Count the store</span></div>
          <div className="eq">
            <span>Produced</span><span className="r">{n(t.produced)}</span>
            <span>Sold</span><span className="r">− {n(t.sold)}</span>
            <span className="total">Should be in the store</span><span className="r total">{n(t.in_store)}</span>
          </div>
          <p className="note">Every bale produced is either sold or still in the store. Nobody has counted it yet.</p>
        </div>
        <div className={`card check ${moneyClass}`}>
          <div className="flex"><h3>Money from sales</h3>{badge(t.money_gap)}</div>
          <div className="eq">
            <span>Bales sold × price</span><span className="r">{n(t.sales)}</span>
            <span>Reached the Paybill</span><span className="r">{n(t.paybill_in)}</span>
            <span>Customers still owe</span><span className="r">{n(t.debts)}</span>
            <span>Cash not yet banked</span><span className="r">{n(t.cash)}</span>
            <span className="total">Difference</span><span className="r total">{signed(t.money_gap)}</span>
          </div>
          <p className="note">{t.money_gap < 0 ? 'More was collected or listed as owed than was sold. Match the Paybill payments and check the debts list.' : t.money_gap > 0 ? 'Some sales have no payment and no debt. Find the missing money.' : 'Every shilling sold is in the Paybill, owed, or in cash.'}</p>
        </div>
        <div className={`card check ${bankClass}`}>
          <div className="flex"><h3>Paybill</h3>{badge(t.bank_gap)}</div>
          <div className="eq">
            <span>Statement balance</span><span className="r">{t.statement === null ? '—' : n(t.statement)}</span>
            <span>Our books</span><span className="r">{n(t.books_paybill)}</span>
            <span className="total">Difference</span><span className="r total">{t.bank_gap === null ? '—' : signed(t.bank_gap)}</span>
          </div>
          <p className="note">{kes(t.unmatched)} came in on the statement and is not yet matched to a sale.</p>
        </div>
      </div>

      <h2>Position</h2>
      <div className="grid g4">
        <div className="card"><div className="label">Owed to the director</div><div className="big">{kes(p.director_loan)}</div><p className="note">Company costs the director paid beyond Paybill withdrawals</p></div>
        <div className="card"><div className="label">Customers owe</div><div className="big">{kes(t.debts)}</div><p className="note">Open debts list</p></div>
        <div className="card"><div className="label">Sales to date</div><div className="big">{kes(t.sales)}</div><p className="note">{n(t.sold)} bales</p></div>
        <div className="card"><div className="label">{p.result < 0 ? 'Loss to date' : 'Profit to date'}</div><div className="big">{kes(p.result)}</div><p className="note">After cost of bales sold</p></div>
      </div>

      <h2>Needs action</h2>
      <div className="card">
        <table>
          <thead><tr><th>What</th><th>Where</th><th className="n">Amount</th></tr></thead>
          <tbody>
            {Math.abs(t.money_gap) >= 1 && <tr><td>Sales do not equal Paybill + debts + cash</td><td><Link className="link" to="/books/books/paybill">Books › Paybill check</Link></td><td className="n">{kes(t.money_gap)}</td></tr>}
            {t.unmatched >= 1 && <tr><td>Paybill money not matched to a sale</td><td><Link className="link" to="/books/sell">Sell › Match a payment</Link></td><td className="n">{kes(t.unmatched)}</td></tr>}
            {t.bank_gap !== null && Math.abs(t.bank_gap) >= 1 && <tr><td>Books and Paybill statement differ</td><td><Link className="link" to="/books/books/paybill">Books › Paybill check</Link></td><td className="n">{kes(t.bank_gap)}</td></tr>}
            <tr><td>Store not counted against {n(t.in_store)} bales</td><td><Link className="link" to="/books/stock">Stock › Count</Link></td><td className="n">{n(t.in_store)} bales</td></tr>
            {data.todo.lots_needing_counts.map((lot: any) => (
              <tr key={lot.lot_no}><td>Delivery {lot.lot_no} still needs {lot.needs.join(', ')}</td><td><Link className="link" to="/books/stock">Stock › Deliveries</Link></td><td className="n">—</td></tr>
            ))}
            {data.todo.withdrawals_to_explain > 0 && <tr><td>Withdrawals waiting for what they paid</td><td><Link className="link" to="/books/books/paybill">Books › Paybill check</Link></td><td className="n">{data.todo.withdrawals_to_explain}</td></tr>}
            <tr><td>Pay back Derrick and Diana</td><td><Link className="link" to="/books/plan">Plan</Link></td><td className="n">{kes(p.shareholder_loans)}</td></tr>
            <tr><td>Pay back the director</td><td><Link className="link" to="/books/plan">Plan</Link></td><td className="n">{kes(p.director_loan)}</td></tr>
          </tbody>
        </table>
      </div>
    </>
  );
};

export default TodayTab;
