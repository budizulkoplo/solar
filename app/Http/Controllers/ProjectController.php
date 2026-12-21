<?php

namespace App\Http\Controllers;

use App\Services\ImageCompressionService;
use App\Models\Nota;
use App\Models\NotaTransaction;
use App\Models\NotaPayment;
use App\Models\Cashflow;
use App\Models\KodeTransaksi;
use App\Models\Rekening;
use App\Models\Vendor;
use App\Models\Project;
use App\Models\CustomerToko;
use App\Models\PekerjaanKonstruksi;
use App\Models\TransUpdateLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\Facades\DataTables;

class ProjectController extends Controller
{
    // Halaman transaksi masuk (in)
    public function in()
    {
        $projectId = session('active_project_id');
        $project = Project::find($projectId);
        $isConstructionProject = (int) ($project->idretail ?? 0) === 5;
        $kodeTransaksi = KodeTransaksi::orderBy('kodetransaksi')->get(['id', 'kodetransaksi', 'transaksi']);
        $constructionJobs = $isConstructionProject
            ? $this->getConstructionJobsForReceipt($projectId)
            : collect();
        $customerToko = CustomerToko::orderBy('nama_lengkap')->get(['id', 'nama_lengkap', 'no_hp']);

        return view('transaksi.project.in', compact('isConstructionProject', 'kodeTransaksi', 'constructionJobs', 'customerToko'));
    }

    // Halaman transaksi keluar (out)
    public function out()
    {
        $projectId = session('active_project_id');
        $project = Project::find($projectId);
        $isConstructionProject = (int) ($project->idretail ?? 0) === 5;
        $customerToko = CustomerToko::orderBy('nama_lengkap')->get(['id', 'nama_lengkap', 'no_hp']);

        return view('transaksi.project.out', compact('isConstructionProject', 'customerToko'));
    }

    // Datatable untuk transaksi
    public function getdata($type)
    {
        $query = Nota::with([
                'project:id,namaproject',
                'vendor:id,namavendor',
                'customerToko:id,nama_lengkap,no_hp'
            ])
            ->where('cashflow', $type)
            ->where('idproject', session('active_project_id'));

        return DataTables::eloquent($query)
            ->addIndexColumn()
            ->addColumn('action', function($row) {
                $user = auth()->user();
                $canDelete = $user->hasRole('direktur') || $user->hasRole('keuangan');
                
                $deleteBtn = $canDelete ? 
                    '<button class="btn btn-sm btn-danger delete-btn" data-id="'.$row->id.'"><i class="bi bi-trash"></i></button>' :
                    '<button class="btn btn-sm btn-danger" disabled><i class="bi bi-trash"></i></button>';
                $printBtn = $row->cashflow === 'in'
                    ? '<a class="btn btn-sm btn-secondary" href="'.route('transaksi.project.print', ['id' => $row->id]).'" target="_blank" rel="noopener" title="Cetak nota"><i class="bi bi-printer"></i></a>'
                    : '';

                return '<div class="btn-group">
                    <button class="btn btn-sm btn-info view-btn" data-id="'.$row->id.'"><i class="bi bi-eye"></i></button>
                    <button class="btn btn-sm btn-warning edit-btn" data-id="'.$row->id.'"><i class="bi bi-pencil"></i></button>
                    '.$printBtn.'
                    '.$deleteBtn.'
                </div>';
            })
            ->editColumn('tanggal', function($row) {
                return date('d/m/Y', strtotime($row->tanggal));
            })
            ->editColumn('total', function($row) {
                return 'Rp ' . number_format($row->total, 2, ',', '.');
            })
            ->editColumn('status', function($row) {
                $badge = [
                    'open' => 'bg-warning',
                    'paid' => 'bg-success', 
                    'partial' => 'bg-info',
                    'cancel' => 'bg-danger'
                ];
                return '<span class="badge '.$badge[$row->status].'">'.ucfirst($row->status).'</span>';
            })
            ->filter(function($query) use ($type) {
                $search = request('search.value');
                
                if (!empty($search)) {
                    $query->where(function($q) use ($search) {
                        $q->where('nota_no', 'like', "%{$search}%")
                        ->orWhere('namatransaksi', 'like', "%{$search}%")
                        ->orWhere('total', 'like', "%{$search}%")
                        ->orWhere('namauser', 'like', "%{$search}%")
                        ->orWhere('keterangan_customer', 'like', "%{$search}%")
                        ->orWhereHas('customerToko', function($q) use ($search) {
                            $q->where('nama_lengkap', 'like', "%{$search}%")
                              ->orWhere('no_hp', 'like', "%{$search}%")
                              ->orWhere('kode_customer', 'like', "%{$search}%");
                        })
                        ->orWhereHas('vendor', function($q) use ($search) {
                            $q->where('namavendor', 'like', "%{$search}%");
                        })
                        ->orWhereHas('project', function($q) use ($search) {
                            $q->where('namaproject', 'like', "%{$search}%");
                        });
                    });
                } else {
                    $query->orderBy('tanggal', 'desc')
                        ->orderBy('id', 'desc')
                        ->limit(1000);
                }
            })
            ->order(function($query) {
                $query->orderBy('tanggal', 'desc')->orderBy('id', 'desc');
            })
            ->rawColumns(['action', 'status'])
            ->toJson();
    }

    // Simpan transaksi
    public function store(Request $request, $type)
    {
        DB::beginTransaction();
        try {
            $request->validate([
                'nota_no' => 'required|string|max:50',
                'namatransaksi' => 'required|string|max:255',
                'tanggal' => 'required|date',
                'idrek' => 'required|exists:rekening,idrek',
                'paymen_method' => 'required|in:cash,tempo',
                'transactions' => 'required|array|min:1',
                'transactions.*.idkodetransaksi' => 'required|exists:kodetransaksi,id',
                'transactions.*.description' => 'required|string|max:255',
                'transactions.*.nominal' => 'required|numeric|min:0',
                'transactions.*.jml' => 'required|numeric|min:0',
                // 'bukti_nota' => 'required|file|mimes:jpg,jpeg,png,pdf|max:8048',
                'ppn' => 'nullable|numeric|min:0',
                'diskon' => 'nullable|numeric|min:0',
                'ppn_kode' => 'nullable|string',
                'diskon_kode' => 'nullable|string',
                'subtotal' => 'required|numeric|min:0', // Tambah validasi subtotal dari form
                'customer_toko_id' => 'nullable|exists:customer_toko,id',
                'keterangan_customer' => 'nullable|string|max:255',
            ]);

            // Ambil user yang login
            $user = auth()->user();
            $nip = $user->nip ?? $user->id;
            $namauser = $user->name;

            // Ambil project berdasarkan session
            $projectId = session('active_project_id');
            $project = Project::find($projectId);

            if (!$project) {
                throw new \Exception("Project dengan ID {$projectId} tidak ditemukan");
            }

            $idcompany = $project->idcompany ?? session('active_project_company_id');
            $idretail = $project->idretail;
            $isConstructionProject = (int) $idretail === 5;

            // Handle upload bukti nota
            $buktiNotaPath = null;
            if ($request->hasFile('bukti_nota')) {
                $file = $request->file('bukti_nota');
                $filename = 'nota_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $buktiNotaPath = app(ImageCompressionService::class)->storeUploadedFile($file, 'bukti_nota', 'public', $filename);
            }

            // Gunakan subtotal dari form
            $transactions = $request->transactions;
            $subtotal = $request->subtotal ?? 0;
            $ppn = $request->ppn ?? 0;
            $diskon = $request->diskon ?? 0;

            $selectedPekerjaan = null;
            if ($isConstructionProject && $type === 'in' && $request->transaction_source === 'pekerjaan') {
                $request->validate([
                    'pekerjaan_konstruksi_id' => 'required|exists:pekerjaan_kontruksi,id',
                ]);

                $selectedPekerjaan = PekerjaanKonstruksi::where('idproject', $project->id)
                    ->findOrFail($request->pekerjaan_konstruksi_id);
                $transactions = $this->normalizeConstructionReceiptTransactions($request, $selectedPekerjaan);
                $subtotal = collect($transactions)->sum(function ($transaction) {
                    return (float) $transaction['nominal'] * (float) $transaction['jml'];
                });
            }

            $total = $subtotal + $ppn - $diskon;

            // Data untuk nota header
            $notaData = [
                'nota_no' => $request->nota_no,
                'namatransaksi' => $request->namatransaksi,
                'idproject' => $project->id,
                'idcompany' => $idcompany,
                'idretail' => $idretail,
                'vendor_id' => $request->vendor_id,
                'idrek' => $request->idrek,
                'tanggal' => $request->tanggal,
                'cashflow' => $type,
                'paymen_method' => $request->paymen_method,
                'tgl_tempo' => $request->paymen_method == 'tempo' ? $request->tgl_tempo : null,
                'subtotal' => $subtotal,
                'ppn' => $ppn,
                'diskon' => $diskon,
                'total' => $total,
                'status' => $request->paymen_method == 'cash' ? 'paid' : 'open',
                'bukti_nota' => $buktiNotaPath,
                'nip' => $nip,
                'namauser' => $namauser,
                'type' => $selectedPekerjaan ? 'konstruksi' : null,
                'pekerjaan_konstruksi_id' => $selectedPekerjaan?->id,
                'customer_toko_id' => $request->customer_toko_id,
                'keterangan_customer' => $request->keterangan_customer,
            ];

            // Buat nota header
            $nota = Nota::create($notaData);

            // Simpan detail transaksi regular
            foreach ($transactions as $transaction) {
                $itemTotal = $transaction['nominal'] * $transaction['jml'];
                
                NotaTransaction::create([
                    'idnota' => $nota->id,
                    'idkodetransaksi' => $transaction['idkodetransaksi'],
                    'description' => $transaction['description'],
                    'nominal' => $transaction['nominal'],
                    'jml' => $transaction['jml'],
                    'total' => $itemTotal,
                ]);
            }

            // Simpan PPN sebagai transaksi terpisah jika ada
            if ($ppn > 0) {
                $kodePpn = KodeTransaksi::where('kodetransaksi', $request->ppn_kode ?? '3001')->first();
                if ($kodePpn) {
                    NotaTransaction::create([
                        'idnota' => $nota->id,
                        'idkodetransaksi' => $kodePpn->id,
                        'description' => 'PPN',
                        'nominal' => $ppn,
                        'jml' => 1,
                        'total' => $ppn,
                    ]);
                }
            }

            // Simpan Diskon sebagai transaksi terpisah jika ada
            if ($diskon > 0) {
                $kodeDiskon = KodeTransaksi::where('kodetransaksi', $request->diskon_kode ?? '5001')->first();
                if ($kodeDiskon) {
                    NotaTransaction::create([
                        'idnota' => $nota->id,
                        'idkodetransaksi' => $kodeDiskon->id,
                        'description' => 'Diskon',
                        'nominal' => $diskon,
                        'jml' => 1,
                        'total' => $diskon,
                    ]);
                }
            }

            // Buat log untuk transaksi baru
            $customerName = $request->customer_toko_id
                ? CustomerToko::find($request->customer_toko_id)?->nama_lengkap
                : null;

            $this->createUpdateLog($nota->id, $nota->nota_no, 
                "Transaksi dibuat - No: {$nota->nota_no}, Total: Rp " . number_format($total, 0, ',', '.') .
                ($customerName ? ", Customer: {$customerName}" : ''));

            // Jika cash, langsung buat pembayaran
            if ($request->paymen_method == 'cash') {
                $this->processCashPayment($nota, $request->idrek, $total, $request->tanggal);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Transaksi berhasil disimpan',
                'nota_id' => $nota->id
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Transaction Error:', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create update log
     */
    private function createUpdateLog($notaId, $notaNo, $logMessage)
    {
        return TransUpdateLog::create([
            'idnota' => $notaId,
            'nota_no' => $notaNo,
            'update_log' => $logMessage
        ]);
    }

    /**
     * Get changes between old and new data for logging
     */
    private function getChangesForLog($oldData, $newData, $notaId)
    {
        $changes = [];
        
        $fields = [
            'nota_no' => 'Nomor Nota',
            'namatransaksi' => 'Nama Transaksi',
            'tanggal' => 'Tanggal',
            'vendor_id' => 'Vendor',
            'idrek' => 'Rekening',
            'paymen_method' => 'Payment Method',
            'tgl_tempo' => 'Tanggal Tempo',
            'subtotal' => 'Subtotal',
            'ppn' => 'PPN',
            'diskon' => 'Diskon',
            'total' => 'Total',
            'customer_toko_id' => 'Customer',
            'keterangan_customer' => 'Keterangan Customer',
            'status' => 'Status'
        ];
        
        foreach ($fields as $field => $label) {
            if (array_key_exists($field, $oldData) && array_key_exists($field, $newData)) {
                if ($oldData[$field] != $newData[$field]) {
                    $oldValue = $oldData[$field];
                    $newValue = $newData[$field];
                    
                    // Format khusus untuk beberapa field
                    if ($field == 'vendor_id') {
                        $oldVendor = Vendor::find($oldValue);
                        $newVendor = Vendor::find($newValue);
                        $oldValue = $oldVendor ? $oldVendor->namavendor : 'Tidak ada';
                        $newValue = $newVendor ? $newVendor->namavendor : 'Tidak ada';
                    } elseif ($field == 'customer_toko_id') {
                        $oldCustomer = CustomerToko::find($oldValue);
                        $newCustomer = CustomerToko::find($newValue);
                        $oldValue = $oldCustomer ? $oldCustomer->nama_lengkap : 'Tidak ada';
                        $newValue = $newCustomer ? $newCustomer->nama_lengkap : 'Tidak ada';
                    } elseif ($field == 'idrek') {
                        $oldRek = Rekening::find($oldValue);
                        $newRek = Rekening::find($newValue);
                        $oldValue = $oldRek ? $oldRek->norek . ' - ' . $oldRek->namarek : 'Tidak ada';
                        $newValue = $newRek ? $newRek->norek . ' - ' . $newRek->namarek : 'Tidak ada';
                    } elseif (in_array($field, ['subtotal', 'ppn', 'diskon', 'total'])) {
                        $oldValue = 'Rp ' . number_format($oldValue, 0, ',', '.');
                        $newValue = 'Rp ' . number_format($newValue, 0, ',', '.');
                    } elseif ($field == 'tanggal' || $field == 'tgl_tempo') {
                        $oldValue = date('d/m/Y', strtotime($oldValue));
                        $newValue = date('d/m/Y', strtotime($newValue));
                    }
                    
                    $changes[] = "{$label} diubah: {$oldValue} → {$newValue}";
                }
            }
        }
        
        if (isset($newData['transactions'])) {
            $changes[] = "Detail transaksi diubah: " . count($newData['transactions']) . " item";
        }
        
        return $changes;
    }

    /**
     * Process cash payment
     */
    private function processCashPayment($nota, $idrek, $jumlah, $tanggal)
    {
        try {
            // Update saldo rekening
            $rekening = Rekening::find($idrek);
            if (!$rekening) {
                throw new \Exception("Rekening dengan ID {$idrek} tidak ditemukan");
            }

            $saldoAwal = $rekening->saldo;
            
            if ($nota->cashflow == 'out') {
                $rekening->saldo -= $jumlah;
            } else {
                $rekening->saldo += $jumlah;
            }
            
            $rekening->save();

            // Buat nota payment
            NotaPayment::create([
                'idnota' => $nota->id,
                'idrek' => $idrek,
                'tanggal' => $tanggal,
                'jumlah' => $jumlah
            ]);

            // Catat di cashflows
            Cashflow::create([
                'idrek' => $idrek,
                'idnota' => $nota->id,
                'tanggal' => $tanggal,
                'cashflow' => $nota->cashflow,
                'nominal' => $jumlah,
                'saldo_awal' => $saldoAwal,
                'saldo_akhir' => $rekening->saldo,
                'keterangan' => "Pembayaran nota {$nota->nota_no} - {$nota->cashflow}"
            ]);

            return true;

        } catch (\Exception $e) {
            \Log::error('Cash payment processing error:', [
                'message' => $e->getMessage(),
                'nota_id' => $nota->id
            ]);
            throw $e;
        }
    }

    /**
     * Rollback cash payment
     */
    private function rollbackCashPayment($nota)
    {
        try {
            \Log::info('=== START Rollback Cash Payment ===', [
                'nota_id' => $nota->id,
                'nota_no' => $nota->nota_no,
                'cashflow' => $nota->cashflow,
                'total' => $nota->total,
                'payment_method' => $nota->paymen_method,
                'status' => $nota->status,
                'idrek' => $nota->idrek
            ]);

            // Cari payment dan cashflow terkait
            $notaPayment = NotaPayment::where('idnota', $nota->id)->first();
            $cashflow = Cashflow::where('idnota', $nota->id)->first();
            
            // Rollback saldo rekening
            $rekening = Rekening::find($nota->idrek);
            
            if (!$rekening) {
                throw new \Exception("Rekening dengan ID {$nota->idrek} tidak ditemukan untuk rollback");
            }

            $saldoSebelum = $rekening->saldo;
            
            // LOGIKA ROLLBACK SALDO: Kembalikan saldo ke kondisi sebelum transaksi
            if ($nota->cashflow == 'out') {
                // Jika transaksi out, tambahkan kembali ke saldo
                $rekening->saldo += $nota->total;
            } else {
                // Jika transaksi in, kurangi dari saldo
                $rekening->saldo -= $nota->total;
            }
            
            $rekening->save();

            \Log::info('ROLLBACK SALDO REKENING', [
                'rekening_id' => $rekening->idrek,
                'rekening_info' => $rekening->norek . ' - ' . $rekening->namarek,
                'cashflow_type' => $nota->cashflow,
                'total_nota' => $nota->total,
                'saldo_sebelum_rollback' => $saldoSebelum,
                'saldo_setelah_rollback' => $rekening->saldo
            ]);

            // Hapus payment dan cashflow jika ada
            if ($notaPayment) {
                NotaPayment::where('idnota', $nota->id)->delete();
            }

            if ($cashflow) {
                Cashflow::where('idnota', $nota->id)->delete();
            }

            \Log::info('=== FINISH Rollback Cash Payment - SUCCESS ===', [
                'nota_id' => $nota->id,
                'saldo_berhasil_dikembalikan' => true
            ]);

            return true;

        } catch (\Exception $e) {
            \Log::error('=== Rollback cash payment ERROR ===', [
                'message' => $e->getMessage(),
                'nota_id' => $nota->id,
                'nota_no' => $nota->nota_no,
                'cashflow' => $nota->cashflow,
                'total' => $nota->total,
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    /**
     * Rollback perubahan rekening
     */
    private function rollbackRekeningChange($oldRekening, $newRekening, $amount, $notaId = null)
    {
        try {
            \Log::info('=== START Rollback Rekening Change ===', [
                'old_rekening' => $oldRekening,
                'new_rekening' => $newRekening,
                'amount' => $amount,
                'nota_id' => $notaId
            ]);

            // Rollback saldo rekening lama (tambah saldo karena sebelumnya dipotong)
            $rekeningLama = Rekening::find($oldRekening);
            if ($rekeningLama) {
                $saldoAwalLama = $rekeningLama->saldo;
                $rekeningLama->saldo += $amount;
                $rekeningLama->save();
                
                \Log::info('Rollback rekening lama:', [
                    'rekening_id' => $rekeningLama->idrek,
                    'rekening_info' => $rekeningLama->norek . ' - ' . $rekeningLama->namarek,
                    'saldo_awal' => $saldoAwalLama,
                    'saldo_akhir' => $rekeningLama->saldo,
                    'perubahan' => "+{$amount}"
                ]);
            }

            // Potong saldo rekening baru
            $rekeningBaru = Rekening::find($newRekening);
            if ($rekeningBaru) {
                $saldoAwalBaru = $rekeningBaru->saldo;
                $rekeningBaru->saldo -= $amount;
                $rekeningBaru->save();
                
                \Log::info('Potong rekening baru:', [
                    'rekening_id' => $rekeningBaru->idrek,
                    'rekening_info' => $rekeningBaru->norek . ' - ' . $rekeningBaru->namarek,
                    'saldo_awal' => $saldoAwalBaru,
                    'saldo_akhir' => $rekeningBaru->saldo,
                    'perubahan' => "-{$amount}"
                ]);
            }

            // Update payment dan cashflow jika ada
            if ($notaId) {
                $notaPayment = NotaPayment::where('idnota', $notaId)->first();
                if ($notaPayment) {
                    $notaPayment->update(['idrek' => $newRekening]);
                }

                $cashflow = Cashflow::where('idnota', $notaId)->first();
                if ($cashflow) {
                    $cashflow->update(['idrek' => $newRekening]);
                }
            }

            \Log::info('=== FINISH Rollback Rekening Change - SUCCESS ===');

            return true;

        } catch (\Exception $e) {
            \Log::error('=== Rollback rekening change ERROR ===', [
                'message' => $e->getMessage(),
                'old_rekening' => $oldRekening,
                'new_rekening' => $newRekening,
                'amount' => $amount,
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        }
    }

    private function getConstructionJobsForReceipt($projectId, $excludeNotaId = null, $includePekerjaanId = null)
    {
        $jobs = PekerjaanKonstruksi::with('kodeTransaksi')
            ->where('idproject', $projectId)
            ->whereNull('deleted_at')
            ->where('status', '!=', 'canceled')
            ->orderBy('nama_pekerjaan')
            ->get([
                'id',
                'idproject',
                'nama_pekerjaan',
                'idkodetransaksi',
                'lokasi',
                'volume',
                'satuan',
                'anggaran',
                'harga_satuan',
                'status'
            ]);

        $receivedMap = NotaTransaction::query()
            ->join('notas', 'nota_transactions.idnota', '=', 'notas.id')
            ->where('notas.idproject', $projectId)
            ->where('notas.cashflow', 'in')
            ->where('notas.type', 'konstruksi')
            ->where('notas.status', '!=', 'cancel')
            ->whereNotNull('notas.pekerjaan_konstruksi_id')
            ->when($excludeNotaId, function ($query) use ($excludeNotaId) {
                $query->where('notas.id', '!=', $excludeNotaId);
            })
            ->groupBy('notas.pekerjaan_konstruksi_id')
            ->select('notas.pekerjaan_konstruksi_id', DB::raw('SUM(nota_transactions.jml) as total_jml'))
            ->pluck('total_jml', 'notas.pekerjaan_konstruksi_id');

        return $jobs->map(function ($job) use ($receivedMap) {
            $targetVolume = (float) ($job->volume ?? 0);
            if ($targetVolume <= 0) {
                $targetVolume = 1;
            }

            $receivedVolume = (float) ($receivedMap[$job->id] ?? 0);
            $remainingVolume = max($targetVolume - $receivedVolume, 0);

            $job->target_volume = $targetVolume;
            $job->received_volume = $receivedVolume;
            $job->remaining_volume = $remainingVolume;
            $job->is_completed_receipt = $remainingVolume <= 0.000001;

            return $job;
        })->filter(function ($job) use ($includePekerjaanId) {
            if ((int) $job->id === (int) $includePekerjaanId) {
                return true;
            }

            return !$job->is_completed_receipt;
        })->values();
    }

    private function normalizeConstructionReceiptTransactions(Request $request, PekerjaanKonstruksi $pekerjaan, $excludeNotaId = null)
    {
        $transactions = $request->input('transactions', []);
        $firstTransaction = $transactions[0] ?? null;

        if (!$firstTransaction) {
            throw new \Exception('Detail penerimaan pekerjaan konstruksi wajib diisi.');
        }

        $qty = (float) ($firstTransaction['jml'] ?? 0);
        if ($qty <= 0) {
            throw new \Exception('Qty penerimaan pekerjaan konstruksi harus lebih dari 0.');
        }

        $remainingVolume = $this->getConstructionJobsForReceipt($pekerjaan->idproject, $excludeNotaId, $pekerjaan->id)
            ->firstWhere('id', $pekerjaan->id)?->remaining_volume ?? 0;

        if ($qty - $remainingVolume > 0.000001) {
            throw new \Exception('Qty penerimaan melebihi sisa volume pekerjaan. Sisa saat ini: ' . rtrim(rtrim(number_format($remainingVolume, 2, '.', ''), '0'), '.'));
        }

        $targetVolume = (float) ($pekerjaan->volume ?? 0);
        if ($targetVolume <= 0) {
            $targetVolume = 1;
        }

        $nominal = (float) ($pekerjaan->harga_satuan ?? 0);
        if ($nominal <= 0) {
            $nominal = (float) ($firstTransaction['nominal'] ?? 0);
        }
        if ($nominal <= 0 && (float) ($pekerjaan->anggaran ?? 0) > 0) {
            $nominal = (float) $pekerjaan->anggaran / $targetVolume;
        }

        $description = trim((string) ($firstTransaction['description'] ?? ''));
        if ($description === '') {
            $description = collect([$pekerjaan->nama_pekerjaan, $pekerjaan->lokasi])
                ->filter()
                ->implode(' - ');
        }

        return [[
            'idkodetransaksi' => $pekerjaan->idkodetransaksi,
            'description' => $description,
            'nominal' => $nominal,
            'jml' => $qty,
        ]];
    }

    // Ambil saldo rekening
    public function saldoRekening($id)
    {
        try {
            $rekening = Rekening::find($id);
            if (!$rekening) {
                return response()->json(['saldo' => 0]);
            }

            return response()->json(['saldo' => $rekening->saldo]);
        } catch (\Exception $e) {
            \Log::error('Error getting saldo rekening:', [
                'rekening_id' => $id,
                'error' => $e->getMessage()
            ]);
            return response()->json(['saldo' => 0]);
        }
    }

    // Show detail nota
    public function printReceipt($id)
    {
        $nota = Nota::with([
            'project.companyUnit',
            'rekening',
            'customerToko',
            'transactions.kodeTransaksi',
        ])
            ->where('idproject', session('active_project_id'))
            ->where('cashflow', 'in')
            ->findOrFail($id);

        $details = $nota->transactions
            ->reject(function ($transaction) {
                return in_array(
                    (string) ($transaction->kodeTransaksi->kodetransaksi ?? ''),
                    ['3001', '5001'],
                    true
                );
            })
            ->values();

        $company = $nota->project?->companyUnit;
        $logoPath = null;
        foreach ([$company?->logo, $nota->project?->logo] as $logo) {
            if ($logo && Storage::disk('public')->exists($logo)) {
                $logoPath = Storage::disk('public')->path($logo);
                break;
            }
        }

        $pdf = \PDF::loadView('transaksi.project.nota_penerimaan_pdf', [
            'nota' => $nota,
            'details' => $details,
            'company' => $company,
            'logoPath' => $logoPath,
        ])->setPaper('a4', 'portrait');

        $safeNotaNo = preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $nota->nota_no);
        return $pdf->stream('nota-penerimaan-' . ($safeNotaNo ?: $nota->id) . '.pdf');
    }

    public function show($id)
    {
        try {
            $nota = Nota::with([
                'project',
                'vendor', 
                'customerToko',
                'rekening',
                'pekerjaanKonstruksi.kodeTransaksi',
                'transactions' => function($q) {
                    $q->with('kodeTransaksi')
                      ->orderBy('id');
                },
                'payments.rekening',
                'cashflows',
                'updateLogs' => function($q) {
                    $q->orderBy('created_at', 'desc');
                }
            ])->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $nota
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Nota tidak ditemukan'
            ], 404);
        }
    }

    /**
     * Get update logs for a nota
     */
    public function getUpdateLogs($id)
    {
        try {
            $logs = TransUpdateLog::where('idnota', $id)
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $logs
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil log'
            ], 500);
        }
    }

    /**
     * Get data untuk form edit
     */
    public function edit($id)
    {
        try {
            $nota = Nota::with([
                'vendor',
                'customerToko',
                'pekerjaanKonstruksi.kodeTransaksi',
                'transactions' => function($q) {
                    $q->with('kodeTransaksi')
                      ->orderBy('id');
                }
            ])->findOrFail($id);

            // Filter hanya transaksi regular (bukan PPN/diskon)
            $regularTransactions = $nota->transactions->filter(function($transaction) {
                if ($transaction->kodeTransaksi) {
                    return !in_array($transaction->kodeTransaksi->kodetransaksi, ['3001', '5001']);
                }
                return true;
            })->values();

            $project = Project::find(session('active_project_id'));
            $availableJobs = collect();
            if ((int) ($project->idretail ?? 0) === 5) {
                $availableJobs = $this->getConstructionJobsForReceipt(
                    session('active_project_id'),
                    $nota->id,
                    $nota->pekerjaan_konstruksi_id
                );
            }

            $data = [
                'nota' => $nota,
                'transactions' => $regularTransactions,
                'available_jobs' => $availableJobs,
            ];

            return response()->json([
                'success' => true,
                'data' => $data
            ]);

        } catch (\Exception $e) {
            \Log::error('Error in edit method:', [
                'error' => $e->getMessage(),
                'nota_id' => $id
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Nota tidak ditemukan: ' . $e->getMessage()
            ], 404);
        }
    }

    /**
     * Update transaksi dengan logging dan rollback yang benar
     */
    public function update(Request $request, $id, $type)
    {
        DB::beginTransaction();
        try {
            $request->validate([
                'nota_no' => 'required|string|max:50',
                'namatransaksi' => 'required|string|max:255',
                'tanggal' => 'required|date',
                'idrek' => 'required|exists:rekening,idrek',
                'paymen_method' => 'required|in:cash,tempo',
                'transactions' => 'required|array|min:1',
                'transactions.*.idkodetransaksi' => 'required|exists:kodetransaksi,id',
                'transactions.*.description' => 'required|string|max:255',
                'transactions.*.nominal' => 'required|numeric|min:0',
                'transactions.*.jml' => 'required|numeric|min:0',
                'bukti_nota' => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:8048',
                'ppn' => 'nullable|numeric|min:0',
                'diskon' => 'nullable|numeric|min:0',
                'ppn_kode' => 'nullable|string',
                'diskon_kode' => 'nullable|string',
                'old_rekening' => 'nullable|exists:rekening,idrek',
                'old_grand_total' => 'nullable|numeric|min:0',
                'subtotal' => 'required|numeric|min:0',
                'customer_toko_id' => 'nullable|exists:customer_toko,id',
                'keterangan_customer' => 'nullable|string|max:255',
            ]);

            // Cari nota yang akan diupdate
            $nota = Nota::with(['payments', 'cashflows'])->findOrFail($id);
            $project = Project::find(session('active_project_id'));
            $isConstructionProject = (int) ($project->idretail ?? 0) === 5;
            
            // Simpan data lama untuk logging dan rollback
            $oldData = $nota->toArray();
            $oldPaymentMethod = $nota->paymen_method;
            $oldTotal = $nota->total;
            $oldRekening = $request->old_rekening ?? $nota->idrek;
            $oldGrandTotal = $request->old_grand_total ?? $nota->total;

            \Log::info('=== UPDATE TRANSACTION START ===', [
                'nota_id' => $id,
                'old_total' => $oldTotal,
                'old_rekening' => $oldRekening,
                'old_payment_method' => $oldPaymentMethod,
                'old_status' => $nota->status,
                'new_rekening_request' => $request->idrek
            ]);

            // Handle upload bukti nota baru
            $buktiNotaPath = $nota->bukti_nota;
            if ($request->hasFile('bukti_nota')) {
                if ($buktiNotaPath && Storage::disk('public')->exists($buktiNotaPath)) {
                    Storage::disk('public')->delete($buktiNotaPath);
                }
                
                $file = $request->file('bukti_nota');
                $filename = 'nota_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
                $buktiNotaPath = app(ImageCompressionService::class)->storeUploadedFile($file, 'bukti_nota', 'public', $filename);
            }

            // Gunakan subtotal dari form
            $transactions = $request->transactions;
            $subtotal = $request->subtotal ?? 0;
            $ppn = $request->ppn ?? 0;
            $diskon = $request->diskon ?? 0;

            $selectedPekerjaan = null;
            if ($isConstructionProject && $type === 'in' && $request->transaction_source === 'pekerjaan') {
                $request->validate([
                    'pekerjaan_konstruksi_id' => 'required|exists:pekerjaan_kontruksi,id',
                ]);

                $selectedPekerjaan = PekerjaanKonstruksi::where('idproject', session('active_project_id'))
                    ->findOrFail($request->pekerjaan_konstruksi_id);
                $transactions = $this->normalizeConstructionReceiptTransactions($request, $selectedPekerjaan, $nota->id);
                $subtotal = collect($transactions)->sum(function ($transaction) {
                    return (float) $transaction['nominal'] * (float) $transaction['jml'];
                });
            }

            $newTotal = $subtotal + $ppn - $diskon;

            \Log::info('New calculation:', [
                'subtotal' => $subtotal,
                'ppn' => $ppn,
                'diskon' => $diskon,
                'new_total' => $newTotal
            ]);

            // 1. ROLLBACK LOGIC - hanya jika transaksi lama adalah CASH dan PAID
            $paymentRollbackNeeded = false;
            $rekeningChanged = ($oldRekening != $request->idrek);
            $totalChanged = ($oldTotal != $newTotal);
            
            if ($oldPaymentMethod == 'cash' && $nota->status == 'paid') {
                \Log::info('Rollback old cash payment', [
                    'old_total' => $oldTotal,
                    'old_rekening' => $oldRekening,
                    'rekening_changed' => $rekeningChanged,
                    'total_changed' => $totalChanged
                ]);
                
                // Rollback pembayaran lama - ini akan mengembalikan saldo ke rekening lama
                $this->rollbackCashPayment($nota);
                $paymentRollbackNeeded = true;
            }

            // Update data nota
            $updateData = [
                'nota_no' => $request->nota_no,
                'namatransaksi' => $request->namatransaksi,
                'tanggal' => $request->tanggal,
                'vendor_id' => $request->vendor_id,
                'idrek' => $request->idrek,
                'paymen_method' => $request->paymen_method,
                'tgl_tempo' => $request->paymen_method == 'tempo' ? $request->tgl_tempo : null,
                'subtotal' => $subtotal,
                'ppn' => $ppn,
                'diskon' => $diskon,
                'total' => $newTotal,
                'status' => $request->paymen_method == 'cash' ? 'paid' : 'open',
                'bukti_nota' => $buktiNotaPath,
                'type' => $selectedPekerjaan ? 'konstruksi' : null,
                'pekerjaan_konstruksi_id' => $selectedPekerjaan?->id,
                'customer_toko_id' => $request->customer_toko_id,
                'keterangan_customer' => $request->keterangan_customer,
            ];

            $nota->update($updateData);

            // Hapus semua transaksi lama
            NotaTransaction::where('idnota', $nota->id)->delete();

            // Simpan detail transaksi regular
            foreach ($transactions as $transaction) {
                NotaTransaction::create([
                    'idnota' => $nota->id,
                    'idkodetransaksi' => $transaction['idkodetransaksi'],
                    'description' => $transaction['description'],
                    'nominal' => $transaction['nominal'],
                    'jml' => $transaction['jml'],
                    'total' => $transaction['nominal'] * $transaction['jml'],
                ]);
            }

            // Simpan PPN jika ada
            if ($ppn > 0) {
                $kodePpn = KodeTransaksi::where('kodetransaksi', $request->ppn_kode ?? '3001')->first();
                if ($kodePpn) {
                    NotaTransaction::create([
                        'idnota' => $nota->id,
                        'idkodetransaksi' => $kodePpn->id,
                        'description' => 'PPN',
                        'nominal' => $ppn,
                        'jml' => 1,
                        'total' => $ppn,
                    ]);
                }
            }

            // Simpan Diskon jika ada
            if ($diskon > 0) {
                $kodeDiskon = KodeTransaksi::where('kodetransaksi', $request->diskon_kode ?? '5001')->first();
                if ($kodeDiskon) {
                    NotaTransaction::create([
                        'idnota' => $nota->id,
                        'idkodetransaksi' => $kodeDiskon->id,
                        'description' => 'Diskon',
                        'nominal' => $diskon,
                        'jml' => 1,
                        'total' => $diskon,
                    ]);
                }
            }

            // Log perubahan
            $newData = array_merge($updateData, [
                'transactions' => $transactions
            ]);
            
            $changes = $this->getChangesForLog($oldData, $newData, $nota->id);
            
            if (!empty($changes)) {
                $logMessage = "Transaksi diupdate: " . implode(", ", $changes);
                $this->createUpdateLog($nota->id, $nota->nota_no, $logMessage);
            }

            // 2. PROSES PEMBAYARAN BARU jika transaksi baru adalah CASH
            if ($request->paymen_method == 'cash') {
                \Log::info('Process new cash payment', [
                    'new_total' => $newTotal,
                    'new_rekening' => $request->idrek,
                    'previous_rollback' => $paymentRollbackNeeded
                ]);
                
                // Proses pembayaran baru - ini akan memotong rekening baru
                $this->processCashPayment($nota, $request->idrek, $newTotal, $request->tanggal);
            }

            DB::commit();

            \Log::info('=== UPDATE TRANSACTION SUCCESS ===', [
                'nota_id' => $id,
                'old_total' => $oldTotal,
                'new_total' => $newTotal,
                'rekening_changed' => $rekeningChanged,
                'old_rekening' => $oldRekening,
                'new_rekening' => $request->idrek
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Transaksi berhasil diupdate',
                'nota_id' => $nota->id
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Update transaction error:', [
                'error' => $e->getMessage(),
                'nota_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
    

    /**
     * Hapus transaksi dengan rollback dan logging
     */
    public function destroy($id)
    {
        DB::beginTransaction();
        try {
            $nota = Nota::with(['payments', 'cashflows'])->findOrFail($id);

            // Cek role user
            $user = auth()->user();
            if (!$user->hasRole('direktur') && !$user->hasRole('keuangan')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki izin untuk menghapus transaksi'
                ], 403);
            }

            // Rollback pembayaran jika transaksi cash dan status paid
            if ($nota->paymen_method == 'cash' && $nota->status == 'paid') {
                $this->rollbackCashPayment($nota);
            }

            // Buat log untuk penghapusan
            $this->createUpdateLog($nota->id, $nota->nota_no, 
                "Transaksi dihapus - No: {$nota->nota_no}, Total: Rp " . number_format($nota->total, 0, ',', '.'));

            // Hapus file bukti nota jika ada
            if ($nota->bukti_nota) {
                Storage::disk('public')->delete($nota->bukti_nota);
            }

            // Hapus data terkait
            NotaTransaction::where('idnota', $nota->id)->delete();
            NotaPayment::where('idnota', $nota->id)->delete();
            Cashflow::where('idnota', $nota->id)->delete();

            // Hapus nota
            $nota->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Transaksi berhasil dihapus'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Delete transaction error:', [
                'error' => $e->getMessage(),
                'nota_id' => $id,
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update status nota dengan logging
     */
    public function updateStatus(Request $request, $id)
    {
        DB::beginTransaction();
        try {
            $request->validate([
                'status' => 'required|in:paid,partial,cancel'
            ]);

            $nota = Nota::with(['payments'])->findOrFail($id);
            $oldStatus = $nota->status;

            // Buat log untuk perubahan status
            $this->createUpdateLog($nota->id, $nota->nota_no, 
                "Status diubah: " . ucfirst($oldStatus) . " → " . ucfirst($request->status));

            // Jika status berubah menjadi paid dan payment method cash, buat pembayaran
            if ($request->status == 'paid' && $nota->paymen_method == 'cash' && $oldStatus != 'paid') {
                $this->processCashPayment($nota, $nota->idrek, $nota->total, $nota->tanggal);
            }

            // Jika status berubah dari paid ke status lain dan payment method cash, rollback
            if ($oldStatus == 'paid' && $request->status != 'paid' && $nota->paymen_method == 'cash') {
                $this->rollbackCashPayment($nota);
            }

            $nota->update(['status' => $request->status]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Status transaksi berhasil diupdate'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Update status error:', [
                'error' => $e->getMessage(),
                'nota_id' => $id
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }
}
