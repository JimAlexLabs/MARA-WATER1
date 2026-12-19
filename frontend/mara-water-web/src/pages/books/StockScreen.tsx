import React, { useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import LotsTab from './LotsTab';
import { Loading, errorText } from './ui';

const NAMES: Record<string, string> = { '0.5': '0.5L Bottle', '1': '1L Bottle', '1.5': '1.5L Bottle', '5': '5L Container', '10': '10L Container', '20': '20L Container' };
const n = (v: number) => Math.round(v || 0).toLocaleString('en-KE');

const StockScreen: React.FC = () => {
  const [data, setData] = useState<any>(null);
  useEffect(() => { api.get('/books/lots').then((r) => setData(r.data)).catch((e) => toast.error(errorText(e))); }, []);
  if (!data) return <Loading />;
  const sizes = ['0.5', '1', '1.5', '5', '10', '20'];
  const produced = sizes.reduce((s, k) => s + (data.produced[k] || 0), 0);
  const sold = sizes.reduce((s, k) => s + (data.sold[k] || 0), 0);
  return (
    <>
      <h1>Stock</h1>
      <p className="lead">Bales only. Produced in, sold out, the rest must be in the store.</p>
      <div className="card">
        <table>
          <thead><tr><th>Product</th><th className="n">Produced</th><th className="n">Sold</th><th className="n">Should be in store</th><th className="n">Counted</th><th className="n">Difference</th></tr></thead>
          <tbody>
            {sizes.map((size) => {
              const p = data.produced[size] || 0;
              const s = data.sold[size] || 0;
              return (
                <tr key={size}>
                  <td>{NAMES[size]}</td>
                  <td className="n">{n(p)}</td>
                  <td className="n">{n(s)}</td>
                  <td className="n"><b>{n(p - s)}</b></td>
                  <td className="n"><span className="muted">not counted</span></td>
                  <td className="n"></td>
                </tr>
              );
            })}
            <tr className="grand"><td>Total</td><td className="n">{n(produced)}</td><td className="n">{n(sold)}</td><td className="n">{n(produced - sold)}</td><td></td><td></td></tr>
          </tbody>
        </table>
      </div>
      <p className="note">The store count is still to be entered. Until then the difference stays open.</p>
      <h2>Deliveries</h2>
      <p className="lead">Each bottle delivery, what it cost, and the revenue it should bring.</p>
      <LotsTab />
    </>
  );
};

export default StockScreen;
