<?php

use App\Exports\BalanceLedgerExport;
use App\Exports\BalanceSnapshotExport;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

it('maps ledger transactions to separate incoming and outgoing columns', function () {
    $export = new BalanceLedgerExport(Mockery::mock(Builder::class));

    $incoming = $export->map((object) [
        'tanggal' => '2026-12-01',
        'norek' => '001',
        'namarek' => 'Kas Utama',
        'nota_no' => 'N-001',
        'keterangan' => 'Setoran',
        'namatransaksi' => null,
        'cashflow' => 'in',
        'nominal' => '125000.00',
        'saldo_awal' => '50000.00',
        'saldo_akhir' => '175000.00',
    ]);

    $outgoing = $export->map((object) [
        'tanggal' => '2026-12-02',
        'norek' => '001',
        'namarek' => 'Kas Utama',
        'nota_no' => null,
        'keterangan' => null,
        'namatransaksi' => 'Pembelian',
        'cashflow' => 'out',
        'nominal' => '25000.00',
        'saldo_awal' => '175000.00',
        'saldo_akhir' => '150000.00',
    ]);

    expect($incoming[7])->toBe(125000.0)
        ->and($incoming[8])->toBe(0)
        ->and($outgoing[4])->toBe('Pembelian')
        ->and($outgoing[7])->toBe(0)
        ->and($outgoing[8])->toBe(25000.0);
});

it('maps the latest account balances for the saldo export', function () {
    $export = new BalanceSnapshotExport(new Collection());
    $row = $export->map((object) [
        'norek' => '001',
        'namarek' => 'Kas Utama',
        'idproject' => 12,
        'saldo' => '175000.00',
    ]);

    expect($export->headings())->toBe(['No. Rekening', 'Nama Rekening', 'Type', 'Saldo Terakhir'])
        ->and($row)->toBe(['001', 'Kas Utama', 'Project', 175000.0]);
});
