import React, { useState, useEffect, useRef } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from '../contexts/AuthContext';
import { api } from '../services/api';
import ErrorBoundary from './ErrorBoundary';
import {
  DEFAULT_MANAGER_LOCKS,
  getFieldworkModeLocal,
  isLocked,
  locksFromSettingsPayload,
  setFieldworkModeLocal,
  type ManagerLockKey,
} from '../utils/managerLocks';
import {
  Menu,
  X,
  Home,
  Droplets,
  Package,
  Truck,
  Users,
  BarChart3,
  Settings,
  LogOut,
  User,
  Bell,
  ChevronDown,
  Search,
  FileText,
  Factory,
  Loader2,
  Sun,
  Moon,
  TrendingUp,
  Tag,
  MessageSquare,
  AlertTriangle,
  Clock,
  GitBranch,
} from 'lucide-react';

interface SearchResult {
  type: string;
  label: string;
  sublabel: string;
  route: string;
}

interface AppNotification {
  id: string;
  type: string;
  message: string;
  time: string;
  read: boolean;
}

interface LayoutProps {
  children: React.ReactNode;
}

const Layout: React.FC<LayoutProps> = ({ children }) => {
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [userMenuOpen, setUserMenuOpen] = useState(false);
  const [notificationsOpen, setNotificationsOpen] = useState(false);
  const location = useLocation();
  const navigate = useNavigate();
  const { user, logout, theme, toggleTheme } = useAuth();
  const [managerLocks, setManagerLocks] = useState(DEFAULT_MANAGER_LOCKS);
  const [fieldworkMode, setFieldworkMode] = useState(getFieldworkModeLocal);

  useEffect(() => {
    const tier = user?.role?.access_tier;
    const loadLocks = () => {
      const endpoint = tier === 'director' ? '/settings' : '/settings/ui-locks';
      api.get(endpoint)
        .then((res) => {
          const data = res.data?.data || {};
          const locks = locksFromSettingsPayload(data);
          setManagerLocks(locks);
          if (tier === 'manager' && locks.manager_fieldwork_mode && !getFieldworkModeLocal()) {
            setFieldworkModeLocal(true);
            setFieldworkMode(true);
          }
        })
        .catch(() => {});
    };
    loadLocks();
    window.addEventListener('focus', loadLocks);
    return () => window.removeEventListener('focus', loadLocks);
  }, [user?.role?.access_tier]);

  const toggleFieldworkMode = () => {
    const next = !fieldworkMode;
    setFieldworkMode(next);
    setFieldworkModeLocal(next);
    // Best-effort API toggle if backend supports it; localStorage always works.
    api.post('/settings/fieldwork-mode', { enabled: next }).catch(() => {});
  };

  // --- Global search ---
  const [searchQuery, setSearchQuery] = useState('');
  const [searchResults, setSearchResults] = useState<SearchResult[]>([]);
  const [searchOpen, setSearchOpen] = useState(false);
  const [searchLoading, setSearchLoading] = useState(false);
  const searchBoxRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    const q = searchQuery.trim();
    if (q.length < 2) {
      setSearchResults([]);
      setSearchOpen(false);
      return;
    }
    setSearchLoading(true);
    const timer = setTimeout(() => {
      api.get('/search', { params: { q } })
        .then((res) => {
          setSearchResults(res.data.data || []);
          setSearchOpen(true);
        })
        .catch(() => setSearchResults([]))
        .finally(() => setSearchLoading(false));
    }, 300);
    return () => clearTimeout(timer);
  }, [searchQuery]);

  useEffect(() => {
    const handleClickOutside = (e: MouseEvent) => {
      if (searchBoxRef.current && !searchBoxRef.current.contains(e.target as Node)) {
        setSearchOpen(false);
      }
    };
    document.addEventListener('mousedown', handleClickOutside);
    return () => document.removeEventListener('mousedown', handleClickOutside);
  }, []);

  const goToSearchResult = (result: SearchResult) => {
    navigate(result.route);
    setSearchQuery('');
    setSearchResults([]);
    setSearchOpen(false);
  };

  // --- Notifications ---
  const [notifications, setNotifications] = useState<AppNotification[]>([]);

  const loadNotifications = () => {
    api.get('/notifications').then((res) => {
      const raw = res.data?.data ?? [];
      setNotifications(raw.map((n: any) => ({
        id: n.id,
        type: n.type ?? 'info',
        message: n.message ?? n.title ?? 'Notification',
        time: n.created_at ?? '',
        read: !!n.read_at,
      })));
    }).catch(() => setNotifications([]));
  };

  useEffect(() => {
    loadNotifications();
  }, []);

  const markAllNotificationsRead = () => {
    api.post('/notifications/mark-all-read').then(() => loadNotifications()).catch(() => {});
  };

  const navigation = [
    {
      name: 'Director v4.7',
      href: '/books',
      icon: FileText,
      description: 'Today, books, Paybill, stock lots and records'
    },
    { 
      name: 'Dashboard', 
      href: '/dashboard', 
      icon: Home,
      description: 'Overview and KPIs'
    },
    {
      name: 'Operations',
      href: '/operations',
      icon: GitBranch,
      description: 'Supply chain overview, salary bands, Excel pack'
    },
    {
      name: 'Planning',
      href: '/operations/planning',
      icon: BarChart3,
      description: 'Restart what-if: costs, restocks, cash, capacity'
    },
    {
      name: 'Analytics',
      href: '/analytics',
      icon: TrendingUp,
      description: 'Live sales, money flow, production, debtors, fleet and payroll'
    },
    {
      name: 'QA',
      href: '/qa',
      icon: Droplets,
      description: 'Water tests and batch quality'
    },
    {
      name: 'Production',
      href: '/production',
      icon: Factory,
      description: 'Packaging runs and production batches'
    },
    {
      name: 'Refills',
      href: '/refills',
      icon: Droplets,
      description: 'Admin-only refill tallies (from 27 Nov)'
    },
    {
      name: 'Pricing',
      href: '/pricing',
      icon: Tag,
      description: 'Products and current selling prices'
    },
    {
      name: 'Inventory',
      href: '/inventory',
      icon: Package,
      description: 'Stock management and materials'
    },
    { 
      name: 'Sales', 
      href: '/sales', 
      icon: Truck,
      description: 'Orders, deliveries, and customer management'
    },
    {
      name: 'Debt Sales',
      href: '/debts',
      icon: Truck,
      description: 'Debt tickets, partial payments, clearance'
    },
    { 
      name: 'Finance', 
      href: '/finance', 
      icon: BarChart3,
      description: 'Invoices, payments, and reconciliation'
    },
    {
      name: 'M-Pesa',
      href: '/payments',
      icon: BarChart3,
      description: 'STK prompts, direct Paybill logs, and unmatched receipts'
    },
    { 
      name: 'Fleet', 
      href: '/fleet', 
      icon: Truck,
      description: 'Vehicle management and maintenance'
    },
    { 
      name: 'HR', 
      href: '/hr', 
      icon: Users,
      description: 'Staff attendance and management'
    },
    {
      name: 'Reports',
      href: '/reports',
      icon: FileText,
      description: 'Analytics and reporting'
    },
    {
      name: 'Issues',
      href: '/issues',
      icon: MessageSquare,
      description: 'Issues reported by drivers/salespeople'
    },
    {
      name: 'Discrepancies',
      href: '/discrepancies',
      icon: AlertTriangle,
      description: 'Flagged cash, stock, and mileage anomalies'
    },
    {
      name: 'Users',
      href: '/users',
      icon: Users,
      description: 'System users, roles and departments'
    },
    {
      name: 'Settings',
      href: '/settings',
      icon: Settings,
      description: 'System configuration'
    },
  ];

  // Round 2 Phase 11: "not just hiding UI elements client-side, a hidden
  // button is not real security" -- every one of these is also blocked
  // server-side (EnsureAccessTier). This is still a deliberately limited
  // dashboard for Driver/Investor, not the full app with buttons hidden
  // -- but Round 4 splits the driver's own limited set into real
  // sidebar-navigable pages (Dashboard/Trips/Sales/Issues) instead of
  // one page with everything stacked on it, matching how Manager/
  // Director navigate. Same tier grant as before (tiers={['driver']}
  // on each route) -- Sales/Field Work (Round 4 Phase 9) are also
  // access_tier='driver', so they get this same set.
  const tier = user?.role?.access_tier;
  const DIRECTOR_ONLY = ['/books', '/users', '/settings', '/operations', '/operations/planning', '/refills'];
  const MANAGER_LOCK_NAV: Record<string, ManagerLockKey> = {
    '/dashboard': 'dashboard',
    '/analytics': 'analytics',
    '/qa': 'qa',
    '/production': 'production',
    '/pricing': 'pricing',
    '/inventory': 'inventory',
    '/sales': 'sales',
    '/finance': 'finance',
    '/payments': 'payments',
    '/fleet': 'fleet',
    '/hr': 'hr',
    '/reports': 'reports',
    '/issues': 'issues',
    '/discrepancies': 'discrepancies',
  };
  const DRIVER_NAVIGATION = [
    { name: 'Dashboard', href: '/driver', icon: Home, description: 'This month and my analytics' },
    // Round 4 Phase 9: own sidebar page -- three independent Check In/
    // Check Out controls (Driver/Sales/Field Work), not one shared
    // control for whoever is logged in.
    { name: 'Check In/Out', href: '/driver/attendance', icon: Clock, description: 'Driver and Sales Executive check-in/out' },
    { name: 'Trips', href: '/driver/trips', icon: Truck, description: 'Dispatch, sales, and closing out your trip' },
    { name: 'Sales', href: '/driver/sales', icon: BarChart3, description: 'Your sales and debtors' },
    { name: 'Issues', href: '/driver/issues', icon: MessageSquare, description: 'Report a problem' },
  ];
  const visibleNavigation = tier === 'driver'
    ? DRIVER_NAVIGATION
    : tier === 'investor'
    ? [{ name: 'Summary', href: '/investor', icon: Home, description: 'Daily performance summary' }]
    : tier === 'director'
    ? navigation
    : navigation.filter((item) => {
        if (DIRECTOR_ONLY.includes(item.href)) return false;
        const lockKey = MANAGER_LOCK_NAV[item.href];
        if (lockKey && isLocked(managerLocks, lockKey)) return false;
        return true;
      });

  // Round 4: the driver nav introduced the first real parent/child
  // route pair in this sidebar (/driver and /driver/trips etc.) -- a
  // plain prefix match would highlight "Dashboard" while actually on
  // "Trips" too, since '/driver/trips'.startsWith('/driver/'). Only
  // prefix-match when no sibling nav item is a more specific match.
  const isActive = (href: string) => {
    if (location.pathname === href) return true;
    if (!location.pathname.startsWith(href + '/')) return false;
    const moreSpecificSiblingMatches = visibleNavigation.some((item) => item.href !== href && item.href.startsWith(href + '/') && (location.pathname === item.href || location.pathname.startsWith(item.href + '/')));
    return !moreSpecificSiblingMatches;
  };

  const getNotificationIcon = (type: string) => {
    switch (type) {
      case 'alert': return <Bell className="h-4 w-4 text-red-500" />;
      case 'info': return <Bell className="h-4 w-4 text-blue-500" />;
      case 'success': return <Bell className="h-4 w-4 text-green-500" />;
      default: return <Bell className="h-4 w-4 text-gray-500 dark:text-gray-400" />;
    }
  };

  return (
    <div className="min-h-screen bg-slate-50 dark:bg-gray-950">
      {/* Mobile sidebar */}
      <div className={`fixed inset-0 z-50 lg:hidden ${sidebarOpen ? 'block' : 'hidden'}`}>
        <div className="fixed inset-0 bg-gray-600 bg-opacity-75" onClick={() => setSidebarOpen(false)} />
        <div className="fixed inset-y-0 left-0 flex w-80 flex-col bg-white dark:bg-gray-800 shadow-xl">
          <div className="flex h-16 items-center justify-between px-6 border-b border-gray-200 dark:border-gray-700">
            <div className="flex items-center">
              <div className="h-9 w-9 bg-gradient-to-br from-sky-800 to-cyan-700 rounded-xl flex items-center justify-center shadow-sm">
                <Droplets className="h-5 w-5 text-white" />
              </div>
              <span className="ml-3 text-lg font-semibold tracking-tight text-slate-900 dark:text-gray-100">MARA Water</span>
            </div>
            <button
              onClick={() => setSidebarOpen(false)}
              className="text-gray-400 dark:text-gray-500 hover:text-gray-600"
            >
              <X className="h-6 w-6" />
            </button>
          </div>
          <nav className="flex-1 space-y-1 px-3 py-4 overflow-y-auto">
            {tier === 'manager' && fieldworkMode && (
              <Link
                to="/driver/trips"
                onClick={() => setSidebarOpen(false)}
                className="mb-3 flex items-center justify-center gap-2 rounded-xl bg-amber-500 px-3 py-3 text-sm font-bold text-white shadow-sm hover:bg-amber-600"
              >
                <Truck className="h-5 w-5" /> Field trips
              </Link>
            )}
            {visibleNavigation.map((item) => {
              const Icon = item.icon;
              return (
                <Link
                  key={item.name}
                  to={item.href}
                  className={`group flex items-center px-3 py-3 text-sm font-medium rounded-xl transition-all duration-200 ${
                    isActive(item.href) 
                      ? 'bg-sky-50 text-sky-900 dark:bg-sky-950/50 dark:text-sky-100 shadow-sm' 
                      : 'text-slate-700 dark:text-gray-300 hover:bg-slate-100 dark:hover:bg-gray-700'
                  }`}
                  onClick={() => setSidebarOpen(false)}
                >
                  <Icon className={`mr-3 h-5 w-5 ${
                    isActive(item.href) ? 'text-sky-700 dark:text-sky-300' : 'text-slate-400 dark:text-gray-500 group-hover:text-slate-500'
                  }`} />
                  <div className="flex-1">
                    <div className="flex items-center justify-between">
                      <span>{item.name}</span>
                    </div>
                    <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">{item.description}</p>
                  </div>
                </Link>
              );
            })}
            {tier === 'manager' && (
              <button
                type="button"
                onClick={toggleFieldworkMode}
                className="mt-3 w-full rounded-xl border border-dashed border-gray-300 dark:border-gray-600 px-3 py-2 text-left text-xs text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700"
              >
                Fieldwork mode: <span className="font-semibold">{fieldworkMode ? 'On' : 'Off'}</span>
              </button>
            )}
          </nav>
        </div>
      </div>

      {/* Desktop sidebar */}
      <div className="hidden lg:fixed lg:inset-y-0 lg:flex lg:w-80 lg:flex-col">
        {/* Round 3 Phase 7: this wrapper is a flex-grow child of the fixed,
            viewport-bounded container above it, but without an explicit
            overflow it still gets the flexbox default min-height:auto --
            i.e. it grows to fit the nav's full content height and pushes
            past the bottom of the screen instead of respecting the fixed
            bound, so the nav's own overflow-y-auto below never had a
            constrained box to actually scroll within. overflow-hidden here
            forces this wrapper back down to the fixed parent's height,
            which is what makes the nav scroll internally instead. */}
        <div className="flex flex-col flex-grow overflow-hidden bg-white dark:bg-gray-900 border-r border-slate-200 dark:border-gray-800">
          <div className="flex h-16 items-center px-6 border-b border-slate-200 dark:border-gray-800">
            <div className="h-9 w-9 bg-gradient-to-br from-sky-800 to-cyan-700 rounded-xl flex items-center justify-center shadow-sm">
              <Droplets className="h-5 w-5 text-white" />
            </div>
            <span className="ml-3 text-lg font-semibold tracking-tight text-slate-900 dark:text-gray-100">MARA Water</span>
          </div>
          <nav className="flex-1 space-y-1 px-3 py-4 overflow-y-auto">
            {tier === 'manager' && fieldworkMode && (
              <Link
                to="/driver/trips"
                className="mb-3 flex items-center justify-center gap-2 rounded-xl bg-amber-500 px-3 py-3 text-sm font-bold text-white shadow-sm hover:bg-amber-600"
              >
                <Truck className="h-5 w-5" /> Field trips
              </Link>
            )}
            {visibleNavigation.map((item) => {
              const Icon = item.icon;
              return (
                <Link
                  key={item.name}
                  to={item.href}
                  className={`group flex items-center px-3 py-3 text-sm font-medium rounded-xl transition-all duration-200 ${
                    isActive(item.href) 
                      ? 'bg-sky-50 text-sky-900 dark:bg-sky-950/50 dark:text-sky-100 shadow-sm' 
                      : 'text-slate-700 dark:text-gray-300 hover:bg-slate-100 dark:hover:bg-gray-700'
                  }`}
                >
                  <Icon className={`mr-3 h-5 w-5 ${
                    isActive(item.href) ? 'text-sky-700 dark:text-sky-300' : 'text-slate-400 dark:text-gray-500 group-hover:text-slate-500'
                  }`} />
                  <div className="flex-1">
                    <div className="flex items-center justify-between">
                      <span>{item.name}</span>
                    </div>
                    <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">{item.description}</p>
                  </div>
                </Link>
              );
            })}
            {tier === 'manager' && (
              <button
                type="button"
                onClick={toggleFieldworkMode}
                className="mt-3 w-full rounded-xl border border-dashed border-gray-300 dark:border-gray-600 px-3 py-2 text-left text-xs text-gray-600 dark:text-gray-400 hover:bg-gray-50 dark:hover:bg-gray-700"
              >
                Fieldwork mode: <span className="font-semibold">{fieldworkMode ? 'On' : 'Off'}</span>
              </button>
            )}
          </nav>
          
          {/* Sidebar footer */}
          <div className="border-t border-gray-200 dark:border-gray-700 p-4">
            <div className="flex items-center space-x-3">
              <div className="h-8 w-8 bg-gradient-to-br from-sky-800 to-cyan-700 rounded-full flex items-center justify-center">
                <span className="text-white font-bold text-sm">
                  {user?.first_name?.charAt(0)}
                </span>
              </div>
              <div className="flex-1 min-w-0">
                <p className="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">
                  {user?.full_name}
                </p>
                <p className="text-xs text-gray-500 dark:text-gray-400 truncate">
                  {user?.role?.name}
                </p>
              </div>
            </div>
          </div>
        </div>
      </div>

      {/* Main content */}
      <div className="lg:pl-80">
        {/* Top bar */}
        <div className="sticky top-0 z-40 flex h-16 shrink-0 items-center gap-x-4 border-b border-slate-200/80 dark:border-gray-800 bg-white/90 dark:bg-gray-900/90 backdrop-blur-md px-4 sm:gap-x-6 sm:px-6 lg:px-8">
          <button
            type="button"
            className="-m-2.5 p-2.5 text-gray-700 dark:text-gray-300 lg:hidden"
            onClick={() => setSidebarOpen(true)}
          >
            <Menu className="h-6 w-6" />
          </button>

          <div className="flex flex-1 gap-x-4 self-stretch lg:gap-x-6">
            {/* Search -- Manager/Director only (/search is server-side
                gated the same way; a driver/investor typing here would
                just get a 403, so the box doesn't even show). */}
            {tier !== 'manager' && tier !== 'director' ? (
              <div className="flex-1" />
            ) : (
            <div className="relative flex flex-1 items-center" ref={searchBoxRef}>
              <div className="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
                {searchLoading ? (
                  <Loader2 className="h-5 w-5 text-gray-400 dark:text-gray-500 animate-spin" />
                ) : (
                  <Search className="h-5 w-5 text-gray-400 dark:text-gray-500" />
                )}
              </div>
              <input
                type="text"
                className="block h-full w-full border-0 py-0 pl-10 pr-0 text-gray-900 dark:text-gray-100 placeholder:text-gray-400 focus:ring-0 sm:text-sm"
                placeholder="Search customers, employees, orders, invoices, products, vehicles..."
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                onFocus={() => { if (searchResults.length > 0) setSearchOpen(true); }}
              />

              {searchOpen && (
                <div className="absolute left-0 right-0 top-full mt-2 max-h-96 overflow-y-auto bg-white dark:bg-gray-800 rounded-lg shadow-lg border border-gray-200 dark:border-gray-700 z-50">
                  {searchResults.length === 0 ? (
                    <div className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">
                      {searchLoading ? 'Searching…' : 'No matches'}
                    </div>
                  ) : (
                    searchResults.map((result, idx) => (
                      <button
                        key={`${result.type}-${idx}`}
                        onClick={() => goToSearchResult(result)}
                        className="w-full text-left px-4 py-2.5 hover:bg-gray-50 dark:hover:bg-gray-700 flex items-center justify-between border-b border-gray-100 last:border-b-0"
                      >
                        <div>
                          <p className="text-sm font-medium text-gray-900 dark:text-gray-100">{result.label}</p>
                          <p className="text-xs text-gray-500 dark:text-gray-400">{result.sublabel}</p>
                        </div>
                        <span className="text-xs uppercase tracking-wide text-gray-400 dark:text-gray-500">{result.type}</span>
                      </button>
                    ))
                  )}
                </div>
              )}
            </div>
            )}

            {/* Right side */}
            <div className="flex items-center gap-x-4 lg:gap-x-6">
              {/* Round 2 Phase 2: dark mode toggle */}
              <button
                onClick={toggleTheme}
                className="p-2 text-gray-400 dark:text-gray-500 hover:text-gray-500"
                title={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}
              >
                {theme === 'dark' ? <Sun className="h-6 w-6" /> : <Moon className="h-6 w-6" />}
              </button>

              {/* Notifications */}
              <div className="relative">
                <button
                  onClick={() => setNotificationsOpen(!notificationsOpen)}
                  className="p-2 text-gray-400 dark:text-gray-500 hover:text-gray-500 relative"
                >
                  <Bell className="h-6 w-6" />
                  {notifications.filter(n => !n.read).length > 0 && (
                    <span className="absolute -top-1 -right-1 h-4 w-4 bg-red-500 rounded-full flex items-center justify-center">
                      <span className="text-xs text-white font-medium">
                        {notifications.filter(n => !n.read).length}
                      </span>
                    </span>
                  )}
                </button>

                {notificationsOpen && (
                  <div className="absolute right-0 mt-2 w-80 bg-white dark:bg-gray-800 rounded-lg shadow-lg py-1 z-50 border border-gray-200 dark:border-gray-700">
                    <div className="px-4 py-2 border-b border-gray-200 dark:border-gray-700">
                      <h3 className="text-sm font-medium text-gray-900 dark:text-gray-100">Notifications</h3>
                    </div>
                    <div className="max-h-64 overflow-y-auto">
                      {notifications.length === 0 ? (
                        <p className="px-4 py-3 text-sm text-gray-500 dark:text-gray-400">No notifications</p>
                      ) : (
                        notifications.map((notification) => (
                          <div key={notification.id} className={`px-4 py-3 hover:bg-gray-50 dark:hover:bg-gray-700 ${!notification.read ? 'bg-blue-50' : ''}`}>
                            <div className="flex items-start">
                              {getNotificationIcon(notification.type)}
                              <div className="ml-3 flex-1">
                                <p className="text-sm text-gray-900 dark:text-gray-100">{notification.message}</p>
                                <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">{notification.time}</p>
                              </div>
                            </div>
                          </div>
                        ))
                      )}
                    </div>
                    {notifications.some(n => !n.read) && (
                      <div className="px-4 py-2 border-t border-gray-200 dark:border-gray-700">
                        <button
                          onClick={markAllNotificationsRead}
                          className="text-sm text-blue-600 hover:text-blue-800 font-medium"
                        >
                          Mark all as read
                        </button>
                      </div>
                    )}
                  </div>
                )}
              </div>

              {/* User menu */}
              <div className="relative">
                <button
                  onClick={() => setUserMenuOpen(!userMenuOpen)}
                  className="flex items-center gap-x-3 text-sm font-medium text-gray-900 dark:text-gray-100 hover:text-gray-700 dark:hover:text-gray-200"
                >
                  <div className="h-8 w-8 bg-gradient-to-br from-sky-800 to-cyan-700 rounded-full flex items-center justify-center">
                    <span className="text-white font-bold text-sm">
                      {user?.first_name?.charAt(0)}
                    </span>
                  </div>
                  <span className="hidden lg:block">{user?.first_name}</span>
                  <ChevronDown className="h-4 w-4" />
                </button>

                {userMenuOpen && (
                  <div className="absolute right-0 mt-2 w-56 bg-white dark:bg-gray-800 rounded-lg shadow-lg py-1 z-50 border border-gray-200 dark:border-gray-700">
                    <div className="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                      <div className="font-medium text-gray-900 dark:text-gray-100">{user?.full_name}</div>
                      <div className="text-sm text-gray-500 dark:text-gray-400">{user?.email}</div>
                      <div className="text-xs text-gray-400 dark:text-gray-500 mt-1">
                        {user?.role?.name}{user?.role && user?.department ? ' • ' : ''}{user?.department?.name}
                      </div>
                    </div>
                    <div className="py-1">
                      <button
                        onClick={() => { setUserMenuOpen(false); navigate('/settings?tab=profile'); }}
                        className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 flex items-center"
                      >
                        <User className="mr-2 h-4 w-4" />
                        Profile
                      </button>
                      <button
                        onClick={() => { setUserMenuOpen(false); navigate('/settings'); }}
                        className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 flex items-center"
                      >
                        <Settings className="mr-2 h-4 w-4" />
                        Settings
                      </button>
                    </div>
                    <div className="border-t border-gray-200 dark:border-gray-700 py-1">
                      <button
                        onClick={logout}
                        className="w-full text-left px-4 py-2 text-sm text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-700 flex items-center"
                      >
                        <LogOut className="mr-2 h-4 w-4" />
                        Sign out
                      </button>
                    </div>
                  </div>
                )}
              </div>
            </div>
          </div>
        </div>

        {/* Page content */}
        <main className="py-6 sm:py-8">
          <div className="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <ErrorBoundary>{children}</ErrorBoundary>
          </div>
        </main>
      </div>
    </div>
  );
};

export default Layout;
