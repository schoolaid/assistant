<?php

namespace SchoolAid\Assistant\Http\Requests;

use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess;
use SchoolAid\Assistant\Services\Entities\AssistantMentions;
use SchoolAid\Assistant\Support\AssistantNaming;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Solo el autor escribe en su conversación ({@see \SchoolAid\Assistant\Policies\AssistantConversationPolicy}).
 *
 * Un mensaje lleva `content` (lo escrito) o `choice_id` (la opción elegida con un botón), nunca los dos. Que la opción
 * se pueda elegir lo revisa {@see \SchoolAid\Assistant\Services\AssistantMessageSender::sendChoice()}.
 *
 * `mentions` ({@see AssistantMentions::rules()}) solo acompaña a `content`. Que cada adjunto se pueda ver lo revisa
 * {@see \SchoolAid\Assistant\Services\AssistantMessageSender::send()}.
 *
 * `attachments`: los ids de los archivos que la persona subió para este mensaje (hasta `max_files` de su perfil, sin
 * repetir). Con archivos, `content` puede faltar: el mensaje puede ser solo archivos. Que sean suyos y se puedan mandar
 * lo revisa el envío.
 */
class StoreAssistantMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', $this->route('conversation'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'content' => ['required_without_all:choice_id,attachments', 'nullable', 'string', 'max:4000'],
            'choice_id' => ['nullable', 'string', 'max:64', 'prohibits:content,mentions,attachments'],
            ...AssistantMentions::rules('mentions'),
            'attachments' => ['nullable', 'list', 'max:'.$this->maxFiles()],
            'attachments.*' => ['string', 'uuid', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content.required_without_all' => AssistantNaming::trans('validation.content_required'),
            'content.string' => AssistantNaming::trans('validation.content_string'),
            'content.max' => AssistantNaming::trans('validation.content_max'),
            'choice_id.string' => AssistantNaming::trans('validation.choice_id_string'),
            'choice_id.max' => AssistantNaming::trans('validation.choice_id_string'),
            'choice_id.prohibits' => AssistantNaming::trans('validation.choice_id_with_content'),
            ...AssistantMentions::messages('mentions'),
            'attachments.list' => AssistantNaming::trans('validation.attachments_list'),
            'attachments.max' => AssistantNaming::trans('validation.attachments_max', ['max' => $this->maxFiles()]),
            'attachments.*.string' => AssistantNaming::trans('validation.attachments_invalid'),
            'attachments.*.uuid' => AssistantNaming::trans('validation.attachments_invalid'),
            'attachments.*.distinct' => AssistantNaming::trans('validation.attachments_distinct'),
        ];
    }

    private function maxFiles(): int
    {
        $user = $this->user();
        $profile = $user === null ? AssistantAttachmentAccess::STANDARD : app(AssistantAttachmentAccess::class)->profileFor($user);

        return max(1, AssistantAttachmentAccess::profileLimits($profile)['max_files']);
    }
}
