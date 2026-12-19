import React, { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import PaybillTab from './PaybillTab';
import { Loading, errorText } from './ui';

const NAMES: Record<string, string> = { '0.5': '0.5L Bottle', '1': '1L Bottle', '1.5': '1.5L Bottle', '5': '5L Container', '10': '10L Container', '20': '20L Container' };
const n = (v: number) => Math.round(v || 0).toLocaleString('en-KE');

const SellScreen: React.FC = () => {
  const [lots, setLots] = useState<any>(null);
  useEffect(() => { api.get('/books/lots').then((r) => setLots(r.data)).catch((e) => toast.error(errorText(e))); }, []);
  if (!lots) return <Loading />;
  return (
    <>
      <h1>Sell</h1>
      <p className="lead">A sale needs a payment method, and the same M-Pesa receipt cannot be used twice. Direct Paybill payments are matched here until they are linked to a sale.</p>
      <div className="tiles">
        {['0.5', '1', '1.5', '5', '10', '20'].map((size) => {
          const left = (lots.produced[size] || 0) - (lots.sold[size] || 0);
          const price = lots.prices?.[size] ?? lots.prices?.[Number(size)];
          return (
            <div className="tile" key={size}>
              <b>{NAMES[size]}</b>
              <div className="price">{price ? n(price) : '—'}</div>
              <span className="muted">per bale · {n(left)} should be in store</span>
            </div>
          );
        })}
      </div>
      <h2>Customer paid</h2>
      <p className="lead">Open a payment, then link it to the sale or the debt it paid. <Link className="link" to="/books/books/paybill">Paybill check</Link> shows the same lines beside the statement.</p>
      <PaybillTab />
    </>
  );
};

export default SellScreen;
