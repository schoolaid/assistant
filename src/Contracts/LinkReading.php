<?php

namespace SchoolAid\Assistant\Contracts;

/**
 * Si el asistente lee los links que pega la persona (la server tool `web_fetch` de Anthropic,
 * {@see \SchoolAid\Assistant\Services\Agent\WebFetchTool}) y qué pasa cuando Anthropic la rechaza. Lo decide el
 * host, por espacio de trabajo y por audiencia: el motor solo pregunta en cada llamada a la API.
 *
 * El motor guarda el interruptor de cada espacio y la marca de rechazo en su propia tabla
 * ({@see \SchoolAid\Assistant\Services\Settings\AssistantLinks}); un host puede usarla o decidir con lo suyo. Una
 * audiencia que no lee links (los clientes) aporta una implementación con {@see self::offered()} en false.
 */
interface LinkReading
{
    /**
     * Si esta llamada a la API declara `web_fetch`. Se pregunta en cada llamada: puede cambiar a media conversación.
     */
    public function offered(): bool;

    /**
     * Anthropic rechazó un pedido por declarar `web_fetch` (400: la organización de la llave apagó web fetch). El motor
     * ya reintenta esa llamada sin la tool; aquí el host deja de ofrecerla un tiempo y avisa a quien la puede arreglar.
     * Solo se llama si {@see self::offered()} dijo que sí.
     */
    public function rejected(string $error): void;
}
