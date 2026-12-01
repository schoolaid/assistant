<?php

namespace SchoolAid\Assistant\Models;

use SchoolAid\Assistant\Models\Concerns\HasAssistantTable;
use SchoolAid\Assistant\Models\Concerns\OnSharedConnection;
use Illuminate\Database\Eloquent\Model;

/**
 * Un ajuste del asistente que vale para todos los espacios, en la base de la plataforma: una fila por `key`, con el
 * valor en JSON. Se lee y se cambia solo con {@see \SchoolAid\Assistant\Services\Settings\AssistantGlobalSettings}.
 *
 * @property int $id
 * @property string $key
 * @property mixed $value
 * @property string|null $updated_by
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class AssistantGlobalSetting extends Model
{
    use OnSharedConnection, HasAssistantTable;

    public const TABLE = 'global_settings';

    protected $fillable = ['key', 'value', 'updated_by'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
