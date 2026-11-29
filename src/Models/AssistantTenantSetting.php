<?php

namespace SchoolAid\Assistant\Models;

use SchoolAid\Assistant\Models\Concerns\HasAssistantTable;
use SchoolAid\Assistant\Models\Concerns\OnSharedConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * Lo que central decide de un market fuera de los límites: si puede traer su propia llave y si el asistente lee los
 * links que pega la persona ({@see \SchoolAid\Assistant\Services\Settings\AssistantLinks}). Sin fila, ninguna de
 * las dos.
 *
 * @property int $id
 * @property string $tenant_id
 * @property bool $own_key_allowed
 * @property bool $links_enabled
 * @property \Illuminate\Support\Carbon|null $links_unavailable_at
 * @property string|null $links_last_error
 */
class AssistantTenantSetting extends Model
{
    use OnSharedConnection, HasAssistantTable;

    public const TABLE = 'tenant_settings';

    protected $fillable = ['tenant_id', 'own_key_allowed', 'links_enabled', 'links_unavailable_at', 'links_last_error'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['own_key_allowed' => 'boolean', 'links_enabled' => 'boolean', 'links_unavailable_at' => 'datetime'];
    }
}
