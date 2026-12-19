import React, { useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import { Loading, errorText } from './ui';

const PeopleScreen: React.FC = () => {
  const [users, setUsers] = useState<any[] | null>(null);
  const [runs, setRuns] = useState<any[]>([]);
  useEffect(() => {
    api.get('/users').then((r) => setUsers(r.data.data || r.data || [])).catch((e) => toast.error(errorText(e)));
    api.get('/hr/payroll/runs').then((r) => setRuns(r.data.data || r.data || [])).catch(() => setRuns([]));
  }, []);
  if (!users) return <Loading />;
  return (
    <>
      <h1>People</h1>
      <p className="lead">Staff, and the payroll runs already keyed. A finalized run posts wages to the books.</p>
      <div className="card">
        <table>
          <thead><tr><th>Name</th><th>Role</th><th>Status</th></tr></thead>
          <tbody>
            {users.map((u: any) => (
              <tr key={u.id}>
                <td>{u.full_name || `${u.first_name || ''} ${u.last_name || ''}`.trim()}</td>
                <td>{u.role?.name || u.role?.code || '—'}</td>
                <td>{u.status || '—'}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      <h2>Payroll</h2>
      <div className="card">
        {runs.length === 0 ? <p className="muted">No payroll run is on record.</p> : (
          <table>
            <thead><tr><th>Month</th><th>Status</th></tr></thead>
            <tbody>
              {runs.map((run: any) => <tr key={run.id}><td>{String(run.month || run.period || '').slice(0, 7)}</td><td>{run.status}</td></tr>)}
            </tbody>
          </table>
        )}
      </div>
    </>
  );
};

export default PeopleScreen;
