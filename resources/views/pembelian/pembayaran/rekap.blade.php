@extends('layouts.app')

@section('title', 'Rekap Pembayaran Pembelian')

@php
    $baseFilterParams = array_filter([
        'startDate' => $startDate,
        'endDate' => $endDate,
        'supplierIds' => $supplierIds,
        'akunBankIds' => $akunBankIds,
    ], fn ($value) => $value !== [] && $value !== null && $value !== '');

    $bulkQueryParams = array_filter([
        'startDate' => $startDate,
        'endDate' => $endDate,
        'supplierIds' => $supplierIds,
        'akunBankIds' => $akunBankIds,
        'search' => $search,
    ], fn ($value) => $value !== [] && $value !== null && $value !== '');
@endphp

@section('content')
    <div class="row mb-3">
        <div class="col">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div class="d-flex align-items-center gap-3 fs-3">
                    <a href="{{ route('pembelian.pembayaran.index', $baseFilterParams) }}" class="text-dark" title="Kembali ke Pembayaran Pembelian">
                        <i class="bi bi-arrow-left"></i>
                    </a>
                    <span class="fw-bold">Rekap Pembayaran Pembelian</span>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col">
            <div class="card border-muhammadiyah mb-2">
                <div class="card-body">
                    @include('partials.flash-message')
                    @include('partials.validation-errors')

                    <div class="d-flex flex-column gap-3">
                        <div class="card border-light shadow-sm">
                            <div class="card-body">
                                <form method="get" action="{{ route('pembelian.pembayaran.rekap') }}" id="rekapFilterForm">
                                    <div class="row g-3">
                                        <div class="col-md-3">
                                            <label class="form-label" for="rekapStartDate">Dari tanggal</label>
                                            <input type="date" id="rekapStartDate" name="startDate" class="form-control" value="{{ $startDate }}" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label" for="rekapEndDate">Sampai tanggal</label>
                                            <input type="date" id="rekapEndDate" name="endDate" class="form-control" value="{{ $endDate }}" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label" for="rekapSupplierSelect">Supplier</label>
                                            <select
                                                name="supplierIds[]"
                                                id="rekapSupplierSelect"
                                                class="form-select select2"
                                                multiple
                                                data-placeholder="Semua supplier"
                                            >
                                                @foreach ($supplierOptions as $supplier)
                                                    <option value="{{ $supplier->id }}" @selected(in_array((int) $supplier->id, $supplierIds, true))>
                                                        {{ trim(($supplier->kode_supplier ?? '').' - '.($supplier->nama_supplier ?? ''), ' -') }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label" for="rekapAkunBankSelect">Akun Bank</label>
                                            <select
                                                name="akunBankIds[]"
                                                id="rekapAkunBankSelect"
                                                class="form-select select2"
                                                multiple
                                                data-placeholder="Semua akun bank"
                                            >
                                                @foreach ($akunBankOptions as $coa)
                                                    <option value="{{ $coa->id }}" @selected(in_array((int) $coa->id, $akunBankIds, true))>
                                                        {{ trim(($coa->kode ?? '').' - '.($coa->nama ?? ''), ' -') }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label" for="rekapSearchInput">Pencarian</label>
                                            <div class="input-group">
                                                <span class="input-group-text bg-white"><i class="bi bi-search text-muted"></i></span>
                                                <input
                                                    type="search"
                                                    id="rekapSearchInput"
                                                    name="search"
                                                    class="form-control"
                                                    value="{{ $search }}"
                                                    placeholder="Cari nomor pembayaran, keterangan, atau no. faktur..."
                                                >
                                            </div>
                                        </div>
                                        <div class="col-md-6 d-flex align-items-end justify-content-end gap-2 flex-wrap">
                                            <a href="{{ route('pembelian.pembayaran.rekap') }}" class="btn btn-light">Reset</a>
                                            <button type="submit" class="btn btn-primary">
                                                <i class="bi bi-funnel me-1"></i>Filter
                                            </button>
                                            <a
                                                href="{{ route('pembelian.pembayaran.rekap.export-excel', $baseFilterParams) }}"
                                                id="btnExportExcel"
                                                class="btn btn-success text-nowrap"
                                            >
                                                <i class="bi bi-file-earmark-excel me-1"></i>Export Excel
                                            </a>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="card border-light shadow-sm">
                            <div class="card-body">
                                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle px-3 py-2">
                                            Menampilkan {{ $items->count() }} pembayaran
                                        </span>
                                        @if ($search !== '')
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2">
                                                Kata kunci: "{{ $search }}"
                                            </span>
                                        @endif
                                    </div>
                                    @if ($items->isNotEmpty())
                                        <div class="btn-group btn-group-sm" role="group" aria-label="Kontrol accordion">
                                            <button type="button" id="btnExpandAll" class="btn btn-outline-success">
                                                <i class="bi bi-arrows-expand me-1"></i>Expand All
                                            </button>
                                            <button type="button" id="btnCollapseAll" class="btn btn-outline-secondary">
                                                <i class="bi bi-arrows-collapse me-1"></i>Collapse All
                                            </button>
                                        </div>
                                    @endif
                                </div>

                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered mb-0 rekap-accordion-table" id="rekapAccordionTable">
                                        <thead>
                                            <tr class="rekap-header-row">
                                                <th class="text-center align-middle rekap-col-toggle"></th>
                                                <th class="align-middle" style="min-width: 170px;">Nomor</th>
                                                <th class="align-middle" style="min-width: 115px;">Tanggal</th>
                                                <th class="align-middle" style="min-width: 210px;">Supplier</th>
                                                <th class="align-middle" style="min-width: 220px;">Akun Bank</th>
                                                <th class="text-end align-middle" style="min-width: 175px;">Jumlah Pembayaran</th>
                                                <th class="align-middle" style="min-width: 240px;">Keterangan</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @forelse ($items as $item)
                                                @php
                                                    $supplierDisplay = trim(($item->supplier?->kode_supplier ?? '').' - '.($item->supplier?->nama_supplier ?? ''), ' -');
                                                    $akunBankDisplay = trim(($item->akunBank?->kode ?? '').' - '.($item->akunBank?->nama ?? ''), ' -');
                                                    $rincianUrl = route('pembelian.pembayaran.rekap.rincian', $item);
                                                    $nominalBank = $item->nominalBankKeluar();
                                                    $nominalBankDisplay = $nominalBank < 0
                                                        ? '('.number_format(abs($nominalBank), 2, ',', '.').')'
                                                        : number_format($nominalBank, 2, ',', '.');
                                                @endphp
                                                <tr
                                                    class="rekap-parent-row"
                                                    data-id="{{ $item->id }}"
                                                    data-rincian-url="{{ $rincianUrl }}"
                                                >
                                                    <td class="text-center align-middle">
                                                        <button
                                                            type="button"
                                                            class="btn btn-sm rekap-toggle-btn"
                                                            data-id="{{ $item->id }}"
                                                            aria-expanded="false"
                                                            aria-label="Tampilkan rincian {{ $item->nomer_pembayaran }}"
                                                            title="Tampilkan / sembunyikan rincian ({{ $item->rincian_count }} faktur)"
                                                        >
                                                            <i class="bi bi-plus-square"></i>
                                                        </button>
                                                    </td>
                                                    <td class="align-middle text-nowrap fw-semibold">
                                                        @if ($canUpdatePembayaran)
                                                            <a
                                                                href="{{ route('pembelian.pembayaran.edit', $item) }}"
                                                                target="_blank"
                                                                rel="noopener noreferrer"
                                                                class="rekap-doc-link"
                                                            >
                                                                {{ $item->nomer_pembayaran }}
                                                            </a>
                                                        @else
                                                            {{ $item->nomer_pembayaran }}
                                                        @endif
                                                    </td>
                                                    <td class="align-middle text-nowrap">{{ optional($item->tanggal)->format('Y-m-d') }}</td>
                                                    <td class="align-middle">{{ $supplierDisplay !== '' ? $supplierDisplay : '-' }}</td>
                                                    <td class="align-middle">{{ $akunBankDisplay !== '' ? $akunBankDisplay : '-' }}</td>
                                                    <td class="align-middle text-end text-nowrap fw-semibold">
                                                        {{ $nominalBankDisplay }}
                                                    </td>
                                                    <td class="align-middle">{{ $item->keterangan }}</td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="7" class="text-center text-muted py-5">
                                                        <i class="bi bi-inbox fs-2 d-block mb-2"></i>
                                                        <div class="fw-semibold">Tidak ada data pembayaran pembelian sesuai filter.</div>
                                                        <div class="small">Coba ubah rentang tanggal, supplier, akun bank, atau kata kunci pencarian.</div>
                                                    </td>
                                                </tr>
                                            @endforelse
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .rekap-accordion-table {
            border-color: #e2e8f0;
            font-size: 0.875rem;
        }

        .rekap-accordion-table th,
        .rekap-accordion-table td {
            border-color: #e2e8f0;
            padding: 0.5rem 0.65rem;
        }

        .rekap-accordion-table td.text-end {
            font-variant-numeric: tabular-nums;
        }

        .rekap-col-toggle {
            width: 44px;
            min-width: 44px;
        }

        .rekap-header-row th {
            background-color: #f8fafc !important;
            color: #334155 !important;
            font-weight: 700;
            border-bottom: 2px solid #cbd5e1 !important;
        }

        .rekap-parent-row td {
            background-color: #ffffff !important;
            color: #0f172a;
            transition: background-color 0.15s ease;
        }

        .rekap-parent-row:hover td {
            background-color: #f8fafc !important;
        }

        .rekap-parent-row.is-expanded td {
            background-color: #f0fdf4 !important;
            font-weight: 600;
        }

        .rekap-parent-row.is-expanded td:first-child {
            border-left: 3px solid #10b981 !important;
        }

        .rekap-toggle-btn {
            padding: 0;
            line-height: 1;
            border: 0;
            background: transparent;
            color: #059669;
            font-size: 1.05rem;
        }

        .rekap-toggle-btn:hover,
        .rekap-toggle-btn:focus {
            color: #047857;
            box-shadow: none;
        }

        .rekap-doc-link {
            color: #047857;
            text-decoration: none;
            font-weight: 600;
        }

        .rekap-doc-link:hover {
            text-decoration: underline;
            color: #065f46;
        }

        .rekap-sub-header-row td {
            background-color: #f1f5f9 !important;
            color: #475569 !important;
            font-weight: 600;
            font-size: 0.8125rem;
            border-bottom: 1px solid #cbd5e1 !important;
        }

        .rekap-detail-row td {
            background-color: #ffffff !important;
            color: #334155;
        }

        .rekap-detail-row:nth-of-type(even) td {
            background-color: #fafbfd !important;
        }

        .rekap-detail-row.rekap-detail-matched td {
            background-color: #fef9c3 !important;
        }

        .rekap-potongan-row td {
            background-color: #fffbeb !important;
            color: #92400e;
            font-style: italic;
        }

        .rekap-total-row td {
            background-color: #ecfdf5 !important;
            color: #065f46 !important;
            font-weight: 700;
            border-top: 1px solid #a7f3d0 !important;
        }

        .rekap-child-gutter {
            background-color: #f8fafc !important;
            border-left: 3px solid #cbd5e1 !important;
        }

        .rekap-search-mark {
            background-color: #fde047;
            color: #1f2937;
            padding: 0 2px;
            border-radius: 2px;
        }
    </style>
@endpush

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const table = document.getElementById('rekapAccordionTable');
            const filterForm = document.getElementById('rekapFilterForm');
            const exportExcelBtn = document.getElementById('btnExportExcel');
            const expandAllBtn = document.getElementById('btnExpandAll');
            const collapseAllBtn = document.getElementById('btnCollapseAll');

            const searchKeyword = @json($search);
            const autoExpandIds = @json($autoExpandIds);
            const bulkUrl = @json(route('pembelian.pembayaran.rekap.rincian-bulk', $bulkQueryParams));
            const exportExcelBaseUrl = @json(route('pembelian.pembayaran.rekap.export-excel'));

            const rincianCache = new Map();
            const loadingIds = new Set();

            if (exportExcelBtn && filterForm) {
                exportExcelBtn.addEventListener('click', function (event) {
                    event.preventDefault();
                    const params = new URLSearchParams();
                    const startDate = filterForm.querySelector('[name="startDate"]')?.value || '';
                    const endDate = filterForm.querySelector('[name="endDate"]')?.value || '';

                    if (!startDate || !endDate) {
                        filterForm.reportValidity();
                        return;
                    }

                    params.set('startDate', startDate);
                    params.set('endDate', endDate);

                    Array.from(filterForm.querySelectorAll('#rekapSupplierSelect option:checked'))
                        .forEach((opt) => params.append('supplierIds[]', opt.value));

                    Array.from(filterForm.querySelectorAll('#rekapAkunBankSelect option:checked'))
                        .forEach((opt) => params.append('akunBankIds[]', opt.value));

                    window.location.href = `${exportExcelBaseUrl}?${params.toString()}`;
                });
            }

            if (!table) {
                return;
            }

            function escapeHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#039;');
            }

            function escapeRegExp(value) {
                return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            }

            function highlightMatch(text, keyword) {
                const raw = String(text ?? '');
                if (!keyword) {
                    return escapeHtml(raw);
                }
                const regex = new RegExp(`(${escapeRegExp(keyword)})`, 'gi');
                return raw.split(regex).map((part, index) => (
                    index % 2 === 1
                        ? `<mark class="rekap-search-mark">${escapeHtml(part)}</mark>`
                        : escapeHtml(part)
                )).join('');
            }

            function detailMatchesKeyword(item, keyword) {
                if (!keyword) {
                    return false;
                }
                const needle = keyword.toLowerCase();
                return String(item.nomer_faktur || '').toLowerCase().includes(needle);
            }

            function getParentRow(id) {
                return table.querySelector(`tr.rekap-parent-row[data-id="${id}"]`);
            }

            function removeChildRows(id) {
                table.querySelectorAll(`tr.rekap-child-row[data-parent-id="${id}"]`).forEach((row) => row.remove());
            }

            function setToggleState(id, expanded, loading = false) {
                const parentRow = getParentRow(id);
                if (parentRow) {
                    parentRow.classList.toggle('is-expanded', expanded);
                }

                const btn = table.querySelector(`.rekap-toggle-btn[data-id="${id}"]`);
                if (!btn) {
                    return;
                }
                btn.setAttribute('aria-expanded', expanded ? 'true' : 'false');
                if (loading) {
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>';
                } else if (expanded) {
                    btn.innerHTML = '<i class="bi bi-dash-square"></i>';
                } else {
                    btn.innerHTML = '<i class="bi bi-plus-square"></i>';
                }
            }

            function insertChildHtmlAfterParent(parentRow, html) {
                parentRow.insertAdjacentHTML('afterend', html);
            }

            function buildDetailRowsHtml(id, payload) {
                const rows = [];

                rows.push(`
                    <tr class="rekap-child-row rekap-sub-header-row" data-parent-id="${id}">
                        <td class="rekap-child-gutter"></td>
                        <td>No. Faktur</td>
                        <td>Tanggal</td>
                        <td></td>
                        <td></td>
                        <td class="text-end">Rincian Pembayaran</td>
                        <td></td>
                    </tr>
                `);

                if (!payload.items || payload.items.length === 0) {
                    rows.push(`
                        <tr class="rekap-child-row rekap-detail-row" data-parent-id="${id}">
                            <td class="rekap-child-gutter"></td>
                            <td colspan="5" class="text-center text-muted fst-italic">Tidak ada rincian faktur.</td>
                            <td></td>
                        </tr>
                    `);
                } else {
                    payload.items.forEach((item) => {
                        const matched = detailMatchesKeyword(item, searchKeyword);
                        const nomerFakturHtml = highlightMatch(item.nomer_faktur, searchKeyword);
                        const nomerFakturCell = item.faktur_link
                            ? `<a href="${escapeHtml(item.faktur_link)}" target="_blank" rel="noopener noreferrer" class="text-decoration-none fw-medium">${nomerFakturHtml}</a>`
                            : nomerFakturHtml;

                        rows.push(`
                            <tr class="rekap-child-row rekap-detail-row ${matched ? 'rekap-detail-matched' : ''}" data-parent-id="${id}">
                                <td class="rekap-child-gutter"></td>
                                <td class="text-nowrap">${nomerFakturCell}</td>
                                <td class="text-nowrap">${escapeHtml(item.tanggal_faktur)}</td>
                                <td></td>
                                <td></td>
                                <td class="text-end text-nowrap">${escapeHtml(item.nominal_bayar_display)}</td>
                                <td></td>
                            </tr>
                        `);
                    });
                }

                if (payload.has_potongan_admin) {
                    const potonganLabel = payload.akun_potongan_admin_display
                        ? `Potongan Admin (${payload.akun_potongan_admin_display})`
                        : 'Potongan Admin';

                    rows.push(`
                        <tr class="rekap-child-row rekap-potongan-row" data-parent-id="${id}">
                            <td class="rekap-child-gutter"></td>
                            <td></td>
                            <td></td>
                            <td></td>
                            <td>${escapeHtml(potonganLabel)}</td>
                            <td class="text-end text-nowrap">${escapeHtml(payload.potongan_admin_display)}</td>
                            <td></td>
                        </tr>
                    `);
                }

                rows.push(`
                    <tr class="rekap-child-row rekap-total-row" data-parent-id="${id}">
                        <td class="rekap-child-gutter"></td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td class="text-end">Total</td>
                        <td class="text-end text-nowrap">${escapeHtml(payload.total_display)}</td>
                        <td></td>
                    </tr>
                `);

                return rows.join('');
            }

            function renderExpanded(id, payload) {
                const parentRow = getParentRow(id);
                if (!parentRow) {
                    return;
                }
                removeChildRows(id);
                insertChildHtmlAfterParent(parentRow, buildDetailRowsHtml(id, payload));
                setToggleState(id, true, false);
            }

            function collapseRow(id) {
                removeChildRows(id);
                setToggleState(id, false, false);
            }

            async function expandRow(id) {
                const parentRow = getParentRow(id);
                if (!parentRow || loadingIds.has(id)) {
                    return;
                }

                if (rincianCache.has(id)) {
                    renderExpanded(id, rincianCache.get(id));
                    return;
                }

                loadingIds.add(id);
                setToggleState(id, true, true);
                removeChildRows(id);
                insertChildHtmlAfterParent(parentRow, `
                    <tr class="rekap-child-row rekap-detail-row" data-parent-id="${id}">
                        <td class="rekap-child-gutter"></td>
                        <td colspan="6" class="text-muted py-2">
                            <span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>
                            Memuat rincian pembayaran...
                        </td>
                    </tr>
                `);

                try {
                    const response = await fetch(parentRow.dataset.rincianUrl, {
                        headers: {
                            'Accept': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });

                    if (!response.ok) {
                        throw new Error(`HTTP ${response.status}`);
                    }

                    const json = await response.json();
                    rincianCache.set(id, json.data);
                    renderExpanded(id, json.data);
                } catch (error) {
                    removeChildRows(id);
                    insertChildHtmlAfterParent(parentRow, `
                        <tr class="rekap-child-row rekap-detail-row" data-parent-id="${id}">
                            <td class="rekap-child-gutter"></td>
                            <td colspan="6" class="text-danger py-2">
                                Gagal memuat rincian pembayaran.
                                <button type="button" class="btn btn-link btn-sm p-0 ms-2 rekap-retry-btn" data-id="${id}">Coba lagi</button>
                            </td>
                        </tr>
                    `);
                    setToggleState(id, true, false);
                } finally {
                    loadingIds.delete(id);
                }
            }

            async function ensureBulkLoaded() {
                const parentRows = Array.from(table.querySelectorAll('tr.rekap-parent-row'));
                const allCached = parentRows.every((row) => rincianCache.has(Number(row.dataset.id)));
                if (allCached) {
                    return true;
                }

                const response = await fetch(bulkUrl, {
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const json = await response.json();
                const map = json.data || {};
                Object.keys(map).forEach((key) => {
                    rincianCache.set(Number(key), map[key]);
                });

                return true;
            }

            table.addEventListener('click', function (event) {
                const retryBtn = event.target.closest('.rekap-retry-btn');
                if (retryBtn) {
                    const id = Number(retryBtn.dataset.id);
                    rincianCache.delete(id);
                    expandRow(id);
                    return;
                }

                const toggleBtn = event.target.closest('.rekap-toggle-btn');
                if (toggleBtn) {
                    const id = Number(toggleBtn.dataset.id);
                    const isExpanded = toggleBtn.getAttribute('aria-expanded') === 'true';
                    if (isExpanded) {
                        collapseRow(id);
                    } else {
                        expandRow(id);
                    }
                }
            });

            if (expandAllBtn) {
                expandAllBtn.addEventListener('click', async function () {
                    const originalHtml = expandAllBtn.innerHTML;
                    expandAllBtn.disabled = true;
                    expandAllBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Memuat...';

                    try {
                        await ensureBulkLoaded();
                        table.querySelectorAll('tr.rekap-parent-row').forEach((row) => {
                            const id = Number(row.dataset.id);
                            if (rincianCache.has(id)) {
                                renderExpanded(id, rincianCache.get(id));
                            }
                        });
                    } catch (error) {
                        window.alert('Gagal memuat semua rincian. Silakan coba lagi.');
                    } finally {
                        expandAllBtn.disabled = false;
                        expandAllBtn.innerHTML = originalHtml;
                    }
                });
            }

            if (collapseAllBtn) {
                collapseAllBtn.addEventListener('click', function () {
                    table.querySelectorAll('tr.rekap-parent-row').forEach((row) => {
                        collapseRow(Number(row.dataset.id));
                    });
                });
            }

            if (Array.isArray(autoExpandIds) && autoExpandIds.length > 0) {
                ensureBulkLoaded()
                    .then(() => {
                        autoExpandIds.forEach((rawId) => {
                            const id = Number(rawId);
                            if (rincianCache.has(id)) {
                                renderExpanded(id, rincianCache.get(id));
                            }
                        });
                    })
                    .catch(() => {
                        // Fallback: pengguna tetap dapat membuka manual tiap baris.
                    });
            }
        });
    </script>
@endpush
