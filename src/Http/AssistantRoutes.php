<?php

namespace SchoolAid\Assistant\Http;

use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Enums\AssistantLimitEnum;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantAttachmentController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantConfirmationController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantConversationController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantConversationShareController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantEntityController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantExportController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantFeedbackController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantMessageController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantSettingsController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantSharedConversationController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantSuggestionController;
use SchoolAid\Assistant\Http\Controllers\Admin\AssistantTurnController;
use SchoolAid\Assistant\Http\Middleware\EnsureAssistantAccess;
use SchoolAid\Assistant\Services\Settings\AssistantSettings;
use SchoolAid\Assistant\Support\AssistantNaming;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/**
 * Las rutas del asistente en el panel y su limitador de peticiones. La app las monta dentro de su
 * propio grupo, donde ya resolvió la sesión, la persona y el espacio de trabajo, con el prefijo de
 * URL y de nombres que quiera.
 */
final class AssistantRoutes
{
    /**
     * El chat ({@see self::chat()}) y la configuración del espacio de trabajo.
     *
     * - La configuración (llave propia, límites y consumo) pide el permiso de configurar en el controller y sus
     *   FormRequest, pero no el asistente encendido: va fuera de la doble llave.
     * - Compartir y dejar de compartir una conversación (solo el autor), con la doble llave y el limitador del chat.
     *   Leer lo compartido va aparte ({@see self::shared()}): no pide la doble llave.
     *
     * @param  string  $prefix  segmento de URL de las rutas
     * @param  string  $name  prefijo de sus nombres, con el punto final
     */
    public static function panel(string $prefix = 'assistant', string $name = 'assistant.'): void
    {
        self::chat($prefix, $name);

        Route::prefix($prefix)
            ->middleware([EnsureAssistantAccess::class, self::throttle()])
            ->name($name)
            ->group(function (): void {
                Route::post('conversations/{conversation}/share', [AssistantConversationShareController::class, 'store'])
                    ->whereNumber('conversation')->name('conversations.share.store');
                Route::delete('conversations/{conversation}/share', [AssistantConversationShareController::class, 'destroy'])
                    ->whereNumber('conversation')->name('conversations.share.destroy');
            });

        Route::prefix("{$prefix}/settings")
            ->name("{$name}settings.")
            ->group(function (): void {
                Route::get('/', [AssistantSettingsController::class, 'show'])->name('show');
                Route::put('limits', [AssistantSettingsController::class, 'updateLimits'])->name('limits.update');
                Route::put('api-key', [AssistantSettingsController::class, 'storeApiKey'])->name('api-key.store');
                Route::delete('api-key', [AssistantSettingsController::class, 'destroyApiKey'])->name('api-key.destroy');
                Route::get('usage', [AssistantSettingsController::class, 'usage'])->name('usage');
            });
    }

    /**
     * Las rutas del chat, sin la configuración: las de {@see self::panel()} en un espacio de trabajo y las que la app
     * monta en el lugar de la plataforma, donde no hay configuración del espacio.
     *
     * - Doble llave en {@see EnsureAssistantAccess} para todas. El limitador solo en las que escriben (R-P2-37): el
     *   panel hace poll de `turns/{turn}` mientras el turno corre.
     * - Cada conversación, con sus turnos, confirmaciones y mensajes, es solo de su autor (la policy que la app
     *   registra para los modelos del asistente). Un archivo adjunto es solo de quien lo subió (404 para los demás).
     *
     * @param  string  $prefix  segmento de URL de las rutas
     * @param  string  $name  prefijo de sus nombres, con el punto final
     */
    public static function chat(string $prefix, string $name): void
    {
        Route::prefix($prefix)
            ->middleware([EnsureAssistantAccess::class])
            ->name($name)
            ->group(function (): void {
                Route::get('conversations', [AssistantConversationController::class, 'index'])->name('conversations.index');
                Route::get('conversations/{conversation}/messages', [AssistantMessageController::class, 'index'])
                    ->whereNumber('conversation')->name('conversations.messages.index');
                Route::get('conversations/{conversation}/entities', [AssistantEntityController::class, 'index'])
                    ->whereNumber('conversation')->name('conversations.entities.index');
                Route::get('entities/label', [AssistantEntityController::class, 'label'])->name('entities.label');
                Route::get('entities/search', [AssistantEntityController::class, 'search'])->name('entities.search');
                Route::get('suggestions', [AssistantSuggestionController::class, 'index'])->name('suggestions.index');
                Route::get('turns/{turn}', [AssistantTurnController::class, 'show'])
                    ->whereNumber('turn')->name('turns.show');
                Route::get('exports/{export}', [AssistantExportController::class, 'show'])
                    ->whereUuid('export')->name('exports.show');
                Route::get('exports/{export}/download', [AssistantExportController::class, 'download'])
                    ->whereUuid('export')->name('exports.download');
                Route::get('attachments/{attachment}/download', [AssistantAttachmentController::class, 'download'])
                    ->whereUuid('attachment')->name('attachments.download');

                Route::middleware(self::throttle())->group(function (): void {
                    Route::post('conversations', [AssistantConversationController::class, 'store'])->name('conversations.store');
                    Route::post('conversations/{conversation}/messages', [AssistantMessageController::class, 'store'])
                        ->whereNumber('conversation')->name('conversations.messages.store');

                    Route::post('confirmations/{confirmation}/confirm', [AssistantConfirmationController::class, 'confirm'])
                        ->whereNumber('confirmation')->name('confirmations.confirm');
                    Route::post('confirmations/{confirmation}/reject', [AssistantConfirmationController::class, 'reject'])
                        ->whereNumber('confirmation')->name('confirmations.reject');

                    Route::post('messages/{message}/feedback', [AssistantFeedbackController::class, 'store'])
                        ->whereNumber('message')->name('messages.feedback');

                    Route::post('attachments', [AssistantAttachmentController::class, 'store'])->name('attachments.store');
                    Route::delete('attachments/{attachment}', [AssistantAttachmentController::class, 'destroy'])
                        ->whereUuid('attachment')->name('attachments.destroy');
                });
            });
    }

    /**
     * Leer una conversación compartida y bajar sus archivos: sin la doble llave (quien lee no necesita el permiso del
     * asistente, y el enlace se sigue leyendo si el market apaga el asistente), sin el limitador del chat y sin la
     * policy de dueño. La app las monta detrás de la sesión de su panel: solo su staff, nunca un cliente ni un anónimo.
     * Mismo prefijo de URL y de nombres que {@see self::panel()}: `download_url` de cada archivo se arma con él.
     *
     * @param  string  $prefix  segmento de URL de las rutas
     * @param  string  $name  prefijo de sus nombres, con el punto final
     */
    public static function shared(string $prefix = 'assistant', string $name = 'assistant.'): void
    {
        Route::prefix($prefix)
            ->name("{$name}shared.")
            ->group(function (): void {
                Route::get('shared/{token}', [AssistantSharedConversationController::class, 'show'])
                    ->where('token', '[A-Za-z0-9]+')->name('show');
                Route::get('shared/{token}/attachments/{attachment}/download', [AssistantSharedConversationController::class, 'download'])
                    ->where('token', '[A-Za-z0-9]+')->whereUuid('attachment')->name('attachments.download');
            });
    }

    /**
     * El middleware de las rutas que escriben: el limitador lleva el nombre del asistente en la app.
     */
    public static function throttle(): string
    {
        return 'throttle:'.AssistantNaming::name();
    }

    /**
     * Registra el limitador: el ritmo efectivo del espacio de trabajo
     * ({@see AssistantLimitEnum::MessagesPerMinute}: lo elige el espacio bajo el techo de la
     * plataforma, que puede bloquearlo), por espacio + persona. El id del espacio va en la llave
     * porque los ids de usuario se repiten entre bases. Con llave propia el techo sigue: la cola y
     * los workers son de la plataforma.
     */
    public static function rateLimiter(): void
    {
        RateLimiter::for(AssistantNaming::name(), function (Request $request): Limit {
            $user = $request->user();
            $identity = $user !== null ? 'u:'.$user->getAuthIdentifier() : 'ip:'.$request->ip();

            $perMinute = (int) (app(AssistantSettings::class)->effective(AssistantLimitEnum::MessagesPerMinute)
                ?? AssistantLimitEnum::MessagesPerMinute->builtInDefault());

            return Limit::perMinute(max(1, $perMinute))->by(app(Workspace::class)->id().'|'.$identity);
        });
    }
}
