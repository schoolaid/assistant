<?php

namespace SchoolAid\Assistant\Services\Attachments;

/**
 * Cuenta las páginas de un PDF sin un parser (decisión de Edwin del 2026-11-28: sin dependencias nuevas): las páginas
 * son los objetos con `/Type /Page`, tanto los del cuerpo como los que van dentro de un flujo de objetos
 * (`/Type /ObjStm`, comprimido con FlateDecode, el que usan los PDF de Office y de los navegadores).
 *
 * Cada objeto se cuenta por su número y vale su última definición: una actualización incremental que vuelve a escribir
 * una página no la cuenta dos veces, y una que la reemplaza por otra cosa la descuenta.
 *
 * Si no encuentra ninguna página devuelve null: el tope lo pone entonces el número de tokens (`count_tokens`), que es
 * lo que de verdad importa.
 */
class PdfPageCounter
{
    /**
     * Un flujo de objetos descomprimido más grande que esto no se lee (protección de memoria).
     */
    private const MAX_OBJECT_STREAM_BYTES = 32 * 1024 * 1024;

    public function count(string $pdf): ?int
    {
        /** @var array<int, bool> $isPage */
        $isPage = [];

        if (preg_match_all('/(?<![0-9])(\d+)\s+\d+\s+obj\b/', $pdf, $headers, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
            return null;
        }

        $total = count($headers);

        foreach ($headers as $index => $header) {
            $start = $header[0][1] + strlen($header[0][0]);
            $end = $index + 1 < $total ? $headers[$index + 1][0][1] : strlen($pdf);
            $object = substr($pdf, $start, $end - $start);
            $streamAt = strpos($object, 'stream');
            $dictionary = $streamAt === false ? $object : substr($object, 0, $streamAt);
            $number = (int) $header[1][0];

            $isPage[$number] = $this->isPage($dictionary);

            if ($streamAt !== false && preg_match('#/Type\s*/ObjStm\b#', $dictionary) === 1) {
                foreach ($this->objectStream($dictionary, substr($object, $streamAt)) as $streamNumber => $streamObject) {
                    $isPage[$streamNumber] = $this->isPage($streamObject);
                }
            }
        }

        $pages = count(array_filter($isPage));

        return $pages > 0 ? $pages : null;
    }

    private function isPage(string $dictionary): bool
    {
        return preg_match('#/Type\s*/Page(?![A-Za-z])#', $dictionary) === 1;
    }

    /**
     * Los objetos de un flujo de objetos, por número: el flujo empieza con `/N` pares «número desplazamiento» y en
     * `/First` arrancan los objetos. Solo se leen los que vienen sin filtro o con FlateDecode sin predictor.
     *
     * @return array<int, string>
     */
    private function objectStream(string $dictionary, string $stream): array
    {
        if (preg_match('#/N\s+(\d+)#', $dictionary, $count) !== 1 || preg_match('#/First\s+(\d+)#', $dictionary, $first) !== 1) {
            return [];
        }

        if (preg_match('#/Filter\s*\[?\s*/(\w+)#', $dictionary, $filter) === 1 && $filter[1] !== 'FlateDecode') {
            return [];
        }

        if (str_contains($dictionary, '/DecodeParms')) {
            return [];
        }

        $data = (string) preg_replace('/^stream\r?\n/', '', $stream);
        $endAt = strrpos($data, 'endstream');
        $data = $endAt === false ? $data : rtrim(substr($data, 0, $endAt), "\r\n");

        if (isset($filter[1])) {
            $data = @gzuncompress($data, self::MAX_OBJECT_STREAM_BYTES);

            if ($data === false) {
                return [];
            }
        }

        $firstOffset = (int) $first[1];
        $pairs = preg_split('/\s+/', trim(substr($data, 0, $firstOffset))) ?: [];
        $objects = [];
        $entries = [];

        for ($index = 0; $index + 1 < count($pairs) && count($entries) < (int) $count[1]; $index += 2) {
            $entries[] = [(int) $pairs[$index], (int) $pairs[$index + 1]];
        }

        foreach ($entries as $position => [$number, $offset]) {
            $next = $entries[$position + 1][1] ?? strlen($data) - $firstOffset;
            $objects[$number] = substr($data, $firstOffset + $offset, max(0, $next - $offset));
        }

        return $objects;
    }
}
