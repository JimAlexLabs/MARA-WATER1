import React, { useEffect, useState } from 'react';
import { api } from '../services/api';
import toast from 'react-hot-toast';

/**
 * Round 7: Admin-only Refills page. From 27 Nov refills are not main sales.
 * Prior tallies stay in "History before 27 Nov" — never hard-deleted.
 */
const CUTOFF = '2026-11-27';

const RefillsPage: React.FC = () => {
  const [rows, setRows] = useState<any[]>([]);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    api.get('/production/refills')
      .then((res) => setRows(res.data.data || res.data || []))
      .catch(() => {
        api.get('/inventory/refills').then((r) => setRows(r.data.data || [])).catch(() => toast.error('Could not load refills'));
      })
      .finally(() => setLoading(false));
  }, []);

  const current = rows.filter((r) => String(r.tally_date || r.date || '').slice(0, 10) >= CUTOFF);
  const history = rows.filter((r) => String(r.tally_date || r.date || '').slice(0, 10) < CUTOFF);

  const Table = ({ list }: { list: any[] }) => (
    <div className="overflow-x-auto rounded border border-gray-200 dark:border-gray-700">
      <table className="min-w-full text-sm">
        <thead className="bg-gray-50 dark:bg-gray-800">
          <tr>
            <th className="px-3 py-2 text-left">Date</th>
            <th className="px-3 py-2 text-left">Size</th>
            <th className="px-3 py-2 text-right">Qty</th>
            <th className="px-3 py-2 text-right">Unit price</th>
            <th className="px-3 py-2 text-left">Notes</th>
          </tr>
        </thead>
        <tbody>
          {list.map((r) => (
            <tr key={r.id} className="border-t border-gray-100 dark:border-gray-800">
              <td className="px-3 py-2">{String(r.tally_date || r.date).slice(0, 10)}</td>
              <td className="px-3 py-2">{r.size_liters}L</td>
              <td className="px-3 py-2 text-right">{r.qty}</td>
              <td className="px-3 py-2 text-right">{r.unit_price != null ? Number(r.unit_price).toLocaleString() : '—'}</td>
              <td className="px-3 py-2">{r.notes || '—'}</td>
            </tr>
          ))}
          {list.length === 0 && (
            <tr><td colSpan={5} className="px-3 py-4 text-gray-500">No rows</td></tr>
          )}
        </tbody>
      </table>
    </div>
  );

  return (
    <div className="p-4 sm:p-6 space-y-6">
      <div>
        <h1 className="text-2xl font-semibold">Refills</h1>
        <p className="text-sm text-gray-500">Admin only. From 27 Nov 2026 refills are tracked here, not in main Sales. Older tallies are kept below.</p>
      </div>
      {loading ? <p className="text-sm text-gray-500">Loading…</p> : (
        <>
          <section className="space-y-2">
            <h2 className="font-medium">Current (from 27 Nov)</h2>
            <Table list={current} />
          </section>
          <section className="space-y-2">
            <h2 className="font-medium">History before 27 Nov</h2>
            <Table list={history} />
          </section>
        </>
      )}
    </div>
  );
};

export default RefillsPage;
