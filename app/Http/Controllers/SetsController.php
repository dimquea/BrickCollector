<?php

namespace App\Http\Controllers;

use App\Catalog\Models\Item as CatalogItem;
use App\Collection\Actions\PartOut;
use App\Collection\Actions\UpdateEntryMeta;
use App\Collection\Export\Export;
use App\Collection\Export\Shortage;
use App\Collection\Models\Entry;
use App\Collection\Models\Source;
use App\Collection\Models\Status;
use App\Collection\Models\Storage;
use App\Collection\Models\Tag;
use App\Collection\Queries\EntryContents;
use App\Collection\Queries\ShortageInLoose;
use App\Collection\Queries\EntryFacets;
use App\Collection\Queries\SearchEntries;
use App\Support\ExternalLinks;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use App\Http\ListFilters;
use App\Http\ListSort;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owned sets, and everything else that is neither a part nor a minifigure.
 *
 * Gear, books and paper catalogs have no section of their own and are things
 * one owns as a whole, like a set, so they live here rather than nowhere.
 */
class SetsController extends Controller
{
    /** Everything except parts and minifigures, which have their own sections. */
    public const TYPES = ['S', 'G', 'B', 'C'];

    public function index(Request $request, SearchEntries $search): Response
    {
        $filters = $this->filters($request);
        $sort = $this->sort($request);

        $entries = $search->filters($filters)
            ->sort($sort)
            ->ofTypes(self::TYPES)
            ->paginate(Settings::perPage('sets'));

        // Type, theme and year come from what is owned, not from the catalog:
        // a filter that can only return nothing is worse than no filter.
        $facets = (new EntryFacets(self::TYPES, $filters['theme_id'] ?? null))->all();

        return Inertia::render('Sets/Index', [
            'cardSize' => Settings::cardSize('sets'),
            'filters' => $filters,
            'sort' => $sort,
            'entries' => $entries->through(fn (Entry $entry) => $this->card($entry)),
            'itemTypes' => $facets['types'],
            'themes' => $facets['themes'],
            'subthemes' => $facets['subthemes'],
            'themeRoot' => $facets['themeRoot'],
            'years' => $facets['years'],
            'statuses' => $this->statuses(),
            'tags' => Tag::orderBy('sort')->get(['id', 'name', 'color']),
        ]);
    }

    /**
     * Опись коллекции в BrickLink XML, по текущему фильтру.
     *
     * Одинаковые копии сворачиваются в одну строку с количеством: опись
     * отвечает на «сколько у меня», а не «какие это экземпляры». Всё, чем копии
     * различаются, — день покупки, цена, коробка — в этот формат не идёт вовсе.
     */
    public function export(Request $request, SearchEntries $search): HttpResponse
    {
        $copies = $search->filters($this->filters($request))
            ->sort($this->sort($request))
            ->ofTypes(self::TYPES)
            ->all();

        // Склад — каждый экземпляр своей строкой: у двух одинаковых наборов
        // бывают разные цена, состояние и полнота.
        $kind = Export::kind($request);

        if (Export::isStock($kind)) {
            return Export::stock($kind, $copies->pluck('id'), 'sets');
        }

        $items = $copies
            ->groupBy(fn (Entry $entry) => $entry->item_type.'/'.$entry->item_id)
            ->map(fn ($group) => [
                'type' => $group->first()->item_type,
                'id' => $group->first()->item_id,
                'qty' => $group->count(),
            ]);

        return Export::respond($kind, $items, 'sets');
    }

    /**
     * Недостача одной группы экземпляра, со всем, что внутри неё.
     *
     * Группа — та же, что на странице: детали, фигурки, поднаборы. Внутри
     * поднабора лежат пакеты, внутри пакетов фигурки, и выгружается всё
     * поддерево, а не только верхние строки. По умолчанию — список желаемого:
     * за этой кнопкой идут докупать.
     */
    public function shortage(Request $request, Entry $entry, string $group, EntryContents $contents): HttpResponse
    {
        abort_unless(in_array($entry->item_type, self::TYPES, true), 404);

        $lots = array_values(array_filter($contents->tree($entry), fn (array $lot) => $lot['type'] === $group));

        $rows = array_map(fn (array $row) => $row + [
            // Откуда недостаёт: в магазине это разница между «взять одну» и
            // «взять три».
            'remarks' => $entry->item_id,
        ], Shortage::of($lots));

        return Export::respond(Export::kind($request, 'wanted'), $rows, 'shortage-'.$entry->item_id);
    }

    /** Loose lots holding what this copy is missing, for the dialog. */
    public function shortageInLoose(Entry $entry, ShortageInLoose $query): JsonResponse
    {
        abort_unless(in_array($entry->item_type, self::TYPES, true), 404);

        return response()->json(['lots' => $query->of($entry)]);
    }

    public function show(Entry $entry, EntryContents $contents): Response|RedirectResponse
    {
        // Loose parts and standalone figures have pages of their own. A link
        // from before they did still lands in the right place.
        if ($entry->item_type === 'P') {
            return to_route('parts.copy', $entry);
        }

        if ($entry->item_type === 'M') {
            return to_route('minifigures.copy', $entry);
        }

        if ($entry->isAssembly()) {
            return to_route('assemblies.show', $entry);
        }

        $catalogItem = CatalogItem::with('theme')
            ->where('type', $entry->item_type)
            ->where('id', $entry->item_id)
            ->first();

        return Inertia::render('Sets/Show', [
            'links' => ExternalLinks::for($entry->item_type, $entry->item_id, (int) $entry->color_id),
            'entry' => [
                'id' => $entry->id,
                'type' => $entry->item_type,
                'item_id' => $entry->item_id,
                'name' => $catalogItem->name ?? $entry->name ?? $entry->item_id,
                'year' => $catalogItem->year ?? null,
                'theme' => $catalogItem?->theme?->path,
                'image_color_id' => (int) ($entry->color_id ?? $catalogItem->image_color_id ?? 0),
                'color_id' => $entry->color_id === null ? null : (int) $entry->color_id,
                'flag_incomplete' => $entry->flag_incomplete,
                'flag_missing_figs' => $entry->flag_missing_figs,
                'status_codes' => $entry->statuses()->pluck('ref_statuses.code')->filter()->values(),
            ],
            'meta' => [
                'acquired_at' => $entry->acquired_at?->format('Y-m-d'),
                'price' => $entry->price,
                'source_id' => $entry->source_id,
                'storage_id' => $entry->storage_id,
                'note' => $entry->note,
                'is_used' => $entry->is_used,
                'status_ids' => $entry->statuses()->pluck('ref_statuses.id')->all(),
                'tag_ids' => $entry->tags()->pluck('ref_tags.id')->all(),
            ],
            'dictionaries' => [
                'sources' => Source::where('is_active', true)->orderBy('sort')->get(['id', 'name']),
                'storages' => Storage::where('is_active', true)->orderBy('sort')->get(['id', 'name']),
                'tags' => Tag::orderBy('sort')->get(['id', 'name', 'color']),
                'statuses' => $this->statuses(),
            ],
            'currency' => Settings::currency(),
            'contents' => $contents->tree($entry),
        ]);
    }

    public function update(Request $request, Entry $entry, UpdateEntryMeta $update): JsonResponse
    {
        $validated = $request->validate([
            'acquired_at' => ['nullable', 'date'],
            // Minor units, so an integer. The interface converts.
            'price' => ['nullable', 'integer', 'min:0'],
            'source_id' => ['nullable', 'integer', 'exists:ref_sources,id'],
            'storage_id' => ['nullable', 'integer', 'exists:ref_storages,id'],
            'note' => ['nullable', 'string', 'max:5000'],
            'is_used' => ['sometimes', 'boolean'],
            'status_ids' => ['array'],
            'status_ids.*' => ['integer', 'exists:ref_statuses,id'],
            'tag_ids' => ['array'],
            'tag_ids.*' => ['integer', 'exists:ref_tags,id'],
        ]);

        $update->handle($entry, $validated);

        return response()->json(['message' => __('app.collection.saved')]);
    }

    public function destroy(Entry $entry): RedirectResponse
    {
        // The tree goes with it: collection_items cascades on delete.
        $entry->delete();

        return to_route('sets.index')->with('flash', ['message' => __('app.collection.removed')]);
    }

    /** Что получится при расформировании — для подтверждения, без записи. */
    public function partOutPreview(Entry $entry, PartOut $partOut): JsonResponse
    {
        abort_unless($entry->item_type === 'S', 404);

        $summary = $partOut->preview($entry);

        return response()->json($summary + ['message' => $this->partOutMessage('app.partout.confirm', $summary)]);
    }

    /**
     * Расформировать набор: детали и фигурки — в свободные.
     *
     * Возвращаемся в список наборов, как и после удаления: этого набора больше
     * нет, а куда что легло, говорит сообщение.
     */
    public function partOut(Entry $entry, PartOut $partOut): RedirectResponse
    {
        abort_unless($entry->item_type === 'S', 404);

        $summary = $partOut->handle($entry);

        return to_route('sets.index')->with('flash', [
            'message' => $this->partOutMessage('app.partout.done', $summary),
        ]);
    }

    /** @param  array{parts: int, lots: int, figures: int, others: int, lost: int}  $summary */
    private function partOutMessage(string $key, array $summary): string
    {
        $lines = [__($key, [
            'parts' => trans_choice('app.partout.parts', $summary['parts'], ['count' => $summary['parts']]),
            'lots' => trans_choice('app.partout.lots', $summary['lots'], ['count' => $summary['lots']]),
        ])];

        if ($summary['figures'] > 0) {
            $lines[] = trans_choice('app.partout.figures', $summary['figures'], ['count' => $summary['figures']]);
        }

        if ($summary['others'] > 0) {
            $lines[] = trans_choice('app.partout.others', $summary['others'], ['count' => $summary['others']]);
        }

        if ($summary['lost'] > 0) {
            $lines[] = trans_choice('app.partout.lost', $summary['lost'], ['count' => $summary['lost']]);
        }

        return implode(' ', $lines);
    }

    /**
     * Список и выгрузка спрашивают об одном и том же, поэтому и фильтр читают
     * одними правилами: разойдись они, выгрузка отдала бы не то, что на экране.
     *
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        return ListFilters::read($request, [
            'q' => ['string', 'max:120'],
            'type' => ['string', 'in:'.implode(',', self::TYPES)],
            'theme_id' => ['integer'],
            'year' => ['integer', 'min:1949', 'max:'.(date('Y') + 1)],
            'status_id' => ['integer'],
            'tag_id' => ['integer'],
        ], switches: ['incomplete', 'missing_figs', 'used']);
    }

    /**
     * «added» — не поле, а порядок заведения: последнее заведённое сверху.
     * Пока коллекция наполняется, это самый полезный порядок.
     *
     * @return array{by: string, dir: string}
     */
    private function sort(Request $request): array
    {
        return ListSort::read($request, ['id', 'name', 'year', 'parts', 'figures'], 'added', 'desc');
    }

    /**
     * A seeded status shows a translated label, so the language of the
     * interface wins over the language of whoever installed the service.
     *
     * @return array<int, array<string, mixed>>
     */
    private function statuses(): array
    {
        return Status::orderBy('sort')->get()->map(fn (Status $status) => [
            'id' => $status->id,
            'code' => $status->code,
            'name' => $status->code ? __('app.status.'.$status->code) : $status->name,
        ])->all();
    }

    /** @return array<string, mixed> */
    private function card(Entry $entry): array
    {
        return [
            'id' => $entry->id,
            'type' => $entry->item_type,
            'item_id' => $entry->item_id,
            'name' => $entry->item_name ?? $entry->name ?? $entry->item_id,
            'year' => $entry->year,
            'theme' => $entry->theme,
            // Цвет экземпляра, если он у него есть: аксессуар бывает цветным,
            // и показывать его картинкой из справочника значило бы показывать
            // чужой цвет.
            'image_color_id' => (int) ($entry->color_id ?? $entry->image_color_id ?? 0),
            'flag_incomplete' => $entry->flag_incomplete,
            'flag_missing_figs' => $entry->flag_missing_figs,
            // Codes rather than ids: the card shows an icon per known status,
            // and an icon has to be chosen by meaning, not by row number.
            'status_codes' => $entry->statuses()->pluck('ref_statuses.code')->filter()->values(),
            'tags' => $entry->tags()->where('show_in_list', true)->get(['ref_tags.name', 'ref_tags.color']),
        ];
    }
}
