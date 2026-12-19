import React, { Suspense, lazy } from 'react';
import { BrowserRouter as Router, Routes, Route, Navigate, useLocation, useParams } from 'react-router-dom';
import { Toaster } from 'react-hot-toast';
import LoginPage from './pages/LoginPage';
import DashboardPage from './pages/DashboardPage';
import Layout from './components/Layout';
import OpsPinGate from './components/OpsPinGate';
import { AuthProvider, useAuth } from './contexts/AuthContext';
import './index.css';

// Round 2 Phase 0: these used to be static imports, so every login/page
// load shipped all 10 pages' code in one ~930KB bundle regardless of
// which page the user actually wanted. Lazy-loading means a page's code
// only downloads the first time it's visited. Login and Dashboard stay
// eager -- they're what everyone hits first, so there's nothing to save
// by deferring them, and it avoids a loading flash on the most common path.
const OperationsPage = lazy(() => import('./pages/OperationsPage'));
const DirectorPlanningPage = lazy(() => import('./pages/DirectorPlanningPage'));
const AnalyticsPage = lazy(() => import('./pages/AnalyticsPage'));
const PricingPage = lazy(() => import('./pages/PricingPage'));
const DriverPage = lazy(() => import('./pages/DriverPage'));
const DriverAttendancePage = lazy(() => import('./pages/DriverAttendancePage'));
const DriverTripsPage = lazy(() => import('./pages/DriverTripsPage'));
const DriverLogSalePage = lazy(() => import('./pages/DriverLogSalePage'));
const DriverSalesPage = lazy(() => import('./pages/DriverSalesPage'));
const DriverIssuesPage = lazy(() => import('./pages/DriverIssuesPage'));
const InvestorPage = lazy(() => import('./pages/InvestorPage'));
const QAPage = lazy(() => import('./pages/QAPage'));
const ProductionPage = lazy(() => import('./pages/ProductionPage'));
const InventoryPage = lazy(() => import('./pages/InventoryPage'));
const SalesPage = lazy(() => import('./pages/SalesPage'));
const DebtSalesPage = lazy(() => import('./pages/DebtSalesPage'));
const RefillsPage = lazy(() => import('./pages/RefillsPage'));
const CustomerDetailPage = lazy(() => import('./pages/CustomerDetailPage'));
const FinancePage = lazy(() => import('./pages/FinancePage'));
const MpesaPaymentsPage = lazy(() => import('./pages/MpesaPaymentsPage'));
const FleetPage = lazy(() => import('./pages/FleetPage'));
const HRPage = lazy(() => import('./pages/HRPage'));
const ReportsPage = lazy(() => import('./pages/ReportsPage'));
const IssuesPage = lazy(() => import('./pages/IssuesPage'));
const DiscrepanciesPage = lazy(() => import('./pages/DiscrepanciesPage'));
const SettingsPage = lazy(() => import('./pages/SettingsPage'));
const UsersPage = lazy(() => import('./pages/UsersPage'));
const BooksPage = lazy(() => import('./pages/books/BooksPage'));

const PageLoading: React.FC = () => (
  <div className="min-h-[60vh] flex items-center justify-center">
    <div className="animate-spin rounded-full h-10 w-10 border-b-2 border-blue-600"></div>
  </div>
);

// Round 2 Phase 11: "each login should land the user on the dashboard
// appropriate to their role" -- also used to bounce a tier away from a
// route it can't use, and as the catch-all/root redirect target.
const homeRouteFor = (tier?: string | null): string => {
  if (tier === 'driver') return '/driver';
  if (tier === 'investor') return '/investor';
  if (tier === 'director') return '/books';
  return '/dashboard';
};

// Protected Route Component. `tiers`, when given, restricts the route to
// those access tiers -- this is a UX convenience (redirect to the user's
// own home instead of a page that will just 403 every request); the
// real enforcement is server-side (EnsureAccessTier), not this.
const ProtectedRoute: React.FC<{ children: React.ReactNode; tiers?: string[] }> = ({ children, tiers }) => {
  const { user, loading } = useAuth();

  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-gray-50">
        <div className="text-center">
          <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-blue-600 mx-auto"></div>
          <p className="mt-4 text-gray-600">Loading...</p>
        </div>
      </div>
    );
  }

  if (!user) return <Navigate to="/login" replace />;

  if (tiers && !tiers.includes(user.role?.access_tier || '')) {
    return <Navigate to={homeRouteFor(user.role?.access_tier)} replace />;
  }

  return <>{children}</>;
};

// Public Route Component (redirects to dashboard if already logged in)
const PublicRoute: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user, loading } = useAuth();
  
  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-gray-50">
        <div className="text-center">
          <div className="animate-spin rounded-full h-12 w-12 border-b-2 border-blue-600 mx-auto"></div>
          <p className="mt-4 text-gray-600">Loading...</p>
        </div>
      </div>
    );
  }
  
  return user ? <Navigate to={homeRouteFor(user.role?.access_tier)} replace /> : <>{children}</>;
};

// "/" and any unmatched path -- send a logged-in user to their own tier's
// home, or an anonymous visitor to login.
// The director's working pages now open inside the v4.7 shell. Old bookmarks
// and in-page links still use the previous paths, so a director is sent on
// to the matching screen and keeps the query string, for example ?tab=orders.
const DirectorScreen: React.FC<{ to: string; children: React.ReactNode }> = ({ to, children }) => {
  const { user } = useAuth();
  const location = useLocation();
  if (user?.role?.access_tier === 'director') {
    return <Navigate to={`${to}${location.search}`} replace />;
  }
  return <>{children}</>;
};

const DirectorCustomerGate: React.FC = () => {
  const { user } = useAuth();
  const { id } = useParams();
  if (user?.role?.access_tier === 'director') {
    return <Navigate to={`/books/customers/${id}`} replace />;
  }
  return (
    <Layout>
      <CustomerDetailPage />
    </Layout>
  );
};

const HomeRedirect: React.FC = () => {
  const { user, loading } = useAuth();
  if (loading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-gray-50">
        <div className="animate-spin rounded-full h-10 w-10 border-b-2 border-blue-600" />
      </div>
    );
  }
  return <Navigate to={user ? homeRouteFor(user.role?.access_tier) : '/login'} replace />;
};

function App() {
  return (
    <AuthProvider>
      <Router>
        <div className="App">
          <Toaster 
            position="top-right"
            toastOptions={{
              duration: 4000,
              style: {
                background: '#363636',
                color: '#fff',
              },
            }}
          />
          
          <Suspense fallback={<PageLoading />}>
          <Routes>
            {/* Public Routes */}
            <Route path="/login" element={
              <PublicRoute>
                <LoginPage />
              </PublicRoute>
            } />
            
            {/* Protected Routes -- Round 2 Phase 11: each gated to the
                access tiers the spec grants it. The `tiers` prop is a UX
                convenience (redirect to the user's own home instead of a
                page that will just 403); the real enforcement is
                server-side (EnsureAccessTier). */}
            <Route path="/dashboard" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/overview">
                  <Layout>
                    <DashboardPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            <Route path="/books/*" element={
              <ProtectedRoute tiers={['director']}>
                <BooksPage />
              </ProtectedRoute>
            } />

            <Route path="/operations" element={
              <ProtectedRoute tiers={['director']}>
                <Navigate to="/books/operations" replace />
              </ProtectedRoute>
            } />
            <Route path="/operations/planning" element={
              <ProtectedRoute tiers={['director']}>
                <Navigate to="/books/planning" replace />
              </ProtectedRoute>
            } />

            {/* A driver's (and, Round 4 Phase 9, Sales/Field Work's --
                same access tier) own dashboard -- now proper sidebar-
                navigable sub-pages instead of one long single page. */}
            <Route path="/driver" element={
              <ProtectedRoute tiers={['driver']}>
                <Layout>
                  <DriverPage />
                </Layout>
              </ProtectedRoute>
            } />
            <Route path="/driver/attendance" element={
              <ProtectedRoute tiers={['driver']}>
                <Layout>
                  <DriverAttendancePage />
                </Layout>
              </ProtectedRoute>
            } />
            <Route path="/driver/trips" element={
              <ProtectedRoute tiers={['driver']}>
                <Layout>
                  <DriverTripsPage />
                </Layout>
              </ProtectedRoute>
            } />
            {/* Round 4 Phase 0/4 follow-up: "Log a Sale" is its own
                standalone page, connected to but separate from Trips --
                only reachable via the button on the active in_transit
                trip, not a persistent sidebar item. */}
            <Route path="/driver/trips/log-sale" element={
              <ProtectedRoute tiers={['driver']}>
                <Layout>
                  <DriverLogSalePage />
                </Layout>
              </ProtectedRoute>
            } />
            <Route path="/driver/sales" element={
              <ProtectedRoute tiers={['driver']}>
                <Layout>
                  <DriverSalesPage />
                </Layout>
              </ProtectedRoute>
            } />
            <Route path="/driver/issues" element={
              <ProtectedRoute tiers={['driver']}>
                <Layout>
                  <DriverIssuesPage />
                </Layout>
              </ProtectedRoute>
            } />

            {/* Investor's own deliberately limited, read-only summary. */}
            <Route path="/investor" element={
              <ProtectedRoute tiers={['investor']}>
                <Layout>
                  <InvestorPage />
                </Layout>
              </ProtectedRoute>
            } />

            {/* Analytics Routes */}
            <Route path="/analytics" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/analytics">
                  <Layout>
                    <AnalyticsPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Products & Prices Routes */}
            <Route path="/pricing" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/pricing">
                  <Layout>
                    <PricingPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* QA & Production Routes */}
            <Route path="/qa" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/qa">
                  <Layout>
                    <QAPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            <Route path="/production" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/production">
                  <Layout>
                    <ProductionPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Inventory Routes */}
            <Route path="/inventory" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/inventory">
                  <Layout>
                    <InventoryPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Sales Routes */}
            <Route path="/sales" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/sales">
                  <Layout>
                    <SalesPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            <Route path="/debts" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/debts">
                  <Layout>
                    <DebtSalesPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            <Route path="/refills" element={
              <ProtectedRoute tiers={['director']}>
                <Navigate to="/books/refills" replace />
              </ProtectedRoute>
            } />

            {/* Round 3 Phase 3: Customer Detail ("keeping an account with
                our customer") -- Manager/Director only, same tier as the
                rest of the Sales/Customers module and the Debtors
                Ledger/Finance data it surfaces. */}
            <Route path="/customers/:id" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorCustomerGate />
              </ProtectedRoute>
            } />

            {/* Finance Routes */}
            <Route path="/finance" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/finance">
                  <Layout>
                    <FinancePage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />
            <Route path="/payments" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/payments">
                  <Layout>
                    <MpesaPaymentsPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Fleet Routes -- Manager/Director's fleet-wide tool; a
                driver's own trip logging lives at /driver instead. */}
            <Route path="/fleet" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/fleet">
                  <Layout>
                    <FleetPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* HR Routes */}
            <Route path="/hr" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/hr">
                  <Layout>
                    <HRPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Reports Routes */}
            <Route path="/reports" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/reports">
                  <Layout>
                    <ReportsPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Round 3 Phase 5: Issues inbox (Manager/Director side --
                Driver's own report/reply UI lives inline on /driver) */}
            <Route path="/issues" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/issues">
                  <Layout>
                    <IssuesPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Round 4 Phase 6: Discrepancies page -- Manager/Director
                only, never reachable from the Driver dashboard. */}
            <Route path="/discrepancies" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/discrepancies">
                  <Layout>
                    <DiscrepanciesPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Round 6 Phase B5: M-Pesa Payments monitoring -- Manager/
                Director only. */}
            <Route path="/mpesa-payments" element={
              <ProtectedRoute tiers={['manager', 'director']}>
                <DirectorScreen to="/books/payments">
                  <Layout>
                    <MpesaPaymentsPage />
                  </Layout>
                </DirectorScreen>
              </ProtectedRoute>
            } />

            {/* Settings Routes -- Director only, per the spec's own
                suggested default. */}
            <Route path="/settings" element={
              <ProtectedRoute tiers={['director']}>
                <Navigate to="/books/settings" replace />
              </ProtectedRoute>
            } />

            {/* Users Routes -- user management/role assignment, Director only. */}
            <Route path="/users" element={
              <ProtectedRoute tiers={['director']}>
                <Navigate to="/books/users" replace />
              </ProtectedRoute>
            } />

            {/* Default redirect -- each tier's own landing page. */}
            <Route path="/" element={<HomeRedirect />} />

            {/* Catch all route */}
            <Route path="*" element={<HomeRedirect />} />
          </Routes>
          </Suspense>
        </div>
      </Router>
    </AuthProvider>
  );
}

export default App;
