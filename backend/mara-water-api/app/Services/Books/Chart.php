<?php

namespace App\Services\Books;

/**
 * v4.7 chart of accounts (IFRS for SMEs headings). Codes match the existing
 * chart_of_accounts where the meaning is the same.
 */
final class Chart
{
    public const ACCOUNTS = [
        ['code' => '1000', 'name' => 'I&M Bank (COGS float)', 'type' => 'asset', 'group' => 'Cash and bank'],
        ['code' => '1001', 'name' => 'M-Pesa Paybill 4321343', 'type' => 'asset', 'group' => 'Cash and bank'],
        ['code' => '1010', 'name' => 'Cash on hand', 'type' => 'asset', 'group' => 'Cash and bank'],
        ['code' => '1100', 'name' => 'Trade receivables (customers owe)', 'type' => 'asset', 'group' => 'Trade receivables'],
        ['code' => '1200', 'name' => 'Raw materials and packaging', 'type' => 'asset', 'group' => 'Inventories'],
        ['code' => '1210', 'name' => 'Finished bales', 'type' => 'asset', 'group' => 'Inventories'],
        ['code' => '1510', 'name' => 'Plant and machinery', 'type' => 'asset', 'group' => 'Property, plant and equipment'],
        ['code' => '1520', 'name' => 'Office equipment and phones', 'type' => 'asset', 'group' => 'Property, plant and equipment'],
        ['code' => '2000', 'name' => 'Trade payables (we owe suppliers)', 'type' => 'liability', 'group' => 'Trade and other payables'],
        ['code' => '2100', 'name' => 'Accrued expenses and wages owed', 'type' => 'liability', 'group' => 'Trade and other payables'],
        ['code' => '2150', 'name' => 'PAYE, NSSF, SHIF and housing levy due', 'type' => 'liability', 'group' => 'Trade and other payables'],
        ['code' => '2300', 'name' => 'Director loan account', 'type' => 'liability', 'group' => 'Loans'],
        ['code' => '2310', 'name' => 'Loans from Derrick and Diana', 'type' => 'liability', 'group' => 'Loans'],
        ['code' => '2400', 'name' => 'Unallocated receipts (suspense)', 'type' => 'liability', 'group' => 'Suspense'],
        ['code' => '3000', 'name' => "Owners' capital", 'type' => 'equity', 'group' => 'Equity'],
        ['code' => '3100', 'name' => 'Retained earnings', 'type' => 'equity', 'group' => 'Equity'],
        ['code' => '4000', 'name' => 'Revenue, bottled water', 'type' => 'income', 'group' => 'Revenue'],
        ['code' => '4100', 'name' => 'Other income', 'type' => 'income', 'group' => 'Revenue'],
        ['code' => '5100', 'name' => 'Cost of bales sold (bottles, caps, labels, wrappers, transport in)', 'type' => 'cos', 'group' => 'Cost of sales'],
        ['code' => '5130', 'name' => 'Production wages', 'type' => 'cos', 'group' => 'Cost of sales'],
        ['code' => '5150', 'name' => 'Stock count differences', 'type' => 'cos', 'group' => 'Cost of sales'],
        ['code' => '5000', 'name' => 'Salaries and wages', 'type' => 'expense', 'group' => 'Staff costs'],
        ['code' => '5010', 'name' => 'Employer NSSF and housing levy', 'type' => 'expense', 'group' => 'Staff costs'],
        ['code' => '5200', 'name' => 'Fuel and vehicle running', 'type' => 'expense', 'group' => 'Distribution'],
        ['code' => '5400', 'name' => 'Advertising and field marketing', 'type' => 'expense', 'group' => 'Distribution'],
        ['code' => '5310', 'name' => 'Electricity (tokens)', 'type' => 'expense', 'group' => 'Utilities'],
        ['code' => '5330', 'name' => 'Phone, internet and software', 'type' => 'expense', 'group' => 'Administration'],
        ['code' => '5410', 'name' => 'Bank and M-Pesa charges', 'type' => 'expense', 'group' => 'Administration'],
        ['code' => '5420', 'name' => 'Office supplies and printing', 'type' => 'expense', 'group' => 'Administration'],
        ['code' => '5430', 'name' => 'Repairs and maintenance', 'type' => 'expense', 'group' => 'Administration'],
        ['code' => '5440', 'name' => 'Licences, inspections and fines', 'type' => 'expense', 'group' => 'Administration'],
        ['code' => '5900', 'name' => 'Other expenses', 'type' => 'expense', 'group' => 'Administration'],
    ];

    /** Cash accounts used by the direct-method cash flow. */
    public const CASH = ['1000', '1001', '1010'];

    /** Keyword rules for expense lines, first match wins. */
    private const RULES = [
        ['/pet bottle|bottles|top cap|bailing|baling|wrapper/i', '1200'],
        ['/phone/i', '1520', '/internet|minute/i'],
        ['/fuel|driver trip/i', '5200'],
        ['/token/i', '5310'],
        ['/production wage|production ladies|production lady/i', '5130'],
        ['/salar|advance|wage|cleaning/i', '5000'],
        ['/repair|windscreen|shadey|plumbing|wiring|service payments|electrical|shock/i', '5430'],
        ['/ntsa|inspection|police|fine|parking/i', '5440'],
        ['/charges/i', '5410'],
        ['/internet|minute|cusor|cursor|railway/i', '5330'],
        ['/advert|merch|sticker|survey|fieldwork/i', '5400'],
        ['/print|toner|paper|charger|parcel/i', '5420'],
    ];

    public static function classify(string $text): string
    {
        foreach (self::RULES as $rule) {
            if (preg_match($rule[0], $text) && ! (isset($rule[2]) && preg_match($rule[2], $text))) {
                return $rule[1];
            }
        }

        return '5900';
    }

    public static function find(string $code): ?array
    {
        foreach (self::ACCOUNTS as $account) {
            if ($account['code'] === $code) {
                return $account;
            }
        }

        return null;
    }

    public static function name(string $code): string
    {
        return self::find($code)['name'] ?? $code;
    }

    public static function type(string $code): ?string
    {
        return self::find($code)['type'] ?? null;
    }

    public static function exists(string $code): bool
    {
        return self::find($code) !== null;
    }

    /** Accounts a director can charge an expense or a withdrawal to. */
    public static function spendable(): array
    {
        return array_values(array_filter(self::ACCOUNTS, fn ($a) => in_array($a['type'], ['expense', 'cos'], true)
            || in_array($a['code'], ['1200', '1510', '1520', '1000', '2000', '2100', '2310'], true)));
    }
}
