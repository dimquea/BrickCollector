<?php

namespace App\Collection\Queries;

use App\Collection\Export\Shortage;
use App\Collection\Models\Entry;
use Illuminate\Support\Facades\DB;

/**
 * Loose lots holding parts that a set or an assembly is missing.
 *
 * What is missing is read by the same rule as the shortage export, over the
 * whole tree: a part counts by its own shortage wherever it sits, a figure or
 * a subset lost whole is one line of its own and its parts do not count, and
 * anything that is not a part is left out — a figure is not looked for in the
 * loose parts. So the dialog promises exactly what the file would ask to buy.
 *
 * One row per lot, not per part: a lot is what the owner goes and opens. What
 * is itself marked missing in a lot is not there to be found.
 */
class ShortageInLoose
{
    public function __construct(private readonly EntryContents $contents) {}

    /** @return array<int, array<string, mixed>> */
    public function of(Entry $entry): array
    {
        $needed = [];

        foreach (Shortage::of($this->contents->tree($entry)) as $row) {
            if ($row['type'] === 'P') {
                $needed[$row['id'].'/'.$row['color']] = $row['qty'];
            }
        }

        if ($needed === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map(fn (string $key) => substr($key, 0, strrpos($key, '/')), array_keys($needed))));

        $lots = collect();

        // Chunked: a big set can be short of more part numbers than SQLite
        // takes placeholders in one statement.
        foreach (array_chunk($ids, 500) as $chunk) {
            $lots = $lots->concat(DB::table('collection_items as ci')
                ->join('collection_entries as e', 'e.id', '=', 'ci.entry_id')
                ->leftJoin('bl_items as i', fn ($join) => $join
                    ->on('i.type', '=', 'ci.item_type')
                    ->on('i.id', '=', 'ci.item_id'))
                ->leftJoin('bl_colors as c', 'c.id', '=', 'ci.color_id')
                ->where('e.item_type', 'P')
                ->whereNull('ci.parent_id')
                ->where('ci.item_type', 'P')
                ->whereIn('ci.item_id', $chunk)
                ->whereRaw('ci.qty - ci.lost_qty > 0')
                ->get([
                    'e.id as entry_id',
                    'e.acquired_at',
                    'ci.item_id',
                    'ci.color_id',
                    DB::raw('COALESCE(i.name, ci.item_id) as name'),
                    'c.name as color_name',
                    'c.rgb as color_rgb',
                    DB::raw('ci.qty - ci.lost_qty as qty'),
                ]));
        }

        // The part number alone over-fetches: the colour is checked here.
        $lots = $lots->filter(fn (object $lot) => isset($needed[$lot->item_id.'/'.$lot->color_id]));

        $tags = DB::table('entry_tags')
            ->join('ref_tags as t', 't.id', '=', 'entry_tags.tag_id')
            ->whereIn('entry_tags.entry_id', $lots->pluck('entry_id')->unique()->values())
            ->orderBy('t.sort')
            ->get(['entry_tags.entry_id', 't.name', 't.color'])
            ->groupBy('entry_id');

        return $lots
            ->sort(fn (object $a, object $b) => [$a->name, $a->item_id, $a->color_name, $a->acquired_at === null, $a->acquired_at, $a->entry_id]
                <=> [$b->name, $b->item_id, $b->color_name, $b->acquired_at === null, $b->acquired_at, $b->entry_id])
            ->map(fn (object $lot) => [
                'entry_id' => (int) $lot->entry_id,
                'item_id' => $lot->item_id,
                'color_id' => (int) $lot->color_id,
                'name' => $lot->name,
                'color_name' => $lot->color_name,
                'color_rgb' => $lot->color_rgb,
                'qty' => (int) $lot->qty,
                'needed' => $needed[$lot->item_id.'/'.$lot->color_id],
                'tags' => collect($tags->get($lot->entry_id, []))
                    ->map(fn (object $tag) => ['name' => $tag->name, 'color' => $tag->color])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }
}
