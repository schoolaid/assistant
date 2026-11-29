<?php

namespace SchoolAid\Assistant\Contracts;

use SchoolAid\Assistant\Models\AssistantTurn;

/**
 * Qué salidas ricas ofrece el turno al modelo: gráficas (`show-chart`) y archivos (`export-file`, `export-document`).
 * El staff las ofrece todas ({@see \SchoolAid\Assistant\Services\Exports\AssistantExportRequester}); otra audiencia
 * puede no ofrecer ninguna, y entonces el runner ni las anuncia ni las despacha.
 */
interface OutputRequests
{
    /**
     * Si el modelo ve y puede pedir gráficas y archivos.
     */
    public function offered(): bool;

    /**
     * `export-file`: `result` es lo que lee el modelo, `isError` si fue rechazo y `export` los atributos del archivo a
     * guardar (null si no hay archivo).
     *
     * @param  array<string, mixed>  $input
     * @param  int  $requestedInStep  archivos ya pedidos en este mismo paso (todavía sin guardar)
     * @return array{result: string, isError: bool, export: array<string, mixed>|null}
     */
    public function request(AssistantTurn $turn, array $input, int $requestedInStep = 0): array;

    /**
     * `export-document`, con la misma forma que {@see self::request()}.
     *
     * @param  array<string, mixed>  $input
     * @param  int  $requestedInStep  archivos ya pedidos en este mismo paso (todavía sin guardar)
     * @return array{result: string, isError: bool, export: array<string, mixed>|null}
     */
    public function requestDocument(AssistantTurn $turn, array $input, int $requestedInStep = 0): array;
}
