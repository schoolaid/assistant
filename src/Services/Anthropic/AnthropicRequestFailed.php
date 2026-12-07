<?php

namespace SchoolAid\Assistant\Services\Anthropic;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Una llamada a la Messages API que no trajo respuesta: `status` es el HTTP de la API, null si no la hubo (sin llave,
 * sin conexión: `connectionFailed`).
 */
class AnthropicRequestFailed extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly bool $connectionFailed = false,
    ) {
        parent::__construct($message);
    }

    /**
     * Vale la pena repetirla: no hubo conexión, límite de tasa (429), sobrecarga (529) u otro error del servidor (5xx).
     */
    public function isTransient(): bool
    {
        return $this->connectionFailed || $this->status === 429 || ($this->status !== null && $this->status >= 500);
    }

    /**
     * Textos con los que la API dice que el pedido es demasiado largo (400 `invalid_request_error`). La doc oficial
     * (Context windows, «Context window overflow behavior») cita «prompt is too long»; los demás cubren variantes de
     * tokens y contexto. Se comparan en minúsculas contra el mensaje del error.
     *
     * @var list<string>
     */
    private const LENGTH_MESSAGE_PATTERNS = [
        'prompt is too long',
        'too many tokens',
        'context window',
        'context length',
        'context limit',
    ];

    /**
     * Cómo dice un 400 que la llave llegó al límite de gasto de su organización o de su workspace, en minúsculas. La doc
     * oficial (Errors, leída el 2026-12-05) dice que se responde 400 al llegar a un límite de gasto puesto por la
     * organización o el workspace, sin dar el texto; el texto «You have reached your specified (workspace) API usage
     * limits… You will regain access on <fecha> at <hora> UTC» sale de referencias de errores y de logs públicos.
     *
     * @var list<string>
     */
    private const USAGE_LIMIT_MESSAGE_PATTERNS = ['usage limit'];

    /**
     * Cómo dice un 400 que la organización se quedó sin crédito prepagado, en minúsculas.
     *
     * @var list<string>
     */
    private const NO_CREDIT_MESSAGE_PATTERNS = ['credit balance is too low'];

    /**
     * Cuánto se salta una llave sin crédito antes de volver a probarla: el crédito no vuelve en una fecha, vuelve cuando
     * alguien lo recarga.
     */
    private const NO_CREDIT_RETRY_HOURS = 24;

    /**
     * La llave llegó al límite de gasto que le pusieron en la consola de Anthropic: un 400 cuyo mensaje lo dice.
     */
    public function reachedUsageLimit(): bool
    {
        return $this->status === 400 && Str::contains(Str::lower($this->getMessage()), self::USAGE_LIMIT_MESSAGE_PATTERNS);
    }

    /**
     * La organización de la llave se quedó sin crédito prepagado: un 400 cuyo mensaje lo dice.
     */
    public function lacksCredit(): bool
    {
        return $this->status === 400 && Str::contains(Str::lower($this->getMessage()), self::NO_CREDIT_MESSAGE_PATTERNS);
    }

    /**
     * Desde cuándo se puede volver a usar la llave, o null si la falla no es de límite ni de crédito. Sin crédito, un día
     * después de `$now`. Con límite, la fecha que trae el mensaje (UTC) si es posterior a `$now`; si no la trae o no se
     * puede leer, el 1 del mes siguiente a las 00:00 UTC, cuando se reinicia un límite mensual.
     */
    public function availableAgainAt(CarbonImmutable $now): ?CarbonImmutable
    {
        if ($this->lacksCredit()) {
            return $now->addHours(self::NO_CREDIT_RETRY_HOURS);
        }

        if (! $this->reachedUsageLimit()) {
            return null;
        }

        $stated = $this->statedResetAt();

        return $stated !== null && $stated->greaterThan($now) ? $stated : $now->utc()->startOfMonth()->addMonth();
    }

    /**
     * La fecha (y la hora, si viene) del mensaje, en UTC; null si no hay una fecha válida.
     */
    private function statedResetAt(): ?CarbonImmutable
    {
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})(?:\s*(?:at|T)?\s*(\d{2}):(\d{2}))?/i', $this->getMessage(), $match) !== 1) {
            return null;
        }

        [$year, $month, $day] = [(int) $match[1], (int) $match[2], (int) $match[3]];
        $hour = isset($match[4]) ? (int) $match[4] : 0;
        $minute = isset($match[5]) ? (int) $match[5] : 0;

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day, $hour, $minute, 0, 'UTC');
    }

    /**
     * Cómo nombra el mensaje de un 400 a la lectura de links (la tool `web_fetch`), en minúsculas.
     *
     * @var list<string>
     */
    private const WEB_FETCH_MESSAGE_PATTERNS = ['web fetch', 'web_fetch', 'web-fetch'];

    /**
     * La API rechazó el pedido por la lectura de links: un 400 cuyo mensaje la nombra. La doc oficial (web-fetch-tool,
     * leída el 2026-11-28) dice que con web fetch apagado en la consola de la organización de la llave, cualquier pedido
     * que declare la tool responde 400 `invalid_request_error` «that says web fetch is not enabled»; no da el texto
     * exacto, por eso se busca el nombre. El runner repite esa llamada sin la tool.
     */
    public function rejectsWebFetch(): bool
    {
        return $this->status === 400 && Str::contains(Str::lower($this->getMessage()), self::WEB_FETCH_MESSAGE_PATTERNS);
    }

    /**
     * El historial ya no cabe: 413 (`request_too_large`) siempre, o un 400 cuyo mensaje habla del largo. Repetirlo daría
     * lo mismo, así que cierra la conversación. Cualquier otro 400 (un header beta no habilitado, un campo rechazado por
     * un cambio de modelo o de versión) es culpa nuestra, no de la conversación: no la cierra.
     */
    public function exceedsRequestLimits(): bool
    {
        if ($this->status === 413) {
            return true;
        }

        return $this->status === 400 && Str::contains(Str::lower($this->getMessage()), self::LENGTH_MESSAGE_PATTERNS);
    }
}
