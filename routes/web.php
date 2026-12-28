<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\AssembliesController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\DictionaryController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LotController;
use App\Http\Controllers\MinifiguresController;
use App\Http\Controllers\PartsController;
use App\Http\Controllers\PickController;
use App\Http\Controllers\RecognitionController;
use App\Http\Controllers\SetsController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\WishlistController;
use App\Http\Middleware\SetLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', fn () => Inertia::render('Home', [
    // Плашка «справочник не импортирован» должна появляться по факту, а не
    // висеть всегда: на свежей установке она подсказка, на заполненной — ложь.
    'catalogItems' => (int) DB::table('bl_items')->count(),
    'entryCount' => (int) DB::table('collection_entries')->count(),
]))->name('home');

/*
 * The catalog: everything BrickLink knows about, read-only.
 */
Route::get('/catalog', [CatalogController::class, 'index'])->name('catalog');

// Поиск по фотографии. Снимок уходит в чужую службу, поэтому маршрут живёт под
// настройкой и без неё отвечает 404 — даже если адрес набрали руками.
Route::post('/catalog/recognise', [RecognitionController::class, 'identify'])->name('catalog.recognise');

// Деталь для поиска набора по деталям: артикул или номер из инструкции.
Route::get('/catalog/parts/lookup', [CatalogController::class, 'lookupPart'])->name('catalog.parts.lookup');

Route::get('/catalog/{type}/{id}', [CatalogController::class, 'show'])
    ->where('type', '[A-Z]')
    ->name('catalog.show');

// Adding lives under the catalog because that is where one does it, and a
// catalog item is what the action needs.
Route::post('/catalog/{type}/{id}/add', [CatalogController::class, 'addToCollection'])
    ->where('type', '[A-Z]')
    ->name('catalog.add');

// Подобрать из коллекции: что из нужного уже есть, чего не хватает, и
// добавить, взяв недостающее у свободных деталей.
Route::prefix('/catalog/{type}/{id}/pick')
    ->where(['type' => '[A-Z]'])
    ->controller(PickController::class)
    ->group(function () {
        Route::get('/', 'show')->name('catalog.pick');
        Route::get('/export', 'export')->name('catalog.pick.export');
        Route::get('/plan', 'plan')->name('catalog.pick.plan');
        Route::post('/add', 'add')->name('catalog.pick.add');
    });


/*
 * The collection is not a section of its own: a thing is filed by what it is.
 * Sets live here, and so do gear, books and paper catalogs — they have no
 * section of their own and one owns them whole, like a set. Parts and
 * minifigures get sections of their own.
 */
Route::get('/sets', [SetsController::class, 'index'])->name('sets.index');
// Выгрузка объявляется раньше /sets/{entry}, иначе «export» прочитался бы как
// номер экземпляра.
Route::get('/sets/export', [SetsController::class, 'export'])->name('sets.export');
Route::get('/sets/{entry}', [SetsController::class, 'show'])->name('sets.show');
Route::patch('/sets/{entry}', [SetsController::class, 'update'])->name('sets.update');
Route::delete('/sets/{entry}', [SetsController::class, 'destroy'])->name('sets.destroy');
// Недостача одной группы экземпляра — деталей, фигурок, поднаборов — со
// всем, что внутри неё.
// Свободные партии с тем, чего в экземпляре недостаёт. Объявлено раньше
// выгрузки группы, хотя спутать их нельзя: группа — одна заглавная буква.
Route::get('/sets/{entry}/shortage/loose', [SetsController::class, 'shortageInLoose'])
    ->name('sets.shortage.loose');
Route::get('/sets/{entry}/shortage/{group}', [SetsController::class, 'shortage'])
    ->where('group', '[A-Z]')
    ->name('sets.shortage');
// Расформировать: детали и фигурки — в свободные. Сначала спрашивают, что
// получится, и только потом делают.
Route::get('/sets/{entry}/partout', [SetsController::class, 'partOutPreview'])->name('sets.partout.preview');
Route::post('/sets/{entry}/partout', [SetsController::class, 'partOut'])->name('sets.partout');

/*
 * Parts are counted, not owned in copies: the same brick sits in several
 * boxes at once, so this section lists totals per part and colour. A loose
 * lot is the exception — bought on some day, kept in some place — and has a
 * page of its own, like a standalone minifigure.
 *
 * The lot routes are declared first: /parts/copy/12 has the shape of
 * /parts/{id}/{color} and would be read as a part called "copy".
 */
Route::get('/parts', [PartsController::class, 'index'])->name('parts.index');
Route::get('/parts/export', [PartsController::class, 'export'])->name('parts.export');
Route::get('/parts/copy/{entry}', [PartsController::class, 'copy'])->name('parts.copy');
Route::patch('/parts/copy/{entry}', [PartsController::class, 'update'])->name('parts.update');
Route::patch('/parts/copy/{entry}/qty', [PartsController::class, 'resize'])->name('parts.resize');
Route::delete('/parts/copy/{entry}', [PartsController::class, 'destroy'])->name('parts.destroy');
Route::get('/parts/{id}/{color}', [PartsController::class, 'show'])
    ->where('color', '[0-9]+')
    ->name('parts.show');

/*
 * Minifigures are collapsed to one entry per figure in the list, because "do I
 * have this one" is the question. A standalone copy still keeps a page of its
 * own: what was paid for it and when belongs to the copy, not to the figure.
 *
 * The copy route is declared first, or "copy" would be read as a figure id.
 */
Route::get('/minifigures', [MinifiguresController::class, 'index'])->name('minifigures.index');
Route::get('/minifigures/export', [MinifiguresController::class, 'export'])->name('minifigures.export');
Route::get('/minifigures/copy/{entry}', [MinifiguresController::class, 'copy'])->name('minifigures.copy');
Route::patch('/minifigures/copy/{entry}', [MinifiguresController::class, 'update'])->name('minifigures.update');
Route::delete('/minifigures/copy/{entry}', [MinifiguresController::class, 'destroy'])->name('minifigures.destroy');
Route::get('/minifigures/{id}', [MinifiguresController::class, 'show'])->name('minifigures.show');

/*
 * An assembly is a group of loose parts with a name of its own and no catalog
 * counterpart. Its section is separate because a thing is filed by what it is,
 * and an assembly is not a set: nothing in it has an item number to look up.
 *
 * Parts move in from the loose pile and back out to it; nothing is created or
 * destroyed on the way, which is why those routes live here rather than under
 * the catalog.
 */
Route::get('/assemblies', [AssembliesController::class, 'index'])->name('assemblies.index');
Route::post('/assemblies', [AssembliesController::class, 'store'])->name('assemblies.store');
Route::get('/assemblies/{entry}', [AssembliesController::class, 'show'])->name('assemblies.show');
Route::patch('/assemblies/{entry}', [AssembliesController::class, 'update'])->name('assemblies.update');
Route::delete('/assemblies/{entry}', [AssembliesController::class, 'destroy'])->name('assemblies.destroy');

// Опись — чтобы собрать такую же, недостача — чтобы дособрать эту.
Route::get('/assemblies/{entry}/export/{kind}', [AssembliesController::class, 'export'])
    ->where('kind', 'inventory|shortage')
    ->name('assemblies.export');

Route::get('/assemblies/{entry}/shortage/loose', [AssembliesController::class, 'shortageInLoose'])
    ->name('assemblies.shortage.loose');
Route::get('/assemblies/{entry}/loose', [AssembliesController::class, 'loose'])->name('assemblies.loose');
Route::post('/assemblies/{entry}/parts', [AssembliesController::class, 'addPart'])->name('assemblies.parts.add');
Route::patch('/assemblies/{entry}/parts/{item}', [AssembliesController::class, 'updatePart'])
    ->name('assemblies.parts.update');
Route::delete('/assemblies/{entry}/parts/{item}', [AssembliesController::class, 'removePart'])
    ->name('assemblies.parts.remove');

Route::post('/assemblies/{entry}/image', [AssembliesController::class, 'storeImage'])
    ->name('assemblies.image.store');
Route::delete('/assemblies/{entry}/image', [AssembliesController::class, 'destroyImage'])
    ->name('assemblies.image.destroy');
Route::post('/assemblies/{entry}/instruction', [AssembliesController::class, 'storeInstruction'])
    ->name('assemblies.instruction.store');
Route::delete('/assemblies/{entry}/instruction', [AssembliesController::class, 'destroyInstruction'])
    ->name('assemblies.instruction.destroy');

/*
 * Желаемое — не раздел коллекции: им не владеют. Список без меты, строка
 * которого ведёт обратно в справочник, поэтому своей детальной страницы у
 * желания нет.
 */
Route::get('/wishlist', [WishlistController::class, 'index'])->name('wishlist.index');
Route::get('/wishlist/export', [WishlistController::class, 'export'])->name('wishlist.export');
Route::post('/wishlist', [WishlistController::class, 'store'])->name('wishlist.store');
Route::delete('/wishlist/{wish}', [WishlistController::class, 'destroy'])->name('wishlist.destroy');

// A lot belongs to a copy of anything, so it sits outside the sections.
Route::patch('/lots/{item}', [LotController::class, 'updateLost'])->name('lots.lost');
Route::patch('/lots/{item}/note', [LotController::class, 'updateNote'])->name('lots.note');

/*
 * Settings and the internal dictionaries.
 */
/*
 * Сводка по коллекции: считается на лету из тех же таблиц, что и разделы.
 */
Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics');

/*
 * Импорт из файла BrickLink XML. Разбор и добавление — разные маршруты: первый
 * только читает и показывает, второй создаёт отмеченное.
 */
Route::get('/import', [ImportController::class, 'index'])->name('import');
Route::post('/import/parse', [ImportController::class, 'parse'])->name('import.parse');
Route::post('/import', [ImportController::class, 'store'])->name('import.store');

Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
Route::patch('/settings', [SettingsController::class, 'update'])->name('settings.update');

Route::post('/settings/catalog', [SettingsController::class, 'refreshCatalog'])
    ->name('settings.catalog.refresh');

Route::get('/settings/catalog', [SettingsController::class, 'catalogStatus'])
    ->name('settings.catalog.status');

// Пересборка описей по свежему справочнику: руками, когда человек решил, что
// справочник теперь правее его экземпляров.
Route::post('/settings/inventories', [SettingsController::class, 'refreshInventories'])
    ->name('settings.inventories.refresh');

// Неудачные картинки — на ближайший прогон службы, не дожидаясь их срока.
Route::post('/settings/images/retry', [SettingsController::class, 'retryImages'])
    ->name('settings.images.retry');

// Отвечает ли служба распознавания: пустой запрос без данных, поэтому доступен
// и до того, как функцию включили.
Route::get('/settings/recognition', [RecognitionController::class, 'health'])
    ->name('settings.recognition.status');

Route::patch('/settings/links/{link}', [SettingsController::class, 'updateLink'])
    ->name('settings.links.update');

Route::post('/settings/dictionary/{kind}', [DictionaryController::class, 'store'])
    ->name('dictionary.store');
Route::patch('/settings/dictionary/{kind}/{id}', [DictionaryController::class, 'update'])
    ->name('dictionary.update');
Route::delete('/settings/dictionary/{kind}/{id}', [DictionaryController::class, 'destroy'])
    ->name('dictionary.destroy');

Route::post('/locale', function (Request $request) {
    $validated = $request->validate([
        'locale' => ['required', 'string', 'in:'.implode(',', SetLocale::SUPPORTED)],
    ]);

    $request->session()->put('locale', $validated['locale']);

    // Язык переключают со страницы настроек и больше ниоткуда, поэтому адрес
    // назван прямо: back() под панелью Home Assistant уводит в корень, и смена
    // языка выглядела бы как выброс на главную.
    return to_route('settings');
})->name('locale.set');
