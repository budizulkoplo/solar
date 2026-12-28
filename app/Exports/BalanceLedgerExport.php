<?php

namespace App\Exports;

use Illuminate\Database\Query\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class BalanceLedgerExport implements FromQuery, WithHeadings, WithMapping, ShouldAutoSize, WithColumnFormatting, WithStyles
{
    public function __construct(private Builder $query)
    {
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function headings(): array
    {
        return [
            'Tanggal',
            'No. Rekening',
            'Nama Rekening',
            'No. Nota',
            'Keterangan',
            'Jenis',
            'Saldo Awal',
            'Pemasukan',
            'Pengeluaran',
            'Saldo Akhir',
        ];
    }

    public function map($row): array
    {
        $isIncoming = strtolower((string) $row->cashflow) === 'in';

        return [
            $row->tanggal,
            $row->norek,
            $row->namarek,
            $row->nota_no,
            $row->keterangan ?: $row->namatransaksi,
            $isIncoming ? 'Pemasukan' : 'Pengeluaran',
            (float) $row->saldo_awal,
            $isIncoming ? (float) $row->nominal : 0,
            $isIncoming ? 0 : (float) $row->nominal,
            (float) $row->saldo_akhir,
        ];
    }

    public function columnFormats(): array
    {
        return [
            'G' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'H' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'I' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'J' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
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
