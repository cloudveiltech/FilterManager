<?php

use App\Models\AppUserActivation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// PUT /api/user/activations/{id}: the user dashboard's activation editor.

class ActivationEditorUser extends User
{
    protected $table = 'users';
    public array $granted = [];
    public array $roleNames = ['business-owner'];

    public function hasRole($name, $requireAll = false)
    {
        return (bool) array_intersect((array) $name, $this->roleNames);
    }

    public function can($permission, $requireAll = false)
    {
        return (bool) array_intersect((array) $permission, $this->granted);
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
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('app_user_activations', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->integer('group_id')->nullable();
        $table->string('identifier');
        $table->string('device_id');
        $table->string('friendly_name')->default('');
        $table->integer('bypass_quantity')->nullable();
        $table->integer('bypass_period')->nullable();
        $table->integer('bypass_used')->default(0);
        $table->integer('check_in_days')->nullable();
        $table->text('config_override')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    $this->owner = ActivationEditorUser::forceCreate(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'x']);
    $this->activation = AppUserActivation::forceCreate([
        'user_id' => $this->owner->id,
        'identifier' => 'device-1',
        'device_id' => 'Laptop',
        'friendly_name' => 'Old name',
        'bypass_used' => 4,
        'config_override' => [
            'UpdateChannel' => 'Beta',
            'CustomWhitelist' => ['old.example'],
            'SelfModeration' => ['games.example'],
        ],
    ]);

    $this->saveAs = function (array $granted, array $data) {
        $this->owner->granted = $granted;

        return $this->actingAs($this->owner)->putJson('/api/user/activations/'.$this->activation->id, $data);
    };
});

afterEach(function () {
    foreach (['app_user_activations', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
});

it('saves the editable fields and site lists, keeping the rest of the config', function () {
    ($this->saveAs)(
        ['manage-own-activations', 'manage-relaxed-policy', 'manage-checkin-days', 'manage-whitelisted-sites'],
        [
            'friendly_name' => 'Kitchen', 'bypass_quantity' => '10', 'bypass_period' => '15', 'check_in_days' => '',
            'config_override' => ['CustomWhitelist' => ['new.example', ' ', null], 'SelfModeration' => []],
        ]
    )->assertNoContent();

    $saved = $this->activation->fresh();
    expect($saved->friendly_name)->toBe('Kitchen')
        ->and((int) $saved->bypass_quantity)->toBe(10)
        ->and((int) $saved->bypass_period)->toBe(15)
        ->and($saved->check_in_days)->toBeNull()
        ->and($saved->config_override)->toBe(['UpdateChannel' => 'Beta', 'CustomWhitelist' => ['new.example']]);
});

it('accepts config_override as a JSON string and a cleared friendly name', function () {
    ($this->saveAs)(['manage-own-activations'], [
        'friendly_name' => '',
        'config_override' => json_encode(['SelfModeration' => ['a.example']]),
    ])->assertNoContent();

    expect($this->activation->fresh()->friendly_name)->toBe('')
        ->and($this->activation->fresh()->config_override['SelfModeration'])->toBe(['a.example']);
});

it('ignores fields the user may not change', function () {
    ($this->saveAs)(['manage-own-activations'], [
        'user_id' => 999, 'group_id' => 5, 'bypass_used' => 0, 'bypass_quantity' => 99, 'check_in_days' => 99,
        'config_override' => ['CustomWhitelist' => ['bad.example'], 'UpdateChannel' => 'Alpha'],
    ])->assertNoContent();

    $saved = $this->activation->fresh();
    expect((int) $saved->user_id)->toBe($this->owner->id)
        ->and($saved->group_id)->toBeNull()
        ->and((int) $saved->bypass_used)->toBe(4)
        ->and($saved->bypass_quantity)->toBeNull()
        ->and($saved->check_in_days)->toBeNull()
        ->and($saved->config_override)->toBe($this->activation->config_override);
});

it('rejects invalid values', function () {
    ($this->saveAs)(['manage-own-activations', 'manage-relaxed-policy'], ['bypass_quantity' => -1])
        ->assertJsonValidationErrors('bypass_quantity');
});

it('refuses other users\' activations unless the user can do everything', function () {
    $this->activation->forceFill(['user_id' => $this->owner->id + 1])->save();

    ($this->saveAs)(['manage-own-activations'], ['friendly_name' => 'Mine'])->assertStatus(400);
    expect($this->activation->fresh()->friendly_name)->toBe('Old name');

    ($this->saveAs)(['all'], ['friendly_name' => 'Admin'])->assertNoContent();
    expect($this->activation->fresh()->friendly_name)->toBe('Admin');
});

it('refuses users without the permission, and 404s for a missing activation', function () {
    ($this->saveAs)([], ['friendly_name' => 'X'])->assertStatus(400);

    $this->activation->delete();
    ($this->saveAs)(['manage-own-activations'], ['friendly_name' => 'X'])->assertNotFound();
});

it('lets a regular user add blocked sites but not remove them', function () {
    $this->owner->roleNames = ['user'];

    ($this->saveAs)(['manage-own-activations'], ['config_override' => ['SelfModeration' => ['new.example']]])->assertNoContent();
    expect($this->activation->fresh()->config_override['SelfModeration'])->toBe(['games.example', 'new.example']);

    ($this->saveAs)(['manage-own-activations'], ['config_override' => ['SelfModeration' => []]])->assertNoContent();
    expect($this->activation->fresh()->config_override['SelfModeration'])->toBe(['games.example', 'new.example']);
});
