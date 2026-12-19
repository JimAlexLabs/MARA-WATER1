import React, { useEffect, useState } from 'react';
import toast from 'react-hot-toast';
import { api } from '../../services/api';
import { Button, Card, Empty, Loading, Pill, Table, Td, day, errorText, kes } from './ui';

const moneyish = (k: string) => /amount|cost|total|balance|price|debit|credit|paid|gross|net|salary|litres|liters/.test(k);

const RecordRows: React.FC<{ table: string }> = ({ table }) => {
  const [data, setData] = useState<any>(null);
  useEffect(() => {
    setData(null);
    api.get(`/books/records/${table}`).then((r) => setData(r.data)).catch((e) => toast.error(errorText(e)));
  }, [table]);
  if (!data) return <Loading />;
  if (!data.rows.length) return <Empty>No records here yet.</Empty>;
  return (
    <Table head={data.columns.map((c: string) => c.replace(/_/g, ' '))}>
      {data.rows.map((r: any, i: number) => (
        <tr key={i}>{data.columns.map((c: string) => <Td key={c} num={moneyish(c)}>{typeof r[c] === 'number' && moneyish(c) ? kes(r[c]) : String(r[c] ?? '')}</Td>)}</tr>
      ))}
    </Table>
  );
};

const RecordsTab: React.FC = () => {
  const [data, setData] = useState<any>(null);
  const [open, setOpen] = useState<string | null>(null);
  useEffect(() => { api.get('/books/records').then((r) => setData(r.data)).catch((e) => toast.error(errorText(e))); }, []);
  if (!data) return <Loading />;
  return (
    <div className="space-y-4">
      <Card title="Where every record is kept">
        <Table head={['Area', 'Record', 'Count', 'First', 'Last', 'Last keyed', 'Where in v4.7', '']} right={[2]}>
          {data.records.map((r: any) => (
            <React.Fragment key={r.table}>
              <tr>
                <Td>{r.area}</Td>
                <Td>{r.label}</Td>
                <Td num>{r.missing ? '—' : r.count.toLocaleString('en-KE')}</Td>
                <Td>{day(r.first)}</Td>
                <Td>{day(r.last)}</Td>
                <Td>{r.days_since === null ? '—' : <Pill tone={r.days_since > 7 ? 'warn' : 'good'}>{r.days_since === 0 ? 'today' : `${r.days_since} days ago`}</Pill>}</Td>
                <Td className="text-xs text-gray-600">{r.home}</Td>
                <Td>{!r.missing && r.count > 0 && <Button onClick={() => setOpen(open === r.table ? null : r.table)}>{open === r.table ? 'Hide' : 'Open'}</Button>}</Td>
              </tr>
              {open === r.table && <tr><td colSpan={8} className="pb-3"><RecordRows table={r.table} /></td></tr>}
            </React.Fragment>
          ))}
        </Table>
        <p className="mt-2 text-xs text-gray-500">Every record keyed since the start is kept. A log that stops being keyed shows amber, so a missed fuel log, production run or water test is noticed the same week.</p>
      </Card>
      <Card title="Working days in the last month with nothing keyed">
        {data.gaps.length === 0 ? <Empty>Production and sales were keyed every working day.</Empty> : (
          <div className="flex flex-wrap gap-1">{data.gaps.map((g: any) => <Pill key={g.date} tone="warn">{day(g.date)}: no {g.missing.join(' or ')}</Pill>)}</div>
        )}
      </Card>
    </div>
  );
};

export default RecordsTab;
