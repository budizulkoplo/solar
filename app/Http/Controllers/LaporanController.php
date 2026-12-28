<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Presensi;
use App\Models\Jadwal;
use App\Models\KelompokJam;
use App\Models\PengajuanIzin;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http; 
use App\Models\Nota;
use App\Models\NotaTransaction;
use App\Models\NotaPayment;
use App\Models\Cashflow;
use App\Models\TransUpdateLog;
use App\Models\Booking;
use App\Models\Penjualan;
use App\Models\UnitDetail;
use App\Models\UnitDetailUpdateLog;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Unit;
use App\Models\KodeTransaksi;
use App\Models\TransaksiHdr;
use App\Models\NeracaAdjustment;
use App\Models\FinancialReportState;
use Yajra\DataTables\Facades\DataTables;
use App\Exports\VisitExport;
use App\Exports\CashflowDetailExport;
use Maatwebsite\Excel\Facades\Excel;

class LaporanController extends Controller
{
    // Halaman utama laporan
    public function rekapAbsensi()
    {
        $bulan = now()->format('m');
        $tahun = now()->format('Y');
        return view('hris.laporan.rekap_absensi', compact('bulan', 'tahun'));
    }

    // Data untuk DataTables (AJAX)
    public function rekapAbsensiData(Request $request)
    {
        $bulan = $request->input('bulan', now()->format('m'));
        $tahun = $request->input('tahun', now()->format('Y'));

        $awal = Carbon::createFromDate($tahun, $bulan, 1)->startOfDay();
        $akhir = $awal->copy()->endOfMonth();

        $pegawaiList = User::with('unitkerja')
        ->where('status', 'aktif')                // hanya pegawai aktif
        ->whereHas('pegawaiDtl')                  // hanya yang punya detail pegawai
        ->get();
        $pengajuanIzinByPegawai = PengajuanIzin::select('nik', 'status', DB::raw('COUNT(*) as total'))
            ->whereBetween('tgl_izin', [$awal->toDateString(), $akhir->toDateString()])
            ->where('status_approved', 1)
            ->groupBy('nik', 'status')
            ->get()
            ->groupBy('nik')
            ->map(fn ($pengajuan) => $pengajuan->keyBy('status'));
        $data = [];

        foreach ($pegawaiList as $p) {
            $jadwalCollection = Jadwal::where('pegawai_nik', $p->nik)
                ->whereBetween('tgl', [$awal, $akhir])
                ->get()
                ->keyBy('tgl');

            $presensiCollection = Presensi::where('nik', $p->nik)
                ->whereBetween('tgl_presensi', [$awal, $akhir])
                ->get()
                ->groupBy('tgl_presensi');

            $pengajuanByStatus = $pengajuanIzinByPegawai->get($p->nik, collect());
            $izinCount = $pengajuanByStatus->get('i')->total ?? 0;
            $sakitCount = $pengajuanByStatus->get('s')->total ?? 0;
            $cutiCount = $pengajuanByStatus->get('c')->total ?? 0;

            $jmlAbsensi = 0;
            $totalTerlambatSeconds = 0;
            $totalLemburSeconds = 0;

            $cursor = $awal->copy();
            while ($cursor->lte($akhir)) {
                $tgl = $cursor->format('Y-m-d');
                $jadwalRow = $jadwalCollection->get($tgl);
                $shift = $jadwalRow->shift ?? null;
                $jam = KelompokJam::firstWhere('shift', $shift);
                $jammasuk = $jam->jammasuk ?? null;

                $absensiHari = $presensiCollection->get($tgl) ?? collect();
                $in = optional($absensiHari->firstWhere('inoutmode', 1))->jam_in;

                if ($in) $jmlAbsensi++;

                if ($jammasuk && $in && strtolower($shift) !== 'libur') {
                    $shiftStart = Carbon::parse("$tgl $jammasuk");
                    $inDt = Carbon::parse("$tgl $in");
                    if ($inDt->gt($shiftStart)) {
                        $totalTerlambatSeconds += $shiftStart->diffInSeconds($inDt);
                    }
                }

                $lemburIn = optional($absensiHari->firstWhere('inoutmode', 3))->jam_in;
                $lemburOut = optional($absensiHari->firstWhere('inoutmode', 4))->jam_in;
                if ($lemburIn && $lemburOut) {
                    $inDt = Carbon::parse("$tgl $lemburIn");
                    $outDt = Carbon::parse("$tgl $lemburOut");
                    if ($outDt->lt($inDt)) $outDt->addDay();
                    $totalLemburSeconds += $inDt->diffInSeconds($outDt);
                }

                $cursor->addDay();
            }

            $data[] = [
                'nik' => $p->nik,
                'nama' => $p->name,
                'unitkerja' => optional($p->unitkerja)->company_name ?? '-',
                'jml_absensi' => $jmlAbsensi,
                'lembur' => gmdate('H:i', $totalLemburSeconds),
                'terlambat' => gmdate('H:i', $totalTerlambatSeconds),
                'izin' => $izinCount,
                'sakit' => $sakitCount,
                'cuti' => $cutiCount,
                'total' => $jmlAbsensi + $izinCount + $sakitCount + $cutiCount
            ];
        }

        return response()->json(['data' => $data]);
    }

    public function exportPayroll(Request $request)
    {
        $bulan = $request->input('bulan');
        $tahun = $request->input('tahun');
        $periode = sprintf('%04d-%02d', $tahun, $bulan);

        if (!$bulan || !$tahun) {
            return response()->json([
                'success' => false,
                'message' => 'Parameter bulan dan tahun wajib diisi.'
            ]);
        }

        // Ambil data rekap absensi
        $rekapData = collect($this->rekapAbsensiData($request)->getData()->data);

        // Ambil semua pegawai aktif
        $pegawaiList = User::where('status', 'aktif')->get();

        if ($pegawaiList->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => "Tidak ada pegawai aktif untuk periode $periode."
            ]);
        }

        $existingCicilan = DB::table('payroll')
            ->where('periode', $periode)
            ->pluck('cicilan', 'nik');

        // Regenerate the payroll snapshot while retaining its manually entered installment deduction.
        DB::table('payroll')->where('periode', $periode)->delete();

        $inserted = 0;
        $debugLog = [];

        foreach ($pegawaiList as $p) {
            // Ambil mastergaji terakhir per NIK
            $gaji = DB::table('mastergaji')
                ->where('nik', $p->nik)
                ->whereNull('deleted_at')
                ->orderByDesc('tgl_aktif')
                ->orderByDesc('idgaji')
                ->first();

            if (!$gaji) {
                $debugLog[] = "Mastergaji untuk NIK {$p->nik} tidak ditemukan, dilewati.";
                continue;
            }

            // Ambil data rekap absensi per pegawai
            $rekap = $rekapData->firstWhere('nik', $p->nik);

            $jmlabsen  = $rekap->jml_absensi ?? 0;
            $lembur    = $rekap->lembur ?? '00:00:00';
            $terlambat = $rekap->terlambat ?? '00:00:00';
            $cuti      = $rekap->cuti ?? 0;

            // Siapkan data insert payroll
            $data = [
                'periode'       => $periode,
                'nik'           => $p->nik,
                'nama'          => $p->name,
                'jmlabsen'      => $jmlabsen,
                'lembur'        => $lembur,
                'terlambat'     => $terlambat,
                'cuti'          => $cuti,
                'gajipokok'     => round($gaji->gajipokok ?? 0, 2),
                'pek_tambahan'  => round($gaji->pek_tambahan ?? 0, 2),
                'masakerja'     => round($gaji->masakerja ?? 0, 2),
                'komunikasi'    => round($gaji->komunikasi ?? 0, 2),
                'transportasi'  => round($gaji->transportasi ?? 0, 2),
                'konsumsi'      => round($gaji->konsumsi ?? 0, 2),
                'tunj_asuransi' => round($gaji->tunj_asuransi ?? 0, 2),
                'jabatan'       => round($gaji->jabatan ?? 0, 2),
                'cicilan'       => round((float) $existingCicilan->get($p->nik, 0), 2),
                'asuransi'      => round($gaji->asuransi ?? 0, 2),
                'zakat'         => round($gaji->zakat ?? 0, 2),
                'created_at'    => now(),
                'updated_at'    => now(),
            ];

            try {
                DB::table('payroll')->insert($data);
                $inserted++;
            } catch (\Exception $e) {
                $debugLog[] = "Gagal insert NIK {$p->nik}: " . $e->getMessage();
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Data payroll periode $periode berhasil diexport. ($inserted pegawai)",
            'log'     => $debugLog,
        ]);
    }

    // === Holidays ===
    protected function getNationalHolidays(string $bulan): array
    {
        try {
            $year = date('Y', strtotime($bulan . '-01'));
            $cacheKey = 'national_holidays_' . $year;

            return cache()->remember($cacheKey, now()->addMonth(), function () use ($year) {
                $response = Http::timeout(5)->get("https://hari-libur-api.vercel.app/api", [
                    'year' => $year
                ]);

                return $response->ok() ? $this->parseHolidayResponse($response->json()) : [];
            });
        } catch (\Exception $e) {
            logger()->error("Libur API error: " . $e->getMessage());
            return [];
        }
    }

    protected function parseHolidayResponse(array $holidays): array
    {
        $result = [];
        foreach ($holidays as $holiday) {
            if (($holiday['is_national_holiday'] ?? false) === true) {
                $result[$holiday['event_date']] = $holiday['event_name'];
            }
        }
        return $result;
    }

    protected function filterHolidaysByMonth(string $bulan): array
    {
        $holidays = $this->getNationalHolidays($bulan);
        $selectedMonth = date('m', strtotime($bulan));

        return array_filter($holidays, function ($key) use ($selectedMonth) {
            return date('m', strtotime($key)) == $selectedMonth;
        }, ARRAY_FILTER_USE_KEY);
    }

    // ==========================
    // LAPORAN PAYROLL
    // ==========================
    public function laporanPayroll()
    {
        $bulan = now()->format('m');
        $tahun = now()->format('Y');
        return view('hris.laporan.laporan_payroll', compact('bulan', 'tahun'));
    }

    public function laporanPayrollData(Request $request)
    {
        $bulan = $request->input('bulan', now()->format('m'));
        $tahun = $request->input('tahun', now()->format('Y'));
        $periode = sprintf('%04d-%02d', $tahun, $bulan);

        $data = DB::table('payroll')
            ->where('periode', $periode)
            ->join('users', 'payroll.nik', '=', 'users.nik')
            ->leftJoin('company_units', 'users.id_unitkerja', '=', 'company_units.id')
            ->select(
                'payroll.*','users.nip as nip',
                'users.name as nama',
                'company_units.company_name as unitkerja'
            )
            ->orderBy('users.name')
            ->get();

        return response()->json(['data' => $data]);
    }

    public function monitoringPresensi()
    {
        return view('hris.laporan.monitoring_presensi');
    }

    public function monitoringPresensiData(Request $request)
    {
        $tanggal = $request->tanggal ?? date('Y-m-d');

        $data = DB::table('presensi as p')
            ->select(
                'p.nik',
                'k.nip',
                'k.name',
                'u.company_name',
                DB::raw('MAX(CASE WHEN p.inoutmode = 1 THEN p.jam_in END) as jam_masuk'),
                DB::raw('MAX(CASE WHEN p.inoutmode = 2 THEN p.jam_in END) as jam_pulang'),
                DB::raw('MAX(CASE WHEN p.inoutmode = 1 THEN p.foto_in END) as foto_masuk'),
                DB::raw('MAX(CASE WHEN p.inoutmode = 2 THEN p.foto_in END) as foto_pulang'),
                DB::raw('MAX(CASE WHEN p.inoutmode = 1 THEN p.lokasi END) as lokasi_masuk'),
                DB::raw('MAX(CASE WHEN p.inoutmode = 2 THEN p.lokasi END) as lokasi_pulang')
            )
            ->join('users as k', 'p.nik', '=', 'k.nik')
            ->leftJoin('company_units as u', 'k.id_unitkerja', '=', 'u.id')
            ->where('p.tgl_presensi', $tanggal)
            ->groupBy('k.nip','p.nik', 'k.name', 'u.company_name')
            ->orderBy('k.name')
            ->get();

        return response()->json(['data' => $data]);
    }

    protected function attachNotaTransactionExportColumns($data)
    {
        $notaIds = collect($data)
            ->filter(function ($row) {
                return ($row->kategori ?? null) === 'Transaksi' && !empty($row->id) && $row->id > 0;
            })
            ->pluck('id')
            ->unique()
            ->values();

        if ($notaIds->isEmpty()) {
            return $data;
        }

        $itemsByNota = DB::table('nota_transactions as nt')
            ->leftJoin('kodetransaksi as kt', 'nt.idkodetransaksi', '=', 'kt.id')
            ->select(
                'nt.idnota',
                'nt.description',
                'nt.nominal',
                'nt.jml',
                'nt.total',
                'kt.kodetransaksi',
                'kt.transaksi as nama_transaksi'
            )
            ->whereIn('nt.idnota', $notaIds)
            ->whereNull('nt.deleted_at')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('notas as n')
                    ->whereColumn('n.id', 'nt.idnota')
                    ->where('n.status', 'paid')
                    ->whereNull('n.deleted_at');
            })
            ->orderBy('nt.idnota')
            ->orderBy('nt.id')
            ->get()
            ->groupBy('idnota');

        return collect($data)->map(function ($row) use ($itemsByNota) {
            $row->detail_no_export = '-';
            $row->detail_kode_transaksi_export = '-';
            $row->detail_deskripsi_export = '-';
            $row->detail_nominal_export = '-';
            $row->detail_jumlah_export = '-';
            $row->detail_total_export = '-';
            $row->detail_items_export = [];

            if (($row->kategori ?? null) !== 'Transaksi' || empty($row->id) || $row->id <= 0) {
                return $row;
            }

            $items = $itemsByNota->get($row->id, collect());

            if ($items->isEmpty()) {
                return $row;
            }

            $row->detail_no_export = $items->values()->map(function ($item, $index) {
                return (string) ($index + 1);
            })->implode("\n");

            $row->detail_kode_transaksi_export = $items->map(function ($item) {
                $kode = $item->kodetransaksi ?: '-';
                $nama = $item->nama_transaksi ?: '-';
                return $kode . "\n(" . $nama . ')';
            })->implode("\n");

            $row->detail_deskripsi_export = $items->map(function ($item) {
                return $item->description ?: '-';
            })->implode("\n");

            $row->detail_nominal_export = $items->map(function ($item) {
                return 'Rp ' . number_format((float) $item->nominal, 0, ',', '.');
            })->implode("\n");

            $row->detail_jumlah_export = $items->map(function ($item) {
                return number_format((float) $item->jml, 0, ',', '.');
            })->implode("\n");

            $row->detail_total_export = $items->map(function ($item) {
                return 'Rp ' . number_format((float) $item->total, 0, ',', '.');
            })->implode("\n");

            $row->detail_items_export = $items->values()->map(function ($item, $index) {
                return [
                    'no' => (string) ($index + 1),
                    'kode_transaksi' => $item->kodetransaksi ?: '-',
                    'nama_transaksi' => $item->nama_transaksi ?: '-',
                    'deskripsi' => $item->description ?: '-',
                    'nominal' => 'Rp ' . number_format((float) $item->nominal, 0, ',', '.'),
                    'jumlah' => number_format((float) $item->jml, 0, ',', '.'),
                    'total' => 'Rp ' . number_format((float) $item->total, 0, ',', '.'),
                ];
            })->all();

            return $row;
        });
    }

    protected function flattenCashflowRowsForExcel(array $data, bool $includeCompany = false): array
    {
        $rows = [];

        foreach ($data as $index => $row) {
            $baseColumns = [
                $index + 1,
                $row['nota_no'] ?? '-',
                !empty($row['tanggal']) ? Carbon::parse($row['tanggal'])->format('d/m/Y') : '-',
                $row['kodetransaksi'] ?? '-',
                $row['namatransaksi'] ?? '-',
                $this->formatExcelRupiah($row['pemasukan'] ?? 0),
                $this->formatExcelRupiah($row['pengeluaran'] ?? 0),
                $this->formatExcelRupiah($row['saldo'] ?? 0),
                $row['namavendor'] ?? '-',
                $row['rekening'] ?? '-',
            ];

            if ($includeCompany) {
                $baseColumns[] = $row['nama_company'] ?? '-';
            }

            $detailItems = $row['detail_items_export'] ?? [];

            if (($row['kategori'] ?? null) === 'Transaksi' && is_array($detailItems) && count($detailItems) > 0) {
                foreach ($detailItems as $item) {
                    $rows[] = array_merge($baseColumns, [
                        $item['no'] ?? '-',
                        trim(($item['kode_transaksi'] ?? '-') . ' ' . ($item['nama_transaksi'] ?? '')),
                        $item['deskripsi'] ?? '-',
                        $item['nominal'] ?? '-',
                        $item['jumlah'] ?? '-',
                        $item['total'] ?? '-',
                    ]);
                }

                continue;
            }

            $rows[] = array_merge($baseColumns, ['-', '-', '-', '-', '-', '-']);
        }

        return $rows;
    }

    protected function formatExcelRupiah($value): string
    {
        $number = (float) $value;

        if ($number == 0.0) {
            return '-';
        }

        return 'Rp ' . number_format($number, 0, ',', '.');
    }

    // ==========================
    // LAPORAN CASHFLOW PROJECT
    // ==========================
    public function cashflowProject()
    {
        $startDate = now()->format('Y-m-01');
        $endDate = now()->format('Y-m-t');
        return view('transaksi.laporan.cashflow_project', compact('startDate', 'endDate'));
    }

    public function cashflowProjectData(Request $request)
    {
        $startDate = $request->input('start_date', now()->format('Y-m-01'));
        $endDate = $request->input('end_date', now()->format('Y-m-t'));
        $activeProjectId = session('active_project_id');
        
        // Validasi tanggal
        if (empty($startDate) || empty($endDate)) {
            return response()->json([
                'data' => [], 
                'total' => [
                    'pemasukan' => 0,
                    'pengeluaran' => 0,
                    'saldo_akhir' => 0
                ]
            ]);
        }
        
        $kodeTransaksiSubquery = DB::table('nota_transactions as nt')
            ->leftJoin('kodetransaksi as kt', 'nt.idkodetransaksi', '=', 'kt.id')
            ->select(
                'nt.idnota',
                DB::raw("
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(
                            CONCAT('(', COALESCE(kt.kodetransaksi, '-'), ') ', COALESCE(kt.transaksi, '-'))
                            ORDER BY
                                CASE
                                    WHEN nt.description IN ('PPN', 'Diskon') THEN 1
                                    ELSE 0
                                END,
                                nt.id
                            SEPARATOR '||'
                        ),
                        '||',
                        1
                    ) as kode_transaksi_display
                ")
            )
            ->whereNull('nt.deleted_at')
            ->groupBy('nt.idnota');

        $penjualanPaymentCashflowWhere = "
                cf2.idnota IS NULL
                    AND cf2.tanggal = pp.tanggal_payment
                    AND cf2.nominal = pp.nominal
                    AND cf2.cashflow = 'in'
                    AND (
                        cf2.idrek = pp.idrek
                        OR cf2.keterangan LIKE CONCAT('%Penjualan: ', pj.kode_penjualan, '%')
                    )
        ";

        $penjualanPaymentSaldoSubquery = "
            (
                SELECT cf2.saldo_akhir
                FROM cashflows cf2
                WHERE {$penjualanPaymentCashflowWhere}
                ORDER BY cf2.id DESC
                LIMIT 1
            )
        ";

        $penjualanPaymentRekeningSubquery = "
            (
                SELECT r2.namarek
                FROM cashflows cf2
                LEFT JOIN rekening r2 ON cf2.idrek = r2.idrek
                WHERE {$penjualanPaymentCashflowWhere}
                ORDER BY cf2.id DESC
                LIMIT 1
            )
        ";

        // Query data transaksi Project (idproject tidak null)
        $notaQuery = DB::table('notas as n')
            ->select(
                'n.id',
                'np.id as id_payment',
                'n.nota_no',
                'n.tanggal',
                DB::raw('COALESCE(kts.kode_transaksi_display, "-") as kodetransaksi'),
                DB::raw('"Transaksi" as kategori'),
                'n.namatransaksi',
                'np.jumlah as jumlah_transaksi',
                DB::raw('CASE WHEN n.cashflow = "in" THEN np.jumlah ELSE 0 END as pemasukan'),
                DB::raw('CASE WHEN n.cashflow = "out" THEN np.jumlah ELSE 0 END as pengeluaran'),
                DB::raw('COALESCE(cf.saldo_akhir, 0) as saldo'), // Ambil langsung dari cashflows
                'v.namavendor',
                'r.namarek as rekening',
                'p.namaproject',
                'n.idproject'
            )
            ->join('nota_payments as np', 'n.id', '=', 'np.idnota')
            ->leftJoin('vendors as v', 'n.vendor_id', '=', 'v.id')
            ->leftJoin('rekening as r', 'np.idrek', '=', 'r.idrek')
            ->leftJoin('projects as p', 'n.idproject', '=', 'p.id')
            ->leftJoin('cashflows as cf', 'n.id', '=', 'cf.idnota')
            ->leftJoinSub($kodeTransaksiSubquery, 'kts', function ($join) {
                $join->on('n.id', '=', 'kts.idnota');
            })
            ->where('n.status', 'paid')
            ->whereNull('n.deleted_at')
            ->where('n.idproject', $activeProjectId)
            ->whereNotNull('n.idproject') // Hanya yang punya project
            ->whereBetween('n.tanggal', [$startDate, $endDate]);

        $penjualanPaymentQuery = DB::table('penjualan_payments as pp')
            ->join('penjualans as pj', 'pp.penjualan_id', '=', 'pj.id')
            ->join('unit_details as ud', 'pj.unit_detail_id', '=', 'ud.id')
            ->join('units as u', 'ud.idunit', '=', 'u.id')
            ->leftJoin('customers as c', 'pj.customer_id', '=', 'c.id')
            ->leftJoin('rekening as r', 'pp.idrek', '=', 'r.idrek')
            ->leftJoin('projects as p', 'u.idproject', '=', 'p.id')
            ->select(
                DB::raw('pp.id * -1000000 as id'),
                'pp.id as id_payment',
                'pp.kode_payment as nota_no',
                'pp.tanggal_payment as tanggal',
                DB::raw("
                    CONCAT(
                        '(PAY) ',
                        CASE pp.jenis_payment
                            WHEN 'dp_awal' THEN 'DP Awal'
                            WHEN 'dp_uang_muka' THEN 'DP Uang Muka'
                            WHEN 'termin_1' THEN 'Termin 1'
                            WHEN 'termin_2' THEN 'Termin 2'
                            WHEN 'termin_3' THEN 'Termin 3'
                            WHEN 'retensi' THEN 'Retensi'
                            WHEN 'sbum' THEN 'SBUM'
                            WHEN 'pencairan' THEN 'Pencairan'
                            WHEN 'lunas' THEN 'Pelunasan'
                            ELSE 'Pembayaran Lainnya'
                        END
                    ) as kodetransaksi
                "),
                DB::raw('"Penjualan" as kategori'),
                DB::raw("
                    CONCAT(
                        'Pembayaran ',
                        CASE pp.jenis_payment
                            WHEN 'dp_awal' THEN 'DP Awal'
                            WHEN 'dp_uang_muka' THEN 'DP Uang Muka'
                            WHEN 'termin_1' THEN 'Termin 1'
                            WHEN 'termin_2' THEN 'Termin 2'
                            WHEN 'termin_3' THEN 'Termin 3'
                            WHEN 'retensi' THEN 'Retensi'
                            WHEN 'sbum' THEN 'SBUM'
                            WHEN 'pencairan' THEN 'Pencairan'
                            WHEN 'lunas' THEN 'Pelunasan'
                            ELSE 'Lainnya'
                        END,
                        ' - Penjualan: ',
                        pj.kode_penjualan,
                        ' - Unit: ',
                        COALESCE(u.namaunit, '-')
                    ) as namatransaksi
                "),
                'pp.nominal as jumlah_transaksi',
                DB::raw('pp.nominal as pemasukan'),
                DB::raw('0 as pengeluaran'),
                DB::raw("COALESCE({$penjualanPaymentSaldoSubquery}, 0) as saldo"),
                'c.nama_lengkap as namavendor',
                DB::raw("COALESCE(r.namarek, {$penjualanPaymentRekeningSubquery}, '-') as rekening"),
                'p.namaproject',
                'u.idproject'
            )
            ->where('pp.status_payment', 'realized')
            ->where('u.idproject', $activeProjectId)
            ->whereBetween('pp.tanggal_payment', [$startDate, $endDate]);

        $pembiayaanQuery = DB::table('cashflows as cf')
            ->select(
                DB::raw('cf.id * -1 as id'),
                DB::raw('NULL as id_payment'),
                DB::raw('COALESCE(cf.kode_transaksi, "-") as nota_no'),
                'cf.tanggal',
                DB::raw("CONCAT('(', COALESCE(cf.kode_transaksi, '-'), ') Pembiayaan') as kodetransaksi"),
                DB::raw('"Pembiayaan" as kategori'),
                
                'ps.deskripsi as namatransaksi',
                'cf.nominal as jumlah_transaksi',
                DB::raw('CASE WHEN cf.cashflow = "in" THEN cf.nominal ELSE 0 END as pemasukan'),
                DB::raw('CASE WHEN cf.cashflow = "out" THEN cf.nominal ELSE 0 END as pengeluaran'),
                'cf.saldo_akhir as saldo',
                DB::raw('NULL as namavendor'),
                'r.namarek as rekening',
                'p.namaproject',
                'r.idproject'
            )
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->leftJoin('projects as p', 'r.idproject', '=', 'p.id')
            ->leftJoin('pembiayaan_setoran as ps', function ($join) {
                $join->whereRaw("ps.kode_setoran = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)")
                    ->whereNull('ps.deleted_at');
            })
            ->whereNull('cf.idnota')
            ->where('r.idproject', $activeProjectId)
            ->whereBetween('cf.tanggal', [$startDate, $endDate])
            ->where(function ($query) {
                $query->where(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.kode_pembiayaan = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Setoran Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan_setoran as ps')
                                ->join('pembiayaan as p', 'ps.pembiayaan_id', '=', 'p.id')
                                ->whereNull('ps.deleted_at')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("ps.kode_setoran = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Penyesuaian Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.judul = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, ':', -1), '(', 1))");
                        });
                });
            });

        $data = $notaQuery
            ->unionAll($penjualanPaymentQuery)
            ->unionAll($pembiayaanQuery)
            ->orderBy('tanggal', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $data = $this->attachNotaTransactionExportColumns($data);

        // TIDAK PERLU hitung saldo running karena sudah diambil langsung dari cashflows
        
        // Hitung total pemasukan dan pengeluaran
        $totals = DB::table('notas as n')
            ->selectRaw('
                COALESCE(SUM(CASE WHEN n.cashflow = "in" THEN np.jumlah ELSE 0 END), 0) as total_pemasukan,
                COALESCE(SUM(CASE WHEN n.cashflow = "out" THEN np.jumlah ELSE 0 END), 0) as total_pengeluaran
            ')
            ->join('nota_payments as np', 'n.id', '=', 'np.idnota')
            ->where('n.status', 'paid')
            ->whereNull('n.deleted_at')
            ->where('n.idproject', $activeProjectId)
            ->whereBetween('n.tanggal', [$startDate, $endDate])
            ->first();

        $penjualanPaymentTotals = DB::table('penjualan_payments as pp')
            ->join('penjualans as pj', 'pp.penjualan_id', '=', 'pj.id')
            ->join('unit_details as ud', 'pj.unit_detail_id', '=', 'ud.id')
            ->join('units as u', 'ud.idunit', '=', 'u.id')
            ->selectRaw('COALESCE(SUM(pp.nominal), 0) as total_pemasukan')
            ->where('pp.status_payment', 'realized')
            ->where('u.idproject', $activeProjectId)
            ->whereBetween('pp.tanggal_payment', [$startDate, $endDate])
            ->first();

        $pembiayaanTotals = DB::table('cashflows as cf')
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->selectRaw('
                COALESCE(SUM(CASE WHEN cf.cashflow = "in" THEN cf.nominal ELSE 0 END), 0) as total_pemasukan,
                COALESCE(SUM(CASE WHEN cf.cashflow = "out" THEN cf.nominal ELSE 0 END), 0) as total_pengeluaran
            ')
            ->whereNull('cf.idnota')
            ->where('r.idproject', $activeProjectId)
            ->whereBetween('cf.tanggal', [$startDate, $endDate])
            ->where(function ($query) {
                $query->where(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.kode_pembiayaan = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Setoran Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan_setoran as ps')
                                ->join('pembiayaan as p', 'ps.pembiayaan_id', '=', 'p.id')
                                ->whereNull('ps.deleted_at')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("ps.kode_setoran = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Penyesuaian Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.judul = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, ':', -1), '(', 1))");
                        });
                });
            })
            ->first();

        $saldoAkhir = $data->count() > 0 ? ($data->last()->saldo ?? 0) : 0;

        // Debug: cek apakah data memiliki saldo dari cashflows
        if ($data->count() > 0) {
            $firstItem = $data->first();
            Log::info('Data pertama Project:', [
                'id' => $firstItem->id,
                'nota_no' => $firstItem->nota_no,
                'pemasukan' => $firstItem->pemasukan,
                'pengeluaran' => $firstItem->pengeluaran,
                'saldo_dari_cashflows' => $firstItem->saldo
            ]);
        }

        Log::info('Cashflow Project Data', [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'total_records' => $data->count(),
            'total_pemasukan' => $totals->total_pemasukan ?? 0,
            'total_pengeluaran' => $totals->total_pengeluaran ?? 0,
            'saldo_akhir' => $saldoAkhir
        ]);

        return response()->json([
            'data' => $data,
            'total' => [
                'pemasukan' => ($totals->total_pemasukan ?? 0) + ($penjualanPaymentTotals->total_pemasukan ?? 0) + ($pembiayaanTotals->total_pemasukan ?? 0),
                'pengeluaran' => ($totals->total_pengeluaran ?? 0) + ($pembiayaanTotals->total_pengeluaran ?? 0),
                'saldo_akhir' => $saldoAkhir
            ]
        ]);
    }

    public function viewNotaDetail(Request $request)
    {
        try {
            $id = $request->id;
            
            if (!$id) {
                return response()->json([
                    'success' => false,
                    'message' => 'ID nota tidak valid'
                ], 400);
            }

            $nota = Nota::with([
                'project:id,namaproject',
                'vendor:id,namavendor',
                'rekening:idrek,norek,namarek',
                'transactions' => function($q) {
                    $q->with('kodeTransaksi:id,kodetransaksi,transaksi')
                    ->orderBy('id');
                },
                'payments' => function($q) {
                    $q->with('rekening:idrek,norek,namarek')
                    ->orderBy('tanggal');
                },
                'updateLogs' => function($q) {
                    $q->orderBy('created_at', 'desc');
                }
            ])->find($id); // Gunakan find() bukan findOrFail()

            if (!$nota) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nota dengan ID ' . $id . ' tidak ditemukan'
                ], 404);
            }

            // Format data untuk response
            $formattedData = [
                'nota' => [
                    'id' => $nota->id,
                    'nota_no' => $nota->nota_no,
                    'tanggal' => date('d/m/Y', strtotime($nota->tanggal)),
                    'namatransaksi' => $nota->namatransaksi,
                    'status' => $nota->status,
                    'paymen_method' => $nota->paymen_method == 'cash' ? 'Cash' : 'Tempo',
                    'tgl_tempo' => $nota->tgl_tempo ? date('d/m/Y', strtotime($nota->tgl_tempo)) : '-',
                    'subtotal' => number_format($nota->subtotal, 0, ',', '.'),
                    'ppn' => number_format($nota->ppn, 0, ',', '.'),
                    'diskon' => number_format($nota->diskon, 0, ',', '.'),
                    'total' => number_format($nota->total, 0, ',', '.'),
                    'vendor' => $nota->vendor ? $nota->vendor->namavendor : '-',
                    'rekening' => $nota->rekening ? $nota->rekening->norek . ' - ' . $nota->rekening->namarek : '-',
                    'project' => $nota->project ? $nota->project->namaproject : '-',
                    'namauser' => $nota->namauser,
                    'created_at' => date('d/m/Y H:i', strtotime($nota->created_at)),
                    'cashflow' => $nota->cashflow == 'in' ? 'Pemasukan' : 'Pengeluaran',
                ],
                'items' => [],
                'payments' => [],
                'logs' => []
            ];

            // Format items
            foreach ($nota->transactions as $item) {
                $formattedData['items'][] = [
                    'kodetransaksi' => $item->kodeTransaksi ? $item->kodeTransaksi->kodetransaksi : '-',
                    'namatransaksi' => $item->kodeTransaksi ? $item->kodeTransaksi->transaksi : '-',
                    'description' => $item->description,
                    'nominal' => number_format($item->nominal, 0, ',', '.'),
                    'jml' => number_format($item->jml, 0, ',', '.'),
                    'total' => number_format($item->total, 0, ',', '.'),
                ];
            }

            // Format payments
            foreach ($nota->payments as $payment) {
                $formattedData['payments'][] = [
                    'tanggal' => date('d/m/Y', strtotime($payment->tanggal)),
                    'rekening' => $payment->rekening ? $payment->rekening->norek . ' - ' . $payment->rekening->namarek : '-',
                    'jumlah' => number_format($payment->jumlah, 0, ',', '.'),
                ];
            }

            // Format logs
            foreach ($nota->updateLogs as $log) {
                $formattedData['logs'][] = [
                    'tanggal' => date('d/m/Y H:i', strtotime($log->created_at)),
                    'keterangan' => $log->update_log,
                ];
            }

            Log::info('Detail nota berhasil diambil', ['nota_id' => $id]);

            return response()->json([
                'success' => true,
                'data' => $formattedData
            ]);

        } catch (\Exception $e) {
            Log::error('Error viewing nota detail:', [
                'error' => $e->getMessage(),
                'nota_id' => $request->id,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil detail nota: ' . $e->getMessage()
            ], 500);
        }
    }

    // ==========================
    // LAPORAN CASHFLOW PT
    // ==========================
    public function cashflowPT()
    {
        $startDate = now()->format('Y-m-01');
        $endDate   = now()->format('Y-m-t');

        return view('transaksi.laporan.cashflow_pt', compact('startDate', 'endDate'));
    }

    public function cashflowPTData(Request $request)
    {
        $startDate = $request->input('start_date', now()->format('Y-m-01'));
        $endDate   = $request->input('end_date', now()->format('Y-m-t'));

        if (empty($startDate) || empty($endDate)) {
            return response()->json([
                'data' => [],
                'total' => [
                    'pemasukan' => 0,
                    'pengeluaran' => 0,
                    'saldo_akhir' => 0
                ]
            ]);
        }

        $kodeTransaksiSubquery = DB::table('nota_transactions as nt')
            ->leftJoin('kodetransaksi as kt', 'nt.idkodetransaksi', '=', 'kt.id')
            ->select(
                'nt.idnota',
                DB::raw("
                    SUBSTRING_INDEX(
                        GROUP_CONCAT(
                            CONCAT('(', COALESCE(kt.kodetransaksi, '-'), ') ', COALESCE(kt.transaksi, '-'))
                            ORDER BY
                                CASE
                                    WHEN nt.description IN ('PPN', 'Diskon') THEN 1
                                    ELSE 0
                                END,
                                nt.id
                            SEPARATOR '||'
                        ),
                        '||',
                        1
                    ) as kode_transaksi_display
                ")
            )
            ->whereNull('nt.deleted_at')
            ->groupBy('nt.idnota');

        /**
         * ==================================================
         * 1. TRANSAKSI NOTA (PT)
         * ==================================================
         */
        $notaQuery = DB::table('notas as n')
            ->select(
                'n.id',
                'np.id as id_payment',
                'n.nota_no',
                'n.tanggal',
                DB::raw('COALESCE(kts.kode_transaksi_display, "-") as kodetransaksi'),
                DB::raw('"Transaksi" as kategori'),
                'n.namatransaksi',
                'np.jumlah as jumlah_transaksi',
                DB::raw('CASE WHEN n.cashflow = "in" THEN np.jumlah ELSE 0 END as pemasukan'),
                DB::raw('CASE WHEN n.cashflow = "out" THEN np.jumlah ELSE 0 END as pengeluaran'),
                DB::raw('COALESCE(cf.saldo_akhir, 0) as saldo'),
                'v.namavendor',
                'r.namarek as rekening',
                'cu.company_name as nama_company',
                'n.idcompany'
            )
            ->join('nota_payments as np', 'n.id', '=', 'np.idnota')
            ->leftJoin('vendors as v', 'n.vendor_id', '=', 'v.id')
            ->leftJoin('rekening as r', 'np.idrek', '=', 'r.idrek')
            ->leftJoin('company_units as cu', 'n.idcompany', '=', 'cu.id')
            ->leftJoin('cashflows as cf', 'n.id', '=', 'cf.idnota')
            ->leftJoinSub($kodeTransaksiSubquery, 'kts', function ($join) {
                $join->on('n.id', '=', 'kts.idnota');
            })
            ->where('n.status', 'paid')
            ->whereNull('n.deleted_at')
            ->where('n.idcompany', session('active_company_id'))
            ->whereNotNull('n.idcompany')
            ->whereNull('n.idproject')
            ->whereBetween('n.tanggal', [$startDate, $endDate]);

        $pembiayaanQuery = DB::table('cashflows as cf')
            ->select(
                DB::raw('cf.id * -1 as id'),
                DB::raw('NULL as id_payment'),
                DB::raw('COALESCE(cf.kode_transaksi, "-") as nota_no'),
                'cf.tanggal',
                DB::raw("CONCAT('(', COALESCE(cf.kode_transaksi, '-'), ') Pembiayaan') as kodetransaksi"),
                DB::raw('"Pembiayaan" as kategori'),
                
                'ps.deskripsi as namatransaksi',
                'cf.nominal as jumlah_transaksi',
                DB::raw('CASE WHEN cf.cashflow = "in" THEN cf.nominal ELSE 0 END as pemasukan'),
                DB::raw('CASE WHEN cf.cashflow = "out" THEN cf.nominal ELSE 0 END as pengeluaran'),
                'cf.saldo_akhir as saldo',
                DB::raw('NULL as namavendor'),
                'r.namarek as rekening',
                'cu.company_name as nama_company',
                'r.idcompany'
            )
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->leftJoin('company_units as cu', 'r.idcompany', '=', 'cu.id')
            ->leftJoin('pembiayaan_setoran as ps', function ($join) {
                $join->whereRaw("ps.kode_setoran = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)")
                    ->whereNull('ps.deleted_at');
            })
            ->whereNull('cf.idnota')
            ->where('r.idcompany', session('active_company_id'))
            ->whereNull('r.idproject')
            ->whereBetween('cf.tanggal', [$startDate, $endDate])
            ->where(function ($query) {
                $query->where(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.kode_pembiayaan = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Setoran Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan_setoran as ps')
                                ->join('pembiayaan as p', 'ps.pembiayaan_id', '=', 'p.id')
                                ->whereNull('ps.deleted_at')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("ps.kode_setoran = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Penyesuaian Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.judul = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, ':', -1), '(', 1))");
                        });
                });
            });

        /**
         * ==================================================
         * 2. PINDAH BUKU
         * ==================================================
         */
        $pindahBukuQuery = DB::table('cashflows as cf')
            ->select(
                DB::raw('cf.id * -1 as id'),
                DB::raw('NULL as id_payment'),
                DB::raw('COALESCE(cf.kode_transaksi, "-") as nota_no'),
                'cf.tanggal',
                DB::raw("CONCAT('(', COALESCE(cf.kode_transaksi, '-'), ') Pindah Buku') as kodetransaksi"),
                DB::raw('"Pindah Buku" as kategori'),
                DB::raw('COALESCE(pbk.keterangan, cf.keterangan) as namatransaksi'),
                'cf.nominal as jumlah_transaksi',
                DB::raw('CASE WHEN cf.cashflow = "in" THEN cf.nominal ELSE 0 END as pemasukan'),
                DB::raw('CASE WHEN cf.cashflow = "out" THEN cf.nominal ELSE 0 END as pengeluaran'),
                'cf.saldo_akhir as saldo',
                DB::raw('NULL as namavendor'),
                'r.namarek as rekening',
                'cu.company_name as nama_company',
                'r.idcompany'
            )
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->leftJoin('company_units as cu', 'r.idcompany', '=', 'cu.id')
            ->leftJoin('transaksi_pindah_buku as pbk', 'cf.kode_transaksi', '=', 'pbk.kode_transaksi')
            ->whereNull('cf.idnota')
            ->where('cf.kode_transaksi', 'like', 'PBK-%')
            ->where('r.idcompany', session('active_company_id'))
            ->whereNull('r.idproject')
            ->whereBetween('cf.tanggal', [$startDate, $endDate]);

        /**
         * ==================================================
         * 4. UNION & SORTING
         * ==================================================
         */
        $data = $notaQuery
            ->unionAll($pembiayaanQuery)
            ->unionAll($pindahBukuQuery)
            ->orderBy('tanggal', 'asc')
            ->orderBy('nota_no', 'asc')
            ->get();

        $data = $this->attachNotaTransactionExportColumns($data);

        /**
         * ==================================================
         * 5. TOTAL (PBK TIDAK DIHITUNG)
         * ==================================================
         */
        $totals = DB::table('notas as n')
            ->join('nota_payments as np', 'n.id', '=', 'np.idnota')
            ->selectRaw('
                COALESCE(SUM(CASE WHEN n.cashflow = "in" THEN np.jumlah ELSE 0 END),0) as total_pemasukan,
                COALESCE(SUM(CASE WHEN n.cashflow = "out" THEN np.jumlah ELSE 0 END),0) as total_pengeluaran
            ')
            ->where('n.status', 'paid')
            ->whereNull('n.deleted_at')
            ->where('n.idcompany', session('active_company_id'))
            ->whereNotNull('n.idcompany')
            ->whereNull('n.idproject')
            ->whereBetween('n.tanggal', [$startDate, $endDate])
            ->first();

        $pembiayaanTotals = DB::table('cashflows as cf')
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->selectRaw('
                COALESCE(SUM(CASE WHEN cf.cashflow = "in" THEN cf.nominal ELSE 0 END),0) as total_pemasukan,
                COALESCE(SUM(CASE WHEN cf.cashflow = "out" THEN cf.nominal ELSE 0 END),0) as total_pengeluaran
            ')
            ->whereNull('cf.idnota')
            ->where('r.idcompany', session('active_company_id'))
            ->whereNull('r.idproject')
            ->whereBetween('cf.tanggal', [$startDate, $endDate])
            ->where(function ($query) {
                $query->where(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.kode_pembiayaan = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Setoran Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan_setoran as ps')
                                ->join('pembiayaan as p', 'ps.pembiayaan_id', '=', 'p.id')
                                ->whereNull('ps.deleted_at')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("ps.kode_setoran = SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, '(', -1), ')', 1)");
                        });
                })->orWhere(function ($sub) {
                    $sub->where('cf.keterangan', 'like', 'Penyesuaian Pembiayaan:%')
                        ->whereExists(function ($pb) {
                            $pb->select(DB::raw(1))
                                ->from('pembiayaan as p')
                                ->whereNull('p.deleted_at')
                                ->whereRaw("p.judul = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(cf.keterangan, ':', -1), '(', 1))");
                        });
                });
            })
            ->first();

        $pindahBukuTotals = DB::table('cashflows as cf')
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->selectRaw('
                COALESCE(SUM(CASE WHEN cf.cashflow = "in" THEN cf.nominal ELSE 0 END),0) as total_pemasukan,
                COALESCE(SUM(CASE WHEN cf.cashflow = "out" THEN cf.nominal ELSE 0 END),0) as total_pengeluaran
            ')
            ->whereNull('cf.idnota')
            ->where('cf.kode_transaksi', 'like', 'PBK-%')
            ->where('r.idcompany', session('active_company_id'))
            ->whereNull('r.idproject')
            ->whereBetween('cf.tanggal', [$startDate, $endDate])
            ->first();

        /**
         * ==================================================
         * 6. SALDO AKHIR
         * ==================================================
         */
        $lastCashflow = DB::table('cashflows as cf')
            ->join('rekening as r', 'cf.idrek', '=', 'r.idrek')
            ->where('r.idcompany', session('active_company_id'))
            ->whereNull('r.idproject')
            ->whereBetween('cf.tanggal', [$startDate, $endDate])
            ->orderBy('cf.tanggal', 'desc')
            ->orderBy('cf.id', 'desc')
            ->select('cf.saldo_akhir')
            ->first();

        return response()->json([
            'data' => $data,
            'total' => [
                'pemasukan'   => ($totals->total_pemasukan ?? 0) + ($pembiayaanTotals->total_pemasukan ?? 0) + ($pindahBukuTotals->total_pemasukan ?? 0),
                'pengeluaran' => ($totals->total_pengeluaran ?? 0) + ($pembiayaanTotals->total_pengeluaran ?? 0) + ($pindahBukuTotals->total_pengeluaran ?? 0),
                'saldo_akhir' => $lastCashflow->saldo_akhir ?? 0
            ]
        ]);
    }

    public function exportCashflowProjectExcel(Request $request)
    {
        $response = $this->cashflowProjectData($request)->getData(true);
        $rows = $this->flattenCashflowRowsForExcel($response['data'] ?? [], false);

        $headings = [
            'No',
            'No. Nota',
            'Tgl. Trans',
            'Kode Transaksi',
            'Nama Transaksi',
            'Pemasukan',
            'Pengeluaran',
            'Saldo',
            'Vendor',
            'Rekening',
            '#',
            'Kode Transaksi Detail',
            'Deskripsi',
            'Nominal',
            'Jumlah',
            'Total',
        ];

        $start = Carbon::parse($request->input('start_date', now()->format('Y-m-01')))->format('Ymd');
        $end = Carbon::parse($request->input('end_date', now()->format('Y-m-t')))->format('Ymd');
        $filename = "Cashflow_Project_{$start}_{$end}.xlsx";

        return Excel::download(new CashflowDetailExport($rows, $headings), $filename);
    }

    public function exportCashflowPTExcel(Request $request)
    {
        $response = $this->cashflowPTData($request)->getData(true);
        $rows = $this->flattenCashflowRowsForExcel($response['data'] ?? [], true);

        $headings = [
            'No',
            'No. Nota',
            'Tgl. Trans',
            'Kode Transaksi',
            'Nama Transaksi',
            'Pemasukan',
            'Pengeluaran',
            'Saldo',
            'Vendor',
            'Rekening',
            'PT/Company',
            '#',
            'Kode Transaksi Detail',
            'Deskripsi',
            'Nominal',
            'Jumlah',
            'Total',
        ];

        $start = Carbon::parse($request->input('start_date', now()->format('Y-m-01')))->format('Ymd');
        $end = Carbon::parse($request->input('end_date', now()->format('Y-m-t')))->format('Ymd');
        $filename = "Cashflow_PT_{$start}_{$end}.xlsx";

        return Excel::download(new CashflowDetailExport($rows, $headings), $filename);
    }

    // Fungsi view detail untuk PT (menggunakan fungsi yang sama dengan project)
    public function viewNotaDetailPT(Request $request)
    {
        try {
            $id = $request->id;
            
            if (!$id) {
                return response()->json([
                    'success' => false,
                    'message' => 'ID nota tidak valid'
                ], 400);
            }

            $nota = Nota::with([
                'companyUnit:id,company_name', // Relasi ke company unit untuk PT
                'vendor:id,namavendor',
                'rekening:idrek,norek,namarek',
                'transactions' => function($q) {
                    $q->with('kodeTransaksi:id,kodetransaksi,transaksi')
                    ->orderBy('id');
                },
                'payments' => function($q) {
                    $q->with('rekening:idrek,norek,namarek')
                    ->orderBy('tanggal');
                },
                'updateLogs' => function($q) {
                    $q->orderBy('created_at', 'desc');
                }
            ])->find($id);

            if (!$nota) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nota dengan ID ' . $id . ' tidak ditemukan'
                ], 404);
            }

            // Tentukan apakah ini nota PT atau Project
            $isPT = !is_null($nota->idcompany) && is_null($nota->idproject);
            $isProject = !is_null($nota->idproject);

            Log::info('Detail nota ditemukan', [
                'nota_id' => $id,
                'nota_no' => $nota->nota_no,
                'idcompany' => $nota->idcompany,
                'idproject' => $nota->idproject,
                'is_pt' => $isPT,
                'is_project' => $isProject
            ]);

            // Format data untuk response
            $formattedData = [
                'nota' => [
                    'id' => $nota->id,
                    'nota_no' => $nota->nota_no,
                    'tanggal' => date('d/m/Y', strtotime($nota->tanggal)),
                    'namatransaksi' => $nota->namatransaksi,
                    'status' => $nota->status,
                    'paymen_method' => $nota->paymen_method == 'cash' ? 'Cash' : 'Tempo',
                    'tgl_tempo' => $nota->tgl_tempo ? date('d/m/Y', strtotime($nota->tgl_tempo)) : '-',
                    'subtotal' => number_format($nota->subtotal, 0, ',', '.'),
                    'ppn' => number_format($nota->ppn, 0, ',', '.'),
                    'diskon' => number_format($nota->diskon, 0, ',', '.'),
                    'total' => number_format($nota->total, 0, ',', '.'),
                    'vendor' => $nota->vendor ? $nota->vendor->namavendor : '-',
                    'rekening' => $nota->rekening ? $nota->rekening->norek . ' - ' . $nota->rekening->namarek : '-',
                    'company' => $nota->companyUnit ? $nota->companyUnit->company_name : '-',
                    'project' => $nota->project ? $nota->project->namaproject : '-',
                    'type' => $isPT ? 'PT' : ($isProject ? 'Project' : 'Unknown'),
                    'namauser' => $nota->namauser,
                    'created_at' => date('d/m/Y H:i', strtotime($nota->created_at)),
                    'cashflow' => $nota->cashflow == 'in' ? 'Pemasukan' : 'Pengeluaran',
                ],
                'items' => [],
                'payments' => [],
                'logs' => []
            ];

            // Format items
            foreach ($nota->transactions as $item) {
                $formattedData['items'][] = [
                    'kodetransaksi' => $item->kodeTransaksi ? $item->kodeTransaksi->kodetransaksi : '-',
                    'namatransaksi' => $item->kodeTransaksi ? $item->kodeTransaksi->transaksi : '-',
                    'description' => $item->description,
                    'nominal' => number_format($item->nominal, 0, ',', '.'),
                    'jml' => number_format($item->jml, 0, ',', '.'),
                    'total' => number_format($item->total, 0, ',', '.'),
                ];
            }

            // Format payments
            foreach ($nota->payments as $payment) {
                $formattedData['payments'][] = [
                    'tanggal' => date('d/m/Y', strtotime($payment->tanggal)),
                    'rekening' => $payment->rekening ? $payment->rekening->norek . ' - ' . $payment->rekening->namarek : '-',
                    'jumlah' => number_format($payment->jumlah, 0, ',', '.'),
                ];
            }

            // Format logs
            foreach ($nota->updateLogs as $log) {
                $formattedData['logs'][] = [
                    'tanggal' => date('d/m/Y H:i', strtotime($log->created_at)),
                    'keterangan' => $log->update_log,
                ];
            }

            Log::info('Detail nota berhasil diambil', [
                'nota_id' => $id,
                'type' => $isPT ? 'PT' : 'Project',
                'total_items' => count($formattedData['items']),
                'total_payments' => count($formattedData['payments'])
            ]);

            return response()->json([
                'success' => true,
                'data' => $formattedData
            ]);

        } catch (\Exception $e) {
            Log::error('Error viewing nota detail:', [
                'error' => $e->getMessage(),
                'nota_id' => $request->id,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil detail nota: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Display laporan bookings
     */
    public function bookings(Request $request)
    {
        if ($request->ajax()) {
            return $this->getDataBookings($request);
        }
        
        $projects = Project::all();
        $statuses = ['active', 'canceled', 'expired', 'completed'];
        
        return view('laporan.bookings', compact('projects', 'statuses'));
    }
    
    /**
     * Get data for bookings report
     */
    private function getDataBookings(Request $request)
    {
        $query = Booking::with([
            'unitDetail.unit.project',
            'customer',
            'createdBy'
        ]);
        
        // Apply filters
        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_booking', '>=', $request->start_date);
        }
        
        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_booking', '<=', $request->end_date);
        }
        
        if ($request->filled('project_id')) {
            $query->whereHas('unitDetail.unit', function($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }
        
        if ($request->filled('status')) {
            $query->where('status_booking', $request->status);
        }
        
        return DataTables::of($query) // PERBAIKAN: HAPUS \App\Models\
            ->addIndexColumn()
            ->addColumn('project_name', function($row) {
                return $row->unitDetail->unit->project->namaproject ?? '-';
            })
            ->addColumn('unit_name', function($row) {
                return $row->unitDetail->unit->namaunit ?? '-';
            })
            ->addColumn('customer_name', function($row) {
                return $row->customer->nama_lengkap ?? '-';
            })
            ->addColumn('customer_nik', function($row) {
                return $row->customer->nik ?? '-';
            })
            ->addColumn('customer_hp', function($row) {
                return $row->customer->no_hp ?? '-';
            })
            ->addColumn('dp_formatted', function($row) {
                return 'Rp ' . number_format($row->dp_awal, 0, ',', '.');
            })
            ->addColumn('tanggal_booking_formatted', function($row) {
                return $row->tanggal_booking ? date('d/m/Y', strtotime($row->tanggal_booking)) : '-';
            })
            ->addColumn('tanggal_jatuh_tempo_formatted', function($row) {
                return $row->tanggal_jatuh_tempo ? date('d/m/Y', strtotime($row->tanggal_jatuh_tempo)) : '-';
            })
            ->addColumn('status_badge', function($row) {
                $badgeClass = [
                    'active' => 'bg-success',
                    'canceled' => 'bg-danger',
                    'expired' => 'bg-warning',
                    'completed' => 'bg-info'
                ][$row->status_booking] ?? 'bg-secondary';
                
                return '<span class="badge ' . $badgeClass . '">' . ucfirst($row->status_booking) . '</span>';
            })
            ->addColumn('created_by_name', function($row) {
                return $row->createdBy->name ?? '-';
            })
            ->rawColumns(['status_badge'])
            ->make(true);
    }
    
    /**
     * Export bookings to PDF
     */
    public function exportBookingsPDF(Request $request)
    {
        $query = Booking::with([
            'unitDetail.unit.project',
            'customer',
            'createdBy'
        ]);
        
        // Apply filters
        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_booking', '>=', $request->start_date);
        }
        
        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_booking', '<=', $request->end_date);
        }
        
        if ($request->filled('project_id')) {
            $query->whereHas('unitDetail.unit', function($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }
        
        if ($request->filled('status')) {
            $query->where('status_booking', $request->status);
        }
        
        $bookings = $query->get();
        
        // Calculate totals
        $totalDp = $bookings->sum('dp_awal');
        $totalBookings = $bookings->count();
        
        $data = [
            'bookings' => $bookings,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'total_dp' => $totalDp,
            'total_bookings' => $totalBookings,
            'filter_project' => $request->project_id ? Project::find($request->project_id)->namaproject ?? 'Semua' : 'Semua',
            'filter_status' => $request->status ? ucfirst($request->status) : 'Semua'
        ];
        
        $pdf = PDF::loadView('laporan.pdf.bookings', $data);
        
        $filename = 'laporan-bookings-' . date('Y-m-d') . '.pdf';
        return $pdf->download($filename);
    }
    
    /**
     * Display laporan penjualan
     */
    public function penjualan(Request $request)
    {
        if ($request->ajax()) {
            return $this->getDataPenjualan($request);
        }
        
        $projects = Project::all();
        
        return view('laporan.penjualan', compact('projects'));
    }
    
    /**
     * Get data for penjualan report
     */
    private function getDataPenjualan(Request $request)
    {
        $query = Penjualan::with([
            'unitDetail.unit.project',
            'customer'
        ]);
        
        // Apply filters
        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_akad', '>=', $request->start_date);
        }
        
        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_akad', '<=', $request->end_date);
        }
        
        if ($request->filled('project_id')) {
            $query->whereHas('unitDetail.unit', function($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }
        
        if ($request->filled('metode_pembayaran')) {
            $query->where('metode_pembayaran', $request->metode_pembayaran);
        }
        
        return DataTables::of($query) // PERBAIKAN: HAPUS \App\Models\
            ->addIndexColumn()
            ->addColumn('project_name', function($row) {
                return $row->unitDetail->unit->project->namaproject ?? '-';
            })
            ->addColumn('unit_name', function($row) {
                return $row->unitDetail->unit->namaunit ?? '-';
            })
            ->addColumn('customer_name', function($row) {
                return $row->customer->nama_lengkap ?? '-';
            })
            ->addColumn('customer_nik', function($row) {
                return $row->customer->nik ?? '-';
            })
            ->addColumn('harga_jual_formatted', function($row) {
                return 'Rp ' . number_format($row->harga_jual, 0, ',', '.');
            })
            ->addColumn('dp_awal_formatted', function($row) {
                return $row->dp_awal ? 'Rp ' . number_format($row->dp_awal, 0, ',', '.') : '-';
            })
            ->addColumn('tanggal_akad_formatted', function($row) {
                return $row->tanggal_akad ? date('d/m/Y', strtotime($row->tanggal_akad)) : '-';
            })
            ->addColumn('metode_badge', function($row) {
                $badgeClass = [
                    'cash' => 'bg-success',
                    'kredit' => 'bg-primary'
                ][$row->metode_pembayaran] ?? 'bg-secondary';
                
                return '<span class="badge ' . $badgeClass . '">' . ucfirst($row->metode_pembayaran) . '</span>';
            })
            ->addColumn('kredit_info', function($row) {
                if ($row->metode_pembayaran === 'kredit') {
                    return $row->bank_kredit . ' (' . $row->tenor_kredit . ' bulan)';
                }
                return '-';
            })
            ->rawColumns(['metode_badge'])
            ->make(true);
    }
    
    /**
     * Export penjualan to PDF
     */
    public function exportPenjualanPDF(Request $request)
    {
        $query = Penjualan::with([
            'unitDetail.unit.project',
            'customer'
        ]);
        
        // Apply filters
        if ($request->filled('start_date')) {
            $query->whereDate('tanggal_akad', '>=', $request->start_date);
        }
        
        if ($request->filled('end_date')) {
            $query->whereDate('tanggal_akad', '<=', $request->end_date);
        }
        
        if ($request->filled('project_id')) {
            $query->whereHas('unitDetail.unit', function($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }
        
        if ($request->filled('metode_pembayaran')) {
            $query->where('metode_pembayaran', $request->metode_pembayaran);
        }
        
        $penjualans = $query->get();
        
        // Calculate totals
        $totalHargaJual = $penjualans->sum('harga_jual');
        $totalDp = $penjualans->sum('dp_awal');
        $totalPenjualan = $penjualans->count();
        
        $data = [
            'penjualans' => $penjualans,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
            'total_harga_jual' => $totalHargaJual,
            'total_dp' => $totalDp,
            'total_penjualan' => $totalPenjualan,
            'filter_project' => $request->project_id ? Project::find($request->project_id)->namaproject ?? 'Semua' : 'Semua',
            'filter_metode' => $request->metode_pembayaran ? ucfirst($request->metode_pembayaran) : 'Semua'
        ];
        
        $pdf = PDF::loadView('laporan.pdf.penjualan', $data);
        
        $filename = 'laporan-penjualan-' . date('Y-m-d') . '.pdf';
        return $pdf->download($filename);
    }

    public function unitStatusUpdates(Request $request)
    {
        if ($request->ajax()) {
            return $this->getUnitStatusUpdatesData($request);
        }

        $projects = Project::orderBy('namaproject')->get();
        $units = Unit::orderBy('namaunit')->get(['id', 'namaunit', 'blok', 'idproject']);
        $statuses = [
            'tersedia',
            'booking_unit',
            'bi_check',
            'pemberkasan_bank',
            'pemberkasan_notaris',
            'acc',
            'tidak_acc',
            'akad',
            'pencairan',
            'bast',
            'terjual',
        ];

        return view('laporan.unit_status_updates', compact('projects', 'units', 'statuses'));
    }

    private function getUnitStatusUpdatesData(Request $request)
    {
        $query = UnitDetailUpdateLog::with([
            'unitDetail.unit.project',
            'unitDetail.unit.jenisUnit',
            'unitDetail.customer',
        ]);

        if ($request->filled('start_date')) {
            $query->whereDate('updatetime', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('updatetime', '<=', $request->end_date);
        }

        if ($request->filled('project_id')) {
            $query->whereHas('unitDetail.unit', function ($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }

        if ($request->filled('unit_id')) {
            $query->whereHas('unitDetail', function ($q) use ($request) {
                $q->where('idunit', $request->unit_id);
            });
        }

        if ($request->filled('status')) {
            $query->where(function ($q) use ($request) {
                $q->where('old_status', $request->status)
                    ->orWhere('new_status', $request->status);
            });
        }

        if ($request->filled('update_user')) {
            $query->where('update_user', 'like', '%' . $request->update_user . '%');
        }

        $query->orderByDesc('updatetime')->orderByDesc('created_at');

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('tanggal_update_formatted', function ($row) {
                return $row->updatetime ? Carbon::parse($row->updatetime)->format('d/m/Y H:i') : '-';
            })
            ->addColumn('project_name', function ($row) {
                return $row->unitDetail->unit->project->namaproject ?? '-';
            })
            ->addColumn('unit_name', function ($row) {
                return $row->unitDetail->unit->namaunit ?? '-';
            })
            ->addColumn('blok', function ($row) {
                return $row->unitDetail->unit->blok ?? '-';
            })
            ->addColumn('jenis_unit', function ($row) {
                return $row->unitDetail->unit->jenisUnit->jenisunit ?? '-';
            })
            ->addColumn('no_rumah', function ($row) {
                return $row->unitDetail->no_rumah ?? '-';
            })
            ->addColumn('customer_name', function ($row) {
                return $row->unitDetail->customer->nama_lengkap ?? '-';
            })
            ->addColumn('old_status_badge', function ($row) {
                return $this->formatUnitStatusBadge($row->old_status);
            })
            ->addColumn('new_status_badge', function ($row) {
                return $this->formatUnitStatusBadge($row->new_status);
            })
            ->rawColumns(['old_status_badge', 'new_status_badge'])
            ->make(true);
    }

    private function formatUnitStatusBadge($status)
    {
        $badgeClass = match ($status) {
            'tersedia' => 'bg-success',
            'booking_unit', 'bi_check', 'pemberkasan_bank', 'pemberkasan_notaris', 'akad', 'pencairan' => 'bg-warning text-dark',
            'acc' => 'bg-info',
            'bast' => 'bg-primary',
            'terjual', 'tidak_acc' => 'bg-danger',
            default => 'bg-secondary',
        };

        $label = match ($status) {
            'booking_unit' => 'Booking Unit',
            'bi_check' => 'BI Check',
            'pemberkasan_bank' => 'Pemberkasan Bank',
            'pemberkasan_notaris' => 'Pemberkasan Notaris',
            'tidak_acc' => 'Tidak ACC',
            default => ucfirst(str_replace('_', ' ', (string) $status)),
        };

        return '<span class="badge ' . $badgeClass . '">' . e($label) . '</span>';
    }
    
    /**
     * Get statistics for dashboard
     */
    public function getStatistics(Request $request)
    {
        $startDate = $request->start_date ?? date('Y-m-01');
        $endDate = $request->end_date ?? date('Y-m-t');
        
        // Bookings statistics
        $bookingsQuery = Booking::whereBetween('tanggal_booking', [$startDate, $endDate]);
        
        if ($request->filled('project_id')) {
            $bookingsQuery->whereHas('unitDetail.unit', function($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }
        
        $totalBookings = $bookingsQuery->count();
        $totalDpBookings = $bookingsQuery->sum('dp_awal');
        
        $activeBookings = $bookingsQuery->where('status_booking', 'active')->count();
        $canceledBookings = $bookingsQuery->where('status_booking', 'canceled')->count();
        $completedBookings = $bookingsQuery->where('status_booking', 'completed')->count();
        
        // Penjualan statistics
        $penjualanQuery = Penjualan::whereBetween('tanggal_akad', [$startDate, $endDate]);
        
        if ($request->filled('project_id')) {
            $penjualanQuery->whereHas('unitDetail.unit', function($q) use ($request) {
                $q->where('idproject', $request->project_id);
            });
        }
        
        $totalPenjualan = $penjualanQuery->count();
        $totalHargaJual = $penjualanQuery->sum('harga_jual');
        $totalDpPenjualan = $penjualanQuery->sum('dp_awal');
        
        $cashSales = $penjualanQuery->where('metode_pembayaran', 'cash')->count();
        $creditSales = $penjualanQuery->where('metode_pembayaran', 'kredit')->count();
        
        return response()->json([
            'success' => true,
            'data' => [
                'bookings' => [
                    'total' => $totalBookings,
                    'total_dp' => $totalDpBookings,
                    'active' => $activeBookings,
                    'canceled' => $canceledBookings,
                    'completed' => $completedBookings,
                ],
                'penjualan' => [
                    'total' => $totalPenjualan,
                    'total_harga_jual' => $totalHargaJual,
                    'total_dp' => $totalDpPenjualan,
                    'cash' => $cashSales,
                    'credit' => $creditSales,
                ]
            ]
        ]);
    }

    /**
     * Halaman laporan Neraca
     */
    public function neraca()
    {
        $startDate = now()->startOfMonth()->format('Y-m-d');
        $endDate = now()->endOfMonth()->format('Y-m-d');
        $module = session('active_project_module');
        $canReopenReports = auth()->user()->hasRole('keuangan');

        return view('transaksi.laporan.neraca', compact('startDate', 'endDate', 'module', 'canReopenReports'));
    }

    /**
     * Data laporan Neraca (Aktiva vs Pasiva)
     */
    public function neracaData(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));

        if (empty($startDate) || empty($endDate)) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal awal dan akhir harus diisi'
            ], 400);
        }

        try {
            $scopeId = $this->getNeracaScopeId($module);
            if (!$request->boolean('_recalculate')) {
                $savedState = $this->findFinancialReportState('neraca', $module, $scopeId, $startDate, $endDate);
                if ($savedState) {
                    return response()->json(array_merge($savedState->payload, [
                        'workflow' => $this->financialReportWorkflow($savedState),
                        'row_values' => $savedState->row_values ?? [],
                    ]));
                }
            }

            if ($module == 'project') {
                $saldoData = $this->getNeracaSaldoProject($startDate, $endDate);
            } elseif ($module == 'company') {
                $saldoData = $this->getNeracaSaldoCompany($startDate, $endDate);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Module tidak dikenali'
                ], 400);
            }

            $this->appendConstructionPayableAccount($saldoData['accounts'], $module, $endDate);
            $neracaData = $this->buildNeracaFromSaldo($saldoData['accounts']);

            if (in_array($module, ['company', 'project'], true)) {
                $customAktiva = $this->buildAktivaTemplate($module, $endDate);
                $neracaData['data']['aktiva'] = $customAktiva['rows'];
                $neracaData['data']['aktiva_groups'] = $customAktiva['groups'];
                $neracaData['summary']['total_aktiva_raw'] = $customAktiva['total_raw'];
                $neracaData['summary']['total_aktiva'] = number_format($customAktiva['total_raw'], 0, ',', '.');
                $neracaData['summary']['balance'] = abs($customAktiva['total_raw'] - ($neracaData['summary']['total_pasiva_raw'] ?? 0)) < 0.5;
                $neracaData['summary']['difference_raw'] = abs($customAktiva['total_raw'] - ($neracaData['summary']['total_pasiva_raw'] ?? 0));
                $neracaData['summary']['difference'] = number_format($neracaData['summary']['difference_raw'], 0, ',', '.');
            }

            return response()->json([
                'success' => true,
                'data' => $neracaData['data'],
                'summary' => $neracaData['summary'],
                'pembiayaan' => [
                    'hutang_jangka_panjang_raw' => $this->getPembiayaanOutstandingValue($module, $endDate),
                    'margin_laba_rugi_raw' => $this->getPembiayaanMarginValue($startDate, $endDate, $module),
                ],
                'construction_payable' => [
                    'hutang_usaha_raw' => $this->getConstructionPayableValue($module, $endDate),
                ],
                'period' => [
                    'start' => $startDate,
                    'end' => $endDate,
                    'module' => $module
                ],
                'adjustments' => $this->getNeracaAdjustments($module, $startDate, $endDate),
                'workflow' => ['status' => null, 'can_reopen' => false],
                'row_values' => [],
                'opening_balances' => $this->getPreviousFinalNeracaValues($module, $scopeId, $startDate),
            ]);
        } catch (\Exception $e) {
            \Log::error('Error generating neraca:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: ' . $e->getMessage()
            ], 500);
        }
    }

    public function saveFinancialReportDraft(Request $request)
    {
        return $this->storeFinancialReportState($request, 'draft');
    }

    public function finalizeFinancialReport(Request $request)
    {
        return $this->storeFinancialReportState($request, 'final');
    }

    private function storeFinancialReportState(Request $request, string $status)
    {
        $data = $request->validate([
            'report_type' => 'required|in:neraca,laba_rugi',
            'module' => 'required|in:project,company',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'adjustments' => 'nullable|array',
        ]);

        try {
            $scopeId = $this->getNeracaScopeId($data['module']);
            $adjustments = $this->validateReportAdjustments($data['report_type'], $data['adjustments'] ?? []);
            $existingState = $this->findFinancialReportState(
                $data['report_type'],
                $data['module'],
                $scopeId,
                $data['start_date'],
                $data['end_date']
            );
            abort_if($existingState && $existingState->status === 'final', 409, 'Laporan sudah final. Minta role keuangan untuk membuka kembali.');

            if ($data['report_type'] === 'neraca') {
                $freshResponse = $this->neracaData(new Request([
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'module' => $data['module'],
                    '_recalculate' => true,
                ]))->getData(true);
                if (!($freshResponse['success'] ?? false)) {
                    throw new \Exception($freshResponse['message'] ?? 'Gagal menghitung laporan Neraca.');
                }

                $payload = $freshResponse;
                unset($payload['workflow'], $payload['row_values']);
                $payload['adjustments'] = collect($adjustments)
                    ->mapWithKeys(fn ($row) => [$row['side'] . ':' . $row['row_key'] => $row])
                    ->all();

                $neracaReport = $this->buildNeracaTemplateReport(
                    $data['start_date'],
                    $data['end_date'],
                    $data['module'],
                    false
                );
                $this->applySubmittedNeracaAdjustments($neracaReport, $adjustments);
                $rowValues = $this->makeNeracaSnapshotValues($neracaReport);
                $payload['summary']['total_aktiva_raw'] = $neracaReport['total_aktiva'];
                $payload['summary']['total_pasiva_raw'] = $neracaReport['total_pasiva'];
                $payload['summary']['total_aktiva'] = number_format($neracaReport['total_aktiva'], 0, ',', '.');
                $payload['summary']['total_pasiva'] = number_format($neracaReport['total_pasiva'], 0, ',', '.');
                $payload['summary']['balance'] = abs($neracaReport['total_aktiva'] - $neracaReport['total_pasiva']) < 0.5;
                $payload['summary']['difference_raw'] = abs($neracaReport['total_aktiva'] - $neracaReport['total_pasiva']);
                $payload['summary']['difference'] = number_format($payload['summary']['difference_raw'], 0, ',', '.');
            } else {
                $freshResponse = $this->labaRugiData(new Request([
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'module' => $data['module'],
                    '_recalculate' => true,
                ]))->getData(true);
                if (!($freshResponse['success'] ?? false)) {
                    throw new \Exception($freshResponse['message'] ?? 'Gagal menghitung laporan Laba Rugi.');
                }

                $payload = $freshResponse;
                unset($payload['workflow'], $payload['row_values']);
                $rowValues = [];
            }

            DB::transaction(function () use ($data, $scopeId, $status, $adjustments, $payload, $rowValues) {
                $state = $this->findFinancialReportState(
                    $data['report_type'],
                    $data['module'],
                    $scopeId,
                    $data['start_date'],
                    $data['end_date'],
                    true
                );

                if ($state && $state->status === 'final') {
                    abort(409, 'Laporan sudah final. Minta role keuangan untuk membuka kembali.');
                }

                $state = FinancialReportState::updateOrCreate(
                    [
                        'report_type' => $data['report_type'],
                        'module' => $data['module'],
                        'scope_id' => $scopeId,
                        'start_date' => $data['start_date'],
                        'end_date' => $data['end_date'],
                    ],
                    [
                        'status' => $status,
                        'payload' => $payload,
                        'row_values' => $rowValues,
                        'finalized_by' => $status === 'final' ? auth()->id() : null,
                        'finalized_at' => $status === 'final' ? now() : null,
                    ]
                );

                if ($data['report_type'] === 'neraca') {
                    NeracaAdjustment::query()
                        ->where('module', $data['module'])
                        ->where('scope_id', $scopeId)
                        ->whereDate('start_date', $data['start_date'])
                        ->whereDate('end_date', $data['end_date'])
                        ->delete();

                    foreach ($adjustments as $adjustment) {
                        NeracaAdjustment::create([
                            'module' => $data['module'],
                            'scope_id' => $scopeId,
                            'start_date' => $data['start_date'],
                            'end_date' => $data['end_date'],
                            'side' => $adjustment['side'],
                            'row_key' => $adjustment['row_key'],
                            'label' => $adjustment['label'],
                            'value' => $adjustment['value'],
                            'created_by' => auth()->id(),
                            'updated_by' => auth()->id(),
                        ]);
                    }
                }
            });

            return response()->json(['success' => true, 'status' => $status]);
        } catch (\Exception $e) {
            if (
                $e instanceof \Symfony\Component\HttpKernel\Exception\HttpException
                || $e instanceof \Illuminate\Validation\ValidationException
            ) {
                throw $e;
            }

            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan laporan: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function reopenFinancialReport(Request $request)
    {
        abort_unless(auth()->user()->hasRole('keuangan'), 403, 'Hanya role keuangan yang dapat membuka kembali laporan final.');

        $data = $request->validate([
            'report_type' => 'required|in:neraca,laba_rugi',
            'module' => 'required|in:project,company',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);
        $scopeId = $this->getNeracaScopeId($data['module']);

        $state = $this->findFinancialReportState(
            $data['report_type'],
            $data['module'],
            $scopeId,
            $data['start_date'],
            $data['end_date']
        );
        abort_unless($state && $state->status === 'final', 409, 'Laporan final tidak ditemukan.');

        $state->update([
            'status' => 'draft',
            'reopened_by' => auth()->id(),
            'reopened_at' => now(),
        ]);

        return response()->json(['success' => true, 'status' => 'draft']);
    }

    public function resetFinancialReport(Request $request)
    {
        $data = $request->validate([
            'report_type' => 'required|in:neraca,laba_rugi',
            'module' => 'required|in:project,company',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);
        $scopeId = $this->getNeracaScopeId($data['module']);

        DB::transaction(function () use ($data, $scopeId) {
            $state = $this->findFinancialReportState(
                $data['report_type'],
                $data['module'],
                $scopeId,
                $data['start_date'],
                $data['end_date'],
                true
            );
            abort_if($state && $state->status === 'final', 409, 'Laporan final harus dibuka kembali sebelum direset.');
            $state?->delete();

            if ($data['report_type'] === 'neraca') {
                NeracaAdjustment::query()
                    ->where('module', $data['module'])
                    ->where('scope_id', $scopeId)
                    ->whereDate('start_date', $data['start_date'])
                    ->whereDate('end_date', $data['end_date'])
                    ->delete();
            }
        });

        return response()->json(['success' => true]);
    }

    public function exportNeracaExcel(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        $report = $this->buildNeracaTemplateReport($startDate, $endDate, $module);

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Neraca');
        $sheet->setCellValue('A1', 'Laporan Neraca');
        $sheet->setCellValue('A2', 'Periode: ' . $startDate . ' s/d ' . $endDate);
        $sheet->setCellValue('A3', 'Module: ' . ($module === 'company' ? 'PT/Company' : 'Project'));
        $sheet->setCellValue('A5', 'AKTIVA');
        $sheet->setCellValue('D5', 'PASIVA');
        $sheet->fromArray(['No', 'Akun', 'Nilai', 'No', 'Akun', 'Nilai'], null, 'A6');

        $row = 7;
        $maxRows = max(count($report['aktiva_rows']), count($report['pasiva_rows']));
        for ($i = 0; $i < $maxRows; $i++) {
            $aktiva = $report['aktiva_rows'][$i] ?? ['no' => '', 'label' => '', 'value' => null];
            $pasiva = $report['pasiva_rows'][$i] ?? ['no' => '', 'label' => '', 'value' => null];

            $sheet->setCellValue('A' . $row, $aktiva['no']);
            $sheet->setCellValue('B' . $row, $aktiva['label']);
            $sheet->setCellValue('C' . $row, $aktiva['value']);
            $sheet->setCellValue('D' . $row, $pasiva['no']);
            $sheet->setCellValue('E' . $row, $pasiva['label']);
            $sheet->setCellValue('F' . $row, $pasiva['value']);
            $row++;
        }

        $sheet->setCellValue('B' . $row, 'Total Aktiva');
        $sheet->setCellValue('C' . $row, $report['total_aktiva']);
        $sheet->setCellValue('E' . $row, 'Total Pasiva');
        $sheet->setCellValue('F' . $row, $report['total_pasiva']);
        $sheet->getStyle('A1:F6')->getFont()->setBold(true);
        $sheet->getStyle('C7:C' . $row)->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle('F7:F' . $row)->getNumberFormat()->setFormatCode('#,##0');
        foreach (range('A', 'F') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $filename = 'laporan-neraca-' . $module . '-' . $startDate . '-' . $endDate . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function printNeraca(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        $report = $this->buildNeracaTemplateReport($startDate, $endDate, $module);

        $pdf = \PDF::loadView('transaksi.laporan.pdf.neraca', [
            'report' => $report,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'module' => $module,
        ])->setPaper('a4', 'landscape');

        return $pdf->stream('laporan-neraca-' . $module . '-' . $startDate . '-' . $endDate . '.pdf');
    }

    private function buildNeracaTemplateReport(
        string $startDate,
        string $endDate,
        string $module,
        bool $useSavedState = true
    ): array
    {
        if ($module === 'project') {
            $saldoData = $this->getNeracaSaldoProject($startDate, $endDate);
        } elseif ($module === 'company') {
            $saldoData = $this->getNeracaSaldoCompany($startDate, $endDate);
        } else {
            throw new \Exception('Module tidak dikenali');
        }

        $this->appendConstructionPayableAccount($saldoData['accounts'], $module, $endDate);
        $neracaData = $this->buildNeracaFromSaldo($saldoData['accounts']);
        $customAktiva = $this->buildAktivaTemplate($module, $endDate);
        $aktivaGroups = $customAktiva['groups'];
        $aktivaMap = $this->makeNeracaValueMap($customAktiva['groups']);
        $pasivaMap = $this->makeNeracaValueMap($neracaData['data']['pasiva_groups']);
        $hutangPembiayaan = max(0, $this->getPembiayaanOutstandingValue($module, $endDate));
        $hutangUsahaKonstruksi = $this->getConstructionPayableValue($module, $endDate);
        $hutangUsahaValue = (float) ($pasivaMap['hutang usaha'] ?? 0);
        if (!array_key_exists('hutang usaha konstruksi', $pasivaMap)) {
            $hutangUsahaValue += $hutangUsahaKonstruksi;
        }

        $aktivaRows = [
            ['no' => 'a.', 'label' => 'Aktiva Lancar', 'value' => null, 'is_header' => true],
            ['no' => '1', 'label' => 'Kas dan Bank (saldo)', 'value' => $aktivaMap['kas dan bank (saldo)'] ?? 0, 'system_balance' => true],
            ['no' => '2', 'label' => 'Piutang Usaha', 'value' => $aktivaMap['piutang usaha'] ?? 0, 'system_balance' => true],
            ['no' => '3', 'label' => 'Biaya Dibayar Dimuka', 'value' => $aktivaMap['biaya dibayar dimuka'] ?? 0],
            ['no' => '4', 'label' => 'Uang Muka Pembelian', 'value' => $aktivaMap['uang muka pembelian'] ?? 0, 'system_balance' => true],
            ['no' => '5', 'label' => 'Sewa Dibayar Dimuka', 'value' => $aktivaMap['sewa dibayar dimuka'] ?? 0, 'system_balance' => true],
            ['no' => '6', 'label' => 'Persediaan Real Estate (Tanah & Bangunan Siap Jual)', 'value' => $aktivaMap['persediaan real estate (tanah & bangunan siap jual)'] ?? 0],
            ['no' => '', 'label' => 'Bangunan', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Lancar', 'Bangunan')],
            ['no' => '', 'label' => 'Bahan Baku', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Lancar', 'Bahan Baku')],
            ['no' => '', 'label' => 'Tanah', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Lancar', 'Tanah')],
            ['no' => '', 'label' => 'Sub Total Aktiva Lancar', 'value' => 0, 'is_subtotal' => true],
            ['no' => 'b.', 'label' => 'Aktiva Tetap', 'value' => null, 'is_header' => true],
            ['no' => '1', 'label' => 'Tanah', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Tanah'), 'system_balance' => true],
            ['no' => '2', 'label' => 'Bangunan', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Bangunan'), 'system_balance' => true],
            ['no' => '3', 'label' => 'Inventaris Kantor', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Inventaris Kantor'), 'system_balance' => true],
            ['no' => '4', 'label' => 'Kendaraan', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Kendaraan'), 'system_balance' => true],
            ['no' => '5', 'label' => 'Peralatan Kantor', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Peralatan Kantor'), 'system_balance' => true],
            ['no' => '6', 'label' => 'Peralatan Proyek', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Peralatan Proyek'), 'system_balance' => true],
            ['no' => '7', 'label' => 'Akumulasi Penyusutan (-)', 'value' => $this->getNeracaGroupItemValue($aktivaGroups, 'Aktiva Tetap', 'Akumulasi Penyusutan (-)'), 'is_contra' => true, 'system_balance' => true],
            ['no' => '', 'label' => 'Sub Total Aktiva Tetap', 'value' => 0, 'is_subtotal' => true],
            ['no' => 'c.', 'label' => 'Aktiva Lancar Lainnya', 'value' => null, 'is_header' => true],
            ['no' => '1', 'label' => 'Piutang Pengurus', 'value' => 0],
            ['no' => '2', 'label' => 'Piutang Karyawan', 'value' => 0],
            ['no' => '3', 'label' => 'Piutang Lainnya', 'value' => 0],
            ['no' => '4', 'label' => 'Piutang Antar Perusahaan', 'value' => 0],
            ['no' => '', 'label' => 'Sub Total Aktiva Lancar Lainnya', 'value' => 0, 'is_subtotal' => true],
        ];

        $pasivaRows = [
            ['no' => 'd.', 'label' => 'Hutang Jangka Pendek', 'value' => null, 'is_header' => true],
            ['no' => '1', 'label' => 'Hutang Usaha', 'value' => $hutangUsahaValue, 'system_balance' => $hutangUsahaKonstruksi > 0, 'system_value' => $hutangUsahaKonstruksi > 0],
            ['no' => '2', 'label' => 'Hutang Bank', 'value' => $pasivaMap['hutang bank'] ?? 0],
            ['no' => '3', 'label' => 'Hutang Pembiayaan', 'value' => 0],
            ['no' => '4', 'label' => 'Hutang Pajak', 'value' => $pasivaMap['hutang pajak'] ?? 0],
            ['no' => '5', 'label' => 'Hutang Aset', 'value' => $pasivaMap['hutang aset'] ?? 0],
            ['no' => '6', 'label' => 'Uang muka yang diterima (Pendapatan diterima dimuka)', 'value' => $pasivaMap['uang muka yang diterima (pendapatan diterima dimuka)'] ?? 0],
            ['no' => '7', 'label' => 'Hutang Lain-Lain', 'value' => $pasivaMap['hutang lain-lain'] ?? 0],
            ['no' => '', 'label' => 'Sub Total Hutang Jangka Pendek', 'value' => 0, 'is_subtotal' => true],
            ['no' => 'e.', 'label' => 'Hutang Jangka Panjang', 'value' => null, 'is_header' => true],
            ['no' => '1', 'label' => 'Hutang Usaha', 'value' => $pasivaMap['hutang usaha (jangka panjang)'] ?? 0],
            ['no' => '2', 'label' => 'Hutang Bank', 'value' => $pasivaMap['hutang bank (jangka panjang)'] ?? 0],
            ['no' => '3', 'label' => 'Hutang Pembiayaan', 'value' => $hutangPembiayaan, 'system_balance' => true, 'system_value' => true],
            ['no' => '4', 'label' => 'Hutang Pajak', 'value' => $pasivaMap['hutang pajak (jangka panjang)'] ?? 0],
            ['no' => '5', 'label' => 'Hutang Aset', 'value' => $pasivaMap['hutang aset (jangka panjang)'] ?? 0],
            ['no' => '6', 'label' => 'Hutang Lain - lain', 'value' => $pasivaMap['hutang lain - lain (jangka panjang)'] ?? 0],
            ['no' => '', 'label' => 'Sub Total Hutang Jangka Panjang', 'value' => 0, 'is_subtotal' => true],
            ['no' => 'f.', 'label' => 'Ekuitas', 'value' => null, 'is_header' => true],
            ['no' => '1', 'label' => 'Modal Disetor', 'value' => $pasivaMap['modal disetor'] ?? 0],
            ['no' => '2', 'label' => 'Laba Ditahan', 'value' => $pasivaMap['laba ditahan'] ?? 0],
            ['no' => '', 'label' => 'Sub Total Ekuitas', 'value' => 0, 'is_subtotal' => true],
        ];

        $this->recalculateNeracaTemplateSubtotals($aktivaRows);
        $this->recalculateNeracaTemplateSubtotals($pasivaRows);

        $report = [
            'aktiva_rows' => $aktivaRows,
            'pasiva_rows' => $pasivaRows,
            'total_aktiva' => $this->sumNeracaLeafRows($aktivaRows),
            'total_pasiva' => $this->sumNeracaLeafRows($pasivaRows),
            'hutang_pembiayaan_jangka_panjang' => $hutangPembiayaan,
        ];

        $scopeId = $this->getNeracaScopeId($module);
        $state = $this->findFinancialReportState('neraca', $module, $scopeId, $startDate, $endDate);
        if ($state && $useSavedState) {
            $this->applyNeracaSnapshotValues($report, $state->row_values ?? [], false);
        } else {
            $this->applyNeracaSnapshotValues(
                $report,
                $this->getPreviousFinalNeracaValues($module, $scopeId, $startDate),
                true
            );
        }

        return $report;
    }

    private function applySubmittedNeracaAdjustments(array &$report, array $adjustments): void
    {
        $rowsBySide = [
            'aktiva' => 'aktiva_rows',
            'pasiva' => 'pasiva_rows',
        ];

        foreach ($adjustments as $adjustment) {
            $side = $adjustment['side'];
            $rowsKey = $rowsBySide[$side];
            if (!preg_match('/^(aktiva|pasiva)-(\d+)-/', $adjustment['row_key'], $matches) || $matches[1] !== $side) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'adjustments' => 'Format baris penyesuaian Neraca tidak valid.',
                ]);
            }

            $index = (int) $matches[2];
            $row = $report[$rowsKey][$index] ?? null;

            if (
                !$row
                || !empty($row['is_header'])
                || !empty($row['is_subtotal'])
                || !empty($row['system_value'])
                || $this->makeNeracaRowKey($side, $index, (string) $row['label']) !== $adjustment['row_key']
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'adjustments' => 'Nilai penyesuaian mengacu pada baris Neraca yang tidak dapat diedit.',
                ]);
            }

            $report[$rowsKey][$index]['value'] = abs((float) $adjustment['value']);
        }

        $this->recalculateNeracaTemplateSubtotals($report['aktiva_rows']);
        $this->recalculateNeracaTemplateSubtotals($report['pasiva_rows']);
        $report['total_aktiva'] = $this->sumNeracaLeafRows($report['aktiva_rows']);
        $report['total_pasiva'] = $this->sumNeracaLeafRows($report['pasiva_rows']);
    }

    private function makeNeracaSnapshotValues(array $report): array
    {
        $values = [];
        foreach (['aktiva' => 'aktiva_rows', 'pasiva' => 'pasiva_rows'] as $side => $rowsKey) {
            foreach ($report[$rowsKey] as $index => $row) {
                $values[] = [
                    'side' => $side,
                    'index' => $index,
                    'label' => $row['label'],
                    'value' => $row['value'],
                ];
            }
        }

        return $values;
    }

    private function makeNeracaRowKey(string $side, int $index, string $label): string
    {
        $normalized = str_replace('&nbsp;', ' ', $label);
        $normalized = strtolower(trim(preg_replace('/\s+/', ' ', $normalized)));
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', $normalized), '-');

        return $side . '-' . $index . '-' . $slug;
    }

    private function applyNeracaSnapshotValues(array &$report, array $rowValues, bool $add): void
    {
        foreach (['aktiva' => 'aktiva_rows', 'pasiva' => 'pasiva_rows'] as $side => $rowsKey) {
            foreach ($rowValues as $savedRow) {
                if (($savedRow['side'] ?? null) !== $side || !is_numeric($savedRow['value'] ?? null)) {
                    continue;
                }

                $index = (int) ($savedRow['index'] ?? -1);
                if (!isset($report[$rowsKey][$index]) || !empty($report[$rowsKey][$index]['is_header'])) {
                    continue;
                }

                if ($add && !empty($report[$rowsKey][$index]['system_balance'])) {
                    continue;
                }

                $value = (float) $savedRow['value'];
                $report[$rowsKey][$index]['value'] = $add
                    ? (float) ($report[$rowsKey][$index]['value'] ?? 0) + $value
                    : $value;
            }

            $this->recalculateNeracaTemplateSubtotals($report[$rowsKey]);
        }

        $report['total_aktiva'] = $this->sumNeracaLeafRows($report['aktiva_rows']);
        $report['total_pasiva'] = $this->sumNeracaLeafRows($report['pasiva_rows']);
    }

    private function makeNeracaValueMap(array $groups): array
    {
        $map = [];
        foreach ($groups as $group) {
            $map[$this->normalizeNeracaTemplateKey($group['rincian'] ?? '')] = (float) ($group['subtotal_raw'] ?? 0);
            foreach (($group['items'] ?? []) as $item) {
                $map[$this->normalizeNeracaTemplateKey($item['nama_akun'] ?? '')] = (float) ($item['nilai_raw'] ?? 0);
            }
            $map[$this->normalizeNeracaTemplateKey($group['subtotal_label'] ?? ('Sub Total ' . ($group['rincian'] ?? '')))] = (float) ($group['subtotal_raw'] ?? 0);
        }
        return $map;
    }

    private function getNeracaGroupItemValue(array $groups, string $groupLabel, string $itemLabel, float $default = 0): float
    {
        $targetGroup = $this->normalizeNeracaTemplateKey($groupLabel);
        $targetItem = $this->normalizeNeracaTemplateKey($itemLabel);

        foreach ($groups as $group) {
            if ($this->normalizeNeracaTemplateKey($group['rincian'] ?? '') !== $targetGroup) {
                continue;
            }

            foreach (($group['items'] ?? []) as $item) {
                if ($this->normalizeNeracaTemplateKey($item['nama_akun'] ?? '') === $targetItem) {
                    return (float) ($item['nilai_raw'] ?? $default);
                }
            }
        }

        return $default;
    }

    private function normalizeNeracaTemplateKey(string $label): string
    {
        $label = str_replace('&nbsp;', ' ', $label);
        return strtolower(trim(preg_replace('/\s+/', ' ', $label)));
    }

    private function recalculateNeracaTemplateSubtotals(array &$rows): void
    {
        $activeHeaderIndex = -1;
        foreach ($rows as $index => &$row) {
            if (!empty($row['is_header'])) {
                $activeHeaderIndex = $index;
                continue;
            }

            if (empty($row['is_subtotal'])) {
                continue;
            }

            $total = 0;
            for ($i = $activeHeaderIndex + 1; $i < $index; $i++) {
                if (empty($rows[$i]['is_header']) && empty($rows[$i]['is_subtotal'])) {
                    $value = abs((float) ($rows[$i]['value'] ?? 0));
                    $total += !empty($rows[$i]['is_contra']) ? -$value : $value;
                }
            }
            $row['value'] = $total;
        }
        unset($row);
    }

    private function sumNeracaLeafRows(array $rows): float
    {
        return (float) collect($rows)
            ->filter(fn ($row) => empty($row['is_header']) && empty($row['is_subtotal']))
            ->sum(function ($row) {
                $value = abs((float) ($row['value'] ?? 0));
                return !empty($row['is_contra']) ? -$value : $value;
            });
    }

    private function getNeracaAdjustments(string $module, string $startDate, string $endDate): array
    {
        $scopeId = $this->getNeracaScopeId($module);

        return NeracaAdjustment::query()
            ->where('module', $module)
            ->where('scope_id', $scopeId)
            ->whereDate('start_date', $startDate)
            ->whereDate('end_date', $endDate)
            ->get()
            ->mapWithKeys(function ($adjustment) {
                return [$adjustment->side . ':' . $adjustment->row_key => [
                    'side' => $adjustment->side,
                    'row_key' => $adjustment->row_key,
                    'label' => $adjustment->label,
                    'value' => (float) $adjustment->value,
                ]];
            })
            ->all();
    }

    private function getNeracaScopeId(string $module): int
    {
        if ($module === 'company') {
            $scopeId = (int) session('active_company_id');
        } else {
            $scopeId = (int) session('active_project_id');
        }

        if (!$scopeId) {
            throw new \Exception($module === 'company' ? 'Company ID tidak ditemukan' : 'Project ID tidak ditemukan');
        }

        return $scopeId;
    }

    private function findFinancialReportState(
        string $reportType,
        string $module,
        int $scopeId,
        string $startDate,
        string $endDate,
        bool $lock = false
    ): ?FinancialReportState {
        $query = FinancialReportState::query()
            ->where('report_type', $reportType)
            ->where('module', $module)
            ->where('scope_id', $scopeId)
            ->whereDate('start_date', $startDate)
            ->whereDate('end_date', $endDate);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function financialReportWorkflow(FinancialReportState $state): array
    {
        return [
            'status' => $state->status,
            'finalized_at' => $state->finalized_at?->toIso8601String(),
            'can_reopen' => $state->status === 'final' && auth()->user()->hasRole('keuangan'),
        ];
    }

    private function validateReportAdjustments(string $reportType, array $adjustments): array
    {
        if ($reportType !== 'neraca') {
            return [];
        }

        $validated = [];
        $seen = [];
        foreach ($adjustments as $adjustment) {
            if (
                !is_array($adjustment)
                || !in_array($adjustment['side'] ?? null, ['aktiva', 'pasiva'], true)
                || !is_string($adjustment['row_key'] ?? null)
                || strlen($adjustment['row_key']) > 191
                || !is_string($adjustment['label'] ?? null)
                || strlen($adjustment['label']) > 255
                || !is_numeric($adjustment['value'] ?? null)
                || (float) $adjustment['value'] < 0
                || (float) $adjustment['value'] > 9999999999999999.99
            ) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'adjustments' => 'Format penyesuaian Neraca tidak valid.',
                ]);
            }

            $key = $adjustment['side'] . ':' . $adjustment['row_key'];
            if (isset($seen[$key])) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'adjustments' => 'Terdapat penyesuaian Neraca yang berulang.',
                ]);
            }
            $seen[$key] = true;

            $validated[] = [
                'side' => $adjustment['side'],
                'row_key' => $adjustment['row_key'],
                'label' => $adjustment['label'],
                'value' => $adjustment['value'],
            ];
        }

        return $validated;
    }

    private function getPreviousFinalNeracaValues(string $module, int $scopeId, string $startDate): array
    {
        $state = FinancialReportState::query()
            ->where('report_type', 'neraca')
            ->where('module', $module)
            ->where('scope_id', $scopeId)
            ->where('status', 'final')
            ->whereDate('end_date', '<', $startDate)
            ->orderByDesc('end_date')
            ->first();

        return $state?->row_values ?? [];
    }

    /**
     * Halaman laporan Laba Rugi
     */
    public function labaRugi()
    {
        $startDate = now()->startOfMonth()->format('Y-m-d');
        $endDate = now()->endOfMonth()->format('Y-m-d');
        $module = session('active_project_module');
        $canReopenReports = auth()->user()->hasRole('keuangan');

        return view('transaksi.laporan.laba_rugi', compact('startDate', 'endDate', 'module', 'canReopenReports'));
    }

    /**
     * Data laporan Laba Rugi
     */
    public function labaRugiData(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));

        if (empty($startDate) || empty($endDate)) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal awal dan akhir harus diisi'
            ], 400);
        }

        try {
            $scopeId = $this->getNeracaScopeId($module);
            if (!$request->boolean('_recalculate')) {
                $savedState = $this->findFinancialReportState('laba_rugi', $module, $scopeId, $startDate, $endDate);
                if ($savedState) {
                    return response()->json(array_merge($savedState->payload, [
                        'workflow' => $this->financialReportWorkflow($savedState),
                        'row_values' => $savedState->row_values ?? [],
                    ]));
                }
            }

            $query = NotaTransaction::query()
                ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
                ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
                ->leftJoin('labarugi_hdr', 'kodetransaksi.idlabarugi', '=', 'labarugi_hdr.id')
                ->where('notas.status', 'paid')
                ->whereBetween('notas.tanggal', [$startDate, $endDate]);

            if ($module === 'project') {
                $projectId = session('active_project_id');
                if (!$projectId) {
                    throw new \Exception('Project ID tidak ditemukan');
                }
                $query->where('notas.idproject', $projectId);
            } elseif ($module === 'company') {
                $this->applyFinancialModuleFilter($query, $module);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Module tidak dikenali'
                ], 400);
            }

            $rows = $query
                ->selectRaw('
                    kodetransaksi.id as id_kodetransaksi,
                    kodetransaksi.kodetransaksi as kode_akun,
                    kodetransaksi.transaksi as nama_akun,
                    kodetransaksi.idlabarugi as id_labarugi,
                    labarugi_hdr.rincian as rincian_labarugi,
                    labarugi_hdr.cashflow as cashflow_labarugi,
                    labarugi_hdr.kode_pemasukan as kode_pemasukan,
                    labarugi_hdr.kode_pengeluaran as kode_pengeluaran,
                    COALESCE(SUM(CASE WHEN notas.cashflow = "in" THEN nota_transactions.total ELSE 0 END), 0) as total_in,
                    COALESCE(SUM(CASE WHEN notas.cashflow = "out" THEN nota_transactions.total ELSE 0 END), 0) as total_out
                ')
                ->groupBy([
                    'kodetransaksi.id',
                    'kodetransaksi.kodetransaksi',
                    'kodetransaksi.transaksi',
                    'kodetransaksi.idlabarugi',
                    'labarugi_hdr.rincian',
                    'labarugi_hdr.cashflow',
                    'labarugi_hdr.kode_pemasukan',
                    'labarugi_hdr.kode_pengeluaran'
                ])
                ->orderBy('kodetransaksi.kodetransaksi')
                ->get();

            $rows = $this->mergeLabaRugiRows(
                $rows
                    ->concat($this->getPenjualanPaymentLabaRugiRows($startDate, $endDate, $module))
                    ->concat($this->getPembiayaanMarginLabaRugiRows($startDate, $endDate, $module))
            );

            $pendapatanGroups = [];
            $bebanGroups = [];
            $unmappedAccounts = [];
            $totalPendapatan = 0;
            $totalBeban = 0;
            $totalHpp = 0;

            foreach ($rows as $row) {
                if (!$row->id_labarugi) {
                    $unmappedAccounts[] = [
                        'kode' => (string) $row->kode_akun,
                        'nama_akun' => (string) $row->nama_akun
                    ];
                    continue;
                }

                $isPemasukan = strtolower((string) $row->cashflow_labarugi) === 'pemasukan';
                $isPengeluaran = strtolower((string) $row->cashflow_labarugi) === 'pengeluaran';
                $nominal = $isPemasukan
                    ? ((float) $row->total_in - (float) $row->total_out)
                    : ((float) $row->total_out - (float) $row->total_in);

                if (abs($nominal) < 0.5) {
                    continue;
                }

                $item = [
                    'id_kodetransaksi' => (int) $row->id_kodetransaksi,
                    'id_labarugi' => (int) $row->id_labarugi,
                    'kode_akun' => (string) $row->kode_akun,
                    'nama_akun' => (string) $row->nama_akun,
                    'rincian' => (string) ($row->rincian_labarugi ?? '-'),
                    'nominal_raw' => $nominal,
                    'nominal' => number_format($nominal, 0, ',', '.'),
                ];

                if ($isPemasukan) {
                    $groupName = (string) ($row->kode_pemasukan ?: 'PENDAPATAN LAINNYA');
                    $groupKey = 'P-' . $groupName;

                    if (!isset($pendapatanGroups[$groupKey])) {
                        $pendapatanGroups[$groupKey] = [
                            'kategori' => $groupName,
                            'items' => [],
                            'subtotal_raw' => 0,
                            'subtotal' => '0'
                        ];
                    }

                    $pendapatanGroups[$groupKey]['items'][] = $item;
                    $pendapatanGroups[$groupKey]['subtotal_raw'] += $nominal;
                    $totalPendapatan += $nominal;
                    continue;
                }

                if ($isPengeluaran) {
                    $groupName = $this->normalizeLabaRugiBebanGroupName((string) ($row->kode_pengeluaran ?: 'BEBAN LAINNYA'));
                    $groupKey = 'B-' . $groupName;

                    if (!isset($bebanGroups[$groupKey])) {
                        $bebanGroups[$groupKey] = [
                            'kategori' => $groupName,
                            'items' => [],
                            'subtotal_raw' => 0,
                            'subtotal' => '0'
                        ];
                    }

                    $bebanGroups[$groupKey]['items'][] = $item;
                    $bebanGroups[$groupKey]['subtotal_raw'] += $nominal;
                    $totalBeban += $nominal;

                    if (str_contains(strtolower($groupName), 'harga pokok penjualan')) {
                        $totalHpp += $nominal;
                    }
                }
            }

            foreach ($pendapatanGroups as &$group) {
                usort($group['items'], fn($a, $b) => strcmp($a['kode_akun'], $b['kode_akun']));
                $group['subtotal'] = number_format($group['subtotal_raw'], 0, ',', '.');
            }
            unset($group);

            foreach ($bebanGroups as &$group) {
                usort($group['items'], fn($a, $b) => strcmp($a['kode_akun'], $b['kode_akun']));
                $group['subtotal'] = number_format($group['subtotal_raw'], 0, ',', '.');
            }
            unset($group);

            $this->mergeBebanPembiayaanItems($bebanGroups);

            $labaKotor = $totalPendapatan - $totalHpp;
            $labaBersih = $totalPendapatan - $totalBeban;

            return response()->json([
                'success' => true,
                'data' => [
                    'pendapatan_groups' => array_values($pendapatanGroups),
                    'beban_groups' => array_values($bebanGroups),
                ],
                'summary' => [
                    'total_pendapatan_raw' => $totalPendapatan,
                    'total_beban_raw' => $totalBeban,
                    'total_hpp_raw' => $totalHpp,
                    'laba_kotor_raw' => $labaKotor,
                    'laba_bersih_raw' => $labaBersih,
                    'total_pendapatan' => number_format($totalPendapatan, 0, ',', '.'),
                    'total_beban' => number_format($totalBeban, 0, ',', '.'),
                    'total_hpp' => number_format($totalHpp, 0, ',', '.'),
                    'laba_kotor' => number_format($labaKotor, 0, ',', '.'),
                    'laba_bersih' => number_format($labaBersih, 0, ',', '.'),
                    'status' => $labaBersih >= 0 ? 'LABA' : 'RUGI',
                    'unmapped_accounts' => count($unmappedAccounts),
                    'unmapped_account_list' => $unmappedAccounts,
                ],
                'period' => [
                    'start' => $startDate,
                    'end' => $endDate,
                    'module' => $module
                ],
                'workflow' => ['status' => null, 'can_reopen' => false],
                'row_values' => [],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error generating laba rugi:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: ' . $e->getMessage()
            ], 500);
        }
    }

    public function exportLabaRugiExcel(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        $report = $this->getLabaRugiReport($startDate, $endDate, $module);

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laba Rugi');
        $sheet->setCellValue('A1', 'Laporan Laba Rugi');
        $sheet->setCellValue('A2', 'Periode: ' . $startDate . ' s/d ' . $endDate);
        $sheet->setCellValue('A3', 'Module: ' . ($module === 'company' ? 'PT/Company' : 'Project'));
        $sheet->fromArray(['Kategori', 'Kode Akun', 'Nama Akun', 'Rincian', 'Nominal'], null, 'A5');

        $row = 6;
        foreach (['pendapatan_groups', 'beban_groups'] as $groupKey) {
            foreach (($report['data'][$groupKey] ?? []) as $group) {
                $sheet->setCellValue('A' . $row, $group['kategori']);
                $sheet->setCellValue('E' . $row, $group['subtotal_raw']);
                $sheet->getStyle('A' . $row . ':E' . $row)->getFont()->setBold(true);
                $row++;

                foreach ($group['items'] as $item) {
                    $sheet->setCellValue('B' . $row, $item['kode_akun']);
                    $sheet->setCellValue('C' . $row, $item['nama_akun']);
                    $sheet->setCellValue('D' . $row, $item['rincian']);
                    $sheet->setCellValue('E' . $row, $item['nominal_raw']);
                    $row++;
                }
            }
        }

        $row++;
        $sheet->setCellValue('D' . $row, 'Total Pendapatan');
        $sheet->setCellValue('E' . $row, $report['summary']['total_pendapatan_raw']);
        $row++;
        $sheet->setCellValue('D' . $row, 'Total Beban');
        $sheet->setCellValue('E' . $row, $report['summary']['total_beban_raw']);
        $row++;
        $sheet->setCellValue('D' . $row, 'Laba/Rugi Bersih');
        $sheet->setCellValue('E' . $row, $report['summary']['laba_bersih_raw']);

        $sheet->getStyle('A1:E5')->getFont()->setBold(true);
        $sheet->getStyle('E6:E' . $row)->getNumberFormat()->setFormatCode('#,##0');
        foreach (range('A', 'E') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $filename = 'laporan-laba-rugi-' . $module . '-' . $startDate . '-' . $endDate . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function printLabaRugi(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        $report = $this->getLabaRugiReport($startDate, $endDate, $module);

        $pdf = \PDF::loadView('transaksi.laporan.pdf.laba_rugi', [
            'report' => $report,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'module' => $module,
        ]);

        return $pdf->stream('laporan-laba-rugi-' . $module . '-' . $startDate . '-' . $endDate . '.pdf');
    }

    private function getLabaRugiReport(string $startDate, string $endDate, string $module): array
    {
        $scopeId = $this->getNeracaScopeId($module);
        $state = $this->findFinancialReportState('laba_rugi', $module, $scopeId, $startDate, $endDate);
        if ($state) {
            return $state->payload;
        }

        $response = $this->labaRugiData(new Request([
            'start_date' => $startDate,
            'end_date' => $endDate,
            'module' => $module,
        ]));

        $report = $response->getData(true);
        if (!($report['success'] ?? false)) {
            throw new \Exception($report['message'] ?? 'Gagal membuat laporan laba rugi');
        }

        return $report;
    }

    /**
     * Halaman laporan transaksi by kategori (kode transaksi)
     */
    public function laporanKategori()
    {
        $startDate = now()->startOfMonth()->format('Y-m-d');
        $endDate = now()->endOfMonth()->format('Y-m-d');
        $module = session('active_project_module');
        $kodeTransaksiList = KodeTransaksi::with('header')
            ->orderBy('kodetransaksi')
            ->get();
        $transaksiHeaders = TransaksiHdr::orderBy('keterangan')->get();

        return view('transaksi.laporan.kategori', compact(
            'startDate',
            'endDate',
            'module',
            'kodeTransaksiList',
            'transaksiHeaders'
        ));
    }

    /**
     * Data laporan transaksi by kategori
     */
    public function laporanKategoriData(Request $request)
    {
        try {
            $report = $this->buildLaporanKategoriReport($request);

            return response()->json($report, ($report['success'] ?? false) ? 200 : 400);
        } catch (\Exception $e) {
            \Log::error('Error generating laporan kategori:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: ' . $e->getMessage()
            ], 500);
        }
    }

    public function exportLaporanKategoriExcel(Request $request)
    {
        $report = $this->buildLaporanKategoriReport($request);
        if (!($report['success'] ?? false)) {
            abort(400, $report['message'] ?? 'Gagal membuat laporan kategori');
        }

        $startDate = $report['period']['start'];
        $endDate = $report['period']['end'];
        $module = $report['period']['module'];

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('By Kategori');
        $sheet->setCellValue('A1', 'Laporan Transaksi by Kategori');
        $sheet->setCellValue('A2', 'Periode: ' . $startDate . ' s/d ' . $endDate);
        $sheet->setCellValue('A3', 'Module: ' . ($module === 'company' ? 'PT/Company' : 'Project'));
        $sheet->setCellValue('A4', 'Kode: ' . ($report['summary']['kode_label'] ?? '-'));

        $sheet->fromArray(['Kode', 'Nama Transaksi', 'Header', 'Total Pemasukan', 'Total Pengeluaran', 'Selisih', 'Jumlah Transaksi'], null, 'A6');
        $row = 7;
        foreach ($report['data']['summaries'] as $item) {
            $sheet->setCellValue('A' . $row, $item['kode']);
            $sheet->setCellValue('B' . $row, $item['nama']);
            $sheet->setCellValue('C' . $row, $item['header']);
            $sheet->setCellValue('D' . $row, $item['total_pemasukan_raw']);
            $sheet->setCellValue('E' . $row, $item['total_pengeluaran_raw']);
            $sheet->setCellValue('F' . $row, $item['selisih_raw']);
            $sheet->setCellValue('G' . $row, $item['jumlah_transaksi']);
            $row++;
        }

        $row += 2;
        $sheet->setCellValue('A' . $row, 'Jenis');
        $sheet->setCellValue('B' . $row, 'Tanggal');
        $sheet->setCellValue('C' . $row, 'No Nota');
        $sheet->setCellValue('D' . $row, 'Kode');
        $sheet->setCellValue('E' . $row, 'Nama Transaksi');
        $sheet->setCellValue('F' . $row, 'Deskripsi');
        $sheet->setCellValue('G' . $row, 'Vendor');
        $sheet->setCellValue('H' . $row, 'Rekening');
        $sheet->setCellValue('I' . $row, 'Nominal');
        $sheet->getStyle('A' . $row . ':I' . $row)->getFont()->setBold(true);
        $row++;

        foreach (['pemasukan' => $report['data']['pemasukan'], 'pengeluaran' => $report['data']['pengeluaran']] as $jenis => $details) {
            foreach ($details as $item) {
                $sheet->setCellValue('A' . $row, strtoupper($jenis));
                $sheet->setCellValue('B' . $row, $item['tanggal']);
                $sheet->setCellValue('C' . $row, $item['nota_no']);
                $sheet->setCellValue('D' . $row, $item['kode']);
                $sheet->setCellValue('E' . $row, $item['nama']);
                $sheet->setCellValue('F' . $row, $item['deskripsi']);
                $sheet->setCellValue('G' . $row, $item['vendor']);
                $sheet->setCellValue('H' . $row, $item['rekening']);
                $sheet->setCellValue('I' . $row, $item['nominal_raw']);
                $row++;
            }
        }

        $sheet->getStyle('A1:G6')->getFont()->setBold(true);
        $sheet->getStyle('D7:F' . $row)->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle('I7:I' . $row)->getNumberFormat()->setFormatCode('#,##0');
        foreach (range('A', 'I') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $filename = 'laporan-kategori-' . $module . '-' . $startDate . '-' . $endDate . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function printLaporanKategori(Request $request)
    {
        $report = $this->buildLaporanKategoriReport($request);
        if (!($report['success'] ?? false)) {
            abort(400, $report['message'] ?? 'Gagal membuat laporan kategori');
        }

        $pdf = \PDF::loadView('transaksi.laporan.pdf.kategori', [
            'report' => $report,
            'startDate' => $report['period']['start'],
            'endDate' => $report['period']['end'],
            'module' => $report['period']['module'],
        ])->setPaper('a4', 'landscape');

        return $pdf->stream('laporan-kategori-' . $report['period']['module'] . '-' . $report['period']['start'] . '-' . $report['period']['end'] . '.pdf');
    }

    private function buildLaporanKategoriReport(Request $request): array
    {
        $startDate = $this->normalizeReportDate($request->input('start_date', now()->startOfMonth()->format('Y-m-d')));
        $endDate = $this->normalizeReportDate($request->input('end_date', now()->endOfMonth()->format('Y-m-d')));
        $module = $this->normalizeReportModule($request->input('module', session('active_project_module')));
        $idheader = $request->input('idheader');
        $kodeIds = array_values(array_filter(array_map('intval', (array) $request->input('kode_transaksi_ids', []))));

        if (empty($startDate) || empty($endDate)) {
            return [
                'success' => false,
                'message' => 'Tanggal awal dan akhir harus diisi'
            ];
        }

        if (empty($kodeIds) && $idheader) {
            $kodeIds = KodeTransaksi::where('idheader', $idheader)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }

        if (empty($kodeIds)) {
            return [
                'success' => true,
                'needs_filter' => true,
                'message' => 'Pilih kode transaksi terlebih dahulu',
                'data' => [
                    'summaries' => [],
                    'pemasukan' => [],
                    'pengeluaran' => [],
                ],
                'summary' => [
                    'total_pemasukan_raw' => 0,
                    'total_pengeluaran_raw' => 0,
                    'selisih_raw' => 0,
                    'jumlah_transaksi' => 0,
                    'kode_label' => '-',
                    'total_pemasukan' => '0',
                    'total_pengeluaran' => '0',
                    'selisih' => '0',
                ],
                'period' => [
                    'start' => $startDate,
                    'end' => $endDate,
                    'module' => $module,
                ],
            ];
        }

        $kodeRows = KodeTransaksi::with('header')
            ->whereIn('id', $kodeIds)
            ->orderBy('kodetransaksi')
            ->get();

        $query = NotaTransaction::query()
            ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
            ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
            ->leftJoin('transaksi_hdr', 'kodetransaksi.idheader', '=', 'transaksi_hdr.id')
            ->leftJoin('vendors', 'notas.vendor_id', '=', 'vendors.id')
            ->leftJoin('rekening', 'notas.idrek', '=', 'rekening.idrek')
            ->where('notas.status', 'paid')
            ->whereNull('notas.deleted_at')
            ->whereNull('nota_transactions.deleted_at')
            ->whereIn('nota_transactions.idkodetransaksi', $kodeIds)
            ->whereBetween('notas.tanggal', [$startDate, $endDate]);

        $this->applyLaporanModuleFilter($query, $module);

        $rows = $query
            ->select([
                'nota_transactions.id',
                'nota_transactions.idnota',
                'nota_transactions.total',
                'nota_transactions.description',
                'notas.nota_no',
                'notas.tanggal',
                'notas.cashflow',
                'notas.namatransaksi',
                'kodetransaksi.id as id_kodetransaksi',
                'kodetransaksi.kodetransaksi as kode',
                'kodetransaksi.transaksi as nama',
                'transaksi_hdr.keterangan as header',
                'vendors.namavendor as vendor',
                'rekening.namarek as rekening',
            ])
            ->orderBy('notas.tanggal')
            ->orderBy('notas.nota_no')
            ->orderBy('nota_transactions.id')
            ->get();

        $summaryMap = [];
        foreach ($kodeRows as $kode) {
            $summaryMap[$kode->id] = [
                'id_kodetransaksi' => (int) $kode->id,
                'kode' => (string) $kode->kodetransaksi,
                'nama' => (string) $kode->transaksi,
                'header' => (string) ($kode->header->keterangan ?? '-'),
                'total_pemasukan_raw' => 0,
                'total_pengeluaran_raw' => 0,
                'selisih_raw' => 0,
                'jumlah_transaksi' => 0,
            ];
        }

        $pemasukan = [];
        $pengeluaran = [];
        $totalPemasukan = 0;
        $totalPengeluaran = 0;

        foreach ($rows as $row) {
            $nominal = (float) $row->total;
            $detail = [
                'id' => (int) $row->id,
                'idnota' => (int) $row->idnota,
                'tanggal' => Carbon::parse($row->tanggal)->format('Y-m-d'),
                'tanggal_display' => Carbon::parse($row->tanggal)->format('d/m/Y'),
                'nota_no' => (string) ($row->nota_no ?: '-'),
                'kode' => (string) $row->kode,
                'nama' => (string) $row->nama,
                'header' => (string) ($row->header ?: '-'),
                'deskripsi' => (string) ($row->description ?: $row->namatransaksi ?: '-'),
                'vendor' => (string) ($row->vendor ?: '-'),
                'rekening' => (string) ($row->rekening ?: '-'),
                'nominal_raw' => $nominal,
                'nominal' => number_format($nominal, 0, ',', '.'),
            ];

            $kodeId = (int) $row->id_kodetransaksi;
            if (!isset($summaryMap[$kodeId])) {
                $summaryMap[$kodeId] = [
                    'id_kodetransaksi' => $kodeId,
                    'kode' => (string) $row->kode,
                    'nama' => (string) $row->nama,
                    'header' => (string) ($row->header ?: '-'),
                    'total_pemasukan_raw' => 0,
                    'total_pengeluaran_raw' => 0,
                    'selisih_raw' => 0,
                    'jumlah_transaksi' => 0,
                ];
            }

            $summaryMap[$kodeId]['jumlah_transaksi']++;

            if ($row->cashflow === 'in') {
                $pemasukan[] = $detail;
                $totalPemasukan += $nominal;
                $summaryMap[$kodeId]['total_pemasukan_raw'] += $nominal;
            } else {
                $pengeluaran[] = $detail;
                $totalPengeluaran += $nominal;
                $summaryMap[$kodeId]['total_pengeluaran_raw'] += $nominal;
            }
        }

        $summaries = array_values(array_map(function ($item) {
            $item['selisih_raw'] = $item['total_pemasukan_raw'] - $item['total_pengeluaran_raw'];
            $item['total_pemasukan'] = number_format($item['total_pemasukan_raw'], 0, ',', '.');
            $item['total_pengeluaran'] = number_format($item['total_pengeluaran_raw'], 0, ',', '.');
            $item['selisih'] = number_format($item['selisih_raw'], 0, ',', '.');
            return $item;
        }, $summaryMap));

        $kodeLabel = $kodeRows
            ->map(fn ($item) => '(' . $item->kodetransaksi . ') ' . $item->transaksi)
            ->implode(', ');

        return [
            'success' => true,
            'needs_filter' => false,
            'data' => [
                'summaries' => $summaries,
                'pemasukan' => $pemasukan,
                'pengeluaran' => $pengeluaran,
            ],
            'summary' => [
                'total_pemasukan_raw' => $totalPemasukan,
                'total_pengeluaran_raw' => $totalPengeluaran,
                'selisih_raw' => $totalPemasukan - $totalPengeluaran,
                'jumlah_transaksi' => count($rows),
                'kode_label' => $kodeLabel ?: '-',
                'total_pemasukan' => number_format($totalPemasukan, 0, ',', '.'),
                'total_pengeluaran' => number_format($totalPengeluaran, 0, ',', '.'),
                'selisih' => number_format($totalPemasukan - $totalPengeluaran, 0, ',', '.'),
            ],
            'period' => [
                'start' => $startDate,
                'end' => $endDate,
                'module' => $module,
            ],
        ];
    }

    private function applyLaporanModuleFilter($query, string $module): void
    {
        $module = $this->normalizeReportModule($module);

        if ($module === 'project') {
            $projectId = session('active_project_id');
            if (!$projectId) {
                throw new \Exception('Project ID tidak ditemukan');
            }
            $query->where('notas.idproject', $projectId);
            return;
        }

        if ($module === 'company') {
            $companyId = session('active_company_id');
            if (!$companyId) {
                throw new \Exception('Company ID tidak ditemukan');
            }

            $query->where('notas.idcompany', $companyId)
                ->where(function ($q) {
                    $q->whereNull('notas.idproject')
                        ->orWhere('notas.idproject', 0);
                });
            return;
        }

        throw new \Exception('Module tidak dikenali');
    }

    private function normalizeReportDate($date): string
    {
        if (empty($date)) {
            return now()->format('Y-m-d');
        }

        $date = trim((string) $date);

        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $date)) {
            return Carbon::createFromFormat('d/m/Y', $date)->format('Y-m-d');
        }

        return Carbon::parse($date)->format('Y-m-d');
    }

    private function normalizeReportModule($module): string
    {
        $module = strtolower(trim((string) $module));

        if (in_array($module, ['pt', 'pt/company', 'company', 'perusahaan'], true)) {
            return 'company';
        }

        return $module;
    }

    /**
     * Halaman laporan perubahan ekuitas
     */
    public function perubahanEkuitas()
    {
        $startDate = now()->startOfYear()->format('Y-m-d');
        $endDate = now()->endOfYear()->format('Y-m-d');
        $module = session('active_project_module');

        return view('transaksi.laporan.perubahan_ekuitas', compact('startDate', 'endDate', 'module'));
    }

    /**
     * Data laporan perubahan ekuitas
     */
    public function perubahanEkuitasData(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfYear()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfYear()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));

        if (empty($startDate) || empty($endDate)) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal awal dan akhir harus diisi'
            ], 400);
        }

        try {
            $report = $this->buildPerubahanEkuitasReport($startDate, $endDate, $module);

            return response()->json([
                'success' => true,
                'data' => $report['data'],
                'summary' => $report['summary'],
                'period' => $report['period'],
            ]);
        } catch (\Exception $e) {
            \Log::error('Error generating perubahan ekuitas:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: ' . $e->getMessage()
            ], 500);
        }
    }

    public function savePerubahanEkuitasAdjustment(Request $request)
    {
        $data = $request->validate([
            'module' => 'required|in:project,company',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'row_key' => 'required|string|max:191',
            'label' => 'required|string|max:255',
            'field' => 'required|in:modal_disetor,laba_ditahan',
            'value' => 'required|numeric',
            'note' => 'nullable|string',
        ]);

        try {
            $scopeId = $this->getNeracaScopeId($data['module']);

            $adjustment = NeracaAdjustment::updateOrCreate(
                [
                    'module' => $data['module'],
                    'scope_id' => $scopeId,
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'side' => $data['field'],
                    'row_key' => $data['row_key'],
                ],
                [
                    'label' => $data['label'],
                    'value' => $data['value'],
                    'note' => $data['note'] ?? null,
                    'created_by' => auth()->id(),
                    'updated_by' => auth()->id(),
                ]
            );

            return response()->json([
                'success' => true,
                'message' => 'Nilai perubahan ekuitas berhasil disimpan',
                'adjustment' => [
                    'field' => $adjustment->side,
                    'row_key' => $adjustment->row_key,
                    'label' => $adjustment->label,
                    'value' => (float) $adjustment->value,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan adjustment: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function exportPerubahanEkuitasExcel(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfYear()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfYear()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        $report = $this->buildPerubahanEkuitasReport($startDate, $endDate, $module);

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Perubahan Ekuitas');
        $sheet->setCellValue('A1', 'Laporan Perubahan Ekuitas');
        $sheet->setCellValue('A2', 'Periode: ' . $startDate . ' s/d ' . $endDate);
        $sheet->setCellValue('A3', 'Module: ' . ($module === 'company' ? 'PT/Company' : 'Project'));
        $sheet->fromArray(['Keterangan', 'Modal Disetor', 'Laba Ditahan', 'Total Ekuitas'], null, 'A5');

        $row = 6;
        foreach ($report['data']['rows'] as $item) {
            $sheet->setCellValue('A' . $row, $item['keterangan']);
            $sheet->setCellValue('B' . $row, $item['modal_disetor_raw']);
            $sheet->setCellValue('C' . $row, $item['laba_ditahan_raw']);
            $sheet->setCellValue('D' . $row, $item['total_ekuitas_raw']);
            if (empty($item['editable'])) {
                $sheet->getStyle('A' . $row . ':D' . $row)->getFont()->setBold(true);
            }
            $row++;
        }

        $sheet->getStyle('A1:D5')->getFont()->setBold(true);
        $sheet->getStyle('B6:D' . ($row - 1))->getNumberFormat()->setFormatCode('#,##0');
        foreach (range('A', 'D') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $filename = 'laporan-perubahan-ekuitas-' . $module . '-' . $startDate . '-' . $endDate . '.xlsx';

        return response()->streamDownload(function () use ($spreadsheet) {
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function printPerubahanEkuitas(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfYear()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfYear()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        $report = $this->buildPerubahanEkuitasReport($startDate, $endDate, $module);

        $pdf = \PDF::loadView('transaksi.laporan.pdf.perubahan_ekuitas', [
            'report' => $report,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'module' => $module,
        ]);

        return $pdf->stream('laporan-perubahan-ekuitas-' . $module . '-' . $startDate . '-' . $endDate . '.pdf');
    }

    private function buildPerubahanEkuitasReport(string $startDate, string $endDate, string $module): array
    {
        $openingDate = Carbon::parse($startDate)->subDay()->format('Y-m-d');

        $openingBalances = $this->getPerubahanEkuitasBalances(null, $openingDate, $module);
        $currentYearBalances = $this->getPerubahanEkuitasBalances($startDate, $endDate, $module);
        $profitLoss = $this->calculateLabaRugiRingkas($startDate, $endDate, $module);

        $modalAwal = $openingBalances['categories']['modal_disetor'] ?? 0;
        $labaDitahanAwal = $openingBalances['categories']['laba_ditahan'] ?? 0;
        $tambahanModal = $currentYearBalances['categories']['modal_disetor'] ?? 0;
        $pembagianDividen = $currentYearBalances['categories']['dividen'] ?? 0;
        $koreksiEkuitas = $currentYearBalances['categories']['koreksi_ekuitas'] ?? 0;
        $labaRugiBerjalan = $profitLoss['laba_bersih_raw'] ?? 0;

        $rows = [
            [
                'row_key' => 'saldo_awal',
                'keterangan' => 'Saldo Awal ' . Carbon::parse($startDate)->format('d F Y') . ' (berdasarkan saldo akhir periode sebelumnya)',
                'modal_disetor_raw' => $modalAwal,
                'laba_ditahan_raw' => $labaDitahanAwal,
                'editable' => true,
            ],
            [
                'row_key' => 'laba_rugi_berjalan',
                'keterangan' => 'Laba/Rugi Tahun Berjalan',
                'modal_disetor_raw' => 0,
                'laba_ditahan_raw' => $labaRugiBerjalan,
                'editable' => true,
            ],
            [
                'row_key' => 'pembagian_dividen',
                'keterangan' => 'Pembagian Dividen',
                'modal_disetor_raw' => 0,
                'laba_ditahan_raw' => $pembagianDividen,
                'editable' => true,
            ],
            [
                'row_key' => 'tambahan_modal_disetor',
                'keterangan' => 'Tambahan Modal Disetor',
                'modal_disetor_raw' => $tambahanModal,
                'laba_ditahan_raw' => 0,
                'editable' => true,
            ],
            [
                'row_key' => 'koreksi_ekuitas',
                'keterangan' => 'Koreksi Ekuitas',
                'modal_disetor_raw' => 0,
                'laba_ditahan_raw' => $koreksiEkuitas,
                'editable' => true,
            ],
        ];

        $adjustments = $this->getPerubahanEkuitasAdjustments($module, $startDate, $endDate);
        foreach ($rows as &$row) {
            foreach (['modal_disetor', 'laba_ditahan'] as $field) {
                $adjustment = $adjustments[$field . ':' . $row['row_key']] ?? null;
                if ($adjustment) {
                    $row[$field . '_raw'] = (float) $adjustment['value'];
                    $row[$field . '_adjusted'] = true;
                }
            }
        }
        unset($row);

        $modalAwal = (float) ($rows[0]['modal_disetor_raw'] ?? 0);
        $labaDitahanAwal = (float) ($rows[0]['laba_ditahan_raw'] ?? 0);
        $labaRugiBerjalan = (float) ($rows[1]['laba_ditahan_raw'] ?? 0);
        $pembagianDividen = (float) ($rows[2]['laba_ditahan_raw'] ?? 0);
        $tambahanModal = (float) ($rows[3]['modal_disetor_raw'] ?? 0);
        $koreksiEkuitas = (float) ($rows[4]['laba_ditahan_raw'] ?? 0);
        $modalAkhir = collect($rows)->sum(fn ($row) => (float) ($row['modal_disetor_raw'] ?? 0));
        $labaDitahanAkhir = collect($rows)->sum(fn ($row) => (float) ($row['laba_ditahan_raw'] ?? 0));
        $totalAkhir = $modalAkhir + $labaDitahanAkhir;

        $rows[] = [
            'row_key' => 'saldo_akhir',
            'keterangan' => 'Saldo Akhir ' . Carbon::parse($endDate)->format('d F Y'),
            'modal_disetor_raw' => $modalAkhir,
            'laba_ditahan_raw' => $labaDitahanAkhir,
            'editable' => false,
        ];

        foreach ($rows as &$row) {
            $row['total_ekuitas_raw'] = $row['modal_disetor_raw'] + $row['laba_ditahan_raw'];
            $row['modal_disetor'] = number_format($row['modal_disetor_raw'], 0, ',', '.');
            $row['laba_ditahan'] = number_format($row['laba_ditahan_raw'], 0, ',', '.');
            $row['total_ekuitas'] = number_format($row['total_ekuitas_raw'], 0, ',', '.');
        }
        unset($row);

        return [
            'data' => [
                'rows' => $rows,
            ],
            'summary' => [
                'modal_awal_raw' => $modalAwal,
                'laba_ditahan_awal_raw' => $labaDitahanAwal,
                'tambahan_modal_raw' => $tambahanModal,
                'pembagian_dividen_raw' => $pembagianDividen,
                'koreksi_ekuitas_raw' => $koreksiEkuitas,
                'laba_rugi_berjalan_raw' => $labaRugiBerjalan,
                'modal_akhir_raw' => $modalAkhir,
                'laba_ditahan_akhir_raw' => $labaDitahanAkhir,
                'total_akhir_raw' => $totalAkhir,
                'unmapped_accounts' => array_merge(
                    $openingBalances['unmapped_accounts'],
                    $currentYearBalances['unmapped_accounts']
                ),
            ],
            'period' => [
                'start' => $startDate,
                'end' => $endDate,
                'module' => $module
            ]
        ];
    }

    private function getPerubahanEkuitasAdjustments(string $module, string $startDate, string $endDate): array
    {
        $scopeId = $this->getNeracaScopeId($module);

        return NeracaAdjustment::query()
            ->where('module', $module)
            ->where('scope_id', $scopeId)
            ->whereDate('start_date', $startDate)
            ->whereDate('end_date', $endDate)
            ->whereIn('side', ['modal_disetor', 'laba_ditahan'])
            ->get()
            ->mapWithKeys(function ($adjustment) {
                return [$adjustment->side . ':' . $adjustment->row_key => [
                    'field' => $adjustment->side,
                    'row_key' => $adjustment->row_key,
                    'label' => $adjustment->label,
                    'value' => (float) $adjustment->value,
                ]];
            })
            ->all();
    }

    private function getPerubahanEkuitasBalances(?string $startDate, string $endDate, string $module): array
    {
        $query = NotaTransaction::query()
            ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
            ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
            ->leftJoin('neraca_hdr', 'kodetransaksi.idneraca', '=', 'neraca_hdr.id')
            ->where('notas.status', 'paid')
            ->where('kodetransaksi.kodetransaksi', 'like', '3%')
            ->whereDate('notas.tanggal', '<=', $endDate);

        if (!empty($startDate)) {
            $query->whereDate('notas.tanggal', '>=', $startDate);
        }

        $this->applyFinancialModuleFilter($query, $module);

        $rows = $query
            ->selectRaw('
                kodetransaksi.id as id_kodetransaksi,
                kodetransaksi.kodetransaksi as kode_akun,
                kodetransaksi.transaksi as nama_akun,
                kodetransaksi.idneraca as id_neraca,
                neraca_hdr.rincian as rincian_neraca,
                COALESCE(SUM(CASE WHEN notas.cashflow = "in" THEN nota_transactions.total ELSE 0 END), 0) as total_in,
                COALESCE(SUM(CASE WHEN notas.cashflow = "out" THEN nota_transactions.total ELSE 0 END), 0) as total_out
            ')
            ->groupBy([
                'kodetransaksi.id',
                'kodetransaksi.kodetransaksi',
                'kodetransaksi.transaksi',
                'kodetransaksi.idneraca',
                'neraca_hdr.rincian',
            ])
            ->orderBy('kodetransaksi.kodetransaksi')
            ->get();

        $categories = [
            'modal_disetor' => 0,
            'laba_ditahan' => 0,
            'dividen' => 0,
            'koreksi_ekuitas' => 0,
        ];
        $unmappedAccounts = [];

        foreach ($rows as $row) {
            $balance = (float) $row->total_in - (float) $row->total_out;
            if (abs($balance) < 0.5) {
                continue;
            }

            $category = $this->classifyPerubahanEkuitasAccount([
                'nama_akun' => $row->nama_akun,
                'rincian_neraca' => $row->rincian_neraca,
            ]);

            if (!$category) {
                $unmappedAccounts[] = [
                    'kode' => (string) $row->kode_akun,
                    'nama_akun' => (string) $row->nama_akun,
                ];
                continue;
            }

            $categories[$category] += $balance;
        }

        return [
            'categories' => $categories,
            'unmapped_accounts' => $unmappedAccounts,
        ];
    }

    private function classifyPerubahanEkuitasAccount(array $account): ?string
    {
        $name = strtolower((string) ($account['nama_akun'] ?? ''));
        $neraca = strtolower((string) ($account['rincian_neraca'] ?? ''));
        $haystack = trim($name . ' ' . $neraca);

        if ($haystack === '') {
            return null;
        }

        if (str_contains($haystack, 'dividen')) {
            return 'dividen';
        }

        if (str_contains($haystack, 'koreksi')) {
            return 'koreksi_ekuitas';
        }

        if (str_contains($haystack, 'laba ditahan') || str_contains($haystack, 'saldo laba') || str_contains($haystack, 'retained earning')) {
            return 'laba_ditahan';
        }

        if (str_contains($haystack, 'modal')) {
            return 'modal_disetor';
        }

        return null;
    }

    private function calculateLabaRugiRingkas(string $startDate, string $endDate, string $module): array
    {
        $query = NotaTransaction::query()
            ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
            ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
            ->leftJoin('labarugi_hdr', 'kodetransaksi.idlabarugi', '=', 'labarugi_hdr.id')
            ->where('notas.status', 'paid')
            ->whereBetween('notas.tanggal', [$startDate, $endDate]);

        $this->applyFinancialModuleFilter($query, $module);

        $rows = $query
            ->selectRaw('
                labarugi_hdr.cashflow as cashflow_labarugi,
                labarugi_hdr.kode_pengeluaran as kode_pengeluaran,
                COALESCE(SUM(CASE WHEN notas.cashflow = "in" THEN nota_transactions.total ELSE 0 END), 0) as total_in,
                COALESCE(SUM(CASE WHEN notas.cashflow = "out" THEN nota_transactions.total ELSE 0 END), 0) as total_out
            ')
            ->groupBy([
                'labarugi_hdr.cashflow',
                'labarugi_hdr.kode_pengeluaran',
            ])
            ->get();

        $rows = $this->mergeLabaRugiRows(
            $rows
                ->concat($this->getPenjualanPaymentLabaRugiRows($startDate, $endDate, $module))
                ->concat($this->getPembiayaanMarginLabaRugiRows($startDate, $endDate, $module))
        );

        $totalPendapatan = 0;
        $totalBeban = 0;

        foreach ($rows as $row) {
            $cashflow = strtolower((string) ($row->cashflow_labarugi ?? ''));

            if ($cashflow === 'pemasukan') {
                $totalPendapatan += ((float) $row->total_in - (float) $row->total_out);
                continue;
            }

            if ($cashflow === 'pengeluaran') {
                $totalBeban += ((float) $row->total_out - (float) $row->total_in);
            }
        }

        return [
            'laba_bersih_raw' => $totalPendapatan - $totalBeban,
            'total_pendapatan_raw' => $totalPendapatan,
            'total_beban_raw' => $totalBeban,
        ];
    }

    private function getPenjualanPaymentLabaRugiRows(string $startDate, string $endDate, string $module)
    {
        $kodeTransaksiSql = $this->penjualanPaymentKodeTransaksiCaseSql();

        $query = DB::table('penjualan_payments as pp')
            ->join('penjualans as pj', 'pp.penjualan_id', '=', 'pj.id')
            ->join('unit_details as ud', 'pj.unit_detail_id', '=', 'ud.id')
            ->join('units as u', 'ud.idunit', '=', 'u.id')
            ->join('kodetransaksi', function ($join) use ($kodeTransaksiSql) {
                $join->whereRaw("kodetransaksi.kodetransaksi = {$kodeTransaksiSql}");
            })
            ->leftJoin('labarugi_hdr', 'kodetransaksi.idlabarugi', '=', 'labarugi_hdr.id')
            ->where('pp.status_payment', 'realized')
            ->whereNull('pp.deleted_at')
            ->whereNull('pj.deleted_at')
            ->whereBetween('pp.tanggal_payment', [$startDate, $endDate]);

        $this->applyPenjualanPaymentModuleFilter($query, $module);

        return $query
            ->selectRaw('
                kodetransaksi.id as id_kodetransaksi,
                kodetransaksi.kodetransaksi as kode_akun,
                kodetransaksi.transaksi as nama_akun,
                kodetransaksi.idlabarugi as id_labarugi,
                labarugi_hdr.rincian as rincian_labarugi,
                labarugi_hdr.cashflow as cashflow_labarugi,
                labarugi_hdr.kode_pemasukan as kode_pemasukan,
                labarugi_hdr.kode_pengeluaran as kode_pengeluaran,
                COALESCE(SUM(pp.nominal), 0) as total_in,
                0 as total_out
            ')
            ->groupBy([
                'kodetransaksi.id',
                'kodetransaksi.kodetransaksi',
                'kodetransaksi.transaksi',
                'kodetransaksi.idlabarugi',
                'labarugi_hdr.rincian',
                'labarugi_hdr.cashflow',
                'labarugi_hdr.kode_pemasukan',
                'labarugi_hdr.kode_pengeluaran',
            ])
            ->orderBy('kodetransaksi.kodetransaksi')
            ->get();
    }

    private function getPembiayaanMarginLabaRugiRows(string $startDate, string $endDate, string $module)
    {
        $margin = $this->getPembiayaanMarginValue($startDate, $endDate, $module);

        if (abs($margin) < 0.5) {
            return collect();
        }

        return collect([
            (object) [
                'id_kodetransaksi' => 'PEMBIAYAAN-MARGIN',
                'kode_akun' => '5-PBY-MRG',
                'nama_akun' => 'Beban Margin Pembiayaan',
                'id_labarugi' => -1,
                'rincian_labarugi' => 'Beban Margin Pembiayaan',
                'cashflow_labarugi' => 'pengeluaran',
                'kode_pemasukan' => null,
                'kode_pengeluaran' => 'BEBAN PEMBIAYAAN',
                'total_in' => 0,
                'total_out' => $margin,
            ],
        ]);
    }

    private function getPembiayaanMarginValue(string $startDate, string $endDate, string $module): float
    {
        $query = DB::table('pembiayaan_setoran as ps')
            ->join('pembiayaan as p', 'ps.pembiayaan_id', '=', 'p.id')
            ->where('ps.status', 'paid')
            ->whereNull('ps.deleted_at')
            ->whereNull('p.deleted_at')
            ->whereBetween('ps.tanggal', [$startDate, $endDate]);

        $this->applyPembiayaanModuleFilter($query, $module);

        return (float) $query->sum('ps.margin');
    }

    private function normalizeLabaRugiBebanGroupName(string $groupName): string
    {
        return str_contains(strtolower($groupName), 'pembiayaan') ? 'BEBAN' : $groupName;
    }

    private function mergeBebanPembiayaanItems(array &$bebanGroups): void
    {
        foreach ($bebanGroups as &$group) {
            $items = $group['items'] ?? [];
            $pembiayaanItems = collect($items)->filter(function ($item) {
                $kode = (string) ($item['kode_akun'] ?? '');
                $nama = strtolower((string) ($item['nama_akun'] ?? ''));
                $rincian = strtolower((string) ($item['rincian'] ?? ''));

                return str_starts_with($kode, '5-PBY')
                    || str_contains($nama, 'pembiayaan')
                    || str_contains($rincian, 'pembiayaan');
            });

            if ($pembiayaanItems->isEmpty()) {
                continue;
            }

            $pembiayaanTotal = (float) $pembiayaanItems->sum(fn ($item) => (float) ($item['nominal_raw'] ?? 0));
            $nonPembiayaanItems = collect($items)
                ->reject(function ($item) {
                    $kode = (string) ($item['kode_akun'] ?? '');
                    $nama = strtolower((string) ($item['nama_akun'] ?? ''));
                    $rincian = strtolower((string) ($item['rincian'] ?? ''));

                    return str_starts_with($kode, '5-PBY')
                        || str_contains($nama, 'pembiayaan')
                        || str_contains($rincian, 'pembiayaan');
                })
                ->values()
                ->all();

            $nonPembiayaanItems[] = [
                'id_kodetransaksi' => 'PEMBIAYAAN',
                'id_labarugi' => null,
                'kode_akun' => '5-PBY',
                'nama_akun' => 'Beban Pembiayaan',
                'rincian' => 'BEBAN PEMBIAYAAN',
                'nominal_raw' => $pembiayaanTotal,
                'nominal' => number_format($pembiayaanTotal, 0, ',', '.'),
            ];

            usort($nonPembiayaanItems, fn($a, $b) => strcmp($a['kode_akun'], $b['kode_akun']));
            $group['items'] = $nonPembiayaanItems;
            $group['subtotal_raw'] = (float) collect($nonPembiayaanItems)->sum(fn ($item) => (float) ($item['nominal_raw'] ?? 0));
            $group['subtotal'] = number_format($group['subtotal_raw'], 0, ',', '.');
        }
        unset($group);
    }

    private function mergeLabaRugiRows($rows)
    {
        return $rows
            ->groupBy('id_kodetransaksi')
            ->map(function ($group) {
                $row = clone $group->first();
                $row->total_in = $group->sum(fn ($item) => (float) $item->total_in);
                $row->total_out = $group->sum(fn ($item) => (float) $item->total_out);

                return $row;
            })
            ->sortBy('kode_akun')
            ->values();
    }

    private function penjualanPaymentKodeTransaksiCaseSql(): string
    {
        return "
            CASE
                WHEN pp.jenis_payment = 'sbum' THEN '1083'
                WHEN pp.jenis_payment = 'retensi' THEN '1082'
                WHEN LOWER(COALESCE(u.namaunit, '')) LIKE '%ruko%'
                    OR LOWER(COALESCE(u.tipe, '')) LIKE '%ruko%' THEN '1050'
                WHEN LOWER(CONCAT_WS(' ', u.namaunit, u.tipe)) LIKE '%komersil%'
                    OR LOWER(CONCAT_WS(' ', u.namaunit, u.tipe)) LIKE '%komersial%' THEN '1049'
                ELSE '1048'
            END
        ";
    }

    private function applyPenjualanPaymentModuleFilter($query, string $module): void
    {
        if ($module === 'project') {
            $projectId = session('active_project_id');
            if (!$projectId) {
                throw new \Exception('Project ID tidak ditemukan');
            }

            $query->where('u.idproject', $projectId);
            return;
        }

        if ($module === 'company') {
            $companyId = session('active_company_id');
            if (!$companyId) {
                throw new \Exception('Company ID tidak ditemukan');
            }

            $query
                ->join('projects as pp_projects', 'u.idproject', '=', 'pp_projects.id')
                ->where('pp_projects.idcompany', $companyId);
            return;
        }

        throw new \Exception('Module tidak dikenali');
    }

    private function applyFinancialModuleFilter($query, string $module): void
    {
        if ($module === 'project') {
            $projectId = session('active_project_id');
            if (!$projectId) {
                throw new \Exception('Project ID tidak ditemukan');
            }

            $query->where('notas.idproject', $projectId);
            return;
        }

        if ($module === 'company') {
            $companyId = session('active_company_id');
            if (!$companyId) {
                throw new \Exception('Company ID tidak ditemukan');
            }

            $projects = Project::query()
                ->where('idcompany', $companyId)
                ->pluck('id');

            $query->where(function ($scope) use ($companyId, $projects) {
                $scope->where(function ($company) use ($companyId) {
                    $company->where('notas.idcompany', $companyId)
                        ->where(function ($direct) {
                            $direct->whereNull('notas.idproject')
                                ->orWhere('notas.idproject', 0);
                        });
                });

                if ($projects->isNotEmpty()) {
                    $scope->orWhereIn('notas.idproject', $projects);
                }
            });
            return;
        }

        throw new \Exception('Module tidak dikenali');
    }

    private function applyPembiayaanModuleFilter($query, string $module): void
    {
        if ($module === 'project') {
            $projectId = session('active_project_id');
            if (!$projectId) {
                throw new \Exception('Project ID tidak ditemukan');
            }

            $query->where('p.jenis', 'project')
                ->where('p.idproject', $projectId);
            return;
        }

        if ($module === 'company') {
            $companyId = session('active_company_id');
            if (!$companyId) {
                throw new \Exception('Company ID tidak ditemukan');
            }

            $query->where('p.idcompany', $companyId);
            return;
        }

        throw new \Exception('Module tidak dikenali');
    }

    private function getPembiayaanOutstandingAccount(string $module, string $endDate): ?array
    {
        $outstanding = $this->getPembiayaanOutstandingValue($module, $endDate);

        if ($outstanding < 0.5) {
            return null;
        }

        return [
            'kode' => '2-PBY-LT',
            'nama_akun' => 'Hutang Pembiayaan (Jangka Panjang)',
            'jenis' => 'liabilitas',
            'debit' => '0',
            'kredit' => number_format($outstanding, 0, ',', '.'),
            'debit_raw' => 0,
            'kredit_raw' => $outstanding,
            'is_pembiayaan' => true,
        ];
    }

    private function getPembiayaanOutstandingValue(string $module, string $endDate): float
    {
        $paidSetoran = DB::table('pembiayaan_setoran')
            ->selectRaw('pembiayaan_id, COALESCE(SUM(pokok), 0) as total_pokok')
            ->where('status', 'paid')
            ->whereNull('deleted_at')
            ->whereDate('tanggal', '<=', $endDate)
            ->groupBy('pembiayaan_id');

        $query = DB::table('pembiayaan as p')
            ->leftJoinSub($paidSetoran, 'ps', 'ps.pembiayaan_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->whereDate('p.tanggal', '<=', $endDate)
            ->whereNotIn('p.status', ['draft', 'rejected', 'cancel', 'canceled'])
            ->selectRaw('COALESCE(SUM(GREATEST(p.nominal - COALESCE(ps.total_pokok, 0), 0)), 0) as outstanding');

        $this->applyPembiayaanModuleFilter($query, $module);

        return (float) ($query->value('outstanding') ?? 0);
    }

    private function appendConstructionPayableAccount(array &$accounts, string $module, string $endDate): void
    {
        $outstanding = $this->getConstructionPayableValue($module, $endDate);

        if ($outstanding < 0.5) {
            return;
        }

        $accounts[] = [
            'kode' => '2-KONS-HU',
            'nama_akun' => 'Hutang Usaha Konstruksi',
            'jenis' => 'liabilitas',
            'debit' => '0',
            'kredit' => number_format($outstanding, 0, ',', '.'),
            'debit_raw' => 0,
            'kredit_raw' => $outstanding,
            'is_construction_payable' => true,
        ];
    }

    private function getConstructionPayableValue(string $module, string $endDate): float
    {
        $paymentSubQuery = DB::table('nota_payments')
            ->selectRaw('idnota, COALESCE(SUM(jumlah), 0) as total_payment')
            ->whereDate('tanggal', '<=', $endDate)
            ->groupBy('idnota');

        $query = DB::table('notas')
            ->leftJoinSub($paymentSubQuery, 'payments_total', function ($join) {
                $join->on('notas.id', '=', 'payments_total.idnota');
            })
            ->where('notas.cashflow', 'out')
            ->whereNotNull('notas.pekerjaan_konstruksi_id')
            ->whereDate('notas.tanggal', '<=', $endDate)
            ->whereNull('notas.deleted_at')
            ->whereNotIn('notas.status', ['paid', 'cancel', 'canceled'])
            ->selectRaw('COALESCE(SUM(GREATEST(notas.total - COALESCE(payments_total.total_payment, 0), 0)), 0) as outstanding');

        if ($module === 'project') {
            $projectId = session('active_project_id');
            if (!$projectId) {
                throw new \Exception('Project ID tidak ditemukan');
            }

            $query->where('notas.idproject', $projectId);
        } elseif ($module === 'company') {
            $companyId = session('active_company_id');
            if (!$companyId) {
                throw new \Exception('Company ID tidak ditemukan');
            }

            $projects = Project::query()
                ->where('idcompany', $companyId)
                ->pluck('id');

            $query->whereIn('notas.idproject', $projects);
        } else {
            throw new \Exception('Module tidak dikenali');
        }

        return (float) ($query->value('outstanding') ?? 0);
    }

    /**
     * Bentuk struktur neraca dari data neraca saldo
     */
    private function buildNeracaFromSaldo(array $accounts): array
    {
        $neracaHdrList = \App\Models\NeracaHdr::query()->orderBy('id')->get();
        $neracaHdrMap = $neracaHdrList->keyBy('id');
        $blueprint = $this->getNeracaBlueprint();

        $aktivaRows = [];
        $pasivaRows = [];
        $aktivaGroups = [];
        $pasivaGroups = [];
        $labaRugiBerjalan = 0;
        $unmappedCount = 0;
        $unmappedAccounts = [];

        $addToGroup = function (array $row, array $category) use (&$aktivaGroups, &$pasivaGroups) {
            $targetSide = $category['side'];
            $groupKey = $category['key'] . '|' . $targetSide;
            $collection = &$aktivaGroups;
            if ($targetSide !== 'aktiva') {
                $collection = &$pasivaGroups;
            }

            if (!isset($collection[$groupKey])) {
                $collection[$groupKey] = [
                    'key' => $category['key'],
                    'rincian' => $category['label'],
                    'parent' => $category['parent'] ?? '-',
                    'parent_order' => $category['parent_order'] ?? 999,
                    'order' => $category['order'] ?? 9999,
                    'items' => [],
                    'subtotal_raw' => 0,
                    'subtotal' => '0'
                ];
            }

            $collection[$groupKey]['items'][] = $row;
            $collection[$groupKey]['subtotal_raw'] += $row['nilai_raw'];
        };

        foreach ($accounts as $account) {
            $kode = (string) ($account['kode'] ?? '');
            $nama = $account['nama_akun'] ?? '-';
            $debit = (float) ($account['debit_raw'] ?? 0);
            $kredit = (float) ($account['kredit_raw'] ?? 0);
            $idNeraca = $account['idneraca'] ?? null;

            // Pendapatan & Beban dialihkan menjadi laba/rugi berjalan
            if (str_starts_with($kode, '4') || str_starts_with($kode, '5')) {
                $labaRugiBerjalan += ($kredit - $debit);
                continue;
            }

            $category = $this->matchBlueprintCategory($account, $neracaHdrMap, $blueprint);

            if (!$category && $idNeraca && $neracaHdrMap->has($idNeraca)) {
                $neracaHdr = $neracaHdrMap->get($idNeraca);
                $resolvedSide = $this->resolveNeracaSide($neracaHdr);
                $category = [
                    'key' => 'NERACA-' . $neracaHdr->id,
                    'label' => (string) ($neracaHdr->rincian ?? '-'),
                    'side' => $resolvedSide,
                    'parent' => $resolvedSide === 'aktiva' ? 'Aktiva Lainnya' : 'Pasiva Lainnya',
                    'parent_order' => $resolvedSide === 'aktiva' ? 35 : 70,
                    'order' => (int) ($neracaHdr->id ?? 9999)
                ];
            }

            if (!$category) {
                $unmappedCount++;
                $unmappedAccounts[] = [
                    'kode' => $kode,
                    'nama_akun' => $nama
                ];
                continue;
            }

            $sidePreference = $category['side'];
            $targetSide = $sidePreference;

            // Tampilkan akun tetap di sisi naturalnya agar struktur neraca tidak berpindah kolom.
            // Nominal ditampilkan absolut; sisi akun sudah menjelaskan arah saldonya.
            $amountSigned = $sidePreference === 'aktiva'
                ? ($debit - $kredit)
                : ($kredit - $debit);
            $amountDisplay = abs($amountSigned);

            if (abs($amountSigned) < 0.5) {
                continue;
            }

            $row = [
                'kode' => $kode,
                'nama_akun' => $nama,
                'plotting' => $category['label'],
                'nilai_raw' => $amountDisplay,
                'nilai' => number_format($amountDisplay, 0, ',', '.'),
                'parent' => $category['parent'] ?? null
            ];

            if ($targetSide === 'aktiva') {
                $aktivaRows[] = $row;
            } else {
                $pasivaRows[] = $row;
            }

            $addToGroup($row, array_merge($category, ['side' => $targetSide]));
        }

        if (abs($labaRugiBerjalan) > 0.5) {
            $category = $blueprint['laba_ditahan'] ?? [
                'key' => 'LABA-DITAHAN',
                'label' => 'Laba Ditahan / Berjalan',
                'side' => 'pasiva',
                'parent' => 'Ekuitas',
                'parent_order' => 60,
                'order' => 3
            ];

            $row = [
                'kode' => '3-LR',
                'nama_akun' => $labaRugiBerjalan >= 0 ? 'Laba Berjalan' : 'Rugi Berjalan',
                'plotting' => $category['label'],
                'nilai_raw' => abs($labaRugiBerjalan),
                'nilai' => number_format(abs($labaRugiBerjalan), 0, ',', '.'),
                'parent' => $category['parent']
            ];

            $targetSide = $category['side'];
            if ($targetSide === 'aktiva') {
                $aktivaRows[] = $row;
            } else {
                $pasivaRows[] = $row;
            }

            $addToGroup($row, $category);
        }

        usort($aktivaRows, fn($a, $b) => strcmp($a['kode'], $b['kode']));
        usort($pasivaRows, fn($a, $b) => strcmp($a['kode'], $b['kode']));

        foreach ($aktivaGroups as &$group) {
            usort($group['items'], fn($a, $b) => strcmp($a['kode'], $b['kode']));
            $group['subtotal'] = number_format($group['subtotal_raw'], 0, ',', '.');
        }
        unset($group);

        foreach ($pasivaGroups as &$group) {
            usort($group['items'], fn($a, $b) => strcmp($a['kode'], $b['kode']));
            $group['subtotal'] = number_format($group['subtotal_raw'], 0, ',', '.');
        }
        unset($group);

        uasort($aktivaGroups, function ($a, $b) {
            $p = ($a['parent_order'] ?? 999) <=> ($b['parent_order'] ?? 999);
            if ($p !== 0) return $p;
            $c = ($a['order'] ?? 9999) <=> ($b['order'] ?? 9999);
            if ($c !== 0) return $c;
            return strcmp($a['rincian'], $b['rincian']);
        });

        uasort($pasivaGroups, function ($a, $b) {
            $p = ($a['parent_order'] ?? 999) <=> ($b['parent_order'] ?? 999);
            if ($p !== 0) return $p;
            $c = ($a['order'] ?? 9999) <=> ($b['order'] ?? 9999);
            if ($c !== 0) return $c;
            return strcmp($a['rincian'], $b['rincian']);
        });

        $totalAktiva = array_sum(array_column($aktivaRows, 'nilai_raw'));
        $totalPasiva = array_sum(array_column($pasivaRows, 'nilai_raw'));

        return [
            'data' => [
                'aktiva' => $aktivaRows,
                'pasiva' => $pasivaRows,
                'aktiva_groups' => array_values($aktivaGroups),
                'pasiva_groups' => array_values($pasivaGroups)
            ],
            'summary' => [
                'total_aktiva_raw' => $totalAktiva,
                'total_pasiva_raw' => $totalPasiva,
                'total_aktiva' => number_format($totalAktiva, 0, ',', '.'),
                'total_pasiva' => number_format($totalPasiva, 0, ',', '.'),
                'balance' => abs($totalAktiva - $totalPasiva) < 0.5,
                'unmapped_accounts' => $unmappedCount,
                'unmapped_account_list' => $unmappedAccounts,
                'difference_raw' => abs($totalAktiva - $totalPasiva),
                'difference' => number_format(abs($totalAktiva - $totalPasiva), 0, ',', '.')
            ]
        ];
    }

    private function buildAktivaTemplate(string $module, string $endDate): array
    {
        if ($module === 'company') {
            $scopeId = (int) session('active_company_id');
            if (!$scopeId) {
                throw new \Exception('Company ID tidak ditemukan');
            }
        } elseif ($module === 'project') {
            $scopeId = (int) session('active_project_id');
            if (!$scopeId) {
                throw new \Exception('Project ID tidak ditemukan');
            }
        } else {
            throw new \Exception('Module tidak dikenali');
        }

        $kasBank = $this->getAktivaKasBank($module, $scopeId, $endDate);
        $piutangUsaha = $this->getAktivaPiutangUsaha($module, $scopeId, $endDate);
        $uangMukaPembelian = $this->getAktivaByKodeTransaksi($module, $scopeId, $endDate, '2012');
        $sewaDibayarDimuka = $this->getAktivaByKodeTransaksi($module, $scopeId, $endDate, '2013');
        $aktivaTetap = $this->getAktivaTetapFromAssets($module, $scopeId, $endDate);

        $groups = [
            $this->makeAktivaGroup('a.', 'Aktiva Lancar', 10, 1, [
                ['kode' => 'AL-01', 'nomor' => '1', 'nama_akun' => 'Kas dan Bank (saldo)', 'nilai_raw' => $kasBank],
                ['kode' => 'AL-02', 'nomor' => '2', 'nama_akun' => 'Piutang Usaha', 'nilai_raw' => $piutangUsaha],
                ['kode' => 'AL-03', 'nomor' => '3', 'nama_akun' => 'Biaya Dibayar Dimuka', 'nilai_raw' => 0],
                ['kode' => 'AL-04', 'nomor' => '4', 'nama_akun' => 'Uang Muka Pembelian', 'nilai_raw' => $uangMukaPembelian],
                ['kode' => 'AL-05', 'nomor' => '5', 'nama_akun' => 'Sewa Dibayar Dimuka', 'nilai_raw' => $sewaDibayarDimuka],
                ['kode' => 'AL-06', 'nomor' => '6', 'nama_akun' => 'Persediaan Real Estate (Tanah & Bangunan Siap Jual)', 'nilai_raw' => 0],
                ['kode' => 'AL-07', 'nomor' => '', 'nama_akun' => 'Bangunan', 'nilai_raw' => 0, 'indent' => 1],
                ['kode' => 'AL-08', 'nomor' => '', 'nama_akun' => 'Bahan Baku', 'nilai_raw' => 0, 'indent' => 1],
                ['kode' => 'AL-09', 'nomor' => '', 'nama_akun' => 'Tanah', 'nilai_raw' => 0, 'indent' => 1],
            ]),
            $this->makeAktivaGroup('b.', 'Aktiva Tetap', 20, 2, [
                ['kode' => 'AT-01', 'nomor' => '1', 'nama_akun' => 'Tanah', 'nilai_raw' => 0],
                ['kode' => 'AT-02', 'nomor' => '2', 'nama_akun' => 'Bangunan', 'nilai_raw' => 0],
                ['kode' => 'AT-03', 'nomor' => '3', 'nama_akun' => 'Inventaris Kantor', 'nilai_raw' => 0],
                ['kode' => 'AT-04', 'nomor' => '4', 'nama_akun' => 'Kendaraan', 'nilai_raw' => $aktivaTetap['kendaraan']],
                ['kode' => 'AT-05', 'nomor' => '5', 'nama_akun' => 'Peralatan Kantor', 'nilai_raw' => $aktivaTetap['peralatan_kantor']],
                ['kode' => 'AT-06', 'nomor' => '6', 'nama_akun' => 'Peralatan Proyek', 'nilai_raw' => 0],
                ['kode' => 'AT-07', 'nomor' => '7', 'nama_akun' => 'Akumulasi Penyusutan (-)', 'nilai_raw' => $aktivaTetap['akumulasi_penyusutan'], 'is_contra' => true],
            ]),
        ];

        $rows = [];
        $total = 0;

        foreach ($groups as $group) {
            foreach ($group['items'] as $item) {
                $rows[] = $item;
            }
            $total += $group['subtotal_raw'];
        }

        return [
            'rows' => $rows,
            'groups' => $groups,
            'total_raw' => $total,
        ];
    }

    private function getAktivaTetapFromAssets(string $module, int $scopeId, string $endDate): array
    {
        $vehicleCondition = "LOWER(TRIM(assets.nama_aset)) LIKE 'mobil%' OR LOWER(TRIM(assets.nama_aset)) LIKE 'motor%'";

        $query = DB::table('assets')
            ->whereNull('assets.deleted_at')
            ->where(function ($q) {
                $q->whereNull('assets.status')
                    ->orWhereNotIn('assets.status', ['terjual', 'hilang', 'rusak']);
            })
            ->where(function ($q) use ($endDate) {
                $q->whereNull('assets.tanggal_pembelian')
                    ->orWhereDate('assets.tanggal_pembelian', '<=', $endDate);
            });

        if ($module === 'company') {
            $projectIds = Project::query()
                ->where('idcompany', $scopeId)
                ->pluck('id');

            $query->where(function ($q) use ($scopeId, $projectIds) {
                $q->where('assets.idcompany', $scopeId);

                if ($projectIds->isNotEmpty()) {
                    $q->orWhereIn('assets.idproject', $projectIds);
                }
            });
        } else {
            $query->where('assets.idproject', $scopeId);
        }

        $totals = $query
            ->selectRaw("COALESCE(SUM(CASE WHEN {$vehicleCondition} THEN assets.harga_perolehan ELSE 0 END), 0) as kendaraan")
            ->selectRaw("COALESCE(SUM(CASE WHEN NOT ({$vehicleCondition}) THEN assets.harga_perolehan ELSE 0 END), 0) as peralatan_kantor")
            ->selectRaw(
                'COALESCE(SUM(COALESCE((
                    SELECT ad.akumulasi_penyusutan
                    FROM asset_depreciations ad
                    WHERE ad.asset_id = assets.id
                        AND ad.periode <= ?
                    ORDER BY ad.periode DESC, ad.id DESC
                    LIMIT 1
                ), 0)), 0) as akumulasi_penyusutan',
                [$endDate]
            )
            ->first();

        return [
            'kendaraan' => (float) ($totals->kendaraan ?? 0),
            'peralatan_kantor' => (float) ($totals->peralatan_kantor ?? 0),
            'akumulasi_penyusutan' => (float) ($totals->akumulasi_penyusutan ?? 0),
        ];
    }

    private function makeAktivaGroup(string $prefix, string $label, int $parentOrder, int $order, array $items): array
    {
        $normalizedItems = array_map(function (array $item) use ($label) {
            $nilaiRaw = abs((float) ($item['nilai_raw'] ?? 0));
            $indent = (int) ($item['indent'] ?? 0);
            $namaAkun = (string) ($item['nama_akun'] ?? '-');
            $isContra = !empty($item['is_contra']);

            if ($indent > 0) {
                $namaAkun = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', $indent) . $namaAkun;
            }

            return [
                'kode' => (string) ($item['kode'] ?? ''),
                'nomor' => (string) ($item['nomor'] ?? ''),
                'nama_akun' => $namaAkun,
                'plotting' => $label,
                'nilai_raw' => $nilaiRaw,
                'nilai' => number_format($nilaiRaw, 0, ',', '.'),
                'parent' => 'Aktiva',
                'is_contra' => $isContra,
            ];
        }, $items);

        $subtotal = array_sum(array_map(function (array $item) {
            $nilaiRaw = (float) ($item['nilai_raw'] ?? 0);
            return !empty($item['is_contra']) ? -$nilaiRaw : $nilaiRaw;
        }, $normalizedItems));

        return [
            'key' => str_replace(' ', '_', strtolower($label)),
            'rincian' => $label,
            'prefix' => $prefix,
            'parent' => 'Aktiva',
            'parent_order' => $parentOrder,
            'order' => $order,
            'items' => $normalizedItems,
            'subtotal_raw' => $subtotal,
            'subtotal' => number_format($subtotal, 0, ',', '.'),
            'subtotal_label' => 'Sub Total ' . $label,
            'template_style' => true,
        ];
    }

    private function getAktivaKasBank(string $module, int $scopeId, string $endDate): float
    {
        $query = DB::table('rekening')
            ->select('rekening.idrek', 'rekening.saldoawal');

        if ($module === 'company') {
            $query->where('rekening.idcompany', $scopeId)
                ->whereNull('rekening.idproject');
        } else {
            $companyId = DB::table('projects')->where('id', $scopeId)->value('idcompany');
            $query->where(function ($accounts) use ($scopeId, $companyId) {
                $accounts->where('rekening.idproject', $scopeId);
                if ($companyId) {
                    $accounts->orWhere(function ($companyAccounts) use ($companyId) {
                        $companyAccounts->whereNull('rekening.idproject')
                            ->where('rekening.idcompany', $companyId);
                    });
                }
            });
        }

        return (float) $query->get()->sum(function ($rekening) use ($endDate) {
            $closingBalance = DB::table('cashflows')
                ->where('idrek', $rekening->idrek)
                ->whereDate('tanggal', '<=', $endDate)
                ->orderByDesc('tanggal')
                ->orderByDesc('id')
                ->value('saldo_akhir');

            return (float) ($closingBalance ?? $rekening->saldoawal ?? 0);
        });
    }

    private function getAktivaPiutangUsaha(string $module, int $scopeId, string $endDate): float
    {
        $angsuranSubQuery = DB::table('angsuran')
            ->select('idnota', DB::raw('SUM(jumlah) as total_angsuran'))
            ->groupBy('idnota');

        $query = DB::table('notas')
            ->leftJoinSub($angsuranSubQuery, 'angsuran_total', function ($join) {
                $join->on('notas.id', '=', 'angsuran_total.idnota');
            })
            ->where('notas.cashflow', 'out')
            ->where('notas.paymen_method', 'tempo')
            ->where('notas.status', '!=', 'paid')
            ->whereDate('notas.tanggal', '<=', $endDate)
            ->whereNull('notas.deleted_at');

        if ($module === 'company') {
            $query->where('notas.idcompany', $scopeId)
                ->whereNull('notas.idproject');
        } else {
            $query->where('notas.idproject', $scopeId);
        }

        return (float) $query
            ->selectRaw('COALESCE(SUM(GREATEST(notas.total - COALESCE(angsuran_total.total_angsuran, 0), 0)), 0) as total_piutang')
            ->value('total_piutang');
    }

    private function getAktivaByKodeTransaksi(string $module, int $scopeId, string $endDate, string $kodeTransaksi): float
    {
        $query = DB::table('nota_transactions')
            ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
            ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
            ->where('kodetransaksi.kodetransaksi', $kodeTransaksi)
            ->where('notas.status', 'paid')
            ->whereDate('notas.tanggal', '<=', $endDate)
            ->whereNull('notas.deleted_at')
            ->whereNull('nota_transactions.deleted_at');

        if ($module === 'company') {
            $query->where('notas.idcompany', $scopeId)
                ->whereNull('notas.idproject');
        } else {
            $query->where('notas.idproject', $scopeId);
        }

        return (float) $query->sum('nota_transactions.total');
    }

    private function resolveNeracaSide($neraca): string
    {
        $isAktiva = $this->normalizeNeracaFlag($neraca->aktiva ?? null);
        $isPasiva = $this->normalizeNeracaFlag($neraca->pasiva ?? null);

        if ($isAktiva && !$isPasiva) {
            return 'aktiva';
        }

        if ($isPasiva && !$isAktiva) {
            return 'pasiva';
        }

        // Default aman: pasiva jika flag tidak jelas
        return 'pasiva';
    }

    private function normalizeNeracaFlag($value): bool
    {
        if (is_null($value)) {
            return false;
        }

        $normalized = strtolower(trim((string) $value));
        return in_array($normalized, ['1', 'y', 'yes', 'true', 'aktiva', 'asset', 'aset'], true);
    }

    /**
     * Blueprint kategori neraca sesuai kebutuhan user
     */
    private function getNeracaBlueprint(): array
    {
        $parentOrder = [
            'Aktiva Lancar' => 10,
            'Aktiva Tetap' => 20,
            'Aktiva Lancar Lainnya' => 30,
            'Hutang Jangka Pendek' => 40,
            'Hutang Jangka Panjang' => 50,
            'Ekuitas' => 60,
        ];

        return [
            'kas_bank' => [
                'key' => 'kas_bank',
                'label' => 'Kas dan Bank',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar',
                'parent_order' => $parentOrder['Aktiva Lancar'],
                'order' => 1,
                'keywords' => ['kas', 'bank', 'cash', 'rekening', 'giro', 'kas kecil'],
                'match_rekening' => true,
            ],
            'piutang_usaha' => [
                'key' => 'piutang_usaha',
                'label' => 'Piutang Usaha',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar',
                'parent_order' => $parentOrder['Aktiva Lancar'],
                'order' => 2,
                'keywords' => ['piutang usaha', 'piutang penjualan', 'penjualan tempo', 'tagihan progress', 'tagihan pembangunan', 'tagihan vendor', 'tagihan kontraktor', 'penyewaan', 'piutang sewa', 'piutang proyek'],
            ],
            'biaya_dimuka' => [
                'key' => 'biaya_dimuka',
                'label' => 'Biaya Dibayar Dimuka',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar',
                'parent_order' => $parentOrder['Aktiva Lancar'],
                'order' => 3,
                'keywords' => ['biaya dibayar dimuka', 'beban dibayar dimuka', 'prepaid expense', 'dibayar dimuka'],
            ],
            'uang_muka_pembelian' => [
                'key' => 'uang_muka_pembelian',
                'label' => 'Uang Muka Pembelian',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar',
                'parent_order' => $parentOrder['Aktiva Lancar'],
                'order' => 4,
                'keywords' => ['uang muka pembelian', 'dp pembelian', 'dp tanah', 'dp material', 'advance purchase', 'uang muka tanah'],
            ],
            'sewa_dimuka' => [
                'key' => 'sewa_dimuka',
                'label' => 'Sewa Dibayar Dimuka',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar',
                'parent_order' => $parentOrder['Aktiva Lancar'],
                'order' => 5,
                'keywords' => ['sewa dibayar dimuka', 'prepaid rent', 'sewa bayar dimuka'],
            ],
            'persediaan_real_estate' => [
                'key' => 'persediaan_real_estate',
                'label' => 'Persediaan Real Estate (Tanah & Bangunan Siap Jual)',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar',
                'parent_order' => $parentOrder['Aktiva Lancar'],
                'order' => 6,
                'keywords' => ['persediaan', 'inventory', 'stok', 'real estate', 'tanah', 'bangunan', 'bahan baku', 'material'],
            ],
            'tanah_tetap' => [
                'key' => 'tanah_tetap',
                'label' => 'Tanah',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 1,
                'keywords' => ['tanah', 'lahan'],
            ],
            'bangunan_tetap' => [
                'key' => 'bangunan_tetap',
                'label' => 'Bangunan',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 2,
                'keywords' => ['bangunan', 'gedung'],
            ],
            'inventaris_kantor' => [
                'key' => 'inventaris_kantor',
                'label' => 'Inventaris Kantor',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 3,
                'keywords' => ['inventaris', 'furniture', 'perabot'],
            ],
            'kendaraan' => [
                'key' => 'kendaraan',
                'label' => 'Kendaraan',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 4,
                'keywords' => ['kendaraan', 'mobil', 'motor', 'truck', 'truk'],
            ],
            'peralatan_kantor' => [
                'key' => 'peralatan_kantor',
                'label' => 'Peralatan Kantor',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 5,
                'keywords' => ['peralatan kantor', 'alat kantor', 'komputer', 'printer', 'laptop', 'elektronik'],
            ],
            'peralatan_proyek' => [
                'key' => 'peralatan_proyek',
                'label' => 'Peralatan Proyek',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 6,
                'keywords' => ['peralatan proyek', 'alat proyek', 'alat berat', 'mesin', 'tool', 'scaffold'],
            ],
            'akumulasi_penyusutan' => [
                'key' => 'akumulasi_penyusutan',
                'label' => 'Akumulasi Penyusutan (-)',
                'side' => 'aktiva',
                'parent' => 'Aktiva Tetap',
                'parent_order' => $parentOrder['Aktiva Tetap'],
                'order' => 99,
                'keywords' => ['akumulasi', 'penyusutan', 'depresiasi'],
                'is_contra' => true,
            ],
            'piutang_pengurus' => [
                'key' => 'piutang_pengurus',
                'label' => 'Piutang Pengurus',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar Lainnya',
                'parent_order' => $parentOrder['Aktiva Lancar Lainnya'],
                'order' => 1,
                'keywords' => ['piutang pengurus', 'piutang direktur', 'piutang owner', 'piutang mas edy', 'piutang mas ipul', 'piutang ghozali', 'piutang amal', 'piutang next project'],
            ],
            'piutang_karyawan' => [
                'key' => 'piutang_karyawan',
                'label' => 'Piutang Karyawan',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar Lainnya',
                'parent_order' => $parentOrder['Aktiva Lancar Lainnya'],
                'order' => 2,
                'keywords' => ['piutang karyawan', 'kasbon', 'pinjaman karyawan', 'employee loan'],
            ],
            'piutang_lainnya' => [
                'key' => 'piutang_lainnya',
                'label' => 'Piutang Lainnya',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar Lainnya',
                'parent_order' => $parentOrder['Aktiva Lancar Lainnya'],
                'order' => 3,
                'keywords' => ['piutang konsumen', 'piutang pihak lain', 'piutang lainnya', 'piutang lain'],
            ],
            'piutang_antar_perusahaan' => [
                'key' => 'piutang_antar_perusahaan',
                'label' => 'Piutang Antar Perusahaan',
                'side' => 'aktiva',
                'parent' => 'Aktiva Lancar Lainnya',
                'parent_order' => $parentOrder['Aktiva Lancar Lainnya'],
                'order' => 4,
                'keywords' => ['piutang antar perusahaan', 'piutang perusahaan', 'piutang group', 'piutang afiliasi', 'intercompany'],
            ],
            'hutang_usaha_pendek' => [
                'key' => 'hutang_usaha_pendek',
                'label' => 'Hutang Usaha',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 1,
                'keywords' => ['hutang usaha', 'utang usaha', 'hutang vendor', 'hutang kontraktor', 'hutang jasa', 'hutang supplier', 'hutang pemasok'],
            ],
            'hutang_bank_pendek' => [
                'key' => 'hutang_bank_pendek',
                'label' => 'Hutang Bank',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 2,
                'keywords' => ['hutang bank', 'utang bank', 'pinjaman bank', 'kredit bank', 'overdraft'],
            ],
            'hutang_pembiayaan_pendek' => [
                'key' => 'hutang_pembiayaan_pendek',
                'label' => 'Hutang Pembiayaan / Kredit Modal Kerja',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 3,
                'keywords' => ['pembiayaan', 'kredit modal kerja', 'leasing', 'kmk', 'btm', 'bprs', 'weleri', 'bkk', 'binama', 'kjks'],
            ],
            'hutang_pajak_pendek' => [
                'key' => 'hutang_pajak_pendek',
                'label' => 'Hutang Pajak',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 4,
                'keywords' => ['hutang pajak', 'utang pajak', 'ppn', 'pph', 'bphtb', 'pbb', 'tax payable'],
            ],
            'hutang_aset_pendek' => [
                'key' => 'hutang_aset_pendek',
                'label' => 'Hutang Aset',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 5,
                'keywords' => ['hutang aset', 'utang aset', 'hutang pembelian aset'],
            ],
            'uang_muka_diterima' => [
                'key' => 'uang_muka_diterima',
                'label' => 'Uang Muka yang Diterima (Pendapatan Diterima Dimuka)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 6,
                'keywords' => ['uang muka diterima', 'booking fee', 'dp', 'pendapatan diterima dimuka', 'advance received', 'uang muka penjualan'],
            ],
            'hutang_lain_pendek' => [
                'key' => 'hutang_lain_pendek',
                'label' => 'Hutang Lain-Lain',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Pendek',
                'parent_order' => $parentOrder['Hutang Jangka Pendek'],
                'order' => 7,
                'keywords' => ['hutang sewa', 'hutang bunga', 'hutang dividen', 'hutang karyawan', 'hutang gaji', 'hutang pengurus', 'pinjam', 'hutang lain'],
            ],
            'hutang_usaha_panjang' => [
                'key' => 'hutang_usaha_panjang',
                'label' => 'Hutang Usaha (Jangka Panjang)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Panjang',
                'parent_order' => $parentOrder['Hutang Jangka Panjang'],
                'order' => 1,
                'keywords' => ['hutang usaha jangka panjang', 'utang usaha jangka panjang', 'long term account payable'],
            ],
            'hutang_bank_panjang' => [
                'key' => 'hutang_bank_panjang',
                'label' => 'Hutang Bank (Jangka Panjang)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Panjang',
                'parent_order' => $parentOrder['Hutang Jangka Panjang'],
                'order' => 2,
                'keywords' => ['jangka panjang', 'long term loan', 'lt loan', 'hutang bank jangka panjang', 'pinjaman bank jangka panjang'],
            ],
            'hutang_pembiayaan_panjang' => [
                'key' => 'hutang_pembiayaan_panjang',
                'label' => 'Hutang Pembiayaan (Jangka Panjang)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Panjang',
                'parent_order' => $parentOrder['Hutang Jangka Panjang'],
                'order' => 3,
                'keywords' => ['pembiayaan jangka panjang', 'long term financing', 'leasing jangka panjang'],
            ],
            'hutang_pajak_panjang' => [
                'key' => 'hutang_pajak_panjang',
                'label' => 'Hutang Pajak (Jangka Panjang)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Panjang',
                'parent_order' => $parentOrder['Hutang Jangka Panjang'],
                'order' => 4,
                'keywords' => ['hutang pajak jangka panjang', 'tax long term'],
            ],
            'hutang_aset_panjang' => [
                'key' => 'hutang_aset_panjang',
                'label' => 'Hutang Aset (Jangka Panjang)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Panjang',
                'parent_order' => $parentOrder['Hutang Jangka Panjang'],
                'order' => 5,
                'keywords' => ['hutang aset jangka panjang', 'utang aset jangka panjang'],
            ],
            'hutang_lain_panjang' => [
                'key' => 'hutang_lain_panjang',
                'label' => 'Hutang Lain - lain (Jangka Panjang)',
                'side' => 'pasiva',
                'parent' => 'Hutang Jangka Panjang',
                'parent_order' => $parentOrder['Hutang Jangka Panjang'],
                'order' => 6,
                'keywords' => ['hutang jangka panjang lainnya', 'utang jangka panjang lainnya', 'long term payable'],
            ],
            'modal_disetor' => [
                'key' => 'modal_disetor',
                'label' => 'Modal Disetor',
                'side' => 'pasiva',
                'parent' => 'Ekuitas',
                'parent_order' => $parentOrder['Ekuitas'],
                'order' => 1,
                'keywords' => ['modal disetor', 'modal setor', 'paid up capital'],
            ],
            'laba_ditahan' => [
                'key' => 'laba_ditahan',
                'label' => 'Laba Ditahan',
                'side' => 'pasiva',
                'parent' => 'Ekuitas',
                'parent_order' => $parentOrder['Ekuitas'],
                'order' => 2,
                'keywords' => ['laba ditahan', 'retained earning'],
            ],
        ];
    }

    /**
     * Mapping akun ke kategori blueprint neraca
     */
    private function matchBlueprintCategory(array $account, $neracaHdrMap, array $blueprint): ?array
    {
        $name = strtolower((string) ($account['nama_akun'] ?? ''));
        $kode = strtolower((string) ($account['kode'] ?? ''));
        $isRekening = (bool) ($account['is_rekening'] ?? false);
        $idNeraca = $account['idneraca'] ?? null;
        $neracaName = null;
        $isLongTerm = str_contains($name, 'jangka panjang') || str_contains($name, 'long term');

        if (!empty($account['is_construction_payable']) && isset($blueprint['hutang_usaha_pendek'])) {
            return array_merge(
                ['key' => 'hutang_usaha_pendek'],
                $blueprint['hutang_usaha_pendek']
            );
        }

        if (!empty($account['is_pembiayaan']) && isset($blueprint['hutang_pembiayaan_panjang'])) {
            return array_merge(
                ['key' => 'hutang_pembiayaan_panjang'],
                $blueprint['hutang_pembiayaan_panjang']
            );
        }

        if ($idNeraca && $neracaHdrMap->has($idNeraca)) {
            $neracaName = strtolower((string) ($neracaHdrMap->get($idNeraca)->rincian ?? ''));
            $isLongTerm = $isLongTerm || str_contains($neracaName, 'jangka panjang') || str_contains($neracaName, 'long term');
        }

        foreach ($blueprint as $key => $def) {
            if (!isset($def['key'])) {
                $def['key'] = $key;
            }

            if (!empty($def['match_rekening']) && $isRekening) {
                return $def;
            }

            $parentLabel = strtolower((string) ($def['parent'] ?? ''));
            $isCategoryLong = str_contains($parentLabel, 'jangka panjang');
            $isCategoryShort = str_contains($parentLabel, 'jangka pendek');

            if ($isLongTerm && $isCategoryShort) {
                continue;
            }

            if (!$isLongTerm && $isCategoryLong) {
                continue;
            }

            if (!empty($def['codes'])) {
                foreach ($def['codes'] as $prefix) {
                    if (str_starts_with($kode, strtolower($prefix))) {
                        return $def;
                    }
                }
            }

            foreach ($def['keywords'] ?? [] as $kw) {
                if ($kw === '') {
                    continue;
                }

                if (str_contains($name, $kw) || ($neracaName && str_contains($neracaName, $kw))) {
                    return $def;
                }
            }
        }

        return null;
    }

    public function neracaSaldo()
    {
        $startDate = now()->startOfMonth()->format('Y-m-d');
        $endDate = now()->endOfMonth()->format('Y-m-d');
        $module = session('active_project_module');
        
        return view('transaksi.laporan.neraca_saldo', compact('startDate', 'endDate', 'module'));
    }

    /**
     * Get data Neraca Saldo (Trial Balance)
     */
    public function neracaSaldoData(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        
        // Validasi input
        if (empty($startDate) || empty($endDate)) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal awal dan akhir harus diisi'
            ], 400);
        }

        try {
            if ($module == 'project') {
                $data = $this->getNeracaSaldoProject($startDate, $endDate);
            } elseif ($module == 'company') {
                $data = $this->getNeracaSaldoCompany($startDate, $endDate);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Module tidak dikenali'
                ], 400);
            }

            return response()->json([
                'success' => true,
                'data' => $data['accounts'],
                'summary' => $data['summary'],
                'period' => [
                    'start' => $startDate,
                    'end' => $endDate,
                    'module' => $module
                ]
            ]);

        } catch (\Exception $e) {
            \Log::error('Error generating neraca saldo:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get Neraca Saldo untuk Project
     */
    private function getNeracaSaldoProject($startDate, $endDate)
    {
        $projectId = session('active_project_id');
        
        if (!$projectId) {
            throw new \Exception('Project ID tidak ditemukan');
        }

        // Ambil semua kode transaksi (COA)
        $coaList = KodeTransaksi::orderBy('kodetransaksi')->get();

        $accounts = [];
        $totalDebit = 0;
        $totalKredit = 0;

        foreach ($coaList as $coa) {
            // Hitung total debit dan kredit per COA
            $transactions = NotaTransaction::select([
                    'nota_transactions.total',
                    'notas.cashflow',
                    'kodetransaksi.kodetransaksi',
                    DB::raw('CASE 
                        WHEN (kodetransaksi.transaksi = "pendapatan" OR kodetransaksi.kodetransaksi LIKE "4%") 
                        AND notas.cashflow = "in" THEN "kredit"
                        WHEN (kodetransaksi.transaksi = "pendapatan" OR kodetransaksi.kodetransaksi LIKE "4%") 
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.transaksi = "beban" OR kodetransaksi.kodetransaksi LIKE "5%") 
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.transaksi = "beban" OR kodetransaksi.kodetransaksi LIKE "5%") 
                        AND notas.cashflow = "in" THEN "kredit"
                        WHEN kodetransaksi.kodetransaksi LIKE "1%"
                        AND notas.cashflow = "in" THEN "debit"
                        WHEN kodetransaksi.kodetransaksi LIKE "1%"
                        AND notas.cashflow = "out" THEN "kredit"
                        WHEN kodetransaksi.kodetransaksi LIKE "2%"
                        AND notas.cashflow = "in" THEN "kredit"
                        WHEN kodetransaksi.kodetransaksi LIKE "2%"
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.kodetransaksi LIKE "3%") 
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.kodetransaksi LIKE "3%") 
                        AND notas.cashflow = "in" THEN "kredit"
                        ELSE "debit"
                    END as position')
                ])
                ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
                ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
                ->where('notas.idproject', $projectId)
                ->where('notas.status', 'paid')
                ->whereBetween('notas.tanggal', [$startDate, $endDate])
                ->where('nota_transactions.idkodetransaksi', $coa->id)
                ->get();

            $debit = 0;
            $kredit = 0;

            foreach ($transactions as $trans) {
                if ($trans->position == 'debit') {
                    $debit += $trans->total;
                } else {
                    $kredit += $trans->total;
                }
            }

            // Hanya tampilkan akun yang memiliki transaksi
            if ($debit > 0 || $kredit > 0) {
                $accounts[] = [
                    'idkodetransaksi' => $coa->id,
                    'idneraca' => $coa->idneraca,
                    'kode' => $coa->kodetransaksi,
                    'nama_akun' => $coa->transaksi,
                    'jenis' => $coa->transaksi ?? 'lainnya',
                    'debit' => number_format($debit, 0, ',', '.'),
                    'kredit' => number_format($kredit, 0, ',', '.'),
                    'debit_raw' => $debit,
                    'kredit_raw' => $kredit
                ];

                $totalDebit += $debit;
                $totalKredit += $kredit;
            }
        }

        // Tambahkan saldo rekening (Aset)
        $rekenings = $this->getSaldoRekeningProject($projectId);
        
        foreach ($rekenings as $rekening) {
            if ($rekening['saldo_raw'] != 0) {
                $position = $rekening['saldo_raw'] > 0 ? 'debit' : 'kredit';
                $debitAmount = $position == 'debit' ? abs($rekening['saldo_raw']) : 0;
                $kreditAmount = $position == 'kredit' ? abs($rekening['saldo_raw']) : 0;
                
                $accounts[] = [
                    'kode' => '1' . str_pad($rekening['id'], 3, '0', STR_PAD_LEFT),
                    'nama_akun' => 'Kas/Bank - ' . $rekening['nama'],
                    'jenis' => 'aset',
                    'debit' => number_format($debitAmount, 0, ',', '.'),
                    'kredit' => number_format($kreditAmount, 0, ',', '.'),
                    'debit_raw' => $debitAmount,
                    'kredit_raw' => $kreditAmount,
                    'is_rekening' => true
                ];

                $totalDebit += $debitAmount;
                $totalKredit += $kreditAmount;
            }
        }

        $pembiayaanOutstanding = $this->getPembiayaanOutstandingAccount('project', $endDate);
        if ($pembiayaanOutstanding) {
            $accounts[] = $pembiayaanOutstanding;
            $totalDebit += $pembiayaanOutstanding['debit_raw'];
            $totalKredit += $pembiayaanOutstanding['kredit_raw'];
        }

        // Urutkan berdasarkan kode akun
        usort($accounts, function($a, $b) {
            return strcmp($a['kode'], $b['kode']);
        });

        return [
            'accounts' => $accounts,
            'summary' => [
                'total_debit' => number_format($totalDebit, 0, ',', '.'),
                'total_kredit' => number_format($totalKredit, 0, ',', '.'),
                'total_debit_raw' => $totalDebit,
                'total_kredit_raw' => $totalKredit,
                'balance' => $totalDebit == $totalKredit,
                'difference' => number_format(abs($totalDebit - $totalKredit), 0, ',', '.'),
                'total_accounts' => count($accounts)
            ]
        ];
    }

    /**
     * Get saldo rekening untuk project
     */
    private function getSaldoRekeningProject($projectId)
    {
        $companyId = session('active_company_id');
        
        $rekenings = DB::table('rekening')
            ->select([
                'rekening.idrek as id',
                'rekening.norek',
                'rekening.namarek as nama',
                'rekening.saldo',
                DB::raw('CASE 
                    WHEN rekening.idproject IS NOT NULL THEN "project" 
                    ELSE "company" 
                END as rekening_type')
            ])
            ->where(function($query) use ($projectId, $companyId) {
                $query->where('rekening.idproject', $projectId)
                      ->orWhere(function($q) use ($companyId) {
                          $q->whereNull('rekening.idproject')
                            ->where('rekening.idcompany', $companyId);
                      });
            })
            ->orderBy('rekening_type', 'desc')
            ->orderBy('rekening.namarek')
            ->get()
            ->map(function($item) {
                return [
                    'id' => $item->id,
                    'norek' => $item->norek,
                    'nama' => $item->nama,
                    'saldo' => number_format($item->saldo, 0, ',', '.'),
                    'saldo_raw' => $item->saldo,
                    'type' => $item->rekening_type
                ];
            })
            ->toArray();

        return $rekenings;
    }

    /**
     * Get Neraca Saldo untuk Company (PT)
     */
    private function getNeracaSaldoCompany($startDate, $endDate)
    {
        $companyId = session('active_company_id');
        
        if (!$companyId) {
            throw new \Exception('Company ID tidak ditemukan');
        }

        // Ambil semua kode transaksi (COA)
        $coaList = KodeTransaksi::orderBy('kodetransaksi')->get();

        $accounts = [];
        $totalDebit = 0;
        $totalKredit = 0;

        // Ambil semua project dalam company
        $projects = DB::table('projects')
            ->where('idcompany', $companyId)
            ->pluck('id');

        foreach ($coaList as $coa) {
            // Hitung total debit dan kredit per COA untuk semua project
            $transactions = NotaTransaction::select([
                    'nota_transactions.total',
                    'notas.cashflow',
                    'kodetransaksi.kodetransaksi',
                    DB::raw('CASE 
                        WHEN (kodetransaksi.transaksi = "pendapatan" OR kodetransaksi.kodetransaksi LIKE "4%") 
                        AND notas.cashflow = "in" THEN "kredit"
                        WHEN (kodetransaksi.transaksi = "pendapatan" OR kodetransaksi.kodetransaksi LIKE "4%") 
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.transaksi = "beban" OR kodetransaksi.kodetransaksi LIKE "5%") 
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.transaksi = "beban" OR kodetransaksi.kodetransaksi LIKE "5%") 
                        AND notas.cashflow = "in" THEN "kredit"
                        WHEN kodetransaksi.kodetransaksi LIKE "1%"
                        AND notas.cashflow = "in" THEN "debit"
                        WHEN kodetransaksi.kodetransaksi LIKE "1%"
                        AND notas.cashflow = "out" THEN "kredit"
                        WHEN kodetransaksi.kodetransaksi LIKE "2%"
                        AND notas.cashflow = "in" THEN "kredit"
                        WHEN kodetransaksi.kodetransaksi LIKE "2%"
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.kodetransaksi LIKE "3%") 
                        AND notas.cashflow = "out" THEN "debit"
                        WHEN (kodetransaksi.kodetransaksi LIKE "3%") 
                        AND notas.cashflow = "in" THEN "kredit"
                        ELSE "debit"
                    END as position')
                ])
                ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
                ->join('kodetransaksi', 'nota_transactions.idkodetransaksi', '=', 'kodetransaksi.id')
                ->whereIn('notas.idproject', $projects)
                ->where('notas.status', 'paid')
                ->whereBetween('notas.tanggal', [$startDate, $endDate])
                ->where('nota_transactions.idkodetransaksi', $coa->id)
                ->get();

            $debit = 0;
            $kredit = 0;

            foreach ($transactions as $trans) {
                if ($trans->position == 'debit') {
                    $debit += $trans->total;
                } else {
                    $kredit += $trans->total;
                }
            }

            // Hanya tampilkan akun yang memiliki transaksi
            if ($debit > 0 || $kredit > 0) {
                $accounts[] = [
                    'idkodetransaksi' => $coa->id,
                    'idneraca' => $coa->idneraca,
                    'kode' => $coa->kodetransaksi,
                    'nama_akun' => $coa->transaksi,
                    'jenis' => $coa->transaksi ?? 'lainnya',
                    'debit' => number_format($debit, 0, ',', '.'),
                    'kredit' => number_format($kredit, 0, ',', '.'),
                    'debit_raw' => $debit,
                    'kredit_raw' => $kredit
                ];

                $totalDebit += $debit;
                $totalKredit += $kredit;
            }
        }

        // Tambahkan saldo rekening PT (Aset)
        $rekenings = $this->getSaldoRekeningCompany($companyId);
        
        foreach ($rekenings as $rekening) {
            if ($rekening['saldo_raw'] != 0) {
                $position = $rekening['saldo_raw'] > 0 ? 'debit' : 'kredit';
                $debitAmount = $position == 'debit' ? abs($rekening['saldo_raw']) : 0;
                $kreditAmount = $position == 'kredit' ? abs($rekening['saldo_raw']) : 0;
                
                $accounts[] = [
                    'kode' => '1' . str_pad($rekening['id'], 3, '0', STR_PAD_LEFT),
                    'nama_akun' => 'Kas/Bank PT - ' . $rekening['nama'],
                    'jenis' => 'aset',
                    'debit' => number_format($debitAmount, 0, ',', '.'),
                    'kredit' => number_format($kreditAmount, 0, ',', '.'),
                    'debit_raw' => $debitAmount,
                    'kredit_raw' => $kreditAmount,
                    'is_rekening' => true
                ];

                $totalDebit += $debitAmount;
                $totalKredit += $kreditAmount;
            }
        }

        $pembiayaanOutstanding = $this->getPembiayaanOutstandingAccount('company', $endDate);
        if ($pembiayaanOutstanding) {
            $accounts[] = $pembiayaanOutstanding;
            $totalDebit += $pembiayaanOutstanding['debit_raw'];
            $totalKredit += $pembiayaanOutstanding['kredit_raw'];
        }

        // Urutkan berdasarkan kode akun
        usort($accounts, function($a, $b) {
            return strcmp($a['kode'], $b['kode']);
        });

        return [
            'accounts' => $accounts,
            'summary' => [
                'total_debit' => number_format($totalDebit, 0, ',', '.'),
                'total_kredit' => number_format($totalKredit, 0, ',', '.'),
                'total_debit_raw' => $totalDebit,
                'total_kredit_raw' => $totalKredit,
                'balance' => $totalDebit == $totalKredit,
                'difference' => number_format(abs($totalDebit - $totalKredit), 0, ',', '.'),
                'total_accounts' => count($accounts),
                'total_projects' => count($projects)
            ]
        ];
    }

    /**
     * Get saldo rekening untuk company
     */
    private function getSaldoRekeningCompany($companyId)
    {
        $rekenings = DB::table('rekening')
            ->select([
                'rekening.idrek as id',
                'rekening.norek',
                'rekening.namarek as nama',
                'rekening.saldo'
            ])
            ->where('rekening.idcompany', $companyId)
            ->whereNull('rekening.idproject')
            ->orderBy('rekening.namarek')
            ->get()
            ->map(function($item) {
                return [
                    'id' => $item->id,
                    'norek' => $item->norek,
                    'nama' => $item->nama,
                    'saldo' => number_format($item->saldo, 0, ',', '.'),
                    'saldo_raw' => $item->saldo
                ];
            })
            ->toArray();

        return $rekenings;
    }

    /**
     * Export Neraca Saldo ke Excel
     */
    public function exportNeracaSaldoExcel(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        
        try {
            if ($module == 'project') {
                $data = $this->getNeracaSaldoProject($startDate, $endDate);
                $title = 'Neraca Saldo Project';
            } elseif ($module == 'company') {
                $data = $this->getNeracaSaldoCompany($startDate, $endDate);
                $title = 'Neraca Saldo PT/Company';
            } else {
                return response()->back()->with('error', 'Module tidak dikenali');
            }

            // Generate Excel
            return $this->generateExcelNeracaSaldo($data, $title, $startDate, $endDate);

        } catch (\Exception $e) {
            \Log::error('Error exporting neraca saldo:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->back()->with('error', 'Gagal export: ' . $e->getMessage());
        }
    }

    /**
     * Generate Excel file for Neraca Saldo
     */
    private function generateExcelNeracaSaldo($data, $title, $startDate, $endDate)
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        
        // Set title and headers
        $sheet->setCellValue('A1', $title);
        $sheet->setCellValue('A2', 'Periode: ' . Carbon::parse($startDate)->format('d/m/Y') . ' - ' . Carbon::parse($endDate)->format('d/m/Y'));
        
        $sheet->setCellValue('A4', 'Kode Akun');
        $sheet->setCellValue('B4', 'Nama Akun');
        $sheet->setCellValue('C4', 'Debit');
        $sheet->setCellValue('D4', 'Kredit');
        
        // Style for headers
        $headerStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFE0E0E0']
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN]
            ]
        ];
        
        $sheet->getStyle('A4:D4')->applyFromArray($headerStyle);
        
        // Fill data
        $row = 5;
        foreach ($data['accounts'] as $account) {
            $sheet->setCellValue('A' . $row, $account['kode']);
            $sheet->setCellValue('B' . $row, $account['nama_akun']);
            $sheet->setCellValue('C' . $row, $account['debit_raw']);
            $sheet->setCellValue('D' . $row, $account['kredit_raw']);
            
            // Format numbers
            $sheet->getStyle('C' . $row . ':D' . $row)->getNumberFormat()
                ->setFormatCode('#,##0');
            
            $row++;
        }
        
        // Add totals
        $totalRow = $row + 1;
        $sheet->setCellValue('B' . $totalRow, 'TOTAL');
        $sheet->setCellValue('C' . $totalRow, $data['summary']['total_debit_raw']);
        $sheet->setCellValue('D' . $totalRow, $data['summary']['total_kredit_raw']);
        
        $totalStyle = [
            'font' => ['bold' => true],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFD9EAD3']
            ],
            'borders' => [
                'top' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_DOUBLE],
                'bottom' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_DOUBLE]
            ]
        ];
        
        $sheet->getStyle('B' . $totalRow . ':D' . $totalRow)->applyFromArray($totalStyle);
        $sheet->getStyle('C' . $totalRow . ':D' . $totalRow)->getNumberFormat()
            ->setFormatCode('#,##0');
        
        // Auto size columns
        foreach (range('A', 'D') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        
        // Add balance status
        $statusRow = $totalRow + 1;
        $status = $data['summary']['balance'] ? 'SEIMBANG' : 'TIDAK SEIMBANG';
        $statusColor = $data['summary']['balance'] ? '00FF00' : 'FF0000';
        
        $sheet->setCellValue('B' . $statusRow, 'Status:');
        $sheet->setCellValue('C' . $statusRow, $status);
        $sheet->mergeCells('C' . $statusRow . ':D' . $statusRow);
        
        $statusStyle = [
            'font' => [
                'bold' => true,
                'color' => ['argb' => 'FF' . $statusColor]
            ]
        ];
        $sheet->getStyle('C' . $statusRow)->applyFromArray($statusStyle);
        
        if (!$data['summary']['balance']) {
            $diffRow = $statusRow + 1;
            $sheet->setCellValue('B' . $diffRow, 'Selisih:');
            $sheet->setCellValue('C' . $diffRow, $data['summary']['difference']);
            $sheet->getStyle('C' . $diffRow)->getNumberFormat()
                ->setFormatCode('#,##0');
        }
        
        // Save file
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $filename = 'neraca-saldo-' . date('Y-m-d') . '.xlsx';
        
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');
        
        $writer->save('php://output');
        exit;
    }

    /**
     * Print Neraca Saldo
     */
    public function printNeracaSaldo(Request $request)
    {
        $startDate = $request->input('start_date', now()->startOfMonth()->format('Y-m-d'));
        $endDate = $request->input('end_date', now()->endOfMonth()->format('Y-m-d'));
        $module = $request->input('module', session('active_project_module'));
        
        try {
            if ($module == 'project') {
                $data = $this->getNeracaSaldoProject($startDate, $endDate);
                $title = 'Neraca Saldo Project';
            } elseif ($module == 'company') {
                $data = $this->getNeracaSaldoCompany($startDate, $endDate);
                $title = 'Neraca Saldo PT/Company';
            } else {
                return response()->back()->with('error', 'Module tidak dikenali');
            }

            $viewData = [
                'accounts' => $data['accounts'],
                'summary' => $data['summary'],
                'title' => $title,
                'start_date' => Carbon::parse($startDate)->format('d/m/Y'),
                'end_date' => Carbon::parse($endDate)->format('d/m/Y'),
                'print_date' => Carbon::now()->format('d/m/Y H:i:s')
            ];

            $pdf = \PDF::loadView('transaksi.laporan.pdf.neraca_saldo', $viewData);
            
            return $pdf->stream('neraca-saldo-' . date('Y-m-d') . '.pdf');

        } catch (\Exception $e) {
            \Log::error('Error printing neraca saldo:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->back()->with('error', 'Gagal print: ' . $e->getMessage());
        }
    }

    // ==========================
    // LAPORAN PRESENSI VISIT
    // ==========================
    public function rekapVisit()
    {
        $bulan = now()->format('m');
        $tahun = now()->format('Y');
        return view('hris.laporan.rekap_visit', compact('bulan', 'tahun'));
    }

    public function rekapVisitData(Request $request)
    {
        $bulan = $request->input('bulan', now()->format('m'));
        $tahun = $request->input('tahun', now()->format('Y'));

        $awal = Carbon::createFromDate($tahun, $bulan, 1)->startOfDay();
        $akhir = $awal->copy()->endOfMonth();

        // Ambil data pegawai aktif
        $pegawaiList = User::with('unitkerja')
            ->where('status', 'aktif')
            ->whereHas('pegawaiDtl')
            ->get();

        $data = [];

        foreach ($pegawaiList as $p) {
            // Ambil data presensi visit berdasarkan bulan dan tahun
            $presensiVisit = DB::table('presensi_visit')
                ->where('nik', $p->nik)
                ->whereYear('tgl_presensi', $tahun)
                ->whereMonth('tgl_presensi', $bulan)
                ->orderBy('tgl_presensi')
                ->orderBy('jam_in')
                ->get();

            // Kelompokkan berdasarkan tanggal
            $presensiByDate = $presensiVisit->groupBy('tgl_presensi');

            $totalHariVisit = 0;
            
            foreach ($presensiByDate as $tgl => $presensiHari) {
                $visitMasuk = $presensiHari->where('inoutmode', 1)->first();
                $visitPulang = $presensiHari->where('inoutmode', 2)->first();

                // Hitung total hari visit (jika ada masuk dan pulang)
                if ($visitMasuk && $visitPulang) {
                    $totalHariVisit++;
                }
            }

            $data[] = [
                'nik' => $p->nik,
                'nama' => $p->name,
                'unitkerja' => optional($p->unitkerja)->company_name ?? '-',
                'total_hari_visit' => $totalHariVisit,
            ];
        }

        // Untuk DataTables server-side, kita perlu mengembalikan format khusus
        if ($request->ajax() && $request->has('draw')) {
            // DataTables server-side processing
            $draw = $request->input('draw');
            $start = $request->input('start', 0);
            $length = $request->input('length', 10);
            
            // Pagination manual
            $totalRecords = count($data);
            $paginatedData = array_slice($data, $start, $length);
            
            return response()->json([
                'draw' => $draw,
                'recordsTotal' => $totalRecords,
                'recordsFiltered' => $totalRecords,
                'data' => $paginatedData
            ]);
        }
        
        // Untuk non-Datatables request (backward compatibility)
        return response()->json(['data' => $data]);
    }

    // ==========================
    // MONITORING PRESENSI VISIT
    // ==========================
    public function monitoringVisit()
    {
        return view('hris.laporan.monitoring_visit');
    }

    public function monitoringVisitData(Request $request)
    {
        $tanggal = $request->tanggal ?? date('Y-m-d');

        $data = DB::table('presensi_visit as pv')
            ->select(
                'pv.nik',
                'u.nip',
                'u.name',
                'cu.company_name',
                DB::raw('MAX(CASE WHEN pv.inoutmode = 1 THEN pv.jam_in END) as visit_masuk'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 2 THEN pv.jam_in END) as visit_pulang'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 3 THEN pv.jam_in END) as lembur_masuk'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 4 THEN pv.jam_in END) as lembur_pulang'),
                DB::raw('GROUP_CONCAT(DISTINCT CASE WHEN pv.inoutmode = 1 THEN pv.keterangan END) as keterangan_masuk'),
                DB::raw('GROUP_CONCAT(DISTINCT CASE WHEN pv.inoutmode = 2 THEN pv.keterangan END) as keterangan_pulang'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 1 THEN pv.foto_in END) as foto_masuk'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 2 THEN pv.foto_in END) as foto_pulang'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 1 THEN pv.lokasi END) as lokasi_masuk'),
                DB::raw('MAX(CASE WHEN pv.inoutmode = 2 THEN pv.lokasi END) as lokasi_pulang')
            )
            ->join('users as u', 'pv.nik', '=', 'u.nik')
            ->leftJoin('company_units as cu', 'u.id_unitkerja', '=', 'cu.id')
            ->where('pv.tgl_presensi', $tanggal)
            ->groupBy('pv.nik', 'u.nip', 'u.name', 'cu.company_name')
            ->orderBy('u.name')
            ->get();

        // Format data untuk response
        $formattedData = $data->map(function ($item) {
            // Hitung durasi visit jika ada masuk dan pulang
            $durasiVisit = null;
            if ($item->visit_masuk && $item->visit_pulang) {
                $masuk = Carbon::parse($item->visit_masuk);
                $pulang = Carbon::parse($item->visit_pulang);
                $durasiVisit = $masuk->diff($pulang)->format('%H jam %I menit');
            }

            // Hitung durasi lembur jika ada
            $durasiLembur = null;
            if ($item->lembur_masuk && $item->lembur_pulang) {
                $lemburIn = Carbon::parse($item->lembur_masuk);
                $lemburOut = Carbon::parse($item->lembur_pulang);
                $durasiLembur = $lemburIn->diff($lemburOut)->format('%H jam %I menit');
            }

            return [
                'nik' => $item->nik,
                'nip' => $item->nip,
                'nama' => $item->name,
                'unitkerja' => $item->company_name,
                'visit_masuk' => $item->visit_masuk ? Carbon::parse($item->visit_masuk)->format('H:i') : '-',
                'visit_pulang' => $item->visit_pulang ? Carbon::parse($item->visit_pulang)->format('H:i') : '-',
                'durasi_visit' => $durasiVisit ?? '-',
                'lembur_masuk' => $item->lembur_masuk ? Carbon::parse($item->lembur_masuk)->format('H:i') : '-',
                'lembur_pulang' => $item->lembur_pulang ? Carbon::parse($item->lembur_pulang)->format('H:i') : '-',
                'durasi_lembur' => $durasiLembur ?? '-',
                'keterangan_masuk' => $item->keterangan_masuk ?? '-',
                'keterangan_pulang' => $item->keterangan_pulang ?? '-',
                'lokasi_masuk' => $item->lokasi_masuk ?? '-',
                'lokasi_pulang' => $item->lokasi_pulang ?? '-',
                'foto_masuk' => $item->foto_masuk,
                'foto_pulang' => $item->foto_pulang,
                'status' => $item->visit_masuk ? ($item->visit_pulang ? 'Complete' : 'Belum Pulang') : 'Belum Presensi'
            ];
        });

        return response()->json(['data' => $formattedData]);
    }

    // ==========================
    // DETAIL PRESENSI VISIT PER PEGAWAI
    // ==========================
    public function detailVisit(Request $request)
    {
        $nik = $request->nik;
        $bulan = $request->bulan ?? now()->format('m');
        $tahun = $request->tahun ?? now()->format('Y');
        
        $pegawai = User::with('unitkerja')->where('nik', $nik)->first();
        
        if (!$pegawai) {
            return response()->json([
                'success' => false,
                'message' => 'Pegawai tidak ditemukan'
            ]);
        }

        $awal = Carbon::createFromDate($tahun, $bulan, 1)->startOfDay();
        $akhir = $awal->copy()->endOfMonth();

        // Ambil data presensi visit
        $presensiVisit = DB::table('presensi_visit')
            ->where('nik', $nik)
            ->whereYear('tgl_presensi', $tahun)
            ->whereMonth('tgl_presensi', $bulan)
            ->orderBy('tgl_presensi')
            ->orderBy('jam_in')
            ->get();

        // Kelompokkan berdasarkan tanggal
        $presensiByDate = $presensiVisit->groupBy('tgl_presensi');

        $detailPresensi = [];
        $totalHariVisit = 0;
        $totalJamLembur = 0;

        foreach ($presensiByDate as $tgl => $presensiHari) {
            $visitMasuk = $presensiHari->where('inoutmode', 1)->first();
            $visitPulang = $presensiHari->where('inoutmode', 2)->first();
            $lemburMasuk = $presensiHari->where('inoutmode', 3)->first();
            $lemburPulang = $presensiHari->where('inoutmode', 4)->first();

            // Hitung durasi visit
            $durasiVisit = null;
            $durasiJam = 0;
            if ($visitMasuk && $visitPulang) {
                $jamMasuk = Carbon::parse($visitMasuk->jam_in);
                $jamPulang = Carbon::parse($visitPulang->jam_in);
                $durasiJam = $jamMasuk->diffInHours($jamPulang);
                $durasiVisit = $jamMasuk->diff($jamPulang)->format('%H:%I');
                $totalHariVisit++;
            }

            // Hitung durasi lembur
            $durasiLembur = null;
            $lemburJam = 0;
            if ($lemburMasuk && $lemburPulang) {
                $lemburIn = Carbon::parse($lemburMasuk->jam_in);
                $lemburOut = Carbon::parse($lemburPulang->jam_in);
                $lemburJam = $lemburIn->diffInHours($lemburOut);
                $durasiLembur = $lemburIn->diff($lemburOut)->format('%H:%I');
                $totalJamLembur += $lemburJam;
            }

            $detailPresensi[] = [
                'tanggal' => Carbon::parse($tgl)->format('d/m/Y'),
                'hari' => Carbon::parse($tgl)->translatedFormat('l'),
                'visit_masuk' => $visitMasuk ? Carbon::parse($visitMasuk->jam_in)->format('H:i') : '-',
                'visit_pulang' => $visitPulang ? Carbon::parse($visitPulang->jam_in)->format('H:i') : '-',
                'durasi_visit' => $durasiVisit ?? '-',
                'durasi_jam' => $durasiJam,
                'lembur_masuk' => $lemburMasuk ? Carbon::parse($lemburMasuk->jam_in)->format('H:i') : '-',
                'lembur_pulang' => $lemburPulang ? Carbon::parse($lemburPulang->jam_in)->format('H:i') : '-',
                'durasi_lembur' => $durasiLembur ?? '-',
                'durasi_lembur_jam' => $lemburJam,
                'keterangan' => $visitMasuk->keterangan ?? ($visitPulang->keterangan ?? '-'),
                'lokasi' => $visitMasuk->lokasi ?? ($visitPulang->lokasi ?? '-'),
                'foto_masuk' => $visitMasuk ? asset('storage/uploads/visit/' . $visitMasuk->foto_in) : null,
                'foto_pulang' => $visitPulang ? asset('storage/uploads/visit/' . $visitPulang->foto_in) : null,
                'foto_lembur_masuk' => $lemburMasuk ? asset('storage/uploads/visit/' . $lemburMasuk->foto_in) : null,
                'foto_lembur_pulang' => $lemburPulang ? asset('storage/uploads/visit/' . $lemburPulang->foto_in) : null
            ];
        }

        // Statistik
        $statistik = [
            'total_hari_visit' => $totalHariVisit,
            'total_jam_lembur' => sprintf('%02d:%02d', floor($totalJamLembur), fmod($totalJamLembur, 1) * 60),
            'rata_rata_jam_per_hari' => $totalHariVisit > 0 ? number_format(array_sum(array_column($detailPresensi, 'durasi_jam')) / $totalHariVisit, 2) : 0,
            'persentase_hadir' => $totalHariVisit > 0 ? round(($totalHariVisit / $awal->daysInMonth) * 100, 2) : 0
        ];

        return response()->json([
            'success' => true,
            'pegawai' => [
                'nik' => $pegawai->nik,
                'nama' => $pegawai->name,
                'unitkerja' => optional($pegawai->unitkerja)->company_name ?? '-',
                'jabatan' => $pegawai->jabatan ?? '-'
            ],
            'periode' => [
                'bulan' => Carbon::createFromDate($tahun, $bulan, 1)->translatedFormat('F'),
                'tahun' => $tahun,
                'range' => $awal->format('d/m/Y') . ' - ' . $akhir->format('d/m/Y')
            ],
            'statistik' => $statistik,
            'detail_presensi' => $detailPresensi,
            'total_data' => count($detailPresensi)
        ]);
    }

    // ==========================
    // EXPORT LAPORAN PRESENSI VISIT
    // ==========================
    public function exportVisitExcel(Request $request)
    {
        $bulan = $request->bulan ?? now()->format('m');
        $tahun = $request->tahun ?? now()->format('Y');
        $nik = $request->nik; // jika ingin export per pegawai

        // Ambil data berdasarkan parameter
        if ($nik) {
            $data = $this->getDetailVisitForExport($nik, $bulan, $tahun);
            $filename = "laporan-visit-{$nik}-{$bulan}-{$tahun}.xlsx";
        } else {
            $data = $this->getAllVisitForExport($bulan, $tahun);
            $filename = "laporan-visit-all-{$bulan}-{$tahun}.xlsx";
        }

        // Generate Excel
        return Excel::download(new VisitExport($data), $filename);
    }

    private function getDetailVisitForExport($nik, $bulan, $tahun)
    {
        $pegawai = User::where('nik', $nik)->first();
        
        $presensiVisit = DB::table('presensi_visit')
            ->where('nik', $nik)
            ->whereYear('tgl_presensi', $tahun)
            ->whereMonth('tgl_presensi', $bulan)
            ->orderBy('tgl_presensi')
            ->orderBy('jam_in')
            ->get();

        $grouped = $presensiVisit->groupBy('tgl_presensi');

        $result = [];
        foreach ($grouped as $tgl => $items) {
            $visitMasuk = $items->where('inoutmode', 1)->first();
            $visitPulang = $items->where('inoutmode', 2)->first();
            $lemburMasuk = $items->where('inoutmode', 3)->first();
            $lemburPulang = $items->where('inoutmode', 4)->first();

            $durasiVisit = null;
            if ($visitMasuk && $visitPulang) {
                $masuk = Carbon::parse($visitMasuk->jam_in);
                $pulang = Carbon::parse($visitPulang->jam_in);
                $durasiVisit = $masuk->diff($pulang)->format('%H:%I');
            }

            $result[] = [
                'NIK' => $pegawai->nik ?? $nik,
                'Nama' => $pegawai->name ?? '-',
                'Tanggal' => Carbon::parse($tgl)->format('d/m/Y'),
                'Visit Masuk' => $visitMasuk ? Carbon::parse($visitMasuk->jam_in)->format('H:i') : '-',
                'Visit Pulang' => $visitPulang ? Carbon::parse($visitPulang->jam_in)->format('H:i') : '-',
                'Durasi Visit' => $durasiVisit ?? '-',
                'Lembur Masuk' => $lemburMasuk ? Carbon::parse($lemburMasuk->jam_in)->format('H:i') : '-',
                'Lembur Pulang' => $lemburPulang ? Carbon::parse($lemburPulang->jam_in)->format('H:i') : '-',
                'Keterangan' => $visitMasuk->keterangan ?? ($visitPulang->keterangan ?? '-'),
                'Lokasi' => $visitMasuk->lokasi ?? ($visitPulang->lokasi ?? '-')
            ];
        }

        return $result;
    }

    private function getAllVisitForExport($bulan, $tahun)
    {
        $pegawaiList = User::with('unitkerja')
            ->where('status', 'aktif')
            ->get();

        $result = [];
        
        foreach ($pegawaiList as $pegawai) {
            $presensiVisit = DB::table('presensi_visit')
                ->where('nik', $pegawai->nik)
                ->whereYear('tgl_presensi', $tahun)
                ->whereMonth('tgl_presensi', $bulan)
                ->get();

            $grouped = $presensiVisit->groupBy('tgl_presensi');

            foreach ($grouped as $tgl => $items) {
                $visitMasuk = $items->where('inoutmode', 1)->first();
                $visitPulang = $items->where('inoutmode', 2)->first();

                $durasiVisit = null;
                if ($visitMasuk && $visitPulang) {
                    $masuk = Carbon::parse($visitMasuk->jam_in);
                    $pulang = Carbon::parse($visitPulang->jam_in);
                    $durasiVisit = $masuk->diff($pulang)->format('%H:%I');
                }

                $result[] = [
                    'NIK' => $pegawai->nik,
                    'Nama' => $pegawai->name,
                    'Unit Kerja' => optional($pegawai->unitkerja)->company_name ?? '-',
                    'Tanggal' => Carbon::parse($tgl)->format('d/m/Y'),
                    'Visit Masuk' => $visitMasuk ? Carbon::parse($visitMasuk->jam_in)->format('H:i') : '-',
                    'Visit Pulang' => $visitPulang ? Carbon::parse($visitPulang->jam_in)->format('H:i') : '-',
                    'Durasi Visit' => $durasiVisit ?? '-',
                    'Keterangan' => $visitMasuk->keterangan ?? ($visitPulang->keterangan ?? '-'),
                    'Lokasi' => $visitMasuk->lokasi ?? ($visitPulang->lokasi ?? '-')
                ];
            }
        }

        return $result;
    }

    // ==========================
    // VIEW FOTO PRESENSI VISIT
    // ==========================
    public function viewFotoVisit(Request $request)
    {
        $filename = $request->filename;
        
        if (!$filename) {
            return response()->json([
                'success' => false,
                'message' => 'Nama file tidak valid'
            ]);
        }

        $path = storage_path('app/public/uploads/visit/' . $filename);
        
        if (!file_exists($path)) {
            return response()->json([
                'success' => false,
                'message' => 'File foto tidak ditemukan'
            ]);
        }

        $image = base64_encode(file_get_contents($path));
        $type = pathinfo($path, PATHINFO_EXTENSION);
        
        return response()->json([
            'success' => true,
            'image' => 'data:image/' . $type . ';base64,' . $image,
            'filename' => $filename
        ]);
    }

}
