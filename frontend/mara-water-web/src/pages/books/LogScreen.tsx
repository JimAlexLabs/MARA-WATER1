import React from 'react';
import TransactionLogsDownload from '../../components/TransactionLogsDownload';

/**
 * POS Log screen — money-trail downloads while Books journals/RecordsTab are still WIP.
 */
const LogScreen: React.FC = () => (
  <div className="space-y-4 p-4">
    <div>
      <h1 className="text-xl font-semibold text-gray-900 dark:text-gray-100">Log</h1>
      <p className="mt-1 text-sm text-gray-600 dark:text-gray-300">
        Dated transaction log, paybill, and expenses downloads. Journal browse stays on the POS workbench for now.
      </p>
    </div>
    <TransactionLogsDownload />
  </div>
);

export default LogScreen;
