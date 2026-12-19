import React from 'react';
import { NavLink, useLocation } from 'react-router-dom';
import { useAuth } from '../../contexts/AuthContext';
import './director.css';

const NAV = [
  { to: '/books/today', label: 'Today', hint: 'Checks and alerts', also: ['/books/analytics', '/books/overview', '/books/issues', '/books/discrepancies'] },
  { to: '/books/sell', label: 'Sell', hint: 'Point of sale', also: ['/books/sales', '/books/debts', '/books/payments', '/books/pricing', '/books/refills', '/books/customers'] },
  { to: '/books/stock', label: 'Stock', hint: 'Bales in and out', also: ['/books/production', '/books/qa', '/books/inventory', '/books/fleet'] },
  { to: '/books/books', label: 'Books', hint: 'Expenses and statements', also: ['/books/finance', '/books/reports'] },
  { to: '/books/people', label: 'People', hint: 'Staff and payroll', also: ['/books/hr'] },
  { to: '/books/plan', label: 'Plan', hint: 'What we owe, what next', also: ['/books/planning', '/books/operations'] },
  { to: '/books/log', label: 'Log', hint: 'Every change, kept', also: [] as string[] },
];

const SUB: Record<string, { to: string; label: string }[]> = {
  '/books/today': [
    { to: '/books/today', label: 'Checks' },
    { to: '/books/overview', label: 'Dashboard' },
    { to: '/books/analytics', label: 'Analytics' },
    { to: '/books/issues', label: 'Issues' },
    { to: '/books/discrepancies', label: 'Discrepancies' },
  ],
  '/books/sell': [
    { to: '/books/sell', label: 'Match payments' },
    { to: '/books/sales', label: 'Sales' },
    { to: '/books/debts', label: 'Debt sales' },
    { to: '/books/payments', label: 'M-Pesa STK' },
    { to: '/books/pricing', label: 'Pricing' },
    { to: '/books/refills', label: 'Refills' },
  ],
  '/books/stock': [
    { to: '/books/stock', label: 'Bales and deliveries' },
    { to: '/books/production', label: 'Production' },
    { to: '/books/qa', label: 'QA' },
    { to: '/books/inventory', label: 'Inventory and low stock' },
    { to: '/books/fleet', label: 'Fleet and fuel' },
  ],
  '/books/books': [
    { to: '/books/books', label: 'Statements' },
    { to: '/books/finance', label: 'Finance, petty cash, invoices' },
    { to: '/books/reports', label: 'Reports' },
  ],
  '/books/people': [
    { to: '/books/people', label: 'Staff' },
    { to: '/books/hr', label: 'HR, attendance, payroll, contracts' },
  ],
  '/books/plan': [
    { to: '/books/plan', label: 'What we owe' },
    { to: '/books/planning', label: 'Planning' },
    { to: '/books/operations', label: 'Operations' },
  ],
  '/books/log': [
    { to: '/books/log', label: 'Every change' },
  ],
};

const areaFor = (path: string) => {
  if (path.startsWith('/books/users') || path.startsWith('/books/settings')) return '';
  return NAV.find((item) => path === item.to || path.startsWith(item.to + '/') || item.also.some((extra) => path === extra || path.startsWith(extra + '/')))?.to || '/books/today';
};

const isDemo = process.env.REACT_APP_DEMO === '1' || (process.env.REACT_APP_API_URL || '').includes('-demo');

const DirectorShell: React.FC<{ children: React.ReactNode }> = ({ children }) => {
  const { user, logout } = useAuth();
  const path = useLocation().pathname;
  const area = areaFor(path);
  const links = SUB[area] || [];
  const date = new Date().toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Africa/Nairobi' });
  return (
    <div className="v47">
      <header className="top">
        <div className="brand">
          <span className="mark">A</span>
          <div><strong>AFRIGIG PAYHUB</strong><small>Mara Water · v4.7</small></div>
        </div>
        <div className="top-right">
          {isDemo && <span className="demo">Demo copy. Live is unchanged.</span>}
          <span>{date}</span>
          <span className="role">{user?.first_name || 'Director'}</span>
          <button type="button" className="signout" onClick={logout}>Sign out</button>
        </div>
      </header>
      <nav className="nav">
        {NAV.map((item) => (
          <NavLink key={item.to} to={item.to} className={() => (area === item.to ? 'active' : '')}>
            <b>{item.label}</b>
            <small>{item.hint}</small>
          </NavLink>
        ))}
        <div className="adminlinks">
          <NavLink to="/books/users">Users</NavLink>
          <NavLink to="/books/settings">Settings</NavLink>
        </div>
      </nav>
      <main>
        {links.length > 1 && (
          <div className="subnav">
            {links.map((link) => (
              <NavLink key={link.to} to={link.to} className={() => (path === link.to || path.startsWith(link.to + '/') ? 'on' : '')}>{link.label}</NavLink>
            ))}
          </div>
        )}
        {children}
      </main>
    </div>
  );
};

export default DirectorShell;
