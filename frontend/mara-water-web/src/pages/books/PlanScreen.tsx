import React from 'react';
import TransactionLogsDownload from '../../components/TransactionLogsDownload';

/**
 * POS Plan screen — money-trail downloads while Books shell is still being perfected.
 * Full /books APIs and SettingsTab stay local until that work is ready.
 */
const PlanScreen: React.FC = () => (
  <div className="space-y-4 p-4">
    <div>
      <h1 className="text-xl font-semibold text-gray-900 dark:text-gray-100">Plan</h1>
      <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">
        Money trail from ops start. Full books Plan figures stay on the POS workbench until that shell is ready.
      </p>
    </div>
    <TransactionLogsDownload />
  </div>
);

export default PlanScreen;
