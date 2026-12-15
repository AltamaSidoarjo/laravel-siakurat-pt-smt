<?php

namespace App\Http\Requests\Pendapatan;

use Illuminate\Foundation\Http\FormRequest;

class PenerimaanPendapatanFilterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $isExportRoute = $this->routeIs([
            'pendapatan.penerimaan.export-csv',
            'pendapatan.penerimaan.rekap.export-excel',
        ]);

        $datePresenceRule = $isExportRoute ? 'required' : 'nullable';

        $isDataTableRoute = $this->routeIs('pendapatan.penerimaan.load-data');

        $rules = [
            'startDate' => [$datePresenceRule, 'date_format:Y-m-d'],
            'endDate' => [$datePresenceRule, 'date_format:Y-m-d', 'after_or_equal:startDate'],
            'pelangganIds' => ['nullable', 'array'],
            'pelangganIds.*' => ['integer', 'distinct', 'exists:pelanggan,id'],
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
            'pelangganIds' => 'penjamin',
            'pelangganIds.*' => 'penjamin',
            'akunBankIds' => 'akun bank',
            'akunBankIds.*' => 'akun bank',
            'search' => 'pencarian',
        ];
    }

    /**
     * @return list<int>
     */
    public function pelangganIds(): array
    {
        return collect($this->validated('pelangganIds', []))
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
