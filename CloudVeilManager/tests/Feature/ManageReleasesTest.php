<?php

use App\Models\AppUserActivation;
use App\Models\SystemPlatform;
use App\Models\SystemVersion;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

// Update checks ask the Releases section of Manage first, and fall back to system_versions and
// public/releases for anything Manage does not have.

const MANAGE_RELEASES_TEST_TABLES = ['system_versions', 'system_platforms', 'app_user_activations', 'users'];

beforeEach(function (): void {
    foreach (MANAGE_RELEASES_TEST_TABLES as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->text('config_override')->nullable();
        $table->timestamps();
    });

    Schema::create('app_user_activations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->unsignedBigInteger('group_id')->nullable();
        $table->string('identifier');
        $table->string('device_id');
        $table->string('ip_address')->nullable();
        $table->string('os_version')->nullable();
        $table->text('config_override')->nullable();
        $table->timestamp('last_update_requested_time')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    Schema::create('system_platforms', function (Blueprint $table) {
        $table->id();
        $table->string('platform');
        $table->string('os_name');
    });

    Schema::create('system_versions', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('platform_id');
        foreach (['app_name', 'file_name', 'version_number', 'alpha', 'beta', 'stable', 'file_ext'] as $column) {
            $table->string($column);
        }
        foreach (['alpha_ed_signature', 'beta_ed_signature', 'stable_ed_signature', 'changes'] as $column) {
            $table->string($column)->nullable();
        }
        $table->dateTime('release_date');
        $table->boolean('active');
        $table->timestamps();
    });

    $platform = SystemPlatform::forceCreate(['platform' => 'WIN', 'os_name' => 'cv4w-x64']);
    SystemVersion::forceCreate([
        'platform_id' => $platform->id, 'app_name' => 'CloudVeil', 'file_name' => 'CloudVeilInstaller', 'file_ext' => '.exe',
        'version_number' => '3.0.0', 'alpha' => '3.0.2', 'beta' => '3.0.1', 'stable' => '3.0.0',
        'changes' => 'Old notes', 'release_date' => '2026-01-01 00:00:00', 'active' => 1,
    ]);

    config(['services.manage.url' => 'https://manage.test', 'services.manage.releases_cache_seconds' => 300]);
    Cache::flush();
    Http::preventStrayRequests();
});

afterEach(function (): void {
    foreach (MANAGE_RELEASES_TEST_TABLES as $table) {
        Schema::dropIfExists($table);
    }
});

function manageOffer(string $version): array
{
    return [
        'version' => $version,
        'file_name' => "CloudVeilInstaller-{$version}-cv4w-x64.exe",
        'url' => "https://manage.test/releases/cloudveil-for-windows/{$version}/CloudVeilInstaller-{$version}-cv4w-x64.exe",
        'size' => 1, 'sha256' => 'x', 'signature' => 'sig==',
        'notes' => "Faster start\n\nFixes <sign in>", 'released_at' => '2026-12-20T10:00:00+00:00',
    ];
}

function manageFeed(array $channels, array $halted = []): array
{
    return ['feed' => 'cv4w-x64', 'app' => 'CloudVeil for Windows', 'halted' => $halted,
        'channels' => $channels + ['Alpha' => null, 'Beta' => null, 'Stable' => null]];
}

/** @return array<string, array{version: string, url: string, date: string}> what each channel in the feed offers */
function updateFeed(string $query = 'os=10.0'): array
{
    $xml = simplexml_load_string(test()->get("/update/cv4w-x64/update.xml?{$query}")->assertOk()->getContent());
    $offers = [];

    foreach ($xml->channel->item as $item) {
        $offers[(string) $item->enclosure['channel']] = [
            'version' => (string) $item->enclosure->attributes('sparkle', true)['version'],
            'url' => (string) $item->enclosure['url'],
            'date' => (string) $item->pubDate,
        ];
    }

    return $offers;
}

it('keeps this app\'s own versions when Manage has nothing, or no address is set', function (?string $url) {
    config(['services.manage.url' => $url]);
    Http::fake(['manage.test/*' => Http::response(['error' => 'x'], 404)]);

    $feed = updateFeed();

    expect(array_column($feed, 'version'))->toBe(['3.0.2', '3.0.1', '3.0.0'])
        ->and($feed['Stable']['url'])->toEndWith('/update/releases/acid/CloudVeilInstaller-3.0.0-cv4w-x64.exe');
    Http::assertSentCount($url === null ? 0 : 1);
})->with([['https://manage.test'], [null]]);

it('offers what Manage has and falls back channel by channel', function () {
    Http::fake(['manage.test/api/v1/releases/feeds/cv4w-x64' => Http::response(manageFeed(['Alpha' => manageOffer('3.2.0')]))]);

    $feed = updateFeed('os=10.0&acid=device-1');

    expect($feed['Alpha']['version'])->toBe('3.2.0')
        ->and($feed['Alpha']['url'])->toEndWith('/update/releases/device-1/CloudVeilInstaller-3.2.0-cv4w-x64.exe')
        ->and($feed['Alpha']['date'])->toBe('Sun, 20 Dec 2026 10:00:00 GMT')
        ->and($feed['Stable']['version'])->toBe('3.0.0');
    Http::assertSentCount(1);
});

it('does not fall back to a version that was halted in Manage', function () {
    Http::fake(['manage.test/*' => Http::response(manageFeed([], halted: ['3.0.0']))]);

    $feed = updateFeed();

    expect($feed['Stable']['version'])->toBe('---')->and($feed['Beta']['version'])->toBe('3.0.1');
    $this->get('/update/latest/cv4w-x64')->assertGone();
});

it('still offers nothing to Windows versions that are too old', function () {
    Http::fake(['manage.test/*' => Http::response(manageFeed(['Stable' => manageOffer('3.2.0')]))]);

    expect(updateFeed('os=6.1')['Stable']['version'])->toBe('---');
});

it('keeps the last answer while Manage is down, and asks again later', function () {
    Http::fakeSequence('manage.test/*')
        ->push(manageFeed(['Stable' => manageOffer('3.2.0')]))
        ->pushStatus(500)
        ->push(manageFeed(['Stable' => manageOffer('3.3.0')]));

    expect(updateFeed()['Stable']['version'])->toBe('3.2.0');

    $this->travel(301)->seconds();
    expect(updateFeed()['Stable']['version'])->toBe('3.2.0');
    expect(updateFeed()['Stable']['version'])->toBe('3.2.0');
    Http::assertSentCount(2);

    $this->travel(61)->seconds();
    expect(updateFeed()['Stable']['version'])->toBe('3.3.0');
});

it('uses its own versions when Manage is down and has never answered', function () {
    Http::fake(['manage.test/*' => Http::failedConnection()]);

    expect(updateFeed()['Stable']['version'])->toBe('3.0.0');
});

it('sends downloads to Manage for installers kept there', function () {
    $offer = manageOffer('3.2.0');
    Http::fake([
        'manage.test/api/v1/releases/files/CloudVeilInstaller-3.2.0-cv4w-x64.exe' => Http::response(['status' => 'available', 'url' => $offer['url']]),
        'manage.test/api/v1/releases/files/CloudVeilInstaller-3.1.0-cv4w-x64.exe' => Http::response(['status' => 'halted', 'url' => null]),
        'manage.test/api/v1/releases/files/*' => Http::response([], 404),
        'manage.test/api/v1/releases/feeds/cv4w-x64' => Http::response(manageFeed(['Stable' => $offer])),
    ]);

    $this->get("/update/releases/acid/{$offer['file_name']}")->assertRedirect($offer['url']);
    $this->get("/releases/{$offer['file_name']}")->assertRedirect($offer['url']);
    $this->get('/update/latest/cv4w-x64')->assertRedirect($offer['url']);
    $this->get('/update/releases/acid/CloudVeilInstaller-3.1.0-cv4w-x64.exe')->assertGone();
    $this->get('/releases/unknown-1.0.exe')->assertNotFound();
});

it('still serves its own installer when Manage does not have it', function () {
    Http::fake(['manage.test/*' => Http::response([], 404)]);
    $name = 'manage-releases-test-1.0.exe';
    @mkdir(public_path('releases'));
    file_put_contents(public_path("releases/{$name}"), 'old installer');

    try {
        $this->get("/update/releases/acid/{$name}")->assertOk()->assertDownload($name);
    } finally {
        unlink(public_path("releases/{$name}"));
    }
});

it('gives a device the latest in its own channel', function () {
    $user = User::forceCreate(['name' => 'Tester', 'email' => 'tester@example.test', 'password' => 'x']);
    AppUserActivation::forceCreate([
        'user_id' => $user->id, 'identifier' => 'device-1', 'device_id' => 'Laptop', 'config_override' => ['UpdateChannel' => 'Beta'],
    ]);
    Http::fake(['manage.test/*' => Http::response(manageFeed(['Beta' => manageOffer('3.2.0'), 'Stable' => manageOffer('3.1.0')]))]);

    $this->get('/update/latest/cv4w-x64/device-1')->assertRedirect(manageOffer('3.2.0')['url']);
});

it('does not pass odd names on to Manage', function () {
    Http::fake();

    $this->get('/releases/' . rawurlencode('bad name?.exe'))->assertNotFound();
    Http::assertNothingSent();
});
