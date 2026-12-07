<?php

namespace SchoolAid\Assistant\Models;

use SchoolAid\Assistant\Models\Concerns\HasAssistantTable;
use SchoolAid\Assistant\Enums\AssistantApiKeyStatusEnum;
use SchoolAid\Assistant\Models\Concerns\OnSharedConnection;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Llave de Anthropic del asistente, en la base central: las generales de SAID (`tenant_id` null, en el orden de
 * `position`) o la propia de un market. La llave va cifrada y nunca sale en una respuesta: solo `last4`, el estado y la
 * última verificación. `exhausted_until`: Anthropic dijo que llegó a su límite de gasto; se salta hasta esa hora.
 *
 * @property int $id
 * @property string|null $tenant_id
 * @property int|null $position
 * @property string $api_key
 * @property string $last4
 * @property AssistantApiKeyStatusEnum $status
 * @property CarbonImmutable|null $verified_at
 * @property CarbonImmutable|null $exhausted_until
 * @property string|null $last_error
 * @property string|null $updated_by
 */
class AssistantApiKey extends Model
{
    use OnSharedConnection, HasAssistantTable;

    public const TABLE = 'api_keys';

    protected $fillable = ['tenant_id', 'position', 'api_key', 'last4', 'status', 'verified_at', 'exhausted_until', 'last_error', 'updated_by'];

    protected $hidden = ['api_key'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'status' => AssistantApiKeyStatusEnum::class,
            'position' => 'integer',
            'verified_at' => 'datetime',
            'exhausted_until' => 'datetime',
        ];
    }

    /**
     * Se puede usar ahora: Anthropic no la rechazó y no está agotada (o su fecha ya pasó).
     */
    public function isAvailable(CarbonInterface $now): bool
    {
        return $this->status === AssistantApiKeyStatusEnum::Valid
            && ($this->exhausted_until === null || $this->exhausted_until->lessThanOrEqualTo($now));
    }
}
