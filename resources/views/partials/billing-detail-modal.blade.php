<style>
    #billingDetailModal .billing-num {
        font-variant-numeric: tabular-nums;
    }

    #billingDetailModal .billing-info-table th {
        width: 18%;
        font-size: 0.8125rem;
        color: #6c757d;
        font-weight: 600;
    }

    #billingDetailModal .billing-info-table td {
        width: 32%;
        font-size: 0.875rem;
    }

    #billingDetailModal .billing-tagihan-table thead th {
        font-size: 0.78rem;
        font-weight: 600;
        color: #495057;
        white-space: nowrap;
    }

    #billingDetailModal .billing-tagihan-table tbody td {
        font-size: 0.84rem;
    }
</style>

<div class="modal fade" id="billingDetailModal" tabindex="-1" aria-labelledby="billingDetailModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-light py-3">
                <h5 class="modal-title fw-bold mb-0" id="billingDetailModalLabel">Detail Data Billing</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body p-3 p-md-4">
                <div class="table-responsive rounded-3 border">
                    <table class="table table-sm table-bordered align-middle mb-0 billing-info-table">
                        <tbody id="billingDetailBody"></tbody>
                    </table>
                </div>

                <div id="billingAccountDetailSection" class="mt-4" hidden>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <h6 id="billingAccountDetailTitle" class="fw-bold mb-0">
                            <span id="billingAccountDetailTitleText">Rincian Akun Billing</span>
                        </h6>
                        <span id="billingTagihanMetaBadge" class="badge rounded-pill text-bg-light border text-secondary fw-medium px-3 py-2" hidden></span>
                    </div>
                    @if ($showReceivableAccount ?? false)
                    <div class="table-responsive rounded-3 border mb-3">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <tbody>
                                <tr>
                                    <th class="bg-light text-muted small fw-semibold" style="width: 35%;">Akun Piutang</th>
                                    <td id="billingReceivableAccount">-</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    @endif
                    <div id="billingAccountDetailLoading" class="rounded-3 border bg-light px-3 py-5 text-center" role="status" aria-live="polite">
                        <div class="spinner-border text-success" style="width: 2.75rem; height: 2.75rem;" aria-hidden="true"></div>
                        <div class="mt-3 fw-semibold text-dark">Memuat rincian billing...</div>
                        <div class="mt-1 small text-muted">Mohon tunggu, data sedang diproses.</div>
                    </div>
                    <div id="billingAccountDetailError" class="alert alert-warning mb-0" hidden></div>
                    <div id="billingKunjunganSummary" class="rounded-3 border bg-light px-3 py-2 mb-3" hidden>
                        <div id="billingKunjunganSummaryBody" class="row row-cols-2 row-cols-md-4 g-2"></div>
                    </div>
                    <div id="billingTagihanContainer" hidden>
                        <div id="billingTagihanList" class="d-flex flex-column gap-3"></div>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 rounded-3 border border-success-subtle bg-success-subtle px-3 py-2 mt-3">
                            <span class="fw-semibold text-dark">Total Tagihan Kunjungan</span>
                            <span id="billingTagihanGrandTotal" class="fs-5 fw-bold text-success billing-num">Rp 0</span>
                        </div>
                    </div>
                    <div id="billingAccountDetailTable" class="table-responsive" hidden>
                        <table class="table table-sm table-striped table-bordered mb-2">
                            <thead>
                                <tr>
                                    <th>Kode Akun</th>
                                    <th>Job</th>
                                    <th class="text-end">Biaya</th>
                                    <th class="text-end">Jumlah</th>
                                    <th class="text-end">Subtotal</th>
                                </tr>
                            </thead>
                            <tbody id="billingAccountDetailBody"></tbody>
                        </table>
                        <div class="text-end fw-bold">
                            Total Rincian: <span id="billingAccountDetailTotal">Rp 0</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<script>
    (() => {
        let activeRequest = null;
        let requestSequence = 0;

        const formatNumber = (value) => Number(value).toLocaleString('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        });

        const formatCurrency = (value) => (
            value === null || value === undefined || value === ''
                ? '-'
                : `Rp ${formatNumber(value)}`
        );

        const createBadge = (text, classes) => {
            const badge = document.createElement('span');
            badge.className = `badge ${classes}`;
            badge.textContent = text;
            return badge;
        };

        const createAccountCellContent = (item) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'd-flex flex-wrap align-items-center gap-1';

            const nomor = item.akunNomor !== null && item.akunNomor !== undefined ? String(item.akunNomor).trim() : '';
            const nama = item.akunNama !== null && item.akunNama !== undefined ? String(item.akunNama).trim() : '';

            if (nomor !== '') {
                wrapper.appendChild(createBadge(nomor, 'text-bg-light border font-monospace text-dark'));
            }

            const nameSpan = document.createElement('span');
            nameSpan.textContent = nama !== '' ? nama : (nomor !== '' ? '' : '-');
            if (nameSpan.textContent !== '') {
                wrapper.appendChild(nameSpan);
            }

            return wrapper;
        };

        const renderAccountRows = (rows) => {
            const body = document.getElementById('billingAccountDetailBody');
            body.replaceChildren();

            rows.forEach((item) => {
                const row = document.createElement('tr');
                const values = [
                    item.akun || '-',
                    item.job || '-',
                    formatCurrency(item.biaya),
                    item.jumlah === null ? '-' : formatNumber(item.jumlah),
                    formatCurrency(item.subtotal),
                ];

                values.forEach((value, index) => {
                    const cell = document.createElement('td');
                    cell.textContent = value;
                    cell.classList.toggle('text-end', index >= 2);
                    if (index >= 2) {
                        cell.classList.add('billing-num');
                    }
                    row.appendChild(cell);
                });

                body.appendChild(row);
            });
        };

        const renderKunjunganSummary = (kunjungan) => {
            const summary = document.getElementById('billingKunjunganSummary');
            const body = document.getElementById('billingKunjunganSummaryBody');
            body.replaceChildren();

            if (!kunjungan || typeof kunjungan !== 'object') {
                summary.hidden = true;
                return;
            }

            const items = [
                ['No. Reg', kunjungan.nomorReg || '-'],
                ['No. RM', kunjungan.rm || '-'],
                ['Unit Kunjungan', kunjungan.unitNama || '-'],
                ['Penjamin', kunjungan.penjaminNama || '-'],
            ];

            items.forEach(([label, value]) => {
                const col = document.createElement('div');
                col.className = 'col';

                const labelEl = document.createElement('div');
                labelEl.className = 'small text-muted';
                labelEl.textContent = label;

                const valueEl = document.createElement('div');
                valueEl.className = 'fw-semibold text-dark small';
                valueEl.textContent = value;

                col.append(labelEl, valueEl);
                body.appendChild(col);
            });

            summary.hidden = false;
        };

        const renderTagihanList = (tagihanList) => {
            const list = document.getElementById('billingTagihanList');
            const metaBadge = document.getElementById('billingTagihanMetaBadge');
            list.replaceChildren();

            const totalItems = tagihanList.reduce(
                (sum, tagihan) => sum + (Array.isArray(tagihan.item) ? tagihan.item.length : 0),
                0,
            );
            metaBadge.textContent = `${tagihanList.length} Tagihan • ${totalItems} Item`;
            metaBadge.hidden = false;

            tagihanList.forEach((tagihan) => {
                const card = document.createElement('div');
                card.className = 'card border rounded-3 overflow-hidden shadow-none';

                const header = document.createElement('div');
                header.className = 'card-header bg-light border-bottom px-3 py-2';

                const topRow = document.createElement('div');
                topRow.className = 'd-flex flex-wrap justify-content-between align-items-center gap-2';

                const nomorTitle = document.createElement('div');
                nomorTitle.className = 'fw-bold text-dark';
                nomorTitle.textContent = 'No. Tagihan: ';
                const nomorCode = document.createElement('span');
                nomorCode.className = 'font-monospace';
                nomorCode.textContent = tagihan.nomor || '-';
                nomorTitle.appendChild(nomorCode);

                const topRight = document.createElement('div');
                topRight.className = 'd-flex flex-wrap align-items-center gap-2 small';

                if (tagihan.penutupan) {
                    const isClosed = String(tagihan.penutupan).toUpperCase().includes('SUDAH');
                    topRight.appendChild(createBadge(
                        tagihan.penutupan,
                        isClosed
                            ? 'bg-success-subtle text-success border border-success-subtle'
                            : 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
                    ));
                }

                if (tagihan.createdAt) {
                    const timeEl = document.createElement('span');
                    timeEl.className = 'text-muted';
                    timeEl.textContent = tagihan.createdAt;
                    topRight.appendChild(timeEl);
                }

                topRow.append(nomorTitle, topRight);

                const badgeLine = document.createElement('div');
                badgeLine.className = 'd-flex flex-wrap align-items-center gap-2 small mt-1';

                if (tagihan.jenisTransaksiNama) {
                    badgeLine.appendChild(createBadge(
                        `Transaksi: ${tagihan.jenisTransaksiNama}`,
                        'text-bg-light border text-secondary fw-normal',
                    ));
                }
                if (tagihan.unitNama) {
                    badgeLine.appendChild(createBadge(
                        `Unit: ${tagihan.unitNama}`,
                        'bg-info-subtle text-info-emphasis border border-info-subtle fw-normal',
                    ));
                }
                if (tagihan.jenisTagihan) {
                    badgeLine.appendChild(createBadge(
                        `Jenis: ${tagihan.jenisTagihan}`,
                        'text-bg-light border text-secondary fw-normal',
                    ));
                }

                header.append(topRow, badgeLine);

                const tableWrapper = document.createElement('div');
                tableWrapper.className = 'table-responsive';

                const table = document.createElement('table');
                table.className = 'table table-sm table-hover align-middle mb-0 billing-tagihan-table';

                const thead = document.createElement('thead');
                thead.className = 'table-light';
                const headRow = document.createElement('tr');
                [
                    ['#', 'text-center', 'width: 40px;'],
                    ['Nama Item', '', ''],
                    ['Kelompok Tagihan', '', ''],
                    ['Dokter', '', ''],
                    ['Akun', '', ''],
                    ['Qty', 'text-end', 'width: 64px;'],
                    ['Harga', 'text-end', 'width: 115px;'],
                    ['Jumlah', 'text-end', 'width: 125px;'],
                ].forEach(([label, className, style]) => {
                    const th = document.createElement('th');
                    th.textContent = label;
                    if (className) {
                        th.className = className;
                    }
                    if (style) {
                        th.setAttribute('style', style);
                    }
                    headRow.appendChild(th);
                });
                thead.appendChild(headRow);

                const tbody = document.createElement('tbody');
                const items = Array.isArray(tagihan.item) ? tagihan.item : [];

                if (items.length === 0) {
                    const emptyRow = document.createElement('tr');
                    const emptyCell = document.createElement('td');
                    emptyCell.colSpan = 8;
                    emptyCell.className = 'text-center text-muted py-3';
                    emptyCell.textContent = 'Tidak ada item tagihan.';
                    emptyRow.appendChild(emptyCell);
                    tbody.appendChild(emptyRow);
                } else {
                    items.forEach((item, index) => {
                        const row = document.createElement('tr');

                        const numCell = document.createElement('td');
                        numCell.className = 'text-center text-muted billing-num';
                        numCell.textContent = String(index + 1);

                        const nameCell = document.createElement('td');
                        nameCell.className = 'fw-medium text-dark';
                        nameCell.textContent = item.nama || '-';

                        const kelompokCell = document.createElement('td');
                        kelompokCell.textContent = item.kelompokTagihanNama || item.kelompokTagihanId || '-';

                        const dokterCell = document.createElement('td');
                        dokterCell.textContent = item.dokterNama || '-';
                        if (!item.dokterNama) {
                            dokterCell.className = 'text-muted';
                        }

                        const akunCell = document.createElement('td');
                        akunCell.appendChild(createAccountCellContent(item));

                        const qtyCell = document.createElement('td');
                        qtyCell.className = 'text-end text-nowrap billing-num';
                        qtyCell.textContent = item.qty === null || item.qty === undefined ? '-' : formatNumber(item.qty);

                        const hargaCell = document.createElement('td');
                        hargaCell.className = 'text-end text-nowrap billing-num';
                        hargaCell.textContent = formatCurrency(item.harga);

                        const jumlahCell = document.createElement('td');
                        jumlahCell.className = 'text-end text-nowrap fw-semibold text-dark billing-num';
                        jumlahCell.textContent = formatCurrency(item.jumlah);

                        row.append(numCell, nameCell, kelompokCell, dokterCell, akunCell, qtyCell, hargaCell, jumlahCell);
                        tbody.appendChild(row);
                    });
                }

                const tfoot = document.createElement('tfoot');
                tfoot.className = 'table-light';
                const footRow = document.createElement('tr');
                const footLabel = document.createElement('th');
                footLabel.colSpan = 7;
                footLabel.className = 'text-end small fw-semibold text-muted';
                footLabel.textContent = 'Subtotal Tagihan';
                const footTotal = document.createElement('th');
                footTotal.className = 'text-end fw-bold text-dark text-nowrap billing-num';
                footTotal.textContent = formatCurrency(tagihan.jumlah);
                footRow.append(footLabel, footTotal);
                tfoot.appendChild(footRow);

                table.append(thead, tbody, tfoot);
                tableWrapper.appendChild(table);
                card.append(header, tableWrapper);
                list.appendChild(card);
            });
        };

        const loadAccountDetail = async (query) => {
            const sequence = ++requestSequence;
            const section = document.getElementById('billingAccountDetailSection');
            const titleText = document.getElementById('billingAccountDetailTitleText');
            const metaBadge = document.getElementById('billingTagihanMetaBadge');
            const loading = document.getElementById('billingAccountDetailLoading');
            const error = document.getElementById('billingAccountDetailError');
            const summary = document.getElementById('billingKunjunganSummary');
            const tagihanContainer = document.getElementById('billingTagihanContainer');
            const table = document.getElementById('billingAccountDetailTable');

            activeRequest?.abort();
            activeRequest = new AbortController();
            section.hidden = false;
            titleText.textContent = query?.externalId ? 'Rincian Tagihan Kunjungan' : 'Rincian Akun Billing';
            metaBadge.hidden = true;
            metaBadge.textContent = '';
            loading.hidden = false;
            error.hidden = true;
            error.textContent = '';
            summary.hidden = true;
            tagihanContainer.hidden = true;
            table.hidden = true;
            document.getElementById('billingKunjunganSummaryBody').replaceChildren();
            document.getElementById('billingTagihanList').replaceChildren();
            document.getElementById('billingTagihanGrandTotal').textContent = 'Rp 0';
            document.getElementById('billingAccountDetailBody').replaceChildren();
            document.getElementById('billingAccountDetailTotal').textContent = 'Rp 0';

            const receivableAccount = document.getElementById('billingReceivableAccount');
            if (receivableAccount) {
                receivableAccount.textContent = '-';
            }

            try {
                const url = new URL(@json(route('bridging.pendapatan.load-billing-account-detail')), window.location.href);
                Object.entries(query).forEach(([key, value]) => url.searchParams.set(key, value));

                const response = await fetch(url, {
                    headers: { 'Accept': 'application/json' },
                    signal: activeRequest.signal,
                });
                const payload = await response.json().catch(() => ({}));

                if (sequence !== requestSequence) {
                    return;
                }

                if (!response.ok) {
                    throw new Error(payload.message || 'Rincian billing gagal dimuat.');
                }

                if (payload.source === 'api' && Array.isArray(payload.tagihan)) {
                    if (payload.tagihan.length === 0) {
                        throw new Error('Rincian tagihan billing tidak ditemukan.');
                    }

                    renderKunjunganSummary(payload.kunjungan);
                    renderTagihanList(payload.tagihan);
                    document.getElementById('billingTagihanGrandTotal').textContent = formatCurrency(payload.grandTotal || 0);
                    tagihanContainer.hidden = false;
                    return;
                }

                if (!Array.isArray(payload.data) || payload.data.length === 0) {
                    throw new Error('Rincian akun billing tidak ditemukan.');
                }

                renderAccountRows(payload.data);
                if (receivableAccount) {
                    receivableAccount.textContent = payload.akunPiutang || '-';
                }
                document.getElementById('billingAccountDetailTotal').textContent = formatCurrency(payload.grandTotal || 0);
                table.hidden = false;
            } catch (exception) {
                if (exception.name === 'AbortError' || sequence !== requestSequence) {
                    return;
                }

                error.textContent = exception.message || 'Rincian billing gagal dimuat.';
                error.hidden = false;
            } finally {
                if (sequence === requestSequence) {
                    loading.hidden = true;
                }
            }
        };

        const show = (data, fields, detailQuery) => {
            const body = document.getElementById('billingDetailBody');
            body.replaceChildren();

            for (let i = 0; i < fields.length; i += 2) {
                const row = document.createElement('tr');
                [fields[i], fields[i + 1]].forEach((field) => {
                    if (!field) {
                        const fillerTh = document.createElement('th');
                        const fillerTd = document.createElement('td');
                        fillerTh.className = 'bg-light';
                        row.append(fillerTh, fillerTd);
                        return;
                    }

                    const [label, key, formatter] = field;
                    const rawValue = data?.[key];
                    const hasValue = rawValue !== null && rawValue !== undefined && String(rawValue).trim() !== '';
                    const value = hasValue ? (formatter ? formatter(rawValue) : String(rawValue)) : '-';
                    const labelCell = document.createElement('th');
                    const valueCell = document.createElement('td');

                    labelCell.className = 'bg-light';
                    labelCell.textContent = label;
                    valueCell.textContent = value;
                    row.append(labelCell, valueCell);
                });
                body.appendChild(row);
            }

            loadAccountDetail(detailQuery);
            window.bootstrap.Modal.getOrCreateInstance(document.getElementById('billingDetailModal')).show();
        };

        document.getElementById('billingDetailModal').addEventListener('hidden.bs.modal', () => {
            requestSequence++;
            activeRequest?.abort();
        });

        window.billingDetailModal = { show };
    })();
</script>
