<div id="balanceLedgerOverlay" hidden>
    <div class="balance-ledger-dialog" role="dialog" aria-modal="true" aria-labelledby="balanceLedgerTitle">
        <div class="balance-ledger-header">
            <div>
                <h2 id="balanceLedgerTitle" class="h5 mb-1">
                    <i class="bi bi-journal-text me-2"></i>Ledger Saldo Rekening
                </h2>
                <small class="text-muted">Rincian seluruh mutasi rekening dalam project aktif.</small>
            </div>
            <div class="d-flex align-items-center flex-wrap gap-2">
                <a href="{{ route('dashboard.ledger.export', request()->only(['from', 'to', 'account_id'])) }}"
                   class="btn btn-success btn-sm">
                    <i class="bi bi-download me-1"></i>Download Ledger
                </a>
                <a href="{{ route('dashboard.saldo.export') }}" class="btn btn-outline-success btn-sm">
                    <i class="bi bi-wallet2 me-1"></i>Download Saldo
                </a>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-ledger-close>
                    <i class="bi bi-x-lg me-1"></i>Tutup
                </button>
            </div>
        </div>
        <div class="balance-ledger-body">
            <form method="GET" action="{{ route('dashboard') }}" class="row g-2 align-items-end mb-3">
                <input type="hidden" name="ledger" value="1">
                <div class="col-md-3">
                    <label for="ledger-account" class="form-label">Rekening</label>
                    <select id="ledger-account" name="account_id" class="form-select">
                        <option value="">Semua rekening</option>
                        @foreach($balanceLedgerAccounts as $account)
                            <option value="{{ $account->idrek }}" @selected((string) ($balanceLedgerFilters['account_id'] ?? '') === (string) $account->idrek)>
                                {{ $account->namarek }} ({{ $account->norek }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="ledger-from" class="form-label">Dari tanggal</label>
                    <input id="ledger-from" type="date" name="from" class="form-control"
                           value="{{ $balanceLedgerFilters['from'] ?? '' }}">
                </div>
                <div class="col-md-3">
                    <label for="ledger-to" class="form-label">Sampai tanggal</label>
                    <input id="ledger-to" type="date" name="to" class="form-control"
                           value="{{ $balanceLedgerFilters['to'] ?? '' }}">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-funnel me-1"></i>Filter
                    </button>
                    <a href="{{ route('dashboard') }}" class="btn btn-outline-secondary">Reset</a>
                </div>
            </form>

            @if($balanceLedgerAccounts->isEmpty())
                <div class="alert alert-info mb-0">
                    Tidak ada rekening pada project yang aktif.
                </div>
            @else
                <div class="table-responsive">
                    <table class="table table-striped table-hover table-sm align-middle" id="balanceLedgerTable">
                        <thead class="table-light">
                            <tr>
                                <th class="ledger-date text-nowrap">Tanggal</th>
                                <th class="ledger-account">Rekening</th>
                                <th class="ledger-description">Keterangan</th>
                                <th class="ledger-opening text-end text-nowrap">Saldo Awal</th>
                                <th class="ledger-amount text-end text-nowrap">Masuk</th>
                                <th class="ledger-amount text-end text-nowrap">Keluar</th>
                                <th class="ledger-amount text-end text-nowrap">Saldo Akhir</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($balanceLedger as $entry)
                                <tr>
                                    <td class="ledger-date text-nowrap">
                                        {{ $entry->tanggal ? \Carbon\Carbon::parse($entry->tanggal)->format('d/m/Y') : '-' }}
                                    </td>
                                    <td class="ledger-account">
                                        <div class="fw-semibold">{{ $entry->namarek }}</div>
                                        <small class="text-muted">{{ $entry->norek }}</small>
                                    </td>
                                    <td class="ledger-description text-truncate"
                                        title="{{ $entry->keterangan ?: ($entry->namatransaksi ?: '-') }}">
                                        {{ $entry->keterangan ?: ($entry->namatransaksi ?: '-') }}
                                    </td>
                                    <td class="ledger-opening text-end text-nowrap">{{ number_format((float) $entry->saldo_awal, 0, ',', '.') }}</td>
                                    <td class="ledger-amount text-end text-success text-nowrap">
                                        {{ strtolower((string) $entry->cashflow) === 'in' ? number_format((float) $entry->nominal, 0, ',', '.') : '-' }}
                                    </td>
                                    <td class="ledger-amount text-end text-danger text-nowrap">
                                        {{ strtolower((string) $entry->cashflow) === 'out' ? number_format((float) $entry->nominal, 0, ',', '.') : '-' }}
                                    </td>
                                    <td class="ledger-amount text-end fw-semibold text-nowrap">{{ number_format((float) $entry->saldo_akhir, 0, ',', '.') }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">
                                        Tidak ada mutasi rekening untuk filter yang dipilih.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="mt-3">
                    {{ $balanceLedger->links() }}
                </div>
            @endif
        </div>
    </div>
</div>

<style>
    #balanceLedgerOverlay[hidden] {
        display: none !important;
    }

    #balanceLedgerOverlay {
        position: fixed;
        inset: 0;
        z-index: 2000;
        padding: 1rem;
        overflow: hidden;
        overscroll-behavior: contain;
        background: rgba(0, 0, 0, 0.45);
    }

    .balance-ledger-dialog {
        display: flex;
        flex-direction: column;
        width: 100%;
        max-width: 1440px;
        height: 100%;
        margin: 0 auto;
        overflow: hidden;
        background: #fff;
        border-radius: 0.5rem;
        box-shadow: 0 0.5rem 2rem rgba(0, 0, 0, 0.2);
    }

    .balance-ledger-header {
        display: flex;
        flex-shrink: 0;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        padding: 1rem 1.25rem;
        border-bottom: 1px solid #dee2e6;
    }

    .balance-ledger-body {
        min-height: 0;
        padding: 1.25rem;
        overflow: auto;
    }

    @media (min-width: 1200px) {
        #balanceLedgerTable {
            min-width: 1100px;
        }
    }

    @media (max-width: 1199.98px) {
        #balanceLedgerTable {
            table-layout: fixed;
            width: 100%;
        }

        #balanceLedgerTable .ledger-date {
            width: 10%;
        }

        #balanceLedgerTable .ledger-account {
            width: 16%;
            overflow-wrap: anywhere;
        }

        #balanceLedgerTable .ledger-description {
            width: 25%;
        }

        #balanceLedgerTable .ledger-opening,
        #balanceLedgerTable .ledger-amount {
            width: 12.25%;
        }
    }

    @media (max-width: 991.98px) {
        #balanceLedgerTable .ledger-opening {
            display: none;
        }

        #balanceLedgerTable th,
        #balanceLedgerTable td {
            padding: 0.45rem 0.3rem;
            font-size: 0.8rem;
        }

        #balanceLedgerTable .ledger-date {
            width: 12%;
        }

        #balanceLedgerTable .ledger-account {
            width: 20%;
        }

        #balanceLedgerTable .ledger-description {
            width: 25%;
        }

        #balanceLedgerTable .ledger-amount {
            width: 14.33%;
        }
    }

    @media (max-width: 767.98px) {
        #balanceLedgerTable .ledger-description {
            display: none;
        }

        #balanceLedgerTable .ledger-date {
            width: 18%;
        }

        #balanceLedgerTable .ledger-account {
            width: 28%;
        }

        #balanceLedgerTable .ledger-amount {
            width: 18%;
        }
    }

    @media (max-width: 575.98px) {
        #balanceLedgerOverlay {
            padding: 0;
        }

        .balance-ledger-dialog {
            border-radius: 0;
        }

        .balance-ledger-header,
        .balance-ledger-body {
            padding: 0.75rem;
        }
    }

</style>

<script>
    (function () {
        const overlay = document.getElementById('balanceLedgerOverlay');
        const openButtons = document.querySelectorAll('[data-ledger-open]');

        if (!overlay || openButtons.length === 0) {
            return;
        }

        document.body.appendChild(overlay);

        let lastFocusedElement = null;
        const closeButton = overlay.querySelector('[data-ledger-close]');

        const openLedger = function () {
            lastFocusedElement = document.activeElement;
            overlay.hidden = false;
            closeButton.focus();
        };

        const closeLedger = function () {
            overlay.hidden = true;
            if (lastFocusedElement) {
                lastFocusedElement.focus();
            }
        };

        openButtons.forEach(function (button) {
            button.addEventListener('click', openLedger);
        });
        closeButton.addEventListener('click', closeLedger);
        overlay.addEventListener('click', function (event) {
            if (event.target === overlay) {
                closeLedger();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !overlay.hidden) {
                closeLedger();
            }
        });

        if (@json(request()->boolean('ledger') || request()->hasAny(['from', 'to', 'account_id']))) {
            openLedger();
        }
    })();
</script>
