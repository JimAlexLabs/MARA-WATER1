import React, { useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import RecordsTab from './RecordsTab';
import TransactionLogsDownload from '../../components/TransactionLogsDownload';
import { Loading, day, errorText } from './ui';

const LogScreen: React.FC = () => {
  const [rows, setRows] = useState<any[] | null>(null);
  useEffect(() => {
    api.get('/books/journals', { params: { page: 1 } })
      .then((r) => setRows(r.data.rows || []))
      .catch((e) => {
        toast.error(errorText(e));
        setRows([]);
      });
  }, []);
  if (!rows) return <Loading />;
  return (
    <>
      <h1>Log</h1>
      <p className="lead">Every change is kept. A wrong entry is cancelled by a reversing entry, and both stay on record.</p>
      <div className="card" style={{ marginBottom: '1rem' }}><TransactionLogsDownload /></div>
      <div className="card">
        <table>
          <thead><tr><th>When</th><th>What changed</th></tr></thead>
          <tbody>
            {rows.length === 0 ? (
              <tr><td colSpan={2}>No journal rows yet on this API.</td></tr>
            ) : rows.map((j: any) => (
              <tr key={j.id}>
                <td>{day(j.date || j.entry_date)}</td>
                <td>{j.memo}{j.reversed ? ' · later reversed' : ''}{j.is_reversal ? ' · reversal' : ''}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <h2>Where each record is kept</h2>
      <RecordsTab />
    </>
  );
};

export default LogScreen;
