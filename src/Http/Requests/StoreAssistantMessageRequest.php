<?php

namespace SchoolAid\Assistant\Http\Requests;

use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess;
use SchoolAid\Assistant\Services\Entities\AssistantMentions;
use SchoolAid\Assistant\Support\AssistantNaming;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
 *
 * `cited_attachments`: los ids de archivos ya mandados en un mensaje de esta conversación que la persona cita, sin
 * subirlos otra vez. Sin repetir, ninguno a la vez en `attachments`, no con `choice_id`; junto con `attachments`, hasta
 * `max_files`. También dejan faltar `content`. Que sean suyos, de esta conversación y sigan listos lo revisa el envío.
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
            'content' => ['required_without_all:choice_id,attachments,cited_attachments', 'nullable', 'string', 'max:4000'],
            'choice_id' => ['nullable', 'string', 'max:64', 'prohibits:content,mentions,attachments,cited_attachments'],
            ...AssistantMentions::rules('mentions'),
            'attachments' => ['nullable', 'list', 'max:'.$this->maxFiles()],
            'attachments.*' => ['string', 'uuid', 'distinct'],
            'cited_attachments' => ['nullable', 'list', $this->withinMaxFiles(...)],
            'cited_attachments.*' => ['string', 'uuid', 'distinct', Rule::notIn($this->attachedIds())],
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
            'cited_attachments.list' => AssistantNaming::trans('validation.cited_attachments_list'),
            'cited_attachments.*.string' => AssistantNaming::trans('validation.cited_attachments_invalid'),
            'cited_attachments.*.uuid' => AssistantNaming::trans('validation.cited_attachments_invalid'),
            'cited_attachments.*.distinct' => AssistantNaming::trans('validation.cited_attachments_distinct'),
            'cited_attachments.*.not_in' => AssistantNaming::trans('validation.cited_attachments_also_attached'),
        ];
    }

    /**
     * Los archivos nuevos y los citados juntos, hasta `max_files` del perfil.
     */
    private function withinMaxFiles(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_array($value) && count($value) + count($this->attachedIds()) > $this->maxFiles()) {
            $fail(AssistantNaming::trans('validation.files_max', ['max' => $this->maxFiles()]));
        }
    }

    /**
     * @return list<string>
     */
    private function attachedIds(): array
    {
        $ids = $this->input('attachments');

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    private function maxFiles(): int
    {
        $user = $this->user();
        $profile = $user === null ? AssistantAttachmentAccess::STANDARD : app(AssistantAttachmentAccess::class)->profileFor($user);

        return max(1, AssistantAttachmentAccess::profileLimits($profile)['max_files']);
    }
}
