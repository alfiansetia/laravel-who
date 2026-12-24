<?php

namespace App\Http\Requests\Bast;

use Illuminate\Foundation\Http\FormRequest;

class StoreDetailBastRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'bast' => 'required|integer|exists:basts,id',
            'product' => 'required|integer|exists:products,id',
            'qty' => 'required|numeric|min:0',
            'lot' => 'nullable|string|max:250',
            'satuan' => 'required|string|in:Pcs,Pck,Unit,EA,Box,Btl,Vial',
            'is_kelengkapan' => 'boolean',
        ];
    }
}
