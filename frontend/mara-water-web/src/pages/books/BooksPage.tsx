import React, { Suspense, lazy } from 'react';
import { Navigate, Route, Routes } from 'react-router-dom';
import OpsPinGate from '../../components/OpsPinGate';
import DirectorShell from './DirectorShell';
import TodayTab from './TodayTab';
import SellScreen from './SellScreen';
import StockScreen from './StockScreen';
import BooksTab from './BooksTab';
import PeopleScreen from './PeopleScreen';
import PlanScreen from './PlanScreen';
import LogScreen from './LogScreen';

const DashboardPage = lazy(() => import('../DashboardPage'));
const AnalyticsPage = lazy(() => import('../AnalyticsPage'));
const IssuesPage = lazy(() => import('../IssuesPage'));
const DiscrepanciesPage = lazy(() => import('../DiscrepanciesPage'));
const SalesPage = lazy(() => import('../SalesPage'));
const DebtSalesPage = lazy(() => import('../DebtSalesPage'));
const MpesaPaymentsPage = lazy(() => import('../MpesaPaymentsPage'));
const PricingPage = lazy(() => import('../PricingPage'));
const RefillsPage = lazy(() => import('../RefillsPage'));
const ProductionPage = lazy(() => import('../ProductionPage'));
const QAPage = lazy(() => import('../QAPage'));
const InventoryPage = lazy(() => import('../InventoryPage'));
const FleetPage = lazy(() => import('../FleetPage'));
const FinancePage = lazy(() => import('../FinancePage'));
const ReportsPage = lazy(() => import('../ReportsPage'));
const HRPage = lazy(() => import('../HRPage'));
const DirectorPlanningPage = lazy(() => import('../DirectorPlanningPage'));
const OperationsPage = lazy(() => import('../OperationsPage'));
const UsersPage = lazy(() => import('../UsersPage'));
const SettingsPage = lazy(() => import('../SettingsPage'));
const CustomerDetailPage = lazy(() => import('../CustomerDetailPage'));

const PageLoading: React.FC = () => <p className="muted">Loading this page…</p>;

const BooksPage: React.FC = () => (
  <DirectorShell>
    <Suspense fallback={<PageLoading />}>
      <Routes>
        <Route index element={<Navigate to="today" replace />} />
        <Route path="today" element={<TodayTab />} />
        <Route path="overview" element={<DashboardPage />} />
        <Route path="analytics" element={<AnalyticsPage />} />
        <Route path="issues" element={<IssuesPage />} />
        <Route path="discrepancies" element={<DiscrepanciesPage />} />
        <Route path="sell" element={<SellScreen />} />
        <Route path="sales" element={<SalesPage />} />
        <Route path="debts" element={<DebtSalesPage />} />
        <Route path="payments" element={<MpesaPaymentsPage />} />
        <Route path="pricing" element={<PricingPage />} />
        <Route path="refills" element={<RefillsPage />} />
        <Route path="stock" element={<StockScreen />} />
        <Route path="production" element={<ProductionPage />} />
        <Route path="qa" element={<QAPage />} />
        <Route path="inventory" element={<InventoryPage />} />
        <Route path="fleet" element={<FleetPage />} />
        <Route path="books/*" element={<BooksTab />} />
        <Route path="finance" element={<FinancePage />} />
        <Route path="reports" element={<ReportsPage />} />
        <Route path="people" element={<PeopleScreen />} />
        <Route path="hr" element={<HRPage />} />
        <Route path="plan" element={<PlanScreen />} />
        <Route path="planning" element={<OpsPinGate><DirectorPlanningPage /></OpsPinGate>} />
        <Route path="operations" element={<OpsPinGate><OperationsPage /></OpsPinGate>} />
        <Route path="log" element={<LogScreen />} />
        <Route path="users" element={<UsersPage />} />
        <Route path="settings" element={<SettingsPage />} />
        <Route path="customers/:id" element={<CustomerDetailPage />} />
        <Route path="paybill" element={<Navigate to="/books/books/paybill" replace />} />
        <Route path="lots" element={<Navigate to="/books/stock" replace />} />
        <Route path="records" element={<Navigate to="/books/log" replace />} />
        <Route path="*" element={<Navigate to="today" replace />} />
      </Routes>
    </Suspense>
  </DirectorShell>
);

export default BooksPage;
