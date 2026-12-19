import React, { useState, useEffect } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import {
  ResponsiveContainer, BarChart, Bar, LineChart, Line,
  XAxis, YAxis, CartesianGrid, Tooltip,
} from 'recharts';
import { useAuth, usePermissions } from '../contexts/AuthContext';
import { api } from '../services/api';
import { PageShell, PageHero } from '../components/PageShell';
import EmploymentContractsPanel from '../components/EmploymentContractsPanel';
import FuelForecastCard from '../components/FuelForecastCard';
import TransactionLogsDownload from '../components/TransactionLogsDownload';
import { toast } from 'react-hot-toast';
import {
  Droplets,
  Package,
  Truck,
  TrendingUp,
  CheckCircle,
  DollarSign,
  Users,
  AlertCircle,
  AlertTriangle,
  UserPlus,
  Loader2,
  LogIn,
  LogOut,
  Lock,
} from 'lucide-react';
import { isHrUnlocked, setHrUnlock, clearHrUnlock } from '../utils/hrUnlock';
import {
  getFieldworkModeLocal,
  setFieldworkModeLocal,
} from '../utils/managerLocks';

interface MyAttendanceToday {
  id: string;
  clock_in_time: string;
  clock_out_time: string | null;
  total_hours: number | null;
}

interface Overview {
  today: {
    production_liters: number;
    sales_amount: number;
    orders: number;
    qa_tests: number;
    qa_pass_rate: number | null;
    staff_present: number;
  };
  this_month: {
    revenue: number;
    orders: number;
    batches: number;
    water_tests: number;
  };
  snapshot: {
    low_stock_items: number;
    debtor_balance_outstanding: number;
    pending_orders: number;
    active_vehicles: number;
    total_vehicles: number;
    total_sales?: number;
    revenue?: number;
    revenue_after_debts?: number;
    bales?: number;
  };
  trends: {
    sales_7d: { date: string; amount: string; orders: number }[];
    production_liters_7d: { date: string; liters: string }[];
    fuel_cost_7d: { date: string; cost: string; liters: string }[];
  };
  alerts: { type: string; severity: 'high' | 'medium' | 'low'; message: string; route: string }[];
  recent_activity: { type: string; message: string; at: string; route: string }[];
}

// One place for severity -> color, so alerts here and status badges
// elsewhere in the app can share the same convention.
const SEVERITY_STYLES: Record<string, { border: string; bg: string; text: string; icon: string }> = {
  high: { border: 'border-l-red-500', bg: 'bg-red-50', text: 'text-red-800', icon: 'text-red-500' },
  medium: { border: 'border-l-amber-500', bg: 'bg-amber-50', text: 'text-amber-800', icon: 'text-amber-500' },
  low: { border: 'border-l-green-500', bg: 'bg-green-50', text: 'text-green-800', icon: 'text-green-500' },
};

const ACTIVITY_ICON: Record<string, React.ElementType> = {
  order: Truck,
  batch: Package,
  water_test: Droplets,
  invoice: DollarSign,
};

const money = (n: number) => `KES ${Number(n || 0).toLocaleString(undefined, { maximumFractionDigits: 0 })}`;
const dayLabel = (iso: string) => new Date(iso).toLocaleDateString(undefined, { weekday: 'short' });

const DashboardPage: React.FC = () => {
  const { user } = useAuth();
  const { isDirector, isManagerTier } = usePermissions();
  const navigate = useNavigate();
  const [currentTime, setCurrentTime] = useState(new Date());
  const [data, setData] = useState<Overview | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [monthProfit, setMonthProfit] = useState<number | null>(null);
  const [profitNeedsUnlock, setProfitNeedsUnlock] = useState(false);
  const [showDashUnlock, setShowDashUnlock] = useState(false);
  const [dashPassword, setDashPassword] = useState('');
  const [dashUnlocking, setDashUnlocking] = useState(false);
  const [fieldworkMode, setFieldworkMode] = useState(getFieldworkModeLocal);

  const loadMonthProfit = () => {
    if (!isDirector()) return;
    const month = new Date().toISOString().slice(0, 7);
    if (!isHrUnlocked()) {
      setProfitNeedsUnlock(true);
      setMonthProfit(null);
      return;
    }
    api.get('/finance/profit-summary', { params: { month } })
      .then((res) => {
        setMonthProfit(res.data.data?.profit ?? null);
        setProfitNeedsUnlock(false);
      })
      .catch((err) => {
        if (err.response?.data?.code === 'hr_unlock_required') {
          clearHrUnlock();
          setProfitNeedsUnlock(true);
          setMonthProfit(null);
        }
      });
  };

  useEffect(() => {
    const timer = setInterval(() => setCurrentTime(new Date()), 1000);
    return () => clearInterval(timer);
  }, []);

  useEffect(() => {
    api.get('/dashboard/overview')
      .then((res) => setData(res.data.data))
      .catch(() => setError('Could not load dashboard data.'))
      .finally(() => setLoading(false));
    loadMonthProfit();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const submitDashUnlock = async (e: React.FormEvent) => {
    e.preventDefault();
    setDashUnlocking(true);
    try {
      const res = await api.post('/hr/secure-unlock', { password: dashPassword });
      setHrUnlock({ token: res.data.data.token, expires_at: res.data.data.expires_at });
      setShowDashUnlock(false);
      setDashPassword('');
      loadMonthProfit();
      toast.success('Unlocked');
    } catch (err: any) {
      toast.error(err.response?.data?.message || 'Unlock failed');
    } finally {
      setDashUnlocking(false);
    }
  };

  // --- Round 2 Phase 5: self-service clock in/out ---
  const [myAttendance, setMyAttendance] = useState<MyAttendanceToday | null>(null);
  const [attendanceLoading, setAttendanceLoading] = useState(true);
  const [clockActionLoading, setClockActionLoading] = useState(false);
  const today = new Date().toISOString().slice(0, 10);

  const fetchMyAttendanceToday = () => {
    if (!user?.id) return;
    api.get('/hr/attendance', { params: { user_id: user.id, date_from: today, date_to: today } })
      .then((res) => setMyAttendance((res.data.data || [])[0] ?? null))
      .catch(() => setMyAttendance(null))
      .finally(() => setAttendanceLoading(false));
  };

  useEffect(() => {
    fetchMyAttendanceToday();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [user?.id]);

  const handleClockIn = async () => {
    setClockActionLoading(true);
    try {
      await api.post('/hr/attendance/clock-in', { user_id: user?.id });
      toast.success('Clocked in');
      fetchMyAttendanceToday();
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to clock in');
    } finally {
      setClockActionLoading(false);
    }
  };

  const handleClockOut = async () => {
    setClockActionLoading(true);
    try {
      const res = await api.post('/hr/attendance/clock-out', { user_id: user?.id });
      toast.success(`Clocked out -- ${res.data.data?.total_hours ?? ''}h worked`);
      fetchMyAttendanceToday();
    } catch (error: any) {
      toast.error(error.response?.data?.message || 'Failed to clock out');
    } finally {
      setClockActionLoading(false);
    }
  };

  const quickActions = [
    { name: 'Log a Sale', description: 'Create a customer order', icon: Truck, color: 'bg-purple-600 hover:bg-purple-700', route: '/sales?tab=orders' },
    { name: 'Add a Customer', description: 'Register a new customer', icon: UserPlus, color: 'bg-blue-600 hover:bg-blue-700', route: '/sales?tab=customers' },
    ...(isDirector()
      ? [{ name: 'Stock Arrival', description: 'Goods received (bags)', icon: Package, color: 'bg-green-600 hover:bg-green-700', route: '/inventory' }]
      : []),
    { name: 'New Water Test', description: 'Record QA parameters', icon: Droplets, color: 'bg-cyan-600 hover:bg-cyan-700', route: '/qa' },
    { name: 'Record Payment', description: 'Mark an invoice paid', icon: DollarSign, color: 'bg-orange-600 hover:bg-orange-700', route: '/finance' },
    { name: 'Staff Attendance', description: 'Record today’s attendance', icon: Users, color: 'bg-pink-600 hover:bg-pink-700', route: '/hr' },
  ];

  if (loading) {
    return (
      <div className="min-h-[60vh] flex items-center justify-center">
        <Loader2 className="h-8 w-8 text-blue-600 animate-spin" />
      </div>
    );
  }

  const d = data;

  return (
    <PageShell>
      <PageHero
        eyebrow="Today at the plant"
        title={<>Welcome back, {user?.first_name}</>}
        description={(() => {
          const hour = Number(new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Africa/Nairobi', hour: 'numeric', hour12: false,
          }).format(currentTime));
          if (hour >= 5 && hour < 11) {
            return 'Good morning — enjoy breakfast while you scan live analytics of sales, production, stock, and people.';
          }
          if (hour >= 11 && hour < 15) {
            return 'Lunchtime check-in — live analytics of sales, production, stock, and people are ready for you.';
          }
          if (hour >= 15 && hour < 19) {
            return 'Good afternoon — live analytics of sales, production, stock, and people, same numbers everywhere.';
          }
          return 'Good evening — here are the live analytics of sales, production, stock, and people.';
        })()}
        stats={[
          { label: 'Clock', value: currentTime.toLocaleTimeString() },
          { label: 'Date', value: currentTime.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' }) },
        ]}
      />

      <EmploymentContractsPanel />

      {isDirector() && <TransactionLogsDownload />}

      {isManagerTier() && !isDirector() && (
        <div className="mara-panel p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div>
            <p className="text-sm font-medium text-gray-900 dark:text-gray-100">Fieldwork mode</p>
            <p className="text-xs text-gray-500 dark:text-gray-400">
              When on, a Field trips link stays prominent so you can log route sales quickly.
            </p>
          </div>
          <div className="flex items-center gap-3">
            {fieldworkMode && (
              <Link
                to="/driver/trips"
                className="inline-flex items-center px-4 py-2 rounded-lg bg-amber-500 text-white text-sm font-semibold hover:bg-amber-600"
              >
                <Truck className="w-4 h-4 mr-2" /> Field trips
              </Link>
            )}
            <button
              type="button"
              onClick={() => {
                const next = !fieldworkMode;
                setFieldworkMode(next);
                setFieldworkModeLocal(next);
                api.post('/settings/fieldwork-mode', { enabled: next }).catch(() => {});
              }}
              className="px-3 py-2 text-sm border border-gray-300 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700"
            >
              {fieldworkMode ? 'Turn off' : 'Turn on'}
            </button>
          </div>
        </div>
      )}

      {/* Round 2 Phase 5: self-service clock in/out -- deliberately just
          one big button at a time, no typing, so this works from a phone
          the same way a future dedicated mobile app would. */}
      {!attendanceLoading && (
        <div className="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 px-4 py-4 sm:px-6 flex items-center justify-between gap-3">
          <div>
            <p className="text-sm font-medium text-gray-900 dark:text-gray-100">
              {!myAttendance
                ? "You haven't clocked in today"
                : myAttendance.clock_out_time
                  ? `Clocked out at ${myAttendance.clock_out_time} -- ${myAttendance.total_hours ?? 0}h worked`
                  : `Clocked in at ${myAttendance.clock_in_time}`}
            </p>
            <p className="text-xs text-gray-500 dark:text-gray-400">Today's attendance</p>
          </div>
          {!myAttendance ? (
            <button
              onClick={handleClockIn}
              disabled={clockActionLoading}
              className="flex items-center px-5 py-2.5 bg-green-600 text-white rounded-lg hover:bg-green-700 disabled:opacity-50 text-sm font-medium"
            >
              <LogIn className="w-4 h-4 mr-2" /> Clock In
            </button>
          ) : !myAttendance.clock_out_time ? (
            <button
              onClick={handleClockOut}
              disabled={clockActionLoading}
              className="flex items-center px-5 py-2.5 bg-red-600 text-white rounded-lg hover:bg-red-700 disabled:opacity-50 text-sm font-medium"
            >
              <LogOut className="w-4 h-4 mr-2" /> Clock Out
            </button>
          ) : (
            <CheckCircle className="w-6 h-6 text-green-600" />
          )}
        </div>
      )}

      {error && (
        <div className="bg-red-50 border border-red-200 text-red-700 text-sm rounded-lg px-4 py-3">{error}</div>
      )}

      {d && (
        <>
          {/* Today -- the numbers that matter most, first */}
          <div>
            <h2 className="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-3">Today</h2>
            <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
              <KpiCard label="Total sales (bales × price)" value={money(d.snapshot.total_sales ?? d.snapshot.revenue ?? d.this_month.revenue)} icon={TrendingUp} color="from-sky-700 to-cyan-600" onClick={() => navigate('/sales?tab=orders')} />
              <KpiCard label="Sales Today" value={money(d.today.sales_amount)} icon={TrendingUp} color="from-cyan-700 to-teal-600" onClick={() => navigate('/sales?tab=orders')} />
              <KpiCard label="Litres Produced" value={`${d.today.production_liters.toLocaleString()} L`} icon={Droplets} color="from-blue-500 to-blue-600" onClick={() => navigate('/production')} />
              <KpiCard
                label="Stock Alerts"
                value={String(d.snapshot.low_stock_items)}
                icon={AlertTriangle}
                color={d.snapshot.low_stock_items > 0 ? 'from-red-500 to-red-600' : 'from-green-500 to-green-600'}
                onClick={() => navigate('/inventory')}
              />
              <KpiCard label="Debtor Balance" value={money(d.snapshot.debtor_balance_outstanding)} icon={DollarSign} color="from-amber-500 to-amber-600" onClick={() => navigate('/finance')} />
              <KpiCard
                label="QA Pass Rate"
                value={d.today.qa_pass_rate === null ? 'No tests yet' : `${d.today.qa_pass_rate}%`}
                icon={CheckCircle}
                color="from-teal-500 to-teal-600"
                onClick={() => navigate('/qa')}
              />
            </div>
          </div>

          <FuelForecastCard />

          {/* Operational snapshot -- everything the previous dashboard surfaced, kept */}
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <KpiCard label="Pending Orders" value={String(d.snapshot.pending_orders)} icon={Package} color="from-orange-500 to-orange-600" onClick={() => navigate('/sales?tab=orders')} compact />
            <KpiCard label="Active Vehicles" value={`${d.snapshot.active_vehicles} / ${d.snapshot.total_vehicles}`} icon={Truck} color="from-indigo-500 to-indigo-600" onClick={() => navigate('/fleet')} compact />
            <KpiCard label="Staff Present Today" value={String(d.today.staff_present)} icon={Users} color="from-pink-500 to-pink-600" onClick={() => navigate('/hr')} compact />
            <KpiCard label="Orders This Month" value={String(d.this_month.orders)} icon={TrendingUp} color="from-slate-500 to-slate-600" onClick={() => navigate('/sales?tab=orders')} compact />
          </div>

          {isDirector() && (
            <button
              type="button"
              onClick={() => {
                if (profitNeedsUnlock) setShowDashUnlock(true);
                else navigate('/hr?tab=profit');
              }}
              className="w-full text-left bg-emerald-50 dark:bg-emerald-900/20 border border-emerald-200 dark:border-emerald-800 rounded-xl px-4 py-3 flex items-center justify-between gap-3 hover:bg-emerald-100/80 dark:hover:bg-emerald-900/40"
            >
              <div className="flex items-center gap-3">
                <div className="p-2 rounded-lg bg-emerald-600 text-white">
                  {profitNeedsUnlock ? <Lock className="w-4 h-4" /> : <DollarSign className="w-4 h-4" />}
                </div>
                <div>
                  <p className="text-sm font-semibold text-emerald-900 dark:text-emerald-100">
                    {profitNeedsUnlock ? 'Month profit (locked)' : `Month profit · ${money(monthProfit ?? 0)}`}
                  </p>
                  <p className="text-xs text-emerald-700 dark:text-emerald-300">
                    {profitNeedsUnlock ? 'Re-enter your password to view · links to Finance' : 'Open HR profit breakdown → Finance'}
                  </p>
                </div>
              </div>
              <TrendingUp className="w-5 h-5 text-emerald-600 dark:text-emerald-300 shrink-0" />
            </button>
          )}

          {showDashUnlock && (
            <div className="fixed inset-0 bg-black/50 flex items-center justify-center z-50">
              <form onSubmit={submitDashUnlock} className="bg-white dark:bg-gray-800 rounded-lg p-6 w-full max-w-sm space-y-3">
                <h3 className="font-medium text-gray-900 dark:text-gray-100">Confirm your password</h3>
                <input
                  type="password"
                  autoFocus
                  value={dashPassword}
                  onChange={(e) => setDashPassword(e.target.value)}
                  className="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 rounded-md px-3 py-2 text-sm"
                />
                <div className="flex justify-end gap-2">
                  <button type="button" onClick={() => setShowDashUnlock(false)} className="px-3 py-1.5 text-sm border rounded-md">Cancel</button>
                  <button type="submit" disabled={dashUnlocking} className="px-3 py-1.5 text-sm bg-emerald-600 text-white rounded-md disabled:opacity-50">
                    {dashUnlocking ? '…' : 'Unlock'}
                  </button>
                </div>
              </form>
            </div>
          )}

          {/* Trends */}
          <div>
            <h2 className="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400 mb-3">Last 7 Days</h2>
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
              <ChartCard title="Sales">
                {d.trends.sales_7d.length === 0 ? (
                  <EmptyChart label="No sales in the last 7 days" />
                ) : (
                  <ResponsiveContainer width="100%" height={200}>
                    <BarChart data={d.trends.sales_7d.map(r => ({ ...r, day: dayLabel(r.date), amount: Number(r.amount) }))}>
                      <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#eee" />
                      <XAxis dataKey="day" tick={{ fontSize: 12 }} axisLine={false} tickLine={false} />
                      <YAxis tick={{ fontSize: 12 }} axisLine={false} tickLine={false} width={40} />
                      <Tooltip formatter={(v: number) => money(v)} />
                      <Bar dataKey="amount" fill="#7c3aed" radius={[4, 4, 0, 0]} />
                    </BarChart>
                  </ResponsiveContainer>
                )}
              </ChartCard>

              <ChartCard title="Production (Litres)">
                {d.trends.production_liters_7d.length === 0 ? (
                  <EmptyChart label="No completed packaging runs in the last 7 days" />
                ) : (
                  <ResponsiveContainer width="100%" height={200}>
                    <LineChart data={d.trends.production_liters_7d.map(r => ({ ...r, day: dayLabel(r.date), liters: Number(r.liters) }))}>
                      <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#eee" />
                      <XAxis dataKey="day" tick={{ fontSize: 12 }} axisLine={false} tickLine={false} />
                      <YAxis tick={{ fontSize: 12 }} axisLine={false} tickLine={false} width={40} />
                      <Tooltip formatter={(v: number) => `${v} L`} />
                      <Line type="monotone" dataKey="liters" stroke="#2563eb" strokeWidth={2} dot={{ r: 3 }} />
                    </LineChart>
                  </ResponsiveContainer>
                )}
              </ChartCard>

              <ChartCard title="Fleet Fuel Cost">
                {d.trends.fuel_cost_7d.length === 0 ? (
                  <EmptyChart label="No fuel logged yet" />
                ) : (
                  <ResponsiveContainer width="100%" height={200}>
                    <BarChart data={d.trends.fuel_cost_7d.map(r => ({ ...r, day: dayLabel(r.date), cost: Number(r.cost) }))}>
                      <CartesianGrid strokeDasharray="3 3" vertical={false} stroke="#eee" />
                      <XAxis dataKey="day" tick={{ fontSize: 12 }} axisLine={false} tickLine={false} />
                      <YAxis tick={{ fontSize: 12 }} axisLine={false} tickLine={false} width={40} />
                      <Tooltip formatter={(v: number) => money(v)} />
                      <Bar dataKey="cost" fill="#ea580c" radius={[4, 4, 0, 0]} />
                    </BarChart>
                  </ResponsiveContainer>
                )}
              </ChartCard>
            </div>
          </div>

          {/* Alerts + Recent Activity */}
          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div className="lg:col-span-1 bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700">
              <div className="px-6 py-4 border-b border-gray-200 dark:border-gray-700 flex items-center justify-between">
                <h3 className="text-lg font-semibold text-gray-900 dark:text-gray-100">Alerts</h3>
                {d.alerts.filter(a => a.severity === 'high').length > 0 && (
                  <span className="bg-red-100 text-red-800 text-xs font-medium px-2.5 py-0.5 rounded-full">
                    {d.alerts.filter(a => a.severity === 'high').length} High Priority
                  </span>
                )}
              </div>
              <div className="p-4 space-y-3 max-h-96 overflow-y-auto">
                {d.alerts.length === 0 ? (
                  <p className="text-sm text-gray-500 dark:text-gray-400 px-2 py-4 text-center">Nothing needs attention right now.</p>
                ) : (
                  d.alerts.map((alert, i) => {
                    const style = SEVERITY_STYLES[alert.severity] || SEVERITY_STYLES.low;
                    return (
                      <button
                        key={i}
                        onClick={() => navigate(alert.route)}
                        className={`w-full text-left border-l-4 p-3 rounded-r-lg ${style.border} ${style.bg} hover:brightness-95 transition`}
                      >
                        <div className="flex items-start">
                          <AlertCircle className={`h-4 w-4 mt-0.5 flex-shrink-0 ${style.icon}`} />
                          <p className={`ml-2 text-sm font-medium ${style.text}`}>{alert.message}</p>
                        </div>
                      </button>
                    );
                  })
                )}
              </div>
            </div>

            <div className="lg:col-span-2 bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700">
              <div className="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                <h3 className="text-lg font-semibold text-gray-900 dark:text-gray-100">Recent Activity</h3>
              </div>
              <div className="p-4 space-y-2 max-h-96 overflow-y-auto">
                {d.recent_activity.length === 0 ? (
                  <p className="text-sm text-gray-500 dark:text-gray-400 px-2 py-4 text-center">No activity yet.</p>
                ) : (
                  d.recent_activity.map((activity, i) => {
                    const Icon = ACTIVITY_ICON[activity.type] || Package;
                    return (
                      <button
                        key={i}
                        onClick={() => navigate(activity.route)}
                        className="w-full text-left flex items-center space-x-3 p-3 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-700 transition"
                      >
                        <div className="h-8 w-8 flex-shrink-0 bg-blue-100 rounded-full flex items-center justify-center">
                          <Icon className="h-4 w-4 text-blue-600" />
                        </div>
                        <div className="flex-1 min-w-0">
                          <p className="text-sm text-gray-900 dark:text-gray-100 truncate">{activity.message}</p>
                          <p className="text-xs text-gray-500 dark:text-gray-400">{new Date(activity.at).toLocaleString()}</p>
                        </div>
                      </button>
                    );
                  })
                )}
              </div>
            </div>
          </div>

          {/* Quick Actions */}
          <div className="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700">
            <div className="px-6 py-4 border-b border-gray-200 dark:border-gray-700">
              <h3 className="text-lg font-semibold text-gray-900 dark:text-gray-100">Quick Actions</h3>
            </div>
            <div className="p-4 sm:p-6">
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                {quickActions.map((action) => {
                  const Icon = action.icon;
                  return (
                    <button
                      key={action.name}
                      onClick={() => navigate(action.route)}
                      className={`${action.color} text-white p-4 rounded-lg text-left transition-transform duration-150 hover:scale-[1.02]`}
                    >
                      <div className="flex items-center">
                        <Icon className="h-6 w-6 mr-3 flex-shrink-0" />
                        <div>
                          <div className="font-medium">{action.name}</div>
                          <div className="text-sm opacity-90">{action.description}</div>
                        </div>
                      </div>
                    </button>
                  );
                })}
              </div>
            </div>
          </div>
        </>
      )}
    </PageShell>
  );
};

const KpiCard: React.FC<{
  label: string; value: string; icon: React.ElementType; color: string; onClick?: () => void; compact?: boolean;
}> = ({ label, value, icon: Icon, color, onClick, compact }) => (
  <button
    onClick={onClick}
    className={`text-left mara-stat hover:shadow-md transition-shadow ${compact ? '' : ''}`}
  >
    <div className={`bg-gradient-to-r ${color} rounded-lg p-2.5 inline-flex mb-3`}>
      <Icon className="h-5 w-5 text-white" />
    </div>
    <p className="text-xs font-medium text-gray-500 dark:text-gray-400">{label}</p>
    <p className={`font-bold text-gray-900 dark:text-gray-100 mt-0.5 ${compact ? 'text-lg' : 'text-xl sm:text-2xl'}`}>{value}</p>
  </button>
);

const ChartCard: React.FC<{ title: string; children: React.ReactNode }> = ({ title, children }) => (
  <div className="bg-white dark:bg-gray-800 rounded-xl shadow-sm border border-gray-200 dark:border-gray-700 p-4">
    <h4 className="text-sm font-semibold text-gray-700 dark:text-gray-300 mb-2">{title}</h4>
    {children}
  </div>
);

const EmptyChart: React.FC<{ label: string }> = ({ label }) => (
  <div className="h-[200px] flex items-center justify-center text-center px-4">
    <p className="text-sm text-gray-400 dark:text-gray-500">{label}</p>
  </div>
);

export default DashboardPage;
