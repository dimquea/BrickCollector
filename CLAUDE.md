# BrickCollector

Selfhosted LEGO collection manager. The catalog comes from
[rgriebl/brickstore-database](https://github.com/rgriebl/brickstore-database) releases, which
republish the BrickLink catalog hourly.

Designed to run on a closed network or behind an access-controlling facade, and to be deployed as a
Home Assistant add-on.

## Design documents

The design document and the data-format research live **outside this repository**. They are the
maintainer's working notes, written in Russian, and one of them leans on a 38 MB catalog archive that
has no business in git. `CLAUDE.local.md` says where they are.

Read them before touching the database schema or the importer: every decision and every measured
number is recorded there. Change the schema in the design document first, then in code.

## Running it locally

Any PHP 8.2+ with SQLite and a web server pointed at `public/` will do; the Home Assistant add-on
image is the reference deployment. Two things are worth knowing whatever the machine:

- **Xdebug slows the CLI to a crawl and floods the output with warnings.** Run scripts and
  benchmarks with `php -d xdebug.mode=off`.
- **Do not cache the configuration where the tests run.** `php artisan config:cache` makes
  `RefreshDatabase` point at the real database file instead of the `:memory:` one from `phpunit.xml`,
  and the suite then wipes the imported catalog and the collection. That has happened once already;
  `tests/TestCase` now refuses to run unless the connection is in-memory. Caching is right for the
  add-on image, where it is built once and nothing runs tests.

Two things follow from that, and they matter wherever the cache does exist:

- **`env()` returns null outside config files** once the configuration is cached. Application code
  reads `config('brickcollector.*')`; `App\Support\DataPath` is a config-time helper and nothing
  else may call it.
- **Reading `.env` on every request does not survive concurrency on Windows.** Two dozen simultaneous
  requests and some of them fail to open the file, fall back to framework defaults, and die with "No
  application encryption key has been specified". The fix was not to cache the config but to stop
  making the requests: a listing renders 48 cards and each was fetching its own placeholder. Pages
  now ask once, in bulk, and draw the placeholder client-side.

Whatever is true of one machine and not another — its URL, its web server, its network — belongs in
`CLAUDE.local.md`, which is not committed.

## Stack and its boundaries

Laravel · Inertia.js · Vue 3 · Bootstrap 5 · Material Design Icons · SQLite · Vite.

- **There is no authentication.** The service targets a closed network or an external facade. Do not
  add Breeze, Jetstream, Sanctum, guards, or `auth` middleware.
- **No jQuery.**
- **No separate REST API.** Inertia hands data to the pages. Do not create `routes/api.php` without a
  real external consumer. A web route may still answer JSON when the caller asks for it — see
  "Saving a single field" — which is not the same thing as an API layer.
- **Minimal dependencies.** A new entry in `composer.json` or `package.json` needs an explicit
  justification for why the job cannot be done without it. This is a product requirement (Home
  Assistant add-on), not a matter of taste.

## Code layout

Two domain modules. The boundary between them is the single most important architectural decision in
this project:

```
app/
  Catalog/            <- BrickLink reference data, read-only to the application
    Models/           Item, Color, Category, Theme, Inventory, ElementCode, Changelog
    Queries/          non-trivial reads (search, inventory expansion)
    Import/           zip parsing, populates bl_*
  Collection/         <- user data, the only thing ever written
    Models/           Entry, Item, Tag, Status, Source, Storage
    Actions/          operations: AddSetToCollection, MarkPartLost, ...
    Queries/          aggregates for listings
  Http/
    Controllers/      thin: validate -> Action/Query -> Inertia::render
    Requests/
resources/js/
  Pages/              Inertia pages, mirroring routes: Sets/Index.vue, Sets/Show.vue
  Components/         reusable: ItemCard.vue, PartsTable.vue, ColorDot.vue, SearchSelect.vue
  Layouts/
```

Rules:

- **One operation, one Action**, with a single public `handle()` method. No `CollectionService` with
  twenty methods on it.
- **The catalogue tree is written in exactly one place** (`Collection/Actions/WriteContents`). Two
  callers need it — adding to the collection and refreshing an inventory — and the rules it carries
  (quantities multiplying down, a non-counting lot taking its subtree with it) must not drift apart:
  one copy of a set would then be counted differently from the one beside it.
- **Controllers hold no business logic.** Validate, call an Action or a Query, render.
- **`Catalog` models are never written to.** A shared base class blocks `save`/`delete`/`update`;
  only the importer fills those tables, and it does so through `DB` directly.
- Put a non-trivial read in a `Queries/` class instead of growing model scopes.

## Database

A single SQLite database. Table prefixes carry meaning — follow them strictly:

| Prefix | Contents | Written by |
|--------|----------|------------|
| `bl_*` | BrickLink reference data | the importer only |
| `ref_*` | internal dictionaries (tags, statuses, sources, storage) | the user, through the UI |
| `collection_*`, `entry_*` | the collection | the user, through the UI |

- **Migrations.** Ordinary tables go through the Schema builder. It cannot express `WITHOUT ROWID`,
  `GENERATED ALWAYS AS`, FTS5 or compound `CHECK` constraints — create those tables with
  `DB::statement()`, using the SQL from the design document verbatim.
- **`PRAGMA foreign_keys = ON` is mandatory.** SQLite disables foreign keys by default, and removing
  an entry from the collection relies on `ON DELETE CASCADE`.
- **WAL and a busy timeout are not optional here.** One page pulls dozens of images and each cache
  miss writes a row, so writers collide. Configured in `config/database.php`.
- **Parenthesise an OR, in a where and in a having alike.** `->orWhere(...)` chained at the top level
  escapes the constraints already on the query, and a second `havingRaw` is joined with AND, so
  `total > 0 OR spares > 0 AND in_sets > 0` binds the AND tighter than the OR. Both mistakes were
  made here and both read as plausible numbers rather than as errors: 71 of a brick there were two
  of, and a placement filter that matched everything. Wrap the OR in a closure or in brackets.
- **Never write with `updateOrInsert` on a path that can run concurrently.** It is a SELECT followed
  by an INSERT: two requests for the same missing image both saw no row, both inserted, and the loser
  got a UNIQUE violation. Use `upsert`, which SQLite executes as a single `INSERT ... ON CONFLICT`.
- **Wrap imports in transactions**, otherwise 1.5M inserts take minutes instead of seconds.
- **Do not bulk-load through the query builder.** It prepares a fresh statement per call, and a chunk
  of 2,000 rows is a statement with 20,000 placeholders for SQLite to parse every time. Use
  `App\Catalog\Import\BulkInsert`, which prepares one fixed-width statement and reuses it. Measured
  on the real archive: inventories fell from 123 s to 10 s.
- **Build indexes after a bulk load, not during.** For the 1.5M inventory rows: 4.8 s + 6.0 s to
  create the indexes afterwards, against 13.4 s maintaining them row by row.
- **Money** is an integer in minor units, column `price`, cast in the model. Never float, never
  decimal.
- **Dates** are `Y-m-d` strings; SQLite has no date type.

## Mutable data lives outside the container

The service targets deployment as a Home Assistant add-on, and an add-on container is rebuilt on every
update. Anything that must survive a restart therefore lives outside the image, under one configurable
data directory: the SQLite database, the image cache, the catalog archive, and `APP_KEY`.

- **Never hardcode a path** to any of those. No `storage_path()`, no path literals in business logic —
  read them from config, which reads them from the environment. One root variable, with per-item
  overrides derived from it.
- Defaults: `storage/app/brickcollector` for a plain install, `/addon_config` under Home Assistant.
- `image_cache.path` stores a path **relative to the cache root**, never an absolute one; the root
  moves when the deployment changes.
- `APP_KEY` is generated once and kept with the data, not regenerated on boot: a new key invalidates
  every session cookie and everything encrypted.
- Only derived artefacts stay inside the container — compiled views, config and route caches, built
  assets. They are rebuilt on start.
- Under the add-on, log to stdout so Home Assistant can display it; a plain install uses the normal
  file log.

The full reasoning, including why `addon_config` was chosen over `/data`, is in the design document
under "Размещение изменяемых данных".

## Catalog import

- Runs only as an artisan command (`catalog:import`), **never** inside an HTTP request.
- Current cost on the reference archive: 46 s, 116 MB peak, 192 MB database. The command prints
  per-step timings — check them before optimising anything.
- Read straight out of the zip without extracting: one `ZipArchive::open()` for the whole import (it
  costs ~590 ms and is paid once). Never use the `zip://` stream wrapper in a loop — it reopens the
  archive on every read, 1.2 s each.
- **Item names are double-escaped.** After XML parsing they still need another `html_entity_decode`,
  otherwise the database ends up holding `Playhouse &#40;Play House&#41;`. This affects 76,331 names.
- Import item types `S`, `P`, `M`, `G`, `B`, `C`. Do not import `I`, `O`, `U` — they never appear
  inside inventories.
- **Every import replaces the catalog whole**: `bl_*` is emptied and refilled in one transaction,
  with foreign-key checks switched off around it (outside the transaction — inside one, the `PRAGMA`
  silently does nothing), because the collection references `bl_item_types`. The collection itself
  is never touched; BrickLink renames are applied to it afterwards (`ApplyRenames`).
- Updates are **not** incremental yet. The CRC32 values from the zip central directory are recorded
  in `bl_zip_index` for that purpose, but nothing reads them. If incremental updates are ever built,
  drive them by those values: the dates in `btinvlist.csv` are unusable, two thirds of them empty.
- Idempotent: re-running against the same release must not change any data.

## Never call out to the network from a web request

Fetching a missing item image inside the request that renders the page made a
single card take 3.9 s to answer, and a page of 48 cards exhausted the web server's
workers. Outbound work belongs in an artisan command (`catalog:images`); the
request path reads the cache and records what is missing.

## Searching the catalog

- Text search goes through `bl_items_fts`, never `LIKE '%...%'`.
- **The FTS table cannot be aliased.** SQLite resolves `x MATCH ?` against real
  table names only; an alias fails with `no such column: x`.
- Names and item numbers sit in one index as separate columns, so a single
  MATCH covers both and keeps bm25 ranking. Two queries joined by UNION was
  the first attempt: 1.8 s on a common word, and no ranking left, so
  "millennium falcon" led with books and keyrings.
- Everything a person types is quoted before it reaches FTS5, which has its own
  query syntax. An unquoted `OR`, `*`, `-` or stray quote either changes the
  query or raises a syntax error.
- A theme filter matches the subtree by path prefix, not the exact node:
  picking "Star Wars" finds 1,059 sets rather than the 47 sitting exactly at
  that node.
- **"Part of" reads the inventory backwards** (`ItemParents`), on the index
  `(child_type, child_id, color_id)`. Finding is cheap; reading is not — part
  4073 is in 34,000 inventories. So rows come out in the index's own order, by
  the parent's item number, fifty to a page, and only those fifty have their
  names looked up. **Never offer ordering by name or year here:** it joins every
  parent before the first row can be shown, 2 s on 4073, and looks like any
  other option. A colour filter is free, being the index's third column, and
  makes the page faster rather than slower. Tab, colour and page live in the
  query string (`in`, `in_color`, `in_page`), so "this brick, in black" is a
  link.

## Accounting rules (the costliest place to get wrong)

- Positions flagged `is_extra`, `is_alternate` or `is_counterpart` **do not count toward quantity**,
  and **neither does anything inside them**. `counts` is written by the code that builds the tree
  rather than generated from the row's own flags, because only that code knows the ancestry. A
  "random packet" set lists all twelve possibilities as alternates of one another; counting the
  minifigure inside each one turned a box of 36 packets into 432 minifigures.
- **Quantities multiply down the tree.** A box of 36 packets holding 3 parts each is 108 parts, so
  part counting stays a plain `SUM(qty)` and never walks back up for ancestors.
- Part accounting always filters by `item_type = 'P'`.
- **Assembled parts (`P` inside `P`) are never expanded** into the collection. A torso is one part,
  not a pair of arms. Show its composition on the part's own page instead.
- **What sits inside a composite part is shown for reference and never counted** (`Composites`). It
  is worked out on the fly from the composites the collection holds and their catalogue inventory:
  the part page lists the composites a part sits in, and the parts section offers "inside composite
  parts" as a placement of its own, with its own column. Nothing of it reaches "in the collection".
  A lost composite holds nothing. Climb from the collection's rows by the parent index — the
  `+inv.child_type` keeps SQLite off the child index, which made the query take nine seconds.
- Subsets and minifigures, by contrast, are expanded recursively and the intermediate node is kept.
  Depth limit 8, with cycle protection along the traversal path.
- **A minifigure inside a minifigure is a part of it, not a second figure.** BrickLink describes a
  Technic figure wearing a helmet as the bare figure plus the helmet; counting both turned one
  figure in the box into two. The rule lives in the counting, not in the rows: figure counts skip
  rows whose `parent_item_type` is `M` — and remember SQL's NULL, `NOT (x = 'M')` drops every row
  with no parent at all. The nested figure's own pieces still count.
- **A set holds more than parts, figures and subsets.** Gear, a book, a catalogue: those lines were
  always written into `collection_items` and for a long time read by nothing, because both the
  summary and the page of a set knew a hard-coded list of three kinds. Count anything else apart,
  by type, and show it in its own group. Gear is not expanded even when it has an inventory of its
  own — a storage case does not come apart into bricks.
- "Incomplete" and "Missing figures" are derived, cached in `collection_entries.flag_*`, and
  recomputed whenever the contents change.
- **An assembly is an entry with no `item_type`** — a group of loose parts with a name of its own and
  no catalog counterpart. Its parts are a fourth place a part can be (`parent_item_type IS NULL` and
  the entry's `item_type IS NULL`), so anything that splits parts by placement needs that fourth
  bucket. Without it assembled parts are held and yet nowhere, and "in sets" quietly swallows them.
- **Parts move in and out of an assembly; they are never created or destroyed there** (`MoveParts`).
  Taking spends whole lots, oldest first, and deletes a lot spent to the last brick — a lot is a
  purchase, and half a receipt belongs to nobody. Giving back always makes a new lot with no date and
  no price: where the brick came from was forgotten when it went in. Deleting an assembly returns its
  parts rather than eating them, unlike a set, whose contents *were* the set.
  **Only what is on the table goes back.** A brick marked missing in an assembly was never there, so
  lowering a row writes off the missing first and returns only the surplus of what is there (10
  needed, 3 missing, lowered to 6: one brick back, nothing missing); removing a row returns
  `qty − lost_qty`. Returning the whole quantity once grew the loose pile by every brick a model was
  still waiting for.
- **The same law holds for a set built from loose parts and for a set parted out** (`AddFromLoose`,
  `PartOut`). Only loose lots are taken from — a brick in another set belongs to that set. What is
  not found is marked lost on the new copy, and **spares are taken too**, after what is needed: a
  spare written in "as is" went back to the loose pile on parting out, and the pile grew by fourteen
  bricks on every round trip. The test that guards it adds a set and parts it out again and
  compares the pile. A loose minifigure moves into a set only when ticked, and carries the losses
  of its parts with it. The plan the user downloads beforehand and the move itself come from one
  piece of code (`LoosePlan`), so the file promises exactly what will happen.
- **Condition is a field, not a tag** (`collection_entries.is_used`). It travels with the bricks: parting
  out a used set gives used lots, and a set built from loose parts is used if any lot or figure it
  took was. The import reads `CONDITION` into it.
- **Stock lists copies, not totals** (`App\Collection\Export\Stock`). A row is a loose lot, a loose
  minifigure or a set — each with its own price, condition and note; a part inside a set is never
  stock. **The unit price is the copy's price divided by its current quantity, and that is a
  deliberate assumption**: a lot that gave part of itself to an assembly or a set keeps its whole
  price, so its unit price drifts up. This is a collection manager, not an accounting system; the
  owner keeps an eye on it. Do not "fix" it by rescaling prices on every move — the analytics count
  what was spent. Our lot number goes into BSX `MarkerText`, never `LotID`: that one is BrickLink's,
  and BrickStore opens store pages and sends Mass-Update changes by it.

## List filters

- **Read list filters with `App\Http\ListFilters`, not `$request->validate()`.** Two reasons, both
  learnt the hard way. A query string carries strings, and the `boolean` rule rejects `"true"`: the
  "Incomplete" checkbox sent `incomplete=true`, validation refused it, and the filter silently did
  nothing. And a filter is not a form: a URL with `?year=abc` in it deserves the full list, not a
  redirect "back" — which, before pictures left the session, could land on `/images/…`.
- **Switches are declared as switches** (`switches: [...]`) and read as PHP reads a boolean. An off
  switch is the absence of a filter and does not come back in `filters`.
- **Test filters as the browser sends them**, in the URL. Passing `['incomplete' => true]` as a PHP
  array is exactly how this bug stayed invisible.

## Pictures and the session

The picture route lives in `routes/images.php`, outside the `web` group. Every GET that passes
through the session is remembered as the "previous page", and a list renders two dozen pictures —
so `back()` led to the last of them. Anything that serves bytes and needs no session belongs there.

## Frontend

- A page is a file under `resources/js/Pages`; its path mirrors the route.
- Components are `PascalCase.vue`, `<script setup>`, Composition API.
- **Markup uses Bootstrap classes.** Write custom CSS only where Bootstrap has no answer (the masonry
  grid). The components and their classes are listed in the design document.
- Icons: MDI only.
- Wrap tables in `table-responsive` — the service must be usable on a phone.
- **An item links where the page it sits on belongs.** The same parts table is drawn for a catalog
  item, for an owned set and for a standalone minifigure. Inside the catalog an item opens in the
  catalog — the question there is "what is this". Inside something owned it opens in its collection
  section (`/parts/{id}/{color}`, `/minifigures/{id}`) — the question there is "what else do I have of
  these". A subset has no section and falls back to the catalog, and so does anything that does not
  count — an alternate, a counterpart, or what sits inside one. It is not held there, so the section
  may know nothing of it and answer 404. Spares stay in the section: they are in the box.
- **An owned copy opens on the page of its kind:** a set on `/sets/{id}`, a loose lot of parts on
  `/parts/copy/{id}`, a standalone minifigure on `/minifigures/copy/{id}`. Build the link from the
  entry's type. The set page used to take any entry, and a lot of loose parts opened as if it were a
  set; it now redirects the other two kinds to their own pages.
- **Modals** are Bootstrap's `Modal`, owned by a component that holds the markup (`AddPartDialog.vue`):
  created in `onMounted`, disposed in `onBeforeUnmount`. A request that navigates is sent from
  `hidden.bs.modal`, once the dialog has closed. Sent while it is open, the page changes underneath it
  and Bootstrap's backdrop outlives the dialog, greying out the next page.
- **Every select in a list filter** uses `SearchSelect.vue`, a wrapper around Tom Select with the
  `tom-select.bootstrap5.css` theme — short lists included. It was once the rule for lists longer
  than ten options only, and a native select next to Tom Select ones read as a different kind of
  control. Create the instance in `onMounted`, destroy it in `onUnmounted` — without that, Inertia
  navigation leaves orphaned instances behind. Tom Select copies its options once, at creation, so
  the wrapper re-fills them when the list changes — a dialog that fetches what it offers draws its
  select before the answer arrives, and without that the filter is permanently empty. Never reach for
  Tom Select from a page; go through the wrapper. Forms outside the filters (settings, management) may still use a plain
  `<select class="form-select">`.

## Saving a single field

Inertia's router re-renders the page on every response, and re-rendering throws away DOM state the
framework does not own. Every expanded accordion collapses — unusable for marking losses, which means
working down a nested list several levels deep.

So a field that saves on its own does not go through the router:

- `resources/js/support/save.js` PATCHes with axios and returns the payload.
- The route answers JSON (still a web route, not an API) and includes whatever it recalculated —
  totals, status flags — so the page updates those in place.
- The field is disabled while the request is in flight, and the previous value is restored if the
  server refuses it, so the input never shows something that was not stored.
- Failures surface as a Bootstrap toast through `resources/js/support/toasts.js`. A field that
  silently declines to save is worse than one that fails loudly.

Validation messages reach the user, so they are translated: `lang/*/validation.php`. The Russian file
is deliberately partial and falls back to English for rules the application does not use. Both files
carry an `attributes` list, or a message reads "The lost qty field must be at least 0."

## Internationalisation

The UI ships bilingual: **English and Russian**. English is the default; the selected language lives
in settings and is switched under Settings.

- **Laravel translation files are the single source of truth**: `lang/en/*.php`, `lang/ru/*.php`.
  There is no second dictionary for the frontend — translations reach Vue through Inertia shared
  props, and a small `t()` helper resolves them client-side. Do not add `vue-i18n`; it would
  duplicate a mechanism that already exists.
- **Plural forms.** Russian has three. Do not hand-write the rules: use `trans_choice` on the server
  and the browser's built-in `Intl.PluralRules` on the client. Write the **forms**, not number ranges:
  `:count минифигурка|:count минифигурки|:count минифигурок`. A range like `[5,*]` looks like a rule
  and is not one — it swallowed 21, 31 and 41 and produced "41 минифигурок" where the language wants
  "41 минифигурка". An explicit `{0}` stays: "nothing here" is a different sentence, not a plural form.
- **Count labels are written in the nominative plural** — "Детали", not "Деталей" — so one key can
  serve both a label beside a number and a heading above a list. Russian would otherwise need the
  genitive after a numeral and the nominative in a heading, which cannot be the same string.
- **A key belongs to the role a string plays, not to its English spelling.** English collapses roles
  that other languages keep apart: "Parts" reads the same as a heading and as a count label, which is
  how one key ended up serving both and reading wrong in one of them.
- **Reference data is not translated.** Set, part, colour and category names stay English — that is
  BrickLink's data, and search runs against it.
- **Internal dictionaries are not translated** either; the user names those entries. The exception is
  the system statuses seeded by a migration ("box", "manual"): their labels come from translation
  files keyed by `code`, not from the `name` column, or they would stay stuck in the install-time
  language.
- Format dates and numbers according to the active locale.

## Language conventions

- Identifiers, file names, table and column names, comments, and commit messages: **English**.
- User-facing strings never appear literally in templates or PHP — they go through translation files,
  both languages kept in sync in the same change.

## Verifying your work

- Tests use plain PHPUnit, not Pest. The importer and the accounting rules must be covered: that is
  where a mistake costs the most and is least visible by eye.
- The import fixture is the `downloads.zip` referenced above; do not copy it into the repository.
- Before claiming something works, open the application in a browser and check. Code that looks
  right is not evidence.
- **Check the number of requests a page makes, not only that it renders.** The image flood was
  invisible in the markup and only showed up in the network panel, where it was both slow and a
  source of intermittent 500s.
- **Assert against Inertia props, not markup.** An Inertia page ships its data JSON-encoded, so
  `assertSee('Коробка')` fails on a page that plainly contains it. Use `assertInertia`.
