<?php

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PenjualanExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithColumnFormatting, WithStyles
{
    public function __construct(private Collection $penjualans)
    {
    }

    public function collection(): Collection
    {
        return $this->penjualans;
    }

    public function headings(): array
    {
        return [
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
        ];
    }

    public function map($penjualan): array
    {
        return [
            $penjualan->kode_penjualan,
            $penjualan->unitDetail->unit->project->namaproject ?? '-',
            $penjualan->unitDetail->unit->namaunit ?? '-',
            $penjualan->customer->nama_lengkap ?? '-',
            $penjualan->customer->nik ?? '-',
            $penjualan->tanggal_akad ? Carbon::parse($penjualan->tanggal_akad)->format('d/m/Y') : '-',
            (float) $penjualan->harga_jual,
            (float) ($penjualan->dp_awal ?? 0),
            ucfirst($penjualan->metode_pembayaran ?? '-'),
            $penjualan->metode_pembayaran === 'kredit'
                ? ($penjualan->bank_kredit ?? '-') . ' (' . ($penjualan->tenor_kredit ?? '-') . ' bulan)'
                : '-',
            $penjualan->keterangan ?? '-',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'G' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'H' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFF']],
                'fill' => [
                    'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                    'color' => ['argb' => '2E86C1'],
                ],
            ],
        ];
    }
}
