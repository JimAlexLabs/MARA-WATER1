import React, { useCallback, useEffect, useState } from 'react';
import { Download, Loader2, RefreshCw } from 'lucide-react';
import { toast } from 'react-hot-toast';
import { api } from '../services/api';

const OPS_START = '2026-10-01';

const todayNairobi = () => {
  try {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Nairobi' }).format(new Date());
  } catch {
    return new Date().toISOString().slice(0, 10);
  }
};

type Summary = {
  date_from: string;
  date_to: string;
  as_of?: string;
  statement_as_of?: string;
  total_rows: number;
  counts: Record<string, number>;
  daily?: { date: string; lines: number; money_in: number; money_out: number }[];
};

type Props = {
  /** Compact = single button row for heroes; full = date pickers + source counts */
  variant?: 'full' | 'compact';
  className?: string;
};

type DlKind = 'xlsx' | 'paybill' | 'expenses' | 'full' | null;

const TransactionLogsDownload: React.FC<Props> = ({ variant = 'full', className = '' }) => {
  const [dateFrom, setDateFrom] = useState(OPS_START);
  const [dateTo, setDateTo] = useState(todayNairobi());
  const [summary, setSummary] = useState<Summary | null>(null);
  const [loading, setLoading] = useState(false);
  const [downloading, setDownloading] = useState<DlKind>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.get('/operations/transaction-logs', {
        params: { date_from: dateFrom, date_to: dateTo },
      });
      setSummary(res.data?.data || null);
    } catch (err: any) {
      toast.error(err?.response?.data?.message || 'Could not load transaction log summary');
    } finally {
      setLoading(false);
    }
  }, [dateFrom, dateTo]);

  useEffect(() => {
    if (variant === 'full') load();
  }, [variant, load]);

  const downloadBlob = async (path: string, filename: string, kind: DlKind) => {
    setDownloading(kind);
    try {
      const res = await api.get(path, {
        params: { date_from: dateFrom, date_to: dateTo },
        responseType: 'blob',
      });
      const url = window.URL.createObjectURL(new Blob([res.data]));
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      a.click();
      window.URL.revokeObjectURL(url);
      toast.success(`${filename} downloaded`);
    } catch {
      toast.error('Could not download that file');
    } finally {
      setDownloading(null);
    }
  };

  const downloadXlsx = () =>
    downloadBlob(
      '/operations/transaction-logs/export',
      `mara-transaction-log-${dateFrom}-to-${dateTo}.xlsx`,
      'xlsx'
    );
  const downloadPaybillPdf = () =>
    downloadBlob(
      '/operations/transaction-logs/paybill.pdf',
      `mara-paybill-${dateFrom}-to-${dateTo}.pdf`,
      'paybill'
    );
  const downloadExpensesPdf = () =>
    downloadBlob(
      '/operations/transaction-logs/expenses.pdf',
      `mara-expenses-${dateFrom}-to-${dateTo}.pdf`,
      'expenses'
    );
  const downloadFullPdf = () =>
    downloadBlob(
      '/operations/transaction-logs/full.pdf',
      `mara-money-trail-${dateFrom}-to-${dateTo}.pdf`,
      'full'
    );

  if (variant === 'compact') {
    return (
      <div className={`inline-flex flex-wrap gap-2 ${className}`}>
        <button
          type="button"
          onClick={downloadPaybillPdf}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-2 rounded-xl text-sm font-semibold bg-white/15 text-white border border-white/30 hover:bg-white/25 disabled:opacity-50"
        >
          {downloading === 'paybill' ? <Loader2 className="w-4 h-4 mr-1.5 animate-spin" /> : <Download className="w-4 h-4 mr-1.5" />}
          Paybill PDF
        </button>
        <button
          type="button"
          onClick={downloadExpensesPdf}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-2 rounded-xl text-sm font-semibold bg-white/15 text-white border border-white/30 hover:bg-white/25 disabled:opacity-50"
        >
          {downloading === 'expenses' ? <Loader2 className="w-4 h-4 mr-1.5 animate-spin" /> : <Download className="w-4 h-4 mr-1.5" />}
          Expenses PDF
        </button>
        <button
          type="button"
          onClick={downloadFullPdf}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-2 rounded-xl text-sm font-semibold bg-white/15 text-white border border-white/30 hover:bg-white/25 disabled:opacity-50"
        >
          {downloading === 'full' ? <Loader2 className="w-4 h-4 mr-1.5 animate-spin" /> : <Download className="w-4 h-4 mr-1.5" />}
          Full trail PDF
        </button>
      </div>
    );
  }

  const counts = summary?.counts || {};

  return (
    <section className={`mara-panel p-5 space-y-3 ${className}`}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h3 className="text-sm font-semibold text-gray-900 dark:text-gray-100">Money trail downloads</h3>
          <p className="text-xs text-gray-500 mt-1 max-w-2xl">
            Separate PDFs for Paybill (all paid-in &amp; withdrawals), expenses (petty, fuel, purchases, transport),
            and the full trail. Excel has every source on dated sheets. Period defaults to ops start ({OPS_START}) → today.
          </p>
        </div>
        <button
          type="button"
          onClick={load}
          disabled={loading}
          className="inline-flex items-center px-3 py-1.5 rounded-lg text-sm bg-slate-900 text-white dark:bg-white dark:text-slate-900 disabled:opacity-50"
        >
          {loading ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" /> : <RefreshCw className="w-3.5 h-3.5 mr-1.5" />}
          Refresh
        </button>
      </div>

      <div className="flex flex-wrap gap-3 items-end text-sm">
        <label className="text-xs text-gray-500">
          From
          <input
            type="date"
            value={dateFrom}
            min={OPS_START}
            max={dateTo}
            onChange={(e) => setDateFrom(e.target.value)}
            className="mt-1 block border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded-md px-2 py-1.5"
          />
        </label>
        <label className="text-xs text-gray-500">
          To
          <input
            type="date"
            value={dateTo}
            min={dateFrom}
            max={todayNairobi()}
            onChange={(e) => setDateTo(e.target.value)}
            className="mt-1 block border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded-md px-2 py-1.5"
          />
        </label>
        <button
          type="button"
          onClick={() => {
            setDateFrom(OPS_START);
            setDateTo(todayNairobi());
          }}
          className="px-3 py-1.5 rounded-md text-xs border border-gray-300 dark:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-800"
        >
          Ops start → today
        </button>
      </div>

      <div className="flex flex-wrap gap-2">
        <button
          type="button"
          onClick={downloadPaybillPdf}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-1.5 rounded-lg text-sm bg-blue-800 text-white disabled:opacity-50"
        >
          {downloading === 'paybill' ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" /> : <Download className="w-3.5 h-3.5 mr-1.5" />}
          1. Paybill PDF
        </button>
        <button
          type="button"
          onClick={downloadExpensesPdf}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-1.5 rounded-lg text-sm bg-amber-700 text-white disabled:opacity-50"
        >
          {downloading === 'expenses' ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" /> : <Download className="w-3.5 h-3.5 mr-1.5" />}
          2. Expenses PDF
        </button>
        <button
          type="button"
          onClick={downloadFullPdf}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-1.5 rounded-lg text-sm bg-emerald-800 text-white disabled:opacity-50"
        >
          {downloading === 'full' ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" /> : <Download className="w-3.5 h-3.5 mr-1.5" />}
          3. Full trail PDF
        </button>
        <button
          type="button"
          onClick={downloadXlsx}
          disabled={!!downloading}
          className="inline-flex items-center px-3 py-1.5 rounded-lg text-sm bg-green-700 text-white disabled:opacity-50"
        >
          {downloading === 'xlsx' ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" /> : <Download className="w-3.5 h-3.5 mr-1.5" />}
          Excel (all sheets)
        </button>
      </div>

      {summary && (
        <div className="space-y-2">
          <p className="text-sm text-gray-700 dark:text-gray-200">
            <strong>{summary.total_rows.toLocaleString()}</strong> lines
            {' · '}
            {summary.date_from} → {summary.date_to}
            {summary.statement_as_of ? ` · Paybill as of ${summary.statement_as_of}` : ''}
          </p>
          <div className="flex flex-wrap gap-1.5">
            {Object.entries(counts)
              .sort(([a], [b]) => a.localeCompare(b))
              .map(([source, n]) => (
                <span
                  key={source}
                  className="inline-flex items-center px-2 py-0.5 rounded-full text-xs bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-200"
                >
                  {source}: {n}
                </span>
              ))}
          </div>
        </div>
      )}
    </section>
  );
};

export default TransactionLogsDownload;
