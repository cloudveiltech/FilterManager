<?php

use App\Models\AppUserActivation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// POST /api/user/self_moderation: the user dashboard's Self-moderation tab.

class SelfModerationUser extends User
{
    protected $table = 'users';
    public array $roleNames = [];

    public function getForeignKey()
    {
        return 'user_id';
    }

    public function can($permission, $requireAll = false)
    {
        return $this->hasRole('business-owner');
    }

    public function hasRole($name, $requireAll = false)
    {
        return (bool) array_intersect((array) $name, $this->roleNames);
    }
}

beforeEach(function () {
    // The web middleware encrypts cookies, and the test environment has no key of its own.
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    $this->withoutMiddleware([
        \App\Http\Middleware\checkDBLive::class,
        \Zizaco\Entrust\Middleware\EntrustRole::class,
    ]);

    foreach (['app_user_activations', 'users'] as $table) {
        Schema::dropIfExists($table);
    }

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->text('config_override')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('app_user_activations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('identifier');
        $table->string('device_id');
        $table->text('config_override')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    $config = fn (string $prefix) => [
        'SelfModeration' => [$prefix.'.example'],
        'CustomTriggerBlacklist' => [$prefix.' trigger'],
        'CustomBlockedApps' => [$prefix.'.exe'],
    ];
    $this->owner = SelfModerationUser::forceCreate([
        'name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'x', 'config_override' => $config('all'),
    ]);
    $this->activation = AppUserActivation::forceCreate([
        'user_id' => $this->owner->id, 'identifier' => 'device-1', 'device_id' => 'Laptop', 'config_override' => $config('pc'),
    ]);

    $this->saveAs = function (string $role, array $data) {
        $this->owner->roleNames = [$role];
        $this->actingAs($this->owner)->postJson('/api/user/self_moderation', $data)->assertOk();

        return [SelfModerationUser::find($this->owner->id)->config_override, $this->activation->fresh()->config_override];
    };
});

afterEach(function () {
    foreach (['app_user_activations', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
});

it('keeps blocked apps the dashboard does not send, while a business owner clears the other lists', function () {
    [$user, $activation] = ($this->saveAs)('business-owner', ['blacklist' => [], 'triggerBlacklist' => [], 'whitelist' => []]);

    expect($user['CustomBlockedApps'])->toBe(['all.exe'])
        ->and($activation['CustomBlockedApps'])->toBe(['pc.exe'])
        ->and($user['SelfModeration'])->toBe([])
        ->and($activation['SelfModeration'])->toBe([])
        ->and($user['CustomTriggerBlacklist'])->toBe([]);
});

it('still saves blocked apps when they are sent', function () {
    [$user, $activation] = ($this->saveAs)('business-owner', ['appBlockList' => [['activation' => 'ALL', 'value' => 'new.exe']]]);

    expect($user['CustomBlockedApps'])->toBe(['new.exe'])
        ->and($activation['CustomBlockedApps'])->toBe([]);
});

it('lets a regular user add entries but not remove them', function () {
    [$user, $activation] = ($this->saveAs)('user', [
        'blacklist' => [['activation' => 'ALL', 'value' => 'new.example'], ['activation' => 'ALL', 'value' => 'all.example']],
        'triggerBlacklist' => [],
        'appBlockList' => [],
    ]);

    expect($user['SelfModeration'])->toBe(['all.example', 'new.example'])
        ->and($activation['SelfModeration'])->toBe(['pc.example'])
        ->and($user['CustomTriggerBlacklist'])->toBe(['all trigger'])
        ->and($activation['CustomTriggerBlacklist'])->toBe(['pc trigger'])
        ->and($user['CustomBlockedApps'])->toBe(['all.exe'])
        ->and($activation['CustomBlockedApps'])->toBe(['pc.exe']);
});
