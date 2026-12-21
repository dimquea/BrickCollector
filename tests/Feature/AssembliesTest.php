<?php

namespace Tests\Feature;

use App\Collection\Models\Entry;
use App\Collection\Queries\PartTotals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Assemblies: a group of loose parts with a name of its own.
 *
 * The rule every test here circles: moving parts in and out changes where they
 * are, never how many there are.
 */
class AssembliesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('bl_item_types')->insert([
            ['code' => 'S', 'name' => 'Set'],
            ['code' => 'P', 'name' => 'Part'],
        ]);

        DB::table('bl_colors')->insert([
            ['id' => 11, 'name' => 'Black', 'rgb' => '2E2E2E'],
            ['id' => 5, 'name' => 'Red', 'rgb' => 'B30006'],
        ]);

        foreach ([['S', 'set-a'], ['P', 'brick'], ['P', 'other']] as [$type, $id]) {
            DB::table('bl_items')->insert([
                'type' => $type, 'id' => $id, 'name' => ucfirst($id),
                'image_color_id' => 11, 'has_inventory' => 0,
            ]);
        }
    }

    private function assembly(string $name = 'Moon base'): Entry
    {
        return Entry::create(['name' => $name, 'flag_incomplete' => false, 'flag_missing_figs' => false]);
    }

    private function lot(int $qty, int $lost = 0, ?string $acquired = null, string $itemId = 'brick'): Entry
    {
        $lot = Entry::create([
            'item_type' => 'P', 'item_id' => $itemId, 'color_id' => 11, 'acquired_at' => $acquired,
        ]);

        DB::table('collection_items')->insert([
            'entry_id' => $lot->id, 'item_type' => 'P', 'item_id' => $itemId, 'color_id' => 11,
            'qty' => $qty, 'lost_qty' => $lost, 'counts' => 1,
        ]);

        return $lot;
    }

    private function rows(Entry $entry): \Illuminate\Support\Collection
    {
        return DB::table('collection_items')->where('entry_id', $entry->id)->get();
    }

    /**
     * Карточка и список считают ровно то, что показано в таблице состава.
     *
     * Составные детали — торс с руками, ноги в сборе — прежде раскладывались
     * внутрь, и их части оказывались отдельными строками. Считались они наравне
     * со своим узлом, и сборка из семи деталей объявляла четырнадцать: строки
     * есть, а в таблице их не видно, потому что там только корневые.
     *
     * Причина устранена, но условие остаётся сторожем: деталь внутри детали не
     * в счёт, откуда бы она ни взялась.
     */
    public function test_a_piece_of_a_composite_part_is_not_counted_beside_it(): void
    {
        $assembly = $this->assembly();

        $rootId = DB::table('collection_items')->insertGetId([
            'entry_id' => $assembly->id, 'item_type' => 'P', 'item_id' => 'brick', 'color_id' => 11,
            'qty' => 2, 'lost_qty' => 0, 'counts' => 1,
        ]);

        DB::table('collection_items')->insert([
            'entry_id' => $assembly->id, 'parent_id' => $rootId, 'parent_item_type' => 'P',
            'item_type' => 'P', 'item_id' => 'other', 'color_id' => 11,
            'qty' => 3, 'lost_qty' => 0, 'counts' => 1,
        ]);

        $this->get('/assemblies/'.$assembly->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('totals.parts', 2)
                // Таблица показывает корневые строки, и число над ней должно
                // совпадать с тем, что под ним перечислено.
                ->has('parts', 1));

        $this->get('/assemblies')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('assemblies.data.0.parts', 2));
    }

    public function test_an_assembly_is_created_with_a_name_and_opens_its_page(): void
    {
        $this->post('/assemblies', ['name' => 'Moon base'])
            ->assertRedirect('/assemblies/'.Entry::first()->id);

        $entry = Entry::first();

        $this->assertNull($entry->item_type, 'an assembly has no catalogue counterpart');
        $this->assertSame('Moon base', $entry->name);

        $this->get('/assemblies/'.$entry->id)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Assemblies/Show')->where('entry.name', 'Moon base'));

        $this->post('/assemblies', ['name' => ''])->assertSessionHasErrors('name');
    }

    public function test_taking_parts_moves_them_out_of_the_loose_pile(): void
    {
        $assembly = $this->assembly();
        $lot = $this->lot(5);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 2,
        ])->assertOk();

        $this->assertSame(2, (int) $this->rows($assembly)->first()->qty);
        $this->assertSame(3, (int) $this->rows($lot)->first()->qty, 'the lot keeps the rest');

        $part = app(PartTotals::class)->one('brick', 11);

        $this->assertSame(5, (int) $part->total, 'the collection holds the same bricks');
        $this->assertSame(2, (int) $part->in_assemblies);
        $this->assertSame(3, (int) $part->loose);
    }

    /** A lot spent to the last brick has nothing left to describe. */
    public function test_a_lot_spent_whole_is_gone(): void
    {
        $assembly = $this->assembly();
        $this->lot(4);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 4,
        ])->assertOk();

        $this->assertSame(1, Entry::count(), 'only the assembly is left');
        $this->assertSame(4, (int) $this->rows($assembly)->first()->qty);
    }

    public function test_the_oldest_lot_is_spent_first(): void
    {
        $assembly = $this->assembly();
        $old = $this->lot(2, 0, '2020-01-01');
        $new = $this->lot(5, 0, '2024-01-01');

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 3,
        ])->assertOk();

        $this->assertNull(Entry::find($old->id), 'the older lot went entirely');
        $this->assertSame(4, (int) $this->rows($new)->first()->qty, 'one brick came out of the newer one');
    }

    /** A brick marked missing is not there to build with. */
    public function test_missing_parts_are_not_available(): void
    {
        $assembly = $this->assembly();
        $lot = $this->lot(5, 2);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 4,
        ])->assertUnprocessable();

        $this->assertSame(5, (int) $this->rows($lot)->first()->qty, 'nothing moved');
        $this->assertCount(0, $this->rows($assembly));
    }

    public function test_lowering_the_quantity_gives_parts_back_as_a_new_lot(): void
    {
        $assembly = $this->assembly();
        $this->lot(5);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 5,
        ])->assertOk();

        $row = $this->rows($assembly)->first();

        $this->patchJson("/assemblies/{$assembly->id}/parts/{$row->id}", ['qty' => 2])->assertOk();

        $lots = Entry::where('item_type', 'P')->get();

        $this->assertCount(1, $lots, 'what came out is a lot of its own');
        $this->assertSame(3, (int) $this->rows($lots->first())->first()->qty);
        $this->assertSame(2, (int) $this->rows($assembly)->first()->qty);
        $this->assertNull($lots->first()->acquired_at, 'a returned brick has no purchase to point at');
    }

    public function test_removing_a_part_gives_all_of_it_back(): void
    {
        $assembly = $this->assembly();
        $this->lot(3);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 3,
        ])->assertOk();

        $row = $this->rows($assembly)->first();

        $this->deleteJson("/assemblies/{$assembly->id}/parts/{$row->id}")->assertOk();

        $this->assertCount(0, $this->rows($assembly));
        $this->assertSame(3, (int) app(PartTotals::class)->one('brick', 11)->loose);
    }

    /** An assembly row of 10 with 3 marked missing: 7 bricks are on the table. */
    private function rowWithMissing(Entry $assembly): object
    {
        $this->lot(10);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 10,
        ])->assertOk();

        $row = $this->rows($assembly)->first();

        $this->patchJson("/lots/{$row->id}", ['lost_qty' => 3])->assertOk();

        return $row;
    }

    /**
     * Only what is on the table goes back. A brick marked missing was never
     * there; returning it made bricks out of nothing — the loose pile grew by
     * every brick the model was still waiting for.
     */
    public function test_removing_a_part_gives_back_only_what_is_there(): void
    {
        $assembly = $this->assembly();
        $row = $this->rowWithMissing($assembly);

        $this->deleteJson("/assemblies/{$assembly->id}/parts/{$row->id}")->assertOk();

        $part = app(PartTotals::class)->one('brick', 11);

        $this->assertSame(7, (int) $part->loose);
        $this->assertSame(7, (int) $part->total, 'the collection holds the bricks it held before');
        $this->assertFalse($assembly->fresh()->flag_incomplete, 'nothing is missing any more');
    }

    /**
     * Lowering the quantity means the model needs fewer: the missing go first,
     * and only what is on the table beyond the new need goes back.
     */
    public function test_lowering_the_quantity_writes_off_the_missing_first(): void
    {
        $assembly = $this->assembly();
        $row = $this->rowWithMissing($assembly);

        // 10 needed, 3 missing → 6 needed: the 3 missing and one more go.
        $this->patchJson("/assemblies/{$assembly->id}/parts/{$row->id}", ['qty' => 6])->assertOk();

        $left = $this->rows($assembly)->first();

        $this->assertSame(6, (int) $left->qty);
        $this->assertSame(0, (int) $left->lost_qty);
        $this->assertSame(1, (int) app(PartTotals::class)->one('brick', 11)->loose);
        $this->assertSame(7, (int) app(PartTotals::class)->one('brick', 11)->total);
        $this->assertFalse($assembly->fresh()->flag_incomplete);
    }

    /** Lowered by less than is missing: the mark shrinks, and nothing goes back. */
    public function test_lowering_within_the_missing_gives_nothing_back(): void
    {
        $assembly = $this->assembly();
        $row = $this->rowWithMissing($assembly);

        $this->patchJson("/assemblies/{$assembly->id}/parts/{$row->id}", ['qty' => 8])->assertOk();

        $left = $this->rows($assembly)->first();

        $this->assertSame(8, (int) $left->qty);
        $this->assertSame(1, (int) $left->lost_qty, 'still one short');
        $this->assertSame(0, Entry::where('item_type', 'P')->count(), 'no empty lot is made');
        $this->assertTrue($assembly->fresh()->flag_incomplete);
    }

    /** A row missing whole has nothing on the table, and makes no lot. */
    public function test_removing_a_part_missing_whole_makes_no_lot(): void
    {
        $assembly = $this->assembly();
        $this->lot(2);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 2,
        ])->assertOk();

        $row = $this->rows($assembly)->first();
        $this->patchJson("/lots/{$row->id}", ['lost_qty' => 2])->assertOk();

        $this->deleteJson("/assemblies/{$assembly->id}/parts/{$row->id}")
            ->assertOk()
            ->assertJson(['message' => __('app.assembly.written_off')]);

        $this->assertSame(0, Entry::where('item_type', 'P')->count());
        $this->assertCount(0, $this->rows($assembly));
    }

    public function test_deleting_an_assembly_returns_only_what_is_there(): void
    {
        $assembly = $this->assembly();
        $this->rowWithMissing($assembly);

        $this->delete('/assemblies/'.$assembly->id)->assertRedirect('/assemblies');

        $this->assertSame(7, (int) app(PartTotals::class)->one('brick', 11)->loose);
    }

    /**
     * A set deleted takes its contents with it: they were the set. An assembly
     * is the other way round — the bricks are still on the table.
     */
    public function test_deleting_an_assembly_returns_its_parts(): void
    {
        $assembly = $this->assembly();
        $this->lot(4);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 4,
        ])->assertOk();

        $this->delete('/assemblies/'.$assembly->id)->assertRedirect('/assemblies');

        $this->assertNull(Entry::find($assembly->id));

        $part = app(PartTotals::class)->one('brick', 11);

        $this->assertSame(4, (int) $part->total);
        $this->assertSame(4, (int) $part->loose);
    }

    public function test_the_name_is_edited_on_the_assembly(): void
    {
        $assembly = $this->assembly();

        $this->patchJson('/assemblies/'.$assembly->id, ['name' => 'Sand crawler'])->assertOk();

        $this->assertSame('Sand crawler', $assembly->fresh()->name);

        $this->patchJson('/assemblies/'.$assembly->id, ['name' => ''])->assertUnprocessable();
    }

    public function test_a_part_bought_for_an_assembly_goes_straight_into_it(): void
    {
        $assembly = $this->assembly();

        $this->post('/catalog/P/brick/add', [
            'qty' => 2, 'color_id' => 11, 'assembly_id' => $assembly->id,
        ])->assertRedirect('/assemblies/'.$assembly->id);

        $this->assertSame(2, (int) $this->rows($assembly)->first()->qty);
        $this->assertSame(1, Entry::count(), 'the lot it arrived as was moved whole, not left behind');
    }

    public function test_the_loose_list_offers_what_can_be_built_with(): void
    {
        $assembly = $this->assembly();
        $this->lot(5, 2);
        $this->lot(3, 0, null, 'other');

        $this->getJson("/assemblies/{$assembly->id}/loose")
            ->assertOk()
            ->assertJsonPath('parts.0.item_id', 'brick')
            ->assertJsonPath('parts.0.available', 3)
            ->assertJsonPath('parts.1.item_id', 'other')
            ->assertJsonCount(2, 'parts')
            ->assertJsonCount(1, 'colours');

        $this->getJson("/assemblies/{$assembly->id}/loose?q=other")
            ->assertOk()
            ->assertJsonCount(1, 'parts');
    }

    public function test_the_part_page_and_the_filter_know_about_assemblies(): void
    {
        $assembly = $this->assembly('Moon base');
        $this->lot(4);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 3,
        ])->assertOk();

        $this->get('/parts/brick/11')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('assemblies', 1)
                ->where('assemblies.0.name', 'Moon base')
                ->where('assemblies.0.qty', 3)
                ->has('loose', 1));

        $this->get('/parts?placement=assembly')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('parts.data', 1));

        $this->get('/parts?placement=minifigure')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('parts.data', 0));
    }

    /** Parts in an assembly used to be counted as if they were in a set. */
    public function test_analytics_counts_assembled_parts_apart(): void
    {
        $assembly = $this->assembly();
        $this->lot(5);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 2,
        ])->assertOk();

        $this->get('/analytics')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('counts.parts.total', 5)
                ->where('counts.parts.assemblies', 2)
                ->where('counts.parts.loose', 3)
                ->where('counts.parts.in_sets', 0));
    }

    public function test_an_assembly_keeps_out_of_the_sets_list_and_old_links_find_it(): void
    {
        $assembly = $this->assembly();

        $this->get('/sets')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('entries.total', 0));

        $this->get('/sets/'.$assembly->id)->assertRedirect('/assemblies/'.$assembly->id);
    }

    public function test_an_assembly_can_be_given_a_picture(): void
    {
        Storage::fake('images');

        $assembly = $this->assembly();

        $this->get('/images/assembly/'.$assembly->id)->assertNotFound();

        // Адрес возврата назван, а не просто «куда-нибудь»: под панелью Home
        // Assistant «назад» оборачивалось корнем, и человек, загрузив картинку,
        // оказывался на главной — картинка сохранена, а выглядело как отказ.
        // Проверка «просто редирект» такое пропускала.
        $this->post("/assemblies/{$assembly->id}/image", [
            'image' => UploadedFile::fake()->image('shelf.jpg'),
        ])->assertRedirect('/assemblies/'.$assembly->id);

        $this->get('/assemblies/'.$assembly->id)
            ->assertInertia(fn ($page) => $page->where('entry.has_image', true));

        $this->get('/images/assembly/'.$assembly->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->delete("/assemblies/{$assembly->id}/image")
            ->assertRedirect('/assemblies/'.$assembly->id);

        $this->get('/images/assembly/'.$assembly->id)->assertNotFound();
    }

    /** Refusals reach the page as errors, which it shows; a picture that silently did not save looked like a bug. */
    public function test_a_picture_too_large_or_not_a_picture_is_refused(): void
    {
        Storage::fake('images');

        $assembly = $this->assembly();

        $this->post("/assemblies/{$assembly->id}/image", [
            'image' => UploadedFile::fake()->image('shelf.jpg')->size(4097),
        ])->assertSessionHasErrors(['image' => __('validation.custom.image.max')]);

        $this->post("/assemblies/{$assembly->id}/image", [
            'image' => UploadedFile::fake()->createWithContent('manual.pdf', '%PDF-1.4'),
        ])->assertSessionHasErrors('image');

        $this->get('/assemblies/'.$assembly->id)
            ->assertInertia(fn ($page) => $page->where('entry.has_image', false));
    }

    /**
     * Instructions are any file, and they always come back as a download
     * under the name they were uploaded with — never shown in the browser,
     * which for an uploaded HTML page would mean running it in our origin.
     */
    public function test_an_assembly_can_be_given_instructions(): void
    {
        Storage::fake('images');

        $assembly = $this->assembly();
        $url = "/files/assembly/{$assembly->id}/instruction";

        $this->get($url)->assertNotFound();
        $this->get('/assemblies/'.$assembly->id)
            ->assertInertia(fn ($page) => $page->where('entry.instruction', null));

        $this->post("/assemblies/{$assembly->id}/instruction", [
            'instruction' => UploadedFile::fake()->createWithContent('Замок.html', '<script>alert(1)</script>'),
        ])->assertRedirect('/assemblies/'.$assembly->id);

        $this->get('/assemblies/'.$assembly->id)
            ->assertInertia(fn ($page) => $page->where('entry.instruction', 'Замок.html'));

        $response = $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertDownload('Zamok.html');

        $this->assertStringContainsString(
            "filename*=utf-8''".rawurlencode('Замок.html'),
            $response->headers->get('Content-Disposition'),
        );

        $this->assertSame(
            '<script>alert(1)</script>',
            file_get_contents($response->baseResponse->getFile()->getPathname()),
        );

        // A second upload replaces the first rather than sitting beside it.
        $this->post("/assemblies/{$assembly->id}/instruction", [
            'instruction' => UploadedFile::fake()->create('manual.pdf', 100, 'application/pdf'),
        ]);

        $this->get('/assemblies/'.$assembly->id)
            ->assertInertia(fn ($page) => $page->where('entry.instruction', 'manual.pdf'));
        $this->assertCount(1, Storage::disk('images')->allFiles('assemblies/instructions'));

        $this->delete("/assemblies/{$assembly->id}/instruction")
            ->assertRedirect('/assemblies/'.$assembly->id);

        $this->get($url)->assertNotFound();
    }

    public function test_instructions_larger_than_ten_megabytes_are_refused(): void
    {
        Storage::fake('images');

        $assembly = $this->assembly();

        $this->post("/assemblies/{$assembly->id}/instruction", [
            'instruction' => UploadedFile::fake()->create('manual.pdf', 10241),
        ])->assertSessionHasErrors('instruction');

        $this->post("/assemblies/{$assembly->id}/instruction", [
            'instruction' => UploadedFile::fake()->create('manual.pdf', 10240),
        ])->assertSessionHasNoErrors();
    }

    public function test_a_hostile_file_name_is_stored_inside_the_assembly(): void
    {
        Storage::fake('images');

        $assembly = $this->assembly();

        $this->post("/assemblies/{$assembly->id}/instruction", [
            'instruction' => UploadedFile::fake()->createWithContent('a:b?c.pdf', 'x'),
        ]);

        $this->assertSame(
            ["assemblies/instructions/{$assembly->id}/a_b_c.pdf"],
            Storage::disk('images')->allFiles('assemblies/instructions'),
        );
        $this->assertSame('instruction', \App\Collection\AssemblyInstructions::safeName('../..'));
        $this->assertSame('evil.php', \App\Collection\AssemblyInstructions::safeName('..\\..\\evil.php'));
        // Not UTF-8: the name is spoilt, the extension survives.
        $this->assertStringEndsWith('.pdf', \App\Collection\AssemblyInstructions::safeName("\xC8\xED.pdf"));
    }

    public function test_deleting_an_assembly_deletes_its_instructions(): void
    {
        Storage::fake('images');

        $assembly = $this->assembly();

        $this->post("/assemblies/{$assembly->id}/instruction", [
            'instruction' => UploadedFile::fake()->create('manual.pdf', 10),
        ]);

        $this->delete('/assemblies/'.$assembly->id);

        $this->assertSame([], Storage::disk('images')->allFiles('assemblies/instructions'));
    }

    /**
     * What an assembly is short of.
     *
     * A custom model is built from what is at hand, and what is not there yet
     * is entered and marked, so the count adds up and the row reads as "still
     * needed". A part can also genuinely go missing from an assembly; the
     * number is the same either way, which is why the analytics keeps it apart
     * from what was lost out of sets.
     */
    public function test_an_assembly_shows_what_it_is_short_of(): void
    {
        $assembly = $this->assembly();
        $this->lot(3);

        $this->postJson("/assemblies/{$assembly->id}/parts", [
            'item_id' => 'brick', 'color_id' => 11, 'qty' => 3,
        ])->assertOk();

        $row = $this->rows($assembly)->first();

        $this->patchJson("/lots/{$row->id}", ['lost_qty' => 2])->assertOk();

        $this->get('/assemblies')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('assemblies.data.0.parts', 3)
                ->where('assemblies.data.0.missing', 2));

        // Одна сборка с недостачей, вторая без: фильтр оставляет первую.
        $this->assembly('Sand crawler');

        $this->get('/assemblies')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('assemblies.data', 2));

        $this->get('/assemblies?missing=true')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('assemblies.data', 1)
                ->where('assemblies.data.0.missing', 2));

        $this->get('/analytics')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Потеря в сборке — не потеря из набора.
                ->where('counts.parts.missing_assemblies', 2)
                ->where('counts.parts.lost', 0));
    }
}
