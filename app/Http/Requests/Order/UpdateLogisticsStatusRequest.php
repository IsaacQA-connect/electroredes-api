<?php

namespace App\Http\Requests\Order;

use App\Enums\LogisticsStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLogisticsStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'logistics_status' => [
                'required',
                'string',
                Rule::enum(LogisticsStatus::class),
            ],
            'delivery_proof' => [
                'required_if:logistics_status,' . LogisticsStatus::DELIVERED->value,
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:5120', // 5 MB
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'logistics_status.required'       => 'El estado logístico es obligatorio.',
            'delivery_proof.required_if'      => 'Debes adjuntar una fotografía de evidencia al marcar como entregado.',
            'delivery_proof.image'            => 'La evidencia debe ser un archivo de imagen válido.',
            'delivery_proof.max'              => 'La imagen no debe superar los 5 MB.',
        ];
    }
}