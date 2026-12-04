<?php

declare(strict_types=1);

namespace Dev1\Pey\Laravel\Events\Concerns;

/**
 * Restores a queued event that version 0.1.0 serialized, before events
 * carried a tenant.
 *
 * Unserializing never calls the constructor, so such an event would come back
 * with `$tenant` uninitialized, and reading it would throw an Error in the
 * listener. It is set to null instead, as on `Route::peyWebhooks()`.
 *
 * @internal
 */
trait RestoresMissingTenant
{
    public function __wakeup(): void
    {
        // Uninitialized, not null: get_object_vars() leaves out only a typed
        // property that was never set. isset() would be false for null too.
        if (!\array_key_exists('tenant', get_object_vars($this))) {
            // PHP allows it: unserialize() left the readonly property
            // uninitialized, and this runs in the event's own scope.
            $this->tenant = null; // @phpstan-ignore property.readOnlyAssignNotInConstructor
        }
    }
}
