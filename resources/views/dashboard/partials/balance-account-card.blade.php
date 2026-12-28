<div class="card h-100">
    <div class="card-header d-flex flex-column align-items-start">
        <h5 class="card-title mb-2 text-nowrap" style="font-size: .9rem;">
            <i class="bi bi-credit-card me-2"></i>Detail Saldo Rekening
        </h5>
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-primary">{{ $saldoRekening['jumlah_rekening'] }} rekening</span>
            <button class="btn btn-outline-primary btn-sm" type="button" data-ledger-open>
                <i class="bi bi-journal-text me-1"></i>Ledger
            </button>
        </div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive" style="max-height: 300px;">
            <table class="table table-hover table-sm mb-0">
                <thead class="sticky-top bg-light">
                    <tr>
                        <th>Rekening</th>
                        <th class="text-end">Saldo</th>
                        <th class="text-center">Type</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($saldoRekening['rekenings'] as $rekening)
                        <tr>
                            <td>
                                <div class="fw-semibold">{{ Str::limit($rekening['nama'], 20) }}</div>
                                <small class="text-muted">{{ $rekening['norek'] }}</small>
                            </td>
                            <td class="text-end">
                                <span class="fw-bold {{ $rekening['saldo_raw'] >= 0 ? 'text-success' : 'text-danger' }}">
                                    Rp {{ $rekening['saldo'] }}
                                </span>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-{{ $rekening['type_badge'] }}-subtle text-{{ $rekening['type_badge'] }}">
                                    {{ $rekening['type_label'] }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="sticky-bottom bg-light">
                    <tr>
                        <td class="fw-bold">Total Saldo</td>
                        <td class="text-end fw-bold {{ $saldoRekening['total_saldo_raw'] >= 0 ? 'text-success' : 'text-danger' }}">
                            Rp {{ $saldoRekening['total_saldo'] }}
                        </td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        @include('dashboard.partials.balance-ledger')
    </div>
</div>
