<?php

namespace SchoolAid\Assistant\Http\Requests;

use SchoolAid\Assistant\Support\AssistantNaming;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Subir un archivo al chat: solo que venga un archivo. El tipo, el tamaño y lo demás los revisa
 * {@see \SchoolAid\Assistant\Services\Attachments\AttachmentInspector}, que responde con su `code`; quién puede
 * adjuntar, {@see \SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess}.
 */
class StoreAssistantAttachmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.required' => AssistantNaming::trans('validation.attachment_file_required'),
            'file.file' => AssistantNaming::trans('validation.attachment_file_invalid'),
        ];
    }
}
