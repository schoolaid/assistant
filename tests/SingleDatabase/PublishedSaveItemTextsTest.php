<?php

use Illuminate\Support\Facades\File;
use SchoolAid\Assistant\Support\AssistantNaming;

/*
| The texts of `save-item`'s preview as an app reads them: published with
| `vendor:publish --tag=assistant-lang` under the app's name (lang/<locale>/panel_assistant.php) and
| resolved by the translator, never the raw key that the Confirm card would show without them.
*/

beforeEach(function () {
    $this->published = [lang_path('es/panel_assistant.php'), lang_path('en/panel_assistant.php')];

    foreach ($this->published as $file) {
        expect(File::exists($file))->toBeFalse("{$file} exists before the test: it would be overwritten");
    }
});

afterEach(function () {
    foreach ($this->published as $file) {
        File::delete($file);
    }
});

it('resolves save-item\'s preview texts from the published translations', function (string $locale, array $expected) {
    $this->artisan('vendor:publish', ['--tag' => 'assistant-lang'])->assertSuccessful();
    app('translator')->setLoaded([]);
    app()->setLocale($locale);

    foreach ($expected as $key => $text) {
        expect(AssistantNaming::trans($key))->toBe($text)
            ->not->toBe(AssistantNaming::langKey($key));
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
        'preview_labels.barcode' => 'Barcode',
        'preview_labels.availableForPurchase' => 'Available for purchase',
        'preview_labels.similarItems' => 'Similar items',
        'preview_values.duplicate_match.barcode' => 'Barcode',
    ]],
]);
