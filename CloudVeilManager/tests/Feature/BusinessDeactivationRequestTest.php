<?php

use App\Events\DeactivationRequestGranted;
use App\Models\DeactivationRequest;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

// /api/business/deactivations: a business owner granting and deleting deactivation requests.

class DeactivationManagerUser extends User
{
    protected $table = 'users';
    public array $granted = [];

    public function can($permission, $requireAll = false)
    {
        return (bool) array_intersect((array) $permission, $this->granted);
    }
}

beforeEach(function () {
    // The web middleware encrypts cookies, and the test environment has no key of its own.
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    Event::fake([DeactivationRequestGranted::class]);

    $this->withoutMiddleware([
        \App\Http\Middleware\checkDBLive::class,
        \Zizaco\Entrust\Middleware\EntrustRole::class,
    ]);

    foreach (['deactivation_requests', 'users'] as $table) {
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

    Schema::create('deactivation_requests', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        $table->string('identifier');
        $table->string('device_id');
        $table->boolean('granted')->default(false);
        $table->timestamps();
    });

    $this->manager = DeactivationManagerUser::forceCreate(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'x']);
    $request = fn (int $userId) => DeactivationRequest::forceCreate([
        'user_id' => $userId, 'identifier' => 'device-'.$userId, 'device_id' => 'Laptop',
    ]);
    $this->own = $request($this->manager->id);
    $this->other = $request($this->manager->id + 1);

    $this->signInWith = function (string $permission) {
        $this->manager->granted = [$permission];
        $this->actingAs($this->manager);
    };
});

afterEach(function () {
    foreach (['deactivation_requests', 'users'] as $table) {
        Schema::dropIfExists($table);
    }
});

it('lets a business owner grant and delete their own requests', function () {
    ($this->signInWith)('manage-deactivations');

    $this->postJson("/api/business/deactivations/{$this->own->id}/grant")->assertNoContent();
    expect((bool) $this->own->fresh()->granted)->toBeTrue();
    Event::assertDispatchedTimes(DeactivationRequestGranted::class, 1);

    $this->deleteJson("/api/business/deactivations/{$this->own->id}")->assertNoContent();
    expect($this->own->fresh())->toBeNull();
});

it('hides other accounts\' requests from a business owner', function () {
    ($this->signInWith)('manage-deactivations');

    $this->postJson("/api/business/deactivations/{$this->other->id}/grant")->assertNotFound();
    $this->deleteJson("/api/business/deactivations/{$this->other->id}")->assertNotFound();

    expect($this->other->fresh())->not->toBeNull()
        ->and((bool) $this->other->fresh()->granted)->toBeFalse();
    Event::assertNotDispatched(DeactivationRequestGranted::class);
});

it('lets a user who can do everything handle any request', function () {
    ($this->signInWith)('all');

    $this->postJson("/api/business/deactivations/{$this->other->id}/grant")->assertNoContent();
    expect((bool) $this->other->fresh()->granted)->toBeTrue();

    $this->deleteJson("/api/business/deactivations/{$this->other->id}")->assertNoContent();
    expect($this->other->fresh())->toBeNull();
});
