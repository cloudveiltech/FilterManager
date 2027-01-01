<?php

use App\Http\Controllers\UserController;
use App\Models\AppUserActivation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

beforeEach(function () {
    Schema::dropIfExists('app_user_activations');
    Schema::create('app_user_activations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('identifier');
        $table->string('device_id');
        $table->text('config_override')->nullable();
        $table->string('ip_address')->nullable();
        $table->string('platform_name')->nullable();
        $table->timestamp('last_sync_time')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    $this->activation = AppUserActivation::forceCreate(['user_id' => 1, 'identifier' => 'device-1', 'device_id' => 'Kids-Laptop']);

    $this->add = fn (mixed $site, array $extra = []) => $this->withoutMiddleware()
        ->actingAs((new User)->forceFill(['id' => 1]))
        ->postJson('/api/v2/me/self_moderation/add', ['identifier' => 'device-1', 'url' => $site, ...$extra]);

    $this->stored = fn (string $key = 'SelfModeration') => $this->activation->fresh()->config_override[$key] ?? [];
});

afterEach(fn () => Schema::dropIfExists('app_user_activations'));

test('sites are saved as people type them', function (string $site) {
    ($this->add)($site)->assertNoContent();

    expect(($this->stored)())->toBe([$site]);
})->with(['example.com', 'https://example.com/page?q=1', 'example.com/feed', '*.example.com']);

test('rule syntax and text that is not a site are refused', function (mixed $site) {
    expect(($this->add)($site)->assertStatus(400)->getContent())->toContain('Please enter a website address')
        ->and(($this->stored)())->toBe([]);
})->with([
    'allow rule' => '@@example.com', 'anchored allow rule' => '@@||example.com', 'anchored rule' => '||example.com',
    'wildcards' => '*a*a*a*zzz', 'wildcards in a path' => 'example.com/*a*a', 'separator' => 'example.com^ads',
    'two lines' => "example.com\n@@other.example", 'word' => 'example', 'too long' => 'example.com/'.str_repeat('a', 2048),
    'array' => [['example.com']],
]);

test('a full list takes no more sites', function () {
    $full = array_fill(0, UserController::MAX_SELF_MODERATION_ENTRIES, 'example.com');
    $this->activation->forceFill(['config_override' => ['SelfModeration' => $full]])->save();

    expect(($this->add)('example.org')->assertStatus(400)->getContent())->toContain('This list is full');
});

test('trigger words stay free text', function () {
    ($this->add)('any *words*', ['list_type' => 'triggerBlacklist'])->assertNoContent();

    expect(($this->stored)('CustomTriggerBlacklist'))->toBe(['any *words*']);
});
