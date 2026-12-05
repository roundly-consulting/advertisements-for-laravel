<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\Advertisements\DataTransferObjects\AdvertisementData;
use RoundlyConsulting\Advertisements\DataTransferObjects\ImpressionData;
use RoundlyConsulting\Advertisements\Enums\AdvertisementEventType;
use RoundlyConsulting\Advertisements\Enums\AdvertisementStatus;
use RoundlyConsulting\Advertisements\Events\AdvertisementArchived;
use RoundlyConsulting\Advertisements\Events\AdvertisementCreated;
use RoundlyConsulting\Advertisements\Events\AdvertisementDeleted;
use RoundlyConsulting\Advertisements\Events\AdvertisementExpired;
use RoundlyConsulting\Advertisements\Events\AdvertisementPublished;
use RoundlyConsulting\Advertisements\Events\AdvertisementUnpublished;
use RoundlyConsulting\Advertisements\Events\AdvertisementUpdated;
use RoundlyConsulting\Advertisements\Events\ClickRecorded;
use RoundlyConsulting\Advertisements\Events\ImpressionRecorded;
use RoundlyConsulting\Advertisements\Facades\Advertisements;
use RoundlyConsulting\Advertisements\Models\Advertisement;
use RoundlyConsulting\Advertisements\Models\AdvertisementEvent;
use RoundlyConsulting\Advertisements\Models\Category;
use RoundlyConsulting\Advertisements\Models\Placement;
use RoundlyConsulting\Advertisements\Tests\User;
use RoundlyConsulting\Advertisements\ValueObjects\Targeting;
use RoundlyConsulting\Geolocation\DataTransferObjects\Coordinates;
use RoundlyConsulting\Geolocation\Facades\Geolocation;
use RoundlyConsulting\Money\Money;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;

/*
 * The contract fixtures the Rust twin (advertisements-for-rust-laravel) copies byte-identical: the
 * tables' SQLite schema, the targeting value object (normalisation, rules, matching), the text-ad
 * markup and creative bucket names, and the rows, events, statuses, scopes, tracking, errors and
 * pruning of a fixed scenario. Ids are relative to each table's first row in the scenario (and an
 * error message's ad id to the first ad). Stored JSON columns are pinned decoded. Run with
 * ADVERTISEMENTS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on SQLite produce them.
 */

function advertisementsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('ADVERTISEMENTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function advertisementsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function advertisementsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite' || KeyType::fromConfig('advertisements.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }
});

afterEach(function (): void {
    Relation::morphMap([], false);
    App::setLocale('en');
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['categories', 'placements', 'advertisements', 'advertisement_placement', 'advertisement_events'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));
        usort($foreignKeys, static fn (array $a, array $b): int => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    advertisementsContract('schema.sqlite.json', advertisementsContractJson($tables));
});

it('matches the targeting contract fixture', function (): void {
    $inputs = [
        'empty' => [],
        'countries' => ['countries' => ['sk', 'SK', '', 5, 'cz', 'Cz'], 'exclude_countries' => 'de'],
        'exclude_and_radius' => ['exclude_countries' => ['de', 'AT'], 'center' => ['latitude' => '48.1486', 'longitude' => 17.1077], 'radius_km' => '50'],
        'bad_center' => ['center' => ['latitude' => 'north', 'longitude' => 1], 'radius_km' => 10],
        'center_without_radius' => ['center' => ['latitude' => 48, 'longitude' => 17]],
        'radius_without_center' => ['radius_km' => 25.5],
        'junk_radius' => ['countries' => ['us'], 'center' => ['latitude' => 40.7128, 'longitude' => -74.006], 'radius_km' => 'far'],
        'numeric_strings' => ['center' => ['latitude' => ' 52.52', 'longitude' => '13.405 '], 'radius_km' => '1e2'],
    ];

    $parsed = [];

    foreach ($inputs as $name => $input) {
        $targeting = Targeting::fromArray($input);
        $parsed[$name] = [
            'input' => $input,
            'array' => $targeting->toArray(),
            'json' => json_encode($targeting),
            'empty' => $targeting->isEmpty(),
        ];
    }

    $rules = [
        'global' => new Targeting,
        'sk_only' => new Targeting(countries: ['sk']),
        'not_sk' => new Targeting(excludeCountries: ['SK']),
        'sk_or_cz_not_cz' => new Targeting(countries: ['SK', 'CZ'], excludeCountries: ['cz']),
        'near_bratislava' => new Targeting(center: new Coordinates(48.1486, 17.1077), radiusKm: 50.0),
        'sk_near_vienna' => new Targeting(countries: ['SK', 'AT'], center: new Coordinates(48.2082, 16.3738), radiusKm: 60.0),
    ];

    $viewers = [
        'code_sk' => 'SK',
        'code_lower_cz' => ' cz ',
        'code_blank' => '  ',
        'coords_bratislava' => new Coordinates(48.15, 17.11),
        'coords_berlin' => new Coordinates(52.52, 13.405),
        'location_sk_bratislava' => location('SK', 48.1486, 17.1077, 'Bratislava'),
        'location_at_no_coords' => location('AT'),
        'location_no_country' => location('', 48.2082, 16.3738, 'Vienna'),
        'location_unplaced' => location(''),
    ];

    $matches = [];

    foreach ($rules as $rule => $targeting) {
        foreach ($viewers as $viewer => $value) {
            $matches[$rule][$viewer] = [
                'strict' => $targeting->matches($value, false),
                'lenient' => $targeting->matches($value, true),
            ];
        }
    }

    $canPlace = ['null' => Targeting::canPlace(null)];

    foreach ($viewers as $viewer => $value) {
        $canPlace[$viewer] = Targeting::canPlace($value);
    }

    $distances = [
        'bratislava_vienna_km' => round((new Coordinates(48.1486, 17.1077))->distanceTo(new Coordinates(48.2082, 16.3738)) / 1000, 6),
    ];

    advertisementsContract('targeting.json', advertisementsContractJson([
        'parsed' => $parsed,
        'matches' => $matches,
        'can_place' => $canPlace,
        'distances' => $distances,
    ]));
});

it('matches the text-ad contract fixture', function (): void {
    $sized = Placement::query()->create(['name' => ['en' => 'Sidebar'], 'width' => 300, 'height' => 250]);
    $wide = Placement::query()->create(['slug' => 'leaderboard', 'name' => ['en' => 'Leaderboard'], 'width' => 728]);
    $plain = Placement::query()->create(['slug' => '12345', 'name' => ['en' => 'Digits']]);

    $priced = Advertisements::create(new AdvertisementData(
        name: 'Buy <widgets> & more',
        price: Money::ofMajor('1234.50', 'EUR'),
        description: 'The "best" widgets',
    ));
    $free = Advertisements::create(new AdvertisementData(name: 'Free ad', price: null, description: ''));
    $dollar = Advertisements::create(new AdvertisementData(name: 'Dollar ad', price: Money::ofMinor('-1999', 'USD')));
    App::setLocale('sk');
    Advertisements::update($priced, new AdvertisementData(name: 'Kúpte widgety', description: 'Najlepšie'));
    App::setLocale('en');

    $base = (int) $priced->id;
    $relative = static fn (string $html): string => str_replace(
        ['data-advertisement="'.$priced->id.'"', 'data-advertisement="'.$free->id.'"', 'data-advertisement="'.$dollar->id.'"'],
        ['data-advertisement="{1}"', 'data-advertisement="{'.($free->id - $base + 1).'}"', 'data-advertisement="{'.($dollar->id - $base + 1).'}"'],
        $html,
    );

    $render = static fn (Advertisement $ad, Placement|int|string $placement, array $attributes = []): string => $relative((string) Advertisements::render($ad, $placement, $attributes));

    $cases = [
        'sized' => $render($priced, $sized),
        'sized_by_slug' => $render($priced, $sized->slug),
        'width_only' => $render($priced, 'leaderboard'),
        'no_dimensions' => $render($priced, $plain),
        'digit_slug' => $render($priced, '12345'),
        'unknown_placement' => $render($priced, 'nowhere'),
        'id_placement' => $render($free, $sized->id),
        'free_blank_description' => $render($free, $sized),
        'negative_usd' => $render($dollar, $plain),
        'attributes' => $render($priced, $sized, [
            'class' => 'ad',
            'id' => 'slot-1',
            'data-note' => '"><script>',
            'style' => 'border:0',
        ]),
        'attributes_override' => $render($priced, $plain, [
            'data-advertisement' => 'x',
            'title' => "Tom & Jerry's",
            'class' => '',
        ]),
    ];

    App::setLocale('sk');
    $cases['slovak'] = $render($priced, $sized);
    $cases['slovak_usd'] = $render($dollar, $sized);
    App::setLocale('de');
    $cases['german_falls_back'] = $render($free, $sized);
    App::setLocale('en');

    $buckets = [
        'model' => $priced->creativeBucketName($sized),
        'id' => $priced->creativeBucketName($wide->id),
        'slug' => $priced->creativeBucketName('leaderboard'),
        'unknown_slug' => $priced->creativeBucketName('nowhere'),
        'digit_slug' => $priced->creativeBucketName('12345'),
        'digit_id' => $priced->creativeBucketName((string) $wide->id),
        'unknown_digits' => $priced->creativeBucketName('999999'),
        'unknown_id' => $priced->creativeBucketName(999999),
        'fallback' => $priced->fallbackCreativeBucket(),
        'display_variant' => $priced->displayVariant(),
    ];

    advertisementsContract('text-ad.json', advertisementsContractJson([
        'html' => $cases,
        'buckets' => $buckets,
    ]));
});

it('matches the scenario contract fixture', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-01-02 03:04:05'));
    Relation::morphMap(['user' => User::class]);

    Geolocation::fake([
        '1.2.3.4' => location('SK', 48.1486, 17.1077, 'Bratislava', 'Bratislavský'),
        '5.6.7.8' => location('DE', 52.52, 13.405, 'Berlin'),
        '7.7.7.7' => location('', 10.5, 20.25, 'Nowhere'),
    ]);

    $events = [];
    $record = static function (string $name, array $fields) use (&$events): void {
        $events[] = ['event' => $name, ...$fields];
    };
    $lifecycle = static fn (string $name) => static fn (object $e) => $record($name, [
        'advertisement' => $e->advertisement->id,
        'status' => $e->advertisement->status->value,
        'trashed' => $e->advertisement->deleted_at !== null,
    ]);
    $tracked = static fn (string $name) => static fn (object $e) => $record($name, [
        'event_row' => $e->event->id,
        'advertisement' => $e->event->advertisement_id,
        'placement' => $e->event->placement_id,
        'type' => $e->event->type->value,
        'country_code' => $e->event->country_code,
    ]);

    Event::listen(AdvertisementCreated::class, $lifecycle('AdvertisementCreated'));
    Event::listen(AdvertisementUpdated::class, $lifecycle('AdvertisementUpdated'));
    Event::listen(AdvertisementPublished::class, $lifecycle('AdvertisementPublished'));
    Event::listen(AdvertisementUnpublished::class, $lifecycle('AdvertisementUnpublished'));
    Event::listen(AdvertisementExpired::class, $lifecycle('AdvertisementExpired'));
    Event::listen(AdvertisementArchived::class, $lifecycle('AdvertisementArchived'));
    Event::listen(AdvertisementDeleted::class, $lifecycle('AdvertisementDeleted'));
    Event::listen(ImpressionRecorded::class, $tracked('ImpressionRecorded'));
    Event::listen(ClickRecorded::class, $tracked('ClickRecorded'));

    $author = User::query()->create();
    $vehicles = Category::query()->create(['name' => ['en' => 'Vehicles', 'sk' => 'Vozidlá']]);
    $cars = Category::query()->create(['name' => ['en' => 'Cars'], 'parent_id' => $vehicles->id]);
    $suvs = Category::query()->create(['name' => ['en' => 'SUVs'], 'parent_id' => $cars->id]);
    $boats = Category::query()->create(['slug' => 'boats', 'name' => ['en' => 'Boats', 'de' => 'Boote']]);
    $slovakOnly = Category::query()->create(['name' => ['sk' => 'Len po slovensky']]);

    $sidebar = Placement::query()->create(['name' => ['en' => 'Sidebar', 'sk' => 'Bočný panel'], 'width' => 300, 'height' => 250]);
    $footer = Placement::query()->create(['name' => ['en' => 'Footer Banner'], 'width' => 728, 'height' => 90]);
    $top = Placement::query()->create(['slug' => 'top', 'name' => ['en' => 'Top']]);
    $digits = Placement::query()->create(['slug' => '12345', 'name' => ['en' => 'Digits']]);

    $sale = Advertisements::create(AdvertisementData::fromDecimal(
        'Summer Sale',
        '19.99',
        category: 'vehicles',
        description: 'Hot deals',
        author: $author,
        meta: collect(['source' => 'web', 'priority' => 2]),
    ));
    $sale2 = Advertisements::create(AdvertisementData::fromMinor('Summer Sale', '0500', 'USD', category: $cars->id));
    App::setLocale('sk');
    $fruit = Advertisements::create(new AdvertisementData(
        name: 'Čerstvé ovocie',
        price: null,
        category: (string) $suvs->id,
        description: 'Zo záhrady',
    ));
    App::setLocale('en');
    $later = Advertisements::create(new AdvertisementData(
        name: 'Winter Tyres',
        price: Money::ofMajor('120', 'EUR'),
        publishedAt: now()->addDay(),
        expiresAt: now()->addDays(10),
    ));
    $gone = Advertisements::create(new AdvertisementData(
        name: 'Old Offer',
        publishedAt: now()->subDays(3),
        expiresAt: now()->subDay(),
    ));
    $mystery = Advertisements::create(new AdvertisementData(name: 'Mystery', category: 'nope', author: null));

    $this->travel(1)->minutes();

    Advertisements::publish($sale);
    Advertisements::publish($sale2, now()->addHours(2));
    Advertisements::expire($fruit, now()->addDays(5));
    Advertisements::publish($fruit);
    Advertisements::archive($gone);
    Advertisements::expire($gone);
    Advertisements::unpublish($later);
    Advertisements::update($later, new AdvertisementData(name: 'Winter Tyres Sale', price: Money::ofMajor('99.50', 'USD'), author: $author));
    Advertisements::update($sale, new AdvertisementData(name: 'Summer Sale', description: null, expiresAt: now()->addDays(30)));
    App::setLocale('sk');
    Advertisements::update($sale, new AdvertisementData(name: 'Letný výpredaj', meta: collect(['source' => 'print'])));
    App::setLocale('en');
    Advertisements::update($mystery, new AdvertisementData(name: 'Mystery', category: $boats, price: null, author: null));

    $this->travel(1)->minutes();

    Advertisements::for($sale)->placements()->attach(['sidebar', $footer, 'missing']);
    Advertisements::for($sale)->placements()->attach([$sidebar->id]);
    Advertisements::for($fruit)->placements()->sync([(string) $footer->id, 'top']);
    Advertisements::for($fruit)->placements()->sync(['top', '12345']);
    Advertisements::for($sale2)->placements()->attach(['sidebar']);
    Advertisements::for($fruit)->placements()->detach(['top', 'missing']);

    $runsIn = [
        'sale_sidebar_slug' => Advertisements::for($sale)->runsIn('sidebar'),
        'sale_footer_id' => Advertisements::for($sale)->runsIn($footer->id),
        'sale_top' => Advertisements::for($sale)->runsIn($top),
        'fruit_digits' => Advertisements::for($fruit)->runsIn('12345'),
        'fruit_unknown' => Advertisements::for($fruit)->runsIn('nowhere'),
    ];

    $this->travel(1)->minutes();

    Advertisements::for($sale)->track('sidebar')->impression(new ImpressionData(
        ip: '1.2.3.4',
        userAgent: 'Mozilla/5.0',
        referrer: 'https://example.com/a?b=c',
        meta: collect(['campaign' => 'summer', 'ip' => 'overridden']),
    ));
    Advertisements::for($sale)->track('sidebar')->impression(new ImpressionData(ip: '5.6.7.8'));
    Advertisements::for($sale)->track($footer)->click(new ImpressionData(ip: '1.2.3.4', occurredAt: now()->subMinute()));
    Advertisements::for($sale)->track()->impression(new ImpressionData(ip: '7.7.7.7'));
    Advertisements::for($sale)->track()->impression(new ImpressionData(ip: '9.9.9.9', userAgent: null, referrer: ''));
    Advertisements::for($fruit)->track('12345')->click();
    Advertisements::for($fruit)->track((string) $digits->id)->impression(new ImpressionData(ip: '1.2.3.4'));

    $base = [
        'advertisement' => (int) $sale->id,
        'category' => (int) $vehicles->id,
        'placement' => (int) $sidebar->id,
        'user' => (int) $author->id,
        'event' => (int) AdvertisementEvent::query()->min('id'),
    ];

    $relative = static fn (?int $id, string $kind): ?int => $id === null ? null : $id - $base[$kind] + 1;
    $message = static fn (string $text): string => preg_replace_callback(
        '/Advertisement \[(\d+)\]/',
        static fn (array $m): string => 'Advertisement [{'.((int) $m[1] - $base['advertisement'] + 1).'}]',
        $text,
    ) ?? $text;

    $errors = [
        'draft' => $message(advertisementsContractError(static fn () => Advertisements::for($later)->track())),
        'scheduled' => $message(advertisementsContractError(static fn () => Advertisements::for($sale2)->track('sidebar'))),
        'archived' => $message(advertisementsContractError(static fn () => Advertisements::for($gone)->track())),
        'not_in_placement_slug' => $message(advertisementsContractError(static fn () => Advertisements::for($sale)->track('top'))),
        'not_in_placement_model' => $message(advertisementsContractError(static fn () => Advertisements::for($sale)->track($top))),
        'not_in_placement_id' => $message(advertisementsContractError(static fn () => Advertisements::for($sale)->track(999999))),
        'unknown_placement' => $message(advertisementsContractError(static fn () => Advertisements::for($sale)->track('nowhere'))),
    ];

    $stats = [];

    foreach (['sale' => $sale, 'fruit' => $fruit, 'later' => $later] as $name => $ad) {
        $ad = Advertisement::query()->findOrFail($ad->id);
        $stats[$name] = [
            'impressions' => $ad->impressions(),
            'clicks' => $ad->clicks(),
            'ctr' => $ad->ctr(),
            'impressions_by_country' => (object) $ad->impressionsByCountry(),
            'clicks_by_country' => (object) $ad->clicksByCountry(),
        ];
    }

    Advertisements::delete($mystery);
    $dupe = Advertisements::create(new AdvertisementData(name: 'Mystery', price: Money::ofMinor(0, 'EUR')));
    Advertisements::publish($dupe);

    $sale->refresh();
    $sale->targeting = new Targeting(countries: ['sk']);
    $sale->save();
    $sale2->refresh();
    $sale2->targeting = new Targeting(excludeCountries: ['SK']);
    $sale2->save();
    $fruit->refresh();
    $fruit->targeting = new Targeting(center: new Coordinates(48.1486, 17.1077), radiusKm: 50.0);
    $fruit->save();
    $dupe->targeting = new Targeting;
    $dupe->save();

    $ids = static fn (iterable $ads): array => collect($ads)
        ->map(static fn (Advertisement $ad): ?int => $relative((int) $ad->getKey(), 'advertisement'))
        ->values()
        ->all();

    $scopes = static fn (): array => [
        'query' => $ids(Advertisements::query()->orderBy('id')->get()),
        'published' => $ids(Advertisement::query()->published()->orderBy('id')->get()),
        'active' => $ids(Advertisements::active()->orderBy('id')->get()),
        'scheduled' => $ids(Advertisement::query()->scheduled()->orderBy('id')->get()),
        'expired' => $ids(Advertisement::query()->expired()->orderBy('id')->get()),
        'draft' => $ids(Advertisement::query()->draft()->orderBy('id')->get()),
        'archived' => $ids(Advertisement::query()->archived()->orderBy('id')->get()),
        'in_sidebar' => $ids(Advertisements::in('sidebar')->orderBy('id')->get()),
        'in_digits' => $ids(Advertisements::in('12345')->orderBy('id')->get()),
        'for_placement_footer_id' => $ids(Advertisement::query()->forPlacement((string) Placement::query()->where('slug', 'footer-banner')->value('id'))->orderBy('id')->get()),
        'for_placement_unknown' => $ids(Advertisement::query()->forPlacement('nowhere')->orderBy('id')->get()),
        'in_category_vehicles' => $ids(Advertisement::query()->inCategory('vehicles')->orderBy('id')->get()),
        'in_category_vehicles_tree' => $ids(Advertisement::query()->inCategory('vehicles', includeDescendants: true)->orderBy('id')->get()),
        'in_category_cars_tree_by_id' => $ids(Advertisement::query()->inCategory((string) Category::query()->where('slug', 'cars')->value('id'), true)->orderBy('id')->get()),
        'in_category_unknown' => $ids(Advertisement::query()->inCategory('nope')->orderBy('id')->get()),
        'for_author' => $ids(Advertisement::query()->forAuthor(User::query()->firstOrFail())->orderBy('id')->get()),
        'trashed' => $ids(Advertisement::onlyTrashed()->orderBy('id')->get()),
    ];

    $statuses = static fn (): array => Advertisement::withTrashed()->orderBy('id')->get()
        ->mapWithKeys(static fn (Advertisement $ad): array => [(string) $relative((int) $ad->id, 'advertisement') => [
            'status' => $ad->status->value,
            'active' => $ad->isActive(),
        ]])
        ->all();

    $viewers = [
        'code_sk' => 'SK',
        'code_de' => 'de',
        'code_blank' => '',
        'coords_bratislava' => new Coordinates(48.15, 17.11),
        'location_sk' => location('SK', 48.1486, 17.1077),
        'location_at_no_coords' => location('AT'),
        'location_unplaced' => location(''),
        'null' => null,
    ];

    $targeted = [];

    foreach ([['untargeted_only', true], ['untargeted_only', false], ['all', true], ['all', false]] as [$unknown, $untargeted]) {
        config()->set('advertisements.geo.match_when_unknown', $unknown);
        config()->set('advertisements.geo.untargeted_match', $untargeted);
        $key = $unknown.'/'.($untargeted ? 'untargeted' : 'targeted_only');

        foreach ($viewers as $name => $viewer) {
            $targeted[$key][$name] = $ids(Advertisements::query()->targetedAt($viewer)->orderBy('id')->get());
        }
    }

    config()->set('advertisements.geo.match_when_unknown', 'untargeted_only');
    config()->set('advertisements.geo.untargeted_match', true);

    $targeted['in_sidebar_sk'] = $ids(Advertisements::targetedIn('sidebar', location('SK', 48.1486, 17.1077))->orderBy('id')->get());
    $targeted['in_sidebar_de'] = $ids(Advertisements::targetedIn('sidebar', location('DE'))->orderBy('id')->get());

    $at = [
        'start' => ['scopes' => $scopes(), 'statuses' => $statuses()],
    ];

    $this->travel(3)->hours();
    $at['plus_3_hours'] = ['scopes' => $scopes(), 'statuses' => $statuses()];

    $this->travel(6)->days();
    $at['plus_6_days'] = ['scopes' => $scopes(), 'statuses' => $statuses()];

    $json = static fn (?string $raw): mixed => $raw === null ? null : json_decode($raw, true);

    $advertisements = static fn (): array => Advertisement::withTrashed()->orderBy('id')->get()->map(static fn (Advertisement $ad): array => [
        'id' => $relative((int) $ad->id, 'advertisement'),
        'author_type' => $ad->author_type,
        'author_id' => $relative($ad->author_id, 'user'),
        'name' => $json($ad->getRawOriginal('name')),
        'slug' => $json($ad->getRawOriginal('slug')),
        'category_id' => $relative($ad->category_id, 'category'),
        'description' => $json($ad->getRawOriginal('description')),
        'price' => $ad->getRawOriginal('price') === null ? null : (string) $ad->getRawOriginal('price'),
        'currency' => $ad->currency,
        'meta' => $json($ad->getRawOriginal('meta')),
        'targeting' => $json($ad->getRawOriginal('targeting')),
        'target_latitude' => $ad->getRawOriginal('target_latitude') === null ? null : (float) $ad->getRawOriginal('target_latitude'),
        'target_longitude' => $ad->getRawOriginal('target_longitude') === null ? null : (float) $ad->getRawOriginal('target_longitude'),
        'impressions_count' => (int) $ad->getRawOriginal('impressions_count'),
        'clicks_count' => (int) $ad->getRawOriginal('clicks_count'),
        'status' => $ad->getRawOriginal('status'),
        'published_at' => $ad->published_at?->toIso8601String(),
        'expires_at' => $ad->expires_at?->toIso8601String(),
        'created_at' => $ad->created_at?->toIso8601String(),
        'updated_at' => $ad->updated_at?->toIso8601String(),
        'deleted_at' => $ad->deleted_at?->toIso8601String(),
        'translated' => [
            'name_en' => $ad->getTranslation('name', 'en'),
            'name_sk' => $ad->getTranslation('name', 'sk'),
            'name_de' => $ad->getTranslation('name', 'de'),
            'description_de' => $ad->getTranslation('description', 'de'),
        ],
    ])->all();

    $categories = Category::withTrashed()->orderBy('id')->get()->map(static fn (Category $category): array => [
        'id' => $relative((int) $category->id, 'category'),
        'slug' => $category->slug,
        'name' => $json($category->getRawOriginal('name')),
        'parent_id' => $relative($category->parent_id, 'category'),
        'descendants' => collect($category->descendants())->map(static fn (Category $c): ?int => $relative((int) $c->id, 'category'))->all(),
    ])->all();

    $placements = Placement::withTrashed()->orderBy('id')->get()->map(static fn (Placement $placement): array => [
        'id' => $relative((int) $placement->id, 'placement'),
        'slug' => $placement->slug,
        'name' => $json($placement->getRawOriginal('name')),
        'width' => $placement->width,
        'height' => $placement->height,
    ])->all();

    $pivot = DB::table('advertisement_placement')->orderBy('id')->get()->map(static fn (object $row): array => [
        'advertisement' => $relative((int) $row->advertisement_id, 'advertisement'),
        'placement' => $relative((int) $row->placement_id, 'placement'),
        'meta' => $row->meta,
        'created_at' => CarbonImmutable::parse($row->created_at)->toIso8601String(),
        'updated_at' => CarbonImmutable::parse($row->updated_at)->toIso8601String(),
    ])->all();

    $eventRows = AdvertisementEvent::query()->orderBy('id')->get()->map(static fn (AdvertisementEvent $event): array => [
        'id' => $relative((int) $event->id, 'event'),
        'advertisement' => $relative((int) $event->advertisement_id, 'advertisement'),
        'placement' => $relative($event->placement_id, 'placement'),
        'country_code' => $event->country_code,
        'type' => $event->type->value,
        'occurred_at' => $event->occurred_at->toIso8601String(),
        'meta' => $json($event->getRawOriginal('meta')),
        'created_at' => $event->created_at?->toIso8601String(),
    ])->all();

    $rows = [
        'advertisements' => $advertisements(),
        'categories' => $categories,
        'placements' => $placements,
        'advertisement_placement' => $pivot,
        'advertisement_events' => $eventRows,
    ];

    $this->travel(30)->days();
    Artisan::call('model:prune', ['--model' => [Advertisement::class]]);

    $afterPrune = [
        'advertisements' => $ids(Advertisement::withTrashed()->orderBy('id')->get()),
        'advertisement_placement' => DB::table('advertisement_placement')->orderBy('id')->get()
            ->map(static fn (object $row): array => [$relative((int) $row->advertisement_id, 'advertisement'), $relative((int) $row->placement_id, 'placement')])
            ->all(),
        'advertisement_events' => AdvertisementEvent::query()->orderBy('id')->pluck('id')
            ->map(static fn (int $id): ?int => $relative($id, 'event'))->all(),
    ];

    $events = array_map(static function (array $event) use ($relative): array {
        foreach (['advertisement' => 'advertisement', 'placement' => 'placement', 'event_row' => 'event'] as $key => $kind) {
            if (array_key_exists($key, $event)) {
                $event[$key] = $relative($event[$key], $kind);
            }
        }

        return $event;
    }, $events);

    advertisementsContract('scenario.json', advertisementsContractJson([
        'enums' => [
            'statuses' => AdvertisementStatus::toOptions(),
            'event_types' => AdvertisementEventType::toOptions(),
            'counter_columns' => array_map(static fn (AdvertisementEventType $type): string => $type->counterColumn(), AdvertisementEventType::cases()),
        ],
        'errors' => $errors,
        'runs_in' => $runsIn,
        'stats' => $stats,
        'events' => $events,
        'rows' => $rows,
        'at' => $at,
        'targeted' => $targeted,
        'after_prune' => $afterPrune,
    ]));
});
