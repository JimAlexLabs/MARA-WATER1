import React from 'react';

export const kes = (n: number | null | undefined, opts: { sign?: boolean } = {}) => {
  if (n === null || n === undefined || Number.isNaN(n)) return '—';
  const v = Math.round(n);
  const s = Math.abs(v).toLocaleString('en-KE');
  if (v < 0) return `(${s})`;
  return opts.sign && v > 0 ? `+${s}` : s;
};

export const day = (d?: string | null) => {
  if (!d) return '—';
  const dt = new Date(d.length <= 10 ? `${d}T00:00:00` : d.replace(' ', 'T'));
  return dt.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
};

export const errorText = (e: any) =>
  e?.response?.data?.message || (e?.response?.data?.errors && Object.values(e.response.data.errors).flat().join(' ')) || e?.message || 'Something went wrong';

export const Card: React.FC<{ title?: React.ReactNode; actions?: React.ReactNode; children: React.ReactNode; className?: string }> = ({ title, actions, children, className = '' }) => (
  <section className={`rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 ${className}`}>
    {(title || actions) && (
      <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 border-b border-gray-100 dark:border-gray-700">
        <h2 className="text-sm font-semibold text-gray-900 dark:text-gray-100">{title}</h2>
        {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
      </div>
    )}
    <div className="p-4">{children}</div>
  </section>
);

export const Stat: React.FC<{ label: string; value: React.ReactNode; hint?: React.ReactNode; tone?: 'good' | 'bad' | 'plain' }> = ({ label, value, hint, tone = 'plain' }) => (
  <div className="rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-800 px-3 py-3">
    <p className="text-xs text-gray-500 dark:text-gray-400">{label}</p>
    <p className={`mt-1 text-xl font-semibold tabular-nums ${tone === 'good' ? 'text-emerald-700 dark:text-emerald-400' : tone === 'bad' ? 'text-red-700 dark:text-red-400' : 'text-gray-900 dark:text-gray-100'}`}>{value}</p>
    {hint && <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">{hint}</p>}
  </div>
);

export const Button: React.FC<React.ButtonHTMLAttributes<HTMLButtonElement> & { kind?: 'primary' | 'plain' | 'danger' }> = ({ kind = 'plain', className = '', ...props }) => (
  <button
    {...props}
    className={`inline-flex items-center gap-1 rounded-lg px-3 py-1.5 text-sm font-medium disabled:opacity-50 ${
      kind === 'primary' ? 'bg-sky-700 text-white hover:bg-sky-800'
        : kind === 'danger' ? 'bg-red-50 text-red-700 border border-red-200 hover:bg-red-100'
        : 'bg-white text-gray-700 border border-gray-300 hover:bg-gray-50 dark:bg-gray-800 dark:text-gray-200 dark:border-gray-600'
    } ${className}`}
  />
);

export const Field: React.FC<{ label: string; children: React.ReactNode; hint?: string }> = ({ label, children, hint }) => (
  <label className="block text-sm">
    <span className="text-gray-700 dark:text-gray-300">{label}</span>
    <div className="mt-1">{children}</div>
    {hint && <span className="text-xs text-gray-500">{hint}</span>}
  </label>
);

export const inputClass = 'w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100 text-sm';

export const Pill: React.FC<{ tone?: 'good' | 'bad' | 'warn' | 'plain'; children: React.ReactNode }> = ({ tone = 'plain', children }) => (
  <span className={`inline-block rounded-full px-2 py-0.5 text-xs font-medium ${
    tone === 'good' ? 'bg-emerald-50 text-emerald-700' : tone === 'bad' ? 'bg-red-50 text-red-700' : tone === 'warn' ? 'bg-amber-50 text-amber-800' : 'bg-gray-100 text-gray-700'
  }`}>{children}</span>
);

export const Loading: React.FC = () => (
  <div className="py-16 flex justify-center"><div className="animate-spin rounded-full h-8 w-8 border-b-2 border-sky-700" /></div>
);

export const Empty: React.FC<{ children: React.ReactNode }> = ({ children }) => (
  <p className="py-6 text-center text-sm text-gray-500">{children}</p>
);

export const Table: React.FC<{ head: React.ReactNode[]; children: React.ReactNode; right?: number[] }> = ({ head, children, right = [] }) => (
  <div className="overflow-x-auto">
    <table className="min-w-full text-sm">
      <thead>
        <tr className="text-left text-xs text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-700">
          {head.map((h, i) => <th key={i} className={`py-2 pr-3 font-medium ${right.includes(i) ? 'text-right' : ''}`}>{h}</th>)}
        </tr>
      </thead>
      <tbody className="divide-y divide-gray-100 dark:divide-gray-700 text-gray-800 dark:text-gray-200">{children}</tbody>
    </table>
  </div>
);

export const Td: React.FC<React.TdHTMLAttributes<HTMLTableCellElement> & { num?: boolean }> = ({ num, className = '', ...props }) => (
  <td {...props} className={`py-2 pr-3 align-top ${num ? 'text-right tabular-nums whitespace-nowrap' : ''} ${className}`} />
);
