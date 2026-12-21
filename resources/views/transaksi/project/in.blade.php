<x-app-layout>
    <x-slot name="pagetitle">Transaksi Masuk - Project</x-slot>

    <div class="app-content-header">
        <div class="container-fluid">
            <h3 class="mb-0">Nota Penerimaan - Project</h3>
        </div>
    </div>

    <div class="app-content">
        <div class="container-fluid">
            <div class="card card-info card-outline mb-4">
                <div class="card-header pt-1 pb-1">
                    <div class="card-tools">
                        <button class="btn btn-sm btn-primary" id="btnTambahNota">
                            <i class="bi bi-file-earmark-plus"></i> Tambah Nota
                        </button>
                    </div>
                </div>
                <div class="card-body">
                    <table id="tbNotas" class="table table-sm table-striped w-100" style="font-size: small;">
                        <thead>
                            <tr>
                                <th class="text-center">No</th>
                                <th>Nota No</th>
                                <th>Nama Trans.</th>
                                <th class="text-center">Tanggal</th>
                                <th class="text-end">Total</th>
                                <th class="text-center">Payment</th>
                                <th class="text-center">Status</th>
                                <th class="text-center">User</th>
                                <th class="text-center">Aksi</th>
                            </tr>
                        </thead>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Nota -->
    <div class="modal fade" id="modalNota" tabindex="-1">
        <div class="modal-dialog modal-xxl">
            <div class="modal-content">
                <div class="row g-0">
                    <!-- Kolom Kiri: Form (80%) -->
                    <div class="col-md-9">
                        <form id="frmNota" enctype="multipart/form-data">
                            @csrf
                            <input type="hidden" name="id" id="idNota">
                            <input type="hidden" name="idproject" value="{{ session('active_project_id') }}">
                            <input type="hidden" name="old_rekening" id="oldRekening">
                            <input type="hidden" name="old_grand_total" id="oldGrandTotal">
                            <input type="hidden" name="pekerjaan_konstruksi_id" id="pekerjaanKonstruksiId">

                            <div class="modal-header">
                                <h6 class="modal-title" id="modalNotaTitle">Form Nota Masuk</h6>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>

                            <div class="modal-body">
                                <div class="row g-2">
                                    {{-- No Invoice --}}
                                    <div class="col-md-4">
                                        <label class="form-label">No Invoice *</label>
                                        <div class="input-group">
                                            <input type="text" class="form-control form-control-sm" name="nota_no" id="notaNo" required>
                                            <div class="input-group-text">
                                                <input type="checkbox" id="chkManualNo"> Manual
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <label class="form-label">Nama Transaksi *</label>
                                        <input type="text" class="form-control form-control-sm" name="namatransaksi" id="namatransaksi" required>
                                    </div>
                                    {{-- Project --}}
                                    <div class="col-md-4">
                                        <label class="form-label">Project</label>
                                        <input type="text" class="form-control form-control-sm" value="{{ session('active_project_name') }}" disabled>
                                    </div>

                                    @if($isConstructionProject)
                                    <div class="col-md-4">
                                        <label class="form-label">Sumber Penerimaan *</label>
                                        <select class="form-select form-select-sm" name="transaction_source" id="transactionSource">
                                            <option value="kode_transaksi">By Kode Transaksi</option>
                                            <option value="pekerjaan">By Pekerjaan Konstruksi</option>
                                        </select>
                                    </div>

                                    <div class="col-md-8" id="pekerjaanSourceContainer" style="display:none;">
                                        <label class="form-label">Pekerjaan Konstruksi *</label>
                                        <select class="form-select form-select-sm select2" id="pekerjaanKonstruksiSelect" style="width:100%;">
                                            <option value="">-- Pilih Pekerjaan Konstruksi --</option>
                                            @foreach($constructionJobs as $job)
                                                <option value="{{ $job->id }}">
                                                    {{ $job->nama_pekerjaan }}
                                                    @if($job->kodeTransaksi)
                                                        - {{ $job->kodeTransaksi->kodetransaksi }} - {{ $job->kodeTransaksi->transaksi }}
                                                    @endif
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    @endif

                                    {{-- Payment Method --}}
                                    <div class="col-md-4">
                                        <label class="form-label">Payment Method *</label>
                                        <select class="form-select form-select-sm" name="paymen_method" id="paymenMethod" required>
                                            <option value="cash">Cash</option>
                                            <option value="tempo">Tempo</option>
                                        </select>
                                    </div>

                                    {{-- Tanggal --}}
                                    <div class="col-md-4">
                                        <label class="form-label">Tanggal *</label>
                                        <input type="date" class="form-control form-control-sm" name="tanggal" id="tanggalNota" required>
                                    </div>

                                    {{-- Rekening --}}
                                    <div class="col-md-4">
                                        <label class="form-label">Rekening *</label>
                                        <select class="form-select form-select-sm select2" name="idrek" id="idRekening" style="width:100%;" required>
                                            <option value="">-- Pilih Rekening --</option>
                                            @foreach(\App\Models\Rekening::forProject(session('active_project_id'))->get() as $rek)
                                                <option value="{{ $rek->idrek }}" data-saldo="{{ $rek->saldo }}">
                                                    {{ $rek->norek }} - {{ $rek->namarek }}
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    @if($isConstructionProject)
                                    <div class="col-md-9">
                                        <label class="form-label">Customer</label>
                                        <select class="form-select form-select-sm" name="customer_toko_id" id="customerId">
                                            <option value="">-- Pilih Customer --</option>
                                            @foreach($customerToko as $customer)
                                                <option value="{{ $customer->id }}">
                                                    {{ $customer->nama_lengkap }}{{ $customer->no_hp ? ' | ' . $customer->no_hp : '' }}
                                                </option>
                                            @endforeach
                                        </select>
                                        <small class="text-success" id="customerStoreFeedback" style="display:none;"></small>
                                    </div>
                                    <div class="col-md-3 d-flex align-items-end">
                                        <button type="button" class="btn btn-sm btn-outline-primary w-100" id="btnTambahCustomerToko">
                                            <i class="bi bi-person-plus"></i> Customer Baru
                                        </button>
                                    </div>
                                    @endif

                                    {{-- Tanggal Tempo --}}
                                    <div class="col-md-6" id="tglTempoContainer" style="display:none;">
                                        <label class="form-label">Tanggal Tempo *</label>
                                        <input type="date" class="form-control form-control-sm" name="tgl_tempo" id="tglTempo">
                                    </div>

                                    {{-- Bukti Nota --}}
                                    <div class="col-md-6">
                                        <label class="form-label">Bukti Nota <span class="text-muted">(Opsional)</span></label>
                                        <input type="file" class="form-control form-control-sm" name="bukti_nota" id="buktiNota" 
                                               accept=".jpg,.jpeg,.png,.pdf">
                                        <small class="text-muted">Format: JPG, PNG, PDF (Max: 8MB)</small>
                                        <div id="buktiPreview" class="mt-2" style="display:none;">
                                            <img id="previewImage" src="#" alt="Preview" class="img-thumbnail" style="max-height: 150px;">
                                        </div>
                                    </div>
                                </div>

                                <hr>

                                <div class="row mb-3">
                                    <div class="col-md-6">
                                        <h6>Detail Transaksi</h6>
                                    </div>
                                    <div class="col-md-6 text-end">
                                        <div class="text-primary" id="saldoInfo">
                                            <i class="bi bi-wallet2"></i> 
                                            Saldo tersedia: <span id="availableBalance">Rp 0</span>
                                        </div>
                                    </div>
                                </div>
                                
                                <table class="table table-sm table-bordered" id="tblDetail">
                                    <thead>
                                        <tr>
                                            <th>Kode Transaksi *</th>
                                            <th>Deskripsi *</th>
                                            <th width="80">Qty</th>
                                            <th width="120">Nominal</th>
                                            <th width="120">Total</th>
                                            <th width="40">
                                                <button type="button" class="btn btn-sm btn-success" id="addRow">+</button>
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>
                                                <select class="form-select form-select-sm select2 kode-transaksi" name="transactions[0][idkodetransaksi]" style="width:100%;" required>
                                                    <option value="">-- Pilih Kode Transaksi --</option>
                                                    @foreach($kodeTransaksi as $kt)
                                                        <option value="{{ $kt->id }}" data-kode="{{ $kt->kodetransaksi }}">
                                                            {{ $kt->kodetransaksi }} - {{ $kt->transaksi }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td><input type="text" class="form-control form-control-sm" name="transactions[0][description]" required></td>
                                            <td><input type="number" class="form-control form-control-sm text-end jml" name="transactions[0][jml]" value="1" min="1"></td>
                                            <td><input type="text" class="form-control form-control-sm text-end nominal" name="transactions[0][nominal]" value="0"></td>
                                            <td><input type="text" class="form-control form-control-sm text-end total" name="transactions[0][total]" value="0" readonly></td>
                                            <td><button type="button" class="btn btn-sm btn-danger removeRow">x</button></td>
                                        </tr>
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td colspan="3" class="text-end"><strong>Grand Total:</strong></td>
                                            <td colspan="2"><input type="text" class="form-control form-control-sm text-end fw-bold" id="grandTotal" value="Rp 0" readonly></td>
                                            <td></td>
                                        </tr>
                                    </tfoot>
                                </table>
                                
                                <!-- Info untuk transaksi masuk -->
                                <div id="infoTransaksiMasuk" class="alert alert-info mt-2 p-2">
                                    <i class="bi bi-info-circle-fill"></i> 
                                    <strong>Informasi:</strong> Transaksi masuk akan menambah saldo rekening.
                                </div>
                            </div>

                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                <button type="submit" class="btn btn-primary" id="btnSubmit">
                                    <span class="submit-text">Simpan</span>
                                    <span class="loading-text" style="display:none;">
                                        <i class="bi bi-hourglass-split"></i> Menyimpan...
                                    </span>
                                </button>
                            </div>
                        </form>
                    </div>
                    
                    <!-- Kolom Kanan: Log Update (20%) -->
                    <div class="col-md-3 border-start">
                        <div class="modal-header border-bottom">
                            <h6 class="modal-title m-0"><i class="bi bi-clock-history"></i> Riwayat Update</h6>
                        </div>
                        <div class="modal-body p-2" style="height: calc(100vh - 150px); overflow-y: auto;">
                            <div id="updateLogContainer">
                                <p class="text-muted small">Tidak ada riwayat perubahan</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal View Nota -->
    <div class="modal fade" id="modalViewNota" tabindex="-1">
        <div class="modal-dialog modal-xxl">
            <div class="modal-content">
                <div class="row g-0">
                    <!-- Kolom Kiri: Data Nota (90%) -->
                    <div class="col-md-9">
                        <div class="modal-header">
                            <h6 class="modal-title">Detail Nota</h6>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>

                        <div class="modal-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <table class="table table-sm">
                                        <tr>
                                            <th width="40%">No Nota</th>
                                            <td id="viewNotaNo">-</td>
                                        </tr>
                                        <tr>
                                            <th>Tanggal</th>
                                            <td id="viewTanggal">-</td>
                                        </tr>
                                        <tr>
                                            <th>Nama Transaksi</th>
                                            <td id="viewNamaTransaksi">-</td>
                                        </tr>
                                        <tr>
                                            <th>Project</th>
                                            <td id="viewProject">-</td>
                                        </tr>
                                        @if($isConstructionProject)
                                        <tr>
                                            <th>Customer</th>
                                            <td id="viewCustomer">-</td>
                                        </tr>
                                        @endif
                                        <tr>
                                            <th>User</th>
                                            <td id="viewUser">-</td>
                                        </tr>
                                    </table>
                                </div>
                                <div class="col-md-6">
                                    <table class="table table-sm">
                                        <tr>
                                            <th width="40%">Payment Method</th>
                                            <td id="viewPaymentMethod">-</td>
                                        </tr>
                                        <tr>
                                            <th>Tanggal Tempo</th>
                                            <td id="viewTglTempo">-</td>
                                        </tr>
                                        <tr>
                                            <th>Rekening</th>
                                            <td id="viewRekening">-</td>
                                        </tr>
                                        <tr>
                                            <th>Total</th>
                                            <td id="viewTotal">-</td>
                                        </tr>
                                        <tr>
                                            <th>Status</th>
                                            <td id="viewStatus">-</td>
                                        </tr>
                                    </table>
                                </div>
                            </div>

                            <h6>Detail Transaksi</h6>
                            <table class="table table-sm table-bordered" id="tblViewDetail">
                                <thead>
                                    <tr>
                                        <th>Kode Transaksi</th>
                                        <th>Deskripsi</th>
                                        <th class="text-center">Qty</th>
                                        <th class="text-end">Nominal</th>
                                        <th class="text-end">Total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <!-- Data akan diisi oleh JavaScript -->
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td colspan="4" class="text-end"><strong>Grand Total:</strong></td>
                                        <td class="text-end fw-bold" id="viewGrandTotal">-</td>
                                    </tr>
                                </tfoot>
                            </table>

                            <div id="viewBuktiNota" class="mt-3" style="display:none;">
                                <h6>Bukti Nota</h6>
                                <div id="buktiContainer">
                                    <!-- Preview bukti akan ditampilkan di sini -->
                                </div>
                            </div>
                        </div>

                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-primary" id="btnShareNota" disabled>
                                <i class="bi bi-share"></i> Bagikan Nota
                            </button>
                            <button type="button" class="btn btn-primary" id="btnCetakNota" disabled>
                                <i class="bi bi-printer"></i> Cetak Nota
                            </button>
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                        </div>
                    </div>
                    
                    <!-- Kolom Kanan: Log Update (20%) -->
                    <div class="col-md-3 border-start">
                        <div class="modal-header border-bottom bg-light">
                            <h6 class="modal-title m-0"><i class="bi bi-clock-history"></i> Riwayat Perubahan</h6>
                        </div>
                        <div class="modal-body p-2" style="height: calc(100vh - 150px); overflow-y: auto;">
                            <div id="viewLogContainer">
                                <p class="text-muted small">Tidak ada riwayat perubahan</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($isConstructionProject)
    <div class="modal fade" id="modalCustomerToko" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <form id="frmCustomerToko">
                    @csrf
                    <div class="modal-header">
                        <h6 class="modal-title">Customer Baru</h6>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-danger py-2 px-3 small d-none" id="customerTokoError"></div>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label">Nama Customer *</label>
                                <input type="text" class="form-control form-control-sm" name="nama_lengkap" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">No HP *</label>
                                <input type="text" class="form-control form-control-sm" name="no_hp" maxlength="20" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Alamat *</label>
                                <textarea class="form-control form-control-sm" name="alamat" rows="2" required></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                        <button type="submit" class="btn btn-primary" id="btnSubmitCustomerToko">Simpan Customer</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    <x-slot name="jscustom">
        <style>
            /* ============= PERBAIKAN MODAL SCROLL ============= */
            .modal-xxl {
                max-width: 90% !important;
                margin: 1.75rem auto;
            }
            
            .modal-content {
                max-height: 90vh;
                display: flex;
                flex-direction: column;
            }
            
            .modal-body {
                overflow-y: auto;
                overflow-x: hidden;
                flex: 1 1 auto;
                padding: 1rem;
                max-height: calc(90vh - 120px);
            }
            
            /* Kolom kanan log */
            .col-md-3.border-start {
                height: 100%;
                display: flex;
                flex-direction: column;
            }
            
            .col-md-3.border-start .modal-body {
                height: calc(90vh - 120px) !important;
                overflow-y: auto;
                padding: 0.5rem;
            }
            
            /* Form rows spacing */
            .row.g-2 {
                margin-bottom: 0.5rem;
            }
            
            /* Fix untuk select2 di modal */
            .select2-container {
                width: 100% !important;
                z-index: 1060;
            }
            
            .select2-dropdown {
                z-index: 1061;
            }
            
            /* Fix untuk table di modal */
            #tblDetail {
                width: 100%;
                table-layout: fixed;
            }
            
            #tblDetail th, 
            #tblDetail td {
                vertical-align: middle;
                padding: 0.3rem;
            }
            
            #tblDetail td:first-child {
                width: 20%;
            }
            
            #tblDetail td:nth-child(2) {
                width: 25%;
            }
            
            #tblDetail td:nth-child(3) {
                width: 8%;
            }
            
            #tblDetail td:nth-child(4) {
                width: 15%;
            }
            
            #tblDetail td:nth-child(5) {
                width: 15%;
            }
            
            #tblDetail td:last-child {
                width: 5%;
            }
            
            /* Input styling */
            .auto-numeric-input,
            input[type="text"].form-control-sm,
            input[type="number"].form-control-sm,
            select.form-select-sm {
                font-size: 0.875rem;
                padding: 0.25rem 0.5rem;
                height: auto;
            }
            
            /* Hilangkan spinner */
            input[type=number]::-webkit-inner-spin-button, 
            input[type=number]::-webkit-outer-spin-button { 
                -webkit-appearance: none;
                margin: 0;
            }
            input[type=number] {
                -moz-appearance: textfield;
            }
            
            /* Readonly style */
            input[readonly],
            textarea[readonly],
            select[readonly] {
                background-color: #f8f9fc !important;
                border-color: #d1d9e6 !important;
                color: #1e2a44 !important;
                cursor: not-allowed;
            }
            
            /* Fix untuk row yang dihapus */
            .btn-group .btn {
                margin: 0 2px;
            }
        </style>

        <!-- AutoNumeric JS -->
        <script src="https://cdn.jsdelivr.net/npm/autonumeric@4.6.0/dist/autoNumeric.min.js"></script>

        <script>
        $(document).ready(function() {
            // ============= DATA TABLE INIT =============
            let tbNotas = $('#tbNotas').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('transaksi.project.getdata', 'in') }}",
                    type: 'GET',
                    error: function(xhr, error, thrown) {
                        console.error('DataTable error:', error);
                    }
                },
                columns: [
                    { 
                        data: 'DT_RowIndex', 
                        name: 'DT_RowIndex', 
                        orderable: false, 
                        searchable: false,
                        className: 'text-center',
                        width: '5%'
                    },
                    { 
                        data: 'nota_no', 
                        name: 'nota_no',
                        width: '12%'
                    },
                    { 
                        data: 'namatransaksi', 
                        name: 'namatransaksi',
                        width: '18%'
                    },
                    { 
                        data: 'tanggal', 
                        name: 'tanggal',
                        className: 'text-center',
                        width: '8%'
                    },
                    { 
                        data: 'total', 
                        name: 'total',
                        className: 'text-end',
                        width: '12%'
                    },
                    { 
                        data: 'paymen_method', 
                        name: 'paymen_method',
                        className: 'text-center',
                        width: '8%',
                        render: function(data) {
                            if (data === 'cash') return '<span class="badge bg-success">Cash</span>';
                            if (data === 'tempo') return '<span class="badge bg-warning">Tempo</span>';
                            return '-';
                        }
                    },
                    { 
                        data: 'status',
                        name: 'status',
                        className: 'text-center',
                        width: '8%'
                    },
                    { 
                        data: 'namauser', 
                        name: 'namauser',
                        className: 'text-center',
                        width: '10%'
                    },
                    { 
                        data: 'action', 
                        orderable: false, 
                        searchable: false,
                        className: 'text-center',
                        width: '10%'
                    }
                ],
                order: [[3, 'desc']],
                pageLength: 50
            });
            let currentNotaForSharing = null;
            const printNotaUrlTemplate = @json(route('transaksi.project.print', ['id' => '__ID__']));

            // ============= FUNGSI DASAR =============
            function generateNotaNo() {
                let projectId = "{{ session('active_project_id') }}";
                let tgl = $('#tanggalNota').val();
                if (!tgl) {
                    tgl = new Date().toISOString().split('T')[0];
                    $('#tanggalNota').val(tgl);
                }
                tgl = tgl.replaceAll('-', '');
                let urut = Math.floor(Math.random() * 90000) + 10000;
                return 'IN-' + projectId + '-' + tgl + '-' + urut;
            }

            function setDefaultDate() {
                let today = new Date().toISOString().split('T')[0];
                $('#tanggalNota').val(today);
            }

            function setAutoNotaNo() {
                if (!$('#chkManualNo').is(':checked')) {
                    $('#notaNo').val(generateNotaNo());
                }
            }

            // ============= AUTO NUMERIC CONFIG =============
            const autoNumericOptions = {
                digitGroupSeparator: '.',
                decimalCharacter: ',',
                decimalPlaces: 0,
                currencySymbol: '',
                currencySymbolPlacement: 'p',
                roundingMethod: 'U',
                minimumValue: '0',
                maximumValue: '999999999999',
                allowDecimalPadding: false,
                modifyValueOnWheel: false,
                selectOnFocus: true,
                unformatOnSubmit: true,
                outputFormat: 'number',
                showWarnings: false
            };

            const autoNumericOptionsDisplay = {
                digitGroupSeparator: '.',
                decimalCharacter: ',',
                decimalPlaces: 0,
                currencySymbol: 'Rp ',
                currencySymbolPlacement: 'p',
                roundingMethod: 'U',
                minimumValue: '0',
                maximumValue: '999999999999',
                allowDecimalPadding: false,
                modifyValueOnWheel: false,
                selectOnFocus: false,
                unformatOnSubmit: false,
                readOnly: true,
                showWarnings: false
            };

            let autoNumericInstances = [];

            function destroyAutoNumericInstances() {
                autoNumericInstances.forEach(instance => {
                    if (instance && typeof instance.destroy === 'function') {
                        try { instance.destroy(); } catch(e) {}
                    }
                });
                autoNumericInstances = [];
                $('#frmNota .auto-numeric-initialized').removeClass('auto-numeric-initialized auto-numeric-input');
            }

            // ============= INIT AUTO NUMERIC =============
            function initAutoNumeric() {
                // Nominal fields
                $('.nominal').each(function() {
                    if ($(this).length) {
                        try {
                            $(this).attr('type', 'text');
                            if (!$(this).hasClass('auto-numeric-initialized')) {
                                let instance = new AutoNumeric(this, autoNumericOptions);
                                autoNumericInstances.push(instance);
                                $(this).addClass('auto-numeric-initialized auto-numeric-input');
                            }
                        } catch (e) {
                            console.error('Error init nominal:', e);
                        }
                    }
                });

                // Grand Total display
                if ($('#grandTotal').length && !$('#grandTotal').hasClass('auto-numeric-initialized')) {
                    try {
                        $('#grandTotal').attr('type', 'text');
                        let instance = new AutoNumeric('#grandTotal', autoNumericOptionsDisplay);
                        autoNumericInstances.push(instance);
                        $('#grandTotal').addClass('auto-numeric-initialized');
                    } catch (e) {
                        console.error('Error init grandTotal:', e);
                    }
                }
            }

            // ============= FORMAT & PARSE =============
            function formatRupiah(angka) {
                if (!angka && angka !== 0) return 'Rp 0';
                let num = parseFloat(angka) || 0;
                return 'Rp ' + Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function formatNumber(angka) {
                if (!angka && angka !== 0) return '0';
                let num = parseNumber(angka);
                return Math.round(num).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            }

            function formatQtyInput(value) {
                const number = parseNumber(value);
                return Number(number).toFixed(3).replace(/\.?0+$/, '') || '0';
            }

            function parseNumber(value) {
                if (!value && value !== 0) return 0;
                
                try {
                    if (value && value.jquery) {
                        if (value.hasClass('auto-numeric-initialized')) {
                            let instance = AutoNumeric.getAutoNumericElement(value[0]);
                            if (instance && typeof instance.getNumber === 'function') {
                                let num = instance.getNumber();
                                return !isNaN(num) && num !== null ? num : 0;
                            }
                        }
                        value = value.val();
                    }
                    
                    if (typeof value === 'string') {
                        value = value.trim();
                        value = value.replace(/[^\d,.-]/g, '');
                        if (value.includes(',')) {
                            value = value.replace(/\./g, '').replace(',', '.');
                        } else if (/^-?\d+\.\d{1,2}$/.test(value)) {
                            // Keep DB decimal values like 100000.00 as decimals.
                        } else {
                            value = value.replace(/\./g, '');
                        }
                    }
                    
                    let num = parseFloat(value);
                    return !isNaN(num) ? num : 0;
                } catch (e) {
                    return 0;
                }
            }

            // ============= FUNGSI PERHITUNGAN =============
            function calculateSubtotal() {
                let subtotal = 0;
                $('.total').each(function() {
                    subtotal += parseNumber($(this).val());
                });
                
                let grandTotalInstance = AutoNumeric.getAutoNumericElement($('#grandTotal')[0]);
                if (grandTotalInstance) {
                    grandTotalInstance.set(subtotal);
                }
                
                checkSaldoCukup();
            }

            function updateSaldoDisplay() {
                $('#availableBalance').text(formatRupiah(currentSaldo));
            }

            function checkSaldoCukup() {
                // Untuk transaksi masuk, tidak ada warning saldo
                $('#saldoInfo').addClass('text-primary').removeClass('text-danger');
            }

            // ============= VARIABEL GLOBAL =============
            let currentSaldo = 0;
            let oldRekening = null;
            let oldGrandTotal = 0;
            let rowIndex = 1;
            const isConstructionProject = @json($isConstructionProject);
            let constructionJobs = @json($constructionJobs);
            const kodeTransaksiOptions = `{!! collect($kodeTransaksi)->map(function ($kt) {
                return '<option value="' . e($kt->id) . '" data-kode="' . e($kt->kodetransaksi) . '">' . e($kt->kodetransaksi . ' - ' . $kt->transaksi) . '</option>';
            })->implode('') !!}`;

            function buildDetailRow(index, transaction = {}) {
                return `<tr>
                    <td>
                        <select class="form-select form-select-sm select2 kode-transaksi" name="transactions[${index}][idkodetransaksi]" style="width:100%;" required>
                            <option value="">-- Pilih Kode Transaksi --</option>
                            ${kodeTransaksiOptions}
                        </select>
                    </td>
                    <td><input type="text" class="form-control form-control-sm" name="transactions[${index}][description]" value="${transaction.description || ''}" required></td>
                    <td><input type="number" class="form-control form-control-sm text-end jml" name="transactions[${index}][jml]" value="${formatQtyInput(transaction.jml || 1)}" min="0.01" step="0.01"></td>
                    <td><input type="text" class="form-control form-control-sm text-end nominal" name="transactions[${index}][nominal]" value="${Number(transaction.nominal) || 0}"></td>
                    <td><input type="text" class="form-control form-control-sm text-end total" name="transactions[${index}][total]" value="${formatNumber(transaction.total || 0)}" readonly></td>
                    <td><button type="button" class="btn btn-sm btn-danger removeRow">x</button></td>
                </tr>`;
            }

            function setSelectedKodeTransaksi($row, selectedId) {
                if (!selectedId) {
                    return;
                }

                $row.find('.kode-transaksi').val(String(selectedId));
            }

            function refreshConstructionJobOptions(selectedId = '') {
                if (!isConstructionProject) {
                    return;
                }

                let html = '<option value="">-- Pilih Pekerjaan Konstruksi --</option>';
                constructionJobs.forEach(function(job) {
                    const remaining = parseFloat(job.remaining_volume ?? 0);
                    const satuan = job.satuan ? ` ${job.satuan}` : '';
                    const kode = job.kode_transaksi
                        ? `${job.kode_transaksi.kodetransaksi} - ${job.kode_transaksi.transaksi}`
                        : '-';
                    html += `<option value="${job.id}">${job.nama_pekerjaan} - ${kode} - sisa ${remaining}${satuan}</option>`;
                });

                $('#pekerjaanKonstruksiSelect').html(html);
                if (selectedId) {
                    $('#pekerjaanKonstruksiSelect').val(String(selectedId));
                }
            }

            function applyPekerjaanToForm(pekerjaanId) {
                const pekerjaan = constructionJobs.find(item => String(item.id) === String(pekerjaanId));
                $('#pekerjaanKonstruksiId').val(pekerjaan ? pekerjaan.id : '');

                if (!pekerjaan) {
                    return;
                }

                if (!$('#namatransaksi').val() || $('#transactionSource').val() === 'pekerjaan') {
                    $('#namatransaksi').val(pekerjaan.nama_pekerjaan || '');
                }

                const qty = parseFloat(pekerjaan.remaining_volume ?? 0) > 0
                    ? pekerjaan.remaining_volume
                    : (parseFloat(pekerjaan.volume ?? 0) > 0 ? pekerjaan.volume : 1);
                const nominal = parseFloat(pekerjaan.harga_satuan ?? 0) > 0
                    ? pekerjaan.harga_satuan
                    : parseFloat(pekerjaan.anggaran ?? 0);
                const description = [pekerjaan.nama_pekerjaan, pekerjaan.lokasi].filter(Boolean).join(' - ');
                const total = qty * nominal;

                $('#tblDetail tbody').html(buildDetailRow(0, {
                    description,
                    jml: qty,
                    nominal,
                    total,
                }));

                const $firstRow = $('#tblDetail tbody tr:first');
                setSelectedKodeTransaksi($firstRow, pekerjaan.idkodetransaksi);
                $firstRow.find('.jml')
                    .attr('max', pekerjaan.remaining_volume ?? qty)
                    .attr('step', '0.01')
                    .data('remaining', parseFloat(pekerjaan.remaining_volume ?? qty));

                setTimeout(() => {
                    initAutoNumeric();
                    initializeSelect2();
                    calculateSubtotal();
                }, 100);
            }

            function toggleTransactionSource() {
                if (!isConstructionProject) {
                    return;
                }

                const source = $('#transactionSource').val();
                const byPekerjaan = source === 'pekerjaan';
                $('#pekerjaanSourceContainer').toggle(byPekerjaan);
                $('#pekerjaanKonstruksiSelect').prop('required', byPekerjaan);
                $('#pekerjaanKonstruksiId').val(byPekerjaan ? $('#pekerjaanKonstruksiSelect').val() : '');
                $('#addRow').prop('disabled', byPekerjaan);

                if (byPekerjaan) {
                    refreshConstructionJobOptions($('#pekerjaanKonstruksiId').val());
                    applyPekerjaanToForm($('#pekerjaanKonstruksiSelect').val());
                }
            }

            // ============= SELECT2 =============
            function initializeSelect2() {
                if (typeof $.fn.select2 !== 'undefined') {
                    setTimeout(() => {
                        $('.select2').each(function() {
                            let $this = $(this);
                            if ($this.hasClass('select2-hidden-accessible')) {
                                $this.select2('destroy');
                            }
                            $this.select2({
                                dropdownParent: $('#modalNota'),
                                width: '100%',
                                minimumResultsForSearch: 10
                            });
                        });
                    }, 200);
                }
            }

            function initCustomerSelect() {
                return;
            }

            function customerText(nota) {
                const customer = nota.customer_toko || nota.customer;
                if (!customer) return '-';
                return `${customer.nama_lengkap || '-'}${customer.no_hp ? ' | ' + customer.no_hp : ''}`;
            }

            $('#btnCetakNota').on('click', function() {
                if (!currentNotaForSharing) return;

                const url = printNotaUrlTemplate.replace('__ID__', encodeURIComponent(currentNotaForSharing.id));
                window.open(url, '_blank', 'noopener');
            });

            $('#btnShareNota').on('click', async function() {
                if (!currentNotaForSharing) return;

                const button = this;
                const nota = currentNotaForSharing;
                const pdfUrl = printNotaUrlTemplate.replace('__ID__', encodeURIComponent(nota.id));
                const safeNotaNo = String(nota.nota_no || nota.id).replace(/[^A-Za-z0-9._-]/g, '-');
                const fileName = `nota-${safeNotaNo}.pdf`;
                const shareText = `Nota penerimaan ${nota.nota_no || ''}`.trim();

                button.disabled = true;
                try {
                    const response = await fetch(pdfUrl, { credentials: 'same-origin' });
                    if (!response.ok) {
                        throw new Error('PDF nota tidak dapat diunduh.');
                    }

                    const file = new File([await response.blob()], fileName, { type: 'application/pdf' });
                    if (navigator.canShare && navigator.canShare({ files: [file] }) && navigator.share) {
                        await navigator.share({ files: [file], title: shareText, text: shareText });
                        return;
                    }

                    const downloadUrl = URL.createObjectURL(file);
                    const downloadLink = document.createElement('a');
                    downloadLink.href = downloadUrl;
                    downloadLink.download = fileName;
                    downloadLink.click();
                    URL.revokeObjectURL(downloadUrl);
                    window.alert('PDF nota sudah diunduh. Silakan bagikan file tersebut melalui aplikasi yang diinginkan.');
                } catch (error) {
                    if (error.name !== 'AbortError') {
                        window.alert(error.message || 'Gagal membagikan nota.');
                    }
                } finally {
                    button.disabled = false;
                }
            });

            function setSelectedCustomer(customer) {
                if (!isConstructionProject || !customer) {
                    return;
                }

                const label = `${customer.nama_lengkap || '-'}${customer.no_hp ? ' | ' + customer.no_hp : ''}`;
                if ($(`#customerId option[value="${customer.id}"]`).length) {
                    $('#customerId').val(String(customer.id)).trigger('change');
                } else {
                    $('#customerId').append(new Option(label, customer.id, true, true)).trigger('change');
                }
            }

            // ============= RESET FORM =============
            function resetForm() {
                destroyAutoNumericInstances();
                $('#frmNota')[0].reset();
                $('#idNota').val('');
                $('#oldRekening').val('');
                $('#oldGrandTotal').val('');
                $('#customerId').val('').trigger('change');
                $('#buktiPreview').hide();
                $('#tglTempoContainer').hide();
                $('#tglTempo').prop('required', false);
                $('#modalNotaTitle').text('Form Nota Masuk');
                
                $('.select2').each(function() {
                    if ($(this).hasClass('select2-hidden-accessible')) {
                        $(this).select2('destroy');
                    }
                });
                
                $('#buktiNota').prop('required', false);
                
                $('#tblDetail tbody').html(buildDetailRow(0));
                
                $('#grandTotal').val('0');
                
                currentSaldo = 0;
                oldRekening = null;
                oldGrandTotal = 0;
                
                updateSaldoDisplay();
                setDefaultDate();
                setAutoNotaNo();
                
                $('#chkManualNo').prop('checked', false);
                $('#notaNo').prop('readonly', true);
                $('#pekerjaanKonstruksiId').val('');
                if (isConstructionProject) {
                    refreshConstructionJobOptions();
                    $('#transactionSource').val('kode_transaksi');
                    $('#pekerjaanKonstruksiSelect').val('').trigger('change');
                    $('#pekerjaanSourceContainer').hide();
                    $('#addRow').prop('disabled', false);
                }
                
                $('#updateLogContainer').html('<p class="text-muted small">Tidak ada riwayat perubahan</p>');
                
                setTimeout(() => {
                    initAutoNumeric();
                    initializeSelect2();
                    initCustomerSelect();
                    toggleTransactionSource();
                    rowIndex = 1;
                }, 300);
            }

            // ============= LOAD UPDATE LOG =============
            function loadUpdateLog(notaId) {
                if (!notaId) {
                    $('#updateLogContainer').html('<p class="text-muted small">Tidak ada riwayat perubahan</p>');
                    return;
                }
                
                $.get(`/transaksi/project/${notaId}/logs`, function(res) {
                    if (res.success && res.data.length > 0) {
                        let logHtml = '';
                        res.data.forEach(function(log, index) {
                            let waktu = new Date(log.created_at).toLocaleString('id-ID', {
                                day: '2-digit',
                                month: '2-digit', 
                                year: 'numeric',
                                hour: '2-digit',
                                minute: '2-digit'
                            });
                            let bgClass = index % 2 === 0 ? 'bg-light' : 'bg-white';
                            logHtml += `
                                <div class="mb-2 pb-2 border-bottom ${bgClass} p-2 rounded">
                                    <small class="text-muted d-block mb-1">
                                        <i class="bi bi-clock"></i> ${waktu}
                                    </small>
                                    <p class="mb-0 small">${log.update_log}</p>
                                </div>
                            `;
                        });
                        $('#updateLogContainer').html(logHtml);
                    } else {
                        $('#updateLogContainer').html('<p class="text-muted small">Tidak ada riwayat perubahan</p>');
                    }
                }).fail(function() {
                    $('#updateLogContainer').html('<p class="text-muted small">Error loading log</p>');
                });
            }

            // ============= VIEW NOTA =============
            $(document).on('click', '.view-btn', function() {
                let notaId = $(this).data('id');
                currentNotaForSharing = null;
                $('#btnCetakNota, #btnShareNota').prop('disabled', true);
                
                $.ajax({
                    url: "/transaksi/project/" + notaId,
                    type: 'GET',
                    beforeSend: function() {
                        Swal.fire({
                            title: 'Loading...',
                            text: 'Mengambil data nota',
                            allowOutsideClick: false,
                            didOpen: () => {
                                Swal.showLoading();
                            }
                        });
                    },
                    success: function(res) {
                        Swal.close();
                        if (res.success) {
                            let nota = res.data;
                            currentNotaForSharing = nota;
                            $('#btnCetakNota, #btnShareNota').prop('disabled', false);
                            
                            $('#viewNotaNo').text(nota.nota_no || '-');
                            $('#viewTanggal').text(nota.tanggal ? new Date(nota.tanggal).toLocaleDateString('id-ID') : '-');
                            $('#viewNamaTransaksi').text(nota.namatransaksi || '-');
                            $('#viewProject').text(nota.project ? nota.project.namaproject : '-');
                            $('#viewCustomer').text(customerText(nota));
                            $('#viewUser').text(nota.namauser || '-');
                            $('#viewPaymentMethod').text(nota.paymen_method === 'cash' ? 'Cash' : 'Tempo');
                            $('#viewTglTempo').text(nota.tgl_tempo ? new Date(nota.tgl_tempo).toLocaleDateString('id-ID') : '-');
                            $('#viewRekening').text(nota.rekening ? nota.rekening.norek + ' - ' + nota.rekening.namarek : '-');
                            $('#viewTotal').text(formatRupiah(nota.total));
                            
                            let statusBadge = {
                                'open': 'bg-warning',
                                'paid': 'bg-success',
                                'partial': 'bg-info',
                                'cancel': 'bg-danger'
                            };
                            let status = nota.status || 'open';
                            $('#viewStatus').html(`<span class="badge ${statusBadge[status]}">${status.toUpperCase()}</span>`);
                            
                            $('#viewGrandTotal').text(formatRupiah(nota.total || 0));
                            
                            let detailHtml = '';
                            if (nota.transactions && nota.transactions.length > 0) {
                                nota.transactions.forEach(function(transaction) {
                                    let kode = transaction.kode_transaksi ? transaction.kode_transaksi.kodetransaksi : '-';
                                    let desc = transaction.description || '-';
                                    let qty = transaction.jml || 0;
                                    let nominal = transaction.nominal || 0;
                                    let total = transaction.total || 0;
                                    
                                    detailHtml += `
                                        <tr>
                                            <td>${kode}</td>
                                            <td>${desc}</td>
                                            <td class="text-center">${qty}</td>
                                            <td class="text-end">${formatRupiah(nominal)}</td>
                                            <td class="text-end">${formatRupiah(total)}</td>
                                        </tr>
                                    `;
                                });
                            } else {
                                detailHtml = '<tr><td colspan="5" class="text-center">Tidak ada detail transaksi</td></tr>';
                            }
                            $('#tblViewDetail tbody').html(detailHtml);
                            
                            // Load logs
                            $.get(`/transaksi/project/${notaId}/logs`, function(logRes) {
                                if (logRes.success && logRes.data.length > 0) {
                                    let logHtml = '';
                                    logRes.data.forEach(function(log, index) {
                                        let waktu = new Date(log.created_at).toLocaleString('id-ID');
                                        let bgClass = index % 2 === 0 ? 'bg-light' : 'bg-white';
                                        logHtml += `
                                            <div class="mb-2 pb-2 border-bottom ${bgClass} p-2 rounded">
                                                <small class="text-muted d-block mb-1">
                                                    <i class="bi bi-clock"></i> ${waktu}
                                                </small>
                                                <p class="mb-0 small">${log.update_log}</p>
                                            </div>
                                        `;
                                    });
                                    $('#viewLogContainer').html(logHtml);
                                } else {
                                    $('#viewLogContainer').html('<p class="text-muted small">Tidak ada riwayat perubahan</p>');
                                }
                            });
                            
                            // Bukti nota
                            $('#buktiContainer').empty();
                            $('#viewBuktiNota').hide();
                            if (nota.bukti_nota) {
                                let fileUrl = '/storage/' + nota.bukti_nota;
                                let fileExt = nota.bukti_nota.split('.').pop().toLowerCase();
                                
                                if (['jpg', 'jpeg', 'png', 'gif'].includes(fileExt)) {
                                    $('#buktiContainer').html(`
                                        <div class="text-center">
                                            <a href="#" class="bukti-preview-link" data-url="${fileUrl}">
                                                <img src="${fileUrl}" class="img-thumbnail" style="max-height: 200px; cursor: pointer;" alt="Bukti Nota">
                                                <div class="small text-muted mt-1">Klik untuk memperbesar</div>
                                            </a>
                                        </div>
                                    `);
                                } else if (fileExt === 'pdf') {
                                    $('#buktiContainer').html(`
                                        <div class="ratio ratio-16x9">
                                            <iframe src="${fileUrl}" class="border-0"></iframe>
                                        </div>
                                        <div class="mt-2">
                                            <a href="${fileUrl}" target="_blank" class="btn btn-primary btn-sm">
                                                <i class="bi bi-download"></i> Buka PDF
                                            </a>
                                        </div>
                                    `);
                                } else {
                                    $('#buktiContainer').html(`
                                        <a href="${fileUrl}" target="_blank" class="btn btn-primary btn-sm">
                                            <i class="bi bi-download"></i> Download File
                                        </a>
                                    `);
                                }
                                $('#viewBuktiNota').show();
                            }
                            
                            $('#modalViewNota').modal('show');
                        } else {
                            Swal.fire('Error', res.message || 'Gagal memuat data', 'error');
                        }
                    },
                    error: function(xhr) {
                        Swal.close();
                        Swal.fire('Error', 'Gagal memuat data nota', 'error');
                        console.error('View error:', xhr);
                    }
                });
            });

            // ============= EDIT NOTA =============
            $(document).on('click', '.edit-btn', function() {
                let notaId = $(this).data('id');
                
                $.ajax({
                    url: "/transaksi/project/" + notaId + "/edit",
                    type: 'GET',
                    beforeSend: function() {
                        Swal.fire({
                            title: 'Loading...',
                            text: 'Mengambil data untuk edit',
                            allowOutsideClick: false,
                            didOpen: () => {
                                Swal.showLoading();
                            }
                        });
                    },
                    success: function(res) {
                        Swal.close();
                        if (res.success) {
                            resetForm();
                            
                            let nota = res.data.nota;
                            let transactions = res.data.transactions || [];
                            if (isConstructionProject && Array.isArray(res.data.available_jobs)) {
                                constructionJobs = res.data.available_jobs;
                                refreshConstructionJobOptions(nota.pekerjaan_konstruksi_id || '');
                            }
                            
                            $('#idNota').val(nota.id);
                            $('#oldRekening').val(nota.idrek);
                            $('#oldGrandTotal').val(nota.total);
                            
                            $('#notaNo').val(nota.nota_no);
                            $('#namatransaksi').val(nota.namatransaksi);
                            setSelectedCustomer(nota.customer_toko || nota.customer);
                            $('#paymenMethod').val(nota.paymen_method).trigger('change');
                            $('#tanggalNota').val(nota.tanggal);
                            
                            if (nota.idrek) {
                                oldRekening = nota.idrek;
                                $('#idRekening').val(nota.idrek).trigger('change');
                            }
                            
                            if (nota.paymen_method === 'tempo' && nota.tgl_tempo) {
                                $('#tglTempoContainer').show();
                                $('#tglTempo').val(nota.tgl_tempo).prop('required', true);
                            }
                            
                            $('#chkManualNo').prop('checked', true);
                            $('#notaNo').prop('readonly', false);
                            if (isConstructionProject) {
                                const source = nota.pekerjaan_konstruksi_id ? 'pekerjaan' : 'kode_transaksi';
                                $('#transactionSource').val(source);
                                $('#pekerjaanKonstruksiId').val(nota.pekerjaan_konstruksi_id || '');
                                toggleTransactionSource();
                            }
                            
                            // Hapus semua row
                            $('#tblDetail tbody').empty();
                            
                            if (transactions.length > 0) {
                                transactions.forEach(function(transaction, index) {
                                    $('#tblDetail tbody').append(buildDetailRow(index, transaction));
                                    setSelectedKodeTransaksi($('#tblDetail tbody tr:last'), transaction.idkodetransaksi);
                                });
                            }
                            
                            setTimeout(() => {
                                calculateSubtotal();
                            }, 300);
                            
                            rowIndex = transactions.length || 1;
                            $('#modalNotaTitle').text('Edit Nota Masuk');
                            
                            loadUpdateLog(notaId);
                            
                            $('#modalNota').modal('show');
                            
                            setTimeout(() => {
                                initAutoNumeric();
                                initializeSelect2();
                                initCustomerSelect();
                            }, 500);
                            
                        } else {
                            Swal.fire('Error', res.message || 'Gagal memuat data', 'error');
                        }
                    },
                    error: function(xhr) {
                        Swal.close();
                        Swal.fire('Error', 'Gagal memuat data untuk edit', 'error');
                        console.error('Edit error:', xhr);
                    }
                });
            });

            // ============= DELETE NOTA =============
            $(document).on('click', '.delete-btn', function() {
                let notaId = $(this).data('id');
                
                Swal.fire({
                    title: 'Konfirmasi Hapus',
                    text: "Apakah Anda yakin ingin menghapus transaksi ini?",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#d33',
                    cancelButtonColor: '#3085d6',
                    confirmButtonText: 'Ya, Hapus!',
                    cancelButtonText: 'Batal',
                    reverseButtons: true
                }).then((result) => {
                    if (result.isConfirmed) {
                        $.ajax({
                            url: "/transaksi/project/" + notaId,
                            type: 'DELETE',
                            data: {
                                _token: '{{ csrf_token() }}'
                            },
                            beforeSend: function() {
                                Swal.fire({
                                    title: 'Menghapus...',
                                    text: 'Mohon tunggu',
                                    allowOutsideClick: false,
                                    didOpen: () => {
                                        Swal.showLoading();
                                    }
                                });
                            },
                            success: function(res) {
                                Swal.close();
                                if (res.success) {
                                    Swal.fire('Berhasil!', res.message, 'success').then(() => {
                                        if (isConstructionProject) {
                                            window.location.reload();
                                            return;
                                        }
                                        tbNotas.ajax.reload(null, false);
                                    });
                                } else {
                                    Swal.fire('Error!', res.message, 'error');
                                }
                            },
                            error: function(xhr) {
                                Swal.close();
                                let msg = xhr.responseJSON?.message || 'Terjadi kesalahan';
                                Swal.fire('Error!', msg, 'error');
                                console.error('Delete error:', xhr);
                            }
                        });
                    }
                });
            });

            // ============= TAMBAH ROW =============
            $('#addRow').click(function() {
                if (isConstructionProject && $('#transactionSource').val() === 'pekerjaan') {
                    return;
                }

                let currentRowCount = $('#tblDetail tbody tr').length;
                $('#tblDetail tbody').append(buildDetailRow(currentRowCount));
                
                let newNominal = $('#tblDetail tbody tr:last-child .nominal');
                newNominal.attr('type', 'text');
                try {
                    let instance = new AutoNumeric(newNominal[0], autoNumericOptions);
                    autoNumericInstances.push(instance);
                    newNominal.addClass('auto-numeric-initialized auto-numeric-input');
                } catch(e) {
                    console.error('Error init new nominal:', e);
                }
                
                setTimeout(() => {
                    initializeSelect2();
                }, 200);
            });

            // ============= HAPUS ROW =============
            $(document).on('click', '.removeRow', function() {
                if ($('#tblDetail tbody tr').length > 1) {
                    $(this).closest('tr').remove();
                    calculateSubtotal();
                } else {
                    Swal.fire('Peringatan', 'Minimal harus ada 1 item transaksi', 'warning');
                }
            });

            // ============= EVENT LISTENERS =============
            $(document).on('input', '.nominal', function() {
                let row = $(this).closest('tr');
                let jml = row.find('.jml').val() || 1;
                let nominal = parseNumber($(this));
                let total = jml * nominal;
                row.find('.total').val(formatNumber(total));
                calculateSubtotal();
            });

            $(document).on('input', '.jml', function() {
                let row = $(this).closest('tr');
                let jml = $(this).val() || 1;
                let remaining = parseFloat($(this).data('remaining'));
                if (!isNaN(remaining) && parseFloat(jml) > remaining) {
                    jml = remaining;
                    $(this).val(remaining);
                }
                let nominal = parseNumber(row.find('.nominal'));
                let total = jml * nominal;
                row.find('.total').val(formatNumber(total));
                calculateSubtotal();
            });

            $(document).on('focus', '.jml, .nominal, #ppnAmount, #diskonValue', function() {
                setTimeout(() => this.select(), 0);
            });

            $('#chkManualNo').change(function() {
                if ($(this).is(':checked')) {
                    $('#notaNo').prop('readonly', false).val('');
                } else {
                    $('#notaNo').prop('readonly', true);
                    setAutoNotaNo();
                }
            });

            $('#tanggalNota').change(function() {
                if (!$('#chkManualNo').is(':checked')) {
                    setAutoNotaNo();
                }
                $('#tglTempo').attr('min', $(this).val());
            });

            $('#paymenMethod').change(function() {
                if ($(this).val() === 'tempo') {
                    $('#tglTempoContainer').show();
                    $('#tglTempo').prop('required', true);
                } else {
                    $('#tglTempoContainer').hide();
                    $('#tglTempo').prop('required', false);
                }
            });

            $('#transactionSource').change(function() {
                toggleTransactionSource();
            });

            $('#pekerjaanKonstruksiSelect').change(function() {
                applyPekerjaanToForm($(this).val());
            });

            $('#btnTambahCustomerToko').on('click', function() {
                $('#frmCustomerToko')[0].reset();
                $('#customerTokoError').addClass('d-none').text('');
                $('#modalCustomerToko').modal('show');
            });

            $('#frmCustomerToko').on('submit', function(e) {
                e.preventDefault();

                const btn = $('#btnSubmitCustomerToko');
                btn.prop('disabled', true).text('Menyimpan...');

                $.ajax({
                    url: "{{ route('toko.customers.store') }}",
                    type: 'POST',
                    data: $(this).serialize(),
                    success: function(res) {
                        btn.prop('disabled', false).text('Simpan Customer');

                        if (!res.success) {
                            $('#customerTokoError').removeClass('d-none').text(res.message);
                            return;
                        }

                        setSelectedCustomer(res.data);
                        $('#modalCustomerToko').modal('hide');
                        Swal.fire('Berhasil!', res.message, 'success');
                    },
                    error: function(xhr) {
                        btn.prop('disabled', false).text('Simpan Customer');

                        let msg = xhr.responseJSON?.message || 'Gagal menambahkan customer';
                        if (xhr.responseJSON?.errors) {
                            msg = Object.values(xhr.responseJSON.errors).flat().join('\n');
                        }

                        $('#customerTokoError').removeClass('d-none').text(msg);
                    }
                });
            });

            $('#buktiNota').change(function() {
                const file = this.files[0];
                if (file) {
                    if (file.type.startsWith('image/')) {
                        const reader = new FileReader();
                        reader.onload = function(e) {
                            $('#previewImage').attr('src', e.target.result);
                            $('#buktiPreview').show();
                        }
                        reader.readAsDataURL(file);
                    } else {
                        $('#buktiPreview').hide();
                    }
                } else {
                    $('#buktiPreview').hide();
                }
            });

            $('#idRekening').change(function() {
                let id = $(this).val();
                let selectedOption = $(this).find('option:selected');
                
                if (id) {
                    if (!oldRekening && $('#idNota').val()) {
                        oldRekening = $('#oldRekening').val() || id;
                        $('#oldRekening').val(oldRekening);
                    }
                    
                    let grandTotal = parseNumber($('#grandTotal'));
                    if (grandTotal > 0) {
                        oldGrandTotal = grandTotal;
                        $('#oldGrandTotal').val(oldGrandTotal);
                    }
                    
                    currentSaldo = selectedOption.data('saldo') || 0;
                    updateSaldoDisplay();
                    
                    let url = "{{ route('transaksi.project.rekening.saldo', ['id' => ':id']) }}";
                    url = url.replace(':id', id);
                    
                    $.get(url, function(res) {
                        currentSaldo = res.saldo || 0;
                        updateSaldoDisplay();
                    });
                } else {
                    currentSaldo = 0;
                    updateSaldoDisplay();
                }
            });

            // ============= PREVIEW GAMBAR =============
            $(document).on('click', '.bukti-preview-link', function(e) {
                e.preventDefault();
                let imageUrl = $(this).data('url');
                
                let modalHtml = `
                    <div class="modal fade" id="imagePreviewModal" tabindex="-1">
                        <div class="modal-dialog modal-dialog-centered modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Preview Bukti Nota</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body text-center">
                                    <img src="${imageUrl}" class="img-fluid" style="max-height: 70vh;">
                                </div>
                                <div class="modal-footer">
                                    <a href="${imageUrl}" target="_blank" class="btn btn-primary">
                                        <i class="bi bi-download"></i> Download
                                    </a>
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                                </div>
                            </div>
                        </div>
                    </div>
                `;
                
                $('#imagePreviewModal').remove();
                $('body').append(modalHtml);
                $('#imagePreviewModal').modal('show');
            });

            // ============= SUBMIT FORM =============
            $('#frmNota').submit(function(e) {
                e.preventDefault();
                processFormSubmission(this);
            });

            function processFormSubmission(formElement) {
                let grandTotal = parseNumber($('#grandTotal'));
                if (grandTotal <= 0) {
                    Swal.fire('Peringatan', 'Total transaksi harus lebih dari 0', 'warning');
                    return;
                }

                if ($('#paymenMethod').val() === 'tempo' && !$('#tglTempo').val()) {
                    Swal.fire('Peringatan', 'Tanggal tempo harus diisi untuk payment method tempo', 'warning');
                    return;
                }

                if (isConstructionProject && $('#transactionSource').val() === 'pekerjaan' && !$('#pekerjaanKonstruksiSelect').val()) {
                    Swal.fire('Peringatan', 'Pekerjaan konstruksi harus dipilih', 'warning');
                    return;
                }

                submitFormData(formElement);
            }

            function submitFormData(formElement) {
                let notaId = $('#idNota').val();
                let url = notaId ? "/transaksi/project/" + notaId + "/in" : "{{ route('transaksi.project.store', 'in') }}";
                
                let formData = new FormData(formElement);
                if (notaId) {
                    formData.append('_method', 'PUT');
                }

                let subtotal = parseNumber($('#grandTotal'));
                formData.append('subtotal', subtotal.toFixed(2));

                formData.delete('transactions');
                
                let isValid = true;
                $('#tblDetail tbody tr').each(function(index) {
                    let kodeTransaksi = $(this).find('select[name^="transactions"][name$="[idkodetransaksi]"]').val();
                    let description = $(this).find('input[name^="transactions"][name$="[description]"]').val();
                    let jml = $(this).find('.jml').val() || 1;
                    let nominal = parseNumber($(this).find('.nominal'));
                    
                    if (!kodeTransaksi) {
                        isValid = false;
                        Swal.fire('Error', 'Kode transaksi harus dipilih', 'error');
                        return false;
                    }
                    if (!description) {
                        isValid = false;
                        Swal.fire('Error', 'Deskripsi harus diisi', 'error');
                        return false;
                    }
                    
                    formData.append(`transactions[${index}][idkodetransaksi]`, kodeTransaksi);
                    formData.append(`transactions[${index}][description]`, description);
                    formData.append(`transactions[${index}][jml]`, jml);
                    formData.append(`transactions[${index}][nominal]`, nominal.toFixed(2));
                });
                
                if (!isValid) return;

                $('#btnSubmit').prop('disabled', true);
                $('.submit-text').hide();
                $('.loading-text').show();

                $.ajax({
                    url: url,
                    type: 'POST',
                    data: formData,
                    processData: false,
                    contentType: false,
                    success: function(res) {
                        $('#btnSubmit').prop('disabled', false);
                        $('.submit-text').show();
                        $('.loading-text').hide();
                        
                        if (res.success) {
                            $('#modalNota').modal('hide');
                            Swal.fire('Berhasil!', res.message, 'success').then(() => {
                                if (isConstructionProject) {
                                    window.location.reload();
                                    return;
                                }
                                tbNotas.ajax.reload(null, false);
                            });
                        } else {
                            Swal.fire('Error!', res.message, 'error');
                        }
                    },
                    error: function(xhr) {
                        $('#btnSubmit').prop('disabled', false);
                        $('.submit-text').show();
                        $('.loading-text').hide();
                        
                        let errors = xhr.responseJSON?.errors;
                        let errorMsg = xhr.responseJSON?.message || 'Terjadi kesalahan saat menyimpan data';
                        
                        if (errors) {
                            errorMsg = Object.values(errors).flat().join('\n');
                        }
                        
                        Swal.fire('Error!', errorMsg, 'error');
                        console.error('Submit error:', xhr);
                    }
                });
            }

            // ============= INITIALIZATION =============
            $('#btnTambahNota').click(function() {
                resetForm();
                $('#modalNota').modal('show');
            });

            $('#modalNota').on('shown.bs.modal', function() {
                setTimeout(() => {
                    initAutoNumeric();
                    initializeSelect2();
                    initCustomerSelect();
                }, 300);
            });

            $('#modalNota').on('hidden.bs.modal', function() {
                $('body').removeClass('modal-open');
                $('.modal-backdrop').remove();
            });

            $('#modalViewNota').on('hidden.bs.modal', function() {
                $('body').removeClass('modal-open');
                $('.modal-backdrop').remove();
            });

            // INIT
            setDefaultDate();
            setAutoNotaNo();
            refreshConstructionJobOptions();
            setTimeout(() => {
                initAutoNumeric();
                initializeSelect2();
                initCustomerSelect();
                toggleTransactionSource();
            }, 500);

        });
        </script>
    </x-slot>
</x-app-layout>
