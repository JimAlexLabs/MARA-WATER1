import React, { useState, useEffect } from 'react';
import DateField from '../components/DateField';
import { formatDate } from '../utils/dates';
import { useSearchParams, Link } from 'react-router-dom';
import {
  Plus,
  Search,
  Filter,
  Download,
  DollarSign,
  TrendingUp,
  AlertTriangle,
  CheckCircle,
  Clock,
  Eye,
  Edit,
  Trash2,
  X,
  BookOpen
} from 'lucide-react';
import { toast } from 'react-hot-toast';
import { api } from '../services/api';
import { PageShell, PageHero, HeroButton, TabPills } from '../components/PageShell';
import TransactionLogsDownload from '../components/TransactionLogsDownload';
import { usePermissions } from '../contexts/AuthContext';
import {
  DEFAULT_MANAGER_LOCKS,
  isLocked,
  locksFromSettingsPayload,
  type ManagerLockKey,
} from '../utils/managerLocks';

interface Invoice {
  id: string;
  invoice_no: string;
  customer: {
    name: string;
    code: string;
  };
  invoice_date: string;
  due_date: string;
  subtotal: number | string;
  tax_amount: number | string;
  total_amount: number | string;
  payment_status: 'pending' | 'paid' | 'overdue';
  payment_method: string;
  created_by: {
    first_name: string;
    last_name: string;
  };
}

interface Account {
  id: string;
  code: string;
  description: string;
  category: string;
  is_active?: boolean;
}

interface PettyCashEntryRow {
  id: string;
  entry_date: string;
  mpesa_reference?: string | null;
  account: Account;
  description: string;
  requestor?: { first_name: string; last_name: string } | null;
  requestor_name?: string | null;
  amount_in: string;
  amount_out: string;
  running_balance: number;
}

interface CustomerRow {
  id: string;
  code: string;
  name: string;
  debtor_balance?: number;
}

interface DebtorLedgerRow {
  id: string;
  entry_date: string;
  details: string;
  reference_no?: string | null;
  voucher_no?: string | null;
  debt_id?: string | null;
  debit: string;
  credit: string;
  running_balance: number;
}

interface OpenDebt {
  id: string;
  principal: string;
  balance: string;
  days_overdue: number;
  invoice?: { invoice_no: string; due_date: string } | null;
}

interface PerBottleCostRow {
  sku_id: string;
  sku: { id: string; code: string; name: string; brand: string | null };
  material_cost: number;
  has_bom: boolean;
  bom_lines: { material: string; qty_per_unit: number; unit_cost: number; line_cost: number }[];
}

interface ProfitLoss {
  period: { from: string; to: string };
  revenue: number;
  cogs: number;
  gross_margin: number;
  gross_margin_pct: number | null;
  monthly_payroll: number;
  overhead_expenses: number;
  net_margin: number;
}

// Round 3 Phase 9: shared blob-download helper -- exact-format .xlsx
// exports, same pattern used everywhere else this round (auth header
// can't ride a plain <a href>, so fetch as a blob instead).
const downloadBlob = (path: string, params: Record<string, string>, filename: string, onError: () => void) => {
  api.get(path, { params, responseType: 'blob' }).then((res) => {
    const url = window.URL.createObjectURL(new Blob([res.data]));
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    window.URL.revokeObjectURL(url);
  }).catch(onError);
};

const FinancePage: React.FC = () => {
  const [invoices, setInvoices] = useState<Invoice[]>([]);
  const [loading, setLoading] = useState(true);
  const [searchTerm, setSearchTerm] = useState('');
  const [searchParams] = useSearchParams();
  const { isDirector, accessTier } = usePermissions();
  const director = isDirector() || accessTier() === 'director';
  const canEditFinance = director; // managers: view-only on visible tabs
  const [managerLocks, setManagerLocks] = useState(DEFAULT_MANAGER_LOCKS);

  useEffect(() => {
    const q = searchParams.get('q');
    if (q) setSearchTerm(q);
  }, [searchParams]);

  useEffect(() => {
    const endpoint = director ? '/settings' : '/settings/ui-locks';
    api.get(endpoint)
      .then((res) => {
        const locks = locksFromSettingsPayload(res.data?.data);
        setManagerLocks(locks);
      })
      .catch(() => {});
  }, [director]);

  const [filterStatus, setFilterStatus] = useState('all');
  const [showInvoiceForm, setShowInvoiceForm] = useState(false);
  const [invoiceForm, setInvoiceForm] = useState({
    customer_id: '',
    invoice_date: '',
    due_date: '',
    subtotal: '',
    tax_amount: '',
    notes: ''
  });
  type FinanceTab = 'invoices' | 'pettycash' | 'tokens' | 'debtors' | 'payables' | 'costing';
  const FINANCE_TAB_LOCK: Record<FinanceTab, ManagerLockKey> = {
    invoices: 'finance_invoices',
    pettycash: 'finance_pettycash',
    tokens: 'finance_pettycash',
    debtors: 'finance_debtors',
    payables: 'finance_payables',
    costing: 'finance_costing',
  };
  const allFinanceTabs: { key: FinanceTab; label: string }[] = [
    { key: 'invoices', label: 'Invoices' },
    { key: 'pettycash', label: 'Petty cash' },
    { key: 'tokens', label: 'Tokens' },
    { key: 'debtors', label: 'Receivables' },
    { key: 'payables', label: 'Payables' },
    { key: 'costing', label: 'Costing & P&L' },
  ];
  const adminOnlyFinance = new Set<FinanceTab>(['pettycash', 'tokens', 'payables']);
  const visibleFinanceTabs = allFinanceTabs.filter((t) => {
    if (adminOnlyFinance.has(t.key) && !director) return false;
    if (!director && isLocked(managerLocks, FINANCE_TAB_LOCK[t.key])) return false;
    return true;
  });
  const [activeTab, setActiveTab] = useState<FinanceTab>('invoices');

  useEffect(() => {
    const visible = allFinanceTabs.filter((t) => {
      if (adminOnlyFinance.has(t.key) && !director) return false;
      if (!director && isLocked(managerLocks, FINANCE_TAB_LOCK[t.key])) return false;
      return true;
    });
    if (visible.length === 0) return;
    if (!visible.some((t) => t.key === activeTab)) {
      setActiveTab(visible[0].key);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [managerLocks, director, activeTab]);
  const [payablesSummary, setPayablesSummary] = useState<{
    totals: { billed: number; paid: number; balance: number };
    by_supplier: Array<{ supplier_name: string; supplier_code?: string; billed: number; paid: number; balance: number }>;
    entries: Array<{
      id: string; supplier_name: string; entry_date: string; details: string;
      reference_no?: string; category?: string; status?: string; debit: string | number; credit: string | number;
    }>;
  } | null>(null);
  const [showPayableForm, setShowPayableForm] = useState(false);
  const [payableForm, setPayableForm] = useState({
    supplier_name: '', entry_date: new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Nairobi' }),
    details: '', reference_no: '', category: 'materials', direction: 'credit' as 'credit' | 'debit', amount: '',
  });
  const [customers, setCustomers] = useState<CustomerRow[]>([]);
  const [accounts, setAccounts] = useState<Account[]>([]);

  // Round 2 Phase 12: Chart of Accounts management -- only a starter set
  // was seeded (the real ~200-code list wasn't available), and full
  // account management existed on the backend but was never actually
  // reachable from the UI. This is what makes "enter the real list
  // later" actually possible.
  const [showAccountsManager, setShowAccountsManager] = useState(false);
  const [showAccountForm, setShowAccountForm] = useState(false);
  const [editingAccountId, setEditingAccountId] = useState<string | null>(null);
  const [accountForm, setAccountForm] = useState({ code: '', description: '', category: 'expense' });
  const [savingAccount, setSavingAccount] = useState(false);

  // Petty Cash state
  const [pettyCashEntries, setPettyCashEntries] = useState<PettyCashEntryRow[]>([]);
  const [pettyCashOpening, setPettyCashOpening] = useState(0);
  const [pettyCashClosing, setPettyCashClosing] = useState(0);
  const [tokenEntries, setTokenEntries] = useState<PettyCashEntryRow[]>([]);
  const [tokenTotal, setTokenTotal] = useState(0);
  const [tokenForm, setTokenForm] = useState({
    entry_date: new Date().toISOString().slice(0, 10),
    description: '',
    amount: '',
  });
  const [showPettyCashForm, setShowPettyCashForm] = useState(false);
  const [pettyCashForm, setPettyCashForm] = useState({
    entry_date: new Date().toISOString().slice(0, 10), mpesa_reference: '', account_id: '',
    description: '', requestor_name: '', direction: 'out' as 'in' | 'out', amount: '',
  });

  // Debtors state
  const [debtorCustomerId, setDebtorCustomerId] = useState('');
  const [debtorLedger, setDebtorLedger] = useState<DebtorLedgerRow[]>([]);
  const [debtorBalance, setDebtorBalance] = useState(0);
  const [openDebts, setOpenDebts] = useState<OpenDebt[]>([]);
  const [showPaymentForm, setShowPaymentForm] = useState(false);
  const [paymentForm, setPaymentForm] = useState({ debt_id: '', entry_date: new Date().toISOString().slice(0, 10), amount: '', reference_no: '', voucher_no: '' });
  const [showManualLedgerForm, setShowManualLedgerForm] = useState(false);
  const [manualLedgerForm, setManualLedgerForm] = useState({ entry_date: new Date().toISOString().slice(0, 10), details: '', reference_no: '', voucher_no: '', direction: 'debit' as 'debit' | 'credit', amount: '' });

  // Costing state
  const [perBottleCosts, setPerBottleCosts] = useState<PerBottleCostRow[]>([]);
  const [profitLoss, setProfitLoss] = useState<ProfitLoss | null>(null);
  const [plDateFrom, setPlDateFrom] = useState(new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10));
  const [plDateTo, setPlDateTo] = useState(new Date().toISOString().slice(0, 10));
  const [ledgerSummary, setLedgerSummary] = useState<any>(null);

  useEffect(() => {
    fetchData();
    api.get('/sales/customers?limit=500').then(res => setCustomers(res.data.data)).catch(() => {});
    api.get('/finance/accounts').then(res => setAccounts(res.data.data)).catch(() => {});
  }, []);

  useEffect(() => {
    if (activeTab === 'pettycash') fetchPettyCash();
    if (activeTab === 'tokens') fetchTokens();
    if (activeTab === 'payables') fetchPayables();
    if (activeTab === 'costing') fetchCosting();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [activeTab]);

  const fetchPayables = async () => {
    try {
      const res = await api.get('/finance/payables');
      setPayablesSummary(res.data.data);
    } catch {
      toast.error('Failed to load payables');
    }
  };

  const handlePayableSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const amount = Number(payableForm.amount);
    if (!amount || amount <= 0) {
      toast.error('Enter an amount');
      return;
    }
    try {
      await api.post('/finance/payables', {
        supplier_name: payableForm.supplier_name,
        entry_date: payableForm.entry_date,
        details: payableForm.details,
        reference_no: payableForm.reference_no || undefined,
        category: payableForm.category,
        credit: payableForm.direction === 'credit' ? amount : 0,
        debit: payableForm.direction === 'debit' ? amount : 0,
        status: payableForm.direction === 'debit' ? 'paid' : 'open',
      });
      toast.success(payableForm.direction === 'credit' ? 'Payable bill recorded' : 'Supplier payment recorded');
      setShowPayableForm(false);
      setPayableForm({
        supplier_name: '', entry_date: new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Nairobi' }),
        details: '', reference_no: '', category: 'materials', direction: 'credit', amount: '',
      });
      fetchPayables();
      fetchData();
    } catch {
      toast.error('Failed to save payable');
    }
  };

  useEffect(() => {
    if (!debtorCustomerId) return;
    fetchDebtorLedger(debtorCustomerId);
    // Round 3 Phase 3: a debt sale logged from a driver's trip should
    // show up here without a manual refresh -- same polling approach
    // Analytics/Sales already use for this, not a second mechanism.
    const interval = setInterval(() => fetchDebtorLedger(debtorCustomerId), 20000);
    return () => clearInterval(interval);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debtorCustomerId]);

  const fetchData = async () => {
    try {
      setLoading(true);
      const from = new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10);
      const to = new Date().toISOString().slice(0, 10);
      const [invRes, ledgerRes] = await Promise.all([
        api.get('/finance/invoices'),
        api.get(`/finance/ledger-summary?date_from=${from}&date_to=${to}`).catch(() => null),
      ]);
      setInvoices(invRes.data.data);
      if (ledgerRes) setLedgerSummary(ledgerRes.data.data);
    } catch (error) {
      toast.error('Failed to fetch finance data');
    } finally {
      setLoading(false);
    }
  };

  const fetchPettyCash = async () => {
    try {
      const res = await api.get('/finance/petty-cash');
      setPettyCashEntries(res.data.data.entries);
      setPettyCashOpening(res.data.data.opening_balance);
      setPettyCashClosing(res.data.data.closing_balance);
    } catch (error) {
      toast.error('Failed to fetch petty cash');
    }
  };

  const fetchTokens = async () => {
    try {
      const tokens = await api.get('/finance/petty-cash', { params: { section: 'tokens' } });
      const rows = tokens.data.data.entries || [];
      setTokenEntries(rows);
      setTokenTotal(rows.reduce(
        (sum: number, row: PettyCashEntryRow) => sum + Number(row.amount_out || 0) - Number(row.amount_in || 0),
        0,
      ));
    } catch (error) {
      toast.error('Failed to fetch tokens');
    }
  };

  const tokenAccount = accounts.find((a) => a.code === '5460');
  const pettyAccounts = accounts.filter((a) => a.code !== '5200' && a.code !== '5460' && !/fuel/i.test(a.description || ''));

  const saveToken = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!tokenAccount) {
      toast.error('Tokens account is not ready yet. Refresh after the update finishes.');
      return;
    }
    try {
      await api.post('/finance/petty-cash', {
        entry_date: tokenForm.entry_date,
        account_id: tokenAccount.id,
        description: tokenForm.description || 'Daily tokens',
        amount_in: 0,
        amount_out: tokenForm.amount,
      });
      toast.success('Token recorded');
      setTokenForm({ entry_date: new Date().toISOString().slice(0, 10), description: '', amount: '' });
      fetchTokens();
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to record token');
    }
  };

  const handlePettyCashSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await api.post('/finance/petty-cash', {
        entry_date: pettyCashForm.entry_date,
        mpesa_reference: pettyCashForm.mpesa_reference || null,
        account_id: pettyCashForm.account_id,
        description: pettyCashForm.description,
        requestor_name: pettyCashForm.requestor_name || null,
        amount_in: pettyCashForm.direction === 'in' ? pettyCashForm.amount : 0,
        amount_out: pettyCashForm.direction === 'out' ? pettyCashForm.amount : 0,
      });
      toast.success('Entry recorded');
      setShowPettyCashForm(false);
      setPettyCashForm({ entry_date: new Date().toISOString().slice(0, 10), mpesa_reference: '', account_id: '', description: '', requestor_name: '', direction: 'out', amount: '' });
      fetchPettyCash();
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to record entry');
    }
  };

  const handleDeletePettyCash = async (id: string) => {
    if (!window.confirm('Remove this petty cash entry?')) return;
    try {
      await api.delete(`/finance/petty-cash/${id}`);
      fetchPettyCash();
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to remove entry');
    }
  };

  const fetchAccounts = () => {
    api.get('/finance/accounts', { params: { include_inactive: true } }).then(res => setAccounts(res.data.data)).catch(() => {});
  };

  const openNewAccount = () => {
    setEditingAccountId(null);
    setAccountForm({ code: '', description: '', category: 'expense' });
    setShowAccountForm(true);
  };

  const openEditAccount = (a: Account) => {
    setEditingAccountId(a.id);
    setAccountForm({ code: a.code, description: a.description, category: a.category });
    setShowAccountForm(true);
  };

  const handleAccountSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setSavingAccount(true);
    try {
      if (editingAccountId) {
        await api.put(`/finance/accounts/${editingAccountId}`, accountForm);
        toast.success('Account updated');
      } else {
        await api.post('/finance/accounts', accountForm);
        toast.success('Account added');
      }
      setShowAccountForm(false);
      fetchAccounts();
    } catch (error: any) {
      const errors = error.response?.data?.errors;
      const firstError = errors ? Object.values(errors)[0] : null;
      toast.error((Array.isArray(firstError) ? firstError[0] : firstError) || error.response?.data?.message || 'Failed to save account');
    } finally {
      setSavingAccount(false);
    }
  };

  const toggleAccountActive = async (a: Account) => {
    try {
      await api.put(`/finance/accounts/${a.id}`, { is_active: !a.is_active });
      fetchAccounts();
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to update account');
    }
  };

  const fetchDebtorLedger = async (customerId: string) => {
    try {
      const [ledgerRes, debtsRes] = await Promise.all([
        api.get(`/finance/debtors/${customerId}/ledger`),
        api.get(`/finance/debtors/${customerId}/open-debts`),
      ]);
      setDebtorLedger(ledgerRes.data.data.entries);
      setDebtorBalance(ledgerRes.data.data.balance);
      setOpenDebts(debtsRes.data.data);
    } catch (error) {
      toast.error('Failed to fetch debtor ledger');
    }
  };

  const handleRecordPayment = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!paymentForm.debt_id) { toast.error('Select which invoice this payment is for'); return; }
    try {
      await api.post(`/finance/debtors/debts/${paymentForm.debt_id}/pay`, {
        entry_date: paymentForm.entry_date, amount: paymentForm.amount,
        reference_no: paymentForm.reference_no || null, voucher_no: paymentForm.voucher_no || null,
      });
      toast.success('Payment recorded');
      setShowPaymentForm(false);
      setPaymentForm({ debt_id: '', entry_date: new Date().toISOString().slice(0, 10), amount: '', reference_no: '', voucher_no: '' });
      fetchDebtorLedger(debtorCustomerId);
      api.get('/sales/customers?limit=500').then(res => setCustomers(res.data.data)).catch(() => {});
    } catch (error: any) {
      const errors = error.response?.data?.errors;
      const firstError = errors ? Object.values(errors)[0] : null;
      toast.error((Array.isArray(firstError) ? firstError[0] : firstError) || error.response?.data?.message || 'Failed to record payment');
    }
  };

  const handleManualLedgerSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await api.post('/finance/debtors/ledger', {
        customer_id: debtorCustomerId, entry_date: manualLedgerForm.entry_date, details: manualLedgerForm.details,
        reference_no: manualLedgerForm.reference_no || null, voucher_no: manualLedgerForm.voucher_no || null,
        debit: manualLedgerForm.direction === 'debit' ? manualLedgerForm.amount : 0,
        credit: manualLedgerForm.direction === 'credit' ? manualLedgerForm.amount : 0,
      });
      toast.success('Ledger entry recorded');
      setShowManualLedgerForm(false);
      setManualLedgerForm({ entry_date: new Date().toISOString().slice(0, 10), details: '', reference_no: '', voucher_no: '', direction: 'debit', amount: '' });
      fetchDebtorLedger(debtorCustomerId);
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to record entry');
    }
  };

  const fetchCosting = async () => {
    try {
      const [costRes, plRes] = await Promise.all([
        api.get('/finance/costing/per-bottle'),
        api.get(`/finance/costing/profit-loss?date_from=${plDateFrom}&date_to=${plDateTo}`),
      ]);
      setPerBottleCosts(costRes.data.data);
      setProfitLoss(plRes.data.data);
    } catch (error) {
      toast.error('Failed to fetch costing data');
    }
  };

  const handleInvoiceSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    try {
      await api.post('/finance/invoices', invoiceForm);
      toast.success('Invoice created successfully');
      setShowInvoiceForm(false);
      setInvoiceForm({
        customer_id: '',
        invoice_date: '',
        due_date: '',
        subtotal: '',
        tax_amount: '',
        notes: ''
      });
      fetchData();
    } catch (error) {
      toast.error('Failed to create invoice');
    }
  };

  const filteredInvoices = invoices.filter(invoice => {
    const matchesSearch = (invoice.customer?.name ?? '').toLowerCase().includes(searchTerm.toLowerCase()) ||
                         invoice.invoice_no.toLowerCase().includes(searchTerm.toLowerCase());
    const matchesStatus = filterStatus === 'all' || invoice.payment_status === filterStatus;
    return matchesSearch && matchesStatus;
  });

  const getStatusColor = (status: string) => {
    switch (status) {
      case 'pending': return 'text-yellow-600 bg-yellow-100';
      case 'paid': return 'text-green-600 bg-green-100';
      case 'overdue': return 'text-red-600 bg-red-100';
      default: return 'text-gray-600 dark:text-gray-400 bg-gray-100 dark:bg-gray-700';
    }
  };

  const getStatusIcon = (status: string) => {
    switch (status) {
      case 'pending': return <Clock className="w-4 h-4" />;
      case 'paid': return <CheckCircle className="w-4 h-4" />;
      case 'overdue': return <AlertTriangle className="w-4 h-4" />;
      default: return <Clock className="w-4 h-4" />;
    }
  };

  if (loading) {
    return (
      <div className="flex items-center justify-center h-64">
        <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-blue-600"></div>
      </div>
    );
  }

  return (
    <PageShell>
      <PageHero
        eyebrow="Money in · money out"
        title="Finance"
        description="Invoices, petty cash, receivables, payables, and costing — same figures for manager and director."
        tone="forest"
        actions={canEditFinance ? (
          <>
            {activeTab === 'invoices' && (
              <HeroButton variant="solid" onClick={() => setShowInvoiceForm(true)}>
                <Plus className="w-4 h-4 mr-2" /> New invoice
              </HeroButton>
            )}
            {activeTab === 'payables' && (
              <HeroButton variant="solid" onClick={() => setShowPayableForm(true)}>
                <Plus className="w-4 h-4 mr-2" /> Record bill / payment
              </HeroButton>
            )}
            {activeTab === 'pettycash' && (
              <>
                <HeroButton onClick={() => { fetchAccounts(); setShowAccountsManager(true); }}>
                  <BookOpen className="w-4 h-4 mr-2" /> Accounts
                </HeroButton>
                <HeroButton variant="solid" onClick={() => setShowPettyCashForm(true)}>
                  <Plus className="w-4 h-4 mr-2" /> New entry
                </HeroButton>
              </>
            )}
          </>
        ) : undefined}
        stats={ledgerSummary ? [
          { label: 'Revenue', value: `KES ${Number(ledgerSummary.revenue || 0).toLocaleString()}` },
          { label: 'Invoiced / paid', value: `${Number(ledgerSummary.invoices?.invoiced_total || 0).toLocaleString()} / ${Number(ledgerSummary.invoices?.paid_total || 0).toLocaleString()}` },
          { label: 'Petty net', value: `KES ${Number(ledgerSummary.petty_cash?.net || 0).toLocaleString()}` },
          { label: 'Tokens', value: `KES ${Number(ledgerSummary.tokens?.out || 0).toLocaleString()}` },
          { label: 'Receivables', value: `KES ${Number(ledgerSummary.debtors?.open_balance || 0).toLocaleString()}` },
          { label: 'Payables', value: `KES ${Number(ledgerSummary.payables?.open_balance || 0).toLocaleString()}` },
        ] : undefined}
      />

      <TransactionLogsDownload />

      {visibleFinanceTabs.length > 0 ? (
        <TabPills
          active={activeTab}
          onChange={(key) => setActiveTab(key as FinanceTab)}
          tabs={visibleFinanceTabs}
        />
      ) : (
        <div className="mara-panel p-4 text-sm text-gray-600 dark:text-gray-400">
          Contact Admin for any feature that is locked.
        </div>
      )}

      {/* Stats Cards */}
      {activeTab === 'invoices' && (
      <div className="grid grid-cols-1 md:grid-cols-4 gap-6">
        <div className="mara-stat">
          <div className="flex items-center">
            <DollarSign className="w-8 h-8 text-blue-600" />
            <div className="ml-4">
              <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Total Revenue</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">
                KES {invoices.reduce((sum, inv) => sum + Number(inv.total_amount), 0).toLocaleString()}
              </p>
            </div>
          </div>
        </div>
        <div className="mara-stat">
          <div className="flex items-center">
            <CheckCircle className="w-8 h-8 text-green-600" />
            <div className="ml-4">
              <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Paid Invoices</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">
                {invoices.filter(inv => inv.payment_status === 'paid').length}
              </p>
            </div>
          </div>
        </div>
        <div className="mara-stat">
          <div className="flex items-center">
            <AlertTriangle className="w-8 h-8 text-red-600" />
            <div className="ml-4">
              <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Overdue</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">
                {invoices.filter(inv => inv.payment_status === 'overdue').length}
              </p>
            </div>
          </div>
        </div>
        <div className="mara-stat">
          <div className="flex items-center">
            <TrendingUp className="w-8 h-8 text-purple-600" />
            <div className="ml-4">
              <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Pending</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">
                {invoices.filter(inv => inv.payment_status === 'pending').length}
              </p>
            </div>
          </div>
        </div>
      </div>
      )}

      {/* Invoices Table */}
      {activeTab === 'invoices' && (
      <div className="mara-panel">
        <div className="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
          <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">Invoices</h3>
        </div>
        <div className="p-6">
          {/* Search and Filters */}
          <div className="flex flex-col md:flex-row gap-4 mb-6">
            <div className="flex-1">
              <div className="relative">
                <Search className="absolute left-3 top-1/2 transform -translate-y-1/2 text-gray-400 dark:text-gray-500 w-4 h-4" />
                <input
                  type="text"
                  placeholder="Search invoices..."
                  value={searchTerm}
                  onChange={(e) => setSearchTerm(e.target.value)}
                  className="w-full pl-10 pr-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
                />
              </div>
            </div>
            <div className="flex gap-2">
              <select
                value={filterStatus}
                onChange={(e) => setFilterStatus(e.target.value)}
                className="px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent"
              >
                <option value="all">All Status</option>
                <option value="pending">Pending</option>
                <option value="paid">Paid</option>
                <option value="overdue">Overdue</option>
              </select>
              <button className="flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700">
                <Filter className="w-4 h-4 mr-2" />
                More Filters
              </button>
              <button className="flex items-center px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700">
                <Download className="w-4 h-4 mr-2" />
                Export
              </button>
            </div>
          </div>

          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
              <thead className="bg-gray-50 dark:bg-gray-900">
                <tr>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                    Invoice Details
                  </th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                    Customer
                  </th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                    Amount (KES)
                  </th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                    Dates
                  </th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                    Status
                  </th>
                  <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wider">
                    Actions
                  </th>
                </tr>
              </thead>
              <tbody className="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                {filteredInvoices.map((invoice) => (
                  <tr key={invoice.id} className="hover:bg-gray-50 dark:hover:bg-gray-700">
                    <td className="px-6 py-4 whitespace-nowrap">
                      <div>
                        <div className="text-sm font-medium text-gray-900 dark:text-gray-100">{invoice.invoice_no}</div>
                        <div className="text-sm text-gray-500 dark:text-gray-400">
                          By: {invoice.created_by ? `${invoice.created_by.first_name} ${invoice.created_by.last_name}` : '—'}
                        </div>
                      </div>
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap">
                      <div>
                        <div className="text-sm font-medium text-gray-900 dark:text-gray-100">{invoice.customer?.name ?? '—'}</div>
                        <div className="text-sm text-gray-500 dark:text-gray-400">{invoice.customer?.code ?? ''}</div>
                      </div>
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap">
                      <div className="text-sm text-gray-900 dark:text-gray-100">
                        <div>Subtotal: KES {invoice.subtotal.toLocaleString()}</div>
                        <div>Tax: KES {invoice.tax_amount.toLocaleString()}</div>
                        <div className="font-medium">Total: KES {invoice.total_amount.toLocaleString()}</div>
                      </div>
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap">
                      <div className="text-sm text-gray-900 dark:text-gray-100">
                        <div>Date: {new Date(invoice.invoice_date).toLocaleDateString()}</div>
                        <div>Due: {new Date(invoice.due_date).toLocaleDateString()}</div>
                      </div>
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap">
                      <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium ${getStatusColor(invoice.payment_status)}`}>
                        {getStatusIcon(invoice.payment_status)}
                        <span className="ml-1">{invoice.payment_status}</span>
                      </span>
                    </td>
                    <td className="px-6 py-4 whitespace-nowrap text-sm font-medium">
                      <div className="flex items-center space-x-2">
                        <button className="text-blue-600 hover:text-blue-900">
                          <Eye className="w-4 h-4" />
                        </button>
                        {canEditFinance && (
                          <>
                            <button className="text-green-600 hover:text-green-900">
                              <Edit className="w-4 h-4" />
                            </button>
                            <button className="text-red-600 hover:text-red-900">
                              <Trash2 className="w-4 h-4" />
                            </button>
                          </>
                        )}
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      </div>
      )}

      {/* Invoice Form Modal */}
      {showInvoiceForm && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
          <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-md">
            <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100 mb-4">New Invoice</h3>
            <form onSubmit={handleInvoiceSubmit} className="space-y-4">
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Customer</label>
                <select
                  value={invoiceForm.customer_id}
                  onChange={(e) => setInvoiceForm({...invoiceForm, customer_id: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                >
                  <option value="">Select Customer</option>
                  {customers.map(c => <option key={c.id} value={c.id}>{c.name} ({c.code})</option>)}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Invoice Date</label>
                  <DateField
                    value={invoiceForm.invoice_date}
                    onChange={(e) => setInvoiceForm({...invoiceForm, invoice_date: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Due Date</label>
                  <DateField
                    value={invoiceForm.due_date}
                    onChange={(e) => setInvoiceForm({...invoiceForm, due_date: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Subtotal (KES)</label>
                  <input
                    type="number"
                    step="0.01"
                    value={invoiceForm.subtotal}
                    onChange={(e) => setInvoiceForm({...invoiceForm, subtotal: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Tax Amount (KES)</label>
                  <input
                    type="number"
                    step="0.01"
                    value={invoiceForm.tax_amount}
                    onChange={(e) => setInvoiceForm({...invoiceForm, tax_amount: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                </div>
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Notes</label>
                <textarea
                  value={invoiceForm.notes}
                  onChange={(e) => setInvoiceForm({...invoiceForm, notes: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  rows={3}
                />
              </div>
              <div className="flex justify-end space-x-3">
                <button
                  type="button"
                  onClick={() => setShowInvoiceForm(false)}
                  className="px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700"
                >
                  Cancel
                </button>
                <button
                  type="submit"
                  className="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700"
                >
                  Create Invoice
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Petty Cash Tab */}
      {activeTab === 'tokens' && (
        <div className="space-y-6">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="text-sm text-gray-500 dark:text-gray-400">Daily operational expense. These rows are not part of petty cash.</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">KES {tokenTotal.toLocaleString()}</p>
            </div>
            <button
              onClick={() => {
                const from = '2026-10-01';
                const to = new Date().toISOString().slice(0, 10);
                downloadBlob('/finance/tokens/export', { date_from: from, date_to: to }, `tokens-${from}-to-${to}.xlsx`, () => toast.error('Failed to export tokens'));
              }}
              className="px-4 py-2 text-sm font-medium text-white bg-green-600 rounded-md hover:bg-green-700"
            >
              Export tokens
            </button>
          </div>
          {canEditFinance && (
            <form onSubmit={saveToken} className="mara-panel p-4 grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
              <label className="text-xs text-gray-500">
                Date
                <DateField value={tokenForm.entry_date} onChange={(e) => setTokenForm({ ...tokenForm, entry_date: e.target.value })} className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded-md px-2 py-1.5 text-sm" />
              </label>
              <label className="text-xs text-gray-500 sm:col-span-2">
                What it was for
                <input value={tokenForm.description} onChange={(e) => setTokenForm({ ...tokenForm, description: e.target.value })} placeholder="Daily tokens" className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded-md px-2 py-1.5 text-sm" />
              </label>
              <label className="text-xs text-gray-500">
                Amount (KES)
                <input required type="number" min="1" step="0.01" value={tokenForm.amount} onChange={(e) => setTokenForm({ ...tokenForm, amount: e.target.value })} className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded-md px-2 py-1.5 text-sm" />
              </label>
              <button type="submit" className="sm:col-span-4 justify-self-end px-3 py-1.5 text-sm bg-blue-600 text-white rounded-md hover:bg-blue-700">Record token</button>
            </form>
          )}
          <div className="mara-panel overflow-x-auto">
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
              <thead className="bg-gray-50 dark:bg-gray-900/40">
                <tr>
                  <th className="px-4 py-2 text-left text-xs font-medium text-gray-500">Date</th>
                  <th className="px-4 py-2 text-left text-xs font-medium text-gray-500">What it was for</th>
                  <th className="px-4 py-2 text-right text-xs font-medium text-gray-500">Amount</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-700">
                {tokenEntries.length === 0 && (
                  <tr><td colSpan={3} className="px-4 py-6 text-center text-gray-400">No tokens recorded yet.</td></tr>
                )}
                {tokenEntries.map((entry) => (
                  <tr key={entry.id}>
                    <td className="px-4 py-2">{formatDate(entry.entry_date)}</td>
                    <td className="px-4 py-2">{entry.description}</td>
                    <td className="px-4 py-2 text-right font-medium">KES {Number(entry.amount_out).toLocaleString()}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {activeTab === 'pettycash' && (
        <div className="space-y-6">
          <div className="flex justify-end">
            <button
              onClick={() => {
                const from = new Date(); from.setDate(1);
                const to = new Date();
                downloadBlob('/finance/petty-cash/export',
                  { date_from: from.toISOString().slice(0, 10), date_to: to.toISOString().slice(0, 10) },
                  `petty-cash-${from.toISOString().slice(0, 7)}.xlsx`,
                  () => toast.error('Failed to export petty cash'));
              }}
              className="flex items-center px-3 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-lg text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
              <Download className="w-4 h-4 mr-2" /> Export (this month)
            </button>
          </div>
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div className="mara-stat">
              <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Opening Balance</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">KES {pettyCashOpening.toLocaleString()}</p>
            </div>
            <div className="mara-stat">
              <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Closing Balance</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">KES {pettyCashClosing.toLocaleString()}</p>
            </div>
          </div>

          <div className="mara-panel overflow-x-auto">
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
              <thead className="bg-gray-50 dark:bg-gray-900">
                <tr>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Date</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Description</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Account</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">M-Pesa Ref</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Requestor</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">In</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Out</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Balance</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Actions</th>
                </tr>
              </thead>
              <tbody className="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                {pettyCashEntries.length === 0 && (
                  <tr><td colSpan={9} className="px-4 py-4 text-sm text-gray-400 dark:text-gray-500">No petty cash entries yet</td></tr>
                )}
                {pettyCashEntries.map(entry => (
                  <tr key={entry.id} className="hover:bg-gray-50 dark:hover:bg-gray-700">
                    <td className="px-4 py-3 text-sm text-gray-900 dark:text-gray-100 whitespace-nowrap">{new Date(entry.entry_date).toLocaleDateString()}</td>
                    <td className="px-4 py-3 text-sm text-gray-900 dark:text-gray-100">{entry.description}</td>
                    <td className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400 whitespace-nowrap">{entry.account?.code} · {entry.account?.description}</td>
                    <td className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{entry.mpesa_reference || '—'}</td>
                    <td className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{entry.requestor_name || (entry.requestor ? `${entry.requestor.first_name} ${entry.requestor.last_name}` : '—')}</td>
                    <td className="px-4 py-3 text-sm text-green-600 text-right">{Number(entry.amount_in) > 0 ? Number(entry.amount_in).toLocaleString() : ''}</td>
                    <td className="px-4 py-3 text-sm text-red-600 text-right">{Number(entry.amount_out) > 0 ? Number(entry.amount_out).toLocaleString() : ''}</td>
                    <td className="px-4 py-3 text-sm font-medium text-gray-900 dark:text-gray-100 text-right">{entry.running_balance.toLocaleString()}</td>
                    <td className="px-4 py-3 text-sm">
                      {canEditFinance && (
                        <button onClick={() => handleDeletePettyCash(entry.id)} className="text-red-600 hover:text-red-900">
                          <Trash2 className="w-4 h-4" />
                        </button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {/* Petty Cash Entry Modal */}
      {showPettyCashForm && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
          <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-md">
            <div className="flex justify-between items-center mb-4">
              <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">New Petty Cash Entry</h3>
              <button onClick={() => setShowPettyCashForm(false)} className="text-gray-400 dark:text-gray-500 hover:text-gray-600"><X className="w-5 h-5" /></button>
            </div>
            <form onSubmit={handlePettyCashSubmit} className="space-y-4">
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Date</label>
                  <DateField
                    required
                    value={pettyCashForm.entry_date}
                    min={director ? undefined : new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Nairobi' })}
                    max={new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Nairobi' })}
                    onChange={(e) => setPettyCashForm({...pettyCashForm, entry_date: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500"
                  />
                  {director && (
                    <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">
                      Admin can backdate forgotten entries (up to 365 days).
                    </p>
                  )}
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">M-Pesa Reference</label>
                  <input type="text" value={pettyCashForm.mpesa_reference}
                    onChange={(e) => setPettyCashForm({...pettyCashForm, mpesa_reference: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Account</label>
                <select required value={pettyCashForm.account_id}
                  onChange={(e) => setPettyCashForm({...pettyCashForm, account_id: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500">
                  <option value="">Select account</option>
                  {pettyAccounts.map(a => <option key={a.id} value={a.id}>{a.code} — {a.description}</option>)}
                </select>
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Transaction Description</label>
                <input required type="text" value={pettyCashForm.description}
                  onChange={(e) => setPettyCashForm({...pettyCashForm, description: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Requestor</label>
                <input type="text" placeholder="Name" value={pettyCashForm.requestor_name}
                  onChange={(e) => setPettyCashForm({...pettyCashForm, requestor_name: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Direction</label>
                  <select value={pettyCashForm.direction}
                    onChange={(e) => setPettyCashForm({...pettyCashForm, direction: e.target.value as 'in' | 'out'})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500">
                    <option value="out">Money Out</option>
                    <option value="in">Money In</option>
                  </select>
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount (KES)</label>
                  <input required type="number" min={0.01} step="0.01" value={pettyCashForm.amount}
                    onChange={(e) => setPettyCashForm({...pettyCashForm, amount: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
              </div>
              <div className="flex justify-end space-x-3">
                <button type="button" onClick={() => setShowPettyCashForm(false)} className="px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">Cancel</button>
                <button type="submit" className="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">Record Entry</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Round 2 Phase 12: Chart of Accounts manager -- only a starter
          set was ever seeded (the real ~200-code list wasn't available);
          this is what makes entering the real list actually possible,
          instead of the backend CRUD existing with no way to reach it. */}
      {showAccountsManager && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
          <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-2xl max-h-[85vh] overflow-y-auto">
            <div className="flex justify-between items-center mb-4">
              <div>
                <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">Chart of Accounts</h3>
                <p className="text-xs text-gray-500 dark:text-gray-400">Petty cash entries are coded against these accounts.</p>
              </div>
              <div className="flex items-center gap-2">
                <button onClick={openNewAccount} className="flex items-center px-3 py-1.5 bg-blue-600 text-white rounded-md text-sm hover:bg-blue-700">
                  <Plus className="w-4 h-4 mr-1" /> Add Account
                </button>
                <button onClick={() => setShowAccountsManager(false)} className="text-gray-400 dark:text-gray-500 hover:text-gray-600"><X className="w-5 h-5" /></button>
              </div>
            </div>
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
              <thead>
                <tr>
                  <th className="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Code</th>
                  <th className="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Description</th>
                  <th className="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Category</th>
                  <th className="px-3 py-2 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Status</th>
                  <th className="px-3 py-2"></th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-700">
                {accounts.map(a => (
                  <tr key={a.id} className={a.is_active === false ? 'opacity-50' : ''}>
                    <td className="px-3 py-2 text-sm text-gray-900 dark:text-gray-100 whitespace-nowrap">{a.code}</td>
                    <td className="px-3 py-2 text-sm text-gray-900 dark:text-gray-100">{a.description}</td>
                    <td className="px-3 py-2 text-sm text-gray-500 dark:text-gray-400 capitalize">{a.category}</td>
                    <td className="px-3 py-2 text-sm">
                      {a.is_active === false ? (
                        <span className="text-xs text-gray-600 bg-gray-100 px-2 py-0.5 rounded-full">Inactive</span>
                      ) : (
                        <span className="text-xs text-green-700 bg-green-100 px-2 py-0.5 rounded-full">Active</span>
                      )}
                    </td>
                    <td className="px-3 py-2 text-sm whitespace-nowrap">
                      <button onClick={() => openEditAccount(a)} className="text-blue-600 hover:text-blue-900 mr-3"><Edit className="w-4 h-4" /></button>
                      <button onClick={() => toggleAccountActive(a)} className="text-xs text-gray-500 dark:text-gray-400 hover:underline">
                        {a.is_active === false ? 'Activate' : 'Deactivate'}
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}

      {showAccountForm && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[60] p-4">
          <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-md">
            <div className="flex justify-between items-center mb-4">
              <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">{editingAccountId ? 'Edit Account' : 'New Account'}</h3>
              <button onClick={() => setShowAccountForm(false)} className="text-gray-400 dark:text-gray-500 hover:text-gray-600"><X className="w-5 h-5" /></button>
            </div>
            <form onSubmit={handleAccountSubmit} className="space-y-4">
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Code</label>
                <input required type="text" placeholder="e.g. 5460" value={accountForm.code}
                  onChange={(e) => setAccountForm({ ...accountForm, code: e.target.value })}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Description</label>
                <input required type="text" placeholder="e.g. Advertising and publicity" value={accountForm.description}
                  onChange={(e) => setAccountForm({ ...accountForm, description: e.target.value })}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Category</label>
                <select value={accountForm.category} onChange={(e) => setAccountForm({ ...accountForm, category: e.target.value })}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2">
                  <option value="asset">Asset</option>
                  <option value="liability">Liability</option>
                  <option value="equity">Equity</option>
                  <option value="income">Income</option>
                  <option value="expense">Expense</option>
                </select>
              </div>
              <div className="flex justify-end space-x-3">
                <button type="button" onClick={() => setShowAccountForm(false)} className="px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">Cancel</button>
                <button type="submit" disabled={savingAccount} className="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700 disabled:opacity-50">{savingAccount ? 'Saving…' : (editingAccountId ? 'Save Changes' : 'Add Account')}</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Payables / Creditors Tab */}
      {activeTab === 'payables' && payablesSummary && (
        <div className="space-y-6">
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div className="bg-white dark:bg-gray-800 p-5 rounded-lg shadow">
              <p className="text-sm text-gray-500 dark:text-gray-400">Billed to us</p>
              <p className="text-2xl font-bold text-gray-900 dark:text-gray-100">KES {Number(payablesSummary.totals.billed).toLocaleString()}</p>
            </div>
            <div className="bg-white dark:bg-gray-800 p-5 rounded-lg shadow">
              <p className="text-sm text-gray-500 dark:text-gray-400">Paid out</p>
              <p className="text-2xl font-bold text-green-700">KES {Number(payablesSummary.totals.paid).toLocaleString()}</p>
            </div>
            <div className="bg-white dark:bg-gray-800 p-5 rounded-lg shadow">
              <p className="text-sm text-gray-500 dark:text-gray-400">Still owed (payables)</p>
              <p className="text-2xl font-bold text-red-600">KES {Number(payablesSummary.totals.balance).toLocaleString()}</p>
            </div>
          </div>

          <div className="mara-panel overflow-x-auto">
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
              <thead className="bg-gray-50 dark:bg-gray-900">
                <tr>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Supplier</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Billed</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Paid</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Balance</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                {payablesSummary.by_supplier.map((s) => (
                  <tr key={s.supplier_name}>
                    <td className="px-4 py-3 text-sm text-gray-900 dark:text-gray-100">{s.supplier_name}</td>
                    <td className="px-4 py-3 text-sm text-right">{Number(s.billed).toLocaleString()}</td>
                    <td className="px-4 py-3 text-sm text-right text-green-700">{Number(s.paid).toLocaleString()}</td>
                    <td className={`px-4 py-3 text-sm text-right font-medium ${Number(s.balance) > 0 ? 'text-red-600' : ''}`}>{Number(s.balance).toLocaleString()}</td>
                  </tr>
                ))}
                {payablesSummary.by_supplier.length === 0 && (
                  <tr><td colSpan={4} className="px-4 py-6 text-sm text-gray-400 text-center">No supplier bills yet</td></tr>
                )}
              </tbody>
            </table>
          </div>

          <div className="mara-panel overflow-x-auto">
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
              <thead className="bg-gray-50 dark:bg-gray-900">
                <tr>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Date</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Supplier</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Details</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ref</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Bill</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Paid</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-200 dark:divide-gray-700">
                {payablesSummary.entries.map((e) => (
                  <tr key={e.id}>
                    <td className="px-4 py-3 text-sm whitespace-nowrap">{formatDate(e.entry_date)}</td>
                    <td className="px-4 py-3 text-sm">{e.supplier_name}</td>
                    <td className="px-4 py-3 text-sm">{e.details}</td>
                    <td className="px-4 py-3 text-sm">{e.reference_no || '—'}</td>
                    <td className="px-4 py-3 text-sm text-right">{Number(e.credit) > 0 ? Number(e.credit).toLocaleString() : '—'}</td>
                    <td className="px-4 py-3 text-sm text-right text-green-700">{Number(e.debit) > 0 ? Number(e.debit).toLocaleString() : '—'}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {showPayableForm && (
            <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
              <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-md">
                <div className="flex justify-between items-center mb-4">
                  <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">Record bill or payment</h3>
                  <button onClick={() => setShowPayableForm(false)} className="text-gray-400"><X className="w-5 h-5" /></button>
                </div>
                <form onSubmit={handlePayableSubmit} className="space-y-3">
                  <input required placeholder="Supplier name" value={payableForm.supplier_name}
                    onChange={(e) => setPayableForm({ ...payableForm, supplier_name: e.target.value })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
                  <DateField required value={payableForm.entry_date}
                    onChange={(e) => setPayableForm({ ...payableForm, entry_date: e.target.value })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
                  <input required placeholder="Details" value={payableForm.details}
                    onChange={(e) => setPayableForm({ ...payableForm, details: e.target.value })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
                  <input placeholder="Invoice / SO reference" value={payableForm.reference_no}
                    onChange={(e) => setPayableForm({ ...payableForm, reference_no: e.target.value })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
                  <select value={payableForm.category} onChange={(e) => setPayableForm({ ...payableForm, category: e.target.value })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2">
                    <option value="materials">Materials</option>
                    <option value="transport">Transport</option>
                    <option value="maintenance">Service / maintenance</option>
                    <option value="other">Other</option>
                  </select>
                  <select value={payableForm.direction} onChange={(e) => setPayableForm({ ...payableForm, direction: e.target.value as 'credit' | 'debit' })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2">
                    <option value="credit">Bill we owe (payable up)</option>
                    <option value="debit">Payment we made (payable down)</option>
                  </select>
                  <input required type="number" min="0.01" step="0.01" placeholder="Amount KES" value={payableForm.amount}
                    onChange={(e) => setPayableForm({ ...payableForm, amount: e.target.value })}
                    className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2" />
                  <div className="flex justify-end gap-2 pt-2">
                    <button type="button" onClick={() => setShowPayableForm(false)} className="px-4 py-2 border rounded-md">Cancel</button>
                    <button type="submit" className="px-4 py-2 bg-blue-600 text-white rounded-md">Save</button>
                  </div>
                </form>
              </div>
            </div>
          )}
        </div>
      )}

      {/* Debtors Ledger Tab */}
      {activeTab === 'debtors' && (
        <div className="space-y-6">
          <div className="flex justify-end">
            <button
              onClick={() => downloadBlob('/finance/debtors/export', {}, `debtors-ledger-${new Date().toISOString().slice(0, 10)}.xlsx`, () => toast.error('Failed to export debtors ledger'))}
              className="flex items-center px-3 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-lg text-sm hover:bg-gray-50 dark:hover:bg-gray-700">
              <Download className="w-4 h-4 mr-2" /> Export Full Ledger
            </button>
          </div>
          <div className="mara-stat">
            <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Customer</label>
            <select value={debtorCustomerId} onChange={(e) => setDebtorCustomerId(e.target.value)}
              className="mt-1 block w-full max-w-md border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500">
              <option value="">Select a customer to view their ledger</option>
              {customers.map(c => (
                <option key={c.id} value={c.id}>{c.name} ({c.code}){(c.debtor_balance || 0) > 0 ? ` — owes KES ${Number(c.debtor_balance).toLocaleString()}` : ''}</option>
              ))}
            </select>
          </div>

          {debtorCustomerId && (
            <>
              <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div className="mara-stat flex items-center justify-between">
                  <div>
                    <p className="text-sm font-medium text-gray-600 dark:text-gray-400">Outstanding Balance</p>
                    <p className={`text-2xl font-bold ${debtorBalance > 0 ? 'text-red-600' : 'text-gray-900 dark:text-gray-100'}`}>KES {debtorBalance.toLocaleString()}</p>
                    <Link to={`/customers/${debtorCustomerId}`} className="text-xs text-blue-600 hover:text-blue-800 hover:underline">View customer profile</Link>
                  </div>
                  {canEditFinance && (
                    <div className="flex space-x-2">
                      <button onClick={() => setShowManualLedgerForm(true)} className="px-3 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md text-sm hover:bg-gray-50 dark:hover:bg-gray-700">Manual Entry</button>
                      <button onClick={() => setShowPaymentForm(true)} disabled={openDebts.length === 0}
                        className="px-3 py-2 bg-green-600 text-white rounded-md text-sm hover:bg-green-700 disabled:opacity-50">Record Payment</button>
                    </div>
                  )}
                </div>
                <div className="mara-stat">
                  <p className="text-sm font-medium text-gray-600 dark:text-gray-400 mb-2">Open Invoices</p>
                  {openDebts.length === 0 ? (
                    <p className="text-sm text-gray-400 dark:text-gray-500">No outstanding invoices</p>
                  ) : (
                    <ul className="text-sm space-y-1">
                      {openDebts.map(d => (
                        <li key={d.id} className="flex justify-between">
                          <span>{d.invoice?.invoice_no || 'Invoice'} {d.days_overdue > 0 ? <span className="text-red-500">({d.days_overdue}d overdue)</span> : ''}</span>
                          <span className="font-medium">KES {Number(d.balance).toLocaleString()}</span>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              </div>

              <div className="mara-panel overflow-x-auto">
                <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                  <thead className="bg-gray-50 dark:bg-gray-900">
                    <tr>
                      <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Date</th>
                      <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Details</th>
                      <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Ref (Cheque/Invoice)</th>
                      <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Voucher No.</th>
                      <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Debit</th>
                      <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Credit</th>
                      <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Balance</th>
                    </tr>
                  </thead>
                  <tbody className="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                    {debtorLedger.length === 0 && (
                      <tr><td colSpan={7} className="px-4 py-4 text-sm text-gray-400 dark:text-gray-500">No ledger entries for this customer</td></tr>
                    )}
                    {debtorLedger.map(entry => (
                      <tr key={entry.id} className="hover:bg-gray-50 dark:hover:bg-gray-700">
                        <td className="px-4 py-3 text-sm text-gray-900 dark:text-gray-100 whitespace-nowrap">{new Date(entry.entry_date).toLocaleDateString()}</td>
                        <td className="px-4 py-3 text-sm text-gray-900 dark:text-gray-100">{entry.details}</td>
                        <td className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{entry.reference_no || '—'}</td>
                        <td className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">{entry.voucher_no || '—'}</td>
                        <td className="px-4 py-3 text-sm text-red-600 text-right">{Number(entry.debit) > 0 ? Number(entry.debit).toLocaleString() : ''}</td>
                        <td className="px-4 py-3 text-sm text-green-600 text-right">{Number(entry.credit) > 0 ? Number(entry.credit).toLocaleString() : ''}</td>
                        <td className="px-4 py-3 text-sm font-medium text-gray-900 dark:text-gray-100 text-right">{entry.running_balance.toLocaleString()}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </div>
      )}

      {/* Record Payment Modal */}
      {showPaymentForm && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
          <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-md">
            <div className="flex justify-between items-center mb-4">
              <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">Record Payment</h3>
              <button onClick={() => setShowPaymentForm(false)} className="text-gray-400 dark:text-gray-500 hover:text-gray-600"><X className="w-5 h-5" /></button>
            </div>
            <form onSubmit={handleRecordPayment} className="space-y-4">
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Invoice</label>
                <select required value={paymentForm.debt_id}
                  onChange={(e) => setPaymentForm({...paymentForm, debt_id: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500">
                  <option value="">Select invoice</option>
                  {openDebts.map(d => (
                    <option key={d.id} value={d.id}>{d.invoice?.invoice_no || 'Invoice'} — owes KES {Number(d.balance).toLocaleString()}</option>
                  ))}
                </select>
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Date</label>
                  <DateField required value={paymentForm.entry_date}
                    onChange={(e) => setPaymentForm({...paymentForm, entry_date: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount (KES)</label>
                  <input required type="number" min={0.01} step="0.01" value={paymentForm.amount}
                    onChange={(e) => setPaymentForm({...paymentForm, amount: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Reference No.</label>
                  <input type="text" placeholder="M-Pesa code, cheque no." value={paymentForm.reference_no}
                    onChange={(e) => setPaymentForm({...paymentForm, reference_no: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Payment Voucher No.</label>
                  <input type="text" value={paymentForm.voucher_no}
                    onChange={(e) => setPaymentForm({...paymentForm, voucher_no: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
              </div>
              <div className="flex justify-end space-x-3">
                <button type="button" onClick={() => setShowPaymentForm(false)} className="px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">Cancel</button>
                <button type="submit" className="px-4 py-2 bg-green-600 text-white rounded-md hover:bg-green-700">Record Payment</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Manual Ledger Entry Modal */}
      {showManualLedgerForm && (
        <div className="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
          <div className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-md">
            <div className="flex justify-between items-center mb-4">
              <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">Manual Ledger Entry</h3>
              <button onClick={() => setShowManualLedgerForm(false)} className="text-gray-400 dark:text-gray-500 hover:text-gray-600"><X className="w-5 h-5" /></button>
            </div>
            <p className="text-sm text-gray-500 dark:text-gray-400 mb-4">For adjustments or opening balances -- not tied to a specific invoice.</p>
            <form onSubmit={handleManualLedgerSubmit} className="space-y-4">
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Date</label>
                <DateField required value={manualLedgerForm.entry_date}
                  onChange={(e) => setManualLedgerForm({...manualLedgerForm, entry_date: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div>
                <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Details</label>
                <input required type="text" value={manualLedgerForm.details}
                  onChange={(e) => setManualLedgerForm({...manualLedgerForm, details: e.target.value})}
                  className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Reference No.</label>
                  <input type="text" value={manualLedgerForm.reference_no}
                    onChange={(e) => setManualLedgerForm({...manualLedgerForm, reference_no: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Voucher No.</label>
                  <input type="text" value={manualLedgerForm.voucher_no}
                    onChange={(e) => setManualLedgerForm({...manualLedgerForm, voucher_no: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
              </div>
              <div className="grid grid-cols-2 gap-4">
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Type</label>
                  <select value={manualLedgerForm.direction}
                    onChange={(e) => setManualLedgerForm({...manualLedgerForm, direction: e.target.value as 'debit' | 'credit'})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500">
                    <option value="debit">Debit (increases balance owed)</option>
                    <option value="credit">Credit (decreases balance owed)</option>
                  </select>
                </div>
                <div>
                  <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">Amount (KES)</label>
                  <input required type="number" min={0.01} step="0.01" value={manualLedgerForm.amount}
                    onChange={(e) => setManualLedgerForm({...manualLedgerForm, amount: e.target.value})}
                    className="mt-1 block w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
                </div>
              </div>
              <div className="flex justify-end space-x-3">
                <button type="button" onClick={() => setShowManualLedgerForm(false)} className="px-4 py-2 border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-700">Cancel</button>
                <button type="submit" className="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">Record Entry</button>
              </div>
            </form>
          </div>
        </div>
      )}

      {/* Costing & P&L Tab */}
      {activeTab === 'costing' && (
        <div className="space-y-6">
          <div className="mara-stat flex flex-wrap items-end gap-4">
            <div>
              <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">From</label>
              <DateField value={plDateFrom} onChange={(e) => setPlDateFrom(e.target.value)}
                className="mt-1 block border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <div>
              <label className="block text-sm font-medium text-gray-700 dark:text-gray-300">To</label>
              <DateField value={plDateTo} onChange={(e) => setPlDateTo(e.target.value)}
                className="mt-1 block border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-gray-100 rounded-md px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500" />
            </div>
            <button onClick={fetchCosting} className="px-4 py-2 bg-blue-600 text-white rounded-md hover:bg-blue-700">Update</button>
          </div>

          {profitLoss && (
            <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
              <div className="bg-white dark:bg-gray-800 p-4 rounded-lg shadow">
                <p className="text-xs text-gray-500 dark:text-gray-400">Revenue</p>
                <p className="text-xl font-bold text-gray-900 dark:text-gray-100">KES {profitLoss.revenue.toLocaleString()}</p>
              </div>
              <div className="bg-white dark:bg-gray-800 p-4 rounded-lg shadow">
                <p className="text-xs text-gray-500 dark:text-gray-400">COGS</p>
                <p className="text-xl font-bold text-gray-900 dark:text-gray-100">KES {profitLoss.cogs.toLocaleString()}</p>
              </div>
              <div className="bg-white dark:bg-gray-800 p-4 rounded-lg shadow">
                <p className="text-xs text-gray-500 dark:text-gray-400">Gross Margin</p>
                <p className="text-xl font-bold text-green-600">KES {profitLoss.gross_margin.toLocaleString()}</p>
                <p className="text-xs text-gray-400 dark:text-gray-500">{profitLoss.gross_margin_pct != null ? `${profitLoss.gross_margin_pct}%` : '—'}</p>
              </div>
              <div className="bg-white dark:bg-gray-800 p-4 rounded-lg shadow">
                <p className="text-xs text-gray-500 dark:text-gray-400">Net Margin</p>
                <p className={`text-xl font-bold ${profitLoss.net_margin >= 0 ? 'text-green-600' : 'text-red-600'}`}>KES {profitLoss.net_margin.toLocaleString()}</p>
                <p className="text-xs text-gray-400 dark:text-gray-500">after payroll (KES {profitLoss.monthly_payroll.toLocaleString()}/mo) & overhead (KES {profitLoss.overhead_expenses.toLocaleString()})</p>
              </div>
            </div>
          )}

          <div className="mara-panel overflow-x-auto">
            <div className="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
              <h3 className="text-lg font-medium text-gray-900 dark:text-gray-100">Per-Bottle Material Cost</h3>
            </div>
            <table className="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
              <thead className="bg-gray-50 dark:bg-gray-900">
                <tr>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Product</th>
                  <th className="px-4 py-3 text-right text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Material Cost (KES)</th>
                  <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 dark:text-gray-400 uppercase">Bill of Materials</th>
                </tr>
              </thead>
              <tbody className="bg-white dark:bg-gray-800 divide-y divide-gray-200 dark:divide-gray-700">
                {perBottleCosts.map(row => (
                  <tr key={row.sku_id} className="hover:bg-gray-50 dark:hover:bg-gray-700">
                    <td className="px-4 py-3 text-sm text-gray-900 dark:text-gray-100">{row.sku.brand ? `${row.sku.brand} — ` : ''}{row.sku.name}</td>
                    <td className="px-4 py-3 text-sm text-right font-medium text-gray-900 dark:text-gray-100">{row.material_cost.toLocaleString()}</td>
                    <td className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                      {row.has_bom
                        ? row.bom_lines.map(l => `${l.material} (${l.qty_per_unit}×${l.unit_cost})`).join(', ')
                        : <span className="text-amber-600">No recipe set</span>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </PageShell>
  );
};

export default FinancePage;
