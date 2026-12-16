<?php

namespace App\Http\Requests\Pembelian;

use Illuminate\Foundation\Http\FormRequest;

class PembayaranPembelianFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isExportRoute = $this->routeIs([
            'pembelian.pembayaran.export-csv',
            'pembelian.pembayaran.rekap.export-excel',
        ]);

        $datePresenceRule = $isExportRoute ? 'required' : 'nullable';

        $isDataTableRoute = $this->routeIs('pembelian.pembayaran.load-data');

        $rules = [
            'startDate' => [$datePresenceRule, 'date_format:Y-m-d'],
            'endDate' => [$datePresenceRule, 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'supplierIds' => ['nullable', 'array'],
            'supplierIds.*' => ['integer', 'distinct', 'exists:supplier,id'],
            'akunBankIds' => ['nullable', 'array'],
            'akunBankIds.*' => ['integer', 'distinct', 'exists:coa,id'],
        ];

        if (! $isDataTableRoute) {
            $rules['search'] = ['nullable', 'string', 'max:150'];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            'startDate' => 'tanggal awal',
            'endDate' => 'tanggal akhir',
            'supplierIds' => 'supplier',
            'supplierIds.*' => 'supplier',
            'akunBankIds' => 'akun bank',
            'akunBankIds.*' => 'akun bank',
            'search' => 'pencarian',
        ];
    }

    /**
     * @return list<int>
     */
    public function supplierIds(): array
    {
        return collect($this->validated('supplierIds', []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    public function akunBankIds(): array
    {
        return collect($this->validated('akunBankIds', []))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function searchKeyword(): string
    {
        $search = $this->validated('search');

        return is_string($search) ? trim($search) : '';
    }
}
