<?php

use Illuminate\Support\Arr;

/*
| MarketAid's `save-item` (create a simple catalogue item) stays in MarketAid, but the texts of its
| preview travel with the translations an app publishes: without them the Confirm card shows the raw
| key (`assistant.preview_labels.sku`). Its similar items reuse `preview_values.duplicate_match`.
*/

it('carries the labels and values of save-item\'s preview in each locale', function (string $locale, array $expected) {
    $texts = Arr::dot(require dirname(__DIR__, 2)."/resources/lang/{$locale}/assistant.php");

    foreach ($expected as $key => $text) {
        expect($texts)->toHaveKey($key)
            ->and($texts[$key])->toBe($text);
    }
})->with([
    'es' => ['es', [
        'preview_labels.category' => 'Categoría',
        'preview_labels.sku' => 'SKU',
        'preview_labels.barcode' => 'Código de barras',
        'preview_labels.availableForPurchase' => 'Disponible para comprar',
        'preview_labels.similarItems' => 'Artículos parecidos',
        'preview_values.duplicate_match.sku' => 'SKU',
        'preview_values.duplicate_match.barcode' => 'Código de barras',
    ]],
    'en' => ['en', [
        'preview_labels.category' => 'Category',
        'preview_labels.sku' => 'SKU',
        'preview_labels.barcode' => 'Barcode',
        'preview_labels.availableForPurchase' => 'Available for purchase',
        'preview_labels.similarItems' => 'Similar items',
        'preview_values.duplicate_match.sku' => 'SKU',
        'preview_values.duplicate_match.barcode' => 'Barcode',
    ]],
]);

it('has the same keys in es and en', function () {
    $es = array_keys(Arr::dot(require dirname(__DIR__, 2).'/resources/lang/es/assistant.php'));
    $en = array_keys(Arr::dot(require dirname(__DIR__, 2).'/resources/lang/en/assistant.php'));

    expect(array_values(array_diff($es, $en)))->toBe([])
        ->and(array_values(array_diff($en, $es)))->toBe([]);
});
