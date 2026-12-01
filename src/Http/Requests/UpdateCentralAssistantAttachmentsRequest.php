<?php

namespace SchoolAid\Assistant\Http\Requests;

use SchoolAid\Assistant\Contracts\AccessGate;
use Illuminate\Foundation\Http\FormRequest;

/**
 * La llave de los archivos del chat para todos los markets y la central (`{enabled}`), la de arriba de todo
 * ({@see \SchoolAid\Assistant\Services\Settings\AssistantGlobalSettings}). Pide lo mismo que los límites generales.
 */
class UpdateCentralAssistantAttachmentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(AccessGate::class)->canManagePlatformSettings($this->user());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
        ];
    }
}
