<?php

namespace SchoolAid\Assistant\Http\Requests;

use SchoolAid\Assistant\Contracts\AccessGate;
use Illuminate\Foundation\Http\FormRequest;

/**
 * El orden nuevo de las llaves generales de SAID (`central-api`): los ids, de la primera que se usa a la última. Que sean
 * exactamente las generales lo revisa {@see \SchoolAid\Assistant\Services\Settings\AssistantApiKeys::reorder()}.
 */
class ReorderAssistantApiKeysRequest extends FormRequest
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
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return list<int>
     */
    public function ids(): array
    {
        return array_map(intval(...), array_values((array) $this->validated('ids')));
    }
}
