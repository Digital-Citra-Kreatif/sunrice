<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Sunrice\Admin\Panel;
use Sunrice\Tests\Admin\Fixtures\ExternalRecordResource;
use Sunrice\Tests\Admin\Fixtures\ExternalResourceRecord;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\put;

it('checks stale saves on the host model connection without timestamps and preserves field hooks', function () {
    config(['database.connections.resource_fixture' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Schema::connection('resource_fixture')->create('external_resource_records', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->text('body')->nullable();
    });
    usePanel(fn (Panel $panel) => $panel->resources(ExternalRecordResource::class));
    actingAs(adminUser(Panel::ACCESS, 'external-resource-records.update'));

    $record = ExternalResourceRecord::query()->create(['title' => 'Article', 'body' => '<p>Before</p>']);
    $url = "/admin/external-resource-records/{$record->getKey()}";
    $loaded = get("{$url}/edit")->assertOk()->viewData('page')['props'];
    expect($loaded['values']['content'])->toBe('<p>Before</p>');

    put($url, ['title' => 'Article', 'content' => '<p>Newer</p>'], ['X-Sunrice-Edit-Version' => $loaded['editVersion']])->assertSessionHasNoErrors();
    put($url, ['title' => 'Stale title', 'content' => '<p>Before</p>'], ['X-Sunrice-Edit-Version' => $loaded['editVersion']])->assertSessionHasErrors('X-Sunrice-Edit-Version');

    expect($record->refresh()->only(['title', 'body']))->toBe(['title' => 'Article', 'body' => '<p>Newer</p>']);
});
