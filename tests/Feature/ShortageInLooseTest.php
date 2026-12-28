<?php

namespace Tests\Feature;

use App\Collection\Models\Entry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «Найти в свободных»: свободные партии с тем, чего недостаёт в наборе или
 * сборке.
 *
 * Недостача читается по правилу выгрузки, по всему дереву: фигурка,
 * потерянная целиком, ищется как фигурка, а не деталями; у которой не хватает
 * одной детали — этой деталью. Партия — строкой своей, со своими тегами.
 */
class ShortageInLooseTest extends TestCase
{
    use RefreshDatabase;

    private Entry $set;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('bl_item_types')->insert([
            ['code' => 'S', 'name' => 'Set'],
            ['code' => 'M', 'name' => 'Minifigure'],
            ['code' => 'P', 'name' => 'Part'],
        ]);

        DB::table('bl_colors')->insert([
            ['id' => 11, 'name' => 'Black', 'rgb' => '2E2E2E'],
            ['id' => 5, 'name' => 'Red', 'rgb' => 'B30006'],
        ]);

        DB::table('bl_items')->insert([
            ['type' => 'P', 'id' => '3001', 'name' => 'Brick 2 x 4'],
            ['type' => 'P', 'id' => '3626', 'name' => 'Minifigure, Head'],
        ]);

        $this->set = Entry::create(['item_type' => 'S', 'item_id' => '1000-1']);
    }

    /** @param array<string, mixed> $attributes */
    private function row(Entry $entry, array $attributes): int
    {
        return DB::table('collection_items')->insertGetId(array_merge([
            'entry_id' => $entry->id, 'item_type' => 'P', 'color_id' => 11, 'qty' => 1, 'lost_qty' => 0, 'counts' => 1,
        ], $attributes));
    }

    private function lot(string $item, int $color, int $qty, int $lost = 0, ?string $acquired = null): Entry
    {
        $lot = Entry::create(['item_type' => 'P', 'item_id' => $item, 'color_id' => $color, 'acquired_at' => $acquired]);

        $this->row($lot, ['item_id' => $item, 'color_id' => $color, 'qty' => $qty, 'lost_qty' => $lost]);

        return $lot;
    }

    /** @return array<int, array<string, mixed>> */
    private function found(?Entry $entry = null): array
    {
        $entry ??= $this->set;
        $path = $entry->isAssembly() ? 'assemblies' : 'sets';

        return $this->getJson("/{$path}/{$entry->id}/shortage/loose")->assertOk()->json('lots');
    }

    public function test_it_lists_each_loose_lot_of_a_missing_part_in_that_colour(): void
    {
        $this->row($this->set, ['item_id' => '3001', 'qty' => 4, 'lost_qty' => 3]);

        $newer = $this->lot('3001', 11, 2, acquired: '2026-05-01');
        $older = $this->lot('3001', 11, 6, acquired: '2025-01-10');
        $this->lot('3001', 5, 9);           // другой цвет — не то
        $this->lot('3626', 11, 9);          // не недостаёт

        $lots = $this->found();

        $this->assertSame([$older->id, $newer->id], array_column($lots, 'entry_id'));
        $this->assertSame([6, 2], array_column($lots, 'qty'));
        $this->assertSame([3, 3], array_column($lots, 'needed'));
        $this->assertSame('Brick 2 x 4', $lots[0]['name']);
        $this->assertSame('Black', $lots[0]['color_name']);
    }

    public function test_a_lot_brings_its_tags(): void
    {
        $this->row($this->set, ['item_id' => '3001', 'lost_qty' => 1]);
        $lot = $this->lot('3001', 11, 2);

        $tag = DB::table('ref_tags')->insertGetId(['name' => 'Bag 4', 'color' => 'info', 'sort' => 1]);
        DB::table('entry_tags')->insert(['entry_id' => $lot->id, 'tag_id' => $tag]);

        $this->assertSame([['name' => 'Bag 4', 'color' => 'info']], $this->found()[0]['tags']);
    }

    public function test_what_is_missing_in_the_lot_itself_is_not_there_to_be_found(): void
    {
        $this->row($this->set, ['item_id' => '3001', 'lost_qty' => 1]);

        $this->lot('3001', 11, 3, lost: 3);
        $partly = $this->lot('3001', 11, 3, lost: 1);

        $lots = $this->found();

        $this->assertSame([$partly->id], array_column($lots, 'entry_id'));
        $this->assertSame(2, $lots[0]['qty']);
    }

    public function test_a_part_missing_from_a_figure_inside_the_set_is_looked_for(): void
    {
        $figure = $this->row($this->set, ['item_type' => 'M', 'item_id' => 'fig', 'color_id' => 0]);
        $this->row($this->set, [
            'item_id' => '3626', 'parent_id' => $figure, 'parent_item_type' => 'M', 'lost_qty' => 1,
        ]);
        $this->lot('3626', 11, 4);

        $this->assertSame(['3626'], array_column($this->found(), 'item_id'));
    }

    public function test_a_figure_lost_whole_is_not_looked_for_by_its_parts(): void
    {
        $figure = $this->row($this->set, ['item_type' => 'M', 'item_id' => 'fig', 'color_id' => 0, 'lost_qty' => 1]);
        $this->row($this->set, [
            'item_id' => '3626', 'parent_id' => $figure, 'parent_item_type' => 'M', 'lost_qty' => 1,
        ]);
        $this->lot('3626', 11, 4);

        $this->assertSame([], $this->found());
    }

    public function test_an_alternate_is_not_missing(): void
    {
        $this->row($this->set, ['item_id' => '3001', 'lost_qty' => 1, 'counts' => 0, 'is_alternate' => 1]);
        $this->lot('3001', 11, 4);

        $this->assertSame([], $this->found());
    }

    public function test_an_assembly_finds_its_missing_parts_in_the_loose_pile(): void
    {
        $assembly = Entry::create(['item_type' => null, 'name' => 'Castle wall']);
        $this->row($assembly, ['item_id' => '3001', 'qty' => 10, 'lost_qty' => 3]);
        $lot = $this->lot('3001', 11, 5);

        $lots = $this->found($assembly);

        $this->assertSame([$lot->id], array_column($lots, 'entry_id'));
        $this->assertSame(3, $lots[0]['needed']);
    }

    public function test_each_kind_answers_only_on_its_own_route(): void
    {
        $lot = $this->lot('3001', 11, 1);
        $assembly = Entry::create(['item_type' => null, 'name' => 'Castle wall']);

        $this->getJson("/sets/{$lot->id}/shortage/loose")->assertNotFound();
        $this->getJson("/sets/{$assembly->id}/shortage/loose")->assertNotFound();
        $this->getJson("/assemblies/{$this->set->id}/shortage/loose")->assertNotFound();
    }

    public function test_the_group_export_still_answers_beside_it(): void
    {
        $this->row($this->set, ['item_id' => '3001', 'lost_qty' => 1]);

        $this->get("/sets/{$this->set->id}/shortage/P?as=inventory")->assertOk();
    }
}
