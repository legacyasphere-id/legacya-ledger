<?php

namespace App\Services\Ledger;

class IfrsCoaCatalog
{
    /**
     * International IFRS / SME English Chart of Accounts (1xxx to 6xxx).
     * Uses canonical 4-digit codes aligned with PSAK so cross-project stream connectors,
     * invoicing, cash flow, and AI categorization operate seamlessly across standards.
     *
     * @return array<int, array{code: string, name: string, type: string, normal_balance: string, is_system: bool}>
     */
    public static function starterAccounts(): array
    {
        return [
            // 1xxx Assets
            ['code' => '1101', 'name' => 'Petty Cash & Cash on Hand', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1102', 'name' => 'Operating Bank & Digital Settlement', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1103', 'name' => 'Trade Receivables', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1104', 'name' => 'Merchandise Inventory', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1105', 'name' => 'Recoverable Input VAT / GST', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1201', 'name' => 'Property, Plant & Equipment', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '1202', 'name' => 'Accumulated Depreciation - Equipment', 'type' => 'asset', 'normal_balance' => 'credit', 'is_system' => false],

            // 2xxx Liabilities
            ['code' => '2101', 'name' => 'Trade Payables', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2102', 'name' => 'Output VAT / Sales Tax Payable', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2103', 'name' => 'Withholding & Payroll Tax Payable', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2104', 'name' => 'Deferred Revenue / Unearned Income', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => false],

            // 3xxx Equity
            ['code' => '3101', 'name' => 'Share Capital / Paid-In Capital', 'type' => 'equity', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '3102', 'name' => 'Retained Earnings', 'type' => 'equity', 'normal_balance' => 'credit', 'is_system' => true],

            // 4xxx Revenue
            ['code' => '4101', 'name' => 'Sales Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '4102', 'name' => 'Sales Discounts & Returns', 'type' => 'revenue', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '4201', 'name' => 'Other Operating Income', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_system' => false],

            // 5xxx Cost of Sales
            ['code' => '5101', 'name' => 'Cost of Goods Sold (COGS)', 'type' => 'cogs', 'normal_balance' => 'debit', 'is_system' => true],

            // 6xxx Operating Expenses
            ['code' => '6101', 'name' => 'Salaries, Wages & Employee Benefits', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '6102', 'name' => 'Utilities, Telecom & Cloud Hosting', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '6103', 'name' => 'Office & Facility Rent Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '6104', 'name' => 'Marketing & Advertising Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '6105', 'name' => 'General & Administrative Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '6106', 'name' => 'Depreciation & Amortization Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
        ];
    }

    /**
     * Starter event_type -> COA mapping rules in English for IFRS tenants.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function starterStreamRules(): array
    {
        return [
            [
                'event_type' => 'pos.sale.completed',
                'description' => 'Settled POS sale into Operating Bank with automatic Output VAT and COGS',
                'debit_account_code' => '1102',
                'credit_account_code' => '4101',
                'tax_account_code' => '2102',
                'tax_side' => 'credit',
                'cogs_debit_account_code' => '5101',
                'cogs_credit_account_code' => '1104',
            ],
            [
                'event_type' => 'pos.shift_closed',
                'description' => 'POS cashier shift close summary with Output VAT and COGS recognition',
                'debit_account_code' => '1102',
                'credit_account_code' => '4101',
                'tax_account_code' => '2102',
                'tax_side' => 'credit',
                'cogs_debit_account_code' => '5101',
                'cogs_credit_account_code' => '1104',
            ],
            [
                'event_type' => 'po.received',
                'description' => 'Purchase Order goods receipt from mini-erp into Inventory and Trade Payables',
                'debit_account_code' => '1104',
                'credit_account_code' => '2101',
                'tax_account_code' => '1105',
                'tax_side' => 'debit',
                'cogs_debit_account_code' => null,
                'cogs_credit_account_code' => null,
            ],
            [
                'event_type' => 'inventory.cogs_posted',
                'description' => 'Inventory issue or COGS valuation adjustment from mini-erp',
                'debit_account_code' => '5101',
                'credit_account_code' => '1104',
                'tax_account_code' => null,
                'tax_side' => null,
                'cogs_debit_account_code' => null,
                'cogs_credit_account_code' => null,
            ],
            [
                'event_type' => 'payment.settled',
                'description' => 'Customer trade receivable settlement via payment gateway or bank transfer',
                'debit_account_code' => '1102',
                'credit_account_code' => '1103',
                'tax_account_code' => null,
                'tax_side' => null,
                'cogs_debit_account_code' => null,
                'cogs_credit_account_code' => null,
            ],
        ];
    }
}
