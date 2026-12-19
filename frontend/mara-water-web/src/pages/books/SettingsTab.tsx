import React, { useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import { Button, Card, Field, Loading, Table, Td, errorText, inputClass } from './ui';

const SettingsTab: React.FC = () => {
  const [data, setData] = useState<any>(null);
  const [costs, setCosts] = useState<Record<string, string>>({});
  const [cashTo, setCashTo] = useState('');
  useEffect(() => {
    api.get('/books/settings').then((r) => {
      setData(r.data);
      setCosts(Object.fromEntries(Object.entries(r.data.standard_costs || {}).map(([k, v]) => [k, String(v)])));
      setCashTo(r.data.cash_sales_to || '');
    }).catch((e) => toast.error(errorText(e)));
  }, []);

  const save = async () => {
    try {
      const r = await api.put('/books/settings', { standard_costs: Object.fromEntries(Object.entries(costs).map(([k, v]) => [k, Number(v) || 0])), cash_sales_to: cashTo });
      toast.success('Saved. The books restate cost of sales on their own.');
      setData({ ...data, ...r.data });
    } catch (e) { toast.error(errorText(e)); }
  };

  if (!data) return <Loading />;
  return (
    <div className="space-y-4">
      <Card title="Standard cost of one bale" actions={<Button kind="primary" onClick={save}>Save</Button>}>
        <Table head={['Size', 'Cost used in the books (KES)', 'Cost worked out from the deliveries now']} right={[1, 2]}>
          {Object.keys(costs).sort((a, b) => Number(a) - Number(b)).map((size) => (
            <tr key={size}>
              <Td>{size}L</Td>
              <Td num><input type="number" className={inputClass + ' w-32 text-right'} value={costs[size]} onChange={(e) => setCosts({ ...costs, [size]: e.target.value })} /></Td>
              <Td num>{data.computed_costs?.[size]?.per_bale ?? '—'}</Td>
            </tr>
          ))}
        </Table>
        <p className="mt-2 text-xs text-gray-500">Costs are fixed once so a new delivery does not silently change the cost of bales already sold. Change them here when the accountant agrees a new standard.</p>
      </Card>
      <Card title="Sales recorded as cash" actions={<Button kind="primary" onClick={save}>Save</Button>}>
        <p className="mb-2 text-sm text-gray-600">Sales on the old pages are often marked cash even when the customer paid the Paybill. Until a receipt is linked, that money stays as still to collect, so the same shilling is not counted twice.</p>
        <Field label="Where cash sales go">
          <select className={inputClass + ' max-w-md'} value={cashTo} onChange={(e) => setCashTo(e.target.value)}>
            <option value="">Stay with the customer until a Paybill receipt is linked</option>
            <option value="2300">Held and used by the director (reduces the director loan)</option>
            <option value="1010">Kept as cash on hand</option>
          </select>
        </Field>
      </Card>
    </div>
  );
};

export default SettingsTab;
