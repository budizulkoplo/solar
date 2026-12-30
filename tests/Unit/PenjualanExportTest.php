<?php

use App\Exports\PenjualanExport;
use Illuminate\Support\Collection;

it('maps sales and related customer and unit details for the Excel report', function () {
    $penjualan = (object) [
        'kode_penjualan' => 'PJL-001',
        'tanggal_akad' => '2026-02-14',
        'harga_jual' => '250000000.00',
        'dp_awal' => '25000000.00',
        'metode_pembayaran' => 'kredit',
        'bank_kredit' => 'Bank A',
        'tenor_kredit' => 120,
        'keterangan' => 'Catatan',
        'unitDetail' => (object) [
            'unit' => (object) [
                'namaunit' => 'A-1',
                'project' => (object) ['namaproject' => 'Project A'],
            ],
        ],
        'customer' => (object) [
            'nama_lengkap' => 'Customer A',
            'nik' => '1234567890',
        ],
    ];

    $export = new PenjualanExport(new Collection([$penjualan]));

    expect($export->headings())->toBe([
        'Kode Penjualan',
        'Project',
        'Unit',
        'Customer',
        'NIK',
        'Tanggal Akad',
        'Harga Jual',
        'DP Awal',
        'Metode Bayar',
        'Info Kredit',
        'Keterangan',
    ])->and($export->map($penjualan))->toBe([
        'PJL-001',
        'Project A',
        'A-1',
        'Customer A',
        '1234567890',
        '14/02/2026',
        250000000.0,
        25000000.0,
        'Kredit',
        'Bank A (120 bulan)',
        'Catatan',
    ]);
});
