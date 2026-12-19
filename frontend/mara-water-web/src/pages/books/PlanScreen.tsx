import React, { useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import SettingsTab from './SettingsTab';
import TransactionLogsDownload from '../../components/TransactionLogsDownload';
import { Loading, errorText } from './ui';

const kes = (v: number) => `KES ${Math.round(v || 0).toLocaleString('en-KE')}`;

const PlanScreen: React.FC = () => {
  const [data, setData] = useState<any>(null);
  useEffect(() => {
    api.get('/books/today').then((r) => setData(r.data)).catch((e) => toast.error(errorText(e)));
  }, []);
  if (!data) return <Loading />;
  const p = data.position || {};
  const owed = (p.director_loan || 0) + (p.shareholder_loans || 0) + (p.wages_owed || 0);
  return (
    <>
      <h1>Plan</h1>
      <p className="lead">What the company owes, and how many bales cover the month. These figures come from the books.</p>
      <div className="grid g4">
        <div className="card"><div className="label">Derrick and Diana</div><div className="big">{kes(p.shareholder_loans)}</div><p className="note">Loan, to repay as soon as possible</p></div>
        <div className="card"><div className="label">Director</div><div className="big">{kes(p.director_loan)}</div><p className="note">Loan for costs paid beyond withdrawals</p></div>
        <div className="card"><div className="label">Wages still owed</div><div className="big">{kes(p.wages_owed)}</div><p className="note">Salary still to pay</p></div>
        <div className="card"><div className="label">Total to pay</div><div className="big">{kes(owed)}</div><p className="note">No outside loan remains</p></div>
      </div>
      <div className="card" style={{ marginTop: '1rem' }}><TransactionLogsDownload /></div>
      <h2>Costs used in the books</h2>
      <SettingsTab />
    </>
  );
};

export default PlanScreen;
