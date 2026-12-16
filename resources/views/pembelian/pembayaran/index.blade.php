@extends('layouts.app')

@section('title', 'Pembayaran Pembelian')

@php
    $rekapRouteParams = array_filter([
        'startDate' => $startDate,
        'endDate' => $endDate,
        'supplierIds' => $supplierIds,
        'akunBankIds' => $akunBankIds,
    ], fn ($value) => $value !== [] && $value !== null && $value !== '');

    $exportAdditionalHiddenFields = array_merge(
        collect($supplierIds)
            ->map(fn ($id) => ['name' => 'supplierIds[]', 'value' => $id])
            ->all(),
        collect($akunBankIds)
            ->map(fn ($id) => ['name' => 'akunBankIds[]', 'value' => $id])
            ->all(),
    );
@endphp

@section('content')
    <div class="row mb-3">
        <div class="col">
            <div class="d-flex align-items-center gap-3 fs-3">
                <a href="{{ route('home') }}" class="text-dark">
                    <i class="bi bi-arrow-left"></i>
                </a>
                <span class="fw-bold">Pembayaran Pembelian</span>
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
                                <form method="get" action="{{ route('pembelian.pembayaran.index') }}" id="pembayaranFilterForm">
                                    <div class="row g-3">
                                        <div class="col-md-3">
                                            <label class="form-label" for="startDateInput">Dari tanggal</label>
                                            <input type="date" id="startDateInput" name="startDate" class="form-control" value="{{ $startDate }}">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label" for="endDateInput">Sampai tanggal</label>
                                            <input type="date" id="endDateInput" name="endDate" class="form-control" value="{{ $endDate }}">
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label" for="supplierFilterSelect">Supplier</label>
                                            <select
                                                name="supplierIds[]"
                                                id="supplierFilterSelect"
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
                                            <label class="form-label" for="akunBankFilterSelect">Akun Bank</label>
                                            <select
                                                name="akunBankIds[]"
                                                id="akunBankFilterSelect"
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
                                        <div class="col-12 d-flex align-items-center justify-content-between gap-2 flex-wrap">
                                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                                <a
                                                    href="{{ route('pembelian.pembayaran.rekap', $rekapRouteParams) }}"
                                                    id="btnRekapPembayaran"
                                                    class="btn btn-outline-primary text-nowrap"
                                                >
                                                    <i class="bi bi-list-nested me-1"></i>Rekap Pembayaran
                                                </a>
                                            </div>
                                            <div class="d-flex align-items-center justify-content-end gap-2 flex-wrap">
                                                <a href="{{ route('pembelian.pembayaran.index') }}" class="btn btn-light">Reset</a>
                                                <button type="submit" class="btn btn-primary">
                                                    <i class="bi bi-funnel me-1"></i>Filter
                                                </button>
                                                <button type="button" class="btn btn-outline-success text-nowrap" data-bs-toggle="modal" data-bs-target="#exportCsvModal">
                                                    <i class="bi bi-filetype-csv me-1"></i>Export CSV
                                                </button>
                                                <a href="{{ route('pembelian.pembayaran.create') }}" class="btn btn-success fw-bold text-nowrap">
                                                    <i class="bi bi-plus-circle-fill me-1"></i>Tambah
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        </div>

                        <div class="card border-light shadow-sm">
                            <div class="card-body">
                                <div class="table-responsive">
                                    <table class="table table-sm table-hover table-bordered" id="datatable">
                                        <thead class="table-light">
                                            <tr>
                                                <th class="text-center align-middle" style="min-width: 140px;">Nomor</th>
                                                <th class="text-center align-middle" style="min-width: 140px;">Tanggal</th>
                                                <th class="text-center align-middle" style="min-width: 180px;">Supplier</th>
                                                <th class="text-center align-middle" style="min-width: 180px;">Akun Bank</th>
                                                <th class="text-center align-middle" style="min-width: 180px;">Jumlah Pembayaran</th>
                                                <th class="text-center align-middle" style="min-width: 180px;">Potongan Admin</th>
                                                <th class="text-center align-middle" style="min-width: 220px;">Keterangan</th>
                                                <th class="text-center align-middle" style="min-width: 120px;">Aksi</th>
                                            </tr>
                                        </thead>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @include('partials.export-csv-modal', [
        'exportRoute' => route('pembelian.pembayaran.export-csv'),
        'exportTitle' => 'Pembayaran Pembelian',
        'startDate' => $startDate,
        'endDate' => $endDate,
        'additionalHiddenFields' => $exportAdditionalHiddenFields,
    ])
@endsection

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const rekapBtn = document.getElementById('btnRekapPembayaran');
            const filterForm = document.getElementById('pembayaranFilterForm');

            if (rekapBtn && filterForm) {
                rekapBtn.addEventListener('click', function (event) {
                    event.preventDefault();
                    const params = new URLSearchParams();
                    const startDate = filterForm.querySelector('[name="startDate"]')?.value || '';
                    const endDate = filterForm.querySelector('[name="endDate"]')?.value || '';

                    if (startDate) params.set('startDate', startDate);
                    if (endDate) params.set('endDate', endDate);

                    Array.from(filterForm.querySelectorAll('#supplierFilterSelect option:checked'))
                        .forEach((opt) => params.append('supplierIds[]', opt.value));

                    Array.from(filterForm.querySelectorAll('#akunBankFilterSelect option:checked'))
                        .forEach((opt) => params.append('akunBankIds[]', opt.value));

                    const baseUrl = '{{ route('pembelian.pembayaran.rekap') }}';
                    const queryString = params.toString();
                    window.location.href = queryString ? `${baseUrl}?${queryString}` : baseUrl;
                });
            }

            if (!(window.jQuery && window.jQuery.fn.DataTable)) {
                return;
            }

            window.jQuery('#datatable').DataTable({
                processing: true,
                serverSide: true,
                autoWidth: false,
                scrollX: true,
                scrollCollapse: true,
                dom: 'frltip',
                lengthMenu: [
                    [10, 50, 1000, -1],
                    [10, 50, 1000, 'All']
                ],
                pageLength: 10,
                order: [[1, 'desc']],
                ajax: {
                    url: '{{ route('pembelian.pembayaran.load-data') }}',
                    type: 'GET',
                    data: function (d) {
                        d.startDate = '{{ $startDate }}';
                        d.endDate = '{{ $endDate }}';
                        d.supplierIds = @json($supplierIds);
                        d.akunBankIds = @json($akunBankIds);
                    }
                },
                columns: [
                    {
                        data: 'nomer_pembayaran',
                        name: 'nomer_pembayaran',
                        render: function (data, type, row) {
                            if (type === 'display') {
                                return `<a href="${row.nomer_link}" class="text-decoration-none">${data}</a>`;
                            }
                            return data;
                        }
                    },
                    {
                        data: 'tanggal',
                        name: 'tanggal'
                    },
                    {
                        data: 'supplier_display',
                        name: 'supplier.nama_supplier'
                    },
                    {
                        data: 'akun_bank_display',
                        name: 'akunBank.nama'
                    },
                    {
                        data: 'total_bayar_display',
                        name: 'total_bayar',
                        className: 'text-end'
                    },
                    {
                        data: 'potongan_admin_display',
                        name: 'potongan_admin',
                        className: 'text-end'
                    },
                    {
                        data: 'keterangan',
                        name: 'keterangan',
                        orderable: false
                    },
                    {
                        data: 'print_link',
                        name: 'aksi',
                        className: 'text-center',
                        orderable: false,
                        searchable: false,
                        render: function (data) {
                            return `<a href="${data}" target="_blank" class="btn btn-sm btn-primary"><i class="bi bi-printer-fill"></i> Print</a>`;
                        }
                    }
                ]
            });
        });
    </script>
@endpush
