<?php

namespace Sentry\Laravel\Tests\EventHandler;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Sentry\Laravel\Tests\TestCase;

class AuthEventsTest extends TestCase
{
    public function testAuthenticatedEventFillsUserOnScope(): void
    {
        $user = new AuthEventsTestUserModel;

        $user->forceFill([
            'id' => 123,
            'username' => 'username',
            'email' => 'foo@example.com',
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->assertNull($scope->getUser());

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());

        $this->assertSame('123', $scope->getUser()->getId());
        $this->assertEquals('username', $scope->getUser()->getUsername());
        $this->assertEquals('foo@example.com', $scope->getUser()->getEmail());
    }

    public function testAuthenticatedEventPreservesZeroUserIdAsString(): void
    {
        $user = new AuthEventsTestUserModel();

        $user->forceFill([
            'id' => 0,
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());
        $this->assertSame('0', $scope->getUser()->getId());
    }

    public function testAuthenticatedEventPreservesStringUuidUserId(): void
    {
        $user = new AuthEventsTestStringKeyUserModel();

        $user->forceFill([
            'id' => '550e8400-e29b-41d4-a716-446655440000',
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());
        $this->assertSame('550e8400-e29b-41d4-a716-446655440000', $scope->getUser()->getId());
    }

    public function testAuthenticatedEventCastsStringableUserIdToString(): void
    {
        $user = new AuthEventsTestStringKeyUserModel();

        $user->forceFill([
            'id' => new class {
                public function __toString(): string
                {
                    return 'user-42';
                }
            },
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());
        $this->assertSame('user-42', $scope->getUser()->getId());
    }

    public function testAuthenticatedEventOmitsNullUserId(): void
    {
        $user = new AuthEventsTestUserModel();

        $user->forceFill([
            'id' => null,
            'email' => 'foo@example.com',
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());
        $this->assertNull($scope->getUser()->getId());
        $this->assertSame('foo@example.com', $scope->getUser()->getEmail());
    }

    public function testAuthenticatedEventFillsUserOnScopeWhenUsernameIsNotAString(): void
    {
        $user = new AuthEventsTestUserModel();

        $user->forceFill([
            'id' => 123,
            'username' => 456,
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->assertNull($scope->getUser());

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());

        $this->assertSame('123', $scope->getUser()->getId());
        $this->assertEquals('456', $scope->getUser()->getUsername());
    }

    public function testAuthenticatedEventFillsUserOnScopeWhenEmailIsNotAString(): void
    {
        $user = new AuthEventsTestUserModel();

        $user->forceFill([
            'id' => 123,
            'email' => 456,
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->assertNull($scope->getUser());

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());

        $this->assertSame('123', $scope->getUser()->getId());
        $this->assertEquals('456', $scope->getUser()->getEmail());
    }

    public function testAuthenticatedEventFillsUserOnScopeWhenEmailCanBeCastToAString(): void
    {
        $user = new AuthEventsTestUserModel();

        $user->forceFill([
            'id' => 123,
            'email' => new class {
                public function __toString(): string
                {
                    return 'foo@example.com';
                }
            },
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->assertNull($scope->getUser());

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());

        $this->assertSame('123', $scope->getUser()->getId());
        $this->assertEquals('foo@example.com', $scope->getUser()->getEmail());
    }

    public function testAuthenticatedEventDoesNotSetEmailOnScopeWhenEmailAttributeIsNull(): void
    {
        $user = new AuthEventsTestUserModel();

        $user->forceFill([
            'id' => 123,
            'email' => null,
        ]);

        $scope = $this->getCurrentSentryScope();

        $this->assertNull($scope->getUser());

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNotNull($scope->getUser());

        $this->assertSame('123', $scope->getUser()->getId());
        $this->assertNull($scope->getUser()->getEmail());
    }

    public function testAuthenticatedEventDoesNotFillUserOnScopeWhenUserInfoIsDisabled(): void
    {
        $this->resetApplicationWithConfig([
            'sentry.data_collection' => [
                'user_info' => false,
            ],
        ]);

        $user = new AuthEventsTestUserModel();

        $user->id = 123;

        $scope = $this->getCurrentSentryScope();

        $this->assertNull($scope->getUser());

        $this->dispatchLaravelEvent(new Authenticated('test', $user));

        $this->assertNull($scope->getUser());
    }
}

class AuthEventsTestUserModel extends Model implements Authenticatable
{
    use \Illuminate\Auth\Authenticatable;
}

class AuthEventsTestStringKeyUserModel extends Model implements Authenticatable
{
    use \Illuminate\Auth\Authenticatable;

    public $incrementing = false;

    protected $keyType = 'string';
}
