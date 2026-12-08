<?php

namespace App\Services\Ledger;

class PsakCoaCatalog
{
    /**
     * Default Indonesian PSAK / UMKM Chart of Accounts (1xxx to 6xxx).
     *
     * @return array<int, array{code: string, name: string, type: string, normal_balance: string, is_system: bool}>
     */
    public static function starterAccounts(): array
    {
        return [
            // 1xxx Aset
            ['code' => '1101', 'name' => 'Kas Kecil & Tunai', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1102', 'name' => 'Bank Operasional & QRIS', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1103', 'name' => 'Piutang Usaha', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1104', 'name' => 'Persediaan Barang Dagang', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1105', 'name' => 'PPN Masukan', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '1201', 'name' => 'Peralatan & Inventaris Usaha', 'type' => 'asset', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '1202', 'name' => 'Akumulasi Penyusutan Peralatan', 'type' => 'asset', 'normal_balance' => 'credit', 'is_system' => false],

            // 2xxx Kewajiban
            ['code' => '2101', 'name' => 'Utang Usaha', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2102', 'name' => 'PPN Keluaran', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2103', 'name' => 'Utang Pajak PPh 21/23', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '2104', 'name' => 'Pendapatan Diterima di Muka', 'type' => 'liability', 'normal_balance' => 'credit', 'is_system' => false],

            // 3xxx Ekuitas
            ['code' => '3101', 'name' => 'Modal Disetor', 'type' => 'equity', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '3102', 'name' => 'Laba Ditahan', 'type' => 'equity', 'normal_balance' => 'credit', 'is_system' => true],

            // 4xxx Pendapatan
            ['code' => '4101', 'name' => 'Pendapatan Penjualan', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_system' => true],
            ['code' => '4102', 'name' => 'Potongan & Retur Penjualan', 'type' => 'revenue', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '4201', 'name' => 'Pendapatan Lain-Lain', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_system' => false],

            // 5xxx HPP / Beban Pokok Penjualan
            ['code' => '5101', 'name' => 'Harga Pokok Penjualan (HPP)', 'type' => 'cogs', 'normal_balance' => 'debit', 'is_system' => true],

            // 6xxx Beban Operasional
            ['code' => '6101', 'name' => 'Beban Gaji & Tunjangan', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '6102', 'name' => 'Beban Listrik, Air & Internet', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '6103', 'name' => 'Beban Sewa Tempat', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '6104', 'name' => 'Beban Pemasaran & Iklan', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
            ['code' => '6105', 'name' => 'Beban Operasional & Administrasi', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => true],
            ['code' => '6106', 'name' => 'Beban Penyusutan', 'type' => 'expense', 'normal_balance' => 'debit', 'is_system' => false],
        ];
    }

    /**
     * Starter event_type -> COA mapping rules for Legacya ecosystem producers.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function starterStreamRules(): array
    {
        return [
            [
                'event_type' => 'pos.sale.completed',
                'description' => 'Penjualan POS lunas (QRIS/Bank) beserta PPN Keluaran dan HPP otomatis',
                'debit_account_code' => '1102',
                'credit_account_code' => '4101',
                'tax_account_code' => '2102',
                'tax_side' => 'credit',
                'cogs_debit_account_code' => '5101',
                'cogs_credit_account_code' => '1104',
            ],
            [
                'event_type' => 'pos.shift_closed',
                'description' => 'Rekap penutupan shift kasir POS beserta PPN Keluaran dan HPP otomatis',
                'debit_account_code' => '1102',
                'credit_account_code' => '4101',
                'tax_account_code' => '2102',
                'tax_side' => 'credit',
                'cogs_debit_account_code' => '5101',
                'cogs_credit_account_code' => '1104',
            ],
            [
                'event_type' => 'po.received',
                'description' => 'Penerimaan Purchase Order stok dari mini-erp ke Persediaan & Utang Usaha',
                'debit_account_code' => '1104',
                'credit_account_code' => '2101',
                'tax_account_code' => '1105',
                'tax_side' => 'debit',
                'cogs_debit_account_code' => null,
                'cogs_credit_account_code' => null,
            ],
            [
                'event_type' => 'inventory.cogs_posted',
                'description' => 'Penyesuaian HPP / pemakaian stok dari mini-erp',
                'debit_account_code' => '5101',
                'credit_account_code' => '1104',
                'tax_account_code' => null,
                'tax_side' => null,
                'cogs_debit_account_code' => null,
                'cogs_credit_account_code' => null,
            ],
            [
                'event_type' => 'payment.settled',
                'description' => 'Pelunasan piutang pelanggan via payment gateway / mutasi bank',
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
