<?php

namespace SchoolAid\Assistant\Tests\Fixtures;

use Illuminate\Contracts\Auth\Authenticatable;
use SchoolAid\Assistant\Contracts\AttachmentGate;

/**
 * The `AttachmentGate` of the test app: who is the platform's and who has the permission to attach,
 * by user id. `platformStaffIds()` counts its calls, so a test can see that a page of conversations
 * asks once.
 */
final class AppAttachmentGate implements AttachmentGate
{
    /**
     * @var list<int>
     */
    public array $staff = [];

    /**
     * @var list<int>
     */
    public array $permitted = [];

    public int $staffLookups = 0;

    public function isPlatformStaff(Authenticatable $user): bool
    {
        return in_array((int) $user->getAuthIdentifier(), $this->staff, true);
    }

    public function hasAttachPermission(Authenticatable $user): bool
    {
        return in_array((int) $user->getAuthIdentifier(), $this->permitted, true);
    }

    public function platformStaffIds(array $userIds): array
    {
        $this->staffLookups++;

        return array_values(array_filter($userIds, fn (int|string $id): bool => in_array((int) $id, $this->staff, true)));
    }
}
