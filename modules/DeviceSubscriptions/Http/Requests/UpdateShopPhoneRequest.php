<?php

namespace Modules\DeviceSubscriptions\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The phone number a shop's recovery codes are sent to (ADR 0011, 5c). The maximum is
 * the size of the column.
 */
class UpdateShopPhoneRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'min:6', 'max:50'],
        ];
    }
}
